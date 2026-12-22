//! standby-feeder: hält die Hörer eines Mounts, während der Encoder neu startet. Je Mount aus dem Verzeichnis
//! des Encoders speist er eine kurze Stille-Datei in Echtzeit als Ausweich-Quelle in Icecast, trägt die
//! Mount-Abschnitte in dessen Konfiguration ein und lädt Icecast bei Änderungen neu. Fällt der Speiser aus,
//! verhält sich Icecast wie ohne ihn: Endet eine Quelle, trennt Icecast ihre Hörer.

pub mod config;
pub mod feed;
pub mod frames;
pub mod icecast;
pub mod manifest;
pub mod mounts;
pub mod supervisor;
