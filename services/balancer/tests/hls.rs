//! HLS im Verteiler: Hauptliste je Hörer mit Sitzungsschlüssel, umgeschriebene Medienlisten mit signierten Links auf
//! einen aktiven Edge-Server oder die Hörer-Adresse selbst, und die Auslieferung der Segmente aus dem Volume.

use axum::Router;
use balancer::config::Config;
use balancer::edge::EdgeCache;
use balancer::edge_pool::{EdgePool, EdgeServer};
use balancer::hls::{
    master_playlist, rewrite_media_playlist, sign, verify, HlsSettings, LinkError, SegmentBase,
    LINK_EXPIRED, LINK_INVALID, VIDEO_OFFLINE,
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
            video_root: root.join("video"),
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

// ---------------------------------------------------------------------------------------------------------------
// Video: Die Annahme (ffmpeg) schreibt je Sender die Hauptliste master.m3u8 und je Qualität einen Ordner mit index.m3u8
// und den Segmenten in ein eigenes Volume (VIDEO_ROOT). Zuschauer bekommen beides unter /video/ auf der Adresse des
// Senders, mit denselben Sitzungsschlüsseln und Signaturen wie beim Hörfunk.

const VIDEO_MASTER: &str = "#EXTM3U\n#EXT-X-VERSION:6\n#EXT-X-STREAM-INF:BANDWIDTH=3440800,RESOLUTION=1280x720,CODECS=\"avc1.64001f,mp4a.40.2\"\n720p/index.m3u8\n\n#EXT-X-STREAM-INF:BANDWIDTH=1460800,RESOLUTION=854x480,CODECS=\"avc1.64001e,mp4a.40.2\"\n480p/index.m3u8\n\n";
const VIDEO_MEDIA: &str = "#EXTM3U\n#EXT-X-VERSION:6\n#EXT-X-TARGETDURATION:4\n#EXT-X-MEDIA-SEQUENCE:6\n#EXT-X-INDEPENDENT-SEGMENTS\n#EXTINF:4.000000,\n6.ts\n#EXT-X-DISCONTINUITY\n#EXTINF:4.000000,\n7.ts\n#EXTINF:2.400000,\n../480p/7.ts\n#EXTINF:4.000000,\n8.aac\n";

/// Ordner, wie ihn die Annahme schreibt, unter `<root>/video`; dazu eine halb geschriebene und eine fremde Datei.
fn video_root(root: &Path) {
    let base = root.join("video/visador");
    for (variant, size) in [("720p", "gross"), ("480p", "klein")] {
        std::fs::create_dir_all(base.join(variant)).unwrap();
        std::fs::write(base.join(variant).join("index.m3u8"), VIDEO_MEDIA).unwrap();
        for number in [6, 7] {
            std::fs::write(
                base.join(variant).join(format!("{number}.ts")),
                format!("bild-{size}-{number}"),
            )
            .unwrap();
        }
        std::fs::write(base.join(variant).join("8.ts.tmp"), "halb").unwrap();
    }
    std::fs::write(base.join("master.m3u8"), VIDEO_MASTER).unwrap();
    std::fs::write(base.join(".online"), "").unwrap();
    std::fs::write(root.join("video/secret.ts"), "fremd").unwrap();
}

fn video_table(link_ttl: u64) -> RoutingTable {
    RoutingTable {
        video: vec!["visador".into()],
        ..table(link_ttl)
    }
}

/// Setzt die Änderungszeit aller Listen eines Senders zurück: So sieht der Ordner aus, wenn kein Bild mehr kommt.
fn age_video_lists(root: &Path, seconds: u64) {
    let then = SystemTime::now() - Duration::from_secs(seconds);
    for variant in ["720p", "480p"] {
        let file = std::fs::File::options()
            .write(true)
            .open(root.join("video/visador").join(variant).join("index.m3u8"))
            .unwrap();
        file.set_modified(then).unwrap();
    }
}

#[test]
fn video_settings_and_table() {
    assert_eq!(config().hls.video_root, Path::new("/video"));
    let set = config_with(&[("VIDEO_ROOT", "/srv/video")]).unwrap().hls;
    assert_eq!(set.video_root, Path::new("/srv/video"));
    assert_eq!(
        config_with(&[("VIDEO_ROOT", "video")]).unwrap_err(),
        "VIDEO_ROOT muss ein ganzer Pfad sein, etwa /video, ist aber „video“."
    );

    let older: RoutingTable = serde_json::from_str(
        r#"{"version":"v0","origin_url":"https://origin.radio.example","streams":[]}"#,
    )
    .unwrap();
    assert!(
        older.video.is_empty(),
        "eine ältere Steuerung nennt kein Video"
    );
    let newer: RoutingTable = serde_json::from_str(
        r#"{"version":"v1","origin_url":"https://origin.radio.example","streams":[],"video":["visador"]}"#,
    )
    .unwrap();
    assert!(newer.has_video("visador"));
    assert!(!newer.has_video("wismar"));
}

#[tokio::test]
async fn video_master_lists_resolutions() {
    let root = hls_root();
    video_root(root.path());
    let addr = balancer(video_table(120), &[], root.path(), Some(KEY)).await;
    let answer = get(addr, OUT_HOST, "/video/live.m3u8?src=web&player=p1&fremd=x").await;
    assert_eq!(answer.status, 200, "{}", answer.body);
    assert_eq!(answer.content_type, "application/vnd.apple.mpegurl");
    assert_eq!(answer.cache_control, "no-store");
    assert_eq!(answer.cors, "*");
    let lines: Vec<&str> = answer.body.lines().collect();
    assert_eq!(lines[0], "#EXTM3U");
    assert_eq!(lines[1], "#EXT-X-VERSION:6");
    assert_eq!(
        lines[2],
        "#EXT-X-STREAM-INF:BANDWIDTH=3440800,RESOLUTION=1280x720,CODECS=\"avc1.64001f,mp4a.40.2\""
    );
    assert_eq!(
        lines[4],
        "#EXT-X-STREAM-INF:BANDWIDTH=1460800,RESOLUTION=854x480,CODECS=\"avc1.64001e,mp4a.40.2\""
    );
    let rest = lines[3].strip_prefix("720p.m3u8?session=").unwrap();
    let (session, carried) = rest.split_at(22);
    assert!(session
        .chars()
        .all(|c| c.is_ascii_alphanumeric() || c == '-' || c == '_'));
    assert_eq!(carried, "&src=web&player=p1");
    assert_eq!(
        lines[5],
        format!("480p.m3u8?session={session}&src=web&player=p1")
    );
    assert_eq!(lines.len(), 6);

    let again = get(addr, OUT_HOST, "/video/live.m3u8").await;
    assert_ne!(
        again.body, answer.body,
        "jeder Abruf bekommt einen eigenen Sitzungsschlüssel"
    );

    // Eine Zeile, die auf keine Qualität im Ordner des Senders zeigt, fällt mit ihrer Angabe weg.
    let foreign = "#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=1,RESOLUTION=1x1\n../wismar/720p/index.m3u8\n#EXT-X-STREAM-INF:BANDWIDTH=2,RESOLUTION=2x2\nhttps://fremd.example/x.m3u8\n#EXT-X-STREAM-INF:BANDWIDTH=1460800,RESOLUTION=854x480\n480p/index.m3u8\n";
    std::fs::write(root.path().join("video/visador/master.m3u8"), foreign).unwrap();
    let cleaned = get(addr, OUT_HOST, "/video/live.m3u8").await;
    let lines: Vec<&str> = cleaned.body.lines().collect();
    assert_eq!(lines.len(), 3, "{}", cleaned.body);
    assert_eq!(
        lines[1],
        "#EXT-X-STREAM-INF:BANDWIDTH=1460800,RESOLUTION=854x480"
    );
    assert!(lines[2].starts_with("480p.m3u8?session="));
}

#[tokio::test]
async fn video_segments_are_signed_like_audio() {
    let root = hls_root();
    video_root(root.path());
    let addr = balancer(video_table(120), &[], root.path(), Some(KEY)).await;
    let before = now();
    let media = get(
        addr,
        OUT_HOST,
        &format!("/video/720p.m3u8?session={SESSION}&src=web"),
    )
    .await;
    assert_eq!(media.status, 200, "{}", media.body);
    assert_eq!(media.content_type, "application/vnd.apple.mpegurl");
    assert_eq!(media.cache_control, "no-store");
    // Angaben der Liste bleiben; Zeilen, die kein Segment dieser Qualität nennen, fallen mit ihrer Länge weg.
    let tags: Vec<&str> = media.body.lines().filter(|l| l.starts_with('#')).collect();
    assert_eq!(
        tags,
        [
            "#EXTM3U",
            "#EXT-X-VERSION:6",
            "#EXT-X-TARGETDURATION:4",
            "#EXT-X-MEDIA-SEQUENCE:6",
            "#EXT-X-INDEPENDENT-SEGMENTS",
            "#EXTINF:4.000000,",
            "#EXT-X-DISCONTINUITY",
            "#EXTINF:4.000000,",
        ]
    );
    let links = segment_links(&media.body);
    assert_eq!(links.len(), 2, "{}", media.body);
    for (link, file) in links.iter().zip(["6.ts", "7.ts"]) {
        let (address, params) = link_parts(link);
        let path = format!("/video/visador/720p/{file}");
        assert_eq!(address, format!("https://{OUT_HOST}{path}"));
        let names: Vec<&str> = params.iter().map(|(name, _)| name.as_str()).collect();
        assert_eq!(names, ["session", "expires", "signature", "src"]);
        assert_eq!(params[0].1, SESSION);
        let expires: u64 = params[1].1.parse().unwrap();
        assert!((before + 120..=now() + 120).contains(&expires), "{expires}");
        assert_eq!(params[2].1, sign(KEY.as_bytes(), &path, SESSION, expires));
        assert_eq!(params[3].1, "web");
    }

    // Das Segment gibt es nur mit dem Link, den die Liste nennt.
    let (address, _) = link_parts(&links[1]);
    let path = address
        .strip_prefix(&format!("https://{OUT_HOST}"))
        .unwrap();
    let query = links[1].split_once('?').unwrap().1;
    let segment = get(addr, OUT_HOST, &format!("{path}?{query}")).await;
    assert_eq!(segment.status, 200);
    assert_eq!(segment.content_type, "video/mp2t");
    assert_eq!(segment.cache_control, "public, max-age=24");
    assert_eq!(segment.cors, "*");
    assert_eq!(segment.body, "bild-gross-7");
    // Auch über den Plattform-Host und den Host des Origin, über den die Edge-Server holen.
    for host in ["stream.radio.example", "origin.radio.example"] {
        assert_eq!(
            get(addr, host, &format!("{path}?{query}")).await.status,
            200,
            "{host}"
        );
    }

    let other_variant = get(addr, OUT_HOST, &format!("/video/visador/480p/7.ts?{query}")).await;
    assert_eq!(other_variant.status, 403);
    assert_eq!(other_variant.body, LINK_INVALID);
    // Die Signatur eines Hörfunk-Segments gilt nicht für Bild und umgekehrt: Der Pfad geht in die Signatur ein.
    let audio_signed = signed("/hls/visador/720p/7.ts", SESSION, now() + 60);
    let crossed = audio_signed.replacen("/hls/", "/video/", 1);
    assert_eq!(get(addr, OUT_HOST, &crossed).await.status, 403);
    let expired = get(
        addr,
        OUT_HOST,
        &signed("/video/visador/720p/7.ts", SESSION, now() - 1),
    )
    .await;
    assert_eq!(expired.status, 403);
    assert_eq!(expired.body, LINK_EXPIRED);
    assert_eq!(expired.cache_control, "no-store");
    let unsigned = get(addr, OUT_HOST, "/video/visador/720p/7.ts").await;
    assert_eq!(unsigned.status, 403);
    let gone = get(
        addr,
        OUT_HOST,
        &signed("/video/visador/720p/5.ts", SESSION, now() + 60),
    )
    .await;
    assert_eq!(
        gone.status, 404,
        "ein Segment, das die Annahme schon entfernt hat"
    );

    // Ohne Sitzungsschlüssel bekommt die Liste einer Qualität einen eigenen.
    let alone = get(addr, OUT_HOST, "/video/480p.m3u8").await;
    let (_, params) = link_parts(&segment_links(&alone.body)[0]);
    assert_eq!(params[0].1.len(), 22);
    assert_ne!(params[0].1, SESSION);
}

#[tokio::test]
async fn video_media_playlist_points_to_active_edge() {
    let root = hls_root();
    video_root(root.path());
    let addr = balancer(video_table(120), &["edge-a1b2c3d4"], root.path(), Some(KEY)).await;
    let media = get(
        addr,
        OUT_HOST,
        &format!("/video/480p.m3u8?session={SESSION}"),
    )
    .await;
    let links = segment_links(&media.body);
    assert_eq!(links.len(), 2);
    assert!(
        links[0].starts_with(
            "https://edge-a1b2c3d4.edge.radio.example/video/visador/480p/6.ts?session="
        ),
        "{}",
        links[0]
    );
    // Die Hauptliste bleibt beim Sender: Nur Segmente gehen über die Edge-Server.
    let master = get(addr, OUT_HOST, "/video/live.m3u8").await;
    assert!(!master.body.contains("edge-a1b2c3d4"), "{}", master.body);
}

#[tokio::test]
async fn video_offline_answers_404_with_text() {
    let root = hls_root();
    video_root(root.path());
    let addr = balancer(video_table(120), &[], root.path(), Some(KEY)).await;
    assert_eq!(get(addr, OUT_HOST, "/video/live.m3u8").await.status, 200);

    // Seit mehr als einer Listenlänge (6 Segmente je 4 s) kam nichts: Der Sender überträgt nicht.
    age_video_lists(root.path(), 25);
    let stale = get(addr, OUT_HOST, "/video/live.m3u8").await;
    assert_eq!(stale.status, 404);
    assert_eq!(
        stale.body,
        "Der Sender überträgt gerade kein Bild. Versuch es später noch einmal.\n"
    );
    assert_eq!(stale.body, VIDEO_OFFLINE);
    assert_eq!(stale.content_type, "text/plain; charset=utf-8");
    assert_eq!(stale.cache_control, "no-store");
    assert_eq!(stale.cors, "*", "der Player liest auch die Ablehnung");
    // Wer schon zusieht, behält seine Liste über eine kurze Unterbrechung: Sie läuft danach weiter.
    let media = get(
        addr,
        OUT_HOST,
        &format!("/video/720p.m3u8?session={SESSION}"),
    )
    .await;
    assert_eq!(media.status, 200);
    assert_eq!(segment_links(&media.body).len(), 2);
    age_video_lists(root.path(), 23);
    assert_eq!(
        get(addr, OUT_HOST, "/video/live.m3u8").await.status,
        200,
        "innerhalb der Listenlänge"
    );

    // Die Annahme hat den Ordner geleert.
    std::fs::remove_dir_all(root.path().join("video/visador")).unwrap();
    for path in ["/video/live.m3u8", "/video/720p.m3u8"] {
        let answer = get(addr, OUT_HOST, path).await;
        assert_eq!(answer.status, 404, "{path}");
        assert_eq!(answer.body, VIDEO_OFFLINE, "{path}");
    }

    // Andere Fristen aus den Einstellungen gelten: 2 Segmente je 10 s.
    video_root(root.path());
    let mut slow = video_table(120);
    slow.hls_settings.segment_seconds = 10;
    slow.hls_settings.playlist_segments = 2;
    let slow_addr = balancer(slow, &[], root.path(), Some(KEY)).await;
    age_video_lists(root.path(), 19);
    assert_eq!(
        get(slow_addr, OUT_HOST, "/video/live.m3u8").await.status,
        200
    );
    age_video_lists(root.path(), 21);
    assert_eq!(
        get(slow_addr, OUT_HOST, "/video/live.m3u8").await.status,
        404
    );
}

#[tokio::test]
async fn video_is_404_without_channel_or_key() {
    let root = hls_root();
    video_root(root.path());
    // Der Sender hat Video ausgeschaltet: Die Tabelle nennt ihn nicht, auch wenn noch Dateien liegen.
    let off = balancer(table(120), &[], root.path(), Some(KEY)).await;
    for path in ["/video/live.m3u8", "/video/720p.m3u8"] {
        let answer = get(off, OUT_HOST, path).await;
        assert_eq!(answer.status, 404, "{path}");
        assert_eq!(answer.body, NOT_FOUND, "{path}");
    }
    let segment = signed("/video/visador/720p/7.ts", SESSION, now() + 60);
    assert_eq!(get(off, OUT_HOST, &segment).await.status, 404);

    // Ohne Schlüssel für die Links gibt es weder Listen noch Segmente.
    let keyless = balancer(video_table(120), &[], root.path(), None).await;
    assert_eq!(get(keyless, OUT_HOST, "/video/live.m3u8").await.status, 404);
    assert_eq!(get(keyless, OUT_HOST, &segment).await.status, 404);

    // Listen gibt es nur auf der Adresse des Senders.
    let on = balancer(video_table(120), &[], root.path(), Some(KEY)).await;
    assert_eq!(
        get(on, "wismar.out.radio.example", "/video/live.m3u8")
            .await
            .status,
        404
    );
    assert_eq!(
        get(on, "stream.radio.example", "/video/live.m3u8")
            .await
            .status,
        404
    );
    assert_eq!(
        get(on, "wismar.out.radio.example", &segment).await.status,
        404
    );
}

#[tokio::test]
async fn video_paths_cannot_leave_the_station_folder() {
    let root = hls_root();
    video_root(root.path());
    let addr = balancer(video_table(120), &[], root.path(), Some(KEY)).await;
    let cases = [
        "/video/visador/../secret.ts",
        "/video/visador/720p/../../secret.ts",
        "/video/visador/720p/..%2F..%2Fsecret.ts",
        "/video/secret.ts",
        "/video/visador/720p/8.ts.tmp",
        "/video/visador/720p/index.m3u8",
        "/video/visador/master.m3u8",
        "/video/visador/720p/7.aac",
        "/video/visador/.online",
        "/video/visador/720p/x.ts",
        "/video/visador/720p/7.ts/",
        "/video/..m3u8",
        "/video/.online.m3u8",
        "/video/master.m3u8",
        "/video/720p/index.m3u8",
        "/hls/visador/720p/7.ts",
        "/video/visador/aac-96/5.aac",
    ];
    for path in cases {
        let target = if path.ends_with(".m3u8") {
            path.to_owned()
        } else {
            signed(path, SESSION, now() + 60)
        };
        let status = raw_status(addr, OUT_HOST, &target).await;
        assert!(status == 404 || status == 403, "{path}: {status}");
        assert_ne!(status, 200, "{path}");
    }
    // Eine Qualität, die es im Ordner des Senders nicht gibt.
    let missing = get(addr, OUT_HOST, "/video/1080p.m3u8").await;
    assert_eq!(missing.status, 404);
    assert_eq!(missing.body, VIDEO_OFFLINE);
}
