//! Auswahl des Edge-Servers: Der Verteiler liest die aktiven Edge-Server aus Consul und schickt Hörer dorthin, wo
//! Bandbreite frei ist. Ohne nutzbaren Edge-Server geht jeder Hörer zum Origin.

use axum::extract::{RawQuery, State};
use axum::http::{HeaderMap, StatusCode};
use axum::routing::get;
use axum::{Json, Router};
use balancer::config::Config;
use balancer::edge::EdgeCache;
use balancer::edge_pool::{choose, parse, refresh, EdgePool, EdgePoolSettings, EdgeServer};
use balancer::http::{router, upstream_client, AppState};
use balancer::proxy_protocol::Cidr;
use balancer::refresh::SharedTable;
use balancer::routing::{Mode, RoutingTable, StreamEntry};
use control_client::Url;
use serde_json::{json, Value};
use std::collections::HashMap;
use std::net::SocketAddr;
use std::sync::{Arc, Mutex, RwLock};
use std::time::{Duration, Instant};

const MBIT: u64 = 1_000_000;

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

fn config(extra: &[(&str, &str)]) -> Result<Config, String> {
    let extra: HashMap<String, String> = extra
        .iter()
        .map(|(k, v)| ((*k).to_owned(), (*v).to_owned()))
        .collect();
    Config::from_lookup(move |name| match name {
        "PLATFORM_HOST" => Some("stream.radio.example".into()),
        "CONTROL_URL" => Some("http://127.0.0.1:9".into()),
        "CONTROL_TOKEN" => Some("test".into()),
        other => extra.get(other).cloned(),
    })
}

fn settings(consul: Option<&str>) -> EdgePoolSettings {
    let mut extra = vec![];
    if let Some(consul) = consul {
        extra.push(("CONSUL_HTTP_ADDR", consul));
    }
    config(&extra).unwrap().edges
}

fn table(mode: Mode) -> RoutingTable {
    RoutingTable {
        version: "v1".into(),
        origin_url: "https://origin.radio.example".into(),
        platform_host: "stream.radio.example".into(),
        streams: vec![StreamEntry {
            station: "visador".into(),
            stream: "mp3".into(),
            mount: "/visador/mp3".into(),
            mode,
            name: "Visador Radio".into(),
            content_type: "audio/mpeg".into(),
            shoutcast: true,
        }],
        hosts: vec![],
        aliases: vec![],
        out_domain: "out.radio.example".into(),
        ..Default::default()
    }
}

async fn balancer_with(pool: Arc<EdgePool>, mode: Mode) -> SocketAddr {
    let shared: SharedTable = Arc::new(RwLock::new(Some(Arc::new(table(mode)))));
    serve(router(AppState {
        port: 443,
        table: shared,
        client: upstream_client(Duration::from_secs(2)),
        control_url: Url::parse("http://127.0.0.1:9").unwrap(),
        proxy_origin: None,
        cors_expose: "icy-name".into(),
        trusted_proxies: Arc::new(Cidr::parse_list("127.0.0.0/8").unwrap()),
        edge: Arc::new(EdgeCache::new(config(&[]).unwrap().edge)),
        control_timeout: Duration::from_secs(2),
        edges: pool,
        hls: Arc::new(balancer::hls::HlsSettings::default()),
    }))
    .await
}

/// Antwort des Verteilers auf die Stream-Adresse: Status und Ziel der Weiterleitung.
async fn location(balancer: SocketAddr, query: &str) -> (u16, String) {
    let client = reqwest::Client::builder()
        .redirect(reqwest::redirect::Policy::none())
        .build()
        .unwrap();
    let response = client
        .get(format!("http://{balancer}/visador/mp3{query}"))
        .header("host", "stream.radio.example")
        .send()
        .await
        .unwrap();
    (
        response.status().as_u16(),
        response
            .headers()
            .get("location")
            .map(|v| v.to_str().unwrap().to_owned())
            .unwrap_or_default(),
    )
}

/// Eintrag, wie ihn Consul unter `/v1/health/service/edge` liefert; eas trägt die Werte ein.
fn entry(hostname: &str, state: &str, capacity_mbit: u64, tx_mbit: Option<u64>) -> Value {
    let mut meta = json!({
        "hostname": hostname,
        "node_group": "nord",
        "scheme": "https",
        "capacity_tx_bps": (capacity_mbit * MBIT).to_string(),
    });
    if let Some(tx) = tx_mbit {
        meta["tx_bps"] = json!((tx * MBIT).to_string());
    }
    json!({
        "Node": {"Node": "consul"},
        "Service": {
            "ID": format!("edge-{hostname}"),
            "Service": "edge",
            "Address": format!("{hostname}.edge.radio.example"),
            "Port": 443,
            "Tags": [format!("state={state}")],
            "Meta": meta,
        },
        "Checks": [],
    })
}

fn server(name: &str, free_mbit: u64) -> EdgeServer {
    EdgeServer {
        base_url: format!("https://{name}.edge.radio.example"),
        free_bps: free_mbit * MBIT,
    }
}

/// Was der Verteiler gefragt hat: Abfrageparameter und Token.
type Asked = (String, Option<String>);

#[derive(Clone, Default)]
struct FakeConsul {
    /// Antwort auf die nächste Abfrage; `None` heißt: Consul antwortet mit einem Fehler.
    answer: Arc<Mutex<Option<Value>>>,
    seen: Arc<Mutex<Vec<Asked>>>,
}

impl FakeConsul {
    async fn start(answer: Value) -> (Self, String) {
        let consul = Self {
            answer: Arc::new(Mutex::new(Some(answer))),
            ..Self::default()
        };
        let app = Router::new()
            .route(
                "/v1/health/service/{name}",
                get(
                    |State(consul): State<FakeConsul>,
                     RawQuery(query): RawQuery,
                     headers: HeaderMap| async move {
                        consul.seen.lock().unwrap().push((
                            query.unwrap_or_default(),
                            headers
                                .get("x-consul-token")
                                .map(|v| v.to_str().unwrap().to_owned()),
                        ));
                        match consul.answer.lock().unwrap().clone() {
                            Some(answer) => Ok(Json(answer)),
                            None => Err(StatusCode::INTERNAL_SERVER_ERROR),
                        }
                    },
                ),
            )
            .with_state(consul.clone());
        let addr = serve(app).await;
        (consul, format!("http://{addr}"))
    }

    fn set(&self, answer: Option<Value>) {
        *self.answer.lock().unwrap() = answer;
    }
}

#[test]
fn prefers_edges_with_free_bandwidth() {
    let servers = vec![server("edge-a", 900), server("edge-b", 100)];
    let mut hits: HashMap<String, u64> = HashMap::new();
    // Gleichmäßig verteilte Würfe: Die Anteile entsprechen der freien Bandbreite.
    for roll in 0..10_000_u64 {
        let step = u64::MAX / 10_000;
        let picked = choose(&servers, roll * step + step / 2).unwrap();
        *hits.entry(picked.base_url.clone()).or_default() += 1;
    }
    assert_eq!(hits["https://edge-a.edge.radio.example"], 9_000);
    assert_eq!(hits["https://edge-b.edge.radio.example"], 1_000);

    // Aus der Antwort von Consul: frei ist die Kapazität der Gruppe abzüglich der gemessenen Bandbreite.
    let body = json!([
        entry("edge-a", "active", 1000, Some(100)),
        entry("edge-b", "active", 1000, Some(900)),
        // Ausgelastet: keine freie Bandbreite über der Reserve von 5 Prozent.
        entry("edge-voll", "active", 1000, Some(960)),
        // Ohne aktuelle Messung weiß niemand, ob dort Platz ist.
        entry("edge-stumm", "active", 1000, None),
    ]);
    let parsed = parse(&serde_json::to_vec(&body).unwrap(), 5).unwrap();
    assert_eq!(parsed, vec![server("edge-a", 900), server("edge-b", 100)]);
    // Mit einer anderen Reserve zählt auch der fast volle Server (40 Mbit/s frei).
    let parsed = parse(&serde_json::to_vec(&body).unwrap(), 0).unwrap();
    assert_eq!(
        parsed,
        vec![
            server("edge-a", 900),
            server("edge-b", 100),
            server("edge-voll", 40)
        ]
    );
    // Die Auswahl im Betrieb streut über alle nutzbaren Server.
    let pool = EdgePool::new(settings(Some("http://127.0.0.1:9")));
    pool.replace(
        vec![server("edge-a", 900), server("edge-b", 100)],
        Instant::now(),
    );
    let picks: Vec<String> = (0..2_000)
        .filter_map(|_| pool.pick(Instant::now()))
        .collect();
    let a = picks.iter().filter(|p| p.contains("edge-a")).count();
    assert_eq!(picks.len(), 2_000);
    assert!((1_650..=1_950).contains(&a), "edge-a bekam {a} von 2000");
}

#[tokio::test]
async fn never_picks_draining_edges() {
    let (consul, url) = FakeConsul::start(json!([
        entry("edge-geht", "draining", 1000, Some(10)),
        entry("edge-neu", "ready", 1000, Some(0)),
        entry("edge-aktiv", "active", 1000, Some(500)),
    ]))
    .await;
    let mut pool_settings = config(&[("CONSUL_HTTP_ADDR", &url), ("CONSUL_HTTP_TOKEN", "geheim")])
        .unwrap()
        .edges;
    pool_settings.timeout = Duration::from_secs(2);
    let pool = Arc::new(EdgePool::new(pool_settings));
    let client = reqwest::Client::new();
    refresh(&pool, &client, Instant::now()).await;

    let balancer = balancer_with(pool.clone(), Mode::Redirect).await;
    for _ in 0..50 {
        assert_eq!(
            location(balancer, "?src=web").await,
            (
                302,
                "https://edge-aktiv.edge.radio.example/visador/mp3?src=web".to_owned()
            )
        );
    }
    // Gefragt wird nach gesunden Einträgen des Dienstes, mit dem Token für Consul.
    let seen = consul.seen.lock().unwrap().clone();
    assert_eq!(seen.len(), 1);
    assert_eq!(seen[0].0, "passing=true");
    assert_eq!(seen[0].1.as_deref(), Some("geheim"));

    // Geht der letzte aktive Server in den Abbau, hören neue Hörer am Origin.
    consul.set(Some(json!([entry(
        "edge-aktiv",
        "draining",
        1000,
        Some(500)
    )])));
    refresh(&pool, &client, Instant::now()).await;
    assert_eq!(
        location(balancer, "").await,
        (302, "https://origin.radio.example/visador/mp3".to_owned())
    );
}

#[tokio::test]
async fn falls_back_to_origin() {
    let origin = (
        302,
        "https://origin.radio.example/visador/mp3?src=web".to_owned(),
    );
    // Ohne Adresse von Consul gibt es keine Edge-Server.
    let off = Arc::new(EdgePool::new(settings(None)));
    assert!(!off.enabled());
    assert_eq!(
        location(balancer_with(off, Mode::Redirect).await, "?src=web").await,
        origin
    );

    // Mit Consul, aber ohne aktiven Server.
    let empty = Arc::new(EdgePool::new(settings(Some("http://127.0.0.1:9"))));
    assert!(empty.enabled());
    empty.replace(vec![], Instant::now());
    assert_eq!(
        location(balancer_with(empty, Mode::Redirect).await, "?src=web").await,
        origin
    );

    // Alle Server ausgelastet oder ohne Messung.
    let full = parse(
        &serde_json::to_vec(&json!([
            entry("edge-a", "active", 1000, Some(1000)),
            entry("edge-b", "active", 1000, Some(1200)),
            entry("edge-c", "active", 1000, None),
        ]))
        .unwrap(),
        5,
    )
    .unwrap();
    assert_eq!(full, vec![]);
    assert!(choose(&full, 7).is_none());

    // Durchgeleitete Streams bleiben beim Verteiler, auch wenn Edge-Server frei sind.
    let pool = Arc::new(EdgePool::new(settings(Some("http://127.0.0.1:9"))));
    pool.replace(vec![server("edge-a", 900)], Instant::now());
    let (status, target) = location(balancer_with(pool, Mode::Proxy).await, "").await;
    assert_ne!(status, 302);
    assert_eq!(target, "");
}

#[tokio::test]
async fn consul_unreachable_keeps_last_pool() {
    let (consul, url) =
        FakeConsul::start(json!([entry("edge-a", "active", 1000, Some(100))])).await;
    let pool_settings = config(&[
        ("CONSUL_HTTP_ADDR", &url),
        ("BALANCER_EDGE_POOL_MAX_AGE_SECONDS", "45"),
    ])
    .unwrap()
    .edges;
    assert_eq!(pool_settings.max_age, Duration::from_secs(45));
    let pool = Arc::new(EdgePool::new(pool_settings));
    let client = reqwest::Client::new();
    let start = Instant::now();
    refresh(&pool, &client, start).await;
    let edge = Some("https://edge-a.edge.radio.example".to_owned());
    assert_eq!(pool.pick(start), edge);

    // Consul fällt aus: Der letzte Stand gilt weiter, bis er zu alt ist.
    consul.set(None);
    refresh(&pool, &client, start + Duration::from_secs(10)).await;
    assert_eq!(pool.pick(start + Duration::from_secs(10)), edge);
    refresh(&pool, &client, start + Duration::from_secs(44)).await;
    assert_eq!(pool.pick(start + Duration::from_secs(44)), edge);
    assert_eq!(pool.pick(start + Duration::from_secs(46)), None);
    // Der Ausfall steht einmal im Log, nicht bei jeder Abfrage.
    assert_eq!(pool.failures_logged(), 1);

    // Eine unlesbare Antwort zählt wie ein Ausfall und ersetzt den Stand nicht.
    consul.set(Some(json!({"unerwartet": true})));
    refresh(&pool, &client, start + Duration::from_secs(20)).await;
    assert_eq!(pool.pick(start + Duration::from_secs(20)), edge);

    // Consul antwortet wieder: Der neue Stand gilt ab jetzt.
    consul.set(Some(json!([entry("edge-b", "active", 1000, Some(100))])));
    refresh(&pool, &client, start + Duration::from_secs(50)).await;
    assert_eq!(
        pool.pick(start + Duration::from_secs(60)),
        Some("https://edge-b.edge.radio.example".to_owned())
    );
}

#[test]
fn consul_answers_are_read_defensively() {
    let read = |service: Value| {
        parse(
            &serde_json::to_vec(&json!([{"Service": service, "Checks": []}])).unwrap(),
            5,
        )
        .unwrap()
    };
    let base = |address: &str, port: u64, scheme: &str| {
        json!({
            "Address": address,
            "Port": port,
            "Tags": ["state=active"],
            "Meta": {"capacity_tx_bps": "1000000000", "tx_bps": "0", "scheme": scheme},
        })
    };
    // Ein anderer Port steht in der Adresse, der übliche nicht.
    assert_eq!(
        read(base("edge-a.edge.radio.example", 8443, "https"))[0].base_url,
        "https://edge-a.edge.radio.example:8443"
    );
    assert_eq!(
        read(base("edge-a.edge.radio.example", 80, "http"))[0].base_url,
        "http://edge-a.edge.radio.example"
    );
    assert_eq!(
        read(base("edge-a.edge.radio.example", 8080, "http"))[0].base_url,
        "http://edge-a.edge.radio.example:8080"
    );
    // Was kein Rechnername ist, wird kein Ziel einer Weiterleitung.
    for address in [
        "",
        "edge a.example",
        "böse.example/pfad",
        "edge.example@anderswo.example",
        "edge.example\r\nX-Injected: 1",
    ] {
        assert_eq!(read(base(address, 443, "https")), vec![], "{address:?}");
    }
    // Ein unbekanntes Schema oder Port 0 ebenso.
    assert_eq!(read(base("edge-a.edge.radio.example", 443, "ftp")), vec![]);
    assert_eq!(read(base("edge-a.edge.radio.example", 0, "https")), vec![]);
    // Kein JSON oder keine Liste ist ein Fehler mit Erklärung.
    let problem = parse(b"<html>502</html>", 5).unwrap_err();
    assert!(problem.contains("Consul"), "{problem}");
}

#[test]
fn settings_have_defaults_and_limits() {
    let defaults = config(&[("CONSUL_HTTP_ADDR", "http://consul:8500")])
        .unwrap()
        .edges;
    assert_eq!(defaults.consul_url.as_deref(), Some("http://consul:8500"));
    assert_eq!(defaults.service, "edge");
    assert_eq!(defaults.refresh, Duration::from_secs(5));
    assert_eq!(defaults.max_age, Duration::from_secs(60));
    assert_eq!(defaults.timeout, Duration::from_secs(3));
    assert_eq!(defaults.min_free_percent, 5);
    assert_eq!(defaults.token, None);

    let other = config(&[
        ("CONSUL_HTTP_ADDR", "https://consul.example:8501/"),
        ("CONSUL_HTTP_TOKEN", "abc"),
        ("BALANCER_EDGE_SERVICE", "relay"),
        ("BALANCER_EDGE_REFRESH_SECONDS", "2"),
        ("BALANCER_EDGE_POOL_MAX_AGE_SECONDS", "300"),
        ("BALANCER_EDGE_TIMEOUT_SECONDS", "9"),
        ("BALANCER_EDGE_MIN_FREE_PERCENT", "20"),
    ])
    .unwrap()
    .edges;
    assert_eq!(
        other.consul_url.as_deref(),
        Some("https://consul.example:8501")
    );
    assert_eq!(other.service, "relay");
    assert_eq!(other.refresh, Duration::from_secs(2));
    assert_eq!(other.max_age, Duration::from_secs(300));
    assert_eq!(other.timeout, Duration::from_secs(9));
    assert_eq!(other.min_free_percent, 20);
    assert_eq!(other.token.as_deref(), Some("abc"));

    for (name, value, expected) in [
        ("CONSUL_HTTP_ADDR", "consul:8500", "http:// oder https://"),
        (
            "BALANCER_EDGE_SERVICE",
            "Edge Dienst",
            "BALANCER_EDGE_SERVICE",
        ),
        ("BALANCER_EDGE_REFRESH_SECONDS", "0", "zwischen 1 und 300"),
        (
            "BALANCER_EDGE_POOL_MAX_AGE_SECONDS",
            "4",
            "zwischen 5 und 3600",
        ),
        ("BALANCER_EDGE_TIMEOUT_SECONDS", "61", "zwischen 1 und 60"),
        ("BALANCER_EDGE_MIN_FREE_PERCENT", "91", "zwischen 0 und 90"),
    ] {
        let problem =
            config(&[("CONSUL_HTTP_ADDR", "http://consul:8500"), (name, value)]).unwrap_err();
        assert!(problem.contains(expected), "{name}={value}: {problem}");
        assert!(problem.contains(value), "{name}={value}: {problem}");
    }
}
