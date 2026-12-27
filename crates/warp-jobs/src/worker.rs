//! Background-Job-Worker & Wartungs-Hygiene für `warp-jobs`.
//!
//! Kann sowohl als periodischer Tokio-Task im Daemon (`warp serve`) als auch
//! on-demand via CLI (`warp jobs:run`) auf Shared Hosting / Plesk Cron ausgeführt werden.

use crate::{smtp, JobsError, JobsService};
use serde::Serialize;
use std::path::Path;
use warp_core::WarpEvent;
use warp_db::WarpDb;

#[derive(Debug, Clone, Serialize)]
pub struct WorkerRunReport {
    pub claimed: usize,
    pub completed: usize,
    pub failed: usize,
}

#[derive(Debug, Clone, Serialize)]
pub struct HygieneReport {
    pub pruned_cache_entries: usize,
    pub pruned_sessions: usize,
    pub backup_created: Option<String>,
    pub rotated_backups_deleted: usize,
}

impl JobsService {
    /// Arbeitet bis zu `limit` fällige Jobs einer Queue ab (eingebaute Handler: `webhook.emit`, `mail.send`, `noop`).
    pub async fn run_pending_jobs(
        &self,
        queue: &str,
        limit: usize,
    ) -> Result<WorkerRunReport, JobsError> {
        let claimed = self.claim_pending(queue, limit)?;
        let mut completed = 0;
        let mut failed = 0;

        for job in &claimed {
            let result: Result<(), String> = match job.handler.as_str() {
                "noop" => Ok(()),
                "webhook.emit" => {
                    match serde_json::from_value::<WarpEvent>(job.payload.clone()) {
                        Ok(ev) => self
                            .emit_webhooks(&ev)
                            .await
                            .map(|_| ())
                            .map_err(|e| e.to_string()),
                        Err(e) => Err(format!("Ungültiges Event-Payload: {e}")),
                    }
                }
                "mail.send" => {
                    let to = job.payload.get("to").and_then(|v| v.as_str()).unwrap_or("");
                    let subject = job
                        .payload
                        .get("subject")
                        .and_then(|v| v.as_str())
                        .unwrap_or("WARP Benachrichtigung");
                    let html = job
                        .payload
                        .get("html")
                        .and_then(|v| v.as_str())
                        .unwrap_or("");
                    let cfg = smtp::SmtpConfig::from_db(&self.db);
                    smtp::send_html_mail(&cfg, to, subject, html)
                        .await
                        .map_err(|e| e.to_string())
                }
                other => Err(format!("Unbekannter Job-Handler: {other}")),
            };

            match result {
                Ok(()) => {
                    let _ = self.complete_job(job.id);
                    completed += 1;
                }
                Err(msg) => {
                    let _ = self.fail_job(job.id, &msg);
                    failed += 1;
                }
            }
        }

        Ok(WorkerRunReport {
            claimed: claimed.len(),
            completed,
            failed,
        })
    }
}

/// Führt Systemhygiene (Cache-Bereinigung, alte widerrufene Sessions, konsistentes Tages-Backup + 14-Tage-Rotation) aus.
pub fn run_maintenance_hygiene(
    db: &WarpDb,
    backup_dir: Option<&Path>,
    keep_days: usize,
) -> Result<HygieneReport, JobsError> {
    let pruned_cache = db.cache_prune()?;

    let cutoff = (chrono::Utc::now() - chrono::Duration::days(7)).to_rfc3339();
    let pruned_sessions = db.conn()?.execute(
        "DELETE FROM user_sessions WHERE revoked_at IS NOT NULL AND revoked_at < ?1",
        rusqlite::params![cutoff],
    )?;

    let mut backup_created = None;
    let mut rotated_deleted = 0;

    if let Some(dir) = backup_dir {
        let _ = std::fs::create_dir_all(dir);
        let today = chrono::Utc::now().format("%Y-%m-%d").to_string();
        let dest = dir.join(format!("db-{today}.sqlite"));
        if !dest.is_file() {
            db.backup_to(&dest)?;
            backup_created = Some(dest.to_string_lossy().to_string());
        }
        // Rotation: älteste `db-*.sqlite` oberhalb von `keep_days` entfernen
        if let Ok(entries) = std::fs::read_dir(dir) {
            let mut backups: Vec<_> = entries
                .flatten()
                .map(|e| e.path())
                .filter(|p| {
                    p.file_name()
                        .and_then(|n| n.to_str())
                        .map(|n| n.starts_with("db-") && n.ends_with(".sqlite"))
                        .unwrap_or(false)
                })
                .collect();
            backups.sort();
            if backups.len() > keep_days {
                let to_remove = backups.len() - keep_days;
                for old in backups.into_iter().take(to_remove) {
                    if std::fs::remove_file(old).is_ok() {
                        rotated_deleted += 1;
                    }
                }
            }
        }
    }

    Ok(HygieneReport {
        pruned_cache_entries: pruned_cache,
        pruned_sessions,
        backup_created,
        rotated_backups_deleted: rotated_deleted,
    })
}
