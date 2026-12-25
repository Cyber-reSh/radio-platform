//! Bandbreite aus den Bytezählern der Netzwerkkarte: Aus zwei Ständen und der Zeit dazwischen wird eine Rate.

use std::path::PathBuf;
use std::time::Duration;
use tracing::warn;

/// Stand der Bytezähler einer Netzwerkkarte.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Counters {
    pub rx_bytes: u64,
    pub tx_bytes: u64,
}

/// Liest die Zähler der Karte `interface` aus dem Inhalt von `/proc/net/dev`.
pub fn parse_net_dev(content: &str, interface: &str) -> Option<Counters> {
    content.lines().find_map(|line| {
        let (name, values) = line.split_once(':')?;
        if name.trim() != interface {
            return None;
        }
        // Spalten nach dem Namen: acht für den Empfang, dann acht für das Senden; die erste ist jeweils die Bytezahl.
        let mut fields = values.split_whitespace();
        let rx_bytes = fields.next()?.parse().ok()?;
        let tx_bytes = fields.nth(7)?.parse().ok()?;
        Some(Counters { rx_bytes, tx_bytes })
    })
}

/// Rate in Bit je Sekunde zwischen zwei Zählerständen. Ein kleinerer neuer Stand heißt: Der Zähler ist übergelaufen
/// (32 Bit) oder die Karte hat neu gezählt; dann zählt, was seit dem Überlauf oder Neubeginn dazukam.
pub fn rate_bps(previous: u64, current: u64, elapsed: Duration) -> u64 {
    let nanos = elapsed.as_nanos();
    if nanos == 0 {
        return 0;
    }
    let bytes = if current >= previous {
        current - previous
    } else if previous <= u64::from(u32::MAX) {
        current + (u64::from(u32::MAX) - previous + 1)
    } else {
        current
    };
    let bits_per_second = u128::from(bytes) * 8 * 1_000_000_000 / nanos;
    u64::try_from(bits_per_second).unwrap_or(u64::MAX)
}

/// Quelle der Zählerstände; `None` heißt, die Karte ließ sich gerade nicht lesen.
pub trait CounterSource: Send + 'static {
    fn read(&mut self) -> Option<Counters>;
}

/// Liest die Zähler aus `/proc/net/dev`.
pub struct ProcNetDev {
    path: PathBuf,
    interface: String,
    failing: bool,
}

impl ProcNetDev {
    pub fn new(path: impl Into<PathBuf>, interface: impl Into<String>) -> Self {
        Self {
            path: path.into(),
            interface: interface.into(),
            failing: false,
        }
    }
}

impl CounterSource for ProcNetDev {
    fn read(&mut self) -> Option<Counters> {
        let counters = std::fs::read_to_string(&self.path)
            .ok()
            .and_then(|content| parse_net_dev(&content, &self.interface));
        if counters.is_none() && !self.failing {
            warn!(
                "Netzwerkkarte {} steht nicht in {}. Die Bandbreite zählt als 0, bis sie lesbar ist; prüfe NSS_INTERFACE.",
                self.interface,
                self.path.display()
            );
        }
        self.failing = counters.is_none();
        counters
    }
}
