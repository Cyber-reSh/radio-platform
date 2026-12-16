//! Abgleich der Tabelle mit control. Neue Versionen werden übernommen und abgelegt; fällt control aus, gilt
//! die letzte Tabelle weiter. Beim Start ohne control gilt die abgelegte Tabelle.

use crate::routing::RoutingTable;
use control_client::{CachedFile, ControlClient, ControlError};
use std::future::Future;
use std::sync::{Arc, RwLock};
use tracing::{info, warn};

pub const ROUTING_PATH: &str = "/api/internal/routing";

pub type SharedTable = Arc<RwLock<Option<Arc<RoutingTable>>>>;

pub trait TableSource {
    fn fetch(&self) -> impl Future<Output = Result<RoutingTable, ControlError>> + Send;
}

impl TableSource for ControlClient {
    async fn fetch(&self) -> Result<RoutingTable, ControlError> {
        self.get_json(ROUTING_PATH).await
    }
}

pub struct Refresher<S: TableSource> {
    source: S,
    cache: CachedFile<RoutingTable>,
    table: SharedTable,
    reachable: Option<bool>,
}

impl<S: TableSource> Refresher<S> {
    pub fn new(source: S, cache: CachedFile<RoutingTable>, table: SharedTable) -> Self {
        Self {
            source,
            cache,
            table,
            reachable: None,
        }
    }

    pub fn source(&self) -> &S {
        &self.source
    }

    /// Lädt die abgelegte Tabelle, solange noch keine gilt.
    pub fn load_cache(&self) -> bool {
        if current(&self.table).is_some() {
            return false;
        }
        match self.cache.load() {
            Some(table) => {
                info!(
                    "Start mit der abgelegten Tabelle {} ({} Streams).",
                    self.cache.path().display(),
                    table.streams.len()
                );
                set(&self.table, table);
                true
            }
            None => false,
        }
    }

    /// Ein Abgleich. `true`, wenn eine neue Version gilt.
    pub async fn refresh(&mut self) -> bool {
        match self.source.fetch().await {
            Ok(table) => {
                if self.reachable == Some(false) {
                    info!("control ist wieder erreichbar.");
                }
                self.reachable = Some(true);
                if current(&self.table).is_some_and(|t| t.version == table.version) {
                    return false;
                }
                if let Err(e) = self.cache.store(&table) {
                    warn!(
                        "Die Tabelle ließ sich nicht nach {} schreiben: {e}",
                        self.cache.path().display()
                    );
                }
                info!(
                    "Neue Tabelle {} mit {} Streams.",
                    &table.version[..table.version.len().min(12)],
                    table.streams.len()
                );
                set(&self.table, table);
                true
            }
            Err(e) => {
                if self.reachable != Some(false) {
                    warn!("{e}. Der Verteiler arbeitet mit der letzten Tabelle weiter.");
                }
                self.reachable = Some(false);
                self.load_cache()
            }
        }
    }
}

pub fn current(table: &SharedTable) -> Option<Arc<RoutingTable>> {
    table.read().ok().and_then(|t| t.clone())
}

fn set(shared: &SharedTable, table: RoutingTable) {
    if let Ok(mut slot) = shared.write() {
        *slot = Some(Arc::new(table));
    }
}
