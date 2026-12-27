//! `warp-http`: Axum HTTP-Server, Versionierte API (`/api/v1/*`),
//! Legacy Compatibility Layer (`/api/app.php`) und zustandsloser Bridge-Runner.

pub mod legacy;

use axum::{
    body::{to_bytes, Body},
    extract::{Path as AxumPath, Query, State},
    http::{header, HeaderMap, HeaderValue, Method, Request, StatusCode},
    middleware::{self, Next},
    response::{
        sse::{Event as SseEvent, KeepAlive, Sse},
        IntoResponse, Response,
    },
    routing::{delete, get, post},
    Json, Router,
};
use futures_util::stream::Stream;
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use std::{
    collections::HashMap,
    convert::Infallible,
    path::{Path, PathBuf},
    sync::Arc,
};
use tokio::sync::broadcast;
use tokio_stream::{wrappers::BroadcastStream, StreamExt};
use tower::ServiceExt;
use warp_auth::{AuthService, AuthUser};
use warp_core::{CoreService, RedirectRule, WarpEvent, ENGINE_NAME, ENGINE_VERSION};
use warp_crypto::random_hex;
use warp_db::{StoreQueryOpts, WarpDb};
use warp_jobs::JobsService;
use warp_media::{detect_capabilities, MediaService};

pub const SESSION_COOKIE_NAME: &str = "warp_session";

#[derive(Clone)]
pub struct HttpState {
    pub db: WarpDb,
    pub auth: AuthService,
    pub core: CoreService,
    pub jobs: JobsService,
    pub media: MediaService,
    pub http: reqwest::Client,
    pub events_tx: broadcast::Sender<WarpEvent>,
    pub static_root: Option<PathBuf>,
    pub csrf_secret: Arc<String>,
}

impl HttpState {
    pub fn new(db: WarpDb, apps_dir: impl AsRef<Path>, uploads_dir: impl AsRef<Path>) -> Self {
        let auth = AuthService::new(db.clone());
        let core = CoreService::new(db.clone(), apps_dir.as_ref().to_path_buf());
        let jobs = JobsService::new(db.clone());
        let media = MediaService::new(db.clone(), uploads_dir);
        let http = reqwest::Client::builder()
            .timeout(std::time::Duration::from_secs(10))
            .build()
            .unwrap_or_default();
        let (events_tx, _) = broadcast::channel(64);
        Self {
            db,
            auth,
            core,
            jobs,
            media,
            http,
            events_tx,
            static_root: None,
            csrf_secret: Arc::new(random_hex(32)),
        }
    }
}

pub fn build_router(mut state: HttpState, static_root: Option<&Path>) -> Router {
    state.static_root = static_root.map(Path::to_path_buf);

    Router::new()
        // Versionierte öffentliche WARP v1 API
        .route("/api/v1/health", get(v1_health))
        .route("/api/v1/auth/login", post(v1_login))
        .route("/api/v1/auth/logout", post(v1_logout))
        .route("/api/v1/auth/me", get(v1_me))
        .route("/api/v1/redirects", get(v1_redirects_list).post(v1_redirects_save))
        .route("/api/v1/redirects/404-hits", get(v1_404_hits_list))
        .route("/api/v1/redirects/*slug", delete(v1_redirects_delete))
        .route("/api/v1/analytics/summary", get(v1_analytics_summary))
        .route("/api/v1/webhooks", get(v1_webhooks_list).post(v1_webhooks_create))
        .route("/api/v1/audit", get(v1_audit_list))
        .route("/api/v1/jobs/stats", get(v1_jobs_stats))
        .route("/api/v1/media", get(v1_media_list))
        .route("/api/v1/media/upload", post(v1_media_upload))
        .route("/api/v1/events/stream", get(v1_events_stream))
        // Serverseitige Weiterleitungen (/r/<slug>)
        .route("/r/*slug", get(handle_redirect))
        // Legacy Compatibility Layer (/api/app.php, /api/submit.php, /api/oidc.php, /robots.txt)
        .route("/api/app.php", get(legacy_app_get).post(legacy_app_post))
        .route("/api/submit.php", get(legacy::legacy_submit_get).post(legacy::legacy_submit_post))
        .route("/api/oidc.php", get(legacy::legacy_oidc_get))
        .route("/robots.txt", get(legacy::handle_robots_txt))
        // Clean-URLs, statische Dateien, Security-Sperren & 404-Handler
        .fallback(get(legacy::serve_static_clean_urls))
        .layer(middleware::from_fn(security_headers_middleware))
        .with_state(state)
}

/// Globale Sicherheits-Header für alle HTTP-Antworten (HTML, API, Assets).
pub async fn security_headers_middleware(req: Request<Body>, next: Next) -> Response {
    let mut resp = next.run(req).await;
    let h = resp.headers_mut();
    h.entry(header::X_CONTENT_TYPE_OPTIONS)
        .or_insert(HeaderValue::from_static("nosniff"));
    h.entry(header::X_FRAME_OPTIONS)
        .or_insert(HeaderValue::from_static("SAMEORIGIN"));
    h.entry(header::REFERRER_POLICY)
        .or_insert(HeaderValue::from_static("strict-origin-when-cross-origin"));
    h.entry("permissions-policy")
        .or_insert(HeaderValue::from_static("camera=(), microphone=(), geolocation=()"));
    h.entry("cross-origin-opener-policy")
        .or_insert(HeaderValue::from_static("same-origin"));
    resp
}

/// Erkennt HTTPS hinter Reverse-Proxies (Plesk/nginx `X-Forwarded-Proto: https`).
pub fn is_https_request(headers: &HeaderMap) -> bool {
    headers
        .get("x-forwarded-proto")
        .and_then(|v| v.to_str().ok())
        .map(|s| s.eq_ignore_ascii_case("https"))
        .unwrap_or(false)
}

async fn v1_events_stream(
    State(state): State<HttpState>,
    headers: HeaderMap,
) -> Result<Sse<impl Stream<Item = Result<SseEvent, Infallible>>>, Response> {
    if resolve_active_user(&headers, &state).is_none() {
        return Err(json_resp(
            StatusCode::UNAUTHORIZED,
            json!({"ok": false, "error": "Nicht angemeldet."}),
        ));
    }
    let rx = state.events_tx.subscribe();
    let stream = BroadcastStream::new(rx).filter_map(|msg| match msg {
        Ok(ev) => {
            let data = serde_json::to_string(&ev).unwrap_or_else(|_| "{}".into());
            Some(Ok(SseEvent::default().event(ev.kind).data(data)))
        }
        Err(_) => None,
    });
    Ok(Sse::new(stream).keep_alive(KeepAlive::default()))
}

fn json_resp(status: StatusCode, body: Value) -> Response {
    (
        status,
        [
            (header::CONTENT_TYPE, "application/json; charset=utf-8"),
            (header::CACHE_CONTROL, "no-store, no-cache, must-revalidate"),
            (header::X_CONTENT_TYPE_OPTIONS, "nosniff"),
            (header::X_FRAME_OPTIONS, "SAMEORIGIN"),
        ],
        Json(body),
    )
        .into_response()
}

fn extract_cookie(headers: &HeaderMap, name: &str) -> Option<String> {
    let raw = headers.get(header::COOKIE)?.to_str().ok()?;
    for part in raw.split(';') {
        if let Some((k, v)) = part.trim().split_once('=') {
            if k.trim() == name {
                return Some(v.trim().to_string());
            }
        }
    }
    None
}

fn resolve_active_user(headers: &HeaderMap, state: &HttpState) -> Option<AuthUser> {
    if let Some(auth_hdr) = headers.get(header::AUTHORIZATION).and_then(|v| v.to_str().ok()) {
        if let Some(tok) = auth_hdr
            .trim()
            .strip_prefix("Bearer ")
            .or_else(|| auth_hdr.trim().strip_prefix("bearer "))
        {
            if let Ok(Some(u)) = state.auth.verify_token(tok) {
                return Some(u);
            }
        }
    }
    if let Some(sid) = extract_cookie(headers, SESSION_COOKIE_NAME) {
        if let Ok(Some(u)) = state.auth.verify_session(&sid) {
            return Some(u);
        }
    }
    None
}

fn verify_csrf_if_cookie(headers: &HeaderMap, payload: &HashMap<String, Value>, user: &AuthUser, state: &HttpState) -> bool {
    if user.auth_provider == "token" {
        return true;
    }
    let supplied = headers
        .get("x-csrf-token")
        .and_then(|v| v.to_str().ok())
        .or_else(|| payload.get("csrf").and_then(|v| v.as_str()))
        .unwrap_or("");
    supplied == state.csrf_secret.as_str()
}

// ============================================================================
// WARP v1 API
// ============================================================================

async fn v1_health(State(state): State<HttpState>) -> Response {
    let integrity = state.db.integrity_check().unwrap_or(false);
    let schema_version = state.db.schema_version().unwrap_or(0);
    json_resp(
        if integrity { StatusCode::OK } else { StatusCode::SERVICE_UNAVAILABLE },
        json!({
            "ok": integrity,
            "engine": {
                "name": ENGINE_NAME,
                "version": ENGINE_VERSION,
                "runtime": "rust",
            },
            "schema_version": schema_version,
            "maintenance_mode": state.core.maintenance_mode(),
            "media": detect_capabilities(),
            "apps_count": state.core.discover_apps().len(),
        }),
    )
}

#[derive(Deserialize)]
struct LoginReq {
    email: String,
    password: String,
    totp: Option<String>,
}

async fn v1_login(
    State(state): State<HttpState>,
    headers: HeaderMap,
    Json(req): Json<LoginReq>,
) -> Response {
    let ip = headers
        .get("x-forwarded-for")
        .and_then(|v| v.to_str().ok())
        .unwrap_or("127.0.0.1");
    let ua = headers
        .get(header::USER_AGENT)
        .and_then(|v| v.to_str().ok())
        .unwrap_or("");

    let user = match state
        .auth
        .authenticate_local(&req.email, &req.password, req.totp.as_deref(), ip)
    {
        Ok(u) => u,
        Err(warp_auth::AuthError::RateLimited) => {
            return json_resp(
                StatusCode::TOO_MANY_REQUESTS,
                json!({"ok": false, "error": "Zu viele Login-Versuche. Bitte später erneut versuchen."}),
            );
        }
        Err(warp_auth::AuthError::TotpRequiredOrInvalid) => {
            return json_resp(
                StatusCode::UNAUTHORIZED,
                json!({"ok": false, "error": "2FA-Code erforderlich oder ungültig.", "totp_required": true}),
            );
        }
        Err(_) => {
            return json_resp(
                StatusCode::UNAUTHORIZED,
                json!({"ok": false, "error": "Ungültige Zugangsdaten."}),
            );
        }
    };

    let Ok(sid) = state.auth.create_session(&user, ip, ua) else {
        return json_resp(
            StatusCode::INTERNAL_SERVER_ERROR,
            json!({"ok": false, "error": "Session konnte nicht erstellt werden."}),
        );
    };

    let _ = state.jobs.log_audit(&user.name, &user.email, &user.role, "auth.login", "Lokale Anmeldung");

    let mut resp = json_resp(
        StatusCode::OK,
        json!({
            "ok": true,
            "user": user,
            "csrf": state.csrf_secret.as_str(),
        }),
    );
    let secure = if is_https_request(&headers) { "; Secure" } else { "" };
    let cookie = format!("{SESSION_COOKIE_NAME}={sid}; Path=/; HttpOnly; SameSite=Lax{secure}");
    if let Ok(val) = HeaderValue::from_str(&cookie) {
        resp.headers_mut().insert(header::SET_COOKIE, val);
    }
    resp
}

async fn v1_logout(State(state): State<HttpState>, headers: HeaderMap) -> Response {
    if let Some(sid) = extract_cookie(&headers, SESSION_COOKIE_NAME) {
        let _ = state.auth.revoke_session_by_token(&sid);
    }
    let mut resp = json_resp(StatusCode::OK, json!({"ok": true}));
    let secure = if is_https_request(&headers) { "; Secure" } else { "" };
    let clear = format!("{SESSION_COOKIE_NAME}=; Path=/; HttpOnly; SameSite=Lax; Max-Age=0{secure}");
    if let Ok(val) = HeaderValue::from_str(&clear) {
        resp.headers_mut().insert(header::SET_COOKIE, val);
    }
    resp
}

async fn v1_me(State(state): State<HttpState>, headers: HeaderMap) -> Response {
    let user = resolve_active_user(&headers, &state);
    json_resp(
        StatusCode::OK,
        json!({
            "ok": true,
            "user": user,
            "csrf": state.csrf_secret.as_str(),
        }),
    )
}

async fn v1_redirects_list(State(state): State<HttpState>, headers: HeaderMap) -> Response {
    if resolve_active_user(&headers, &state).is_none() {
        return json_resp(StatusCode::UNAUTHORIZED, json!({"ok": false, "error": "Nicht angemeldet."}));
    }
    match state.db.store_list("redirects", 500) {
        Ok(items) => json_resp(StatusCode::OK, json!({"ok": true, "items": items})),
        Err(_) => json_resp(StatusCode::INTERNAL_SERVER_ERROR, json!({"ok": false, "error": "Fehler beim Laden der Weiterleitungen."})),
    }
}

async fn v1_analytics_summary(State(state): State<HttpState>, headers: HeaderMap) -> Response {
    if resolve_active_user(&headers, &state).is_none() {
        return json_resp(StatusCode::UNAUTHORIZED, json!({"ok": false, "error": "Nicht angemeldet."}));
    }
    match state.db.store_list("warp_analytics", 500) {
        Ok(items) => {
            let mut total_views: u64 = 0;
            let mut by_path: HashMap<String, u64> = HashMap::new();
            let mut by_day: HashMap<String, u64> = HashMap::new();
            for rec in items {
                let views = rec.data.get("views").and_then(|v| v.as_u64()).unwrap_or(0);
                let path = rec.data.get("path").and_then(|v| v.as_str()).unwrap_or("/").to_string();
                let day = rec.data.get("day").and_then(|v| v.as_str()).unwrap_or("").to_string();
                total_views += views;
                *by_path.entry(path).or_insert(0) += views;
                if !day.is_empty() {
                    *by_day.entry(day).or_insert(0) += views;
                }
            }
            let mut top_pages: Vec<Value> = by_path
                .into_iter()
                .map(|(path, views)| json!({"path": path, "views": views}))
                .collect();
            top_pages.sort_by(|a, b| b["views"].as_u64().cmp(&a["views"].as_u64()));
            top_pages.truncate(20);

            let mut daily: Vec<Value> = by_day
                .into_iter()
                .map(|(day, views)| json!({"day": day, "views": views}))
                .collect();
            daily.sort_by(|a, b| a["day"].as_str().cmp(&b["day"].as_str()));
            if daily.len() > 14 {
                daily = daily.split_off(daily.len() - 14);
            }

            json_resp(
                StatusCode::OK,
                json!({
                    "ok": true,
                    "privacy": "cookie-free, zero-ip, dsgvo-konform",
                    "total_views": total_views,
                    "top_pages": top_pages,
                    "daily": daily,
                }),
            )
        }
        Err(_) => json_resp(StatusCode::INTERNAL_SERVER_ERROR, json!({"ok": false, "error": "Analytics nicht lesbar."})),
    }
}

async fn v1_404_hits_list(State(state): State<HttpState>, headers: HeaderMap) -> Response {
    if resolve_active_user(&headers, &state).is_none() {
        return json_resp(StatusCode::UNAUTHORIZED, json!({"ok": false, "error": "Nicht angemeldet."}));
    }
    match state.db.store_list("warp_404_hits", 500) {
        Ok(items) => {
            let mut counts: HashMap<String, (usize, String)> = HashMap::new();
            for rec in items {
                let path = rec
                    .data
                    .get("path")
                    .and_then(|v| v.as_str())
                    .unwrap_or(&rec.key)
                    .to_string();
                let at = rec
                    .data
                    .get("at")
                    .or_else(|| rec.data.get("last_at"))
                    .and_then(|v| v.as_str())
                    .unwrap_or(&rec.updated_at)
                    .to_string();
                let hits = rec.data.get("hits").and_then(|v| v.as_u64()).unwrap_or(1) as usize;
                let entry = counts.entry(path).or_insert((0, at.clone()));
                entry.0 += hits;
                if at > entry.1 {
                    entry.1 = at;
                }
            }
            let mut ranked: Vec<Value> = counts
                .into_iter()
                .map(|(path, (hits, last_at))| json!({"path": path, "hits": hits, "last_at": last_at}))
                .collect();
            ranked.sort_by(|a, b| b["hits"].as_u64().cmp(&a["hits"].as_u64()));
            ranked.truncate(60);
            json_resp(StatusCode::OK, json!({"ok": true, "hits": ranked}))
        }
        Err(_) => json_resp(StatusCode::INTERNAL_SERVER_ERROR, json!({"ok": false, "error": "404-Hits nicht lesbar."})),
    }
}

async fn v1_redirects_save(
    State(state): State<HttpState>,
    headers: HeaderMap,
    Json(rule): Json<RedirectRule>,
) -> Response {
    let Some(user) = resolve_active_user(&headers, &state) else {
        return json_resp(StatusCode::UNAUTHORIZED, json!({"ok": false, "error": "Nicht angemeldet."}));
    };
    if !AuthService::can_scope(&user, "content") {
        return json_resp(StatusCode::FORBIDDEN, json!({"ok": false, "error": "Fehlende Berechtigung."}));
    }
    match state.core.save_redirect(rule) {
        Ok(saved) => json_resp(StatusCode::OK, json!({"ok": true, "redirect": saved})),
        Err(e) => json_resp(StatusCode::UNPROCESSABLE_ENTITY, json!({"ok": false, "error": e.to_string()})),
    }
}

async fn v1_redirects_delete(
    State(state): State<HttpState>,
    headers: HeaderMap,
    AxumPath(slug): AxumPath<String>,
) -> Response {
    let Some(user) = resolve_active_user(&headers, &state) else {
        return json_resp(StatusCode::UNAUTHORIZED, json!({"ok": false, "error": "Nicht angemeldet."}));
    };
    if !AuthService::can_scope(&user, "content") {
        return json_resp(StatusCode::FORBIDDEN, json!({"ok": false, "error": "Fehlende Berechtigung."}));
    }
    match state.core.delete_redirect(&slug) {
        Ok(true) => json_resp(StatusCode::OK, json!({"ok": true, "deleted": slug})),
        Ok(false) => json_resp(StatusCode::NOT_FOUND, json!({"ok": false, "error": "Weiterleitung nicht gefunden."})),
        Err(e) => json_resp(StatusCode::INTERNAL_SERVER_ERROR, json!({"ok": false, "error": e.to_string()})),
    }
}

async fn handle_redirect(
    State(state): State<HttpState>,
    AxumPath(slug): AxumPath<String>,
) -> Response {
    match state.core.resolve_redirect(&slug) {
        Ok(Some(resolved)) => {
            let status = StatusCode::from_u16(resolved.status_code).unwrap_or(StatusCode::FOUND);
            let mut resp = Response::new(Body::empty());
            *resp.status_mut() = status;
            if let Ok(loc) = HeaderValue::from_str(&resolved.target) {
                resp.headers_mut().insert(header::LOCATION, loc);
            }
            resp.headers_mut().insert("x-robots-tag", HeaderValue::from_static("noindex, nofollow"));
            resp
        }
        _ => json_resp(StatusCode::NOT_FOUND, json!({"ok": false, "error": "Weiterleitung nicht gefunden."})),
    }
}

#[derive(Deserialize)]
struct CreateWebhookReq {
    name: String,
    kind: String,
    url: String,
    #[serde(default)]
    secret: String,
    #[serde(default)]
    events: Vec<String>,
}

async fn v1_webhooks_list(State(state): State<HttpState>, headers: HeaderMap) -> Response {
    let Some(user) = resolve_active_user(&headers, &state) else {
        return json_resp(StatusCode::UNAUTHORIZED, json!({"ok": false, "error": "Nicht angemeldet."}));
    };
    if user.role != "admin" {
        return json_resp(StatusCode::FORBIDDEN, json!({"ok": false, "error": "Admin-Berechtigung erforderlich."}));
    }
    match state.jobs.list_webhooks() {
        Ok(items) => json_resp(StatusCode::OK, json!({"ok": true, "webhooks": items})),
        Err(_) => json_resp(StatusCode::INTERNAL_SERVER_ERROR, json!({"ok": false, "error": "Fehler beim Laden der Webhooks."})),
    }
}

async fn v1_webhooks_create(
    State(state): State<HttpState>,
    headers: HeaderMap,
    Json(req): Json<CreateWebhookReq>,
) -> Response {
    let Some(user) = resolve_active_user(&headers, &state) else {
        return json_resp(StatusCode::UNAUTHORIZED, json!({"ok": false, "error": "Nicht angemeldet."}));
    };
    if user.role != "admin" {
        return json_resp(StatusCode::FORBIDDEN, json!({"ok": false, "error": "Admin-Berechtigung erforderlich."}));
    }
    match state.jobs.register_webhook(&req.name, &req.kind, &req.url, &req.secret, &req.events) {
        Ok(id) => json_resp(StatusCode::CREATED, json!({"ok": true, "id": id})),
        Err(e) => json_resp(StatusCode::BAD_REQUEST, json!({"ok": false, "error": e.to_string()})),
    }
}

async fn v1_audit_list(State(state): State<HttpState>, headers: HeaderMap) -> Response {
    let Some(user) = resolve_active_user(&headers, &state) else {
        return json_resp(StatusCode::UNAUTHORIZED, json!({"ok": false, "error": "Nicht angemeldet."}));
    };
    if user.role != "admin" {
        return json_resp(StatusCode::FORBIDDEN, json!({"ok": false, "error": "Admin-Berechtigung erforderlich."}));
    }
    match state.jobs.list_audit(100) {
        Ok(items) => json_resp(StatusCode::OK, json!({"ok": true, "items": items})),
        Err(_) => json_resp(StatusCode::INTERNAL_SERVER_ERROR, json!({"ok": false, "error": "Audit-Log nicht lesbar."})),
    }
}

async fn v1_jobs_stats(State(state): State<HttpState>, headers: HeaderMap) -> Response {
    if resolve_active_user(&headers, &state).is_none() {
        return json_resp(StatusCode::UNAUTHORIZED, json!({"ok": false, "error": "Nicht angemeldet."}));
    }
    match state.jobs.stats(None) {
        Ok(stats) => json_resp(StatusCode::OK, json!({"ok": true, "stats": stats})),
        Err(_) => json_resp(StatusCode::INTERNAL_SERVER_ERROR, json!({"ok": false, "error": "Job-Statistik fehlgeschlagen."})),
    }
}

async fn v1_media_list(State(state): State<HttpState>, headers: HeaderMap) -> Response {
    if resolve_active_user(&headers, &state).is_none() {
        return json_resp(StatusCode::UNAUTHORIZED, json!({"ok": false, "error": "Nicht angemeldet."}));
    }
    let res = state.db.conn().and_then(|conn| {
        let mut stmt = conn.prepare(
            "SELECT id, namespace, filename, rel_path, mime, size_bytes, created_at
             FROM app_uploads ORDER BY id DESC LIMIT 200",
        )?;
        let rows = stmt
            .query_map([], |r| {
                Ok(json!({
                    "id": r.get::<_, i64>(0)?,
                    "namespace": r.get::<_, String>(1)?,
                    "filename": r.get::<_, String>(2)?,
                    "rel_path": r.get::<_, String>(3)?,
                    "mime": r.get::<_, String>(4)?,
                    "size_bytes": r.get::<_, i64>(5)?,
                    "created_at": r.get::<_, String>(6)?,
                }))
            })?
            .collect::<Result<Vec<_>, _>>()?;
        Ok(rows)
    });
    match res {
        Ok(items) => json_resp(StatusCode::OK, json!({"ok": true, "uploads": items})),
        Err(_) => json_resp(StatusCode::INTERNAL_SERVER_ERROR, json!({"ok": false, "error": "Uploads nicht lesbar."})),
    }
}

async fn v1_media_upload(
    State(state): State<HttpState>,
    headers: HeaderMap,
    body: axum::body::Bytes,
) -> Response {
    let Some(user) = resolve_active_user(&headers, &state) else {
        return json_resp(StatusCode::UNAUTHORIZED, json!({"ok": false, "error": "Nicht angemeldet."}));
    };
    if !AuthService::can_scope(&user, "upload") {
        return json_resp(StatusCode::FORBIDDEN, json!({"ok": false, "error": "Fehlende Upload-Berechtigung."}));
    }
    let ns = headers
        .get("x-upload-namespace")
        .and_then(|v| v.to_str().ok())
        .unwrap_or("general");
    let opts = warp_media::ImageProcessOpts::default();
    match state.media.store_image_upload(ns, &body, Some(user.id), &opts) {
        Ok(upload) => json_resp(StatusCode::CREATED, json!({"ok": true, "upload": upload})),
        Err(warp_media::MediaError::UnsupportedMediaType) => json_resp(
            StatusCode::UNSUPPORTED_MEDIA_TYPE,
            json!({"ok": false, "error": "Nicht unterstützter oder manipulierter Dateityp."}),
        ),
        Err(warp_media::MediaError::FileTooLarge) => json_resp(
            StatusCode::PAYLOAD_TOO_LARGE,
            json!({"ok": false, "error": "Datei zu groß."}),
        ),
        Err(_) => json_resp(
            StatusCode::BAD_REQUEST,
            json!({"ok": false, "error": "Upload-Verarbeitung fehlgeschlagen."}),
        ),
    }
}

// ============================================================================
// Legacy Compatibility Layer (`/api/app.php`)
// ============================================================================

#[derive(Debug, Deserialize)]
struct LegacyQuery {
    action: Option<String>,
    ns: Option<String>,
    key: Option<String>,
    q: Option<String>,
    #[serde(rename = "sortBy")]
    sort_by: Option<String>,
    #[serde(rename = "sortDir")]
    sort_dir: Option<String>,
    page: Option<usize>,
    #[serde(rename = "perPage")]
    per_page: Option<usize>,
}

async fn legacy_app_get(
    State(state): State<HttpState>,
    headers: HeaderMap,
    Query(q): Query<LegacyQuery>,
) -> Response {
    let action = q.action.as_deref().unwrap_or("engine_info");
    let user = resolve_active_user(&headers, &state);

    match action {
        "engine_info" => json_resp(
            StatusCode::OK,
            json!({
                "ok": true,
                "engine": {
                    "name": ENGINE_NAME,
                    "version": ENGINE_VERSION,
                    "runtime": "rust",
                },
                "user": user,
                "csrf": state.csrf_secret.as_str(),
                "apps": state.core.discover_apps(),
            }),
        ),
        "health" => v1_health(State(state)).await,
        "store_list" => {
            if user.is_none() {
                return json_resp(StatusCode::UNAUTHORIZED, json!({"ok": false, "error": "Nicht angemeldet."}));
            }
            match state.db.store_list(q.ns.as_deref().unwrap_or(""), 200) {
                Ok(items) => json_resp(StatusCode::OK, json!({"ok": true, "items": items})),
                Err(_) => json_resp(StatusCode::BAD_REQUEST, json!({"ok": false, "error": "Ungültiger Namespace."})),
            }
        }
        "store_query" => {
            if user.is_none() {
                return json_resp(StatusCode::UNAUTHORIZED, json!({"ok": false, "error": "Nicht angemeldet."}));
            }
            let opts = StoreQueryOpts {
                q: q.q,
                sort_by: q.sort_by,
                sort_dir: q.sort_dir,
                page: q.page,
                per_page: q.per_page,
                ..Default::default()
            };
            match state.db.store_query(q.ns.as_deref().unwrap_or(""), &opts) {
                Ok(res) => json_resp(StatusCode::OK, json!({"ok": true, "result": res, "items": res.items, "total": res.total})),
                Err(_) => json_resp(StatusCode::BAD_REQUEST, json!({"ok": false, "error": "Ungültige Abfrage."})),
            }
        }
        "store_get" => {
            if user.is_none() {
                return json_resp(StatusCode::UNAUTHORIZED, json!({"ok": false, "error": "Nicht angemeldet."}));
            }
            match state.db.store_get(q.ns.as_deref().unwrap_or(""), q.key.as_deref().unwrap_or("")) {
                Ok(Some(item)) => json_resp(StatusCode::OK, json!({"ok": true, "item": item})),
                Ok(None) => json_resp(StatusCode::NOT_FOUND, json!({"ok": false, "error": "Eintrag nicht gefunden."})),
                Err(_) => json_resp(StatusCode::BAD_REQUEST, json!({"ok": false, "error": "Ungültige Parameter."})),
            }
        }
        "store_namespaces" => {
            if user.is_none() {
                return json_resp(StatusCode::UNAUTHORIZED, json!({"ok": false, "error": "Nicht angemeldet."}));
            }
            match state.db.store_namespaces() {
                Ok(list) => json_resp(StatusCode::OK, json!({"ok": true, "namespaces": list})),
                Err(_) => json_resp(StatusCode::INTERNAL_SERVER_ERROR, json!({"ok": false, "error": "Fehler."})),
            }
        }
        "tokens_list" => {
            let Some(u) = user else {
                return json_resp(StatusCode::UNAUTHORIZED, json!({"ok": false, "error": "Nicht angemeldet."}));
            };
            match state.auth.list_tokens(u.id) {
                Ok(tokens) => json_resp(StatusCode::OK, json!({"ok": true, "tokens": tokens})),
                Err(_) => json_resp(StatusCode::INTERNAL_SERVER_ERROR, json!({"ok": false, "error": "Fehler."})),
            }
        }
        "flags_list" => {
            if user.is_none() {
                return json_resp(StatusCode::UNAUTHORIZED, json!({"ok": false, "error": "Nicht angemeldet."}));
            }
            match state.core.flags_list() {
                Ok(flags) => json_resp(StatusCode::OK, json!({"ok": true, "flags": flags})),
                Err(_) => json_resp(StatusCode::INTERNAL_SERVER_ERROR, json!({"ok": false, "error": "Fehler."})),
            }
        }
        "jobs_stats" => v1_jobs_stats(State(state), headers).await,
        "audit_list" => v1_audit_list(State(state), headers).await,
        _ => json_resp(StatusCode::NOT_FOUND, json!({"ok": false, "error": "Unbekannte Engine-Aktion."})),
    }
}

async fn legacy_app_post(
    State(state): State<HttpState>,
    headers: HeaderMap,
    Query(q): Query<LegacyQuery>,
    body: Result<Json<HashMap<String, Value>>, axum::extract::rejection::JsonRejection>,
) -> Response {
    let Ok(Json(payload)) = body else {
        return json_resp(StatusCode::BAD_REQUEST, json!({"ok": false, "error": "Ungültiger JSON-Body."}));
    };
    let Some(user) = resolve_active_user(&headers, &state) else {
        return json_resp(StatusCode::UNAUTHORIZED, json!({"ok": false, "error": "Nicht angemeldet."}));
    };
    if !verify_csrf_if_cookie(&headers, &payload, &user, &state) {
        return json_resp(StatusCode::FORBIDDEN, json!({"ok": false, "error": "Ungültiges CSRF-Token."}));
    }

    let action = q
        .action
        .as_deref()
        .or_else(|| payload.get("action").and_then(|v| v.as_str()))
        .unwrap_or("");

    match action {
        "store_put" => {
            let ns = payload.get("ns").and_then(|v| v.as_str()).unwrap_or("");
            let key = payload.get("key").and_then(|v| v.as_str()).unwrap_or("");
            let data = payload.get("data").cloned().unwrap_or_else(|| json!({}));
            match state.db.store_put(ns, key, &data, Some(user.id)) {
                Ok(item) => json_resp(StatusCode::OK, json!({"ok": true, "item": item})),
                Err(_) => json_resp(StatusCode::BAD_REQUEST, json!({"ok": false, "error": "Speichern fehlgeschlagen."})),
            }
        }
        "store_patch" => {
            let ns = payload.get("ns").and_then(|v| v.as_str()).unwrap_or("");
            let key = payload.get("key").and_then(|v| v.as_str()).unwrap_or("");
            let Some(patch) = payload.get("patch").and_then(|v| v.as_object()) else {
                return json_resp(StatusCode::BAD_REQUEST, json!({"ok": false, "error": "Patch-Objekt fehlt."}));
            };
            match state.db.store_patch(ns, key, patch, Some(user.id)) {
                Ok(item) => json_resp(StatusCode::OK, json!({"ok": true, "item": item})),
                Err(_) => json_resp(StatusCode::BAD_REQUEST, json!({"ok": false, "error": "Patch fehlgeschlagen."})),
            }
        }
        "store_delete" => {
            let ns = payload.get("ns").and_then(|v| v.as_str()).unwrap_or("");
            let key = payload.get("key").and_then(|v| v.as_str()).unwrap_or("");
            match state.db.store_delete(ns, key) {
                Ok(deleted) => json_resp(StatusCode::OK, json!({"ok": true, "deleted": deleted})),
                Err(_) => json_resp(StatusCode::BAD_REQUEST, json!({"ok": false, "error": "Löschen fehlgeschlagen."})),
            }
        }
        "token_create" => {
            let name = payload.get("name").and_then(|v| v.as_str()).unwrap_or("API Token");
            let ttl = payload.get("ttlDays").and_then(|v| v.as_i64()).unwrap_or(90);
            let scopes = payload
                .get("scopes")
                .and_then(|v| v.as_array())
                .map(|arr| arr.iter().filter_map(|x| x.as_str().map(String::from)).collect())
                .unwrap_or_else(|| vec!["*".into()]);
            match state.auth.create_token(user.id, name, scopes, ttl) {
                Ok(created) => json_resp(StatusCode::OK, json!({"ok": true, "token": created})),
                Err(_) => json_resp(StatusCode::INTERNAL_SERVER_ERROR, json!({"ok": false, "error": "Token-Erstellung fehlgeschlagen."})),
            }
        }
        "token_revoke" => {
            let id = payload.get("id").and_then(|v| v.as_i64()).unwrap_or(0);
            match state.auth.revoke_token(id, user.id) {
                Ok(revoked) => json_resp(StatusCode::OK, json!({"ok": true, "revoked": revoked})),
                Err(_) => json_resp(StatusCode::BAD_REQUEST, json!({"ok": false, "error": "Widerruf fehlgeschlagen."})),
            }
        }
        "flag_set" => {
            if user.role != "admin" {
                return json_resp(StatusCode::FORBIDDEN, json!({"ok": false, "error": "Admin-Berechtigung erforderlich."}));
            }
            let name = payload.get("name").and_then(|v| v.as_str()).unwrap_or("");
            let enabled = payload.get("enabled").and_then(|v| v.as_bool()).unwrap_or(false);
            match state.core.flag_set(name, enabled) {
                Ok(()) => json_resp(StatusCode::OK, json!({"ok": true})),
                Err(_) => json_resp(StatusCode::BAD_REQUEST, json!({"ok": false, "error": "Flag konnte nicht gesetzt werden."})),
            }
        }
        "cache_flush" => {
            if user.role != "admin" {
                return json_resp(StatusCode::FORBIDDEN, json!({"ok": false, "error": "Admin-Berechtigung erforderlich."}));
            }
            let prefix = payload.get("prefix").and_then(|v| v.as_str()).unwrap_or("");
            match state.db.cache_flush(prefix) {
                Ok(removed) => json_resp(StatusCode::OK, json!({"ok": true, "removed": removed})),
                Err(_) => json_resp(StatusCode::INTERNAL_SERVER_ERROR, json!({"ok": false, "error": "Cache-Flush fehlgeschlagen."})),
            }
        }
        "jobs_retry" => {
            if user.role != "admin" {
                return json_resp(StatusCode::FORBIDDEN, json!({"ok": false, "error": "Admin-Berechtigung erforderlich."}));
            }
            let queue = payload.get("queue").and_then(|v| v.as_str());
            match state.jobs.retry_failed(queue) {
                Ok(retried) => json_resp(StatusCode::OK, json!({"ok": true, "retried": retried})),
                Err(_) => json_resp(StatusCode::INTERNAL_SERVER_ERROR, json!({"ok": false, "error": "Retry fehlgeschlagen."})),
            }
        }
        _ => json_resp(StatusCode::NOT_FOUND, json!({"ok": false, "error": "Unbekannte Engine-Aktion."})),
    }
}

// ============================================================================
// Zustandsloser Bridge-Runner (für Shared Hosting / PHP-Bridge / CGI)
// ============================================================================

#[derive(Debug, Deserialize)]
pub struct BridgeRequest {
    pub method: String,
    pub uri: String,
    #[serde(default)]
    pub headers: HashMap<String, String>,
    #[serde(default)]
    pub body: String,
}

#[derive(Debug, Serialize, Deserialize)]
pub struct BridgeResponse {
    pub status: u16,
    pub headers: HashMap<String, String>,
    pub body: String,
}

pub async fn dispatch_bridge_request(router: Router, req: BridgeRequest) -> BridgeResponse {
    let method = req.method.parse::<Method>().unwrap_or(Method::GET);
    let mut builder = Request::builder().method(method).uri(&req.uri);
    for (k, v) in &req.headers {
        builder = builder.header(k.as_str(), v.as_str());
    }
    let Ok(http_req) = builder.body(Body::from(req.body)) else {
        return BridgeResponse {
            status: 400,
            headers: HashMap::from([("content-type".into(), "application/json; charset=utf-8".into())]),
            body: r#"{"ok":false,"error":"Ungültige Bridge-Anfrage."}"#.into(),
        };
    };
    let resp = match router.oneshot(http_req).await {
        Ok(r) => r,
        Err(never) => match never {},
    };
    let status = resp.status().as_u16();
    let mut out_headers = HashMap::new();
    for (k, v) in resp.headers() {
        if let Ok(s) = v.to_str() {
            out_headers.insert(k.as_str().to_string(), s.to_string());
        }
    }
    let bytes = to_bytes(resp.into_body(), 8 * 1024 * 1024).await.unwrap_or_default();
    BridgeResponse {
        status,
        headers: out_headers,
        body: String::from_utf8_lossy(&bytes).to_string(),
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use warp_crypto::MasterKey;

    #[tokio::test]
    async fn v1_login_cookie_session_redirects_and_legacy_api() {
        let dir = tempfile::tempdir().unwrap();
        let db = WarpDb::open(dir.path().join("http.sqlite"), MasterKey::generate()).unwrap();
        let state = HttpState::new(db, dir.path(), dir.path().join("uploads"));

        state
            .auth
            .create_user("Admin", "admin@warp.test", "SuperSecret!1", "admin")
            .unwrap();

        let router = build_router(state, None);

        // 1. Login -> erhält Session-Cookie + CSRF
        let login_resp = router
            .clone()
            .oneshot(
                Request::builder()
                    .method(Method::POST)
                    .uri("/api/v1/auth/login")
                    .header(header::CONTENT_TYPE, "application/json")
                    .body(Body::from(
                        json!({"email": "admin@warp.test", "password": "SuperSecret!1"}).to_string(),
                    ))
                    .unwrap(),
            )
            .await
            .unwrap();
        assert_eq!(login_resp.status(), StatusCode::OK);
        let set_cookie = login_resp
            .headers()
            .get(header::SET_COOKIE)
            .unwrap()
            .to_str()
            .unwrap()
            .split(';')
            .next()
            .unwrap()
            .to_string();
        let login_val: Value =
            serde_json::from_slice(&to_bytes(login_resp.into_body(), 1024 * 1024).await.unwrap())
                .unwrap();
        let csrf = login_val["csrf"].as_str().unwrap().to_string();

        // 2. Redirect speichern & per /r/<slug> auflösen (301)
        let save_redir = router
            .clone()
            .oneshot(
                Request::builder()
                    .method(Method::POST)
                    .uri("/api/v1/redirects")
                    .header(header::CONTENT_TYPE, "application/json")
                    .header(header::COOKIE, &set_cookie)
                    .body(Body::from(
                        json!({"slug": "docs", "target": "https://gametstudios.media/de/ueber-uns", "status_code": 301}).to_string(),
                    ))
                    .unwrap(),
            )
            .await
            .unwrap();
        assert_eq!(save_redir.status(), StatusCode::OK);

        let hit_redir = router
            .clone()
            .oneshot(Request::builder().uri("/r/docs").body(Body::empty()).unwrap())
            .await
            .unwrap();
        assert_eq!(hit_redir.status(), StatusCode::MOVED_PERMANENTLY);
        assert_eq!(
            hit_redir.headers().get(header::LOCATION).unwrap(),
            "https://gametstudios.media/de/ueber-uns"
        );

        // 3. Legacy /api/app.php store_put mit Cookie + CSRF
        let put_resp = router
            .clone()
            .oneshot(
                Request::builder()
                    .method(Method::POST)
                    .uri("/api/app.php")
                    .header(header::CONTENT_TYPE, "application/json")
                    .header(header::COOKIE, &set_cookie)
                    .header("x-csrf-token", &csrf)
                    .body(Body::from(
                        json!({"action": "store_put", "ns": "demo", "key": "k1", "data": {"v": 42}}).to_string(),
                    ))
                    .unwrap(),
            )
            .await
            .unwrap();
        assert_eq!(put_resp.status(), StatusCode::OK);

        // 4. Legacy /api/submit.php (Formular + Honeypot + Robots + Security-Sperren)
        let sub_ok = router
            .clone()
            .oneshot(
                Request::builder()
                    .method(Method::POST)
                    .uri("/api/submit.php")
                    .header(header::CONTENT_TYPE, "application/x-www-form-urlencoded")
                    .body(Body::from("_form=contact&name=Max&email=max%40example.de&subject=Hallo"))
                    .unwrap(),
            )
            .await
            .unwrap();
        assert_eq!(sub_ok.status(), StatusCode::OK);

        // Security-Sperre: /storage/ und Dotfiles müssen 403 liefern
        let forbidden = router
            .clone()
            .oneshot(Request::builder().uri("/storage/.ht_vault.sqlite").body(Body::empty()).unwrap())
            .await
            .unwrap();
        assert_eq!(forbidden.status(), StatusCode::FORBIDDEN);

        // Legacy-Redirect /cmss -> /nordik (301)
        let cmss_redir = router
            .clone()
            .oneshot(Request::builder().uri("/cmss").body(Body::empty()).unwrap())
            .await
            .unwrap();
        assert_eq!(cmss_redir.status(), StatusCode::MOVED_PERMANENTLY);
        assert_eq!(cmss_redir.headers().get(header::LOCATION).unwrap(), "/nordik");
    }
}
