//! Einstellungen aus der Umgebung, jede mit Vorgabe und Grenzen.

use crate::plan::{self, Stage};
use std::fmt;
use std::time::Duration;

#[derive(Debug, Clone)]
pub struct Config {
    /// Adresse des Streams, den jeder Hörer abruft (LOADGEN_URL), meist die Adresse am Verteiler.
    pub url: reqwest::Url,
    /// Verlauf der Last (LOADGEN_STAGES).
    pub stages: Vec<Stage>,
    /// So viele Hörer kommen je Sekunde höchstens dazu (LOADGEN_RAMP_PER_SECOND).
    pub ramp_per_second: u32,
    /// Pause vor dem nächsten Verbindungsversuch (LOADGEN_RECONNECT_DELAY_MS).
    pub reconnect_delay: Duration,
    /// So vielen Weiterleitungen folgt ein Hörer je Versuch (LOADGEN_MAX_REDIRECTS).
    pub max_redirects: u32,
    /// So lange wartet ein Hörer auf die Antwort eines Servers (LOADGEN_CONNECT_TIMEOUT_MS).
    pub connect_timeout: Duration,
    /// Kommt so lange kein Ton, gibt der Hörer die Verbindung auf (LOADGEN_STALL_TIMEOUT_MS).
    pub stall_timeout: Duration,
    /// Ohne Ton über diese Zeit gilt ein Hörer als verloren (LOADGEN_LOST_AFTER_MS).
    pub lost_after: Duration,
    /// Anfang des User-Agents; jeder Hörer hängt seine Nummer an (LOADGEN_USER_AGENT).
    pub user_agent: String,
    /// Abstand der Zwischenstände (LOADGEN_REPORT_SECONDS).
    pub report_interval: Duration,
    /// Mit mehr verlorenen Hörern endet das Programm mit Fehler (LOADGEN_MAX_LOST).
    pub max_lost: u64,
    /// Zeigt LOADGEN_URL auf eine Liste (Endung .m3u8), ruft jeder Hörer oder Zuschauer sie über HLS ab: Hauptliste,
    /// Medienliste und Segmente, statt eine Verbindung offen zu halten.
    pub hls: bool,
    /// Abstand, in dem ein Zuschauer über HLS seine Medienliste neu liest (LOADGEN_HLS_POLL_MS).
    pub hls_poll: Duration,
    /// So viele Segmente vom Ende der Liste lädt ein neuer Zuschauer zuerst (LOADGEN_HLS_START_SEGMENTS).
    pub hls_start_segments: usize,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct ConfigError(pub String);

impl fmt::Display for ConfigError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(&self.0)
    }
}

impl std::error::Error for ConfigError {}

impl Config {
    pub fn from_env() -> Result<Self, ConfigError> {
        Self::from_lookup(|name| std::env::var(name).ok().filter(|value| !value.is_empty()))
    }

    pub fn from_lookup(get: impl Fn(&str) -> Option<String>) -> Result<Self, ConfigError> {
        const EXAMPLE: &str = "https://stream.radio.example/sender/mp3";
        let raw_url = get("LOADGEN_URL").ok_or_else(|| {
            ConfigError(format!(
                "LOADGEN_URL fehlt. Setze die Adresse des Streams, den die Hörer abrufen, etwa {EXAMPLE}."
            ))
        })?;
        let url = reqwest::Url::parse(raw_url.trim())
            .ok()
            .filter(|url| matches!(url.scheme(), "http" | "https") && url.host_str().is_some())
            .ok_or_else(|| {
                ConfigError(format!(
                    "LOADGEN_URL muss die Adresse eines Streams sein und mit http:// oder https:// beginnen, etwa {EXAMPLE}, ist aber „{raw_url}“."
                ))
            })?;

        let stages = plan::parse(&get("LOADGEN_STAGES").unwrap_or_else(|| "10:30".to_owned()))
            .map_err(ConfigError)?;

        let user_agent = get("LOADGEN_USER_AGENT")
            .unwrap_or_else(|| format!("radio-loadgen/{}", env!("CARGO_PKG_VERSION")));
        let printable = !user_agent.is_empty()
            && user_agent.len() <= 100
            && user_agent.chars().all(|c| c == ' ' || c.is_ascii_graphic());
        if !printable {
            return Err(ConfigError(
                "LOADGEN_USER_AGENT muss aus 1 bis 100 sichtbaren Zeichen ohne Umlaute bestehen, etwa radio-loadgen."
                    .to_owned(),
            ));
        }

        let ms = |name: &str, default: u64, min: u64, max: u64| {
            number(&get, name, default, min, max, "Millisekunden").map(Duration::from_millis)
        };
        let hls = url.path().to_ascii_lowercase().ends_with(".m3u8");
        Ok(Self {
            url,
            stages,
            ramp_per_second: number(
                &get,
                "LOADGEN_RAMP_PER_SECOND",
                20,
                1,
                1_000,
                "Hörer je Sekunde",
            )? as u32,
            reconnect_delay: ms("LOADGEN_RECONNECT_DELAY_MS", 500, 0, 60_000)?,
            max_redirects: number(&get, "LOADGEN_MAX_REDIRECTS", 5, 0, 20, "Weiterleitungen")?
                as u32,
            connect_timeout: ms("LOADGEN_CONNECT_TIMEOUT_MS", 5_000, 100, 120_000)?,
            stall_timeout: ms("LOADGEN_STALL_TIMEOUT_MS", 10_000, 100, 600_000)?,
            lost_after: ms("LOADGEN_LOST_AFTER_MS", 15_000, 100, 3_600_000)?,
            user_agent,
            report_interval: Duration::from_secs(number(
                &get,
                "LOADGEN_REPORT_SECONDS",
                5,
                1,
                3_600,
                "Sekunden",
            )?),
            max_lost: number(&get, "LOADGEN_MAX_LOST", 0, 0, 1_000_000, "Hörer")?,
            hls,
            hls_poll: ms("LOADGEN_HLS_POLL_MS", 2_000, 50, 60_000)?,
            hls_start_segments: number(&get, "LOADGEN_HLS_START_SEGMENTS", 3, 1, 20, "Segmente")?
                as usize,
        })
    }
}

fn number(
    get: &impl Fn(&str) -> Option<String>,
    name: &str,
    default: u64,
    min: u64,
    max: u64,
    unit: &str,
) -> Result<u64, ConfigError> {
    let Some(raw) = get(name) else {
        return Ok(default);
    };
    raw.trim()
        .parse::<u64>()
        .ok()
        .filter(|value| (min..=max).contains(value))
        .ok_or_else(|| {
            ConfigError(format!(
                "{name} muss eine ganze Zahl von {min} bis {max} sein ({unit}), etwa {default}, ist aber „{raw}“."
            ))
        })
}
