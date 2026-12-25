//! Woher eas die Knotengruppen liest: aus Consul (Betrieb) oder aus einer Datei (lokaler Lauf).

use super::{parse, Plan};
use crate::consul::Consul;
use async_trait::async_trait;
use std::path::PathBuf;

#[async_trait]
pub trait GroupSource: Send + Sync {
    async fn load(&self) -> Result<Plan, String>;
}

pub struct ConsulGroups {
    consul: Consul,
    key: String,
}

impl ConsulGroups {
    pub fn new(consul: Consul, key: String) -> Self {
        Self { consul, key }
    }
}

#[async_trait]
impl GroupSource for ConsulGroups {
    /// Fehlt der Eintrag, hat control noch keine Gruppe geschrieben: Es gibt dann keine Edges.
    async fn load(&self) -> Result<Plan, String> {
        match self.consul.kv_get(&self.key).await? {
            Some(document) => parse(&document).map_err(|e| {
                format!(
                    "Der Eintrag {} in Consul ist ungültig: {e} Speichere die Knotengruppen in control erneut.",
                    self.key
                )
            }),
            None => Ok(Plan::default()),
        }
    }
}

pub struct FileGroups {
    path: PathBuf,
}

impl FileGroups {
    pub fn new(path: PathBuf) -> Self {
        Self { path }
    }
}

#[async_trait]
impl GroupSource for FileGroups {
    async fn load(&self) -> Result<Plan, String> {
        let document = tokio::fs::read(&self.path).await.map_err(|e| {
            format!(
                "Die Datei mit den Knotengruppen ({}) lässt sich nicht lesen ({e}). Prüfe EAS_NODE_GROUPS_FILE.",
                self.path.display()
            )
        })?;
        parse(&document).map_err(|e| {
            format!(
                "Die Datei mit den Knotengruppen ({}) ist ungültig: {e}",
                self.path.display()
            )
        })
    }
}
