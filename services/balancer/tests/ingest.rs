use balancer::ingest::{serve, IngestSettings, BUSY, PLAIN_NOT_ALLOWED, TOO_MANY, UNKNOWN_HOST};
use balancer::ingest_guard::GuardSettings;
use balancer::refresh::SharedTable;
use balancer::routing::{IngestEntry, RoutingTable};
use std::sync::{Arc, RwLock};
use std::time::Duration;
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::{TcpListener, TcpStream};

/// Gateway mit einem Sender „wismar“, dessen Harbor-Port der übergebene Port ist.
async fn gateway(harbor_port: u16, header_max_bytes: usize) -> std::net::SocketAddr {
    gateway_trusting(harbor_port, header_max_bytes, "127.0.0.0/8").await
}

async fn gateway_trusting(
    harbor_port: u16,
    header_max_bytes: usize,
    trusted: &str,
) -> std::net::SocketAddr {
    gateway_with(
        harbor_port,
        header_max_bytes,
        trusted,
        GuardSettings::default(),
    )
    .await
}

async fn gateway_with(
    harbor_port: u16,
    header_max_bytes: usize,
    trusted: &str,
    guard: GuardSettings,
) -> std::net::SocketAddr {
    gateway_plain(harbor_port, header_max_bytes, trusted, guard, true).await
}

/// Eingang ohne TLS ist der Port 8010; `plain` sagt, ob der Sender ihn erlaubt.
async fn gateway_plain(
    harbor_port: u16,
    header_max_bytes: usize,
    trusted: &str,
    guard: GuardSettings,
    plain: bool,
) -> std::net::SocketAddr {
    let table = RoutingTable {
        version: "v1".into(),
        ingest_domains: vec!["in.radio.example".into(), "in-legacy.radio.example".into()],
        ingest: vec![IngestEntry {
            station: "wismar".into(),
            port: harbor_port,
            plain,
        }],
        ..Default::default()
    };
    let shared: SharedTable = Arc::new(RwLock::new(Some(Arc::new(table))));
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let addr = listener.local_addr().unwrap();
    tokio::spawn(serve(
        listener,
        shared,
        IngestSettings {
            encoder_host: "127.0.0.1".into(),
            header_max_bytes,
            header_timeout: Duration::from_secs(2),
            connect_timeout: Duration::from_secs(2),
            trusted_proxies: balancer::proxy_protocol::Cidr::parse_list(trusted).unwrap(),
            plain_ports: vec![8010],
            refuse_wait: Duration::from_secs(1),
            guard,
        },
    ));
    addr
}

#[tokio::test]
async fn source_without_length_reaches_harbor_unchanged() {
    // Nachgestellter Harbor: antwortet wie Liquidsoap und sammelt alles, was ankommt.
    let harbor = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let harbor_port = harbor.local_addr().unwrap().port();
    let received = tokio::spawn(async move {
        let (mut socket, _) = harbor.accept().await.unwrap();
        let mut all = Vec::new();
        let mut chunk = [0u8; 1024];
        let mut answered = false;
        loop {
            let n = socket.read(&mut chunk).await.unwrap();
            if n == 0 {
                break;
            }
            all.extend_from_slice(&chunk[..n]);
            if !answered && all.windows(4).any(|w| w == b"\r\n\r\n") {
                socket.write_all(b"HTTP/1.0 200 OK\r\n\r\n").await.unwrap();
                answered = true;
            }
        }
        all
    });

    let addr = gateway(harbor_port, 16384).await;
    let mut client = TcpStream::connect(addr).await.unwrap();
    let head = b"PUT /live HTTP/1.1\r\nHost: Wismar.in.radio.example:443\r\nAuthorization: Basic c291cmNlOng=\r\nContent-Type: audio/mpeg\r\nExpect: 100-continue\r\n\r\n";
    client.write_all(head).await.unwrap();
    let mut answer = [0u8; 64];
    let n = client.read(&mut answer).await.unwrap();
    assert!(answer[..n].starts_with(b"HTTP/1.0 200 OK"));
    // Ton ohne Content-Length und ohne Chunked-Kodierung, in mehreren Stücken.
    let audio: Vec<u8> = (0..20_000u32).map(|i| (i % 251) as u8).collect();
    for part in audio.chunks(4096) {
        client.write_all(part).await.unwrap();
    }
    client.shutdown().await.unwrap();

    let all = tokio::time::timeout(Duration::from_secs(5), received)
        .await
        .unwrap()
        .unwrap();
    assert_eq!(&all[..head.len()], head);
    assert_eq!(&all[head.len()..], &audio[..]);
}

#[tokio::test]
async fn unknown_host_is_refused_in_german() {
    let addr = gateway(9, 16384).await;
    let mut client = TcpStream::connect(addr).await.unwrap();
    client
        .write_all(b"SOURCE /live HTTP/1.0\r\nHost: luebeck.in.radio.example\r\n\r\n")
        .await
        .unwrap();
    let mut answer = String::new();
    client.read_to_string(&mut answer).await.unwrap();
    assert!(answer.starts_with("HTTP/1.0 404 Not Found\r\n"), "{answer}");
    assert!(answer.contains(UNKNOWN_HOST));
}

#[tokio::test]
async fn missing_host_and_oversized_head_are_refused() {
    let addr = gateway(9, 1024).await;
    let mut client = TcpStream::connect(addr).await.unwrap();
    client
        .write_all(b"SOURCE /live ICE/1.0\r\nice-name: x\r\n\r\n")
        .await
        .unwrap();
    let mut answer = String::new();
    client.read_to_string(&mut answer).await.unwrap();
    assert!(answer.starts_with("HTTP/1.0 400"), "{answer}");
    assert!(answer.contains("keinen Servernamen"));

    // Kopf ohne Ende über der eingestellten Grenze (hier 1024 statt der Vorgabe 16384).
    let mut client = TcpStream::connect(addr).await.unwrap();
    client.write_all(&vec![b'a'; 1500]).await.unwrap();
    let mut answer = String::new();
    client.read_to_string(&mut answer).await.unwrap();
    assert!(answer.starts_with("HTTP/1.0 400"), "{answer}");
    assert!(answer.contains("unvollständig oder zu groß"));
}

#[tokio::test]
async fn encoder_down_is_503() {
    // Port 9 ohne Dienst: der Encoder ist nicht erreichbar.
    let addr = gateway(9, 16384).await;
    let mut client = TcpStream::connect(addr).await.unwrap();
    client
        .write_all(b"PUT /live HTTP/1.1\r\nHost: wismar.in-legacy.radio.example\r\n\r\n")
        .await
        .unwrap();
    let mut answer = String::new();
    client.read_to_string(&mut answer).await.unwrap();
    assert!(answer.starts_with("HTTP/1.0 503"), "{answer}");
}

/// PROXY-Protokoll Version 2 für eine IPv4-Verbindung von 203.0.113.7:5000.
fn proxy_header() -> Vec<u8> {
    let mut header = b"\r\n\r\n\0\r\nQUIT\n".to_vec();
    header.extend_from_slice(&[0x21, 0x11, 0x00, 0x0C]);
    header.extend_from_slice(&[203, 0, 113, 7, 10, 0, 0, 1, 0x13, 0x88, 0x1F, 0x90]);
    header
}

const REQUEST: &[u8] = b"PUT /live HTTP/1.1\r\nHost: wismar.in.radio.example\r\n\r\n";

/// PROXY-Kopf wie von Traefik, mit dem Port, auf dem die Verbindung bei Traefik ankam.
fn proxy_header_to(entry_port: u16) -> Vec<u8> {
    let mut header = b"\r\n\r\n\0\r\nQUIT\n".to_vec();
    header.extend_from_slice(&[0x21, 0x11, 0x00, 0x0C]);
    header.extend_from_slice(&[203, 0, 113, 7, 10, 0, 0, 1, 0x13, 0x88]);
    header.extend_from_slice(&entry_port.to_be_bytes());
    header
}

/// Schickt eine Zuspielung über den Eingang `entry_port` (ohne Kopf: direkt) und liefert, was das Gateway antwortet
/// und ob der Harbor die Anfrage bekam.
async fn ingest_via(entry_port: Option<u16>, plain_allowed: bool) -> (String, bool) {
    let harbor = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let harbor_port = harbor.local_addr().unwrap().port();
    let reached = tokio::spawn(async move {
        match tokio::time::timeout(Duration::from_millis(700), harbor.accept()).await {
            Ok(Ok((mut socket, _))) => {
                let mut all = Vec::new();
                let _ =
                    tokio::time::timeout(Duration::from_millis(500), socket.read_to_end(&mut all))
                        .await;
                all.ends_with(REQUEST)
            }
            _ => false,
        }
    });
    let addr = gateway_plain(
        harbor_port,
        16384,
        "127.0.0.0/8",
        GuardSettings::default(),
        plain_allowed,
    )
    .await;
    let mut client = TcpStream::connect(addr).await.unwrap();
    let mut data = entry_port.map(proxy_header_to).unwrap_or_default();
    data.extend_from_slice(REQUEST);
    client.write_all(&data).await.unwrap();
    client.shutdown().await.unwrap();
    let mut answer = String::new();
    let _ = tokio::time::timeout(Duration::from_secs(2), client.read_to_string(&mut answer)).await;
    (answer, reached.await.unwrap())
}

/// Ohne TLS geht das Quellpasswort lesbar übers Netz. Der Eingang ohne TLS gilt deshalb nur für Sender, die ihn
/// ausdrücklich erlauben (Issue 57).
#[tokio::test]
async fn plain_entry_needs_the_permission_of_the_station() {
    let (answer, reached) = ingest_via(Some(8010), false).await;
    assert!(answer.starts_with("HTTP/1.0 403 Forbidden"), "{answer}");
    assert!(answer.contains(PLAIN_NOT_ALLOWED), "{answer}");
    assert!(
        PLAIN_NOT_ALLOWED.contains("TLS")
            && PLAIN_NOT_ALLOWED.contains("Zuspielung ohne TLS erlauben")
    );
    assert!(!reached, "Der Encoder bekommt die Anfrage nicht.");

    let (_, reached) = ingest_via(Some(8010), true).await;
    assert!(reached, "Mit Erlaubnis geht die Zuspielung ohne TLS durch.");
}

#[tokio::test]
async fn tls_entry_and_direct_connections_do_not_need_the_permission() {
    let (answer, reached) = ingest_via(Some(443), false).await;
    assert!(reached, "{answer}");
    let (answer, reached) = ingest_via(None, false).await;
    assert!(reached, "{answer}");
}

#[tokio::test]
async fn proxy_header_of_a_trusted_proxy_is_removed() {
    let harbor = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let harbor_port = harbor.local_addr().unwrap().port();
    let received = tokio::spawn(async move {
        let (mut socket, _) = harbor.accept().await.unwrap();
        let mut all = Vec::new();
        socket.read_to_end(&mut all).await.unwrap();
        all
    });
    let addr = gateway(harbor_port, 16384).await;
    let mut client = TcpStream::connect(addr).await.unwrap();
    let mut first = proxy_header();
    first.extend_from_slice(&REQUEST[..10]);
    client.write_all(&first).await.unwrap();
    client.write_all(&REQUEST[10..]).await.unwrap();
    client.shutdown().await.unwrap();
    let all = tokio::time::timeout(Duration::from_secs(5), received)
        .await
        .unwrap()
        .unwrap();
    assert_eq!(all, REQUEST);
}

#[tokio::test]
async fn proxy_header_from_others_is_refused() {
    let addr = gateway_trusting(1, 16384, "10.0.0.0/8").await;
    let mut client = TcpStream::connect(addr).await.unwrap();
    let mut data = proxy_header();
    data.extend_from_slice(REQUEST);
    client.write_all(&data).await.unwrap();
    let mut answer = Vec::new();
    client.read_to_end(&mut answer).await.unwrap();
    assert!(
        answer.starts_with(b"HTTP/1.0 400"),
        "{}",
        String::from_utf8_lossy(&answer)
    );
}

/// Harbor, der jede Verbindung annimmt und offen hält, ohne zu antworten.
async fn silent_harbor() -> u16 {
    let harbor = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let port = harbor.local_addr().unwrap().port();
    tokio::spawn(async move {
        let mut held = Vec::new();
        while let Ok((socket, _)) = harbor.accept().await {
            held.push(socket);
        }
    });
    port
}

async fn answer_of(addr: std::net::SocketAddr) -> String {
    let mut client = TcpStream::connect(addr).await.unwrap();
    client.write_all(REQUEST).await.unwrap();
    let mut answer = String::new();
    tokio::time::timeout(Duration::from_secs(3), client.read_to_string(&mut answer))
        .await
        .unwrap()
        .unwrap();
    answer
}

#[tokio::test]
async fn connections_per_sender_are_limited() {
    let port = silent_harbor().await;
    let guard = GuardSettings {
        max_per_sender: 2,
        ..GuardSettings::default()
    };
    let addr = gateway_with(port, 16384, "127.0.0.0/8", guard).await;
    let mut open = Vec::new();
    for _ in 0..2 {
        let mut client = TcpStream::connect(addr).await.unwrap();
        client.write_all(REQUEST).await.unwrap();
        open.push(client);
    }
    tokio::time::sleep(Duration::from_millis(300)).await;
    let answer = answer_of(addr).await;
    assert!(answer.starts_with("HTTP/1.0 429"), "{answer}");
    assert!(answer.contains(TOO_MANY));
    // Schließt eine Verbindung, ist wieder Platz.
    drop(open.pop());
    tokio::time::sleep(Duration::from_millis(300)).await;
    let mut client = TcpStream::connect(addr).await.unwrap();
    client.write_all(REQUEST).await.unwrap();
    let mut first = [0u8; 16];
    assert!(
        tokio::time::timeout(Duration::from_millis(400), client.read(&mut first))
            .await
            .is_err(),
        "Verbindung sollte angenommen sein und auf den Encoder warten"
    );
}

#[tokio::test]
async fn total_connections_are_limited() {
    let port = silent_harbor().await;
    let guard = GuardSettings {
        max_connections: 1,
        ..GuardSettings::default()
    };
    let addr = gateway_with(port, 16384, "127.0.0.0/8", guard).await;
    let mut held = TcpStream::connect(addr).await.unwrap();
    held.write_all(REQUEST).await.unwrap();
    tokio::time::sleep(Duration::from_millis(300)).await;
    let answer = answer_of(addr).await;
    assert!(answer.starts_with("HTTP/1.0 503"), "{answer}");
    assert!(answer.contains(BUSY));
}

#[tokio::test]
async fn rejected_logins_block_the_sender() {
    // Harbor lehnt jede Anmeldung ab, wie Liquidsoap bei falschem Passwort.
    let harbor = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let port = harbor.local_addr().unwrap().port();
    tokio::spawn(async move {
        while let Ok((mut socket, _)) = harbor.accept().await {
            tokio::spawn(async move {
                let mut buffer = [0u8; 1024];
                let _ = socket.read(&mut buffer).await;
                let _ = socket.write_all(b"HTTP/1.0 401 Unauthorized\r\n\r\n").await;
            });
        }
    });
    let guard = GuardSettings {
        fail_limit: 2,
        ..GuardSettings::default()
    };
    let addr = gateway_with(port, 16384, "127.0.0.0/8", guard).await;
    for _ in 0..2 {
        let answer = answer_of(addr).await;
        assert!(answer.starts_with("HTTP/1.0 401"), "{answer}");
    }
    let answer = answer_of(addr).await;
    assert!(answer.starts_with("HTTP/1.0 429"), "{answer}");
    assert!(answer.contains("gesperrt"), "{answer}");
}

#[tokio::test]
async fn limit_zero_keeps_accepting_after_rejections() {
    let harbor = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let port = harbor.local_addr().unwrap().port();
    tokio::spawn(async move {
        while let Ok((mut socket, _)) = harbor.accept().await {
            tokio::spawn(async move {
                let mut buffer = [0u8; 1024];
                let _ = socket.read(&mut buffer).await;
                let _ = socket.write_all(b"HTTP/1.0 401 Unauthorized\r\n\r\n").await;
            });
        }
    });
    let guard = GuardSettings {
        fail_limit: 0,
        ..GuardSettings::default()
    };
    let addr = gateway_with(port, 16384, "127.0.0.0/8", guard).await;
    for _ in 0..5 {
        let answer = answer_of(addr).await;
        assert!(answer.starts_with("HTTP/1.0 401"), "{answer}");
    }
}

/// Kopf wie von Traefik mit einer Absender-Adresse nach Wahl, IPv4 oder IPv6.
fn proxy_header_from(source: std::net::IpAddr) -> Vec<u8> {
    let mut header = b"\r\n\r\n\0\r\nQUIT\n".to_vec();
    match source {
        std::net::IpAddr::V4(ip) => {
            header.extend_from_slice(&[0x21, 0x11, 0x00, 0x0C]);
            header.extend_from_slice(&ip.octets());
            header.extend_from_slice(&[10, 0, 0, 1]);
        }
        std::net::IpAddr::V6(ip) => {
            header.extend_from_slice(&[0x21, 0x21, 0x00, 0x24]);
            header.extend_from_slice(&ip.octets());
            header.extend_from_slice(&std::net::Ipv6Addr::LOCALHOST.octets());
        }
    }
    header.extend_from_slice(&[0x13, 0x88, 0x1F, 0x90]);
    header
}

/// Öffnet Verbindungen, die nach dem Kopf von Traefik nichts mehr schicken.
async fn silent_connections(
    addr: std::net::SocketAddr,
    senders: impl IntoIterator<Item = std::net::IpAddr>,
) -> Vec<TcpStream> {
    let mut open = Vec::new();
    for sender in senders {
        let mut client = TcpStream::connect(addr).await.unwrap();
        client.write_all(&proxy_header_from(sender)).await.unwrap();
        open.push(client);
    }
    tokio::time::sleep(Duration::from_millis(300)).await;
    open
}

/// Schickt eine vollständige Anfrage für den Absender; `None` heißt angenommen und an den Encoder weitergegeben.
async fn answer_for(addr: std::net::SocketAddr, sender: std::net::IpAddr) -> Option<String> {
    let mut client = TcpStream::connect(addr).await.unwrap();
    client.write_all(&proxy_header_from(sender)).await.unwrap();
    client.write_all(REQUEST).await.unwrap();
    let mut answer = String::new();
    tokio::time::timeout(
        Duration::from_millis(600),
        client.read_to_string(&mut answer),
    )
    .await
    .ok()
    .map(|r| {
        r.unwrap();
        answer
    })
}

/// Wer Verbindungen öffnet und nichts schickt, belegt höchstens seine eigenen Plätze (Issue 211).
#[tokio::test]
async fn silent_connections_of_one_sender_leave_room_for_others() {
    let port = silent_harbor().await;
    let guard = GuardSettings {
        max_connections: 20,
        max_per_sender: 3,
        ..GuardSettings::default()
    };
    let addr = gateway_with(port, 16384, "127.0.0.0/8", guard).await;
    let flood = "203.0.113.7".parse().unwrap();
    let _held = silent_connections(addr, std::iter::repeat_n(flood, 40)).await;

    let other = "198.51.100.9".parse().unwrap();
    assert_eq!(
        answer_for(addr, other).await,
        None,
        "Ein anderer Sender muss sich verbinden können."
    );
    let answer = answer_for(addr, flood)
        .await
        .expect("Antwort für den Absender über der Grenze");
    assert!(answer.starts_with("HTTP/1.0 429"), "{answer}");
    assert!(answer.contains(TOO_MANY), "{answer}");
}

/// Ein Anschluss bekommt bei IPv6 ein ganzes Netz; es zählt als ein Absender.
#[tokio::test]
async fn an_ipv6_network_counts_as_one_sender() {
    let port = silent_harbor().await;
    let guard = GuardSettings {
        max_connections: 20,
        max_per_sender: 3,
        ..GuardSettings::default()
    };
    let addr = gateway_with(port, 16384, "127.0.0.0/8", guard).await;
    let network = (1..=3u16).map(|i| format!("2001:db8:0:7:{i}::1").parse().unwrap());
    let _held = silent_connections(addr, network).await;
    let same = answer_for(addr, "2001:db8:0:7:ffff::1".parse().unwrap()).await;
    assert!(
        same.is_some_and(|a| a.starts_with("HTTP/1.0 429")),
        "gleiches /64"
    );
    assert_eq!(
        answer_for(addr, "2001:db8:0:8::1".parse().unwrap()).await,
        None,
        "anderes /64"
    );
}
