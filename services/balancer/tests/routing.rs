use balancer::routing::{
    resolve, resolve_request, AliasEntry, AliasTarget, HostEntry, Mode, PlaylistFormat,
    RoutingTable, StreamEntry, Target,
};

fn stream(station: &str, stream: &str) -> StreamEntry {
    StreamEntry {
        station: station.into(),
        stream: stream.into(),
        mount: format!("/{station}/{stream}"),
        mode: Mode::Redirect,
        name: station.into(),
        content_type: "audio/mpeg".into(),
        shoutcast: false,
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
        ..Default::default()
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
            format: "shoutcast-7".into(),
            stream: None
        })
    );
    assert_eq!(
        resolve(&table(), "198.51.100.7", 8010, "/currentsong"),
        Some(Target::Status {
            station: "wismar".into(),
            format: "currentsong".into(),
            stream: None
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
            format: "icecast-json".into(),
            stream: None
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

fn out_table() -> RoutingTable {
    let mut t = table();
    t.out_domain = "out.radio.example".into();
    t.ingest_domains = vec!["in.radio.example".into(), "in-legacy.radio.example".into()];
    // Ohne Angabe aus control gilt die Zuspielung ohne TLS als erlaubt (ältere Steuerung beim Aktualisieren).
    let parsed: balancer::routing::IngestEntry =
        serde_json::from_str(r#"{"station":"x","port":8100}"#).unwrap();
    assert!(parsed.plain);
    let parsed: balancer::routing::IngestEntry =
        serde_json::from_str(r#"{"station":"x","port":8100,"plain":false}"#).unwrap();
    assert!(!parsed.plain);
    t.ingest = vec![balancer::routing::IngestEntry {
        plain: false,
        station: "wismar".into(),
        port: 8102,
    }];
    let mut aac = stream("wismar", "aac-high");
    aac.content_type = "audio/aac".into();
    aac.shoutcast = true;
    t.streams.push(aac);
    for s in t.streams.iter_mut() {
        if s.station == "wismar" && s.stream == "mp3" {
            s.shoutcast = true;
        }
    }
    t
}

fn status(station: &str, format: &str, stream: Option<&str>) -> Option<Target> {
    Some(Target::Status {
        station: station.into(),
        format: format.into(),
        stream: stream.map(Into::into),
    })
}

#[test]
fn out_host_serves_streams_of_its_station() {
    let t = out_table();
    assert_eq!(
        mount(resolve(
            &t,
            "Visador.Out.Radio.Example:443",
            443,
            "/aac-high"
        ))
        .as_deref(),
        Some("/visador/aac-high")
    );
    assert_eq!(
        mount(resolve(&t, "visador.out.radio.example", 80, "/visador/mp3")).as_deref(),
        Some("/visador/mp3")
    );
    assert!(matches!(
        resolve(&t, "visador.out.radio.example", 443, "/mp3.pls"),
        Some(Target::Playlist(_, PlaylistFormat::Pls))
    ));
    // Fremde Streams, unbekannte Sender und tiefere Ebenen gehen nicht.
    assert_eq!(
        resolve(&t, "visador.out.radio.example", 443, "/wismar/mp3"),
        None
    );
    assert_eq!(resolve(&t, "luebeck.out.radio.example", 443, "/mp3"), None);
    assert_eq!(
        resolve(&t, "a.visador.out.radio.example", 443, "/mp3"),
        None
    );
    assert_eq!(
        resolve(&t, "visador.out.radio.example", 443, "/status-json.xsl"),
        status("visador", "icecast-json", None)
    );
}

#[test]
fn shoutcast_paths_only_with_shoutcast_streams() {
    let t = out_table();
    // visador hat keinen Shoutcast-Stream: keine Shoutcast-Pfade.
    for path in ["/", "/;", "/7.html", "/stats", "/listen.pls", "/stream/1"] {
        assert_eq!(
            resolve(&t, "visador.out.radio.example", 443, path),
            None,
            "{path}"
        );
    }
    // wismar: MP3 ist sid 1, AAC sid 2.
    for path in ["/", "/;", "/;stream.mp3", "/stream", "/stream/1/"] {
        assert_eq!(
            mount(resolve(&t, "wismar.out.radio.example", 80, path)).as_deref(),
            Some("/wismar/mp3"),
            "{path}"
        );
    }
    assert_eq!(
        mount(resolve(&t, "wismar.out.radio.example", 80, "/stream/2")).as_deref(),
        Some("/wismar/aac-high")
    );
    assert_eq!(
        mount(resolve_request(
            &t,
            "wismar.out.radio.example",
            80,
            "/",
            "sid=2"
        ))
        .as_deref(),
        Some("/wismar/aac-high")
    );
    assert_eq!(
        resolve_request(&t, "wismar.out.radio.example", 80, "/", "sid=3"),
        None
    );
    assert_eq!(
        resolve_request(&t, "wismar.out.radio.example", 80, "/", "sid=x"),
        None
    );
    match resolve_request(&t, "wismar.out.radio.example", 80, "/listen.pls", "sid=2") {
        Some(Target::Playlist(s, PlaylistFormat::Pls)) => assert_eq!(s.stream, "aac-high"),
        other => panic!("{other:?}"),
    }
    assert_eq!(
        resolve_request(&t, "wismar.out.radio.example", 80, "/stats", "sid=1&json=1"),
        status("wismar", "shoutcast-stats", Some("mp3"))
    );
    assert_eq!(
        resolve_request(&t, "wismar.out.radio.example", 80, "/7.html", "sid=2"),
        status("wismar", "shoutcast-7", Some("aac-high"))
    );
    assert_eq!(
        resolve(&t, "wismar.out.radio.example", 80, "/played"),
        status("wismar", "played-html", Some("mp3"))
    );
    assert_eq!(
        resolve(&t, "wismar.out.radio.example", 80, "/currentsong"),
        status("wismar", "currentsong", Some("mp3"))
    );
}

#[test]
fn ingest_port_by_host() {
    let t = out_table();
    assert_eq!(t.ingest_port("wismar.in.radio.example"), Some(8102));
    assert_eq!(
        t.ingest_port("WISMAR.in-legacy.radio.example:8000"),
        Some(8102)
    );
    assert_eq!(t.ingest_port("wismar.out.radio.example"), None);
    assert_eq!(t.ingest_port("visador.in.radio.example"), None);
    assert_eq!(t.ingest_port("in.radio.example"), None);
    assert_eq!(t.ingest_port("x.wismar.in.radio.example"), None);
}

/// Gemeinsame Liste mit der Statistik (control/tests/Stats/StreamResolverTest.php): Was der Verteiler abspielt, muss
/// dort beim selben Stream zählen (Issue 203).
#[test]
fn shared_listener_addresses_resolve() {
    let shared: serde_json::Value = serde_json::from_str(include_str!(
        "../../../tests/shared/listener-addresses.json"
    ))
    .unwrap();
    let text = |value: &serde_json::Value| value.as_str().map(str::to_owned);
    let port = |value: &serde_json::Value| value.as_u64().map(|p| u16::try_from(p).unwrap());
    let list = |name: &str| shared[name].as_array().unwrap().clone();

    let table = RoutingTable {
        platform_host: text(&shared["platform_host"]).unwrap(),
        out_domain: text(&shared["out_domain"]).unwrap(),
        streams: list("streams")
            .iter()
            .map(|s| StreamEntry {
                content_type: text(&s["content_type"]).unwrap(),
                shoutcast: s["shoutcast"].as_bool().unwrap(),
                ..stream(
                    s["station"].as_str().unwrap(),
                    s["stream"].as_str().unwrap(),
                )
            })
            .collect(),
        hosts: list("hosts")
            .iter()
            .map(|h| HostEntry {
                host: text(&h["host"]).unwrap(),
                station: text(&h["station"]).unwrap(),
            })
            .collect(),
        aliases: list("aliases")
            .iter()
            .map(|a| {
                alias(
                    a["host"].as_str(),
                    port(&a["port"]),
                    a["path"].as_str().unwrap(),
                    to_stream(
                        a["station"].as_str().unwrap(),
                        a["stream"].as_str().unwrap(),
                    ),
                )
            })
            .collect(),
        ..Default::default()
    };

    let cases = list("cases");
    assert!(cases.len() > 30);
    for case in cases {
        let host = case["host"].as_str().unwrap();
        let url = case["url"].as_str().unwrap();
        let (path, query) = url.split_once('?').unwrap_or((url, ""));
        let played = match resolve_request(
            &table,
            host,
            port(&case["port"]).unwrap_or(443),
            path,
            query,
        ) {
            Some(Target::Stream(entry)) => Some(format!("{}/{}", entry.station, entry.stream)),
            _ => None,
        };
        assert_eq!(played, text(&case["stream"]), "{host} {url}");
    }
}
