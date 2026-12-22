//! Verzeichnis der Mounts, das der Encoder neben die Stille-Dateien legt. Der Speiser prüft jeden Eintrag
//! streng, weil Mount und Dateiname in die Konfiguration von Icecast und in Pfade wandern.

use crate::frames::Codec;
use serde::Deserialize;
use std::collections::BTreeMap;
use std::fmt;
use std::time::Duration;

pub const VERSION: u32 = 1;
/// Grenzen der Haltefrist in Sekunden; control bietet denselben Bereich an.
pub const MAX_HOLD_SECONDS: std::ops::RangeInclusive<u64> = 5..=86_400;

#[derive(Deserialize)]
struct RawManifest {
    version: u32,
    prefix: String,
    max_hold_seconds: u64,
    #[serde(default)]
    mounts: Vec<RawEntry>,
}

#[derive(Deserialize)]
struct RawEntry {
    mount: String,
    file: String,
    content_type: String,
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Entry {
    pub mount: String,
    pub file: String,
    pub content_type: String,
    pub codec: Codec,
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Plan {
    pub prefix: String,
    pub max_hold: Duration,
    /// Gültige Einträge, nach Mount sortiert.
    pub entries: Vec<Entry>,
    /// Übersprungene Einträge mit Grund, für das Protokoll.
    pub skipped: Vec<String>,
}

impl Plan {
    /// Kein Mount bekommt einen Ausweich: der Stand ohne Verzeichnis und bei abgeschalteter Überbrückung.
    pub fn empty() -> Self {
        Self {
            prefix: String::new(),
            max_hold: Duration::from_secs(*MAX_HOLD_SECONDS.start()),
            entries: Vec::new(),
            skipped: Vec::new(),
        }
    }
}

#[derive(Debug, PartialEq, Eq)]
pub struct ManifestError(pub String);

impl fmt::Display for ManifestError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(&self.0)
    }
}

impl std::error::Error for ManifestError {}

pub fn parse(json: &str, max_mounts: usize) -> Result<Plan, ManifestError> {
    let raw: RawManifest = serde_json::from_str(json)
        .map_err(|e| ManifestError(format!("Das Verzeichnis ist kein gültiges JSON ({e}).")))?;
    if raw.version != VERSION {
        return Err(ManifestError(format!(
            "Das Verzeichnis hat die Version {}, der Speiser liest Version {VERSION}. Encoder und Icecast brauchen denselben Stand der Plattform.",
            raw.version
        )));
    }
    if !valid_prefix(&raw.prefix) {
        return Err(ManifestError(format!(
            "Die Vorsilbe „{}“ der Ausweich-Mounts passt nicht zur Form /_name (a-z, 0-9, Bindestrich, höchstens 30 Zeichen).",
            raw.prefix
        )));
    }
    if !MAX_HOLD_SECONDS.contains(&raw.max_hold_seconds) {
        return Err(ManifestError(format!(
            "Die Haltefrist von {} s liegt außerhalb von {} bis {} s.",
            raw.max_hold_seconds,
            MAX_HOLD_SECONDS.start(),
            MAX_HOLD_SECONDS.end()
        )));
    }

    let mut entries = BTreeMap::new();
    let mut skipped = Vec::new();
    for entry in raw.mounts {
        let reason = if !valid_mount(&entry.mount) {
            Some("der Mount passt nicht zur Form /sender/stream".to_owned())
        } else if !valid_file(&entry.file) {
            Some(format!(
                "der Dateiname „{}“ passt nicht zur Form <64 Hex-Zeichen>.bin",
                entry.file
            ))
        } else if Codec::from_content_type(&entry.content_type).is_none() {
            Some(format!(
                "der Inhaltstyp „{}“ ist weder audio/mpeg noch audio/aac",
                entry.content_type
            ))
        } else if entries.contains_key(&entry.mount) {
            Some("der Mount steht doppelt im Verzeichnis".to_owned())
        } else if entries.len() >= max_mounts {
            Some(format!("mehr als {max_mounts} Mounts (STANDBY_MAX_MOUNTS)"))
        } else {
            None
        };
        match (reason, Codec::from_content_type(&entry.content_type)) {
            (None, Some(codec)) => {
                entries.insert(
                    entry.mount.clone(),
                    Entry {
                        mount: entry.mount,
                        file: entry.file,
                        content_type: entry.content_type,
                        codec,
                    },
                );
            }
            (reason, _) => skipped.push(format!(
                "Mount „{}“ bleibt ohne Ausweich: {}.",
                entry.mount,
                reason.unwrap_or_default()
            )),
        }
    }
    Ok(Plan {
        prefix: raw.prefix,
        max_hold: Duration::from_secs(raw.max_hold_seconds),
        entries: entries.into_values().collect(),
        skipped,
    })
}

/// Ein Kürzel wie bei Sendern und Streams: a-z, 0-9, Bindestrich innen, höchstens 40 Zeichen.
fn valid_slug(slug: &str) -> bool {
    let bytes = slug.as_bytes();
    !bytes.is_empty()
        && bytes.len() <= 40
        && bytes[0] != b'-'
        && bytes[bytes.len() - 1] != b'-'
        && bytes
            .iter()
            .all(|b| b.is_ascii_lowercase() || b.is_ascii_digit() || *b == b'-')
}

fn valid_mount(mount: &str) -> bool {
    let mut parts = mount.split('/');
    parts.next() == Some("")
        && parts.next().is_some_and(valid_slug)
        && parts.next().is_some_and(valid_slug)
        && parts.next().is_none()
}

/// Die Vorsilbe beginnt mit „/_“; Kürzel von Sendern beginnen nie mit einem Unterstrich, so überschneidet
/// sich kein Ausweich-Mount mit einem Sender.
fn valid_prefix(prefix: &str) -> bool {
    prefix
        .strip_prefix("/_")
        .is_some_and(|name| name.len() <= 30 && valid_slug(name))
}

fn valid_file(file: &str) -> bool {
    file.strip_suffix(".bin").is_some_and(|key| {
        key.len() == 64
            && key
                .bytes()
                .all(|b| b.is_ascii_digit() || (b'a'..=b'f').contains(&b))
    })
}

#[cfg(test)]
mod tests {
    use super::*;

    const KEY: &str = "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef";

    fn manifest(mounts: &str) -> String {
        format!(
            r#"{{"version":1,"prefix":"/_standby","max_hold_seconds":180,"mounts":[{mounts}]}}"#
        )
    }

    fn entry(mount: &str, file: &str, content_type: &str) -> String {
        format!(r#"{{"mount":"{mount}","file":"{file}","content_type":"{content_type}"}}"#)
    }

    #[test]
    fn valid_entries_are_sorted_by_mount() {
        let file = format!("{KEY}.bin");
        let json = manifest(&format!(
            "{},{}",
            entry("/wismar/mp3", &file, "audio/mpeg"),
            entry("/luebeck/aac-low", &file, "audio/aac")
        ));
        let plan = parse(&json, 10).unwrap();
        assert_eq!(plan.prefix, "/_standby");
        assert_eq!(plan.max_hold, Duration::from_secs(180));
        assert!(plan.skipped.is_empty());
        assert_eq!(
            plan.entries,
            vec![
                Entry {
                    mount: "/luebeck/aac-low".into(),
                    file: file.clone(),
                    content_type: "audio/aac".into(),
                    codec: Codec::Aac
                },
                Entry {
                    mount: "/wismar/mp3".into(),
                    file,
                    content_type: "audio/mpeg".into(),
                    codec: Codec::Mp3
                },
            ]
        );
    }

    #[test]
    fn other_prefix_and_hold_time_are_read() {
        let plan = parse(
            r#"{"version":1,"prefix":"/_pause-1","max_hold_seconds":5,"mounts":[]}"#,
            10,
        )
        .unwrap();
        assert_eq!(plan.prefix, "/_pause-1");
        assert_eq!(plan.max_hold, Duration::from_secs(5));
        assert!(plan.entries.is_empty());
    }

    #[test]
    fn entries_that_could_leave_their_place_are_skipped_with_a_reason() {
        let file = format!("{KEY}.bin");
        let bad_mounts = [
            "/a/b/c",
            "/a",
            "a/b",
            "/a/../b",
            "/A/b",
            "/a/b c",
            "/a/-b",
            "/a/b\"><x",
            "/_standby/a",
            "//b",
        ];
        for mount in bad_mounts {
            let json = manifest(&entry(&mount.replace('"', "\\\""), &file, "audio/mpeg"));
            let plan = parse(&json, 10).unwrap();
            assert!(plan.entries.is_empty(), "{mount}");
            assert_eq!(plan.skipped.len(), 1, "{mount}");
            assert!(
                plan.skipped[0].ends_with("der Mount passt nicht zur Form /sender/stream."),
                "{}",
                plan.skipped[0]
            );
        }
        for bad_file in [
            "../x.bin",
            "0123.bin",
            &format!("{KEY}.mp3"),
            &format!("{}.bin", KEY.to_uppercase()),
            &format!("x/{KEY}.bin"),
        ] {
            let plan = parse(&manifest(&entry("/a/b", bad_file, "audio/mpeg")), 10).unwrap();
            assert!(plan.entries.is_empty(), "{bad_file}");
            assert!(
                plan.skipped[0].contains("passt nicht zur Form <64 Hex-Zeichen>.bin"),
                "{}",
                plan.skipped[0]
            );
        }
        let plan = parse(&manifest(&entry("/a/b", &file, "audio/ogg")), 10).unwrap();
        assert_eq!(
            plan.skipped,
            ["Mount „/a/b“ bleibt ohne Ausweich: der Inhaltstyp „audio/ogg“ ist weder audio/mpeg noch audio/aac."]
        );
    }

    #[test]
    fn duplicates_and_entries_beyond_the_limit_are_skipped() {
        let file = format!("{KEY}.bin");
        let json = manifest(&format!(
            "{},{},{},{}",
            entry("/a/x", &file, "audio/mpeg"),
            entry("/a/x", &file, "audio/aac"),
            entry("/a/y", &file, "audio/mpeg"),
            entry("/a/z", &file, "audio/mpeg")
        ));
        let plan = parse(&json, 2).unwrap();
        let mounts: Vec<&str> = plan.entries.iter().map(|e| e.mount.as_str()).collect();
        assert_eq!(mounts, ["/a/x", "/a/y"]);
        assert_eq!(plan.entries[0].codec, Codec::Mp3);
        assert_eq!(
            plan.skipped,
            [
                "Mount „/a/x“ bleibt ohne Ausweich: der Mount steht doppelt im Verzeichnis.",
                "Mount „/a/z“ bleibt ohne Ausweich: mehr als 2 Mounts (STANDBY_MAX_MOUNTS)."
            ]
        );
    }

    #[test]
    fn a_broken_manifest_is_rejected_as_a_whole() {
        let cases = [
            ("{", "Das Verzeichnis ist kein gültiges JSON"),
            (
                r#"{"version":2,"prefix":"/_standby","max_hold_seconds":180,"mounts":[]}"#,
                "Das Verzeichnis hat die Version 2, der Speiser liest Version 1.",
            ),
            (
                r#"{"version":1,"prefix":"/standby","max_hold_seconds":180,"mounts":[]}"#,
                "Die Vorsilbe „/standby“ der Ausweich-Mounts passt nicht zur Form /_name",
            ),
            (
                r#"{"version":1,"prefix":"/_a/b","max_hold_seconds":180,"mounts":[]}"#,
                "Die Vorsilbe „/_a/b“",
            ),
            (
                r#"{"version":1,"prefix":"/_standby","max_hold_seconds":4,"mounts":[]}"#,
                "Die Haltefrist von 4 s liegt außerhalb von 5 bis 86400 s.",
            ),
            (
                r#"{"version":1,"prefix":"/_standby","max_hold_seconds":86401,"mounts":[]}"#,
                "Die Haltefrist von 86401 s",
            ),
        ];
        for (json, start) in cases {
            let err = parse(json, 10).unwrap_err().to_string();
            assert!(err.starts_with(start), "{err}");
        }
    }
}
