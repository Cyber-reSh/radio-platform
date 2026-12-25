//! gRPC-Dienst: Jede Abfrage bekommt ab dem nächsten Messwert einen Strom aller weiteren.

use crate::sampler::Sample;
use nss_proto::node_stats_service_server::{NodeStatsService, NodeStatsServiceServer};
use nss_proto::{Bandwidth, LiveNodeStatsRequest, MountListeners, NodeStats};
use std::future::Future;
use std::pin::Pin;
use tokio::net::TcpListener;
use tokio::sync::watch;
use tokio_stream::wrappers::{TcpListenerStream, WatchStream};
use tokio_stream::{Stream, StreamExt};
use tonic::{Request, Response, Status};

pub struct StatsService {
    samples: watch::Receiver<Sample>,
    token: Option<String>,
}

impl StatsService {
    pub fn new(samples: watch::Receiver<Sample>, token: Option<String>) -> Self {
        Self { samples, token }
    }

    fn authorized(&self, request: &Request<LiveNodeStatsRequest>) -> bool {
        let Some(token) = &self.token else {
            return true;
        };
        let expected = format!("Bearer {token}");
        request
            .metadata()
            .get("authorization")
            .is_some_and(|given| same_bytes(given.as_bytes(), expected.as_bytes()))
    }
}

/// Vergleich ohne frühen Abbruch, damit die Dauer nichts über das Kennwort verrät.
fn same_bytes(a: &[u8], b: &[u8]) -> bool {
    a.len() == b.len() && a.iter().zip(b).fold(0u8, |acc, (x, y)| acc | (x ^ y)) == 0
}

impl From<Sample> for NodeStats {
    fn from(sample: Sample) -> Self {
        NodeStats {
            used_bandwidth: Some(Bandwidth {
                tx_bps: sample.tx_bps,
                rx_bps: sample.rx_bps,
            }),
            listeners: sample.listeners,
            mounts: sample
                .mounts
                .into_iter()
                .map(|(mount, listeners)| MountListeners { mount, listeners })
                .collect(),
        }
    }
}

#[tonic::async_trait]
impl NodeStatsService for StatsService {
    type GetLiveStatsStream = Pin<Box<dyn Stream<Item = Result<NodeStats, Status>> + Send>>;

    async fn get_live_stats(
        &self,
        request: Request<LiveNodeStatsRequest>,
    ) -> Result<Response<Self::GetLiveStatsStream>, Status> {
        if !self.authorized(&request) {
            return Err(Status::unauthenticated(
                "Das Kennwort fehlt oder stimmt nicht. Schicke „authorization: Bearer <NSS_TOKEN>“ mit dem Wert, den der Edge beim Start bekommen hat.",
            ));
        }
        let stream = WatchStream::from_changes(self.samples.clone())
            .map(|sample| Ok(NodeStats::from(sample)));
        Ok(Response::new(Box::pin(stream)))
    }
}

/// Bedient Abfragen auf `listener`, bis `shutdown` endet.
pub async fn serve(
    listener: TcpListener,
    service: StatsService,
    shutdown: impl Future<Output = ()> + Send,
) -> Result<(), tonic::transport::Error> {
    tonic::transport::Server::builder()
        .add_service(NodeStatsServiceServer::new(service))
        .serve_with_incoming_shutdown(TcpListenerStream::new(listener), shutdown)
        .await
}
