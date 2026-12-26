//! Der Lastgenerator als Zuschauer über HLS, gegen einen Nachbau von Verteiler und Edge-Server: Hauptliste, Medienliste
//! mit wanderndem Fenster, Segmente.

use loadgen::config::Config;
use loadgen::run::{run, Summary};
use std::collections::HashMap;
use std::net::SocketAddr;
use std::sync::atomic::{AtomicBool, AtomicU32, Ordering};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::{TcpListener, TcpStream};

/// Länge eines Segments im Nachbau und Zahl der Segmente im Fenster.
const SEGMENT: Duration = Duration::from_millis(200);
const WINDOW: u64 = 6;
const SEGMENT_BYTES: usize = 3000;

/// Nachbau des Verteilers: vergibt je Abruf der Hauptliste eine Sitzung und schreibt Listen wie der echte.
struct Origin {
    address: SocketAddr,
    /// Adressen der Server, die Segmente liefern, im Wechsel je Sitzung; leer heißt: der Verteiler selbst.
    edges: Arc<Mutex<Vec<String>>>,
    /// Zeilen „Pfad mit Abfrage|User-Agent“ jeder Anfrage.
    seen: Arc<Mutex<Vec<String>>>,
    /// Steht das Fenster still?
    frozen: Arc<AtomicBool>,
    /// Antwortet die Hauptliste mit 404?
    offline: Arc<AtomicBool>,
}

impl Origin {
    async fn start() -> Self {
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let origin = Self {
            address: listener.local_addr().unwrap(),
            edges: Arc::new(Mutex::new(Vec::new())),
            seen: Arc::new(Mutex::new(Vec::new())),
            frozen: Arc::new(AtomicBool::new(false)),
            offline: Arc::new(AtomicBool::new(false)),
        };
        let (edges, seen, frozen, offline) = (
            origin.edges.clone(),
            origin.seen.clone(),
            origin.frozen.clone(),
            origin.offline.clone(),
        );
        let address = origin.address;
        let sessions = Arc::new(AtomicU32::new(0));
        let started = Instant::now();
        let stopped_at = Arc::new(Mutex::new(None::<u64>));
        tokio::spawn(async move {
            while let Ok((socket, _)) = listener.accept().await {
                let (edges, seen, sessions, stopped_at) = (
                    edges.clone(),
                    seen.clone(),
                    sessions.clone(),
                    stopped_at.clone(),
                );
                let (frozen, offline) = (
                    frozen.load(Ordering::SeqCst),
                    offline.load(Ordering::SeqCst),
                );
                tokio::spawn(async move {
                    let newest = {
                        let now =
                            (started.elapsed().as_millis() / SEGMENT.as_millis()) as u64 + WINDOW;
                        let mut stopped = stopped_at.lock().unwrap();
                        if frozen {
                            *stopped.get_or_insert(now)
                        } else {
                            *stopped = None;
                            now
                        }
                    };
                    serve(socket, address, edges, seen, sessions, newest, offline).await;
                });
            }
        });
        origin
    }

    fn url(&self) -> String {
        format!("http://{}/video/live.m3u8?src=loadgen", self.address)
    }

    fn host(&self) -> String {
        self.address.to_string()
    }

    fn requests(&self, part: &str) -> Vec<String> {
        self.seen
            .lock()
            .unwrap()
            .iter()
            .filter(|line| line.contains(part))
            .cloned()
            .collect()
    }
}

async fn head_of(socket: &mut TcpStream) -> Option<(String, String)> {
    let mut head = Vec::new();
    let mut buffer = [0u8; 1024];
    while !head.windows(4).any(|w| w == b"\r\n\r\n") {
        match socket.read(&mut buffer).await {
            Ok(0) | Err(_) => return None,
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
    Some((path, agent))
}

async fn reply(socket: &mut TcpStream, status: &str, kind: &str, body: &[u8]) {
    let head = format!(
        "HTTP/1.1 {status}\r\nContent-Type: {kind}\r\nContent-Length: {}\r\nConnection: close\r\n\r\n",
        body.len()
    );
    let _ = socket.write_all(head.as_bytes()).await;
    let _ = socket.write_all(body).await;
}

async fn serve(
    mut socket: TcpStream,
    address: SocketAddr,
    edges: Arc<Mutex<Vec<String>>>,
    seen: Arc<Mutex<Vec<String>>>,
    sessions: Arc<AtomicU32>,
    newest: u64,
    offline: bool,
) {
    let Some((path, agent)) = head_of(&mut socket).await else {
        return;
    };
    seen.lock().unwrap().push(format!("{path}|{agent}"));
    let (file, query) = path.split_once('?').unwrap_or((&path, ""));
    if file == "/video/live.m3u8" {
        if offline {
            let text = "Der Sender überträgt gerade kein Bild. Versuch es später noch einmal.\n";
            return reply(
                &mut socket,
                "404 Not Found",
                "text/plain; charset=utf-8",
                text.as_bytes(),
            )
            .await;
        }
        let session = sessions.fetch_add(1, Ordering::SeqCst) + 1;
        let text = format!(
            "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-STREAM-INF:BANDWIDTH=3300000,RESOLUTION=1280x720\n720p.m3u8?session=s{session}&{query}\n\
             #EXT-X-STREAM-INF:BANDWIDTH=1400000,RESOLUTION=854x480\n480p.m3u8?session=s{session}&{query}\n"
        );
        return reply(
            &mut socket,
            "200 OK",
            "application/vnd.apple.mpegurl",
            text.as_bytes(),
        )
        .await;
    }
    if let Some(variant) = file
        .strip_prefix("/video/")
        .and_then(|name| name.strip_suffix(".m3u8"))
    {
        let session = query
            .split('&')
            .find_map(|pair| pair.strip_prefix("session=s"))
            .and_then(|n| n.parse::<usize>().ok())
            .unwrap_or(0);
        let base = {
            let edges = edges.lock().unwrap();
            if edges.is_empty() {
                address.to_string()
            } else {
                edges[session % edges.len()].clone()
            }
        };
        let mut text = format!(
            "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:1\n#EXT-X-MEDIA-SEQUENCE:{}\n",
            newest + 1 - WINDOW
        );
        for n in newest + 1 - WINDOW..=newest {
            text.push_str(&format!(
                "#EXTINF:0.200,\nhttp://{base}/video/demo/{variant}/{n}.ts?session=s{session}&expires=1&signature=x\n"
            ));
        }
        return reply(
            &mut socket,
            "200 OK",
            "application/vnd.apple.mpegurl",
            text.as_bytes(),
        )
        .await;
    }
    if file.ends_with(".ts") {
        return reply(
            &mut socket,
            "200 OK",
            "video/mp2t",
            &[0x47u8; SEGMENT_BYTES],
        )
        .await;
    }
    reply(&mut socket, "404 Not Found", "text/plain", b"unbekannt\n").await;
}

/// Ein Server, der nur Segmente liefert, wie ein Edge-Server.
async fn edge() -> (String, Arc<Mutex<Vec<String>>>) {
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let host = listener.local_addr().unwrap().to_string();
    let seen = Arc::new(Mutex::new(Vec::new()));
    let log = seen.clone();
    tokio::spawn(async move {
        while let Ok((mut socket, _)) = listener.accept().await {
            let log = log.clone();
            tokio::spawn(async move {
                let Some((path, agent)) = head_of(&mut socket).await else {
                    return;
                };
                log.lock().unwrap().push(format!("{path}|{agent}"));
                reply(
                    &mut socket,
                    "200 OK",
                    "video/mp2t",
                    &[0x47u8; SEGMENT_BYTES],
                )
                .await;
            });
        }
    });
    (host, seen)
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
        ("LOADGEN_HLS_POLL_MS", "50"),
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

/// Je Sitzung die abgerufenen Segmentnummern in der Reihenfolge der Abrufe.
fn segments_by_session(lines: &[String]) -> HashMap<String, Vec<u64>> {
    let mut map: HashMap<String, Vec<u64>> = HashMap::new();
    for line in lines {
        let path = line.split('|').next().unwrap_or("");
        let (file, query) = path.split_once('?').unwrap_or((path, ""));
        let Some(number) = file
            .rsplit('/')
            .next()
            .and_then(|name| name.strip_suffix(".ts"))
            .and_then(|n| n.parse::<u64>().ok())
        else {
            continue;
        };
        let session = query
            .split('&')
            .find_map(|pair| pair.strip_prefix("session="))
            .unwrap_or("")
            .to_owned();
        map.entry(session).or_default().push(number);
    }
    map
}

#[tokio::test]
async fn viewers_keep_one_session_and_fetch_each_segment_once() {
    let origin = Origin::start().await;
    let summary = go(config(
        &origin.url(),
        &[("LOADGEN_HLS_START_SEGMENTS", "2")],
    ))
    .await;

    assert_eq!(summary.listeners_peak, 4, "{summary:?}");
    assert_eq!(summary.connections, 4, "{summary:?}");
    assert_eq!(summary.interruptions, 0, "{summary:?}");
    assert_eq!(summary.failed_connects, 0, "{summary:?}");
    assert_eq!(summary.lost, 0, "{summary:?}");
    assert_eq!(summary.hosts.get(&origin.host()), Some(&4), "{summary:?}");

    // Jeder Zuschauer ruft die Hauptliste einmal ab und trägt den Parameter src weiter.
    let masters = origin.requests("/video/live.m3u8");
    assert_eq!(masters.len(), 4, "{masters:?}");
    assert!(
        masters.iter().all(|line| line.contains("src=loadgen")),
        "{masters:?}"
    );
    let agents: std::collections::BTreeSet<_> = masters
        .iter()
        .map(|line| line.split('|').nth(1).unwrap_or("").to_owned())
        .collect();
    assert_eq!(
        agents.len(),
        4,
        "jeder Zuschauer hat seinen eigenen User-Agent: {agents:?}"
    );

    // Die Zuschauer verteilen sich auf die Qualitäten.
    assert!(!origin.requests("/video/720p.m3u8").is_empty());
    assert!(!origin.requests("/video/480p.m3u8").is_empty());

    // Je Sitzung: Start mit den letzten zwei Segmenten, danach jedes neue genau einmal und ohne Lücke.
    let sessions = segments_by_session(&origin.requests(".ts?"));
    assert_eq!(sessions.len(), 4, "{sessions:?}");
    let mut fetched = 0;
    for (session, numbers) in &sessions {
        assert!(numbers.len() >= 6, "{session}: {numbers:?}");
        assert!(
            numbers.windows(2).all(|pair| pair[1] == pair[0] + 1),
            "{session}: {numbers:?}"
        );
        assert!(
            numbers[0] >= WINDOW - 1,
            "{session} beginnt am Ende des Fensters: {numbers:?}"
        );
        fetched += numbers.len();
    }
    assert_eq!(
        summary.bytes,
        (fetched * SEGMENT_BYTES) as u64,
        "{summary:?}"
    );
}

#[tokio::test]
async fn a_station_without_picture_counts_as_failed_and_lost() {
    let origin = Origin::start().await;
    origin.offline.store(true, Ordering::SeqCst);
    let summary = go(config(
        &origin.url(),
        &[
            ("LOADGEN_STAGES", "2:2"),
            ("LOADGEN_RECONNECT_DELAY_MS", "200"),
        ],
    ))
    .await;

    assert_eq!(summary.connections, 0, "{summary:?}");
    assert!(summary.failed_connects >= 4, "{summary:?}");
    assert_eq!(summary.lost, 2, "{summary:?}");
    assert_eq!(summary.listeners_peak, 0, "{summary:?}");
    let reason = summary.last_error.unwrap_or_default();
    assert!(reason.contains("404"), "{reason}");
    assert!(origin.requests(".ts?").is_empty());
}

#[tokio::test]
async fn a_list_that_stands_still_is_given_up_and_fetched_anew() {
    let origin = Origin::start().await;
    let frozen = origin.frozen.clone();
    tokio::spawn(async move {
        tokio::time::sleep(Duration::from_millis(600)).await;
        frozen.store(true, Ordering::SeqCst);
    });
    let summary = go(config(
        &origin.url(),
        &[
            ("LOADGEN_STAGES", "1:3"),
            ("LOADGEN_STALL_TIMEOUT_MS", "500"),
            ("LOADGEN_LOST_AFTER_MS", "60000"),
        ],
    ))
    .await;

    assert!(summary.interruptions >= 1, "{summary:?}");
    assert!(summary.reconnects >= 1, "{summary:?}");
    assert_eq!(summary.connections, summary.reconnects + 1, "{summary:?}");
    assert!(origin.requests("/video/live.m3u8").len() >= 2);
    assert_eq!(summary.lost, 0, "{summary:?}");
}

#[tokio::test]
async fn segments_from_edge_servers_are_counted_by_server() {
    let origin = Origin::start().await;
    let (first, first_seen) = edge().await;
    let (second, second_seen) = edge().await;
    *origin.edges.lock().unwrap() = vec![first.clone(), second.clone()];
    let summary = go(config(&origin.url(), &[])).await;

    assert_eq!(summary.connections, 4, "{summary:?}");
    assert_eq!(summary.hosts.get(&first), Some(&2), "{summary:?}");
    assert_eq!(summary.hosts.get(&second), Some(&2), "{summary:?}");
    assert_eq!(summary.hosts.get(&origin.host()), None, "{summary:?}");
    assert_eq!(summary.moves, 0, "{summary:?}");
    assert!(
        origin.requests(".ts?").is_empty(),
        "Segmente kommen von den Edge-Servern"
    );
    assert!(!first_seen.lock().unwrap().is_empty());
    assert!(!second_seen.lock().unwrap().is_empty());
    assert!(first_seen
        .lock()
        .unwrap()
        .iter()
        .all(|line| line.contains("radio-loadgen/")));
}

#[tokio::test]
async fn a_viewer_whose_segments_move_to_another_server_counts_a_move() {
    let origin = Origin::start().await;
    let (first, _) = edge().await;
    let (second, _) = edge().await;
    *origin.edges.lock().unwrap() = vec![first.clone()];
    let edges = origin.edges.clone();
    let next = second.clone();
    tokio::spawn(async move {
        tokio::time::sleep(Duration::from_millis(800)).await;
        *edges.lock().unwrap() = vec![next];
    });
    let summary = go(config(&origin.url(), &[("LOADGEN_STAGES", "1:2")])).await;

    assert_eq!(summary.connections, 1, "{summary:?}");
    assert_eq!(summary.moves, 1, "{summary:?}");
    assert_eq!(summary.interruptions, 0, "{summary:?}");
    assert_eq!(summary.hosts.get(&first), Some(&1), "{summary:?}");
    assert_eq!(summary.hosts.get(&second), Some(&1), "{summary:?}");
}

#[test]
fn hls_follows_the_address_and_has_its_own_settings() {
    let lookup = |pairs: &'static [(&'static str, &'static str)]| {
        Config::from_lookup(move |name| {
            pairs
                .iter()
                .find(|(key, _)| *key == name)
                .map(|(_, value)| (*value).to_owned())
        })
    };
    let stream = lookup(&[("LOADGEN_URL", "https://stream.radio.example/visador/mp3")]).unwrap();
    assert!(!stream.hls);
    let video = lookup(&[(
        "LOADGEN_URL",
        "https://visador.out.radio.example/video/live.m3u8?src=app",
    )])
    .unwrap();
    assert!(video.hls);
    assert_eq!(video.hls_poll, Duration::from_millis(2000));
    assert_eq!(video.hls_start_segments, 3);
    let audio = lookup(&[(
        "LOADGEN_URL",
        "https://visador.out.radio.example/hls/live.M3U8",
    )])
    .unwrap();
    assert!(audio.hls);

    for (pairs, part) in [
        (&[("LOADGEN_URL", "http://x.example/live.m3u8"), ("LOADGEN_HLS_POLL_MS", "49")][..], "LOADGEN_HLS_POLL_MS muss eine ganze Zahl von 50 bis 60000 sein (Millisekunden), etwa 2000, ist aber „49“."),
        (&[("LOADGEN_URL", "http://x.example/live.m3u8"), ("LOADGEN_HLS_POLL_MS", "oft")][..], "„oft“"),
        (&[("LOADGEN_URL", "http://x.example/live.m3u8"), ("LOADGEN_HLS_START_SEGMENTS", "0")][..], "LOADGEN_HLS_START_SEGMENTS muss eine ganze Zahl von 1 bis 20 sein (Segmente), etwa 3, ist aber „0“."),
        (&[("LOADGEN_URL", "http://x.example/live.m3u8"), ("LOADGEN_HLS_START_SEGMENTS", "21")][..], "1 bis 20"),
    ] {
        let pairs: Vec<(String, String)> = pairs.iter().map(|(k, v)| ((*k).to_owned(), (*v).to_owned())).collect();
        let error = Config::from_lookup(|name| pairs.iter().find(|(key, _)| key == name).map(|(_, value)| value.clone())).unwrap_err();
        assert!(error.to_string().contains(part), "{error}");
    }
}
