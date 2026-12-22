//! Einstellungen aus der Umgebung. Jede hat eine Vorgabe und Grenzen; ungültige Werte beenden den Start mit
//! einer Meldung, die Variable und erlaubte Form nennt.

use std::fmt;
use std::net::SocketAddr;
use std::path::PathBuf;
use std::time::Duration;

#[derive(Debug, Clone)]
pub struct Config {
    /// Verzeichnis mit `manifest.json` und den Stille-Dateien; der Encoder schreibt, der Speiser liest.
    pub dir: PathBuf,
    pub manifest: PathBuf,
    pub icecast_addr: SocketAddr,
    pub source_user: String,
    pub source_password: String,
    pub admin_user: String,
    pub admin_password: String,
    /// Konfiguration ohne Mount-Abschnitte, mit der Marke `MOUNT_MARKER`.
    pub config_base: PathBuf,
    /// Konfiguration, die Icecast liest.
    pub config_path: PathBuf,
    pub pidfile: PathBuf,
    pub process_name: String,
    pub scan_interval: Duration,
    /// Abstand der Abfrage nach wartenden Hörern, solange niemand auf einem Ausweich wartet.
    pub hold_check: Duration,
    pub tick: Duration,
    pub lead: Duration,
    pub max_lag: Duration,
    pub io_timeout: Duration,
    pub retry: Duration,
    pub max_mounts: usize,
    pub max_file_bytes: u64,
}

#[derive(Debug, PartialEq, Eq)]
pub struct ConfigError(pub String);

impl fmt::Display for ConfigError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(&self.0)
    }
}

impl std::error::Error for ConfigError {}

impl Config {
    pub fn from_env() -> Result<Self, ConfigError> {
        Self::from_lookup(|name| std::env::var(name).ok())
    }

    pub fn from_lookup(lookup: impl Fn(&str) -> Option<String>) -> Result<Self, ConfigError> {
        let get = |name: &str| {
            lookup(name)
                .map(|v| v.trim().to_owned())
                .filter(|v| !v.is_empty())
        };
        let secret = |name: &str, purpose: &str| {
            get(name).ok_or_else(|| {
                ConfigError(format!(
                    "{name} fehlt. Der Speiser {purpose}; setze denselben Wert wie für Icecast."
                ))
            })
        };

        let dir: PathBuf = get("STANDBY_DIR")
            .unwrap_or_else(|| "/standby".into())
            .into();
        let manifest_name = get("STANDBY_MANIFEST").unwrap_or_else(|| "manifest.json".into());
        if manifest_name.contains(['/', '\\']) {
            return Err(ConfigError(format!(
                "STANDBY_MANIFEST muss ein Dateiname in STANDBY_DIR sein, etwa manifest.json, ist aber „{manifest_name}“."
            )));
        }
        let raw_addr = get("STANDBY_ICECAST_ADDR").unwrap_or_else(|| "127.0.0.1:8000".into());
        let icecast_addr = raw_addr.parse::<SocketAddr>().map_err(|_| {
            ConfigError(format!(
                "STANDBY_ICECAST_ADDR muss Adresse und Port sein, etwa 127.0.0.1:8000, ist aber „{raw_addr}“."
            ))
        })?;

        Ok(Self {
            manifest: dir.join(manifest_name),
            dir,
            icecast_addr,
            source_user: get("STANDBY_SOURCE_USER").unwrap_or_else(|| "source".into()),
            source_password: secret("ICECAST_SOURCE_PASSWORD", "meldet sich damit als Quelle an")?,
            admin_user: get("STANDBY_ADMIN_USER").unwrap_or_else(|| "admin".into()),
            admin_password: secret("ICECAST_ADMIN_PASSWORD", "liest damit die Hörer je Mount")?,
            config_base: get("STANDBY_CONFIG_BASE")
                .unwrap_or_else(|| "/etc/icecast2/icecast.base.xml".into())
                .into(),
            config_path: get("STANDBY_CONFIG")
                .unwrap_or_else(|| "/etc/icecast2/icecast.xml".into())
                .into(),
            pidfile: get("STANDBY_ICECAST_PIDFILE")
                .unwrap_or_else(|| "/tmp/icecast.pid".into())
                .into(),
            process_name: get("STANDBY_ICECAST_PROCESS").unwrap_or_else(|| "icecast2".into()),
            scan_interval: duration(&get, "STANDBY_SCAN_INTERVAL", "2s", 500, 60_000)?,
            hold_check: duration(&get, "STANDBY_HOLD_CHECK_INTERVAL", "10s", 500, 600_000)?,
            tick: duration(&get, "STANDBY_TICK", "50ms", 10, 500)?,
            lead: duration(&get, "STANDBY_LEAD", "300ms", 0, 5_000)?,
            max_lag: duration(&get, "STANDBY_MAX_LAG", "2s", 100, 60_000)?,
            io_timeout: duration(&get, "STANDBY_IO_TIMEOUT", "3s", 500, 30_000)?,
            retry: duration(&get, "STANDBY_RETRY", "2s", 500, 60_000)?,
            max_mounts: number(&get, "STANDBY_MAX_MOUNTS", 500, 1, 2_000)? as usize,
            max_file_bytes: number(
                &get,
                "STANDBY_MAX_FILE_BYTES",
                4_194_304,
                65_536,
                67_108_864,
            )?,
        })
    }
}

fn number(
    get: &impl Fn(&str) -> Option<String>,
    name: &str,
    default: u64,
    min: u64,
    max: u64,
) -> Result<u64, ConfigError> {
    let Some(raw) = get(name) else {
        return Ok(default);
    };
    raw.parse::<u64>()
        .ok()
        .filter(|v| (min..=max).contains(v))
        .ok_or_else(|| {
            ConfigError(format!(
                "{name} muss eine ganze Zahl zwischen {min} und {max} sein, etwa {default}, ist aber „{raw}“."
            ))
        })
}

fn duration(
    get: &impl Fn(&str) -> Option<String>,
    name: &str,
    default: &str,
    min_ms: u64,
    max_ms: u64,
) -> Result<Duration, ConfigError> {
    let raw = get(name).unwrap_or_else(|| default.into());
    parse_duration(&raw)
        .filter(|d| {
            *d >= Duration::from_millis(min_ms) && *d <= Duration::from_millis(max_ms)
        })
        .ok_or_else(|| {
            ConfigError(format!(
                "{name} muss eine Dauer zwischen {min_ms}ms und {max_ms}ms sein, etwa {default}, 1500ms oder 2s, ist aber „{raw}“."
            ))
        })
}

/// Liest „5s“, „1500ms“, „2m“ oder eine nackte Zahl (Sekunden).
pub fn parse_duration(raw: &str) -> Option<Duration> {
    let raw = raw.trim();
    let (number, unit) = match raw.find(|c: char| !c.is_ascii_digit()) {
        Some(index) => raw.split_at(index),
        None => (raw, "s"),
    };
    let value: u64 = number.parse().ok()?;
    match unit {
        "ms" => Some(Duration::from_millis(value)),
        "s" => Some(Duration::from_secs(value)),
        "m" => value.checked_mul(60).map(Duration::from_secs),
        _ => None,
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::collections::HashMap;

    fn config(vars: &[(&str, &str)]) -> Result<Config, ConfigError> {
        let mut map: HashMap<String, String> = [
            ("ICECAST_SOURCE_PASSWORD", "quelle"),
            ("ICECAST_ADMIN_PASSWORD", "verwaltung"),
        ]
        .iter()
        .map(|(k, v)| (k.to_string(), v.to_string()))
        .collect();
        for (k, v) in vars {
            map.insert(k.to_string(), v.to_string());
        }
        Config::from_lookup(|name| map.get(name).cloned())
    }

    #[test]
    fn defaults_apply() {
        let c = config(&[]).unwrap();
        assert_eq!(c.dir, PathBuf::from("/standby"));
        assert_eq!(c.manifest, PathBuf::from("/standby/manifest.json"));
        assert_eq!(c.icecast_addr.to_string(), "127.0.0.1:8000");
        assert_eq!(c.source_user, "source");
        assert_eq!(c.admin_user, "admin");
        assert_eq!(
            c.config_base,
            PathBuf::from("/etc/icecast2/icecast.base.xml")
        );
        assert_eq!(c.config_path, PathBuf::from("/etc/icecast2/icecast.xml"));
        assert_eq!(c.pidfile, PathBuf::from("/tmp/icecast.pid"));
        assert_eq!(c.process_name, "icecast2");
        assert_eq!(c.scan_interval, Duration::from_secs(2));
        assert_eq!(c.hold_check, Duration::from_secs(10));
        assert_eq!(c.tick, Duration::from_millis(50));
        assert_eq!(c.lead, Duration::from_millis(300));
        assert_eq!(c.max_lag, Duration::from_secs(2));
        assert_eq!(c.io_timeout, Duration::from_secs(3));
        assert_eq!(c.retry, Duration::from_secs(2));
        assert_eq!(c.max_mounts, 500);
        assert_eq!(c.max_file_bytes, 4_194_304);
    }

    #[test]
    fn other_values_are_used() {
        let c = config(&[
            ("STANDBY_DIR", "/srv/stille"),
            ("STANDBY_MANIFEST", "liste.json"),
            ("STANDBY_ICECAST_ADDR", "10.0.0.5:8100"),
            ("STANDBY_SOURCE_USER", "quelle"),
            ("STANDBY_ADMIN_USER", "chef"),
            ("STANDBY_CONFIG_BASE", "/etc/ice/base.xml"),
            ("STANDBY_CONFIG", "/etc/ice/live.xml"),
            ("STANDBY_ICECAST_PIDFILE", "/run/ice.pid"),
            ("STANDBY_ICECAST_PROCESS", "icecast"),
            ("STANDBY_SCAN_INTERVAL", "5s"),
            ("STANDBY_HOLD_CHECK_INTERVAL", "45s"),
            ("STANDBY_TICK", "20ms"),
            ("STANDBY_LEAD", "0ms"),
            ("STANDBY_MAX_LAG", "500ms"),
            ("STANDBY_IO_TIMEOUT", "1500ms"),
            ("STANDBY_RETRY", "1m"),
            ("STANDBY_MAX_MOUNTS", "12"),
            ("STANDBY_MAX_FILE_BYTES", "65536"),
        ])
        .unwrap();
        assert_eq!(c.manifest, PathBuf::from("/srv/stille/liste.json"));
        assert_eq!(c.icecast_addr.port(), 8100);
        assert_eq!(c.source_user, "quelle");
        assert_eq!(c.admin_user, "chef");
        assert_eq!(c.config_base, PathBuf::from("/etc/ice/base.xml"));
        assert_eq!(c.config_path, PathBuf::from("/etc/ice/live.xml"));
        assert_eq!(c.pidfile, PathBuf::from("/run/ice.pid"));
        assert_eq!(c.process_name, "icecast");
        assert_eq!(c.scan_interval, Duration::from_secs(5));
        assert_eq!(c.hold_check, Duration::from_secs(45));
        assert_eq!(c.tick, Duration::from_millis(20));
        assert_eq!(c.lead, Duration::ZERO);
        assert_eq!(c.max_lag, Duration::from_millis(500));
        assert_eq!(c.io_timeout, Duration::from_millis(1500));
        assert_eq!(c.retry, Duration::from_secs(60));
        assert_eq!(c.max_mounts, 12);
        assert_eq!(c.max_file_bytes, 65_536);
    }

    #[test]
    fn missing_passwords_are_named() {
        let err = Config::from_lookup(|_| None).unwrap_err().to_string();
        assert!(err.starts_with("ICECAST_SOURCE_PASSWORD fehlt"), "{err}");
        let err =
            Config::from_lookup(|n| (n == "ICECAST_SOURCE_PASSWORD").then(|| "x".to_string()))
                .unwrap_err()
                .to_string();
        assert!(err.starts_with("ICECAST_ADMIN_PASSWORD fehlt"), "{err}");
    }

    #[test]
    fn rejects_values_outside_bounds_with_german_message() {
        for (name, bad, start) in [
            (
                "STANDBY_TICK",
                "5ms",
                "STANDBY_TICK muss eine Dauer zwischen 10ms und 500ms sein",
            ),
            (
                "STANDBY_TICK",
                "1s",
                "STANDBY_TICK muss eine Dauer zwischen 10ms und 500ms sein",
            ),
            (
                "STANDBY_SCAN_INTERVAL",
                "2h",
                "STANDBY_SCAN_INTERVAL muss eine Dauer",
            ),
            (
                "STANDBY_HOLD_CHECK_INTERVAL",
                "100ms",
                "STANDBY_HOLD_CHECK_INTERVAL muss eine Dauer zwischen 500ms und 600000ms sein",
            ),
            (
                "STANDBY_HOLD_CHECK_INTERVAL",
                "11m",
                "STANDBY_HOLD_CHECK_INTERVAL muss eine Dauer zwischen 500ms und 600000ms sein",
            ),
            (
                "STANDBY_LEAD",
                "6s",
                "STANDBY_LEAD muss eine Dauer zwischen 0ms und 5000ms sein",
            ),
            (
                "STANDBY_MAX_LAG",
                "50ms",
                "STANDBY_MAX_LAG muss eine Dauer zwischen 100ms und 60000ms sein",
            ),
            (
                "STANDBY_MAX_MOUNTS",
                "0",
                "STANDBY_MAX_MOUNTS muss eine ganze Zahl zwischen 1 und 2000 sein",
            ),
            (
                "STANDBY_MAX_FILE_BYTES",
                "viel",
                "STANDBY_MAX_FILE_BYTES muss eine ganze Zahl",
            ),
            (
                "STANDBY_ICECAST_ADDR",
                "icecast",
                "STANDBY_ICECAST_ADDR muss Adresse und Port sein",
            ),
            (
                "STANDBY_MANIFEST",
                "../x.json",
                "STANDBY_MANIFEST muss ein Dateiname in STANDBY_DIR sein",
            ),
        ] {
            let err = config(&[(name, bad)]).unwrap_err().to_string();
            assert!(err.starts_with(start), "{err}");
            assert!(err.contains(&format!("„{bad}“")), "{err}");
        }
    }
}
