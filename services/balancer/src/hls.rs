//! HLS: Signatur der Segmentlinks, Sitzungsschlüssel, Hauptliste je Hörer und das Umschreiben der Medienlisten.
//!
//! Der Encoder schreibt je Sender und Qualität eine Medienliste und die Segmente in das gemeinsame Volume. Hörer
//! bekommen eine Hauptliste mit eigenem Sitzungsschlüssel; in den Medienlisten steht je Segment ein Link mit Frist und
//! Signatur, damit Edge-Server und Verteiler nur ausliefern, was der Verteiler selbst vergeben hat.

use crate::routing::HlsVariant;
use base64::Engine;
use ring::rand::SecureRandom;
use std::path::PathBuf;

/// Antwort auf einen Segmentlink nach Ablauf seiner Frist; Player laden daraufhin die Liste neu.
pub const LINK_EXPIRED: &str = "Der Link ist abgelaufen. Lade die Wiedergabeliste neu.\n";
/// Antwort auf einen Segmentlink ohne passende Signatur.
pub const LINK_INVALID: &str = "Der Link ist ungültig. Lade die Wiedergabeliste neu.\n";
/// Antwort, solange der Encoder für eine Qualität noch keine Liste geschrieben hat.
pub const STARTING: &str = "Der HLS-Stream startet gerade. Versuch es gleich noch einmal.\n";

/// Länge eines Sitzungsschlüssels: 128 Bit als Base64url ohne Füllzeichen.
pub const SESSION_LENGTH: usize = 22;
/// Längste Frist eines Links in Stellen; so bleibt die Zahl auch auf dem Edge-Server genau.
pub const EXPIRES_MAX_DIGITS: usize = 15;
/// Parameter der Hauptliste, die in Medienlisten und Segmentlinks mitgehen: Verbreitungsweg, Player und die Webseite,
/// auf der der Player steht. Die Statistik liest sie aus dem Abruf jedes Segments.
pub const CARRIED_PARAMS: [&str; 3] = ["src", "player", "site"];
/// Längster Wert eines mitgehenden Parameters.
pub const CARRIED_VALUE_MAX: usize = 64;
/// Endung der Segmente: ADTS aus dem Encoder.
pub const SEGMENT_EXTENSION: &str = "aac";
pub const SEGMENT_CONTENT_TYPE: &str = "audio/aac";
pub const PLAYLIST_CONTENT_TYPE: &str = "application/vnd.apple.mpegurl";

/// Ordner des Volumes und Schlüssel der Signatur (HLS_ROOT, HLS_SIGNING_KEY). Ohne Schlüssel bleibt HLS aus.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct HlsSettings {
    pub root: PathBuf,
    pub key: Option<Vec<u8>>,
}

impl Default for HlsSettings {
    fn default() -> Self {
        Self {
            root: PathBuf::from(crate::config::DEFAULT_HLS_ROOT),
            key: None,
        }
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum LinkError {
    Expired,
    Invalid,
}

fn message(path: &str, session: &str, expires: u64) -> String {
    format!("{path}\n{session}\n{expires}")
}

/// HMAC-SHA256 als Hex über `"<pfad>\n<session>\n<expires>"`.
pub fn sign(key: &[u8], path: &str, session: &str, expires: u64) -> String {
    let key = ring::hmac::Key::new(ring::hmac::HMAC_SHA256, key);
    ring::hmac::sign(&key, message(path, session, expires).as_bytes())
        .as_ref()
        .iter()
        .map(|byte| format!("{byte:02x}"))
        .collect()
}

/// Hex in Kleinbuchstaben, genau so, wie [`sign`] es schreibt.
fn from_hex(text: &str) -> Option<Vec<u8>> {
    let bytes = text.as_bytes();
    if bytes.len() != 64 {
        return None;
    }
    let digit = |b: u8| match b {
        b'0'..=b'9' => Some(b - b'0'),
        b'a'..=b'f' => Some(b - b'a' + 10),
        _ => None,
    };
    bytes
        .chunks(2)
        .map(|pair| Some((digit(pair[0])? << 4) | digit(pair[1])?))
        .collect()
}

/// Prüft einen Segmentlink. Zuerst zählt die Signatur: Eine verschobene Frist ist ungültig, auch wenn sie abgelaufen
/// wäre. Der Link gilt bis einschließlich der Sekunde `expires`.
pub fn verify(
    key: &[u8],
    path: &str,
    session: &str,
    expires: u64,
    signature: &str,
    now: u64,
) -> Result<(), LinkError> {
    let tag = from_hex(signature).ok_or(LinkError::Invalid)?;
    let key = ring::hmac::Key::new(ring::hmac::HMAC_SHA256, key);
    ring::hmac::verify(&key, message(path, session, expires).as_bytes(), &tag)
        .map_err(|_| LinkError::Invalid)?;
    if now > expires {
        return Err(LinkError::Expired);
    }
    Ok(())
}

/// Neuer Sitzungsschlüssel: 128 Bit Zufall als Base64url. `None`, wenn das System keinen Zufall liefert.
pub fn new_session() -> Option<String> {
    let mut bytes = [0_u8; 16];
    ring::rand::SystemRandom::new().fill(&mut bytes).ok()?;
    Some(base64::engine::general_purpose::URL_SAFE_NO_PAD.encode(bytes))
}

/// Frist eines Links, genau so geschrieben, wie der Verteiler sie ausgibt: Ziffern ohne Vorzeichen und ohne führende
/// Null, höchstens 15 Stellen. Der Edge-Server liest sie nach derselben Regel.
pub fn parse_expires(raw: &str) -> Option<u64> {
    let plain = (1..=EXPIRES_MAX_DIGITS).contains(&raw.len())
        && raw.bytes().all(|b| b.is_ascii_digit())
        && (raw.len() == 1 || !raw.starts_with('0'));
    if plain {
        raw.parse().ok()
    } else {
        None
    }
}

pub fn valid_session(session: &str) -> bool {
    session.len() == SESSION_LENGTH
        && session
            .bytes()
            .all(|b| b.is_ascii_alphanumeric() || b == b'-' || b == b'_')
}

/// Wert eines Parameters aus der rohen Abfrage (`a=1&b=2`), so wie er dasteht.
pub fn query_value<'a>(query: &'a str, name: &str) -> Option<&'a str> {
    query
        .trim_start_matches('?')
        .split('&')
        .filter_map(|pair| pair.split_once('='))
        .find(|(key, _)| *key == name)
        .map(|(_, value)| value)
}

/// Verbreitungsweg und Player aus der Abfrage als `&src=…&player=…`. Es gehen nur Werte mit, die ohne Kodierung in
/// einer Adresse stehen dürfen und eine Zeile der Liste nicht verändern können.
pub fn carried_query(query: &str) -> String {
    let mut out = String::new();
    for name in CARRIED_PARAMS {
        let Some(value) = query_value(query, name) else {
            continue;
        };
        let plain = !value.is_empty()
            && value.len() <= CARRIED_VALUE_MAX
            && value
                .bytes()
                .all(|b| b.is_ascii_alphanumeric() || matches!(b, b'.' | b'_' | b'~' | b'-'));
        if plain {
            out.push('&');
            out.push_str(name);
            out.push('=');
            out.push_str(value);
        }
    }
    out
}

/// Hauptliste: je Qualität Bandbreite, Codec und die Adresse der Medienliste mit Sitzungsschlüssel. `query` hängt
/// weitere Parameter an (`&src=…`), leer ohne.
pub fn master_playlist(variants: &[HlsVariant], session: &str, query: &str) -> String {
    let mut out = String::from("#EXTM3U\n#EXT-X-VERSION:3\n");
    for variant in variants {
        out.push_str(&format!(
            "#EXT-X-STREAM-INF:BANDWIDTH={},CODECS=\"{}\"\n{}.m3u8?session={session}{query}\n",
            variant.bandwidth, variant.codec, variant.variant
        ));
    }
    out
}

/// Wohin die Segmentlinks einer Medienliste zeigen: Edge-Server oder Hörer-Adresse, Sender und Qualität.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct SegmentBase {
    pub base_url: String,
    pub station: String,
    pub variant: String,
}

/// Name eines Segments, wie der Encoder ihn schreibt: Nummer und Endung, etwa `42.aac`.
pub fn is_segment_file(name: &str) -> bool {
    match name.rsplit_once('.') {
        Some((number, extension)) => {
            extension == SEGMENT_EXTENSION
                && (1..=19).contains(&number.len())
                && number.bytes().all(|b| b.is_ascii_digit())
        }
        None => false,
    }
}

/// Pfad eines Segments, über den auch die Signatur rechnet.
pub fn segment_path(station: &str, variant: &str, file: &str) -> String {
    format!("/hls/{station}/{variant}/{file}")
}

/// Schreibt die Medienliste des Encoders für einen Hörer um: Jede Segmentzeile wird zur vollen Adresse mit der
/// Abfrage, die `sign` für den Pfad des Segments liefert. Angaben der Liste bleiben, wie sie sind. Eine Zeile, die
/// kein Segment des Encoders nennt, fällt samt ihrer Längenangabe weg.
pub fn rewrite_media_playlist(
    source: &str,
    base: &SegmentBase,
    sign: impl Fn(&str) -> String,
) -> String {
    let mut out = String::new();
    let mut pending: Vec<&str> = Vec::new();
    let prefix = base.base_url.trim_end_matches('/');
    for line in source.lines().map(str::trim).filter(|l| !l.is_empty()) {
        if line.starts_with('#') {
            pending.push(line);
            continue;
        }
        if !is_segment_file(line) {
            if let Some(index) = pending.iter().rposition(|tag| tag.starts_with("#EXTINF")) {
                pending.remove(index);
            }
            continue;
        }
        for tag in pending.drain(..) {
            out.push_str(tag);
            out.push('\n');
        }
        let path = segment_path(&base.station, &base.variant, line);
        out.push_str(&format!("{prefix}{path}?{}\n", sign(&path)));
    }
    for tag in pending {
        out.push_str(tag);
        out.push('\n');
    }
    out
}
