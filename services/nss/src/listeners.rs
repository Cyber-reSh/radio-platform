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

/// Vorgabe für die Zahl der Mounts, die der Dienst einzeln nennt (NSS_MAX_MOUNTS).
pub const DEFAULT_MAX_MOUNTS: usize = 500;

/// Hörer je Mount, nach Namen geordnet und auf `limit` Einträge begrenzt. Der Name ist der Pfad aus `listenurl`;
/// Mounts ohne lesbaren Pfad haben keinen Namen und zählen nur in der Summe.
pub fn mount_listeners(status: &Value, limit: usize) -> Vec<(String, u32)> {
    let named = |mount: &Value| {
        let path = mount_path(mount.get("listenurl")?.as_str()?)?;
        let count = mount.get("listeners").and_then(Value::as_u64).unwrap_or(0);
        Some((path, u32::try_from(count).unwrap_or(u32::MAX)))
    };
    let mut mounts: Vec<(String, u32)> = match status.pointer("/icestats/source") {
        Some(Value::Array(list)) => list.iter().filter_map(named).collect(),
        Some(mount @ Value::Object(_)) => named(mount).into_iter().collect(),
        _ => Vec::new(),
    };
    mounts.sort();
    mounts.dedup_by(|later, earlier| later.0 == earlier.0);
    mounts.truncate(limit);
    mounts
}

/// Pfad einer Adresse wie `http://edge:8000/visador/mp3`, ohne Abfrage. Nur Pfade aus sichtbaren Zeichen ohne
/// Leerzeichen gelten, höchstens 255 Zeichen lang.
fn mount_path(url: &str) -> Option<String> {
    let rest = url.split_once("://")?.1;
    let path = &rest[rest.find('/')?..];
    let path = path.split(['?', '#']).next().unwrap_or(path);
    let valid = path.len() > 1 && path.len() <= 255 && path.chars().all(|c| c.is_ascii_graphic());
    valid.then(|| path.to_owned())
}

/// Quelle der Hörerzahl.
pub trait ListenerSource: Send + 'static {
    fn listeners(&mut self) -> impl Future<Output = u32> + Send;

    /// Hörer je Mount aus der letzten Abfrage; leer, wenn die Quelle keine Mounts kennt.
    fn mounts(&self) -> Vec<(String, u32)> {
        Vec::new()
    }
}

/// Fragt die Statusseite des lokalen Icecast ab. Antwortet Icecast nicht, zählen 0 Hörer; die Ursache steht einmal
/// im Log, bis Icecast wieder antwortet.
pub struct IcecastStatus {
    client: reqwest::Client,
    url: String,
    failing: bool,
    max_mounts: usize,
    /// Hörer je Mount aus der letzten Abfrage.
    mounts: Vec<(String, u32)>,
    /// So oft stand ein Ausfall im Log.
    pub failures_logged: u64,
}

impl IcecastStatus {
    pub fn new(url: impl Into<String>, timeout: Duration) -> Result<Self, reqwest::Error> {
        Ok(Self {
            client: reqwest::Client::builder().timeout(timeout).build()?,
            url: url.into(),
            failing: false,
            max_mounts: DEFAULT_MAX_MOUNTS,
            mounts: Vec::new(),
            failures_logged: 0,
        })
    }

    /// So viele Mounts nennt der Dienst einzeln (NSS_MAX_MOUNTS); die Summe zählt immer alle.
    pub fn with_max_mounts(mut self, max_mounts: usize) -> Self {
        self.max_mounts = max_mounts;
        self
    }

    async fn fetch(&self) -> Result<(u32, Vec<(String, u32)>), String> {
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
        Ok((
            sum_listeners(&status),
            mount_listeners(&status, self.max_mounts),
        ))
    }
}

impl ListenerSource for IcecastStatus {
    async fn listeners(&mut self) -> u32 {
        match self.fetch().await {
            Ok((listeners, mounts)) => {
                if self.failing {
                    info!("Icecast antwortet wieder unter {}.", self.url);
                }
                self.failing = false;
                self.mounts = mounts;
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
                self.mounts.clear();
                0
            }
        }
    }

    fn mounts(&self) -> Vec<(String, u32)> {
        self.mounts.clone()
    }
}

/// Was das Trennen der Hörer ergab.
#[derive(Debug, Clone, Copy, Default, PartialEq, Eq)]
pub struct Retired {
    /// Mounts, deren Hörer getrennt wurden.
    pub mounts: u32,
    /// Hörer, die zum Zeitpunkt der Bitte verbunden waren.
    pub listeners: u32,
}

/// Zugang zur Verwaltung des lokalen Icecast. Damit trennt nss die Hörer, bevor eas den Server entfernt.
pub struct IcecastAdmin {
    client: reqwest::Client,
    status_url: String,
    admin_url: String,
    user: String,
    password: String,
}

impl IcecastAdmin {
    pub fn new(
        status_url: impl Into<String>,
        admin_url: impl Into<String>,
        user: impl Into<String>,
        password: impl Into<String>,
        timeout: Duration,
    ) -> Result<Self, reqwest::Error> {
        Ok(Self {
            client: reqwest::Client::builder().timeout(timeout).build()?,
            status_url: status_url.into(),
            admin_url: admin_url.into().trim_end_matches('/').to_owned(),
            user: user.into(),
            password: password.into(),
        })
    }

    /// Beendet jeden Mount einmal. Icecast trennt dabei dessen Hörer und schreibt ihre Verbindungen ins
    /// Zugriffsprotokoll; den Stream selbst holt der Server danach von allein wieder ab.
    pub async fn retire(&self) -> Result<Retired, String> {
        let status: Value = match self.client.get(&self.status_url).send().await {
            Ok(response) if response.status().is_success() => response.json().await.map_err(|e| {
                format!(
                    "Icecast antwortet unter {} mit einer Statusseite, die sich nicht lesen lässt ({e}).",
                    self.status_url
                )
            })?,
            Ok(response) => {
                return Err(format!(
                    "Icecast antwortet nicht mit der Statusseite ({} liefert Status {}). Prüfe NSS_ICECAST_STATUS_URL.",
                    self.status_url,
                    response.status().as_u16()
                ))
            }
            Err(e) => {
                return Err(format!(
                    "Icecast antwortet nicht unter {} ({}). Prüfe, ob der Dienst icecast läuft.",
                    self.status_url,
                    if e.is_timeout() { "Zeitüberschreitung" } else { "keine Verbindung" }
                ))
            }
        };
        let mut retired = Retired::default();
        let mut failed = Vec::new();
        for (mount, listeners) in mount_listeners(&status, usize::MAX) {
            let request = self
                .client
                .get(format!("{}/killsource", self.admin_url))
                .query(&[("mount", mount.as_str())])
                .basic_auth(&self.user, Some(&self.password));
            match request.send().await {
                Ok(response) if response.status().is_success() => {
                    retired.mounts += 1;
                    retired.listeners = retired.listeners.saturating_add(listeners);
                }
                Ok(response) => {
                    failed.push(format!("{mount}: Status {}", response.status().as_u16()))
                }
                Err(_) => failed.push(format!("{mount}: keine Antwort")),
            }
        }
        if failed.is_empty() {
            Ok(retired)
        } else {
            Err(format!(
                "Icecast hat die Hörer von {} Mounts nicht getrennt ({}). Prüfe NSS_ICECAST_ADMIN_USER und \
                 NSS_ICECAST_ADMIN_PASSWORD; sie müssen dem Verwaltungszugang des Icecast auf diesem Server entsprechen.",
                failed.len(),
                failed.join(", ")
            ))
        }
    }
}
