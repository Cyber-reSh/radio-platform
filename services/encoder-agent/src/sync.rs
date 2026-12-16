//! Abgleich mit control. Ist control erreichbar, gilt dessen Liste und wird abgelegt. Ist control beim Start
//! nicht erreichbar, gilt die abgelegte Liste. Fällt control später aus, bleibt alles, wie es ist.

use crate::agent::{ScriptList, StationScript};
use control_client::{CachedFile, ControlClient, ControlError};
use std::future::Future;
use tracing::{info, warn};

pub const SCRIPTS_PATH: &str = "/api/internal/encoder/scripts";

pub trait ScriptSource {
    fn fetch(&self) -> impl Future<Output = Result<Vec<StationScript>, ControlError>> + Send;
}

impl ScriptSource for ControlClient {
    async fn fetch(&self) -> Result<Vec<StationScript>, ControlError> {
        self.get_json::<ScriptList>(SCRIPTS_PATH)
            .await
            .map(|list| list.scripts)
    }
}

#[derive(Debug, PartialEq, Eq)]
pub enum Outcome {
    /// Neue Liste aus control.
    Fresh(Vec<StationScript>),
    /// control fehlt beim Start; die abgelegte Liste gilt.
    FromCache(Vec<StationScript>),
    /// control fehlt; die laufenden Prozesse bleiben unverändert.
    Unchanged,
}

pub struct Syncer<S: ScriptSource> {
    source: S,
    cache: CachedFile<ScriptList>,
    applied_once: bool,
    reachable: Option<bool>,
}

impl<S: ScriptSource> Syncer<S> {
    pub fn new(source: S, cache: CachedFile<ScriptList>) -> Self {
        Self {
            source,
            cache,
            applied_once: false,
            reachable: None,
        }
    }

    pub fn source(&self) -> &S {
        &self.source
    }

    pub async fn next(&mut self) -> Outcome {
        match self.source.fetch().await {
            Ok(scripts) => {
                if self.reachable == Some(false) {
                    info!("control ist wieder erreichbar; der Abgleich läuft weiter.");
                }
                self.reachable = Some(true);
                self.applied_once = true;
                let list = ScriptList { scripts };
                if self.cache.load().as_ref() != Some(&list) {
                    if let Err(e) = self.cache.store(&list) {
                        warn!("Der Stand ließ sich nicht nach {} schreiben: {e}. Nach einem Neustart ohne control fehlen die Sender.", self.cache.path().display());
                    }
                }
                Outcome::Fresh(list.scripts)
            }
            Err(e) => {
                if self.reachable != Some(false) {
                    warn!("{e}. Die Sender laufen mit dem letzten Stand weiter.");
                }
                self.reachable = Some(false);
                if self.applied_once {
                    return Outcome::Unchanged;
                }
                self.applied_once = true;
                match self.cache.load() {
                    Some(list) => {
                        info!(
                            "Start mit dem abgelegten Stand aus {} ({} Sender).",
                            self.cache.path().display(),
                            list.scripts.len()
                        );
                        Outcome::FromCache(list.scripts)
                    }
                    None => {
                        warn!("Es gibt keinen abgelegten Stand; die Sender starten, sobald control erreichbar ist.");
                        self.applied_once = false;
                        Outcome::Unchanged
                    }
                }
            }
        }
    }
}
