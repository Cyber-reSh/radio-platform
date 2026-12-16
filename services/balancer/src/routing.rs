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
    Status { station: String, format: String },
}

/// Statuspfade im alten Format und ihr Name bei control.
pub const STATUS_PATHS: [(&str, &str); 4] = [
    ("/7.html", "shoutcast-7"),
    ("/currentsong", "currentsong"),
    ("/status-json.xsl", "icecast-json"),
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
