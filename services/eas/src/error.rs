//! Fehler der Anbieter (Cloud, DNS) als Meldung für Betreiber: Ursache und nächster Schritt.

use std::fmt;

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum ErrorKind {
    /// Der Anbieter legt nichts mehr an: Limit des Projekts oder kein Platz am Standort.
    Limit,
    /// Der Anbieter antwortet gerade nicht oder bremst.
    Unavailable,
    /// Zugangsdaten fehlen, sind falsch oder haben zu wenig Rechte.
    Auth,
    /// Der Anbieter lehnt die Anfrage inhaltlich ab.
    Rejected,
}

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct ProviderError {
    pub kind: ErrorKind,
    pub message: String,
}

impl ProviderError {
    pub fn new(kind: ErrorKind, message: impl Into<String>) -> Self {
        Self {
            kind,
            message: message.into(),
        }
    }
}

impl fmt::Display for ProviderError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(&self.message)
    }
}

impl std::error::Error for ProviderError {}

/// Antworttext eines fremden Dienstes für eine Meldung: eine Zeile, höchstens 160 Zeichen.
pub fn brief(text: &str) -> String {
    let line = text.split_whitespace().collect::<Vec<_>>().join(" ");
    if line.chars().count() <= 160 {
        line
    } else {
        format!("{}…", line.chars().take(160).collect::<String>())
    }
}

/// Grund eines Netzwerkfehlers in Worten.
pub fn network_reason(error: &reqwest::Error) -> &'static str {
    if error.is_timeout() {
        "Zeitüberschreitung"
    } else if error.is_connect() {
        "keine Verbindung"
    } else {
        "Übertragung abgebrochen"
    }
}
