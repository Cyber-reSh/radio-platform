//! Routing-Tabelle aus control und die Auflösung einer Anfrage (Host, lokaler Port, Pfad) auf ein Ziel.

use serde::{Deserialize, Serialize};

#[derive(Clone, Debug, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct RoutingTable {
    pub version: String,
    pub origin_url: String,
    #[serde(default)]
    pub platform_host: String,
    pub streams: Vec<StreamEntry>,
    #[serde(default)]
    pub hosts: Vec<HostEntry>,
    #[serde(default)]
    pub aliases: Vec<AliasEntry>,
    /// Domain der Hörer-Adressen je Sender: `<kürzel>.<out_domain>`. Leer: keine solchen Adressen.
    #[serde(default)]
    pub out_domain: String,
    /// Domains der Zuspielung je Sender: `<kürzel>.<domain>` (mit TLS und ohne).
    #[serde(default)]
    pub ingest_domains: Vec<String>,
    /// Harbor-Port je Sender im Encoder, Ziel des Gateways für die Zuspielung.
    #[serde(default)]
    pub ingest: Vec<IngestEntry>,
    /// Sender mit HLS und ihre Qualitäten in der Reihenfolge, in der die Hauptliste sie nennt.
    #[serde(default)]
    pub hls: Vec<HlsStation>,
    /// Fristen für HLS aus den Einstellungen von control.
    #[serde(default)]
    pub hls_settings: HlsTiming,
    /// Sender, die Video eingeschaltet haben. Ihre Qualitäten stehen in der Hauptliste, die die Annahme schreibt.
    #[serde(default)]
    pub video: Vec<String>,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct HlsStation {
    pub station: String,
    #[serde(default)]
    pub variants: Vec<HlsVariant>,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct HlsVariant {
    /// Name der Qualität, zugleich Name von Liste und Ordner im Volume, etwa `aac-96`.
    pub variant: String,
    /// Kennung des Codecs für die Hauptliste, etwa `mp4a.40.2`.
    pub codec: String,
    /// Bitrate in bit/s.
    pub bandwidth: u64,
}

/// Fristen für HLS. Die Vorgaben gelten nur, wenn eine ältere Steuerung die Angaben nicht schickt; sie entsprechen
/// den Vorgaben der Einstellungen `hls.link_ttl_seconds`, `hls.segment_seconds` und `hls.playlist_segments`.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(default)]
pub struct HlsTiming {
    /// So lange gilt ein Segmentlink.
    pub link_ttl_seconds: u64,
    pub segment_seconds: u64,
    pub playlist_segments: u64,
}

impl Default for HlsTiming {
    fn default() -> Self {
        Self {
            link_ttl_seconds: 120,
            segment_seconds: 4,
            playlist_segments: 6,
        }
    }
}

impl HlsTiming {
    /// So lange dürfen Zwischenspeicher ein Segment behalten: die Länge der Wiedergabeliste.
    pub fn segment_max_age(&self) -> u64 {
        self.segment_seconds.saturating_mul(self.playlist_segments)
    }
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct IngestEntry {
    pub station: String,
    pub port: u16,
    /// Erlaubt der Sender die Zuspielung ohne TLS? Ohne Angabe ja, damit eine ältere Steuerung nichts abschneidet.
    #[serde(default = "plain_by_default")]
    pub plain: bool,
}

fn plain_by_default() -> bool {
    true
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct StreamEntry {
    pub station: String,
    pub stream: String,
    pub mount: String,
    pub mode: Mode,
    #[serde(default)]
    pub name: String,
    #[serde(default)]
    pub content_type: String,
    /// Shoutcast-kompatibel: Der Stream bekommt auf `<kürzel>.<out_domain>` die Pfade und Seiten von Shoutcast.
    #[serde(default)]
    pub shoutcast: bool,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum Mode {
    Redirect,
    Proxy,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct HostEntry {
    pub host: String,
    pub station: String,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
pub struct AliasEntry {
    pub host: Option<String>,
    pub port: Option<u16>,
    pub path: String,
    pub target: AliasTarget,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(tag = "kind", rename_all = "lowercase")]
pub enum AliasTarget {
    Stream { station: String, stream: String },
    Status { station: String, format: String },
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum PlaylistFormat {
    M3u,
    Pls,
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub enum Target {
    Stream(StreamEntry),
    Playlist(StreamEntry, PlaylistFormat),
    Status {
        station: String,
        format: String,
        /// Stream, auf den sich die Seite bezieht (`?stream=` bei control); ohne Angabe wählt control.
        stream: Option<String>,
    },
    /// Hauptliste eines Senders mit HLS (`/hls/live.m3u8` auf seiner Adresse).
    HlsMaster {
        station: String,
    },
    /// Medienliste einer Qualität (`/hls/<qualität>.m3u8` auf der Adresse des Senders).
    HlsMedia {
        station: String,
        variant: String,
    },
    /// Segment (`/hls/<kürzel>/<qualität>/<datei>` auf der Adresse des Senders oder dem Plattform-Host).
    HlsSegment {
        station: String,
        variant: String,
        file: String,
    },
    /// Hauptliste eines Senders mit Video (`/video/live.m3u8` auf seiner Adresse).
    VideoMaster {
        station: String,
    },
    /// Medienliste einer Qualität mit Bild (`/video/<qualität>.m3u8` auf der Adresse des Senders).
    VideoMedia {
        station: String,
        variant: String,
    },
    /// Segment mit Bild (`/video/<kürzel>/<qualität>/<datei>`), auf denselben Hosts wie ein Segment des Hörfunks.
    VideoSegment {
        station: String,
        variant: String,
        file: String,
    },
}

/// Hauptliste eines Senders mit HLS, unter `/hls/` auf seiner Adresse.
pub const HLS_MASTER_FILE: &str = "live.m3u8";

/// Statuspfade im alten Format und ihr Name bei control.
pub const STATUS_PATHS: [(&str, &str); 4] = [
    ("/7.html", "shoutcast-7"),
    ("/currentsong", "currentsong"),
    ("/status-json.xsl", "icecast-json"),
    ("/played.html", "played-html"),
];

/// Shoutcast-Pfade auf der Hörer-Adresse eines Senders und ihr Name bei control.
pub const SHOUTCAST_STATUS_PATHS: [(&str, &str); 6] = [
    ("/7.html", "shoutcast-7"),
    ("/currentsong", "currentsong"),
    ("/stats", "shoutcast-stats"),
    ("/statistics", "shoutcast-stats"),
    ("/played", "played-html"),
    ("/played.html", "played-html"),
];

/// Host klein und ohne Port, Pfad ohne Shoutcast-Endung „;…“ und ohne „/“ am Ende.
pub fn normalize(host: &str, path: &str) -> (String, String) {
    let host = host.trim();
    let host = match host.rfind(':') {
        Some(index)
            if !host.ends_with(']') && host[index + 1..].chars().all(|c| c.is_ascii_digit()) =>
        {
            &host[..index]
        }
        _ => host,
    };
    let host = host.trim_end_matches('.').to_ascii_lowercase();

    let path = path.split('?').next().unwrap_or("");
    let path = match path.find(';') {
        Some(index) => &path[..index],
        None => path,
    };
    let path = path.trim_end_matches('/');
    let path = if path.is_empty() {
        "/".to_owned()
    } else if path.starts_with('/') {
        path.to_owned()
    } else {
        format!("/{path}")
    };
    (host, path)
}

impl RoutingTable {
    pub fn stream(&self, station: &str, stream: &str) -> Option<&StreamEntry> {
        self.streams
            .iter()
            .find(|s| s.station == station && s.stream == stream)
    }

    /// Host aus `origin_url`: Über ihn holen die Edge-Server Segmente ab.
    fn origin_host(&self) -> Option<String> {
        let (_, rest) = self.origin_url.split_once("://")?;
        let (host, _) = normalize(rest.split('/').next()?, "/");
        (!host.is_empty()).then_some(host)
    }

    /// Qualitäten eines Senders mit HLS; `None` ohne HLS.
    pub fn hls_variants(&self, station: &str) -> Option<&[HlsVariant]> {
        self.hls
            .iter()
            .find(|h| h.station == station && !h.variants.is_empty())
            .map(|h| h.variants.as_slice())
    }

    /// Ob ein Sender Video eingeschaltet hat.
    pub fn has_video(&self, station: &str) -> bool {
        self.video.iter().any(|s| s == station)
    }

    /// Ob Segmente eines Senders unter diesem Host abrufbar sind: auf seiner Adresse, dem Plattform-Host und dem Host
    /// des Origin, über den die Edge-Server sie holen.
    fn serves_segments(&self, host: &str, own: Option<&str>, station: &str) -> bool {
        let on_platform =
            !self.platform_host.is_empty() && host == self.platform_host.to_ascii_lowercase();
        let on_origin = self.origin_host().is_some_and(|origin| origin == host);
        on_platform || on_origin || own == Some(station)
    }

    /// Adressen für Video unter `/video/`, nach denselben Regeln wie [`Self::hls_target`]. Welche Qualitäten es gibt,
    /// steht im Ordner des Senders; hier zählt, dass jeder Teil ein einfacher Name ist.
    fn video_target(&self, host: &str, path: &str) -> Option<Target> {
        let rest = path.split('?').next()?.strip_prefix("/video/")?;
        let parts: Vec<&str> = rest.split('/').collect();
        let (host, _) = normalize(host, "/");
        let own = self.listener_station(&host);
        match parts.as_slice() {
            [file] => {
                let station = own.filter(|station| self.has_video(station))?;
                if *file == HLS_MASTER_FILE {
                    return Some(Target::VideoMaster {
                        station: station.to_owned(),
                    });
                }
                let variant = file.strip_suffix(".m3u8")?;
                crate::hls::plain_name(variant).then(|| Target::VideoMedia {
                    station: station.to_owned(),
                    variant: variant.to_owned(),
                })
            }
            [station, variant, file] => {
                let allowed = self.has_video(station)
                    && self.serves_segments(&host, own, station)
                    && crate::hls::plain_name(variant)
                    && crate::hls::is_video_segment_file(file);
                allowed.then(|| Target::VideoSegment {
                    station: (*station).to_owned(),
                    variant: (*variant).to_owned(),
                    file: (*file).to_owned(),
                })
            }
            _ => None,
        }
    }

    /// HLS-Adressen. Hier zählt der Pfad genau so, wie er ankommt, ohne Dekodierung und ohne Kürzen: Jeder Teil muss
    /// ein bekannter Name sein, damit nichts aus dem Ordner eines Senders führt. Listen gibt es nur auf der Adresse
    /// eines Senders, Segmente dort, auf dem Plattform-Host und auf dem Host des Origin, über den die Edge-Server
    /// sie holen.
    fn hls_target(&self, host: &str, path: &str) -> Option<Target> {
        let rest = path.split('?').next()?.strip_prefix("/hls/")?;
        let parts: Vec<&str> = rest.split('/').collect();
        let (host, _) = normalize(host, "/");
        let own = self.listener_station(&host);
        match parts.as_slice() {
            [file] => {
                let station = own?;
                let variants = self.hls_variants(station)?;
                if *file == HLS_MASTER_FILE {
                    return Some(Target::HlsMaster {
                        station: station.to_owned(),
                    });
                }
                let name = file.strip_suffix(".m3u8")?;
                variants
                    .iter()
                    .find(|v| v.variant == name)
                    .map(|v| Target::HlsMedia {
                        station: station.to_owned(),
                        variant: v.variant.clone(),
                    })
            }
            [station, variant, file] => {
                if !self.serves_segments(&host, own, station) || !crate::hls::is_segment_file(file)
                {
                    return None;
                }
                self.hls_variants(station)?
                    .iter()
                    .find(|v| v.variant == *variant)
                    .map(|v| Target::HlsSegment {
                        station: (*station).to_owned(),
                        variant: v.variant.clone(),
                        file: (*file).to_owned(),
                    })
            }
            _ => None,
        }
    }

    /// Sender aus `<kürzel>.<domain>`, wenn es ihn in der Tabelle gibt.
    fn subdomain_station<'a>(&'a self, host: &str, domain: &str) -> Option<&'a str> {
        let domain = domain.trim().trim_end_matches('.');
        if domain.is_empty() {
            return None;
        }
        let label = host.strip_suffix(domain)?.strip_suffix('.')?;
        if label.is_empty() || label.contains('.') {
            return None;
        }
        self.streams
            .iter()
            .map(|s| s.station.as_str())
            .chain(self.ingest.iter().map(|i| i.station.as_str()))
            .find(|s| s.eq_ignore_ascii_case(label))
    }

    /// Sender der Hörer-Adresse `<kürzel>.<out_domain>`.
    pub fn out_station(&self, host: &str) -> Option<&str> {
        let (host, _) = normalize(host, "/");
        self.subdomain_station(&host, &self.out_domain.to_ascii_lowercase())
    }

    /// Harbor-Port des Senders zur Adresse der Zuspielung (`<kürzel>.<domain>` aus `ingest_domains`).
    pub fn ingest_port(&self, host: &str) -> Option<u16> {
        let (host, _) = normalize(host, "/");
        let station = self
            .ingest_domains
            .iter()
            .find_map(|d| self.subdomain_station(&host, &d.to_ascii_lowercase()))?;
        self.ingest
            .iter()
            .find(|i| i.station == station)
            .map(|i| i.port)
    }

    /// Eintrag des Senders zur Adresse der Zuspielung, mit Port und Erlaubnis für die Zuspielung ohne TLS.
    pub fn ingest_entry(&self, host: &str) -> Option<&IngestEntry> {
        let (host, _) = normalize(host, "/");
        let station = self
            .ingest_domains
            .iter()
            .find_map(|d| self.subdomain_station(&host, &d.to_ascii_lowercase()))?;
        self.ingest.iter().find(|i| i.station == station)
    }

    /// Shoutcast-kompatible Streams eines Senders in fester Reihenfolge: MP3 zuerst, dann nach Name.
    /// Die Stelle in dieser Liste ist die Stream-Nummer von Shoutcast (`sid`, ab 1).
    pub fn shoutcast_streams(&self, station: &str) -> Vec<&StreamEntry> {
        let mut list: Vec<&StreamEntry> = self
            .streams
            .iter()
            .filter(|s| s.station == station && s.shoutcast)
            .collect();
        list.sort_by_key(|s| (s.content_type != "audio/mpeg", s.stream.clone()));
        list
    }

    /// Sender einer Adresse, unter der Hörer ihn erreichen: Hörer-Adresse `<kürzel>.<out_domain>` oder eigener Host.
    pub fn listener_station(&self, host: &str) -> Option<&str> {
        let (host, _) = normalize(host, "/");
        self.out_station(&host).or_else(|| self.host_station(&host))
    }

    fn host_station(&self, host: &str) -> Option<&str> {
        self.hosts
            .iter()
            .find(|h| h.host.eq_ignore_ascii_case(host))
            .map(|h| h.station.as_str())
    }

    /// Sender, dem ein Altport gehört (über Aliase ohne Host).
    fn port_station(&self, port: u16) -> Option<&str> {
        let mut stations = self
            .aliases
            .iter()
            .filter(|a| a.host.is_none() && a.port == Some(port))
            .map(|a| a.target.station());
        let first = stations.next()?;
        stations.all(|s| s == first).then_some(first)
    }

    fn alias_target(&self, alias: &AliasEntry) -> Option<Target> {
        match &alias.target {
            AliasTarget::Stream { station, stream } => {
                self.stream(station, stream).cloned().map(Target::Stream)
            }
            AliasTarget::Status { station, format } => Some(Target::Status {
                station: station.clone(),
                format: format.clone(),
                stream: None,
            }),
        }
    }
}

impl AliasTarget {
    pub fn station(&self) -> &str {
        match self {
            AliasTarget::Stream { station, .. } | AliasTarget::Status { station, .. } => station,
        }
    }
}

/// Löst eine Anfrage auf. Vorrang: Alias mit Host und Port, Alias mit Host, Alias mit Port,
/// `/{station}/{stream}`, `/{station}/{stream}.m3u|.pls`, Statuspfade auf Hosts oder Ports eines Senders.
pub fn resolve(table: &RoutingTable, host: &str, port: u16, path: &str) -> Option<Target> {
    resolve_request(table, host, port, path, "")
}

/// Wert eines Parameters aus der Abfrage (`a=1&b=2`).
fn query_value<'a>(query: &'a str, name: &str) -> Option<&'a str> {
    query
        .trim_start_matches('?')
        .split('&')
        .filter_map(|pair| pair.split_once('=').or(Some((pair, ""))))
        .find(|(key, _)| *key == name)
        .map(|(_, value)| value)
}

/// Wie [`resolve`], mit der Abfrage für die Stream-Nummer von Shoutcast (`?sid=`).
pub fn resolve_request(
    table: &RoutingTable,
    host: &str,
    port: u16,
    path: &str,
    query: &str,
) -> Option<Target> {
    if let Some(target) = table.hls_target(host, path) {
        return Some(target);
    }
    if let Some(target) = table.video_target(host, path) {
        return Some(target);
    }
    if let Some(station) = table.out_station(host) {
        return resolve_out(table, station, path, query);
    }
    let (host, path) = normalize(host, path);
    let alias_path = |a: &AliasEntry| normalize("", &a.path).1 == path;
    let host_matches = |a: &AliasEntry| {
        a.host
            .as_deref()
            .is_some_and(|h| normalize(h, "/").0 == host)
    };

    let candidates = [
        table
            .aliases
            .iter()
            .find(|a| host_matches(a) && a.port == Some(port) && alias_path(a)),
        table
            .aliases
            .iter()
            .find(|a| host_matches(a) && a.port.is_none() && alias_path(a)),
        table
            .aliases
            .iter()
            .find(|a| a.host.is_none() && a.port == Some(port) && alias_path(a)),
    ];
    for alias in candidates.into_iter().flatten() {
        if let Some(target) = table.alias_target(alias) {
            return Some(target);
        }
    }

    let host_station = table.host_station(&host);
    let on_platform =
        !table.platform_host.is_empty() && host == table.platform_host.to_ascii_lowercase();
    let segments: Vec<&str> = path.trim_start_matches('/').split('/').collect();
    if let [station, last] = segments.as_slice() {
        if on_platform || host_station == Some(*station) {
            let (stream, playlist) = match last.rsplit_once('.') {
                Some((name, "m3u")) => (name, Some(PlaylistFormat::M3u)),
                Some((name, "pls")) => (name, Some(PlaylistFormat::Pls)),
                _ => (*last, None),
            };
            if let Some(entry) = table.stream(station, stream) {
                return Some(match playlist {
                    Some(format) => Target::Playlist(entry.clone(), format),
                    None => Target::Stream(entry.clone()),
                });
            }
        }
    }

    let status_station = host_station.or_else(|| table.port_station(port))?;
    STATUS_PATHS
        .iter()
        .find(|(p, _)| *p == path)
        .map(|(_, format)| Target::Status {
            station: status_station.to_owned(),
            format: (*format).to_owned(),
            stream: None,
        })
}

/// Hörer-Adresse eines Senders (`<kürzel>.<out_domain>`): `/<stream>`, `/<stream>.m3u|.pls`, `/status-json.xsl`.
/// Hat der Sender Shoutcast-kompatible Streams, gelten dazu `/`, `/;`, `/stream/<sid>`, `/listen.pls` und die
/// Statusseiten von Shoutcast; `?sid=` wählt den Stream, ohne Angabe gilt der erste.
fn resolve_out(table: &RoutingTable, station: &str, path: &str, query: &str) -> Option<Target> {
    let (_, path) = normalize("", path);
    let segments: Vec<&str> = path.trim_start_matches('/').split('/').collect();
    let single = match segments.as_slice() {
        [one] => Some(*one),
        [prefix, one] if *prefix == station => Some(*one),
        _ => None,
    };
    if let Some(last) = single.filter(|s| !s.is_empty()) {
        let (stream, playlist) = match last.rsplit_once('.') {
            Some((name, "m3u")) => (name, Some(PlaylistFormat::M3u)),
            Some((name, "pls")) => (name, Some(PlaylistFormat::Pls)),
            _ => (last, None),
        };
        if let Some(entry) = table.stream(station, stream) {
            return Some(match playlist {
                Some(format) => Target::Playlist(entry.clone(), format),
                None => Target::Stream(entry.clone()),
            });
        }
    }
    if path == "/status-json.xsl" {
        return Some(Target::Status {
            station: station.to_owned(),
            format: "icecast-json".into(),
            stream: None,
        });
    }

    let shoutcast = table.shoutcast_streams(station);
    if shoutcast.is_empty() {
        return None;
    }
    let by_sid = |sid: Option<&str>| -> Option<&StreamEntry> {
        let index: usize = match sid {
            None | Some("") => 1,
            Some(raw) => raw.parse().ok()?,
        };
        index.checked_sub(1).and_then(|i| shoutcast.get(i)).copied()
    };
    let sid = query_value(query, "sid");
    match segments.as_slice() {
        [""] | ["stream"] => return by_sid(sid).cloned().map(Target::Stream),
        ["stream", number] => return by_sid(Some(number)).cloned().map(Target::Stream),
        ["listen.pls"] => {
            return by_sid(sid)
                .cloned()
                .map(|entry| Target::Playlist(entry, PlaylistFormat::Pls))
        }
        _ => {}
    }
    let entry = by_sid(sid)?;
    SHOUTCAST_STATUS_PATHS
        .iter()
        .find(|(p, _)| *p == path)
        .map(|(_, format)| Target::Status {
            station: station.to_owned(),
            format: (*format).to_owned(),
            stream: Some(entry.stream.clone()),
        })
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn normalize_handles_shoutcast_suffixes() {
        assert_eq!(
            normalize("LISTEN.Visador.Example:8040", "/;"),
            ("listen.visador.example".into(), "/".into())
        );
        assert_eq!(normalize("x", "/;stream.mp3"), ("x".into(), "/".into()));
        assert_eq!(
            normalize("x.", "/visador.mp3/"),
            ("x".into(), "/visador.mp3".into())
        );
        assert_eq!(
            normalize("x", "/a/b?src=radiode"),
            ("x".into(), "/a/b".into())
        );
        assert_eq!(normalize("[::1]", "/"), ("[::1]".into(), "/".into()));
    }
}
