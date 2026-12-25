//! Zustandsmaschine und Skalierung von eas mit Attrappen für Cloud, DNS, Consul, Messdienst und control.
//! Die Uhr steht im Test still und wird von Hand gestellt.

use async_trait::async_trait;
use eas::clock::Clock;
use eas::cloud_provider::mock::MockCloud;
use eas::cloud_provider::CloudNode;
use eas::control::MemoryControl;
use eas::dns_provider::mock::MockDns;
use eas::dns_provider::RecordTarget;
use eas::error::{ErrorKind, ProviderError};
use eas::node::discovery::{MemoryRegistry, NodeRegistry};
use eas::node::{DrainCause, NodeRecord, NodeState};
use eas::node_groups::discovery::GroupSource;
use eas::node_groups::scaler::{assess, Decision, NodeView};
use eas::node_groups::{EdgeSettings, NodeGroup, Plan};
use eas::reconciler::{Deps, Reconciler, Settings};
use eas::stats::MemoryStats;
use std::collections::BTreeMap;
use std::sync::atomic::{AtomicU64, Ordering};
use std::sync::{Arc, Mutex};
use std::time::Duration;

const MBIT: u64 = 1_000_000;
const START: u64 = 1_800_000_000;

struct FakeClock(AtomicU64);

impl Clock for FakeClock {
    fn now(&self) -> u64 {
        self.0.load(Ordering::SeqCst)
    }
}

struct StaticGroups(Mutex<Result<Plan, String>>);

#[async_trait]
impl GroupSource for StaticGroups {
    async fn load(&self) -> Result<Plan, String> {
        self.0.lock().unwrap().clone()
    }
}

fn group(name: &str) -> NodeGroup {
    NodeGroup {
        name: name.to_owned(),
        capacity_tx_mbit: 100,
        capacity_rx_mbit: 100,
        scale_up_percent: 70,
        scale_down_percent: 30,
        min_active: 1,
        max_nodes: 3,
        min_spare: 0,
        max_spare: 0,
        server_type: "cpx21".to_owned(),
        location: "fsn1".to_owned(),
    }
}

fn plan(groups: Vec<NodeGroup>) -> Plan {
    Plan {
        settings: EdgeSettings::default(),
        groups,
        problems: Vec::new(),
        invalid: Vec::new(),
        present: true,
    }
}

fn settings() -> Settings {
    let mut template_values = BTreeMap::new();
    template_values.insert("NSS_TOKEN".to_owned(), "test-nss-token".to_owned());
    Settings {
        edge_domain: "edge.radio.example".into(),
        edge_name_prefix: "edge".into(),
        dns_redirect_target: "radio.example".into(),
        cloud_init_template:
            "#cloud-config\nhostname: {{HOSTNAME}}\nfqdn: {{EDGE_FQDN}}\ngroup: {{NODE_GROUP}}\ntoken: {{EDGE_TOKEN}}\nnss: {{NSS_TOKEN}}\n"
                .into(),
        template_values,
        retry_backoff: Duration::from_secs(60),
        provision_timeout: Duration::from_secs(900),
        node_lost_after: Duration::from_secs(600),
        stats_max_age: Duration::from_secs(30),
        scale_cooldown: Duration::from_secs(120),
        report_interval: Duration::from_secs(15),
        cloud_sync_interval: Duration::from_secs(60),
        retire_flush: Duration::ZERO,
    }
}

struct World {
    clock: Arc<FakeClock>,
    cloud: Arc<MockCloud>,
    dns: Arc<MockDns>,
    registry: Arc<MemoryRegistry>,
    stats: Arc<MemoryStats>,
    control: Arc<MemoryControl>,
    groups: Arc<StaticGroups>,
}

impl World {
    fn new(plan: Plan) -> Self {
        let clock = Arc::new(FakeClock(AtomicU64::new(START)));
        Self {
            stats: Arc::new(MemoryStats::new(clock.clone())),
            clock,
            cloud: Arc::new(MockCloud::new()),
            dns: Arc::new(MockDns::new()),
            registry: Arc::new(MemoryRegistry::new()),
            control: Arc::new(MemoryControl::new()),
            groups: Arc::new(StaticGroups(Mutex::new(Ok(plan)))),
        }
    }

    fn eas(&self) -> Reconciler {
        self.eas_with(settings())
    }

    fn eas_with(&self, settings: Settings) -> Reconciler {
        Reconciler::new(
            Deps {
                cloud: self.cloud.clone(),
                dns: self.dns.clone(),
                groups: self.groups.clone(),
                registry: self.registry.clone(),
                stats: self.stats.clone(),
                credentials: self.control.clone(),
                events: self.control.clone(),
                clock: self.clock.clone(),
            },
            settings,
        )
    }

    fn advance(&self, seconds: u64) {
        self.clock.0.fetch_add(seconds, Ordering::SeqCst);
    }

    fn set_plan(&self, plan: Result<Plan, String>) {
        *self.groups.0.lock().unwrap() = plan;
    }

    /// Der Knoten meldet diese Last (Senden in Mbit/s) und Hörerzahl.
    fn load(&self, hostname: &str, tx_mbit: u64, listeners: u32) {
        self.stats.set(hostname, tx_mbit * MBIT, MBIT, listeners);
    }

    /// Fünf Sekunden weiter, dann ein Abgleich.
    async fn step(&self, eas: &mut Reconciler) {
        self.advance(5);
        eas.tick().await;
    }

    /// Die Wartezeit der Gruppe verstreicht, dann ein Abgleich.
    async fn after_cooldown(&self, eas: &mut Reconciler) {
        self.advance(121);
        eas.tick().await;
    }

    /// Bringt die Gruppe auf `count` aktive Server, alle mit `tx_mbit` Last. Liefert die Namen in der
    /// Reihenfolge der Bestellung.
    async fn grow(&self, eas: &mut Reconciler, count: usize, tx_mbit: u64) -> Vec<String> {
        for _ in 0..(count * 4 + 4) {
            eas.tick().await;
            for spec in self.cloud.created() {
                self.load(&spec.hostname, if count > 1 { 90 } else { tx_mbit }, 100);
            }
            if states(eas, NodeState::Active).len() >= count {
                break;
            }
            self.advance(121);
        }
        let names: Vec<String> = self
            .cloud
            .created()
            .into_iter()
            .map(|s| s.hostname)
            .collect();
        assert_eq!(
            states(eas, NodeState::Active).len(),
            count,
            "Aufbau der Gruppe"
        );
        for name in &names {
            self.load(name, tx_mbit, 100);
        }
        names
    }
}

fn state_of(eas: &Reconciler, hostname: &str) -> Option<NodeState> {
    eas.nodes()
        .into_iter()
        .find(|node| node.hostname == hostname)
        .map(|node| node.state)
}

fn states(eas: &Reconciler, state: NodeState) -> Vec<String> {
    eas.nodes()
        .into_iter()
        .filter(|node| node.state == state)
        .map(|node| node.hostname)
        .collect()
}

fn fqdn(hostname: &str) -> String {
    format!("{hostname}.edge.radio.example")
}

#[tokio::test]
async fn scales_up_above_threshold() {
    let world = World::new(plan(vec![group("nord")]));
    let mut eas = world.eas();

    eas.tick().await;
    let created = world.cloud.created();
    assert_eq!(
        created.len(),
        1,
        "die Mindestzahl aktiver Server wird sofort bestellt"
    );
    let first = created[0].hostname.clone();
    assert!(first.starts_with("edge-nord-"), "{first}");
    assert_eq!(
        (
            created[0].group.as_str(),
            created[0].server_type.as_str(),
            created[0].location.as_str()
        ),
        ("nord", "cpx21", "fsn1")
    );
    for part in [
        format!("hostname: {first}"),
        format!("fqdn: {}", fqdn(&first)),
        "group: nord".to_owned(),
        format!("token: test-token-{first}"),
        "nss: test-nss-token".to_owned(),
    ] {
        assert!(
            created[0].user_data.contains(&part),
            "„{part}“ fehlt in den Startdaten"
        );
    }
    assert_eq!(state_of(&eas, &first), Some(NodeState::Provisioning));
    assert!(
        world.registry.published().is_empty(),
        "ein Server ohne Werte bekommt keine Hörer"
    );

    world.load(&first, 20, 40);
    world.step(&mut eas).await;
    assert_eq!(state_of(&eas, &first), Some(NodeState::Active));
    assert!(matches!(
        world.dns.target(&fqdn(&first)),
        Some(RecordTarget::Addresses(_))
    ));

    world.after_cooldown(&mut eas).await;
    assert_eq!(
        world.cloud.created().len(),
        1,
        "20 % Auslastung liegt unter der Schwelle von 70 %"
    );

    world.load(&first, 80, 900);
    world.after_cooldown(&mut eas).await;
    assert_eq!(
        world.cloud.created().len(),
        2,
        "80 % Auslastung liegt über der Schwelle von 70 %"
    );
    let second = world.cloud.created()[1].hostname.clone();
    world.step(&mut eas).await;
    assert_eq!(
        world.cloud.created().len(),
        2,
        "solange ein Server unterwegs ist, kommt kein weiterer"
    );

    world.load(&second, 5, 0);
    world.step(&mut eas).await;
    assert_eq!(state_of(&eas, &second), Some(NodeState::Active));

    let published = world.registry.published();
    assert_eq!(published.len(), 2);
    for (record, values) in published {
        assert_eq!(record.state, NodeState::Active);
        assert_eq!(values.capacity_tx_bps, 100 * MBIT);
        assert!(values.tx_bps.is_some() && values.listeners.is_some());
    }
}

#[tokio::test]
async fn the_threshold_comes_from_the_group() {
    let mut early = group("nord");
    early.scale_up_percent = 50;
    early.scale_down_percent = 10;
    let world = World::new(plan(vec![early]));
    let mut eas = world.eas();
    let names = world.grow(&mut eas, 1, 60).await;

    world.after_cooldown(&mut eas).await;

    assert_eq!(
        world.cloud.created().len(),
        2,
        "60 % liegt über der Schwelle von 50 %"
    );
    assert_eq!(state_of(&eas, &names[0]), Some(NodeState::Active));
}

#[tokio::test]
async fn keeps_min_active_and_spare() {
    let mut nord = group("nord");
    nord.min_active = 2;
    nord.min_spare = 1;
    nord.max_spare = 1;
    nord.max_nodes = 5;
    let world = World::new(plan(vec![nord]));
    let mut eas = world.eas();

    for _ in 0..8 {
        eas.tick().await;
        for spec in world.cloud.created() {
            world.load(&spec.hostname, 5, 2);
        }
        world.advance(5);
    }
    assert_eq!(states(&eas, NodeState::Active).len(), 2);
    assert_eq!(states(&eas, NodeState::Ready).len(), 1);
    assert_eq!(world.cloud.created().len(), 3);

    for _ in 0..6 {
        world.after_cooldown(&mut eas).await;
    }
    assert_eq!(
        states(&eas, NodeState::Active).len(),
        2,
        "5 % Auslastung senkt die Mindestzahl nicht"
    );
    assert_eq!(
        states(&eas, NodeState::Ready).len(),
        1,
        "die Reserve bleibt stehen"
    );
    assert_eq!(world.cloud.created().len(), 3);
    assert!(world.cloud.deleted().is_empty());
    let ready = states(&eas, NodeState::Ready);
    let published = world.registry.published();
    let spare = published
        .iter()
        .find(|(record, _)| record.hostname == ready[0])
        .unwrap();
    assert_eq!(
        spare.0.state,
        NodeState::Ready,
        "der Verteiler sieht die Reserve als bereit, nicht als aktiv"
    );
}

#[test]
fn a_spare_above_the_maximum_is_removed() {
    let mut nord = group("nord");
    nord.max_spare = 1;
    let view = |hostname: &str, state: NodeState, since: u64| NodeView {
        hostname: hostname.to_owned(),
        state,
        drain_cause: None,
        tx_bps: Some(20 * MBIT),
        rx_bps: Some(MBIT),
        listeners: Some(10),
        since,
    };
    let nodes = [
        view("a", NodeState::Active, 1),
        view("b", NodeState::Ready, 2),
        view("c", NodeState::Ready, 3),
    ];

    let assessment = assess(&nord, &nodes, false);

    assert_eq!(assessment.usage_percent, Some(20));
    assert_eq!(
        assessment.decisions,
        vec![Decision::RemoveSpare("c".to_owned())]
    );
    assert!(!assessment.at_limit);
}

#[test]
fn a_server_without_values_counts_as_half_full() {
    let nord = group("nord");
    let silent = NodeView {
        hostname: "a".to_owned(),
        state: NodeState::Active,
        drain_cause: None,
        tx_bps: None,
        rx_bps: None,
        listeners: None,
        since: 1,
    };

    assert_eq!(assess(&nord, &[silent], false).usage_percent, Some(50));
}

#[tokio::test]
async fn respects_max_nodes() {
    let mut nord = group("nord");
    nord.max_nodes = 2;
    let world = World::new(plan(vec![nord]));
    let mut eas = world.eas();
    let names = world.grow(&mut eas, 2, 95).await;

    for _ in 0..3 {
        world.after_cooldown(&mut eas).await;
    }

    assert_eq!(world.cloud.created().len(), 2);
    assert_eq!(states(&eas, NodeState::Active), {
        let mut sorted = names.clone();
        sorted.sort();
        sorted
    });
    let message = eas
        .group_message("nord")
        .expect("die Gruppe meldet ihre Grenze");
    for part in ["Höchstzahl von 2", "95 %", "70 %", "control"] {
        assert!(message.contains(part), "„{part}“ fehlt: {message}");
    }
    let snapshot = world.control.snapshots().pop().unwrap();
    assert_eq!(
        snapshot.groups[0].message.as_deref(),
        Some(message.as_str())
    );
    assert_eq!(
        (snapshot.groups[0].active, snapshot.groups[0].usage_percent),
        (2, Some(95))
    );
}

/// Zwei aktive Server mit wenig Last; `quiet` hat die wenigsten Hörer und geht ins Draining.
async fn draining_world(settings: EdgeSettings) -> (World, Reconciler, String, String) {
    draining_world_with(settings, self::settings()).await
}

async fn draining_world_with(
    settings: EdgeSettings,
    eas_settings: Settings,
) -> (World, Reconciler, String, String) {
    let mut start = plan(vec![group("nord")]);
    start.settings = settings;
    let world = World::new(start);
    let mut eas = world.eas_with(eas_settings);
    let names = world.grow(&mut eas, 2, 10).await;
    let (busy, quiet) = (names[0].clone(), names[1].clone());
    world.load(&busy, 10, 400);
    world.load(&quiet, 10, 50);

    world.after_cooldown(&mut eas).await;

    assert_eq!(
        state_of(&eas, &quiet),
        Some(NodeState::Draining),
        "der Server mit den wenigsten Hörern geht"
    );
    assert_eq!(state_of(&eas, &busy), Some(NodeState::Active));
    let record = eas
        .nodes()
        .into_iter()
        .find(|node| node.hostname == quiet)
        .unwrap();
    assert_eq!(record.drain_cause, Some(DrainCause::Scaling));
    (world, eas, busy, quiet)
}

#[tokio::test]
async fn draining_waits_for_listener_threshold() {
    let (world, mut eas, _busy, quiet) = draining_world(EdgeSettings::default()).await;
    let published = world.registry.published();
    let seen = published
        .iter()
        .find(|(record, _)| record.hostname == quiet)
        .unwrap();
    assert_eq!(
        seen.0.state,
        NodeState::Draining,
        "der Verteiler schickt keine neuen Hörer mehr hin"
    );

    for listeners in [50, 5, 3] {
        world.load(&quiet, 1, listeners);
        world.step(&mut eas).await;
        assert_eq!(
            state_of(&eas, &quiet),
            Some(NodeState::Draining),
            "{listeners} Hörer liegen nicht unter der Schwelle von 3"
        );
    }
    assert!(world.cloud.deleted().is_empty());

    world.load(&quiet, 0, 2);
    world.step(&mut eas).await;
    world.step(&mut eas).await;
    assert_eq!(state_of(&eas, &quiet), Some(NodeState::Deprovisioned));
    assert_eq!(world.cloud.deleted().len(), 1);
    assert_eq!(
        world.control.revoked(),
        vec![quiet.clone()],
        "die Zugangsdaten des Edge sind gelöscht"
    );
    assert!(
        world.stats.retired().is_empty(),
        "mit EAS_RETIRE_FLUSH_SECONDS=0 löscht eas, ohne die Hörer vorher zu trennen"
    );
}

/// Die letzten Hörer eines Servers stehen erst im Zugriffsprotokoll, wenn ihre Verbindung endet. eas bittet den Server
/// deshalb, sie zu trennen, und löscht ihn erst, wenn die Zeilen bei control sein können.
#[tokio::test]
async fn a_leaving_server_releases_its_listeners_before_it_is_deleted() {
    let mut custom = settings();
    custom.retire_flush = Duration::from_secs(20);
    let (world, mut eas, _busy, quiet) = draining_world_with(EdgeSettings::default(), custom).await;
    assert!(
        world.stats.retired().is_empty(),
        "solange der Server ausläuft, bleiben die Hörer verbunden"
    );

    world.load(&quiet, 0, 2);
    world.step(&mut eas).await;
    world.step(&mut eas).await;
    assert_eq!(state_of(&eas, &quiet), Some(NodeState::Deprovisioning));
    assert_eq!(world.stats.retired(), vec![quiet.clone()]);
    assert!(
        world.cloud.deleted().is_empty(),
        "5 Sekunden nach der Bitte steht der Server noch"
    );

    world.step(&mut eas).await;
    world.step(&mut eas).await;
    assert_eq!(state_of(&eas, &quiet), Some(NodeState::Deprovisioning));
    assert!(
        world.cloud.deleted().is_empty(),
        "15 Sekunden nach der Bitte steht der Server noch"
    );

    world.step(&mut eas).await;
    assert_eq!(state_of(&eas, &quiet), Some(NodeState::Deprovisioned));
    assert_eq!(world.cloud.deleted().len(), 1);
    assert_eq!(
        world.stats.retired(),
        vec![quiet],
        "die Bitte geht genau einmal raus"
    );
}

#[tokio::test]
async fn draining_uses_the_configured_listener_threshold() {
    let custom = EdgeSettings {
        drain_listener_threshold: 10,
        ..EdgeSettings::default()
    };
    let (world, mut eas, _busy, quiet) = draining_world(custom).await;

    world.load(&quiet, 1, 10);
    world.step(&mut eas).await;
    assert_eq!(state_of(&eas, &quiet), Some(NodeState::Draining));

    world.load(&quiet, 1, 9);
    world.step(&mut eas).await;
    world.step(&mut eas).await;
    assert_eq!(state_of(&eas, &quiet), Some(NodeState::Deprovisioned));
}

#[tokio::test]
async fn draining_ends_after_max_duration() {
    let (world, mut eas, _busy, quiet) = draining_world(EdgeSettings::default()).await;
    world.load(&quiet, 5, 50);

    world.advance(6 * 3600 - 10);
    eas.tick().await;
    assert_eq!(
        state_of(&eas, &quiet),
        Some(NodeState::Draining),
        "vor Ablauf von 6 Stunden bleibt der Server"
    );

    world.advance(10);
    eas.tick().await;
    world.step(&mut eas).await;
    assert_eq!(state_of(&eas, &quiet), Some(NodeState::Deprovisioned));
}

#[tokio::test]
async fn draining_uses_the_configured_max_duration() {
    let custom = EdgeSettings {
        drain_max_duration: Duration::from_secs(1800),
        ..EdgeSettings::default()
    };
    let (world, mut eas, _busy, quiet) = draining_world(custom).await;
    world.load(&quiet, 5, 50);

    world.advance(1790);
    eas.tick().await;
    assert_eq!(state_of(&eas, &quiet), Some(NodeState::Draining));

    world.advance(10);
    eas.tick().await;
    world.step(&mut eas).await;
    assert_eq!(state_of(&eas, &quiet), Some(NodeState::Deprovisioned));
}

#[tokio::test]
async fn draining_node_returns_to_active_before_new_node() {
    let (world, mut eas, busy, quiet) = draining_world(EdgeSettings::default()).await;

    world.load(&busy, 90, 900);
    world.after_cooldown(&mut eas).await;

    assert_eq!(state_of(&eas, &quiet), Some(NodeState::Active));
    assert_eq!(
        world.cloud.created().len(),
        2,
        "es startet kein neuer Server"
    );
    assert!(world.cloud.deleted().is_empty());
    let record = eas
        .nodes()
        .into_iter()
        .find(|node| node.hostname == quiet)
        .unwrap();
    assert_eq!(record.drain_cause, None);
}

#[tokio::test]
async fn a_drained_server_fills_the_spare_instead_of_being_removed() {
    let mut nord = group("nord");
    nord.max_spare = 1;
    let world = World::new(plan(vec![nord]));
    let mut eas = world.eas();
    let names = world.grow(&mut eas, 2, 10).await;
    world.load(&names[0], 10, 400);
    world.load(&names[1], 10, 1);
    world.after_cooldown(&mut eas).await;
    assert_eq!(state_of(&eas, &names[1]), Some(NodeState::Draining));

    world.step(&mut eas).await;

    assert_eq!(state_of(&eas, &names[1]), Some(NodeState::Ready));
    assert!(world.cloud.deleted().is_empty());
}

#[tokio::test]
async fn restart_rediscovers_without_duplicates() {
    let world = World::new(plan(vec![group("nord")]));
    let mut first = world.eas();
    let names = world.grow(&mut first, 2, 50).await;
    drop(first);

    let mut second = world.eas();
    for _ in 0..4 {
        second.tick().await;
        world.advance(5);
    }

    assert_eq!(
        world.cloud.created().len(),
        2,
        "nach dem Neustart entsteht kein weiterer Server"
    );
    assert!(world.cloud.deleted().is_empty());
    for name in &names {
        assert_eq!(state_of(&second, name), Some(NodeState::Active));
    }
    assert_eq!(world.registry.published().len(), 2);
}

#[tokio::test]
async fn restart_without_stored_state_adopts_the_servers_from_the_cloud() {
    let world = World::new(plan(vec![group("nord")]));
    let mut first = world.eas();
    let names = world.grow(&mut first, 2, 80).await;
    drop(first);
    let fresh = World {
        registry: Arc::new(MemoryRegistry::new()),
        control: Arc::new(MemoryControl::new()),
        clock: world.clock.clone(),
        cloud: world.cloud.clone(),
        dns: world.dns.clone(),
        stats: world.stats.clone(),
        groups: world.groups.clone(),
    };

    let mut second = fresh.eas();
    second.tick().await;
    fresh.after_cooldown(&mut second).await;
    for name in &names {
        fresh.load(name, 45, 100);
    }
    fresh.after_cooldown(&mut second).await;

    assert_eq!(
        fresh.cloud.created().len(),
        2,
        "die Server werden übernommen, nicht neu bestellt"
    );
    assert!(fresh.cloud.deleted().is_empty());
    for name in &names {
        assert_eq!(state_of(&second, name), Some(NodeState::Active), "{name}");
    }
    assert_eq!(
        fresh.registry.records().len(),
        2,
        "der Stand liegt wieder in der Ablage"
    );
}

#[tokio::test]
async fn an_order_interrupted_by_a_restart_is_not_placed_twice() {
    let world = World::new(plan(vec![group("nord")]));
    world
        .registry
        .save(&NodeRecord {
            hostname: "edge-nord-abc".into(),
            group: "nord".into(),
            cloud_id: None,
            addresses: Vec::new(),
            state: NodeState::Provisioning,
            since: START,
            drain_cause: None,
        })
        .await
        .unwrap();
    world.cloud.insert(CloudNode {
        id: "srv-1".into(),
        hostname: "edge-nord-abc".into(),
        group: "nord".into(),
        addresses: vec!["203.0.113.9".parse().unwrap()],
    });
    let mut eas = world.eas();

    eas.tick().await;
    world.load("edge-nord-abc", 10, 3);
    world.step(&mut eas).await;

    assert!(
        world.cloud.created().is_empty(),
        "der Server war schon bestellt"
    );
    let record = eas.nodes().pop().unwrap();
    assert_eq!(
        (record.cloud_id.as_deref(), record.state),
        (Some("srv-1"), NodeState::Active)
    );
    assert_eq!(eas.nodes().len(), 1);
}

async fn removed_world(redirect: Duration) -> (World, Reconciler, String) {
    let custom = EdgeSettings {
        dns_redirect_duration: redirect,
        ..EdgeSettings::default()
    };
    let (world, mut eas, _busy, quiet) = draining_world(custom).await;
    world.load(&quiet, 0, 0);
    world.step(&mut eas).await;
    world.step(&mut eas).await;
    assert_eq!(state_of(&eas, &quiet), Some(NodeState::Deprovisioned));
    (world, eas, quiet)
}

#[tokio::test]
async fn dns_points_to_balancer_after_deprovision() {
    let (world, mut eas, quiet) = removed_world(Duration::from_secs(24 * 3600)).await;
    assert_eq!(
        world.dns.target(&fqdn(&quiet)),
        Some(RecordTarget::Cname("radio.example".into()))
    );
    assert!(
        world
            .registry
            .published()
            .iter()
            .all(|(record, _)| record.hostname != quiet),
        "der Verteiler kennt den Server nicht mehr"
    );

    world.advance(24 * 3600 - 20);
    eas.tick().await;
    assert!(
        world.dns.target(&fqdn(&quiet)).is_some(),
        "vor Ablauf von 24 Stunden bleibt der Name"
    );
    assert_eq!(state_of(&eas, &quiet), Some(NodeState::Deprovisioned));

    world.advance(20);
    eas.tick().await;
    assert_eq!(world.dns.target(&fqdn(&quiet)), None);
    assert_eq!(state_of(&eas, &quiet), None);
    assert!(world
        .registry
        .records()
        .iter()
        .all(|record| record.hostname != quiet));
}

#[tokio::test]
async fn dns_redirect_uses_the_configured_duration() {
    let (world, mut eas, quiet) = removed_world(Duration::from_secs(2 * 3600)).await;

    world.advance(2 * 3600 - 20);
    eas.tick().await;
    assert!(world.dns.target(&fqdn(&quiet)).is_some());

    world.advance(20);
    eas.tick().await;
    assert_eq!(world.dns.target(&fqdn(&quiet)), None);
    assert_eq!(state_of(&eas, &quiet), None);
}

fn limit_error() -> ProviderError {
    ProviderError::new(
        ErrorKind::Limit,
        "Hetzner legt keinen weiteren Server an: Das Limit des Projekts ist erreicht (resource_limit_exceeded).",
    )
}

async fn cloud_error_run(backoff: u64) {
    let world = World::new(plan(vec![group("nord"), group("sued")]));
    world
        .registry
        .save(&NodeRecord {
            hostname: "edge-sued-1".into(),
            group: "sued".into(),
            cloud_id: Some("srv-sued".into()),
            addresses: vec!["203.0.113.20".parse().unwrap()],
            state: NodeState::Ready,
            since: START,
            drain_cause: None,
        })
        .await
        .unwrap();
    world.cloud.insert(CloudNode {
        id: "srv-sued".into(),
        hostname: "edge-sued-1".into(),
        group: "sued".into(),
        addresses: vec!["203.0.113.20".parse().unwrap()],
    });
    world.load("edge-sued-1", 10, 20);
    world.cloud.fail_creates_with(limit_error());
    let mut custom = settings();
    custom.retry_backoff = Duration::from_secs(backoff);
    let mut eas = world.eas_with(custom);

    eas.tick().await;

    assert_eq!(world.cloud.create_attempts(), 1);
    let message = eas
        .group_message("nord")
        .expect("die Gruppe nord zeigt den Fehler");
    assert!(message.contains("resource_limit_exceeded"), "{message}");
    assert!(
        message.contains(&format!("Nächster Versuch in {backoff} s.")),
        "{message}"
    );
    assert_eq!(
        state_of(&eas, "edge-sued-1"),
        Some(NodeState::Active),
        "die Gruppe sued läuft weiter"
    );
    assert_eq!(eas.group_message("sued"), None);
    let snapshot = world
        .control
        .snapshots()
        .pop()
        .expect("control bekommt den Stand");
    let nord = snapshot.groups.iter().find(|g| g.name == "nord").unwrap();
    assert_eq!(
        nord.message.as_deref(),
        Some(message.as_str()),
        "die Weboberfläche zeigt die Meldung"
    );
    let pending = states(&eas, NodeState::Provisioning);
    assert_eq!(pending.len(), 1);

    world.cloud.heal();
    world.advance(backoff - 1);
    eas.tick().await;
    assert_eq!(
        world.cloud.create_attempts(),
        1,
        "vor Ablauf des Abstands gibt es keinen Versuch"
    );

    world.advance(1);
    eas.tick().await;
    assert_eq!(world.cloud.create_attempts(), 2);
    assert_eq!(world.cloud.created().len(), 1);
    assert_eq!(
        world.cloud.created()[0].hostname,
        pending[0],
        "derselbe Name wird erneut bestellt"
    );
    assert_eq!(eas.group_message("nord"), None);
}

#[tokio::test]
async fn cloud_error_backs_off_and_other_groups_continue() {
    cloud_error_run(60).await;
}

#[tokio::test]
async fn cloud_error_uses_the_configured_backoff() {
    cloud_error_run(5).await;
}

async fn lost_run(lost_after: u64) {
    let world = World::new(plan(vec![group("nord")]));
    let mut custom = settings();
    custom.node_lost_after = Duration::from_secs(lost_after);
    let mut eas = world.eas_with(custom);
    let names = world.grow(&mut eas, 1, 20).await;
    world.stats.silence(&names[0]);

    world.advance(lost_after - 5);
    eas.tick().await;
    assert_eq!(
        state_of(&eas, &names[0]),
        Some(NodeState::Active),
        "kurz ohne Werte bleibt der Server"
    );
    assert!(world.cloud.deleted().is_empty());

    world.advance(10);
    eas.tick().await;
    world.step(&mut eas).await;
    assert_eq!(state_of(&eas, &names[0]), Some(NodeState::Deprovisioned));
    assert_eq!(world.cloud.created().len(), 2, "ein Ersatz ist bestellt");
}

#[tokio::test]
async fn a_server_without_values_is_replaced_after_the_configured_time() {
    lost_run(600).await;
    lost_run(45).await;
}

#[tokio::test]
async fn a_server_that_never_reports_is_removed_after_the_provision_timeout() {
    let world = World::new(plan(vec![group("nord")]));
    let mut custom = settings();
    custom.provision_timeout = Duration::from_secs(120);
    let mut eas = world.eas_with(custom);
    eas.tick().await;
    let silent = world.cloud.created()[0].hostname.clone();

    world.advance(115);
    eas.tick().await;
    assert_eq!(state_of(&eas, &silent), Some(NodeState::Provisioning));

    world.advance(10);
    eas.tick().await;
    world.step(&mut eas).await;
    assert_eq!(state_of(&eas, &silent), Some(NodeState::Deprovisioned));
    let snapshot = world.control.snapshots().pop().unwrap();
    assert!(snapshot.nodes.iter().any(|node| node.hostname == silent));
}

#[tokio::test]
async fn control_learns_the_listeners_per_mount_of_each_server() {
    let world = World::new(plan(vec![group("nord")]));
    let mut eas = world.eas();
    let names = world.grow(&mut eas, 1, 20).await;
    let mounts = BTreeMap::from([
        ("/visador/mp3".to_owned(), 40_u32),
        ("/wismar/mp3".to_owned(), 2),
    ]);
    world.stats.set_mounts(&names[0], mounts.clone());
    world.advance(60);
    eas.tick().await;

    let report = |world: &World| {
        world
            .control
            .snapshots()
            .pop()
            .unwrap()
            .nodes
            .into_iter()
            .find(|node| node.hostname == names[0])
            .unwrap()
    };
    assert_eq!(report(&world).mounts, Some(mounts));

    // Meldet der Server nichts mehr, nennt eas auch keine Hörer je Mount: Alte Zahlen wären falsch.
    world.stats.silence(&names[0]);
    world.advance(60);
    eas.tick().await;
    let silent = report(&world);
    assert_eq!((silent.listeners, silent.mounts), (None, None));
}

#[tokio::test]
async fn a_deleted_group_drains_its_servers_and_an_invalid_one_keeps_them() {
    let world = World::new(plan(vec![group("nord")]));
    let mut eas = world.eas();
    let names = world.grow(&mut eas, 1, 20).await;

    let mut invalid = plan(vec![]);
    invalid.invalid = vec!["nord".into()];
    invalid.problems = vec![
        "Knotengruppe „nord“: scale_down_percent (80) muss kleiner sein als scale_up_percent (70)."
            .into(),
    ];
    world.set_plan(Ok(invalid));
    world.step(&mut eas).await;
    assert_eq!(
        state_of(&eas, &names[0]),
        Some(NodeState::Active),
        "eine ungültige Gruppe behält ihre Server"
    );
    let snapshot = world.control.snapshots().pop().unwrap();
    assert!(
        snapshot
            .problems
            .iter()
            .any(|p| p.contains("scale_down_percent")),
        "{:?}",
        snapshot.problems
    );

    world.set_plan(Ok(Plan::default()));
    world.step(&mut eas).await;
    assert_eq!(
        state_of(&eas, &names[0]),
        Some(NodeState::Active),
        "ohne Dokument bleibt alles, wie es ist"
    );
    let snapshot = world.control.snapshots().pop().unwrap();
    assert!(
        snapshot
            .problems
            .iter()
            .any(|p| p.contains("noch keine Knotengruppen")),
        "{:?}",
        snapshot.problems
    );

    world.set_plan(Ok(plan(vec![])));
    world.step(&mut eas).await;
    assert_eq!(state_of(&eas, &names[0]), Some(NodeState::Draining));
    let record = eas.nodes().pop().unwrap();
    assert_eq!(record.drain_cause, Some(DrainCause::Termination));
}

#[tokio::test]
async fn unreadable_groups_keep_the_last_state() {
    let world = World::new(plan(vec![group("nord")]));
    let mut eas = world.eas();
    let names = world.grow(&mut eas, 1, 20).await;

    world.set_plan(Err("Consul antwortet nicht (http://consul:8500, keine Verbindung). Prüfe den Dienst consul auf dem Origin und CONSUL_HTTP_ADDR.".into()));
    for _ in 0..3 {
        world.step(&mut eas).await;
    }

    assert_eq!(state_of(&eas, &names[0]), Some(NodeState::Active));
    assert_eq!(world.cloud.created().len(), 1);
    let snapshot = world.control.snapshots().pop().unwrap();
    assert!(
        snapshot
            .problems
            .iter()
            .any(|p| p.contains("Consul antwortet nicht") && p.contains("letzten Stand")),
        "{:?}",
        snapshot.problems
    );
}

#[tokio::test]
async fn nothing_happens_before_groups_and_node_state_are_readable() {
    let world = World::new(plan(vec![group("nord")]));
    world.set_plan(Err("Consul antwortet nicht.".into()));
    let mut eas = world.eas();
    eas.tick().await;
    assert_eq!(world.cloud.create_attempts(), 0);

    world.set_plan(Ok(plan(vec![group("nord")])));
    world.registry.fail_with("Consul antwortet nicht.");
    world.step(&mut eas).await;
    assert_eq!(
        world.cloud.create_attempts(),
        0,
        "ohne den Stand der Knoten bestellt eas nichts"
    );

    world.registry.heal();
    world.step(&mut eas).await;
    assert_eq!(world.cloud.create_attempts(), 1);
}

#[tokio::test]
async fn control_outage_does_not_stop_scaling() {
    let world = World::new(plan(vec![group("nord")]));
    let mut eas = world.eas();
    let names = world.grow(&mut eas, 1, 20).await;
    let before = world.control.snapshots().len();

    world.control.fail_with("control antwortet nicht.");
    world.load(&names[0], 90, 900);
    world.after_cooldown(&mut eas).await;

    assert_eq!(state_of(&eas, &names[0]), Some(NodeState::Active));
    assert_eq!(world.control.snapshots().len(), before);
    assert_eq!(
        states(&eas, NodeState::Provisioning).len(),
        1,
        "der neue Knoten wartet, bis control Zugangsdaten ausstellt"
    );
    assert_eq!(
        world.cloud.created().len(),
        1,
        "ohne Zugangsdaten wird kein Server bestellt"
    );

    world.control.heal();
    world.advance(61);
    eas.tick().await;
    assert_eq!(world.cloud.created().len(), 2);
    assert!(
        world.control.snapshots().len() > before,
        "der Stand kommt nach, sobald control antwortet"
    );
}
