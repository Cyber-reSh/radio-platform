//! balancer: nimmt Hörer an allen Adressen der Sender an (Plattform-Host, eigene Hosts, Altports) und
//! schickt sie zum Stream. Die Tabelle dazu kommt aus control und liegt zusätzlich als Datei bereit.

pub mod config;
pub mod edge;
pub mod edge_pool;
pub mod hls;
pub mod hls_files;
pub mod http;
pub mod ingest;
pub mod ingest_guard;
pub mod proxy_protocol;
pub mod refresh;
pub mod routing;
