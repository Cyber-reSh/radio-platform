//! Der Lauf: Hörer kommen und gehen nach dem Verlauf der Last, jeder hält eine Verbindung und zählt, was ihr zustößt.

use crate::config::Config;
use crate::plan;
use reqwest::header::{LOCATION, USER_AGENT};
use serde::Serialize;
use std::collections::BTreeMap;
use std::future::Future;
use std::sync::atomic::{AtomicU32, AtomicU64, Ordering};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};
use tokio::sync::watch;
use tokio::time::timeout;

mod hls;

/// Takt, in dem der Lauf die gewünschte Hörerzahl nachführt.
const TICK: Duration = Duration::from_millis(100);
const TICKS_PER_SECOND: u32 = 10;

/// Ergebnis eines Laufs und Form jedes Zwischenstands.
#[derive(Debug, Clone, Default, PartialEq, Eq, Serialize)]
pub struct Summary {
    /// Dauer des Laufs in ganzen Sekunden.
    pub seconds: u64,
    /// Größte Zahl gleichzeitig verbundener Hörer.
    pub listeners_peak: u32,
    /// Verbundene Hörer am Ende, vor dem Trennen.
    pub listeners_at_end: u32,
    /// Verbindungen, die Ton geliefert haben oder hätten liefern sollen (Antwort 2xx).
    pub connections: u64,
    /// Versuche ohne Antwort 2xx.
    pub failed_connects: u64,
    /// Befolgte Weiterleitungen.
    pub redirects: u64,
    /// Verbindungen, die endeten oder verstummten, während der Hörer weiterhören wollte.
    pub interruptions: u64,
    /// Verbindungen nach einer Unterbrechung oder einem gescheiterten Versuch.
    pub reconnects: u64,
    /// Neue Verbindungen, die auf einem anderen Server landeten als die vorige desselben Hörers.
    pub moves: u64,
    /// Hörer, die länger als LOADGEN_LOST_AFTER_MS ohne Ton waren.
    pub lost: u64,
    /// Längste Pause zwischen zwei Tonblöcken eines Hörers über eine Unterbrechung hinweg.
    pub max_gap_ms: u64,
    /// Empfangene Bytes.
    pub bytes: u64,
    /// Verbindungen je Server (Host und Port der Adresse, die den Ton lieferte).
    pub hosts: BTreeMap<String, u64>,
    /// Grund des letzten gescheiterten Versuchs.
    pub last_error: Option<String>,
}

#[derive(Default)]
struct Counters {
    active: AtomicU32,
    peak: AtomicU32,
    connections: AtomicU64,
    failed_connects: AtomicU64,
    redirects: AtomicU64,
    interruptions: AtomicU64,
    reconnects: AtomicU64,
    moves: AtomicU64,
    lost: AtomicU64,
    max_gap_ms: AtomicU64,
    bytes: AtomicU64,
    hosts: Mutex<BTreeMap<String, u64>>,
    last_error: Mutex<Option<String>>,
}

impl Counters {
    fn summary(&self, elapsed: Duration) -> Summary {
        Summary {
            seconds: elapsed.as_secs(),
            listeners_peak: self.peak.load(Ordering::SeqCst),
            listeners_at_end: self.active.load(Ordering::SeqCst),
            connections: self.connections.load(Ordering::SeqCst),
            failed_connects: self.failed_connects.load(Ordering::SeqCst),
            redirects: self.redirects.load(Ordering::SeqCst),
            interruptions: self.interruptions.load(Ordering::SeqCst),
            reconnects: self.reconnects.load(Ordering::SeqCst),
            moves: self.moves.load(Ordering::SeqCst),
            lost: self.lost.load(Ordering::SeqCst),
            max_gap_ms: self.max_gap_ms.load(Ordering::SeqCst),
            bytes: self.bytes.load(Ordering::SeqCst),
            hosts: self.hosts.lock().unwrap_or_else(|e| e.into_inner()).clone(),
            last_error: self
                .last_error
                .lock()
                .unwrap_or_else(|e| e.into_inner())
                .clone(),
        }
    }

    fn failed(&self, reason: String) {
        self.failed_connects.fetch_add(1, Ordering::SeqCst);
        *self.last_error.lock().unwrap_or_else(|e| e.into_inner()) = Some(reason);
    }
}

/// Zählt einen verbundenen Hörer, solange der Wert lebt, auch wenn der Hörer mitten im Empfang geht.
struct Connected<'a>(&'a Counters);

impl<'a> Connected<'a> {
    fn new(counters: &'a Counters) -> Self {
        let now = counters.active.fetch_add(1, Ordering::SeqCst) + 1;
        counters.peak.fetch_max(now, Ordering::SeqCst);
        Self(counters)
    }
}

impl Drop for Connected<'_> {
    fn drop(&mut self) {
        self.0.active.fetch_sub(1, Ordering::SeqCst);
    }
}

/// Was ein Hörer über seine Zeit ohne Ton weiß.
struct Hearing {
    /// Seit wann der Hörer keinen Ton bekommt; `None`, solange Ton kommt.
    silent_since: Option<Instant>,
    /// Ob diese Stille schon als verloren gezählt ist.
    counted_lost: bool,
    /// Ob der Hörer in dieser Runde schon Ton hatte.
    heard: bool,
    /// Ob in dieser Runde schon ein Versuch lief.
    tried: bool,
    last_host: Option<String>,
    last_audio: Option<Instant>,
}

impl Hearing {
    fn start() -> Self {
        Self {
            silent_since: Some(Instant::now()),
            counted_lost: false,
            heard: false,
            tried: false,
            last_host: None,
            last_audio: None,
        }
    }

    /// Ein Block Ton oder Bild ist angekommen: Eine Stille endet, und ihre Länge zählt als Pause.
    fn received(&mut self, counters: &Counters) {
        if let Some(since) = self.silent_since.take() {
            if self.heard {
                let gap = u64::try_from(since.elapsed().as_millis()).unwrap_or(u64::MAX);
                counters.max_gap_ms.fetch_max(gap, Ordering::SeqCst);
            }
            self.counted_lost = false;
        }
        self.heard = true;
        self.last_audio = Some(Instant::now());
    }

    /// Zählt den Hörer einmal als verloren, wenn die Stille die Frist überschreitet.
    fn check_lost(&mut self, config: &Config, counters: &Counters) {
        if let Some(since) = self.silent_since {
            if !self.counted_lost && since.elapsed() >= config.lost_after {
                self.counted_lost = true;
                counters.lost.fetch_add(1, Ordering::SeqCst);
            }
        }
    }
}

/// Führt den Lauf aus, bis die letzte Stufe endet oder `stop` fertig wird. `on_progress` bekommt alle
/// LOADGEN_REPORT_SECONDS den Zwischenstand und die gewünschte Hörerzahl.
pub async fn run(
    config: Config,
    stop: impl Future<Output = ()>,
    mut on_progress: impl FnMut(&Summary, u32),
) -> Result<Summary, String> {
    let client = reqwest::Client::builder()
        .redirect(reqwest::redirect::Policy::none())
        .connect_timeout(config.connect_timeout)
        .tcp_nodelay(true)
        .build()
        .map_err(|e| format!("Der Lastgenerator kann keine Verbindungen aufbauen ({e})."))?;
    let config = Arc::new(config);
    let counters = Arc::new(Counters::default());
    let (allowed, wanted) = watch::channel(0u32);
    let tasks: Vec<_> = (0..plan::peak(&config.stages))
        .map(|index| {
            tokio::spawn(listener(
                index,
                client.clone(),
                Arc::clone(&config),
                Arc::clone(&counters),
                wanted.clone(),
            ))
        })
        .collect();
    drop(wanted);

    let started = Instant::now();
    let mut reported = Instant::now();
    let mut credit = 0u32;
    let mut tick = tokio::time::interval(TICK);
    tick.set_missed_tick_behavior(tokio::time::MissedTickBehavior::Delay);
    tokio::pin!(stop);
    loop {
        tokio::select! {
            _ = tick.tick() => {}
            _ = &mut stop => break,
        }
        let Some(target) = plan::target(&config.stages, started.elapsed()) else {
            break;
        };
        let current = *allowed.borrow();
        // Neue Hörer kommen im eingestellten Tempo, damit der Lauf einem echten Anstieg gleicht; gehen dürfen alle sofort.
        credit =
            (credit + config.ramp_per_second).min(config.ramp_per_second.max(TICKS_PER_SECOND) * 2);
        let next = if target > current {
            let step = (credit / TICKS_PER_SECOND).min(target - current);
            credit -= step * TICKS_PER_SECOND;
            current + step
        } else {
            target
        };
        if next != current {
            allowed.send_replace(next);
        }
        if reported.elapsed() >= config.report_interval {
            reported = Instant::now();
            on_progress(&counters.summary(started.elapsed()), target);
        }
    }

    let mut summary = counters.summary(started.elapsed());
    // Alle Hörer gehen: Ohne Sender endet jeder, sobald er seine Verbindung geschlossen hat.
    allowed.send_replace(0);
    drop(allowed);
    for task in tasks {
        if timeout(Duration::from_secs(2), task).await.is_err() {
            break;
        }
    }
    // Wer beim Gehen zu lange ohne Ton war, steht erst jetzt in der Zählung.
    summary.lost = counters.lost.load(Ordering::SeqCst);
    Ok(summary)
}

/// Wartet, bis der Hörer mit dieser Nummer nicht mehr gebraucht wird.
async fn unwanted(wanted: &mut watch::Receiver<u32>, index: u32) {
    while *wanted.borrow() > index {
        if wanted.changed().await.is_err() {
            return;
        }
    }
}

enum Outcome {
    Interrupted,
    Failed,
}

async fn listener(
    index: u32,
    client: reqwest::Client,
    config: Arc<Config>,
    counters: Arc<Counters>,
    mut wanted: watch::Receiver<u32>,
) {
    let agent = format!("{} listener-{}", config.user_agent, index + 1);
    loop {
        while *wanted.borrow() <= index {
            if wanted.changed().await.is_err() {
                return;
            }
        }
        let mut hearing = Hearing::start();
        loop {
            let outcome = tokio::select! {
                outcome = attempt(index, &client, &config, &counters, &agent, &mut hearing) => Some(outcome),
                _ = unwanted(&mut wanted, index) => None,
            };
            let Some(outcome) = outcome else { break };
            if matches!(outcome, Outcome::Interrupted) {
                counters.interruptions.fetch_add(1, Ordering::SeqCst);
            }
            hearing.check_lost(&config, &counters);
            tokio::select! {
                _ = tokio::time::sleep(config.reconnect_delay) => {}
                _ = unwanted(&mut wanted, index) => break,
            }
        }
        hearing.check_lost(&config, &counters);
        if wanted.has_changed().is_err() {
            return;
        }
    }
}

/// Ein Verbindungsversuch: verbinden, Ton lesen, bis die Verbindung endet oder verstummt. Zeigt die Adresse auf eine
/// Liste (….m3u8), läuft stattdessen eine Sitzung über HLS.
async fn attempt(
    index: u32,
    client: &reqwest::Client,
    config: &Config,
    counters: &Counters,
    agent: &str,
    hearing: &mut Hearing,
) -> Outcome {
    if config.hls {
        return hls::watch(index, client, config, counters, agent, hearing).await;
    }
    let again = hearing.tried;
    hearing.tried = true;
    let (mut response, host) =
        match connect(client, config, counters, agent, config.url.clone()).await {
            Ok((response, url)) => (response, host_of(&url)),
            Err(reason) => {
                counters.failed(reason);
                return Outcome::Failed;
            }
        };
    counters.connections.fetch_add(1, Ordering::SeqCst);
    *counters
        .hosts
        .lock()
        .unwrap_or_else(|e| e.into_inner())
        .entry(host.clone())
        .or_insert(0) += 1;
    if again {
        counters.reconnects.fetch_add(1, Ordering::SeqCst);
    }
    if hearing
        .last_host
        .as_ref()
        .is_some_and(|previous| *previous != host)
    {
        counters.moves.fetch_add(1, Ordering::SeqCst);
    }
    hearing.last_host = Some(host);

    let _connected = Connected::new(counters);
    loop {
        match timeout(config.stall_timeout, response.chunk()).await {
            Ok(Ok(Some(block))) if !block.is_empty() => {
                counters
                    .bytes
                    .fetch_add(block.len() as u64, Ordering::SeqCst);
                hearing.received(counters);
            }
            Ok(Ok(Some(_))) => {}
            _ => break,
        }
    }
    // Die Stille beginnt mit dem letzten Tonblock, nicht erst mit dem Ende der Verbindung.
    if hearing.silent_since.is_none() {
        hearing.silent_since = Some(hearing.last_audio.unwrap_or_else(Instant::now));
    }
    Outcome::Interrupted
}

/// Ruft eine Adresse ab und folgt Weiterleitungen. Liefert die Antwort und die Adresse, unter der sie kam.
async fn connect(
    client: &reqwest::Client,
    config: &Config,
    counters: &Counters,
    agent: &str,
    start: reqwest::Url,
) -> Result<(reqwest::Response, reqwest::Url), String> {
    let mut url = start;
    for _ in 0..=config.max_redirects {
        let request = client.get(url.clone()).header(USER_AGENT, agent).send();
        let response = timeout(config.connect_timeout, request)
            .await
            .map_err(|_| {
                format!(
                    "{} antwortet nicht innerhalb von {} ms (LOADGEN_CONNECT_TIMEOUT_MS).",
                    host_of(&url),
                    config.connect_timeout.as_millis()
                )
            })?
            .map_err(|e| format!("{} ist nicht erreichbar ({}).", host_of(&url), brief(&e)))?;
        let status = response.status();
        if status.is_success() {
            return Ok((response, url));
        }
        if !status.is_redirection() {
            return Err(format!(
                "{} antwortet mit Status {}.",
                host_of(&url),
                status.as_u16()
            ));
        }
        let next = response
            .headers()
            .get(LOCATION)
            .and_then(|value| value.to_str().ok())
            .and_then(|location| url.join(location).ok())
            .filter(|next| matches!(next.scheme(), "http" | "https"));
        let Some(next) = next else {
            return Err(format!(
                "{} leitet mit Status {} weiter, nennt aber kein lesbares Ziel.",
                host_of(&url),
                status.as_u16()
            ));
        };
        counters.redirects.fetch_add(1, Ordering::SeqCst);
        url = next;
    }
    Err(format!(
        "Mehr als {} Weiterleitungen hintereinander (LOADGEN_MAX_REDIRECTS); zuletzt nach {}.",
        config.max_redirects,
        host_of(&url)
    ))
}

fn host_of(url: &reqwest::Url) -> String {
    let host = url.host_str().unwrap_or("unbekannt");
    match url.port() {
        Some(port) => format!("{host}:{port}"),
        None => host.to_owned(),
    }
}

/// Kurzer Grund eines Netzwerkfehlers, ohne die Adresse zu wiederholen.
fn brief(error: &reqwest::Error) -> &'static str {
    if error.is_timeout() {
        "Zeitüberschreitung"
    } else if error.is_connect() {
        "Verbindung abgelehnt oder Name unbekannt"
    } else {
        "Verbindung abgebrochen"
    }
}
