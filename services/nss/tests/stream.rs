//! Messdienst von außen: Raten aus Zählern, Hörer aus Icecast, Strom über gRPC.

use nss::counters::{parse_net_dev, rate_bps, CounterSource, Counters};
use nss::listeners::{mount_listeners, sum_listeners, IcecastStatus, ListenerSource};
use nss::sampler::{self, Sample};
use nss::service::{serve, StatsService};
use nss_proto::node_stats_service_client::NodeStatsServiceClient;
use nss_proto::LiveNodeStatsRequest;
use serde_json::json;
use std::net::SocketAddr;
use std::time::{Duration, Instant};
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::TcpListener;
use tokio::sync::{oneshot, watch};

const NET_DEV: &str = "Inter-|   Receive                                                |  Transmit
 face |bytes    packets errs drop fifo frame compressed multicast|bytes    packets errs drop fifo colls carrier compressed
    lo:  123456     100    0    0    0     0          0         0   123456     100    0    0    0     0       0          0
  eth0: 9876543210  5000    0    0    0     0          0         0 1234567890  4000    0    0    0     0       0          0
enp7s0:1000 1 0 0 0 0 0 0 2000 2 0 0 0 0 0 0
";

#[test]
fn counters_come_from_the_named_interface() {
    assert_eq!(
        parse_net_dev(NET_DEV, "eth0"),
        Some(Counters {
            rx_bytes: 9_876_543_210,
            tx_bytes: 1_234_567_890
        })
    );
    // Ohne Leerzeichen nach dem Doppelpunkt, wie der Kernel bei langen Zahlen schreibt.
    assert_eq!(
        parse_net_dev(NET_DEV, "enp7s0"),
        Some(Counters {
            rx_bytes: 1_000,
            tx_bytes: 2_000
        })
    );
    assert_eq!(parse_net_dev(NET_DEV, "eth1"), None);
    assert_eq!(parse_net_dev("eth0: kaputt", "eth0"), None);
}

#[test]
fn counter_rate_handles_wraparound() {
    // Normalfall: 250.000 Byte in 2 s sind 1 Mbit/s; auch mit anderem Abstand.
    assert_eq!(rate_bps(1_000, 251_000, Duration::from_secs(2)), 1_000_000);
    assert_eq!(rate_bps(0, 25_000, Duration::from_millis(200)), 1_000_000);
    // Zähler mit 32 Bit läuft über: 1.000 Byte vor dem Überlauf, 500 danach.
    assert_eq!(
        rate_bps(u64::from(u32::MAX) - 999, 500, Duration::from_secs(1)),
        1_500 * 8
    );
    // Große Zähler fallen nur zurück, wenn die Karte neu zählt: Es gilt der neue Stand.
    assert_eq!(
        rate_bps(50_000_000_000, 2_000, Duration::from_secs(1)),
        16_000
    );
    // Ohne Zeit dazwischen gibt es keine Rate.
    assert_eq!(rate_bps(0, 1_000, Duration::ZERO), 0);
}

#[test]
fn listeners_sum_all_mounts() {
    let many = json!({"icestats": {"source": [{"listeners": 3, "listenurl": "a"}, {"listeners": 4}, {"listenurl": "ohne Zahl"}]}});
    assert_eq!(sum_listeners(&many), 7);
    let one = json!({"icestats": {"source": {"listeners": 12}}});
    assert_eq!(sum_listeners(&one), 12);
    assert_eq!(sum_listeners(&json!({"icestats": {"host": "edge"}})), 0);
    assert_eq!(sum_listeners(&json!("kaputt")), 0);
}

struct Rising {
    step: u64,
    current: Counters,
}

impl CounterSource for Rising {
    fn read(&mut self) -> Option<Counters> {
        self.current.tx_bytes += self.step;
        self.current.rx_bytes += self.step / 10;
        Some(self.current)
    }
}

struct Fixed(u32);

impl ListenerSource for Fixed {
    async fn listeners(&mut self) -> u32 {
        self.0
    }

    fn mounts(&self) -> Vec<(String, u32)> {
        vec![("/visador/mp3".to_owned(), self.0)]
    }
}

#[test]
fn listeners_per_mount_come_from_the_listen_address() {
    let many = json!({"icestats": {"source": [
        {"listeners": 3, "listenurl": "http://edge:8000/visador/mp3"},
        {"listeners": 0, "listenurl": "http://edge:8000/visador/aac-high"},
        // Ohne Adresse zählt der Mount in der Summe, hat aber keinen Namen.
        {"listeners": 4},
        {"listeners": 2, "listenurl": "ohne-schema"},
        {"listeners": 5, "listenurl": "http://edge:8000/mit leerzeichen"},
        {"listenurl": "http://edge:8000/wismar/mp3?x=1"}
    ]}});
    assert_eq!(
        mount_listeners(&many, 10),
        vec![
            ("/visador/aac-high".to_owned(), 0),
            ("/visador/mp3".to_owned(), 3),
            ("/wismar/mp3".to_owned(), 0),
        ]
    );
    // Die Grenze hält die Meldung klein; es bleiben die ersten Mounts nach Namen.
    assert_eq!(
        mount_listeners(&many, 2),
        vec![
            ("/visador/aac-high".to_owned(), 0),
            ("/visador/mp3".to_owned(), 3),
        ]
    );
    let one =
        json!({"icestats": {"source": {"listeners": 12, "listenurl": "http://edge:8000/e2e/mp3"}}});
    assert_eq!(mount_listeners(&one, 10), vec![("/e2e/mp3".to_owned(), 12)]);
    assert_eq!(
        mount_listeners(&json!({"icestats": {"host": "edge"}}), 10),
        vec![]
    );
    assert_eq!(mount_listeners(&json!("kaputt"), 10), vec![]);
}

/// Startet Messung und gRPC-Dienst mit Attrappen als Quellen.
async fn start(interval: Duration, token: Option<&str>) -> (SocketAddr, oneshot::Sender<()>) {
    let (sender, receiver) = watch::channel(Sample::default());
    let counters = Rising {
        step: 25_000,
        current: Counters {
            rx_bytes: 0,
            tx_bytes: 0,
        },
    };
    tokio::spawn(sampler::run(counters, Fixed(7), interval, None, sender));
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let addr = listener.local_addr().unwrap();
    let (stop, stopped) = oneshot::channel::<()>();
    let service = StatsService::new(receiver, token.map(str::to_owned));
    tokio::spawn(async move {
        serve(listener, service, async {
            let _ = stopped.await;
        })
        .await
        .unwrap();
    });
    (addr, stop)
}

#[tokio::test]
async fn stream_reports_every_interval() {
    let interval = Duration::from_millis(200);
    let (addr, _stop) = start(interval, None).await;
    let mut client = NodeStatsServiceClient::connect(format!("http://{addr}"))
        .await
        .unwrap();
    let mut stream = client
        .get_live_stats(LiveNodeStatsRequest {})
        .await
        .unwrap()
        .into_inner();

    let mut arrivals = Vec::new();
    let mut last = None;
    for _ in 0..4 {
        let stats = tokio::time::timeout(Duration::from_secs(5), stream.message())
            .await
            .expect("Messwert kam nicht rechtzeitig")
            .unwrap()
            .expect("Strom endete");
        arrivals.push(Instant::now());
        last = Some(stats);
    }
    let span = arrivals[3].duration_since(arrivals[0]);
    assert!(
        span >= Duration::from_millis(450),
        "vier Messwerte kamen in {span:?}, erwartet rund 600 ms"
    );
    assert!(
        span <= Duration::from_secs(3),
        "vier Messwerte brauchten {span:?}"
    );

    let stats = last.unwrap();
    assert_eq!(stats.listeners, 7);
    assert_eq!(
        stats
            .mounts
            .iter()
            .map(|m| (m.mount.as_str(), m.listeners))
            .collect::<Vec<_>>(),
        vec![("/visador/mp3", 7)]
    );
    let bandwidth = stats.used_bandwidth.unwrap();
    // 25.000 Byte je 200 ms sind 1 Mbit/s; der Abstand schwankt unter Last.
    assert!(
        (400_000..=2_500_000).contains(&bandwidth.tx_bps),
        "tx {}",
        bandwidth.tx_bps
    );
    assert!(
        (40_000..=250_000).contains(&bandwidth.rx_bps),
        "rx {}",
        bandwidth.rx_bps
    );
}

#[tokio::test]
async fn stream_needs_the_token_when_one_is_set() {
    let (addr, _stop) = start(Duration::from_millis(100), Some("edge-geheim")).await;
    let mut client = NodeStatsServiceClient::connect(format!("http://{addr}"))
        .await
        .unwrap();

    let refused = client
        .get_live_stats(LiveNodeStatsRequest {})
        .await
        .unwrap_err();
    assert_eq!(refused.code(), tonic::Code::Unauthenticated);
    assert!(
        refused.message().contains("NSS_TOKEN"),
        "{}",
        refused.message()
    );

    let mut wrong = tonic::Request::new(LiveNodeStatsRequest {});
    wrong
        .metadata_mut()
        .insert("authorization", "Bearer falsch".parse().unwrap());
    assert_eq!(
        client.get_live_stats(wrong).await.unwrap_err().code(),
        tonic::Code::Unauthenticated
    );

    let mut right = tonic::Request::new(LiveNodeStatsRequest {});
    right
        .metadata_mut()
        .insert("authorization", "Bearer edge-geheim".parse().unwrap());
    let mut stream = client.get_live_stats(right).await.unwrap().into_inner();
    let stats = tokio::time::timeout(Duration::from_secs(5), stream.message())
        .await
        .unwrap()
        .unwrap()
        .unwrap();
    assert_eq!(stats.listeners, 7);
}

/// Beantwortet jede Verbindung mit derselben Statusseite, wie Icecast sie liefert.
async fn icecast_stub(body: &'static str) -> SocketAddr {
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let addr = listener.local_addr().unwrap();
    tokio::spawn(async move {
        while let Ok((mut socket, _)) = listener.accept().await {
            tokio::spawn(async move {
                let mut buffer = [0u8; 2048];
                let _ = socket.read(&mut buffer).await;
                let response = format!(
                    "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{body}",
                    body.len()
                );
                let _ = socket.write_all(response.as_bytes()).await;
            });
        }
    });
    addr
}

#[tokio::test]
async fn icecast_unreachable_reports_zero_and_logs_once() {
    // Ein Port, an dem niemand lauscht.
    let closed = {
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        listener.local_addr().unwrap()
    };
    let mut icecast = IcecastStatus::new(
        format!("http://{closed}/status-json.xsl"),
        Duration::from_millis(500),
    )
    .unwrap();
    for _ in 0..3 {
        assert_eq!(icecast.listeners().await, 0);
    }
    assert_eq!(
        icecast.failures_logged, 1,
        "ein Ausfall steht genau einmal im Log"
    );

    assert_eq!(
        icecast.mounts(),
        vec![],
        "ohne Antwort gibt es keine Mounts"
    );

    let running = icecast_stub(
        r#"{"icestats":{"source":[{"listeners":3,"listenurl":"http://edge:8000/visador/mp3"},{"listeners":4,"listenurl":"http://edge:8000/visador/aac"},{"listeners":1,"listenurl":"http://edge:8000/wismar/mp3"}]}}"#,
    )
    .await;
    let mut icecast = IcecastStatus::new(
        format!("http://{running}/status-json.xsl"),
        Duration::from_millis(2_000),
    )
    .unwrap();
    assert_eq!(icecast.mounts(), vec![], "vor der ersten Abfrage");
    assert_eq!(icecast.listeners().await, 8);
    assert_eq!(icecast.failures_logged, 0);
    assert_eq!(
        icecast.mounts(),
        vec![
            ("/visador/aac".to_owned(), 4),
            ("/visador/mp3".to_owned(), 3),
            ("/wismar/mp3".to_owned(), 1),
        ]
    );
    // Mit einer anderen Grenze (NSS_MAX_MOUNTS) nennt der Dienst weniger Mounts; die Summe bleibt vollständig.
    let mut limited = IcecastStatus::new(
        format!("http://{running}/status-json.xsl"),
        Duration::from_millis(2_000),
    )
    .unwrap()
    .with_max_mounts(1);
    assert_eq!(limited.listeners().await, 8);
    assert_eq!(limited.mounts(), vec![("/visador/aac".to_owned(), 4)]);
}

#[tokio::test]
async fn query_returns_the_next_sample() {
    let (addr, _stop) = start(Duration::from_millis(100), Some("edge-geheim")).await;
    let sample = nss::query::query(
        &format!("http://{addr}"),
        Some("edge-geheim"),
        Duration::from_secs(5),
    )
    .await
    .unwrap();
    assert_eq!(sample.listeners, 7);
    assert_eq!(sample.mounts, vec![("/visador/mp3".to_owned(), 7)]);
    assert_eq!(
        nss::query::line(&sample),
        format!(
            "{{\"tx_bps\":{},\"rx_bps\":{},\"listeners\":7,\"mounts\":{{\"/visador/mp3\":7}}}}",
            sample.tx_bps, sample.rx_bps
        )
    );
}

#[tokio::test]
async fn query_explains_what_went_wrong() {
    let (addr, _stop) = start(Duration::from_millis(100), Some("edge-geheim")).await;
    let url = format!("http://{addr}");
    let refused = nss::query::query(&url, Some("falsch"), Duration::from_secs(5))
        .await
        .unwrap_err();
    assert!(refused.contains("NSS_TOKEN"), "{refused}");

    let closed = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let gone = format!("http://{}", closed.local_addr().unwrap());
    drop(closed);
    let unreachable = nss::query::query(&gone, None, Duration::from_secs(2))
        .await
        .unwrap_err();
    assert!(
        unreachable.contains(&gone) && unreachable.contains("nicht erreichbar"),
        "{unreachable}"
    );

    let invalid = nss::query::query("kein url", None, Duration::from_secs(2))
        .await
        .unwrap_err();
    assert!(invalid.contains("http://"), "{invalid}");

    // Ein Dienst, der die Verbindung annimmt und schweigt: Die Abfrage endet nach der Frist.
    let silent = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let silent_url = format!("http://{}", silent.local_addr().unwrap());
    let started = Instant::now();
    let late = nss::query::query(&silent_url, None, Duration::from_millis(300))
        .await
        .unwrap_err();
    assert!(late.contains("300 ms"), "{late}");
    assert!(started.elapsed() < Duration::from_secs(3));
    drop(silent);
}
