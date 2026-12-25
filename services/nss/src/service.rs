//! gRPC-Dienst: Jede Abfrage bekommt ab dem nächsten Messwert einen Strom aller weiteren.

use crate::listeners::IcecastAdmin;
use crate::sampler::Sample;
use nss_proto::node_stats_service_server::{NodeStatsService, NodeStatsServiceServer};
use nss_proto::{
    Bandwidth, LiveNodeStatsRequest, MountListeners, NodeStats, RetireReply, RetireRequest,
};
use std::future::Future;
use std::pin::Pin;
use std::sync::Arc;
use tokio::net::TcpListener;
use tokio::sync::watch;
use tokio_stream::wrappers::{TcpListenerStream, WatchStream};
use tokio_stream::{Stream, StreamExt};
use tonic::{Request, Response, Status};
use tracing::{info, warn};

const UNAUTHENTICATED: &str = "Das Kennwort fehlt oder stimmt nicht. Schicke „authorization: Bearer <NSS_TOKEN>“ mit dem Wert, den der Edge beim Start bekommen hat.";

pub struct StatsService {
    samples: watch::Receiver<Sample>,
    token: Option<String>,
    admin: Option<Arc<IcecastAdmin>>,
}

impl StatsService {
    pub fn new(samples: watch::Receiver<Sample>, token: Option<String>) -> Self {
        Self {
            samples,
            token,
            admin: None,
        }
    }

    /// Mit dem Verwaltungszugang des Icecast kann der Dienst auf Bitte von eas die Hörer trennen.
    pub fn with_admin(mut self, admin: IcecastAdmin) -> Self {
        self.admin = Some(Arc::new(admin));
        self
    }

    fn authorized<T>(&self, request: &Request<T>) -> bool {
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
            return Err(Status::unauthenticated(UNAUTHENTICATED));
        }
        let stream = WatchStream::from_changes(self.samples.clone())
            .map(|sample| Ok(NodeStats::from(sample)));
        Ok(Response::new(Box::pin(stream)))
    }

    async fn retire(
        &self,
        request: Request<RetireRequest>,
    ) -> Result<Response<RetireReply>, Status> {
        if !self.authorized(&request) {
            return Err(Status::unauthenticated(UNAUTHENTICATED));
        }
        let Some(admin) = &self.admin else {
            return Err(Status::failed_precondition(
                "Dieser Server kann seine Hörer nicht trennen: NSS_ICECAST_ADMIN_PASSWORD fehlt. Setze das Kennwort des Verwaltungszugangs von Icecast für den Dienst nss.",
            ));
        };
        match admin.retire().await {
            Ok(retired) => {
                info!(
                    "Hörer getrennt, weil der Server entfernt wird: {} Hörer auf {} Mounts.",
                    retired.listeners, retired.mounts
                );
                Ok(Response::new(RetireReply {
                    mounts: retired.mounts,
                    listeners: retired.listeners,
                }))
            }
            Err(reason) => {
                warn!("Hörer ließen sich nicht trennen: {reason}");
                Err(Status::aborted(reason))
            }
        }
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
