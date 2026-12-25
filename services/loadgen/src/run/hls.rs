//! Zuschauer und Hörer über HLS: Hauptliste holen, eine Qualität wählen, die Medienliste in kurzen Abständen neu lesen
//! und jedes neue Segment einmal laden, so wie es ein Player tut.

use super::{brief, connect, host_of, Connected, Counters, Hearing, Outcome};
use crate::config::Config;
use reqwest::Url;
use std::sync::atomic::Ordering;
use std::time::Instant;
use tokio::time::timeout;

/// Adressen einer Liste: jede Zeile, die weder leer noch eine Angabe (#…) ist.
fn entries<'a>(text: &'a str, base: &'a Url) -> impl Iterator<Item = Url> + 'a {
    text.lines()
        .map(str::trim)
        .filter(|line| !line.is_empty() && !line.starts_with('#'))
        .filter_map(|line| base.join(line).ok())
        .filter(|url| matches!(url.scheme(), "http" | "https"))
}

/// Holt eine Liste und nennt die Adresse, unter der sie am Ende kam.
async fn list(
    client: &reqwest::Client,
    config: &Config,
    counters: &Counters,
    agent: &str,
    url: Url,
) -> Result<(String, Url), String> {
    let (response, url) = connect(client, config, counters, agent, url).await?;
    let text = timeout(config.stall_timeout, response.text())
        .await
        .map_err(|_| {
            format!(
                "{} liefert die Liste nicht innerhalb von {} ms (LOADGEN_STALL_TIMEOUT_MS).",
                host_of(&url),
                config.stall_timeout.as_millis()
            )
        })?
        .map_err(|e| {
            format!(
                "{} bricht beim Senden der Liste ab ({}).",
                host_of(&url),
                brief(&e)
            )
        })?;
    Ok((text, url))
}

/// Lädt ein Segment ganz und nennt den Server, der es lieferte.
async fn segment(
    client: &reqwest::Client,
    config: &Config,
    counters: &Counters,
    agent: &str,
    url: Url,
    hearing: &mut Hearing,
) -> Result<String, String> {
    let (mut response, url) = connect(client, config, counters, agent, url).await?;
    loop {
        match timeout(config.stall_timeout, response.chunk()).await {
            Ok(Ok(Some(block))) => {
                if !block.is_empty() {
                    counters
                        .bytes
                        .fetch_add(block.len() as u64, Ordering::SeqCst);
                    hearing.received(counters);
                }
            }
            Ok(Ok(None)) => return Ok(host_of(&url)),
            Ok(Err(e)) => {
                return Err(format!(
                    "{} bricht mitten in einem Segment ab ({}).",
                    host_of(&url),
                    brief(&e)
                ))
            }
            Err(_) => {
                return Err(format!(
                    "{} liefert ein Segment nicht innerhalb von {} ms weiter (LOADGEN_STALL_TIMEOUT_MS).",
                    host_of(&url),
                    config.stall_timeout.as_millis()
                ))
            }
        }
    }
}

/// Eine Sitzung über HLS, bis eine Liste oder ein Segment ausbleibt. Der Zuschauer mit der Nummer `index` nimmt die
/// Qualität an der Stelle `index` der Hauptliste (im Kreis), so verteilen sich viele Zuschauer auf alle Qualitäten.
pub(super) async fn watch(
    index: u32,
    client: &reqwest::Client,
    config: &Config,
    counters: &Counters,
    agent: &str,
    hearing: &mut Hearing,
) -> Outcome {
    let again = hearing.tried;
    hearing.tried = true;
    let (master, master_url) = match list(client, config, counters, agent, config.url.clone()).await
    {
        Ok(found) => found,
        Err(reason) => {
            counters.failed(reason);
            return Outcome::Failed;
        }
    };
    let variants: Vec<Url> = entries(&master, &master_url).collect();
    if variants.is_empty() {
        counters.failed(format!(
            "{} nennt in der Hauptliste keine Qualität. Prüfe, ob LOADGEN_URL auf die Hauptliste zeigt (…/live.m3u8).",
            host_of(&master_url)
        ));
        return Outcome::Failed;
    }
    let media = variants[index as usize % variants.len()].clone();
    counters.connections.fetch_add(1, Ordering::SeqCst);
    if again {
        counters.reconnects.fetch_add(1, Ordering::SeqCst);
    }

    let _connected = Connected::new(counters);
    // Pfad des zuletzt geladenen Segments: Von dort geht es in der nächsten Liste weiter.
    let mut last: Option<String> = None;
    let mut progress = Instant::now();
    let mut session_host: Option<String> = None;
    let reason = 'session: loop {
        let (text, list_url) = match list(client, config, counters, agent, media.clone()).await {
            Ok(found) => found,
            Err(reason) => break reason,
        };
        let listed: Vec<Url> = entries(&text, &list_url).collect();
        let position = last
            .as_deref()
            .and_then(|path| listed.iter().position(|url| url.path() == path));
        let from = match position {
            // Weiter hinter dem zuletzt geladenen Segment: Jedes neue kommt genau einmal.
            Some(index) => index + 1,
            // Ein Player beginnt am Ende der Liste, nahe am Live-Bild. Dort steigt er auch wieder ein, wenn sein letztes
            // Segment schon aus der Liste gefallen ist.
            None => listed.len().saturating_sub(config.hls_start_segments),
        };
        for url in listed.into_iter().skip(from) {
            let path = url.path().to_owned();
            let host = match segment(client, config, counters, agent, url, hearing).await {
                Ok(host) => host,
                Err(reason) => break 'session reason,
            };
            last = Some(path);
            progress = Instant::now();
            if session_host.as_deref() != Some(host.as_str()) {
                *counters
                    .hosts
                    .lock()
                    .unwrap_or_else(|e| e.into_inner())
                    .entry(host.clone())
                    .or_insert(0) += 1;
                if hearing
                    .last_host
                    .as_ref()
                    .is_some_and(|previous| *previous != host)
                {
                    counters.moves.fetch_add(1, Ordering::SeqCst);
                }
                hearing.last_host = Some(host.clone());
                session_host = Some(host);
            }
        }
        if progress.elapsed() >= config.stall_timeout {
            break format!(
                "{} nennt seit {} ms kein neues Segment (LOADGEN_STALL_TIMEOUT_MS).",
                host_of(&list_url),
                config.stall_timeout.as_millis()
            );
        }
        tokio::time::sleep(config.hls_poll).await;
    };
    *counters
        .last_error
        .lock()
        .unwrap_or_else(|e| e.into_inner()) = Some(reason);
    // Die Stille beginnt mit dem letzten Block, nicht erst mit dem Ende der Sitzung.
    if hearing.silent_since.is_none() {
        hearing.silent_since = Some(hearing.last_audio.unwrap_or_else(Instant::now));
    }
    Outcome::Interrupted
}
