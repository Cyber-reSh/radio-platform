//! Misst in festem Abstand Bandbreite und Hörer und legt den letzten Stand für alle Abfragen bereit.

use crate::counters::{rate_bps, CounterSource, Counters};
use crate::listeners::ListenerSource;
use std::time::{Duration, Instant};
use tokio::sync::watch;
use tokio::time::MissedTickBehavior;

/// Ein Messwert des Knotens.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct Sample {
    pub tx_bps: u64,
    pub rx_bps: u64,
    pub listeners: u32,
}

/// Läuft, bis niemand mehr auf Messwerte wartet.
pub async fn run<C: CounterSource, L: ListenerSource>(
    mut counters: C,
    mut listeners: L,
    interval: Duration,
    samples: watch::Sender<Sample>,
) {
    let mut ticker = tokio::time::interval(interval);
    ticker.set_missed_tick_behavior(MissedTickBehavior::Delay);
    let mut previous: Option<(Counters, Instant)> = None;
    loop {
        ticker.tick().await;
        if samples.is_closed() {
            return;
        }
        let now = Instant::now();
        let current = counters.read();
        let (tx_bps, rx_bps) = match (previous, current) {
            (Some((before, at)), Some(current)) => {
                let elapsed = now.duration_since(at);
                (
                    rate_bps(before.tx_bytes, current.tx_bytes, elapsed),
                    rate_bps(before.rx_bytes, current.rx_bytes, elapsed),
                )
            }
            _ => (0, 0),
        };
        previous = current.map(|counters| (counters, now));
        let listeners = listeners.listeners().await;
        samples.send_replace(Sample {
            tx_bps,
            rx_bps,
            listeners,
        });
    }
}
