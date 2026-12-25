//! HTTP-Seite des Verteilers: Weiterleitung oder Durchleitung zum Stream, Wiedergabelisten, Statusseiten.

use crate::edge::{parse_policy, Answer, EdgeCache, EdgeRequest, Fetched, POLICY_HEADER};
use crate::edge_pool::EdgePool;
use crate::hls::{HlsSettings, LinkError, SegmentBase};
use crate::proxy_protocol::Cidr;
use crate::refresh::{current, SharedTable};
use crate::routing::{
    normalize, resolve_request, Mode, PlaylistFormat, RoutingTable, StreamEntry, Target,
};
use axum::body::Body;
use axum::extract::{ConnectInfo, Request, State};
use axum::http::{header, HeaderMap, HeaderValue, StatusCode};
use axum::response::{IntoResponse, Response};
use axum::routing::get;
use axum::{Json, Router};
use control_client::Url;
use serde_json::json;
use std::net::{IpAddr, SocketAddr};
use std::sync::Arc;
use std::time::{Duration, Instant, SystemTime, UNIX_EPOCH};
use tracing::warn;

pub const NOT_FOUND: &str =
    "Diesen Stream gibt es nicht. Prüfe die Adresse oder frag beim Sender nach.\n";
pub const UNAVAILABLE: &str =
    "Der Stream ist gerade nicht erreichbar. Versuch es in einer Minute noch einmal.\n";
pub const NO_TABLE: &str =
    "Der Verteiler hat noch keine Tabelle von control. Versuch es in einer Minute noch einmal.\n";
pub const STATUS_UNAVAILABLE: &str =
    "Die Statusseite ist gerade nicht erreichbar. Versuch es in einer Minute noch einmal.\n";
/// Derselbe Satz wie in control: Unter der Adresse gibt es keinen Sender.
pub const EDGE_NO_STATION: &str =
    "Unter dieser Adresse gibt es keinen Sender. Prüfe die Adresse im Einbettungscode.";
pub const EDGE_UNAVAILABLE: &str =
    "Titel und Pegel sind gerade nicht abrufbar. Der Player versucht es von selbst erneut.";

/// Kopfzeilen der Antwort von Icecast, die beim Durchleiten mitgehen.
const PASS_RESPONSE_HEADERS: [&str; 3] = ["content-type", "cache-control", "content-length"];
/// Kopfzeilen des Hörers, die beim Durchleiten mitgehen.
const PASS_REQUEST_HEADERS: [&str; 3] = ["icy-metadata", "user-agent", "range"];

#[derive(Clone)]
pub struct AppState {
    /// Lokaler Port dieses Listeners; zählt für Aliase mit Port.
    pub port: u16,
    pub table: SharedTable,
    pub client: reqwest::Client,
    pub control_url: Url,
    /// Ziel für `proxy`, etwa das interne Icecast; sonst `origin_url` der Tabelle.
    pub proxy_origin: Option<String>,
    /// Kopfzeilen, die Player auf fremden Seiten lesen dürfen (CORS_EXPOSE_HEADERS).
    pub cors_expose: String,
    /// Proxys, deren `X-Forwarded-For` beim Durchleiten als Hörer-Adresse gilt (BALANCER_TRUSTED_PROXIES).
    pub trusted_proxies: Arc<Vec<Cidr>>,
    /// Kurzzeitspeicher für Titel und Pegel aus control; alle Listener teilen ihn.
    pub edge: Arc<EdgeCache>,
    /// So lange wartet der Verteiler auf eine Antwort von control (BALANCER_CONTROL_TIMEOUT).
    pub control_timeout: Duration,
    /// Edge-Server, die Hörer aufnehmen; alle Listener teilen den Stand.
    pub edges: Arc<EdgePool>,
    /// Volume und Schlüssel für HLS; ohne Schlüssel bleibt HLS aus.
    pub hls: Arc<HlsSettings>,
}

/// Adresse des Hörers für durchgeleitete Streams. Kommt die Anfrage von einem vertrauten Proxy, gilt aus dessen
/// `X-Forwarded-For` der letzte Eintrag, der selbst kein vertrauter Proxy ist; nennt die Kette nur vertraute Proxys,
/// gilt ihr erster Eintrag. Von jeder anderen Gegenstelle gilt deren eigene Adresse, damit niemand eine Adresse
/// vortäuschen kann. Unlesbare Einträge beenden die Suche: Dann gilt die Gegenstelle.
pub fn listener_ip(peer: Option<IpAddr>, headers: &HeaderMap, trusted: &[Cidr]) -> Option<IpAddr> {
    let peer = peer?;
    let is_trusted = |ip: IpAddr| trusted.iter().any(|net| net.contains(ip));
    if !is_trusted(peer) {
        return Some(peer);
    }
    let mut chain = Vec::new();
    for value in headers.get_all("x-forwarded-for") {
        let Ok(text) = value.to_str() else {
            return Some(peer);
        };
        for entry in text.split(',').map(str::trim).filter(|e| !e.is_empty()) {
            let Ok(ip) = entry.parse::<IpAddr>() else {
                return Some(peer);
            };
            chain.push(ip);
        }
    }
    chain
        .iter()
        .rev()
        .copied()
        .find(|ip| !is_trusted(*ip))
        .or_else(|| chain.first().copied())
        .or(Some(peer))
}

pub fn upstream_client(connect_timeout: Duration) -> reqwest::Client {
    reqwest::Client::builder()
        .connect_timeout(connect_timeout)
        .redirect(reqwest::redirect::Policy::none())
        .user_agent("radio-platform-balancer")
        .build()
        .unwrap_or_default()
}

pub fn router(state: AppState) -> Router {
    Router::new()
        .route("/healthz", get(|| async { Json(json!({"status": "ok"})) }))
        .fallback(handle)
        .with_state(state)
}

fn text(status: StatusCode, body: &'static str) -> Response {
    (
        status,
        [
            (header::CONTENT_TYPE, "text/plain; charset=utf-8"),
            (header::CACHE_CONTROL, "no-store"),
        ],
        body,
    )
        .into_response()
}

/// Jede Antwort ist für Player auf fremden Seiten lesbar: Weiterleitung, Stream, Playlist, Status und Fehler.
async fn handle(State(state): State<AppState>, request: Request) -> Response {
    let mut response = respond(&state, request).await;
    let headers = response.headers_mut();
    headers.insert("access-control-allow-origin", HeaderValue::from_static("*"));
    if let Ok(value) = HeaderValue::from_str(&state.cors_expose) {
        if !state.cors_expose.is_empty() {
            headers.insert("access-control-expose-headers", value);
        }
    }
    response
}

async fn respond(state: &AppState, request: Request) -> Response {
    let Some(table) = current(&state.table) else {
        return text(StatusCode::SERVICE_UNAVAILABLE, NO_TABLE);
    };
    let host = request
        .headers()
        .get(header::HOST)
        .and_then(|h| h.to_str().ok())
        .or_else(|| request.uri().host())
        .unwrap_or("")
        .to_owned();
    let query = request
        .uri()
        .query()
        .map(|q| format!("?{q}"))
        .unwrap_or_default();
    let peer = request
        .extensions()
        .get::<ConnectInfo<SocketAddr>>()
        .map(|c| c.0.ip());
    let client_ip =
        listener_ip(peer, request.headers(), &state.trusted_proxies).map(|ip| ip.to_string());

    let raw_query = request.uri().query().unwrap_or("");
    if let Some(edge_request) = state.edge.request(&host, request.uri().path(), raw_query) {
        return edge(state, &table, &edge_request).await;
    }
    match resolve_request(&table, &host, state.port, request.uri().path(), raw_query) {
        None => text(StatusCode::NOT_FOUND, NOT_FOUND),
        Some(Target::Stream(entry)) => match entry.mode {
            Mode::Redirect => redirect(state, &table, &entry, &query),
            Mode::Proxy => proxy(state, &table, &entry, &query, request.headers(), client_ip).await,
        },
        Some(Target::Playlist(entry, format)) => playlist(&table, &host, &entry, format),
        Some(Target::HlsMaster { station }) => hls_master(state, &table, &station, raw_query),
        Some(Target::HlsMedia { station, variant }) => {
            hls_media(state, &table, &host, &station, &variant, raw_query).await
        }
        Some(Target::HlsSegment {
            station,
            variant,
            file,
        }) => hls_segment(state, &table, &station, &variant, &file, raw_query).await,
        Some(Target::VideoMaster { station }) => {
            video_master(state, &table, &station, raw_query).await
        }
        Some(Target::VideoMedia { station, variant }) => {
            video_media(state, &table, &host, &station, &variant, raw_query).await
        }
        Some(Target::VideoSegment {
            station,
            variant,
            file,
        }) => video_segment(state, &table, &station, &variant, &file, raw_query).await,
        Some(Target::Status {
            station,
            format,
            stream,
        }) => {
            // Mit festem Stream (Shoutcast, `?sid=`) bekommt control nur diesen Stream; sonst geht die Abfrage mit.
            let query = match stream {
                Some(stream) => format!("?stream={stream}"),
                None => query,
            };
            status(state, &station, &format, &query).await
        }
    }
}

/// Schickt den Hörer zu einem Edge-Server mit freier Bandbreite, sonst zum Origin.
fn redirect(state: &AppState, table: &RoutingTable, entry: &StreamEntry, query: &str) -> Response {
    let edge = state.edges.pick(Instant::now());
    let location = format!(
        "{}{}{}",
        edge.as_deref()
            .unwrap_or(&table.origin_url)
            .trim_end_matches('/'),
        entry.mount,
        query
    );
    match HeaderValue::from_str(&location) {
        Ok(value) => (
            StatusCode::FOUND,
            [
                (header::LOCATION, value),
                (header::CACHE_CONTROL, HeaderValue::from_static("no-store")),
            ],
        )
            .into_response(),
        Err(_) => text(StatusCode::SERVICE_UNAVAILABLE, UNAVAILABLE),
    }
}

async fn proxy(
    state: &AppState,
    table: &RoutingTable,
    entry: &StreamEntry,
    query: &str,
    headers: &HeaderMap,
    client_ip: Option<String>,
) -> Response {
    let origin = state.proxy_origin.as_deref().unwrap_or(&table.origin_url);
    let url = format!("{}{}{}", origin.trim_end_matches('/'), entry.mount, query);
    let mut upstream = state.client.get(&url);
    for name in PASS_REQUEST_HEADERS {
        if let Some(value) = headers.get(name) {
            upstream = upstream.header(name, value);
        }
    }
    if let Some(ip) = client_ip {
        upstream = upstream.header("x-forwarded-for", ip);
    }
    let response = match upstream.send().await {
        Ok(response) if response.status().is_success() => response,
        Ok(response) => {
            warn!(
                "Origin antwortet für {} mit {}.",
                entry.mount,
                response.status()
            );
            return text(StatusCode::SERVICE_UNAVAILABLE, UNAVAILABLE);
        }
        Err(e) => {
            warn!("Origin für {} nicht erreichbar: {e}", entry.mount);
            return text(StatusCode::SERVICE_UNAVAILABLE, UNAVAILABLE);
        }
    };
    let mut out = Response::builder().status(response.status().as_u16());
    for (name, value) in response.headers() {
        let name_str = name.as_str();
        if PASS_RESPONSE_HEADERS.contains(&name_str)
            || name_str.starts_with("icy-")
            || name_str.starts_with("ice-")
        {
            out = out.header(name_str, value.as_bytes());
        }
    }
    out.body(Body::from_stream(response.bytes_stream()))
        .unwrap_or_else(|_| text(StatusCode::SERVICE_UNAVAILABLE, UNAVAILABLE))
}

/// Wiedergabeliste. Auf der Hörer-Adresse eines Senders (`<kürzel>.<out_domain>`) zeigt sie auf diese Adresse,
/// sonst auf den Plattform-Host.
fn playlist(
    table: &RoutingTable,
    host: &str,
    entry: &StreamEntry,
    format: PlaylistFormat,
) -> Response {
    let url = if table.out_station(host).is_some() {
        format!("https://{}/{}", normalize(host, "/").0, entry.stream)
    } else {
        format!("https://{}{}", table.platform_host, entry.mount)
    };
    // Steuerzeichen im Namen dürfen keine zusätzlichen Zeilen in die Liste schreiben.
    let title: String = if entry.name.is_empty() {
        entry.station.clone()
    } else {
        entry.name.clone()
    }
    .chars()
    .map(|c| if c.is_control() { ' ' } else { c })
    .collect();
    let (content_type, body) = match format {
        PlaylistFormat::M3u => ("audio/x-mpegurl; charset=utf-8", format!("#EXTM3U\n#EXTINF:-1,{title}\n{url}\n")),
        PlaylistFormat::Pls => ("audio/x-scpls; charset=utf-8", format!("[playlist]\nNumberOfEntries=1\nFile1={url}\nTitle1={title}\nLength1=-1\nVersion=2\n")),
    };
    (
        StatusCode::OK,
        [
            (header::CONTENT_TYPE, content_type),
            (header::CACHE_CONTROL, "no-store"),
        ],
        body,
    )
        .into_response()
}

fn hls_playlist(body: String) -> Response {
    (
        StatusCode::OK,
        [
            (header::CONTENT_TYPE, crate::hls::PLAYLIST_CONTENT_TYPE),
            (header::CACHE_CONTROL, "no-store"),
        ],
        body,
    )
        .into_response()
}

/// Hauptliste mit einem neuen Sitzungsschlüssel. Verbreitungsweg und Player aus der Adresse gehen in die Adressen
/// der Medienlisten, damit die Statistik sie wie bei Icecast kennt.
fn hls_master(state: &AppState, table: &RoutingTable, station: &str, query: &str) -> Response {
    let (Some(_), Some(variants)) = (&state.hls.key, table.hls_variants(station)) else {
        return text(StatusCode::NOT_FOUND, NOT_FOUND);
    };
    let Some(session) = crate::hls::new_session() else {
        warn!("Das System liefert keinen Zufall für den Sitzungsschlüssel der Hauptliste von {station}.");
        return text(StatusCode::SERVICE_UNAVAILABLE, UNAVAILABLE);
    };
    hls_playlist(crate::hls::master_playlist(
        variants,
        &session,
        &crate::hls::carried_query(query),
    ))
}

/// Hauptliste eines Senders mit Video: die Liste der Annahme, je Qualität mit der Adresse ihrer Medienliste und einem
/// neuen Sitzungsschlüssel. Kam seit einer Listenlänge kein Segment mehr, überträgt der Sender nicht.
async fn video_master(
    state: &AppState,
    table: &RoutingTable,
    station: &str,
    query: &str,
) -> Response {
    if state.hls.key.is_none() {
        return text(StatusCode::NOT_FOUND, NOT_FOUND);
    }
    let root = &state.hls.video_root;
    let source = match crate::hls_files::read_video_master(root, station).await {
        Ok(source) => source,
        Err(e) if e.kind() == std::io::ErrorKind::NotFound => {
            return text(StatusCode::NOT_FOUND, crate::hls::VIDEO_OFFLINE);
        }
        Err(e) => {
            warn!("Die Hauptliste für Video von {station} ist nicht lesbar: {e}. Prüfe das Volume für Video im Verteiler.");
            return text(StatusCode::SERVICE_UNAVAILABLE, UNAVAILABLE);
        }
    };
    let variants = crate::hls::video_master_variants(&source);
    let window = Duration::from_secs(table.hls_settings.segment_max_age());
    match crate::hls_files::video_list_age(root, station, variants).await {
        Some(age) if age <= window => {}
        _ => return text(StatusCode::NOT_FOUND, crate::hls::VIDEO_OFFLINE),
    }
    let Some(session) = crate::hls::new_session() else {
        warn!("Das System liefert keinen Zufall für den Sitzungsschlüssel der Hauptliste von {station}.");
        return text(StatusCode::SERVICE_UNAVAILABLE, UNAVAILABLE);
    };
    hls_playlist(crate::hls::rewrite_video_master(
        &source,
        &session,
        &crate::hls::carried_query(query),
    ))
}

/// Medienliste einer Qualität mit Bild, je Segment mit signiertem Link wie beim Hörfunk.
async fn video_media(
    state: &AppState,
    table: &RoutingTable,
    host: &str,
    station: &str,
    variant: &str,
    query: &str,
) -> Response {
    let Some(key) = &state.hls.key else {
        return text(StatusCode::NOT_FOUND, NOT_FOUND);
    };
    let source = match crate::hls_files::read_video_playlist(
        &state.hls.video_root,
        station,
        variant,
    )
    .await
    {
        Ok(source) => source,
        Err(e) if e.kind() == std::io::ErrorKind::NotFound => {
            return text(StatusCode::NOT_FOUND, crate::hls::VIDEO_OFFLINE);
        }
        Err(e) => {
            warn!("Die Liste für Video {station}/{variant} ist nicht lesbar: {e}. Prüfe das Volume für Video im Verteiler.");
            return text(StatusCode::SERVICE_UNAVAILABLE, UNAVAILABLE);
        }
    };
    let Some((session, base, expires)) =
        media_link_parts(state, table, host, station, variant, query)
    else {
        return text(StatusCode::SERVICE_UNAVAILABLE, UNAVAILABLE);
    };
    let carried = crate::hls::carried_query(query);
    hls_playlist(crate::hls::rewrite_video_playlist(&source, &base, |path| {
        format!(
            "session={session}&expires={expires}&signature={}{carried}",
            crate::hls::sign(key, path, &session, expires)
        )
    }))
}

/// Segment mit Bild aus dem Volume der Annahme, nur mit gültigem Link.
async fn video_segment(
    state: &AppState,
    table: &RoutingTable,
    station: &str,
    variant: &str,
    file: &str,
    query: &str,
) -> Response {
    let Some(key) = &state.hls.key else {
        return text(StatusCode::NOT_FOUND, NOT_FOUND);
    };
    let path = crate::hls::video_segment_path(station, variant, file);
    if let Some(refusal) = link_refusal(key, &path, query) {
        return refusal;
    }
    match crate::hls_files::read_video_segment(&state.hls.video_root, station, variant, file).await
    {
        Ok(data) => segment_response(table, crate::hls::VIDEO_SEGMENT_CONTENT_TYPE, data),
        // Die Annahme hat das Segment schon entfernt, oder es gab es nie.
        Err(e) if e.kind() == std::io::ErrorKind::NotFound => {
            text(StatusCode::NOT_FOUND, NOT_FOUND)
        }
        Err(e) => {
            warn!("Das Segment {path} ist nicht lesbar: {e}. Prüfe das Volume für Video im Verteiler.");
            text(StatusCode::SERVICE_UNAVAILABLE, UNAVAILABLE)
        }
    }
}

/// Sitzungsschlüssel, Ziel der Segmentlinks und Frist für eine Medienliste. Ohne brauchbaren Sitzungsschlüssel
/// bekommt der Abruf einen neuen: So spielt die Liste einer Qualität auch allein. `None`, wenn das System keinen
/// Zufall liefert.
fn media_link_parts(
    state: &AppState,
    table: &RoutingTable,
    host: &str,
    station: &str,
    variant: &str,
    query: &str,
) -> Option<(String, SegmentBase, u64)> {
    let session = match crate::hls::query_value(query, "session") {
        Some(session) if crate::hls::valid_session(session) => session.to_owned(),
        _ => crate::hls::new_session()?,
    };
    let base = SegmentBase {
        base_url: state
            .edges
            .pick(Instant::now())
            .unwrap_or_else(|| format!("https://{}", normalize(host, "/").0)),
        station: station.to_owned(),
        variant: variant.to_owned(),
    };
    let expires = unix_now().saturating_add(table.hls_settings.link_ttl_seconds);
    Some((session, base, expires))
}

/// Prüft Sitzungsschlüssel, Frist und Signatur eines Segmentlinks. `Some` ist die Ablehnung für den Abrufer.
fn link_refusal(key: &[u8], path: &str, query: &str) -> Option<Response> {
    let checked = match (
        crate::hls::query_value(query, "session"),
        crate::hls::query_value(query, "expires").and_then(crate::hls::parse_expires),
        crate::hls::query_value(query, "signature"),
    ) {
        (Some(session), Some(expires), Some(signature)) if crate::hls::valid_session(session) => {
            crate::hls::verify(key, path, session, expires, signature, unix_now())
        }
        _ => Err(LinkError::Invalid),
    };
    match checked {
        Ok(()) => None,
        Err(LinkError::Expired) => Some(text(StatusCode::FORBIDDEN, crate::hls::LINK_EXPIRED)),
        Err(LinkError::Invalid) => Some(text(StatusCode::FORBIDDEN, crate::hls::LINK_INVALID)),
    }
}

/// Ein Segment darf so lange in Zwischenspeichern liegen, wie die Wiedergabeliste lang ist.
fn segment_response(table: &RoutingTable, content_type: &'static str, data: Vec<u8>) -> Response {
    let cache = format!("public, max-age={}", table.hls_settings.segment_max_age());
    Response::builder()
        .status(StatusCode::OK)
        .header(header::CONTENT_TYPE, content_type)
        .header(header::CACHE_CONTROL, cache)
        .body(Body::from(data))
        .unwrap_or_else(|_| text(StatusCode::SERVICE_UNAVAILABLE, UNAVAILABLE))
}

/// Medienliste einer Qualität: die Liste des Encoders, je Segment mit signiertem Link auf einen Edge-Server mit freier
/// Bandbreite, sonst auf die Adresse, unter der die Liste abgerufen wurde.
async fn hls_media(
    state: &AppState,
    table: &RoutingTable,
    host: &str,
    station: &str,
    variant: &str,
    query: &str,
) -> Response {
    let Some(key) = &state.hls.key else {
        return text(StatusCode::NOT_FOUND, NOT_FOUND);
    };
    let source = match crate::hls_files::read_playlist(&state.hls.root, station, variant).await {
        Ok(source) => source,
        Err(e) if e.kind() == std::io::ErrorKind::NotFound => {
            return text(StatusCode::SERVICE_UNAVAILABLE, crate::hls::STARTING);
        }
        Err(e) => {
            warn!("Die HLS-Liste {station}/{variant} ist nicht lesbar: {e}. Prüfe das Volume für HLS im Verteiler.");
            return text(StatusCode::SERVICE_UNAVAILABLE, UNAVAILABLE);
        }
    };
    let Some((session, base, expires)) =
        media_link_parts(state, table, host, station, variant, query)
    else {
        return text(StatusCode::SERVICE_UNAVAILABLE, UNAVAILABLE);
    };
    let carried = crate::hls::carried_query(query);
    hls_playlist(crate::hls::rewrite_media_playlist(&source, &base, |path| {
        format!(
            "session={session}&expires={expires}&signature={}{carried}",
            crate::hls::sign(key, path, &session, expires)
        )
    }))
}

/// Segment aus dem Volume, nur mit gültigem Link.
async fn hls_segment(
    state: &AppState,
    table: &RoutingTable,
    station: &str,
    variant: &str,
    file: &str,
    query: &str,
) -> Response {
    let Some(key) = &state.hls.key else {
        return text(StatusCode::NOT_FOUND, NOT_FOUND);
    };
    let path = crate::hls::segment_path(station, variant, file);
    if let Some(refusal) = link_refusal(key, &path, query) {
        return refusal;
    }
    match crate::hls_files::read_segment(&state.hls.root, station, variant, file).await {
        Ok(data) => segment_response(table, crate::hls::SEGMENT_CONTENT_TYPE, data),
        // Der Encoder hat das Segment schon entfernt, oder es gab es nie.
        Err(e) if e.kind() == std::io::ErrorKind::NotFound => {
            text(StatusCode::NOT_FOUND, NOT_FOUND)
        }
        Err(e) => {
            warn!("Das HLS-Segment {path} ist nicht lesbar: {e}. Prüfe das Volume für HLS im Verteiler.");
            text(StatusCode::SERVICE_UNAVAILABLE, UNAVAILABLE)
        }
    }
}

fn unix_now() -> u64 {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map(|d| d.as_secs())
        .unwrap_or(0)
}

/// Fehler in der Form, die der Player von control kennt: `{"error": {"code": "...", "message": "..."}}`.
fn json_error(status: StatusCode, code: &str, message: &str) -> Response {
    (
        status,
        [(header::CACHE_CONTROL, "no-store")],
        Json(json!({"error": {"code": code, "message": message}})),
    )
        .into_response()
}

/// Titel und Pegel des Players: aus dem Kurzzeitspeicher oder einmal je Frist von control.
async fn edge(state: &AppState, table: &RoutingTable, request: &EdgeRequest) -> Response {
    if table.listener_station(&request.host).is_none() {
        return json_error(StatusCode::NOT_FOUND, "station_not_found", EDGE_NO_STATION);
    }
    let answer = state
        .edge
        .get_or_fetch(&request.key, || fetch_from_control(state, request))
        .await;
    let answer = match answer {
        Ok(answer) => answer,
        Err(problem) => {
            warn!(
                "control liefert {} für {} nicht: {problem}",
                request.upstream, request.host
            );
            return json_error(
                StatusCode::SERVICE_UNAVAILABLE,
                "control_unavailable",
                EDGE_UNAVAILABLE,
            );
        }
    };
    let mut out = Response::builder().status(answer.status);
    if let Some(value) = answer.content_type {
        out = out.header(header::CONTENT_TYPE, value);
    }
    out.header(
        header::CACHE_CONTROL,
        answer
            .cache_control
            .unwrap_or_else(|| HeaderValue::from_static("no-store")),
    )
    .body(Body::from(answer.body))
    .unwrap_or_else(|_| {
        json_error(
            StatusCode::SERVICE_UNAVAILABLE,
            "control_unavailable",
            EDGE_UNAVAILABLE,
        )
    })
}

/// Holt eine Antwort bei control. Die Adresse des Hörers geht als `Host` mit, darüber ordnet control den Sender zu.
async fn fetch_from_control(state: &AppState, request: &EdgeRequest) -> Result<Fetched, String> {
    let url = state
        .control_url
        .join(&request.upstream)
        .map_err(|e| format!("Adresse bei control nicht lesbar: {e}"))?;
    let response = state
        .client
        .get(url)
        .header(header::HOST, request.host.as_str())
        .timeout(state.control_timeout)
        .send()
        .await
        .map_err(|e| format!("control antwortet nicht: {e}"))?;
    let status = response.status().as_u16();
    let content_type = response.headers().get(header::CONTENT_TYPE).cloned();
    let cache_control = response.headers().get(header::CACHE_CONTROL).cloned();
    let policy = response
        .headers()
        .get(POLICY_HEADER)
        .and_then(|value| value.to_str().ok())
        .and_then(parse_policy);
    let body = response
        .bytes()
        .await
        .map_err(|e| format!("Antwort von control bricht ab: {e}"))?;
    Ok(Fetched {
        answer: Answer {
            status,
            content_type,
            cache_control,
            body,
        },
        policy,
    })
}

async fn status(state: &AppState, station: &str, format: &str, query: &str) -> Response {
    let Ok(url) = state
        .control_url
        .join(&format!("/status/{station}/{format}{query}"))
    else {
        return text(StatusCode::NOT_FOUND, NOT_FOUND);
    };
    let response = match state
        .client
        .get(url)
        .timeout(state.control_timeout)
        .send()
        .await
    {
        Ok(response) => response,
        Err(e) => {
            warn!("Statusseite {station}/{format} nicht erreichbar: {e}");
            return text(StatusCode::SERVICE_UNAVAILABLE, STATUS_UNAVAILABLE);
        }
    };
    let status = response.status().as_u16();
    let content_type = response
        .headers()
        .get(header::CONTENT_TYPE)
        .cloned()
        .unwrap_or_else(|| HeaderValue::from_static("text/plain; charset=utf-8"));
    match response.bytes().await {
        Ok(body) => Response::builder()
            .status(status)
            .header(header::CONTENT_TYPE, content_type)
            .header(header::CACHE_CONTROL, "no-store")
            .header("access-control-allow-origin", "*")
            .body(Body::from(body))
            .unwrap_or_else(|_| text(StatusCode::SERVICE_UNAVAILABLE, STATUS_UNAVAILABLE)),
        Err(_) => text(StatusCode::SERVICE_UNAVAILABLE, STATUS_UNAVAILABLE),
    }
}
