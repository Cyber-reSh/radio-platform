//! Einstieg des nss. `--healthcheck` prüft, ob der eigene gRPC-Port Verbindungen annimmt.

use nss::config::{Config, DEFAULT_LISTEN};
use nss::counters::ProcNetDev;
use nss::listeners::IcecastStatus;
use nss::sampler::{self, Sample};
use nss::service::{serve, StatsService};
use std::net::{SocketAddr, TcpStream};
use std::process::ExitCode;
use std::time::Duration;
use tokio::sync::watch;
use tracing::{error, info};

fn main() -> ExitCode {
    match std::env::args().nth(1).as_deref() {
        Some("--healthcheck") => return healthcheck(),
        Some("--version") => {
            println!("nss {}", env!("CARGO_PKG_VERSION"));
            return ExitCode::SUCCESS;
        }
        _ => {}
    }
    tracing_subscriber::fmt().with_target(false).init();
    let config = match Config::from_env() {
        Ok(config) => config,
        Err(e) => {
            eprintln!("nss startet nicht: {e}");
            return ExitCode::from(64);
        }
    };
    match tokio::runtime::Builder::new_multi_thread()
        .worker_threads(2)
        .enable_all()
        .build()
    {
        Ok(runtime) => runtime.block_on(run(config)),
        Err(e) => {
            eprintln!("nss startet nicht: Laufzeit ließ sich nicht anlegen ({e}).");
            ExitCode::from(70)
        }
    }
}

async fn run(config: Config) -> ExitCode {
    let icecast = match IcecastStatus::new(config.icecast_status_url.clone(), config.http_timeout) {
        Ok(icecast) => icecast,
        Err(e) => {
            error!("Abfrage von Icecast lässt sich nicht einrichten: {e}");
            return ExitCode::from(70);
        }
    };
    let listener = match tokio::net::TcpListener::bind(config.listen).await {
        Ok(listener) => listener,
        Err(e) => {
            error!(
                "Port {} lässt sich nicht öffnen ({e}). Prüfe NSS_LISTEN und ob dort schon ein Dienst läuft.",
                config.listen
            );
            return ExitCode::from(70);
        }
    };
    let (sender, receiver) = watch::channel(Sample::default());
    let counters = ProcNetDev::new(config.proc_net_dev.clone(), config.interface.clone());
    let sampling = tokio::spawn(sampler::run(counters, icecast, config.interval, sender));
    info!(
        "nss misst {} alle {} ms und antwortet auf {}.",
        config.interface,
        config.interval.as_millis(),
        config.listen
    );
    let result = serve(
        listener,
        StatsService::new(receiver, config.token.clone()),
        shutdown_signal(),
    )
    .await;
    sampling.abort();
    match result {
        Ok(()) => ExitCode::SUCCESS,
        Err(e) => {
            error!("gRPC-Dienst ist beendet: {e}");
            ExitCode::from(70)
        }
    }
}

async fn shutdown_signal() {
    #[cfg(unix)]
    {
        use tokio::signal::unix::{signal, SignalKind};
        if let Ok(mut term) = signal(SignalKind::terminate()) {
            tokio::select! {
                _ = term.recv() => {}
                _ = tokio::signal::ctrl_c() => {}
            }
            return;
        }
    }
    let _ = tokio::signal::ctrl_c().await;
}

fn healthcheck() -> ExitCode {
    let listen = std::env::var("NSS_LISTEN").unwrap_or_else(|_| DEFAULT_LISTEN.into());
    let Ok(addr) = listen.trim().parse::<SocketAddr>() else {
        eprintln!("NSS_LISTEN „{listen}“ ist nicht Adresse und Port.");
        return ExitCode::FAILURE;
    };
    let target = if addr.ip().is_unspecified() {
        SocketAddr::from(([127, 0, 0, 1], addr.port()))
    } else {
        addr
    };
    match TcpStream::connect_timeout(&target, Duration::from_secs(3)) {
        Ok(_) => ExitCode::SUCCESS,
        Err(e) => {
            eprintln!("nss ist unter {target} nicht erreichbar: {e}");
            ExitCode::FAILURE
        }
    }
}
