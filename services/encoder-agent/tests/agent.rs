//! Abgleich und Aufsicht mit einem Prozess-Ersatz, der Starts zählt und Abstürze auf Befehl meldet.

use control_client::{CachedFile, ControlError};
use encoder_agent::agent::{
    Agent, Exit, ProcessRunner, RunningProcess, ScriptList, State, StationScript,
};
use encoder_agent::sound::{self, SoundError};
use encoder_agent::standby::StandbyPlan;
use encoder_agent::sync::{Outcome, ScriptSource, Syncer};
use serde_json::json;
use std::io;
use std::path::Path;
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

#[derive(Default)]
struct Log {
    commands: Vec<String>,
    replies: Vec<String>,
    spawns: Vec<String>,
    stops: Vec<String>,
    crash: Vec<String>,
    exit_code: Option<i32>,
}

#[derive(Clone, Default)]
struct FakeRunner(Arc<Mutex<Log>>);

struct FakeProcess {
    station: String,
    log: Arc<Mutex<Log>>,
}

impl ProcessRunner for FakeRunner {
    fn spawn(&self, station: &str, script: &Path) -> io::Result<Box<dyn RunningProcess>> {
        assert!(
            script.exists(),
            "Skript {} fehlt beim Start",
            script.display()
        );
        self.0.lock().unwrap().spawns.push(station.to_owned());
        // Wie Liquidsoap: Der Socket entsteht mit dem Start.
        std::fs::write(sound::socket_path(script), b"").unwrap();
        Ok(Box::new(FakeProcess {
            station: station.to_owned(),
            log: self.0.clone(),
        }))
    }

    fn command(&self, socket: &Path, line: &str) -> io::Result<String> {
        let mut log = self.0.lock().unwrap();
        log.commands.push(format!("{} {line}", socket.display()));
        Ok(if log.replies.is_empty() {
            "ok".into()
        } else {
            log.replies.remove(0)
        })
    }
}

impl RunningProcess for FakeProcess {
    fn try_wait(&mut self) -> io::Result<Option<Exit>> {
        let mut log = self.log.lock().unwrap();
        if let Some(index) = log.crash.iter().position(|s| *s == self.station) {
            log.crash.remove(index);
            return Ok(Some(Exit {
                code: log.exit_code.or(Some(1)),
                signal: None,
            }));
        }
        Ok(None)
    }

    fn stop(&mut self) -> io::Result<()> {
        self.log.lock().unwrap().stops.push(self.station.clone());
        Ok(())
    }
}

impl FakeRunner {
    fn spawns(&self, station: &str) -> usize {
        self.0
            .lock()
            .unwrap()
            .spawns
            .iter()
            .filter(|s| *s == station)
            .count()
    }
    fn stops(&self, station: &str) -> usize {
        self.0
            .lock()
            .unwrap()
            .stops
            .iter()
            .filter(|s| *s == station)
            .count()
    }
    fn commands(&self) -> Vec<String> {
        self.0.lock().unwrap().commands.clone()
    }
    fn reply(&self, text: &str) {
        self.0.lock().unwrap().replies.push(text.to_owned());
    }
    fn crash(&self, station: &str) {
        self.0.lock().unwrap().crash.push(station.to_owned());
    }
}

fn script(station: &str, hash: &str) -> StationScript {
    StationScript {
        station: station.into(),
        hash: hash.into(),
        script: format!("# {station} {hash}\n"),
        sound: None,
    }
}

fn agent(dir: &Path, backoff_max: Duration) -> Agent<FakeRunner> {
    Agent::new(FakeRunner::default(), dir, backoff_max)
}

#[test]
fn starts_one_process_per_station() {
    let dir = tempfile::tempdir().unwrap();
    let mut agent = agent(dir.path(), Duration::from_secs(60));
    agent.reconcile(
        vec![
            script("wismar", "a"),
            script("visador", "b"),
            script("luebeck", "c"),
        ],
        Instant::now(),
    );

    for station in ["wismar", "visador", "luebeck"] {
        assert_eq!(agent.runner().spawns(station), 1);
        assert!(dir.path().join(format!("{station}.liq")).exists());
    }
    assert!(agent
        .status()
        .iter()
        .all(|s| s.state == State::Running && s.restarts == 0));
}

#[cfg(unix)]
#[test]
fn script_files_are_private() {
    use std::os::unix::fs::PermissionsExt;
    let dir = tempfile::tempdir().unwrap();
    let mut agent = agent(dir.path(), Duration::from_secs(60));
    agent.reconcile(vec![script("wismar", "a")], Instant::now());
    let mode = std::fs::metadata(dir.path().join("wismar.liq"))
        .unwrap()
        .permissions()
        .mode()
        & 0o777;
    assert_eq!(mode, 0o600);
}

#[test]
fn restarts_only_station_whose_hash_changed() {
    let dir = tempfile::tempdir().unwrap();
    let mut agent = agent(dir.path(), Duration::from_secs(60));
    let now = Instant::now();
    agent.reconcile(vec![script("wismar", "a"), script("visador", "b")], now);
    agent.reconcile(vec![script("wismar", "a"), script("visador", "b2")], now);

    assert_eq!(agent.runner().spawns("wismar"), 1);
    assert_eq!(agent.runner().stops("wismar"), 0);
    assert_eq!(agent.runner().spawns("visador"), 2);
    assert_eq!(agent.runner().stops("visador"), 1);
    assert_eq!(
        std::fs::read_to_string(dir.path().join("visador.liq")).unwrap(),
        "# visador b2\n"
    );
    let visador = agent
        .status()
        .into_iter()
        .find(|s| s.station == "visador")
        .unwrap();
    assert_eq!((visador.hash.as_str(), visador.restarts), ("b2", 1));
}

#[test]
fn stops_process_of_removed_station() {
    let dir = tempfile::tempdir().unwrap();
    let mut agent = agent(dir.path(), Duration::from_secs(60));
    let now = Instant::now();
    agent.reconcile(vec![script("wismar", "a"), script("visador", "b")], now);
    agent.reconcile(vec![script("wismar", "a")], now);

    assert_eq!(agent.runner().stops("visador"), 1);
    assert!(!dir.path().join("visador.liq").exists());
    assert_eq!(agent.status().len(), 1);
}

#[test]
fn rejects_station_names_that_leave_the_script_dir() {
    let dir = tempfile::tempdir().unwrap();
    let mut agent = agent(dir.path(), Duration::from_secs(60));
    agent.reconcile(
        vec![
            script("../boese", "a"),
            script("Gross", "b"),
            script("ok-1", "c"),
        ],
        Instant::now(),
    );
    assert_eq!(agent.status().len(), 1);
    assert_eq!(agent.runner().spawns("ok-1"), 1);
}

#[test]
fn restarts_crashed_process_with_growing_backoff_up_to_max() {
    let dir = tempfile::tempdir().unwrap();
    let mut agent = agent(dir.path(), Duration::from_secs(8));
    let start = Instant::now();
    agent.reconcile(vec![script("wismar", "a")], start);

    let mut now = start;
    let mut delays = Vec::new();
    for _ in 0..5 {
        agent.runner().crash("wismar");
        agent.supervise(now);
        let before = agent.runner().spawns("wismar");
        let crashed_at = now;
        let mut waited = Duration::ZERO;
        while agent.runner().spawns("wismar") == before {
            waited += Duration::from_millis(500);
            agent.supervise(crashed_at + waited);
            assert!(
                waited < Duration::from_secs(30),
                "kein Neustart nach Absturz"
            );
        }
        delays.push(waited.as_secs());
        now = crashed_at + waited;
    }

    assert_eq!(delays, vec![1, 2, 4, 8, 8]);
    let status = &agent.status()[0];
    assert_eq!(status.restarts, 5);
    assert_eq!(status.last_exit.as_deref(), Some("beendet mit Exit-Code 1"));
    assert_eq!(status.state, State::Running);
}

#[test]
fn stable_process_resets_backoff() {
    let dir = tempfile::tempdir().unwrap();
    let mut agent = agent(dir.path(), Duration::from_secs(8));
    let start = Instant::now();
    agent.reconcile(vec![script("wismar", "a")], start);
    agent.runner().crash("wismar");
    agent.supervise(start);
    agent.supervise(start + Duration::from_secs(1));
    assert_eq!(agent.runner().spawns("wismar"), 2);

    // Läuft länger als die Höchstwartezeit: Der nächste Absturz beginnt wieder bei 1 s.
    let later = start + Duration::from_secs(100);
    agent.runner().crash("wismar");
    agent.supervise(later);
    agent.supervise(later + Duration::from_secs(1));
    assert_eq!(agent.runner().spawns("wismar"), 3);
}

const PROVEN_AFTER: Duration = Duration::from_secs(60);

fn rollback_agent(dir: &Path, attempts: u32) -> Agent<FakeRunner> {
    agent(&dir.join("run"), Duration::from_secs(8)).with_rollback(
        PROVEN_AFTER,
        attempts,
        dir.join("data/proven-scripts.json"),
    )
}

/// Startet „alt“, lässt es bewährt laufen und wechselt dann auf „neu“. Gibt die Zeit des Wechsels zurück.
fn prove_and_change(agent: &mut Agent<FakeRunner>, start: Instant) -> Instant {
    agent.reconcile(vec![script("wismar", "alt")], start);
    agent.supervise(start + PROVEN_AFTER);
    let changed = start + PROVEN_AFTER + Duration::from_secs(1);
    agent.reconcile(vec![script("wismar", "neu")], changed);
    changed
}

/// Lässt den Prozess `times` Mal sofort enden und jeweils neu starten.
fn exit_early(agent: &mut Agent<FakeRunner>, mut now: Instant, times: u32) -> Instant {
    for _ in 0..times {
        agent.runner().crash("wismar");
        agent.supervise(now);
        now += Duration::from_secs(8);
        agent.supervise(now);
    }
    now
}

fn running_script(dir: &Path) -> String {
    std::fs::read_to_string(dir.join("run/wismar.liq")).unwrap()
}

#[test]
fn starts_the_proven_script_when_the_new_one_keeps_failing() {
    let dir = tempfile::tempdir().unwrap();
    let mut agent = rollback_agent(dir.path(), 3);
    let changed = prove_and_change(&mut agent, Instant::now());

    let now = exit_early(&mut agent, changed, 2);
    assert_eq!(running_script(dir.path()), "# wismar neu\n");
    assert_eq!(agent.status()[0].fallback, None);

    let now = exit_early(&mut agent, now, 1);
    assert_eq!(running_script(dir.path()), "# wismar alt\n");
    let status = &agent.status()[0];
    assert_eq!(status.fallback.as_deref(), Some("beendet mit Exit-Code 1"));
    assert_eq!(
        (status.state, status.hash.as_str()),
        (State::Running, "neu")
    );

    // Der Abgleich liefert weiter das neue Skript: Der Sender bleibt auf der alten Fassung.
    let spawns = agent.runner().spawns("wismar");
    agent.reconcile(vec![script("wismar", "neu")], now);
    agent.supervise(now + PROVEN_AFTER * 2);
    assert_eq!(agent.runner().spawns("wismar"), spawns);
    assert!(agent.status()[0].fallback.is_some());
}

#[test]
fn next_change_is_tried_again_and_a_reverted_one_keeps_running() {
    let dir = tempfile::tempdir().unwrap();
    let mut agent = rollback_agent(dir.path(), 2);
    let changed = prove_and_change(&mut agent, Instant::now());
    let now = exit_early(&mut agent, changed, 2);
    assert!(agent.status()[0].fallback.is_some());

    // Zurückgenommen: Das bewährte Skript läuft schon, ein Neustart wäre unnötig.
    let spawns = agent.runner().spawns("wismar");
    agent.reconcile(vec![script("wismar", "alt")], now);
    assert_eq!(agent.runner().spawns("wismar"), spawns);
    let status = &agent.status()[0];
    assert_eq!((status.hash.as_str(), &status.fallback), ("alt", &None));
    assert!(status.proven);

    // Eine neue Fassung bekommt wieder ihre Versuche.
    agent.reconcile(vec![script("wismar", "besser")], now);
    assert_eq!(running_script(dir.path()), "# wismar besser\n");
    let now = exit_early(&mut agent, now, 1);
    assert_eq!(running_script(dir.path()), "# wismar besser\n");
    assert!(!agent.status()[0].proven);
    agent.supervise(now + PROVEN_AFTER);
    let status = &agent.status()[0];
    assert_eq!((status.proven, &status.fallback), (true, &None));
}

#[test]
fn proven_script_survives_a_restart_of_the_agent() {
    let dir = tempfile::tempdir().unwrap();
    let mut first = rollback_agent(dir.path(), 2);
    prove_and_change(&mut first, Instant::now());
    drop(first);

    let mut second = rollback_agent(dir.path(), 2);
    let start = Instant::now();
    second.reconcile(vec![script("wismar", "neu")], start);
    exit_early(&mut second, start, 2);
    assert_eq!(running_script(dir.path()), "# wismar alt\n");
    assert!(second.status()[0].fallback.is_some());
}

#[test]
fn removed_station_forgets_its_proven_script() {
    let dir = tempfile::tempdir().unwrap();
    let mut agent = rollback_agent(dir.path(), 1);
    let now = prove_and_change(&mut agent, Instant::now());
    agent.reconcile(Vec::new(), now);
    let stored = std::fs::read_to_string(dir.path().join("data/proven-scripts.json")).unwrap();
    assert_eq!(stored, "{}");
}

#[test]
fn keeps_the_script_without_a_reason_to_roll_back() {
    // Ohne bewährtes Skript, abgeschaltet und bei einem Fehler im Datenstrom der Quelle (Exit-Code 75).
    for (attempts, prove, code) in [(2, false, 1), (0, true, 1), (2, true, 75)] {
        let dir = tempfile::tempdir().unwrap();
        let mut agent = rollback_agent(dir.path(), attempts);
        agent.runner().0.lock().unwrap().exit_code = Some(code);
        let start = Instant::now();
        let now = if prove {
            prove_and_change(&mut agent, start)
        } else {
            agent.reconcile(vec![script("wismar", "neu")], start);
            start
        };
        exit_early(&mut agent, now, 5);
        assert_eq!(
            running_script(dir.path()),
            "# wismar neu\n",
            "Versuche {attempts}, bewährt {prove}, Code {code}"
        );
        assert_eq!(agent.status()[0].fallback, None);
    }
}

#[test]
fn exits_far_apart_do_not_add_up() {
    let dir = tempfile::tempdir().unwrap();
    let mut agent = rollback_agent(dir.path(), 2);
    let mut now = prove_and_change(&mut agent, Instant::now());
    for _ in 0..4 {
        now = exit_early(&mut agent, now, 1) + PROVEN_AFTER;
        now = exit_early(&mut agent, now, 1);
    }
    assert_eq!(running_script(dir.path()), "# wismar neu\n");
}

struct FakeSource(Mutex<Result<Vec<StationScript>, ()>>);

fn scripts_prefix() -> String {
    "/_standby".to_owned()
}

fn plan(prefix: &str) -> StandbyPlan {
    StandbyPlan {
        prefix: prefix.to_owned(),
        max_hold_seconds: 180,
        formats: Vec::new(),
        mounts: Vec::new(),
    }
}

impl ScriptSource for FakeSource {
    async fn fetch(&self) -> Result<ScriptList, ControlError> {
        self.0
            .lock()
            .unwrap()
            .clone()
            .map(|scripts| ScriptList {
                scripts,
                standby: Some(plan(&scripts_prefix())),
            })
            .map_err(|_| ControlError::Unreachable("keine Verbindung".into()))
    }
}

#[tokio::test]
async fn keeps_processes_running_when_control_is_down() {
    let dir = tempfile::tempdir().unwrap();
    let source = FakeSource(Mutex::new(Ok(vec![
        script("wismar", "a"),
        script("visador", "b"),
    ])));
    let mut syncer = Syncer::new(
        source,
        CachedFile::<ScriptList>::new(dir.path().join("cache/scripts.json")),
    );
    let mut agent = agent(&dir.path().join("run"), Duration::from_secs(60));

    let Outcome::Fresh(scripts) = syncer.next().await else {
        panic!("erster Abgleich ohne Liste")
    };
    agent.reconcile(scripts, Instant::now());
    assert_eq!(agent.status().len(), 2);

    // control fällt aus: kein Abgleich, kein Stopp.
    *syncerless_source(&syncer).0.lock().unwrap() = Err(());
    for _ in 0..3 {
        assert_eq!(syncer.next().await, Outcome::Unchanged);
    }
    agent.supervise(Instant::now());
    assert_eq!(
        agent.runner().stops("wismar") + agent.runner().stops("visador"),
        0
    );
    assert!(agent.status().iter().all(|s| s.state == State::Running));
}

#[tokio::test]
async fn starts_from_cache_when_control_is_down_at_boot() {
    let dir = tempfile::tempdir().unwrap();
    let cache_path = dir.path().join("scripts.json");
    CachedFile::<ScriptList>::new(&cache_path)
        .store(&ScriptList {
            scripts: vec![script("luebeck", "c")],
            standby: Some(plan("/_ablage")),
        })
        .unwrap();
    let mut syncer = Syncer::new(
        FakeSource(Mutex::new(Err(()))),
        CachedFile::new(&cache_path),
    );
    let mut agent = agent(&dir.path().join("run"), Duration::from_secs(60));

    let Outcome::FromCache(scripts) = syncer.next().await else {
        panic!("Start ohne abgelegten Stand")
    };
    agent.reconcile(scripts, Instant::now());
    assert_eq!(agent.runner().spawns("luebeck"), 1);
    // Auch der Plan für die Überbrückung kommt aus der Ablage.
    assert_eq!(syncer.standby(), Some(&plan("/_ablage")));
    assert_eq!(syncer.next().await, Outcome::Unchanged);
    assert_eq!(syncer.standby(), Some(&plan("/_ablage")));
}

#[tokio::test]
async fn fresh_list_is_stored_for_the_next_start() {
    let dir = tempfile::tempdir().unwrap();
    let cache_path = dir.path().join("scripts.json");
    let mut syncer = Syncer::new(
        FakeSource(Mutex::new(Ok(vec![script("wismar", "a")]))),
        CachedFile::new(&cache_path),
    );
    assert_eq!(syncer.standby(), None);
    assert!(matches!(syncer.next().await, Outcome::Fresh(_)));
    assert_eq!(syncer.standby(), Some(&plan(&scripts_prefix())));
    let stored = CachedFile::<ScriptList>::new(&cache_path).load().unwrap();
    assert_eq!(stored.scripts, vec![script("wismar", "a")]);
    assert_eq!(stored.standby, Some(plan(&scripts_prefix())));
}

/// Ein control ohne Überbrückung schickt nur die Skripte; ein abgelegter Stand aus dieser Zeit bleibt lesbar.
#[test]
fn a_list_without_standby_plan_is_still_read() {
    let list: ScriptList =
        serde_json::from_str(r#"{"scripts":[{"station":"wismar","hash":"a","script":"x"}]}"#)
            .unwrap();
    assert_eq!(list.scripts.len(), 1);
    assert_eq!(list.standby, None);
    assert_eq!(
        serde_json::to_string(&list).unwrap(),
        r#"{"scripts":[{"station":"wismar","hash":"a","script":"x"}]}"#
    );
}

fn syncerless_source(syncer: &Syncer<FakeSource>) -> &FakeSource {
    syncer.source()
}

fn with_sound(station: &str, hash: &str, gain: f64) -> StationScript {
    StationScript {
        sound: Some(json!({"on_air": {"input_gain": gain}, "active": true})),
        ..script(station, hash)
    }
}

#[test]
fn sound_file_is_written_before_the_first_start() {
    let dir = tempfile::tempdir().unwrap();
    let mut agent = agent(dir.path(), Duration::from_secs(60));
    agent.reconcile(vec![with_sound("wismar", "a", 1.5)], Instant::now());

    let file = std::fs::read_to_string(dir.path().join("wismar.sound.json")).unwrap();
    assert_eq!(
        serde_json::from_str::<serde_json::Value>(&file).unwrap()["on_air"]["input_gain"],
        1.5
    );
    assert!(
        agent.runner().commands().is_empty(),
        "Beim Start gilt die Datei, ein Befehl ist überflüssig."
    );
}

#[test]
fn changed_sound_goes_live_without_restart() {
    let dir = tempfile::tempdir().unwrap();
    let mut agent = agent(dir.path(), Duration::from_secs(60));
    agent.reconcile(vec![with_sound("wismar", "a", 1.5)], Instant::now());
    agent.reconcile(vec![with_sound("wismar", "a", 1.5)], Instant::now());
    assert!(
        agent.runner().commands().is_empty(),
        "Gleiche Werte schicken nichts."
    );

    agent.reconcile(vec![with_sound("wismar", "a", -3.0)], Instant::now());

    assert_eq!(agent.runner().spawns("wismar"), 1);
    let commands = agent.runner().commands();
    assert_eq!(commands.len(), 1);
    assert!(
        commands[0]
            .ends_with(r#"wismar.sock sound.apply {"active":true,"on_air":{"input_gain":-3.0}}"#),
        "{}",
        commands[0]
    );
    let file = std::fs::read_to_string(dir.path().join("wismar.sound.json")).unwrap();
    assert!(file.contains("-3.0"));
}

#[test]
fn apply_sound_reports_unknown_station_and_rejections() {
    let dir = tempfile::tempdir().unwrap();
    let mut agent = agent(dir.path(), Duration::from_secs(60));
    agent.reconcile(vec![script("wismar", "a")], Instant::now());

    assert_eq!(
        agent.apply_sound("luebeck", json!({})),
        Err(SoundError::Unknown("luebeck".into()))
    );
    agent.runner().reply("error Unbekannte Werte: bogus");
    assert_eq!(
        agent.apply_sound("wismar", json!({"on_air": {"bogus": 1.0}})),
        Err(SoundError::Rejected("Unbekannte Werte: bogus".into()))
    );
    assert_eq!(agent.apply_sound("wismar", json!({"on_air": {}})), Ok(()));
    assert_eq!(agent.command("wismar", "sound.meters"), Ok("ok".into()));
}

#[test]
fn stopped_process_gets_values_from_the_file_at_next_start() {
    let dir = tempfile::tempdir().unwrap();
    let mut agent = agent(dir.path(), Duration::from_secs(60));
    agent.reconcile(vec![script("wismar", "a")], Instant::now());
    agent.runner().crash("wismar");
    agent.supervise(Instant::now());

    assert_eq!(
        agent.apply_sound("wismar", json!({"on_air": {"input_gain": 2.0}})),
        Err(SoundError::NotRunning("wismar".into()))
    );
    assert!(
        std::fs::read_to_string(dir.path().join("wismar.sound.json"))
            .unwrap()
            .contains("2.0")
    );
    assert!(agent.runner().commands().is_empty());
}
