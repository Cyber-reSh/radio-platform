//! Anbieter und Ablagen von eas gegen einen HTTP-Nachbau: Hetzner, Cloudflare, Consul, dazu die
//! cloud-init-Vorlage und der Abstand zwischen Versuchen.

use base64::Engine;
use eas::cloud_init;
use eas::cloud_provider::hetzner::{Hetzner, HetznerConfig};
use eas::cloud_provider::{CloudProvider, NodeSpec};
use eas::consul::Consul;
use eas::dns_provider::cloudflare::{Cloudflare, CloudflareConfig};
use eas::dns_provider::{DnsProvider, RecordTarget};
use eas::error::ErrorKind;
use eas::node::discovery::{ConsulRegistry, NodeRegistry, RegistryConfig};
use eas::node::{DrainCause, NodeRecord, NodeState, Publication};
use eas::node_groups::discovery::{ConsulGroups, FileGroups, GroupSource};
use eas::node_groups::{self, EdgeSettings};
use eas::retry::RetryGate;
use serde_json::json;
use std::collections::BTreeMap;
use std::net::IpAddr;
use std::time::Duration;
use wiremock::matchers::{body_partial_json, header, method, path, query_param};
use wiremock::{Mock, MockServer, ResponseTemplate};

const TIMEOUT: Duration = Duration::from_secs(5);

fn hetzner(api_url: &str) -> Hetzner {
    Hetzner::new(HetznerConfig {
        api_url: api_url.to_owned(),
        token: "test-hcloud".into(),
        image: "debian-13".into(),
        ssh_keys: vec!["betrieb".into()],
        timeout: TIMEOUT,
    })
    .unwrap()
}

fn spec() -> NodeSpec {
    NodeSpec {
        hostname: "edge-nord-a1".into(),
        group: "nord".into(),
        server_type: "cpx21".into(),
        location: "fsn1".into(),
        user_data: "#cloud-config\n".into(),
    }
}

fn server_json(id: u64, name: &str, group: &str) -> serde_json::Value {
    json!({
        "id": id,
        "name": name,
        "labels": { "radio-platform": "edge", "node-group": group },
        "public_net": {
            "ipv4": { "ip": "203.0.113.7" },
            "ipv6": { "ip": "2001:db8:12:34::/64" }
        }
    })
}

/// Adresse eines Ports, auf dem niemand antwortet.
fn closed_port() -> String {
    let listener = std::net::TcpListener::bind("127.0.0.1:0").unwrap();
    let address = listener.local_addr().unwrap();
    drop(listener);
    format!("http://{address}")
}

#[tokio::test]
async fn hetzner_creates_server_with_labels() {
    let server = MockServer::start().await;
    Mock::given(method("POST"))
        .and(path("/servers"))
        .and(header("authorization", "Bearer test-hcloud"))
        .and(body_partial_json(json!({
            "name": "edge-nord-a1",
            "server_type": "cpx21",
            "location": "fsn1",
            "image": "debian-13",
            "ssh_keys": ["betrieb"],
            "labels": { "radio-platform": "edge", "node-group": "nord" },
            "user_data": "#cloud-config\n",
            "start_after_create": true
        })))
        .respond_with(
            ResponseTemplate::new(201)
                .set_body_json(json!({ "server": server_json(4711, "edge-nord-a1", "nord") })),
        )
        .expect(1)
        .mount(&server)
        .await;

    let node = hetzner(&server.uri()).create_node(&spec()).await.unwrap();

    assert_eq!(node.id, "4711");
    assert_eq!(node.hostname, "edge-nord-a1");
    assert_eq!(node.group, "nord");
    let expected: Vec<IpAddr> = vec![
        "203.0.113.7".parse().unwrap(),
        "2001:db8:12:34::1".parse().unwrap(),
    ];
    assert_eq!(node.addresses, expected);
}

#[tokio::test]
async fn hetzner_deletes_server_and_treats_a_missing_one_as_gone() {
    let server = MockServer::start().await;
    Mock::given(method("DELETE"))
        .and(path("/servers/4711"))
        .respond_with(ResponseTemplate::new(200).set_body_json(json!({ "action": { "id": 1 } })))
        .expect(1)
        .mount(&server)
        .await;
    Mock::given(method("DELETE"))
        .and(path("/servers/9"))
        .respond_with(ResponseTemplate::new(404).set_body_json(
            json!({ "error": { "code": "not_found", "message": "server with ID '9' not found" } }),
        ))
        .expect(1)
        .mount(&server)
        .await;

    let cloud = hetzner(&server.uri());
    cloud.delete_node("4711").await.unwrap();
    cloud.delete_node("9").await.unwrap();
}

#[tokio::test]
async fn hetzner_lists_labelled_servers_across_pages() {
    let server = MockServer::start().await;
    Mock::given(method("GET"))
        .and(path("/servers"))
        .and(query_param("label_selector", "radio-platform=edge"))
        .and(query_param("page", "1"))
        .respond_with(ResponseTemplate::new(200).set_body_json(json!({
            "servers": [server_json(1, "edge-nord-a1", "nord")],
            "meta": { "pagination": { "page": 1, "next_page": 2 } }
        })))
        .expect(1)
        .mount(&server)
        .await;
    Mock::given(method("GET"))
        .and(path("/servers"))
        .and(query_param("page", "2"))
        .respond_with(ResponseTemplate::new(200).set_body_json(json!({
            "servers": [{ "id": 2, "name": "edge-ohne-label", "labels": { "radio-platform": "edge" } }],
            "meta": { "pagination": { "page": 2, "next_page": null } }
        })))
        .expect(1)
        .mount(&server)
        .await;

    let nodes = hetzner(&server.uri()).list_nodes().await.unwrap();

    let names: Vec<_> = nodes
        .iter()
        .map(|n| (n.hostname.as_str(), n.group.as_str(), n.addresses.len()))
        .collect();
    assert_eq!(
        names,
        vec![("edge-nord-a1", "nord", 2), ("edge-ohne-label", "", 0)]
    );
}

#[tokio::test]
async fn hetzner_limit_is_explained() {
    let server = MockServer::start().await;
    Mock::given(method("POST"))
        .and(path("/servers"))
        .respond_with(ResponseTemplate::new(403).set_body_json(
            json!({ "error": { "code": "resource_limit_exceeded", "message": "server limit exceeded" } }),
        ))
        .mount(&server)
        .await;

    let error = hetzner(&server.uri())
        .create_node(&spec())
        .await
        .unwrap_err();

    assert_eq!(error.kind, ErrorKind::Limit);
    for part in [
        "Limit des Projekts",
        "resource_limit_exceeded",
        "Hetzner Cloud Console",
        "Höchstzahl",
    ] {
        assert!(
            error.message.contains(part),
            "„{part}“ fehlt: {}",
            error.message
        );
    }
}

#[tokio::test]
async fn hetzner_server_error_and_wrong_token_are_explained() {
    let server = MockServer::start().await;
    Mock::given(method("POST"))
        .and(path("/servers"))
        .respond_with(
            ResponseTemplate::new(503)
                .set_body_string("<html><body>Service Unavailable</body></html>"),
        )
        .mount(&server)
        .await;
    Mock::given(method("GET"))
        .and(path("/servers"))
        .respond_with(ResponseTemplate::new(401).set_body_json(
            json!({ "error": { "code": "unauthorized", "message": "unable to authenticate" } }),
        ))
        .mount(&server)
        .await;
    let cloud = hetzner(&server.uri());

    let down = cloud.create_node(&spec()).await.unwrap_err();
    assert_eq!(down.kind, ErrorKind::Unavailable);
    assert!(down.message.contains("HTTP 503"), "{}", down.message);
    assert!(!down.message.contains("<html>"), "{}", down.message);

    let denied = cloud.list_nodes().await.unwrap_err();
    assert_eq!(denied.kind, ErrorKind::Auth);
    assert!(
        denied.message.contains("HCLOUD_TOKEN"),
        "{}",
        denied.message
    );
}

#[tokio::test]
async fn hetzner_rejection_names_what_to_check() {
    let server = MockServer::start().await;
    Mock::given(method("POST"))
        .and(path("/servers"))
        .respond_with(ResponseTemplate::new(422).set_body_json(
            json!({ "error": { "code": "invalid_input", "message": "invalid input in field 'server_type'" } }),
        ))
        .mount(&server)
        .await;

    let error = hetzner(&server.uri())
        .create_node(&spec())
        .await
        .unwrap_err();

    assert_eq!(error.kind, ErrorKind::Rejected);
    for part in ["invalid_input", "server_type", "Knotengruppe"] {
        assert!(
            error.message.contains(part),
            "„{part}“ fehlt: {}",
            error.message
        );
    }
}

#[tokio::test]
async fn hetzner_unreachable_is_explained() {
    let error = hetzner(&closed_port()).list_nodes().await.unwrap_err();

    assert_eq!(error.kind, ErrorKind::Unavailable);
    assert!(
        error.message.contains("Hetzner ist nicht erreichbar"),
        "{}",
        error.message
    );
}

#[test]
fn retry_gate_waits_for_the_configured_backoff() {
    let mut gate = RetryGate::new(Duration::from_secs(60));
    assert!(gate.open(100), "ohne Fehler ist der Weg frei");
    gate.fail(100);
    assert!(!gate.open(159));
    assert_eq!(gate.seconds_left(130), 30);
    assert!(gate.open(160));
    gate.fail(160);
    gate.succeed();
    assert!(gate.open(161), "ein Erfolg hebt die Sperre auf");

    let mut short = RetryGate::new(Duration::from_secs(5));
    short.fail(100);
    assert!(!short.open(104));
    assert!(short.open(105));
}

fn cloudflare(api_url: &str) -> Cloudflare {
    Cloudflare::new(CloudflareConfig {
        api_url: api_url.to_owned(),
        token: "test-cloudflare".into(),
        zone_id: "zone1".into(),
        ttl: 120,
        timeout: TIMEOUT,
    })
    .unwrap()
}

const EDGE_NAME: &str = "edge-nord-a1.edge.radio.example";

async fn mount_records(server: &MockServer, records: serde_json::Value) {
    Mock::given(method("GET"))
        .and(path("/zones/zone1/dns_records"))
        .and(query_param("name", EDGE_NAME))
        .and(header("authorization", "Bearer test-cloudflare"))
        .respond_with(
            ResponseTemplate::new(200)
                .set_body_json(json!({ "success": true, "errors": [], "result": records })),
        )
        .mount(server)
        .await;
}

async fn expect_create(server: &MockServer, kind: &str, content: &str, times: u64) {
    Mock::given(method("POST"))
        .and(path("/zones/zone1/dns_records"))
        .and(body_partial_json(json!({
            "type": kind, "name": EDGE_NAME, "content": content, "ttl": 120, "proxied": false
        })))
        .respond_with(
            ResponseTemplate::new(200)
                .set_body_json(json!({ "success": true, "errors": [], "result": { "id": "neu" } })),
        )
        .expect(times)
        .mount(server)
        .await;
}

async fn expect_delete(server: &MockServer, id: &str, times: u64) {
    Mock::given(method("DELETE"))
        .and(path(format!("/zones/zone1/dns_records/{id}")))
        .respond_with(
            ResponseTemplate::new(200)
                .set_body_json(json!({ "success": true, "errors": [], "result": { "id": id } })),
        )
        .expect(times)
        .mount(server)
        .await;
}

fn addresses() -> RecordTarget {
    RecordTarget::Addresses(vec![
        "203.0.113.7".parse().unwrap(),
        "2001:db8:12:34::1".parse().unwrap(),
    ])
}

#[tokio::test]
async fn cloudflare_points_a_new_name_to_the_addresses() {
    let server = MockServer::start().await;
    mount_records(&server, json!([])).await;
    expect_create(&server, "A", "203.0.113.7", 1).await;
    expect_create(&server, "AAAA", "2001:db8:12:34::1", 1).await;

    cloudflare(&server.uri())
        .upsert(EDGE_NAME, addresses())
        .await
        .unwrap();
}

#[tokio::test]
async fn cloudflare_keeps_matching_records_and_replaces_the_rest() {
    let server = MockServer::start().await;
    mount_records(
        &server,
        json!([
            { "id": "r1", "type": "A", "name": EDGE_NAME, "content": "203.0.113.7" },
            { "id": "r2", "type": "AAAA", "name": EDGE_NAME, "content": "2001:DB8:12:34:0:0:0:9" },
            { "id": "r3", "type": "TXT", "name": EDGE_NAME, "content": "bleibt" }
        ]),
    )
    .await;
    expect_delete(&server, "r1", 0).await;
    expect_delete(&server, "r2", 1).await;
    expect_delete(&server, "r3", 0).await;
    expect_create(&server, "A", "203.0.113.7", 0).await;
    expect_create(&server, "AAAA", "2001:db8:12:34::1", 1).await;

    cloudflare(&server.uri())
        .upsert(EDGE_NAME, addresses())
        .await
        .unwrap();
}

#[tokio::test]
async fn cloudflare_points_the_name_of_a_removed_edge_to_the_balancer() {
    let server = MockServer::start().await;
    mount_records(
        &server,
        json!([
            { "id": "r1", "type": "A", "name": EDGE_NAME, "content": "203.0.113.7" },
            { "id": "r2", "type": "AAAA", "name": EDGE_NAME, "content": "2001:db8:12:34::1" }
        ]),
    )
    .await;
    expect_delete(&server, "r1", 1).await;
    expect_delete(&server, "r2", 1).await;
    expect_create(&server, "CNAME", "radio.example", 1).await;

    cloudflare(&server.uri())
        .upsert(EDGE_NAME, RecordTarget::Cname("Radio.Example.".into()))
        .await
        .unwrap();
}

#[tokio::test]
async fn cloudflare_delete_removes_every_address_and_cname_of_the_name() {
    let server = MockServer::start().await;
    mount_records(
        &server,
        json!([
            { "id": "r1", "type": "CNAME", "name": EDGE_NAME, "content": "radio.example" },
            { "id": "r3", "type": "TXT", "name": EDGE_NAME, "content": "bleibt" }
        ]),
    )
    .await;
    expect_delete(&server, "r1", 1).await;
    expect_delete(&server, "r3", 0).await;

    cloudflare(&server.uri()).delete(EDGE_NAME).await.unwrap();
}

#[tokio::test]
async fn cloudflare_errors_are_explained() {
    let server = MockServer::start().await;
    Mock::given(method("GET"))
        .and(path("/zones/zone1/dns_records"))
        .respond_with(ResponseTemplate::new(403).set_body_json(
            json!({ "success": false, "errors": [{ "code": 10000, "message": "Authentication error" }], "result": null }),
        ))
        .mount(&server)
        .await;

    let denied = cloudflare(&server.uri())
        .delete(EDGE_NAME)
        .await
        .unwrap_err();
    assert_eq!(denied.kind, ErrorKind::Auth);
    for part in [
        "CLOUDFLARE_API_TOKEN",
        "CLOUDFLARE_ZONE_ID",
        "10000",
        "Authentication error",
    ] {
        assert!(
            denied.message.contains(part),
            "„{part}“ fehlt: {}",
            denied.message
        );
    }

    let down = cloudflare(&closed_port())
        .upsert(EDGE_NAME, addresses())
        .await
        .unwrap_err();
    assert_eq!(down.kind, ErrorKind::Unavailable);
    assert!(
        down.message.contains("Cloudflare ist nicht erreichbar"),
        "{}",
        down.message
    );
}

fn consul(address: &str) -> Consul {
    Consul::new(address, Some("test-consul".into()), TIMEOUT).unwrap()
}

fn groups_document() -> serde_json::Value {
    json!({
        "drain_listener_threshold": 10,
        "drain_max_duration_seconds": 1800,
        "dns_redirect_duration_seconds": 7200,
        "groups": [
            {
                "name": "nord", "capacity_tx_mbit": 800, "capacity_rx_mbit": 400,
                "scale_up_percent": 70, "scale_down_percent": 30,
                "min_active": 1, "max_nodes": 4, "min_spare": 0, "max_spare": 1,
                "server_type": "cpx21", "location": "fsn1"
            },
            {
                "name": "kaputt", "capacity_tx_mbit": 800, "capacity_rx_mbit": 400,
                "scale_up_percent": 70, "scale_down_percent": 80,
                "min_active": 1, "max_nodes": 4,
                "server_type": "cpx21", "location": "fsn1"
            }
        ]
    })
}

#[tokio::test]
async fn groups_come_from_consul_and_an_invalid_group_is_left_out_with_a_reason() {
    let server = MockServer::start().await;
    Mock::given(method("GET"))
        .and(path("/v1/kv/eas_node_groups"))
        .and(query_param("raw", "true"))
        .and(header("x-consul-token", "test-consul"))
        .respond_with(ResponseTemplate::new(200).set_body_json(groups_document()))
        .mount(&server)
        .await;

    let plan = ConsulGroups::new(consul(&server.uri()), "eas_node_groups".into())
        .load()
        .await
        .unwrap();

    assert_eq!(
        plan.settings,
        EdgeSettings {
            drain_listener_threshold: 10,
            drain_max_duration: Duration::from_secs(1800),
            dns_redirect_duration: Duration::from_secs(7200),
        }
    );
    assert_eq!(plan.groups.len(), 1);
    let group = &plan.groups[0];
    assert_eq!(
        (group.name.as_str(), group.max_nodes, group.max_spare),
        ("nord", 4, 1)
    );
    assert_eq!(group.capacity_tx_bps(), 800_000_000);
    assert_eq!(plan.problems.len(), 1);
    for part in ["kaputt", "scale_down_percent", "80", "70"] {
        assert!(
            plan.problems[0].contains(part),
            "„{part}“ fehlt: {}",
            plan.problems[0]
        );
    }
}

#[tokio::test]
async fn without_an_entry_there_are_no_groups_and_the_defaults_apply() {
    let server = MockServer::start().await;
    Mock::given(method("GET"))
        .and(path("/v1/kv/eas_node_groups"))
        .respond_with(ResponseTemplate::new(404))
        .mount(&server)
        .await;

    let plan = ConsulGroups::new(consul(&server.uri()), "eas_node_groups".into())
        .load()
        .await
        .unwrap();

    assert!(plan.groups.is_empty());
    assert!(
        !plan.present,
        "ohne Eintrag weiß eas nichts über die Gruppen"
    );
    assert_eq!(plan.settings, EdgeSettings::default());
    assert_eq!(plan.settings.drain_listener_threshold, 3);
    assert_eq!(
        plan.settings.drain_max_duration,
        Duration::from_secs(6 * 3600)
    );
    assert_eq!(
        plan.settings.dns_redirect_duration,
        Duration::from_secs(24 * 3600)
    );
}

#[test]
fn every_group_rule_has_a_message() {
    let base = groups_document()["groups"][0].clone();
    let cases = [
        ("name", json!("Nord West"), "Kleinbuchstaben"),
        ("capacity_tx_mbit", json!(0), "capacity_tx_mbit"),
        ("scale_up_percent", json!(101), "scale_up_percent"),
        ("scale_down_percent", json!(0), "scale_down_percent"),
        ("min_active", json!(5), "min_active"),
        ("max_nodes", json!(500), "max_nodes"),
        ("min_spare", json!(2), "min_spare"),
        ("server_type", json!("cpx 21"), "server_type"),
        ("location", json!(""), "location"),
    ];
    for (field, value, expected) in cases {
        let mut group = base.clone();
        group[field] = value;
        let plan = node_groups::parse(json!({ "groups": [group] }).to_string().as_bytes()).unwrap();
        assert!(plan.groups.is_empty(), "{field} wurde angenommen");
        assert!(
            plan.problems[0].contains(expected),
            "{field}: {}",
            plan.problems[0]
        );
    }

    let twice = json!({ "groups": [base.clone(), base] }).to_string();
    let plan = node_groups::parse(twice.as_bytes()).unwrap();
    assert_eq!(plan.groups.len(), 1);
    assert!(plan.problems[0].contains("doppelt"), "{}", plan.problems[0]);

    let limits =
        node_groups::parse(br#"{"drain_max_duration_seconds": 5, "groups": []}"#).unwrap_err();
    assert!(limits.contains("drain_max_duration_seconds"), "{limits}");
    let broken = node_groups::parse(b"{nicht json").unwrap_err();
    assert!(broken.contains("lesbar"), "{broken}");
}

#[tokio::test]
async fn groups_can_come_from_a_file() {
    let folder = tempfile::tempdir().unwrap();
    let file = folder.path().join("groups.json");
    std::fs::write(&file, groups_document().to_string()).unwrap();

    let plan = FileGroups::new(file).load().await.unwrap();
    assert_eq!(plan.groups.len(), 1);

    let missing = FileGroups::new(folder.path().join("fehlt.json"))
        .load()
        .await
        .unwrap_err();
    assert!(missing.contains("EAS_NODE_GROUPS_FILE"), "{missing}");
}

#[tokio::test]
async fn consul_down_is_explained() {
    let error = ConsulGroups::new(consul(&closed_port()), "eas_node_groups".into())
        .load()
        .await
        .unwrap_err();

    assert!(error.contains("Consul antwortet nicht"), "{error}");
    assert!(error.contains("CONSUL_HTTP_ADDR"), "{error}");
}

fn registry(address: &str) -> ConsulRegistry {
    ConsulRegistry::new(
        consul(address),
        RegistryConfig {
            prefix: "edge".into(),
            domain: "edge.radio.example".into(),
            scheme: "https".into(),
            port: 443,
            check_path: "/healthz".into(),
            check_interval: Duration::from_secs(10),
            check_timeout: Duration::from_secs(3),
        },
    )
}

fn record(state: NodeState) -> NodeRecord {
    NodeRecord {
        hostname: "edge-nord-a1".into(),
        group: "nord".into(),
        cloud_id: Some("4711".into()),
        addresses: vec!["203.0.113.7".parse().unwrap()],
        state,
        since: 1_800_000_000,
        drain_cause: (state == NodeState::Draining).then_some(DrainCause::Scaling),
    }
}

#[tokio::test]
async fn registry_stores_and_reloads_the_state_of_a_node() {
    let server = MockServer::start().await;
    let stored = record(NodeState::Draining);
    Mock::given(method("PUT"))
        .and(path("/v1/kv/edge/edge-nord-a1/state"))
        .and(body_partial_json(json!({
            "hostname": "edge-nord-a1", "group": "nord", "cloud_id": "4711",
            "state": "draining", "since": 1_800_000_000u64, "drain_cause": "scaling"
        })))
        .respond_with(ResponseTemplate::new(200).set_body_string("true"))
        .expect(1)
        .mount(&server)
        .await;
    let value =
        base64::engine::general_purpose::STANDARD.encode(serde_json::to_vec(&stored).unwrap());
    Mock::given(method("GET"))
        .and(path("/v1/kv/edge/"))
        .and(query_param("recurse", "true"))
        .respond_with(ResponseTemplate::new(200).set_body_json(json!([
            { "Key": "edge/edge-nord-a1/state", "Value": value },
            { "Key": "edge/edge-nord-a1/notiz", "Value": null }
        ])))
        .mount(&server)
        .await;
    let registry = registry(&server.uri());

    registry.save(&stored).await.unwrap();
    let loaded = registry.load().await.unwrap();

    assert_eq!(loaded, vec![stored]);
}

#[tokio::test]
async fn registry_publishes_state_group_and_load_for_the_balancer() {
    let server = MockServer::start().await;
    Mock::given(method("PUT"))
        .and(path("/v1/agent/service/register"))
        .and(query_param("replace-existing-checks", "true"))
        .and(body_partial_json(json!({
            "ID": "edge-edge-nord-a1",
            "Name": "edge",
            "Address": "edge-nord-a1.edge.radio.example",
            "Port": 443,
            "Tags": ["state=active"],
            "Meta": {
                "node_group": "nord", "hostname": "edge-nord-a1", "scheme": "https",
                "capacity_tx_bps": "800000000", "tx_bps": "120000000", "listeners": "950"
            },
            "Check": {
                "HTTP": "https://edge-nord-a1.edge.radio.example/healthz",
                "Interval": "10s", "Timeout": "3s"
            }
        })))
        .respond_with(ResponseTemplate::new(200))
        .expect(1)
        .mount(&server)
        .await;
    Mock::given(method("PUT"))
        .and(path("/v1/agent/service/deregister/edge-edge-nord-a1"))
        .respond_with(ResponseTemplate::new(200))
        .expect(1)
        .mount(&server)
        .await;
    let registry = registry(&server.uri());
    let values = Publication {
        capacity_tx_bps: 800_000_000,
        tx_bps: Some(120_000_000),
        listeners: Some(950),
    };

    registry
        .publish(&record(NodeState::Active), &values)
        .await
        .unwrap();
    registry
        .publish(&record(NodeState::Deprovisioning), &values)
        .await
        .unwrap();
}

#[tokio::test]
async fn registry_removes_service_and_state() {
    let server = MockServer::start().await;
    Mock::given(method("PUT"))
        .and(path("/v1/agent/service/deregister/edge-edge-nord-a1"))
        .respond_with(ResponseTemplate::new(404).set_body_string("Unknown service ID"))
        .expect(1)
        .mount(&server)
        .await;
    Mock::given(method("DELETE"))
        .and(path("/v1/kv/edge/edge-nord-a1/state"))
        .respond_with(ResponseTemplate::new(200).set_body_string("true"))
        .expect(1)
        .mount(&server)
        .await;

    registry(&server.uri())
        .remove("edge-nord-a1")
        .await
        .unwrap();
}

#[test]
fn cloud_init_fills_placeholders_and_refuses_unknown_ones() {
    let mut values = BTreeMap::new();
    values.insert("HOSTNAME".to_owned(), "edge-nord-a1".to_owned());
    values.insert("EDGE_TOKEN".to_owned(), "test-edge-token".to_owned());

    let filled = cloud_init::render(
        "#cloud-config\nhostname: {{HOSTNAME}}\ntoken: {{ EDGE_TOKEN }}\nname: {{HOSTNAME}}\n",
        &values,
    )
    .unwrap();
    assert_eq!(
        filled,
        "#cloud-config\nhostname: edge-nord-a1\ntoken: test-edge-token\nname: edge-nord-a1\n"
    );

    let unknown =
        cloud_init::render("a: {{HOSTNAME}}\nb: {{RELAY_PASSWORD}}\n", &values).unwrap_err();
    for part in ["{{RELAY_PASSWORD}}", "EDGE_TOKEN", "HOSTNAME"] {
        assert!(unknown.contains(part), "„{part}“ fehlt: {unknown}");
    }

    values.insert(
        "HOSTNAME".to_owned(),
        "x".repeat(cloud_init::MAX_USER_DATA_BYTES + 1),
    );
    let too_big = cloud_init::render("{{HOSTNAME}}", &values).unwrap_err();
    assert!(too_big.contains("32 KiB"), "{too_big}");
}

/// Die mitgelieferte Vorlage nutzt nur Werte, die eas beim Anlegen eines Servers kennt, und bleibt unter der Grenze.
#[test]
fn shipped_cloud_init_template_renders_with_the_known_values() {
    let template = include_str!("../../../deploy/edge/cloud-init.yaml.tmpl");
    let values: BTreeMap<String, String> = [
        // von control (Zugangsdaten des Servers)
        ("CONTROL_URL", "https://app.radio.example"),
        (
            "EDGE_TOKEN",
            "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef",
        ),
        (
            "RELAY_PASSWORD",
            "fedcba9876543210fedcba9876543210fedcba9876543210",
        ),
        // von eas
        ("NSS_TOKEN", "test-nss-token-0123456789"),
        ("EDGE_DOMAIN", "edge.radio.example"),
        ("HOSTNAME", "edge-nord-a1b2c3d4"),
        ("EDGE_FQDN", "edge-nord-a1b2c3d4.edge.radio.example"),
        ("NODE_GROUP", "nord"),
    ]
    .into_iter()
    .map(|(k, v)| (k.to_owned(), v.to_owned()))
    .collect();

    let filled = cloud_init::render(template, &values).unwrap();
    assert!(
        filled.starts_with("#cloud-config\n"),
        "cloud-init erkennt die Datei an der ersten Zeile"
    );
    assert!(!filled.contains("{{"), "kein Platzhalter bleibt stehen");
    for line in [
        "      CONTROL_URL=https://app.radio.example",
        "      EDGE_HOSTNAME=edge-nord-a1b2c3d4",
        "      EDGE_FQDN=edge-nord-a1b2c3d4.edge.radio.example",
        "      NODE_GROUP=nord",
        "      NSS_TOKEN=test-nss-token-0123456789",
    ] {
        assert!(filled.lines().any(|l| l == line), "Zeile fehlt: {line}");
    }
    assert!(
        filled.len() < cloud_init::MAX_USER_DATA_BYTES / 4,
        "{} Bytes",
        filled.len()
    );
    // Die Zugangsdaten stehen nur in der Datei mit engen Rechten.
    for secret in [
        "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef",
        "fedcba9876543210fedcba9876543210fedcba9876543210",
    ] {
        assert_eq!(filled.matches(secret).count(), 1, "{secret}");
    }
}
