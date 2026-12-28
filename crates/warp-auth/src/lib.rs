//! `warp-auth`: Identity & Access Management für die WARP Engine.
//!
//! - Lokale Benutzer (Argon2id + Legacy PHP `$2y$`-Verifikation mit automatischem Rehash)
//! - Datenbankgestützte Sessions (256-Bit Token, SHA-256-Hash in DB, Remote-Revoke, 24h-Idle)
//! - Rollenbasierte Zugriffskontrolle (RBAC) + granulare API-Token-Scopes (`gse_*`)
//! - RFC 6238 TOTP-2FA
//! - Passwort-Reset-Tokens (SHA-256-gehasht, zeitbegrenzt, Einmalverwendung)
//! - Brute-Force- & Bucket-Rate-Limiting
//! - OIDC / Authentik PKCE-Helper (S256)

pub mod oidc;

use base64::{engine::general_purpose::URL_SAFE_NO_PAD as B64_URL, Engine};
use rusqlite::{params, OptionalExtension};
use serde::{Deserialize, Serialize};
use sha2::{Digest, Sha256};
use thiserror::Error;
use warp_crypto::{
    decrypt_v2, encrypt_v2, hash_password, is_encrypted_v2, password_needs_rehash, random_b64url,
    random_hex, sha256_hex, totp_verify, verify_password,
};
use warp_db::{DbError, WarpDb};

#[derive(Debug, Error)]
pub enum AuthError {
    #[error("Datenbankfehler: {0}")]
    Db(#[from] DbError),
    #[error("SQLite-Fehler: {0}")]
    Sqlite(#[from] rusqlite::Error),
    #[error("Kryptografie-Fehler: {0}")]
    Crypto(#[from] warp_crypto::CryptoError),
    #[error("Ungültige Zugangsdaten")]
    InvalidCredentials,
    #[error("2FA-Code erforderlich oder ungültig")]
    TotpRequiredOrInvalid,
    #[error("Zu viele Versuche — bitte später erneut versuchen")]
    RateLimited,
    #[error("E-Mail-Adresse ist bereits vergeben")]
    EmailAlreadyExists,
    #[error("Ungültige Rolle")]
    InvalidRole,
    #[error("Ungültiger oder abgelaufener Reset-Token")]
    InvalidResetToken,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct AuthUser {
    pub id: i64,
    pub name: String,
    pub email: String,
    pub role: String,
    pub auth_provider: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub token_id: Option<i64>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub token_scopes: Option<Vec<String>>,
}

#[derive(Debug, Clone, Serialize)]
pub struct CreatedToken {
    pub id: i64,
    pub name: String,
    pub token: String,
    pub scopes: Vec<String>,
    pub expires_at: Option<String>,
}

#[derive(Debug, Clone, Serialize)]
pub struct TokenInfo {
    pub id: i64,
    pub name: String,
    pub scopes: Vec<String>,
    pub last_used_at: Option<String>,
    pub expires_at: Option<String>,
    pub created_at: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct SessionInfo {
    pub id: i64,
    pub user_id: i64,
    pub user_email: String,
    pub user_name: String,
    pub ip: String,
    pub user_agent: String,
    pub created_at: String,
    pub last_seen: String,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct OidcPkcePair {
    pub code_verifier: String,
    pub code_challenge: String,
    pub state: String,
    pub nonce: String,
}

#[derive(Clone)]
pub struct AuthService {
    db: WarpDb,
}

impl AuthService {
    pub fn new(db: WarpDb) -> Self {
        Self { db }
    }

    pub fn can_scope(user: &AuthUser, scope: &str) -> bool {
        if user.role == "admin" {
            match &user.token_scopes {
                None => true,
                Some(scopes) => scopes.iter().any(|s| s == "*" || s == scope),
            }
        } else {
            let defaults = ["content", "store", "upload"];
            match &user.token_scopes {
                None => defaults.contains(&scope),
                Some(scopes) => scopes.iter().any(|s| s == "*" || s == scope),
            }
        }
    }

    // ------------------------------------------------------------------------
    // Rate Limiting & Brute-Force-Schutz
    // ------------------------------------------------------------------------

    pub fn check_rate_limit(
        &self,
        bucket: &str,
        client_ip: &str,
        max_attempts: i64,
        window_seconds: i64,
    ) -> Result<bool, AuthError> {
        let now = chrono::Utc::now().timestamp();
        let cutoff = now - window_seconds.max(1);
        let safe_bucket: String = bucket
            .chars()
            .map(|c| {
                if c.is_ascii_alphanumeric() || matches!(c, '_' | '.' | '-') {
                    c
                } else {
                    '_'
                }
            })
            .collect();
        let key = format!("rl:{safe_bucket}:{client_ip}");

        let conn = self.db.conn()?;
        conn.execute(
            "DELETE FROM login_attempts WHERE ip = ?1 AND attempted_at < ?2",
            params![key, cutoff],
        )?;
        let count: i64 = conn.query_row(
            "SELECT COUNT(*) FROM login_attempts WHERE ip = ?1 AND attempted_at >= ?2",
            params![key, cutoff],
            |r| r.get(0),
        )?;
        if count >= max_attempts {
            return Ok(false);
        }
        conn.execute(
            "INSERT INTO login_attempts (ip, attempted_at) VALUES (?1, ?2)",
            params![key, now],
        )?;
        Ok(true)
    }

    // ------------------------------------------------------------------------
    // Benutzerverwaltung & Lokale Authentifizierung
    // ------------------------------------------------------------------------

    pub fn create_user(
        &self,
        name: &str,
        email: &str,
        password: &str,
        role: &str,
    ) -> Result<i64, AuthError> {
        if !matches!(role, "admin" | "editor") {
            return Err(AuthError::InvalidRole);
        }
        let clean_email = email.trim().to_lowercase();
        let hash = hash_password(password)?;
        let now = chrono::Utc::now().to_rfc3339();
        let conn = self.db.conn()?;
        let res = conn.execute(
            "INSERT INTO users (name, email, password_hash, role, created_at) VALUES (?1, ?2, ?3, ?4, ?5)",
            params![name.trim(), clean_email, hash, role, now],
        );
        match res {
            Ok(_) => Ok(conn.last_insert_rowid()),
            Err(rusqlite::Error::SqliteFailure(err, _))
                if err.extended_code == 2067 || err.extended_code == 1555 =>
            {
                Err(AuthError::EmailAlreadyExists)
            }
            Err(e) => Err(AuthError::Sqlite(e)),
        }
    }

    /// Authentifiziert per E-Mail + Passwort (+ optional TOTP) und migriert Legacy-`$2y$`-Hashes
    /// beim erfolgreichen Login automatisch auf Argon2id.
    pub fn authenticate_local(
        &self,
        email: &str,
        password: &str,
        totp_code: Option<&str>,
        client_ip: &str,
    ) -> Result<AuthUser, AuthError> {
        if !self.check_rate_limit("login", client_ip, 5, 900)? {
            return Err(AuthError::RateLimited);
        }

        let conn = self.db.conn()?;
        let row = conn
            .query_row(
                "SELECT id, name, email, password_hash, role, totp_secret, totp_enabled
                 FROM users WHERE LOWER(email) = LOWER(?1) LIMIT 1",
                params![email.trim()],
                |r| {
                    Ok((
                        r.get::<_, i64>(0)?,
                        r.get::<_, String>(1)?,
                        r.get::<_, String>(2)?,
                        r.get::<_, String>(3)?,
                        r.get::<_, String>(4)?,
                        r.get::<_, String>(5).unwrap_or_default(),
                        r.get::<_, i64>(6).unwrap_or(0),
                    ))
                },
            )
            .optional()?;

        let Some((id, name, user_email, pw_hash, role, totp_secret, totp_enabled)) = row else {
            return Err(AuthError::InvalidCredentials);
        };

        if !verify_password(password, &pw_hash) {
            return Err(AuthError::InvalidCredentials);
        }

        if totp_enabled != 0 && !totp_secret.is_empty() {
            let code = totp_code.unwrap_or("").trim();
            // TOTP-Secret transparent entschlüsseln (enc:v2:) oder Legacy-Klartext lesen
            let plain_secret = if is_encrypted_v2(&totp_secret) {
                let aad = format!("user_totp:{id}");
                decrypt_v2(&totp_secret, self.db.master_key(), &aad)
                    .map_err(|_| AuthError::TotpRequiredOrInvalid)?
            } else {
                totp_secret.clone()
            };
            if !totp_verify(&plain_secret, code, 1) {
                return Err(AuthError::TotpRequiredOrInvalid);
            }
            // TOTP Replay-Schutz (Audit Low 1): Code darf innerhalb von 60s nur 1x verwendet werden
            let replay_key = format!("totp_used:{id}:{}", sha256_hex(code.as_bytes()));
            if self.db.cache_get(&replay_key).ok().flatten().is_some() {
                return Err(AuthError::TotpRequiredOrInvalid);
            }
            let _ = self.db.cache_set(&replay_key, &serde_json::json!(true), 60);
        }

        // Transparentes Upgrade von PHP bcrypt ($2y$) auf Argon2id
        if password_needs_rehash(&pw_hash) {
            if let Ok(upgraded) = hash_password(password) {
                let _ = conn.execute(
                    "UPDATE users SET password_hash = ?1 WHERE id = ?2",
                    params![upgraded, id],
                );
            }
        }

        Ok(AuthUser {
            id,
            name,
            email: user_email,
            role: if role.is_empty() { "editor".into() } else { role },
            auth_provider: "local".into(),
            token_id: None,
            token_scopes: None,
        })
    }

    pub fn set_totp(&self, user_id: i64, secret: &str, enabled: bool) -> Result<(), AuthError> {
        // TOTP-Secret immer verschlüsselt (enc:v2:) mit User-AAD in SQLite speichern (Audit Low 1)
        let stored = if secret.trim().is_empty() {
            String::new()
        } else if is_encrypted_v2(secret) {
            secret.to_string()
        } else {
            let aad = format!("user_totp:{user_id}");
            encrypt_v2(secret.trim(), self.db.master_key(), &aad)?
        };
        let conn = self.db.conn()?;
        conn.execute(
            "UPDATE users SET totp_secret = ?1, totp_enabled = ?2 WHERE id = ?3",
            params![stored, if enabled { 1 } else { 0 }, user_id],
        )?;
        Ok(())
    }

    // ------------------------------------------------------------------------
    // Datenbankgestützte Sessions (kein PHP-Dateisystem)
    // ------------------------------------------------------------------------

    /// Provisioniert oder aktualisiert einen per OIDC/Authentik authentifizierten Benutzer
    /// in der lokalen `users`-Tabelle, damit `user_sessions JOIN users` und Rollen-Checks
    /// (inkl. Control Hub) zuverlässig funktionieren.
    pub fn provision_oidc_user(
        &self,
        name: &str,
        email: &str,
        role: &str,
    ) -> Result<AuthUser, AuthError> {
        if !matches!(role, "admin" | "editor") {
            return Err(AuthError::InvalidRole);
        }
        let clean_email = email.trim().to_lowercase();
        if clean_email.is_empty() {
            return Err(AuthError::InvalidCredentials);
        }
        let clean_name = if name.trim().is_empty() {
            clean_email.clone()
        } else {
            name.trim().to_string()
        };

        let conn = self.db.conn()?;
        let existing: Option<i64> = conn
            .query_row(
                "SELECT id FROM users WHERE LOWER(email) = LOWER(?1) LIMIT 1",
                params![clean_email],
                |r| r.get(0),
            )
            .optional()?;

        let id = if let Some(uid) = existing {
            conn.execute(
                "UPDATE users SET name = ?1, role = ?2 WHERE id = ?3",
                params![clean_name, role, uid],
            )?;
            uid
        } else {
            let random_pw = random_hex(32);
            let hash = hash_password(&random_pw)?;
            let now = chrono::Utc::now().to_rfc3339();
            conn.execute(
                "INSERT INTO users (name, email, password_hash, role, created_at) VALUES (?1, ?2, ?3, ?4, ?5)",
                params![clean_name, clean_email, hash, role, now],
            )?;
            conn.last_insert_rowid()
        };

        Ok(AuthUser {
            id,
            name: clean_name,
            email: clean_email,
            role: role.to_string(),
            auth_provider: "oidc".into(),
            token_id: None,
            token_scopes: None,
        })
    }

    pub fn create_session(
        &self,
        user: &AuthUser,
        ip: &str,
        user_agent: &str,
    ) -> Result<String, AuthError> {
        let raw_token = random_hex(32);
        let session_hash = sha256_hex(raw_token.as_bytes());
        let now = chrono::Utc::now().to_rfc3339();
        let ua: String = user_agent.chars().take(220).collect();

        let conn = self.db.conn()?;
        conn.execute(
            "INSERT INTO user_sessions (session_id, user_id, user_email, user_name, ip, user_agent, created_at, last_seen, revoked_at)
             VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?7, NULL)",
            params![session_hash, user.id, user.email, user.name, ip, ua, now],
        )?;
        Ok(raw_token)
    }

    pub fn verify_session(&self, raw_token: &str) -> Result<Option<AuthUser>, AuthError> {
        if raw_token.len() < 32 {
            return Ok(None);
        }
        let session_hash = sha256_hex(raw_token.as_bytes());
        let conn = self.db.conn()?;
        let row = conn
            .query_row(
                r#"
                SELECT s.id, s.last_seen, s.revoked_at, u.id, u.name, u.email, u.role
                FROM user_sessions s
                JOIN users u ON u.id = s.user_id
                WHERE s.session_id = ?1
                LIMIT 1
                "#,
                params![session_hash],
                |r| {
                    Ok((
                        r.get::<_, i64>(0)?,
                        r.get::<_, String>(1)?,
                        r.get::<_, Option<String>>(2)?,
                        r.get::<_, i64>(3)?,
                        r.get::<_, String>(4)?,
                        r.get::<_, String>(5)?,
                        r.get::<_, String>(6)?,
                    ))
                },
            )
            .optional()?;

        let Some((sid, last_seen, revoked_at, uid, name, email, role)) = row else {
            return Ok(None);
        };
        if revoked_at.is_some() {
            return Ok(None);
        }
        if let Ok(dt) = chrono::DateTime::parse_from_rfc3339(&last_seen) {
            if chrono::Utc::now().signed_duration_since(dt.with_timezone(&chrono::Utc))
                > chrono::Duration::hours(24)
            {
                let _ = conn.execute(
                    "UPDATE user_sessions SET revoked_at = ?1 WHERE id = ?2",
                    params![chrono::Utc::now().to_rfc3339(), sid],
                );
                return Ok(None);
            }
        }

        let _ = conn.execute(
            "UPDATE user_sessions SET last_seen = ?1 WHERE id = ?2",
            params![chrono::Utc::now().to_rfc3339(), sid],
        );

        Ok(Some(AuthUser {
            id: uid,
            name,
            email,
            role: if role.is_empty() { "editor".into() } else { role },
            auth_provider: "session".into(),
            token_id: None,
            token_scopes: None,
        }))
    }

    pub fn revoke_session_by_token(&self, raw_token: &str) -> Result<bool, AuthError> {
        let session_hash = sha256_hex(raw_token.as_bytes());
        let conn = self.db.conn()?;
        Ok(conn.execute(
            "UPDATE user_sessions SET revoked_at = ?1 WHERE session_id = ?2 AND revoked_at IS NULL",
            params![chrono::Utc::now().to_rfc3339(), session_hash],
        )? > 0)
    }

    pub fn list_active_sessions(&self, user_id: i64) -> Result<Vec<SessionInfo>, AuthError> {
        let conn = self.db.conn()?;
        let mut stmt = conn.prepare(
            "SELECT id, user_id, user_email, user_name, ip, user_agent, created_at, last_seen
             FROM user_sessions WHERE user_id = ?1 AND revoked_at IS NULL ORDER BY last_seen DESC",
        )?;
        let rows = stmt.query_map(params![user_id], |r| {
            Ok(SessionInfo {
                id: r.get(0)?,
                user_id: r.get(1)?,
                user_email: r.get(2)?,
                user_name: r.get(3)?,
                ip: r.get(4)?,
                user_agent: r.get(5)?,
                created_at: r.get(6)?,
                last_seen: r.get(7)?,
            })
        })?;
        Ok(rows.collect::<Result<Vec<_>, _>>()?)
    }

    // ------------------------------------------------------------------------
    // Bearer API-Tokens (`gse_*`)
    // ------------------------------------------------------------------------

    pub fn create_token(
        &self,
        user_id: i64,
        name: &str,
        scopes: Vec<String>,
        ttl_days: i64,
    ) -> Result<CreatedToken, AuthError> {
        let plain = format!("gse_{}", random_hex(24));
        let hash = sha256_hex(plain.as_bytes());
        let now = chrono::Utc::now();
        let expires_at = if ttl_days > 0 {
            Some((now + chrono::Duration::days(ttl_days)).to_rfc3339())
        } else {
            None
        };
        let label = if name.trim().is_empty() {
            "API Token".to_string()
        } else {
            name.trim().to_string()
        };
        let scopes_json = serde_json::to_string(&scopes).unwrap_or_else(|_| "[]".into());
        let conn = self.db.conn()?;
        conn.execute(
            "INSERT INTO api_tokens (user_id, name, token_hash, scopes_json, expires_at, created_at)
             VALUES (?1, ?2, ?3, ?4, ?5, ?6)",
            params![user_id, label, hash, scopes_json, expires_at, now.to_rfc3339()],
        )?;
        Ok(CreatedToken {
            id: conn.last_insert_rowid(),
            name: label,
            token: plain,
            scopes,
            expires_at,
        })
    }

    pub fn verify_token(&self, plain_token: &str) -> Result<Option<AuthUser>, AuthError> {
        let hash = sha256_hex(plain_token.trim().as_bytes());
        let conn = self.db.conn()?;
        let row = conn
            .query_row(
                r#"
                SELECT t.id, t.user_id, t.scopes_json, t.expires_at,
                       u.name, u.email, u.role
                FROM api_tokens t
                JOIN users u ON u.id = t.user_id
                WHERE t.token_hash = ?1
                LIMIT 1
                "#,
                params![hash],
                |r| {
                    Ok((
                        r.get::<_, i64>(0)?,
                        r.get::<_, i64>(1)?,
                        r.get::<_, String>(2)?,
                        r.get::<_, Option<String>>(3)?,
                        r.get::<_, String>(4)?,
                        r.get::<_, String>(5)?,
                        r.get::<_, String>(6)?,
                    ))
                },
            )
            .optional()?;

        let Some((tid, uid, scopes_json, expires_at, name, email, role)) = row else {
            return Ok(None);
        };
        if let Some(exp) = expires_at {
            if let Ok(dt) = chrono::DateTime::parse_from_rfc3339(&exp) {
                if dt < chrono::Utc::now() {
                    return Ok(None);
                }
            }
        }
        let _ = conn.execute(
            "UPDATE api_tokens SET last_used_at = ?1 WHERE id = ?2",
            params![chrono::Utc::now().to_rfc3339(), tid],
        );
        let scopes: Vec<String> = serde_json::from_str(&scopes_json).unwrap_or_else(|_| vec!["*".into()]);
        Ok(Some(AuthUser {
            id: uid,
            name,
            email,
            role: if role.is_empty() { "editor".into() } else { role },
            auth_provider: "token".into(),
            token_id: Some(tid),
            token_scopes: Some(scopes),
        }))
    }

    pub fn list_tokens(&self, user_id: i64) -> Result<Vec<TokenInfo>, AuthError> {
        let conn = self.db.conn()?;
        let mut stmt = conn.prepare(
            "SELECT id, name, scopes_json, last_used_at, expires_at, created_at
             FROM api_tokens WHERE user_id = ?1 ORDER BY id DESC",
        )?;
        let rows = stmt.query_map(params![user_id], |r| {
            let sj: String = r.get(2)?;
            Ok(TokenInfo {
                id: r.get(0)?,
                name: r.get(1)?,
                scopes: serde_json::from_str(&sj).unwrap_or_default(),
                last_used_at: r.get(3)?,
                expires_at: r.get(4)?,
                created_at: r.get(5)?,
            })
        })?;
        Ok(rows.collect::<Result<Vec<_>, _>>()?)
    }

    pub fn revoke_token(&self, token_id: i64, user_id: i64) -> Result<bool, AuthError> {
        let conn = self.db.conn()?;
        Ok(conn.execute(
            "DELETE FROM api_tokens WHERE id = ?1 AND user_id = ?2",
            params![token_id, user_id],
        )? > 0)
    }

    // ------------------------------------------------------------------------
    // Passwort-Reset-Tokens
    // ------------------------------------------------------------------------

    pub fn create_password_reset(&self, user_id: i64, ttl_seconds: i64) -> Result<String, AuthError> {
        let plain = random_hex(32);
        let hash = sha256_hex(plain.as_bytes());
        let now = chrono::Utc::now();
        let exp = now.timestamp() + ttl_seconds.max(60);
        let conn = self.db.conn()?;
        conn.execute(
            "INSERT INTO password_resets (user_id, token_hash, expires_at, created_at)
             VALUES (?1, ?2, ?3, ?4)",
            params![user_id, hash, exp, now.to_rfc3339()],
        )?;
        Ok(plain)
    }

    pub fn consume_password_reset(&self, plain_token: &str, new_password: &str) -> Result<i64, AuthError> {
        let hash = sha256_hex(plain_token.trim().as_bytes());
        let now = chrono::Utc::now();
        let mut conn = self.db.conn()?;
        let row: Option<(i64, i64, i64, Option<String>)> = conn
            .query_row(
                "SELECT id, user_id, expires_at, used_at FROM password_resets WHERE token_hash = ?1 LIMIT 1",
                params![hash],
                |r| Ok((r.get(0)?, r.get(1)?, r.get(2)?, r.get(3)?)),
            )
            .optional()?;

        let Some((rid, uid, exp, used_at)) = row else {
            return Err(AuthError::InvalidResetToken);
        };
        if used_at.is_some() || exp < now.timestamp() {
            return Err(AuthError::InvalidResetToken);
        }

        let new_hash = hash_password(new_password)?;
        let tx = conn.transaction()?;
        tx.execute(
            "UPDATE password_resets SET used_at = ?1 WHERE id = ?2",
            params![now.to_rfc3339(), rid],
        )?;
        tx.execute(
            "UPDATE users SET password_hash = ?1 WHERE id = ?2",
            params![new_hash, uid],
        )?;
        tx.commit()?;
        Ok(uid)
    }

    // ------------------------------------------------------------------------
    // OIDC / Authentik PKCE (S256)
    // ------------------------------------------------------------------------

    pub fn generate_oidc_pkce() -> OidcPkcePair {
        let verifier = random_b64url(32);
        let challenge = B64_URL.encode(Sha256::digest(verifier.as_bytes()));
        OidcPkcePair {
            code_verifier: verifier,
            code_challenge: challenge,
            state: random_b64url(24),
            nonce: random_b64url(24),
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use warp_crypto::{totp_code_for_slice, totp_generate_secret, MasterKey};

    #[test]
    fn full_auth_lifecycle_sessions_tokens_totp_reset() {
        let dir = tempfile::tempdir().unwrap();
        let db = WarpDb::open(dir.path().join("auth.sqlite"), MasterKey::generate()).unwrap();
        let auth = AuthService::new(db);

        let uid = auth
            .create_user("Alice", "alice@gametstudios.media", "StrongPass!99", "admin")
            .unwrap();

        // Login + Session + Revoke
        let user = auth
            .authenticate_local("alice@gametstudios.media", "StrongPass!99", None, "127.0.0.1")
            .unwrap();
        assert_eq!(user.id, uid);
        let sid = auth.create_session(&user, "127.0.0.1", "WarpTest/1.0").unwrap();
        assert!(auth.verify_session(&sid).unwrap().is_some());
        assert!(auth.revoke_session_by_token(&sid).unwrap());
        assert!(auth.verify_session(&sid).unwrap().is_none());

        // TOTP aktivieren & erzwingen
        let totp_secret = totp_generate_secret();
        auth.set_totp(uid, &totp_secret, true).unwrap();
        assert!(auth
            .authenticate_local("alice@gametstudios.media", "StrongPass!99", None, "127.0.0.2")
            .is_err());
        let slice = (chrono::Utc::now().timestamp() as u64) / 30;
        let code = totp_code_for_slice(&totp_secret, slice).unwrap();
        assert!(auth
            .authenticate_local("alice@gametstudios.media", "StrongPass!99", Some(&code), "127.0.0.2")
            .is_ok());

        // Bearer Token & Scopes
        let created = auth
            .create_token(uid, "CI", vec!["store".into()], 30)
            .unwrap();
        let tok_user = auth.verify_token(&created.token).unwrap().unwrap();
        assert!(AuthService::can_scope(&tok_user, "store"));
        assert!(!AuthService::can_scope(&tok_user, "admin:delete"));
        assert!(auth.revoke_token(created.id, uid).unwrap());

        // Password Reset
        let reset = auth.create_password_reset(uid, 600).unwrap();
        assert_eq!(auth.consume_password_reset(&reset, "NewPass!2026").unwrap(), uid);
        assert!(auth.consume_password_reset(&reset, "Replay!").is_err());
    }

    #[test]
    fn oidc_provision_and_session_roundtrip() {
        let dir = tempfile::tempdir().unwrap();
        let db = WarpDb::open(dir.path().join("oidc_auth.sqlite"), MasterKey::generate()).unwrap();
        let auth = AuthService::new(db);

        // Erster OIDC-Login legt Benutzer an (id > 0) und Session verifiziert sauber
        let u1 = auth
            .provision_oidc_user("Jay", "j.hess@gametstudios.media", "admin")
            .unwrap();
        assert!(u1.id > 0);
        assert_eq!(u1.role, "admin");
        let sid = auth.create_session(&u1, "127.0.0.1", "Safari/18").unwrap();
        let verified = auth.verify_session(&sid).unwrap().expect("OIDC session must verify");
        assert_eq!(verified.id, u1.id);
        assert_eq!(verified.email, "j.hess@gametstudios.media");
        assert_eq!(verified.role, "admin");

        // Zweiter OIDC-Login aktualisiert Name/Rolle ohne doppelten Benutzer
        let u2 = auth
            .provision_oidc_user("Jay H.", "J.HESS@gametstudios.media", "editor")
            .unwrap();
        assert_eq!(u2.id, u1.id);
        assert_eq!(u2.role, "editor");
        let verified2 = auth.verify_session(&sid).unwrap().unwrap();
        assert_eq!(verified2.role, "editor");
    }
}
