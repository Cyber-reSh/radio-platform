//! Liest Medienlisten und Segmente aus dem Volume, in das der Encoder HLS schreibt (HLS_ROOT), und aus dem Volume
//! der Annahme von Video (VIDEO_ROOT).
//!
//! Sender und Qualität kommen aus der Tabelle von control, der Dateiname ist geprüft (`hls::is_segment_file`).
//! Hier gilt zusätzlich: Jeder Teil des Pfads ist ein einfacher Name, damit nichts aus dem Ordner des Senders führt.

use crate::hls::plain_name;
use std::io::{Error, ErrorKind, Read};
use std::path::{Path, PathBuf};
use std::time::{Duration, SystemTime};

/// Größte Medienliste und größtes Segment, die der Verteiler liest. Ein Segment mit 320 kbit/s und zehn Sekunden hat
/// 400 KB; mehr deutet auf eine fremde Datei.
pub const PLAYLIST_MAX_BYTES: u64 = 256 * 1024;
pub const SEGMENT_MAX_BYTES: u64 = 8 * 1024 * 1024;
/// Größtes Segment mit Bild: 20 Mbit/s über zehn Sekunden sind 25 MB; mehr deutet auf eine fremde Datei.
pub const VIDEO_SEGMENT_MAX_BYTES: u64 = 64 * 1024 * 1024;
/// Hauptliste im Ordner eines Senders, wie die Annahme sie schreibt.
pub const VIDEO_MASTER_FILE: &str = "master.m3u8";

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

/// Hauptliste eines Senders mit Bild, wie die Annahme sie geschrieben hat.
pub async fn read_video_master(root: &Path, station: &str) -> std::io::Result<String> {
    let path = checked(root, station, station)?.join(VIDEO_MASTER_FILE);
    let data = blocking(move || read_limited(path, PLAYLIST_MAX_BYTES)).await?;
    String::from_utf8(data).map_err(|e| Error::new(ErrorKind::InvalidData, e))
}

/// Medienliste einer Qualität mit Bild: `<sender>/<qualität>/index.m3u8`.
pub async fn read_video_playlist(
    root: &Path,
    station: &str,
    variant: &str,
) -> std::io::Result<String> {
    let path = checked(root, station, variant)?
        .join(variant)
        .join(crate::hls::VIDEO_MEDIA_FILE);
    let data = blocking(move || read_limited(path, PLAYLIST_MAX_BYTES)).await?;
    String::from_utf8(data).map_err(|e| Error::new(ErrorKind::InvalidData, e))
}

/// Ein Segment mit Bild; `file` ist vorher mit `hls::is_video_segment_file` geprüft.
pub async fn read_video_segment(
    root: &Path,
    station: &str,
    variant: &str,
    file: &str,
) -> std::io::Result<Vec<u8>> {
    if !crate::hls::is_video_segment_file(file) {
        return Err(Error::new(ErrorKind::NotFound, "kein Segment"));
    }
    let path = checked(root, station, variant)?.join(variant).join(file);
    blocking(move || read_limited(path, VIDEO_SEGMENT_MAX_BYTES)).await
}

/// Zeit seit der letzten Änderung an einer der Medienlisten eines Senders. `None`, wenn keine davon lesbar ist.
/// Solange Bild ankommt, schreibt die Annahme jede Liste mit jedem Segment neu.
pub async fn video_list_age(root: &Path, station: &str, variants: Vec<String>) -> Option<Duration> {
    let mut lists = Vec::new();
    for variant in &variants {
        lists.push(
            checked(root, station, variant)
                .ok()?
                .join(variant)
                .join(crate::hls::VIDEO_MEDIA_FILE),
        );
    }
    blocking(move || {
        let newest = lists
            .iter()
            .filter_map(|list| std::fs::metadata(list).and_then(|m| m.modified()).ok())
            .max();
        Ok(newest.map(|at| SystemTime::now().duration_since(at).unwrap_or_default()))
    })
    .await
    .ok()
    .flatten()
}
