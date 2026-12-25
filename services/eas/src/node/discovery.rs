//! Wo eas den Stand der Knoten ablegt. In Consul liegt je Knoten ein Eintrag `<präfix>/<hostname>/state`
//! (für den Neustart von eas) und ein Dienst `edge` mit Zustand und Gruppe (für den Verteiler).

use super::{NodeRecord, Publication};
use crate::consul::{Consul, ServiceCheck, ServiceRegistration};
use async_trait::async_trait;
use std::collections::BTreeMap;
use std::sync::Mutex;
use std::time::Duration;

pub const SERVICE_NAME: &str = "edge";

#[async_trait]
pub trait NodeRegistry: Send + Sync {
    async fn load(&self) -> Result<Vec<NodeRecord>, String>;
    async fn save(&self, record: &NodeRecord) -> Result<(), String>;
    /// Meldet den Knoten dem Verteiler oder nimmt ihn dort heraus, je nach Zustand.
    async fn publish(&self, record: &NodeRecord, values: &Publication) -> Result<(), String>;
    async fn remove(&self, hostname: &str) -> Result<(), String>;
}

#[derive(Debug, Clone)]
pub struct RegistryConfig {
    /// Präfix der Einträge im Schlüssel-Wert-Speicher (EAS_NODE_STATE_PREFIX).
    pub prefix: String,
    /// Domain der Edges; der Name eines Edge ist `<hostname>.<domain>`.
    pub domain: String,
    /// https im Betrieb, http für den lokalen Lauf (EAS_EDGE_SCHEME).
    pub scheme: String,
    pub port: u16,
    pub check_path: String,
    pub check_interval: Duration,
    pub check_timeout: Duration,
}

pub struct ConsulRegistry {
    consul: Consul,
    config: RegistryConfig,
}

impl ConsulRegistry {
    pub fn new(consul: Consul, config: RegistryConfig) -> Self {
        Self { consul, config }
    }

    fn key(&self, hostname: &str) -> String {
        format!("{}/{hostname}/state", self.config.prefix)
    }

    fn service_id(hostname: &str) -> String {
        format!("{SERVICE_NAME}-{hostname}")
    }

    fn registration(&self, record: &NodeRecord, values: &Publication) -> ServiceRegistration {
        let address = format!("{}.{}", record.hostname, self.config.domain);
        let standard_port = if self.config.scheme == "http" {
            80
        } else {
            443
        };
        let authority = if self.config.port == standard_port {
            address.clone()
        } else {
            format!("{address}:{}", self.config.port)
        };
        let mut meta = BTreeMap::new();
        meta.insert("node_group".to_owned(), record.group.clone());
        meta.insert("hostname".to_owned(), record.hostname.clone());
        // Der Verteiler baut daraus die Adresse, zu der er Hörer schickt.
        meta.insert("scheme".to_owned(), self.config.scheme.clone());
        meta.insert(
            "capacity_tx_bps".to_owned(),
            values.capacity_tx_bps.to_string(),
        );
        if let Some(tx_bps) = values.tx_bps {
            meta.insert("tx_bps".to_owned(), tx_bps.to_string());
        }
        if let Some(listeners) = values.listeners {
            meta.insert("listeners".to_owned(), listeners.to_string());
        }
        ServiceRegistration {
            id: Self::service_id(&record.hostname),
            name: SERVICE_NAME.to_owned(),
            address,
            port: self.config.port,
            tags: vec![format!("state={}", record.state.as_str())],
            meta,
            check: Some(check_of(
                format!(
                    "{}://{authority}{}",
                    self.config.scheme, self.config.check_path
                ),
                self.config.check_interval,
                self.config.check_timeout,
            )),
        }
    }
}

#[async_trait]
impl NodeRegistry for ConsulRegistry {
    async fn load(&self) -> Result<Vec<NodeRecord>, String> {
        let entries = self
            .consul
            .kv_list(&format!("{}/", self.config.prefix))
            .await?;
        let mut records = Vec::new();
        for (key, value) in entries {
            if !key.ends_with("/state") {
                continue;
            }
            match serde_json::from_slice::<NodeRecord>(&value) {
                Ok(record) => records.push(record),
                Err(e) => {
                    return Err(format!(
                        "Der Eintrag {key} in Consul ist nicht lesbar ({e}). Prüfe ihn mit „consul kv get {key}“; ein gelöschter Eintrag wird aus den Servern beim Anbieter neu aufgebaut."
                    ))
                }
            }
        }
        Ok(records)
    }

    async fn save(&self, record: &NodeRecord) -> Result<(), String> {
        let value = serde_json::to_vec(record).map_err(|e| {
            format!(
                "Der Stand von {} lässt sich nicht schreiben ({e}).",
                record.hostname
            )
        })?;
        self.consul.kv_put(&self.key(&record.hostname), value).await
    }

    async fn publish(&self, record: &NodeRecord, values: &Publication) -> Result<(), String> {
        if record.state.is_published() {
            self.consul
                .register_service(&self.registration(record, values))
                .await
        } else {
            self.consul
                .deregister_service(&Self::service_id(&record.hostname))
                .await
        }
    }

    async fn remove(&self, hostname: &str) -> Result<(), String> {
        self.consul
            .deregister_service(&Self::service_id(hostname))
            .await?;
        self.consul.kv_delete(&self.key(hostname)).await
    }
}

/// Stand im Speicher, für Tests und den Lauf ohne Consul.
#[derive(Default)]
pub struct MemoryRegistry {
    records: Mutex<BTreeMap<String, NodeRecord>>,
    published: Mutex<BTreeMap<String, (NodeRecord, Publication)>>,
    failure: Mutex<Option<String>>,
}

impl MemoryRegistry {
    pub fn new() -> Self {
        Self::default()
    }

    pub fn fail_with(&self, message: &str) {
        *self.failure.lock().unwrap_or_else(|e| e.into_inner()) = Some(message.to_owned());
    }

    pub fn heal(&self) {
        *self.failure.lock().unwrap_or_else(|e| e.into_inner()) = None;
    }

    pub fn records(&self) -> Vec<NodeRecord> {
        self.records
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .values()
            .cloned()
            .collect()
    }

    /// Was der Verteiler sähe: Knoten, die als Dienst gemeldet sind.
    pub fn published(&self) -> Vec<(NodeRecord, Publication)> {
        self.published
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .values()
            .cloned()
            .collect()
    }

    fn check(&self) -> Result<(), String> {
        match &*self.failure.lock().unwrap_or_else(|e| e.into_inner()) {
            Some(message) => Err(message.clone()),
            None => Ok(()),
        }
    }
}

#[async_trait]
impl NodeRegistry for MemoryRegistry {
    async fn load(&self) -> Result<Vec<NodeRecord>, String> {
        self.check()?;
        Ok(self.records())
    }

    async fn save(&self, record: &NodeRecord) -> Result<(), String> {
        self.check()?;
        self.records
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .insert(record.hostname.clone(), record.clone());
        Ok(())
    }

    async fn publish(&self, record: &NodeRecord, values: &Publication) -> Result<(), String> {
        self.check()?;
        let mut published = self.published.lock().unwrap_or_else(|e| e.into_inner());
        if record.state.is_published() {
            published.insert(record.hostname.clone(), (record.clone(), *values));
        } else {
            published.remove(&record.hostname);
        }
        Ok(())
    }

    async fn remove(&self, hostname: &str) -> Result<(), String> {
        self.check()?;
        self.records
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .remove(hostname);
        self.published
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .remove(hostname);
        Ok(())
    }
}

fn check_of(url: String, interval: Duration, timeout: Duration) -> ServiceCheck {
    ServiceCheck {
        name: "Edge erreichbar".into(),
        http: url,
        interval: format!("{}s", interval.as_secs().max(1)),
        timeout: format!("{}s", timeout.as_secs().max(1)),
    }
}
