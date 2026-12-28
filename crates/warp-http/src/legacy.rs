//! Legacy-Formular-, OIDC-, Clean-URL-, Robots- & Security-Handler für `warp-http`.

use crate::{json_resp, HttpState, SESSION_COOKIE_NAME};
use axum::{
    body::Body,
    extract::{Query, State},
    http::{header, HeaderMap, HeaderValue, StatusCode, Uri},
    response::{IntoResponse, Response},
};
use serde::Deserialize;
use serde_json::{json, Value};
use std::collections::HashMap;
use std::path::{Component, Path, PathBuf};
use warp_auth::oidc::{self, OidcConfig};
use warp_core::WarpEvent;

#[derive(Debug, Deserialize)]
pub struct SubmitQuery {
    pub action: Option<String>,
}

pub async fn legacy_submit_get(
    State(state): State<HttpState>,
    Query(q): Query<SubmitQuery>,
) -> Response {
    if q.action.as_deref() == Some("config") {
        let site_key = state.db.get_setting("turnstile_site_key").ok().flatten().unwrap_or_default();
        let secret_key = state.db.get_setting("turnstile_secret_key").ok().flatten().unwrap_or_default();
        return json_resp(
            StatusCode::OK,
            json!({
                "ok": true,
                "turnstileSiteKey": if !site_key.is_empty() && !secret_key.is_empty() { site_key } else { String::new() },
            }),
        );
    }
    json_resp(StatusCode::METHOD_NOT_ALLOWED, json!({"ok": false, "error": "method_not_allowed"}))
}

pub async fn legacy_submit_post(
    State(state): State<HttpState>,
    headers: HeaderMap,
    raw_body: String,
) -> Response {
    let content_type = headers
        .get(header::CONTENT_TYPE)
        .and_then(|v| v.to_str().ok())
        .unwrap_or("")
        .to_lowercase();

    let mut fields: HashMap<String, String> = if content_type.contains("application/json") {
        serde_json::from_str::<HashMap<String, Value>>(&raw_body)
            .unwrap_or_default()
            .into_iter()
            .map(|(k, v)| {
                let s = match v {
                    Value::String(st) => st,
                    other => other.to_string(),
                };
                (k, s.trim().to_string())
            })
            .collect()
    } else {
        parse_form_urlencoded(&raw_body)
    };

    // Honeypot: stiller Erfolg für Bots ohne Speicherung
    if fields.get("_hp").map(|s| !s.is_empty()).unwrap_or(false) {
        return json_resp(StatusCode::OK, json!({"ok": true}));
    }

    // Rate-Limit für Formular-Einsendungen (Audit M6: max. 10 / 15 Min. pro IP)
    let client_ip = if std::env::var("WARP_TRUST_PROXY").as_deref() == Ok("1") {
        headers
            .get("x-forwarded-for")
            .and_then(|v| v.to_str().ok())
            .and_then(|s| s.split(',').next())
            .map(str::trim)
            .unwrap_or("127.0.0.1")
    } else {
        "127.0.0.1"
    };
    if !state
        .auth
        .check_rate_limit("submit", client_ip, 10, 900)
        .unwrap_or(true)
    {
        return json_resp(
            StatusCode::TOO_MANY_REQUESTS,
            json!({"ok": false, "error": "rate_limited"}),
        );
    }

    let form_key = match fields.remove("_form").as_deref() {
        Some("careers") => "careers".to_string(),
        _ => "contact".to_string(),
    };
    fields.remove("_hp");
    let consent_val = fields.remove("consent").unwrap_or_default();
    fields.insert("_consent_recorded".into(), if consent_val.is_empty() { "false".into() } else { "true".into() });

    let name = fields.get("name").cloned().unwrap_or_default();
    let email = fields.get("email").cloned().unwrap_or_default();
    if name.is_empty() || email.is_empty() || !is_valid_email(&email) {
        return json_resp(
            StatusCode::UNPROCESSABLE_ENTITY,
            json!({"ok": false, "error": "invalid_or_missing_fields"}),
        );
    }
    // Feldlängen-Limit gegen Speicher-/Log-Missbrauch (Audit M6)
    if name.len() > 200 || email.len() > 254 || fields.values().any(|v| v.len() > 5000) {
        return json_resp(
            StatusCode::PAYLOAD_TOO_LARGE,
            json!({"ok": false, "error": "field_too_long"}),
        );
    }

    // Optional Cloudflare Turnstile-Prüfung (nur wenn konfiguriert)
    let ts_site = state.db.get_setting("turnstile_site_key").ok().flatten().unwrap_or_default();
    let ts_secret = state.db.get_setting("turnstile_secret_key").ok().flatten().unwrap_or_default();
    if !ts_site.is_empty() && !ts_secret.is_empty() {
        let token = fields.get("cf-turnstile-response").cloned().unwrap_or_default();
        if token.is_empty() {
            return json_resp(StatusCode::FORBIDDEN, json!({"ok": false, "error": "captcha_failed"}));
        }
        let ok = verify_turnstile(&state.http, &ts_secret, &token).await;
        if !ok {
            return json_resp(StatusCode::FORBIDDEN, json!({"ok": false, "error": "captcha_failed"}));
        }
    }

    let subject = fields
        .get("subject")
        .or_else(|| fields.get("project"))
        .cloned();
    let data_json = serde_json::to_string(&fields).unwrap_or_else(|_| "{}".into());
    let now = chrono::Utc::now().to_rfc3339();

    let insert_res = state.db.conn().and_then(|conn| {
        conn.execute(
            "INSERT INTO submissions (form_key, name, email, subject, data_json, created_at)
             VALUES (?1, ?2, ?3, ?4, ?5, ?6)",
            rusqlite::params![form_key, name, email, subject, data_json, now],
        )
        .map_err(warp_db::DbError::Sqlite)
    });

    if insert_res.is_err() {
        return json_resp(
            StatusCode::INTERNAL_SERVER_ERROR,
            json!({"ok": false, "error": "storage_failed"}),
        );
    }

    // Event an SSE-Stream & konfigurierte Webhooks (best-effort im Hintergrund)
    let event = WarpEvent::new(
        "submission.created",
        format!("Neue Einsendung ({form_key})"),
        subject.unwrap_or_else(|| format!("Von {name}")),
        json!({"form_key": form_key, "name": name}),
    );
    let _ = state.events_tx.send(event.clone());
    let jobs = state.jobs.clone();
    tokio::spawn(async move {
        let _ = jobs.emit_webhooks(&event).await;
    });

    json_resp(StatusCode::OK, json!({"ok": true}))
}

async fn verify_turnstile(http: &reqwest::Client, secret: &str, token: &str) -> bool {
    let Ok(resp) = http
        .post("https://challenges.cloudflare.com/turnstile/v0/siteverify")
        .form(&[("secret", secret), ("response", token)])
        .send()
        .await
    else {
        return false;
    };
    let Ok(val) = resp.json::<Value>().await else {
        return false;
    };
    val.get("success").and_then(|v| v.as_bool()).unwrap_or(false)
}

#[derive(Debug, Deserialize)]
pub struct OidcQuery {
    pub action: Option<String>,
    pub code: Option<String>,
    pub state: Option<String>,
}

pub async fn legacy_oidc_get(
    State(state): State<HttpState>,
    headers: HeaderMap,
    Query(q): Query<OidcQuery>,
) -> Response {
    let cfg = OidcConfig::from_db(&state.db);
    if !cfg.is_ready() {
        return json_resp(
            StatusCode::SERVICE_UNAVAILABLE,
            json!({"ok": false, "error": "OIDC ist nicht konfiguriert."}),
        );
    }

    // Fix H5 (Host-Header-Spoofing): Bevorzuge konfigurierte `site_url` aus dem Vault!
    let configured_site = state
        .db
        .get_setting("site_url")
        .ok()
        .flatten()
        .unwrap_or_default();
    let base_url = if configured_site.starts_with("https://") || configured_site.starts_with("http://") {
        configured_site.trim_end_matches('/').to_string()
    } else {
        let host = headers
            .get(header::HOST)
            .and_then(|v| v.to_str().ok())
            .filter(|h| h.chars().all(|c| c.is_ascii_alphanumeric() || matches!(c, '.' | '-' | ':')))
            .unwrap_or("localhost");
        format!("https://{host}")
    };
    let redirect_uri = format!("{base_url}/api/oidc.php?action=callback");

    match q.action.as_deref().unwrap_or("login") {
        "login" => match oidc::build_authorization_url(&cfg, &redirect_uri, &state.db, &state.http).await {
            Ok(url) => {
                let mut resp = Response::new(Body::empty());
                *resp.status_mut() = StatusCode::FOUND;
                if let Ok(loc) = HeaderValue::from_str(&url) {
                    resp.headers_mut().insert(header::LOCATION, loc);
                }
                resp
            }
            Err(e) => json_resp(StatusCode::BAD_GATEWAY, json!({"ok": false, "error": e.to_string()})),
        },
        "callback" => {
            let code = q.code.as_deref().unwrap_or("");
            let st = q.state.as_deref().unwrap_or("");
            if code.is_empty() || st.is_empty() {
                return json_resp(StatusCode::BAD_REQUEST, json!({"ok": false, "error": "Ungültiger OIDC-Callback."}));
            }
            match oidc::handle_callback(&cfg, code, st, &state.db, &state.http).await {
                Ok(oidc_user) => {
                    let Ok(user) = state.auth.provision_oidc_user(
                        &oidc_user.name,
                        &oidc_user.email,
                        &oidc_user.role,
                    ) else {
                        return json_resp(
                            StatusCode::INTERNAL_SERVER_ERROR,
                            json!({"ok": false, "error": "OIDC-Benutzer konnte nicht provisioniert werden."}),
                        );
                    };
                    let ip = headers
                        .get("x-forwarded-for")
                        .and_then(|v| v.to_str().ok())
                        .unwrap_or("127.0.0.1");
                    let ua = headers
                        .get(header::USER_AGENT)
                        .and_then(|v| v.to_str().ok())
                        .unwrap_or("");
                    let Ok(sid) = state.auth.create_session(&user, ip, ua) else {
                        return json_resp(StatusCode::INTERNAL_SERVER_ERROR, json!({"ok": false, "error": "Session-Fehler."}));
                    };
                    let _ = state.jobs.log_audit(
                        &user.name,
                        &user.email,
                        &user.role,
                        "auth.oidc_login",
                        "Authentik SSO Anmeldung",
                    );
                    let mut resp = Response::new(Body::empty());
                    *resp.status_mut() = StatusCode::FOUND;
                    resp.headers_mut().insert(header::LOCATION, HeaderValue::from_static("/cms/"));
                    let secure = if crate::is_https_request(&headers) { "; Secure" } else { "" };
                    let cookie = format!("{SESSION_COOKIE_NAME}={sid}; Path=/; HttpOnly; SameSite=Lax{secure}");
                    if let Ok(val) = HeaderValue::from_str(&cookie) {
                        resp.headers_mut().insert(header::SET_COOKIE, val);
                    }
                    resp
                }
                Err(e) => json_resp(StatusCode::FORBIDDEN, json!({"ok": false, "error": e.to_string()})),
            }
        }
        _ => json_resp(StatusCode::NOT_FOUND, json!({"ok": false, "error": "Unbekannte OIDC-Aktion."})),
    }
}

pub async fn handle_robots_txt(State(state): State<HttpState>) -> Response {
    let site_url = state
        .db
        .get_setting("site_url")
        .ok()
        .flatten()
        .unwrap_or_default();
    let mut body = String::from(
        "User-agent: *\nAllow: /\nDisallow: /admin/\nDisallow: /cms/\nDisallow: /api/\nDisallow: /storage/\nDisallow: /includes/\nDisallow: /tools/\n",
    );
    if !site_url.is_empty() {
        body.push_str(&format!("\nSitemap: {}/sitemap.xml\n", site_url.trim_end_matches('/')));
    }
    (
        StatusCode::OK,
        [(header::CONTENT_TYPE, "text/plain; charset=utf-8")],
        body,
    )
        .into_response()
}

/// Prüft, ob ein URL-Pfad auf geschützte Systemordner, Dotfiles oder sensible Erweiterungen zeigt.
pub fn is_forbidden_path(path: &str) -> bool {
    let lower = path.to_lowercase();
    for forbidden in [
        "/admin",
        "/storage",
        "/includes",
        "/tools",
        "/control",
        "/warp-engine",
        "/warp-poc",
        "/nordik-cms",
    ] {
        if lower == forbidden || lower.starts_with(&format!("{forbidden}/")) {
            return true;
        }
    }
    for seg in path.split('/') {
        if seg.starts_with('.') && seg != ".well-known" && !seg.is_empty() {
            return true;
        }
    }
    for ext in [
        ".php", ".phtml", ".db", ".sqlite", ".sqlite3", ".wal", ".shm", ".py", ".sh", ".sql",
        ".env", ".log", ".pem", ".key", ".bak", ".old", ".toml", ".rs",
    ] {
        if lower.ends_with(ext) {
            return true;
        }
    }
    false
}

/// Liefert statische Dateien inkl. `.htaccess`-kompatibler Clean-URLs, 301-Redirects & Sicherheits-Sperren aus.
pub async fn serve_static_clean_urls(
    State(state): State<HttpState>,
    uri: Uri,
) -> Response {
    let path = uri.path();

    // 1. Sicherheits-Sperre (403 Forbidden)
    if is_forbidden_path(path) {
        return (StatusCode::FORBIDDEN, "403 Forbidden").into_response();
    }

    // 2. Legacy-Redirect /cmss -> /nordik (301)
    let lower = path.to_lowercase();
    if lower == "/cmss" || lower == "/cmss/" || lower == "/cmss.html" {
        return redirect_resp("/nordik", StatusCode::MOVED_PERMANENTLY);
    }

    // 3. .html -> Clean-URL Redirect (301), ausgenommen /index.html
    if lower.ends_with(".html") && lower != "/index.html" {
        let clean = &path[..path.len() - 5];
        let dest = if let Some(q) = uri.query() {
            format!("{clean}?{q}")
        } else {
            clean.to_string()
        };
        return redirect_resp(&dest, StatusCode::MOVED_PERMANENTLY);
    }

    let Some(root) = state.static_root.as_deref() else {
        return (StatusCode::NOT_FOUND, "404 Not Found").into_response();
    };

    // Pfad sicher auflösen (Schutz vor Path Traversal)
    let rel = sanitize_rel_path(path);
    let candidate = root.join(&rel);

    // Automatisches /favicon.ico-Fallback aus data/site.json -> brand.favicon (oder /assets/icons/favicon.png)
    if lower == "/favicon.ico" && !candidate.is_file() {
        let configured = std::fs::read_to_string(root.join("data/site.json"))
            .ok()
            .and_then(|s| serde_json::from_str::<Value>(&s).ok())
            .and_then(|v| {
                v.get("brand")
                    .and_then(|b| b.get("favicon"))
                    .and_then(|f| f.as_str())
                    .map(String::from)
            })
            .unwrap_or_else(|| "/assets/icons/favicon.png".into());
        let fav_path = root.join(sanitize_rel_path(&configured));
        if fav_path.is_file() {
            return serve_file_bytes(&fav_path);
        }
        let fallback_fav = root.join("assets/icons/favicon.png");
        if fallback_fav.is_file() {
            return serve_file_bytes(&fallback_fav);
        }
    }

    // Exakte Datei
    if !rel.as_os_str().is_empty() && candidate.is_file() {
        return serve_file_bytes(&candidate);
    }
    // Verzeichnis -> index.html
    if candidate.is_dir() {
        let idx = candidate.join("index.html");
        if idx.is_file() {
            record_anonymous_pageview(&state, path);
            return serve_file_bytes(&idx);
        }
    }
    // Clean URL -> <path>.html
    if !rel.as_os_str().is_empty() {
        let trimmed = path.trim_end_matches('/');
        let html_rel = sanitize_rel_path(&format!("{trimmed}.html"));
        let html_path = root.join(html_rel);
        if html_path.is_file() {
            record_anonymous_pageview(&state, trimmed);
            return serve_file_bytes(&html_path);
        }
    }

    // Redirect-Engine-Fallback
    let slug = path.trim_matches('/');
    if let Ok(Some(redir)) = state.core.resolve_redirect(slug) {
        let code = StatusCode::from_u16(redir.status_code).unwrap_or(StatusCode::FOUND);
        return redirect_resp(&redir.target, code);
    }

    // 404-Hit leichtgewichtig tracken (kompatibel zu warp_404_hits)
    let _ = state.db.store_put(
        "warp_404_hits",
        &format!("hit_{}", warp_crypto::sha256_hex(path.as_bytes()).chars().take(16).collect::<String>()),
        &json!({"path": path, "at": chrono::Utc::now().to_rfc3339()}),
        None,
    );

    // Lokalisierte 404-Seite ausliefern, falls vorhanden
    let not_found_page = if path.starts_with("/en/") {
        root.join("en/404.html")
    } else {
        root.join("de/404.html")
    };
    if not_found_page.is_file() {
        if let Ok(bytes) = std::fs::read(&not_found_page) {
            return (
                StatusCode::NOT_FOUND,
                [(header::CONTENT_TYPE, "text/html; charset=utf-8")],
                bytes,
            )
                .into_response();
        }
    }

    (StatusCode::NOT_FOUND, "404 Not Found").into_response()
}

/// Zählt HTML-Seitenaufrufe vollständig anonym (ohne IP, ohne Cookies, ohne User-Agent — 100 % DSGVO-konform).
fn record_anonymous_pageview(state: &HttpState, path: &str) {
    if path.starts_with("/cms") || path.starts_with("/api") || path.starts_with("/assets") {
        return;
    }
    let norm = if path.is_empty() { "/" } else { path };
    let day = chrono::Utc::now().format("%Y-%m-%d").to_string();
    let key = format!(
        "{day}_{}",
        warp_crypto::sha256_hex(norm.as_bytes()).chars().take(12).collect::<String>()
    );
    let prev = state
        .db
        .store_get("warp_analytics", &key)
        .ok()
        .flatten()
        .and_then(|r| r.data.get("views").and_then(|v| v.as_u64()))
        .unwrap_or(0);
    let _ = state.db.store_put(
        "warp_analytics",
        &key,
        &json!({"day": day, "path": norm, "views": prev + 1}),
        None,
    );
}

fn redirect_resp(location: &str, status: StatusCode) -> Response {
    let mut resp = Response::new(Body::empty());
    *resp.status_mut() = status;
    if let Ok(loc) = HeaderValue::from_str(location) {
        resp.headers_mut().insert(header::LOCATION, loc);
    }
    resp
}

fn sanitize_rel_path(url_path: &str) -> PathBuf {
    let mut out = PathBuf::new();
    for comp in Path::new(url_path).components() {
        if let Component::Normal(seg) = comp {
            out.push(seg);
        }
    }
    out
}

fn serve_file_bytes(path: &Path) -> Response {
    let Ok(bytes) = std::fs::read(path) else {
        return (StatusCode::NOT_FOUND, "404 Not Found").into_response();
    };
    let mime = match path.extension().and_then(|e| e.to_str()).unwrap_or("").to_lowercase().as_str() {
        "html" | "htm" => "text/html; charset=utf-8",
        "css" => "text/css; charset=utf-8",
        "js" | "mjs" => "application/javascript; charset=utf-8",
        "json" => "application/json; charset=utf-8",
        "svg" => "image/svg+xml",
        "png" => "image/png",
        "jpg" | "jpeg" => "image/jpeg",
        "webp" => "image/webp",
        "gif" => "image/gif",
        "ico" => "image/x-icon",
        "woff2" => "font/woff2",
        "ttf" => "font/ttf",
        "xml" => "application/xml; charset=utf-8",
        "txt" | "md" => "text/plain; charset=utf-8",
        "zip" => "application/zip",
        _ => "application/octet-stream",
    };
    (
        StatusCode::OK,
        [
            (header::CONTENT_TYPE, mime),
            (header::X_CONTENT_TYPE_OPTIONS, "nosniff"),
        ],
        bytes,
    )
        .into_response()
}

fn is_valid_email(s: &str) -> bool {
    let trimmed = s.trim();
    if trimmed.len() < 5 || trimmed.len() > 254 || trimmed.contains(char::is_whitespace) {
        return false;
    }
    let Some((local, domain)) = trimmed.split_once('@') else {
        return false;
    };
    !local.is_empty() && domain.contains('.') && !domain.starts_with('.') && !domain.ends_with('.')
}

fn parse_form_urlencoded(body: &str) -> HashMap<String, String> {
    let mut map = HashMap::new();
    for pair in body.split('&') {
        if pair.is_empty() {
            continue;
        }
        let (k, v) = pair.split_once('=').unwrap_or((pair, ""));
        map.insert(pct_decode(k), pct_decode(v).trim().to_string());
    }
    map
}

fn pct_decode(s: &str) -> String {
    let bytes = s.as_bytes();
    let mut out = Vec::with_capacity(bytes.len());
    let mut i = 0;
    while i < bytes.len() {
        match bytes[i] {
            b'+' => {
                out.push(b' ');
                i += 1;
            }
            b'%' if i + 2 < bytes.len() => {
                if let Ok(hex_str) = std::str::from_utf8(&bytes[i + 1..i + 3]) {
                    if let Ok(val) = u8::from_str_radix(hex_str, 16) {
                        out.push(val);
                        i += 3;
                        continue;
                    }
                }
                out.push(b'%');
                i += 1;
            }
            b => {
                out.push(b);
                i += 1;
            }
        }
    }
    String::from_utf8_lossy(&out).to_string()
}
