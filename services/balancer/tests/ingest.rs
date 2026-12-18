use balancer::ingest::{serve, IngestSettings, UNKNOWN_HOST};
use balancer::refresh::SharedTable;
use balancer::routing::{IngestEntry, RoutingTable};
use std::sync::{Arc, RwLock};
use std::time::Duration;
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::{TcpListener, TcpStream};

/// Gateway mit einem Sender „wismar“, dessen Harbor-Port der übergebene Port ist.
async fn gateway(harbor_port: u16, header_max_bytes: usize) -> std::net::SocketAddr {
    let table = RoutingTable {
        version: "v1".into(),
        ingest_domains: vec!["in.radio.example".into(), "in-legacy.radio.example".into()],
        ingest: vec![IngestEntry {
            station: "wismar".into(),
            port: harbor_port,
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
