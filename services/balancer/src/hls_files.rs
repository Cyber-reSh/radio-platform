//! Liest Medienlisten und Segmente aus dem Volume, in das der Encoder HLS schreibt (HLS_ROOT).
//!
//! Sender und Qualität kommen aus der Tabelle von control, der Dateiname ist geprüft (`hls::is_segment_file`).
//! Hier gilt zusätzlich: Jeder Teil des Pfads ist ein einfacher Name, damit nichts aus dem Ordner des Senders führt.

use std::io::{Error, ErrorKind, Read};
use std::path::{Path, PathBuf};

/// Größte Medienliste und größtes Segment, die der Verteiler liest. Ein Segment mit 320 kbit/s und zehn Sekunden hat
/// 400 KB; mehr deutet auf eine fremde Datei.
pub const PLAYLIST_MAX_BYTES: u64 = 256 * 1024;
pub const SEGMENT_MAX_BYTES: u64 = 8 * 1024 * 1024;

fn plain_name(name: &str) -> bool {
    !name.is_empty()
        && name
            .bytes()
            .all(|b| b.is_ascii_alphanumeric() || b == b'-' || b == b'_')
}

fn checked(root: &Path, station: &str, variant: &str) -> std::io::Result<PathBuf> {
    if plain_name(station) && plain_name(variant) {
        Ok(root.join(station))
    } else {
        Err(Error::new(ErrorKind::NotFound, "kein einfacher Name"))
    }
}

fn read_limited(path: PathBuf, limit: u64) -> std::io::Result<Vec<u8>> {
    let file = std::fs::File::open(path)?;
    if !file.metadata()?.is_file() {
        return Err(Error::new(ErrorKind::NotFound, "keine Datei"));
    }
    let mut data = Vec::new();
    file.take(limit + 1).read_to_end(&mut data)?;
    if data.len() as u64 > limit {
        return Err(Error::new(ErrorKind::InvalidData, "Datei ist zu groß"));
    }
    Ok(data)
}

async fn blocking<T: Send + 'static>(
    work: impl FnOnce() -> std::io::Result<T> + Send + 'static,
) -> std::io::Result<T> {
    tokio::task::spawn_blocking(work)
        .await
        .unwrap_or_else(|e| Err(Error::other(e)))
}

/// Medienliste einer Qualität, wie der Encoder sie geschrieben hat.
pub async fn read_playlist(root: &Path, station: &str, variant: &str) -> std::io::Result<String> {
    let path = checked(root, station, variant)?.join(format!("{variant}.m3u8"));
    let data = blocking(move || read_limited(path, PLAYLIST_MAX_BYTES)).await?;
    String::from_utf8(data).map_err(|e| Error::new(ErrorKind::InvalidData, e))
}

/// Ein Segment; `file` ist vorher mit `hls::is_segment_file` geprüft.
pub async fn read_segment(
    root: &Path,
    station: &str,
    variant: &str,
    file: &str,
) -> std::io::Result<Vec<u8>> {
    if !crate::hls::is_segment_file(file) {
        return Err(Error::new(ErrorKind::NotFound, "kein Segment"));
    }
    let path = checked(root, station, variant)?.join(variant).join(file);
    blocking(move || read_limited(path, SEGMENT_MAX_BYTES)).await
}
