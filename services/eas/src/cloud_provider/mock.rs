//! Attrappe für Tests und den lokalen Lauf: hält Server im Speicher und zählt die Aufrufe.

use super::{CloudNode, CloudProvider, NodeSpec};
use crate::error::ProviderError;
use async_trait::async_trait;
use std::net::{IpAddr, Ipv4Addr};
use std::sync::Mutex;

#[derive(Default)]
struct State {
    nodes: Vec<CloudNode>,
    created: Vec<NodeSpec>,
    deleted: Vec<String>,
    next_id: u32,
    create_attempts: u32,
    failure: Option<ProviderError>,
    create_failure: Option<ProviderError>,
}

#[derive(Default)]
pub struct MockCloud {
    state: Mutex<State>,
}

impl MockCloud {
    pub fn new() -> Self {
        Self::default()
    }

    fn state(&self) -> std::sync::MutexGuard<'_, State> {
        self.state.lock().unwrap_or_else(|e| e.into_inner())
    }

    /// Jeder weitere Aufruf scheitert mit diesem Fehler, bis `heal` ihn aufhebt.
    pub fn fail_with(&self, error: ProviderError) {
        self.state().failure = Some(error);
    }

    /// Nur Bestellungen scheitern mit diesem Fehler, etwa weil das Limit des Projekts erreicht ist.
    pub fn fail_creates_with(&self, error: ProviderError) {
        self.state().create_failure = Some(error);
    }

    pub fn heal(&self) {
        let mut state = self.state();
        state.failure = None;
        state.create_failure = None;
    }

    /// Wie oft eas einen Server bestellen wollte, auch vergeblich.
    pub fn create_attempts(&self) -> u32 {
        self.state().create_attempts
    }

    /// Stellt einen Server hin, den es beim Anbieter schon gibt (Neustart von eas).
    pub fn insert(&self, node: CloudNode) {
        self.state().nodes.push(node);
    }

    pub fn nodes(&self) -> Vec<CloudNode> {
        self.state().nodes.clone()
    }

    pub fn created(&self) -> Vec<NodeSpec> {
        self.state().created.clone()
    }

    pub fn deleted(&self) -> Vec<String> {
        self.state().deleted.clone()
    }
}

#[async_trait]
impl CloudProvider for MockCloud {
    async fn create_node(&self, spec: &NodeSpec) -> Result<CloudNode, ProviderError> {
        let mut state = self.state();
        state.create_attempts += 1;
        if let Some(error) = state.failure.as_ref().or(state.create_failure.as_ref()) {
            return Err(error.clone());
        }
        state.next_id += 1;
        let number = state.next_id;
        let node = CloudNode {
            id: format!("mock-{number}"),
            hostname: spec.hostname.clone(),
            group: spec.group.clone(),
            addresses: vec![IpAddr::V4(Ipv4Addr::new(
                192,
                0,
                2,
                u8::try_from(number % 250).unwrap_or(1),
            ))],
        };
        state.created.push(spec.clone());
        state.nodes.push(node.clone());
        Ok(node)
    }

    async fn delete_node(&self, id: &str) -> Result<(), ProviderError> {
        let mut state = self.state();
        if let Some(error) = &state.failure {
            return Err(error.clone());
        }
        state.nodes.retain(|node| node.id != id);
        state.deleted.push(id.to_owned());
        Ok(())
    }

    async fn list_nodes(&self) -> Result<Vec<CloudNode>, ProviderError> {
        let state = self.state();
        match &state.failure {
            Some(error) => Err(error.clone()),
            None => Ok(state.nodes.clone()),
        }
    }
}
