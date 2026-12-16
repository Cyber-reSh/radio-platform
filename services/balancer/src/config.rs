//! Einstellungen aus der Umgebung, mit Vorgaben und Grenzen; Fehler nennen Variable und erlaubte Form.

use control_client::Url;
use std::net::SocketAddr;
use std::path::PathBuf;
use std::time::Duration;

#[derive(Debug, Clone)]
pub struct Config {
    pub listen: Vec<SocketAddr>,
    pub platform_host: String,
    pub control_url: Url,
    pub control_token: String,
    pub control_timeout: Duration,
    pub refresh_interval: Duration,
    pub cache_path: PathBuf,
    pub upstream_connect_timeout: Duration,
    /// Ziel für Streams mit `proxy`; ohne Angabe gilt `origin_url` aus der Tabelle.
    pub proxy_origin_url: Option<String>,
}

pub const DEFAULT_LISTEN: &str = "0.0.0.0:8080";

impl Config {
    pub fn from_env() -> Result<Self, String> {
        Self::from_lookup(|name| std::env::var(name).ok())
    }

    pub fn from_lookup(lookup: impl Fn(&str) -> Option<String>) -> Result<Self, String> {
        let get = |name: &str| {
            lookup(name)
                .map(|v| v.trim().to_owned())
                .filter(|v| !v.is_empty())
        };

        let raw_listen = get("BALANCER_LISTEN").unwrap_or_else(|| DEFAULT_LISTEN.into());
        let listen = raw_listen
            .split(',')
            .map(|part| part.trim().parse::<SocketAddr>())
            .collect::<Result<Vec<_>, _>>()
            .ok()
            .filter(|list| !list.is_empty())
            .ok_or_else(|| {
                format!("BALANCER_LISTEN muss eine Liste aus Adresse und Port sein, etwa {DEFAULT_LISTEN},0.0.0.0:8040, ist aber „{raw_listen}“.")
            })?;

        let platform_host = match get("PLATFORM_HOST") {
            Some(host) => host.to_ascii_lowercase(),
            None => match get("PLATFORM_DOMAIN") {
                Some(domain) => format!("stream.{}", domain.to_ascii_lowercase()),
                None => return Err("PLATFORM_HOST fehlt. Setze PLATFORM_HOST (etwa stream.example.org) oder PLATFORM_DOMAIN.".into()),
            },
        };

        let raw_url = get("CONTROL_URL")
            .ok_or("CONTROL_URL fehlt. Setze die Adresse von control, etwa http://control:8080.")?;
        let control_url = Url::parse(&raw_url)
            .ok()
            .filter(|u| matches!(u.scheme(), "http" | "https") && u.host().is_some())
            .ok_or_else(|| format!("CONTROL_URL muss eine Adresse mit http:// oder https:// sein, ist aber „{raw_url}“."))?;
        let control_token = get("CONTROL_TOKEN").ok_or(
            "CONTROL_TOKEN fehlt. Setze dasselbe Token wie INTERNAL_TOKEN_BALANCER bei control.",
        )?;

        Ok(Self {
            listen,
            platform_host,
            control_url,
            control_token,
            control_timeout: duration(&get, "BALANCER_CONTROL_TIMEOUT", "10s", 1, 120)?,
            refresh_interval: duration(&get, "ROUTING_REFRESH_INTERVAL", "5s", 1, 300)?,
            cache_path: get("ROUTING_CACHE_PATH")
                .unwrap_or_else(|| "/data/routing.json".into())
                .into(),
            upstream_connect_timeout: duration(
                &get,
                "BALANCER_UPSTREAM_CONNECT_TIMEOUT",
                "5s",
                1,
                60,
            )?,
            proxy_origin_url: get("BALANCER_PROXY_ORIGIN_URL")
                .map(|raw| {
                    Url::parse(&raw)
                        .ok()
                        .filter(|u| matches!(u.scheme(), "http" | "https") && u.host().is_some())
                        .map(|u| u.as_str().trim_end_matches('/').to_owned())
                        .ok_or_else(|| {
                            format!("BALANCER_PROXY_ORIGIN_URL muss eine Adresse mit http:// oder https:// sein, etwa http://icecast:8000, ist aber „{raw}“.")
                        })
                })
                .transpose()?,
        })
    }
}

fn duration(
    get: &impl Fn(&str) -> Option<String>,
    name: &str,
    default: &str,
    min: u64,
    max: u64,
) -> Result<Duration, String> {
    let raw = get(name).unwrap_or_else(|| default.into());
    parse_duration(&raw)
        .filter(|d| *d >= Duration::from_secs(min) && *d <= Duration::from_secs(max))
        .ok_or_else(|| format!("{name} muss eine Dauer zwischen {min}s und {max}s sein, etwa {default}, 1500ms oder 2m, ist aber „{raw}“."))
}

pub fn parse_duration(raw: &str) -> Option<Duration> {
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

    fn lookup(vars: &'static [(&'static str, &'static str)]) -> impl Fn(&str) -> Option<String> {
        move |name| {
            vars.iter()
                .find(|(k, _)| *k == name)
                .map(|(_, v)| v.to_string())
        }
    }

    #[test]
    fn listen_list_and_platform_host_from_domain() {
        let c = Config::from_lookup(lookup(&[
            ("BALANCER_LISTEN", "0.0.0.0:8080, 0.0.0.0:8040"),
            ("PLATFORM_DOMAIN", "Radio.Example"),
            ("CONTROL_URL", "http://control:8080"),
            ("CONTROL_TOKEN", "t"),
        ]))
        .unwrap();
        assert_eq!(c.listen.len(), 2);
        assert_eq!(c.platform_host, "stream.radio.example");
        assert_eq!(c.refresh_interval, Duration::from_secs(5));
    }

    #[test]
    fn invalid_listen_is_explained() {
        let err = Config::from_lookup(lookup(&[
            ("BALANCER_LISTEN", "8080"),
            ("PLATFORM_HOST", "s"),
            ("CONTROL_URL", "http://c"),
            ("CONTROL_TOKEN", "t"),
        ]))
        .unwrap_err();
        assert!(err.starts_with("BALANCER_LISTEN muss"), "{err}");
    }

    #[test]
    fn refresh_interval_outside_bounds_is_rejected() {
        let err = Config::from_lookup(lookup(&[
            ("ROUTING_REFRESH_INTERVAL", "10m"),
            ("PLATFORM_HOST", "s"),
            ("CONTROL_URL", "http://c"),
            ("CONTROL_TOKEN", "t"),
        ]))
        .unwrap_err();
        assert!(err.contains("zwischen 1s und 300s"), "{err}");
    }
}
