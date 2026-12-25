//! Misst in festem Abstand Bandbreite und Hörer und legt den letzten Stand für alle Abfragen bereit.

use crate::counters::{rate_bps, CounterSource, Counters};
use crate::listeners::ListenerSource;
use std::time::{Duration, Instant};
use tokio::sync::watch;
use tokio::time::MissedTickBehavior;

/// Ein Messwert des Knotens.
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct Sample {
    pub tx_bps: u64,
    pub rx_bps: u64,
    pub listeners: u32,
    /// Hörer je Mount, nach Namen geordnet.
    pub mounts: Vec<(String, u32)>,
}

/// Warum die Messung endete.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum Stop {
    /// Niemand wartet mehr auf Messwerte.
    Unused,
    /// Die Netzwerkkarte fehlt seit dieser Dauer.
    InterfaceGone(Duration),
}

/// Läuft, bis niemand mehr auf Messwerte wartet. Mit `gone_limit` endet die Messung auch, wenn die Netzwerkkarte so
/// lange am Stück fehlt: Teilt sich der Dienst das Netz mit einem anderen Container und startet der neu, bleibt sonst
/// das alte, leere Netz stehen; nach einem Neustart misst der Dienst wieder am richtigen.
pub async fn run<C: CounterSource, L: ListenerSource>(
    mut counters: C,
    mut listeners: L,
    interval: Duration,
    gone_limit: Option<Duration>,
    samples: watch::Sender<Sample>,
) -> Stop {
    let mut ticker = tokio::time::interval(interval);
    ticker.set_missed_tick_behavior(MissedTickBehavior::Delay);
    let mut previous: Option<(Counters, Instant)> = None;
    let mut gone_since: Option<Instant> = None;
    loop {
        ticker.tick().await;
        if samples.is_closed() {
            return Stop::Unused;
        }
        let now = Instant::now();
        let current = counters.read();
        match current {
            Some(_) => gone_since = None,
            None => {
                let gone = now.duration_since(*gone_since.get_or_insert(now));
                if gone_limit.is_some_and(|limit| gone >= limit) {
                    return Stop::InterfaceGone(gone);
                }
            }
        }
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
        let total = listeners.listeners().await;
        samples.send_replace(Sample {
            tx_bps,
            rx_bps,
            listeners: total,
            mounts: listeners.mounts(),
        });
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::sync::atomic::{AtomicU32, Ordering};
    use std::sync::Arc;

    struct Fixed;
    impl ListenerSource for Fixed {
        async fn listeners(&mut self) -> u32 {
            3
        }
    }

    /// Liefert Zähler nach einem Muster: `true` heißt lesbar, das Muster wiederholt sich.
    struct Pattern {
        pattern: Vec<bool>,
        reads: Arc<AtomicU32>,
    }
    impl CounterSource for Pattern {
        fn read(&mut self) -> Option<Counters> {
            let n = self.reads.fetch_add(1, Ordering::SeqCst) as usize;
            self.pattern[n % self.pattern.len()].then_some(Counters {
                rx_bytes: 0,
                tx_bytes: 0,
            })
        }
    }

    fn source(pattern: &[bool]) -> (Pattern, Arc<AtomicU32>) {
        let reads = Arc::new(AtomicU32::new(0));
        (
            Pattern {
                pattern: pattern.to_vec(),
                reads: Arc::clone(&reads),
            },
            reads,
        )
    }

    const TICK: Duration = Duration::from_millis(5);

    #[tokio::test]
    async fn stops_when_the_interface_stays_gone() {
        let (counters, _) = source(&[false]);
        let (sender, _receiver) = watch::channel(Sample::default());
        let limit = Duration::from_millis(60);
        let started = Instant::now();
        let stop = tokio::time::timeout(
            Duration::from_secs(10),
            run(counters, Fixed, TICK, Some(limit), sender),
        )
        .await
        .expect("die Messung endet, wenn die Karte fehlt");
        match stop {
            Stop::InterfaceGone(gone) => assert!(gone >= limit, "{gone:?}"),
            Stop::Unused => panic!("die Karte fehlte, das Ende muss das sagen"),
        }
        assert!(started.elapsed() >= limit);
    }

    #[tokio::test]
    async fn a_returning_interface_starts_the_wait_again() {
        // Zwei Lesungen fehlt die Karte, dann ist sie wieder da: nie länger weg als die Frist.
        let (counters, reads) = source(&[false, false, true]);
        let (sender, receiver) = watch::channel(Sample::default());
        let task = tokio::spawn(run(
            counters,
            Fixed,
            TICK,
            Some(Duration::from_millis(400)),
            sender,
        ));
        tokio::time::sleep(Duration::from_millis(900)).await;
        assert!(!task.is_finished(), "die Karte kam immer wieder zurück");
        assert!(reads.load(Ordering::SeqCst) > 20);
        drop(receiver);
        let stop = tokio::time::timeout(Duration::from_secs(10), task)
            .await
            .expect("endet ohne Abnehmer")
            .unwrap();
        assert_eq!(stop, Stop::Unused);
    }

    #[tokio::test]
    async fn without_a_limit_a_missing_interface_only_counts_as_zero() {
        let (counters, _) = source(&[false]);
        let (sender, mut receiver) = watch::channel(Sample::default());
        let task = tokio::spawn(run(counters, Fixed, TICK, None, sender));
        tokio::time::sleep(Duration::from_millis(150)).await;
        assert!(!task.is_finished());
        let sample = receiver.borrow_and_update().clone();
        assert_eq!((sample.tx_bps, sample.rx_bps, sample.listeners), (0, 0, 3));
        task.abort();
    }
}
