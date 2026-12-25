//! Einstellungen aus der Umgebung. Jede hat eine Vorgabe und Grenzen; ungültige Werte beenden den Start mit
//! einer Meldung, die Variable und erlaubte Form nennt. Knotengruppen und Fristen der Edges kommen aus
//! control (über Consul), siehe `node_groups`.

use crate::cloud_provider::hetzner;
use crate::dns_provider::cloudflare;
use std::fmt;
use std::path::PathBuf;
use std::time::Duration;

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum CloudChoice {
    Hetzner {
        api_url: String,
        token: String,
        image: String,
        ssh_keys: Vec<String>,
    },
    Mock,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum DnsChoice {
    Cloudflare {
        api_url: String,
        token: String,
        zone_id: String,
        ttl: u32,
    },
    Mock,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum GroupsChoice {
    /// Schlüssel in Consul (EAS_NODE_GROUPS_KEY).
    Consul(String),
    /// Datei mit demselben Dokument (EAS_NODE_GROUPS_FILE), für den lokalen Lauf.
    File(PathBuf),
}

#[derive(Debug, Clone)]
pub struct Config {
    /// Abstand der Abgleiche (EAS_TICK_SECONDS).
    pub tick: Duration,
    /// Abstand bis zum nächsten Versuch nach einem Fehler von Cloud oder DNS (EAS_RETRY_BACKOFF_SECONDS).
    pub retry_backoff: Duration,
    /// So lange wartet eas höchstens auf Hetzner, Cloudflare, Consul und control (EAS_HTTP_TIMEOUT_SECONDS).
    pub http_timeout: Duration,
    pub cloud: CloudChoice,
    pub dns: DnsChoice,
    /// Domain der Edges; ein Edge heißt `<hostname>.<domain>` (EAS_EDGE_DOMAIN).
    pub edge_domain: String,
    /// Anfang jedes Hostnamens (EAS_EDGE_NAME_PREFIX).
    pub edge_name_prefix: String,
    /// Dorthin zeigt der Name eines entfernten Edge für die Frist (EAS_DNS_REDIRECT_TARGET).
    pub dns_redirect_target: String,
    pub consul_address: String,
    pub consul_token: Option<String>,
    pub groups: GroupsChoice,
    /// Präfix der Knotenstände in Consul (EAS_NODE_STATE_PREFIX).
    pub node_state_prefix: String,
    /// Vorlage der Startdaten eines Edge (EAS_CLOUD_INIT_TEMPLATE).
    pub cloud_init_template: PathBuf,
    pub control_url: String,
    pub control_token: String,
    /// Port, auf dem ein Edge den Messdienst und die Prüfadresse anbietet (EAS_EDGE_PORT).
    pub edge_port: u16,
    /// https im Betrieb, http für den lokalen Lauf mit Edges als Container (EAS_EDGE_SCHEME).
    pub edge_scheme: String,
    /// Kennwort für den Messdienst jedes Edge; es steht in dessen Startdaten (EAS_NSS_TOKEN).
    pub nss_token: String,
    /// Pause vor einer neuen Verbindung zum Messdienst (EAS_NSS_RECONNECT_SECONDS).
    pub nss_reconnect: Duration,
    /// Wartezeit einer Gruppe nach einer Änderung ihrer aktiven Server (EAS_SCALE_COOLDOWN_SECONDS).
    pub scale_cooldown: Duration,
    /// Spätestens in diesem Abstand geht der Stand an control (EAS_REPORT_SECONDS).
    pub report_interval: Duration,
    /// Abstand des Abgleichs mit den Servern beim Anbieter (EAS_CLOUD_SYNC_SECONDS).
    pub cloud_sync_interval: Duration,
    /// So lange bleibt ein Server nach der Bitte, seine Hörer zu trennen, noch stehen, damit die Zugriffsprotokolle
    /// bei control ankommen (EAS_RETIRE_FLUSH_SECONDS, 0 = ohne Trennen sofort löschen).
    pub retire_flush: Duration,
    /// Pfad, den Consul am Edge prüft (EAS_EDGE_CHECK_PATH).
    pub edge_check_path: String,
    pub edge_check_interval: Duration,
    pub edge_check_timeout: Duration,
    /// So lange darf ein neuer Server brauchen, bis er Werte meldet (EAS_PROVISION_TIMEOUT_SECONDS).
    pub provision_timeout: Duration,
    /// Ohne Werte über diese Frist gilt ein Server als verloren und wird ersetzt (EAS_NODE_LOST_SECONDS).
    pub node_lost_after: Duration,
    /// Ältere Messwerte zählen als fehlend (EAS_STATS_MAX_AGE_SECONDS).
    pub stats_max_age: Duration,
    /// Diese Datei beschreibt eas bei jedem Abgleich; `--healthcheck` prüft ihr Alter (EAS_HEARTBEAT_FILE).
    pub heartbeat_file: PathBuf,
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

        let platform_domain = match get("PLATFORM_DOMAIN") {
            Some(domain) => hostname(&domain, "PLATFORM_DOMAIN", "radio.example")?,
            None => {
                return Err(ConfigError(
                    "PLATFORM_DOMAIN fehlt. Trag die Domain der Plattform ein, etwa radio.example; daraus entstehen die Namen der Edges.".into(),
                ))
            }
        };
        let edge_domain = match get("EAS_EDGE_DOMAIN") {
            Some(domain) => hostname(&domain, "EAS_EDGE_DOMAIN", "edge.radio.example")?,
            None => format!("edge.{platform_domain}"),
        };
        let dns_redirect_target = match get("EAS_DNS_REDIRECT_TARGET") {
            Some(host) => hostname(&host, "EAS_DNS_REDIRECT_TARGET", "radio.example")?,
            None => platform_domain.clone(),
        };
        let edge_name_prefix = get("EAS_EDGE_NAME_PREFIX").unwrap_or_else(|| "edge".into());
        let valid_prefix = (1..=16).contains(&edge_name_prefix.len())
            && edge_name_prefix.starts_with(|c: char| c.is_ascii_lowercase())
            && edge_name_prefix
                .chars()
                .all(|c| c.is_ascii_lowercase() || c.is_ascii_digit());
        if !valid_prefix {
            return Err(ConfigError(format!(
                "EAS_EDGE_NAME_PREFIX muss mit einem Kleinbuchstaben beginnen und aus höchstens 16 Kleinbuchstaben und Ziffern bestehen, etwa edge, ist aber „{edge_name_prefix}“."
            )));
        }

        let cloud = match get("EAS_CLOUD_PROVIDER").as_deref().unwrap_or("hetzner") {
            "hetzner" => CloudChoice::Hetzner {
                api_url: url(&get, "HCLOUD_API_URL", hetzner::DEFAULT_API_URL)?,
                token: get("HCLOUD_TOKEN").ok_or_else(|| {
                    ConfigError(
                        "HCLOUD_TOKEN fehlt. Leg im Projekt der Hetzner Cloud ein API-Token mit Lese- und Schreibrecht an und gib es eas über die Umgebung; es liegt im Tresor.".into(),
                    )
                })?,
                image: get("EAS_HCLOUD_IMAGE").unwrap_or_else(|| "debian-13".into()),
                ssh_keys: get("EAS_HCLOUD_SSH_KEYS")
                    .map(|list| {
                        list.split(',')
                            .map(|key| key.trim().to_owned())
                            .filter(|key| !key.is_empty())
                            .collect()
                    })
                    .unwrap_or_default(),
            },
            "mock" => CloudChoice::Mock,
            other => {
                return Err(ConfigError(format!(
                    "EAS_CLOUD_PROVIDER kennt hetzner und mock (Attrappe für den lokalen Lauf), ist aber „{other}“."
                )))
            }
        };

        let dns = match get("EAS_DNS_PROVIDER").as_deref().unwrap_or("cloudflare") {
            "cloudflare" => DnsChoice::Cloudflare {
                api_url: url(&get, "CLOUDFLARE_API_URL", cloudflare::DEFAULT_API_URL)?,
                token: get("CLOUDFLARE_API_TOKEN").ok_or_else(|| {
                    ConfigError(
                        "CLOUDFLARE_API_TOKEN fehlt. Leg bei Cloudflare ein Token mit dem Recht „DNS bearbeiten“ für die Zone an und gib es eas über die Umgebung; es liegt im Tresor.".into(),
                    )
                })?,
                zone_id: get("CLOUDFLARE_ZONE_ID").ok_or_else(|| {
                    ConfigError(
                        "CLOUDFLARE_ZONE_ID fehlt. Die Kennung steht bei Cloudflare auf der Übersicht der Zone.".into(),
                    )
                })?,
                ttl: u32::try_from(number(&get, "EAS_DNS_TTL_SECONDS", 60, 60, 86_400)?)
                    .unwrap_or(60),
            },
            "mock" => DnsChoice::Mock,
            other => {
                return Err(ConfigError(format!(
                    "EAS_DNS_PROVIDER kennt cloudflare und mock (Attrappe für den lokalen Lauf), ist aber „{other}“."
                )))
            }
        };

        let groups = match get("EAS_NODE_GROUPS_FILE") {
            Some(path) => GroupsChoice::File(path.into()),
            None => GroupsChoice::Consul(key(&get, "EAS_NODE_GROUPS_KEY", "eas_node_groups")?),
        };

        let edge_check_path = get("EAS_EDGE_CHECK_PATH").unwrap_or_else(|| "/healthz".into());
        if !edge_check_path.starts_with('/') || edge_check_path.contains(char::is_whitespace) {
            return Err(ConfigError(format!(
                "EAS_EDGE_CHECK_PATH muss ein Pfad sein, der mit / beginnt, etwa /healthz, ist aber „{edge_check_path}“."
            )));
        }

        let edge_scheme = get("EAS_EDGE_SCHEME").unwrap_or_else(|| "https".into());
        if edge_scheme != "https" && edge_scheme != "http" {
            return Err(ConfigError(format!(
                "EAS_EDGE_SCHEME kennt https (Betrieb) und http (lokaler Lauf), ist aber „{edge_scheme}“."
            )));
        }
        let nss_token = get("EAS_NSS_TOKEN").ok_or_else(|| {
            ConfigError(
                "EAS_NSS_TOKEN fehlt. Erzeuge es mit „openssl rand -hex 24“ und trage es in .env ein; jeder Edge bekommt es in seinen Startdaten für den Messdienst.".into(),
            )
        })?;
        // Das Kennwort steht in den Startdaten und in der Umgebung des Edge-Servers; Zeichen mit Bedeutung für die
        // Shell oder für Compose gelten deshalb nicht.
        if nss_token.len() < 16
            || !nss_token
                .chars()
                .all(|c| c.is_ascii_alphanumeric() || matches!(c, '.' | '_' | '-'))
        {
            return Err(ConfigError(
                "EAS_NSS_TOKEN muss mindestens 16 Zeichen haben und darf nur Buchstaben, Ziffern, Punkt, Unterstrich und Bindestrich enthalten. Erzeuge es neu, etwa mit „openssl rand -hex 24“.".into(),
            ));
        }

        Ok(Self {
            tick: seconds(&get, "EAS_TICK_SECONDS", 5, 1, 300)?,
            retry_backoff: seconds(&get, "EAS_RETRY_BACKOFF_SECONDS", 60, 1, 3_600)?,
            http_timeout: seconds(&get, "EAS_HTTP_TIMEOUT_SECONDS", 15, 1, 120)?,
            cloud,
            dns,
            edge_domain,
            edge_name_prefix,
            dns_redirect_target,
            consul_address: url(&get, "CONSUL_HTTP_ADDR", "http://consul:8500")?,
            consul_token: get("CONSUL_HTTP_TOKEN"),
            groups,
            node_state_prefix: key(&get, "EAS_NODE_STATE_PREFIX", "edge")?,
            cloud_init_template: get("EAS_CLOUD_INIT_TEMPLATE")
                .unwrap_or_else(|| "/etc/eas/cloud-init.yaml.tmpl".into())
                .into(),
            control_url: url(&get, "CONTROL_URL", "http://control:8080")?,
            control_token: get("EAS_CONTROL_TOKEN").ok_or_else(|| {
                ConfigError(
                    "EAS_CONTROL_TOKEN fehlt. Trage in .env INTERNAL_TOKEN_EAS ein (erzeugt mit „openssl rand -hex 24“); control und eas bekommen denselben Wert.".into(),
                )
            })?,
            edge_port: u16::try_from(number(&get, "EAS_EDGE_PORT", 443, 1, 65_535)?).unwrap_or(443),
            edge_scheme,
            nss_token,
            nss_reconnect: seconds(&get, "EAS_NSS_RECONNECT_SECONDS", 5, 1, 300)?,
            scale_cooldown: seconds(&get, "EAS_SCALE_COOLDOWN_SECONDS", 120, 5, 3_600)?,
            report_interval: seconds(&get, "EAS_REPORT_SECONDS", 15, 5, 300)?,
            cloud_sync_interval: seconds(&get, "EAS_CLOUD_SYNC_SECONDS", 60, 10, 3_600)?,
            retire_flush: seconds(&get, "EAS_RETIRE_FLUSH_SECONDS", 20, 0, 600)?,
            edge_check_path,
            edge_check_interval: seconds(&get, "EAS_EDGE_CHECK_INTERVAL_SECONDS", 10, 1, 300)?,
            edge_check_timeout: seconds(&get, "EAS_EDGE_CHECK_TIMEOUT_SECONDS", 3, 1, 60)?,
            provision_timeout: seconds(&get, "EAS_PROVISION_TIMEOUT_SECONDS", 900, 60, 7_200)?,
            node_lost_after: seconds(&get, "EAS_NODE_LOST_SECONDS", 600, 30, 86_400)?,
            stats_max_age: seconds(&get, "EAS_STATS_MAX_AGE_SECONDS", 30, 2, 600)?,
            heartbeat_file: get("EAS_HEARTBEAT_FILE")
                .unwrap_or_else(|| "/tmp/eas.heartbeat".into())
                .into(),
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
    match raw.parse::<u64>() {
        Ok(value) if (min..=max).contains(&value) => Ok(value),
        _ => Err(ConfigError(format!(
            "{name} muss eine ganze Zahl von {min} bis {max} sein (Vorgabe {default}), ist aber „{raw}“."
        ))),
    }
}

fn seconds(
    get: &impl Fn(&str) -> Option<String>,
    name: &str,
    default: u64,
    min: u64,
    max: u64,
) -> Result<Duration, ConfigError> {
    number(get, name, default, min, max).map(Duration::from_secs)
}

fn url(
    get: &impl Fn(&str) -> Option<String>,
    name: &str,
    default: &str,
) -> Result<String, ConfigError> {
    let value = get(name).unwrap_or_else(|| default.to_owned());
    let rest = value
        .strip_prefix("http://")
        .or_else(|| value.strip_prefix("https://"));
    match rest {
        Some(rest) if !rest.is_empty() && !value.contains(char::is_whitespace) => {
            Ok(value.trim_end_matches('/').to_owned())
        }
        _ => Err(ConfigError(format!(
            "{name} muss eine Adresse sein, die mit http:// oder https:// beginnt, etwa {default}, ist aber „{value}“."
        ))),
    }
}

fn key(
    get: &impl Fn(&str) -> Option<String>,
    name: &str,
    default: &str,
) -> Result<String, ConfigError> {
    let value = get(name).unwrap_or_else(|| default.to_owned());
    let valid = (1..=64).contains(&value.len())
        && value
            .chars()
            .all(|c| c.is_ascii_alphanumeric() || matches!(c, '_' | '-' | '/'))
        && !value.starts_with('/')
        && !value.ends_with('/');
    if valid {
        Ok(value)
    } else {
        Err(ConfigError(format!(
            "{name} muss ein Schlüssel in Consul sein (Buchstaben, Ziffern, _ - und / in der Mitte, höchstens 64 Zeichen), etwa {default}, ist aber „{value}“."
        )))
    }
}

fn hostname(value: &str, name: &str, example: &str) -> Result<String, ConfigError> {
    let lowered = value.trim_end_matches('.').to_lowercase();
    let valid = lowered.len() <= 253
        && lowered.contains('.')
        && lowered.split('.').all(|label| {
            (1..=63).contains(&label.len())
                && !label.starts_with('-')
                && !label.ends_with('-')
                && label
                    .chars()
                    .all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || c == '-')
        });
    if valid {
        Ok(lowered)
    } else {
        Err(ConfigError(format!(
            "{name} muss ein Hostname sein, etwa {example}, ist aber „{value}“."
        )))
    }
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

    const MINIMUM: [(&str, &str); 6] = [
        ("EAS_NSS_TOKEN", "test-nss-token-0123456789"),
        ("PLATFORM_DOMAIN", "radio.example"),
        ("HCLOUD_TOKEN", "test-hcloud"),
        ("CLOUDFLARE_API_TOKEN", "test-cloudflare"),
        ("CLOUDFLARE_ZONE_ID", "zone1"),
        ("EAS_CONTROL_TOKEN", "test-control"),
    ];

    fn with(extra: &[(&str, &str)]) -> Vec<(&'static str, &'static str)> {
        let mut pairs: Vec<(&'static str, &'static str)> = MINIMUM.to_vec();
        for (name, value) in extra {
            let name: &'static str = Box::leak((*name).to_owned().into_boxed_str());
            let value: &'static str = Box::leak((*value).to_owned().into_boxed_str());
            pairs.retain(|(existing, _)| *existing != name);
            pairs.push((name, value));
        }
        pairs
    }

    #[test]
    fn defaults_apply_with_the_required_values() {
        let config = config(&MINIMUM).unwrap();
        assert_eq!(config.tick, Duration::from_secs(5));
        assert_eq!(config.retry_backoff, Duration::from_secs(60));
        assert_eq!(config.edge_domain, "edge.radio.example");
        assert_eq!(config.dns_redirect_target, "radio.example");
        assert_eq!(config.edge_name_prefix, "edge");
        assert_eq!(
            config.groups,
            GroupsChoice::Consul("eas_node_groups".into())
        );
        assert_eq!(config.node_state_prefix, "edge");
        assert_eq!(config.consul_address, "http://consul:8500");
        assert_eq!(config.provision_timeout, Duration::from_secs(900));
        assert_eq!(config.node_lost_after, Duration::from_secs(600));
        assert_eq!(config.edge_scheme, "https");
        assert_eq!(config.scale_cooldown, Duration::from_secs(120));
        assert_eq!(config.report_interval, Duration::from_secs(15));
        assert_eq!(config.cloud_sync_interval, Duration::from_secs(60));
        assert_eq!(config.retire_flush, Duration::from_secs(20));
        assert_eq!(
            config.cloud,
            CloudChoice::Hetzner {
                api_url: "https://api.hetzner.cloud/v1".into(),
                token: "test-hcloud".into(),
                image: "debian-13".into(),
                ssh_keys: vec![],
            }
        );
        assert_eq!(
            config.dns,
            DnsChoice::Cloudflare {
                api_url: "https://api.cloudflare.com/client/v4".into(),
                token: "test-cloudflare".into(),
                zone_id: "zone1".into(),
                ttl: 60,
            }
        );
    }

    #[test]
    fn other_values_are_taken() {
        let config = config(&with(&[
            ("EAS_TICK_SECONDS", "2"),
            ("EAS_RETRY_BACKOFF_SECONDS", "300"),
            ("EAS_EDGE_DOMAIN", "Nodes.Radio.Example."),
            ("EAS_DNS_REDIRECT_TARGET", "listen.radio.example"),
            ("EAS_EDGE_NAME_PREFIX", "relay"),
            ("EAS_CLOUD_PROVIDER", "mock"),
            ("EAS_DNS_PROVIDER", "mock"),
            ("EAS_NODE_GROUPS_FILE", "/etc/eas/groups.json"),
            ("EAS_NODE_STATE_PREFIX", "radio/edges"),
            ("EAS_PROVISION_TIMEOUT_SECONDS", "120"),
            ("EAS_NODE_LOST_SECONDS", "45"),
            ("EAS_EDGE_CHECK_PATH", "/ping"),
            ("EAS_EDGE_PORT", "8443"),
            ("EAS_EDGE_SCHEME", "http"),
            ("EAS_SCALE_COOLDOWN_SECONDS", "30"),
            ("EAS_REPORT_SECONDS", "60"),
            ("EAS_CLOUD_SYNC_SECONDS", "300"),
            ("EAS_RETIRE_FLUSH_SECONDS", "45"),
        ]))
        .unwrap();
        assert_eq!(config.retire_flush, Duration::from_secs(45));
        assert_eq!(config.tick, Duration::from_secs(2));
        assert_eq!(config.retry_backoff, Duration::from_secs(300));
        assert_eq!(config.edge_domain, "nodes.radio.example");
        assert_eq!(config.dns_redirect_target, "listen.radio.example");
        assert_eq!(config.edge_name_prefix, "relay");
        assert_eq!(config.cloud, CloudChoice::Mock);
        assert_eq!(config.dns, DnsChoice::Mock);
        assert_eq!(
            config.groups,
            GroupsChoice::File("/etc/eas/groups.json".into())
        );
        assert_eq!(config.node_state_prefix, "radio/edges");
        assert_eq!(config.provision_timeout, Duration::from_secs(120));
        assert_eq!(config.node_lost_after, Duration::from_secs(45));
        assert_eq!(config.edge_check_path, "/ping");
        assert_eq!(config.edge_port, 8443);
        assert_eq!(config.edge_scheme, "http");
        assert_eq!(config.scale_cooldown, Duration::from_secs(30));
        assert_eq!(config.report_interval, Duration::from_secs(60));
        assert_eq!(config.cloud_sync_interval, Duration::from_secs(300));
    }

    #[test]
    fn the_mock_providers_need_no_credentials() {
        let config = config(&[
            ("PLATFORM_DOMAIN", "radio.example"),
            ("EAS_CONTROL_TOKEN", "test-control"),
            ("EAS_NSS_TOKEN", "test-nss-token-0123456789"),
            ("EAS_CLOUD_PROVIDER", "mock"),
            ("EAS_DNS_PROVIDER", "mock"),
        ])
        .unwrap();
        assert_eq!(config.cloud, CloudChoice::Mock);
    }

    #[test]
    fn invalid_values_name_variable_and_form() {
        let cases: [(&str, &str, &str); 12] = [
            (
                "EAS_EDGE_SCHEME",
                "ftp",
                "EAS_EDGE_SCHEME kennt https (Betrieb) und http",
            ),
            (
                "EAS_SCALE_COOLDOWN_SECONDS",
                "1",
                "EAS_SCALE_COOLDOWN_SECONDS muss eine ganze Zahl von 5 bis 3600 sein",
            ),
            (
                "EAS_TICK_SECONDS",
                "0",
                "EAS_TICK_SECONDS muss eine ganze Zahl von 1 bis 300 sein",
            ),
            (
                "EAS_RETIRE_FLUSH_SECONDS",
                "601",
                "EAS_RETIRE_FLUSH_SECONDS muss eine ganze Zahl von 0 bis 600 sein",
            ),
            (
                "EAS_RETRY_BACKOFF_SECONDS",
                "bald",
                "EAS_RETRY_BACKOFF_SECONDS muss eine ganze Zahl von 1 bis 3600 sein",
            ),
            (
                "EAS_CLOUD_PROVIDER",
                "aws",
                "EAS_CLOUD_PROVIDER kennt hetzner und mock",
            ),
            (
                "EAS_DNS_PROVIDER",
                "bind",
                "EAS_DNS_PROVIDER kennt cloudflare und mock",
            ),
            (
                "EAS_EDGE_DOMAIN",
                "edge",
                "EAS_EDGE_DOMAIN muss ein Hostname sein",
            ),
            (
                "EAS_EDGE_NAME_PREFIX",
                "Edge-1",
                "EAS_EDGE_NAME_PREFIX muss mit einem Kleinbuchstaben beginnen",
            ),
            (
                "CONSUL_HTTP_ADDR",
                "consul:8500",
                "CONSUL_HTTP_ADDR muss eine Adresse sein",
            ),
            (
                "EAS_NODE_STATE_PREFIX",
                "/edge/",
                "EAS_NODE_STATE_PREFIX muss ein Schlüssel in Consul sein",
            ),
            (
                "EAS_EDGE_CHECK_PATH",
                "healthz",
                "EAS_EDGE_CHECK_PATH muss ein Pfad sein",
            ),
        ];
        for (name, value, expected) in cases {
            let error = config(&with(&[(name, value)])).unwrap_err();
            assert!(error.0.contains(expected), "{name}: {error}");
            assert!(
                error.0.contains(value),
                "{name} nennt den Wert nicht: {error}"
            );
        }
        let short = config(&with(&[("EAS_NSS_TOKEN", "kurz")])).unwrap_err();
        assert!(short.0.contains("mindestens 16"), "{short}");
        // Das Kennwort steht in den Startdaten und in der Umgebung des Edge-Servers: Zeichen, die dort eine
        // Bedeutung haben, gelten nicht.
        for unsafe_token in [
            "mit$dollar-0123456789",
            "mit'hochkomma-0123456",
            "mit#raute-01234567890",
            "mit\\backslash-012345",
        ] {
            let refused = config(&with(&[("EAS_NSS_TOKEN", unsafe_token)])).unwrap_err();
            assert!(refused.0.contains("Buchstaben, Ziffern"), "{refused}");
        }
        assert!(config(&with(&[("EAS_NSS_TOKEN", "Gut_genug.0123-4567")])).is_ok());
        assert!(
            !short.0.contains("kurz"),
            "Das Kennwort steht in der Meldung: {short}"
        );
    }

    #[test]
    fn missing_credentials_say_where_they_come_from() {
        for (missing, expected) in [
            ("PLATFORM_DOMAIN", "PLATFORM_DOMAIN fehlt"),
            ("HCLOUD_TOKEN", "HCLOUD_TOKEN fehlt"),
            ("CLOUDFLARE_API_TOKEN", "CLOUDFLARE_API_TOKEN fehlt"),
            ("CLOUDFLARE_ZONE_ID", "CLOUDFLARE_ZONE_ID fehlt"),
            ("EAS_CONTROL_TOKEN", "EAS_CONTROL_TOKEN fehlt"),
            ("EAS_NSS_TOKEN", "EAS_NSS_TOKEN fehlt"),
        ] {
            let pairs: Vec<_> = MINIMUM
                .iter()
                .copied()
                .filter(|(name, _)| *name != missing)
                .collect();
            let error = config(&pairs).unwrap_err();
            assert!(error.0.contains(expected), "{missing}: {error}");
        }
    }
}
