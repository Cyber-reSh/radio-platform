use axum::body::Body;
use axum::http::header;
use axum::response::Response;
use axum::routing::get;
use axum::Router;
use balancer::http::{router, upstream_client, AppState, NOT_FOUND};
use balancer::refresh::{current, Refresher, SharedTable, TableSource};
use balancer::routing::{Mode, RoutingTable, StreamEntry};
use control_client::{CachedFile, ControlError, Url};
use std::net::SocketAddr;
use std::sync::{Arc, Mutex, RwLock};
use std::time::Duration;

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

fn table(origin: &str, mode: Mode) -> RoutingTable {
    RoutingTable {
        version: "v1".into(),
        origin_url: origin.into(),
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

async fn balancer(table: Option<RoutingTable>) -> (SocketAddr, SharedTable) {
    let shared: SharedTable = Arc::new(RwLock::new(table.map(Arc::new)));
    let state = AppState {
        port: 443,
        table: shared.clone(),
        client: upstream_client(Duration::from_secs(2)),
        control_url: Url::parse("http://127.0.0.1:9").unwrap(),
        proxy_origin: None,
        cors_expose: "icy-name, icy-genre, icy-br".into(),
    };
    (serve(router(state)).await, shared)
}

fn client() -> reqwest::Client {
    reqwest::Client::builder()
        .redirect(reqwest::redirect::Policy::none())
        .build()
        .unwrap()
}

async fn get_with_host(addr: SocketAddr, host: &str, path: &str) -> reqwest::Response {
    client()
        .get(format!("http://{addr}{path}"))
        .header("host", host)
        .header("icy-metadata", "1")
        .send()
        .await
        .unwrap()
}

#[tokio::test]
async fn redirect_keeps_query_string() {
    let (addr, _) = balancer(Some(table("https://origin.radio.example", Mode::Redirect))).await;
    let response = get_with_host(addr, "stream.radio.example", "/visador/mp3?src=radiode").await;
    assert_eq!(response.status(), 302);
    assert_eq!(
        response.headers()["location"],
        "https://origin.radio.example/visador/mp3?src=radiode"
    );
    assert_eq!(response.headers()["cache-control"], "no-store");
}

#[tokio::test]
async fn redirect_carries_cors_headers() {
    let (addr, _) = balancer(Some(table("https://origin.radio.example", Mode::Redirect))).await;
    let response = get_with_host(addr, "stream.radio.example", "/visador/mp3?src=web").await;
    assert_eq!(response.status(), 302);
    assert_eq!(response.headers()["access-control-allow-origin"], "*");
    assert_eq!(
        response.headers()["access-control-expose-headers"],
        "icy-name, icy-genre, icy-br"
    );
    // Auch Fehler sind für fremde Seiten lesbar, damit der Player die Meldung zeigen kann.
    let missing = get_with_host(addr, "stream.radio.example", "/gibtsnicht/mp3").await;
    assert_eq!(missing.status(), 404);
    assert_eq!(missing.headers()["access-control-allow-origin"], "*");
}

#[tokio::test]
async fn proxy_mode_streams_body_and_icy_headers() {
    let origin = Router::new().route(
        "/visador/mp3",
        get(|headers: axum::http::HeaderMap| async move {
            let metadata = headers
                .get("icy-metadata")
                .map(|v| v.to_str().unwrap().to_owned())
                .unwrap_or_default();
            Response::builder()
                .header(header::CONTENT_TYPE, "audio/mpeg")
                .header("icy-name", "Visador Radio")
                .header("icy-metaint", if metadata == "1" { "16000" } else { "0" })
                .header("x-intern", "nicht weitergeben")
                .body(Body::from(vec![0xffu8, 0xfb, 0x90, 0x64]))
                .unwrap()
        }),
    );
    let origin_addr = serve(origin).await;
    let (addr, _) = balancer(Some(table(&format!("http://{origin_addr}"), Mode::Proxy))).await;

    let response = get_with_host(addr, "stream.radio.example", "/visador/mp3").await;
    assert_eq!(response.status(), 200);
    assert_eq!(response.headers()["content-type"], "audio/mpeg");
    assert_eq!(response.headers()["icy-name"], "Visador Radio");
    assert_eq!(response.headers()["icy-metaint"], "16000");
    assert!(response.headers().get("x-intern").is_none());
    assert_eq!(
        response.bytes().await.unwrap().as_ref(),
        &[0xff, 0xfb, 0x90, 0x64]
    );
}

#[tokio::test]
async fn proxy_mode_without_origin_is_503_in_german() {
    let (addr, _) = balancer(Some(table("http://127.0.0.1:9", Mode::Proxy))).await;
    let response = get_with_host(addr, "stream.radio.example", "/visador/mp3").await;
    assert_eq!(response.status(), 503);
    assert!(response
        .text()
        .await
        .unwrap()
        .starts_with("Der Stream ist gerade nicht erreichbar"));
}

#[tokio::test]
async fn not_found_is_german_plain_text() {
    let (addr, _) = balancer(Some(table("https://origin.radio.example", Mode::Redirect))).await;
    let response = get_with_host(addr, "stream.radio.example", "/visador/opus").await;
    assert_eq!(response.status(), 404);
    assert_eq!(
        response.headers()["content-type"],
        "text/plain; charset=utf-8"
    );
    assert_eq!(response.text().await.unwrap(), NOT_FOUND);
}

#[tokio::test]
async fn playlist_points_to_platform_host() {
    let (addr, _) = balancer(Some(table("https://origin.radio.example", Mode::Redirect))).await;
    let response = get_with_host(addr, "stream.radio.example", "/visador/mp3.m3u").await;
    assert_eq!(response.status(), 200);
    assert_eq!(
        response.text().await.unwrap(),
        "#EXTM3U\n#EXTINF:-1,Visador Radio\nhttps://stream.radio.example/visador/mp3\n"
    );
}

#[tokio::test]
async fn playlist_title_cannot_add_lines() {
    let mut routing = table("https://origin.radio.example", Mode::Redirect);
    routing.streams[0].name = "Radio\nhttps://fremd.example/stream\r\nTitle1=x".into();
    let (addr, _) = balancer(Some(routing)).await;
    for path in ["/visador/mp3.m3u", "/visador/mp3.pls"] {
        let body = get_with_host(addr, "stream.radio.example", path)
            .await
            .text()
            .await
            .unwrap();
        assert!(!body.contains("fremd.example/stream\n"), "{body}");
        assert!(
            body.contains("Radio https://fremd.example/stream  Title1=x"),
            "{body}"
        );
        assert!(!body.contains('\r'), "{body}");
    }
}

#[tokio::test]
async fn shoutcast_playlist_on_out_host_points_to_out_host() {
    let (addr, _) = balancer(Some(table("https://origin.radio.example", Mode::Redirect))).await;
    let response = get_with_host(addr, "visador.out.radio.example", "/listen.pls?sid=1").await;
    assert_eq!(response.status(), 200);
    assert_eq!(
        response.text().await.unwrap(),
        "[playlist]\nNumberOfEntries=1\nFile1=https://visador.out.radio.example/mp3\nTitle1=Visador Radio\nLength1=-1\nVersion=2\n"
    );
    let response = get_with_host(addr, "visador.out.radio.example", "/;").await;
    assert_eq!(response.status(), 302);
    assert_eq!(
        response.headers()["location"],
        "https://origin.radio.example/visador/mp3"
    );
}

#[tokio::test]
async fn shoutcast_status_asks_control_for_the_stream_of_the_sid() {
    let control = Router::new().route(
        "/status/visador/shoutcast-stats",
        get(|query: axum::extract::RawQuery| async move {
            format!(
                "<SHOUTCASTSERVER>{}</SHOUTCASTSERVER>",
                query.0.unwrap_or_default()
            )
        }),
    );
    let control_addr = serve(control).await;
    let shared: SharedTable = Arc::new(RwLock::new(Some(Arc::new(table(
        "https://origin.radio.example",
        Mode::Redirect,
    )))));
    let addr = serve(router(AppState {
        port: 443,
        table: shared,
        client: upstream_client(Duration::from_secs(2)),
        control_url: Url::parse(&format!("http://{control_addr}")).unwrap(),
        proxy_origin: None,
        cors_expose: "icy-name".into(),
    }))
    .await;
    let response = get_with_host(addr, "visador.out.radio.example", "/stats?sid=1").await;
    assert_eq!(response.status(), 200);
    assert_eq!(
        response.text().await.unwrap(),
        "<SHOUTCASTSERVER>stream=mp3</SHOUTCASTSERVER>"
    );
}

#[tokio::test]
async fn without_table_answers_503() {
    let (addr, _) = balancer(None).await;
    let response = get_with_host(addr, "stream.radio.example", "/visador/mp3").await;
    assert_eq!(response.status(), 503);
}

struct FakeSource(Mutex<Result<RoutingTable, ()>>);

impl TableSource for FakeSource {
    async fn fetch(&self) -> Result<RoutingTable, ControlError> {
        self.0
            .lock()
            .unwrap()
            .clone()
            .map_err(|_| ControlError::Unreachable("keine Verbindung".into()))
    }
}

#[tokio::test]
async fn serves_last_table_when_control_is_down() {
    let dir = tempfile::tempdir().unwrap();
    let shared: SharedTable = Arc::new(RwLock::new(None));
    let source = FakeSource(Mutex::new(Ok(table(
        "https://origin.radio.example",
        Mode::Redirect,
    ))));
    let mut refresher = Refresher::new(
        source,
        CachedFile::new(dir.path().join("routing.json")),
        shared.clone(),
    );
    assert!(refresher.refresh().await);
    assert!(
        !refresher.refresh().await,
        "gleiche Version gilt nicht als neu"
    );

    *refresher_source(&refresher).0.lock().unwrap() = Err(());
    refresher.refresh().await;
    assert_eq!(current(&shared).unwrap().version, "v1");
}

#[tokio::test]
async fn starts_from_cache_file() {
    let dir = tempfile::tempdir().unwrap();
    let path = dir.path().join("routing.json");
    CachedFile::new(&path)
        .store(&table("https://origin.radio.example", Mode::Redirect))
        .unwrap();
    let shared: SharedTable = Arc::new(RwLock::new(None));
    let mut refresher = Refresher::new(
        FakeSource(Mutex::new(Err(()))),
        CachedFile::new(&path),
        shared.clone(),
    );
    assert!(refresher.refresh().await);
    assert_eq!(current(&shared).unwrap().streams.len(), 1);
}

fn refresher_source(refresher: &Refresher<FakeSource>) -> &FakeSource {
    refresher.source()
}
