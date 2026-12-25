//! Verbindung zu control: Stand der Edges für die Weboberfläche und Zugangsdaten je Edge.

use crate::error::{brief, network_reason};
use crate::node::NodeState;
use async_trait::async_trait;
use serde::{Deserialize, Serialize};
use std::collections::BTreeMap;
use std::net::IpAddr;
use std::sync::Mutex;
use std::time::Duration;

#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
pub struct NodeReport {
    pub hostname: String,
    pub group: String,
    pub state: NodeState,
    pub since: u64,
    pub addresses: Vec<IpAddr>,
    pub tx_bps: Option<u64>,
    pub rx_bps: Option<u64>,
    pub listeners: Option<u32>,
    /// Hörer je Mount; fehlt ohne aktuelle Messung.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub mounts: Option<BTreeMap<String, u32>>,
    pub message: Option<String>,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
pub struct GroupReport {
    pub name: String,
    pub provisioning: u32,
    pub ready: u32,
    pub active: u32,
    pub draining: u32,
    /// Auslastung der aktiven Server in Prozent; fehlt ohne aktiven Server.
    pub usage_percent: Option<u32>,
    pub message: Option<String>,
}

/// Der ganze Stand in einer Meldung. control ersetzt damit, was es über die Edges weiß.
#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
pub struct Snapshot {
    pub sent_at: u64,
    pub nodes: Vec<NodeReport>,
    pub groups: Vec<GroupReport>,
    pub problems: Vec<String>,
}

#[async_trait]
pub trait EventSink: Send + Sync {
    async fn report(&self, snapshot: &Snapshot) -> Result<(), String>;
}

#[async_trait]
pub trait EdgeCredentials: Send + Sync {
    /// Stellt die Zugangsdaten eines Edge aus und liefert sie als Werte für die cloud-init-Vorlage.
    async fn issue(&self, hostname: &str, group: &str) -> Result<BTreeMap<String, String>, String>;
    /// Macht die Zugangsdaten eines Edge ungültig; unbekannte Edges gelten als erledigt.
    async fn revoke(&self, hostname: &str) -> Result<(), String>;
}

pub struct ControlClient {
    http: reqwest::Client,
    base: String,
    token: String,
}

#[derive(Deserialize)]
struct Issued {
    values: BTreeMap<String, String>,
}

#[derive(Deserialize)]
struct ApiFailure {
    error: Option<ApiError>,
}

#[derive(Deserialize)]
struct ApiError {
    #[serde(default)]
    message: String,
}

impl ControlClient {
    pub fn new(base: &str, token: String, timeout: Duration) -> Result<Self, String> {
        let http = reqwest::Client::builder()
            .timeout(timeout)
            .user_agent("radio-platform-eas")
            .build()
            .map_err(|e| format!("Die Verbindung zu control lässt sich nicht einrichten ({e})."))?;
        Ok(Self {
            http,
            base: base.trim_end_matches('/').to_owned(),
            token,
        })
    }

    async fn send(&self, request: reqwest::RequestBuilder) -> Result<(u16, String), String> {
        let down = |e: reqwest::Error| {
            format!(
                "control antwortet nicht ({}, {}). Prüfe den Dienst control auf dem Origin und CONTROL_URL.",
                self.base,
                network_reason(&e)
            )
        };
        let response = request
            .bearer_auth(&self.token)
            .send()
            .await
            .map_err(down)?;
        let status = response.status().as_u16();
        let body = response.text().await.map_err(down)?;
        Ok((status, body))
    }

    fn refused(&self, action: &str, status: u16, body: &str) -> String {
        if status == 401 || status == 403 {
            return format!(
                "control lehnt das Kennwort von eas ab (HTTP {status}). EAS_CONTROL_TOKEN muss bei control und bei eas gleich sein."
            );
        }
        let reason = serde_json::from_str::<ApiFailure>(body)
            .ok()
            .and_then(|failure| failure.error)
            .map(|error| brief(&error.message))
            .filter(|message| !message.is_empty());
        match reason {
            Some(reason) => format!("control {action} (HTTP {status}): {reason}"),
            None => {
                format!("control {action} (HTTP {status}). Näheres steht im Protokoll von control.")
            }
        }
    }
}

#[async_trait]
impl EventSink for ControlClient {
    async fn report(&self, snapshot: &Snapshot) -> Result<(), String> {
        let url = format!("{}/api/internal/edges/events", self.base);
        match self.send(self.http.post(url).json(snapshot)).await? {
            (200..=299, _) => Ok(()),
            (status, body) => {
                Err(self.refused("nimmt den Stand der Edges nicht an", status, &body))
            }
        }
    }
}

#[async_trait]
impl EdgeCredentials for ControlClient {
    async fn issue(&self, hostname: &str, group: &str) -> Result<BTreeMap<String, String>, String> {
        let url = format!("{}/api/internal/edges/{hostname}/credentials", self.base);
        let request = self
            .http
            .post(url)
            .json(&serde_json::json!({ "group": group }));
        match self.send(request).await? {
            (200..=299, body) => serde_json::from_str::<Issued>(&body)
                .map(|issued| issued.values)
                .map_err(|e| {
                    format!("control liefert die Zugangsdaten für {hostname} in unerwarteter Form ({e}). Prüfe, ob control und eas dieselbe Version haben.")
                }),
            (status, body) => Err(self.refused(
                &format!("stellt keine Zugangsdaten für {hostname} aus"),
                status,
                &body,
            )),
        }
    }

    async fn revoke(&self, hostname: &str) -> Result<(), String> {
        let url = format!("{}/api/internal/edges/{hostname}/credentials", self.base);
        match self.send(self.http.delete(url)).await? {
            (200..=299 | 404, _) => Ok(()),
            (status, body) => Err(self.refused(
                &format!("löscht die Zugangsdaten von {hostname} nicht"),
                status,
                &body,
            )),
        }
    }
}

/// control im Speicher, für Tests.
#[derive(Default)]
pub struct MemoryControl {
    snapshots: Mutex<Vec<Snapshot>>,
    issued: Mutex<Vec<(String, String)>>,
    revoked: Mutex<Vec<String>>,
    failure: Mutex<Option<String>>,
}

impl MemoryControl {
    pub fn new() -> Self {
        Self::default()
    }

    pub fn fail_with(&self, message: &str) {
        *self.failure.lock().unwrap_or_else(|e| e.into_inner()) = Some(message.to_owned());
    }

    pub fn heal(&self) {
        *self.failure.lock().unwrap_or_else(|e| e.into_inner()) = None;
    }

    pub fn snapshots(&self) -> Vec<Snapshot> {
        self.snapshots
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .clone()
    }

    pub fn issued(&self) -> Vec<(String, String)> {
        self.issued
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .clone()
    }

    pub fn revoked(&self) -> Vec<String> {
        self.revoked
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .clone()
    }

    fn check(&self) -> Result<(), String> {
        match &*self.failure.lock().unwrap_or_else(|e| e.into_inner()) {
            Some(message) => Err(message.clone()),
            None => Ok(()),
        }
    }
}

#[async_trait]
impl EventSink for MemoryControl {
    async fn report(&self, snapshot: &Snapshot) -> Result<(), String> {
        self.check()?;
        self.snapshots
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .push(snapshot.clone());
        Ok(())
    }
}

#[async_trait]
impl EdgeCredentials for MemoryControl {
    async fn issue(&self, hostname: &str, group: &str) -> Result<BTreeMap<String, String>, String> {
        self.check()?;
        self.issued
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .push((hostname.to_owned(), group.to_owned()));
        let mut values = BTreeMap::new();
        values.insert("EDGE_TOKEN".to_owned(), format!("test-token-{hostname}"));
        Ok(values)
    }

    async fn revoke(&self, hostname: &str) -> Result<(), String> {
        self.check()?;
        self.revoked
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .push(hostname.to_owned());
        Ok(())
    }
}
