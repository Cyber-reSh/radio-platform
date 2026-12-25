//! Abstand zwischen Versuchen nach einem Fehler des Anbieters (EAS_RETRY_BACKOFF_SECONDS).

use std::time::Duration;

#[derive(Debug, Clone)]
pub struct RetryGate {
    backoff: Duration,
    blocked_until: Option<u64>,
}

impl RetryGate {
    pub fn new(backoff: Duration) -> Self {
        Self {
            backoff,
            blocked_until: None,
        }
    }

    /// Darf jetzt (Unixzeit in Sekunden) wieder ein Versuch laufen?
    pub fn open(&self, now: u64) -> bool {
        self.blocked_until.is_none_or(|until| now >= until)
    }

    /// Ein Versuch ist gescheitert: bis zum Ablauf des Abstands läuft kein weiterer.
    pub fn fail(&mut self, now: u64) {
        self.blocked_until = Some(now.saturating_add(self.backoff.as_secs()));
    }

    pub fn succeed(&mut self) {
        self.blocked_until = None;
    }

    /// Sekunden bis zum nächsten Versuch, für die Meldung an Betreiber.
    pub fn seconds_left(&self, now: u64) -> u64 {
        self.blocked_until
            .map_or(0, |until| until.saturating_sub(now))
    }
}
