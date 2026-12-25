//! Einstieg des balancer. `--healthcheck` fragt den eigenen `/healthz` auf dem ersten Listener ab.

use balancer::config::{Config, DEFAULT_LISTEN};
use balancer::http::{router, upstream_client, AppState};
use balancer::refresh::{Refresher, SharedTable};
use control_client::{CachedFile, ControlClient};
use std::io::{Read, Write};
use std::net::{SocketAddr, TcpStream};
use std::process::ExitCode;
use std::sync::{Arc, RwLock};
use std::time::Duration;
use tracing::{error, info};

fn main() -> ExitCode {
    match std::env::args().nth(1).as_deref() {
        Some("--healthcheck") => return healthcheck(),
        Some("--version") => {
            println!("balancer {}", env!("CARGO_PKG_VERSION"));
            return ExitCode::SUCCESS;
        }
        _ => {}
    }
    tracing_subscriber::fmt().with_target(false).init();
    let config = match Config::from_env() {
        Ok(config) => config,
        Err(e) => {
            eprintln!("balancer startet nicht: {e}");
            return ExitCode::from(64);
        }
    };
    match tokio::runtime::Builder::new_multi_thread()
        .enable_all()
        .build()
    {
        Ok(runtime) => runtime.block_on(run(config)),
        Err(e) => {
            eprintln!("balancer startet nicht: Laufzeit ließ sich nicht anlegen ({e}).");
            ExitCode::from(70)
        }
    }
}

async fn run(config: Config) -> ExitCode {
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
    let table: SharedTable = Arc::new(RwLock::new(None));
    let mut refresher = Refresher::new(
        client,
        CachedFile::new(config.cache_path.clone()),
        table.clone(),
    );
    refresher.refresh().await;

    let upstream = upstream_client(config.upstream_connect_timeout);
    let edge = Arc::new(balancer::edge::EdgeCache::new(config.edge.clone()));
    let edges = Arc::new(balancer::edge_pool::EdgePool::new(config.edges.clone()));
    let hls = Arc::new(config.hls.clone());
    if hls.key.is_some() {
        info!("HLS liefert der Verteiler aus {}.", hls.root.display());
    } else {
        info!("HLS bleibt aus: HLS_SIGNING_KEY ist leer. deploy.sh erzeugt den Schlüssel beim nächsten Ausrollen.");
    }
    if edges.enabled() {
        // Eigene Aufgabe: Ein langsames Consul hält weder Hörer noch die Tabelle aus control auf.
        let pool = edges.clone();
        let client = reqwest::Client::new();
        balancer::edge_pool::refresh(&pool, &client, std::time::Instant::now()).await;
        tokio::spawn(async move {
            let mut tick = tokio::time::interval(pool.settings().refresh);
            tick.set_missed_tick_behavior(tokio::time::MissedTickBehavior::Delay);
            tick.tick().await;
            loop {
                tick.tick().await;
                balancer::edge_pool::refresh(&pool, &client, std::time::Instant::now()).await;
            }
        });
        info!(
            "Edge-Server kommen aus Consul (Dienst {}), Abfrage alle {} Sekunden.",
            config.edges.service,
            config.edges.refresh.as_secs()
        );
    }
    for addr in &config.listen {
        let listener = match tokio::net::TcpListener::bind(addr).await {
            Ok(listener) => listener,
            Err(e) => {
                error!("BALANCER_LISTEN {addr} ist nicht nutzbar: {e}. Wähle einen freien Port.");
                return ExitCode::from(73);
            }
        };
        let app = router(AppState {
            port: addr.port(),
            table: table.clone(),
            client: upstream.clone(),
            control_url: config.control_url.clone(),
            proxy_origin: config.proxy_origin_url.clone(),
            cors_expose: config.cors_expose.clone(),
            trusted_proxies: std::sync::Arc::new(config.trusted_proxies.clone()),
            edge: edge.clone(),
            control_timeout: config.control_timeout,
            edges: edges.clone(),
            hls: hls.clone(),
        });
        tokio::spawn(async move {
            if let Err(e) = axum::serve(
                listener,
                app.into_make_service_with_connect_info::<SocketAddr>(),
            )
            .await
            {
                error!("Listener beendet: {e}");
            }
        });
    }
    if let Some(addr) = config.ingest_listen {
        match tokio::net::TcpListener::bind(addr).await {
            Ok(listener) => {
                tokio::spawn(balancer::ingest::serve(
                    listener,
                    table.clone(),
                    config.ingest.clone(),
                ));
            }
            Err(e) => {
                error!(
                    "INGEST_GATEWAY_LISTEN {addr} ist nicht nutzbar: {e}. Wähle einen freien Port."
                );
                return ExitCode::from(73);
            }
        }
    }
    info!(
        "balancer läuft auf {:?}, Plattform-Host {}.",
        config.listen, config.platform_host
    );

    let mut tick = tokio::time::interval(config.refresh_interval);
    tick.tick().await;
    loop {
        tokio::select! {
            _ = tick.tick() => { refresher.refresh().await; }
            _ = shutdown_signal() => {
                info!("Beenden angefordert.");
                return ExitCode::SUCCESS;
            }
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
    let listen = std::env::var("BALANCER_LISTEN").unwrap_or_else(|_| DEFAULT_LISTEN.into());
    let first = listen
        .split(',')
        .next()
        .unwrap_or(DEFAULT_LISTEN)
        .trim()
        .to_owned();
    let Ok(addr) = first.parse::<SocketAddr>() else {
        eprintln!("BALANCER_LISTEN „{listen}“ beginnt nicht mit Adresse und Port.");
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
                "balancer antwortet unerwartet: {}",
                response.lines().next().unwrap_or("")
            );
            ExitCode::FAILURE
        }
        Err(e) => {
            eprintln!(
                "balancer ist auf Port {} nicht erreichbar: {e}",
                addr.port()
            );
            ExitCode::FAILURE
        }
    }
}
