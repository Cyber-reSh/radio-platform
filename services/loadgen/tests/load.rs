//! Der Lastgenerator gegen Nachbauten von Verteiler und Edge-Servern: Weiterleitung, Abbruch, Umzug, Ausfall.

use loadgen::config::Config;
use loadgen::plan::{self, Stage};
use loadgen::run::{run, Summary};
use std::collections::HashMap;
use std::net::SocketAddr;
use std::sync::atomic::{AtomicU32, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::{TcpListener, TcpStream};

/// Was ein Nachbau auf eine Anfrage antwortet.
#[derive(Clone)]
enum Mode {
    /// Sendet Ton, bis der Hörer geht.
    Stream,
    /// Sendet Ton und trennt nach dieser Zeit.
    CloseAfter(Duration),
    /// Sendet einen Block und schweigt dann bei offener Verbindung.
    Stall,
    /// Leitet auf diese Adresse weiter, der Pfad bleibt.
    Redirect(String),
    /// Antwortet mit diesem Status ohne Ton.
    Status(u16),
}

struct Stub {
    address: SocketAddr,
    mode: Arc<Mutex<Mode>>,
    /// Zeilen „Pfad|User-Agent“ jeder Anfrage.
    seen: Arc<Mutex<Vec<String>>>,
    open: Arc<AtomicU32>,
}

impl Stub {
    async fn start(mode: Mode) -> Self {
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let stub = Self {
            address: listener.local_addr().unwrap(),
            mode: Arc::new(Mutex::new(mode)),
            seen: Arc::new(Mutex::new(Vec::new())),
            open: Arc::new(AtomicU32::new(0)),
        };
        let (mode, seen, open) = (stub.mode.clone(), stub.seen.clone(), stub.open.clone());
        tokio::spawn(async move {
            while let Ok((socket, _)) = listener.accept().await {
                let mode = mode.lock().unwrap().clone();
                tokio::spawn(answer(socket, mode, seen.clone(), open.clone()));
            }
        });
        stub
    }

    fn set(&self, mode: Mode) {
        *self.mode.lock().unwrap() = mode;
    }

    fn host(&self) -> String {
        self.address.to_string()
    }

    fn url(&self, path: &str) -> String {
        format!("http://{}{path}", self.address)
    }
}

async fn answer(
    mut socket: TcpStream,
    mode: Mode,
    seen: Arc<Mutex<Vec<String>>>,
    open: Arc<AtomicU32>,
) {
    let mut head = Vec::new();
    let mut buffer = [0u8; 1024];
    while !head.windows(4).any(|w| w == b"\r\n\r\n") {
        match socket.read(&mut buffer).await {
            Ok(0) | Err(_) => return,
            Ok(n) => head.extend_from_slice(&buffer[..n]),
        }
    }
    let head = String::from_utf8_lossy(&head).to_string();
    let path = head.split_whitespace().nth(1).unwrap_or("/").to_owned();
    let agent = head
        .lines()
        .find_map(|line| {
            line.to_ascii_lowercase()
                .starts_with("user-agent:")
                .then(|| line[11..].trim().to_owned())
        })
        .unwrap_or_default();
    seen.lock().unwrap().push(format!("{path}|{agent}"));
    const AUDIO: &str = "HTTP/1.1 200 OK\r\nContent-Type: audio/mpeg\r\nConnection: close\r\n\r\n";
    let block = [0x55u8; 1024];
    match mode {
        Mode::Redirect(base) => {
            let text = format!("HTTP/1.1 302 Found\r\nLocation: {base}{path}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            let _ = socket.write_all(text.as_bytes()).await;
        }
        Mode::Status(code) => {
            let text = format!(
                "HTTP/1.1 {code} Nachbau\r\nContent-Length: 0\r\nConnection: close\r\n\r\n"
            );
            let _ = socket.write_all(text.as_bytes()).await;
        }
        Mode::Stall => {
            let _ = socket.write_all(AUDIO.as_bytes()).await;
            let _ = socket.write_all(&block).await;
            open.fetch_add(1, Ordering::SeqCst);
            // Hält die Verbindung, bis der Hörer sie schließt.
            let _ = socket.read(&mut buffer).await;
            open.fetch_sub(1, Ordering::SeqCst);
        }
        Mode::Stream | Mode::CloseAfter(_) => {
            let limit = match mode {
                Mode::CloseAfter(limit) => Some(limit),
                _ => None,
            };
            let started = std::time::Instant::now();
            if socket.write_all(AUDIO.as_bytes()).await.is_err() {
                return;
            }
            open.fetch_add(1, Ordering::SeqCst);
            while limit.is_none_or(|limit| started.elapsed() < limit) {
                if socket.write_all(&block).await.is_err() {
                    break;
                }
                tokio::time::sleep(Duration::from_millis(20)).await;
            }
            open.fetch_sub(1, Ordering::SeqCst);
        }
    }
}

fn config(url: &str, pairs: &[(&str, &str)]) -> Config {
    let mut values: HashMap<String, String> = [
        ("LOADGEN_URL", url),
        ("LOADGEN_STAGES", "4:2"),
        ("LOADGEN_RAMP_PER_SECOND", "1000"),
        ("LOADGEN_RECONNECT_DELAY_MS", "50"),
        ("LOADGEN_CONNECT_TIMEOUT_MS", "2000"),
        ("LOADGEN_STALL_TIMEOUT_MS", "2000"),
        ("LOADGEN_LOST_AFTER_MS", "1000"),
    ]
    .into_iter()
    .map(|(k, v)| (k.to_owned(), v.to_owned()))
    .collect();
    for (key, value) in pairs {
        values.insert((*key).to_owned(), (*value).to_owned());
    }
    Config::from_lookup(|name| values.get(name).cloned()).unwrap()
}

async fn go(config: Config) -> Summary {
    run(config, std::future::pending(), |_, _| {})
        .await
        .unwrap()
}

#[tokio::test]
async fn listeners_follow_the_redirect_and_are_counted_by_server() {
    let edge = Stub::start(Mode::Stream).await;
    let balancer = Stub::start(Mode::Redirect(format!("http://{}", edge.address))).await;

    let summary = go(config(&balancer.url("/visador/mp3?src=test"), &[])).await;

    assert_eq!(summary.listeners_peak, 4, "{summary:?}");
    assert_eq!(summary.listeners_at_end, 4, "{summary:?}");
    assert_eq!(
        (summary.connections, summary.redirects),
        (4, 4),
        "{summary:?}"
    );
    assert_eq!(
        summary.hosts,
        [(edge.host(), 4)].into_iter().collect(),
        "{summary:?}"
    );
    assert_eq!(
        (
            summary.interruptions,
            summary.reconnects,
            summary.moves,
            summary.lost,
            summary.failed_connects
        ),
        (0, 0, 0, 0, 0),
        "{summary:?}"
    );
    assert!(summary.bytes > 4 * 20 * 1024, "{summary:?}");
    assert_eq!(summary.max_gap_ms, 0, "{summary:?}");

    // Jeder Hörer hat einen eigenen Namen; daran erkennt die Statistik ihn nach einem Umzug wieder.
    let mut agents: Vec<String> = edge
        .seen
        .lock()
        .unwrap()
        .iter()
        .map(|line| line.split('|').nth(1).unwrap().to_owned())
        .collect();
    agents.sort();
    assert_eq!(agents.len(), 4);
    assert!(
        agents[0].starts_with("radio-loadgen/") && agents[0].ends_with(" listener-1"),
        "{agents:?}"
    );
    assert!(agents[3].ends_with(" listener-4"), "{agents:?}");
    assert!(edge
        .seen
        .lock()
        .unwrap()
        .iter()
        .all(|line| line.starts_with("/visador/mp3?src=test|")));
}

#[tokio::test]
async fn a_dropped_listener_reconnects_and_lands_on_the_other_server() {
    let leaving = Stub::start(Mode::CloseAfter(Duration::from_millis(600))).await;
    let staying = Stub::start(Mode::Stream).await;
    let balancer = Stub::start(Mode::Redirect(format!("http://{}", leaving.address))).await;
    let switch = {
        let target = format!("http://{}", staying.address);
        let mode = balancer.mode.clone();
        tokio::spawn(async move {
            tokio::time::sleep(Duration::from_millis(300)).await;
            *mode.lock().unwrap() = Mode::Redirect(target);
        })
    };

    let summary = go(config(
        &balancer.url("/visador/mp3"),
        &[("LOADGEN_STAGES", "3:3")],
    ))
    .await;
    switch.await.unwrap();

    assert_eq!(summary.listeners_peak, 3, "{summary:?}");
    assert_eq!(summary.listeners_at_end, 3, "{summary:?}");
    assert_eq!(
        (summary.interruptions, summary.reconnects, summary.moves),
        (3, 3, 3),
        "{summary:?}"
    );
    assert_eq!(
        summary.hosts,
        [(leaving.host(), 3), (staying.host(), 3)]
            .into_iter()
            .collect(),
        "{summary:?}"
    );
    assert_eq!(
        summary.lost, 0,
        "kurze Pausen zählen nicht als verloren: {summary:?}"
    );
    assert!((1..1000).contains(&summary.max_gap_ms), "{summary:?}");
}

#[tokio::test]
async fn a_listener_without_audio_counts_as_lost_once() {
    let down = Stub::start(Mode::Status(503)).await;

    let summary = go(config(
        &down.url("/visador/mp3"),
        &[("LOADGEN_STAGES", "2:3"), ("LOADGEN_LOST_AFTER_MS", "1000")],
    ))
    .await;

    assert_eq!(summary.lost, 2, "{summary:?}");
    assert_eq!(summary.connections, 0, "{summary:?}");
    assert!(summary.failed_connects >= 10, "{summary:?}");
    assert_eq!(summary.listeners_peak, 0, "{summary:?}");
    assert!(
        summary
            .last_error
            .as_deref()
            .unwrap_or_default()
            .contains("503"),
        "{summary:?}"
    );

    // Mit einer längeren Frist (LOADGEN_LOST_AFTER_MS) gilt derselbe Lauf als Pause.
    let patient = go(config(
        &down.url("/visador/mp3"),
        &[
            ("LOADGEN_STAGES", "2:2"),
            ("LOADGEN_LOST_AFTER_MS", "30000"),
        ],
    ))
    .await;
    assert_eq!(patient.lost, 0, "{patient:?}");
}

#[tokio::test]
async fn a_silent_connection_is_given_up_and_replaced() {
    let server = Stub::start(Mode::Stall).await;
    let healing = {
        let mode = server.mode.clone();
        tokio::spawn(async move {
            tokio::time::sleep(Duration::from_millis(300)).await;
            *mode.lock().unwrap() = Mode::Stream;
        })
    };

    let summary = go(config(
        &server.url("/visador/mp3"),
        &[
            ("LOADGEN_STAGES", "2:3"),
            ("LOADGEN_STALL_TIMEOUT_MS", "500"),
            ("LOADGEN_LOST_AFTER_MS", "5000"),
        ],
    ))
    .await;
    healing.await.unwrap();

    assert_eq!(
        (summary.interruptions, summary.reconnects, summary.moves),
        (2, 2, 0),
        "{summary:?}"
    );
    assert_eq!(summary.lost, 0, "{summary:?}");
    assert!((500..1500).contains(&summary.max_gap_ms), "{summary:?}");
    assert_eq!(summary.listeners_at_end, 2, "{summary:?}");
}

#[tokio::test]
async fn listeners_come_and_go_with_the_stages() {
    let server = Stub::start(Mode::Stream).await;
    let seen_open = server.open.clone();
    let watcher = tokio::spawn(async move {
        tokio::time::sleep(Duration::from_millis(700)).await;
        let first = seen_open.load(Ordering::SeqCst);
        tokio::time::sleep(Duration::from_millis(1000)).await;
        (first, seen_open.load(Ordering::SeqCst))
    });

    let summary = go(config(
        &server.url("/visador/mp3"),
        &[("LOADGEN_STAGES", "6:1,2:1")],
    ))
    .await;

    assert_eq!(watcher.await.unwrap(), (6, 2));
    assert_eq!(
        (summary.listeners_peak, summary.listeners_at_end),
        (6, 2),
        "{summary:?}"
    );
    assert_eq!(
        (summary.connections, summary.interruptions, summary.lost),
        (6, 0, 0),
        "{summary:?}"
    );
    assert_eq!(summary.seconds, 2, "{summary:?}");
    tokio::time::sleep(Duration::from_millis(300)).await;
    assert_eq!(
        server.open.load(Ordering::SeqCst),
        0,
        "am Ende sind alle Verbindungen geschlossen"
    );
}

#[tokio::test]
async fn new_listeners_arrive_at_the_configured_pace() {
    let server = Stub::start(Mode::Stream).await;
    let seen_open = server.open.clone();
    let watcher = tokio::spawn(async move {
        tokio::time::sleep(Duration::from_millis(1050)).await;
        seen_open.load(Ordering::SeqCst)
    });

    let summary = go(config(
        &server.url("/visador/mp3"),
        &[("LOADGEN_STAGES", "20:3"), ("LOADGEN_RAMP_PER_SECOND", "5")],
    ))
    .await;

    let after_one_second = watcher.await.unwrap();
    assert!(
        (4..=6).contains(&after_one_second),
        "nach einer Sekunde hören {after_one_second}"
    );
    assert!((13..=15).contains(&summary.listeners_peak), "{summary:?}");
}

#[tokio::test]
async fn too_many_redirects_count_as_failed() {
    let server = Stub::start(Mode::Stream).await;
    server.set(Mode::Redirect(format!("http://{}", server.address)));

    let summary = go(config(
        &server.url("/kreis"),
        &[("LOADGEN_STAGES", "1:1"), ("LOADGEN_MAX_REDIRECTS", "3")],
    ))
    .await;

    assert_eq!(summary.connections, 0, "{summary:?}");
    assert!(summary.failed_connects >= 1, "{summary:?}");
    assert!(
        summary
            .last_error
            .as_deref()
            .unwrap_or_default()
            .contains("LOADGEN_MAX_REDIRECTS"),
        "{summary:?}"
    );
}

#[test]
fn stages_are_read_with_limits() {
    assert_eq!(
        plan::parse("20:30, 300:60 ,0:5").unwrap(),
        vec![
            Stage {
                listeners: 20,
                duration: Duration::from_secs(30)
            },
            Stage {
                listeners: 300,
                duration: Duration::from_secs(60)
            },
            Stage {
                listeners: 0,
                duration: Duration::from_secs(5)
            },
        ]
    );
    let stages = plan::parse("20:30,300:60").unwrap();
    assert_eq!(plan::target(&stages, Duration::from_secs(0)), Some(20));
    assert_eq!(
        plan::target(&stages, Duration::from_millis(29_999)),
        Some(20)
    );
    assert_eq!(plan::target(&stages, Duration::from_secs(30)), Some(300));
    assert_eq!(plan::target(&stages, Duration::from_secs(90)), None);
    assert_eq!(plan::peak(&stages), 300);

    for (text, part) in [
        ("", "LOADGEN_STAGES"),
        ("20", "„20“"),
        ("20:0", "„20:0“"),
        ("20001:5", "20000"),
        ("5:86401", "86400"),
        ("viele:5", "„viele:5“"),
        ("5:5,", "„“"),
    ] {
        let message = plan::parse(text).unwrap_err();
        assert!(message.contains(part), "{text}: {message}");
        assert!(message.contains("Hörer:Sekunden"), "{text}: {message}");
    }
    let too_many = vec!["1:1"; 51].join(",");
    assert!(plan::parse(&too_many).unwrap_err().contains("höchstens 50"));
}

#[test]
fn settings_have_defaults_and_limits() {
    let lookup = |pairs: &'static [(&'static str, &'static str)]| {
        Config::from_lookup(move |name| {
            pairs
                .iter()
                .find(|(key, _)| *key == name)
                .map(|(_, value)| (*value).to_owned())
        })
    };
    let config = lookup(&[("LOADGEN_URL", "https://stream.radio.example/visador/mp3")]).unwrap();
    assert_eq!(
        config.url.as_str(),
        "https://stream.radio.example/visador/mp3"
    );
    assert_eq!(
        config.stages,
        vec![Stage {
            listeners: 10,
            duration: Duration::from_secs(30)
        }]
    );
    assert_eq!(config.ramp_per_second, 20);
    assert_eq!(config.reconnect_delay, Duration::from_millis(500));
    assert_eq!(config.max_redirects, 5);
    assert_eq!(config.connect_timeout, Duration::from_millis(5_000));
    assert_eq!(config.stall_timeout, Duration::from_millis(10_000));
    assert_eq!(config.lost_after, Duration::from_millis(15_000));
    assert_eq!(config.report_interval, Duration::from_secs(5));
    assert_eq!(config.max_lost, 0);
    assert!(config.user_agent.starts_with("radio-loadgen/"));

    let custom = lookup(&[
        ("LOADGEN_URL", "http://balancer:8080/e2e/mp3"),
        ("LOADGEN_STAGES", "3:4"),
        ("LOADGEN_RAMP_PER_SECOND", "7"),
        ("LOADGEN_MAX_LOST", "2"),
        ("LOADGEN_USER_AGENT", "Abnahme"),
        ("LOADGEN_REPORT_SECONDS", "1"),
    ])
    .unwrap();
    assert_eq!((custom.ramp_per_second, custom.max_lost), (7, 2));
    assert_eq!(custom.user_agent, "Abnahme");
    assert_eq!(custom.report_interval, Duration::from_secs(1));

    let missing = lookup(&[]).unwrap_err().to_string();
    assert!(missing.contains("LOADGEN_URL fehlt"), "{missing}");
    for (pairs, part) in [
        (
            &[("LOADGEN_URL", "ftp://stream.radio.example/x")][..],
            "http:// oder https://",
        ),
        (&[("LOADGEN_URL", "kein-link")][..], "LOADGEN_URL"),
        (
            &[
                ("LOADGEN_URL", "http://a.example/x"),
                ("LOADGEN_RAMP_PER_SECOND", "0"),
            ][..],
            "LOADGEN_RAMP_PER_SECOND",
        ),
        (
            &[
                ("LOADGEN_URL", "http://a.example/x"),
                ("LOADGEN_MAX_REDIRECTS", "21"),
            ][..],
            "von 0 bis 20",
        ),
        (
            &[
                ("LOADGEN_URL", "http://a.example/x"),
                ("LOADGEN_STALL_TIMEOUT_MS", "99"),
            ][..],
            "LOADGEN_STALL_TIMEOUT_MS",
        ),
        (
            &[
                ("LOADGEN_URL", "http://a.example/x"),
                ("LOADGEN_USER_AGENT", "zwei\nzeilen"),
            ][..],
            "LOADGEN_USER_AGENT",
        ),
        (
            &[
                ("LOADGEN_URL", "http://a.example/x"),
                ("LOADGEN_STAGES", "x"),
            ][..],
            "Hörer:Sekunden",
        ),
    ] {
        let pairs: Vec<(String, String)> = pairs
            .iter()
            .map(|(k, v)| ((*k).to_owned(), (*v).to_owned()))
            .collect();
        let message = Config::from_lookup(|name| {
            pairs
                .iter()
                .find(|(key, _)| key == name)
                .map(|(_, value)| value.clone())
        })
        .unwrap_err()
        .to_string();
        assert!(message.contains(part), "{message}");
    }
}
