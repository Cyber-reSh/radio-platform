//! Skalierung einer Knotengruppe nach Bandbreite, nach dem Vorbild von grosp-eas: erst die Mindestzahl
//! aktiver Server, dann die Auslastung, dann die Reserve. Je Abgleich höchstens ein Schritt je Richtung.

use super::NodeGroup;
use crate::node::{DrainCause, NodeState};

/// Was die Skalierung von einem Server wissen muss.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct NodeView {
    pub hostname: String,
    pub state: NodeState,
    pub drain_cause: Option<DrainCause>,
    pub tx_bps: Option<u64>,
    pub rx_bps: Option<u64>,
    pub listeners: Option<u32>,
    pub since: u64,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum Decision {
    /// Ein Server aus der Reserve bekommt Hörer.
    Activate(String),
    /// Ein Server im Draining bekommt wieder Hörer; das geht vor einem neuen Server.
    Reactivate(String),
    /// Ein neuer Server wird bestellt.
    Provision,
    /// Ein aktiver Server nimmt keine neuen Hörer mehr an.
    Drain(String),
    /// Ein Server der Reserve wird entfernt.
    RemoveSpare(String),
}

#[derive(Debug, Clone, PartialEq, Eq, Default)]
pub struct Assessment {
    /// Auslastung der aktiven Server in Prozent; fehlt ohne aktiven Server.
    pub usage_percent: Option<u32>,
    pub decisions: Vec<Decision>,
    /// Die Gruppe bräuchte einen weiteren Server, hat aber ihre Höchstzahl erreicht.
    pub at_limit: bool,
}

/// Auslastung, wenn `servers` Server die Last der aktiven tragen. Ein Server ohne Messwert zählt mit
/// halber Kapazität.
fn load_percent(group: &NodeGroup, active: &[&NodeView], servers: usize) -> u32 {
    if servers == 0 {
        return 0;
    }
    let percent = |used: u64, capacity: u64| {
        let share = u128::from(used) * 100 / (u128::from(capacity.max(1)) * servers as u128);
        u32::try_from(share).unwrap_or(u32::MAX)
    };
    let tx: u64 = active
        .iter()
        .map(|node| node.tx_bps.unwrap_or(group.capacity_tx_bps() / 2))
        .sum();
    let rx: u64 = active
        .iter()
        .map(|node| node.rx_bps.unwrap_or(group.capacity_rx_bps() / 2))
        .sum();
    percent(tx, group.capacity_tx_bps()).max(percent(rx, group.capacity_rx_bps()))
}

/// Bewertet eine Gruppe. `cooling_down` ist wahr, solange die letzte Änderung der aktiven Server noch
/// wirkt; die Mindestzahl aktiver Server gilt trotzdem sofort.
pub fn assess(group: &NodeGroup, nodes: &[NodeView], cooling_down: bool) -> Assessment {
    let in_state = |state: NodeState| nodes.iter().filter(move |node| node.state == state);
    let active: Vec<&NodeView> = in_state(NodeState::Active).collect();
    let ready: Vec<&NodeView> = in_state(NodeState::Ready).collect();
    let provisioning = in_state(NodeState::Provisioning).count();
    let total = active.len() + ready.len() + provisioning + in_state(NodeState::Draining).count();
    let max_nodes = group.max_nodes as usize;

    let usage = (!active.is_empty()).then(|| load_percent(group, &active, active.len()));
    let below_minimum = active.len() < group.min_active as usize;
    let overloaded = usage.is_some_and(|percent| percent > u32::from(group.scale_up_percent));
    let wants_more = below_minimum || overloaded;

    let mut decisions = Vec::new();
    let mut at_limit = false;
    let mut activated = false;
    let mut ordered = false;

    if below_minimum || (overloaded && !cooling_down) {
        let returning = nodes
            .iter()
            .filter(|node| {
                node.state == NodeState::Draining && node.drain_cause == Some(DrainCause::Scaling)
            })
            .max_by_key(|node| (node.listeners.unwrap_or(0), node.since));
        if let Some(node) = returning {
            decisions.push(Decision::Reactivate(node.hostname.clone()));
        } else if let Some(node) = ready.iter().min_by_key(|node| (node.since, &node.hostname)) {
            decisions.push(Decision::Activate(node.hostname.clone()));
            activated = true;
        } else if provisioning == 0 {
            if total < max_nodes {
                decisions.push(Decision::Provision);
                ordered = true;
            } else {
                at_limit = true;
            }
        }
    } else if !wants_more
        && !cooling_down
        && active.len() > group.min_active as usize
        && usage.is_some_and(|percent| percent < u32::from(group.scale_down_percent))
    {
        // Nur abbauen, wenn die übrigen Server die Last tragen, ohne gleich wieder zu wachsen.
        let remaining = active.len() - 1;
        if load_percent(group, &active, remaining) < u32::from(group.scale_up_percent) {
            let quietest = active
                .iter()
                .min_by_key(|node| (node.listeners.unwrap_or(u32::MAX), &node.hostname));
            if let Some(node) = quietest {
                decisions.push(Decision::Drain(node.hostname.clone()));
            }
        }
    }

    let spare = ready.len() - usize::from(activated) + provisioning + usize::from(ordered);
    if spare < group.min_spare as usize && !ordered && total < max_nodes {
        decisions.push(Decision::Provision);
    } else if !wants_more && ready.len() > group.max_spare as usize {
        if let Some(node) = ready.iter().max_by_key(|node| (node.since, &node.hostname)) {
            decisions.push(Decision::RemoveSpare(node.hostname.clone()));
        }
    }

    Assessment {
        usage_percent: usage,
        decisions,
        at_limit,
    }
}
