//! Abgleich und Aufsicht: je Sender ein Prozess mit dem Skript aus control. Geänderte Skripte starten den
//! Prozess neu, abgestürzte Prozesse starten nach wachsender Wartezeit (1 s, 2 s, 4 s …, gedeckelt) neu.
//! Endet ein neues Skript mehrmals hintereinander kurz nach dem Start, läuft der Sender mit dem letzten bewährten weiter.

use crate::sound::{self, SoundError};
use crate::standby::StandbyPlan;
use control_client::{write_private_atomic, CachedFile};
use serde::{Deserialize, Serialize};
use serde_json::Value;
use std::collections::BTreeMap;
use std::fmt;
use std::fs;
use std::io;
use std::path::{Path, PathBuf};
use std::time::{Duration, Instant};
use tracing::{error, info, warn};

#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
pub struct StationScript {
    pub station: String,
    pub hash: String,
    pub script: String,
    /// Klangwerte für `sound.apply`. Sie zählen nicht zum Hash: Eine Änderung geht live an den Prozess.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub sound: Option<Value>,
}

#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct ScriptList {
    pub scripts: Vec<StationScript>,
    /// Plan für die Überbrückung bei einem Neustart; fehlt bei einem control ohne diese Funktion.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub standby: Option<StandbyPlan>,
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
    /// Woran das Skript aus control scheitert, solange stattdessen das letzte bewährte läuft.
    pub fallback: Option<String>,
    /// Das Skript aus control läuft lange genug, um als bewährt zu gelten.
    pub proven: bool,
}

/// Mit diesem Code endet Liquidsoap nach einem Fehler im Datenstrom der Quelle (`stream_error` im Skript). Daran ist die
/// Quelle schuld; ein älteres Skript hilft dagegen nicht.
const STREAM_ERROR_EXIT: i32 = 75;

/// Ein Skript, das lange genug gelaufen ist, um bei Bedarf wieder zu starten.
#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
pub struct ProvenScript {
    pub hash: String,
    pub script: String,
}

/// Regeln für die Rückkehr zum bewährten Skript.
struct Rollback {
    proven_after: Duration,
    attempts: u32,
    store: CachedFile<BTreeMap<String, ProvenScript>>,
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
    /// Schickt eine Zeile an den Steuer-Socket und liefert die Antwort ohne `END`.
    fn command(&self, socket: &Path, line: &str) -> io::Result<String>;
}

struct Slot {
    hash: String,
    script: String,
    sound: Option<Value>,
    process: Option<Box<dyn RunningProcess>>,
    state: State,
    restarts: u32,
    last_exit: Option<String>,
    failures: u32,
    started_at: Option<Instant>,
    retry_at: Option<Instant>,
    /// Ende kurz nach dem Start, hintereinander gezählt.
    early_exits: u32,
    proven: bool,
    fallback: Option<String>,
}

pub struct Agent<R: ProcessRunner> {
    runner: R,
    script_dir: PathBuf,
    backoff_max: Duration,
    slots: BTreeMap<String, Slot>,
    rollback: Option<Rollback>,
    proven: BTreeMap<String, ProvenScript>,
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
            rollback: None,
            proven: BTreeMap::new(),
        }
    }

    /// Schaltet die Rückkehr zum bewährten Skript ein: Ein Skript gilt nach `proven_after` Laufzeit als bewährt; endet ein
    /// neues `attempts` Mal hintereinander vorher, startet das bewährte. 0 Versuche schalten das ab.
    pub fn with_rollback(
        mut self,
        proven_after: Duration,
        attempts: u32,
        store: impl Into<PathBuf>,
    ) -> Self {
        if attempts > 0 {
            let store = CachedFile::new(store);
            self.proven = store.load().unwrap_or_default();
            self.rollback = Some(Rollback {
                proven_after,
                attempts,
                store,
            });
        }
        self
    }

    fn store_proven(&self) {
        if let Some(rollback) = &self.rollback {
            if let Err(e) = rollback.store.store(&self.proven) {
                warn!(
                    "Die bewährten Skripte ließen sich nicht nach {} schreiben: {e}. Prüfe AGENT_PROVEN_PATH.",
                    rollback.store.path().display()
                );
            }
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
            if self.proven.remove(&station).is_some() {
                self.store_proven();
            }
            info!("Sender {station} ist in control nicht mehr aktiv; Liquidsoap ist gestoppt.");
        }

        for (station, script) in wanted {
            let path = self.script_path(&station);
            let changed = match self.slots.get_mut(&station) {
                Some(slot) if slot.hash == script.hash => {
                    if slot.sound != script.sound {
                        if let Some(values) = script.sound {
                            push_sound(&self.runner, &station, &path, slot, values);
                        }
                    }
                    continue;
                }
                Some(slot)
                    if slot.fallback.is_some()
                        && self
                            .proven
                            .get(&station)
                            .is_some_and(|p| p.hash == script.hash) =>
                {
                    info!("Die Änderung für {station} ist zurückgenommen; die laufende Fassung gilt wieder.");
                    slot.hash = script.hash;
                    slot.script = script.script;
                    slot.fallback = None;
                    slot.early_exits = 0;
                    slot.proven = true;
                    if slot.sound != script.sound {
                        if let Some(values) = script.sound {
                            push_sound(&self.runner, &station, &path, slot, values);
                        }
                    }
                    continue;
                }
                Some(_) => true,
                None => false,
            };
            if let Some(values) = &script.sound {
                if let Err(e) = write_sound(&path, values) {
                    warn!("{e}");
                }
            }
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
            slot.script = script.script;
            slot.sound = script.sound;
            slot.failures = 0;
            slot.early_exits = 0;
            slot.proven = false;
            slot.fallback = None;
            start_slot(&self.runner, &station, &path, slot, now, self.backoff_max);
        }
    }

    /// Prüft die Prozesse: beendete werden zum Neustart vorgemerkt, fällige gestartet. Was lange genug läuft, gilt als
    /// bewährt; was mehrmals gleich nach dem Start endet, weicht dem bewährten Skript.
    pub fn supervise(&mut self, now: Instant) {
        let mut newly_proven = false;
        for (station, slot) in self.slots.iter_mut() {
            if let Some(process) = slot.process.as_mut() {
                match process.try_wait() {
                    Ok(Some(exit)) => {
                        slot.process = None;
                        let ran = slot
                            .started_at
                            .map_or(Duration::ZERO, |t| now.saturating_duration_since(t));
                        if ran >= self.backoff_max {
                            slot.failures = 0;
                        }
                        slot.failures += 1;
                        if let Some(rollback) = &self.rollback {
                            if ran >= rollback.proven_after {
                                slot.early_exits = 0;
                            } else if exit.code != Some(STREAM_ERROR_EXIT) {
                                slot.early_exits += 1;
                            }
                            let proven = self
                                .proven
                                .get(station)
                                .filter(|p| slot.fallback.is_none() && p.hash != slot.hash);
                            if let Some(proven) =
                                proven.filter(|_| slot.early_exits >= rollback.attempts)
                            {
                                let path = self.script_dir.join(format!("{station}.liq"));
                                match write_private_atomic(&path, proven.script.as_bytes()) {
                                    Ok(()) => {
                                        error!(
                                            "Das neue Skript für {station} endet {} Mal hintereinander kurz nach dem Start ({exit}). Der Sender läuft mit der vorherigen Fassung weiter, bis sich seine Einstellungen ändern.",
                                            slot.early_exits
                                        );
                                        slot.last_exit = Some(exit.to_string());
                                        slot.fallback = Some(exit.to_string());
                                        slot.failures = 0;
                                        slot.restarts += 1;
                                        start_slot(
                                            &self.runner,
                                            station,
                                            &path,
                                            slot,
                                            now,
                                            self.backoff_max,
                                        );
                                        continue;
                                    }
                                    Err(e) => error!(
                                        "Die vorherige Fassung für {station} ließ sich nicht nach {} schreiben: {e}. Prüfe AGENT_SCRIPT_DIR.",
                                        path.display()
                                    ),
                                }
                            }
                        }
                        let delay = backoff(slot.failures, self.backoff_max);
                        slot.retry_at = Some(now + delay);
                        slot.state = State::Restarting;
                        slot.last_exit = Some(exit.to_string());
                        warn!(
                            "Liquidsoap für {station} ist {exit}; Neustart in {} s.",
                            delay.as_secs_f32()
                        );
                    }
                    Ok(None) => {
                        let lasted = self.rollback.as_ref().is_some_and(|r| {
                            slot.started_at
                                .is_some_and(|t| now.saturating_duration_since(t) >= r.proven_after)
                        });
                        if lasted && !slot.proven && slot.fallback.is_none() {
                            slot.proven = true;
                            slot.early_exits = 0;
                            if self.proven.get(station).is_none_or(|p| p.hash != slot.hash) {
                                self.proven.insert(
                                    station.clone(),
                                    ProvenScript {
                                        hash: slot.hash.clone(),
                                        script: slot.script.clone(),
                                    },
                                );
                                newly_proven = true;
                            }
                        }
                    }
                    Err(e) => warn!("Zustand von Liquidsoap für {station} ist nicht lesbar: {e}"),
                }
            } else if slot.state == State::Restarting && slot.retry_at.is_some_and(|t| t <= now) {
                slot.restarts += 1;
                let path = self.script_dir.join(format!("{station}.liq"));
                start_slot(&self.runner, station, &path, slot, now, self.backoff_max);
            }
        }
        if newly_proven {
            self.store_proven();
        }
    }

    /// Setzt neue Klangwerte: Datei für den nächsten Start und, wenn der Prozess läuft, sofort über den Socket.
    pub fn apply_sound(&mut self, station: &str, values: Value) -> Result<(), SoundError> {
        let path = self.script_path(station);
        let slot = self
            .slots
            .get_mut(station)
            .ok_or_else(|| SoundError::Unknown(station.to_owned()))?;
        write_sound(&path, &values)?;
        let line = sound::apply_line(&values);
        slot.sound = Some(values);
        command_slot(&self.runner, station, &path, slot, &line).map(|_| ())
    }

    /// Schickt einen Befehl an den laufenden Prozess, etwa `sound.meters`.
    pub fn command(&mut self, station: &str, line: &str) -> Result<String, SoundError> {
        let path = self.script_path(station);
        let slot = self
            .slots
            .get_mut(station)
            .ok_or_else(|| SoundError::Unknown(station.to_owned()))?;
        command_slot(&self.runner, station, &path, slot, line)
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
                fallback: slot.fallback.clone(),
                proven: slot.proven,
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
            script: String::new(),
            sound: None,
            process: None,
            state: State::Stopped,
            restarts: 0,
            last_exit: None,
            failures: 0,
            started_at: None,
            retry_at: None,
            early_exits: 0,
            proven: false,
            fallback: None,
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

fn write_sound(script: &Path, values: &Value) -> Result<(), SoundError> {
    let path = sound::sound_path(script);
    write_private_atomic(&path, values.to_string().as_bytes()).map_err(|e| SoundError::File {
        path: path.display().to_string(),
        reason: e.to_string(),
    })
}

/// Befehl an einen Prozess. Ohne laufenden Prozess oder offenen Socket gilt er als „startet gerade“.
fn command_slot<R: ProcessRunner>(
    runner: &R,
    station: &str,
    script: &Path,
    slot: &Slot,
    line: &str,
) -> Result<String, SoundError> {
    let socket = sound::socket_path(script);
    if slot.process.is_none() || slot.state != State::Running || !socket.exists() {
        return Err(SoundError::NotRunning(station.to_owned()));
    }
    let reply = runner
        .command(&socket, line)
        .map_err(|e| SoundError::Socket {
            station: station.to_owned(),
            reason: e.to_string(),
        })?;
    sound::check_reply(reply)
}

/// Neue Werte aus dem Abgleich: Datei schreiben und an den laufenden Prozess schicken. Fehler bleiben ohne Folgen für
/// die Sendung; der Prozess liest die Datei beim nächsten Start.
fn push_sound<R: ProcessRunner>(
    runner: &R,
    station: &str,
    script: &Path,
    slot: &mut Slot,
    values: Value,
) {
    if let Err(e) = write_sound(script, &values) {
        warn!("{e}");
    }
    let line = sound::apply_line(&values);
    slot.sound = Some(values);
    match command_slot(runner, station, script, slot, &line) {
        Ok(_) => info!("Neue Klangwerte für {station} gelten."),
        Err(SoundError::NotRunning(_)) => {}
        Err(e) => warn!("{e}"),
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
