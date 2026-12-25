//! Fragt einen laufenden nss nach dem nächsten Messwert, so wie eas es tut. Für die Fehlersuche auf einem Edge-Server
//! (`nss --query`) und für den Test des Edge-Servers.

use crate::listeners::Retired;
use crate::sampler::Sample;
use nss_proto::node_stats_service_client::NodeStatsServiceClient;
use nss_proto::{LiveNodeStatsRequest, RetireRequest};
use std::time::Duration;

/// Holt den nächsten Messwert von `url` (http://host:port). Die Meldung im Fehlerfall nennt Ursache und nächsten Schritt.
pub async fn query(url: &str, token: Option<&str>, timeout: Duration) -> Result<Sample, String> {
    if !url.starts_with("http://") {
        return Err(format!(
            "Die Adresse „{url}“ lässt sich nicht abfragen. Erwartet wird http://host:port, etwa http://127.0.0.1:50051."
        ));
    }
    let limit = format!(
        "nss unter {url} hat innerhalb von {} ms keinen Messwert geliefert. Prüfe, ob der Dienst läuft und ob die Adresse stimmt.",
        timeout.as_millis()
    );
    let ask = async {
        let mut client = NodeStatsServiceClient::connect(url.to_owned())
            .await
            .map_err(|e| {
                format!("nss ist unter {url} nicht erreichbar ({e}). Prüfe, ob der Dienst läuft und ob die Adresse stimmt.")
            })?;
        let mut request = tonic::Request::new(LiveNodeStatsRequest {});
        if let Some(token) = token {
            let value = format!("Bearer {token}").parse().map_err(|_| {
                "NSS_TOKEN enthält Zeichen, die in einer Kopfzeile nicht erlaubt sind. Erlaubt sind sichtbare ASCII-Zeichen.".to_owned()
            })?;
            request.metadata_mut().insert("authorization", value);
        }
        let mut stream = client
            .get_live_stats(request)
            .await
            .map_err(|status| refused(url, &status))?
            .into_inner();
        match stream.message().await {
            Ok(Some(stats)) => {
                let bandwidth = stats.used_bandwidth.unwrap_or_default();
                Ok(Sample {
                    tx_bps: bandwidth.tx_bps,
                    rx_bps: bandwidth.rx_bps,
                    listeners: stats.listeners,
                    mounts: stats
                        .mounts
                        .into_iter()
                        .map(|m| (m.mount, m.listeners))
                        .collect(),
                })
            }
            Ok(None) => Err(format!(
                "nss unter {url} hat den Strom ohne Messwert beendet. Sieh in das Protokoll des Dienstes."
            )),
            Err(status) => Err(refused(url, &status)),
        }
    };
    tokio::time::timeout(timeout, ask)
        .await
        .unwrap_or(Err(limit))
}

/// Bittet den nss unter `url`, alle Hörer des Servers zu trennen (`nss --retire`), so wie eas es vor dem Entfernen tut.
pub async fn retire(url: &str, token: Option<&str>, timeout: Duration) -> Result<Retired, String> {
    if !url.starts_with("http://") {
        return Err(format!(
            "Die Adresse „{url}“ lässt sich nicht abfragen. Erwartet wird http://host:port, etwa http://127.0.0.1:50051."
        ));
    }
    let limit = format!(
        "nss unter {url} hat innerhalb von {} ms nicht geantwortet. Prüfe, ob der Dienst läuft und ob die Adresse stimmt.",
        timeout.as_millis()
    );
    let ask = async {
        let mut client = NodeStatsServiceClient::connect(url.to_owned())
            .await
            .map_err(|e| {
                format!("nss ist unter {url} nicht erreichbar ({e}). Prüfe, ob der Dienst läuft und ob die Adresse stimmt.")
            })?;
        let mut request = tonic::Request::new(RetireRequest {});
        if let Some(token) = token {
            let value = format!("Bearer {token}").parse().map_err(|_| {
                "NSS_TOKEN enthält Zeichen, die in einer Kopfzeile nicht erlaubt sind. Erlaubt sind sichtbare ASCII-Zeichen.".to_owned()
            })?;
            request.metadata_mut().insert("authorization", value);
        }
        let reply = client
            .retire(request)
            .await
            .map_err(|status| refused(url, &status))?
            .into_inner();
        Ok(Retired {
            mounts: reply.mounts,
            listeners: reply.listeners,
        })
    };
    tokio::time::timeout(timeout, ask)
        .await
        .unwrap_or(Err(limit))
}

/// Eine Zeile JSON mit dem Ergebnis des Trennens, für Skripte.
pub fn retired_line(retired: Retired) -> String {
    format!(
        "{{\"mounts\":{},\"listeners\":{}}}",
        retired.mounts, retired.listeners
    )
}

fn refused(url: &str, status: &tonic::Status) -> String {
    if status.code() == tonic::Code::Unauthenticated {
        format!("nss unter {url} lehnt die Abfrage ab: {}", status.message())
    } else if matches!(
        status.code(),
        tonic::Code::FailedPrecondition | tonic::Code::Aborted
    ) {
        format!("nss unter {url} meldet: {}", status.message())
    } else {
        format!(
            "nss unter {url} antwortet mit einem Fehler ({:?}: {}). Sieh in das Protokoll des Dienstes.",
            status.code(),
            status.message()
        )
    }
}

/// Eine Zeile JSON mit dem Messwert, für Skripte.
pub fn line(sample: &Sample) -> String {
    let mounts: serde_json::Map<String, serde_json::Value> = sample
        .mounts
        .iter()
        .map(|(mount, listeners)| (mount.clone(), (*listeners).into()))
        .collect();
    format!(
        "{{\"tx_bps\":{},\"rx_bps\":{},\"listeners\":{},\"mounts\":{}}}",
        sample.tx_bps,
        sample.rx_bps,
        sample.listeners,
        serde_json::Value::Object(mounts)
    )
}
