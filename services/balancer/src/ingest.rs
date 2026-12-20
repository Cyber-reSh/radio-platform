//! Gateway für die Zuspielung: nimmt Verbindungen der Sendeprogramme an (Icecast-Protokoll, `PUT` oder `SOURCE`),
//! liest nur den Kopf der Anfrage und ordnet sie über den Host (`<kürzel>.<ingest-domain>`) dem Harbor-Port des
//! Senders im Encoder zu. Danach gehen die Bytes unverändert in beide Richtungen; Mount und Passwort prüft Liquidsoap.
//!
//! Ein HTTP-Proxy reicht hier nicht: Sendeprogramme schicken den Ton ohne Content-Length und ohne Chunked-Kodierung,
//! ein HTTP-Server liest dann einen leeren Körper. Traefik beendet TLS und reicht die Verbindung als TCP hierher.

use crate::proxy_protocol::{self, Cidr, Parsed};
use crate::refresh::{current, SharedTable};
use std::net::SocketAddr;
use std::time::Duration;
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
    /// Nur von diesen Adressen wird ein PROXY-Kopf mit der Adresse des Absenders gelesen.
    pub trusted_proxies: Vec<Cidr>,
}

pub const NO_HOST: &str = "Dein Sendeprogramm schickt keinen Servernamen mit. Trag als Server die Adresse der Zuspielung aus der Oberfläche ein (etwa kürzel.in.example.org), keine IP-Adresse.";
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

pub async fn serve(listener: TcpListener, table: SharedTable, settings: IngestSettings) {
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
                tokio::spawn(async move {
                    if let Err(e) = handle(stream, peer, trusted, &table, &settings).await {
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

async fn handle(
    mut client: TcpStream,
    peer: SocketAddr,
    trusted: bool,
    table: &SharedTable,
    settings: &IngestSettings,
) -> std::io::Result<()> {
    let mut buffer = Vec::with_capacity(2048);
    let mut chunk = [0u8; 2048];
    let mut sender = peer;
    let mut proxy_done = !trusted;
    let read_head = async {
        loop {
            if !proxy_done {
                match proxy_protocol::parse(&buffer) {
                    Parsed::Absent => proxy_done = !buffer.is_empty(),
                    Parsed::Header { length, source } => {
                        sender = source.unwrap_or(peer);
                        buffer.drain(..length);
                        proxy_done = true;
                    }
                    Parsed::Invalid => return Ok(None),
                    Parsed::Incomplete => {}
                }
            }
            if proxy_done {
                if let Some(end) = header_end(&buffer) {
                    return Ok(Some(end));
                }
            }
            if buffer.len() >= settings.header_max_bytes {
                return Ok(None);
            }
            let n = client.read(&mut chunk).await?;
            if n == 0 {
                return Ok(None);
            }
            buffer.extend_from_slice(&chunk[..n]);
        }
    };
    let end = match tokio::time::timeout(settings.header_timeout, read_head).await {
        Ok(Ok(Some(end))) => end,
        Ok(Ok(None)) | Err(_) => return refuse(&mut client, "400 Bad Request", BAD_REQUEST).await,
        Ok(Err(e)) => return Err(e),
    };

    let Some(host) = host_header(&buffer[..end]) else {
        return refuse(&mut client, "400 Bad Request", NO_HOST).await;
    };
    let Some(table) = current(table) else {
        return refuse(&mut client, "503 Service Unavailable", NO_TABLE).await;
    };
    let Some(port) = table.ingest_port(&host) else {
        warn!("Zuspielung von {sender} für unbekannten Host „{host}“ abgewiesen.");
        return refuse(&mut client, "404 Not Found", UNKNOWN_HOST).await;
    };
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
    tokio::io::copy_bidirectional(&mut client, &mut encoder).await?;
    Ok(())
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
    fn refusal_is_complete_http_response() {
        let text = String::from_utf8(refusal("404 Not Found", UNKNOWN_HOST)).unwrap();
        assert!(text.starts_with("HTTP/1.0 404 Not Found\r\n"));
        let body = text.split("\r\n\r\n").nth(1).unwrap();
        assert!(text.contains(&format!("Content-Length: {}\r\n", body.len())));
    }
}
