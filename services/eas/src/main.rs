//! Einstieg des eas. `--healthcheck` prüft, ob der Abgleich zuletzt gelaufen ist.

use eas::clock::{Clock, SystemClock};
use eas::cloud_provider::hetzner::{Hetzner, HetznerConfig};
use eas::cloud_provider::mock::MockCloud;
use eas::cloud_provider::CloudProvider;
use eas::config::{CloudChoice, Config, DnsChoice, GroupsChoice};
use eas::consul::Consul;
use eas::control::ControlClient;
use eas::dns_provider::cloudflare::{Cloudflare, CloudflareConfig};
use eas::dns_provider::mock::MockDns;
use eas::dns_provider::DnsProvider;
use eas::node::discovery::{ConsulRegistry, RegistryConfig};
use eas::node_groups::discovery::{ConsulGroups, FileGroups, GroupSource};
use eas::reconciler::{Deps, Reconciler, Settings};
use eas::stats::{NssConfig, NssStats};
use std::collections::BTreeMap;
use std::process::ExitCode;
use std::sync::Arc;
use std::time::{Duration, SystemTime};
use tracing::{error, info, warn};

const DEFAULT_HEARTBEAT_FILE: &str = "/tmp/eas.heartbeat";

fn main() -> ExitCode {
    match std::env::args().nth(1).as_deref() {
        Some("--healthcheck") => return healthcheck(),
        Some("--version") => {
            println!("eas {}", env!("CARGO_PKG_VERSION"));
            return ExitCode::SUCCESS;
        }
        _ => {}
    }
    tracing_subscriber::fmt().with_target(false).init();
    let config = match Config::from_env() {
        Ok(config) => config,
        Err(e) => {
            eprintln!("eas startet nicht: {e}");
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
            eprintln!("eas startet nicht: Laufzeit ließ sich nicht anlegen ({e}).");
            ExitCode::from(70)
        }
    }
}

fn build(config: &Config, template: String) -> Result<Reconciler, String> {
    let clock: Arc<dyn Clock> = Arc::new(SystemClock);
    let consul = Consul::new(
        &config.consul_address,
        config.consul_token.clone(),
        config.http_timeout,
    )?;
    let cloud: Arc<dyn CloudProvider> = match &config.cloud {
        CloudChoice::Hetzner {
            api_url,
            token,
            image,
            ssh_keys,
        } => Arc::new(
            Hetzner::new(HetznerConfig {
                api_url: api_url.clone(),
                token: token.clone(),
                image: image.clone(),
                ssh_keys: ssh_keys.clone(),
                timeout: config.http_timeout,
            })
            .map_err(|e| e.message)?,
        ),
        CloudChoice::Mock => Arc::new(MockCloud::new()),
    };
    let dns: Arc<dyn DnsProvider> = match &config.dns {
        DnsChoice::Cloudflare {
            api_url,
            token,
            zone_id,
            ttl,
        } => Arc::new(
            Cloudflare::new(CloudflareConfig {
                api_url: api_url.clone(),
                token: token.clone(),
                zone_id: zone_id.clone(),
                ttl: *ttl,
                timeout: config.http_timeout,
            })
            .map_err(|e| e.message)?,
        ),
        DnsChoice::Mock => Arc::new(MockDns::new()),
    };
    let groups: Arc<dyn GroupSource> = match &config.groups {
        GroupsChoice::Consul(key) => Arc::new(ConsulGroups::new(consul.clone(), key.clone())),
        GroupsChoice::File(path) => Arc::new(FileGroups::new(path.clone())),
    };
    let registry = Arc::new(ConsulRegistry::new(
        consul,
        RegistryConfig {
            prefix: config.node_state_prefix.clone(),
            domain: config.edge_domain.clone(),
            scheme: config.edge_scheme.clone(),
            port: config.edge_port,
            check_path: config.edge_check_path.clone(),
            check_interval: config.edge_check_interval,
            check_timeout: config.edge_check_timeout,
        },
    ));
    let stats = Arc::new(NssStats::new(
        NssConfig {
            url_template: format!("{}://{{fqdn}}:{}", config.edge_scheme, config.edge_port),
            domain: config.edge_domain.clone(),
            token: config.nss_token.clone(),
            connect_timeout: config.http_timeout,
            request_timeout: config.http_timeout,
            reconnect_delay: config.nss_reconnect,
        },
        Arc::clone(&clock),
    ));
    let control = Arc::new(ControlClient::new(
        &config.control_url,
        config.control_token.clone(),
        config.http_timeout,
    )?);

    let mut template_values = BTreeMap::new();
    template_values.insert("NSS_TOKEN".to_owned(), config.nss_token.clone());
    template_values.insert("EDGE_DOMAIN".to_owned(), config.edge_domain.clone());

    Ok(Reconciler::new(
        Deps {
            cloud,
            dns,
            groups,
            registry,
            stats,
            credentials: control.clone(),
            events: control,
            clock,
        },
        Settings {
            edge_domain: config.edge_domain.clone(),
            edge_name_prefix: config.edge_name_prefix.clone(),
            dns_redirect_target: config.dns_redirect_target.clone(),
            cloud_init_template: template,
            template_values,
            retry_backoff: config.retry_backoff,
            provision_timeout: config.provision_timeout,
            node_lost_after: config.node_lost_after,
            stats_max_age: config.stats_max_age,
            scale_cooldown: config.scale_cooldown,
            report_interval: config.report_interval,
            cloud_sync_interval: config.cloud_sync_interval,
            retire_flush: config.retire_flush,
        },
    ))
}

async fn run(config: Config) -> ExitCode {
    let template = match tokio::fs::read_to_string(&config.cloud_init_template).await {
        Ok(template) => template,
        Err(e) => {
            error!(
                "Die cloud-init-Vorlage {} lässt sich nicht lesen ({e}). Prüfe EAS_CLOUD_INIT_TEMPLATE und das Volume des Dienstes.",
                config.cloud_init_template.display()
            );
            return ExitCode::from(70);
        }
    };
    let mut reconciler = match build(&config, template) {
        Ok(reconciler) => reconciler,
        Err(e) => {
            error!("eas startet nicht: {e}");
            return ExitCode::from(70);
        }
    };
    info!(
        "eas läuft: Abgleich alle {} s, Edges unter {}.",
        config.tick.as_secs(),
        config.edge_domain
    );

    let mut interval = tokio::time::interval(config.tick);
    interval.set_missed_tick_behavior(tokio::time::MissedTickBehavior::Delay);
    let shutdown = shutdown_signal();
    tokio::pin!(shutdown);
    let mut heartbeat_failed = false;
    loop {
        tokio::select! {
            _ = interval.tick() => {
                reconciler.tick().await;
                match tokio::fs::write(&config.heartbeat_file, b"ok").await {
                    Ok(()) => heartbeat_failed = false,
                    Err(e) if !heartbeat_failed => {
                        warn!(
                            "Die Datei {} lässt sich nicht schreiben ({e}); die Prüfung des Dienstes schlägt damit fehl. Prüfe EAS_HEARTBEAT_FILE.",
                            config.heartbeat_file.display()
                        );
                        heartbeat_failed = true;
                    }
                    Err(_) => {}
                }
            }
            () = &mut shutdown => break,
        }
    }
    info!("eas endet; die Edges laufen weiter und werden beim nächsten Start wiedergefunden.");
    ExitCode::SUCCESS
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

/// Gesund ist eas, wenn der letzte Abgleich höchstens drei Takte und zwei Minuten zurückliegt.
fn healthcheck() -> ExitCode {
    let file = std::env::var("EAS_HEARTBEAT_FILE")
        .ok()
        .filter(|value| !value.trim().is_empty())
        .unwrap_or_else(|| DEFAULT_HEARTBEAT_FILE.into());
    let tick = std::env::var("EAS_TICK_SECONDS")
        .ok()
        .and_then(|value| value.trim().parse::<u64>().ok())
        .unwrap_or(5);
    let allowed = Duration::from_secs(tick * 3 + 120);
    let age = std::fs::metadata(&file)
        .and_then(|meta| meta.modified())
        .ok()
        .and_then(|modified| SystemTime::now().duration_since(modified).ok());
    match age {
        Some(age) if age <= allowed => ExitCode::SUCCESS,
        Some(age) => {
            eprintln!(
                "eas hat seit {} s keinen Abgleich beendet (erlaubt sind {} s).",
                age.as_secs(),
                allowed.as_secs()
            );
            ExitCode::FAILURE
        }
        None => {
            eprintln!("eas hat noch keinen Abgleich beendet ({file} fehlt).");
            ExitCode::FAILURE
        }
    }
}
