//! Knotengruppen und die Fristen der Edges. Der Betreiber pflegt sie in control; control schreibt sie als
//! ein Dokument nach Consul (`eas_node_groups`), eas liest nur dort.

pub mod discovery;
pub mod scaler;

use serde::Deserialize;
use std::time::Duration;

pub const DEFAULT_DRAIN_LISTENER_THRESHOLD: u32 = 3;
pub const DEFAULT_DRAIN_MAX_DURATION_SECONDS: u64 = 6 * 3600;
pub const DEFAULT_DNS_REDIRECT_DURATION_SECONDS: u64 = 24 * 3600;

#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
pub struct NodeGroup {
    pub name: String,
    /// Bandbreite eines Servers beim Senden und Empfangen in Mbit/s.
    pub capacity_tx_mbit: u64,
    pub capacity_rx_mbit: u64,
    /// Auslastung in Prozent, ab der die Gruppe wächst oder schrumpft.
    pub scale_up_percent: u8,
    pub scale_down_percent: u8,
    pub min_active: u32,
    pub max_nodes: u32,
    /// Reserve: Server, die laufen und noch keine Hörer bekommen.
    #[serde(default)]
    pub min_spare: u32,
    #[serde(default)]
    pub max_spare: u32,
    pub server_type: String,
    pub location: String,
}

impl NodeGroup {
    pub fn capacity_tx_bps(&self) -> u64 {
        self.capacity_tx_mbit * 1_000_000
    }

    pub fn capacity_rx_bps(&self) -> u64 {
        self.capacity_rx_mbit * 1_000_000
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct EdgeSettings {
    /// Draining endet, sobald ein Server weniger Hörer hat (edges.drain_listener_threshold).
    pub drain_listener_threshold: u32,
    /// Draining endet spätestens nach dieser Frist (edges.drain_max_duration).
    pub drain_max_duration: Duration,
    /// So lange zeigt der Name eines entfernten Servers auf den Verteiler (edges.dns_redirect_duration).
    pub dns_redirect_duration: Duration,
}

impl Default for EdgeSettings {
    fn default() -> Self {
        Self {
            drain_listener_threshold: DEFAULT_DRAIN_LISTENER_THRESHOLD,
            drain_max_duration: Duration::from_secs(DEFAULT_DRAIN_MAX_DURATION_SECONDS),
            dns_redirect_duration: Duration::from_secs(DEFAULT_DNS_REDIRECT_DURATION_SECONDS),
        }
    }
}

/// Der gelesene Stand: gültige Gruppen, Fristen und was an einzelnen Gruppen nicht stimmt.
#[derive(Debug, Clone, PartialEq, Eq, Default)]
pub struct Plan {
    pub settings: EdgeSettings,
    pub groups: Vec<NodeGroup>,
    /// Meldungen zu Gruppen, die nicht gelten.
    pub problems: Vec<String>,
    /// Namen ungültiger Gruppen; ihre Server bleiben, wie sie sind.
    pub invalid: Vec<String>,
    /// Das Dokument lag vor. Fehlt es, weiß eas nichts über die Gruppen und lässt alle Server, wie sie sind.
    pub present: bool,
}

/// Liest das Dokument aus Consul oder der Datei. Eine ungültige Gruppe fällt mit Begründung heraus,
/// die übrigen gelten; ungültige Fristen oder ein unlesbares Dokument sind ein Fehler.
pub fn parse(document: &[u8]) -> Result<Plan, String> {
    let document: Document = serde_json::from_slice(document)
        .map_err(|e| format!("Das Dokument der Knotengruppen ist kein lesbares JSON ({e})."))?;
    let settings = EdgeSettings {
        drain_listener_threshold: u32::try_from(within(
            "drain_listener_threshold",
            document.drain_listener_threshold,
            u64::from(DEFAULT_DRAIN_LISTENER_THRESHOLD),
            0,
            1_000_000,
        )?)
        .unwrap_or(DEFAULT_DRAIN_LISTENER_THRESHOLD),
        drain_max_duration: Duration::from_secs(within(
            "drain_max_duration_seconds",
            document.drain_max_duration_seconds,
            DEFAULT_DRAIN_MAX_DURATION_SECONDS,
            60,
            7 * 86_400,
        )?),
        dns_redirect_duration: Duration::from_secs(within(
            "dns_redirect_duration_seconds",
            document.dns_redirect_duration_seconds,
            DEFAULT_DNS_REDIRECT_DURATION_SECONDS,
            0,
            30 * 86_400,
        )?),
    };

    let mut plan = Plan {
        settings,
        present: true,
        ..Plan::default()
    };
    for (index, value) in document.groups.into_iter().enumerate() {
        let label = value
            .get("name")
            .and_then(serde_json::Value::as_str)
            .map_or_else(|| format!("Nr. {}", index + 1), str::to_owned);
        let checked = serde_json::from_value::<NodeGroup>(value)
            .map_err(|e| format!("Angaben fehlen oder haben die falsche Form ({e})."))
            .and_then(|group| validate(&group).map(|()| group));
        match checked {
            Ok(group) if plan.groups.iter().any(|known| known.name == group.name) => {
                plan.problems.push(format!(
                    "Knotengruppe „{label}“ steht doppelt im Dokument; es gilt der erste Eintrag."
                ));
            }
            Ok(group) => plan.groups.push(group),
            Err(reason) => {
                plan.problems.push(format!(
                    "Knotengruppe „{label}“: {reason} Ihre Server laufen unverändert weiter, bis control die Gruppe gültig schreibt."
                ));
                plan.invalid.push(label);
            }
        }
    }
    Ok(plan)
}

#[derive(Deserialize)]
struct Document {
    drain_listener_threshold: Option<u64>,
    drain_max_duration_seconds: Option<u64>,
    dns_redirect_duration_seconds: Option<u64>,
    #[serde(default)]
    groups: Vec<serde_json::Value>,
}

fn within(name: &str, value: Option<u64>, default: u64, min: u64, max: u64) -> Result<u64, String> {
    match value {
        None => Ok(default),
        Some(value) if (min..=max).contains(&value) => Ok(value),
        Some(value) => Err(format!(
            "{name} muss von {min} bis {max} liegen, ist aber {value}."
        )),
    }
}

fn is_slug(text: &str) -> bool {
    (1..=32).contains(&text.len())
        && text
            .chars()
            .all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || c == '-')
}

fn validate(group: &NodeGroup) -> Result<(), String> {
    let range = |name: &str, value: u64, min: u64, max: u64| {
        if (min..=max).contains(&value) {
            Ok(())
        } else {
            Err(format!(
                "{name} muss von {min} bis {max} liegen, ist aber {value}."
            ))
        }
    };
    if !is_slug(&group.name) {
        return Err(
            "Der Name darf nur Kleinbuchstaben, Ziffern und Bindestriche enthalten (1 bis 32 Zeichen).".into(),
        );
    }
    range("capacity_tx_mbit", group.capacity_tx_mbit, 1, 100_000)?;
    range("capacity_rx_mbit", group.capacity_rx_mbit, 1, 100_000)?;
    range(
        "scale_up_percent",
        u64::from(group.scale_up_percent),
        2,
        100,
    )?;
    range(
        "scale_down_percent",
        u64::from(group.scale_down_percent),
        1,
        99,
    )?;
    if group.scale_down_percent >= group.scale_up_percent {
        return Err(format!(
            "scale_down_percent ({}) muss kleiner sein als scale_up_percent ({}).",
            group.scale_down_percent, group.scale_up_percent
        ));
    }
    range("max_nodes", u64::from(group.max_nodes), 1, 100)?;
    range("min_active", u64::from(group.min_active), 1, 100)?;
    if group.min_active > group.max_nodes {
        return Err(format!(
            "min_active ({}) darf höchstens max_nodes ({}) sein.",
            group.min_active, group.max_nodes
        ));
    }
    if group.min_spare > group.max_spare {
        return Err(format!(
            "min_spare ({}) darf höchstens max_spare ({}) sein.",
            group.min_spare, group.max_spare
        ));
    }
    for (name, value) in [
        ("server_type", &group.server_type),
        ("location", &group.location),
    ] {
        if !is_slug(value) {
            return Err(format!(
                "{name} muss aus Kleinbuchstaben, Ziffern und Bindestrichen bestehen, etwa cpx21 oder fsn1, ist aber „{value}“."
            ));
        }
    }
    Ok(())
}
