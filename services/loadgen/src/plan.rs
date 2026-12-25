//! Verlauf der Last: Stufen aus Hörerzahl und Dauer, eine nach der anderen.

use std::time::Duration;

/// Grenzen der Angabe LOADGEN_STAGES.
pub const MAX_STAGES: usize = 50;
pub const MAX_LISTENERS: u32 = 20_000;
pub const MAX_STAGE_SECONDS: u64 = 86_400;

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct Stage {
    pub listeners: u32,
    pub duration: Duration,
}

/// Liest Stufen der Form `Hörer:Sekunden`, durch Komma getrennt, etwa `20:30,300:60,20:60`.
pub fn parse(text: &str) -> Result<Vec<Stage>, String> {
    let explain = |problem: String| {
        format!(
            "LOADGEN_STAGES erwartet Stufen der Form Hörer:Sekunden, durch Komma getrennt, etwa 20:30,300:60,20:60 \
             (0 bis {MAX_LISTENERS} Hörer, 1 bis {MAX_STAGE_SECONDS} Sekunden, höchstens {MAX_STAGES} Stufen). {problem}"
        )
    };
    if text.trim().is_empty() {
        return Err(explain("Die Angabe ist leer.".to_owned()));
    }
    let mut stages = Vec::new();
    for part in text.split(',') {
        let part = part.trim();
        let stage = part.split_once(':').and_then(|(listeners, seconds)| {
            let listeners = listeners
                .trim()
                .parse::<u32>()
                .ok()
                .filter(|n| *n <= MAX_LISTENERS)?;
            let seconds = seconds
                .trim()
                .parse::<u64>()
                .ok()
                .filter(|n| (1..=MAX_STAGE_SECONDS).contains(n))?;
            Some(Stage {
                listeners,
                duration: Duration::from_secs(seconds),
            })
        });
        match stage {
            Some(stage) => stages.push(stage),
            None => {
                return Err(explain(format!(
                    "Die Stufe „{part}“ lässt sich so nicht lesen."
                )))
            }
        }
    }
    if stages.len() > MAX_STAGES {
        return Err(explain(format!("Angegeben sind {} Stufen.", stages.len())));
    }
    Ok(stages)
}

/// Hörerzahl, die zu diesem Zeitpunkt des Laufs gilt; `None` nach der letzten Stufe.
pub fn target(stages: &[Stage], elapsed: Duration) -> Option<u32> {
    let mut end = Duration::ZERO;
    for stage in stages {
        end += stage.duration;
        if elapsed < end {
            return Some(stage.listeners);
        }
    }
    None
}

/// Größte Hörerzahl des Laufs.
pub fn peak(stages: &[Stage]) -> u32 {
    stages
        .iter()
        .map(|stage| stage.listeners)
        .max()
        .unwrap_or(0)
}
