//! Kurzzeitspeicher des Verteilers für Titel und Pegel: Abfragen der Hörer erreichen control höchstens einmal je Frist.

use axum::extract::RawQuery;
use axum::http::{header, HeaderMap, StatusCode};
use axum::response::IntoResponse;
use axum::routing::get;
use axum::Router;
use balancer::edge::{EdgeCache, EdgeSettings};
use balancer::http::{router, upstream_client, AppState};
use balancer::proxy_protocol::Cidr;
use balancer::refresh::SharedTable;
use balancer::routing::{HostEntry, Mode, RoutingTable, StreamEntry};
use control_client::Url;
use std::net::SocketAddr;
use std::sync::atomic::{AtomicBool, AtomicUsize, Ordering};
use std::sync::{Arc, Mutex, RwLock};
use std::time::Duration;

const OUT_HOST: &str = "visador.out.radio.example";
const PLAYER: &str = "0190a0b0-0000-7000-8000-000000000000";

/// Ohne Adresse von Consul: Diese Tests laufen ohne Edge-Server.
fn no_edges() -> Arc<balancer::edge_pool::EdgePool> {
    let config = balancer::config::Config::from_lookup(|name| match name {
        "PLATFORM_HOST" => Some("stream.radio.example".into()),
        "CONTROL_URL" => Some("http://127.0.0.1:9".into()),
        "CONTROL_TOKEN" => Some("test".into()),
        _ => None,
    })
    .unwrap();
    Arc::new(balancer::edge_pool::EdgePool::new(config.edges))
}

async fn serve(app: Router) -> SocketAddr {
    let listener = tokio::net::TcpListener::bind("127.0.0.1:0").await.unwrap();
    let addr = listener.local_addr().unwrap();
    tokio::spawn(async move {
        axum::serve(
            listener,
            app.into_make_service_with_connect_info::<SocketAddr>(),
        )
        .await
        .unwrap();
    });
    addr
}

fn settings() -> EdgeSettings {
    EdgeSettings {
        paths: vec![
            "/now-playing.json".into(),
            "/now-playing/levels.json".into(),
        ],
        query_params: vec!["player".into()],
        query_value_max: 64,
        max_entries: 64,
        max_ttl: Duration::from_secs(300),
        max_stale: Duration::from_secs(600),
        error_ttl: Duration::from_secs(2),
        max_body_bytes: 65536,
    }
}

fn table() -> RoutingTable {
    RoutingTable {
        version: "v1".into(),
        origin_url: "https://origin.radio.example".into(),
        platform_host: "stream.radio.example".into(),
        streams: vec![StreamEntry {
            station: "visador".into(),
            stream: "mp3".into(),
            mount: "/visador/mp3".into(),
            mode: Mode::Redirect,
            name: "Visador Radio".into(),
            content_type: "audio/mpeg".into(),
            shoutcast: false,
        }],
        hosts: vec![HostEntry {
            host: "radio.sender.example".into(),
            station: "visador".into(),
        }],
        out_domain: "out.radio.example".into(),
        ..Default::default()
    }
}

/// Was das nachgestellte control gesehen hat und wie es antworten soll.
#[derive(Default)]
struct Control {
    hits: AtomicUsize,
    down: AtomicBool,
    /// Wert der Kopfzeile `X-Edge-Cache`; leer: control nennt keine Frist.
    policy: Mutex<String>,
    seen_host: Mutex<String>,
    seen_query: Mutex<String>,
    /// So lange lässt control jede Antwort warten.
    slow: Mutex<Duration>,
}

async fn control(state: Arc<Control>) -> SocketAddr {
    let answer = |state: Arc<Control>, body: &'static str, cache_control: &'static str| {
        move |headers: HeaderMap, query: RawQuery| {
            let state = state.clone();
            async move {
                state.hits.fetch_add(1, Ordering::SeqCst);
                *state.seen_host.lock().unwrap() = headers
                    .get(header::HOST)
                    .and_then(|v| v.to_str().ok())
                    .unwrap_or("")
                    .to_owned();
                *state.seen_query.lock().unwrap() = query.0.unwrap_or_default();
                let slow = *state.slow.lock().unwrap();
                if !slow.is_zero() {
                    tokio::time::sleep(slow).await;
                }
                if state.down.load(Ordering::SeqCst) {
                    return (StatusCode::INTERNAL_SERVER_ERROR, "kaputt").into_response();
                }
                let mut response = (
                    [
                        (header::CONTENT_TYPE, "application/json"),
                        (header::CACHE_CONTROL, cache_control),
                    ],
                    body,
                )
                    .into_response();
                let policy = state.policy.lock().unwrap().clone();
                if !policy.is_empty() {
                    response
                        .headers_mut()
                        .insert("x-edge-cache", policy.parse().unwrap());
                }
                response
            }
        }
    };
    let app = Router::new()
        .route(
            "/now-playing.json",
            get(answer(
                state.clone(),
                r#"{"station":{"name":"Visador"}}"#,
                "public, max-age=5",
            )),
        )
        .route(
            "/now-playing/levels.json",
            get(answer(state.clone(), r#"{"peak":-3.5}"#, "no-store")),
        )
        .route(
            "/missing.json",
            get(|| async {
                (
                    StatusCode::NOT_FOUND,
                    r#"{"error":{"code":"player_not_found"}}"#,
                )
            }),
        );
    serve(app).await
}

async fn balancer_with(control_addr: SocketAddr, edge: EdgeSettings) -> SocketAddr {
    let shared: SharedTable = Arc::new(RwLock::new(Some(Arc::new(table()))));
    serve(router(AppState {
        port: 443,
        table: shared,
        client: upstream_client(Duration::from_secs(2)),
        control_url: Url::parse(&format!("http://{control_addr}")).unwrap(),
        proxy_origin: None,
        cors_expose: "icy-name".into(),
        trusted_proxies: Arc::new(Cidr::parse_list("127.0.0.0/8").unwrap()),
        edge: Arc::new(EdgeCache::new(edge)),
        control_timeout: Duration::from_secs(2),
        edges: no_edges(),
        hls: Arc::new(balancer::hls::HlsSettings::default()),
    }))
    .await
}

async fn ask(addr: SocketAddr, host: &str, path: &str) -> reqwest::Response {
    reqwest::Client::new()
        .get(format!("http://{addr}{path}"))
        .header("host", host)
        .send()
        .await
        .unwrap()
}

#[tokio::test]
async fn title_requests_reach_control_once_within_the_period() {
    let state = Arc::new(Control::default());
    *state.policy.lock().unwrap() = "ttl-ms=60000, stale-ms=60000".into();
    let addr = balancer_with(control(state.clone()).await, settings()).await;

    for _ in 0..5 {
        let response = ask(
            addr,
            OUT_HOST,
            &format!("/now-playing.json?player={PLAYER}"),
        )
        .await;
        assert_eq!(response.status(), 200);
        let headers = response.headers().clone();
        assert_eq!(headers["content-type"], "application/json");
        assert_eq!(headers["cache-control"], "public, max-age=5");
        assert_eq!(headers["access-control-allow-origin"], "*");
        assert!(
            headers.get("x-edge-cache").is_none(),
            "die Frist für den Verteiler geht nicht an den Hörer"
        );
        assert_eq!(
            response.text().await.unwrap(),
            r#"{"station":{"name":"Visador"}}"#
        );
    }

    assert_eq!(state.hits.load(Ordering::SeqCst), 1);
    assert_eq!(*state.seen_host.lock().unwrap(), OUT_HOST);
    assert_eq!(
        *state.seen_query.lock().unwrap(),
        format!("player={PLAYER}")
    );
}

#[tokio::test]
async fn many_listeners_at_once_cause_one_request_to_control() {
    let state = Arc::new(Control::default());
    *state.policy.lock().unwrap() = "ttl-ms=60000".into();
    let addr = balancer_with(control(state.clone()).await, settings()).await;

    let mut tasks = Vec::new();
    for _ in 0..40 {
        tasks.push(tokio::spawn(async move {
            ask(addr, OUT_HOST, "/now-playing/levels.json")
                .await
                .text()
                .await
                .unwrap()
        }));
    }
    for task in tasks {
        assert_eq!(task.await.unwrap(), r#"{"peak":-3.5}"#);
    }

    assert_eq!(state.hits.load(Ordering::SeqCst), 1);
}

#[tokio::test]
async fn the_period_from_control_ends_the_cached_answer() {
    let state = Arc::new(Control::default());
    *state.policy.lock().unwrap() = "ttl-ms=150".into();
    let addr = balancer_with(control(state.clone()).await, settings()).await;

    ask(addr, OUT_HOST, "/now-playing/levels.json").await;
    ask(addr, OUT_HOST, "/now-playing/levels.json").await;
    assert_eq!(state.hits.load(Ordering::SeqCst), 1);
    tokio::time::sleep(Duration::from_millis(200)).await;
    ask(addr, OUT_HOST, "/now-playing/levels.json").await;

    assert_eq!(state.hits.load(Ordering::SeqCst), 2);
}

#[tokio::test]
async fn answers_without_a_period_are_fetched_every_time() {
    let state = Arc::new(Control::default());
    let addr = balancer_with(control(state.clone()).await, settings()).await;

    for _ in 0..3 {
        let response = ask(addr, OUT_HOST, "/now-playing/levels.json").await;
        assert_eq!(response.headers()["cache-control"], "no-store");
    }

    assert_eq!(state.hits.load(Ordering::SeqCst), 3);
}

#[tokio::test]
async fn unknown_query_parameters_share_one_cached_answer() {
    let state = Arc::new(Control::default());
    *state.policy.lock().unwrap() = "ttl-ms=60000".into();
    let addr = balancer_with(control(state.clone()).await, settings()).await;

    ask(addr, OUT_HOST, "/now-playing.json?zufall=1").await;
    ask(addr, OUT_HOST, "/now-playing.json?zufall=2&x=y").await;
    ask(addr, OUT_HOST, "/now-playing.json?player=%3Cscript%3E").await;

    assert_eq!(state.hits.load(Ordering::SeqCst), 1);
    assert_eq!(*state.seen_query.lock().unwrap(), "");
}

#[tokio::test]
async fn each_station_address_and_player_has_its_own_answer() {
    let state = Arc::new(Control::default());
    *state.policy.lock().unwrap() = "ttl-ms=60000".into();
    let addr = balancer_with(control(state.clone()).await, settings()).await;

    ask(addr, OUT_HOST, "/now-playing.json").await;
    ask(
        addr,
        OUT_HOST,
        &format!("/now-playing.json?player={PLAYER}"),
    )
    .await;
    ask(addr, "radio.sender.example", "/now-playing.json").await;
    assert_eq!(*state.seen_host.lock().unwrap(), "radio.sender.example");
    ask(addr, "RADIO.sender.example:443", "/now-playing.json").await;

    assert_eq!(state.hits.load(Ordering::SeqCst), 3);
}

#[tokio::test]
async fn an_address_without_station_is_answered_without_asking_control() {
    let state = Arc::new(Control::default());
    let addr = balancer_with(control(state.clone()).await, settings()).await;

    let response = ask(addr, "fremd.out.radio.example", "/now-playing.json").await;

    assert_eq!(response.status(), 404);
    assert_eq!(response.headers()["access-control-allow-origin"], "*");
    let body: serde_json::Value = response.json().await.unwrap();
    assert_eq!(body["error"]["code"], "station_not_found");
    assert_eq!(
        body["error"]["message"],
        "Unter dieser Adresse gibt es keinen Sender. Prüfe die Adresse im Einbettungscode."
    );
    assert_eq!(state.hits.load(Ordering::SeqCst), 0);
}

#[tokio::test]
async fn the_last_title_stays_while_control_is_down() {
    let state = Arc::new(Control::default());
    *state.policy.lock().unwrap() = "ttl-ms=100, stale-ms=60000".into();
    let addr = balancer_with(control(state.clone()).await, settings()).await;

    ask(addr, OUT_HOST, "/now-playing.json").await;
    state.down.store(true, Ordering::SeqCst);
    tokio::time::sleep(Duration::from_millis(150)).await;
    let response = ask(addr, OUT_HOST, "/now-playing.json").await;

    assert_eq!(response.status(), 200);
    assert_eq!(
        response.text().await.unwrap(),
        r#"{"station":{"name":"Visador"}}"#
    );
    assert_eq!(state.hits.load(Ordering::SeqCst), 2);

    // Nach dem Fehlschlag lässt der Verteiler control für die Frist in Ruhe; der letzte Titel gilt weiter.
    for _ in 0..3 {
        let response = ask(addr, OUT_HOST, "/now-playing.json").await;
        assert_eq!(response.status(), 200);
    }
    assert_eq!(state.hits.load(Ordering::SeqCst), 2);
}

#[tokio::test]
async fn a_slow_control_holds_one_request_and_the_others_get_the_last_title() {
    let state = Arc::new(Control::default());
    *state.policy.lock().unwrap() = "ttl-ms=100, stale-ms=60000".into();
    let addr = balancer_with(control(state.clone()).await, settings()).await;

    ask(addr, OUT_HOST, "/now-playing.json").await;
    *state.slow.lock().unwrap() = Duration::from_millis(1200);
    tokio::time::sleep(Duration::from_millis(150)).await;

    let mut tasks = Vec::new();
    for _ in 0..10 {
        tasks.push(tokio::spawn(async move {
            let started = std::time::Instant::now();
            let response = ask(addr, OUT_HOST, "/now-playing.json").await;
            let status = response.status();
            (status, response.text().await.unwrap(), started.elapsed())
        }));
    }
    let mut quick = 0;
    for task in tasks {
        let (status, body, elapsed) = task.await.unwrap();
        assert_eq!(status, 200);
        assert_eq!(body, r#"{"station":{"name":"Visador"}}"#);
        if elapsed < Duration::from_millis(600) {
            quick += 1;
        }
    }

    // Eine Abfrage wartet auf control, alle anderen bekommen sofort den letzten Titel.
    assert_eq!(quick, 9);
    assert_eq!(state.hits.load(Ordering::SeqCst), 2);
}

#[tokio::test]
async fn without_a_kept_answer_a_failing_control_is_explained() {
    let shared: SharedTable = Arc::new(RwLock::new(Some(Arc::new(table()))));
    let addr = serve(router(AppState {
        port: 443,
        table: shared,
        client: upstream_client(Duration::from_millis(300)),
        // Auf diesem Port hört niemand: control ist nicht erreichbar.
        control_url: Url::parse("http://127.0.0.1:9").unwrap(),
        proxy_origin: None,
        cors_expose: "icy-name".into(),
        trusted_proxies: Arc::new(Cidr::parse_list("127.0.0.0/8").unwrap()),
        edge: Arc::new(EdgeCache::new(settings())),
        control_timeout: Duration::from_millis(500),
        edges: no_edges(),
        hls: Arc::new(balancer::hls::HlsSettings::default()),
    }))
    .await;

    let response = ask(addr, OUT_HOST, "/now-playing.json").await;

    assert_eq!(response.status(), 503);
    assert_eq!(response.headers()["cache-control"], "no-store");
    let body: serde_json::Value = response.json().await.unwrap();
    assert_eq!(body["error"]["code"], "control_unavailable");
    assert_eq!(
        body["error"]["message"],
        "Titel und Pegel sind gerade nicht abrufbar. Der Player versucht es von selbst erneut."
    );
}

#[tokio::test]
async fn other_paths_and_a_switched_off_list_keep_their_old_route() {
    let state = Arc::new(Control::default());
    *state.policy.lock().unwrap() = "ttl-ms=60000".into();
    let mut off = settings();
    off.paths.clear();
    let addr = balancer_with(control(state.clone()).await, off).await;

    // Ohne Pfade im Kurzzeitspeicher ist die Adresse für den Verteiler ein unbekannter Stream.
    let response = ask(addr, OUT_HOST, "/now-playing.json").await;

    assert_eq!(response.status(), 404);
    assert_eq!(state.hits.load(Ordering::SeqCst), 0);
}

#[tokio::test]
async fn with_zero_entries_every_request_reaches_control() {
    let state = Arc::new(Control::default());
    *state.policy.lock().unwrap() = "ttl-ms=60000".into();
    let mut uncached = settings();
    uncached.max_entries = 0;
    let addr = balancer_with(control(state.clone()).await, uncached).await;

    for _ in 0..3 {
        assert_eq!(ask(addr, OUT_HOST, "/now-playing.json").await.status(), 200);
    }

    assert_eq!(state.hits.load(Ordering::SeqCst), 3);
}
