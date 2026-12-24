//! Gateway für die Zuspielung: nimmt Verbindungen der Sendeprogramme an (Icecast-Protokoll, `PUT` oder `SOURCE`),
//! liest nur den Kopf der Anfrage und ordnet sie über den Host (`<kürzel>.<ingest-domain>`) dem Harbor-Port des
//! Senders im Encoder zu. Danach gehen die Bytes unverändert in beide Richtungen; Mount und Passwort prüft Liquidsoap.
//!
//! Ein HTTP-Proxy reicht hier nicht: Sendeprogramme schicken den Ton ohne Content-Length und ohne Chunked-Kodierung,
//! ein HTTP-Server liest dann einen leeren Körper. Traefik beendet TLS und reicht die Verbindung als TCP hierher.

use crate::ingest_guard::{Denied, Guard, GuardSettings};
use crate::proxy_protocol::{self, Cidr, Parsed};
use crate::refresh::{current, SharedTable};
use std::net::SocketAddr;
use std::sync::Arc;
use std::time::{Duration, Instant};
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::{TcpListener, TcpStream};
use tracing::{info, warn};

#[derive(Clone, Debug)]
pub struct IngestSettings {
    /// Host des Encoders im internen Netz, etwa `encoder`.
    pub encoder_host: String,
    /// Größe, bis zu der der Kopf der Anfrage gelesen wird.
    pub header_max_bytes: usize,
    /// So lange darf ein Sendeprogramm für den Kopf brauchen.
    pub header_timeout: Duration,
    /// So lange wartet das Gateway auf den Encoder.
    pub connect_timeout: Duration,
    /// So lange wartet eine Abweisung auf den Rest der Anfrage, damit die Meldung beim Sendeprogramm ankommt.
    pub refuse_wait: Duration,
    /// Nur von diesen Adressen wird ein PROXY-Kopf mit der Adresse des Absenders gelesen.
    pub trusted_proxies: Vec<Cidr>,
    /// Ports des vorgelagerten Proxys, auf denen die Zuspielung ohne TLS ankommt (INGEST_PLAIN_PORTS).
    pub plain_ports: Vec<u16>,
    /// Grenzen für gleichzeitige Verbindungen und Sperre nach Fehlversuchen.
    pub guard: GuardSettings,
}

pub const NO_HOST: &str = "Dein Sendeprogramm schickt keinen Servernamen mit. Trag als Server die Adresse der Zuspielung aus der Oberfläche ein (etwa kürzel.in.example.org), keine IP-Adresse.";
pub const PLAIN_NOT_ALLOWED: &str = "Dieser Sender nimmt die Zuspielung nur verschlüsselt an, weil das Passwort sonst lesbar übers Netz geht. Verbinde dein Sendeprogramm mit TLS (Port 443) unter der Adresse der Zuspielung aus der Oberfläche, oder schalte dort „Zuspielung ohne TLS erlauben“ ein.";
pub const UNKNOWN_HOST: &str = "Unter dieser Adresse nimmt die Plattform keinen Sender an. Prüfe den Servernamen im Sendeprogramm gegen die Adresse der Zuspielung in der Oberfläche.";
pub const NO_TABLE: &str =
    "Die Plattform startet gerade. Verbinde dich in einer Minute noch einmal.";
pub const ENCODER_DOWN: &str = "Der Encoder des Senders ist gerade nicht erreichbar. Verbinde dich in einer Minute noch einmal; bleibt es so, gib dem Betreiber der Plattform Bescheid.";
pub const BAD_REQUEST: &str = "Die Anfrage des Sendeprogramms ist unvollständig oder zu groß. Prüfe, ob als Protokoll Icecast eingestellt ist.";

/// Ende des Kopfs (`\r\n\r\n` oder `\n\n`), Position direkt dahinter.
pub fn header_end(buffer: &[u8]) -> Option<usize> {
    let crlf = buffer
        .windows(4)
        .position(|w| w == b"\r\n\r\n")
        .map(|i| i + 4);
    let lf = buffer.windows(2).position(|w| w == b"\n\n").map(|i| i + 2);
    match (crlf, lf) {
        (Some(a), Some(b)) => Some(a.min(b)),
        (a, b) => a.or(b),
    }
}

/// Wert der Kopfzeile `Host` aus einem vollständigen Kopf.
pub fn host_header(head: &[u8]) -> Option<String> {
    let text = String::from_utf8_lossy(head);
    text.lines().skip(1).find_map(|line| {
        let (name, value) = line.split_once(':')?;
        name.trim()
            .eq_ignore_ascii_case("host")
            .then(|| value.trim().to_owned())
            .filter(|v| !v.is_empty())
    })
}

/// Antwort an das Sendeprogramm, wenn es nicht weitergeht. Sendeprogramme zeigen meist die erste Zeile oder den Text.
pub fn refusal(status: &str, message: &str) -> Vec<u8> {
    format!(
        "HTTP/1.0 {status}\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{message}\n",
        message.len() + 1
    )
    .into_bytes()
}

/// Meldung für die Sendeprogramme, wenn das Gateway voll ist.
pub const BUSY: &str = "Das Gateway der Plattform hat gerade zu viele Zuspielungen offen. Verbinde dich in einer Minute noch einmal; bleibt es so, gib dem Betreiber der Plattform Bescheid.";
pub const TOO_MANY: &str = "Von deiner Adresse laufen schon zu viele Zuspielungen gleichzeitig. Beende die nicht benötigten Verbindungen im Sendeprogramm oder warte, bis sie geschlossen sind.";

fn blocked_message(left: Duration) -> String {
    let minutes = left.as_secs().div_ceil(60).max(1);
    format!("Von deiner Adresse kamen zu viele Anmeldungen mit falschem Passwort oder Mountpunkt. Die Zuspielung ist für etwa {minutes} Minuten gesperrt. Prüfe Passwort und Mountpunkt im Sendeprogramm und versuche es danach noch einmal.")
}

/// `true`, wenn der Encoder die Anmeldung mit 401 oder 403 abgelehnt hat.
pub fn is_rejection(first_bytes: &[u8]) -> bool {
    let line = first_bytes.split(|b| *b == b'\n').next().unwrap_or(&[]);
    let text = String::from_utf8_lossy(line);
    let mut parts = text.split_whitespace();
    matches!(
        (parts.next(), parts.next()),
        (Some(proto), Some("401" | "403")) if proto.starts_with("HTTP/") || proto.starts_with("ICE/")
    )
}

pub async fn serve(listener: TcpListener, table: SharedTable, settings: IngestSettings) {
    let guard = Guard::new(settings.guard.clone());
    {
        let guard = guard.clone();
        tokio::spawn(async move {
            loop {
                tokio::time::sleep(Duration::from_secs(60)).await;
                guard.sweep(Instant::now());
            }
        });
    }
    if let Ok(addr) = listener.local_addr() {
        info!("Gateway für die Zuspielung läuft auf {addr}.");
    }
    loop {
        match listener.accept().await {
            Ok((stream, peer)) => {
                let trusted = settings
                    .trusted_proxies
                    .iter()
                    .any(|net| net.contains(peer.ip()));
                let table = table.clone();
                let settings = settings.clone();
                let guard = guard.clone();
                tokio::spawn(async move {
                    if let Err(e) = handle(stream, peer, trusted, &table, &settings, &guard).await {
                        warn!("Zuspielung von {peer} beendet: {e}");
                    }
                });
            }
            Err(e) => {
                warn!("Gateway für die Zuspielung nimmt keine Verbindung an: {e}");
                tokio::time::sleep(Duration::from_millis(200)).await;
            }
        }
    }
}

async fn refuse(stream: &mut TcpStream, status: &str, message: &str) -> std::io::Result<()> {
    stream.write_all(&refusal(status, message)).await?;
    stream.shutdown().await
}

/// Eine Verbindung, von der erst der Anfang gelesen ist.
struct Incoming {
    stream: TcpStream,
    buffer: Vec<u8>,
    max_bytes: usize,
    /// Der vorgelagerte Proxy stellt noch seinen Kopf mit der Adresse des Absenders voran.
    proxy_pending: bool,
}

impl Incoming {
    /// `false`, wenn die Verbindung zu Ende ist oder der Anfang die erlaubte Größe erreicht hat.
    async fn read_more(&mut self) -> std::io::Result<bool> {
        if self.buffer.len() >= self.max_bytes {
            return Ok(false);
        }
        let mut chunk = [0u8; 2048];
        let n = self.stream.read(&mut chunk).await?;
        self.buffer.extend_from_slice(&chunk[..n]);
        Ok(n > 0)
    }

    /// Absender und Eingang aus dem PROXY-Kopf, je `None` ohne diese Angabe. Das äußere `None` heißt: ungültiger
    /// Kopf oder Verbindung zu Ende.
    async fn proxy_header(&mut self) -> std::io::Result<Option<(Option<SocketAddr>, Option<u16>)>> {
        while self.proxy_pending {
            match proxy_protocol::parse(&self.buffer) {
                Parsed::Header {
                    length,
                    source,
                    entry_port,
                } => {
                    self.buffer.drain(..length);
                    self.proxy_pending = false;
                    return Ok(Some((source, entry_port)));
                }
                Parsed::Absent if !self.buffer.is_empty() => self.proxy_pending = false,
                Parsed::Invalid => return Ok(None),
                Parsed::Absent | Parsed::Incomplete => {
                    if !self.read_more().await? {
                        return Ok(None);
                    }
                }
            }
        }
        Ok(Some((None, None)))
    }

    /// Ende des Kopfs der Anfrage; `None`, wenn er unvollständig bleibt oder zu groß ist.
    async fn head(&mut self) -> std::io::Result<Option<usize>> {
        loop {
            if let Some(end) = header_end(&self.buffer) {
                return Ok(Some(end));
            }
            if !self.read_more().await? {
                return Ok(None);
            }
        }
    }

    /// Weist einen Absender ab, bevor seine Anfrage gelesen ist. Die Verbindung belegt dann schon keinen Platz mehr.
    /// Sie wartet noch kurz auf den Rest der Anfrage: Schließt eine Seite mit ungelesenen Daten, verwirft das Netz
    /// die Meldung, und das Sendeprogramm zeigt nur „Verbindung getrennt“.
    async fn refuse_early(
        mut self,
        settings: &IngestSettings,
        guard: &Guard,
        status: &str,
        message: &str,
    ) -> std::io::Result<()> {
        if let Some(_permit) = guard.refusal_permit() {
            let rest = async {
                if let Ok(Some(_)) = self.proxy_header().await {
                    let _ = self.head().await;
                }
            };
            let _ = tokio::time::timeout(settings.refuse_wait, rest).await;
        }
        refuse(&mut self.stream, status, message).await
    }
}

async fn handle(
    client: TcpStream,
    peer: SocketAddr,
    trusted: bool,
    table: &SharedTable,
    settings: &IngestSettings,
    guard: &Arc<Guard>,
) -> std::io::Result<()> {
    let mut incoming = Incoming {
        stream: client,
        buffer: Vec::with_capacity(2048),
        max_bytes: settings.header_max_bytes,
        proxy_pending: trusted,
    };
    let mut slot = match guard.enter() {
        Ok(slot) => slot,
        Err(_) => {
            warn!("Zuspielung von {peer} abgewiesen: Gateway ist voll.");
            return incoming
                .refuse_early(settings, guard, "503 Service Unavailable", BUSY)
                .await;
        }
    };
    // Eine Frist für den ganzen Anfang. Der Absender steht in den ersten Bytes: Seine Grenze gilt sofort, sonst
    // belegen stumme Verbindungen alle Plätze (Issue 211).
    let deadline = tokio::time::Instant::now() + settings.header_timeout;
    let (sender, entry_port) =
        match tokio::time::timeout_at(deadline, incoming.proxy_header()).await {
            Ok(Ok(Some((source, entry_port)))) => (source.unwrap_or(peer), entry_port),
            Ok(Ok(None)) | Err(_) => {
                return refuse(&mut incoming.stream, "400 Bad Request", BAD_REQUEST).await
            }
            Ok(Err(e)) => return Err(e),
        };
    if let Err(denied) = guard.identify(&mut slot, sender.ip(), Instant::now()) {
        drop(slot);
        let message = match denied {
            Denied::Blocked(left) => {
                warn!("Zuspielung von {sender} abgewiesen: wegen Fehlversuchen gesperrt.");
                blocked_message(left)
            }
            _ => {
                warn!("Zuspielung von {sender} abgewiesen: zu viele gleichzeitige Verbindungen.");
                TOO_MANY.to_owned()
            }
        };
        return incoming
            .refuse_early(settings, guard, "429 Too Many Requests", &message)
            .await;
    }
    let end = match tokio::time::timeout_at(deadline, incoming.head()).await {
        Ok(Ok(Some(end))) => end,
        Ok(Ok(None)) | Err(_) => {
            return refuse(&mut incoming.stream, "400 Bad Request", BAD_REQUEST).await
        }
        Ok(Err(e)) => return Err(e),
    };
    let Incoming {
        stream: mut client,
        buffer,
        ..
    } = incoming;
    let Some(host) = host_header(&buffer[..end]) else {
        return refuse(&mut client, "400 Bad Request", NO_HOST).await;
    };
    let Some(table) = current(table) else {
        return refuse(&mut client, "503 Service Unavailable", NO_TABLE).await;
    };
    let Some(entry) = table.ingest_entry(&host) else {
        warn!("Zuspielung von {sender} für unbekannten Host „{host}“ abgewiesen.");
        return refuse(&mut client, "404 Not Found", UNKNOWN_HOST).await;
    };
    // Kam die Verbindung über einen Eingang ohne TLS, braucht sie die Erlaubnis des Senders.
    if !entry.plain && entry_port.is_some_and(|p| settings.plain_ports.contains(&p)) {
        warn!("Zuspielung von {sender} für „{host}“ abgewiesen: ohne TLS, der Sender erlaubt das nicht.");
        return refuse(&mut client, "403 Forbidden", PLAIN_NOT_ALLOWED).await;
    }
    let port = entry.port;
    let target = format!("{}:{port}", settings.encoder_host);
    let mut encoder =
        match tokio::time::timeout(settings.connect_timeout, TcpStream::connect(&target)).await {
            Ok(Ok(encoder)) => encoder,
            Ok(Err(e)) => {
                warn!("Encoder {target} für „{host}“ nicht erreichbar: {e}");
                return refuse(&mut client, "503 Service Unavailable", ENCODER_DOWN).await;
            }
            Err(_) => {
                warn!("Encoder {target} für „{host}“ antwortet nicht.");
                return refuse(&mut client, "503 Service Unavailable", ENCODER_DOWN).await;
            }
        };
    info!("Zuspielung von {sender} für „{host}“ an den Encoder weitergegeben.");
    let _ = encoder.set_nodelay(true);
    encoder.write_all(&buffer).await?;
    // Die erste Antwort des Encoders zeigt, ob die Anmeldung abgelehnt wurde; der Rest geht unverändert durch.
    let (mut client_read, mut client_write) = client.into_split();
    let (mut encoder_read, mut encoder_write) = encoder.into_split();
    let upstream = tokio::io::copy(&mut client_read, &mut encoder_write);
    let downstream = async {
        let mut first = [0u8; 512];
        let n = encoder_read.read(&mut first).await?;
        if n == 0 {
            return Ok(());
        }
        if is_rejection(&first[..n]) && guard.record_failure(sender.ip(), Instant::now()) {
            warn!(
                "Absender {sender} ist nach zu vielen Fehlversuchen für {} Minuten gesperrt.",
                settings.guard.block_duration.as_secs().div_ceil(60)
            );
        }
        client_write.write_all(&first[..n]).await?;
        tokio::io::copy(&mut encoder_read, &mut client_write).await?;
        Ok::<(), std::io::Error>(())
    };
    tokio::select! {
        r = upstream => r.map(|_| ()),
        r = downstream => r,
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn finds_header_end_with_crlf_and_lf() {
        assert_eq!(
            header_end(b"PUT /live HTTP/1.1\r\nHost: a\r\n\r\nxyz"),
            Some(31)
        );
        assert_eq!(
            header_end(b"SOURCE /live HTTP/1.0\nHost: a\n\nxyz"),
            Some(31)
        );
        assert_eq!(header_end(b"PUT /live HTTP/1.1\r\nHost: a\r\n"), None);
    }

    #[test]
    fn reads_host_case_insensitive() {
        assert_eq!(
            host_header(b"PUT /live HTTP/1.1\r\nhOsT:  Wismar.In.Example:443 \r\n\r\n").as_deref(),
            Some("Wismar.In.Example:443")
        );
        assert_eq!(
            host_header(b"SOURCE /live ICE/1.0\r\nice-name: x\r\n\r\n"),
            None
        );
    }

    #[test]
    fn detects_rejection_responses() {
        assert!(is_rejection(b"HTTP/1.0 401 Unauthorized\r\n\r\n"));
        assert!(is_rejection(b"HTTP/1.1 403 Forbidden\r\n"));
        assert!(is_rejection(b"ICE/1.0 401 Unauthorized\r\n"));
        assert!(!is_rejection(b"HTTP/1.0 200 OK\r\n"));
        assert!(!is_rejection(b"HTTP/1.1 100 Continue\r\n"));
        assert!(!is_rejection(b"\x00\x01 garbage 401"));
        assert!(!is_rejection(b""));
    }

    #[test]
    fn blocked_message_names_minutes() {
        assert!(blocked_message(Duration::from_secs(61)).contains("etwa 2 Minuten"));
        assert!(blocked_message(Duration::from_secs(1)).contains("etwa 1 Minuten"));
    }

    #[test]
    fn refusal_is_complete_http_response() {
        let text = String::from_utf8(refusal("404 Not Found", UNKNOWN_HOST)).unwrap();
        assert!(text.starts_with("HTTP/1.0 404 Not Found\r\n"));
        let body = text.split("\r\n\r\n").nth(1).unwrap();
        assert!(text.contains(&format!("Content-Length: {}\r\n", body.len())));
    }
}
