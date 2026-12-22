//! Kurzzeitspeicher für Antworten von control auf den Adressen der Hörer (Titel und Pegel des Players).
//!
//! Jeder laufende Player fragt Titel und Pegel in kurzen Abständen ab. Der Verteiler beantwortet diese Abfragen aus
//! dem Speicher und fragt control je Adresse und Zuschnitt höchstens einmal je Frist, gleich wie viele Hörer fragen.
//! Die Frist nennt control in der Kopfzeile `X-Edge-Cache` seiner Antwort; sie bleibt so eine Einstellung der
//! Oberfläche. Antwortet control nicht, liefert der Verteiler den letzten Stand weiter, solange control das erlaubt.
//!
//! Ein langsames oder ausgefallenes control hält die Hörer nicht auf: Je Schlüssel wartet höchstens eine Abfrage auf
//! control, die anderen bekommen währenddessen den letzten Stand. Nach einer misslungenen Abfrage fragt der Verteiler
//! für die Frist der Fehlantworten nicht erneut.

use axum::body::Bytes;
use axum::http::HeaderValue;
use std::collections::HashMap;
use std::future::Future;
use std::sync::{Arc, Mutex, PoisonError, RwLock};
use std::time::{Duration, Instant};

/// Kopfzeile, in der control die Frist nennt, etwa `ttl-ms=5000, stale-ms=60000`. Sie geht nicht an den Hörer.
pub const POLICY_HEADER: &str = "x-edge-cache";

#[derive(Clone, Debug)]
pub struct EdgeSettings {
    /// Pfade, die der Verteiler bei control holt und zwischenspeichert (EDGE_CACHE_PATHS).
    pub paths: Vec<String>,
    /// Parameter der Abfrage, die zu control mitgehen und die Antwort unterscheiden (EDGE_CACHE_QUERY_PARAMS).
    pub query_params: Vec<String>,
    /// Längster Wert eines solchen Parameters (EDGE_CACHE_QUERY_VALUE_MAX).
    pub query_value_max: usize,
    /// So viele Antworten hält der Speicher höchstens; 0 schaltet ihn ab (EDGE_CACHE_MAX_ENTRIES).
    pub max_entries: usize,
    /// Obergrenze für die Frist aus control (EDGE_CACHE_MAX_TTL).
    pub max_ttl: Duration,
    /// Obergrenze dafür, wie lange der letzte Stand bei einem Ausfall von control weiter gilt (EDGE_CACHE_MAX_STALE).
    pub max_stale: Duration,
    /// So lange gilt eine Fehlantwort von control, etwa „Player gibt es nicht“, und so lange fragt der Verteiler
    /// nach einer misslungenen Abfrage nicht erneut (EDGE_CACHE_ERROR_TTL).
    pub error_ttl: Duration,
    /// Größere Antworten gehen ohne Zwischenspeicher durch (EDGE_CACHE_MAX_BODY_BYTES).
    pub max_body_bytes: usize,
}

/// Was der Hörer bekommt: Status, Inhalt und die beiden Kopfzeilen, die control dafür gesetzt hat.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Answer {
    pub status: u16,
    pub content_type: Option<HeaderValue>,
    pub cache_control: Option<HeaderValue>,
    pub body: Bytes,
}

/// Frist aus control: so lange gilt die Antwort, und so lange darf sie danach bei einem Ausfall weiter gelten.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub struct Policy {
    pub ttl: Duration,
    pub stale: Duration,
}

/// Antwort von control samt Frist; ohne Frist wird nichts gespeichert.
#[derive(Clone, Debug)]
pub struct Fetched {
    pub answer: Answer,
    pub policy: Option<Policy>,
}

/// Eine Abfrage, die über den Kurzzeitspeicher läuft.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct EdgeRequest {
    /// Adresse des Hörers, klein und ohne Port; control ordnet darüber den Sender zu.
    pub host: String,
    /// Schlüssel im Speicher: Adresse, Pfad und die mitgehenden Parameter.
    pub key: String,
    /// Pfad samt Abfrage bei control.
    pub upstream: String,
}

struct Stored {
    answer: Answer,
    fresh_until: Instant,
    stale_until: Instant,
}

/// Misslungene Abfrage bei control: Bis `until` fragt der Verteiler nicht erneut und antwortet mit `outcome`.
struct Failure {
    until: Instant,
    outcome: Result<Answer, String>,
}

#[derive(Default)]
struct Slot {
    /// Wer den Platz erneuert, hält diese Sperre. Die anderen bekommen den letzten Stand oder warten, wenn es
    /// keinen gibt, und lesen danach den frischen.
    flight: tokio::sync::Mutex<()>,
    stored: Mutex<Option<Stored>>,
    failure: Mutex<Option<Failure>>,
}

impl Slot {
    fn stored(&self) -> std::sync::MutexGuard<'_, Option<Stored>> {
        self.stored.lock().unwrap_or_else(PoisonError::into_inner)
    }

    fn failure(&self) -> std::sync::MutexGuard<'_, Option<Failure>> {
        self.failure.lock().unwrap_or_else(PoisonError::into_inner)
    }

    /// Ergebnis der letzten misslungenen Abfrage, solange ihre Frist läuft.
    fn failed(&self, now: Instant) -> Option<Result<Answer, String>> {
        self.failure()
            .as_ref()
            .filter(|failure| now < failure.until)
            .map(|failure| failure.outcome.clone())
    }

    fn usable(&self, now: Instant, with_stale: bool) -> bool {
        self.stored().as_ref().is_some_and(|stored| {
            now < if with_stale {
                stored.stale_until
            } else {
                stored.fresh_until
            }
        })
    }
}

pub struct EdgeCache {
    settings: EdgeSettings,
    slots: RwLock<HashMap<String, Arc<Slot>>>,
}

/// Liest die Frist aus der Kopfzeile von control. Ohne lesbare Frist über null gibt es keinen Zwischenspeicher.
pub fn parse_policy(value: &str) -> Option<Policy> {
    let mut ttl = None;
    let mut stale = 0;
    for part in value.split(',') {
        let (name, number) = part.trim().split_once('=')?;
        let number = number.trim().parse::<u64>().ok()?;
        match name.trim() {
            "ttl-ms" => ttl = Some(number),
            "stale-ms" => stale = number,
            _ => {}
        }
    }
    ttl.filter(|ms| *ms > 0).map(|ms| Policy {
        ttl: Duration::from_millis(ms),
        stale: Duration::from_millis(stale),
    })
}

impl EdgeCache {
    pub fn new(settings: EdgeSettings) -> Self {
        Self {
            settings,
            slots: RwLock::new(HashMap::new()),
        }
    }

    pub fn settings(&self) -> &EdgeSettings {
        &self.settings
    }

    /// Ordnet eine Anfrage dem Kurzzeitspeicher zu; `None`, wenn der Pfad nicht dazugehört. Von der Abfrage gehen
    /// nur die erlaubten Parameter mit, in fester Reihenfolge und mit unverdächtigen Werten: Beliebige Zusätze
    /// erzeugen so keine eigenen Einträge und erreichen control nicht.
    pub fn request(&self, host: &str, path: &str, raw_query: &str) -> Option<EdgeRequest> {
        if !self.settings.paths.iter().any(|p| p == path) {
            return None;
        }
        let host = crate::routing::normalize(host, "/").0;
        let safe = |value: &str| {
            !value.is_empty()
                && value.len() <= self.settings.query_value_max
                && value
                    .chars()
                    .all(|c| c.is_ascii_alphanumeric() || matches!(c, '-' | '.' | '_'))
        };
        let query: Vec<String> = self
            .settings
            .query_params
            .iter()
            .filter_map(|name| {
                raw_query
                    .split('&')
                    .filter_map(|pair| pair.split_once('='))
                    .find(|(key, _)| key == name)
                    .filter(|(_, value)| safe(value))
                    .map(|(key, value)| format!("{key}={value}"))
            })
            .collect();
        let upstream = if query.is_empty() {
            path.to_owned()
        } else {
            format!("{path}?{}", query.join("&"))
        };
        Some(EdgeRequest {
            key: format!("{host}{upstream}"),
            host,
            upstream,
        })
    }

    fn slots(&self) -> std::sync::RwLockReadGuard<'_, HashMap<String, Arc<Slot>>> {
        self.slots.read().unwrap_or_else(PoisonError::into_inner)
    }

    fn peek(&self, key: &str, now: Instant, with_stale: bool) -> Option<Answer> {
        let slot = self.slots().get(key)?.clone();
        let stored = slot.stored();
        let stored = stored.as_ref()?;
        let limit = if with_stale {
            stored.stale_until
        } else {
            stored.fresh_until
        };
        (now < limit).then(|| stored.answer.clone())
    }

    /// Gespeicherte Antwort, solange ihre Frist läuft.
    pub fn fresh_at(&self, key: &str, now: Instant) -> Option<Answer> {
        self.peek(key, now, false)
    }

    /// Letzter Stand für den Fall, dass control nicht antwortet.
    pub fn stale_at(&self, key: &str, now: Instant) -> Option<Answer> {
        self.peek(key, now, true)
    }

    /// Platz für einen Schlüssel. Ist der Speicher voll, weichen zuerst Einträge, deren letzter Stand abgelaufen ist,
    /// dann Einträge mit abgelaufener Frist. Bleibt er voll, gibt es für den neuen Schlüssel keinen Platz, und die
    /// Abfrage geht ohne Zwischenspeicher an control.
    fn slot(&self, key: &str, now: Instant) -> Option<Arc<Slot>> {
        if let Some(slot) = self.slots().get(key) {
            return Some(slot.clone());
        }
        let max = self.settings.max_entries;
        let mut slots = self.slots.write().unwrap_or_else(PoisonError::into_inner);
        if let Some(slot) = slots.get(key) {
            return Some(slot.clone());
        }
        for with_stale in [true, false] {
            if slots.len() >= max {
                slots.retain(|_, slot| Arc::strong_count(slot) > 1 || slot.usable(now, with_stale));
            }
        }
        if slots.len() >= max {
            return None;
        }
        let slot = Arc::new(Slot::default());
        slots.insert(key.to_owned(), slot.clone());
        Some(slot)
    }

    /// Frist, mit der eine Antwort gespeichert wird: aus control für gelungene Antworten, die Frist für Fehlantworten
    /// sonst; beide begrenzt durch die Einstellungen. `None`: nicht speichern.
    fn policy_for(&self, fetched: &Fetched) -> Option<Policy> {
        if fetched.answer.body.len() > self.settings.max_body_bytes {
            return None;
        }
        if (200..300).contains(&fetched.answer.status) {
            return fetched.policy.map(|policy| Policy {
                ttl: policy.ttl.min(self.settings.max_ttl),
                stale: policy.stale.min(self.settings.max_stale),
            });
        }
        (!self.settings.error_ttl.is_zero()).then_some(Policy {
            ttl: self.settings.error_ttl,
            stale: Duration::ZERO,
        })
    }

    /// Speichert eine Antwort von control zum Zeitpunkt `now`; ohne Frist verfällt der bisherige Stand.
    pub fn store_at(&self, key: &str, fetched: &Fetched, now: Instant) {
        let Some(slot) = self.slot(key, now) else {
            return;
        };
        *slot.stored() = self.policy_for(fetched).map(|policy| Stored {
            answer: fetched.answer.clone(),
            fresh_until: now + policy.ttl,
            stale_until: now + policy.ttl + policy.stale,
        });
    }

    /// Antwort aus dem Speicher oder von control. Fragen viele gleichzeitig nach demselben Schlüssel, holt genau
    /// eine Abfrage die Antwort; die anderen bekommen den letzten Stand oder warten darauf, wenn es keinen gibt.
    /// Antwortet control nicht oder mit einem Serverfehler, gilt der letzte Stand weiter, solange seine Frist dafür
    /// läuft, und control bleibt für die Frist der Fehlantworten ungefragt.
    pub async fn get_or_fetch<F, Fut>(&self, key: &str, fetch: F) -> Result<Answer, String>
    where
        F: FnOnce() -> Fut,
        Fut: Future<Output = Result<Fetched, String>>,
    {
        if let Some(answer) = self.fresh_at(key, Instant::now()) {
            return Ok(answer);
        }
        let slot = self.slot(key, Instant::now());
        let _flight = match &slot {
            Some(slot) => match slot.flight.try_lock() {
                Ok(flight) => Some(flight),
                Err(_) => {
                    // Eine andere Abfrage fragt control bereits: Mit einem letzten Stand wartet niemand darauf.
                    if let Some(answer) = self.stale_at(key, Instant::now()) {
                        return Ok(answer);
                    }
                    Some(slot.flight.lock().await)
                }
            },
            None => None,
        };
        let now = Instant::now();
        if let Some(answer) = self.fresh_at(key, now) {
            return Ok(answer);
        }
        if let Some(outcome) = slot.as_ref().and_then(|slot| slot.failed(now)) {
            return self.stale_at(key, now).map_or(outcome, Ok);
        }
        let result = fetch().await;
        let now = Instant::now();
        match result {
            Ok(fetched) if fetched.answer.status < 500 => {
                if let Some(slot) = &slot {
                    *slot.stored() = self.policy_for(&fetched).map(|policy| Stored {
                        answer: fetched.answer.clone(),
                        fresh_until: now + policy.ttl,
                        stale_until: now + policy.ttl + policy.stale,
                    });
                    *slot.failure() = None;
                }
                Ok(fetched.answer)
            }
            failed => {
                let outcome = failed.map(|fetched| fetched.answer);
                if let Some(slot) = slot.as_ref().filter(|_| !self.settings.error_ttl.is_zero()) {
                    *slot.failure() = Some(Failure {
                        until: now + self.settings.error_ttl,
                        outcome: outcome.clone(),
                    });
                }
                self.stale_at(key, now).map_or(outcome, Ok)
            }
        }
    }

    /// Zahl der belegten Plätze.
    pub fn len(&self) -> usize {
        self.slots().len()
    }

    pub fn is_empty(&self) -> bool {
        self.len() == 0
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::sync::atomic::{AtomicUsize, Ordering};

    fn settings() -> EdgeSettings {
        EdgeSettings {
            paths: vec![
                "/now-playing.json".into(),
                "/now-playing/levels.json".into(),
            ],
            query_params: vec!["player".into(), "format".into()],
            query_value_max: 36,
            max_entries: 3,
            max_ttl: Duration::from_secs(10),
            max_stale: Duration::from_secs(60),
            error_ttl: Duration::from_secs(2),
            max_body_bytes: 16,
        }
    }

    fn fetched(status: u16, body: &'static str, policy: Option<Policy>) -> Fetched {
        Fetched {
            answer: Answer {
                status,
                content_type: None,
                cache_control: None,
                body: Bytes::from_static(body.as_bytes()),
            },
            policy,
        }
    }

    fn policy(ttl_ms: u64, stale_ms: u64) -> Option<Policy> {
        Some(Policy {
            ttl: Duration::from_millis(ttl_ms),
            stale: Duration::from_millis(stale_ms),
        })
    }

    #[test]
    fn reads_the_period_from_control() {
        assert_eq!(
            parse_policy("ttl-ms=5000, stale-ms=60000"),
            policy(5000, 60000)
        );
        assert_eq!(parse_policy("ttl-ms=500"), policy(500, 0));
        assert_eq!(parse_policy("stale-ms=9,ttl-ms=1"), policy(1, 9));
        assert_eq!(parse_policy("ttl-ms=5000, neu=1"), policy(5000, 0));
        for unreadable in [
            "",
            "ttl-ms=0",
            "stale-ms=100",
            "ttl-ms=abc",
            "ttl-ms",
            "5000",
            "ttl-ms=-1",
        ] {
            assert_eq!(parse_policy(unreadable), None, "{unreadable}");
        }
    }

    #[test]
    fn only_listed_paths_and_parameters_take_part() {
        let cache = EdgeCache::new(settings());
        assert_eq!(cache.request("a.example", "/mp3", ""), None);
        assert_eq!(cache.request("a.example", "/now-playing.json/", ""), None);

        let plain = cache
            .request("A.Example:443", "/now-playing.json", "")
            .unwrap();
        assert_eq!(plain.host, "a.example");
        assert_eq!(plain.upstream, "/now-playing.json");
        assert_eq!(plain.key, "a.example/now-playing.json");

        // Reihenfolge und Zusätze der Abfrage ändern den Schlüssel nicht.
        let first = cache
            .request(
                "a.example",
                "/now-playing.json",
                "x=1&format=kurz&player=0190a0b0-0000-7000-8000-000000000000",
            )
            .unwrap();
        let second = cache
            .request(
                "a.example",
                "/now-playing.json",
                "player=0190a0b0-0000-7000-8000-000000000000&format=kurz&y=2&player=zweiter",
            )
            .unwrap();
        assert_eq!(
            first.upstream,
            "/now-playing.json?player=0190a0b0-0000-7000-8000-000000000000&format=kurz"
        );
        assert_eq!(first, second);

        // Zu lange Werte, leere Werte und Sonderzeichen gehen nicht mit.
        for query in [
            "player=0190a0b0-0000-7000-8000-0000000000001",
            "player=",
            "player",
            "player=%3Cscript%3E",
            "player=a/b",
            "player=a b",
        ] {
            assert_eq!(
                cache
                    .request("a.example", "/now-playing.json", query)
                    .unwrap()
                    .upstream,
                "/now-playing.json",
                "{query}"
            );
        }
    }

    #[test]
    fn an_answer_is_fresh_for_its_period_and_kept_for_the_outage_period() {
        let cache = EdgeCache::new(settings());
        let start = Instant::now();
        cache.store_at("k", &fetched(200, "eins", policy(500, 3000)), start);

        assert_eq!(
            cache
                .fresh_at("k", start + Duration::from_millis(499))
                .unwrap()
                .body,
            "eins"
        );
        assert_eq!(
            cache.fresh_at("k", start + Duration::from_millis(500)),
            None
        );
        assert_eq!(
            cache
                .stale_at("k", start + Duration::from_millis(3499))
                .unwrap()
                .body,
            "eins"
        );
        assert_eq!(
            cache.stale_at("k", start + Duration::from_millis(3500)),
            None
        );
        assert_eq!(cache.fresh_at("anders", start), None);
    }

    #[test]
    fn the_settings_limit_the_periods_from_control() {
        let cache = EdgeCache::new(settings());
        let start = Instant::now();
        cache.store_at(
            "k",
            &fetched(200, "eins", policy(3_600_000, 86_400_000)),
            start,
        );

        assert!(cache
            .fresh_at("k", start + Duration::from_millis(9_999))
            .is_some());
        assert_eq!(cache.fresh_at("k", start + Duration::from_secs(10)), None);
        assert!(cache
            .stale_at("k", start + Duration::from_millis(69_999))
            .is_some());
        assert_eq!(cache.stale_at("k", start + Duration::from_secs(70)), None);
    }

    #[test]
    fn error_answers_get_their_own_short_period_and_no_outage_period() {
        let cache = EdgeCache::new(settings());
        let start = Instant::now();
        cache.store_at("k", &fetched(404, "fehlt", policy(9000, 9000)), start);

        assert_eq!(
            cache
                .fresh_at("k", start + Duration::from_millis(1999))
                .unwrap()
                .status,
            404
        );
        assert_eq!(cache.fresh_at("k", start + Duration::from_secs(2)), None);
        assert_eq!(cache.stale_at("k", start + Duration::from_secs(2)), None);

        let mut off = settings();
        off.error_ttl = Duration::ZERO;
        let cache = EdgeCache::new(off);
        cache.store_at("k", &fetched(404, "fehlt", None), start);
        assert_eq!(cache.fresh_at("k", start), None);
    }

    #[test]
    fn answers_without_period_or_above_the_size_limit_are_not_kept() {
        let cache = EdgeCache::new(settings());
        let start = Instant::now();
        cache.store_at("k", &fetched(200, "eins", policy(500, 0)), start);
        cache.store_at("k", &fetched(200, "zwei", None), start);
        assert_eq!(
            cache.fresh_at("k", start),
            None,
            "ohne Frist verfällt der alte Stand"
        );

        cache.store_at(
            "gross",
            &fetched(200, "siebzehn Zeichen!", policy(500, 0)),
            start,
        );
        assert_eq!(cache.fresh_at("gross", start), None);
        cache.store_at(
            "passt",
            &fetched(200, "sechzehn Zeichen", policy(500, 0)),
            start,
        );
        assert!(cache.fresh_at("passt", start).is_some());
    }

    #[test]
    fn a_full_store_drops_expired_entries_before_it_refuses_new_ones() {
        let cache = EdgeCache::new(settings());
        let start = Instant::now();
        cache.store_at("alt", &fetched(200, "a", policy(100, 0)), start);
        cache.store_at(
            "abgelaufen-mit-rest",
            &fetched(200, "b", policy(100, 5000)),
            start,
        );
        cache.store_at("frisch", &fetched(200, "c", policy(10_000, 0)), start);
        assert_eq!(cache.len(), 3);

        // Voll: „alt“ ist ganz abgelaufen und weicht.
        let later = start + Duration::from_millis(200);
        cache.store_at("neu", &fetched(200, "d", policy(10_000, 0)), later);
        assert_eq!(cache.len(), 3);
        assert!(cache.fresh_at("neu", later).is_some());
        assert!(cache.stale_at("abgelaufen-mit-rest", later).is_some());

        // Wieder voll: Jetzt weicht der Eintrag, dessen Frist abgelaufen ist und der nur noch für Ausfälle gilt.
        cache.store_at("noch-einer", &fetched(200, "e", policy(10_000, 0)), later);
        assert_eq!(cache.len(), 3);
        assert_eq!(cache.stale_at("abgelaufen-mit-rest", later), None);

        // Alle drei frisch: Für einen weiteren Schlüssel gibt es keinen Platz, die frischen bleiben.
        cache.store_at("zu-viel", &fetched(200, "f", policy(10_000, 0)), later);
        assert_eq!(cache.fresh_at("zu-viel", later), None);
        for key in ["frisch", "neu", "noch-einer"] {
            assert!(cache.fresh_at(key, later).is_some(), "{key}");
        }
    }

    #[tokio::test]
    async fn simultaneous_requests_wait_for_one_fetch() {
        let cache = Arc::new(EdgeCache::new(settings()));
        let fetches = Arc::new(AtomicUsize::new(0));
        let mut tasks = Vec::new();
        for _ in 0..20 {
            let (cache, fetches) = (cache.clone(), fetches.clone());
            tasks.push(tokio::spawn(async move {
                cache
                    .get_or_fetch("k", || async {
                        fetches.fetch_add(1, Ordering::SeqCst);
                        tokio::time::sleep(Duration::from_millis(50)).await;
                        Ok(fetched(200, "eins", policy(5000, 0)))
                    })
                    .await
            }));
        }
        for task in tasks {
            assert_eq!(task.await.unwrap().unwrap().body, "eins");
        }
        assert_eq!(fetches.load(Ordering::SeqCst), 1);
    }

    #[tokio::test]
    async fn a_failing_control_gets_the_last_answer_or_the_problem() {
        // Ohne Frist für Fehler fragt jede Abfrage erneut; so zeigt sich jeder Schritt einzeln.
        let mut every_time = settings();
        every_time.error_ttl = Duration::ZERO;
        let cache = EdgeCache::new(every_time);
        let down = || async { Err::<Fetched, String>("control antwortet nicht".into()) };
        assert_eq!(
            cache.get_or_fetch("k", down).await,
            Err("control antwortet nicht".into())
        );

        cache
            .get_or_fetch("k", || async { Ok(fetched(200, "eins", policy(20, 5000))) })
            .await
            .unwrap();
        tokio::time::sleep(Duration::from_millis(40)).await;
        assert_eq!(cache.get_or_fetch("k", down).await.unwrap().body, "eins");
        // Ein Serverfehler zählt wie ein Ausfall und ersetzt den letzten Stand nicht.
        let broken = cache
            .get_or_fetch("k", || async { Ok(fetched(502, "kaputt", None)) })
            .await
            .unwrap();
        assert_eq!(broken.body, "eins");
        // Ohne letzten Stand geht der Serverfehler durch und bleibt ungespeichert.
        let calls = AtomicUsize::new(0);
        for _ in 0..2 {
            let answer = cache
                .get_or_fetch("ohne", || async {
                    calls.fetch_add(1, Ordering::SeqCst);
                    Ok(fetched(502, "kaputt", None))
                })
                .await
                .unwrap();
            assert_eq!(answer.status, 502);
        }
        assert_eq!(calls.load(Ordering::SeqCst), 2);
    }

    #[tokio::test]
    async fn after_a_failure_control_is_left_alone_for_the_error_period() {
        let mut short = settings();
        short.error_ttl = Duration::from_millis(80);
        let cache = EdgeCache::new(short);
        let calls = AtomicUsize::new(0);
        let down = || async {
            calls.fetch_add(1, Ordering::SeqCst);
            Err::<Fetched, String>("control antwortet nicht".into())
        };
        // Ohne letzten Stand gilt die Ursache für die Frist weiter.
        for _ in 0..3 {
            assert_eq!(
                cache.get_or_fetch("k", down).await,
                Err("control antwortet nicht".into())
            );
        }
        assert_eq!(calls.load(Ordering::SeqCst), 1);
        tokio::time::sleep(Duration::from_millis(100)).await;
        assert!(cache.get_or_fetch("k", down).await.is_err());
        assert_eq!(calls.load(Ordering::SeqCst), 2);

        // Mit letztem Stand gilt dieser weiter, ebenfalls ohne neue Abfrage; ein Serverfehler zählt genauso.
        cache
            .get_or_fetch("s", || async { Ok(fetched(200, "eins", policy(20, 5000))) })
            .await
            .unwrap();
        tokio::time::sleep(Duration::from_millis(40)).await;
        let broken = AtomicUsize::new(0);
        for _ in 0..3 {
            let answer = cache
                .get_or_fetch("s", || async {
                    broken.fetch_add(1, Ordering::SeqCst);
                    Ok(fetched(502, "kaputt", None))
                })
                .await
                .unwrap();
            assert_eq!(answer.body, "eins");
        }
        assert_eq!(broken.load(Ordering::SeqCst), 1);

        // Nach der Frist fragt der Verteiler wieder, und die neue Antwort gilt.
        tokio::time::sleep(Duration::from_millis(100)).await;
        let answer = cache
            .get_or_fetch("s", || async { Ok(fetched(200, "zwei", policy(5000, 0))) })
            .await
            .unwrap();
        assert_eq!(answer.body, "zwei");
    }

    #[tokio::test]
    async fn while_one_request_asks_control_the_others_get_the_last_answer() {
        let cache = Arc::new(EdgeCache::new(settings()));
        cache
            .get_or_fetch("k", || async { Ok(fetched(200, "eins", policy(20, 5000))) })
            .await
            .unwrap();
        tokio::time::sleep(Duration::from_millis(40)).await;

        // Die erste Abfrage nach der Frist hängt bei control, bis der Test sie freigibt.
        let (release, wait) = tokio::sync::oneshot::channel::<()>();
        let slow = {
            let cache = cache.clone();
            tokio::spawn(async move {
                cache
                    .get_or_fetch("k", || async move {
                        wait.await.ok();
                        Ok(fetched(200, "zwei", policy(5000, 0)))
                    })
                    .await
            })
        };
        tokio::time::sleep(Duration::from_millis(30)).await;

        let calls = AtomicUsize::new(0);
        let answer = tokio::time::timeout(
            Duration::from_millis(500),
            cache.get_or_fetch("k", || async {
                calls.fetch_add(1, Ordering::SeqCst);
                Ok(fetched(200, "drei", policy(5000, 0)))
            }),
        )
        .await
        .expect("wartet auf die hängende Abfrage")
        .unwrap();
        assert_eq!(answer.body, "eins");
        assert_eq!(calls.load(Ordering::SeqCst), 0);

        release.send(()).unwrap();
        assert_eq!(slow.await.unwrap().unwrap().body, "zwei");
        assert_eq!(
            cache.fresh_at("k", Instant::now()).map(|a| a.body),
            Some(Bytes::from_static(b"zwei"))
        );
    }

    #[tokio::test]
    async fn without_room_every_request_is_fetched() {
        let mut none = settings();
        none.max_entries = 0;
        let cache = EdgeCache::new(none);
        let calls = AtomicUsize::new(0);
        for _ in 0..3 {
            cache
                .get_or_fetch("k", || async {
                    calls.fetch_add(1, Ordering::SeqCst);
                    Ok(fetched(200, "eins", policy(5000, 0)))
                })
                .await
                .unwrap();
        }
        assert_eq!(calls.load(Ordering::SeqCst), 3);
        assert!(cache.is_empty());
    }
}
