//! Anbieter für Server. Jeder Edge trägt die Labels `radio-platform=edge` und `node-group=<Gruppe>`;
//! daran findet eas seine Server nach einem Neustart wieder.

pub mod hetzner;
pub mod mock;

use crate::error::ProviderError;
use async_trait::async_trait;
use std::net::IpAddr;

pub const LABEL_ROLE: &str = "radio-platform";
pub const LABEL_ROLE_EDGE: &str = "edge";
pub const LABEL_GROUP: &str = "node-group";

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct NodeSpec {
    pub hostname: String,
    pub group: String,
    pub server_type: String,
    pub location: String,
    pub user_data: String,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct CloudNode {
    /// Kennung beim Anbieter.
    pub id: String,
    pub hostname: String,
    /// Knotengruppe aus dem Label; leer, wenn der Server keins trägt.
    pub group: String,
    pub addresses: Vec<IpAddr>,
}

#[async_trait]
pub trait CloudProvider: Send + Sync {
    async fn create_node(&self, spec: &NodeSpec) -> Result<CloudNode, ProviderError>;
    /// Ein Server, den es beim Anbieter schon nicht mehr gibt, gilt als gelöscht.
    async fn delete_node(&self, id: &str) -> Result<(), ProviderError>;
    /// Alle Server mit dem Label `radio-platform=edge`.
    async fn list_nodes(&self) -> Result<Vec<CloudNode>, ProviderError>;
}
