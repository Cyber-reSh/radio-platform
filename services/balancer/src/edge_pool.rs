//! Edge-Server für Hörer. eas trägt jeden Edge-Server als Dienst in Consul ein, mit Zustand, Kapazität der Gruppe und
//! gemessener Bandbreite. Der Verteiler liest die gesunden Einträge in kurzen Abständen und schickt Hörer von Streams
//! mit Weiterleitung dorthin, wo Bandbreite frei ist: Die Auswahl ist zufällig, gewichtet nach freier Bandbreite.
//!
//! Zum Origin geht ein Hörer, wenn kein Edge-Server nutzbar ist: keiner aktiv, alle ausgelastet, keine aktuelle
//! Messung, oder Consul antwortet länger nicht als das Höchstalter des letzten Stands.

use serde::Deserialize;
use std::collections::BTreeMap;
use std::sync::atomic::{AtomicU64, Ordering};
use std::sync::{Arc, PoisonError, RwLock};
use std::time::{Duration, Instant};
use tracing::{info, warn};

/// Zustand, in dem ein Edge-Server neue Hörer bekommt; eas setzt ihn als Tag `state=active`.
const ACTIVE_TAG: &str = "state=active";

#[derive(Clone, Debug)]
pub struct EdgePoolSettings {
    /// Adresse von Consul (CONSUL_HTTP_ADDR); ohne Angabe gibt es keine Edge-Server.
    pub consul_url: Option<String>,
    /// Token für Consul, falls dort Zugriffsregeln gelten (CONSUL_HTTP_TOKEN).
    pub token: Option<String>,
    /// Name des Dienstes, unter dem eas die Edge-Server einträgt (BALANCER_EDGE_SERVICE).
    pub service: String,
    /// Abstand zwischen zwei Abfragen (BALANCER_EDGE_REFRESH_SECONDS).
    pub refresh: Duration,
    /// So lange gilt der letzte Stand weiter, wenn Consul nicht antwortet (BALANCER_EDGE_POOL_MAX_AGE_SECONDS).
    pub max_age: Duration,
    /// So lange wartet der Verteiler auf eine Antwort von Consul (BALANCER_EDGE_TIMEOUT_SECONDS).
    pub timeout: Duration,
    /// Ein Edge-Server bekommt neue Hörer, solange mehr als dieser Anteil seiner Bandbreite frei ist
    /// (BALANCER_EDGE_MIN_FREE_PERCENT).
    pub min_free_percent: u8,
}

/// Ein Edge-Server, der neue Hörer aufnehmen kann.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct EdgeServer {
    /// Adresse ohne Pfad, etwa `https://edge-nord-a1b2c3d4.edge.radio.example`.
    pub base_url: String,
    /// Freie Bandbreite in Bit je Sekunde: Kapazität der Gruppe abzüglich der Messung.
    pub free_bps: u64,
}

struct State {
    servers: Arc<Vec<EdgeServer>>,
    /// Zeitpunkt der letzten gelungenen Abfrage.
    loaded_at: Option<Instant>,
    failing: bool,
    failures_logged: u64,
}

pub struct EdgePool {
    settings: EdgePoolSettings,
    state: RwLock<State>,
    rolls: AtomicU64,
}

impl EdgePool {
    pub fn new(settings: EdgePoolSettings) -> Self {
        Self {
            settings,
            state: RwLock::new(State {
                servers: Arc::new(Vec::new()),
                loaded_at: None,
                failing: false,
                failures_logged: 0,
            }),
            rolls: AtomicU64::new(0),
        }
    }

    pub fn settings(&self) -> &EdgePoolSettings {
        &self.settings
    }

    /// Mit einer Adresse von Consul fragt der Verteiler nach Edge-Servern.
    pub fn enabled(&self) -> bool {
        self.settings.consul_url.is_some()
    }

    /// Neuer Stand aus Consul.
    pub fn replace(&self, servers: Vec<EdgeServer>, now: Instant) {
        let mut state = self.state.write().unwrap_or_else(PoisonError::into_inner);
        if state.failing {
            info!(
                "Consul antwortet wieder; {} Edge-Server nehmen Hörer auf.",
                servers.len()
            );
        } else if state.servers.len() != servers.len() {
            info!("{} Edge-Server nehmen Hörer auf.", servers.len());
        }
        state.failing = false;
        state.servers = Arc::new(servers);
        state.loaded_at = Some(now);
    }

    /// Die Abfrage ist misslungen; der letzte Stand bleibt. Die Ursache steht einmal im Log, bis Consul wieder antwortet.
    pub fn failed(&self, cause: &str) {
        let mut state = self.state.write().unwrap_or_else(PoisonError::into_inner);
        if !state.failing {
            state.failures_logged += 1;
            warn!(
                "{cause} Hörer gehen noch höchstens {} Sekunden an die zuletzt bekannten Edge-Server, danach zum Origin. Prüfe den Dienst consul und CONSUL_HTTP_ADDR.",
                self.settings.max_age.as_secs()
            );
        }
        state.failing = true;
    }

    /// So oft stand ein Ausfall von Consul im Log.
    pub fn failures_logged(&self) -> u64 {
        self.state
            .read()
            .unwrap_or_else(PoisonError::into_inner)
            .failures_logged
    }

    /// Adresse eines Edge-Servers für den nächsten Hörer; `None` heißt: zum Origin.
    pub fn pick(&self, now: Instant) -> Option<String> {
        let servers = {
            let state = self.state.read().unwrap_or_else(PoisonError::into_inner);
            let loaded_at = state.loaded_at?;
            if now.saturating_duration_since(loaded_at) > self.settings.max_age {
                return None;
            }
            state.servers.clone()
        };
        let roll = mix(self.rolls.fetch_add(1, Ordering::Relaxed));
        choose(&servers, roll).map(|server| server.base_url.clone())
    }
}

/// Verteilt eine laufende Nummer gleichmäßig über alle Werte (SplitMix64); die Auswahl braucht keine Geheimhaltung.
fn mix(counter: u64) -> u64 {
    let mut z = counter.wrapping_add(0x9E37_79B9_7F4A_7C15);
    z = (z ^ (z >> 30)).wrapping_mul(0xBF58_476D_1CE4_E5B9);
    z = (z ^ (z >> 27)).wrapping_mul(0x94D0_49BB_1331_11EB);
    z ^ (z >> 31)
}

/// Wählt einen Server, gewichtet nach freier Bandbreite. `roll` ist ein gleichverteilter Wert über alle `u64`.
pub fn choose(servers: &[EdgeServer], roll: u64) -> Option<&EdgeServer> {
    let total: u128 = servers.iter().map(|s| u128::from(s.free_bps)).sum();
    if total == 0 {
        return None;
    }
    // Der Wurf wird auf die Summe der freien Bandbreite gestreckt, ohne die Verzerrung eines Rests.
    let mut point = u128::from(roll) * total / (u128::from(u64::MAX) + 1);
    for server in servers {
        let weight = u128::from(server.free_bps);
        if point < weight {
            return Some(server);
        }
        point -= weight;
    }
    servers.iter().rev().find(|s| s.free_bps > 0)
}

#[derive(Deserialize)]
struct HealthEntry {
    #[serde(rename = "Service")]
    service: ServiceEntry,
}

#[derive(Deserialize)]
struct ServiceEntry {
    #[serde(rename = "Address", default)]
    address: String,
    #[serde(rename = "Port", default)]
    port: u64,
    #[serde(rename = "Tags", default)]
    tags: Option<Vec<String>>,
    #[serde(rename = "Meta", default)]
    meta: Option<BTreeMap<String, String>>,
}

/// Liest die Antwort von `GET /v1/health/service/<dienst>?passing=true`. Übrig bleiben aktive Edge-Server mit
/// aktueller Messung, deren freie Bandbreite über der Reserve liegt und deren Adresse ein Rechnername ist.
pub fn parse(body: &[u8], min_free_percent: u8) -> Result<Vec<EdgeServer>, String> {
    let entries: Vec<HealthEntry> = serde_json::from_slice(body)
        .map_err(|e| format!("Consul liefert keine lesbare Liste der Edge-Server ({e})."))?;
    let mut servers = Vec::new();
    for entry in entries {
        let service = entry.service;
        if !service
            .tags
            .unwrap_or_default()
            .iter()
            .any(|tag| tag == ACTIVE_TAG)
        {
            continue;
        }
        let meta = service.meta.unwrap_or_default();
        let number = |key: &str| meta.get(key).and_then(|v| v.parse::<u64>().ok());
        let (Some(capacity), Some(tx)) = (number("capacity_tx_bps"), number("tx_bps")) else {
            continue;
        };
        let free = capacity.saturating_sub(tx);
        if free == 0
            || u128::from(free) * 100 <= u128::from(capacity) * u128::from(min_free_percent)
        {
            continue;
        }
        let scheme = meta.get("scheme").map_or("https", String::as_str);
        let standard_port = match scheme {
            "https" => 443,
            "http" => 80,
            _ => continue,
        };
        let Ok(port) = u16::try_from(service.port) else {
            continue;
        };
        if port == 0 || !is_hostname(&service.address) {
            continue;
        }
        let base_url = if u64::from(port) == standard_port {
            format!("{scheme}://{}", service.address)
        } else {
            format!("{scheme}://{}:{port}", service.address)
        };
        servers.push(EdgeServer {
            base_url,
            free_bps: free,
        });
    }
    Ok(servers)
}

/// Rechnername aus Buchstaben, Ziffern, Punkt und Bindestrich; alles andere wird kein Ziel einer Weiterleitung.
fn is_hostname(value: &str) -> bool {
    !value.is_empty()
        && value.len() <= 253
        && value.split('.').all(|label| {
            !label.is_empty()
                && label.len() <= 63
                && !label.starts_with('-')
                && !label.ends_with('-')
                && label.chars().all(|c| c.is_ascii_alphanumeric() || c == '-')
        })
}

/// Fragt Consul nach den gesunden Edge-Servern und übernimmt den Stand. Ohne Adresse von Consul geschieht nichts.
pub async fn refresh(pool: &EdgePool, client: &reqwest::Client, now: Instant) {
    let settings = pool.settings();
    let Some(consul) = settings.consul_url.as_deref() else {
        return;
    };
    let url = format!(
        "{consul}/v1/health/service/{}?passing=true",
        settings.service
    );
    let mut request = client.get(&url).timeout(settings.timeout);
    if let Some(token) = &settings.token {
        request = request.header("X-Consul-Token", token);
    }
    let body = match request.send().await {
        Ok(response) if response.status().is_success() => response
            .bytes()
            .await
            .map_err(|e| format!("Consul bricht die Antwort ab ({}).", cause(&e))),
        Ok(response) => Err(format!(
            "Consul antwortet mit Status {} auf die Frage nach den Edge-Servern.",
            response.status().as_u16()
        )),
        Err(e) => Err(format!("Consul antwortet nicht ({}).", cause(&e))),
    };
    match body.and_then(|body| parse(&body, settings.min_free_percent)) {
        Ok(servers) => pool.replace(servers, now),
        Err(problem) => pool.failed(&problem),
    }
}

/// Kurze Ursache ohne Adresse: Die Adresse von Consul steht in der Einstellung.
fn cause(error: &reqwest::Error) -> &'static str {
    if error.is_timeout() {
        "Zeitüberschreitung"
    } else if error.is_connect() {
        "keine Verbindung"
    } else {
        "Fehler bei der Übertragung"
    }
}
