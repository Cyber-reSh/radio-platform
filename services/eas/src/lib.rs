//! Edge Auto Scaler: startet und entfernt Edge-Server je Knotengruppe nach Bandbreite.
//! Vorlage ist grosp-eas von peaceman; statt Aktoren läuft hier ein Abgleich im festen Takt.

pub mod clock;
pub mod cloud_init;
pub mod cloud_provider;
pub mod config;
pub mod consul;
pub mod control;
pub mod dns_provider;
pub mod error;
pub mod node;
pub mod node_groups;
pub mod reconciler;
pub mod retry;
pub mod stats;
