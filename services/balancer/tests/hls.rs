//! HLS im Verteiler: Hauptliste je Hörer mit Sitzungsschlüssel, umgeschriebene Medienlisten mit signierten Links auf
//! einen aktiven Edge-Server oder die Hörer-Adresse selbst, und die Auslieferung der Segmente aus dem Volume.

use axum::Router;
use balancer::config::Config;
use balancer::edge::EdgeCache;
use balancer::edge_pool::{EdgePool, EdgeServer};
use balancer::hls::{
    master_playlist, rewrite_media_playlist, sign, verify, HlsSettings, LinkError, SegmentBase,
    LINK_EXPIRED, LINK_INVALID,
};
use balancer::http::{router, upstream_client, AppState, NOT_FOUND};
use balancer::proxy_protocol::Cidr;
use balancer::refresh::SharedTable;
use balancer::routing::{
    HlsStation, HlsTiming, HlsVariant, Mode, RoutingTable, StreamEntry, Target,
};
use control_client::Url;
use std::net::SocketAddr;
use std::path::Path;
use std::sync::{Arc, RwLock};
use std::time::{Duration, Instant, SystemTime, UNIX_EPOCH};
use tokio::io::{AsyncReadExt, AsyncWriteExt};

const KEY: &str = "0123456789abcdef0123456789abcdef";
const OUT_HOST: &str = "visador.out.radio.example";
const SESSION: &str = "AAECAwQFBgcICQoLDA0ODw";
const MEDIA: &str = "#EXTM3U\n#EXT-X-TARGETDURATION:4\n#EXT-X-VERSION:3\n#EXT-X-MEDIA-SEQUENCE:4\n#EXT-X-DISCONTINUITY-SEQUENCE:1\n#EXTINF:4.000,\n5.aac\n#EXT-X-DISCONTINUITY\n#EXTINF:1.020,\n6.aac\n";

fn now() -> u64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .unwrap()
        .as_secs()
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

fn config_with(extra: &[(&str, &str)]) -> Result<Config, String> {
    let extra: Vec<(String, String)> = extra
        .iter()
        .map(|(name, value)| ((*name).to_owned(), (*value).to_owned()))
        .collect();
    Config::from_lookup(move |name| match name {
        "PLATFORM_HOST" => Some("stream.radio.example".into()),
        "CONTROL_URL" => Some("http://127.0.0.1:9".into()),
        "CONTROL_TOKEN" => Some("test".into()),
        other => extra
            .iter()
            .find(|(key, _)| key == other)
            .map(|(_, value)| value.clone()),
    })
}

fn config() -> Config {
    config_with(&[]).unwrap()
}

#[test]
fn settings_come_from_the_environment() {
    let defaults = config().hls;
    assert_eq!(defaults.root, Path::new("/hls"));
    assert_eq!(defaults.key, None, "ohne Schlüssel bleibt HLS aus");
    assert_eq!(defaults, HlsSettings::default());

    let set = config_with(&[("HLS_ROOT", "/srv/hls"), ("HLS_SIGNING_KEY", KEY)])
        .unwrap()
        .hls;
    assert_eq!(set.root, Path::new("/srv/hls"));
    assert_eq!(set.key.as_deref(), Some(KEY.as_bytes()));

    let relative = config_with(&[("HLS_ROOT", "hls")]).unwrap_err();
    assert_eq!(
        relative,
        "HLS_ROOT muss ein ganzer Pfad sein, etwa /hls, ist aber „hls“."
    );
    let short = config_with(&[("HLS_SIGNING_KEY", &KEY[..31])]).unwrap_err();
    assert!(
        short.starts_with(
            "HLS_SIGNING_KEY ist kürzer als 32 Zeichen. Erzeuge ihn mit „openssl rand -hex 32“"
        ),
        "{short}"
    );
}

#[test]
fn table_from_an_older_control_has_no_hls() {
    let table: RoutingTable = serde_json::from_str(
        r#"{"version":"v0","origin_url":"https://origin.radio.example","streams":[]}"#,
    )
    .unwrap();
    assert!(table.hls.is_empty());
    assert_eq!(table.hls_settings, HlsTiming::default());
    let table: RoutingTable = serde_json::from_str(
        r#"{"version":"v1","origin_url":"https://origin.radio.example","streams":[],
            "hls":[{"station":"visador","variants":[{"variant":"aac-128","codec":"mp4a.40.2","bandwidth":128000}]}],
            "hls_settings":{"link_ttl_seconds":30,"segment_seconds":6,"playlist_segments":10}}"#,
    )
    .unwrap();
    assert_eq!(
        table.hls_variants("visador"),
        Some(&[variant("aac-128", "mp4a.40.2", 128_000)][..])
    );
    assert_eq!(table.hls_variants("wismar"), None);
    assert_eq!(table.hls_settings.link_ttl_seconds, 30);
    assert_eq!(table.hls_settings.segment_max_age(), 60);
}

fn variant(name: &str, codec: &str, bandwidth: u64) -> HlsVariant {
    HlsVariant {
        variant: name.into(),
        codec: codec.into(),
        bandwidth,
    }
}

fn stream(station: &str) -> StreamEntry {
    StreamEntry {
        station: station.into(),
        stream: "mp3".into(),
        mount: format!("/{station}/mp3"),
        mode: Mode::Redirect,
        name: station.into(),
        content_type: "audio/mpeg".into(),
        shoutcast: false,
    }
}

/// „visador“ hat HLS in drei Qualitäten, „wismar“ hat keines.
fn table(link_ttl: u64) -> RoutingTable {
    RoutingTable {
        version: "v1".into(),
        origin_url: "https://origin.radio.example".into(),
        platform_host: "stream.radio.example".into(),
        streams: vec![stream("visador"), stream("wismar")],
        out_domain: "out.radio.example".into(),
        hls: vec![HlsStation {
            station: "visador".into(),
            variants: vec![
                variant("he-aac-48", "mp4a.40.5", 48_000),
                variant("aac-96", "mp4a.40.2", 96_000),
                variant("aac-192", "mp4a.40.2", 192_000),
            ],
        }],
        hls_settings: HlsTiming {
            link_ttl_seconds: link_ttl,
            segment_seconds: 4,
            playlist_segments: 6,
        },
        ..Default::default()
    }
}

/// Ordner, wie ihn der Encoder schreibt: Liste und Segmente je Qualität, dazu Zustandsdatei und eine fremde Datei.
fn hls_root() -> tempfile::TempDir {
    let dir = tempfile::tempdir().unwrap();
    for station in ["visador", "wismar"] {
        let base = dir.path().join(station);
        std::fs::create_dir_all(base.join("aac-96")).unwrap();
        std::fs::write(base.join("aac-96.m3u8"), MEDIA).unwrap();
        std::fs::write(base.join("aac-96.state"), "{\"streams\": []}").unwrap();
        std::fs::write(base.join("aac-96/5.aac"), format!("segment-{station}-5")).unwrap();
        std::fs::write(base.join("aac-96/6.aac"), format!("segment-{station}-6")).unwrap();
        std::fs::write(base.join("liq1234tmp"), "halb geschrieben").unwrap();
    }
    std::fs::write(dir.path().join("secret.aac"), "fremd").unwrap();
    dir
}

async fn balancer(
    table: RoutingTable,
    edges: &[&str],
    root: &Path,
    key: Option<&str>,
) -> SocketAddr {
    let pool = Arc::new(EdgePool::new(config().edges));
    pool.replace(
        edges
            .iter()
            .map(|name| EdgeServer {
                base_url: format!("https://{name}.edge.radio.example"),
                free_bps: 500_000_000,
            })
            .collect(),
        Instant::now(),
    );
    let shared: SharedTable = Arc::new(RwLock::new(Some(Arc::new(table))));
    serve(router(AppState {
        port: 443,
        table: shared,
        client: upstream_client(Duration::from_secs(2)),
        control_url: Url::parse("http://127.0.0.1:9").unwrap(),
        proxy_origin: None,
        cors_expose: "icy-name".into(),
        trusted_proxies: Arc::new(Cidr::parse_list("127.0.0.0/8").unwrap()),
        edge: Arc::new(EdgeCache::new(config().edge)),
        control_timeout: Duration::from_secs(2),
        edges: pool,
        hls: Arc::new(HlsSettings {
            root: root.to_path_buf(),
            key: key.map(|k| k.as_bytes().to_vec()),
        }),
    }))
    .await
}

struct Answer {
    status: u16,
    content_type: String,
    cache_control: String,
    cors: String,
    body: String,
}

async fn get(addr: SocketAddr, host: &str, path_and_query: &str) -> Answer {
    let response = reqwest::Client::new()
        .get(format!("http://{addr}{path_and_query}"))
        .header("host", host)
        .send()
        .await
        .unwrap();
    let header = |name: &str| {
        response
            .headers()
            .get(name)
            .map(|v| v.to_str().unwrap().to_owned())
            .unwrap_or_default()
    };
    Answer {
        status: response.status().as_u16(),
        content_type: header("content-type"),
        cache_control: header("cache-control"),
        cors: header("access-control-allow-origin"),
        body: response.text().await.unwrap(),
    }
}

/// Anfrage mit dem Pfad genau so, wie er dasteht: Ein HTTP-Client würde „..“ vorher auflösen.
async fn raw_status(addr: SocketAddr, host: &str, path_and_query: &str) -> u16 {
    let mut socket = tokio::net::TcpStream::connect(addr).await.unwrap();
    socket
        .write_all(
            format!("GET {path_and_query} HTTP/1.1\r\nHost: {host}\r\nConnection: close\r\n\r\n")
                .as_bytes(),
        )
        .await
        .unwrap();
    let mut answer = String::new();
    socket.read_to_string(&mut answer).await.unwrap();
    answer
        .split_whitespace()
        .nth(1)
        .and_then(|code| code.parse().ok())
        .unwrap_or(0)
}

fn signed(path: &str, session: &str, expires: u64) -> String {
    format!(
        "{path}?session={session}&expires={expires}&signature={}",
        sign(KEY.as_bytes(), path, session, expires)
    )
}

/// Zerlegt einen Segmentlink der Medienliste in Adresse ohne Abfrage und die Parameter in ihrer Reihenfolge.
fn link_parts(link: &str) -> (String, Vec<(String, String)>) {
    let (address, query) = link.split_once('?').unwrap();
    let params = query
        .split('&')
        .map(|pair| {
            let (name, value) = pair.split_once('=').unwrap();
            (name.to_owned(), value.to_owned())
        })
        .collect();
    (address.to_owned(), params)
}

fn segment_links(body: &str) -> Vec<String> {
    body.lines()
        .filter(|line| !line.starts_with('#') && !line.is_empty())
        .map(str::to_owned)
        .collect()
}

#[test]
fn signature_matches_the_fixed_values_shared_with_the_edges() {
    // Dieselben Werte prüft der Edge-Server (deploy/edge/tests/cache.sh), damit beide Seiten gleich rechnen.
    assert_eq!(
        sign(
            KEY.as_bytes(),
            "/hls/visador/aac-96/42.aac",
            SESSION,
            4_102_444_800
        ),
        "f59b2b8f241406e1146ce3f93428f539ef3e65dde32e6a3cc29c9d30aa8a5bad"
    );
    assert_eq!(
        sign(
            KEY.as_bytes(),
            "/hls/visador/he-aac-48/7.aac",
            "_-8AAQIDBAUGBwgJCgsMDQ",
            1_000_000_000
        ),
        "e7bff74f10c1b13846ec4ba36dfe4ab4d674d7caf281e4d932fe9e16c1ad4320"
    );
}

#[test]
fn signature_expires() {
    let key = KEY.as_bytes();
    let path = "/hls/visador/aac-96/5.aac";
    for ttl in [30_u64, 120] {
        let issued = 1_800_000_000;
        let expires = issued + ttl;
        let signature = sign(key, path, SESSION, expires);
        assert_eq!(
            verify(key, path, SESSION, expires, &signature, issued),
            Ok(())
        );
        assert_eq!(
            verify(key, path, SESSION, expires, &signature, expires),
            Ok(()),
            "bis zur genannten Sekunde gilt der Link"
        );
        assert_eq!(
            verify(key, path, SESSION, expires, &signature, expires + 1),
            Err(LinkError::Expired)
        );
        // Eine verschobene Frist passt nicht mehr zur Signatur; das zählt als ungültig, auch wenn sie abgelaufen ist.
        assert_eq!(
            verify(key, path, SESSION, expires + 600, &signature, issued),
            Err(LinkError::Invalid)
        );
        assert_eq!(
            verify(key, path, SESSION, expires - 1, &signature, expires + 600),
            Err(LinkError::Invalid)
        );
    }
    let signature = sign(key, path, SESSION, 1_800_000_000);
    for wrong in [
        "",
        "00",
        &signature[..63],
        &signature.to_uppercase(),
        &format!("{signature}0"),
    ] {
        assert_eq!(
            verify(key, path, SESSION, 1_800_000_000, wrong, 0),
            Err(LinkError::Invalid),
            "{wrong}"
        );
    }
    assert_eq!(
        verify(
            b"ein-anderer-schluessel-mit-32-zeichen",
            path,
            SESSION,
            1_800_000_000,
            &signature,
            0
        ),
        Err(LinkError::Invalid)
    );
}

#[test]
fn playlists_are_built_from_plain_parts() {
    let variants = [
        variant("he-aac-48", "mp4a.40.5", 48_000),
        variant("aac-96", "mp4a.40.2", 96_000),
    ];
    assert_eq!(
        master_playlist(&variants, SESSION, "&src=web"),
        "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-STREAM-INF:BANDWIDTH=48000,CODECS=\"mp4a.40.5\"\nhe-aac-48.m3u8?session=AAECAwQFBgcICQoLDA0ODw&src=web\n#EXT-X-STREAM-INF:BANDWIDTH=96000,CODECS=\"mp4a.40.2\"\naac-96.m3u8?session=AAECAwQFBgcICQoLDA0ODw&src=web\n"
    );
    let base = SegmentBase {
        base_url: "https://e1.edge.radio.example".into(),
        station: "visador".into(),
        variant: "aac-96".into(),
    };
    let rewritten = rewrite_media_playlist(MEDIA, &base, |path| format!("sig-for={path}"));
    assert_eq!(
        rewritten,
        "#EXTM3U\n#EXT-X-TARGETDURATION:4\n#EXT-X-VERSION:3\n#EXT-X-MEDIA-SEQUENCE:4\n#EXT-X-DISCONTINUITY-SEQUENCE:1\n#EXTINF:4.000,\nhttps://e1.edge.radio.example/hls/visador/aac-96/5.aac?sig-for=/hls/visador/aac-96/5.aac\n#EXT-X-DISCONTINUITY\n#EXTINF:1.020,\nhttps://e1.edge.radio.example/hls/visador/aac-96/6.aac?sig-for=/hls/visador/aac-96/6.aac\n"
    );
    // Was kein Segment des Encoders ist, steht nicht in der Liste, die Hörer bekommen.
    let odd = "#EXTM3U\n#EXTINF:4.000,\n../secret.aac\n#EXTINF:4.000,\nhttps://fremd.example/7.aac\n#EXTINF:4.000,\n8.aac\r\n";
    assert_eq!(
        rewrite_media_playlist(odd, &base, |_| "s".into()),
        "#EXTM3U\n#EXTINF:4.000,\nhttps://e1.edge.radio.example/hls/visador/aac-96/8.aac?s\n"
    );
}

#[tokio::test]
async fn master_lists_variants_with_bandwidth_and_codecs() {
    let root = hls_root();
    let addr = balancer(table(120), &[], root.path(), Some(KEY)).await;
    let answer = get(addr, OUT_HOST, "/hls/live.m3u8").await;
    assert_eq!(answer.status, 200);
    assert_eq!(answer.content_type, "application/vnd.apple.mpegurl");
    assert_eq!(answer.cache_control, "no-store");
    assert_eq!(answer.cors, "*");
    let lines: Vec<&str> = answer.body.lines().collect();
    assert_eq!(lines[0], "#EXTM3U");
    assert_eq!(lines[1], "#EXT-X-VERSION:3");
    assert_eq!(
        [lines[2], lines[4], lines[6]],
        [
            "#EXT-X-STREAM-INF:BANDWIDTH=48000,CODECS=\"mp4a.40.5\"",
            "#EXT-X-STREAM-INF:BANDWIDTH=96000,CODECS=\"mp4a.40.2\"",
            "#EXT-X-STREAM-INF:BANDWIDTH=192000,CODECS=\"mp4a.40.2\"",
        ]
    );
    let session = lines[3].strip_prefix("he-aac-48.m3u8?session=").unwrap();
    assert_eq!(session.len(), 22, "128 Bit als Base64url: {session}");
    assert!(session
        .chars()
        .all(|c| c.is_ascii_alphanumeric() || c == '-' || c == '_'));
    assert_eq!(lines[5], format!("aac-96.m3u8?session={session}"));
    assert_eq!(lines[7], format!("aac-192.m3u8?session={session}"));
    assert_eq!(lines.len(), 8);

    let again = get(addr, OUT_HOST, "/hls/live.m3u8").await;
    assert_ne!(
        again.body, answer.body,
        "jeder Abruf der Hauptliste bekommt einen eigenen Sitzungsschlüssel"
    );
}

#[tokio::test]
async fn media_playlist_points_to_active_edge() {
    let root = hls_root();
    let addr = balancer(table(120), &["e1"], root.path(), Some(KEY)).await;
    let before = now();
    let answer = get(
        addr,
        OUT_HOST,
        &format!("/hls/aac-96.m3u8?session={SESSION}"),
    )
    .await;
    assert_eq!(answer.status, 200, "{}", answer.body);
    assert_eq!(answer.content_type, "application/vnd.apple.mpegurl");
    assert_eq!(answer.cache_control, "no-store");
    let tags: Vec<&str> = answer
        .body
        .lines()
        .filter(|line| line.starts_with('#'))
        .collect();
    assert_eq!(
        tags,
        MEDIA
            .lines()
            .filter(|line| line.starts_with('#'))
            .collect::<Vec<_>>(),
        "Angaben der Liste bleiben, auch die Sprungstelle"
    );
    let links = segment_links(&answer.body);
    assert_eq!(links.len(), 2);
    for (link, file) in links.iter().zip(["5.aac", "6.aac"]) {
        let (address, params) = link_parts(link);
        assert_eq!(
            address,
            format!("https://e1.edge.radio.example/hls/visador/aac-96/{file}")
        );
        assert_eq!(
            params
                .iter()
                .map(|(name, _)| name.as_str())
                .collect::<Vec<_>>(),
            ["session", "expires", "signature"]
        );
        assert_eq!(params[0].1, SESSION);
        let expires: u64 = params[1].1.parse().unwrap();
        assert!((before + 120..=now() + 120).contains(&expires), "{expires}");
        assert_eq!(
            params[2].1,
            sign(
                KEY.as_bytes(),
                &format!("/hls/visador/aac-96/{file}"),
                SESSION,
                expires
            )
        );
    }

    // Die Frist der Links kommt aus der Tabelle von control.
    let short = balancer(table(30), &["e1"], root.path(), Some(KEY)).await;
    let before = now();
    let answer = get(
        short,
        OUT_HOST,
        &format!("/hls/aac-96.m3u8?session={SESSION}"),
    )
    .await;
    let (_, params) = link_parts(&segment_links(&answer.body)[0]);
    let expires: u64 = params[1].1.parse().unwrap();
    assert!((before + 30..=now() + 30).contains(&expires), "{expires}");

    // Ohne brauchbaren Sitzungsschlüssel vergibt der Verteiler einen neuen: Die Liste einer Qualität spielt auch allein.
    for query in [
        "",
        "?session=",
        "?session=zu-kurz",
        "?session=AAECAwQFBgcICQoLDA0O%0A",
    ] {
        let answer = get(short, OUT_HOST, &format!("/hls/aac-96.m3u8{query}")).await;
        assert_eq!(answer.status, 200, "{query}");
        let (_, params) = link_parts(&segment_links(&answer.body)[0]);
        assert_eq!(params[0].0, "session");
        assert_eq!(params[0].1.len(), 22, "{query}");
        assert_ne!(params[0].1, SESSION);
    }
}

#[tokio::test]
async fn falls_back_to_own_host_without_edges() {
    let root = hls_root();
    let addr = balancer(table(120), &[], root.path(), Some(KEY)).await;
    let answer = get(
        addr,
        &format!("{}:443", OUT_HOST.to_uppercase()),
        &format!("/hls/aac-96.m3u8?session={SESSION}"),
    )
    .await;
    assert_eq!(answer.status, 200);
    let links = segment_links(&answer.body);
    assert!(
        links[0].starts_with(&format!(
            "https://{OUT_HOST}/hls/visador/aac-96/5.aac?session={SESSION}&expires="
        )),
        "{}",
        links[0]
    );

    // Der Link aus der Liste liefert das Segment, auf der Hörer-Adresse und auf dem Plattform-Host (Abruf der Edges).
    let path_and_query = links[0]
        .strip_prefix(&format!("https://{OUT_HOST}"))
        .unwrap()
        .to_owned();
    // Über den Host des Origin holen die Edge-Server ein Segment ab, das sie noch nicht kennen.
    for host in [
        OUT_HOST,
        "stream.radio.example",
        "origin.radio.example",
        "ORIGIN.radio.example:443",
    ] {
        let segment = get(addr, host, &path_and_query).await;
        assert_eq!(segment.status, 200, "{host}: {}", segment.body);
        assert_eq!(segment.body, "segment-visador-5");
        assert_eq!(segment.content_type, "audio/aac");
        assert_eq!(
            segment.cache_control, "public, max-age=24",
            "sechs Segmente zu vier Sekunden"
        );
        assert_eq!(segment.cors, "*");
    }
    for host in [
        "fremd.radio.example",
        "origin.radio.example.fremd.example",
        "",
    ] {
        let segment = get(addr, host, &path_and_query).await;
        assert_eq!(segment.status, 404, "{host}");
    }
}

#[tokio::test]
async fn expired_link_gets_403_with_text() {
    let root = hls_root();
    let addr = balancer(table(120), &[], root.path(), Some(KEY)).await;
    let path = "/hls/visador/aac-96/5.aac";
    let fresh = get(addr, OUT_HOST, &signed(path, SESSION, now() + 60)).await;
    assert_eq!(fresh.status, 200);

    let expired = get(addr, OUT_HOST, &signed(path, SESSION, now() - 1)).await;
    assert_eq!(expired.status, 403);
    assert_eq!(
        expired.body,
        "Der Link ist abgelaufen. Lade die Wiedergabeliste neu.\n"
    );
    assert_eq!(expired.body, LINK_EXPIRED);
    assert_eq!(expired.content_type, "text/plain; charset=utf-8");
    assert_eq!(expired.cache_control, "no-store");
    assert_eq!(expired.cors, "*", "der Player liest auch die Ablehnung");
}

#[tokio::test]
async fn tampered_path_is_rejected() {
    let root = hls_root();
    let addr = balancer(table(120), &[], root.path(), Some(KEY)).await;
    let expires = now() + 60;
    let signature = sign(
        KEY.as_bytes(),
        "/hls/visador/aac-96/5.aac",
        SESSION,
        expires,
    );
    let good = format!(
        "/hls/visador/aac-96/5.aac?session={SESSION}&expires={expires}&signature={signature}"
    );
    assert_eq!(get(addr, OUT_HOST, &good).await.status, 200);
    for (what, link) in [
        (
            "anderes Segment",
            format!("/hls/visador/aac-96/6.aac?session={SESSION}&expires={expires}&signature={signature}"),
        ),
        (
            "andere Sitzung",
            format!("/hls/visador/aac-96/5.aac?session=BBECAwQFBgcICQoLDA0ODw&expires={expires}&signature={signature}"),
        ),
        (
            "längere Frist",
            format!("/hls/visador/aac-96/5.aac?session={SESSION}&expires={}&signature={signature}", expires + 3600),
        ),
        (
            "ohne Signatur",
            format!("/hls/visador/aac-96/5.aac?session={SESSION}&expires={expires}"),
        ),
        (
            "ohne Frist",
            format!("/hls/visador/aac-96/5.aac?session={SESSION}&signature={signature}"),
        ),
        (
            "Frist ist keine Zahl",
            format!("/hls/visador/aac-96/5.aac?session={SESSION}&expires=morgen&signature={signature}"),
        ),
        ("ohne alles", "/hls/visador/aac-96/5.aac".to_owned()),
        // Die Frist steht genau so da, wie der Verteiler sie schreibt; der Edge-Server liest sie genauso.
        (
            "Frist mit Vorzeichen",
            format!("/hls/visador/aac-96/5.aac?session={SESSION}&expires=+{expires}&signature={signature}"),
        ),
        (
            "Frist mit führender Null",
            format!("/hls/visador/aac-96/5.aac?session={SESSION}&expires=0{expires}&signature={signature}"),
        ),
        (
            "Frist mit 16 Stellen",
            signed("/hls/visador/aac-96/5.aac", SESSION, 1_000_000_000_000_000),
        ),
        // Passende Signatur, aber kein Sitzungsschlüssel in der Form, die der Verteiler vergibt.
        (
            "Sitzung in fremder Form",
            signed("/hls/visador/aac-96/5.aac", "kurz", expires),
        ),
    ] {
        let answer = get(addr, OUT_HOST, &link).await;
        assert_eq!(answer.status, 403, "{what}");
        assert_eq!(answer.body, LINK_INVALID, "{what}");
    }
    assert_eq!(
        LINK_INVALID,
        "Der Link ist ungültig. Lade die Wiedergabeliste neu.\n"
    );

    // Ohne Schlüssel bleibt HLS aus: keine Listen, keine Segmente.
    let unkeyed = balancer(table(120), &[], root.path(), None).await;
    for path in ["/hls/live.m3u8", "/hls/aac-96.m3u8", good.as_str()] {
        let answer = get(unkeyed, OUT_HOST, path).await;
        assert_eq!(answer.status, 404, "{path}");
        assert_eq!(answer.body, NOT_FOUND);
    }
}

#[tokio::test]
async fn src_and_player_travel_into_segment_links() {
    let root = hls_root();
    let addr = balancer(table(120), &["e1"], root.path(), Some(KEY)).await;
    let master = get(
        addr,
        OUT_HOST,
        "/hls/live.m3u8?site=radio.example&src=web&player=p-1_a.b&x=1",
    )
    .await;
    let media_link = master
        .body
        .lines()
        .find(|line| line.starts_with("aac-96.m3u8"))
        .unwrap()
        .to_owned();
    assert!(
        media_link.ends_with("&src=web&player=p-1_a.b&site=radio.example"),
        "{media_link}"
    );
    assert!(!media_link.contains("x=1"), "fremde Parameter bleiben weg");

    let media = get(addr, OUT_HOST, &format!("/hls/{media_link}")).await;
    assert_eq!(media.status, 200);
    for link in segment_links(&media.body) {
        let (_, params) = link_parts(&link);
        assert_eq!(
            params
                .iter()
                .map(|(name, _)| name.as_str())
                .collect::<Vec<_>>(),
            ["session", "expires", "signature", "src", "player", "site"]
        );
        assert_eq!(params[3].1, "web");
        assert_eq!(params[4].1, "p-1_a.b");
        assert_eq!(params[5].1, "radio.example");
    }
    // Das Segment kommt auch mit den Zusatzangaben an.
    let link = &segment_links(&media.body)[0];
    let path_and_query = link.strip_prefix("https://e1.edge.radio.example").unwrap();
    assert_eq!(get(addr, OUT_HOST, path_and_query).await.status, 200);

    // Werte, die eine Zeile der Liste verändern könnten oder überlang sind, gehen nicht mit.
    let long = "a".repeat(65);
    for query in [
        "src=a%0Ab&player=ok".to_owned(),
        "src=a%20b&player=ok".to_owned(),
        "src=%3Cx%3E&player=ok".to_owned(),
        format!("src={long}&player=ok"),
        "src=&player=ok".to_owned(),
    ] {
        let master = get(addr, OUT_HOST, &format!("/hls/live.m3u8?{query}")).await;
        let line = master
            .body
            .lines()
            .find(|line| line.starts_with("aac-96.m3u8"))
            .unwrap();
        assert!(line.ends_with("&player=ok"), "{query}: {line}");
        assert!(!line.contains("src="), "{query}: {line}");
        assert_eq!(master.body.lines().count(), 8, "{query}");
    }
}

#[tokio::test]
async fn segment_path_cannot_leave_the_station_folder() {
    let root = hls_root();
    let addr = balancer(table(120), &[], root.path(), Some(KEY)).await;
    let expires = now() + 60;
    // Jeder Pfad trägt eine Signatur, die genau zu ihm passt: Abgelehnt wird der Pfad, nicht die Signatur.
    for path in [
        "/hls/visador/aac-96/../../secret.aac",
        "/hls/visador/aac-96/..%2F..%2Fsecret.aac",
        "/hls/visador/aac-96/%2e%2e/%2e%2e/secret.aac",
        "/hls/visador/../secret.aac",
        "/hls/visador/aac-96/../aac-96.state",
        "/hls/visador/aac-96.state",
        "/hls/visador/aac-96/liq1234tmp",
        "/hls/visador/liq1234tmp",
        "/hls/visador/aac-96/5.aac/",
        "/hls/visador/aac-96/5.aac%00",
        "/hls/visador/aac-96/5.m3u8",
        "/hls/visador/aac-96/x5.aac",
        "/hls/visador/aac-96/-5.aac",
        "/hls/visador/aac-96/12345678901234567890123.aac",
        "/hls/visador/mp3-128/5.aac",
        "/hls/visador//5.aac",
        "/hls//etc/passwd",
        "/hls/visador/aac-96/sub/5.aac",
        // „wismar“ hat die Dateien im Volume, aber kein HLS in der Tabelle.
        "/hls/wismar/aac-96/5.aac",
        // Die Hörer-Adresse eines Senders liefert nur dessen Segmente.
        "/hls/unbekannt/aac-96/5.aac",
    ] {
        let status = raw_status(addr, OUT_HOST, &signed(path, SESSION, expires)).await;
        assert_eq!(status, 404, "{path}");
    }
    let foreign = raw_status(
        addr,
        "wismar.out.radio.example",
        &signed("/hls/visador/aac-96/5.aac", SESSION, expires),
    )
    .await;
    assert_eq!(foreign, 404, "Segmente eines anderen Senders");
    // Ein Segment, das der Encoder schon gelöscht hat.
    let gone = get(
        addr,
        OUT_HOST,
        &signed("/hls/visador/aac-96/4.aac", SESSION, expires),
    )
    .await;
    assert_eq!(gone.status, 404);
    assert_eq!(gone.body, NOT_FOUND);
}

#[tokio::test]
async fn unknown_station_or_disabled_hls_is_404() {
    let root = hls_root();
    let addr = balancer(table(120), &[], root.path(), Some(KEY)).await;
    for (host, path) in [
        ("wismar.out.radio.example", "/hls/live.m3u8"),
        ("wismar.out.radio.example", "/hls/aac-96.m3u8"),
        ("unbekannt.out.radio.example", "/hls/live.m3u8"),
        (OUT_HOST, "/hls/mp3-128.m3u8"),
        (OUT_HOST, "/hls/aac-96.state"),
        (OUT_HOST, "/hls/live.m3u8/extra"),
        (OUT_HOST, "/hls"),
        // Listen gibt es nur auf der Adresse eines Senders.
        ("stream.radio.example", "/hls/live.m3u8"),
        ("stream.radio.example", "/hls/aac-96.m3u8"),
    ] {
        let answer = get(addr, host, path).await;
        assert_eq!(answer.status, 404, "{host}{path}");
        assert_eq!(answer.body, NOT_FOUND, "{host}{path}");
    }
    // Der Encoder hat für diese Qualität noch nichts geschrieben.
    let starting = get(addr, OUT_HOST, "/hls/aac-192.m3u8").await;
    assert_eq!(starting.status, 503);
    assert_eq!(
        starting.body,
        "Der HLS-Stream startet gerade. Versuch es gleich noch einmal.\n"
    );
    assert_eq!(starting.cache_control, "no-store");

    // Die Streams des Senders bleiben daneben erreichbar.
    let table = table(120);
    assert!(matches!(
        balancer::routing::resolve_request(&table, OUT_HOST, 443, "/mp3", ""),
        Some(Target::Stream(_))
    ));
    assert!(matches!(
        balancer::routing::resolve_request(&table, OUT_HOST, 443, "/hls/live.m3u8", ""),
        Some(Target::HlsMaster { .. })
    ));
}

#[tokio::test]
async fn files_are_read_only_by_plain_names() {
    use balancer::hls_files::{read_playlist, read_segment, PLAYLIST_MAX_BYTES};
    use std::io::ErrorKind;

    let root = hls_root();
    let path = root.path();
    // Daneben liegt ein Ordner mit denselben Dateinamen; er gehört zu keinem Sender mit HLS.
    std::fs::create_dir_all(path.join("visador/other")).unwrap();
    std::fs::write(path.join("visador/other/5.aac"), "fremd").unwrap();
    std::fs::create_dir_all(path.join("visador/aac-96/7.aac")).unwrap();

    assert_eq!(
        read_segment(path, "visador", "aac-96", "5.aac")
            .await
            .unwrap(),
        b"segment-visador-5"
    );
    assert_eq!(
        read_playlist(path, "visador", "aac-96").await.unwrap(),
        MEDIA
    );
    for (station, variant, file) in [
        ("visador", "aac-96/../other", "5.aac"),
        ("visador", "../visador/aac-96", "5.aac"),
        ("visador/../visador", "aac-96", "5.aac"),
        ("..", "visador", "5.aac"),
        ("", "aac-96", "5.aac"),
        ("visador", "", "5.aac"),
        ("visador", "aac-96", "../other/5.aac"),
        ("visador", "aac-96", "../../secret.aac"),
        ("visador", "aac-96", "aac-96.state"),
        // Ein Ordner mit dem Namen eines Segments ist keine Datei.
        ("visador", "aac-96", "7.aac"),
        ("visador", "aac-96", "8.aac"),
    ] {
        let error = read_segment(path, station, variant, file)
            .await
            .unwrap_err();
        assert_eq!(
            error.kind(),
            ErrorKind::NotFound,
            "{station}/{variant}/{file}: {error}"
        );
    }
    for (station, variant) in [
        ("visador", "../wismar/aac-96"),
        ("..", "secret"),
        ("visador", "aac-96.state"),
        ("visador", "aac-192"),
    ] {
        let error = read_playlist(path, station, variant).await.unwrap_err();
        assert_eq!(
            error.kind(),
            ErrorKind::NotFound,
            "{station}/{variant}: {error}"
        );
    }

    // Eine Liste über der Grenze stammt nicht vom Encoder.
    std::fs::write(
        path.join("visador/aac-96.m3u8"),
        "#".repeat(PLAYLIST_MAX_BYTES as usize + 1),
    )
    .unwrap();
    assert_eq!(
        read_playlist(path, "visador", "aac-96")
            .await
            .unwrap_err()
            .kind(),
        ErrorKind::InvalidData
    );
    std::fs::write(
        path.join("visador/aac-96.m3u8"),
        "#".repeat(PLAYLIST_MAX_BYTES as usize),
    )
    .unwrap();
    assert!(read_playlist(path, "visador", "aac-96").await.is_ok());
}

/// Dieselben Links wie in deploy/edge/tests/cache.sh: Verteiler und Edge-Server bewerten sie gleich.
#[tokio::test]
async fn fixed_links_are_judged_like_on_the_edges() {
    let root = hls_root();
    std::fs::write(root.path().join("visador/aac-96/42.aac"), "segment-42").unwrap();
    let addr = balancer(table(120), &[], root.path(), Some(KEY)).await;
    let valid = "/hls/visador/aac-96/42.aac?session=AAECAwQFBgcICQoLDA0ODw&expires=4102444800&signature=f59b2b8f241406e1146ce3f93428f539ef3e65dde32e6a3cc29c9d30aa8a5bad";
    let expired = "/hls/visador/he-aac-48/7.aac?session=_-8AAQIDBAUGBwgJCgsMDQ&expires=1000000000&signature=e7bff74f10c1b13846ec4ba36dfe4ab4d674d7caf281e4d932fe9e16c1ad4320";

    let answer = get(addr, OUT_HOST, valid).await;
    assert_eq!(answer.status, 200, "{}", answer.body);
    assert_eq!(answer.body, "segment-42");

    let answer = get(addr, OUT_HOST, expired).await;
    assert_eq!(answer.status, 403);
    assert_eq!(
        answer.body, LINK_EXPIRED,
        "die Signatur stimmt, nur die Frist ist vorbei"
    );

    let changed = format!("{}e", valid.strip_suffix('d').unwrap());
    let answer = get(addr, OUT_HOST, &changed).await;
    assert_eq!(answer.status, 403);
    assert_eq!(answer.body, LINK_INVALID);
}
