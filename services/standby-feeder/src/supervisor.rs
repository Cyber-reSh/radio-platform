//! Steuerung: gleicht die Ausweich-Quellen mit dem Verzeichnis ab, hält die Konfiguration von Icecast auf
//! diesem Stand, trennt Hörer nach der Haltefrist und speist jede Quelle im Takt.

use crate::config::Config;
use crate::feed::Pacer;
use crate::frames::{Codec, Track};
use crate::icecast::{self, Login};
use crate::manifest::{self, Entry, Plan};
use crate::mounts::{render, standby_mount};
use std::collections::{BTreeMap, BTreeSet, HashMap};
use std::fs;
use std::io::{self, Write};
use std::net::TcpStream;
use std::path::Path;
use std::sync::Arc;
use std::time::Instant;
use tracing::{info, warn};

/// Lässt Icecast seine Konfiguration neu lesen.
pub trait Reloader {
    fn reload(&self) -> io::Result<()>;
}

struct Feed {
    entry: Entry,
    standby_mount: String,
    track: Arc<Track>,
    connection: Option<TcpStream>,
    pacer: Pacer,
    started: Instant,
    retry_at: Instant,
    parked_since: Option<Instant>,
    failing: bool,
}

pub struct Supervisor<R: Reloader> {
    config: Config,
    reloader: R,
    plan: Plan,
    /// Zerlegte Stille-Dateien je Dateiname und Codec; mehrere Mounts teilen sich ein Format.
    tracks: HashMap<(String, Codec), Arc<Track>>,
    feeds: BTreeMap<String, Feed>,
    /// Icecast hat schon einmal geantwortet; erst dann ist ein Signal zum Neuladen sicher.
    icecast_seen: bool,
    reload_pending: bool,
    /// Frühester Zeitpunkt der nächsten Abfrage nach wartenden Hörern; `None` fragt beim nächsten Abgleich.
    next_hold_check: Option<Instant>,
    warned: BTreeSet<String>,
    buffer: Vec<u8>,
}

impl<R: Reloader> Supervisor<R> {
    pub fn new(config: Config, reloader: R) -> Self {
        Self {
            config,
            reloader,
            plan: Plan::empty(),
            tracks: HashMap::new(),
            feeds: BTreeMap::new(),
            icecast_seen: false,
            reload_pending: false,
            next_hold_check: None,
            warned: BTreeSet::new(),
            buffer: Vec::new(),
        }
    }

    /// Mounts mit Ausweich-Quelle, nach Namen sortiert.
    pub fn mounts(&self) -> Vec<&str> {
        self.feeds.keys().map(String::as_str).collect()
    }

    /// Liest das Verzeichnis, gleicht Quellen und Konfiguration ab und setzt die Haltefrist durch.
    pub fn scan(&mut self, now: Instant) {
        let mut warnings = BTreeSet::new();
        self.read_plan(&mut warnings);
        self.sync_feeds(now, &mut warnings);
        let hold_check_due = match self.next_hold_check {
            Some(at) => now >= at,
            None => true,
        };
        if hold_check_due {
            self.enforce_hold(now, &mut warnings);
        }
        self.sync_config(&mut warnings);
        // Jede Meldung steht einmal im Protokoll, solange ihr Anlass besteht.
        for warning in warnings.difference(&self.warned) {
            warn!("{warning}");
        }
        self.warned = warnings;
    }

    fn read_plan(&mut self, warnings: &mut BTreeSet<String>) {
        let path = &self.config.manifest;
        let plan = match fs::read_to_string(path) {
            Ok(json) => manifest::parse(&json, self.config.max_mounts).map_err(|e| e.to_string()),
            // Ohne Verzeichnis gibt es keine Ausweich-Quellen: der Stand vor dem ersten Lauf des Encoders.
            Err(e) if e.kind() == io::ErrorKind::NotFound => Ok(Plan::empty()),
            Err(e) => Err(e.to_string()),
        };
        match plan {
            Ok(plan) => {
                warnings.extend(plan.skipped.iter().cloned());
                self.plan = plan;
            }
            Err(reason) => {
                warnings.insert(format!(
                    "Das Verzeichnis {} ist nicht lesbar: {reason} Der letzte Stand gilt weiter.",
                    path.display()
                ));
            }
        }
    }

    fn sync_feeds(&mut self, now: Instant, warnings: &mut BTreeSet<String>) {
        let mut wanted = BTreeMap::new();
        for entry in &self.plan.entries {
            let key = (entry.file.clone(), entry.codec);
            let track = match self.tracks.get(&key) {
                Some(track) => track.clone(),
                None => match load_track(&self.config, entry) {
                    Ok(track) => {
                        let track = Arc::new(track);
                        self.tracks.insert(key, track.clone());
                        track
                    }
                    Err(reason) => {
                        warnings.insert(format!(
                            "Mount „{}“ bleibt ohne Ausweich: Die Stille-Datei {} ist nicht nutzbar ({reason}). Der Encoder legt sie beim nächsten Abgleich neu an.",
                            entry.mount, entry.file
                        ));
                        continue;
                    }
                },
            };
            wanted.insert(entry.mount.clone(), (entry.clone(), track));
        }

        // Fällt ein Mount weg oder ändert sich sein Format, endet seine Quelle; Icecast trennt dann die Hörer,
        // die dort noch warten.
        let prefix = &self.plan.prefix;
        self.feeds.retain(|mount, feed| {
            let keep = wanted.get(mount).is_some_and(|(entry, _)| {
                *entry == feed.entry && standby_mount(prefix, mount) == feed.standby_mount
            });
            if !keep {
                info!("Ausweich für {mount} beendet.");
            }
            keep
        });
        for (mount, (entry, track)) in wanted {
            self.feeds.entry(mount.clone()).or_insert_with(|| Feed {
                standby_mount: standby_mount(prefix, &mount),
                entry,
                track,
                connection: None,
                pacer: Pacer::new(),
                started: now,
                retry_at: now,
                parked_since: None,
                failing: false,
            });
        }
        let feeds = &self.feeds;
        self.tracks.retain(|(file, codec), _| {
            feeds
                .values()
                .any(|feed| feed.entry.file == *file && feed.entry.codec == *codec)
        });
    }

    /// Wartet ein Hörer länger als die Haltefrist auf dem Ausweich, endet dessen Quelle kurz: Icecast trennt die
    /// Hörer, und niemand hört dauerhaft Stille oder zählt als Hörer eines Senders, der nicht sendet.
    /// Icecast schreibt jede Abfrage in sein Zugriffsprotokoll. Solange niemand wartet, liegt deshalb der eigene
    /// Abstand `STANDBY_HOLD_CHECK_INTERVAL` zwischen zwei Abfragen. Wartet jemand, oder ist die Antwort
    /// ausgeblieben, fragt der nächste Abgleich wieder: Die Frist endet so auf den Abgleich genau.
    fn enforce_hold(&mut self, now: Instant, warnings: &mut BTreeSet<String>) {
        if self.feeds.is_empty() && self.icecast_seen {
            return;
        }
        let login = Login {
            user: &self.config.admin_user,
            password: &self.config.admin_password,
        };
        let listeners = match icecast::listeners(
            self.config.icecast_addr,
            &login,
            self.config.io_timeout,
        ) {
            Ok(listeners) => listeners,
            Err(e) => {
                warnings.insert(format!(
                    "Die Hörer je Mount sind nicht lesbar ({e}). Bis dahin gilt die Haltefrist nicht."
                ));
                // Der Zeitpunkt der nächsten Abfrage bleibt stehen: Der nächste Abgleich fragt wieder.
                return;
            }
        };
        self.icecast_seen = true;
        let mut waiting = false;
        for (mount, feed) in &mut self.feeds {
            let parked = listeners.get(&feed.standby_mount).copied().unwrap_or(0);
            if parked == 0 {
                feed.parked_since = None;
                continue;
            }
            waiting = true;
            let since = *feed.parked_since.get_or_insert(now);
            if now.duration_since(since) >= self.plan.max_hold {
                info!(
                    "{parked} Hörer von {mount} nach {} s auf dem Ausweich getrennt: Der Sender ist nicht zurückgekehrt.",
                    self.plan.max_hold.as_secs()
                );
                feed.connection = None;
                feed.parked_since = None;
                feed.retry_at = now + self.config.retry;
            }
        }
        self.next_hold_check = if waiting {
            None
        } else {
            Some(now + self.config.hold_check)
        };
    }

    fn sync_config(&mut self, warnings: &mut BTreeSet<String>) {
        let base = match fs::read_to_string(&self.config.config_base) {
            Ok(base) => base,
            Err(e) => {
                warnings.insert(format!(
                    "Die Vorlage {} ist nicht lesbar ({e}). Icecast läuft ohne Ausweich-Mounts weiter.",
                    self.config.config_base.display()
                ));
                return;
            }
        };
        let desired = match render(&base, &self.plan.prefix, &self.mounts()) {
            Ok(desired) => desired,
            Err(e) => {
                warnings.insert(format!("{e} Icecast läuft ohne Ausweich-Mounts weiter."));
                return;
            }
        };
        let changed =
            fs::read_to_string(&self.config.config_path).ok().as_deref() != Some(desired.as_str());
        if !changed && !self.reload_pending {
            return;
        }
        // Vor der ersten Antwort hat Icecast seine Signalbehandlung womöglich noch nicht eingerichtet.
        if !self.icecast_seen {
            return;
        }
        if changed {
            if let Err(e) = write_private_atomic(&self.config.config_path, desired.as_bytes()) {
                warnings.insert(format!(
                    "Die Konfiguration {} lässt sich nicht schreiben ({e}). Icecast läuft mit dem alten Stand weiter.",
                    self.config.config_path.display()
                ));
                return;
            }
        }
        match self.reloader.reload() {
            Ok(()) => {
                self.reload_pending = false;
                info!(
                    "Icecast hat die Konfiguration neu gelesen: {} Mounts mit Ausweich.",
                    self.feeds.len()
                );
            }
            Err(e) => {
                self.reload_pending = true;
                warnings.insert(format!(
                    "Icecast ließ sich nicht zum Neuladen auffordern ({e}). Der nächste Abgleich versucht es erneut."
                ));
            }
        }
    }

    /// Verbindet fehlende Quellen und sendet die Frames, die zum Zeitpunkt `now` fällig sind.
    pub fn pump(&mut self, now: Instant) {
        let Self {
            config,
            feeds,
            buffer,
            icecast_seen,
            ..
        } = self;
        let login = Login {
            user: &config.source_user,
            password: &config.source_password,
        };
        for (mount, feed) in feeds.iter_mut() {
            if feed.connection.is_none() && now >= feed.retry_at {
                match icecast::open_source(
                    config.icecast_addr,
                    &feed.standby_mount,
                    &feed.entry.content_type,
                    &login,
                    config.io_timeout,
                ) {
                    Ok(stream) => {
                        info!(
                            "Ausweich für {mount} steht: {} als Schleife von {:.1} s.",
                            feed.entry.content_type,
                            feed.track.duration().as_secs_f32()
                        );
                        feed.connection = Some(stream);
                        feed.pacer = Pacer::new();
                        feed.started = now;
                        feed.failing = false;
                        *icecast_seen = true;
                    }
                    Err(e) => {
                        if !feed.failing {
                            warn!("Ausweich für {mount} steht nicht: {e} Der Speiser versucht es alle {} s erneut.", config.retry.as_secs_f32());
                        }
                        feed.failing = true;
                        feed.retry_at = now + config.retry;
                    }
                }
            }
            let Some(stream) = feed.connection.as_mut() else {
                continue;
            };
            buffer.clear();
            feed.pacer.due(
                &feed.track,
                now.duration_since(feed.started),
                config.lead,
                config.max_lag,
                buffer,
            );
            if buffer.is_empty() {
                continue;
            }
            if let Err(e) = stream.write_all(buffer) {
                warn!("Ausweich für {mount} unterbrochen ({e}). Der Speiser verbindet neu.");
                feed.connection = None;
                feed.failing = true;
                feed.retry_at = now + config.retry;
            }
        }
    }
}

fn load_track(config: &Config, entry: &Entry) -> Result<Track, String> {
    let path = config.dir.join(&entry.file);
    let size = fs::metadata(&path).map_err(|e| e.to_string())?.len();
    if size > config.max_file_bytes {
        return Err(format!(
            "{size} Byte, erlaubt sind {} (STANDBY_MAX_FILE_BYTES)",
            config.max_file_bytes
        ));
    }
    let data = fs::read(&path).map_err(|e| e.to_string())?;
    Track::parse(entry.codec, data).map_err(|e| e.to_string())
}

/// Schreibt die Datei vollständig oder gar nicht und lässt sie nur dem eigenen Nutzer: Sie enthält die
/// Passwörter von Icecast.
fn write_private_atomic(path: &Path, content: &[u8]) -> io::Result<()> {
    let mut temporary = path.as_os_str().to_owned();
    temporary.push(".neu");
    let temporary = Path::new(&temporary);
    let mut options = fs::OpenOptions::new();
    options.write(true).create(true).truncate(true);
    #[cfg(unix)]
    {
        use std::os::unix::fs::OpenOptionsExt;
        options.mode(0o600);
    }
    let mut file = options.open(temporary)?;
    file.write_all(content)?;
    file.sync_all()?;
    drop(file);
    fs::rename(temporary, path)
}

/// Schickt Icecast SIGHUP. Die PID stammt aus dessen PID-Datei; der Name des Prozesses wird vorher geprüft,
/// damit ein veralteter Eintrag keinen fremden Prozess trifft.
pub struct SignalReloader {
    pub pidfile: std::path::PathBuf,
    pub process_name: String,
}

impl Reloader for SignalReloader {
    fn reload(&self) -> io::Result<()> {
        let raw = fs::read_to_string(&self.pidfile).map_err(|e| {
            io::Error::other(format!(
                "die PID-Datei {} ist nicht lesbar: {e}",
                self.pidfile.display()
            ))
        })?;
        let pid: i32 = raw
            .trim()
            .parse()
            .ok()
            .filter(|pid| *pid > 0)
            .ok_or_else(|| {
                io::Error::other(format!(
                    "die PID-Datei {} enthält keine Prozessnummer",
                    self.pidfile.display()
                ))
            })?;
        let name = fs::read_to_string(format!("/proc/{pid}/comm")).map_err(|e| {
            io::Error::other(format!("Prozess {pid} aus der PID-Datei läuft nicht: {e}"))
        })?;
        if name.trim() != self.process_name {
            return Err(io::Error::other(format!(
                "Prozess {pid} aus der PID-Datei heißt „{}“, erwartet wird „{}“ (STANDBY_ICECAST_PROCESS)",
                name.trim(),
                self.process_name
            )));
        }
        send_hangup(pid)
    }
}

#[cfg(unix)]
fn send_hangup(pid: i32) -> io::Result<()> {
    // SAFETY: kill hat keine Speicherwirkung; Ziel ist der eben geprüfte Icecast-Prozess.
    if unsafe { libc::kill(pid as libc::pid_t, libc::SIGHUP) } == 0 {
        Ok(())
    } else {
        Err(io::Error::last_os_error())
    }
}

#[cfg(not(unix))]
fn send_hangup(_pid: i32) -> io::Result<()> {
    Err(io::Error::other(
        "Neuladen per Signal gibt es nur unter Linux",
    ))
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::frames::sample::{adts_frame, mp3_frame};
    use crate::icecast::fake::FakeIcecast;
    use std::cell::Cell;
    use std::rc::Rc;
    use std::time::Duration;
    use tempfile::TempDir;

    const MP3_KEY: &str = "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa";
    const AAC_KEY: &str = "bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb";
    const BASE: &str = "<icecast>\n    <!--STANDBY_MOUNTS-->\n</icecast>\n";

    #[derive(Clone, Default)]
    struct CountingReloader {
        calls: Rc<Cell<u32>>,
        fail: Rc<Cell<bool>>,
    }

    impl Reloader for CountingReloader {
        fn reload(&self) -> io::Result<()> {
            self.calls.set(self.calls.get() + 1);
            if self.fail.get() {
                Err(io::Error::other("kein Prozess"))
            } else {
                Ok(())
            }
        }
    }

    struct Bench {
        dir: TempDir,
        icecast: FakeIcecast,
        reloader: CountingReloader,
        supervisor: Supervisor<CountingReloader>,
        start: Instant,
    }

    fn bench(extra: &[(&str, &str)]) -> Bench {
        let dir = TempDir::new().unwrap();
        let icecast = FakeIcecast::start();
        let path = |name: &str| dir.path().join(name).to_string_lossy().into_owned();
        let mut vars: HashMap<String, String> = [
            ("ICECAST_SOURCE_PASSWORD", "quelle".to_owned()),
            ("ICECAST_ADMIN_PASSWORD", "verwaltung".to_owned()),
            ("STANDBY_DIR", path("standby")),
            ("STANDBY_CONFIG_BASE", path("icecast.base.xml")),
            ("STANDBY_CONFIG", path("icecast.xml")),
            ("STANDBY_ICECAST_ADDR", icecast.addr.to_string()),
            // Die Tests gleichen in eigenen Abständen ab; der Takt der Hörer-Abfrage hat eigene Tests.
            ("STANDBY_HOLD_CHECK_INTERVAL", "500ms".to_owned()),
        ]
        .into_iter()
        .map(|(k, v)| (k.to_owned(), v))
        .collect();
        for (k, v) in extra {
            vars.insert((*k).to_owned(), (*v).to_owned());
        }
        let config = Config::from_lookup(|name| vars.get(name).cloned()).unwrap();
        fs::create_dir(dir.path().join("standby")).unwrap();
        fs::write(&config.config_base, BASE).unwrap();
        fs::write(&config.config_path, BASE).unwrap();
        fs::write(
            config.dir.join(format!("{MP3_KEY}.bin")),
            mp3_frame().repeat(40),
        )
        .unwrap();
        fs::write(
            config.dir.join(format!("{AAC_KEY}.bin")),
            adts_frame(4, 371).repeat(40),
        )
        .unwrap();
        let reloader = CountingReloader::default();
        Bench {
            supervisor: Supervisor::new(config, reloader.clone()),
            dir,
            icecast,
            reloader,
            start: Instant::now(),
        }
    }

    impl Bench {
        fn manifest(&self, max_hold: u64, mounts: &[(&str, &str, &str)]) {
            let mounts: Vec<String> = mounts
                .iter()
                .map(|(mount, key, content_type)| {
                    format!(r#"{{"mount":"{mount}","file":"{key}.bin","content_type":"{content_type}"}}"#)
                })
                .collect();
            fs::write(
                self.dir.path().join("standby/manifest.json"),
                format!(
                    r#"{{"version":1,"prefix":"/_standby","max_hold_seconds":{max_hold},"mounts":[{}]}}"#,
                    mounts.join(",")
                ),
            )
            .unwrap();
        }

        fn config_xml(&self) -> String {
            fs::read_to_string(self.dir.path().join("icecast.xml")).unwrap()
        }

        fn at(&self, millis: u64) -> Instant {
            self.start + Duration::from_millis(millis)
        }

        /// Speist `seconds` Sekunden lang im Takt von 50 ms, ohne zu warten.
        fn run(&mut self, from_millis: u64, seconds: u64) {
            for tick in 0..=(seconds * 20) {
                self.supervisor.pump(self.at(from_millis + tick * 50));
            }
        }

        /// Zahl der Abfragen, die Icecast bisher bekommen hat.
        fn queries(&self) -> usize {
            self.icecast.state.lock().unwrap().admin_heads.len()
        }

        fn open_sources(&self) -> Vec<String> {
            let mut mounts: Vec<String> = self
                .icecast
                .sources()
                .into_iter()
                .filter(|s| s.open)
                .map(|s| s.mount)
                .collect();
            mounts.sort();
            mounts
        }
    }

    #[test]
    fn each_mount_of_the_manifest_gets_a_paced_source_and_its_config_sections() {
        let mut bench = bench(&[]);
        bench.manifest(
            180,
            &[
                ("/a/mp3", MP3_KEY, "audio/mpeg"),
                ("/a/aac", AAC_KEY, "audio/aac"),
            ],
        );
        bench.supervisor.scan(bench.at(0));
        assert_eq!(bench.supervisor.mounts(), ["/a/aac", "/a/mp3"]);
        bench.run(0, 10);

        // 10 s Ton plus 300 ms Vorlauf: MP3 mit 417 Byte je 26,1 ms, AAC mit 371 Byte je 23,2 ms.
        assert!(bench.icecast.wait(|state| {
            state.sources.iter().map(|s| s.bytes).sum::<usize>() == 395 * 417 + 444 * 371
        }));
        let sources = bench.icecast.sources();
        let bytes = |mount: &str| sources.iter().find(|s| s.mount == mount).unwrap().bytes;
        assert_eq!(bytes("/_standby/a/mp3"), 395 * 417);
        assert_eq!(bytes("/_standby/a/aac"), 444 * 371);
        let aac = sources
            .iter()
            .find(|s| s.mount == "/_standby/a/aac")
            .unwrap();
        assert!(
            aac.head.contains("Content-Type: audio/aac\r\n"),
            "{}",
            aac.head
        );
        assert!(
            aac.head
                .contains(&format!("Basic {}\r\n", icecast::base64(b"source:quelle"))),
            "{}",
            aac.head
        );

        let xml = bench.config_xml();
        for expected in [
            "<mount-name>/a/mp3</mount-name>\n        <fallback-mount>/_standby/a/mp3</fallback-mount>",
            "<mount-name>/a/aac</mount-name>\n        <fallback-mount>/_standby/a/aac</fallback-mount>",
            "<mount-name>/_standby/a/aac</mount-name>\n        <hidden>1</hidden>",
        ] {
            assert!(xml.contains(expected), "{xml}");
        }
        assert_eq!(bench.reloader.calls.get(), 1);

        // Ein weiterer Abgleich ohne Änderung lädt nicht neu.
        bench.supervisor.scan(bench.at(12_000));
        assert_eq!(bench.reloader.calls.get(), 1);
    }

    #[test]
    fn a_removed_mount_loses_its_source_and_its_sections() {
        let mut bench = bench(&[]);
        bench.manifest(
            180,
            &[
                ("/a/mp3", MP3_KEY, "audio/mpeg"),
                ("/a/aac", AAC_KEY, "audio/aac"),
            ],
        );
        bench.supervisor.scan(bench.at(0));
        bench.run(0, 1);
        assert!(bench.icecast.wait(|state| state.sources.len() == 2));

        bench.manifest(180, &[("/a/mp3", MP3_KEY, "audio/mpeg")]);
        bench.supervisor.scan(bench.at(2_000));
        assert_eq!(bench.supervisor.mounts(), ["/a/mp3"]);
        assert!(bench
            .icecast
            .wait(|state| state.sources.iter().filter(|s| s.open).count() == 1));
        assert_eq!(bench.open_sources(), ["/_standby/a/mp3"]);
        assert!(!bench.config_xml().contains("/a/aac"));
        assert_eq!(bench.reloader.calls.get(), 2);

        // Abgeschaltet: Das Verzeichnis nennt keinen Mount mehr, die Konfiguration ist wieder die Vorlage.
        bench.manifest(180, &[]);
        bench.supervisor.scan(bench.at(4_000));
        assert!(bench
            .icecast
            .wait(|state| state.sources.iter().all(|s| !s.open)));
        assert_eq!(bench.config_xml(), BASE);
        assert_eq!(bench.reloader.calls.get(), 3);
    }

    #[test]
    fn a_changed_format_restarts_the_source_with_the_new_file() {
        let mut bench = bench(&[]);
        bench.manifest(180, &[("/a/x", MP3_KEY, "audio/mpeg")]);
        bench.supervisor.scan(bench.at(0));
        bench.run(0, 1);
        bench.manifest(180, &[("/a/x", AAC_KEY, "audio/aac")]);
        bench.supervisor.scan(bench.at(2_000));
        bench.run(2_000, 1);
        // 1 s Ton plus 300 ms Vorlauf sind 56 AAC-Frames.
        assert!(bench.icecast.wait(|state| {
            state.sources.len() == 2 && !state.sources[0].open && state.sources[1].bytes == 56 * 371
        }));
        let sources = bench.icecast.sources();
        assert!(sources[0].head.contains("Content-Type: audio/mpeg"));
        assert!(sources[1].head.contains("Content-Type: audio/aac"));
        // Die Mount-Abschnitte bleiben gleich: kein zweites Neuladen.
        assert_eq!(bench.reloader.calls.get(), 1);
    }

    #[test]
    fn listeners_parked_longer_than_the_hold_time_are_dropped() {
        let mut bench = bench(&[]);
        bench.manifest(30, &[("/a/mp3", MP3_KEY, "audio/mpeg")]);
        bench.supervisor.scan(bench.at(0));
        bench.run(0, 1);
        bench.icecast.state.lock().unwrap().listmounts =
            "<icestats><source mount=\"/_standby/a/mp3\"><listeners>2</listeners></source></icestats>".into();

        // Die Frist zählt ab dem ersten Abgleich, der Hörer auf dem Ausweich sieht.
        bench.supervisor.scan(bench.at(2_000));
        bench.supervisor.scan(bench.at(31_000));
        bench.supervisor.pump(bench.at(31_000));
        assert_eq!(bench.open_sources(), ["/_standby/a/mp3"]);

        bench.supervisor.scan(bench.at(32_000));
        assert!(bench.icecast.wait(|state| !state.sources[0].open));
        // Nach der Wartezeit steht der Ausweich wieder bereit.
        bench.supervisor.pump(bench.at(33_000));
        assert_eq!(bench.icecast.sources().len(), 1);
        bench.supervisor.pump(bench.at(34_000));
        assert!(bench
            .icecast
            .wait(|state| state.sources.len() == 2 && state.sources[1].open));
    }

    #[test]
    fn listeners_that_return_in_time_reset_the_hold_time() {
        let mut bench = bench(&[]);
        bench.manifest(30, &[("/a/mp3", MP3_KEY, "audio/mpeg")]);
        bench.supervisor.scan(bench.at(0));
        bench.run(0, 1);
        let parked = "<icestats><source mount=\"/_standby/a/mp3\"><listeners>2</listeners></source></icestats>";
        let empty = "<icestats><source mount=\"/_standby/a/mp3\"><listeners>0</listeners></source></icestats>";
        bench.icecast.state.lock().unwrap().listmounts = parked.into();
        bench.supervisor.scan(bench.at(2_000));
        bench.icecast.state.lock().unwrap().listmounts = empty.into();
        bench.supervisor.scan(bench.at(20_000));
        bench.icecast.state.lock().unwrap().listmounts = parked.into();
        bench.supervisor.scan(bench.at(25_000));
        // 40 s nach dem ersten Parken, aber erst 15 s nach dem zweiten: Die Quelle bleibt.
        bench.supervisor.scan(bench.at(40_000));
        bench.supervisor.pump(bench.at(40_000));
        assert_eq!(bench.open_sources(), ["/_standby/a/mp3"]);
        bench.supervisor.scan(bench.at(55_000));
        assert!(bench.icecast.wait(|state| !state.sources[0].open));
    }

    #[test]
    fn the_listener_query_keeps_its_own_interval_while_nobody_waits() {
        let mut bench = bench(&[("STANDBY_HOLD_CHECK_INTERVAL", "10s")]);
        bench.manifest(180, &[("/a/mp3", MP3_KEY, "audio/mpeg")]);
        for millis in [0, 2_000, 4_000, 6_000, 8_000] {
            bench.supervisor.scan(bench.at(millis));
        }
        assert_eq!(bench.queries(), 1);
        bench.supervisor.scan(bench.at(10_000));
        assert_eq!(bench.queries(), 2);
        bench.supervisor.scan(bench.at(19_000));
        assert_eq!(bench.queries(), 2);
        bench.supervisor.scan(bench.at(20_000));
        assert_eq!(bench.queries(), 3);
    }

    #[test]
    fn another_interval_for_the_listener_query_is_used() {
        let mut bench = bench(&[("STANDBY_HOLD_CHECK_INTERVAL", "4s")]);
        bench.manifest(180, &[("/a/mp3", MP3_KEY, "audio/mpeg")]);
        for millis in [0, 2_000, 4_000, 6_000, 8_000] {
            bench.supervisor.scan(bench.at(millis));
        }
        assert_eq!(bench.queries(), 3);
    }

    #[test]
    fn waiting_listeners_are_watched_at_every_scan() {
        let mut bench = bench(&[("STANDBY_HOLD_CHECK_INTERVAL", "10s")]);
        bench.manifest(30, &[("/a/mp3", MP3_KEY, "audio/mpeg")]);
        bench.supervisor.scan(bench.at(0));
        bench.run(0, 1);
        let parked = "<icestats><source mount=\"/_standby/a/mp3\"><listeners>2</listeners></source></icestats>";
        let empty = "<icestats><source mount=\"/_standby/a/mp3\"><listeners>0</listeners></source></icestats>";
        bench.icecast.state.lock().unwrap().listmounts = parked.into();
        bench.supervisor.scan(bench.at(2_000));
        assert_eq!(bench.queries(), 1);

        // Die Abfrage nach 10 s sieht die Hörer; ab jetzt fragt jeder Abgleich, und die Frist endet auf den Abgleich genau.
        bench.supervisor.scan(bench.at(10_000));
        bench.supervisor.scan(bench.at(12_000));
        bench.supervisor.scan(bench.at(14_000));
        assert_eq!(bench.queries(), 4);
        bench.supervisor.scan(bench.at(39_000));
        bench.supervisor.pump(bench.at(39_000));
        assert_eq!(bench.open_sources(), ["/_standby/a/mp3"]);
        bench.supervisor.scan(bench.at(40_000));
        assert!(bench.icecast.wait(|state| !state.sources[0].open));

        // Wartet niemand mehr, gilt wieder der eigene Abstand.
        bench.icecast.state.lock().unwrap().listmounts = empty.into();
        let before = bench.queries();
        bench.supervisor.scan(bench.at(42_000));
        bench.supervisor.scan(bench.at(44_000));
        bench.supervisor.scan(bench.at(50_000));
        assert_eq!(bench.queries(), before + 1);
        bench.supervisor.scan(bench.at(52_000));
        assert_eq!(bench.queries(), before + 2);
    }

    #[test]
    fn a_failed_listener_query_is_repeated_at_the_next_scan() {
        let mut bench = bench(&[("STANDBY_HOLD_CHECK_INTERVAL", "10s")]);
        bench.manifest(180, &[("/a/mp3", MP3_KEY, "audio/mpeg")]);
        bench.icecast.state.lock().unwrap().admin_status =
            "HTTP/1.0 401 Authentication Required".into();
        bench.supervisor.scan(bench.at(0));
        bench.supervisor.scan(bench.at(2_000));
        assert_eq!(bench.queries(), 2);

        bench.icecast.state.lock().unwrap().admin_status = String::new();
        bench.supervisor.scan(bench.at(4_000));
        assert_eq!(bench.queries(), 3);
        bench.supervisor.scan(bench.at(6_000));
        bench.supervisor.scan(bench.at(13_000));
        assert_eq!(bench.queries(), 3);
        bench.supervisor.scan(bench.at(14_000));
        assert_eq!(bench.queries(), 4);

        // Bleibt die Antwort später aus, fragt ebenfalls der nächste Abgleich wieder.
        bench.icecast.state.lock().unwrap().admin_status =
            "HTTP/1.0 401 Authentication Required".into();
        bench.supervisor.scan(bench.at(24_000));
        bench.supervisor.scan(bench.at(26_000));
        assert_eq!(bench.queries(), 6);
    }

    #[test]
    fn the_config_is_only_touched_once_icecast_has_answered() {
        let mut bench = bench(&[]);
        bench.manifest(180, &[("/a/mp3", MP3_KEY, "audio/mpeg")]);
        bench.icecast.state.lock().unwrap().admin_status =
            "HTTP/1.0 401 Authentication Required".into();
        bench.icecast.state.lock().unwrap().source_status = "HTTP/1.0 403 Forbidden".into();
        bench.supervisor.scan(bench.at(0));
        bench.supervisor.pump(bench.at(0));
        assert_eq!(bench.config_xml(), BASE);
        assert_eq!(bench.reloader.calls.get(), 0);

        // Sobald eine Quelle angenommen ist, gilt Icecast als bereit.
        bench.icecast.state.lock().unwrap().source_status = String::new();
        bench.supervisor.pump(bench.at(2_000));
        bench.supervisor.scan(bench.at(2_000));
        assert!(bench
            .config_xml()
            .contains("<fallback-mount>/_standby/a/mp3</fallback-mount>"));
        assert_eq!(bench.reloader.calls.get(), 1);
    }

    #[test]
    fn a_failed_reload_is_tried_again() {
        let mut bench = bench(&[]);
        bench.manifest(180, &[("/a/mp3", MP3_KEY, "audio/mpeg")]);
        bench.reloader.fail.set(true);
        bench.supervisor.scan(bench.at(0));
        assert_eq!(bench.reloader.calls.get(), 1);
        bench.supervisor.scan(bench.at(2_000));
        assert_eq!(bench.reloader.calls.get(), 2);
        bench.reloader.fail.set(false);
        bench.supervisor.scan(bench.at(4_000));
        assert_eq!(bench.reloader.calls.get(), 3);
        bench.supervisor.scan(bench.at(6_000));
        assert_eq!(bench.reloader.calls.get(), 3);
    }

    #[test]
    fn a_refused_source_is_retried_after_the_configured_pause() {
        let mut bench = bench(&[("STANDBY_RETRY", "5s")]);
        bench.manifest(180, &[("/a/mp3", MP3_KEY, "audio/mpeg")]);
        bench.icecast.state.lock().unwrap().source_status = "HTTP/1.0 403 Forbidden".into();
        bench.supervisor.scan(bench.at(0));
        bench.supervisor.pump(bench.at(0));
        bench.supervisor.pump(bench.at(4_900));
        assert_eq!(bench.icecast.sources().len(), 1);
        bench.icecast.state.lock().unwrap().source_status = String::new();
        bench.supervisor.pump(bench.at(5_000));
        assert_eq!(bench.icecast.sources().len(), 2);
        assert!(bench.icecast.wait(|state| state.sources[1].bytes > 0));
    }

    #[test]
    fn unusable_files_and_manifests_leave_the_rest_running() {
        let mut bench = bench(&[("STANDBY_MAX_FILE_BYTES", "65536")]);
        let dir = bench.dir.path().join("standby");
        let broken = "cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc";
        let large = "dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd";
        let missing = "eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee";
        fs::write(dir.join(format!("{broken}.bin")), b"kein Ton").unwrap();
        fs::write(dir.join(format!("{large}.bin")), mp3_frame().repeat(200)).unwrap();
        bench.manifest(
            180,
            &[
                ("/a/ok", MP3_KEY, "audio/mpeg"),
                ("/a/broken", broken, "audio/mpeg"),
                ("/a/large", large, "audio/mpeg"),
                ("/a/missing", missing, "audio/aac"),
                ("/a/wrong-codec", MP3_KEY, "audio/aac"),
            ],
        );
        bench.supervisor.scan(bench.at(0));
        // „wrong-codec“ nennt die MP3-Datei als AAC: Die Datei wird je Codec geprüft und fällt hier durch.
        assert_eq!(bench.supervisor.mounts(), ["/a/ok"]);

        // Ein kaputtes Verzeichnis ändert nichts am laufenden Stand.
        fs::write(dir.join("manifest.json"), "{").unwrap();
        bench.supervisor.scan(bench.at(2_000));
        assert_eq!(bench.supervisor.mounts(), ["/a/ok"]);

        // Ohne Verzeichnis enden alle Quellen.
        fs::remove_file(dir.join("manifest.json")).unwrap();
        bench.supervisor.scan(bench.at(4_000));
        assert!(bench.supervisor.mounts().is_empty());
    }

    #[test]
    fn the_written_config_is_private_and_complete() {
        let dir = TempDir::new().unwrap();
        let path = dir.path().join("icecast.xml");
        fs::write(&path, "alt").unwrap();
        write_private_atomic(&path, b"neu").unwrap();
        assert_eq!(fs::read_to_string(&path).unwrap(), "neu");
        assert!(!dir.path().join("icecast.xml.neu").exists());
        #[cfg(unix)]
        {
            use std::os::unix::fs::PermissionsExt;
            assert_eq!(
                fs::metadata(&path).unwrap().permissions().mode() & 0o777,
                0o600
            );
        }
    }

    #[cfg(unix)]
    #[test]
    fn the_signal_goes_only_to_a_process_with_the_expected_name() {
        let dir = TempDir::new().unwrap();
        let pidfile = dir.path().join("icecast.pid");
        let reloader = |name: &str| SignalReloader {
            pidfile: pidfile.clone(),
            process_name: name.to_owned(),
        };
        assert!(reloader("x")
            .reload()
            .unwrap_err()
            .to_string()
            .contains("ist nicht lesbar"));
        fs::write(&pidfile, "abc\n").unwrap();
        assert!(reloader("x")
            .reload()
            .unwrap_err()
            .to_string()
            .contains("enthält keine Prozessnummer"));

        // Ein eigener Kindprozess steht für Icecast; SIGHUP beendet „cat“.
        let mut child = std::process::Command::new("cat")
            .stdin(std::process::Stdio::piped())
            .stdout(std::process::Stdio::piped())
            .spawn()
            .unwrap();
        // spawn() kehrt zurück, kurz bevor der Kernel den neuen Namen einträgt. Mit der ersten Antwort läuft „cat“ sicher.
        child.stdin.as_mut().unwrap().write_all(b"\n").unwrap();
        let mut echo = [0; 1];
        std::io::Read::read_exact(child.stdout.as_mut().unwrap(), &mut echo).unwrap();
        fs::write(&pidfile, format!("{}\n", child.id())).unwrap();
        let err = reloader("icecast2").reload().unwrap_err().to_string();
        assert!(
            err.contains("heißt „cat“, erwartet wird „icecast2“"),
            "{err}"
        );
        assert!(child.try_wait().unwrap().is_none());
        reloader("cat").reload().unwrap();
        let status = child.wait().unwrap();
        assert_eq!(
            std::os::unix::process::ExitStatusExt::signal(&status),
            Some(libc::SIGHUP)
        );
        let err = reloader("cat").reload().unwrap_err().to_string();
        assert!(err.contains("läuft nicht"), "{err}");
    }
}
