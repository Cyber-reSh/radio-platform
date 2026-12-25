//! Lastgenerator: Hörer, die einen Stream abrufen wie ein Player. Sie folgen Weiterleitungen des Verteilers, verbinden
//! sich nach einem Abbruch neu und zählen, wie oft und wie lange der Ton aussetzt. Zeigt die Adresse auf eine Liste
//! (….m3u8), rufen sie den Sender über HLS ab wie Zuschauer eines Bildes: Hauptliste, Medienliste, jedes Segment einmal.

pub mod config;
pub mod plan;
pub mod run;
