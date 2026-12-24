//! Einstellungen aus der Umgebung. Jede hat eine Vorgabe und Grenzen; ungültige Werte beenden den Start mit
//! einer Meldung, die Variable und erlaubte Form nennt.

use control_client::Url;
use std::fmt;
use std::net::SocketAddr;
use std::path::PathBuf;
use std::time::Duration;

#[derive(Debug, Clone)]
pub struct Config {
    pub control_url: Url,
    pub control_token: String,
    pub control_timeout: Duration,
    pub events_url: String,
    pub listen: SocketAddr,
    pub sync_interval: Duration,
    pub script_dir: PathBuf,
    pub cache_path: PathBuf,
    pub restart_backoff_max: Duration,
    pub stop_timeout: Duration,
    pub socket_timeout: Duration,
    pub liquidsoap_bin: PathBuf,
    /// Ordner für die Stille-Dateien der Überbrückung; der Icecast-Container liest ihn.
    pub standby_dir: PathBuf,
    pub standby_timeout: Duration,
    pub standby_retry: Duration,
    /// So lange muss ein Skript laufen, bis es als bewährt gilt.
    pub proven_after: Duration,
    /// Nach so vielen Abbrüchen kurz nach dem Start läuft das bewährte Skript weiter; 0 schaltet das ab.
    pub rollback_attempts: u32,
    pub proven_path: PathBuf,
}

#[derive(Debug, PartialEq, Eq)]
pub struct ConfigError(pub String);

impl fmt::Display for ConfigError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(&self.0)
    }
}

impl std::error::Error for ConfigError {}

pub const DEFAULT_LISTEN: &str = "0.0.0.0:9100";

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

        let raw_url = get("CONTROL_URL").ok_or_else(|| {
            ConfigError(
                "CONTROL_URL fehlt. Setze die Adresse von control, etwa http://control:8080."
                    .into(),
            )
        })?;
        let control_url = Url::parse(&raw_url)
            .ok()
            .filter(|u| matches!(u.scheme(), "http" | "https") && u.host().is_some())
            .ok_or_else(|| {
                ConfigError(format!(
                    "CONTROL_URL muss eine Adresse mit http:// oder https:// sein, etwa http://control:8080, ist aber „{raw_url}“."
                ))
            })?;
        let control_token = get("CONTROL_TOKEN").ok_or_else(|| {
            ConfigError(
                "CONTROL_TOKEN fehlt. Setze dasselbe Token wie INTERNAL_TOKEN_ENCODER bei control."
                    .into(),
            )
        })?;
        let events_url = match get("CONTROL_EVENTS_URL") {
            Some(url) => url,
            None => control_url
                .join("/api/internal/encoder/events")
                .map_err(|e| ConfigError(format!("CONTROL_URL lässt sich nicht erweitern: {e}")))?
                .to_string(),
        };

        let raw_listen = get("AGENT_LISTEN").unwrap_or_else(|| DEFAULT_LISTEN.into());
        let listen = raw_listen.parse::<SocketAddr>().map_err(|_| {
            ConfigError(format!(
                "AGENT_LISTEN muss Adresse und Port sein, etwa {DEFAULT_LISTEN}, ist aber „{raw_listen}“."
            ))
        })?;

        Ok(Self {
            control_url,
            control_token,
            control_timeout: duration(&get, "AGENT_CONTROL_TIMEOUT", "10s", 1, 120)?,
            events_url,
            listen,
            sync_interval: duration(&get, "AGENT_SYNC_INTERVAL", "5s", 1, 300)?,
            script_dir: get("AGENT_SCRIPT_DIR")
                .unwrap_or_else(|| "/run/encoder".into())
                .into(),
            cache_path: get("AGENT_CACHE_PATH")
                .unwrap_or_else(|| "/data/scripts.json".into())
                .into(),
            restart_backoff_max: duration(&get, "AGENT_RESTART_BACKOFF_MAX", "60s", 1, 3600)?,
            stop_timeout: duration(&get, "AGENT_STOP_TIMEOUT", "10s", 1, 120)?,
            socket_timeout: duration(&get, "AGENT_SOCKET_TIMEOUT", "2s", 1, 30)?,
            liquidsoap_bin: get("LIQUIDSOAP_BIN")
                .unwrap_or_else(|| "liquidsoap".into())
                .into(),
            standby_dir: get("AGENT_STANDBY_DIR")
                .unwrap_or_else(|| "/standby".into())
                .into(),
            standby_timeout: duration(&get, "AGENT_STANDBY_TIMEOUT", "120s", 10, 900)?,
            standby_retry: duration(&get, "AGENT_STANDBY_RETRY", "60s", 5, 3600)?,
            proven_after: duration(&get, "AGENT_PROVEN_AFTER", "60s", 10, 3600)?,
            rollback_attempts: count(&get, "AGENT_ROLLBACK_ATTEMPTS", 3, 0, 20)?,
            proven_path: get("AGENT_PROVEN_PATH")
                .unwrap_or_else(|| "/data/proven-scripts.json".into())
                .into(),
        })
    }
}

fn count(
    get: &impl Fn(&str) -> Option<String>,
    name: &str,
    default: u32,
    min: u32,
    max: u32,
) -> Result<u32, ConfigError> {
    let Some(raw) = get(name) else {
        return Ok(default);
    };
    raw.parse::<u32>()
        .ok()
        .filter(|n| (min..=max).contains(n))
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
    min_secs: u64,
    max_secs: u64,
) -> Result<Duration, ConfigError> {
    let raw = get(name).unwrap_or_else(|| default.into());
    let parsed = parse_duration(&raw)
        .filter(|d| *d >= Duration::from_secs(min_secs) && *d <= Duration::from_secs(max_secs));
    parsed.ok_or_else(|| {
        ConfigError(format!(
            "{name} muss eine Dauer zwischen {min_secs}s und {max_secs}s sein, etwa {default}, 1500ms oder 2m, ist aber „{raw}“."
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
            ("CONTROL_URL", "http://control:8080"),
            ("CONTROL_TOKEN", "t"),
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
        assert_eq!(c.sync_interval, Duration::from_secs(5));
        assert_eq!(c.restart_backoff_max, Duration::from_secs(60));
        assert_eq!(c.listen.to_string(), DEFAULT_LISTEN);
        assert_eq!(c.socket_timeout, Duration::from_secs(2));
        assert_eq!(c.standby_dir, PathBuf::from("/standby"));
        assert_eq!(c.standby_timeout, Duration::from_secs(120));
        assert_eq!(c.standby_retry, Duration::from_secs(60));
        assert_eq!(c.proven_after, Duration::from_secs(60));
        assert_eq!(c.rollback_attempts, 3);
        assert_eq!(c.proven_path, PathBuf::from("/data/proven-scripts.json"));
        assert_eq!(
            c.events_url,
            "http://control:8080/api/internal/encoder/events"
        );
    }

    #[test]
    fn other_values_are_used() {
        let c = config(&[
            ("AGENT_SYNC_INTERVAL", "2m"),
            ("AGENT_RESTART_BACKOFF_MAX", "1500ms"),
            ("AGENT_LISTEN", "127.0.0.1:9200"),
            ("AGENT_SOCKET_TIMEOUT", "5s"),
            ("AGENT_STANDBY_DIR", "/srv/stille"),
            ("AGENT_STANDBY_TIMEOUT", "30s"),
            ("AGENT_STANDBY_RETRY", "5m"),
            ("AGENT_PROVEN_AFTER", "2m"),
            ("AGENT_ROLLBACK_ATTEMPTS", "0"),
            ("AGENT_PROVEN_PATH", "/srv/skripte.json"),
        ])
        .unwrap();
        assert_eq!(c.proven_after, Duration::from_secs(120));
        assert_eq!(c.rollback_attempts, 0);
        assert_eq!(c.proven_path, PathBuf::from("/srv/skripte.json"));
        assert_eq!(c.standby_dir, PathBuf::from("/srv/stille"));
        assert_eq!(c.standby_timeout, Duration::from_secs(30));
        assert_eq!(c.standby_retry, Duration::from_secs(300));
        assert_eq!(c.socket_timeout, Duration::from_secs(5));
        assert_eq!(c.sync_interval, Duration::from_secs(120));
        assert_eq!(c.restart_backoff_max, Duration::from_millis(1500));
        assert_eq!(c.listen.port(), 9200);
    }

    #[test]
    fn rejects_invalid_sync_interval_with_german_message() {
        for bad in ["abc", "0s", "750ms", "301s", "5h"] {
            let err = config(&[("AGENT_SYNC_INTERVAL", bad)])
                .unwrap_err()
                .to_string();
            assert!(
                err.starts_with("AGENT_SYNC_INTERVAL muss eine Dauer zwischen 1s und 300s sein"),
                "{err}"
            );
            assert!(err.contains(&format!("„{bad}“")), "{err}");
        }
    }

    #[test]
    fn rejects_socket_timeout_outside_bounds() {
        for bad in ["0s", "31s", "x"] {
            let err = config(&[("AGENT_SOCKET_TIMEOUT", bad)])
                .unwrap_err()
                .to_string();
            assert!(
                err.starts_with("AGENT_SOCKET_TIMEOUT muss eine Dauer zwischen 1s und 30s sein"),
                "{err}"
            );
        }
    }

    #[test]
    fn rejects_standby_durations_outside_bounds() {
        for (name, bad, start) in [
            (
                "AGENT_STANDBY_TIMEOUT",
                "9s",
                "AGENT_STANDBY_TIMEOUT muss eine Dauer zwischen 10s und 900s sein",
            ),
            (
                "AGENT_STANDBY_TIMEOUT",
                "16m",
                "AGENT_STANDBY_TIMEOUT muss eine Dauer zwischen 10s und 900s sein",
            ),
            (
                "AGENT_STANDBY_RETRY",
                "4s",
                "AGENT_STANDBY_RETRY muss eine Dauer zwischen 5s und 3600s sein",
            ),
        ] {
            let err = config(&[(name, bad)]).unwrap_err().to_string();
            assert!(err.starts_with(start), "{err}");
            assert!(err.contains(&format!("„{bad}“")), "{err}");
        }
    }

    #[test]
    fn rejects_rollback_attempts_outside_bounds() {
        for bad in ["-1", "21", "drei"] {
            let err = config(&[("AGENT_ROLLBACK_ATTEMPTS", bad)])
                .unwrap_err()
                .to_string();
            assert_eq!(
                err,
                format!("AGENT_ROLLBACK_ATTEMPTS muss eine ganze Zahl zwischen 0 und 20 sein, etwa 3, ist aber „{bad}“.")
            );
        }
    }

    #[test]
    fn missing_control_url_and_token_are_named() {
        let err = Config::from_lookup(|_| None).unwrap_err().to_string();
        assert!(err.starts_with("CONTROL_URL fehlt"), "{err}");
        let err = config(&[("CONTROL_URL", "control:8080")])
            .unwrap_err()
            .to_string();
        assert!(err.contains("http://"), "{err}");
        let err = Config::from_lookup(|n| (n == "CONTROL_URL").then(|| "http://c".to_string()))
            .unwrap_err()
            .to_string();
        assert!(err.starts_with("CONTROL_TOKEN fehlt"), "{err}");
    }

    #[test]
    fn invalid_listen_address_is_explained() {
        let err = config(&[("AGENT_LISTEN", "9100")]).unwrap_err().to_string();
        assert!(
            err.contains("AGENT_LISTEN muss Adresse und Port sein"),
            "{err}"
        );
    }
}
