//! HTTP für Betrieb und control: `GET /healthz` und `GET /status` offen, die Klang-Routen nur mit
//! `Authorization: Bearer <CONTROL_TOKEN>`.

use crate::agent::{Agent, ProcessRunner, StationStatus};
use crate::sound::{SoundError, PREVIEW_ACTIONS};
use axum::body::Bytes;
use axum::extract::{Path, State};
use axum::http::{HeaderMap, StatusCode};
use axum::response::{IntoResponse, Response};
use axum::routing::{get, post, put};
use axum::{Json, Router};
use serde_json::{json, Value};
use std::sync::{Arc, Mutex, RwLock};

pub type SharedStatus = Arc<RwLock<Vec<StationStatus>>>;

/// Was die Klang-Routen vom Agent brauchen. Die Aufrufe blockieren bis zur Antwort des Sockets.
pub trait SoundControl: Send + Sync + 'static {
    fn apply(&self, station: &str, values: Value) -> Result<(), SoundError>;
    fn command(&self, station: &str, line: &str) -> Result<String, SoundError>;
}

impl<R: ProcessRunner + 'static> SoundControl for Mutex<Agent<R>> {
    fn apply(&self, station: &str, values: Value) -> Result<(), SoundError> {
        lock(self).apply_sound(station, values)
    }

    fn command(&self, station: &str, line: &str) -> Result<String, SoundError> {
        lock(self).command(station, line)
    }
}

fn lock<T>(mutex: &Mutex<T>) -> std::sync::MutexGuard<'_, T> {
    mutex
        .lock()
        .unwrap_or_else(|poisoned| poisoned.into_inner())
}

#[derive(Clone)]
struct AppState {
    status: SharedStatus,
    sound: Arc<dyn SoundControl>,
    token: Arc<str>,
}

pub fn router(status: SharedStatus, sound: Arc<dyn SoundControl>, token: &str) -> Router {
    Router::new()
        .route("/healthz", get(|| async { Json(json!({"status": "ok"})) }))
        .route("/status", get(status_handler))
        .route("/stations/{station}/sound", put(apply_handler))
        .route("/stations/{station}/sound/meters", get(meters_handler))
        .route("/stations/{station}/sound/preview", post(preview_handler))
        .with_state(AppState {
            status,
            sound,
            token: token.into(),
        })
}

async fn status_handler(State(state): State<AppState>) -> Json<Value> {
    let list = state.status.read().map(|s| s.clone()).unwrap_or_default();
    Json(serde_json::to_value(list).unwrap_or(Value::Array(vec![])))
}

async fn apply_handler(
    State(state): State<AppState>,
    Path(station): Path<String>,
    headers: HeaderMap,
    body: Bytes,
) -> Response {
    if let Err(response) = authorize(&state, &headers) {
        return response;
    }
    let values = match serde_json::from_slice::<Value>(&body) {
        Ok(values @ Value::Object(_)) => values,
        _ => {
            return error(SoundError::Invalid(
                "Die Klangwerte müssen ein JSON-Objekt sein, so wie control sie in der Skriptliste schickt.".into(),
            ))
        }
    };
    let sound = state.sound.clone();
    match blocking(move || sound.apply(&station, values)).await {
        Ok(()) => StatusCode::NO_CONTENT.into_response(),
        Err(e) => error(e),
    }
}

async fn meters_handler(
    State(state): State<AppState>,
    Path(station): Path<String>,
    headers: HeaderMap,
) -> Response {
    if let Err(response) = authorize(&state, &headers) {
        return response;
    }
    run_json(&state, station, "sound.meters".into()).await
}

async fn preview_handler(
    State(state): State<AppState>,
    Path(station): Path<String>,
    headers: HeaderMap,
    body: Bytes,
) -> Response {
    if let Err(response) = authorize(&state, &headers) {
        return response;
    }
    let action = serde_json::from_slice::<Value>(&body)
        .ok()
        .and_then(|v| v.get("action").and_then(Value::as_str).map(str::to_owned));
    let Some(action) = action.filter(|a| PREVIEW_ACTIONS.contains(&a.as_str())) else {
        return error(SoundError::Invalid(format!(
            "Das Feld „action“ fehlt oder ist unbekannt. Erlaubt sind {}.",
            PREVIEW_ACTIONS.join(", ")
        )));
    };
    run_json(&state, station, format!("sound.preview {action}")).await
}

/// Befehl, dessen Antwort JSON ist (Messwerte, Zustand des Vorhörens).
async fn run_json(state: &AppState, station: String, line: String) -> Response {
    let sound = state.sound.clone();
    let name = station.clone();
    match blocking(move || sound.command(&station, &line)).await {
        Ok(reply) => match serde_json::from_str::<Value>(&reply) {
            Ok(value) => Json(value).into_response(),
            Err(e) => error(SoundError::Socket {
                station: name,
                reason: format!("Antwort ist kein JSON: {e}"),
            }),
        },
        Err(e) => error(e),
    }
}

async fn blocking<T: Send + 'static>(
    job: impl FnOnce() -> Result<T, SoundError> + Send + 'static,
) -> Result<T, SoundError> {
    tokio::task::spawn_blocking(job).await.unwrap_or_else(|e| {
        Err(SoundError::Socket {
            station: String::new(),
            reason: format!("Aufgabe abgebrochen: {e}"),
        })
    })
}

fn authorize(state: &AppState, headers: &HeaderMap) -> Result<(), Response> {
    let given = headers
        .get("authorization")
        .and_then(|v| v.to_str().ok())
        .and_then(|v| v.strip_prefix("Bearer "));
    match given {
        Some(token) if equal(token.as_bytes(), state.token.as_bytes()) => Ok(()),
        _ => Err(error_response(
            StatusCode::UNAUTHORIZED,
            "invalid_token",
            "Diese Anfrage braucht „Authorization: Bearer <Token>“ mit dem Token aus CONTROL_TOKEN des Encoders.",
        )),
    }
}

/// Vergleich in fester Zeit, damit die Antwortzeit das Token nicht verrät.
fn equal(a: &[u8], b: &[u8]) -> bool {
    a.len() == b.len() && a.iter().zip(b).fold(0u8, |acc, (x, y)| acc | (x ^ y)) == 0
}

fn error(e: SoundError) -> Response {
    let status = StatusCode::from_u16(e.status()).unwrap_or(StatusCode::INTERNAL_SERVER_ERROR);
    error_response(status, e.code(), &e.to_string())
}

fn error_response(status: StatusCode, code: &str, message: &str) -> Response {
    (
        status,
        Json(json!({"error": {"code": code, "message": message}})),
    )
        .into_response()
}
