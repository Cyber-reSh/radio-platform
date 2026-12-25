//! Vor dem Entfernen eines Edge-Servers trennt nss alle Hörer am lokalen Icecast. Erst dann stehen ihre Verbindungen im
//! Zugriffsprotokoll und kommen in der Statistik an.

use nss::listeners::{IcecastAdmin, Retired};
use nss::sampler::Sample;
use nss::service::{serve, StatsService};
use std::net::SocketAddr;
use std::time::Duration;
use tokio::net::TcpListener;
use tokio::sync::{oneshot, watch};
use wiremock::matchers::{header, method, path};
use wiremock::{Mock, MockServer, ResponseTemplate};

const TWO_MOUNTS: &str = r#"{"icestats":{"source":[{"listeners":3,"listenurl":"http://edge:8000/visador/mp3"},{"listeners":4,"listenurl":"http://edge:8000/wismar/mp3"}]}}"#;
const TOKEN: &str = "test-nss-token-0123456789";

/// Icecast-Nachbau: Statusseite mit `status` und eine Verwaltung, die nur „admin“ mit „geheim-test“ annimmt.
async fn icecast(status: &'static str) -> MockServer {
    let server = MockServer::start().await;
    Mock::given(method("GET"))
        .and(path("/status-json.xsl"))
        .respond_with(ResponseTemplate::new(200).set_body_raw(status, "application/json"))
        .mount(&server)
        .await;
    Mock::given(method("GET"))
        .and(path("/admin/killsource"))
        .and(header("authorization", "Basic YWRtaW46Z2VoZWltLXRlc3Q="))
        .respond_with(ResponseTemplate::new(200))
        .with_priority(1)
        .mount(&server)
        .await;
    Mock::given(method("GET"))
        .and(path("/admin/killsource"))
        .respond_with(ResponseTemplate::new(401))
        .with_priority(5)
        .mount(&server)
        .await;
    server
}

fn admin(server: &MockServer, password: &str) -> IcecastAdmin {
    IcecastAdmin::new(
        format!("{}/status-json.xsl", server.uri()),
        format!("{}/admin", server.uri()),
        "admin",
        password,
        Duration::from_secs(2),
    )
    .unwrap()
}

async fn killed(server: &MockServer) -> Vec<String> {
    server
        .received_requests()
        .await
        .unwrap()
        .iter()
        .filter(|request| request.url.path() == "/admin/killsource")
        .map(|request| request.url.query().unwrap_or_default().to_owned())
        .collect()
}

#[tokio::test]
async fn retiring_disconnects_the_listeners_of_every_mount() {
    let server = icecast(TWO_MOUNTS).await;

    let retired = admin(&server, "geheim-test").retire().await.unwrap();

    assert_eq!(
        retired,
        Retired {
            mounts: 2,
            listeners: 7
        }
    );
    assert_eq!(
        killed(&server).await,
        ["mount=%2Fvisador%2Fmp3", "mount=%2Fwismar%2Fmp3"]
    );
}

#[tokio::test]
async fn a_server_without_streams_has_nothing_to_disconnect() {
    let server = icecast(r#"{"icestats":{"host":"edge"}}"#).await;

    assert_eq!(
        admin(&server, "geheim-test").retire().await,
        Ok(Retired::default())
    );
    assert!(killed(&server).await.is_empty());
}

#[tokio::test]
async fn retiring_explains_a_wrong_password_and_a_silent_icecast() {
    let server = icecast(TWO_MOUNTS).await;
    let refused = admin(&server, "falsch").retire().await.unwrap_err();
    assert!(
        refused.contains("401") && refused.contains("NSS_ICECAST_ADMIN_PASSWORD"),
        "{refused}"
    );

    let closed = TcpListener::bind("127.0.0.1:0")
        .await
        .unwrap()
        .local_addr()
        .unwrap();
    let silent = IcecastAdmin::new(
        format!("http://{closed}/status-json.xsl"),
        format!("http://{closed}/admin"),
        "admin",
        "geheim-test",
        Duration::from_millis(500),
    )
    .unwrap()
    .retire()
    .await
    .unwrap_err();
    assert!(silent.contains("Icecast antwortet nicht"), "{silent}");
}

async fn start(admin: Option<IcecastAdmin>) -> (SocketAddr, oneshot::Sender<()>) {
    let (_sender, receiver) = watch::channel(Sample::default());
    let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
    let address = listener.local_addr().unwrap();
    let (stop, stopped) = oneshot::channel::<()>();
    let mut service = StatsService::new(receiver, Some(TOKEN.to_owned()));
    if let Some(admin) = admin {
        service = service.with_admin(admin);
    }
    tokio::spawn(async move {
        // Der Sender lebt, solange der Dienst läuft.
        let _keep = _sender;
        serve(listener, service, async {
            let _ = stopped.await;
        })
        .await
        .unwrap();
    });
    (address, stop)
}

#[tokio::test]
async fn retire_over_grpc_needs_the_token_and_the_admin_access() {
    let server = icecast(TWO_MOUNTS).await;
    let wait = Duration::from_secs(5);

    let (address, _stop) = start(Some(admin(&server, "geheim-test"))).await;
    let url = format!("http://{address}");
    let refused = nss::query::retire(&url, Some("falsches-kennwort"), wait)
        .await
        .unwrap_err();
    assert!(refused.contains("lehnt die Abfrage ab"), "{refused}");
    assert!(
        killed(&server).await.is_empty(),
        "ohne Kennwort trennt niemand Hörer"
    );

    let retired = nss::query::retire(&url, Some(TOKEN), wait).await.unwrap();
    assert_eq!(
        retired,
        Retired {
            mounts: 2,
            listeners: 7
        }
    );
    assert_eq!(killed(&server).await.len(), 2);
    assert_eq!(
        nss::query::retired_line(retired),
        r#"{"mounts":2,"listeners":7}"#
    );

    let (bare, _stop) = start(None).await;
    let missing = nss::query::retire(&format!("http://{bare}"), Some(TOKEN), wait)
        .await
        .unwrap_err();
    assert!(missing.contains("NSS_ICECAST_ADMIN_PASSWORD"), "{missing}");
}
