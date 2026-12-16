//! Abgleich und Aufsicht: je Sender ein Prozess mit dem Skript aus control. Geänderte Skripte starten den
//! Prozess neu, abgestürzte Prozesse starten nach wachsender Wartezeit (1 s, 2 s, 4 s …, gedeckelt) neu.

use control_client::write_private_atomic;
use serde::{Deserialize, Serialize};
use std::collections::BTreeMap;
use std::fmt;
use std::fs;
use std::io;
use std::path::{Path, PathBuf};
use std::time::{Duration, Instant};
use tracing::{error, info, warn};

#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct StationScript {
    pub station: String,
    pub hash: String,
    pub script: String,
}

#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct ScriptList {
    pub scripts: Vec<StationScript>,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "lowercase")]
pub enum State {
    Running,
    Restarting,
    Stopped,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct StationStatus {
    pub station: String,
    pub hash: String,
    pub state: State,
    pub restarts: u32,
    pub last_exit: Option<String>,
}

/// Wie ein Prozess endete.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Exit {
    pub code: Option<i32>,
    pub signal: Option<i32>,
}

impl fmt::Display for Exit {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match (self.code, self.signal) {
            (Some(code), _) => write!(f, "beendet mit Exit-Code {code}"),
            (None, Some(signal)) => write!(f, "beendet durch Signal {signal}"),
            (None, None) => f.write_str("beendet"),
        }
    }
}

pub trait RunningProcess: Send {
    /// `Some`, sobald der Prozess beendet ist.
    fn try_wait(&mut self) -> io::Result<Option<Exit>>;
    /// Beendet den Prozess und wartet darauf.
    fn stop(&mut self) -> io::Result<()>;
}

pub trait ProcessRunner: Send {
    fn spawn(&self, station: &str, script: &Path) -> io::Result<Box<dyn RunningProcess>>;
}

struct Slot {
    hash: String,
    process: Option<Box<dyn RunningProcess>>,
    state: State,
    restarts: u32,
    last_exit: Option<String>,
    failures: u32,
    started_at: Option<Instant>,
    retry_at: Option<Instant>,
}

pub struct Agent<R: ProcessRunner> {
    runner: R,
    script_dir: PathBuf,
    backoff_max: Duration,
    slots: BTreeMap<String, Slot>,
}

/// Erlaubte Namen von Sendern; schützt die Ablage vor Pfaden wie „../x“.
pub fn valid_station(name: &str) -> bool {
    let bytes = name.as_bytes();
    !bytes.is_empty()
        && bytes.len() <= 63
        && bytes[0].is_ascii_alphanumeric()
        && bytes
            .iter()
            .all(|b| b.is_ascii_lowercase() || b.is_ascii_digit() || *b == b'-')
}

impl<R: ProcessRunner> Agent<R> {
    pub fn new(runner: R, script_dir: impl Into<PathBuf>, backoff_max: Duration) -> Self {
        Self {
            runner,
            script_dir: script_dir.into(),
            backoff_max,
            slots: BTreeMap::new(),
        }
    }

    pub fn runner(&self) -> &R {
        &self.runner
    }

    pub fn script_path(&self, station: &str) -> PathBuf {
        self.script_dir.join(format!("{station}.liq"))
    }

    /// Wartezeit vor dem n-ten Neustart in Folge: 1 s, 2 s, 4 s …, höchstens `backoff_max`.
    pub fn backoff(&self, failures: u32) -> Duration {
        backoff(failures, self.backoff_max)
    }

    /// Bringt die laufenden Prozesse auf den Stand der Liste aus control.
    pub fn reconcile(&mut self, scripts: Vec<StationScript>, now: Instant) {
        let mut wanted = BTreeMap::new();
        for script in scripts {
            if valid_station(&script.station) {
                wanted.insert(script.station.clone(), script);
            } else {
                warn!(
                    "Sender „{}“ übersprungen: Der Name passt nicht zu a-z, 0-9 und Bindestrich.",
                    script.station
                );
            }
        }

        let removed: Vec<String> = self
            .slots
            .keys()
            .filter(|s| !wanted.contains_key(*s))
            .cloned()
            .collect();
        for station in removed {
            if let Some(mut slot) = self.slots.remove(&station) {
                stop_slot(&station, &mut slot);
            }
            let _ = fs::remove_file(self.script_path(&station));
            info!("Sender {station} ist in control nicht mehr aktiv; Liquidsoap ist gestoppt.");
        }

        for (station, script) in wanted {
            let path = self.script_path(&station);
            let changed = match self.slots.get(&station) {
                Some(slot) if slot.hash == script.hash => continue,
                Some(_) => true,
                None => false,
            };
            if let Err(e) = write_private_atomic(&path, script.script.as_bytes()) {
                error!("Skript für {station} ließ sich nicht nach {} schreiben: {e}. Prüfe AGENT_SCRIPT_DIR.", path.display());
                let slot = self
                    .slots
                    .entry(station.clone())
                    .or_insert_with(Slot::empty);
                slot.hash.clear();
                slot.state = State::Stopped;
                slot.last_exit = Some(format!("Skript ließ sich nicht schreiben: {e}"));
                continue;
            }
            let slot = self
                .slots
                .entry(station.clone())
                .or_insert_with(Slot::empty);
            if changed {
                stop_slot(&station, slot);
                slot.restarts += 1;
                info!("Skript für {station} hat sich geändert; Liquidsoap startet neu.");
            }
            slot.hash = script.hash;
            slot.failures = 0;
            start_slot(&self.runner, &station, &path, slot, now, self.backoff_max);
        }
    }

    /// Prüft die Prozesse: beendete werden zum Neustart vorgemerkt, fällige gestartet.
    pub fn supervise(&mut self, now: Instant) {
        for (station, slot) in self.slots.iter_mut() {
            if let Some(process) = slot.process.as_mut() {
                match process.try_wait() {
                    Ok(Some(exit)) => {
                        slot.process = None;
                        if slot
                            .started_at
                            .is_some_and(|t| now.duration_since(t) >= self.backoff_max)
                        {
                            slot.failures = 0;
                        }
                        slot.failures += 1;
                        let delay = backoff(slot.failures, self.backoff_max);
                        slot.retry_at = Some(now + delay);
                        slot.state = State::Restarting;
                        slot.last_exit = Some(exit.to_string());
                        warn!(
                            "Liquidsoap für {station} ist {exit}; Neustart in {} s.",
                            delay.as_secs_f32()
                        );
                    }
                    Ok(None) => {}
                    Err(e) => warn!("Zustand von Liquidsoap für {station} ist nicht lesbar: {e}"),
                }
            } else if slot.state == State::Restarting && slot.retry_at.is_some_and(|t| t <= now) {
                slot.restarts += 1;
                let path = self.script_dir.join(format!("{station}.liq"));
                start_slot(&self.runner, station, &path, slot, now, self.backoff_max);
            }
        }
    }

    pub fn status(&self) -> Vec<StationStatus> {
        self.slots
            .iter()
            .map(|(station, slot)| StationStatus {
                station: station.clone(),
                hash: slot.hash.clone(),
                state: slot.state,
                restarts: slot.restarts,
                last_exit: slot.last_exit.clone(),
            })
            .collect()
    }

    pub fn stop_all(&mut self) {
        for (station, slot) in self.slots.iter_mut() {
            stop_slot(station, slot);
        }
    }
}

impl Slot {
    fn empty() -> Self {
        Self {
            hash: String::new(),
            process: None,
            state: State::Stopped,
            restarts: 0,
            last_exit: None,
            failures: 0,
            started_at: None,
            retry_at: None,
        }
    }
}

fn backoff(failures: u32, max: Duration) -> Duration {
    let exponent = failures.saturating_sub(1).min(20);
    Duration::from_secs(1u64 << exponent).min(max)
}

fn start_slot<R: ProcessRunner>(
    runner: &R,
    station: &str,
    path: &Path,
    slot: &mut Slot,
    now: Instant,
    max: Duration,
) {
    match runner.spawn(station, path) {
        Ok(process) => {
            slot.process = Some(process);
            slot.state = State::Running;
            slot.started_at = Some(now);
            slot.retry_at = None;
        }
        Err(e) => {
            slot.failures += 1;
            let delay = backoff(slot.failures, max);
            slot.state = State::Restarting;
            slot.retry_at = Some(now + delay);
            slot.last_exit = Some(format!("Start fehlgeschlagen: {e}"));
            error!("Liquidsoap für {station} startet nicht: {e}. Prüfe LIQUIDSOAP_BIN; neuer Versuch in {} s.", delay.as_secs_f32());
        }
    }
}

fn stop_slot(station: &str, slot: &mut Slot) {
    if let Some(mut process) = slot.process.take() {
        if let Err(e) = process.stop() {
            warn!("Liquidsoap für {station} ließ sich nicht sauber beenden: {e}");
        }
    }
    slot.state = State::Stopped;
    slot.retry_at = None;
}
