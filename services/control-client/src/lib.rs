//! Gemeinsamer Zugang der Dienste (encoder-agent, balancer) zu control: JSON über HTTP mit Token und eine
//! Ablage für den letzten bekannten Stand, damit ein Dienst auch startet, wenn control gerade fehlt.

use serde::de::DeserializeOwned;
use serde::Serialize;
use std::fmt;
use std::fs;
use std::io::{self, Write};
use std::marker::PhantomData;
use std::path::{Path, PathBuf};
use std::time::Duration;

pub use url::Url;

/// Fehler beim Gespräch mit control, mit Ursache in Worten.
#[derive(Debug)]
pub enum ControlError {
    /// control antwortet nicht (Netz, Name, Zeitüberschreitung).
    Unreachable(String),
    /// control antwortet mit einem Fehlerstatus; `message` stammt aus `{"error": {"code", "message"}}`.
    Status {
        status: u16,
        code: Option<String>,
        message: String,
    },
    /// Die Antwort ist kein erwartetes JSON.
    Decode(String),
}

impl fmt::Display for ControlError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            ControlError::Unreachable(reason) => {
                write!(f, "control ist nicht erreichbar ({reason})")
            }
            ControlError::Status {
                status,
                code,
                message,
            } => match code {
                Some(code) => write!(f, "control lehnt ab: {message} (HTTP {status}, {code})"),
                None => write!(f, "control lehnt ab: {message} (HTTP {status})"),
            },
            ControlError::Decode(reason) => {
                write!(f, "control antwortet in unerwarteter Form ({reason})")
            }
        }
    }
}

impl std::error::Error for ControlError {}

/// Liest aus einer Fehlerantwort von control Code und Meldung; fremde Antworten bekommen einen eigenen Text.
pub fn error_from_body(status: u16, body: &str) -> ControlError {
    let parsed: Option<serde_json::Value> = serde_json::from_str(body).ok();
    let error = parsed.as_ref().and_then(|v| v.get("error"));
    let code = error
        .and_then(|e| e.get("code"))
        .and_then(|c| c.as_str())
        .map(str::to_owned);
    let message = error
        .and_then(|e| e.get("message"))
        .and_then(|m| m.as_str())
        .map(str::to_owned)
        .unwrap_or_else(|| match status {
            401 | 403 => "Das Token passt nicht. Prüfe CONTROL_TOKEN gegen das Token des Dienstes in control.".to_owned(),
            404 => "Den Pfad gibt es in control nicht. Prüfe CONTROL_URL und die Version von control.".to_owned(),
            500..=599 => "control hat einen internen Fehler. Das Protokoll von control nennt die Ursache.".to_owned(),
            _ => "control hat die Anfrage abgelehnt.".to_owned(),
        });
    ControlError::Status {
        status,
        code,
        message,
    }
}

/// HTTP-Zugang zu control mit dem Token des Dienstes.
pub struct ControlClient {
    base: Url,
    token: String,
    http: reqwest::Client,
}

impl ControlClient {
    pub fn new(base_url: Url, token: String, timeout: Duration) -> Result<Self, ControlError> {
        let http = reqwest::Client::builder()
            .timeout(timeout)
            .user_agent(concat!("radio-platform/", env!("CARGO_PKG_NAME")))
            .build()
            .map_err(|e| ControlError::Unreachable(e.to_string()))?;
        Ok(Self {
            base: base_url,
            token,
            http,
        })
    }

    pub fn url(&self, path: &str) -> Result<Url, ControlError> {
        self.base
            .join(path)
            .map_err(|e| ControlError::Decode(format!("Pfad {path}: {e}")))
    }

    pub async fn get_json<T: DeserializeOwned>(&self, path: &str) -> Result<T, ControlError> {
        let response = self
            .http
            .get(self.url(path)?)
            .bearer_auth(&self.token)
            .header("Accept", "application/json")
            .send()
            .await
            .map_err(|e| ControlError::Unreachable(describe(&e)))?;
        let status = response.status();
        let body = response
            .text()
            .await
            .map_err(|e| ControlError::Unreachable(describe(&e)))?;
        if !status.is_success() {
            return Err(error_from_body(status.as_u16(), &body));
        }
        serde_json::from_str(&body).map_err(|e| ControlError::Decode(e.to_string()))
    }
}

fn describe(error: &reqwest::Error) -> String {
    if error.is_timeout() {
        "Zeitüberschreitung".to_owned()
    } else if error.is_connect() {
        "keine Verbindung".to_owned()
    } else {
        error.to_string()
    }
}

/// Ablage des letzten Stands als JSON-Datei. Schreiben ist atomar (Temp-Datei und Umbenennen) und nur für
/// den Dienst lesbar (Rechte 600), denn der Stand kann Passwörter enthalten.
pub struct CachedFile<T> {
    path: PathBuf,
    marker: PhantomData<T>,
}

impl<T: Serialize + DeserializeOwned> CachedFile<T> {
    pub fn new(path: impl Into<PathBuf>) -> Self {
        Self {
            path: path.into(),
            marker: PhantomData,
        }
    }

    pub fn path(&self) -> &Path {
        &self.path
    }

    /// Liefert den abgelegten Stand oder `None`, wenn es keinen gibt oder er unlesbar ist.
    pub fn load(&self) -> Option<T> {
        let text = fs::read_to_string(&self.path).ok()?;
        serde_json::from_str(&text).ok()
    }

    pub fn store(&self, value: &T) -> io::Result<()> {
        let json = serde_json::to_vec(value).map_err(io::Error::other)?;
        write_private_atomic(&self.path, &json)
    }
}

/// Schreibt eine Datei atomar mit Rechten 600: erst in eine Temp-Datei im selben Verzeichnis, dann umbenennen.
pub fn write_private_atomic(path: &Path, content: &[u8]) -> io::Result<()> {
    if let Some(dir) = path.parent() {
        if !dir.as_os_str().is_empty() {
            fs::create_dir_all(dir)?;
        }
    }
    let file_name = path.file_name().and_then(|n| n.to_str()).unwrap_or("datei");
    let tmp = path.with_file_name(format!(".{file_name}.{}.tmp", std::process::id()));
    let mut options = fs::OpenOptions::new();
    options.write(true).create(true).truncate(true);
    #[cfg(unix)]
    {
        use std::os::unix::fs::OpenOptionsExt;
        options.mode(0o600);
    }
    let result = (|| {
        let mut file = options.open(&tmp)?;
        file.write_all(content)?;
        file.sync_all()?;
        fs::rename(&tmp, path)
    })();
    if result.is_err() {
        let _ = fs::remove_file(&tmp);
    }
    result
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde::Deserialize;

    #[derive(Debug, PartialEq, Serialize, Deserialize)]
    struct Sample {
        name: String,
        count: u32,
    }

    #[test]
    fn cached_file_round_trip_leaves_no_temp_file() {
        let dir = tempfile::tempdir().unwrap();
        let cache = CachedFile::<Sample>::new(dir.path().join("sub/state.json"));
        assert!(cache.load().is_none());
        cache
            .store(&Sample {
                name: "wismar".into(),
                count: 3,
            })
            .unwrap();
        assert_eq!(
            cache.load(),
            Some(Sample {
                name: "wismar".into(),
                count: 3
            })
        );
        let names: Vec<_> = fs::read_dir(dir.path().join("sub"))
            .unwrap()
            .map(|e| e.unwrap().file_name())
            .collect();
        assert_eq!(names, vec![std::ffi::OsString::from("state.json")]);
    }

    #[cfg(unix)]
    #[test]
    fn cached_file_is_private() {
        use std::os::unix::fs::PermissionsExt;
        let dir = tempfile::tempdir().unwrap();
        let cache = CachedFile::<Sample>::new(dir.path().join("state.json"));
        cache
            .store(&Sample {
                name: "x".into(),
                count: 1,
            })
            .unwrap();
        let mode = fs::metadata(cache.path()).unwrap().permissions().mode() & 0o777;
        assert_eq!(mode, 0o600);
    }

    #[test]
    fn corrupt_cache_reads_as_none() {
        let dir = tempfile::tempdir().unwrap();
        let path = dir.path().join("state.json");
        fs::write(&path, "{kaputt").unwrap();
        assert!(CachedFile::<Sample>::new(path).load().is_none());
    }

    #[test]
    fn error_body_from_control_is_used() {
        let error = error_from_body(
            422,
            r#"{"error":{"code":"invalid","message":"Der Port ist belegt."}}"#,
        );
        assert_eq!(
            error.to_string(),
            "control lehnt ab: Der Port ist belegt. (HTTP 422, invalid)"
        );
    }

    #[test]
    fn foreign_error_body_gets_readable_message() {
        let error = error_from_body(401, "<html>401</html>");
        assert!(error.to_string().contains("Prüfe CONTROL_TOKEN"), "{error}");
        let error = error_from_body(502, "Bad Gateway");
        assert!(error.to_string().contains("internen Fehler"), "{error}");
    }

    #[tokio::test]
    async fn unreachable_control_is_reported_in_words() {
        let client = ControlClient::new(
            Url::parse("http://127.0.0.1:9").unwrap(),
            "t".into(),
            Duration::from_secs(2),
        )
        .unwrap();
        let error = client.get_json::<Sample>("/api/x").await.unwrap_err();
        assert!(matches!(error, ControlError::Unreachable(_)), "{error}");
        assert!(error
            .to_string()
            .starts_with("control ist nicht erreichbar"));
    }
}
