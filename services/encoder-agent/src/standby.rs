//! Stille für die Überbrückung bei einem Neustart. control nennt je Format ein Liquidsoap-Skript; der Agent lässt
//! es einmal laufen und legt die Datei samt einem Verzeichnis der Mounts in ein Volume, das der Speiser im
//! Icecast-Container liest. So entsteht die Stille mit demselben Encoder wie der Stream (FDK-AAC gibt es nur hier).

use serde::{Deserialize, Serialize};
use std::collections::{BTreeMap, BTreeSet, HashMap};
use std::fs;
use std::io::{self, BufRead, BufReader, Read};
use std::path::{Path, PathBuf};
use std::process::{Command, Stdio};
use std::thread;
use std::time::{Duration, Instant};
use tracing::{info, warn};

/// Version des Verzeichnisses; der Speiser liest genau diese.
pub const MANIFEST_VERSION: u32 = 1;
pub const MANIFEST_FILE: &str = "manifest.json";

#[derive(Clone, Debug, Default, PartialEq, Serialize, Deserialize)]
pub struct StandbyPlan {
    pub prefix: String,
    pub max_hold_seconds: u64,
    #[serde(default)]
    pub formats: Vec<Format>,
    #[serde(default)]
    pub mounts: Vec<Mount>,
}

#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
pub struct Format {
    /// SHA-256 des Skripts; zugleich der Dateiname der Stille.
    pub key: String,
    pub script: String,
    pub content_type: String,
}

#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
pub struct Mount {
    pub mount: String,
    pub format: String,
}

#[derive(Serialize)]
struct Manifest<'a> {
    version: u32,
    prefix: &'a str,
    max_hold_seconds: u64,
    mounts: Vec<ManifestMount<'a>>,
}

#[derive(Serialize)]
struct ManifestMount<'a> {
    mount: &'a str,
    file: String,
    content_type: &'a str,
}

/// Lässt ein Skript laufen, das Stille nach `output` schreibt.
pub trait SilenceGenerator: Send {
    fn generate(&self, script: &Path, output: &Path) -> io::Result<()>;
}

pub struct Keeper<G: SilenceGenerator> {
    generator: G,
    dir: PathBuf,
    retry: Duration,
    retry_at: HashMap<String, Instant>,
}

impl<G: SilenceGenerator> Keeper<G> {
    pub fn new(generator: G, dir: impl Into<PathBuf>, retry: Duration) -> Self {
        Self {
            generator,
            dir: dir.into(),
            retry,
            retry_at: HashMap::new(),
        }
    }

    pub fn generator(&self) -> &G {
        &self.generator
    }

    /// Bringt Dateien und Verzeichnis auf den Stand des Plans: fehlende Formate erzeugen, das Verzeichnis mit den
    /// Mounts schreiben, deren Format bereitliegt, und Dateien ohne Format entfernen.
    pub fn apply(&mut self, plan: &StandbyPlan, now: Instant) {
        if let Err(e) = prepare_dir(&self.dir) {
            warn!(
                "Der Ordner {} für die Stille ist nicht nutzbar ({e}). Die Sender laufen ohne Überbrückung; prüfe das Volume und AGENT_STANDBY_DIR.",
                self.dir.display()
            );
            return;
        }
        let mut ready = BTreeSet::new();
        for format in &plan.formats {
            if !valid_key(&format.key) {
                warn!(
                    "Format „{}“ übersprungen: Der Schlüssel ist kein SHA-256 in Hex.",
                    format.key
                );
                continue;
            }
            let file = self.dir.join(file_name(&format.key));
            if fs::metadata(&file).is_ok_and(|meta| meta.is_file() && meta.len() > 0) {
                ready.insert(format.key.as_str());
                continue;
            }
            if self.retry_at.get(&format.key).is_some_and(|at| now < *at) {
                continue;
            }
            match self.create(format, &file) {
                Ok(bytes) => {
                    info!(
                        "Stille für {} liegt bereit: {} mit {bytes} Byte.",
                        format.content_type,
                        file.display()
                    );
                    self.retry_at.remove(&format.key);
                    ready.insert(format.key.as_str());
                }
                Err(e) => {
                    warn!(
                        "Die Stille für {} ließ sich nicht erzeugen ({e}). Streams in diesem Format laufen ohne Überbrückung; nächster Versuch in {} s.",
                        format.content_type,
                        self.retry.as_secs()
                    );
                    self.retry_at.insert(format.key.clone(), now + self.retry);
                }
            }
        }
        self.retry_at
            .retain(|key, _| plan.formats.iter().any(|format| format.key == *key));

        if let Err(e) = self.write_manifest(plan, &ready) {
            warn!(
                "Das Verzeichnis {} ließ sich nicht schreiben ({e}). Der Speiser arbeitet mit dem letzten Stand weiter.",
                self.dir.join(MANIFEST_FILE).display()
            );
            return;
        }
        self.remove_unused(plan);
    }

    fn create(&self, format: &Format, file: &Path) -> io::Result<u64> {
        let script = self.dir.join(format!(".{}.liq", format.key));
        let output = self.dir.join(format!(".{}.tmp", format.key));
        let result = (|| {
            write_file(&script, format.script.as_bytes(), 0o600)?;
            let _ = fs::remove_file(&output);
            self.generator.generate(&script, &output)?;
            let bytes = fs::metadata(&output)
                .map_err(|e| {
                    io::Error::other(format!("das Skript hat keine Datei geschrieben: {e}"))
                })?
                .len();
            if bytes == 0 {
                return Err(io::Error::other(
                    "das Skript hat eine leere Datei geschrieben",
                ));
            }
            // Der Speiser läuft unter einem anderen Nutzer und liest nur.
            set_mode(&output, 0o644)?;
            fs::rename(&output, file)?;
            Ok(bytes)
        })();
        let _ = fs::remove_file(&script);
        if result.is_err() {
            let _ = fs::remove_file(&output);
        }
        result
    }

    fn write_manifest(&self, plan: &StandbyPlan, ready: &BTreeSet<&str>) -> io::Result<()> {
        let types: HashMap<&str, &str> = plan
            .formats
            .iter()
            .map(|format| (format.key.as_str(), format.content_type.as_str()))
            .collect();
        let mounts: BTreeMap<&str, ManifestMount<'_>> = plan
            .mounts
            .iter()
            .filter(|mount| ready.contains(mount.format.as_str()))
            .filter_map(|mount| {
                let content_type = types.get(mount.format.as_str())?;
                Some((
                    mount.mount.as_str(),
                    ManifestMount {
                        mount: &mount.mount,
                        file: file_name(&mount.format),
                        content_type,
                    },
                ))
            })
            .collect();
        let json = serde_json::to_vec(&Manifest {
            version: MANIFEST_VERSION,
            prefix: &plan.prefix,
            max_hold_seconds: plan.max_hold_seconds,
            mounts: mounts.into_values().collect(),
        })
        .map_err(io::Error::other)?;
        let path = self.dir.join(MANIFEST_FILE);
        if fs::read(&path).is_ok_and(|current| current == json) {
            return Ok(());
        }
        let temporary = self.dir.join(format!(".{MANIFEST_FILE}.tmp"));
        write_file(&temporary, &json, 0o644)?;
        fs::rename(&temporary, &path)
    }

    /// Entfernt Stille-Dateien, die kein Format des Plans mehr nutzt, und Reste abgebrochener Läufe. Andere
    /// Dateien im Ordner bleiben unberührt.
    fn remove_unused(&self, plan: &StandbyPlan) {
        let Ok(entries) = fs::read_dir(&self.dir) else {
            return;
        };
        for entry in entries.flatten() {
            let name = entry.file_name();
            let Some(name) = name.to_str() else {
                continue;
            };
            let unused = name.strip_suffix(".bin").is_some_and(|key| {
                valid_key(key) && !plan.formats.iter().any(|format| format.key == key)
            });
            let leftover = name.strip_prefix('.').is_some_and(|rest| {
                rest.strip_suffix(".tmp")
                    .or_else(|| rest.strip_suffix(".liq"))
                    .is_some_and(valid_key)
            });
            if unused || leftover {
                let _ = fs::remove_file(entry.path());
            }
        }
    }
}

fn file_name(key: &str) -> String {
    format!("{key}.bin")
}

fn valid_key(key: &str) -> bool {
    key.len() == 64
        && key
            .bytes()
            .all(|b| b.is_ascii_digit() || (b'a'..=b'f').contains(&b))
}

fn prepare_dir(dir: &Path) -> io::Result<()> {
    fs::create_dir_all(dir)?;
    // Schreibprobe: Ein Volume, das root gehört, fällt hier mit einer klaren Meldung auf.
    let probe = dir.join(format!(".probe.{}", std::process::id()));
    fs::write(&probe, b"")?;
    fs::remove_file(&probe)
}

fn write_file(path: &Path, content: &[u8], mode: u32) -> io::Result<()> {
    fs::write(path, content)?;
    set_mode(path, mode)
}

#[cfg(unix)]
fn set_mode(path: &Path, mode: u32) -> io::Result<()> {
    use std::os::unix::fs::PermissionsExt;
    fs::set_permissions(path, fs::Permissions::from_mode(mode))
}

#[cfg(not(unix))]
fn set_mode(_path: &Path, _mode: u32) -> io::Result<()> {
    Ok(())
}

/// Ruft Liquidsoap mit dem Skript auf; das Skript liest das Ziel aus `STANDBY_OUTPUT` und beendet sich selbst.
pub struct LiquidsoapSilence {
    pub bin: PathBuf,
    pub timeout: Duration,
}

impl SilenceGenerator for LiquidsoapSilence {
    fn generate(&self, script: &Path, output: &Path) -> io::Result<()> {
        let mut child = Command::new(&self.bin)
            .arg(script)
            .env("STANDBY_OUTPUT", output)
            .stdin(Stdio::null())
            .stdout(Stdio::piped())
            .stderr(Stdio::piped())
            .spawn()
            .map_err(|e| io::Error::other(format!("{} startet nicht: {e}", self.bin.display())))?;
        if let Some(out) = child.stdout.take() {
            forward(out);
        }
        if let Some(err) = child.stderr.take() {
            forward(err);
        }
        let deadline = Instant::now() + self.timeout;
        loop {
            if let Some(status) = child.try_wait()? {
                return if status.success() {
                    Ok(())
                } else {
                    Err(io::Error::other(format!(
                        "Liquidsoap endete mit {status}; die Zeilen mit [stille] davor nennen den Grund"
                    )))
                };
            }
            if Instant::now() >= deadline {
                let _ = child.kill();
                let _ = child.wait();
                return Err(io::Error::other(format!(
                    "Liquidsoap war nach {} s nicht fertig (AGENT_STANDBY_TIMEOUT)",
                    self.timeout.as_secs_f32()
                )));
            }
            thread::sleep(Duration::from_millis(100));
        }
    }
}

fn forward(stream: impl Read + Send + 'static) {
    thread::spawn(move || {
        let mut reader = BufReader::new(stream);
        let mut line = Vec::new();
        while reader.read_until(b'\n', &mut line).unwrap_or(0) > 0 {
            println!("[stille] {}", String::from_utf8_lossy(&line).trim_end());
            line.clear();
        }
    });
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::sync::{Arc, Mutex};
    use tempfile::TempDir;

    const MP3: &str = "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa";
    const AAC: &str = "bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb";

    #[derive(Clone, Default)]
    struct FakeGenerator {
        /// Inhalt der Skripte, in der Reihenfolge der Aufrufe.
        calls: Arc<Mutex<Vec<String>>>,
        /// Skripte mit diesem Text scheitern.
        failing: Arc<Mutex<Option<String>>>,
        /// Skripte mit diesem Text schreiben eine leere Datei.
        empty: Arc<Mutex<Option<String>>>,
    }

    impl SilenceGenerator for FakeGenerator {
        fn generate(&self, script: &Path, output: &Path) -> io::Result<()> {
            let text = fs::read_to_string(script)?;
            self.calls.lock().unwrap().push(text.clone());
            if self.failing.lock().unwrap().as_deref() == Some(text.as_str()) {
                fs::write(output, b"halb")?;
                return Err(io::Error::other("Encoder fehlt"));
            }
            if self.empty.lock().unwrap().as_deref() == Some(text.as_str()) {
                return fs::write(output, b"");
            }
            fs::write(output, format!("stille:{text}"))
        }
    }

    fn plan(mounts: &[(&str, &str)]) -> StandbyPlan {
        StandbyPlan {
            prefix: "/_standby".into(),
            max_hold_seconds: 180,
            formats: vec![
                Format {
                    key: MP3.into(),
                    script: "skript mp3".into(),
                    content_type: "audio/mpeg".into(),
                },
                Format {
                    key: AAC.into(),
                    script: "skript aac".into(),
                    content_type: "audio/aac".into(),
                },
            ],
            mounts: mounts
                .iter()
                .map(|(mount, format)| Mount {
                    mount: (*mount).into(),
                    format: (*format).into(),
                })
                .collect(),
        }
    }

    fn keeper(dir: &TempDir) -> Keeper<FakeGenerator> {
        Keeper::new(
            FakeGenerator::default(),
            dir.path().join("standby"),
            Duration::from_secs(60),
        )
    }

    fn manifest(dir: &TempDir) -> String {
        fs::read_to_string(dir.path().join("standby/manifest.json")).unwrap()
    }

    fn names(dir: &TempDir) -> Vec<String> {
        let mut names: Vec<String> = fs::read_dir(dir.path().join("standby"))
            .unwrap()
            .map(|entry| entry.unwrap().file_name().to_string_lossy().into_owned())
            .collect();
        names.sort();
        names
    }

    #[test]
    fn missing_formats_are_generated_once_and_listed_in_the_manifest() {
        let dir = TempDir::new().unwrap();
        let mut keeper = keeper(&dir);
        let now = Instant::now();
        let plan = plan(&[
            ("/wismar/mp3", MP3),
            ("/luebeck/aac", AAC),
            ("/luebeck/mp3", MP3),
        ]);
        keeper.apply(&plan, now);

        assert_eq!(
            *keeper.generator().calls.lock().unwrap(),
            ["skript mp3", "skript aac"]
        );
        assert_eq!(
            names(&dir),
            [
                format!("{MP3}.bin"),
                format!("{AAC}.bin"),
                "manifest.json".to_owned()
            ]
        );
        assert_eq!(
            fs::read_to_string(dir.path().join(format!("standby/{AAC}.bin"))).unwrap(),
            "stille:skript aac"
        );
        // Diese Form liest der Speiser (services/standby-feeder, manifest.rs).
        assert_eq!(
            manifest(&dir),
            format!(
                r#"{{"version":1,"prefix":"/_standby","max_hold_seconds":180,"mounts":[{{"mount":"/luebeck/aac","file":"{AAC}.bin","content_type":"audio/aac"}},{{"mount":"/luebeck/mp3","file":"{MP3}.bin","content_type":"audio/mpeg"}},{{"mount":"/wismar/mp3","file":"{MP3}.bin","content_type":"audio/mpeg"}}]}}"#
            )
        );

        keeper.apply(&plan, now + Duration::from_secs(5));
        assert_eq!(keeper.generator().calls.lock().unwrap().len(), 2);
    }

    #[cfg(unix)]
    #[test]
    fn files_are_readable_for_the_feeder_and_scripts_stay_private() {
        use std::os::unix::fs::PermissionsExt;
        let dir = TempDir::new().unwrap();
        let mut keeper = keeper(&dir);
        keeper.apply(&plan(&[("/a/mp3", MP3)]), Instant::now());
        let mode = |name: &str| {
            fs::metadata(dir.path().join("standby").join(name))
                .unwrap()
                .permissions()
                .mode()
                & 0o777
        };
        assert_eq!(mode(&format!("{MP3}.bin")), 0o644);
        assert_eq!(mode("manifest.json"), 0o644);
    }

    #[test]
    fn a_failed_format_is_left_out_and_retried_after_the_pause() {
        let dir = TempDir::new().unwrap();
        let mut keeper = keeper(&dir);
        *keeper.generator().failing.lock().unwrap() = Some("skript aac".into());
        let now = Instant::now();
        let plan = plan(&[("/a/mp3", MP3), ("/a/aac", AAC)]);
        keeper.apply(&plan, now);

        assert!(manifest(&dir).contains("/a/mp3"));
        assert!(!manifest(&dir).contains("/a/aac"));
        assert_eq!(
            names(&dir),
            [format!("{MP3}.bin"), "manifest.json".to_owned()]
        );

        // Vor Ablauf der Pause kein neuer Versuch, danach schon.
        keeper.apply(&plan, now + Duration::from_secs(59));
        assert_eq!(keeper.generator().calls.lock().unwrap().len(), 2);
        *keeper.generator().failing.lock().unwrap() = None;
        keeper.apply(&plan, now + Duration::from_secs(60));
        assert_eq!(keeper.generator().calls.lock().unwrap().len(), 3);
        assert!(manifest(&dir).contains("/a/aac"));
    }

    #[test]
    fn another_retry_pause_is_respected() {
        let dir = TempDir::new().unwrap();
        let mut keeper = Keeper::new(
            FakeGenerator::default(),
            dir.path().join("standby"),
            Duration::from_secs(5),
        );
        *keeper.generator().failing.lock().unwrap() = Some("skript mp3".into());
        let now = Instant::now();
        let plan = plan(&[("/a/mp3", MP3)]);
        keeper.apply(&plan, now);
        keeper.apply(&plan, now + Duration::from_secs(4));
        // Je Durchgang ein Aufruf für AAC beim ersten Mal, dazu die Versuche für MP3.
        assert_eq!(keeper.generator().calls.lock().unwrap().len(), 2);
        keeper.apply(&plan, now + Duration::from_secs(5));
        assert_eq!(keeper.generator().calls.lock().unwrap().len(), 3);
    }

    #[test]
    fn an_empty_file_counts_as_failure() {
        let dir = TempDir::new().unwrap();
        let mut keeper = keeper(&dir);
        *keeper.generator().empty.lock().unwrap() = Some("skript mp3".into());
        keeper.apply(&plan(&[("/a/mp3", MP3)]), Instant::now());
        assert_eq!(
            names(&dir),
            [format!("{AAC}.bin"), "manifest.json".to_owned()]
        );
        assert!(
            manifest(&dir).ends_with(r#""mounts":[]}"#),
            "{}",
            manifest(&dir)
        );
    }

    #[test]
    fn unused_files_and_leftovers_are_removed_and_foreign_files_stay() {
        let dir = TempDir::new().unwrap();
        let mut keeper = keeper(&dir);
        let now = Instant::now();
        keeper.apply(&plan(&[("/a/mp3", MP3), ("/a/aac", AAC)]), now);
        let standby = dir.path().join("standby");
        let old = "cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc";
        fs::write(standby.join(format!("{old}.bin")), b"alt").unwrap();
        fs::write(standby.join(format!(".{old}.tmp")), b"rest").unwrap();
        fs::write(standby.join(format!(".{old}.liq")), b"rest").unwrap();
        fs::write(standby.join("notiz.txt"), b"fremd").unwrap();
        fs::write(standby.join("kurz.bin"), b"fremd").unwrap();

        let mut smaller = plan(&[("/a/mp3", MP3)]);
        smaller.formats.truncate(1);
        keeper.apply(&smaller, now + Duration::from_secs(5));
        assert_eq!(
            names(&dir),
            [
                format!("{MP3}.bin"),
                "kurz.bin".to_owned(),
                "manifest.json".to_owned(),
                "notiz.txt".to_owned()
            ]
        );
        assert!(!manifest(&dir).contains("/a/aac"));
    }

    #[test]
    fn a_plan_without_mounts_writes_an_empty_manifest_with_the_settings() {
        let dir = TempDir::new().unwrap();
        let mut keeper = keeper(&dir);
        keeper.apply(&plan(&[("/a/mp3", MP3)]), Instant::now());
        let off = StandbyPlan {
            prefix: "/_pause".into(),
            max_hold_seconds: 30,
            formats: Vec::new(),
            mounts: Vec::new(),
        };
        keeper.apply(&off, Instant::now());
        assert_eq!(
            manifest(&dir),
            r#"{"version":1,"prefix":"/_pause","max_hold_seconds":30,"mounts":[]}"#
        );
        assert_eq!(names(&dir), ["manifest.json"]);
    }

    #[test]
    fn keys_that_are_no_hash_never_become_paths() {
        // Der Schlüssel wird zum Dateinamen: Nur 64 Hex-Zeichen in Kleinbuchstaben sind einer.
        let upper = "A".repeat(64);
        let no_hex = "g".repeat(64);
        for key in [
            "../../ausbruch",
            "kurz",
            "",
            upper.as_str(),
            no_hex.as_str(),
        ] {
            let dir = TempDir::new().unwrap();
            let mut keeper = keeper(&dir);
            let mut plan = plan(&[("/a/x", key)]);
            plan.formats = vec![Format {
                key: key.into(),
                script: "skript".into(),
                content_type: "audio/mpeg".into(),
            }];
            keeper.apply(&plan, Instant::now());
            assert!(keeper.generator().calls.lock().unwrap().is_empty(), "{key}");
            assert_eq!(names(&dir), ["manifest.json"], "{key}");
            assert!(!dir.path().join("ausbruch.bin").exists());
            assert!(manifest(&dir).ends_with(r#""mounts":[]}"#), "{key}");
        }
    }

    #[test]
    fn the_plan_reads_what_control_sends() {
        let plan: StandbyPlan = serde_json::from_str(&format!(
            r#"{{"prefix":"/_standby","max_hold_seconds":180,"formats":[{{"key":"{MP3}","script":"x","content_type":"audio/mpeg"}}],"mounts":[{{"mount":"/a/mp3","format":"{MP3}"}}]}}"#
        ))
        .unwrap();
        assert_eq!(plan.formats[0].content_type, "audio/mpeg");
        assert_eq!(plan.mounts[0].mount, "/a/mp3");
    }

    /// Die Shell steht für Liquidsoap: Sie bekommt das Skript als Argument und das Ziel aus der Umgebung.
    #[cfg(unix)]
    mod liquidsoap {
        use super::*;

        fn run(dir: &TempDir, body: &str, timeout: Duration) -> io::Result<()> {
            let script = dir.path().join("stille.liq");
            fs::write(&script, body).unwrap();
            LiquidsoapSilence {
                bin: "/bin/sh".into(),
                timeout,
            }
            .generate(&script, &dir.path().join("out.bin"))
        }

        #[test]
        fn the_script_and_the_target_reach_liquidsoap() {
            let dir = TempDir::new().unwrap();
            run(
                &dir,
                r#"printf inhalt > "$STANDBY_OUTPUT""#,
                Duration::from_secs(10),
            )
            .unwrap();
            assert_eq!(
                fs::read_to_string(dir.path().join("out.bin")).unwrap(),
                "inhalt"
            );
        }

        #[test]
        fn a_failing_run_names_the_exit_status() {
            let dir = TempDir::new().unwrap();
            let err = run(&dir, "echo kaputt; exit 3", Duration::from_secs(10)).unwrap_err();
            assert!(err.to_string().contains("exit status: 3"), "{err}");
        }

        #[test]
        fn a_run_past_the_timeout_is_stopped() {
            let dir = TempDir::new().unwrap();
            let started = Instant::now();
            let err = run(&dir, "exec sleep 30", Duration::from_millis(300)).unwrap_err();
            assert!(started.elapsed() < Duration::from_secs(5));
            assert_eq!(
                err.to_string(),
                "Liquidsoap war nach 0.3 s nicht fertig (AGENT_STANDBY_TIMEOUT)"
            );
        }

        #[test]
        fn a_missing_binary_is_named() {
            let dir = TempDir::new().unwrap();
            let err = LiquidsoapSilence {
                bin: dir.path().join("fehlt"),
                timeout: Duration::from_secs(1),
            }
            .generate(Path::new("x.liq"), Path::new("y.bin"))
            .unwrap_err();
            assert!(err.to_string().contains("fehlt startet nicht"), "{err}");
        }
    }
}
