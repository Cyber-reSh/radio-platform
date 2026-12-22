//! Einstieg des standby-feeder. Er läuft im Icecast-Container neben Icecast; das Startskript des Abbilds
//! startet ihn und nach einem Absturz erneut.

use standby_feeder::config::Config;
use standby_feeder::supervisor::{SignalReloader, Supervisor};
use std::process::ExitCode;
use std::thread;
use std::time::Instant;
use tracing::info;

/// Exit-Code für ungültige Einstellungen; das Startskript versucht es damit nicht erneut.
const EXIT_CONFIG: u8 = 64;

fn main() -> ExitCode {
    if std::env::args().nth(1).as_deref() == Some("--version") {
        println!("standby-feeder {}", env!("CARGO_PKG_VERSION"));
        return ExitCode::SUCCESS;
    }
    tracing_subscriber::fmt().with_target(false).init();
    let config = match Config::from_env() {
        Ok(config) => config,
        Err(e) => {
            eprintln!("standby-feeder startet nicht: {e}");
            return ExitCode::from(EXIT_CONFIG);
        }
    };
    info!(
        "standby-feeder läuft: Verzeichnis {}, Icecast {}, Abgleich alle {} s, Abfrage der wartenden Hörer alle {} s.",
        config.manifest.display(),
        config.icecast_addr,
        config.scan_interval.as_secs_f32(),
        config.hold_check.as_secs_f32()
    );
    let reloader = SignalReloader {
        pidfile: config.pidfile.clone(),
        process_name: config.process_name.clone(),
    };
    let (scan_interval, tick) = (config.scan_interval, config.tick);
    let mut supervisor = Supervisor::new(config, reloader);
    let mut next_scan = Instant::now();
    loop {
        let now = Instant::now();
        if now >= next_scan {
            supervisor.scan(now);
            next_scan = now + scan_interval;
        }
        supervisor.pump(Instant::now());
        thread::sleep(tick);
    }
}
