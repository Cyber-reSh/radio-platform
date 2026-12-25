//! Lastgenerator für die Abnahme der Edge-Server. Einstellungen kommen aus der Umgebung (LOADGEN_…), Zwischenstände
//! gehen auf die Fehlerausgabe, das Ergebnis als eine Zeile JSON auf die Standardausgabe.

use loadgen::config::Config;
use loadgen::run::{run, Summary};
use std::process::ExitCode;

#[tokio::main]
async fn main() -> ExitCode {
    let config = match Config::from_env() {
        Ok(config) => config,
        Err(error) => {
            eprintln!("Lastgenerator: {error}");
            return ExitCode::from(2);
        }
    };
    let max_lost = config.max_lost;
    eprintln!(
        "Lastgenerator: {} Stufen, höchstens {} Hörer, Ziel {}.",
        config.stages.len(),
        loadgen::plan::peak(&config.stages),
        config.url
    );
    let stop = async {
        let _ = tokio::signal::ctrl_c().await;
        eprintln!("Lastgenerator: Abbruch angefordert, der Lauf endet mit dem Stand bis hierher.");
    };
    let summary = match run(config, stop, progress).await {
        Ok(summary) => summary,
        Err(error) => {
            eprintln!("Lastgenerator: {error}");
            return ExitCode::from(2);
        }
    };
    match serde_json::to_string(&summary) {
        Ok(line) => println!("{line}"),
        Err(error) => {
            eprintln!("Lastgenerator: Das Ergebnis lässt sich nicht ausgeben ({error}).");
            return ExitCode::from(2);
        }
    }
    if summary.lost > max_lost {
        eprintln!(
            "Lastgenerator: {} Hörer waren länger als LOADGEN_LOST_AFTER_MS ohne Ton, erlaubt sind {} (LOADGEN_MAX_LOST). \
             Letzter Grund: {}",
            summary.lost,
            max_lost,
            summary.last_error.as_deref().unwrap_or("keiner gemeldet")
        );
        return ExitCode::from(1);
    }
    ExitCode::SUCCESS
}

fn progress(summary: &Summary, target: u32) {
    let hosts: Vec<String> = summary
        .hosts
        .iter()
        .map(|(host, count)| format!("{host} {count}"))
        .collect();
    eprintln!(
        "Stand nach {} s: {} von {} Hörern verbunden, Unterbrechungen {}, Umzüge {}, verloren {}, längste Pause {} ms; Verbindungen je Server: {}",
        summary.seconds,
        summary.listeners_at_end,
        target,
        summary.interruptions,
        summary.moves,
        summary.lost,
        summary.max_gap_ms,
        if hosts.is_empty() { "noch keine".to_owned() } else { hosts.join(", ") }
    );
}
