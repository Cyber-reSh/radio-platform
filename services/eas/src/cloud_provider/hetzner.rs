//! Hetzner Cloud über die öffentliche API (Server anlegen, löschen, auflisten).

use super::{CloudNode, CloudProvider, NodeSpec, LABEL_GROUP, LABEL_ROLE, LABEL_ROLE_EDGE};
use crate::error::{brief, network_reason, ErrorKind, ProviderError};
use async_trait::async_trait;
use serde::de::DeserializeOwned;
use serde::Deserialize;
use std::collections::HashMap;
use std::net::{IpAddr, Ipv6Addr};
use std::time::Duration;

pub const DEFAULT_API_URL: &str = "https://api.hetzner.cloud/v1";
/// Mehr Seiten liest `list_nodes` nicht; bei 50 Servern je Seite reicht das für jede sinnvolle Größe.
const MAX_PAGES: u32 = 40;

#[derive(Debug, Clone)]
pub struct HetznerConfig {
    pub api_url: String,
    pub token: String,
    pub image: String,
    pub ssh_keys: Vec<String>,
    pub timeout: Duration,
}

pub struct Hetzner {
    http: reqwest::Client,
    config: HetznerConfig,
}

#[derive(Deserialize)]
struct ErrorEnvelope {
    error: Option<ApiError>,
}

#[derive(Deserialize)]
struct ApiError {
    #[serde(default)]
    code: String,
    #[serde(default)]
    message: String,
}

#[derive(Deserialize)]
struct ServerEnvelope {
    server: Server,
}

#[derive(Deserialize)]
struct ServerList {
    servers: Vec<Server>,
    meta: Option<Meta>,
}

#[derive(Deserialize)]
struct Meta {
    pagination: Option<Pagination>,
}

#[derive(Deserialize)]
struct Pagination {
    next_page: Option<u32>,
}

#[derive(Deserialize)]
struct Server {
    id: u64,
    name: String,
    #[serde(default)]
    labels: HashMap<String, String>,
    #[serde(default)]
    public_net: PublicNet,
}

#[derive(Deserialize, Default)]
struct PublicNet {
    ipv4: Option<Address>,
    ipv6: Option<Address>,
}

#[derive(Deserialize)]
struct Address {
    ip: String,
}

impl Hetzner {
    pub fn new(config: HetznerConfig) -> Result<Self, ProviderError> {
        let http = reqwest::Client::builder()
            .timeout(config.timeout)
            .user_agent("radio-platform-eas")
            .build()
            .map_err(|e| {
                ProviderError::new(
                    ErrorKind::Rejected,
                    format!("Die Verbindung zu Hetzner lässt sich nicht einrichten ({e})."),
                )
            })?;
        Ok(Self { http, config })
    }

    fn url(&self, path: &str) -> String {
        format!("{}{path}", self.config.api_url.trim_end_matches('/'))
    }

    async fn send(&self, request: reqwest::RequestBuilder) -> Result<(u16, String), ProviderError> {
        let response = request
            .bearer_auth(&self.config.token)
            .send()
            .await
            .map_err(|e| unreachable(&e))?;
        let status = response.status().as_u16();
        let body = response.text().await.map_err(|e| unreachable(&e))?;
        Ok((status, body))
    }
}

fn unreachable(error: &reqwest::Error) -> ProviderError {
    ProviderError::new(
        ErrorKind::Unavailable,
        format!(
            "Hetzner ist nicht erreichbar ({}). Prüfe die Verbindung des Origin nach außen und status.hetzner.com.",
            network_reason(error)
        ),
    )
}

fn decode<T: DeserializeOwned>(status: u16, body: &str) -> Result<T, ProviderError> {
    if !(200..300).contains(&status) {
        return Err(explain(status, body));
    }
    serde_json::from_str(body).map_err(|e| {
        ProviderError::new(
            ErrorKind::Unavailable,
            format!("Hetzner antwortet mit unerwartetem Inhalt (HTTP {status}, {e}). eas versucht es erneut."),
        )
    })
}

/// Übersetzt eine Fehlerantwort von Hetzner in eine Meldung mit Ursache und nächstem Schritt.
pub fn explain(status: u16, body: &str) -> ProviderError {
    let api = serde_json::from_str::<ErrorEnvelope>(body)
        .ok()
        .and_then(|envelope| envelope.error);
    let code = api.as_ref().map_or("", |e| e.code.as_str());
    let detail = match &api {
        Some(e) if !e.code.is_empty() => {
            format!("HTTP {status}, {}: {}", e.code, brief(&e.message))
        }
        _ => format!("HTTP {status}"),
    };
    match (status, code) {
        (_, "resource_limit_exceeded") => ProviderError::new(
            ErrorKind::Limit,
            "Hetzner legt keinen weiteren Server an: Das Limit des Projekts ist erreicht (resource_limit_exceeded). Erhöhe das Limit in der Hetzner Cloud Console oder senke die Höchstzahl der Knotengruppe.",
        ),
        (_, "resource_unavailable" | "placement_error") => ProviderError::new(
            ErrorKind::Limit,
            format!("Hetzner hat den Servertyp am Standort gerade nicht frei ({code}). Wähle in der Knotengruppe einen anderen Servertyp oder Standort."),
        ),
        (401 | 403, _) | (_, "unauthorized" | "forbidden") => ProviderError::new(
            ErrorKind::Auth,
            format!("Hetzner lehnt den Zugang ab ({detail}). Prüfe HCLOUD_TOKEN im Tresor und in der Umgebung von eas; das Token braucht Lese- und Schreibrecht im Projekt."),
        ),
        (429, _) | (_, "rate_limit_exceeded") => ProviderError::new(
            ErrorKind::Unavailable,
            format!("Hetzner bremst die Anfragen ({detail}). eas versucht es mit Abstand erneut."),
        ),
        (500..=599, _) => ProviderError::new(
            ErrorKind::Unavailable,
            format!("Hetzner antwortet mit einem Serverfehler ({detail}). eas versucht es erneut; den Stand zeigt status.hetzner.com."),
        ),
        _ => ProviderError::new(
            ErrorKind::Rejected,
            format!("Hetzner lehnt die Anfrage ab ({detail}). Prüfe Servertyp und Standort der Knotengruppe sowie EAS_HCLOUD_IMAGE und EAS_HCLOUD_SSH_KEYS."),
        ),
    }
}

/// Hetzner nennt bei IPv6 das Netz (`2a01:db8:1:2::/64`); der Server selbst hat darin die Adresse `::1`.
fn node_from(server: Server) -> CloudNode {
    let mut addresses = Vec::new();
    if let Some(v4) = server
        .public_net
        .ipv4
        .as_ref()
        .and_then(|a| parse_address(&a.ip))
    {
        addresses.push(v4);
    }
    if let Some(IpAddr::V6(network)) = server
        .public_net
        .ipv6
        .as_ref()
        .and_then(|a| parse_address(&a.ip))
    {
        let mut segments = network.segments();
        if segments[4..] == [0, 0, 0, 0] {
            segments[7] = 1;
        }
        addresses.push(IpAddr::V6(Ipv6Addr::from(segments)));
    }
    CloudNode {
        id: server.id.to_string(),
        group: server.labels.get(LABEL_GROUP).cloned().unwrap_or_default(),
        hostname: server.name,
        addresses,
    }
}

#[async_trait]
impl CloudProvider for Hetzner {
    async fn create_node(&self, spec: &NodeSpec) -> Result<CloudNode, ProviderError> {
        let body = serde_json::json!({
            "name": spec.hostname,
            "server_type": spec.server_type,
            "location": spec.location,
            "image": self.config.image,
            "ssh_keys": self.config.ssh_keys,
            "labels": { LABEL_ROLE: LABEL_ROLE_EDGE, LABEL_GROUP: spec.group },
            "user_data": spec.user_data,
            "start_after_create": true,
            "public_net": { "enable_ipv4": true, "enable_ipv6": true },
        });
        let (status, text) = self
            .send(self.http.post(self.url("/servers")).json(&body))
            .await?;
        let envelope: ServerEnvelope = decode(status, &text)?;
        Ok(node_from(envelope.server))
    }

    async fn delete_node(&self, id: &str) -> Result<(), ProviderError> {
        let (status, text) = self
            .send(self.http.delete(self.url(&format!("/servers/{id}"))))
            .await?;
        if (200..300).contains(&status) || status == 404 {
            Ok(())
        } else {
            Err(explain(status, &text))
        }
    }

    async fn list_nodes(&self) -> Result<Vec<CloudNode>, ProviderError> {
        let selector = format!("{LABEL_ROLE}={LABEL_ROLE_EDGE}");
        let mut nodes = Vec::new();
        let mut page = 1;
        for _ in 0..MAX_PAGES {
            let request = self.http.get(self.url("/servers")).query(&[
                ("label_selector", selector.as_str()),
                ("page", &page.to_string()),
                ("per_page", "50"),
            ]);
            let (status, text) = self.send(request).await?;
            let list: ServerList = decode(status, &text)?;
            nodes.extend(list.servers.into_iter().map(node_from));
            match list
                .meta
                .and_then(|m| m.pagination)
                .and_then(|p| p.next_page)
            {
                Some(next) if next > page => page = next,
                _ => break,
            }
        }
        Ok(nodes)
    }
}

fn parse_address(text: &str) -> Option<IpAddr> {
    text.split('/').next()?.trim().parse().ok()
}
