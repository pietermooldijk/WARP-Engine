//! `warp-jobs`: Systemdienste der WARP Engine.
//!
//! - Background-Job-Queue (`app_jobs`: dispatch, claim, retry, stats, prune)
//! - Native Discord-Webhooks & generische HMAC-signierte Webhooks (`webhooks`, URLs & Secrets `enc:v2:`-verschlüsselt)
//! - Audit-Log & Error-Log
//! - Reiner Rust A4-PDF-Generator (ohne externe Binary-Abhängigkeiten)

pub mod smtp;
pub mod worker;

use rusqlite::params;
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use thiserror::Error;
use warp_core::WarpEvent;
use warp_crypto::{decrypt_v2, encrypt_v2, webhook_hmac_hex};
use warp_db::{DbError, WarpDb};

#[derive(Debug, Error)]
pub enum JobsError {
    #[error("Datenbankfehler: {0}")]
    Db(#[from] DbError),
    #[error("SQLite-Fehler: {0}")]
    Sqlite(#[from] rusqlite::Error),
    #[error("Kryptografie-Fehler: {0}")]
    Crypto(#[from] warp_crypto::CryptoError),
    #[error("HTTP-Fehler: {0}")]
    Http(#[from] reqwest::Error),
    #[error("Ungültige Webhook-URL")]
    InvalidWebhookUrl,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct JobItem {
    pub id: i64,
    pub queue: String,
    pub handler: String,
    pub payload: Value,
    pub status: String,
    pub attempts: i64,
    pub max_attempts: i64,
    pub run_at: i64,
    pub last_error: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct JobStats {
    pub pending: i64,
    pub running: i64,
    pub completed: i64,
    pub failed: i64,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct WebhookRecord {
    pub id: i64,
    pub name: String,
    pub kind: String,
    pub events: Vec<String>,
    pub enabled: bool,
    pub created_at: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct AuditEntry {
    pub id: i64,
    pub user_name: String,
    pub user_email: String,
    pub user_role: String,
    pub action: String,
    pub summary: String,
    pub created_at: String,
}

#[derive(Debug, Clone, Serialize)]
pub struct ErrorLogEntry {
    pub id: i64,
    pub level: String,
    pub source: String,
    pub message: String,
    pub context_json: String,
    pub ip: String,
    pub created_at: String,
}

#[derive(Clone)]
pub struct JobsService {
    db: WarpDb,
    http: reqwest::Client,
}

impl JobsService {
    pub fn new(db: WarpDb) -> Self {
        let http = reqwest::Client::builder()
            .timeout(std::time::Duration::from_secs(8))
            .build()
            .unwrap_or_default();
        Self { db, http }
    }

    // ------------------------------------------------------------------------
    // Background Job Queue (`app_jobs`)
    // ------------------------------------------------------------------------

    pub fn dispatch(
        &self,
        handler: &str,
        payload: &Value,
        delay_seconds: i64,
        queue: &str,
        max_attempts: i64,
    ) -> Result<i64, JobsError> {
        let now = chrono::Utc::now();
        let run_at = now.timestamp() + delay_seconds.max(0);
        let iso = now.to_rfc3339();
        let conn = self.db.conn()?;
        conn.execute(
            "INSERT INTO app_jobs (queue, handler, payload_json, status, attempts, max_attempts, run_at, created_at, updated_at)
             VALUES (?1, ?2, ?3, 'pending', 0, ?4, ?5, ?6, ?6)",
            params![
                queue,
                handler,
                serde_json::to_string(payload).unwrap_or_else(|_| "{}".into()),
                max_attempts.max(1),
                run_at,
                iso
            ],
        )?;
        Ok(conn.last_insert_rowid())
    }

    pub fn claim_pending(&self, queue: &str, limit: usize) -> Result<Vec<JobItem>, JobsError> {
        let now = chrono::Utc::now().timestamp();
        let iso = chrono::Utc::now().to_rfc3339();
        let mut conn = self.db.conn()?;
        let tx = conn.transaction()?;

        let mut stmt = tx.prepare(
            "SELECT id, queue, handler, payload_json, status, attempts, max_attempts, run_at, last_error
             FROM app_jobs
             WHERE queue = ?1 AND status = 'pending' AND run_at <= ?2
             ORDER BY run_at ASC, id ASC
             LIMIT ?3",
        )?;
        let rows: Vec<JobItem> = stmt
            .query_map(params![queue, now, limit.clamp(1, 100) as i64], |r| {
                let raw: String = r.get(3)?;
                Ok(JobItem {
                    id: r.get(0)?,
                    queue: r.get(1)?,
                    handler: r.get(2)?,
                    payload: serde_json::from_str(&raw).unwrap_or_else(|_| json!({})),
                    status: r.get(4)?,
                    attempts: r.get(5)?,
                    max_attempts: r.get(6)?,
                    run_at: r.get(7)?,
                    last_error: r.get(8)?,
                })
            })?
            .collect::<Result<Vec<_>, _>>()?;
        drop(stmt);

        for job in &rows {
            tx.execute(
                "UPDATE app_jobs SET status = 'running', attempts = attempts + 1, updated_at = ?1 WHERE id = ?2",
                params![iso, job.id],
            )?;
        }
        tx.commit()?;
        Ok(rows)
    }

    pub fn complete_job(&self, job_id: i64) -> Result<(), JobsError> {
        self.db.conn()?.execute(
            "UPDATE app_jobs SET status = 'completed', last_error = '', updated_at = ?1 WHERE id = ?2",
            params![chrono::Utc::now().to_rfc3339(), job_id],
        )?;
        Ok(())
    }

    pub fn fail_job(&self, job_id: i64, error_msg: &str) -> Result<(), JobsError> {
        let now = chrono::Utc::now();
        let conn = self.db.conn()?;
        let (attempts, max_attempts): (i64, i64) = conn.query_row(
            "SELECT attempts, max_attempts FROM app_jobs WHERE id = ?1",
            params![job_id],
            |r| Ok((r.get(0)?, r.get(1)?)),
        )?;
        let next_status = if attempts < max_attempts {
            "pending"
        } else {
            "failed"
        };
        let backoff = 30 * attempts.max(1);
        conn.execute(
            "UPDATE app_jobs SET status = ?1, last_error = ?2, run_at = ?3, updated_at = ?4 WHERE id = ?5",
            params![
                next_status,
                error_msg.chars().take(500).collect::<String>(),
                now.timestamp() + backoff,
                now.to_rfc3339(),
                job_id
            ],
        )?;
        Ok(())
    }

    pub fn stats(&self, queue: Option<&str>) -> Result<JobStats, JobsError> {
        let conn = self.db.conn()?;
        let count_status = |st: &str| -> Result<i64, rusqlite::Error> {
            if let Some(q) = queue {
                conn.query_row(
                    "SELECT COUNT(*) FROM app_jobs WHERE queue = ?1 AND status = ?2",
                    params![q, st],
                    |r| r.get(0),
                )
            } else {
                conn.query_row(
                    "SELECT COUNT(*) FROM app_jobs WHERE status = ?1",
                    params![st],
                    |r| r.get(0),
                )
            }
        };
        Ok(JobStats {
            pending: count_status("pending")?,
            running: count_status("running")?,
            completed: count_status("completed")?,
            failed: count_status("failed")?,
        })
    }

    pub fn retry_failed(&self, queue: Option<&str>) -> Result<usize, JobsError> {
        let now = chrono::Utc::now();
        let conn = self.db.conn()?;
        let n = if let Some(q) = queue {
            conn.execute(
                "UPDATE app_jobs SET status = 'pending', attempts = 0, run_at = ?1, updated_at = ?2 WHERE queue = ?3 AND status = 'failed'",
                params![now.timestamp(), now.to_rfc3339(), q],
            )?
        } else {
            conn.execute(
                "UPDATE app_jobs SET status = 'pending', attempts = 0, run_at = ?1, updated_at = ?2 WHERE status = 'failed'",
                params![now.timestamp(), now.to_rfc3339()],
            )?
        };
        Ok(n)
    }

    // ------------------------------------------------------------------------
    // Native Discord- & Generische Webhooks (verschlüsselte URLs & Secrets)
    // ------------------------------------------------------------------------

    pub fn register_webhook(
        &self,
        name: &str,
        kind: &str,
        url: &str,
        secret: &str,
        events: &[String],
    ) -> Result<i64, JobsError> {
        let clean_url = url.trim();
        if !clean_url.starts_with("https://") && !clean_url.starts_with("http://") {
            return Err(JobsError::InvalidWebhookUrl);
        }
        let mk = self.db.master_key();
        let url_enc = encrypt_v2(clean_url, mk, "webhook:url")?;
        let secret_enc = if secret.trim().is_empty() {
            String::new()
        } else {
            encrypt_v2(secret.trim(), mk, "webhook:secret")?
        };
        let now = chrono::Utc::now().to_rfc3339();
        let conn = self.db.conn()?;
        conn.execute(
            "INSERT INTO webhooks (name, kind, url_enc, secret_enc, events_json, enabled, created_at, updated_at)
             VALUES (?1, ?2, ?3, ?4, ?5, 1, ?6, ?6)",
            params![
                name.trim(),
                kind,
                url_enc,
                secret_enc,
                serde_json::to_string(events).unwrap_or_else(|_| "[]".into()),
                now
            ],
        )?;
        Ok(conn.last_insert_rowid())
    }

    pub fn list_webhooks(&self) -> Result<Vec<WebhookRecord>, JobsError> {
        let conn = self.db.conn()?;
        let mut stmt = conn.prepare(
            "SELECT id, name, kind, events_json, enabled, created_at FROM webhooks ORDER BY id DESC",
        )?;
        let rows = stmt.query_map([], |r| {
            let ev: String = r.get(3)?;
            Ok(WebhookRecord {
                id: r.get(0)?,
                name: r.get(1)?,
                kind: r.get(2)?,
                events: serde_json::from_str(&ev).unwrap_or_default(),
                enabled: r.get::<_, i64>(4)? != 0,
                created_at: r.get(5)?,
            })
        })?;
        Ok(rows.collect::<Result<Vec<_>, _>>()?)
    }

    /// Formatiert ein `WarpEvent` sicher als Discord-Webhook-Payload (mit `allowed_mentions`-Schutz).
    pub fn build_discord_payload(event: &WarpEvent, role_id: Option<&str>) -> Value {
        let clean_role: Option<String> = role_id
            .map(|r| r.chars().filter(|c| c.is_ascii_digit()).collect::<String>())
            .filter(|r| !r.is_empty());

        let prefix = clean_role
            .as_ref()
            .map(|r| format!("<@&{r}> "))
            .unwrap_or_default();

        let content = format!("{prefix}**{}**\n{}", event.title, event.message);
        let allowed = match clean_role {
            Some(r) => json!({ "roles": [r] }),
            None => json!({ "parse": [] }),
        };

        json!({
            "content": content,
            "allowed_mentions": allowed,
        })
    }

    /// Sendet ein `WarpEvent` an alle passenden aktivierten Webhooks (Discord & Generic).
    pub async fn emit_webhooks(&self, event: &WarpEvent) -> Result<usize, JobsError> {
        let mk = self.db.master_key().clone();
        let targets: Vec<(String, String, String, Vec<String>)> = {
            let conn = self.db.conn()?;
            let mut stmt = conn.prepare(
                "SELECT kind, url_enc, secret_enc, events_json FROM webhooks WHERE enabled = 1",
            )?;
            let rows = stmt.query_map([], |r| {
                let ev: String = r.get(3)?;
                Ok((
                    r.get::<_, String>(0)?,
                    r.get::<_, String>(1)?,
                    r.get::<_, String>(2)?,
                    serde_json::from_str::<Vec<String>>(&ev).unwrap_or_default(),
                ))
            })?;
            rows.collect::<Result<Vec<_>, _>>()?
        };

        let mut sent = 0;
        for (kind, url_enc, secret_enc, events) in targets {
            if !events.is_empty() && !events.iter().any(|e| e == "*" || e == &event.kind) {
                continue;
            }
            let Ok(url) = decrypt_v2(&url_enc, &mk, "webhook:url") else {
                continue;
            };
            let body_val = if kind == "discord" {
                let role_id = self.db.get_setting("discord_role_id").ok().flatten();
                Self::build_discord_payload(event, role_id.as_deref())
            } else {
                serde_json::to_value(event).unwrap_or_else(|_| json!({}))
            };
            let raw_body = serde_json::to_vec(&body_val).unwrap_or_default();

            let mut req = self
                .http
                .post(&url)
                .header("Content-Type", "application/json")
                .header("X-WARP-Event", &event.kind);

            if !secret_enc.is_empty() {
                if let Ok(sec) = decrypt_v2(&secret_enc, &mk, "webhook:secret") {
                    if let Ok(sig) = webhook_hmac_hex(&raw_body, &sec) {
                        req = req.header("X-WARP-Signature", format!("sha256={sig}"));
                    }
                }
            }

            if let Ok(resp) = req.body(raw_body).send().await {
                if resp.status().is_success() {
                    sent += 1;
                }
            }
        }
        Ok(sent)
    }

    // ------------------------------------------------------------------------
    // Audit-Log & Error-Log
    // ------------------------------------------------------------------------

    pub fn log_audit(
        &self,
        user_name: &str,
        user_email: &str,
        user_role: &str,
        action: &str,
        summary: &str,
    ) -> Result<(), JobsError> {
        self.db.conn()?.execute(
            "INSERT INTO audit_log (user_name, user_email, user_role, action, summary, created_at)
             VALUES (?1, ?2, ?3, ?4, ?5, ?6)",
            params![
                user_name,
                user_email,
                user_role,
                action,
                summary,
                chrono::Utc::now().to_rfc3339()
            ],
        )?;
        Ok(())
    }

    pub fn list_audit(&self, limit: usize) -> Result<Vec<AuditEntry>, JobsError> {
        let conn = self.db.conn()?;
        let mut stmt = conn.prepare(
            "SELECT id, user_name, user_email, user_role, action, summary, created_at
             FROM audit_log ORDER BY id DESC LIMIT ?1",
        )?;
        let rows = stmt.query_map(params![limit.clamp(1, 500) as i64], |r| {
            Ok(AuditEntry {
                id: r.get(0)?,
                user_name: r.get(1)?,
                user_email: r.get(2)?,
                user_role: r.get(3)?,
                action: r.get(4)?,
                summary: r.get(5)?,
                created_at: r.get(6)?,
            })
        })?;
        Ok(rows.collect::<Result<Vec<_>, _>>()?)
    }

    pub fn log_error(
        &self,
        level: &str,
        source: &str,
        message: &str,
        context: &Value,
        ip: &str,
    ) -> Result<(), JobsError> {
        self.db.conn()?.execute(
            "INSERT INTO error_logs (level, source, message, context_json, ip, created_at)
             VALUES (?1, ?2, ?3, ?4, ?5, ?6)",
            params![
                level,
                source,
                message,
                serde_json::to_string(context).unwrap_or_else(|_| "{}".into()),
                ip,
                chrono::Utc::now().to_rfc3339()
            ],
        )?;
        Ok(())
    }

    pub fn list_errors(&self, limit: usize) -> Result<Vec<ErrorLogEntry>, JobsError> {
        let conn = self.db.conn()?;
        let mut stmt = conn.prepare(
            "SELECT id, level, source, message, context_json, ip, created_at
             FROM error_logs ORDER BY id DESC LIMIT ?1",
        )?;
        let rows = stmt.query_map(params![limit.clamp(1, 500) as i64], |r| {
            Ok(ErrorLogEntry {
                id: r.get(0)?,
                level: r.get(1)?,
                source: r.get(2)?,
                message: r.get(3)?,
                context_json: r.get(4)?,
                ip: r.get(5)?,
                created_at: r.get(6)?,
            })
        })?;
        Ok(rows.collect::<Result<Vec<_>, _>>()?)
    }
}

/// Erzeugt ein valides, leichtgewichtiges A4-PDF (PDF 1.4, Standard Helvetica) ohne externe Tools.
pub fn build_a4_pdf(title: &str, lines: &[String]) -> Vec<u8> {
    fn escape_pdf_text(s: &str) -> String {
        s.chars()
            .map(|c| match c {
                '\\' => "\\\\".to_string(),
                '(' => "\\(".to_string(),
                ')' => "\\)".to_string(),
                c if c.is_ascii() => c.to_string(),
                'ä' => "ae".to_string(),
                'ö' => "oe".to_string(),
                'ü' => "ue".to_string(),
                'Ä' => "Ae".to_string(),
                'Ö' => "Oe".to_string(),
                'Ü' => "Ue".to_string(),
                'ß' => "ss".to_string(),
                _ => " ".to_string(),
            })
            .collect()
    }

    let mut stream = String::from("BT\n/F1 16 Tf\n50 780 Td\n");
    stream.push_str(&format!("({}) Tj\n", escape_pdf_text(title)));
    stream.push_str("/F1 10 Tf\n0 -24 Td\n");
    for line in lines.iter().take(48) {
        stream.push_str(&format!("({}) Tj\n0 -14 Td\n", escape_pdf_text(line)));
    }
    stream.push_str("ET\n");

    let objects = vec![
        "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n".to_string(),
        "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n".to_string(),
        "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>\nendobj\n".to_string(),
        "4 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n".to_string(),
        format!(
            "5 0 obj\n<< /Length {} >>\nstream\n{}endstream\nendobj\n",
            stream.len(),
            stream
        ),
    ];

    let mut pdf = Vec::new();
    pdf.extend_from_slice(b"%PDF-1.4\n");
    let mut offsets = vec![0usize];
    for obj in &objects {
        offsets.push(pdf.len());
        pdf.extend_from_slice(obj.as_bytes());
    }
    let xref_pos = pdf.len();
    pdf.extend_from_slice(format!("xref\n0 {}\n0000000000 65535 f \n", offsets.len()).as_bytes());
    for off in offsets.iter().skip(1) {
        pdf.extend_from_slice(format!("{off:010} 00000 n \n").as_bytes());
    }
    pdf.extend_from_slice(
        format!(
            "trailer\n<< /Size {} /Root 1 0 R >>\nstartxref\n{}\n%%EOF\n",
            offsets.len(),
            xref_pos
        )
        .as_bytes(),
    );
    pdf
}

#[cfg(test)]
mod tests {
    use super::*;
    use warp_crypto::MasterKey;

    #[test]
    fn job_queue_webhooks_audit_and_pdf() {
        let dir = tempfile::tempdir().unwrap();
        let db = WarpDb::open(dir.path().join("jobs.sqlite"), MasterKey::generate()).unwrap();
        let jobs = JobsService::new(db);

        let jid = jobs
            .dispatch("mail.send", &json!({"to": "test@example.com"}), 0, "default", 2)
            .unwrap();
        let claimed = jobs.claim_pending("default", 10).unwrap();
        assert_eq!(claimed.len(), 1);
        assert_eq!(claimed[0].id, jid);
        jobs.complete_job(jid).unwrap();
        assert_eq!(jobs.stats(None).unwrap().completed, 1);

        // Discord Webhook registrieren (verschlüsselt gespeichert!)
        let wid = jobs
            .register_webhook(
                "Kontakt-Alarm",
                "discord",
                "https://discord.com/api/webhooks/1/secret",
                "",
                &["submission.created".into()],
            )
            .unwrap();
        assert!(wid > 0);
        assert_eq!(jobs.list_webhooks().unwrap().len(), 1);

        let ev = WarpEvent::new("submission.created", "Neue Anfrage", "Hallo Team", json!({}));
        let payload = JobsService::build_discord_payload(&ev, Some("123456"));
        assert_eq!(payload["allowed_mentions"]["roles"][0], "123456");

        // Audit + PDF
        jobs.log_audit("Admin", "a@b.de", "admin", "test", "OK").unwrap();
        assert_eq!(jobs.list_audit(10).unwrap().len(), 1);

        let pdf = build_a4_pdf("WARP Report", &["Zeile 1".into(), "Zeile 2".into()]);
        assert!(pdf.starts_with(b"%PDF-1.4"));
    }
}
