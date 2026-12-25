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
    /// Gateway für die Zuspielung (`INGEST_GATEWAY_LISTEN`); ohne Angabe aus.
    pub ingest_listen: Option<SocketAddr>,
    pub ingest: crate::ingest::IngestSettings,
    /// Kopfzeilen für `Access-Control-Expose-Headers`, durch Komma getrennt.
    pub cors_expose: String,
    /// Netze, deren `X-Forwarded-For` der Verteiler beim Durchleiten als Hörer-Adresse übernimmt (BALANCER_TRUSTED_PROXIES).
    pub trusted_proxies: Vec<crate::proxy_protocol::Cidr>,
    /// Kurzzeitspeicher für Titel und Pegel aus control (EDGE_CACHE_*).
    pub edge: crate::edge::EdgeSettings,
    /// Edge-Server für Hörer aus Consul (CONSUL_HTTP_ADDR, BALANCER_EDGE_*).
    pub edges: crate::edge_pool::EdgePoolSettings,
    /// Volumes und Schlüssel für HLS und Video (HLS_ROOT, VIDEO_ROOT, HLS_SIGNING_KEY).
    pub hls: crate::hls::HlsSettings,
}

pub const DEFAULT_LISTEN: &str = "0.0.0.0:8080";
/// Vorgabe für den Ordner, in den der Encoder HLS schreibt.
pub const DEFAULT_HLS_ROOT: &str = "/hls";
pub const DEFAULT_VIDEO_ROOT: &str = "/video";
/// Kürzester Schlüssel für die Signatur der Segmentlinks.
pub const HLS_SIGNING_KEY_MIN: usize = 32;
/// Vorgabe für vertraute Proxys: die privaten Netze, in denen Traefik und der Verteiler miteinander sprechen.
pub const DEFAULT_TRUSTED_PROXIES: &str = "127.0.0.0/8,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16";
/// Vorgabe für die Pfade im Kurzzeitspeicher: Titel und Pegel des Players.
pub const DEFAULT_EDGE_CACHE_PATHS: &str = "/now-playing.json,/now-playing/levels.json";
/// Vorgabe für die Parameter, die zu control mitgehen: die Kennung des Players.
pub const DEFAULT_EDGE_CACHE_QUERY_PARAMS: &str = "player";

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

        let ingest_listen = get("INGEST_GATEWAY_LISTEN")
            .map(|raw| {
                raw.parse::<SocketAddr>().map_err(|_| {
                    format!("INGEST_GATEWAY_LISTEN muss Adresse und Port sein, etwa 0.0.0.0:9000, ist aber „{raw}“. Leer lassen schaltet das Gateway ab.")
                })
            })
            .transpose()?;
        let raw_max = get("INGEST_HEADER_MAX_BYTES").unwrap_or_else(|| "16384".into());
        let header_max_bytes = raw_max
            .parse::<usize>()
            .ok()
            .filter(|n| (1024..=65536).contains(n))
            .ok_or_else(|| {
                format!("INGEST_HEADER_MAX_BYTES muss eine Zahl zwischen 1024 und 65536 sein, etwa 16384, ist aber „{raw_max}“.")
            })?;
        let encoder_host = get("ENCODER_HOST").unwrap_or_else(|| "encoder".into());
        if !encoder_host
            .chars()
            .all(|c| c.is_ascii_alphanumeric() || matches!(c, '.' | '-' | '_'))
        {
            return Err(format!(
                "ENCODER_HOST muss ein Hostname sein, etwa encoder, ist aber „{encoder_host}“."
            ));
        }

        let cors_expose = get("CORS_EXPOSE_HEADERS")
            .unwrap_or_else(|| "icy-name, icy-genre, icy-br, icy-description, icy-url".into());
        if !cors_expose.split(',').map(str::trim).all(|name| {
            !name.is_empty() && name.chars().all(|c| c.is_ascii_alphanumeric() || c == '-')
        }) && !cors_expose.trim().is_empty()
        {
            return Err(format!(
                "CORS_EXPOSE_HEADERS muss eine Liste von Kopfzeilen sein, durch Komma getrennt, etwa icy-name, icy-br, ist aber „{cors_expose}“."
            ));
        }

        let trusted_proxies = crate::proxy_protocol::Cidr::parse_list(
            &get("BALANCER_TRUSTED_PROXIES").unwrap_or_else(|| DEFAULT_TRUSTED_PROXIES.into()),
        )
        .map_err(|problem| format!("BALANCER_TRUSTED_PROXIES: {problem}"))?;

        let edge = crate::edge::EdgeSettings {
            paths: names(
                &get,
                "EDGE_CACHE_PATHS",
                DEFAULT_EDGE_CACHE_PATHS,
                |entry| {
                    entry.starts_with('/')
                        && entry.chars().all(|c| {
                            c.is_ascii_alphanumeric() || matches!(c, '/' | '.' | '-' | '_')
                        })
                },
                "Pfade, die mit / beginnen",
                false,
            )?,
            query_params: names(
                &get,
                "EDGE_CACHE_QUERY_PARAMS",
                DEFAULT_EDGE_CACHE_QUERY_PARAMS,
                |entry| {
                    entry
                        .chars()
                        .all(|c| c.is_ascii_alphanumeric() || matches!(c, '-' | '_'))
                },
                "Namen aus Buchstaben, Ziffern, - und _",
                true,
            )?,
            query_value_max: count(&get, "EDGE_CACHE_QUERY_VALUE_MAX", 64, 1, 256)?,
            max_entries: count(&get, "EDGE_CACHE_MAX_ENTRIES", 2048, 0, 100_000)?,
            max_ttl: duration(&get, "EDGE_CACHE_MAX_TTL", "5m", 1, 3600)?,
            max_stale: duration(&get, "EDGE_CACHE_MAX_STALE", "10m", 0, 86_400)?,
            error_ttl: duration(&get, "EDGE_CACHE_ERROR_TTL", "2s", 0, 300)?,
            max_body_bytes: count(&get, "EDGE_CACHE_MAX_BODY_BYTES", 65_536, 1024, 1_048_576)?,
        };

        let consul_url = get("CONSUL_HTTP_ADDR")
            .map(|raw| {
                Url::parse(&raw)
                    .ok()
                    .filter(|u| matches!(u.scheme(), "http" | "https") && u.host().is_some())
                    .map(|u| u.as_str().trim_end_matches('/').to_owned())
                    .ok_or_else(|| {
                        format!("CONSUL_HTTP_ADDR muss eine Adresse mit http:// oder https:// sein, etwa http://consul:8500, ist aber „{raw}“. Leer lassen schaltet die Edge-Server ab.")
                    })
            })
            .transpose()?;
        let edge_service = get("BALANCER_EDGE_SERVICE").unwrap_or_else(|| "edge".into());
        if edge_service.len() > 64
            || !edge_service
                .chars()
                .all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || c == '-')
        {
            return Err(format!(
                "BALANCER_EDGE_SERVICE muss ein Name aus Kleinbuchstaben, Ziffern und Bindestrichen sein (höchstens 64 Zeichen), etwa edge, ist aber „{edge_service}“."
            ));
        }
        let seconds = |name: &str, default: usize, min: usize, max: usize| {
            count(&get, name, default, min, max).map(|n| Duration::from_secs(n as u64))
        };
        let edges = crate::edge_pool::EdgePoolSettings {
            consul_url,
            token: get("CONSUL_HTTP_TOKEN"),
            service: edge_service,
            refresh: seconds("BALANCER_EDGE_REFRESH_SECONDS", 5, 1, 300)?,
            max_age: seconds("BALANCER_EDGE_POOL_MAX_AGE_SECONDS", 60, 5, 3600)?,
            timeout: seconds("BALANCER_EDGE_TIMEOUT_SECONDS", 3, 1, 60)?,
            min_free_percent: u8::try_from(count(
                &get,
                "BALANCER_EDGE_MIN_FREE_PERCENT",
                5,
                0,
                90,
            )?)
            .unwrap_or(5),
        };

        let hls_root = get("HLS_ROOT").unwrap_or_else(|| DEFAULT_HLS_ROOT.into());
        if !hls_root.starts_with('/') {
            return Err(format!(
                "HLS_ROOT muss ein ganzer Pfad sein, etwa {DEFAULT_HLS_ROOT}, ist aber „{hls_root}“."
            ));
        }
        let hls_key = get("HLS_SIGNING_KEY");
        if let Some(key) = &hls_key {
            if key.len() < HLS_SIGNING_KEY_MIN {
                return Err(format!(
                    "HLS_SIGNING_KEY ist kürzer als {HLS_SIGNING_KEY_MIN} Zeichen. Erzeuge ihn mit „openssl rand -hex 32“ und trage ihn in .env ein; leer lassen schaltet HLS ab."
                ));
            }
        }
        let video_root = get("VIDEO_ROOT").unwrap_or_else(|| DEFAULT_VIDEO_ROOT.into());
        if !video_root.starts_with('/') {
            return Err(format!(
                "VIDEO_ROOT muss ein ganzer Pfad sein, etwa {DEFAULT_VIDEO_ROOT}, ist aber „{video_root}“."
            ));
        }
        let hls = crate::hls::HlsSettings {
            root: PathBuf::from(hls_root),
            video_root: PathBuf::from(video_root),
            key: hls_key.map(String::into_bytes),
        };

        Ok(Self {
            edge,
            edges,
            hls,
            cors_expose: cors_expose.trim().to_owned(),
            trusted_proxies,
            ingest_listen,
            ingest: crate::ingest::IngestSettings {
                encoder_host,
                header_max_bytes,
                header_timeout: duration(&get, "INGEST_HEADER_TIMEOUT", "10s", 1, 60)?,
                connect_timeout: duration(&get, "INGEST_CONNECT_TIMEOUT", "5s", 1, 60)?,
                refuse_wait: duration(&get, "INGEST_REFUSE_WAIT", "2s", 0, 10)?,
                trusted_proxies: crate::proxy_protocol::Cidr::parse_list(
                    &get("INGEST_TRUSTED_PROXIES").unwrap_or_else(|| DEFAULT_TRUSTED_PROXIES.into()),
                )
                .map_err(|problem| format!("INGEST_TRUSTED_PROXIES: {problem}"))?,
                plain_ports: ports(&get("INGEST_PLAIN_PORTS").unwrap_or_default())?,
                guard: crate::ingest_guard::GuardSettings {
                    max_connections: count(&get, "INGEST_MAX_CONNECTIONS", 200, 1, 100_000)?,
                    max_per_sender: count(&get, "INGEST_MAX_PER_SENDER", 10, 1, 1_000)?,
                    ipv6_prefix: u8::try_from(count(&get, "INGEST_IPV6_PREFIX", 64, 32, 128)?)
                        .unwrap_or(64),
                    fail_limit: count(&get, "INGEST_FAIL_LIMIT", 10, 0, 1_000)?,
                    fail_window: duration(&get, "INGEST_FAIL_WINDOW", "10m", 1, 86_400)?,
                    block_duration: duration(&get, "INGEST_BLOCK_DURATION", "15m", 1, 86_400)?,
                },
            },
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

/// Liste von Ports, durch Komma getrennt; 0 und leere Einträge zählen nicht (0 heißt: Eingang abgeschaltet).
fn ports(value: &str) -> Result<Vec<u16>, String> {
    value
        .split(',')
        .map(str::trim)
        .filter(|entry| !entry.is_empty() && *entry != "0")
        .map(|entry| {
            entry.parse::<u16>().map_err(|_| {
                format!("INGEST_PLAIN_PORTS enthält „{entry}“. Erwartet werden Ports von 1 bis 65535, durch Komma getrennt, etwa 8000.")
            })
        })
        .collect()
}

/// Liste von Namen, durch Komma getrennt. Wo eine leere Liste erlaubt ist, steht `off` dafür.
fn names(
    get: &impl Fn(&str) -> Option<String>,
    name: &str,
    default: &str,
    valid: impl Fn(&str) -> bool,
    expected: &str,
    off_allowed: bool,
) -> Result<Vec<String>, String> {
    let raw = get(name).unwrap_or_else(|| default.into());
    if off_allowed && raw.eq_ignore_ascii_case("off") {
        return Ok(Vec::new());
    }
    let off_hint = if off_allowed {
        " Mit off bleibt die Liste leer."
    } else {
        ""
    };
    let entries: Vec<String> = raw.split(',').map(|e| e.trim().to_owned()).collect();
    if entries.len() > 32
        || entries
            .iter()
            .any(|e| e.is_empty() || e.len() > 128 || !valid(e))
    {
        return Err(format!(
            "{name} erwartet {expected}, durch Komma getrennt (höchstens 32 Einträge), etwa {default}, ist aber „{raw}“.{off_hint}"
        ));
    }
    Ok(entries)
}

fn count(
    get: &impl Fn(&str) -> Option<String>,
    name: &str,
    default: usize,
    min: usize,
    max: usize,
) -> Result<usize, String> {
    let Some(raw) = get(name) else {
        return Ok(default);
    };
    raw.parse::<usize>()
        .ok()
        .filter(|n| (min..=max).contains(n))
        .ok_or_else(|| format!("{name} muss eine Zahl zwischen {min} und {max} sein, etwa {default}, ist aber „{raw}“."))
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
    fn trusted_proxies_have_a_default_and_can_be_set() {
        let c = Config::from_lookup(lookup(&[
            ("PLATFORM_HOST", "s"),
            ("CONTROL_URL", "http://c"),
            ("CONTROL_TOKEN", "t"),
        ]))
        .unwrap();
        assert_eq!(c.trusted_proxies.len(), 4);
        assert!(c
            .trusted_proxies
            .iter()
            .any(|net| net.contains("172.30.0.10".parse().unwrap())));

        let c = Config::from_lookup(lookup(&[
            ("PLATFORM_HOST", "s"),
            ("CONTROL_URL", "http://c"),
            ("CONTROL_TOKEN", "t"),
            ("BALANCER_TRUSTED_PROXIES", "192.0.2.10/32"),
        ]))
        .unwrap();
        assert_eq!(c.trusted_proxies.len(), 1);
        assert!(!c.trusted_proxies[0].contains("172.30.0.10".parse().unwrap()));

        let err = Config::from_lookup(lookup(&[
            ("PLATFORM_HOST", "s"),
            ("CONTROL_URL", "http://c"),
            ("CONTROL_TOKEN", "t"),
            ("BALANCER_TRUSTED_PROXIES", "traefik"),
        ]))
        .unwrap_err();
        assert!(err.starts_with("BALANCER_TRUSTED_PROXIES: "), "{err}");
    }

    #[test]
    fn edge_cache_has_defaults_limits_and_a_switch() {
        let with = |vars: &'static [(&'static str, &'static str)]| {
            Config::from_lookup(move |name: &str| match name {
                "PLATFORM_HOST" => Some("s".to_owned()),
                "CONTROL_URL" => Some("http://c".to_owned()),
                "CONTROL_TOKEN" => Some("t".to_owned()),
                other => vars
                    .iter()
                    .find(|(k, _)| *k == other)
                    .map(|(_, v)| v.to_string()),
            })
        };
        let edge = with(&[]).unwrap().edge;
        assert_eq!(
            edge.paths,
            vec!["/now-playing.json", "/now-playing/levels.json"]
        );
        assert_eq!(edge.query_params, vec!["player"]);
        assert_eq!(edge.query_value_max, 64);
        assert_eq!(edge.max_entries, 2048);
        assert_eq!(edge.max_ttl, Duration::from_secs(300));
        assert_eq!(edge.max_stale, Duration::from_secs(600));
        assert_eq!(edge.error_ttl, Duration::from_secs(2));
        assert_eq!(edge.max_body_bytes, 65_536);

        let edge = with(&[
            ("EDGE_CACHE_PATHS", "/titel.json, /pegel/jetzt.json"),
            ("EDGE_CACHE_QUERY_PARAMS", "player,format"),
            ("EDGE_CACHE_QUERY_VALUE_MAX", "36"),
            ("EDGE_CACHE_MAX_ENTRIES", "0"),
            ("EDGE_CACHE_MAX_TTL", "30s"),
            ("EDGE_CACHE_MAX_STALE", "0s"),
            ("EDGE_CACHE_ERROR_TTL", "500ms"),
            ("EDGE_CACHE_MAX_BODY_BYTES", "4096"),
        ])
        .unwrap()
        .edge;
        assert_eq!(edge.paths, vec!["/titel.json", "/pegel/jetzt.json"]);
        assert_eq!(edge.query_params, vec!["player", "format"]);
        assert_eq!(edge.query_value_max, 36);
        assert_eq!(edge.max_entries, 0);
        assert_eq!(edge.max_ttl, Duration::from_secs(30));
        assert_eq!(edge.max_stale, Duration::ZERO);
        assert_eq!(edge.error_ttl, Duration::from_millis(500));
        assert_eq!(edge.max_body_bytes, 4096);

        let off = with(&[("EDGE_CACHE_QUERY_PARAMS", "OFF")]).unwrap().edge;
        assert!(off.query_params.is_empty());
        // Ohne Pfade blieben Titel und Pegel beim Verteiler unbeantwortet: Für sie gibt es kein off.
        let err = with(&[("EDGE_CACHE_PATHS", "off")]).unwrap_err();
        assert!(err.ends_with("ist aber „off“."), "{err}");

        let err = with(&[("EDGE_CACHE_PATHS", "now-playing.json")]).unwrap_err();
        assert_eq!(err, "EDGE_CACHE_PATHS erwartet Pfade, die mit / beginnen, durch Komma getrennt (höchstens 32 Einträge), etwa /now-playing.json,/now-playing/levels.json, ist aber „now-playing.json“.");
        let err = with(&[("EDGE_CACHE_QUERY_PARAMS", "player,a=b")]).unwrap_err();
        assert!(err.starts_with("EDGE_CACHE_QUERY_PARAMS erwartet Namen aus Buchstaben, Ziffern, - und _, durch Komma getrennt"), "{err}");
        assert!(
            err.ends_with("ist aber „player,a=b“. Mit off bleibt die Liste leer."),
            "{err}"
        );
        let err = with(&[("EDGE_CACHE_MAX_ENTRIES", "viele")]).unwrap_err();
        assert_eq!(err, "EDGE_CACHE_MAX_ENTRIES muss eine Zahl zwischen 0 und 100000 sein, etwa 2048, ist aber „viele“.");
        let err = with(&[("EDGE_CACHE_MAX_TTL", "2h")]).unwrap_err();
        assert!(
            err.starts_with("EDGE_CACHE_MAX_TTL muss eine Dauer zwischen 1s und 3600s sein"),
            "{err}"
        );
        let err = with(&[("EDGE_CACHE_MAX_BODY_BYTES", "12")]).unwrap_err();
        assert!(
            err.starts_with(
                "EDGE_CACHE_MAX_BODY_BYTES muss eine Zahl zwischen 1024 und 1048576 sein"
            ),
            "{err}"
        );
    }

    #[test]
    fn plain_ports_are_a_list_and_zero_means_none() {
        let with = |value: &'static str| {
            Config::from_lookup(move |name: &str| match name {
                "PLATFORM_HOST" => Some("s".to_owned()),
                "CONTROL_URL" => Some("http://c".to_owned()),
                "CONTROL_TOKEN" => Some("t".to_owned()),
                "INGEST_PLAIN_PORTS" => Some(value.to_owned()),
                _ => None,
            })
        };
        assert_eq!(
            with("8000, 8010").unwrap().ingest.plain_ports,
            vec![8000, 8010]
        );
        assert!(with("0").unwrap().ingest.plain_ports.is_empty());
        assert!(with("").unwrap().ingest.plain_ports.is_empty());
        let err = with("achttausend").unwrap_err();
        assert!(
            err.contains("INGEST_PLAIN_PORTS enthält „achttausend“"),
            "{err}"
        );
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

    #[test]
    fn ingest_gateway_settings() {
        let c = Config::from_lookup(lookup(&[
            ("PLATFORM_HOST", "s"),
            ("CONTROL_URL", "http://c"),
            ("CONTROL_TOKEN", "t"),
        ]))
        .unwrap();
        assert!(c.ingest_listen.is_none());
        assert_eq!(c.ingest.header_max_bytes, 16384);
        assert_eq!(
            c.cors_expose,
            "icy-name, icy-genre, icy-br, icy-description, icy-url"
        );
        assert_eq!(c.ingest.encoder_host, "encoder");
        assert_eq!(c.ingest.guard.max_connections, 200);
        assert_eq!(c.ingest.guard.max_per_sender, 10);
        assert_eq!(c.ingest.guard.ipv6_prefix, 64);
        assert_eq!(c.ingest.refuse_wait, Duration::from_secs(2));
        assert_eq!(c.ingest.guard.fail_limit, 10);
        assert_eq!(c.ingest.guard.fail_window, Duration::from_secs(600));
        assert_eq!(c.ingest.guard.block_duration, Duration::from_secs(900));

        let c = Config::from_lookup(lookup(&[
            ("PLATFORM_HOST", "s"),
            ("CONTROL_URL", "http://c"),
            ("CONTROL_TOKEN", "t"),
            ("INGEST_GATEWAY_LISTEN", "0.0.0.0:9100"),
            ("INGEST_HEADER_MAX_BYTES", "4096"),
            ("INGEST_HEADER_TIMEOUT", "3s"),
            ("ENCODER_HOST", "encoder-2"),
            ("INGEST_MAX_CONNECTIONS", "5"),
            ("INGEST_MAX_PER_SENDER", "2"),
            ("INGEST_IPV6_PREFIX", "56"),
            ("INGEST_REFUSE_WAIT", "0s"),
            ("INGEST_FAIL_LIMIT", "0"),
            ("INGEST_BLOCK_DURATION", "1m"),
            ("CORS_EXPOSE_HEADERS", "icy-name"),
        ]))
        .unwrap();
        assert_eq!(c.cors_expose, "icy-name");
        assert_eq!(c.ingest_listen.unwrap().port(), 9100);
        assert_eq!(c.ingest.header_max_bytes, 4096);
        assert_eq!(c.ingest.header_timeout, Duration::from_secs(3));
        assert_eq!(c.ingest.encoder_host, "encoder-2");
        assert_eq!(c.ingest.guard.max_connections, 5);
        assert_eq!(c.ingest.guard.max_per_sender, 2);
        assert_eq!(c.ingest.guard.ipv6_prefix, 56);
        assert_eq!(c.ingest.refuse_wait, Duration::ZERO);
        assert_eq!(c.ingest.guard.fail_limit, 0);
        assert_eq!(c.ingest.guard.block_duration, Duration::from_secs(60));

        for (name, value, expected) in [
            (
                "INGEST_GATEWAY_LISTEN",
                "9000",
                "INGEST_GATEWAY_LISTEN muss",
            ),
            ("INGEST_HEADER_MAX_BYTES", "100", "zwischen 1024 und 65536"),
            ("ENCODER_HOST", "enc oder", "ENCODER_HOST muss"),
            ("INGEST_MAX_CONNECTIONS", "0", "zwischen 1 und 100000"),
            (
                "INGEST_MAX_PER_SENDER",
                "viele",
                "INGEST_MAX_PER_SENDER muss",
            ),
            ("INGEST_IPV6_PREFIX", "16", "zwischen 32 und 128"),
            ("INGEST_REFUSE_WAIT", "1m", "INGEST_REFUSE_WAIT muss"),
            ("INGEST_FAIL_LIMIT", "-1", "zwischen 0 und 1000"),
            ("INGEST_FAIL_WINDOW", "0s", "INGEST_FAIL_WINDOW muss"),
            ("INGEST_BLOCK_DURATION", "2d", "INGEST_BLOCK_DURATION muss"),
            (
                "CORS_EXPOSE_HEADERS",
                "icy name;",
                "CORS_EXPOSE_HEADERS muss",
            ),
        ] {
            let vars: Vec<(String, String)> = vec![
                ("PLATFORM_HOST".into(), "s".into()),
                ("CONTROL_URL".into(), "http://c".into()),
                ("CONTROL_TOKEN".into(), "t".into()),
                (name.into(), value.into()),
            ];
            let err = Config::from_lookup(move |n| {
                vars.iter().find(|(k, _)| k == n).map(|(_, v)| v.clone())
            })
            .unwrap_err();
            assert!(err.contains(expected), "{err}");
        }
    }
}
