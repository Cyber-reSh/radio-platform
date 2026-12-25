//! Einstellungen aus der Umgebung. Jede hat eine Vorgabe und Grenzen; ungültige Werte beenden den Start mit
//! einer Meldung, die Variable und erlaubte Form nennt.

use std::fmt;
use std::net::SocketAddr;
use std::path::PathBuf;
use std::time::Duration;

pub const DEFAULT_LISTEN: &str = "0.0.0.0:50051";

#[derive(Debug, Clone)]
pub struct Config {
    /// Adresse und Port des gRPC-Dienstes (NSS_LISTEN).
    pub listen: SocketAddr,
    /// Netzwerkkarte, deren Zähler die Bandbreite ergeben (NSS_INTERFACE).
    pub interface: String,
    /// Datei mit den Zählern aller Netzwerkkarten (NSS_PROC_NET_DEV).
    pub proc_net_dev: PathBuf,
    /// Statusseite des lokalen Icecast (NSS_ICECAST_STATUS_URL).
    pub icecast_status_url: String,
    /// Abstand der Messungen (NSS_INTERVAL_MS).
    pub interval: Duration,
    /// So lange wartet der Dienst höchstens auf Icecast (NSS_HTTP_TIMEOUT_MS).
    pub http_timeout: Duration,
    /// So viele Mounts nennt der Dienst einzeln mit ihrer Hörerzahl (NSS_MAX_MOUNTS).
    pub max_mounts: usize,
    /// Verwaltung des lokalen Icecast (NSS_ICECAST_ADMIN_URL) mit Benutzer (NSS_ICECAST_ADMIN_USER) und Kennwort
    /// (NSS_ICECAST_ADMIN_PASSWORD). Ohne Kennwort kann der Dienst die Hörer nicht trennen.
    pub icecast_admin_url: String,
    pub icecast_admin_user: String,
    pub icecast_admin_password: Option<String>,
    /// Kennwort, das Abfragen mitschicken müssen; leer heißt ohne Prüfung (NSS_TOKEN).
    pub token: Option<String>,
    /// Fehlt die Netzwerkkarte so lange am Stück, endet der Dienst und startet neu; `None` schaltet das ab
    /// (NSS_INTERFACE_GONE_EXIT_SECONDS, 0 = aus).
    pub interface_gone_exit: Option<Duration>,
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

        let raw_listen = get("NSS_LISTEN").unwrap_or_else(|| DEFAULT_LISTEN.into());
        let listen = raw_listen.parse::<SocketAddr>().map_err(|_| {
            ConfigError(format!(
                "NSS_LISTEN muss Adresse und Port sein, etwa {DEFAULT_LISTEN}, ist aber „{raw_listen}“."
            ))
        })?;

        let interface = get("NSS_INTERFACE").unwrap_or_else(|| "eth0".into());
        let valid_name = interface.len() <= 15
            && interface
                .chars()
                .all(|c| c.is_ascii_alphanumeric() || matches!(c, '_' | '.' | '-' | '@'));
        if !valid_name {
            return Err(ConfigError(format!(
                "NSS_INTERFACE muss der Name einer Netzwerkkarte sein, etwa eth0 oder enp7s0 (höchstens 15 Zeichen), ist aber „{interface}“."
            )));
        }

        let icecast_status_url = get("NSS_ICECAST_STATUS_URL")
            .unwrap_or_else(|| "http://127.0.0.1:8000/status-json.xsl".into());
        if !(icecast_status_url.starts_with("http://")
            || icecast_status_url.starts_with("https://"))
        {
            return Err(ConfigError(format!(
                "NSS_ICECAST_STATUS_URL muss mit http:// oder https:// beginnen, etwa http://127.0.0.1:8000/status-json.xsl, ist aber „{icecast_status_url}“."
            )));
        }

        let icecast_admin_url = get("NSS_ICECAST_ADMIN_URL")
            .unwrap_or_else(|| "http://127.0.0.1:8000/admin".into())
            .trim_end_matches('/')
            .to_owned();
        if !(icecast_admin_url.starts_with("http://") || icecast_admin_url.starts_with("https://"))
        {
            return Err(ConfigError(format!(
                "NSS_ICECAST_ADMIN_URL muss mit http:// oder https:// beginnen, etwa http://127.0.0.1:8000/admin, ist aber „{icecast_admin_url}“."
            )));
        }

        Ok(Self {
            listen,
            interface,
            icecast_admin_url,
            icecast_admin_user: get("NSS_ICECAST_ADMIN_USER").unwrap_or_else(|| "admin".into()),
            icecast_admin_password: get("NSS_ICECAST_ADMIN_PASSWORD"),
            proc_net_dev: get("NSS_PROC_NET_DEV")
                .unwrap_or_else(|| "/proc/net/dev".into())
                .into(),
            icecast_status_url,
            interval: millis(&get, "NSS_INTERVAL_MS", 1_000, 100, 60_000)?,
            http_timeout: millis(&get, "NSS_HTTP_TIMEOUT_MS", 2_000, 100, 30_000)?,
            max_mounts: match get("NSS_MAX_MOUNTS") {
                None => crate::listeners::DEFAULT_MAX_MOUNTS,
                Some(raw) => raw
                    .parse::<usize>()
                    .ok()
                    .filter(|n| (1..=5_000).contains(n))
                    .ok_or_else(|| {
                        ConfigError(format!(
                            "NSS_MAX_MOUNTS muss eine Zahl zwischen 1 und 5000 sein, etwa {}, ist aber „{raw}“.",
                            crate::listeners::DEFAULT_MAX_MOUNTS
                        ))
                    })?,
            },
            token: get("NSS_TOKEN"),
            interface_gone_exit: match get("NSS_INTERFACE_GONE_EXIT_SECONDS") {
                None => Some(Duration::from_secs(30)),
                Some(raw) => match raw.parse::<u64>() {
                    Ok(0) => None,
                    Ok(seconds) if seconds <= 3_600 => Some(Duration::from_secs(seconds)),
                    _ => {
                        return Err(ConfigError(format!(
                            "NSS_INTERFACE_GONE_EXIT_SECONDS muss eine Zahl von Sekunden zwischen 0 und 3600 sein (0 schaltet das Beenden ab), etwa 30, ist aber „{raw}“."
                        )))
                    }
                },
            },
        })
    }
}

fn millis(
    get: &impl Fn(&str) -> Option<String>,
    name: &str,
    default: u64,
    min: u64,
    max: u64,
) -> Result<Duration, ConfigError> {
    let Some(raw) = get(name) else {
        return Ok(Duration::from_millis(default));
    };
    raw.parse::<u64>()
        .ok()
        .filter(|value| (min..=max).contains(value))
        .map(Duration::from_millis)
        .ok_or_else(|| {
            ConfigError(format!(
                "{name} muss eine Zahl von Millisekunden zwischen {min} und {max} sein, etwa {default}, ist aber „{raw}“."
            ))
        })
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::collections::HashMap;

    fn config(pairs: &[(&str, &str)]) -> Result<Config, ConfigError> {
        let map: HashMap<String, String> = pairs
            .iter()
            .map(|(k, v)| ((*k).to_owned(), (*v).to_owned()))
            .collect();
        Config::from_lookup(|name| map.get(name).cloned())
    }

    #[test]
    fn defaults_apply_without_environment() {
        let config = config(&[]).unwrap();
        assert_eq!(config.listen, DEFAULT_LISTEN.parse().unwrap());
        assert_eq!(config.interface, "eth0");
        assert_eq!(config.interval, Duration::from_millis(1_000));
        assert_eq!(config.token, None);
        assert_eq!(config.interface_gone_exit, Some(Duration::from_secs(30)));
    }

    #[test]
    fn icecast_admin_access_is_optional_and_checked() {
        let none = config(&[]).unwrap();
        assert_eq!(none.icecast_admin_password, None);
        assert_eq!(none.icecast_admin_url, "http://127.0.0.1:8000/admin");
        assert_eq!(none.icecast_admin_user, "admin");

        let set = config(&[
            ("NSS_ICECAST_ADMIN_URL", "http://icecast:8000/admin/"),
            ("NSS_ICECAST_ADMIN_USER", "betrieb"),
            ("NSS_ICECAST_ADMIN_PASSWORD", "geheim-test"),
        ])
        .unwrap();
        assert_eq!(set.icecast_admin_url, "http://icecast:8000/admin");
        assert_eq!(set.icecast_admin_user, "betrieb");
        assert_eq!(set.icecast_admin_password.as_deref(), Some("geheim-test"));

        let message = config(&[("NSS_ICECAST_ADMIN_URL", "icecast:8000")])
            .unwrap_err()
            .to_string();
        assert!(
            message.contains("NSS_ICECAST_ADMIN_URL") && message.contains("http://"),
            "{message}"
        );
    }

    #[test]
    fn mounts_reported_one_by_one_are_limited_by_a_setting() {
        assert_eq!(config(&[]).unwrap().max_mounts, 500);
        assert_eq!(config(&[("NSS_MAX_MOUNTS", "40")]).unwrap().max_mounts, 40);
        for bad in ["0", "5001", "viele"] {
            let message = config(&[("NSS_MAX_MOUNTS", bad)]).unwrap_err().to_string();
            assert!(
                message.contains("NSS_MAX_MOUNTS")
                    && message.contains("zwischen 1 und 5000")
                    && message.contains(bad),
                "{message}"
            );
        }
    }

    #[test]
    fn exit_on_missing_interface_is_a_setting() {
        let gone = |value: &str| config(&[("NSS_INTERFACE_GONE_EXIT_SECONDS", value)]);
        assert_eq!(
            gone("5").unwrap().interface_gone_exit,
            Some(Duration::from_secs(5))
        );
        assert_eq!(gone("0").unwrap().interface_gone_exit, None);
        for wrong in ["3601", "-1", "bald"] {
            let message = gone(wrong).unwrap_err().0;
            assert!(
                message.contains("NSS_INTERFACE_GONE_EXIT_SECONDS")
                    && message.contains("zwischen 0 und 3600"),
                "{message}"
            );
        }
    }

    #[test]
    fn other_values_are_taken() {
        let config = config(&[
            ("NSS_LISTEN", "10.0.0.5:6000"),
            ("NSS_INTERFACE", "enp7s0"),
            ("NSS_INTERVAL_MS", "250"),
            ("NSS_TOKEN", " geheim "),
        ])
        .unwrap();
        assert_eq!(config.listen, "10.0.0.5:6000".parse().unwrap());
        assert_eq!(config.interface, "enp7s0");
        assert_eq!(config.interval, Duration::from_millis(250));
        assert_eq!(config.token.as_deref(), Some("geheim"));
    }

    #[test]
    fn invalid_values_name_variable_and_form() {
        let message = config(&[("NSS_INTERVAL_MS", "50")]).unwrap_err().0;
        assert!(
            message.contains("NSS_INTERVAL_MS") && message.contains("zwischen 100 und 60000"),
            "{message}"
        );
        let message = config(&[("NSS_INTERFACE", "eth0; rm")]).unwrap_err().0;
        assert!(
            message.contains("NSS_INTERFACE") && message.contains("etwa eth0"),
            "{message}"
        );
        let message = config(&[("NSS_LISTEN", "überall")]).unwrap_err().0;
        assert!(
            message.contains("NSS_LISTEN") && message.contains(DEFAULT_LISTEN),
            "{message}"
        );
        let message = config(&[("NSS_ICECAST_STATUS_URL", "icecast:8000")])
            .unwrap_err()
            .0;
        assert!(
            message.contains("NSS_ICECAST_STATUS_URL") && message.contains("http://"),
            "{message}"
        );
    }
}
