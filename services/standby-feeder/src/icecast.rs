//! Verbindungen zu Icecast: Anmeldung als Quelle und Abfrage der Verwaltungsliste. Beides ist schlichtes
//! HTTP/1.0 über eine TCP-Verbindung; Icecast und Speiser laufen im selben Container.

use crate::mounts::parse_listmounts;
use std::collections::HashMap;
use std::io::{self, Read, Write};
use std::net::{SocketAddr, TcpStream};
use std::time::Duration;

const AGENT: &str = concat!("radio-platform-standby/", env!("CARGO_PKG_VERSION"));
/// Größter Kopf einer Antwort; Icecast schickt wenige Zeilen.
const MAX_HEAD_BYTES: usize = 8192;
/// Größte Verwaltungsliste; je Mount fallen etwa 200 Byte an.
const MAX_BODY_BYTES: u64 = 4 * 1024 * 1024;

#[derive(Clone, Debug)]
pub struct Login<'a> {
    pub user: &'a str,
    pub password: &'a str,
}

/// Meldet sich auf `mount` als Quelle an und liefert die Verbindung, in die der Ton gehört.
pub fn open_source(
    addr: SocketAddr,
    mount: &str,
    content_type: &str,
    login: &Login<'_>,
    timeout: Duration,
) -> io::Result<TcpStream> {
    let mut stream = connect(addr, timeout)?;
    let request = format!(
        "SOURCE {mount} HTTP/1.0\r\nAuthorization: Basic {}\r\nUser-Agent: {AGENT}\r\nContent-Type: {content_type}\r\nice-public: 0\r\nice-name: standby\r\n\r\n",
        basic(login)
    );
    stream.write_all(request.as_bytes())?;
    let head = read_head(&mut stream)?;
    match status(&head) {
        Some(200) => Ok(stream),
        code => {
            let hint = match code {
                Some(401) => " Prüfe ICECAST_SOURCE_PASSWORD.",
                Some(403) => " Der Mount ist belegt oder ICECAST_MAX_SOURCES ist erreicht.",
                _ => "",
            };
            Err(io::Error::other(format!(
                "Icecast nimmt die Quelle {mount} nicht an: „{}“.{hint}",
                first_line(&head)
            )))
        }
    }
}

/// Hörer je Mount aus `/admin/listmounts`.
pub fn listeners(
    addr: SocketAddr,
    login: &Login<'_>,
    timeout: Duration,
) -> io::Result<HashMap<String, u64>> {
    let mut stream = connect(addr, timeout)?;
    let request = format!(
        "GET /admin/listmounts HTTP/1.0\r\nAuthorization: Basic {}\r\nUser-Agent: {AGENT}\r\n\r\n",
        basic(login)
    );
    stream.write_all(request.as_bytes())?;
    let head = read_head(&mut stream)?;
    match status(&head) {
        Some(200) => {
            let mut body = String::new();
            stream.take(MAX_BODY_BYTES).read_to_string(&mut body)?;
            Ok(parse_listmounts(&body))
        }
        code => {
            let hint = if code == Some(401) {
                " Prüfe ICECAST_ADMIN_PASSWORD."
            } else {
                ""
            };
            Err(io::Error::other(format!(
                "Icecast gibt die Liste der Mounts nicht heraus: „{}“.{hint}",
                first_line(&head)
            )))
        }
    }
}

fn connect(addr: SocketAddr, timeout: Duration) -> io::Result<TcpStream> {
    let stream = TcpStream::connect_timeout(&addr, timeout)?;
    stream.set_read_timeout(Some(timeout))?;
    stream.set_write_timeout(Some(timeout))?;
    stream.set_nodelay(true)?;
    Ok(stream)
}

/// Liest bis zur Leerzeile nach den Kopfzeilen, Byte für Byte, damit kein Byte des Rumpfs verloren geht.
fn read_head(stream: &mut TcpStream) -> io::Result<String> {
    let mut head = Vec::new();
    let mut byte = [0u8; 1];
    while !head.ends_with(b"\r\n\r\n") {
        if head.len() >= MAX_HEAD_BYTES {
            return Err(io::Error::other(
                "Icecast antwortet mit überlangen Kopfzeilen.",
            ));
        }
        if stream.read(&mut byte)? == 0 {
            break;
        }
        head.push(byte[0]);
    }
    if head.is_empty() {
        return Err(io::Error::other(
            "Icecast hat die Verbindung ohne Antwort geschlossen.",
        ));
    }
    Ok(String::from_utf8_lossy(&head).into_owned())
}

fn first_line(head: &str) -> &str {
    head.lines().next().unwrap_or("").trim()
}

fn status(head: &str) -> Option<u16> {
    let mut parts = first_line(head).split_whitespace();
    parts
        .next()
        .filter(|version| version.starts_with("HTTP/"))?;
    parts.next()?.parse().ok()
}

fn basic(login: &Login<'_>) -> String {
    base64(format!("{}:{}", login.user, login.password).as_bytes())
}

/// Base64 nach RFC 4648 mit Füllzeichen.
pub fn base64(input: &[u8]) -> String {
    const ALPHABET: &[u8; 64] = b"ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/";
    let mut out = String::with_capacity(input.len().div_ceil(3) * 4);
    for chunk in input.chunks(3) {
        let bits = u32::from(chunk[0]) << 16
            | u32::from(*chunk.get(1).unwrap_or(&0)) << 8
            | u32::from(*chunk.get(2).unwrap_or(&0));
        for index in 0..4 {
            if index <= chunk.len() {
                out.push(ALPHABET[(bits >> (18 - 6 * index)) as usize & 0x3F] as char);
            } else {
                out.push('=');
            }
        }
    }
    out
}

/// Ein Icecast-Ersatz für Tests: nimmt Quellen an, zählt ihre Bytes und beantwortet die Verwaltungsliste.
#[cfg(test)]
pub mod fake {
    use std::io::{Read, Write};
    use std::net::{SocketAddr, TcpListener, TcpStream};
    use std::sync::{Arc, Mutex};
    use std::thread;
    use std::time::{Duration, Instant};

    #[derive(Clone, Debug, Default)]
    pub struct Source {
        pub mount: String,
        pub head: String,
        pub bytes: usize,
        pub open: bool,
    }

    #[derive(Default)]
    pub struct State {
        pub sources: Vec<Source>,
        pub admin_heads: Vec<String>,
        /// Antwortzeile für neue Quellen; leer heißt „HTTP/1.0 200 OK“.
        pub source_status: String,
        pub admin_status: String,
        pub listmounts: String,
    }

    pub struct FakeIcecast {
        pub addr: SocketAddr,
        pub state: Arc<Mutex<State>>,
    }

    impl FakeIcecast {
        pub fn start() -> Self {
            let listener = TcpListener::bind("127.0.0.1:0").unwrap();
            let addr = listener.local_addr().unwrap();
            let state = Arc::new(Mutex::new(State::default()));
            let shared = state.clone();
            thread::spawn(move || {
                for stream in listener.incoming().flatten() {
                    let shared = shared.clone();
                    thread::spawn(move || serve(stream, shared));
                }
            });
            Self { addr, state }
        }

        pub fn sources(&self) -> Vec<Source> {
            self.state.lock().unwrap().sources.clone()
        }

        /// Wartet, bis `done` zutrifft, höchstens zwei Sekunden.
        pub fn wait(&self, done: impl Fn(&State) -> bool) -> bool {
            let deadline = Instant::now() + Duration::from_secs(2);
            loop {
                if done(&self.state.lock().unwrap()) {
                    return true;
                }
                if Instant::now() >= deadline {
                    return false;
                }
                thread::sleep(Duration::from_millis(5));
            }
        }
    }

    fn serve(mut stream: TcpStream, state: Arc<Mutex<State>>) {
        let mut head = Vec::new();
        let mut byte = [0u8; 1];
        while !head.ends_with(b"\r\n\r\n") {
            match stream.read(&mut byte) {
                Ok(1) => head.push(byte[0]),
                _ => return,
            }
        }
        let head = String::from_utf8_lossy(&head).into_owned();
        let mut words = head.split_whitespace();
        let (method, path) = (words.next().unwrap_or(""), words.next().unwrap_or(""));
        if method == "SOURCE" {
            let (status, index) = {
                let mut state = state.lock().unwrap();
                let status = if state.source_status.is_empty() {
                    "HTTP/1.0 200 OK".to_owned()
                } else {
                    state.source_status.clone()
                };
                let open = status.contains(" 200 ");
                state.sources.push(Source {
                    mount: path.to_owned(),
                    head: head.clone(),
                    bytes: 0,
                    open,
                });
                (status, state.sources.len() - 1)
            };
            let _ = stream.write_all(format!("{status}\r\n\r\n").as_bytes());
            if !status.contains(" 200 ") {
                return;
            }
            let mut buffer = [0u8; 8192];
            loop {
                match stream.read(&mut buffer) {
                    Ok(0) | Err(_) => break,
                    Ok(read) => state.lock().unwrap().sources[index].bytes += read,
                }
            }
            state.lock().unwrap().sources[index].open = false;
        } else {
            let (status, body) = {
                let mut state = state.lock().unwrap();
                state.admin_heads.push(head.clone());
                let status = if state.admin_status.is_empty() {
                    "HTTP/1.0 200 OK".to_owned()
                } else {
                    state.admin_status.clone()
                };
                (status, state.listmounts.clone())
            };
            let _ = stream
                .write_all(format!("{status}\r\nContent-Type: text/xml\r\n\r\n{body}").as_bytes());
        }
    }
}

#[cfg(test)]
mod tests {
    use super::fake::FakeIcecast;
    use super::*;

    const TIMEOUT: Duration = Duration::from_secs(2);
    const LOGIN: Login<'static> = Login {
        user: "source",
        password: "geheim",
    };

    #[test]
    fn base64_matches_the_rfc_examples() {
        for (plain, encoded) in [
            ("", ""),
            ("f", "Zg=="),
            ("fo", "Zm8="),
            ("foo", "Zm9v"),
            ("foob", "Zm9vYg=="),
            ("fooba", "Zm9vYmE="),
            ("foobar", "Zm9vYmFy"),
            ("source:geheim", "c291cmNlOmdlaGVpbQ=="),
        ] {
            assert_eq!(base64(plain.as_bytes()), encoded);
        }
        assert_eq!(base64(&[0xFB, 0xFF, 0xFE]), "+//+");
    }

    #[test]
    fn a_source_logs_in_and_its_audio_arrives() {
        let icecast = FakeIcecast::start();
        let mut stream = open_source(
            icecast.addr,
            "/_standby/a/mp3",
            "audio/mpeg",
            &LOGIN,
            TIMEOUT,
        )
        .unwrap();
        stream.write_all(&[7u8; 1000]).unwrap();
        assert!(icecast.wait(|state| state.sources.first().is_some_and(|s| s.bytes == 1000)));
        let source = &icecast.sources()[0];
        assert_eq!(source.mount, "/_standby/a/mp3");
        assert!(
            source
                .head
                .starts_with("SOURCE /_standby/a/mp3 HTTP/1.0\r\n"),
            "{}",
            source.head
        );
        assert!(
            source
                .head
                .contains("\r\nAuthorization: Basic c291cmNlOmdlaGVpbQ==\r\n"),
            "{}",
            source.head
        );
        assert!(
            source.head.contains("\r\nContent-Type: audio/mpeg\r\n"),
            "{}",
            source.head
        );
        assert!(
            source.head.contains("\r\nice-public: 0\r\n"),
            "{}",
            source.head
        );
        drop(stream);
        assert!(icecast.wait(|state| !state.sources[0].open));
    }

    #[test]
    fn a_refused_source_names_status_and_next_step() {
        let icecast = FakeIcecast::start();
        for (status, expected) in [
            (
                "HTTP/1.0 401 Authentication Required",
                "Icecast nimmt die Quelle /_standby/a/x nicht an: „HTTP/1.0 401 Authentication Required“. Prüfe ICECAST_SOURCE_PASSWORD.",
            ),
            (
                "HTTP/1.0 403 Forbidden",
                "Icecast nimmt die Quelle /_standby/a/x nicht an: „HTTP/1.0 403 Forbidden“. Der Mount ist belegt oder ICECAST_MAX_SOURCES ist erreicht.",
            ),
            (
                "HTTP/1.0 500 Internal Server Error",
                "Icecast nimmt die Quelle /_standby/a/x nicht an: „HTTP/1.0 500 Internal Server Error“.",
            ),
        ] {
            icecast.state.lock().unwrap().source_status = status.to_owned();
            let err = open_source(icecast.addr, "/_standby/a/x", "audio/aac", &LOGIN, TIMEOUT)
                .unwrap_err();
            assert_eq!(err.to_string(), expected);
        }
    }

    #[test]
    fn listeners_come_from_the_admin_list() {
        let icecast = FakeIcecast::start();
        icecast.state.lock().unwrap().listmounts =
            "<icestats><source mount=\"/_standby/a/x\"><listeners>4</listeners></source></icestats>".into();
        let admin = Login {
            user: "admin",
            password: "verwaltung",
        };
        let listeners = listeners(icecast.addr, &admin, TIMEOUT).unwrap();
        assert_eq!(listeners["/_standby/a/x"], 4);
        let head = icecast.state.lock().unwrap().admin_heads[0].clone();
        assert!(
            head.starts_with("GET /admin/listmounts HTTP/1.0\r\n"),
            "{head}"
        );
        assert!(
            head.contains(&format!(
                "Authorization: Basic {}\r\n",
                base64(b"admin:verwaltung")
            )),
            "{head}"
        );
    }

    #[test]
    fn a_refused_admin_request_names_the_password_setting() {
        let icecast = FakeIcecast::start();
        icecast.state.lock().unwrap().admin_status = "HTTP/1.0 401 Authentication Required".into();
        let err = listeners(icecast.addr, &LOGIN, TIMEOUT).unwrap_err();
        assert_eq!(
            err.to_string(),
            "Icecast gibt die Liste der Mounts nicht heraus: „HTTP/1.0 401 Authentication Required“. Prüfe ICECAST_ADMIN_PASSWORD."
        );
    }

    #[test]
    fn an_unreachable_icecast_is_an_error() {
        // Ein Port, auf dem niemand lauscht: binden, Adresse merken, wieder schließen.
        let addr = std::net::TcpListener::bind("127.0.0.1:0")
            .unwrap()
            .local_addr()
            .unwrap();
        assert!(open_source(addr, "/_standby/a/x", "audio/aac", &LOGIN, TIMEOUT).is_err());
        assert!(listeners(addr, &LOGIN, TIMEOUT).is_err());
    }
}
