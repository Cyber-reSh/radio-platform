//! Schmale Anbindung an Consul auf dem Origin: Schlüssel-Wert-Speicher und Dienste des Agenten.

use crate::error::{brief, network_reason};
use base64::Engine;
use serde::{Deserialize, Serialize};
use std::collections::BTreeMap;
use std::time::Duration;

#[derive(Debug, Clone)]
pub struct Consul {
    http: reqwest::Client,
    address: String,
    token: Option<String>,
}

#[derive(Deserialize)]
struct Entry {
    #[serde(rename = "Key")]
    key: String,
    #[serde(rename = "Value")]
    value: Option<String>,
}

#[derive(Debug, Clone, Serialize, PartialEq, Eq)]
pub struct ServiceCheck {
    #[serde(rename = "Name")]
    pub name: String,
    #[serde(rename = "HTTP")]
    pub http: String,
    #[serde(rename = "Interval")]
    pub interval: String,
    #[serde(rename = "Timeout")]
    pub timeout: String,
}

#[derive(Debug, Clone, Serialize, PartialEq, Eq)]
pub struct ServiceRegistration {
    #[serde(rename = "ID")]
    pub id: String,
    #[serde(rename = "Name")]
    pub name: String,
    #[serde(rename = "Address")]
    pub address: String,
    #[serde(rename = "Port")]
    pub port: u16,
    #[serde(rename = "Tags")]
    pub tags: Vec<String>,
    #[serde(rename = "Meta")]
    pub meta: BTreeMap<String, String>,
    #[serde(rename = "Check", skip_serializing_if = "Option::is_none")]
    pub check: Option<ServiceCheck>,
}

impl Consul {
    pub fn new(address: &str, token: Option<String>, timeout: Duration) -> Result<Self, String> {
        let http = reqwest::Client::builder()
            .timeout(timeout)
            .user_agent("radio-platform-eas")
            .build()
            .map_err(|e| format!("Die Verbindung zu Consul lässt sich nicht einrichten ({e})."))?;
        Ok(Self {
            http,
            address: address.trim_end_matches('/').to_owned(),
            token,
        })
    }

    async fn send(&self, request: reqwest::RequestBuilder) -> Result<(u16, Vec<u8>), String> {
        let request = match &self.token {
            Some(token) => request.header("X-Consul-Token", token),
            None => request,
        };
        let down = |e: reqwest::Error| {
            format!(
                "Consul antwortet nicht ({}, {}). Prüfe den Dienst consul auf dem Origin und CONSUL_HTTP_ADDR.",
                self.address,
                network_reason(&e)
            )
        };
        let response = request.send().await.map_err(down)?;
        let status = response.status().as_u16();
        let body = response.bytes().await.map_err(down)?;
        Ok((status, body.to_vec()))
    }

    fn refused(&self, status: u16, body: &[u8]) -> String {
        let detail = brief(&String::from_utf8_lossy(body));
        if status == 403 {
            format!("Consul lehnt den Zugriff ab (HTTP 403, {detail}). Prüfe CONSUL_HTTP_TOKEN und dessen Rechte.")
        } else {
            format!(
                "Consul antwortet mit einem Fehler (HTTP {status}, {detail}). Prüfe den Dienst consul auf dem Origin."
            )
        }
    }

    fn kv_url(&self, key: &str) -> String {
        format!("{}/v1/kv/{}", self.address, key.trim_start_matches('/'))
    }

    pub async fn kv_get(&self, key: &str) -> Result<Option<Vec<u8>>, String> {
        let request = self.http.get(self.kv_url(key)).query(&[("raw", "true")]);
        match self.send(request).await? {
            (200, body) => Ok(Some(body)),
            (404, _) => Ok(None),
            (status, body) => Err(self.refused(status, &body)),
        }
    }

    pub async fn kv_put(&self, key: &str, value: Vec<u8>) -> Result<(), String> {
        match self
            .send(self.http.put(self.kv_url(key)).body(value))
            .await?
        {
            (200, _) => Ok(()),
            (status, body) => Err(self.refused(status, &body)),
        }
    }

    pub async fn kv_delete(&self, key: &str) -> Result<(), String> {
        match self.send(self.http.delete(self.kv_url(key))).await? {
            (200, _) => Ok(()),
            (status, body) => Err(self.refused(status, &body)),
        }
    }

    /// Alle Einträge unter einem Präfix mit ihrem Inhalt.
    pub async fn kv_list(&self, prefix: &str) -> Result<Vec<(String, Vec<u8>)>, String> {
        let request = self
            .http
            .get(self.kv_url(prefix))
            .query(&[("recurse", "true")]);
        match self.send(request).await? {
            (200, body) => decode_entries(&body),
            (404, _) => Ok(Vec::new()),
            (status, body) => Err(self.refused(status, &body)),
        }
    }

    pub async fn register_service(&self, service: &ServiceRegistration) -> Result<(), String> {
        let url = format!("{}/v1/agent/service/register", self.address);
        let request = self
            .http
            .put(url)
            .query(&[("replace-existing-checks", "true")])
            .json(service);
        match self.send(request).await? {
            (200, _) => Ok(()),
            (status, body) => Err(self.refused(status, &body)),
        }
    }

    /// Ein Dienst, den Consul schon nicht mehr kennt, gilt als abgemeldet.
    pub async fn deregister_service(&self, id: &str) -> Result<(), String> {
        let url = format!("{}/v1/agent/service/deregister/{id}", self.address);
        match self.send(self.http.put(url)).await? {
            (200 | 404, _) => Ok(()),
            (status, body) => Err(self.refused(status, &body)),
        }
    }
}

/// Liest die Liste aus `GET /v1/kv/<präfix>?recurse`; Consul liefert die Inhalte in Base64.
fn decode_entries(body: &[u8]) -> Result<Vec<(String, Vec<u8>)>, String> {
    let entries: Vec<Entry> = serde_json::from_slice(body).map_err(|e| {
        format!("Consul antwortet mit unerwartetem Inhalt ({e}). Prüfe den Dienst consul auf dem Origin.")
    })?;
    entries
        .into_iter()
        .map(|entry| {
            let value = match entry.value {
                Some(text) => base64::engine::general_purpose::STANDARD
                    .decode(text)
                    .map_err(|e| {
                        format!(
                            "Der Eintrag {} in Consul ist nicht lesbar ({e}).",
                            entry.key
                        )
                    })?,
                None => Vec::new(),
            };
            Ok((entry.key, value))
        })
        .collect()
}
