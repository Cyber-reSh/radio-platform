//! Einstieg des encoder-agent. `--healthcheck` fragt den eigenen `/healthz` ab (für den HEALTHCHECK im Abbild).

use control_client::{CachedFile, ControlClient};
use encoder_agent::agent::Agent;
use encoder_agent::config::{Config, DEFAULT_LISTEN};
use encoder_agent::runner::LiquidsoapRunner;
use encoder_agent::standby::{Keeper, LiquidsoapSilence};
use encoder_agent::status::{router, SharedStatus, SoundControl};
use encoder_agent::sync::{Outcome, Syncer};
use std::io::{Read, Write};
use std::net::{SocketAddr, TcpStream};
use std::process::ExitCode;
use std::sync::{Arc, Mutex, RwLock, TryLockError};
use std::time::{Duration, Instant};
use tracing::{error, info};

const SUPERVISE_EVERY: Duration = Duration::from_secs(1);

fn main() -> ExitCode {
    match std::env::args().nth(1).as_deref() {
        Some("--healthcheck") => return healthcheck(),
        Some("--version") => {
            println!("encoder-agent {}", env!("CARGO_PKG_VERSION"));
            return ExitCode::SUCCESS;
        }
        _ => {}
    }
    tracing_subscriber::fmt().with_target(false).init();
    let config = match Config::from_env() {
        Ok(config) => config,
        Err(e) => {
            eprintln!("encoder-agent startet nicht: {e}");
            return ExitCode::from(64);
        }
    };
    let runtime = match tokio::runtime::Builder::new_multi_thread()
        .enable_all()
        .build()
    {
        Ok(runtime) => runtime,
        Err(e) => {
            eprintln!("encoder-agent startet nicht: Laufzeit ließ sich nicht anlegen ({e}).");
            return ExitCode::from(70);
        }
    };
    runtime.block_on(run(config))
}

async fn run(config: Config) -> ExitCode {
    if let Err(e) = std::fs::create_dir_all(&config.script_dir) {
        error!(
            "AGENT_SCRIPT_DIR {} lässt sich nicht anlegen: {e}",
            config.script_dir.display()
        );
        return ExitCode::from(73);
    }
    let client = match ControlClient::new(
        config.control_url.clone(),
        config.control_token.clone(),
        config.control_timeout,
    ) {
        Ok(client) => client,
        Err(e) => {
            error!("Zugang zu control lässt sich nicht einrichten: {e}");
            return ExitCode::from(70);
        }
    };
    let runner = LiquidsoapRunner {
        bin: config.liquidsoap_bin.clone(),
        events_url: config.events_url.clone(),
        stop_timeout: config.stop_timeout,
        socket_timeout: config.socket_timeout,
    };
    let agent = Arc::new(Mutex::new(
        Agent::new(
            runner,
            config.script_dir.clone(),
            config.restart_backoff_max,
        )
        .with_rollback(
            config.proven_after,
            config.rollback_attempts,
            config.proven_path.clone(),
        ),
    ));
    let status: SharedStatus = Arc::new(RwLock::new(Vec::new()));
    let standby = Arc::new(Mutex::new(Keeper::new(
        LiquidsoapSilence {
            bin: config.liquidsoap_bin.clone(),
            timeout: config.standby_timeout,
        },
        config.standby_dir.clone(),
        config.standby_retry,
    )));

    let listener = match tokio::net::TcpListener::bind(config.listen).await {
        Ok(listener) => listener,
        Err(e) => {
            error!(
                "AGENT_LISTEN {} ist nicht nutzbar: {e}. Wähle einen freien Port.",
                config.listen
            );
            return ExitCode::from(73);
        }
    };
    let sound: Arc<dyn SoundControl> = agent.clone();
    let app = router(status.clone(), sound, &config.control_token);
    tokio::spawn(async move {
        if let Err(e) = axum::serve(listener, app).await {
            error!("Statusseite beendet: {e}");
        }
    });
    info!(
        "encoder-agent läuft: control {}, Abgleich alle {} s, Status auf {}.",
        config.control_url,
        config.sync_interval.as_secs(),
        config.listen
    );

    let mut syncer = Syncer::new(client, CachedFile::new(config.cache_path.clone()));
    let mut sync_tick = tokio::time::interval(config.sync_interval);
    let mut supervise_tick = tokio::time::interval(SUPERVISE_EVERY);
    let shutdown = shutdown_signal();
    tokio::pin!(shutdown);

    loop {
        tokio::select! {
            _ = sync_tick.tick() => {
                let scripts = match syncer.next().await {
                    Outcome::Fresh(scripts) | Outcome::FromCache(scripts) => Some(scripts),
                    Outcome::Unchanged => None,
                };
                if let Some(scripts) = scripts {
                    let agent = agent.clone();
                    let _ = tokio::task::spawn_blocking(move || lock(&agent).reconcile(scripts, Instant::now())).await;
                }
                // Stille für die Überbrückung, bei jedem Abgleich und auch ohne Antwort von control: So bekommt ein
                // fehlgeschlagenes Format nach seiner Pause den nächsten Versuch. Ohne zu warten, denn Liquidsoap
                // schreibt die Stille in Echtzeit und die Aufsicht der Sender läuft weiter. Ist ein Durchgang noch
                // unterwegs, übernimmt der nächste Abgleich.
                if let Some(plan) = syncer.standby().cloned() {
                    let standby = standby.clone();
                    tokio::task::spawn_blocking(move || match standby.try_lock() {
                        Ok(mut keeper) => keeper.apply(&plan, Instant::now()),
                        Err(TryLockError::Poisoned(poisoned)) => poisoned.into_inner().apply(&plan, Instant::now()),
                        Err(TryLockError::WouldBlock) => {}
                    });
                }
            }
            _ = supervise_tick.tick() => {
                let agent = agent.clone();
                let _ = tokio::task::spawn_blocking(move || lock(&agent).supervise(Instant::now())).await;
            }
            _ = &mut shutdown => {
                info!("Beenden angefordert; alle Liquidsoap-Prozesse werden gestoppt.");
                let agent = agent.clone();
                let _ = tokio::task::spawn_blocking(move || lock(&agent).stop_all()).await;
                return ExitCode::SUCCESS;
            }
        }
        let snapshot = lock(&agent).status();
        if let Ok(mut current) = status.write() {
            *current = snapshot;
        }
    }
}

fn lock<T>(mutex: &Mutex<T>) -> std::sync::MutexGuard<'_, T> {
    mutex
        .lock()
        .unwrap_or_else(|poisoned| poisoned.into_inner())
}

async fn shutdown_signal() {
    #[cfg(unix)]
    {
        use tokio::signal::unix::{signal, SignalKind};
        match signal(SignalKind::terminate()) {
            Ok(mut term) => {
                tokio::select! {
                    _ = term.recv() => {}
                    _ = tokio::signal::ctrl_c() => {}
                }
            }
            Err(_) => {
                let _ = tokio::signal::ctrl_c().await;
            }
        }
    }
    #[cfg(not(unix))]
    {
        let _ = tokio::signal::ctrl_c().await;
    }
}

fn healthcheck() -> ExitCode {
    let listen = std::env::var("AGENT_LISTEN").unwrap_or_else(|_| DEFAULT_LISTEN.into());
    let Ok(addr) = listen.parse::<SocketAddr>() else {
        eprintln!("AGENT_LISTEN „{listen}“ ist keine Adresse mit Port.");
        return ExitCode::FAILURE;
    };
    let target = SocketAddr::from(([127, 0, 0, 1], addr.port()));
    let result = (|| -> std::io::Result<String> {
        let mut stream = TcpStream::connect_timeout(&target, Duration::from_secs(3))?;
        stream.set_read_timeout(Some(Duration::from_secs(3)))?;
        stream.write_all(b"GET /healthz HTTP/1.0\r\nHost: localhost\r\n\r\n")?;
        let mut response = String::new();
        stream.read_to_string(&mut response)?;
        Ok(response)
    })();
    match result {
        Ok(response)
            if response.starts_with("HTTP/1.1 200") || response.starts_with("HTTP/1.0 200") =>
        {
            ExitCode::SUCCESS
        }
        Ok(response) => {
            eprintln!(
                "encoder-agent antwortet unerwartet: {}",
                response.lines().next().unwrap_or("")
            );
            ExitCode::FAILURE
        }
        Err(e) => {
            eprintln!(
                "encoder-agent ist auf Port {} nicht erreichbar: {e}",
                addr.port()
            );
            ExitCode::FAILURE
        }
    }
}
