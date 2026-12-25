//! Verbindungen von eas nach außen: der Messdienst eines Edge (echter nss) und control (HTTP-Nachbau).

use eas::clock::SystemClock;
use eas::control::{ControlClient, EdgeCredentials, EventSink, GroupReport, NodeReport, Snapshot};
use eas::node::NodeState;
use eas::stats::{NssConfig, NssStats, StatsSource};
use nss::counters::{CounterSource, Counters};
use nss::listeners::ListenerSource;
use nss::sampler::{self, Sample};
use nss::service::{serve, StatsService};
use serde_json::json;
use std::collections::BTreeMap;
use std::sync::Arc;
use std::time::Duration;
use tokio::net::TcpListener;
use tokio::sync::{oneshot, watch};
use wiremock::matchers::{body_partial_json, header, method, path};
use wiremock::{Mock, MockServer, ResponseTemplate};

struct Rising(u64);

impl CounterSource for Rising {
    fn read(&mut self) -> Option<Counters> {
        self.0 += 25_000;
        Some(Counters {
            rx_bytes: self.0 / 10,
            tx_bytes: self.0,
        })
    }
}

struct Fixed(u32);

impl ListenerSource for Fixed {
    async fn listeners(&mut self) -> u32 {
        self.0
    }

    fn mounts(&self) -> Vec<(String, u32)> {
        vec![
            ("/visador/mp3".to_owned(), self.0 - 2),
            ("/wismar/mp3".to_owned(), 2),
        ]
    }
}

/// Startet einen echten Messdienst auf einem freien Port.
async fn start_nss(token: &str) -> (std::net::SocketAddr, oneshot::Sender<()>) {
    start_nss_with(token, None).await
}

async fn start_nss_with(
    token: &str,
    admin: Option<nss::listeners::IcecastAdmin>,
) -> (std::net::SocketAddr, oneshot::Sender<()>) {
    let (sender, receiver) = watch::channel(Sample::default());
    tokio::spawn(sampler::run(
        Rising(0),
        Fixed(7),
        Duration::from_millis(100),
        None,
        sender,
    ));
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let address = listener.local_addr().unwrap();
    let (stop, stopped) = oneshot::channel::<()>();
    let mut service = StatsService::new(receiver, Some(token.to_owned()));
    if let Some(admin) = admin {
        service = service.with_admin(admin);
    }
    tokio::spawn(async move {
        serve(listener, service, async {
            let _ = stopped.await;
        })
        .await
        .unwrap();
    });
    (address, stop)
}

fn stats(address: std::net::SocketAddr, token: &str) -> NssStats {
    NssStats::new(
        NssConfig {
            url_template: format!("http://{address}"),
            domain: "edge.radio.example".into(),
            token: token.to_owned(),
            connect_timeout: Duration::from_secs(2),
            request_timeout: Duration::from_secs(5),
            reconnect_delay: Duration::from_millis(100),
        },
        Arc::new(SystemClock),
    )
}

async fn wait_for_sample(stats: &NssStats, hostname: &str) -> Option<eas::stats::Sample> {
    for _ in 0..50 {
        if let Some(sample) = stats.latest(hostname) {
            if sample.tx_bps > 0 {
                return Some(sample);
            }
        }
        tokio::time::sleep(Duration::from_millis(100)).await;
    }
    None
}

#[tokio::test]
async fn stats_come_from_the_measuring_service_of_an_edge() {
    let (address, _stop) = start_nss("test-nss-token-0123456789").await;
    let stats = stats(address, "test-nss-token-0123456789");

    assert_eq!(
        stats.latest("edge-nord-a1"),
        None,
        "ohne Auftrag misst eas nichts"
    );
    stats.follow(&["edge-nord-a1".to_owned()]);

    let sample = wait_for_sample(&stats, "edge-nord-a1")
        .await
        .expect("der Messdienst liefert Werte");
    assert_eq!(sample.listeners, 7);
    assert_eq!(
        stats.mounts("edge-nord-a1"),
        Some(BTreeMap::from([
            ("/visador/mp3".to_owned(), 5),
            ("/wismar/mp3".to_owned(), 2)
        ])),
        "die Hörer je Mount kommen mit den Messwerten"
    );
    assert!(sample.tx_bps > sample.rx_bps, "{sample:?}");
    assert!(sample.at > 1_700_000_000, "{sample:?}");

    stats.follow(&[]);
    assert_eq!(
        stats.latest("edge-nord-a1"),
        None,
        "ein Knoten, der nicht mehr gemessen wird, hat keinen Wert"
    );
}

#[tokio::test]
async fn a_wrong_token_yields_no_stats() {
    let (address, _stop) = start_nss("test-nss-token-0123456789").await;
    let stats = stats(address, "falsches-kennwort-0123");
    stats.follow(&["edge-nord-a1".to_owned()]);

    tokio::time::sleep(Duration::from_millis(600)).await;

    assert_eq!(stats.latest("edge-nord-a1"), None);
}

fn control(address: &str) -> ControlClient {
    ControlClient::new(address, "test-control".into(), Duration::from_secs(5)).unwrap()
}

#[tokio::test]
async fn a_leaving_edge_is_asked_to_disconnect_its_listeners() {
    let icecast = MockServer::start().await;
    Mock::given(method("GET"))
        .and(path("/status-json.xsl"))
        .respond_with(ResponseTemplate::new(200).set_body_raw(
            r#"{"icestats":{"source":{"listeners":2,"listenurl":"http://edge:8000/visador/mp3"}}}"#,
            "application/json",
        ))
        .mount(&icecast)
        .await;
    Mock::given(method("GET"))
        .and(path("/admin/killsource"))
        .respond_with(ResponseTemplate::new(200))
        .mount(&icecast)
        .await;
    let admin = nss::listeners::IcecastAdmin::new(
        format!("{}/status-json.xsl", icecast.uri()),
        format!("{}/admin", icecast.uri()),
        "admin",
        "geheim-test",
        Duration::from_secs(2),
    )
    .unwrap();
    let (address, _stop) = start_nss_with("test-nss-token-0123456789", Some(admin)).await;
    let killed = || async {
        icecast
            .received_requests()
            .await
            .unwrap()
            .iter()
            .filter(|request| request.url.path() == "/admin/killsource")
            .count()
    };

    // Mit falschem Kennwort bleibt die Bitte ohne Wirkung; eas löscht den Server trotzdem nach der Frist.
    stats(address, "falsches-kennwort").retire("edge-nord-a1");
    tokio::time::sleep(Duration::from_millis(500)).await;
    assert_eq!(killed().await, 0);

    stats(address, "test-nss-token-0123456789").retire("edge-nord-a1");
    for _ in 0..50 {
        if killed().await == 1 {
            break;
        }
        tokio::time::sleep(Duration::from_millis(100)).await;
    }
    assert_eq!(
        killed().await,
        1,
        "der Messdienst trennt die Hörer des Mounts"
    );
}

fn snapshot() -> Snapshot {
    Snapshot {
        sent_at: 1_800_000_000,
        nodes: vec![NodeReport {
            hostname: "edge-nord-a1".into(),
            group: "nord".into(),
            state: NodeState::Draining,
            since: 1_799_999_000,
            addresses: vec!["203.0.113.7".parse().unwrap()],
            tx_bps: Some(120_000_000),
            rx_bps: Some(1_000_000),
            listeners: Some(950),
            mounts: Some(BTreeMap::from([
                ("/visador/mp3".to_owned(), 900),
                ("/wismar/mp3".to_owned(), 50),
            ])),
            message: Some("Die Gruppe braucht weniger Server.".into()),
        }],
        groups: vec![GroupReport {
            name: "nord".into(),
            provisioning: 0,
            ready: 0,
            active: 1,
            draining: 1,
            usage_percent: Some(15),
            message: None,
        }],
        problems: vec!["Consul antwortet nicht.".into()],
    }
}

#[tokio::test]
async fn control_gets_the_state_of_the_edges_with_the_token() {
    let server = MockServer::start().await;
    Mock::given(method("POST"))
        .and(path("/api/internal/edges/events"))
        .and(header("authorization", "Bearer test-control"))
        .and(body_partial_json(json!({
            "sent_at": 1_800_000_000u64,
            "nodes": [{
                "hostname": "edge-nord-a1", "group": "nord", "state": "draining",
                "since": 1_799_999_000u64, "addresses": ["203.0.113.7"],
                "tx_bps": 120_000_000u64, "rx_bps": 1_000_000u64, "listeners": 950,
                "mounts": {"/visador/mp3": 900, "/wismar/mp3": 50},
                "message": "Die Gruppe braucht weniger Server."
            }],
            "groups": [{
                "name": "nord", "provisioning": 0, "ready": 0, "active": 1, "draining": 1,
                "usage_percent": 15, "message": null
            }],
            "problems": ["Consul antwortet nicht."]
        })))
        .respond_with(ResponseTemplate::new(204))
        .expect(1)
        .mount(&server)
        .await;

    control(&server.uri()).report(&snapshot()).await.unwrap();
}

#[tokio::test]
async fn credentials_are_issued_and_revoked() {
    let server = MockServer::start().await;
    Mock::given(method("POST"))
        .and(path("/api/internal/edges/edge-nord-a1/credentials"))
        .and(header("authorization", "Bearer test-control"))
        .and(body_partial_json(json!({ "group": "nord" })))
        .respond_with(ResponseTemplate::new(201).set_body_json(
            json!({ "values": { "EDGE_TOKEN": "test-edge-token", "ORIGIN_HOST": "radio.example" } }),
        ))
        .expect(1)
        .mount(&server)
        .await;
    Mock::given(method("DELETE"))
        .and(path("/api/internal/edges/edge-nord-a1/credentials"))
        .respond_with(ResponseTemplate::new(204))
        .expect(1)
        .mount(&server)
        .await;
    Mock::given(method("DELETE"))
        .and(path("/api/internal/edges/edge-fort/credentials"))
        .respond_with(ResponseTemplate::new(404).set_body_json(
            json!({ "error": { "code": "edge_unknown", "message": "Diesen Edge kennt control nicht." } }),
        ))
        .expect(1)
        .mount(&server)
        .await;
    let control = control(&server.uri());

    let values = control.issue("edge-nord-a1", "nord").await.unwrap();
    assert_eq!(
        values.get("EDGE_TOKEN").map(String::as_str),
        Some("test-edge-token")
    );
    assert_eq!(values.len(), 2);
    control.revoke("edge-nord-a1").await.unwrap();
    control.revoke("edge-fort").await.unwrap();
}

#[tokio::test]
async fn control_errors_are_explained() {
    let server = MockServer::start().await;
    Mock::given(method("POST"))
        .and(path("/api/internal/edges/events"))
        .respond_with(ResponseTemplate::new(401).set_body_json(
            json!({ "error": { "code": "unauthorized", "message": "Das Kennwort fehlt." } }),
        ))
        .mount(&server)
        .await;
    Mock::given(method("POST"))
        .and(path("/api/internal/edges/edge-nord-a1/credentials"))
        .respond_with(ResponseTemplate::new(422).set_body_json(
            json!({ "error": { "code": "group_unknown", "message": "Die Knotengruppe „nord“ gibt es nicht. Lege sie in control an." } }),
        ))
        .mount(&server)
        .await;
    let client = control(&server.uri());

    let denied = client.report(&snapshot()).await.unwrap_err();
    assert!(denied.contains("EAS_CONTROL_TOKEN"), "{denied}");

    let refused = client.issue("edge-nord-a1", "nord").await.unwrap_err();
    for part in ["edge-nord-a1", "HTTP 422", "Lege sie in control an"] {
        assert!(refused.contains(part), "„{part}“ fehlt: {refused}");
    }

    let listener = std::net::TcpListener::bind("127.0.0.1:0").unwrap();
    let closed = format!("http://{}", listener.local_addr().unwrap());
    drop(listener);
    let down = control(&closed).revoke("edge-nord-a1").await.unwrap_err();
    assert!(down.contains("control antwortet nicht"), "{down}");
    assert!(down.contains("CONTROL_URL"), "{down}");
}
