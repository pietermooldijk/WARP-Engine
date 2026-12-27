//! Vollständiger OpenID Connect (OIDC) / Authentik SSO-Flow mit PKCE (S256).
//!
//! Kompatibel zur bestehenden `includes/oidc.php`-Konfiguration in SQLite `settings`.

use crate::{AuthService, AuthUser};
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use thiserror::Error;
use warp_db::WarpDb;

#[derive(Debug, Error)]
pub enum OidcError {
    #[error("OIDC ist nicht aktiviert oder unvollständig konfiguriert")]
    NotConfigured,
    #[error("OIDC-Discovery fehlgeschlagen: {0}")]
    Discovery(String),
    #[error("Ungültiger oder abgelaufener OIDC-State")]
    InvalidState,
    #[error("Token-Austausch fehlgeschlagen: {0}")]
    TokenExchange(String),
    #[error("Benutzer gehört keiner autorisierten Gruppe an")]
    UnauthorizedGroup,
}

#[derive(Debug, Clone)]
pub struct OidcConfig {
    pub enabled: bool,
    pub issuer: String,
    pub client_id: String,
    pub client_secret: String,
    pub admin_group: String,
    pub editor_group: String,
    pub allow_local_fallback: bool,
}

impl OidcConfig {
    pub fn from_db(db: &WarpDb) -> Self {
        let enabled = db.get_setting("oidc_enabled").ok().flatten().as_deref() == Some("1");
        let issuer = db
            .get_setting("oidc_issuer")
            .ok()
            .flatten()
            .unwrap_or_default()
            .trim_end_matches('/')
            .to_string();
        let client_id = db.get_setting("oidc_client_id").ok().flatten().unwrap_or_default();
        let client_secret = db
            .get_setting("oidc_client_secret")
            .ok()
            .flatten()
            .unwrap_or_default();
        let mut admin_group = db.get_setting("oidc_admin_group").ok().flatten().unwrap_or_default();
        if admin_group.is_empty() {
            admin_group = db
                .get_setting("oidc_allowed_group")
                .ok()
                .flatten()
                .unwrap_or_default();
        }
        let editor_group = db
            .get_setting("oidc_editor_group")
            .ok()
            .flatten()
            .unwrap_or_default();
        let allow_local_fallback =
            db.get_setting("oidc_allow_local_fallback").ok().flatten().as_deref() == Some("1");

        Self {
            enabled,
            issuer,
            client_id,
            client_secret,
            admin_group,
            editor_group,
            allow_local_fallback,
        }
    }

    pub fn is_ready(&self) -> bool {
        self.enabled
            && !self.issuer.is_empty()
            && !self.client_id.is_empty()
            && !self.client_secret.is_empty()
    }
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct OidcDiscoveryDoc {
    pub authorization_endpoint: String,
    pub token_endpoint: String,
    #[serde(default)]
    pub userinfo_endpoint: Option<String>,
    #[serde(default)]
    pub end_session_endpoint: Option<String>,
}

pub async fn discover(
    cfg: &OidcConfig,
    db: &WarpDb,
    http: &reqwest::Client,
) -> Result<OidcDiscoveryDoc, OidcError> {
    if !cfg.is_ready() {
        return Err(OidcError::NotConfigured);
    }
    let discovery_url = if cfg.issuer.ends_with("/.well-known/openid-configuration") {
        cfg.issuer.clone()
    } else {
        format!("{}/.well-known/openid-configuration", cfg.issuer)
    };
    let cache_key = format!("oidc_disc:{}", cfg.issuer);
    if let Ok(Some(cached)) = db.cache_get(&cache_key) {
        if let Ok(doc) = serde_json::from_value::<OidcDiscoveryDoc>(cached) {
            return Ok(doc);
        }
    }

    let resp = http
        .get(&discovery_url)
        .send()
        .await
        .map_err(|e| OidcError::Discovery(e.to_string()))?;
    if !resp.status().is_success() {
        return Err(OidcError::Discovery(format!("HTTP {}", resp.status())));
    }
    let doc: OidcDiscoveryDoc = resp
        .json()
        .await
        .map_err(|e| OidcError::Discovery(e.to_string()))?;

    if let Ok(val) = serde_json::to_value(&doc) {
        let _ = db.cache_set(&cache_key, &val, 300);
    }
    Ok(doc)
}

/// Erzeugt eine PKCE-gesicherte OIDC-Authorization-URL und speichert State + Verifier für 10 Min. im Cache.
pub async fn build_authorization_url(
    cfg: &OidcConfig,
    redirect_uri: &str,
    db: &WarpDb,
    http: &reqwest::Client,
) -> Result<String, OidcError> {
    let doc = discover(cfg, db, http).await?;
    let pkce = AuthService::generate_oidc_pkce();

    let state_key = format!("oidc_state:{}", pkce.state);
    let _ = db.cache_set(
        &state_key,
        &json!({
            "code_verifier": pkce.code_verifier,
            "nonce": pkce.nonce,
            "redirect_uri": redirect_uri,
        }),
        600,
    );

    let sep = if doc.authorization_endpoint.contains('?') { "&" } else { "?" };
    let url = format!(
        "{}{}response_type=code&client_id={}&redirect_uri={}&scope=openid%20profile%20email%20groups&state={}&nonce={}&code_challenge={}&code_challenge_method=S256",
        doc.authorization_endpoint,
        sep,
        urlencoding_minimal(&cfg.client_id),
        urlencoding_minimal(redirect_uri),
        urlencoding_minimal(&pkce.state),
        urlencoding_minimal(&pkce.nonce),
        urlencoding_minimal(&pkce.code_challenge),
    );
    Ok(url)
}

/// Verarbeitet den OIDC-Callback, tauscht den Authorization-Code gegen Tokens ein und ordnet Gruppen auf Rollen zu.
pub async fn handle_callback(
    cfg: &OidcConfig,
    code: &str,
    state: &str,
    db: &WarpDb,
    http: &reqwest::Client,
) -> Result<AuthUser, OidcError> {
    let state_key = format!("oidc_state:{state}");
    let cached = db
        .cache_get(&state_key)
        .ok()
        .flatten()
        .ok_or(OidcError::InvalidState)?;
    let _ = db.cache_forget(&state_key);

    let code_verifier = cached
        .get("code_verifier")
        .and_then(|v| v.as_str())
        .ok_or(OidcError::InvalidState)?;
    let redirect_uri = cached
        .get("redirect_uri")
        .and_then(|v| v.as_str())
        .ok_or(OidcError::InvalidState)?;

    let doc = discover(cfg, db, http).await?;

    let token_resp = http
        .post(&doc.token_endpoint)
        .form(&[
            ("grant_type", "authorization_code"),
            ("code", code),
            ("redirect_uri", redirect_uri),
            ("client_id", cfg.client_id.as_str()),
            ("client_secret", cfg.client_secret.as_str()),
            ("code_verifier", code_verifier),
        ])
        .send()
        .await
        .map_err(|e| OidcError::TokenExchange(e.to_string()))?;

    if !token_resp.status().is_success() {
        return Err(OidcError::TokenExchange(format!("HTTP {}", token_resp.status())));
    }
    let token_json: Value = token_resp
        .json()
        .await
        .map_err(|e| OidcError::TokenExchange(e.to_string()))?;

    let access_token = token_json
        .get("access_token")
        .and_then(|v| v.as_str())
        .ok_or_else(|| OidcError::TokenExchange("access_token fehlt".into()))?;

    let userinfo_url = doc
        .userinfo_endpoint
        .as_deref()
        .ok_or_else(|| OidcError::TokenExchange("userinfo_endpoint fehlt".into()))?;

    let ui_resp = http
        .get(userinfo_url)
        .bearer_auth(access_token)
        .send()
        .await
        .map_err(|e| OidcError::TokenExchange(e.to_string()))?;

    if !ui_resp.status().is_success() {
        return Err(OidcError::TokenExchange(format!("Userinfo HTTP {}", ui_resp.status())));
    }
    let claims: Value = ui_resp
        .json()
        .await
        .map_err(|e| OidcError::TokenExchange(e.to_string()))?;

    let email = claims
        .get("email")
        .and_then(|v| v.as_str())
        .unwrap_or("")
        .trim()
        .to_lowercase();
    let name = claims
        .get("name")
        .or_else(|| claims.get("preferred_username"))
        .and_then(|v| v.as_str())
        .unwrap_or(&email)
        .to_string();

    let groups: Vec<String> = claims
        .get("groups")
        .and_then(|v| v.as_array())
        .map(|arr| {
            arr.iter()
                .filter_map(|x| x.as_str().map(String::from))
                .collect()
        })
        .unwrap_or_default();

    let role = resolve_role_from_groups(&groups, &cfg.admin_group, &cfg.editor_group)
        .ok_or(OidcError::UnauthorizedGroup)?;

    Ok(AuthUser {
        id: 0,
        name,
        email,
        role,
        auth_provider: "oidc".into(),
        token_id: None,
        token_scopes: None,
    })
}

/// Fail-Closed-Rollenzuordnung (Fix H3): Ohne explizit konfigurierte Admin- oder
/// Editor-Gruppe wird der SSO-Zugang strikt verweigert (niemals automatischer Admin!).
pub fn resolve_role_from_groups(
    groups: &[String],
    admin_group: &str,
    editor_group: &str,
) -> Option<String> {
    if admin_group.trim().is_empty() && editor_group.trim().is_empty() {
        return None;
    }
    if !admin_group.trim().is_empty() && groups.iter().any(|g| g.eq_ignore_ascii_case(admin_group.trim())) {
        return Some("admin".into());
    }
    if !editor_group.trim().is_empty() && groups.iter().any(|g| g.eq_ignore_ascii_case(editor_group.trim())) {
        return Some("editor".into());
    }
    None
}

fn urlencoding_minimal(s: &str) -> String {
    let mut out = String::with_capacity(s.len());
    for b in s.bytes() {
        if b.is_ascii_alphanumeric() || matches!(b, b'-' | b'_' | b'.' | b'~') {
            out.push(b as char);
        } else {
            out.push_str(&format!("%{b:02X}"));
        }
    }
    out
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn group_to_role_mapping_enforces_access_control() {
        let groups = vec!["gs-editors".to_string()];
        assert_eq!(
            resolve_role_from_groups(&groups, "gs-admins", "gs-editors"),
            Some("editor".into())
        );
        assert_eq!(
            resolve_role_from_groups(&groups, "gs-admins", "other"),
            None
        );
        assert_eq!(
            resolve_role_from_groups(&["GS-ADMINS".into()], "gs-admins", "gs-editors"),
            Some("admin".into())
        );
        // Fix H3: Ohne konfigurierte Gruppen muss der Zugang verweigert werden (Fail-Closed)
        assert_eq!(
            resolve_role_from_groups(&["anything".into()], "", ""),
            None
        );
    }
}
