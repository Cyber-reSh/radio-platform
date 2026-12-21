//! HTTP-Seite des Verteilers: Weiterleitung oder Durchleitung zum Stream, Wiedergabelisten, Statusseiten.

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
use std::time::Duration;
use tracing::warn;

pub const NOT_FOUND: &str =
    "Diesen Stream gibt es nicht. Prüfe die Adresse oder frag beim Sender nach.\n";
pub const UNAVAILABLE: &str =
    "Der Stream ist gerade nicht erreichbar. Versuch es in einer Minute noch einmal.\n";
pub const NO_TABLE: &str =
    "Der Verteiler hat noch keine Tabelle von control. Versuch es in einer Minute noch einmal.\n";
pub const STATUS_UNAVAILABLE: &str =
    "Die Statusseite ist gerade nicht erreichbar. Versuch es in einer Minute noch einmal.\n";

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
    match resolve_request(&table, &host, state.port, request.uri().path(), raw_query) {
        None => text(StatusCode::NOT_FOUND, NOT_FOUND),
        Some(Target::Stream(entry)) => match entry.mode {
            Mode::Redirect => redirect(&table, &entry, &query),
            Mode::Proxy => proxy(state, &table, &entry, &query, request.headers(), client_ip).await,
        },
        Some(Target::Playlist(entry, format)) => playlist(&table, &host, &entry, format),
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

fn redirect(table: &RoutingTable, entry: &StreamEntry, query: &str) -> Response {
    let location = format!(
        "{}{}{}",
        table.origin_url.trim_end_matches('/'),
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
        .timeout(Duration::from_secs(10))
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
