//! Klangwerte: Datei für den Start und Befehle an den Steuer-Socket des laufenden Liquidsoap-Prozesses.
//! Das Skript liest die Datei aus `ENCODER_SOUND_FILE` und öffnet den Socket unter `ENCODER_CONTROL_SOCKET`.

use serde_json::Value;
use std::fmt;
use std::io;
use std::path::{Path, PathBuf};
use std::time::Duration;

/// Größte Antwort des Sockets in Byte. Messwerte und Zustände passen weit darunter.
const MAX_REPLY_BYTES: usize = 1 << 20;

/// Aktionen, die das Skript unter `sound.preview` kennt.
pub const PREVIEW_ACTIONS: [&str; 5] = ["start", "stop", "status", "original", "processed"];

/// Datei mit den Klangwerten neben dem Skript: `<sender>.sound.json`.
pub fn sound_path(script: &Path) -> PathBuf {
    script.with_extension("sound.json")
}

/// Steuer-Socket neben dem Skript: `<sender>.sock`.
pub fn socket_path(script: &Path) -> PathBuf {
    script.with_extension("sock")
}

/// Befehl, der die Werte im laufenden Prozess setzt. JSON ohne Zeilenumbruch, weil der Socket zeilenweise liest.
pub fn apply_line(sound: &Value) -> String {
    format!("sound.apply {sound}")
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub enum SoundError {
    /// Der Sender steht nicht in der Liste dieses Encoders.
    Unknown(String),
    /// Der Prozess läuft nicht oder sein Socket ist noch nicht offen.
    NotRunning(String),
    /// Liquidsoap hat den Befehl mit `error …` abgelehnt.
    Rejected(String),
    /// Die Anfrage selbst passt nicht.
    Invalid(String),
    /// Der Socket antwortet nicht oder nicht lesbar.
    Socket { station: String, reason: String },
    /// Die Datei für den Start ließ sich nicht schreiben.
    File { path: String, reason: String },
}

impl SoundError {
    pub fn status(&self) -> u16 {
        match self {
            Self::Unknown(_) => 404,
            Self::NotRunning(_) => 409,
            Self::Rejected(_) | Self::Invalid(_) => 422,
            Self::Socket { .. } => 502,
            Self::File { .. } => 500,
        }
    }

    pub fn code(&self) -> &'static str {
        match self {
            Self::Unknown(_) => "unknown_station",
            Self::NotRunning(_) => "not_running",
            Self::Rejected(_) => "rejected",
            Self::Invalid(_) => "invalid_request",
            Self::Socket { .. } => "socket_failed",
            Self::File { .. } => "file_failed",
        }
    }
}

impl fmt::Display for SoundError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::Unknown(station) => write!(f, "Der Sender „{station}“ läuft auf diesem Encoder nicht. Prüfe, ob er in control aktiv ist; der nächste Abgleich holt ihn dann."),
            Self::NotRunning(station) => write!(f, "Liquidsoap für {station} läuft gerade nicht oder startet neu. Die Werte gelten mit dem nächsten Start; versuche es gleich noch einmal."),
            Self::Rejected(reason) => write!(f, "Liquidsoap hat den Befehl abgelehnt: {reason}"),
            Self::Invalid(reason) => f.write_str(reason),
            Self::Socket { station, reason } => write!(f, "Liquidsoap für {station} antwortet nicht auf dem Steuer-Socket ({reason}). Der Sender läuft weiter; prüfe das Protokoll des Encoders."),
            Self::File { path, reason } => write!(f, "Die Klangwerte ließen sich nicht nach {path} schreiben: {reason}. Prüfe AGENT_SCRIPT_DIR."),
        }
    }
}

/// Liest die Antwort auf `line`. Liquidsoap schließt jede Antwort mit einer Zeile `END` ab.
#[cfg(unix)]
pub fn send(socket: &Path, line: &str, timeout: Duration) -> io::Result<String> {
    use std::io::{BufRead, BufReader, Write};
    use std::os::unix::net::UnixStream;

    if line.contains('\n') {
        return Err(io::Error::new(
            io::ErrorKind::InvalidInput,
            "Befehl enthält einen Zeilenumbruch",
        ));
    }
    let mut stream = UnixStream::connect(socket)?;
    stream.set_read_timeout(Some(timeout))?;
    stream.set_write_timeout(Some(timeout))?;
    stream.write_all(line.as_bytes())?;
    stream.write_all(b"\n")?;
    let mut reader = BufReader::new(stream.try_clone()?);
    let mut reply = String::new();
    let mut buffer = String::new();
    loop {
        buffer.clear();
        if reader.read_line(&mut buffer)? == 0 {
            return Err(io::Error::new(
                io::ErrorKind::UnexpectedEof,
                "Verbindung ohne vollständige Antwort geschlossen",
            ));
        }
        let text = buffer.trim_end_matches(['\r', '\n']);
        if text == "END" {
            break;
        }
        if reply.len() + text.len() > MAX_REPLY_BYTES {
            return Err(io::Error::new(
                io::ErrorKind::InvalidData,
                "Antwort größer als 1 MiB",
            ));
        }
        if !reply.is_empty() {
            reply.push('\n');
        }
        reply.push_str(text);
    }
    let _ = stream.write_all(b"quit\n");
    Ok(reply)
}

#[cfg(not(unix))]
pub fn send(_socket: &Path, _line: &str, _timeout: Duration) -> io::Result<String> {
    Err(io::Error::new(
        io::ErrorKind::Unsupported,
        "Unix-Sockets gibt es nur unter Linux",
    ))
}

/// Antwort von Liquidsoap: `error …` heißt abgelehnt.
pub fn check_reply(reply: String) -> Result<String, SoundError> {
    match reply.strip_prefix("error") {
        Some(reason) => Err(SoundError::Rejected(reason.trim().to_owned())),
        None => Ok(reply),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn paths_sit_next_to_the_script() {
        let script = Path::new("/run/encoder/wismar.liq");
        assert_eq!(
            sound_path(script),
            PathBuf::from("/run/encoder/wismar.sound.json")
        );
        assert_eq!(
            socket_path(script),
            PathBuf::from("/run/encoder/wismar.sock")
        );
    }

    #[test]
    fn apply_line_is_one_line() {
        let line = apply_line(&serde_json::json!({"on_air": {"input_gain": 1.5}, "active": true}));
        assert!(line.starts_with("sound.apply {"));
        assert!(!line.contains('\n'));
    }

    #[test]
    fn error_replies_become_rejections() {
        assert_eq!(
            check_reply("error Unbekannte Werte: bogus".into()),
            Err(SoundError::Rejected("Unbekannte Werte: bogus".into()))
        );
        assert_eq!(check_reply("ok".into()), Ok("ok".into()));
    }

    #[test]
    fn every_error_has_status_code_and_german_sentence() {
        let errors = [
            SoundError::Unknown("x".into()),
            SoundError::NotRunning("x".into()),
            SoundError::Rejected("y".into()),
            SoundError::Invalid("Fehlt.".into()),
            SoundError::Socket {
                station: "x".into(),
                reason: "z".into(),
            },
            SoundError::File {
                path: "/p".into(),
                reason: "z".into(),
            },
        ];
        let statuses: Vec<u16> = errors.iter().map(SoundError::status).collect();
        assert_eq!(statuses, [404, 409, 422, 422, 502, 500]);
        assert!(errors
            .iter()
            .all(|e| !e.code().is_empty() && !e.to_string().is_empty()));
    }
}
