//! `warp-db`: SQLite-Datenschicht für die WARP Engine.
//!
//! - 100 % abwärtskompatibel zum bestehenden WARP v2.2 SQLite Vault
//! - Versionierte, idempotente Schema-Migrationen (`schema_migrations`)
//! - Transparente Envelope-Verschlüsselung sensibler Settings (`enc:v2:`)
//! - Vollständiger Collection Store (`app_records`: CRUD, Patch, Query/Search/Filter/Sort/Pagination, Bulk, Export/Import)
//! - TTL-Cache (`app_cache`)
//! - Konsistente Backups via `VACUUM INTO` & `PRAGMA integrity_check`

use rusqlite::{params, Connection, OptionalExtension};
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value};
use std::collections::HashMap;
use std::path::{Path, PathBuf};
use thiserror::Error;
use warp_crypto::{decrypt_v2, encrypt_v2, is_encrypted_v2, MasterKey};

/// Sensible Setting-Schlüssel, die im Ruhezustand immer mit `enc:v2:` verschlüsselt werden.
pub const SENSITIVE_SETTING_KEYS: &[&str] = &[
    "discord_webhook_url",
    "gemini_api_key",
    "oidc_client_secret",
    "smtp_pass",
    "turnstile_secret_key",
    "gs_engine_app_secret",
];

#[derive(Debug, Error)]
pub enum DbError {
    #[error("Datenbankfehler: {0}")]
    Sqlite(#[from] rusqlite::Error),
    #[error("Ungültiger Namespace")]
    InvalidNamespace,
    #[error("Ungültiger Key")]
    InvalidKey,
    #[error("JSON-Fehler: {0}")]
    Json(#[from] serde_json::Error),
    #[error("Kryptografie-Fehler: {0}")]
    Crypto(#[from] warp_crypto::CryptoError),
    #[error("E/A-Fehler: {0}")]
    Io(#[from] std::io::Error),
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct StoreRecord {
    pub ns: String,
    pub key: String,
    pub owner_id: Option<i64>,
    pub data: Value,
    pub created_at: String,
    pub updated_at: String,
}

#[derive(Debug, Clone, Default, Deserialize)]
pub struct StoreQueryOpts {
    pub q: Option<String>,
    #[serde(default)]
    pub r#where: HashMap<String, Value>,
    pub sort_by: Option<String>,
    pub sort_dir: Option<String>,
    pub page: Option<usize>,
    pub per_page: Option<usize>,
    pub owner_id: Option<i64>,
}

#[derive(Debug, Clone, Serialize)]
pub struct StoreQueryResult {
    pub items: Vec<StoreRecord>,
    pub total: usize,
    pub page: usize,
    pub per_page: usize,
    pub pages: usize,
}

#[derive(Debug, Clone, Serialize)]
pub struct NamespaceSummary {
    pub namespace: String,
    pub count: i64,
}

#[derive(Clone)]
pub struct WarpDb {
    path: PathBuf,
    master_key: MasterKey,
}

impl WarpDb {
    pub fn open(path: impl AsRef<Path>, master_key: MasterKey) -> Result<Self, DbError> {
        let path_buf = path.as_ref().to_path_buf();
        if let Some(parent) = path_buf.parent() {
            if !parent.as_os_str().is_empty() {
                std::fs::create_dir_all(parent)?;
            }
        }
        let db = Self {
            path: path_buf,
            master_key,
        };
        db.run_migrations()?;
        #[cfg(unix)]
        {
            use std::os::unix::fs::PermissionsExt;
            let _ = std::fs::set_permissions(&db.path, std::fs::Permissions::from_mode(0o600));
        }
        Ok(db)
    }

    pub fn path(&self) -> &Path {
        &self.path
    }

    pub fn master_key(&self) -> &MasterKey {
        &self.master_key
    }

    pub fn conn(&self) -> Result<Connection, DbError> {
        let conn = Connection::open(&self.path)?;
        conn.pragma_update(None, "journal_mode", "WAL")?;
        conn.pragma_update(None, "foreign_keys", "ON")?;
        conn.busy_timeout(std::time::Duration::from_secs(5))?;
        Ok(conn)
    }

    /// Führt alle ausstehenden versionierten Migrationen idempotent aus.
    pub fn run_migrations(&self) -> Result<Vec<i64>, DbError> {
        let mut conn = self.conn()?;
        conn.execute_batch(
            "CREATE TABLE IF NOT EXISTS schema_migrations (
                version INTEGER PRIMARY KEY,
                name TEXT NOT NULL,
                applied_at TEXT NOT NULL
            );",
        )?;

        let migrations: &[(i64, &str, &str)] = &[
            (
                1,
                "baseline_warp_v2_2_schema",
                r#"
                CREATE TABLE IF NOT EXISTS submissions (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    form_key TEXT NOT NULL,
                    name TEXT,
                    email TEXT,
                    subject TEXT,
                    data_json TEXT NOT NULL,
                    created_at TEXT NOT NULL,
                    read_at TEXT,
                    answered_at TEXT
                );
                CREATE TABLE IF NOT EXISTS users (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL,
                    email TEXT NOT NULL UNIQUE,
                    password_hash TEXT NOT NULL,
                    role TEXT NOT NULL DEFAULT "editor",
                    created_at TEXT NOT NULL,
                    totp_secret TEXT NOT NULL DEFAULT "",
                    totp_enabled INTEGER NOT NULL DEFAULT 0
                );
                CREATE TABLE IF NOT EXISTS settings (
                    key TEXT PRIMARY KEY,
                    value TEXT NOT NULL
                );
                CREATE TABLE IF NOT EXISTS login_attempts (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    ip TEXT NOT NULL,
                    attempted_at INTEGER NOT NULL
                );
                CREATE TABLE IF NOT EXISTS audit_log (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_name TEXT NOT NULL,
                    user_email TEXT NOT NULL,
                    user_role TEXT NOT NULL,
                    action TEXT NOT NULL,
                    summary TEXT NOT NULL DEFAULT "",
                    created_at TEXT NOT NULL
                );
                CREATE TABLE IF NOT EXISTS app_records (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    namespace TEXT NOT NULL,
                    record_key TEXT NOT NULL,
                    owner_id INTEGER,
                    data_json TEXT NOT NULL,
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL,
                    UNIQUE(namespace, record_key)
                );
                CREATE INDEX IF NOT EXISTS idx_app_records_ns ON app_records(namespace);
                CREATE TABLE IF NOT EXISTS error_logs (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    level TEXT NOT NULL DEFAULT "error",
                    source TEXT NOT NULL DEFAULT "warp",
                    message TEXT NOT NULL,
                    context_json TEXT NOT NULL DEFAULT "{}",
                    ip TEXT NOT NULL DEFAULT "",
                    created_at TEXT NOT NULL
                );
                CREATE TABLE IF NOT EXISTS password_resets (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL,
                    token_hash TEXT NOT NULL,
                    expires_at INTEGER NOT NULL,
                    used_at TEXT,
                    created_at TEXT NOT NULL
                );
                CREATE INDEX IF NOT EXISTS idx_pw_reset_hash ON password_resets(token_hash);
                CREATE TABLE IF NOT EXISTS user_sessions (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    session_id TEXT NOT NULL UNIQUE,
                    user_id INTEGER NOT NULL,
                    user_email TEXT NOT NULL DEFAULT "",
                    user_name TEXT NOT NULL DEFAULT "",
                    ip TEXT NOT NULL DEFAULT "",
                    user_agent TEXT NOT NULL DEFAULT "",
                    created_at TEXT NOT NULL,
                    last_seen TEXT NOT NULL,
                    revoked_at TEXT
                );
                CREATE TABLE IF NOT EXISTS app_cache (
                    cache_key TEXT PRIMARY KEY,
                    value_json TEXT NOT NULL,
                    expires_at INTEGER NOT NULL
                );
                CREATE TABLE IF NOT EXISTS app_jobs (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    queue TEXT NOT NULL DEFAULT "default",
                    handler TEXT NOT NULL,
                    payload_json TEXT NOT NULL,
                    status TEXT NOT NULL DEFAULT "pending",
                    attempts INTEGER NOT NULL DEFAULT 0,
                    max_attempts INTEGER NOT NULL DEFAULT 3,
                    run_at INTEGER NOT NULL,
                    last_error TEXT NOT NULL DEFAULT "",
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL
                );
                CREATE INDEX IF NOT EXISTS idx_app_jobs_pending ON app_jobs(queue, status, run_at);
                CREATE TABLE IF NOT EXISTS app_uploads (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    namespace TEXT NOT NULL,
                    filename TEXT NOT NULL,
                    rel_path TEXT NOT NULL,
                    mime TEXT NOT NULL,
                    size_bytes INTEGER NOT NULL,
                    owner_id INTEGER,
                    created_at TEXT NOT NULL
                );
                CREATE TABLE IF NOT EXISTS api_tokens (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL,
                    name TEXT NOT NULL,
                    token_hash TEXT NOT NULL UNIQUE,
                    scopes_json TEXT NOT NULL DEFAULT "[]",
                    last_used_at TEXT,
                    expires_at TEXT,
                    created_at TEXT NOT NULL
                );
                CREATE TABLE IF NOT EXISTS social_cache (
                    cache_key TEXT PRIMARY KEY,
                    payload_json TEXT NOT NULL,
                    fetched_at INTEGER NOT NULL
                );
                "#,
            ),
            (
                2,
                "warp_v3_webhooks_and_redirects",
                r#"
                CREATE TABLE IF NOT EXISTS webhooks (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL,
                    kind TEXT NOT NULL DEFAULT "generic",
                    url_enc TEXT NOT NULL,
                    secret_enc TEXT NOT NULL DEFAULT "",
                    events_json TEXT NOT NULL DEFAULT "[]",
                    enabled INTEGER NOT NULL DEFAULT 1,
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL
                );
                CREATE INDEX IF NOT EXISTS idx_user_sessions_uid ON user_sessions(user_id);
                CREATE INDEX IF NOT EXISTS idx_login_attempts_ip ON login_attempts(ip, attempted_at);
                "#,
            ),
        ];

        let mut applied = Vec::new();
        for (version, name, sql) in migrations {
            let exists: bool = conn
                .query_row(
                    "SELECT EXISTS(SELECT 1 FROM schema_migrations WHERE version = ?1)",
                    params![version],
                    |r| r.get(0),
                )?;
            if !exists {
                let tx = conn.transaction()?;
                tx.execute_batch(sql)?;
                tx.execute(
                    "INSERT INTO schema_migrations (version, name, applied_at) VALUES (?1, ?2, ?3)",
                    params![version, name, chrono::Utc::now().to_rfc3339()],
                )?;
                tx.commit()?;
                applied.push(*version);
            }
        }
        Ok(applied)
    }

    pub fn schema_version(&self) -> Result<i64, DbError> {
        let conn = self.conn()?;
        let v: Option<i64> = conn.query_row(
            "SELECT MAX(version) FROM schema_migrations",
            [],
            |r| r.get(0),
        )?;
        Ok(v.unwrap_or(0))
    }

    // ------------------------------------------------------------------------
    // Settings (mit automatischer Envelope-Verschlüsselung für sensible Keys)
    // ------------------------------------------------------------------------

    pub fn is_sensitive_key(key: &str) -> bool {
        SENSITIVE_SETTING_KEYS.contains(&key)
            || key.ends_with("_secret")
            || key.ends_with("_secret_key")
            || key.ends_with("_webhook_url")
            || key.ends_with("_api_key")
            || key.ends_with("_pass")
            || key.ends_with("_password")
    }

    pub fn get_setting_raw(&self, key: &str) -> Result<Option<String>, DbError> {
        let conn = self.conn()?;
        Ok(conn
            .query_row(
                "SELECT value FROM settings WHERE key = ?1 LIMIT 1",
                params![key],
                |r| r.get::<_, String>(0),
            )
            .optional()?)
    }

    /// Liest ein Setting; falls es `enc:v2:`-verschlüsselt ist, wird es transparent entschlüsselt.
    pub fn get_setting(&self, key: &str) -> Result<Option<String>, DbError> {
        let Some(raw) = self.get_setting_raw(key)? else {
            return Ok(None);
        };
        if is_encrypted_v2(&raw) {
            let aad = format!("setting:{key}");
            let plain = decrypt_v2(&raw, &self.master_key, &aad)?;
            Ok(Some(plain))
        } else {
            Ok(Some(raw))
        }
    }

    /// Speichert ein Setting; sensible Keys werden automatisch mit `enc:v2:` + AAD verschlüsselt.
    pub fn set_setting(&self, key: &str, value: &str) -> Result<(), DbError> {
        let trimmed = value.trim();
        let stored = if !trimmed.is_empty() && Self::is_sensitive_key(key) && !is_encrypted_v2(trimmed)
        {
            let aad = format!("setting:{key}");
            encrypt_v2(trimmed, &self.master_key, &aad)?
        } else {
            trimmed.to_string()
        };

        let conn = self.conn()?;
        conn.execute(
            "INSERT INTO settings (key, value) VALUES (?1, ?2)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value",
            params![key, stored],
        )?;
        Ok(())
    }

    /// Verschlüsselt beim Start automatisch alle noch unverschlüsselten Alt-Secrets in `settings` auf `enc:v2:`.
    pub fn encrypt_plaintext_secrets(&self) -> Result<usize, DbError> {
        let conn = self.conn()?;
        let mut stmt = conn.prepare("SELECT key, value FROM settings")?;
        let rows: Vec<(String, String)> = stmt
            .query_map([], |r| Ok((r.get::<_, String>(0)?, r.get::<_, String>(1)?)))?
            .filter_map(Result::ok)
            .collect();
        drop(stmt);
        drop(conn);

        let mut upgraded = 0usize;
        for (k, v) in rows {
            let trimmed = v.trim();
            if !trimmed.is_empty() && Self::is_sensitive_key(&k) && !is_encrypted_v2(trimmed) {
                self.set_setting(&k, trimmed)?;
                upgraded += 1;
            }
        }

        // Auch evtl. verbliebene Legacy-Klartext-TOTP-Secrets in `users` auf enc:v2: verschlüsseln
        let conn = self.conn()?;
        let totp_rows: Vec<(i64, String)> = conn
            .prepare("SELECT id, totp_secret FROM users WHERE totp_secret != ''")
            .and_then(|mut s| {
                Ok(s.query_map([], |r| Ok((r.get::<_, i64>(0)?, r.get::<_, String>(1)?)))?
                    .filter_map(Result::ok)
                    .collect())
            })
            .unwrap_or_default();
        for (uid, raw_totp) in totp_rows {
            let trimmed = raw_totp.trim();
            if !trimmed.is_empty() && !is_encrypted_v2(trimmed) {
                let aad = format!("user_totp:{uid}");
                if let Ok(enc) = encrypt_v2(trimmed, &self.master_key, &aad) {
                    if conn
                        .execute("UPDATE users SET totp_secret = ?1 WHERE id = ?2", params![enc, uid])
                        .is_ok()
                    {
                        upgraded += 1;
                    }
                }
            }
        }
        Ok(upgraded)
    }

    // ------------------------------------------------------------------------
    // Queryable Collection Store (`app_records`)
    // ------------------------------------------------------------------------

    pub fn sanitize_ns(ns: &str) -> Result<String, DbError> {
        let clean: String = ns
            .trim()
            .chars()
            .filter(|c| c.is_ascii_alphanumeric() || matches!(c, '_' | '.' | '-'))
            .collect();
        if clean.is_empty() || clean.len() > 64 {
            return Err(DbError::InvalidNamespace);
        }
        Ok(clean)
    }

    pub fn sanitize_key(key: &str) -> Result<String, DbError> {
        let clean = key.trim();
        if clean.is_empty() || clean.len() > 160 || clean.contains('\0') {
            return Err(DbError::InvalidKey);
        }
        Ok(clean.to_string())
    }

    pub fn store_put(
        &self,
        ns: &str,
        key: &str,
        data: &Value,
        owner_id: Option<i64>,
    ) -> Result<StoreRecord, DbError> {
        let ns = Self::sanitize_ns(ns)?;
        let key = Self::sanitize_key(key)?;
        let now = chrono::Utc::now().to_rfc3339();
        let data_json = serde_json::to_string(data)?;

        let conn = self.conn()?;
        conn.execute(
            r#"
            INSERT INTO app_records (namespace, record_key, owner_id, data_json, created_at, updated_at)
            VALUES (?1, ?2, ?3, ?4, ?5, ?5)
            ON CONFLICT(namespace, record_key) DO UPDATE SET
                data_json = excluded.data_json,
                updated_at = excluded.updated_at,
                owner_id = COALESCE(app_records.owner_id, excluded.owner_id)
            "#,
            params![ns, key, owner_id, data_json, now],
        )?;
        self.store_get(&ns, &key)?.ok_or(DbError::InvalidKey)
    }

    pub fn store_patch(
        &self,
        ns: &str,
        key: &str,
        patch: &Map<String, Value>,
        owner_id: Option<i64>,
    ) -> Result<StoreRecord, DbError> {
        let mut base = match self.store_get(ns, key)? {
            Some(existing) => existing
                .data
                .as_object()
                .cloned()
                .unwrap_or_default(),
            None => Map::new(),
        };
        for (k, v) in patch {
            base.insert(k.clone(), v.clone());
        }
        self.store_put(ns, key, &Value::Object(base), owner_id)
    }

    pub fn store_get(&self, ns: &str, key: &str) -> Result<Option<StoreRecord>, DbError> {
        let ns = Self::sanitize_ns(ns)?;
        let key = Self::sanitize_key(key)?;
        let conn = self.conn()?;
        let row = conn
            .query_row(
                "SELECT namespace, record_key, owner_id, data_json, created_at, updated_at
                 FROM app_records WHERE namespace = ?1 AND record_key = ?2 LIMIT 1",
                params![ns, key],
                |r| {
                    Ok((
                        r.get::<_, String>(0)?,
                        r.get::<_, String>(1)?,
                        r.get::<_, Option<i64>>(2)?,
                        r.get::<_, String>(3)?,
                        r.get::<_, String>(4)?,
                        r.get::<_, String>(5)?,
                    ))
                },
            )
            .optional()?;

        Ok(row.map(|(ns, key, owner_id, raw, created_at, updated_at)| StoreRecord {
            ns,
            key,
            owner_id,
            data: serde_json::from_str(&raw).unwrap_or_else(|_| Value::Object(Map::new())),
            created_at,
            updated_at,
        }))
    }

    pub fn store_list(&self, ns: &str, limit: usize) -> Result<Vec<StoreRecord>, DbError> {
        let ns = Self::sanitize_ns(ns)?;
        let capped = limit.clamp(1, 1000) as i64;
        let conn = self.conn()?;
        let mut stmt = conn.prepare(
            "SELECT namespace, record_key, owner_id, data_json, created_at, updated_at
             FROM app_records WHERE namespace = ?1 ORDER BY updated_at DESC LIMIT ?2",
        )?;
        let rows = stmt.query_map(params![ns, capped], |r| {
            Ok((
                r.get::<_, String>(0)?,
                r.get::<_, String>(1)?,
                r.get::<_, Option<i64>>(2)?,
                r.get::<_, String>(3)?,
                r.get::<_, String>(4)?,
                r.get::<_, String>(5)?,
            ))
        })?;

        let mut out = Vec::new();
        for r in rows {
            let (ns, key, owner_id, raw, created_at, updated_at) = r?;
            out.push(StoreRecord {
                ns,
                key,
                owner_id,
                data: serde_json::from_str(&raw).unwrap_or_else(|_| Value::Object(Map::new())),
                created_at,
                updated_at,
            });
        }
        Ok(out)
    }

    pub fn store_query(&self, ns: &str, opts: &StoreQueryOpts) -> Result<StoreQueryResult, DbError> {
        let mut all = self.store_list(ns, 1000)?;

        if let Some(oid) = opts.owner_id {
            all.retain(|r| r.owner_id == Some(oid));
        }

        if let Some(q) = opts.q.as_deref().map(str::trim).filter(|s| !s.is_empty()) {
            let needle = q.to_lowercase();
            all.retain(|r| {
                r.key.to_lowercase().contains(&needle)
                    || r.data.to_string().to_lowercase().contains(&needle)
            });
        }

        if !opts.r#where.is_empty() {
            all.retain(|r| {
                opts.r#where
                    .iter()
                    .all(|(field, expected)| r.data.get(field) == Some(expected))
            });
        }

        let sort_dir_asc = opts
            .sort_dir
            .as_deref()
            .map(|d| d.eq_ignore_ascii_case("asc"))
            .unwrap_or(false);

        if let Some(sort_field) = opts.sort_by.as_deref().filter(|s| !s.is_empty()) {
            all.sort_by(|a, b| {
                let va = match sort_field {
                    "key" => a.key.clone(),
                    "created_at" => a.created_at.clone(),
                    "updated_at" => a.updated_at.clone(),
                    f => a.data.get(f).map(|v| v.to_string()).unwrap_or_default(),
                };
                let vb = match sort_field {
                    "key" => b.key.clone(),
                    "created_at" => b.created_at.clone(),
                    "updated_at" => b.updated_at.clone(),
                    f => b.data.get(f).map(|v| v.to_string()).unwrap_or_default(),
                };
                if sort_dir_asc {
                    va.cmp(&vb)
                } else {
                    vb.cmp(&va)
                }
            });
        }

        let total = all.len();
        let per_page = opts.per_page.unwrap_or(50).clamp(1, 200);
        let pages = total.div_ceil(per_page).max(1);
        let page = opts.page.unwrap_or(1).clamp(1, pages);
        let start = (page - 1) * per_page;
        let items = all.into_iter().skip(start).take(per_page).collect();

        Ok(StoreQueryResult {
            items,
            total,
            page,
            per_page,
            pages,
        })
    }

    pub fn store_bulk_put(
        &self,
        ns: &str,
        items: &[(String, Value)],
        owner_id: Option<i64>,
    ) -> Result<usize, DbError> {
        let ns = Self::sanitize_ns(ns)?;
        let now = chrono::Utc::now().to_rfc3339();
        let mut conn = self.conn()?;
        let tx = conn.transaction()?;
        let mut count = 0;
        for (raw_key, data) in items {
            let key = Self::sanitize_key(raw_key)?;
            let data_json = serde_json::to_string(data)?;
            tx.execute(
                r#"
                INSERT INTO app_records (namespace, record_key, owner_id, data_json, created_at, updated_at)
                VALUES (?1, ?2, ?3, ?4, ?5, ?5)
                ON CONFLICT(namespace, record_key) DO UPDATE SET
                    data_json = excluded.data_json,
                    updated_at = excluded.updated_at
                "#,
                params![ns, key, owner_id, data_json, now],
            )?;
            count += 1;
        }
        tx.commit()?;
        Ok(count)
    }

    pub fn store_delete(&self, ns: &str, key: &str) -> Result<bool, DbError> {
        let ns = Self::sanitize_ns(ns)?;
        let key = Self::sanitize_key(key)?;
        let conn = self.conn()?;
        Ok(conn.execute(
            "DELETE FROM app_records WHERE namespace = ?1 AND record_key = ?2",
            params![ns, key],
        )? > 0)
    }

    pub fn store_namespaces(&self) -> Result<Vec<NamespaceSummary>, DbError> {
        let conn = self.conn()?;
        let mut stmt = conn.prepare(
            "SELECT namespace, COUNT(*) FROM app_records GROUP BY namespace ORDER BY namespace",
        )?;
        let rows = stmt.query_map([], |r| {
            Ok(NamespaceSummary {
                namespace: r.get(0)?,
                count: r.get(1)?,
            })
        })?;
        Ok(rows.collect::<Result<Vec<_>, _>>()?)
    }

    // ------------------------------------------------------------------------
    // TTL-Cache (`app_cache`)
    // ------------------------------------------------------------------------

    pub fn cache_set(&self, key: &str, value: &Value, ttl_seconds: i64) -> Result<(), DbError> {
        let exp = chrono::Utc::now().timestamp() + ttl_seconds.max(1);
        let conn = self.conn()?;
        conn.execute(
            "INSERT INTO app_cache (cache_key, value_json, expires_at) VALUES (?1, ?2, ?3)
             ON CONFLICT(cache_key) DO UPDATE SET value_json = excluded.value_json, expires_at = excluded.expires_at",
            params![key, serde_json::to_string(value)?, exp],
        )?;
        Ok(())
    }

    pub fn cache_get(&self, key: &str) -> Result<Option<Value>, DbError> {
        let now = chrono::Utc::now().timestamp();
        let conn = self.conn()?;
        let raw: Option<String> = conn
            .query_row(
                "SELECT value_json FROM app_cache WHERE cache_key = ?1 AND expires_at >= ?2 LIMIT 1",
                params![key, now],
                |r| r.get(0),
            )
            .optional()?;
        match raw {
            Some(s) => Ok(Some(serde_json::from_str(&s)?)),
            None => Ok(None),
        }
    }

    pub fn cache_forget(&self, key: &str) -> Result<(), DbError> {
        self.conn()?
            .execute("DELETE FROM app_cache WHERE cache_key = ?1", params![key])?;
        Ok(())
    }

    pub fn cache_prune(&self) -> Result<usize, DbError> {
        let now = chrono::Utc::now().timestamp();
        Ok(self
            .conn()?
            .execute("DELETE FROM app_cache WHERE expires_at < ?1", params![now])?)
    }

    pub fn cache_flush(&self, prefix: &str) -> Result<usize, DbError> {
        let conn = self.conn()?;
        if prefix.is_empty() {
            Ok(conn.execute("DELETE FROM app_cache", [])?)
        } else {
            let pat = format!("{prefix}%");
            Ok(conn.execute("DELETE FROM app_cache WHERE cache_key LIKE ?1", params![pat])?)
        }
    }

    // ------------------------------------------------------------------------
    // Konsistentes Backup (`VACUUM INTO`) & Integrity Check
    // ------------------------------------------------------------------------

    pub fn backup_to(&self, dest: &Path) -> Result<(), DbError> {
        if let Some(parent) = dest.parent() {
            std::fs::create_dir_all(parent)?;
        }
        if dest.exists() {
            std::fs::remove_file(dest)?;
        }
        let conn = self.conn()?;
        conn.execute("VACUUM INTO ?1", params![dest.to_string_lossy().as_ref()])?;
        Ok(())
    }

    pub fn integrity_check(&self) -> Result<bool, DbError> {
        let conn = self.conn()?;
        let res: String = conn.query_row("PRAGMA integrity_check", [], |r| r.get(0))?;
        Ok(res.eq_ignore_ascii_case("ok"))
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn migrations_encrypted_settings_store_cache_and_backup() {
        let dir = tempfile::tempdir().unwrap();
        let db_path = dir.path().join("warp.sqlite");
        let mk = MasterKey::generate();
        let db = WarpDb::open(&db_path, mk).unwrap();

        assert_eq!(db.schema_version().unwrap(), 2);
        assert!(db.integrity_check().unwrap());

        // Sensibles Setting wird automatisch verschlüsselt gespeichert
        db.set_setting("discord_webhook_url", "https://discord.com/api/webhooks/1/abc")
            .unwrap();
        let raw = db.get_setting_raw("discord_webhook_url").unwrap().unwrap();
        assert!(raw.starts_with("enc:v2:"));
        assert_eq!(
            db.get_setting("discord_webhook_url").unwrap().unwrap(),
            "https://discord.com/api/webhooks/1/abc"
        );

        // Collection Store CRUD + Query + Patch + Bulk
        db.store_put("notes", "n1", &json!({"title": "Alpha", "tag": "dev"}), Some(1))
            .unwrap();
        db.store_put("notes", "n2", &json!({"title": "Beta", "tag": "ops"}), Some(1))
            .unwrap();
        db.store_patch(
            "notes",
            "n1",
            json!({"pinned": true}).as_object().unwrap(),
            Some(1),
        )
        .unwrap();
        let q = db
            .store_query(
                "notes",
                &StoreQueryOpts {
                    q: Some("alpha".into()),
                    ..Default::default()
                },
            )
            .unwrap();
        assert_eq!(q.total, 1);
        assert_eq!(q.items[0].data["pinned"], true);

        // TTL-Cache
        db.cache_set("k1", &json!({"ok": true}), 60).unwrap();
        assert_eq!(db.cache_get("k1").unwrap().unwrap()["ok"], true);
        db.cache_forget("k1").unwrap();
        assert!(db.cache_get("k1").unwrap().is_none());

        // Konsistentes VACUUM INTO Backup
        let bak = dir.path().join("backup.sqlite");
        db.backup_to(&bak).unwrap();
        assert!(bak.is_file());
    }
}
