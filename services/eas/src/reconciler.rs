//! Der Abgleich im festen Takt. Jeder Durchlauf liest die Knotengruppen, gleicht die Server beim Anbieter
//! mit dem eigenen Stand ab, führt jeden Knoten einen Schritt durch seine Zustände, skaliert die Gruppen
//! und meldet den Stand an Consul (für den Verteiler) und an control (für die Weboberfläche).
//!
//! Ein Fehler von Cloud, DNS, Consul oder control hält nur den betroffenen Schritt an: Der nächste Versuch
//! folgt nach `EAS_RETRY_BACKOFF_SECONDS`, alles andere läuft weiter.

use crate::clock::Clock;
use crate::cloud_init;
use crate::cloud_provider::{CloudProvider, NodeSpec};
use crate::control::{EdgeCredentials, EventSink, GroupReport, NodeReport, Snapshot};
use crate::dns_provider::{DnsProvider, RecordTarget};
use crate::node::discovery::NodeRegistry;
use crate::node::state_machine::{self, Context, Step};
use crate::node::{DrainCause, NodeRecord, NodeState, Publication};
use crate::node_groups::discovery::GroupSource;
use crate::node_groups::scaler::{self, Decision, NodeView};
use crate::node_groups::{NodeGroup, Plan};
use crate::retry::RetryGate;
use crate::stats::{Sample, StatsSource};
use std::collections::BTreeMap;
use std::sync::Arc;
use std::time::Duration;
use tracing::{info, warn};

const GATE_CLOUD: &str = "cloud";
const GATE_DNS: &str = "dns";
const GATE_CONTROL: &str = "control";

pub struct Deps {
    pub cloud: Arc<dyn CloudProvider>,
    pub dns: Arc<dyn DnsProvider>,
    pub groups: Arc<dyn GroupSource>,
    pub registry: Arc<dyn NodeRegistry>,
    pub stats: Arc<dyn StatsSource>,
    pub credentials: Arc<dyn EdgeCredentials>,
    pub events: Arc<dyn EventSink>,
    pub clock: Arc<dyn Clock>,
}

#[derive(Debug, Clone)]
pub struct Settings {
    pub edge_domain: String,
    pub edge_name_prefix: String,
    pub dns_redirect_target: String,
    /// Inhalt der cloud-init-Vorlage.
    pub cloud_init_template: String,
    /// Feste Werte für die Vorlage, etwa das Kennwort des Messdienstes.
    pub template_values: BTreeMap<String, String>,
    pub retry_backoff: Duration,
    pub provision_timeout: Duration,
    pub node_lost_after: Duration,
    pub stats_max_age: Duration,
    /// Nach einer Änderung der aktiven Server wartet die Gruppe so lange mit der nächsten.
    pub scale_cooldown: Duration,
    /// Spätestens in diesem Abstand geht der Stand an control.
    pub report_interval: Duration,
    /// In diesem Abstand gleicht eas seine Knoten mit den Servern beim Anbieter ab.
    pub cloud_sync_interval: Duration,
    /// So lange bleibt ein Server nach der Bitte, seine Hörer zu trennen, noch stehen; 0 löscht sofort ohne Bitte.
    pub retire_flush: Duration,
}

struct Node {
    record: NodeRecord,
    /// Wann zuletzt ein Messwert kam.
    last_seen: u64,
    dns_pending: bool,
    /// Der Stand ist noch nicht in Consul gesichert.
    dirty: bool,
    /// Was der Verteiler zuletzt gemeldet bekam.
    published: Option<(NodeState, Publication)>,
    message: Option<String>,
    /// Der Server ist gebeten, seine Hörer zu trennen.
    retire_asked: bool,
}

#[derive(Default)]
struct GroupState {
    last_scale_at: Option<u64>,
    usage_percent: Option<u32>,
    /// Meldung des Anbieters oder von control zur letzten Bestellung.
    failure: Option<String>,
    /// Meldung, dass die Gruppe an ihrer Höchstzahl steht.
    limit: Option<String>,
}

pub struct Reconciler {
    deps: Deps,
    settings: Settings,
    plan: Option<Plan>,
    nodes: BTreeMap<String, Node>,
    loaded: bool,
    gates: BTreeMap<String, RetryGate>,
    groups: BTreeMap<String, GroupState>,
    last_inventory: Option<u64>,
    last_report: Option<u64>,
    reported_problems: Vec<String>,
    logged_problems: Vec<String>,
    changed: bool,
    name_counter: u64,
}

impl Reconciler {
    pub fn new(deps: Deps, settings: Settings) -> Self {
        Self {
            deps,
            settings,
            plan: None,
            nodes: BTreeMap::new(),
            loaded: false,
            gates: BTreeMap::new(),
            groups: BTreeMap::new(),
            last_inventory: None,
            last_report: None,
            reported_problems: Vec::new(),
            logged_problems: Vec::new(),
            changed: true,
            name_counter: 0,
        }
    }

    /// Stand aller Knoten, die eas kennt.
    pub fn nodes(&self) -> Vec<NodeRecord> {
        self.nodes
            .values()
            .map(|node| node.record.clone())
            .collect()
    }

    /// Meldung zu einer Gruppe, wie sie die Weboberfläche zeigt.
    pub fn group_message(&self, name: &str) -> Option<String> {
        let state = self.groups.get(name)?;
        state.failure.clone().or_else(|| state.limit.clone())
    }

    pub async fn tick(&mut self) {
        let now = self.deps.clock.now();
        let mut problems: Vec<String> = Vec::new();

        match self.deps.groups.load().await {
            Ok(plan) => self.plan = Some(plan),
            Err(e) if self.plan.is_some() => {
                problems.push(format!(
                    "{e} Die Gruppen gelten weiter mit dem letzten Stand."
                ));
            }
            Err(e) => problems.push(format!("{e} eas wartet, bis die Gruppen lesbar sind.")),
        }
        let Some(plan) = self.plan.clone() else {
            self.log_problems(&problems);
            return;
        };
        problems.extend(plan.problems.iter().cloned());
        if !plan.present {
            problems.push(
                "In Consul stehen noch keine Knotengruppen. Speichere die Gruppen in control; bis dahin bleiben alle Server, wie sie sind.".into(),
            );
        }

        if !self.loaded {
            match self.deps.registry.load().await {
                Ok(records) => {
                    for record in records {
                        let dns_pending =
                            record.state == NodeState::Provisioning && record.cloud_id.is_some();
                        self.nodes.insert(
                            record.hostname.clone(),
                            Node {
                                record,
                                last_seen: now,
                                dns_pending,
                                dirty: false,
                                published: None,
                                message: None,
                                retire_asked: false,
                            },
                        );
                    }
                    self.loaded = true;
                }
                Err(e) => {
                    problems.push(format!(
                        "{e} eas ändert nichts, bis der Stand der Knoten lesbar ist."
                    ));
                    self.log_problems(&problems);
                    return;
                }
            }
        }

        self.inventory(now, &mut problems).await;
        self.follow();
        self.advance_nodes(&plan, now).await;
        self.scale_groups(&plan, now, &mut problems).await;
        self.follow();
        self.persist(&plan, now, &mut problems).await;
        self.log_problems(&problems);
        self.report(&plan, now, problems).await;
    }

    fn log_problems(&mut self, problems: &[String]) {
        for problem in problems {
            if !self.logged_problems.contains(problem) {
                warn!("{problem}");
            }
        }
        self.logged_problems = problems.to_vec();
    }

    fn gate_open(&self, key: &str, now: u64) -> bool {
        self.gates.get(key).is_none_or(|gate| gate.open(now))
    }

    /// Sperrt den Weg bis zum nächsten Versuch und liefert den Hinweis für die Meldung.
    fn gate_fail(&mut self, key: &str, now: u64) -> String {
        let backoff = self.settings.retry_backoff;
        self.gates
            .entry(key.to_owned())
            .or_insert_with(|| RetryGate::new(backoff))
            .fail(now);
        format!("Nächster Versuch in {} s.", backoff.as_secs())
    }

    fn gate_ok(&mut self, key: &str) {
        self.gates.remove(key);
    }

    fn fqdn(&self, hostname: &str) -> String {
        format!("{hostname}.{}", self.settings.edge_domain)
    }

    fn sample(&self, hostname: &str, now: u64) -> Option<Sample> {
        self.deps
            .stats
            .latest(hostname)
            .filter(|sample| now.saturating_sub(sample.at) <= self.settings.stats_max_age.as_secs())
    }

    fn follow(&self) {
        let measured: Vec<String> = self
            .nodes
            .values()
            .filter(|node| {
                node.record.cloud_id.is_some()
                    && matches!(
                        node.record.state,
                        NodeState::Provisioning
                            | NodeState::Ready
                            | NodeState::Active
                            | NodeState::Draining
                    )
            })
            .map(|node| node.record.hostname.clone())
            .collect();
        self.deps.stats.follow(&measured);
    }

    fn set_state(
        &mut self,
        hostname: &str,
        state: NodeState,
        cause: Option<DrainCause>,
        message: Option<String>,
        now: u64,
    ) {
        let Some(node) = self.nodes.get_mut(hostname) else {
            return;
        };
        info!(
            "{hostname}: {} → {}{}",
            node.record.state.as_str(),
            state.as_str(),
            message
                .as_ref()
                .map_or(String::new(), |m| format!(" ({m})"))
        );
        node.record.state = state;
        node.record.since = now;
        node.record.drain_cause = cause;
        node.message = message;
        node.dirty = true;
        if matches!(state, NodeState::Ready | NodeState::Active) {
            node.last_seen = now;
        }
        self.changed = true;
    }

    fn node_message(&mut self, hostname: &str, message: String) {
        if let Some(node) = self.nodes.get_mut(hostname) {
            if node.message.as_deref() != Some(message.as_str()) {
                warn!("{hostname}: {message}");
                node.message = Some(message);
                self.changed = true;
            }
        }
    }

    fn group_failed(&mut self, gate: &str, group: &str, reason: &str, now: u64) {
        let message = format!("{reason} {}", self.gate_fail(gate, now));
        let state = self.groups.entry(group.to_owned()).or_default();
        if state.failure.as_deref() != Some(message.as_str()) {
            warn!("Knotengruppe „{group}“: {message}");
            state.failure = Some(message);
            self.changed = true;
        }
    }

    /// Gleicht die bekannten Knoten mit den Servern beim Anbieter ab: Fremde mit unserem Label werden
    /// übernommen, verschwundene aufgeräumt. So entstehen nach einem Neustart keine doppelten Server.
    async fn inventory(&mut self, now: u64, problems: &mut Vec<String>) {
        let due = self
            .last_inventory
            .is_none_or(|at| now.saturating_sub(at) >= self.settings.cloud_sync_interval.as_secs());
        if !due || !self.gate_open(GATE_CLOUD, now) {
            return;
        }
        let listed = match self.deps.cloud.list_nodes().await {
            Ok(listed) => listed,
            Err(e) => {
                let retry = self.gate_fail(GATE_CLOUD, now);
                problems.push(format!("{e} {retry}"));
                return;
            }
        };
        self.gate_ok(GATE_CLOUD);
        self.last_inventory = Some(now);

        for server in &listed {
            match self.nodes.get_mut(&server.hostname) {
                Some(node) => {
                    if node.record.cloud_id.is_none()
                        && node.record.state == NodeState::Provisioning
                    {
                        node.record.cloud_id = Some(server.id.clone());
                        node.record.addresses = server.addresses.clone();
                        node.record.since = now;
                        node.dns_pending = true;
                        node.dirty = true;
                        self.changed = true;
                    }
                }
                None => {
                    info!(
                        "{}: beim Anbieter gefunden und übernommen (Gruppe „{}“).",
                        server.hostname, server.group
                    );
                    self.nodes.insert(
                        server.hostname.clone(),
                        Node {
                            record: NodeRecord {
                                hostname: server.hostname.clone(),
                                group: server.group.clone(),
                                cloud_id: Some(server.id.clone()),
                                addresses: server.addresses.clone(),
                                state: NodeState::Provisioning,
                                since: now,
                                drain_cause: None,
                            },
                            last_seen: now,
                            dns_pending: true,
                            dirty: true,
                            published: None,
                            message: Some("Beim Anbieter gefunden und übernommen.".into()),
                            retire_asked: false,
                        },
                    );
                    self.changed = true;
                }
            }
        }

        let vanished: Vec<String> = self
            .nodes
            .values()
            .filter(|node| {
                matches!(
                    node.record.state,
                    NodeState::Provisioning
                        | NodeState::Ready
                        | NodeState::Active
                        | NodeState::Draining
                ) && node
                    .record
                    .cloud_id
                    .as_ref()
                    .is_some_and(|id| !listed.iter().any(|server| &server.id == id))
            })
            .map(|node| node.record.hostname.clone())
            .collect();
        for hostname in vanished {
            self.set_state(
                &hostname,
                NodeState::Deprovisioning,
                None,
                Some("Der Server ist beim Anbieter verschwunden; eas räumt Namen und Zugangsdaten auf.".into()),
                now,
            );
        }
    }

    /// Die Reserve der Gruppe hat noch Platz für einen Server, der aus dem Draining zurückkommt.
    fn spare_room(&self, plan: &Plan, group: &str) -> bool {
        if !plan.present {
            return false;
        }
        let Some(group) = plan.groups.iter().find(|g| g.name == group) else {
            return false;
        };
        let waiting = self
            .nodes
            .values()
            .filter(|node| {
                node.record.group == group.name
                    && matches!(
                        node.record.state,
                        NodeState::Ready | NodeState::Provisioning
                    )
            })
            .count();
        waiting < group.max_spare as usize
    }

    async fn advance_nodes(&mut self, plan: &Plan, now: u64) {
        let hostnames: Vec<String> = self.nodes.keys().cloned().collect();
        for hostname in hostnames {
            let Some(node) = self.nodes.get(&hostname) else {
                continue;
            };
            let record = node.record.clone();
            let dns_pending = node.dns_pending;
            match (record.state, record.cloud_id.is_some()) {
                (NodeState::Provisioning, false) => {
                    self.create_server(plan, &hostname, now).await;
                    continue;
                }
                (NodeState::Deprovisioning, _) => {
                    if !self.releasing_listeners(&hostname, now) {
                        self.remove_server(plan, &hostname, now).await;
                    }
                    continue;
                }
                _ => {}
            }
            if record.state == NodeState::Provisioning && dns_pending {
                self.point_dns(&hostname, now).await;
            }

            let sample = self.sample(&hostname, now);
            let spare_room = self.spare_room(plan, &record.group);
            let Some(node) = self.nodes.get_mut(&hostname) else {
                continue;
            };
            if sample.is_some() {
                node.last_seen = now;
            }
            let context = Context {
                now,
                sample,
                silent_for: now.saturating_sub(node.last_seen),
                dns_pending: node.dns_pending,
                settings: plan.settings,
                provision_timeout: self.settings.provision_timeout.as_secs(),
                node_lost_after: self.settings.node_lost_after.as_secs(),
                spare_room,
            };
            match state_machine::step(&record, &context) {
                Step::Stay => {}
                Step::To { state, message } => self.set_state(&hostname, state, None, message, now),
                Step::Forget => self.forget(&hostname, now).await,
            }
        }
    }

    /// Ein Server, der entfernt wird, trennt zuerst seine Hörer: Erst mit dem Ende der Verbindung stehen sie im
    /// Zugriffsprotokoll. Liefert `true`, solange die Frist läuft, in der die Zeilen zu control gelangen.
    fn releasing_listeners(&mut self, hostname: &str, now: u64) -> bool {
        let flush = self.settings.retire_flush.as_secs();
        let Some(node) = self.nodes.get_mut(hostname) else {
            return false;
        };
        if flush == 0 || node.record.cloud_id.is_none() {
            return false;
        }
        if !node.retire_asked {
            node.retire_asked = true;
            self.deps.stats.retire(hostname);
        }
        now.saturating_sub(node.record.since) < flush
    }

    async fn point_dns(&mut self, hostname: &str, now: u64) {
        let Some(node) = self.nodes.get(hostname) else {
            return;
        };
        let addresses = node.record.addresses.clone();
        if addresses.is_empty() {
            self.node_message(
                hostname,
                "Der Anbieter nennt für den Server keine öffentliche Adresse; ohne sie erreicht ihn kein Hörer. Prüfe den Server beim Anbieter.".into(),
            );
            return;
        }
        if !self.gate_open(GATE_DNS, now) {
            return;
        }
        match self
            .deps
            .dns
            .upsert(&self.fqdn(hostname), RecordTarget::Addresses(addresses))
            .await
        {
            Ok(()) => {
                self.gate_ok(GATE_DNS);
                if let Some(node) = self.nodes.get_mut(hostname) {
                    node.dns_pending = false;
                }
            }
            Err(e) => {
                let retry = self.gate_fail(GATE_DNS, now);
                self.node_message(hostname, format!("{e} {retry}"));
            }
        }
    }

    /// Bestellt den Server zu einem Knoten, der noch keinen hat. Scheitert die Bestellung, bleibt der
    /// Knoten stehen und derselbe Name wird später erneut versucht.
    async fn create_server(&mut self, plan: &Plan, hostname: &str, now: u64) {
        let Some(node) = self.nodes.get(hostname) else {
            return;
        };
        let group_name = node.record.group.clone();
        let Some(group) = plan.groups.iter().find(|g| g.name == group_name).cloned() else {
            if plan.present && !plan.invalid.contains(&group_name) {
                // Die Gruppe gibt es nicht mehr und der Server wurde nie bestellt: Der Knoten entfällt.
                if self.deps.registry.remove(hostname).await.is_ok() {
                    self.nodes.remove(hostname);
                    self.changed = true;
                }
            }
            return;
        };
        let gate = format!("{GATE_CLOUD}:{group_name}");
        if !self.gate_open(&gate, now) {
            return;
        }
        let mut values = match self.deps.credentials.issue(hostname, &group_name).await {
            Ok(values) => values,
            Err(e) => {
                self.group_failed(&gate, &group_name, &e, now);
                return;
            }
        };
        values.extend(self.settings.template_values.clone());
        values.insert("HOSTNAME".to_owned(), hostname.to_owned());
        values.insert("EDGE_FQDN".to_owned(), self.fqdn(hostname));
        values.insert("NODE_GROUP".to_owned(), group_name.clone());
        let user_data = match cloud_init::render(&self.settings.cloud_init_template, &values) {
            Ok(user_data) => user_data,
            Err(e) => {
                self.group_failed(&gate, &group_name, &e, now);
                return;
            }
        };
        let spec = NodeSpec {
            hostname: hostname.to_owned(),
            group: group_name.clone(),
            server_type: group.server_type.clone(),
            location: group.location.clone(),
            user_data,
        };
        match self.deps.cloud.create_node(&spec).await {
            Ok(server) => {
                info!(
                    "{hostname}: Server bestellt (Gruppe „{group_name}“, {} in {}).",
                    group.server_type, group.location
                );
                self.gate_ok(&gate);
                if let Some(state) = self.groups.get_mut(&group_name) {
                    state.failure = None;
                }
                if let Some(node) = self.nodes.get_mut(hostname) {
                    node.record.cloud_id = Some(server.id);
                    node.record.addresses = server.addresses;
                    node.record.since = now;
                    node.dns_pending = true;
                    node.dirty = true;
                }
                self.changed = true;
            }
            Err(e) => self.group_failed(&gate, &group_name, &e.message, now),
        }
    }

    /// Löscht den Server, lenkt den Namen auf den Verteiler und macht die Zugangsdaten ungültig.
    /// Jeder Teil lässt sich wiederholen; scheitert einer, geht es beim nächsten Versuch dort weiter.
    async fn remove_server(&mut self, plan: &Plan, hostname: &str, now: u64) {
        let Some(node) = self.nodes.get(hostname) else {
            return;
        };
        if let Some(id) = node.record.cloud_id.clone() {
            if !self.gate_open(GATE_CLOUD, now) {
                return;
            }
            if let Err(e) = self.deps.cloud.delete_node(&id).await {
                let retry = self.gate_fail(GATE_CLOUD, now);
                self.node_message(hostname, format!("{e} {retry}"));
                return;
            }
        }
        if !self.gate_open(GATE_DNS, now) {
            return;
        }
        let fqdn = self.fqdn(hostname);
        let pointed = if plan.settings.dns_redirect_duration.is_zero() {
            self.deps.dns.delete(&fqdn).await
        } else {
            let target = RecordTarget::Cname(self.settings.dns_redirect_target.clone());
            self.deps.dns.upsert(&fqdn, target).await
        };
        if let Err(e) = pointed {
            let retry = self.gate_fail(GATE_DNS, now);
            self.node_message(hostname, format!("{e} {retry}"));
            return;
        }
        if !self.gate_open(GATE_CONTROL, now) {
            return;
        }
        if let Err(e) = self.deps.credentials.revoke(hostname).await {
            let retry = self.gate_fail(GATE_CONTROL, now);
            self.node_message(hostname, format!("{e} {retry}"));
            return;
        }
        self.set_state(
            hostname,
            NodeState::Deprovisioned,
            None,
            Some("Entfernt; der Name zeigt für die Frist auf den Verteiler.".into()),
            now,
        );
    }

    /// Nach der Frist verschwinden der DNS-Eintrag und der Knoten.
    async fn forget(&mut self, hostname: &str, now: u64) {
        if !self.gate_open(GATE_DNS, now) {
            return;
        }
        if let Err(e) = self.deps.dns.delete(&self.fqdn(hostname)).await {
            let retry = self.gate_fail(GATE_DNS, now);
            self.node_message(hostname, format!("{e} {retry}"));
            return;
        }
        match self.deps.registry.remove(hostname).await {
            Ok(()) => {
                info!("{hostname}: Frist abgelaufen, Name und Eintrag entfernt.");
                self.nodes.remove(hostname);
                self.changed = true;
            }
            Err(e) => self.node_message(hostname, e),
        }
    }

    fn views(&self, group: &str, now: u64) -> Vec<NodeView> {
        self.nodes
            .values()
            .filter(|node| node.record.group == group)
            .map(|node| {
                let sample = self.sample(&node.record.hostname, now);
                NodeView {
                    hostname: node.record.hostname.clone(),
                    state: node.record.state,
                    drain_cause: node.record.drain_cause,
                    tx_bps: sample.map(|s| s.tx_bps),
                    rx_bps: sample.map(|s| s.rx_bps),
                    listeners: sample.map(|s| s.listeners),
                    since: node.record.since,
                }
            })
            .collect()
    }

    async fn scale_groups(&mut self, plan: &Plan, now: u64, problems: &mut Vec<String>) {
        if !plan.present {
            return;
        }
        let orphans: Vec<(String, NodeState)> = self
            .nodes
            .values()
            .filter(|node| {
                !plan.groups.iter().any(|g| g.name == node.record.group)
                    && !plan.invalid.contains(&node.record.group)
                    && matches!(
                        node.record.state,
                        NodeState::Provisioning | NodeState::Ready | NodeState::Active
                    )
                    && node.record.cloud_id.is_some()
            })
            .map(|node| (node.record.hostname.clone(), node.record.state))
            .collect();
        for (hostname, state) in orphans {
            if state == NodeState::Active {
                self.set_state(
                    &hostname,
                    NodeState::Draining,
                    Some(DrainCause::Termination),
                    Some("Die Knotengruppe gibt es nicht mehr; der Server nimmt keine neuen Hörer an.".into()),
                    now,
                );
            } else {
                self.set_state(
                    &hostname,
                    NodeState::Deprovisioning,
                    None,
                    Some("Die Knotengruppe gibt es nicht mehr; der Server wird entfernt.".into()),
                    now,
                );
            }
        }

        for group in &plan.groups {
            let views = self.views(&group.name, now);
            let cooldown = self.settings.scale_cooldown.as_secs();
            let cooling_down = self
                .groups
                .get(&group.name)
                .and_then(|state| state.last_scale_at)
                .is_some_and(|at| now.saturating_sub(at) < cooldown);
            let assessment = scaler::assess(group, &views, cooling_down);

            let limit = assessment.at_limit.then(|| {
                format!(
                    "Die Gruppe „{}“ braucht einen weiteren Server{}, hat aber ihre Höchstzahl von {} erreicht. Erhöhe die Höchstzahl der Gruppe in control oder wähle einen größeren Servertyp.",
                    group.name,
                    assessment.usage_percent.map_or(String::new(), |usage| format!(
                        " (Auslastung {usage} %, Schwelle {} %)",
                        group.scale_up_percent
                    )),
                    group.max_nodes
                )
            });
            let state = self.groups.entry(group.name.clone()).or_default();
            state.usage_percent = assessment.usage_percent;
            if state.limit != limit {
                if let Some(message) = &limit {
                    warn!("{message}");
                }
                state.limit = limit;
                self.changed = true;
            }

            for decision in assessment.decisions {
                match decision {
                    Decision::Activate(hostname) | Decision::Reactivate(hostname) => {
                        self.set_state(&hostname, NodeState::Active, None, None, now);
                        self.groups.entry(group.name.clone()).or_default().last_scale_at = Some(now);
                    }
                    Decision::Drain(hostname) => {
                        self.set_state(
                            &hostname,
                            NodeState::Draining,
                            Some(DrainCause::Scaling),
                            Some("Die Gruppe braucht weniger Server; dieser nimmt keine neuen Hörer mehr an.".into()),
                            now,
                        );
                        self.groups.entry(group.name.clone()).or_default().last_scale_at = Some(now);
                    }
                    Decision::RemoveSpare(hostname) => self.set_state(
                        &hostname,
                        NodeState::Deprovisioning,
                        None,
                        Some("Die Reserve der Gruppe ist größer als eingestellt; der Server wird entfernt.".into()),
                        now,
                    ),
                    Decision::Provision => self.order_server(plan, group, now, problems).await,
                }
            }
        }
    }

    /// Legt einen neuen Knoten an, sichert ihn und bestellt gleich den Server dazu.
    async fn order_server(
        &mut self,
        plan: &Plan,
        group: &NodeGroup,
        now: u64,
        problems: &mut Vec<String>,
    ) {
        let hostname = loop {
            self.name_counter += 1;
            let candidate = format!(
                "{}-{}-{:x}{:02x}",
                self.settings.edge_name_prefix,
                group.name,
                now & 0x00ff_ffff,
                self.name_counter & 0xff
            );
            if !self.nodes.contains_key(&candidate) {
                break candidate;
            }
        };
        let record = NodeRecord {
            hostname: hostname.clone(),
            group: group.name.clone(),
            cloud_id: None,
            addresses: Vec::new(),
            state: NodeState::Provisioning,
            since: now,
            drain_cause: None,
        };
        // Erst sichern, dann bestellen: Bricht eas dazwischen ab, findet es den Knoten wieder und
        // bestellt denselben Namen, statt einen zweiten Server anzulegen.
        if let Err(e) = self.deps.registry.save(&record).await {
            if !problems.contains(&e) {
                problems.push(e);
            }
            return;
        }
        info!("{hostname}: neuer Knoten für die Gruppe „{}“.", group.name);
        self.nodes.insert(
            hostname.clone(),
            Node {
                record,
                last_seen: now,
                dns_pending: false,
                dirty: false,
                published: None,
                message: None,
                retire_asked: false,
            },
        );
        self.changed = true;
        self.create_server(plan, &hostname, now).await;
    }

    /// Sichert geänderte Knoten in Consul und meldet dem Verteiler Zustand und Last.
    async fn persist(&mut self, plan: &Plan, now: u64, problems: &mut Vec<String>) {
        let hostnames: Vec<String> = self.nodes.keys().cloned().collect();
        for hostname in hostnames {
            let Some(node) = self.nodes.get(&hostname) else {
                continue;
            };
            let record = node.record.clone();
            if node.dirty {
                match self.deps.registry.save(&record).await {
                    Ok(()) => {
                        if let Some(node) = self.nodes.get_mut(&hostname) {
                            node.dirty = false;
                        }
                    }
                    Err(e) => {
                        if !problems.contains(&e) {
                            problems.push(e);
                        }
                        continue;
                    }
                }
            }
            let sample = self.sample(&hostname, now);
            let publication = if record.state.is_published() {
                Publication {
                    capacity_tx_bps: plan
                        .groups
                        .iter()
                        .find(|g| g.name == record.group)
                        .map_or(0, NodeGroup::capacity_tx_bps),
                    // Auf ganze Mbit/s gerundet, damit nicht jede Messung eine Meldung auslöst.
                    tx_bps: sample.map(|s| s.tx_bps / 1_000_000 * 1_000_000),
                    listeners: sample.map(|s| s.listeners),
                }
            } else {
                Publication::default()
            };
            let wanted = (record.state, publication);
            let current = self.nodes.get(&hostname).and_then(|node| node.published);
            if current != Some(wanted) {
                match self.deps.registry.publish(&record, &publication).await {
                    Ok(()) => {
                        if let Some(node) = self.nodes.get_mut(&hostname) {
                            node.published = Some(wanted);
                        }
                    }
                    Err(e) => {
                        if !problems.contains(&e) {
                            problems.push(e);
                        }
                    }
                }
            }
        }
    }

    fn snapshot(&self, plan: &Plan, now: u64, problems: Vec<String>) -> Snapshot {
        let nodes = self
            .nodes
            .values()
            .map(|node| {
                let sample = self.sample(&node.record.hostname, now);
                NodeReport {
                    hostname: node.record.hostname.clone(),
                    group: node.record.group.clone(),
                    state: node.record.state,
                    since: node.record.since,
                    addresses: node.record.addresses.clone(),
                    tx_bps: sample.map(|s| s.tx_bps),
                    rx_bps: sample.map(|s| s.rx_bps),
                    listeners: sample.map(|s| s.listeners),
                    mounts: sample.and_then(|_| self.deps.stats.mounts(&node.record.hostname)),
                    message: node.message.clone(),
                }
            })
            .collect();
        let groups = plan
            .groups
            .iter()
            .map(|group| {
                let count = |state: NodeState| {
                    let found = self
                        .nodes
                        .values()
                        .filter(|node| {
                            node.record.group == group.name && node.record.state == state
                        })
                        .count();
                    u32::try_from(found).unwrap_or(u32::MAX)
                };
                GroupReport {
                    name: group.name.clone(),
                    provisioning: count(NodeState::Provisioning),
                    ready: count(NodeState::Ready),
                    active: count(NodeState::Active),
                    draining: count(NodeState::Draining),
                    usage_percent: self.groups.get(&group.name).and_then(|s| s.usage_percent),
                    message: self.group_message(&group.name),
                }
            })
            .collect();
        Snapshot {
            sent_at: now,
            nodes,
            groups,
            problems,
        }
    }

    /// Schickt den Stand an control: sofort nach einer Änderung, sonst im eingestellten Abstand.
    async fn report(&mut self, plan: &Plan, now: u64, problems: Vec<String>) {
        let interval = self.settings.report_interval.as_secs();
        let due = self.changed
            || problems != self.reported_problems
            || self
                .last_report
                .is_none_or(|at| now.saturating_sub(at) >= interval);
        if !due || !self.gate_open(GATE_CONTROL, now) {
            return;
        }
        let snapshot = self.snapshot(plan, now, problems.clone());
        match self.deps.events.report(&snapshot).await {
            Ok(()) => {
                self.gate_ok(GATE_CONTROL);
                self.last_report = Some(now);
                self.reported_problems = problems;
                self.changed = false;
            }
            Err(e) => {
                let retry = self.gate_fail(GATE_CONTROL, now);
                warn!("{e} Die Weboberfläche zeigt bis dahin den letzten Stand der Edges. {retry}");
            }
        }
    }
}
