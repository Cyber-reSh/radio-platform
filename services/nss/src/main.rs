//! Einstieg des nss. `--healthcheck` prüft, ob der eigene gRPC-Port Verbindungen annimmt; `--query [http://host:port]`
//! holt einen Messwert, so wie eas ihn sieht (ohne Adresse vom eigenen Port, mit dem Kennwort aus NSS_TOKEN);
//! `--retire [http://host:port]` trennt alle Hörer des Servers, so wie eas es vor dem Entfernen verlangt.

use nss::config::{Config, DEFAULT_LISTEN};
use nss::counters::ProcNetDev;
use nss::listeners::{IcecastAdmin, IcecastStatus};
use nss::sampler::{self, Sample, Stop};
use nss::service::{serve, StatsService};
use std::net::{SocketAddr, TcpStream};
use std::process::ExitCode;
use std::time::Duration;
use tokio::sync::watch;
use tracing::{error, info};

fn main() -> ExitCode {
    match std::env::args().nth(1).as_deref() {
        Some("--healthcheck") => return healthcheck(),
        Some("--query") => return query(std::env::args().nth(2), false),
        Some("--retire") => return query(std::env::args().nth(2), true),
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
    let icecast = match IcecastStatus::new(config.icecast_status_url.clone(), config.http_timeout)
        .map(|status| status.with_max_mounts(config.max_mounts))
    {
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
    let mut sampling = tokio::spawn(sampler::run(
        counters,
        icecast,
        config.interval,
        config.interface_gone_exit,
        sender,
    ));
    info!(
        "nss misst {} alle {} ms und antwortet auf {}.",
        config.interface,
        config.interval.as_millis(),
        config.listen
    );
    let mut service = StatsService::new(receiver, config.token.clone());
    match &config.icecast_admin_password {
        Some(password) => match IcecastAdmin::new(
            config.icecast_status_url.clone(),
            config.icecast_admin_url.clone(),
            config.icecast_admin_user.clone(),
            password.clone(),
            config.http_timeout,
        ) {
            Ok(admin) => service = service.with_admin(admin),
            Err(e) => {
                error!("Zugang zur Verwaltung von Icecast lässt sich nicht einrichten: {e}");
                return ExitCode::from(70);
            }
        },
        None => info!(
            "NSS_ICECAST_ADMIN_PASSWORD fehlt: Vor dem Entfernen des Servers kann nss die Hörer nicht trennen; ihre letzte Verbindung fehlt dann in der Statistik."
        ),
    }
    let (stop_serving, stopped) = tokio::sync::oneshot::channel::<()>();
    let serving = serve(listener, service, async {
        tokio::select! {
            () = shutdown_signal() => {}
            _ = stopped => {}
        }
    });
    tokio::pin!(serving);
    let result = tokio::select! {
        result = &mut serving => result,
        stop = &mut sampling => {
            if let Ok(Stop::InterfaceGone(gone)) = stop {
                error!(
                    "Die Netzwerkkarte {} fehlt seit {} s in {}. nss endet, damit der Dienst neu startet und wieder am richtigen Netz misst. Bleibt es dabei, prüfe NSS_INTERFACE; NSS_INTERFACE_GONE_EXIT_SECONDS=0 schaltet das Beenden ab.",
                    config.interface,
                    gone.as_secs(),
                    config.proc_net_dev.display()
                );
                let _ = stop_serving.send(());
                let _ = serving.await;
                return ExitCode::from(75);
            }
            serving.await
        }
    };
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
    let target = match local_target() {
        Ok(target) => target,
        Err(e) => {
            eprintln!("{e}");
            return ExitCode::FAILURE;
        }
    };
    match TcpStream::connect_timeout(&target, Duration::from_secs(3)) {
        Ok(_) => ExitCode::SUCCESS,
        Err(e) => {
            eprintln!("nss ist unter {target} nicht erreichbar: {e}");
            ExitCode::FAILURE
        }
    }
}

/// Der eigene Port als Ziel für Abfragen von diesem Rechner aus.
fn local_target() -> Result<SocketAddr, String> {
    let listen = std::env::var("NSS_LISTEN").unwrap_or_else(|_| DEFAULT_LISTEN.into());
    let addr = listen
        .trim()
        .parse::<SocketAddr>()
        .map_err(|_| format!("NSS_LISTEN „{listen}“ ist nicht Adresse und Port."))?;
    Ok(if addr.ip().is_unspecified() {
        SocketAddr::from(([127, 0, 0, 1], addr.port()))
    } else {
        addr
    })
}

fn query(url: Option<String>, retire: bool) -> ExitCode {
    let url = match url {
        Some(url) => url,
        None => match local_target() {
            Ok(addr) => format!("http://{addr}"),
            Err(e) => {
                eprintln!("{e}");
                return ExitCode::from(64);
            }
        },
    };
    let token = std::env::var("NSS_TOKEN").ok().filter(|t| !t.is_empty());
    let timeout = match std::env::var("NSS_QUERY_TIMEOUT_MS") {
        Err(_) => Duration::from_millis(5_000),
        Ok(raw) => match raw.parse::<u64>() {
            Ok(ms) if (100..=120_000).contains(&ms) => Duration::from_millis(ms),
            _ => {
                eprintln!("NSS_QUERY_TIMEOUT_MS muss eine Zahl von Millisekunden zwischen 100 und 120000 sein, etwa 5000, ist aber „{raw}“.");
                return ExitCode::from(64);
            }
        },
    };
    let runtime = match tokio::runtime::Builder::new_current_thread()
        .enable_all()
        .build()
    {
        Ok(runtime) => runtime,
        Err(e) => {
            eprintln!("Die Abfrage startet nicht: Laufzeit ließ sich nicht anlegen ({e}).");
            return ExitCode::from(70);
        }
    };
    let outcome = if retire {
        runtime
            .block_on(nss::query::retire(&url, token.as_deref(), timeout))
            .map(nss::query::retired_line)
    } else {
        runtime
            .block_on(nss::query::query(&url, token.as_deref(), timeout))
            .map(|sample| nss::query::line(&sample))
    };
    match outcome {
        Ok(line) => {
            println!("{line}");
            ExitCode::SUCCESS
        }
        Err(e) => {
            eprintln!("{e}");
            ExitCode::FAILURE
        }
    }
}
