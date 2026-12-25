//! Zustandsmaschine eines Edge-Servers nach `docs/node-controller-state-machine.dot` aus grosp-eas.
//! Neu ist das Ende von Draining: erst unter der Hörerschwelle oder nach der Höchstwartezeit.
//!
//! Die Schritte mit Wirkung nach außen (Server bestellen, Server löschen, DNS setzen) führt der Abgleich
//! aus; diese Datei entscheidet nur, wohin ein Knoten als Nächstes geht.

use super::{DrainCause, NodeRecord, NodeState};
use crate::node_groups::EdgeSettings;
use crate::stats::Sample;

#[derive(Debug, Clone, Copy)]
pub struct Context {
    pub now: u64,
    /// Aktueller Messwert; fehlt, wenn der Knoten gerade nichts meldet.
    pub sample: Option<Sample>,
    /// So lange kam kein Messwert (Sekunden).
    pub silent_for: u64,
    /// Der DNS-Eintrag des Knotens steht noch aus.
    pub dns_pending: bool,
    pub settings: EdgeSettings,
    pub provision_timeout: u64,
    pub node_lost_after: u64,
    /// Die Reserve der Gruppe hat noch Platz für einen Server.
    pub spare_room: bool,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum Step {
    Stay,
    To {
        state: NodeState,
        message: Option<String>,
    },
    /// Die Frist nach dem Abbau ist vorbei: Name und Eintrag verschwinden.
    Forget,
}

pub fn step(record: &NodeRecord, context: &Context) -> Step {
    let age = context.now.saturating_sub(record.since);
    let to = |state: NodeState, message: Option<String>| Step::To { state, message };
    let lost = || {
        to(
            NodeState::Deprovisioning,
            Some(format!(
                "Der Server meldet seit {} s keine Werte und wird entfernt. Prüfe, ob er beim Anbieter läuft und sein Messdienst erreichbar ist.",
                context.silent_for
            )),
        )
    };
    match record.state {
        NodeState::Provisioning => {
            if record.cloud_id.is_none() {
                Step::Stay
            } else if context.sample.is_some() && !context.dns_pending {
                to(NodeState::Ready, None)
            } else if age >= context.provision_timeout {
                to(
                    NodeState::Deprovisioning,
                    Some(format!(
                        "Der Server hat sich {age} s nach dem Start nicht gemeldet und wird entfernt. Prüfe die cloud-init-Vorlage und das Protokoll des Servers beim Anbieter."
                    )),
                )
            } else {
                Step::Stay
            }
        }
        NodeState::Ready | NodeState::Active => {
            if context.silent_for >= context.node_lost_after {
                lost()
            } else {
                Step::Stay
            }
        }
        NodeState::Draining => {
            let threshold = context.settings.drain_listener_threshold;
            let limit = context.settings.drain_max_duration.as_secs();
            let empty = context
                .sample
                .is_some_and(|sample| sample.listeners < threshold);
            if context.silent_for >= context.node_lost_after {
                lost()
            } else if !empty && age < limit {
                Step::Stay
            } else if record.drain_cause == Some(DrainCause::Scaling) && context.spare_room {
                to(
                    NodeState::Ready,
                    Some("Zurück in der Reserve der Gruppe.".into()),
                )
            } else if empty {
                to(
                    NodeState::Deprovisioning,
                    Some(format!(
                        "Weniger als {threshold} Hörer sind verbunden; der Server wird entfernt."
                    )),
                )
            } else {
                to(
                    NodeState::Deprovisioning,
                    Some(format!(
                        "Die Höchstwartezeit von {limit} s ist abgelaufen; der Server wird entfernt."
                    )),
                )
            }
        }
        NodeState::Deprovisioning => Step::Stay,
        NodeState::Deprovisioned => {
            if age >= context.settings.dns_redirect_duration.as_secs() {
                Step::Forget
            } else {
                Step::Stay
            }
        }
    }
}
