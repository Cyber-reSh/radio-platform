//! HTTP für Betrieb und control: `GET /healthz` und `GET /status`.

use crate::agent::StationStatus;
use axum::extract::State;
use axum::routing::get;
use axum::{Json, Router};
use serde_json::{json, Value};
use std::sync::{Arc, RwLock};

pub type SharedStatus = Arc<RwLock<Vec<StationStatus>>>;

pub fn router(status: SharedStatus) -> Router {
    Router::new()
        .route("/healthz", get(|| async { Json(json!({"status": "ok"})) }))
        .route("/status", get(status_handler))
        .with_state(status)
}

async fn status_handler(State(status): State<SharedStatus>) -> Json<Value> {
    let list = status.read().map(|s| s.clone()).unwrap_or_default();
    Json(serde_json::to_value(list).unwrap_or(Value::Array(vec![])))
}
