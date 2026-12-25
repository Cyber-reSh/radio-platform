//! nss: Messdienst eines Edge-Servers. Liest die Bandbreite aus den Zählern der Netzwerkkarte und die Hörer aus dem
//! lokalen Icecast und meldet beides als gRPC-Strom. Die Skalierung (`eas`) entscheidet danach über die Edges.
//! Vorlage: grosp-nss von peaceman.

pub mod config;
pub mod counters;
pub mod listeners;
pub mod query;
pub mod sampler;
pub mod service;
