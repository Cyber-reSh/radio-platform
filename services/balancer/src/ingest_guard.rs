//! Grenzen für die Zuspielung: wie viele Verbindungen gleichzeitig offen sein dürfen (gesamt und je Absender)
//! und wie lange ein Absender nach zu vielen Fehlversuchen gesperrt bleibt. Alle Werte kommen aus den Einstellungen.

use std::collections::HashMap;
use std::net::IpAddr;
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};
use tokio::sync::{OwnedSemaphorePermit, Semaphore};

#[derive(Clone, Debug)]
pub struct GuardSettings {
    /// Gleichzeitige Verbindungen am Gateway insgesamt.
    pub max_connections: usize,
    /// Gleichzeitige Verbindungen je Absender-Adresse.
    pub max_per_sender: usize,
    /// So viele Bits einer IPv6-Adresse nennen den Absender. Ein Anschluss bekommt meist ein ganzes /64.
    pub ipv6_prefix: u8,
    /// Fehlversuche je Absender im Zeitraum, ab denen gesperrt wird; 0 schaltet die Sperre ab.
    pub fail_limit: usize,
    /// Zeitraum, in dem Fehlversuche zählen.
    pub fail_window: Duration,
    /// So lange bleibt ein Absender gesperrt.
    pub block_duration: Duration,
}

impl Default for GuardSettings {
    fn default() -> Self {
        Self {
            max_connections: 200,
            max_per_sender: 10,
            ipv6_prefix: 64,
            fail_limit: 10,
            fail_window: Duration::from_secs(600),
            block_duration: Duration::from_secs(900),
        }
    }
}

#[derive(Debug, PartialEq, Eq)]
pub enum Denied {
    /// Das Gateway hat seine Grenze für gleichzeitige Verbindungen erreicht.
    Busy,
    /// Von dieser Adresse laufen schon zu viele Verbindungen.
    TooManyFromSender,
    /// Die Adresse ist nach Fehlversuchen gesperrt; so lange noch.
    Blocked(Duration),
}

#[derive(Default)]
struct State {
    total: usize,
    active: HashMap<IpAddr, usize>,
    fails: HashMap<IpAddr, Vec<Instant>>,
    blocked: HashMap<IpAddr, Instant>,
}

pub struct Guard {
    settings: GuardSettings,
    state: Mutex<State>,
    refusals: Arc<Semaphore>,
}

/// Belegt einen Platz, bis sie fällt.
pub struct Slot {
    guard: Arc<Guard>,
    sender: Option<IpAddr>,
}

impl Guard {
    pub fn new(settings: GuardSettings) -> Arc<Self> {
        Arc::new(Self {
            refusals: Arc::new(Semaphore::new(settings.max_connections)),
            settings,
            state: Mutex::new(State::default()),
        })
    }

    /// Erlaubnis, eine abgewiesene Verbindung noch kurz offen zu halten, damit ihre Meldung ankommt. Sie belegt
    /// keinen Platz mehr; damit eine Flut von Abweisungen nichts anhäuft, gibt es davon höchstens so viele wie Plätze.
    pub fn refusal_permit(&self) -> Option<OwnedSemaphorePermit> {
        self.refusals.clone().try_acquire_owned().ok()
    }

    /// Unter dieser Adresse zählt der Absender: IPv4 einzeln, IPv6 als Netz.
    fn sender_key(&self, sender: IpAddr) -> IpAddr {
        match sender.to_canonical() {
            IpAddr::V6(ip) => {
                let host_bits = 128 - u32::from(self.settings.ipv6_prefix.min(128));
                let mask = u128::MAX.checked_shl(host_bits).unwrap_or(0);
                IpAddr::V6((u128::from(ip) & mask).into())
            }
            v4 => v4,
        }
    }

    fn lock(&self) -> std::sync::MutexGuard<'_, State> {
        self.state.lock().unwrap_or_else(|e| e.into_inner())
    }

    /// Platz für die Verbindung, noch bevor der Absender bekannt ist (nur die Gesamtgrenze).
    pub fn enter(self: &Arc<Self>) -> Result<Slot, Denied> {
        let mut state = self.lock();
        if state.total >= self.settings.max_connections {
            return Err(Denied::Busy);
        }
        state.total += 1;
        Ok(Slot {
            guard: self.clone(),
            sender: None,
        })
    }

    /// Ordnet die Verbindung einem Absender zu und prüft Sperre und Grenze je Absender.
    pub fn identify(&self, slot: &mut Slot, sender: IpAddr, now: Instant) -> Result<(), Denied> {
        let sender = self.sender_key(sender);
        let mut state = self.lock();
        if let Some(until) = state.blocked.get(&sender).copied() {
            if until > now {
                return Err(Denied::Blocked(until - now));
            }
            state.blocked.remove(&sender);
        }
        let count = state.active.entry(sender).or_insert(0);
        if *count >= self.settings.max_per_sender {
            return Err(Denied::TooManyFromSender);
        }
        *count += 1;
        slot.sender = Some(sender);
        Ok(())
    }

    /// Merkt einen Fehlversuch; liefert `true`, wenn der Absender dadurch gesperrt wurde.
    pub fn record_failure(&self, sender: IpAddr, now: Instant) -> bool {
        if self.settings.fail_limit == 0 {
            return false;
        }
        let sender = self.sender_key(sender);
        let mut state = self.lock();
        let window = self.settings.fail_window;
        let list = state.fails.entry(sender).or_default();
        list.retain(|at| now.saturating_duration_since(*at) < window);
        list.push(now);
        if list.len() < self.settings.fail_limit {
            return false;
        }
        state.fails.remove(&sender);
        state
            .blocked
            .insert(sender, now + self.settings.block_duration);
        true
    }

    /// Wirft abgelaufene Sperren und Zähler weg, damit die Tabellen nicht wachsen.
    pub fn sweep(&self, now: Instant) {
        let window = self.settings.fail_window;
        let mut state = self.lock();
        state.blocked.retain(|_, until| *until > now);
        state.fails.retain(|_, list| {
            list.retain(|at| now.saturating_duration_since(*at) < window);
            !list.is_empty()
        });
    }
}

impl Drop for Slot {
    fn drop(&mut self) {
        let mut state = self.guard.lock();
        state.total = state.total.saturating_sub(1);
        if let Some(sender) = self.sender {
            if let Some(count) = state.active.get_mut(&sender) {
                *count = count.saturating_sub(1);
                if *count == 0 {
                    state.active.remove(&sender);
                }
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn ip(last: u8) -> IpAddr {
        IpAddr::from([192, 0, 2, last])
    }

    fn settings(max: usize, per: usize, limit: usize) -> GuardSettings {
        GuardSettings {
            max_connections: max,
            max_per_sender: per,
            ipv6_prefix: 64,
            fail_limit: limit,
            fail_window: Duration::from_secs(60),
            block_duration: Duration::from_secs(300),
        }
    }

    #[test]
    fn total_limit_frees_slot_on_drop() {
        let guard = Guard::new(settings(2, 5, 3));
        let a = guard.enter().unwrap();
        let _b = guard.enter().unwrap();
        assert_eq!(guard.enter().err(), Some(Denied::Busy));
        drop(a);
        assert!(guard.enter().is_ok());
    }

    #[test]
    fn per_sender_limit_is_independent_per_address() {
        let guard = Guard::new(settings(10, 2, 3));
        let now = Instant::now();
        let mut s1 = guard.enter().unwrap();
        let mut s2 = guard.enter().unwrap();
        let mut s3 = guard.enter().unwrap();
        let mut other = guard.enter().unwrap();
        guard.identify(&mut s1, ip(1), now).unwrap();
        guard.identify(&mut s2, ip(1), now).unwrap();
        assert_eq!(
            guard.identify(&mut s3, ip(1), now),
            Err(Denied::TooManyFromSender)
        );
        guard.identify(&mut other, ip(2), now).unwrap();
        drop(s1);
        guard.identify(&mut s3, ip(1), now).unwrap();
    }

    #[test]
    fn ipv6_counts_by_network_of_the_configured_size() {
        let now = Instant::now();
        let a: IpAddr = "2001:db8:0:7::1".parse().unwrap();
        let b: IpAddr = "2001:db8:0:7:ffff::9".parse().unwrap();
        let next: IpAddr = "2001:db8:0:8::1".parse().unwrap();
        // Größe des Netzes, dann ob die zweite Adresse und die aus dem Nachbarnetz noch Platz bekommen.
        for (prefix, second_fits, next_fits) in
            [(64, false, true), (128, true, true), (56, false, false)]
        {
            let guard = Guard::new(GuardSettings {
                ipv6_prefix: prefix,
                ..settings(10, 1, 3)
            });
            let mut slots: Vec<Slot> = (0..3).map(|_| guard.enter().unwrap()).collect();
            guard.identify(&mut slots[0], a, now).unwrap();
            assert_eq!(
                guard.identify(&mut slots[1], b, now).is_ok(),
                second_fits,
                "/{prefix}, gleiches Netz"
            );
            assert_eq!(
                guard.identify(&mut slots[2], next, now).is_ok(),
                next_fits,
                "/{prefix}, Nachbarnetz"
            );
        }
    }

    #[test]
    fn mapped_ipv4_is_the_same_sender_as_ipv4() {
        let guard = Guard::new(settings(10, 1, 3));
        let now = Instant::now();
        let mut first = guard.enter().unwrap();
        let mut second = guard.enter().unwrap();
        guard.identify(&mut first, ip(1), now).unwrap();
        let mapped: IpAddr = "::ffff:192.0.2.1".parse().unwrap();
        assert_eq!(
            guard.identify(&mut second, mapped, now),
            Err(Denied::TooManyFromSender)
        );
        // Andere IPv4-Adressen in derselben Schreibweise bleiben eigene Absender.
        let other: IpAddr = "::ffff:192.0.2.2".parse().unwrap();
        guard.identify(&mut second, other, now).unwrap();
    }

    #[test]
    fn a_blocked_ipv6_network_stays_blocked_from_every_address() {
        let guard = Guard::new(settings(10, 5, 1));
        let now = Instant::now();
        assert!(guard.record_failure("2001:db8:0:7::1".parse().unwrap(), now));
        let mut slot = guard.enter().unwrap();
        assert!(matches!(
            guard.identify(&mut slot, "2001:db8:0:7::2".parse().unwrap(), now),
            Err(Denied::Blocked(_))
        ));
    }

    #[test]
    fn failures_block_then_expire() {
        let guard = Guard::new(settings(10, 5, 3));
        let t0 = Instant::now();
        assert!(!guard.record_failure(ip(1), t0));
        assert!(!guard.record_failure(ip(1), t0));
        assert!(guard.record_failure(ip(1), t0));
        let mut slot = guard.enter().unwrap();
        match guard.identify(&mut slot, ip(1), t0 + Duration::from_secs(10)) {
            Err(Denied::Blocked(left)) => assert_eq!(left, Duration::from_secs(290)),
            other => panic!("{other:?}"),
        }
        // Andere Adresse bleibt frei, nach Ablauf auch die gesperrte.
        guard.identify(&mut slot, ip(2), t0).unwrap();
        let mut again = guard.enter().unwrap();
        guard
            .identify(&mut again, ip(1), t0 + Duration::from_secs(301))
            .unwrap();
    }

    #[test]
    fn old_failures_leave_the_window() {
        let guard = Guard::new(settings(10, 5, 3));
        let t0 = Instant::now();
        guard.record_failure(ip(1), t0);
        guard.record_failure(ip(1), t0);
        // Dritter Fehlversuch erst nach Ablauf des Zeitraums: zählt als erster.
        assert!(!guard.record_failure(ip(1), t0 + Duration::from_secs(61)));
    }

    #[test]
    fn limit_zero_never_blocks() {
        let guard = Guard::new(settings(10, 5, 0));
        let t0 = Instant::now();
        for _ in 0..50 {
            assert!(!guard.record_failure(ip(1), t0));
        }
        let mut slot = guard.enter().unwrap();
        assert!(guard.identify(&mut slot, ip(1), t0).is_ok());
    }

    #[test]
    fn sweep_drops_expired_entries() {
        let guard = Guard::new(settings(10, 5, 1));
        let t0 = Instant::now();
        assert!(guard.record_failure(ip(1), t0));
        guard.sweep(t0 + Duration::from_secs(301));
        let state = guard.lock();
        assert!(state.blocked.is_empty() && state.fails.is_empty());
    }
}
