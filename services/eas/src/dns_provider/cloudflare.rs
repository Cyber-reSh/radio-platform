//! Cloudflare DNS über die öffentliche API. Einträge der Edges laufen ohne den Proxy von Cloudflare,
//! damit Hörer den Server direkt erreichen.

use super::{DnsProvider, RecordTarget};
use crate::error::{brief, network_reason, ErrorKind, ProviderError};
use async_trait::async_trait;
use serde::de::DeserializeOwned;
use serde::Deserialize;
use std::net::IpAddr;
use std::time::Duration;

pub const DEFAULT_API_URL: &str = "https://api.cloudflare.com/client/v4";

#[derive(Debug, Clone)]
pub struct CloudflareConfig {
    pub api_url: String,
    pub token: String,
    pub zone_id: String,
    /// Lebensdauer der Einträge in Sekunden (EAS_DNS_TTL_SECONDS).
    pub ttl: u32,
    pub timeout: Duration,
}

pub struct Cloudflare {
    http: reqwest::Client,
    config: CloudflareConfig,
}

#[derive(Deserialize)]
struct Envelope<T> {
    result: Option<T>,
    #[serde(default)]
    errors: Vec<ApiError>,
}

#[derive(Deserialize)]
struct ApiError {
    #[serde(default)]
    code: i64,
    #[serde(default)]
    message: String,
}

#[derive(Deserialize, Debug, Clone)]
struct Record {
    id: String,
    #[serde(rename = "type")]
    kind: String,
    content: String,
}

/// Was an den Einträgen eines Namens zu ändern ist.
#[derive(Debug, Default, PartialEq, Eq)]
struct Changes {
    delete: Vec<String>,
    create: Vec<(&'static str, String)>,
}

fn desired(target: &RecordTarget) -> Vec<(&'static str, String)> {
    match target {
        RecordTarget::Addresses(addresses) => addresses
            .iter()
            .map(|address| match address {
                IpAddr::V4(v4) => ("A", v4.to_string()),
                IpAddr::V6(v6) => ("AAAA", v6.to_string()),
            })
            .collect(),
        RecordTarget::Cname(host) => vec![("CNAME", host.trim_end_matches('.').to_lowercase())],
    }
}

/// Vergleicht vorhandene und gewünschte Einträge. Erst wird entfernt, dann angelegt: Ein CNAME darf
/// neben Adressen desselben Namens nicht stehen.
fn plan_changes(existing: &[Record], wanted: &[(&'static str, String)]) -> Changes {
    let matches = |record: &Record, (kind, content): &(&'static str, String)| {
        record.kind == *kind && same_content(kind, &record.content, content)
    };
    Changes {
        delete: existing
            .iter()
            .filter(|record| !wanted.iter().any(|w| matches(record, w)))
            .map(|record| record.id.clone())
            .collect(),
        create: wanted
            .iter()
            .filter(|w| !existing.iter().any(|record| matches(record, w)))
            .cloned()
            .collect(),
    }
}

/// Cloudflare schreibt Adressen und Namen in eigener Form zurück (Großbuchstaben, ausgeschriebene Nullen).
fn same_content(kind: &str, left: &str, right: &str) -> bool {
    if kind == "CNAME" {
        return left
            .trim_end_matches('.')
            .eq_ignore_ascii_case(right.trim_end_matches('.'));
    }
    match (left.parse::<IpAddr>(), right.parse::<IpAddr>()) {
        (Ok(a), Ok(b)) => a == b,
        _ => left.eq_ignore_ascii_case(right),
    }
}

impl Cloudflare {
    pub fn new(config: CloudflareConfig) -> Result<Self, ProviderError> {
        let http = reqwest::Client::builder()
            .timeout(config.timeout)
            .user_agent("radio-platform-eas")
            .build()
            .map_err(|e| {
                ProviderError::new(
                    ErrorKind::Rejected,
                    format!("Die Verbindung zu Cloudflare lässt sich nicht einrichten ({e})."),
                )
            })?;
        Ok(Self { http, config })
    }

    fn records_url(&self) -> String {
        format!(
            "{}/zones/{}/dns_records",
            self.config.api_url.trim_end_matches('/'),
            self.config.zone_id
        )
    }

    async fn call<T: DeserializeOwned>(
        &self,
        request: reqwest::RequestBuilder,
    ) -> Result<Option<T>, ProviderError> {
        let response = request
            .bearer_auth(&self.config.token)
            .send()
            .await
            .map_err(|e| unreachable(&e))?;
        let status = response.status().as_u16();
        let body = response.text().await.map_err(|e| unreachable(&e))?;
        if !(200..300).contains(&status) {
            return Err(explain(status, &body));
        }
        let envelope: Envelope<T> = serde_json::from_str(&body).map_err(|e| {
            ProviderError::new(
                ErrorKind::Unavailable,
                format!("Cloudflare antwortet mit unerwartetem Inhalt (HTTP {status}, {e}). eas versucht es erneut."),
            )
        })?;
        Ok(envelope.result)
    }

    async fn records(&self, name: &str) -> Result<Vec<Record>, ProviderError> {
        let request = self
            .http
            .get(self.records_url())
            .query(&[("name", name), ("per_page", "100")]);
        let records: Vec<Record> = self.call(request).await?.unwrap_or_default();
        Ok(records
            .into_iter()
            .filter(|record| matches!(record.kind.as_str(), "A" | "AAAA" | "CNAME"))
            .collect())
    }

    async fn apply(&self, name: &str, changes: Changes) -> Result<(), ProviderError> {
        for id in changes.delete {
            let url = format!("{}/{id}", self.records_url());
            self.call::<serde_json::Value>(self.http.delete(url))
                .await?;
        }
        for (kind, content) in changes.create {
            let body = serde_json::json!({
                "type": kind,
                "name": name,
                "content": content,
                "ttl": self.config.ttl,
                "proxied": false,
                "comment": "radio-platform: Edge-Server, gepflegt von eas",
            });
            self.call::<serde_json::Value>(self.http.post(self.records_url()).json(&body))
                .await?;
        }
        Ok(())
    }
}

fn unreachable(error: &reqwest::Error) -> ProviderError {
    ProviderError::new(
        ErrorKind::Unavailable,
        format!(
            "Cloudflare ist nicht erreichbar ({}). Prüfe die Verbindung des Origin nach außen und cloudflarestatus.com.",
            network_reason(error)
        ),
    )
}

/// Übersetzt eine Fehlerantwort von Cloudflare in eine Meldung mit Ursache und nächstem Schritt.
pub fn explain(status: u16, body: &str) -> ProviderError {
    let errors = serde_json::from_str::<Envelope<serde_json::Value>>(body)
        .map(|envelope| envelope.errors)
        .unwrap_or_default();
    let mut detail = format!("HTTP {status}");
    for error in &errors {
        detail.push_str(&format!(", {} {}", error.code, brief(&error.message)));
    }
    match status {
        401 | 403 => ProviderError::new(
            ErrorKind::Auth,
            format!("Cloudflare lehnt den Zugang ab ({detail}). Prüfe CLOUDFLARE_API_TOKEN (Recht „DNS bearbeiten“ für die Zone) und CLOUDFLARE_ZONE_ID."),
        ),
        429 | 500..=599 => ProviderError::new(
            ErrorKind::Unavailable,
            format!("Cloudflare meldet eine Störung oder bremst die Anfragen ({detail}). eas versucht es erneut; den Stand zeigt cloudflarestatus.com."),
        ),
        _ => ProviderError::new(
            ErrorKind::Rejected,
            format!("Cloudflare lehnt die Änderung ab ({detail}). Prüfe, ob EAS_EDGE_DOMAIN in der Zone aus CLOUDFLARE_ZONE_ID liegt."),
        ),
    }
}

#[async_trait]
impl DnsProvider for Cloudflare {
    async fn upsert(&self, name: &str, target: RecordTarget) -> Result<(), ProviderError> {
        let existing = self.records(name).await?;
        self.apply(name, plan_changes(&existing, &desired(&target)))
            .await
    }

    async fn delete(&self, name: &str) -> Result<(), ProviderError> {
        let existing = self.records(name).await?;
        self.apply(name, plan_changes(&existing, &[])).await
    }
}
