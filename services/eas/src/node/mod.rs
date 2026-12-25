//! Ein Edge-Server aus Sicht von eas: Zustand und was eas zum Wiederfinden nach einem Neustart braucht.
//!
//! Zustände wie in grosp-eas. „Initializing“, „Exploring“ und „Discovering“ sind dort Zwischenschritte je
//! Knoten beim Start; hier erledigt sie der erste Abgleich (Stand aus Consul lesen, Server beim Anbieter
//! auflisten, beides zusammenführen).

pub mod discovery;
pub mod state_machine;

use serde::{Deserialize, Serialize};
use std::net::IpAddr;

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "kebab-case")]
pub enum NodeState {
    /// Server ist bestellt und richtet sich ein.
    Provisioning,
    /// Server läuft und meldet Werte, bekommt aber noch keine Hörer (Reserve).
    Ready,
    /// Server bekommt Hörer.
    Active,
    /// Server bekommt keine neuen Hörer mehr und wartet, bis die verbundenen gegangen sind.
    Draining,
    /// Server wird beim Anbieter gelöscht.
    Deprovisioning,
    /// Server ist gelöscht; sein Name zeigt für eine Frist auf den Verteiler.
    Deprovisioned,
}

impl NodeState {
    pub fn as_str(self) -> &'static str {
        match self {
            Self::Provisioning => "provisioning",
            Self::Ready => "ready",
            Self::Active => "active",
            Self::Draining => "draining",
            Self::Deprovisioning => "deprovisioning",
            Self::Deprovisioned => "deprovisioned",
        }
    }

    /// In diesen Zuständen steht der Server als Dienst `edge` in Consul.
    pub fn is_published(self) -> bool {
        matches!(self, Self::Ready | Self::Active | Self::Draining)
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "kebab-case")]
pub enum DrainCause {
    /// Die Gruppe braucht weniger Server.
    Scaling,
    /// Der Server soll weg (Gruppe gelöscht, Server nicht erreichbar, Betreiber).
    Termination,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct NodeRecord {
    pub hostname: String,
    pub group: String,
    /// Kennung beim Anbieter; fehlt, solange die Bestellung noch nicht bestätigt ist.
    pub cloud_id: Option<String>,
    #[serde(default)]
    pub addresses: Vec<IpAddr>,
    pub state: NodeState,
    /// Seit wann der Zustand gilt (Unixzeit in Sekunden).
    pub since: u64,
    #[serde(default)]
    pub drain_cause: Option<DrainCause>,
}

/// Werte, die der Verteiler für die Auswahl braucht.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Default)]
pub struct Publication {
    pub capacity_tx_bps: u64,
    pub tx_bps: Option<u64>,
    pub listeners: Option<u32>,
}
