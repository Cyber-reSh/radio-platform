//! Hörer des lokalen Icecast aus dessen Statusseite `status-json.xsl`.

use serde_json::Value;
use std::future::Future;
use std::time::Duration;
use tracing::{info, warn};

/// Summe der Hörer aller Mounts. Icecast liefert `source` als Objekt (ein Mount), als Liste oder gar nicht.
pub fn sum_listeners(status: &Value) -> u32 {
    let count = |mount: &Value| mount.get("listeners").and_then(Value::as_u64).unwrap_or(0);
    let total = match status.pointer("/icestats/source") {
        Some(Value::Array(mounts)) => mounts.iter().map(count).sum(),
        Some(mount @ Value::Object(_)) => count(mount),
        _ => 0,
    };
    u32::try_from(total).unwrap_or(u32::MAX)
}

/// Quelle der Hörerzahl.
pub trait ListenerSource: Send + 'static {
    fn listeners(&mut self) -> impl Future<Output = u32> + Send;
}

/// Fragt die Statusseite des lokalen Icecast ab. Antwortet Icecast nicht, zählen 0 Hörer; die Ursache steht einmal
/// im Log, bis Icecast wieder antwortet.
pub struct IcecastStatus {
    client: reqwest::Client,
    url: String,
    failing: bool,
    /// So oft stand ein Ausfall im Log.
    pub failures_logged: u64,
}

impl IcecastStatus {
    pub fn new(url: impl Into<String>, timeout: Duration) -> Result<Self, reqwest::Error> {
        Ok(Self {
            client: reqwest::Client::builder().timeout(timeout).build()?,
            url: url.into(),
            failing: false,
            failures_logged: 0,
        })
    }

    async fn fetch(&self) -> Result<u32, String> {
        let response = self
            .client
            .get(&self.url)
            .send()
            .await
            .map_err(|e| e.to_string())?;
        if !response.status().is_success() {
            return Err(format!("Status {}", response.status().as_u16()));
        }
        let status: Value = response.json().await.map_err(|e| e.to_string())?;
        Ok(sum_listeners(&status))
    }
}

impl ListenerSource for IcecastStatus {
    async fn listeners(&mut self) -> u32 {
        match self.fetch().await {
            Ok(listeners) => {
                if self.failing {
                    info!("Icecast antwortet wieder unter {}.", self.url);
                }
                self.failing = false;
                listeners
            }
            Err(cause) => {
                if !self.failing {
                    self.failures_logged += 1;
                    warn!(
                        "Icecast antwortet nicht unter {} ({cause}). Die Hörer zählen als 0, bis die Statusseite wieder antwortet; prüfe den Dienst icecast und NSS_ICECAST_STATUS_URL.",
                        self.url
                    );
                }
                self.failing = true;
                0
            }
        }
    }
}
