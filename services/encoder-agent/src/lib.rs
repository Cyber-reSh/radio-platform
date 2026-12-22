//! encoder-agent: holt die Liquidsoap-Skripte aller Sender aus control, legt sie ab und hält je Sender einen
//! Liquidsoap-Prozess am Laufen. Fällt control aus, laufen die Sender mit dem letzten Stand weiter.

pub mod agent;
pub mod config;
pub mod runner;
pub mod sound;
pub mod standby;
pub mod status;
pub mod sync;
