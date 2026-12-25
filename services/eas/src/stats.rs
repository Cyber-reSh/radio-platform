//! Messwerte der Edges. Jeder Edge liefert sie über seinen Messdienst (nss) als gRPC-Strom.

use crate::clock::Clock;
use nss_proto::node_stats_service_client::NodeStatsServiceClient;
use nss_proto::{LiveNodeStatsRequest, RetireRequest};
use std::collections::BTreeMap;
use std::sync::{Arc, Mutex};
use std::time::Duration;
use tokio::task::JoinHandle;
use tracing::{info, warn};

/// Längster Name eines Mounts und größte Zahl von Mounts, die eas von einem Edge annimmt; beides sind Grenzen des
/// Formats der Meldung an control, das dieselben Werte prüft.
const MOUNT_MAX_LENGTH: usize = 255;
const MOUNTS_MAX: usize = 5_000;

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct Sample {
    pub tx_bps: u64,
    pub rx_bps: u64,
    pub listeners: u32,
    /// Wann der Wert ankam (Unixzeit in Sekunden).
    pub at: u64,
}

pub trait StatsSource: Send + Sync {
    /// Genau diese Knoten werden ab jetzt gemessen.
    fn follow(&self, hostnames: &[String]);
    fn latest(&self, hostname: &str) -> Option<Sample>;
    /// Hörer je Mount aus der letzten Messung des Knotens; `None`, wenn der Knoten keine nennt.
    fn mounts(&self, _hostname: &str) -> Option<BTreeMap<String, u32>> {
        None
    }
    /// Bittet den Knoten, alle Hörer zu trennen, damit ihre Verbindungen im Zugriffsprotokoll stehen, bevor der
    /// Server verschwindet. Die Bitte läuft im Hintergrund; ihr Ausgang steht im Log.
    fn retire(&self, _hostname: &str) {}
}

/// Messwerte von Hand, für Tests: Ein gesetzter Wert gilt als gerade eben gemessen.
pub struct MemoryStats {
    clock: Arc<dyn Clock>,
    values: Mutex<BTreeMap<String, (u64, u64, u32)>>,
    mounts: Mutex<BTreeMap<String, BTreeMap<String, u32>>>,
    followed: Mutex<Vec<String>>,
    retired: Mutex<Vec<String>>,
}

impl MemoryStats {
    pub fn new(clock: Arc<dyn Clock>) -> Self {
        Self {
            clock,
            values: Mutex::new(BTreeMap::new()),
            mounts: Mutex::new(BTreeMap::new()),
            followed: Mutex::new(Vec::new()),
            retired: Mutex::new(Vec::new()),
        }
    }

    pub fn set(&self, hostname: &str, tx_bps: u64, rx_bps: u64, listeners: u32) {
        self.values
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .insert(hostname.to_owned(), (tx_bps, rx_bps, listeners));
    }

    /// Knoten, die ihre Hörer trennen sollten, in der Reihenfolge der Bitten.
    pub fn retired(&self) -> Vec<String> {
        self.retired
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .clone()
    }

    /// Der Knoten nennt diese Hörer je Mount.
    pub fn set_mounts(&self, hostname: &str, mounts: BTreeMap<String, u32>) {
        self.mounts
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .insert(hostname.to_owned(), mounts);
    }

    /// Der Knoten meldet nichts mehr.
    pub fn silence(&self, hostname: &str) {
        self.values
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .remove(hostname);
        self.mounts
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .remove(hostname);
    }

    pub fn followed(&self) -> Vec<String> {
        self.followed
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .clone()
    }
}

impl StatsSource for MemoryStats {
    fn follow(&self, hostnames: &[String]) {
        *self.followed.lock().unwrap_or_else(|e| e.into_inner()) = hostnames.to_vec();
    }

    fn latest(&self, hostname: &str) -> Option<Sample> {
        let values = self.values.lock().unwrap_or_else(|e| e.into_inner());
        values
            .get(hostname)
            .map(|&(tx_bps, rx_bps, listeners)| Sample {
                tx_bps,
                rx_bps,
                listeners,
                at: self.clock.now(),
            })
    }

    fn mounts(&self, hostname: &str) -> Option<BTreeMap<String, u32>> {
        self.mounts
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .get(hostname)
            .cloned()
    }

    fn retire(&self, hostname: &str) {
        self.retired
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .push(hostname.to_owned());
    }
}

#[derive(Debug, Clone)]
pub struct NssConfig {
    /// Adresse des Messdienstes; `{fqdn}` steht für den Namen des Edge, etwa `https://{fqdn}:443`.
    pub url_template: String,
    /// Domain der Edges.
    pub domain: String,
    /// Kennwort, das jeder Edge für seinen Messdienst bekommt (EAS_NSS_TOKEN).
    pub token: String,
    pub connect_timeout: Duration,
    /// So lange wartet eas auf die Antwort, wenn es einen Knoten bittet, seine Hörer zu trennen.
    pub request_timeout: Duration,
    /// Pause vor einer neuen Verbindung nach einem Abbruch (EAS_NSS_RECONNECT_SECONDS).
    pub reconnect_delay: Duration,
}

impl NssConfig {
    /// Adresse des Messdienstes auf diesem Knoten.
    fn url_for(&self, hostname: &str) -> String {
        self.url_template
            .replace("{fqdn}", &format!("{hostname}.{}", self.domain))
    }
}

#[derive(Default)]
struct Inner {
    tasks: BTreeMap<String, JoinHandle<()>>,
    samples: BTreeMap<String, Sample>,
    /// Hörer je Mount aus der letzten Messung jedes Knotens.
    mounts: BTreeMap<String, BTreeMap<String, u32>>,
}

/// Hält je Knoten eine Verbindung zum Messdienst und merkt sich den letzten Wert.
pub struct NssStats {
    config: Arc<NssConfig>,
    clock: Arc<dyn Clock>,
    inner: Arc<Mutex<Inner>>,
}

impl NssStats {
    pub fn new(config: NssConfig, clock: Arc<dyn Clock>) -> Self {
        Self {
            config: Arc::new(config),
            clock,
            inner: Arc::new(Mutex::new(Inner::default())),
        }
    }
}

impl Drop for NssStats {
    fn drop(&mut self) {
        let inner = self.inner.lock().unwrap_or_else(|e| e.into_inner());
        for task in inner.tasks.values() {
            task.abort();
        }
    }
}

impl StatsSource for NssStats {
    fn follow(&self, hostnames: &[String]) {
        let mut inner = self.inner.lock().unwrap_or_else(|e| e.into_inner());
        let gone: Vec<String> = inner
            .tasks
            .keys()
            .filter(|known| !hostnames.contains(known))
            .cloned()
            .collect();
        for hostname in gone {
            if let Some(task) = inner.tasks.remove(&hostname) {
                task.abort();
            }
            inner.samples.remove(&hostname);
            inner.mounts.remove(&hostname);
        }
        for hostname in hostnames {
            if !inner.tasks.contains_key(hostname) {
                let task = tokio::spawn(measure(
                    hostname.clone(),
                    Arc::clone(&self.config),
                    Arc::clone(&self.clock),
                    Arc::clone(&self.inner),
                ));
                inner.tasks.insert(hostname.clone(), task);
            }
        }
    }

    fn latest(&self, hostname: &str) -> Option<Sample> {
        self.inner
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .samples
            .get(hostname)
            .copied()
    }

    fn mounts(&self, hostname: &str) -> Option<BTreeMap<String, u32>> {
        self.inner
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .mounts
            .get(hostname)
            .cloned()
    }

    fn retire(&self, hostname: &str) {
        let hostname = hostname.to_owned();
        let config = Arc::clone(&self.config);
        tokio::spawn(async move {
            let url = config.url_for(&hostname);
            let asked =
                tokio::time::timeout(config.request_timeout, ask_to_retire(&url, &config)).await;
            match asked {
                Ok(Ok((mounts, listeners))) => info!(
                    "{hostname}: Der Server hat vor dem Entfernen {listeners} Hörer auf {mounts} Mounts getrennt."
                ),
                Ok(Err(reason)) => warn!(
                    "{hostname}: Der Server hat seine Hörer vor dem Entfernen nicht getrennt ({reason}). Ihre letzte Verbindung fehlt in der Statistik."
                ),
                Err(_) => warn!(
                    "{hostname}: Der Messdienst unter {url} hat auf die Bitte, die Hörer zu trennen, nicht innerhalb von {} s geantwortet. Ihre letzte Verbindung fehlt in der Statistik.",
                    config.request_timeout.as_secs()
                ),
            }
        });
    }
}

async fn measure(
    hostname: String,
    config: Arc<NssConfig>,
    clock: Arc<dyn Clock>,
    inner: Arc<Mutex<Inner>>,
) {
    let url = config.url_for(&hostname);
    let mut silent = false;
    loop {
        let mut received = false;
        let outcome = read_stream(&url, &config, |tx_bps, rx_bps, listeners, mounts| {
            received = true;
            let sample = Sample {
                tx_bps,
                rx_bps,
                listeners,
                at: clock.now(),
            };
            let mut inner = inner.lock().unwrap_or_else(|e| e.into_inner());
            inner.samples.insert(hostname.clone(), sample);
            inner.mounts.insert(hostname.clone(), mounts);
        })
        .await;
        if received && silent {
            info!("{hostname}: Der Messdienst meldet wieder Werte.");
            silent = false;
        }
        if let Err(reason) = outcome {
            if !silent && !received {
                warn!("{hostname}: Der Messdienst unter {url} liefert keine Werte ({reason}). eas versucht es weiter.");
                silent = true;
            }
        }
        tokio::time::sleep(config.reconnect_delay).await;
    }
}

/// Baut die Verbindung zum Messdienst eines Knotens auf.
async fn connect(url: &str, config: &NssConfig) -> Result<tonic::transport::Channel, String> {
    let mut endpoint = tonic::transport::Endpoint::from_shared(url.to_owned())
        .map_err(|e| format!("die Adresse ist ungültig: {e}"))?
        .connect_timeout(config.connect_timeout)
        .http2_keep_alive_interval(Duration::from_secs(10))
        .keep_alive_timeout(Duration::from_secs(10))
        .keep_alive_while_idle(true);
    if url.starts_with("https://") {
        endpoint = endpoint
            .tls_config(tonic::transport::ClientTlsConfig::new().with_webpki_roots())
            .map_err(|e| format!("TLS lässt sich nicht einrichten: {e}"))?;
    }
    endpoint
        .connect()
        .await
        .map_err(|e| format!("keine Verbindung: {e}"))
}

/// Eine Anfrage mit dem Kennwort des Messdienstes.
fn signed<T>(message: T, config: &NssConfig) -> Result<tonic::Request<T>, String> {
    let mut request = tonic::Request::new(message);
    let authorization = format!("Bearer {}", config.token)
        .parse()
        .map_err(|_| "EAS_NSS_TOKEN enthält Zeichen, die eine Kopfzeile nicht trägt".to_owned())?;
    request
        .metadata_mut()
        .insert("authorization", authorization);
    Ok(request)
}

/// Bittet den Messdienst, alle Hörer zu trennen. Liefert die Zahl der Mounts und der getrennten Hörer.
async fn ask_to_retire(url: &str, config: &NssConfig) -> Result<(u32, u32), String> {
    let channel = connect(url, config).await?;
    let reply = NodeStatsServiceClient::new(channel)
        .retire(signed(RetireRequest {}, config)?)
        .await
        .map_err(|status| status.message().to_owned())?
        .into_inner();
    Ok((reply.mounts, reply.listeners))
}

async fn read_stream(
    url: &str,
    config: &NssConfig,
    mut on_sample: impl FnMut(u64, u64, u32, BTreeMap<String, u32>),
) -> Result<(), String> {
    let channel = connect(url, config).await?;
    let request = signed(LiveNodeStatsRequest {}, config)?;
    let mut stream = NodeStatsServiceClient::new(channel)
        .get_live_stats(request)
        .await
        .map_err(|status| status.message().to_owned())?
        .into_inner();
    while let Some(stats) = stream
        .message()
        .await
        .map_err(|status| status.message().to_owned())?
    {
        let bandwidth = stats.used_bandwidth.unwrap_or_default();
        // Die Namen kommen von außen: nur Pfade aus sichtbaren Zeichen, begrenzt in Länge und Zahl.
        let mounts = stats
            .mounts
            .into_iter()
            .filter(|m| {
                m.mount.starts_with('/')
                    && m.mount.len() <= MOUNT_MAX_LENGTH
                    && m.mount.chars().all(|c| c.is_ascii_graphic())
            })
            .take(MOUNTS_MAX)
            .map(|m| (m.mount, m.listeners))
            .collect();
        on_sample(bandwidth.tx_bps, bandwidth.rx_bps, stats.listeners, mounts);
    }
    Ok(())
}
