//! Anbieter für DNS. Ein Edge bekommt seine Adressen; nach dem Abbau zeigt sein Name auf den Verteiler.

pub mod cloudflare;
pub mod mock;

use crate::error::ProviderError;
use async_trait::async_trait;
use std::net::IpAddr;

#[derive(Debug, Clone, PartialEq, Eq)]
pub enum RecordTarget {
    Addresses(Vec<IpAddr>),
    Cname(String),
}

#[async_trait]
pub trait DnsProvider: Send + Sync {
    /// Setzt die Einträge des Namens auf genau dieses Ziel.
    async fn upsert(&self, name: &str, target: RecordTarget) -> Result<(), ProviderError>;
    /// Entfernt alle Adress- und CNAME-Einträge des Namens.
    async fn delete(&self, name: &str) -> Result<(), ProviderError>;
}
