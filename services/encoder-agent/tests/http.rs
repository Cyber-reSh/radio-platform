//! Klang-Routen mit einem Ersatz für den Agent und, unter Linux, der Socket-Client gegen einen Test-Socket.

use encoder_agent::sound::SoundError;
use encoder_agent::status::{router, SharedStatus, SoundControl};
use serde_json::{json, Value};
use std::io::{Read, Write};
use std::net::{SocketAddr, TcpStream};
use std::sync::{Arc, Mutex, RwLock};

const TOKEN: &str = "test-token-12345";

#[derive(Default)]
struct FakeSound {
    calls: Mutex<Vec<String>>,
}

impl SoundControl for FakeSound {
    fn apply(&self, station: &str, values: Value) -> Result<(), SoundError> {
        self.calls
            .lock()
            .unwrap()
            .push(format!("apply {station} {values}"));
        match station {
            "wismar" => Ok(()),
            "starting" => Err(SoundError::NotRunning(station.into())),
            _ => Err(SoundError::Unknown(station.into())),
        }
    }

    fn command(&self, station: &str, line: &str) -> Result<String, SoundError> {
        self.calls.lock().unwrap().push(format!("{station} {line}"));
        match station {
            "wismar" => Ok(r#"{"active":true,"clients":0}"#.into()),
            "broken" => Ok("kein json".into()),
            _ => Err(SoundError::Unknown(station.into())),
        }
    }
}

async fn serve() -> (SocketAddr, Arc<FakeSound>) {
    let fake = Arc::new(FakeSound::default());
    let status: SharedStatus = Arc::new(RwLock::new(Vec::new()));
    let app = router(status, fake.clone(), TOKEN);
    let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
    let addr = listener.local_addr().unwrap();
    tokio::spawn(async move { axum::serve(listener, app).await.unwrap() });
    (addr, fake)
}

/// Einfache HTTP/1.0-Anfrage; liefert Status und Rumpf.
fn request(
    addr: SocketAddr,
    method: &str,
    path: &str,
    token: Option<&str>,
    body: &str,
) -> (u16, String) {
    let mut stream = TcpStream::connect(addr).unwrap();
    let auth = token
        .map(|t| format!("Authorization: Bearer {t}\r\n"))
        .unwrap_or_default();
    write!(
        stream,
        "{method} {path} HTTP/1.0\r\nHost: localhost\r\n{auth}Content-Type: application/json\r\nContent-Length: {}\r\n\r\n{body}",
        body.len()
    )
    .unwrap();
    let mut response = String::new();
    stream.read_to_string(&mut response).unwrap();
    let status = response[9..12].parse().unwrap();
    let body = response.split("\r\n\r\n").nth(1).unwrap_or("").to_owned();
    (status, body)
}

async fn call(
    addr: SocketAddr,
    method: &'static str,
    path: &'static str,
    token: Option<&'static str>,
    body: &'static str,
) -> (u16, String) {
    tokio::task::spawn_blocking(move || request(addr, method, path, token, body))
        .await
        .unwrap()
}

fn error_code(body: &str) -> String {
    serde_json::from_str::<Value>(body).unwrap()["error"]["code"]
        .as_str()
        .unwrap()
        .to_owned()
}

#[tokio::test]
async fn sound_routes_need_the_token() {
    let (addr, fake) = serve().await;
    for token in [None, Some("falsch")] {
        let (status, body) = call(addr, "GET", "/stations/wismar/sound/meters", token, "").await;
        assert_eq!(status, 401);
        assert_eq!(error_code(&body), "invalid_token");
        assert!(body.contains("CONTROL_TOKEN"), "{body}");
    }
    assert!(fake.calls.lock().unwrap().is_empty());
    let (status, _) = call(addr, "GET", "/healthz", None, "").await;
    assert_eq!(status, 200);
}

#[tokio::test]
async fn put_sound_forwards_values_and_maps_errors() {
    let (addr, fake) = serve().await;
    let (status, _) = call(
        addr,
        "PUT",
        "/stations/wismar/sound",
        Some(TOKEN),
        r#"{"active":true}"#,
    )
    .await;
    assert_eq!(status, 204);
    assert_eq!(
        fake.calls.lock().unwrap()[0],
        format!("apply wismar {}", json!({"active": true}))
    );

    let (status, body) = call(addr, "PUT", "/stations/starting/sound", Some(TOKEN), "{}").await;
    assert_eq!((status, error_code(&body)), (409, "not_running".into()));
    let (status, body) = call(addr, "PUT", "/stations/nope/sound", Some(TOKEN), "{}").await;
    assert_eq!((status, error_code(&body)), (404, "unknown_station".into()));
    let (status, body) = call(addr, "PUT", "/stations/wismar/sound", Some(TOKEN), "[1, 2]").await;
    assert_eq!((status, error_code(&body)), (422, "invalid_request".into()));
}

#[tokio::test]
async fn meters_and_preview_return_the_json_of_liquidsoap() {
    let (addr, fake) = serve().await;
    let (status, body) = call(
        addr,
        "GET",
        "/stations/wismar/sound/meters",
        Some(TOKEN),
        "",
    )
    .await;
    assert_eq!(status, 200);
    assert_eq!(
        serde_json::from_str::<Value>(&body).unwrap()["active"],
        true
    );

    let (status, _) = call(
        addr,
        "POST",
        "/stations/wismar/sound/preview",
        Some(TOKEN),
        r#"{"action":"start"}"#,
    )
    .await;
    assert_eq!(status, 200);
    assert!(fake
        .calls
        .lock()
        .unwrap()
        .contains(&"wismar sound.preview start".to_string()));

    let (status, body) = call(
        addr,
        "POST",
        "/stations/wismar/sound/preview",
        Some(TOKEN),
        r#"{"action":"rm -rf"}"#,
    )
    .await;
    assert_eq!((status, error_code(&body)), (422, "invalid_request".into()));
    assert!(
        body.contains("start, stop, status, original, processed"),
        "{body}"
    );

    let (status, body) = call(
        addr,
        "GET",
        "/stations/broken/sound/meters",
        Some(TOKEN),
        "",
    )
    .await;
    assert_eq!((status, error_code(&body)), (502, "socket_failed".into()));
}

#[cfg(unix)]
#[test]
fn socket_client_reads_until_end_and_sends_quit() {
    use std::io::{BufRead, BufReader};
    use std::os::unix::net::UnixListener;
    use std::time::Duration;

    let dir = tempfile::tempdir().unwrap();
    let path = dir.path().join("wismar.sock");
    let listener = UnixListener::bind(&path).unwrap();
    let server = std::thread::spawn(move || {
        let (stream, _) = listener.accept().unwrap();
        let mut reader = BufReader::new(stream.try_clone().unwrap());
        let mut writer = stream;
        let mut lines = Vec::new();
        loop {
            let mut line = String::new();
            if reader.read_line(&mut line).unwrap() == 0 {
                break;
            }
            let line = line.trim_end().to_owned();
            if line == "quit" {
                lines.push(line);
                break;
            }
            writer.write_all(b"{\"a\":1}\r\nzweite\r\nEND\r\n").unwrap();
            lines.push(line);
        }
        lines
    });

    let reply = encoder_agent::sound::send(&path, "sound.meters", Duration::from_secs(2)).unwrap();
    assert_eq!(reply, "{\"a\":1}\nzweite");
    assert_eq!(server.join().unwrap(), ["sound.meters", "quit"]);

    let err = encoder_agent::sound::send(&path, "a\nb", Duration::from_secs(1)).unwrap_err();
    assert_eq!(err.kind(), std::io::ErrorKind::InvalidInput);
}

#[cfg(unix)]
#[test]
fn silent_socket_times_out() {
    use std::os::unix::net::UnixListener;
    use std::time::{Duration, Instant};

    let dir = tempfile::tempdir().unwrap();
    let path = dir.path().join("stumm.sock");
    let _listener = UnixListener::bind(&path).unwrap();
    let started = Instant::now();
    assert!(encoder_agent::sound::send(&path, "sound.meters", Duration::from_millis(300)).is_err());
    assert!(started.elapsed() < Duration::from_secs(2));
}
