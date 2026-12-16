use balancer::routing::{
    resolve, AliasEntry, AliasTarget, HostEntry, Mode, PlaylistFormat, RoutingTable, StreamEntry,
    Target,
};

fn stream(station: &str, stream: &str) -> StreamEntry {
    StreamEntry {
        station: station.into(),
        stream: stream.into(),
        mount: format!("/{station}/{stream}"),
        mode: Mode::Redirect,
        name: station.into(),
        content_type: "audio/mpeg".into(),
    }
}

fn alias(host: Option<&str>, port: Option<u16>, path: &str, target: AliasTarget) -> AliasEntry {
    AliasEntry {
        host: host.map(Into::into),
        port,
        path: path.into(),
        target,
    }
}

fn to_stream(station: &str, stream: &str) -> AliasTarget {
    AliasTarget::Stream {
        station: station.into(),
        stream: stream.into(),
    }
}

fn table() -> RoutingTable {
    RoutingTable {
        version: "v1".into(),
        origin_url: "https://origin.radio.example".into(),
        platform_host: "stream.radio.example".into(),
        streams: vec![
            stream("visador", "mp3"),
            stream("visador", "aac-high"),
            stream("wismar", "mp3"),
        ],
        hosts: vec![HostEntry {
            host: "listen.visador.example".into(),
            station: "visador".into(),
        }],
        aliases: vec![
            alias(
                Some("listen.visador.example"),
                Some(8040),
                "/",
                to_stream("visador", "aac-high"),
            ),
            alias(
                Some("listen.visador.example"),
                None,
                "/",
                to_stream("visador", "mp3"),
            ),
            alias(
                Some("listen.visador.example"),
                None,
                "/visador.mp3",
                to_stream("visador", "mp3"),
            ),
            alias(None, Some(8010), "/", to_stream("wismar", "mp3")),
        ],
    }
}

fn mount(target: Option<Target>) -> Option<String> {
    match target {
        Some(Target::Stream(s)) => Some(s.mount),
        _ => None,
    }
}

#[test]
fn canonical_path_resolves_to_stream() {
    assert_eq!(
        mount(resolve(
            &table(),
            "stream.radio.example",
            443,
            "/visador/mp3"
        ))
        .as_deref(),
        Some("/visador/mp3")
    );
    assert_eq!(
        mount(resolve(
            &table(),
            "STREAM.radio.example:443",
            443,
            "/wismar/mp3/"
        ))
        .as_deref(),
        Some("/wismar/mp3")
    );
    // Auf dem eigenen Host eines Senders nur dessen Streams.
    assert_eq!(
        mount(resolve(
            &table(),
            "listen.visador.example",
            80,
            "/visador/aac-high"
        ))
        .as_deref(),
        Some("/visador/aac-high")
    );
    assert_eq!(
        resolve(&table(), "listen.visador.example", 80, "/wismar/mp3"),
        None
    );
}

#[test]
fn playlists_resolve() {
    match resolve(&table(), "stream.radio.example", 443, "/visador/mp3.m3u") {
        Some(Target::Playlist(s, PlaylistFormat::M3u)) => assert_eq!(s.mount, "/visador/mp3"),
        other => panic!("{other:?}"),
    }
    assert!(matches!(
        resolve(&table(), "stream.radio.example", 443, "/visador/mp3.pls"),
        Some(Target::Playlist(_, PlaylistFormat::Pls))
    ));
}

#[test]
fn alias_with_host_and_port_wins_over_alias_with_host() {
    assert_eq!(
        mount(resolve(&table(), "listen.visador.example", 8040, "/")).as_deref(),
        Some("/visador/aac-high")
    );
    assert_eq!(
        mount(resolve(&table(), "listen.visador.example", 80, "/")).as_deref(),
        Some("/visador/mp3")
    );
    assert_eq!(
        mount(resolve(&table(), "203.0.113.5", 8010, "/")).as_deref(),
        Some("/wismar/mp3")
    );
}

#[test]
fn shoutcast_legacy_paths_resolve() {
    for (host, port, path) in [
        ("LISTEN.Visador.Example", 8040, "/;"),
        ("listen.visador.example:8040", 8040, "/;stream.mp3"),
        ("listen.visador.example.", 8040, "/"),
    ] {
        assert_eq!(
            mount(resolve(&table(), host, port, path)).as_deref(),
            Some("/visador/aac-high"),
            "{host} {path}"
        );
    }
    assert_eq!(
        mount(resolve(
            &table(),
            "listen.visador.example",
            80,
            "/visador.mp3/"
        ))
        .as_deref(),
        Some("/visador/mp3")
    );
    assert_eq!(
        mount(resolve(&table(), "198.51.100.7", 8010, "/;")).as_deref(),
        Some("/wismar/mp3")
    );
}

#[test]
fn status_paths_resolve_on_station_host_only() {
    assert_eq!(
        resolve(&table(), "listen.visador.example", 80, "/7.html"),
        Some(Target::Status {
            station: "visador".into(),
            format: "shoutcast-7".into()
        })
    );
    assert_eq!(
        resolve(&table(), "198.51.100.7", 8010, "/currentsong"),
        Some(Target::Status {
            station: "wismar".into(),
            format: "currentsong".into()
        })
    );
    assert_eq!(
        resolve(&table(), "stream.radio.example", 443, "/7.html"),
        None
    );
}

#[test]
fn alias_to_status_resolves() {
    let mut t = table();
    t.aliases.push(alias(
        Some("listen.visador.example"),
        None,
        "/stats",
        AliasTarget::Status {
            station: "visador".into(),
            format: "icecast-json".into(),
        },
    ));
    assert_eq!(
        resolve(&t, "listen.visador.example", 80, "/stats"),
        Some(Target::Status {
            station: "visador".into(),
            format: "icecast-json".into()
        })
    );
}

#[test]
fn unknown_path_is_none() {
    assert_eq!(
        resolve(&table(), "stream.radio.example", 443, "/visador/opus"),
        None
    );
    assert_eq!(resolve(&table(), "stream.radio.example", 443, "/"), None);
    assert_eq!(
        resolve(&table(), "unbekannt.example", 80, "/visador/mp3"),
        None
    );
}
