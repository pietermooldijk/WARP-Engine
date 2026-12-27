//! `warp-migrate`: Versioniertes, verifizierbares Datenmigrationstool mit Rollback.
//!
//! Ablauf:
//! 1. Pre-Flight-Check (Datei, SQLite-Integrität, Tabelleninventar)
//! 2. Konsistentes Backup via `VACUUM INTO` + SHA-256-Prüfsumme
//! 3. Schema-Migrationen idempotent ausführen (`schema_migrations`)
//! 4. Klartext-Secrets in `settings` sicher im RAM nach `enc:v2:` re-verschlüsseln
//! 5. Integritäts- und Entschlüsselungsprobe (ohne Secrets ins Protokoll zu schreiben)
//! 6. Sanitized `MigrationReport` ausgeben; bei Fehler atomares Rollback aus Backup.

use serde::Serialize;
use std::path::{Path, PathBuf};
use thiserror::Error;
use warp_crypto::{is_encrypted_v2, sha256_hex, MasterKey};
use warp_db::{DbError, WarpDb};

#[derive(Debug, Error)]
pub enum MigrateError {
    #[error("Datenbankfehler: {0}")]
    Db(#[from] DbError),
    #[error("SQLite-Fehler: {0}")]
    Sqlite(#[from] rusqlite::Error),
    #[error("E/A-Fehler: {0}")]
    Io(#[from] std::io::Error),
    #[error("Quelldatenbank nicht gefunden")]
    SourceNotFound,
    #[error("Integritätsprüfung fehlgeschlagen: {0}")]
    IntegrityFailed(String),
}

#[derive(Debug, Clone, Serialize)]
pub struct MigrationReport {
    pub started_at: String,
    pub finished_at: String,
    pub backup_path: String,
    pub backup_sha256: String,
    pub migrations_applied: Vec<i64>,
    pub schema_version: i64,
    pub encrypted_setting_keys: Vec<String>,
    pub already_encrypted_keys: Vec<String>,
    pub integrity_ok: bool,
    pub users_count: i64,
    pub settings_count: i64,
    pub app_records_count: i64,
}

/// Führt eine vollständige, rollback-sichere Migration auf `target_db` aus.
/// Wichtig: Für produktive Daten stets zuerst auf einer isolierten Kopie ausführen!
pub fn migrate_vault(
    target_db: &Path,
    backup_dir: &Path,
    master_key: MasterKey,
) -> Result<MigrationReport, MigrateError> {
    if !target_db.is_file() {
        return Err(MigrateError::SourceNotFound);
    }
    let started_at = chrono::Utc::now().to_rfc3339();
    std::fs::create_dir_all(backup_dir)?;

    // 1. Pre-Flight + Backup vor jeder Änderung
    let ts = chrono::Utc::now().format("%Y%m%d-%H%M%S");
    let backup_path = backup_dir.join(format!("pre-migrate-{ts}.sqlite"));
    {
        let conn = rusqlite::Connection::open(target_db)?;
        let check: String = conn.query_row("PRAGMA integrity_check", [], |r| r.get(0))?;
        if !check.eq_ignore_ascii_case("ok") {
            return Err(MigrateError::IntegrityFailed(check));
        }
        if backup_path.exists() {
            std::fs::remove_file(&backup_path)?;
        }
        conn.execute(
            "VACUUM INTO ?1",
            rusqlite::params![backup_path.to_string_lossy().as_ref()],
        )?;
    }
    let backup_bytes = std::fs::read(&backup_path)?;
    let backup_sha256 = sha256_hex(&backup_bytes);

    // 2. Migration + Re-Encryption ausführen; bei Fehler automatisch Rollback
    match run_migration_inner(target_db, &backup_path, &backup_sha256, started_at, master_key) {
        Ok(report) => Ok(report),
        Err(err) => {
            let _ = rollback_from_backup(target_db, &backup_path);
            Err(err)
        }
    }
}

fn run_migration_inner(
    target_db: &Path,
    backup_path: &Path,
    backup_sha256: &str,
    started_at: String,
    master_key: MasterKey,
) -> Result<MigrationReport, MigrateError> {
    let db = WarpDb::open(target_db, master_key)?;
    let migrations_applied = db.run_migrations()?;

    // Alle vorhandenen Setting-Keys prüfen und sensible Klartext-Werte re-verschlüsseln
    let all_keys: Vec<String> = {
        let conn = db.conn()?;
        let mut stmt = conn.prepare("SELECT key FROM settings ORDER BY key")?;
        let rows = stmt.query_map([], |r| r.get::<_, String>(0))?;
        rows.collect::<Result<Vec<_>, _>>()?
    };

    let mut encrypted_setting_keys = Vec::new();
    let mut already_encrypted_keys = Vec::new();

    for key in all_keys {
        if !WarpDb::is_sensitive_key(&key) {
            continue;
        }
        let Some(raw) = db.get_setting_raw(&key)? else {
            continue;
        };
        if raw.trim().is_empty() {
            continue;
        }
        if is_encrypted_v2(&raw) {
            // Entschlüsselungsprobe (verifiziert Key-Konsistenz ohne Wert zu loggen)
            let _ = db.get_setting(&key)?;
            already_encrypted_keys.push(key);
        } else {
            db.set_setting(&key, &raw)?;
            // Sofortige Entschlüsselungsprobe
            let roundtrip = db.get_setting(&key)?.unwrap_or_default();
            if roundtrip != raw.trim() {
                return Err(MigrateError::IntegrityFailed(format!(
                    "Re-Encryption-Probe fehlgeschlagen für Key '{key}'"
                )));
            }
            encrypted_setting_keys.push(key);
        }
    }

    let integrity_ok = db.integrity_check()?;
    if !integrity_ok {
        return Err(MigrateError::IntegrityFailed("PRAGMA integrity_check != ok".into()));
    }

    let conn = db.conn()?;
    let users_count: i64 = conn.query_row("SELECT COUNT(*) FROM users", [], |r| r.get(0))?;
    let settings_count: i64 = conn.query_row("SELECT COUNT(*) FROM settings", [], |r| r.get(0))?;
    let app_records_count: i64 =
        conn.query_row("SELECT COUNT(*) FROM app_records", [], |r| r.get(0))?;
    let schema_version = db.schema_version()?;

    Ok(MigrationReport {
        started_at,
        finished_at: chrono::Utc::now().to_rfc3339(),
        backup_path: backup_path.to_string_lossy().to_string(),
        backup_sha256: backup_sha256.to_string(),
        migrations_applied,
        schema_version,
        encrypted_setting_keys,
        already_encrypted_keys,
        integrity_ok,
        users_count,
        settings_count,
        app_records_count,
    })
}

/// Atomares Rollback der Zieldatenbank aus dem Pre-Migrate-Backup.
pub fn rollback_from_backup(target_db: &Path, backup_path: &Path) -> Result<(), MigrateError> {
    if !backup_path.is_file() {
        return Err(MigrateError::SourceNotFound);
    }
    let tmp = PathBuf::from(format!("{}.rollback.tmp", target_db.display()));
    std::fs::copy(backup_path, &tmp)?;
    // WAL/SHM-Reste entfernen, damit SQLite sauber den Backup-Stand lädt
    let _ = std::fs::remove_file(format!("{}-wal", target_db.display()));
    let _ = std::fs::remove_file(format!("{}-shm", target_db.display()));
    std::fs::rename(&tmp, target_db)?;
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn migrates_plaintext_legacy_secrets_and_supports_rollback() {
        let dir = tempfile::tempdir().unwrap();
        let db_path = dir.path().join("legacy_vault.sqlite");
        let backup_dir = dir.path().join("backups");

        // Simuliere Legacy PHP v2.2 DB mit Klartext-Secrets
        {
            let conn = rusqlite::Connection::open(&db_path).unwrap();
            conn.execute_batch(
                r#"
                CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, email TEXT UNIQUE, password_hash TEXT, role TEXT, created_at TEXT);
                CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT NOT NULL);
                CREATE TABLE app_records (id INTEGER PRIMARY KEY, namespace TEXT, record_key TEXT, owner_id INTEGER, data_json TEXT, created_at TEXT, updated_at TEXT, UNIQUE(namespace, record_key));
                INSERT INTO users VALUES (1, 'Admin', 'a@b.de', '$2y$10$dummy', 'admin', '2026-01-01T00:00:00Z');
                INSERT INTO settings VALUES ('smtp_pass', 'klartext-passwort');
                INSERT INTO settings VALUES ('site_url', 'https://gametstudios.media');
                "#,
            )
            .unwrap();
        }

        let mk = MasterKey::generate();
        let report = migrate_vault(&db_path, &backup_dir, mk.clone()).unwrap();
        assert!(report.integrity_ok);
        assert_eq!(report.encrypted_setting_keys, vec!["smtp_pass"]);
        assert_eq!(report.users_count, 1);

        // Prüfe, dass smtp_pass verschlüsselt in der DB liegt, aber transparent lesbar ist
        let db = WarpDb::open(&db_path, mk).unwrap();
        assert!(db.get_setting_raw("smtp_pass").unwrap().unwrap().starts_with("enc:v2:"));
        assert_eq!(db.get_setting("smtp_pass").unwrap().unwrap(), "klartext-passwort");
        assert_eq!(db.get_setting_raw("site_url").unwrap().unwrap(), "https://gametstudios.media");

        // Rollback stellt Originalzustand wieder her
        rollback_from_backup(&db_path, Path::new(&report.backup_path)).unwrap();
        let conn = rusqlite::Connection::open(&db_path).unwrap();
        let restored: String = conn
            .query_row("SELECT value FROM settings WHERE key = 'smtp_pass'", [], |r| r.get(0))
            .unwrap();
        assert_eq!(restored, "klartext-passwort");
    }
}
