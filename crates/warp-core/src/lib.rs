//! `warp-core`: Application Kernel der WARP Engine (100 % unabhängig von Nordik CMS).
//!
//! - Konfiguration & Wartungsmodus
//! - App-Registry & Manifest-Discovery (`apps/*/manifest.json`)
//! - Feature Flags & App-spezifische Settings
//! - Redirect-Engine (301/302/307/308, interne/externe & mehrsprachige Ziele, Schleifenerkennung)
//! - Typisierte System-Events (für Webhooks, Discord & Audit)

pub mod update;

use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use std::collections::HashSet;
use std::path::{Path, PathBuf};
use thiserror::Error;
use warp_db::{DbError, WarpDb};

pub const ENGINE_NAME: &str = "Gamet Studios WARP Engine";
pub const ENGINE_VERSION: &str = env!("CARGO_PKG_VERSION");

#[derive(Debug, Error)]
pub enum CoreError {
    #[error("Datenbankfehler: {0}")]
    Db(#[from] DbError),
    #[error("Ungültige Weiterleitung: {0}")]
    InvalidRedirect(String),
    #[error("Weiterleitungsschleife erkannt: {0}")]
    RedirectLoop(String),
}

#[derive(Debug, Clone)]
pub struct WarpConfig {
    pub db_path: PathBuf,
    pub master_key_path: PathBuf,
    pub apps_dir: PathBuf,
    pub uploads_dir: PathBuf,
    pub static_root: Option<PathBuf>,
    pub bind_addr: String,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct AppManifest {
    pub slug: String,
    pub name: String,
    pub version: String,
    pub description: String,
    pub entry: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub api: Option<String>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct RedirectRule {
    pub slug: String,
    pub target: String,
    #[serde(default = "default_status_code")]
    pub status_code: u16,
    #[serde(default = "default_true")]
    pub active: bool,
    #[serde(default)]
    pub label: String,
    #[serde(default)]
    pub note: String,
    #[serde(default)]
    pub locale: Option<String>,
    #[serde(default)]
    pub hits: u64,
    #[serde(default)]
    pub last_hit_at: Option<String>,
}

fn default_status_code() -> u16 {
    302
}

fn default_true() -> bool {
    true
}

#[derive(Debug, Clone, Serialize)]
pub struct ResolvedRedirect {
    pub slug: String,
    pub target: String,
    pub status_code: u16,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct WarpEvent {
    pub kind: String,
    pub title: String,
    pub message: String,
    pub payload: Value,
    pub occurred_at: String,
}

impl WarpEvent {
    pub fn new(kind: impl Into<String>, title: impl Into<String>, message: impl Into<String>, payload: Value) -> Self {
        Self {
            kind: kind.into(),
            title: title.into(),
            message: message.into(),
            payload,
            occurred_at: chrono::Utc::now().to_rfc3339(),
        }
    }
}

#[derive(Clone)]
pub struct CoreService {
    db: WarpDb,
    apps_dir: PathBuf,
}

impl CoreService {
    pub fn new(db: WarpDb, apps_dir: PathBuf) -> Self {
        Self { db, apps_dir }
    }

    pub fn discover_apps(&self) -> Vec<AppManifest> {
        discover_apps_in(&self.apps_dir)
    }

    // ------------------------------------------------------------------------
    // Feature Flags & App-Settings
    // ------------------------------------------------------------------------

    pub fn flag_get(&self, name: &str, default: bool) -> bool {
        self.db
            .store_get("_warp_flags", name)
            .ok()
            .flatten()
            .and_then(|r| r.data.get("enabled").and_then(|v| v.as_bool()))
            .unwrap_or(default)
    }

    pub fn flag_set(&self, name: &str, enabled: bool) -> Result<(), CoreError> {
        self.db
            .store_put("_warp_flags", name, &json!({ "enabled": enabled }), None)?;
        Ok(())
    }

    pub fn flags_list(&self) -> Result<Vec<(String, bool)>, CoreError> {
        let items = self.db.store_list("_warp_flags", 500)?;
        Ok(items
            .into_iter()
            .map(|r| {
                let enabled = r.data.get("enabled").and_then(|v| v.as_bool()).unwrap_or(false);
                (r.key, enabled)
            })
            .collect())
    }

    pub fn maintenance_mode(&self) -> bool {
        self.flag_get("maintenance_mode", false)
    }

    pub fn app_setting_set(&self, app_slug: &str, key: &str, val: Value) -> Result<(), CoreError> {
        let ns = format!("_app_cfg_{app_slug}");
        self.db.store_put(&ns, key, &json!({ "value": val }), None)?;
        Ok(())
    }

    pub fn app_setting_get(&self, app_slug: &str, key: &str) -> Option<Value> {
        let ns = format!("_app_cfg_{app_slug}");
        self.db
            .store_get(&ns, key)
            .ok()
            .flatten()
            .and_then(|r| r.data.get("value").cloned())
    }

    // ------------------------------------------------------------------------
    // Redirect-Engine (301/302/307/308 + Zielvalidierung + Loop-Erkennung)
    // ------------------------------------------------------------------------

    pub fn normalize_redirect_slug(raw: &str) -> String {
        let trimmed = raw.trim().trim_matches('/');
        let mut out = String::with_capacity(trimmed.len());
        let mut prev_slash = false;
        for c in trimmed.chars() {
            if c == '/' {
                if !prev_slash {
                    out.push('/');
                    prev_slash = true;
                }
            } else {
                out.push(c);
                prev_slash = false;
            }
        }
        out
    }

    pub fn validate_redirect_target(target: &str) -> Result<String, CoreError> {
        let t = target.trim();
        if t.is_empty() {
            return Err(CoreError::InvalidRedirect("Ziel-URL darf nicht leer sein.".into()));
        }
        if t.contains('\r') || t.contains('\n') {
            return Err(CoreError::InvalidRedirect("Header-Injection im Ziel unzulässig.".into()));
        }
        let is_internal = t.starts_with('/') && !t.starts_with("//");
        let is_http = t.starts_with("https://") || t.starts_with("http://");
        if !is_internal && !is_http {
            return Err(CoreError::InvalidRedirect(
                "Ziel muss eine interne Route (/...) oder http(s):// URL sein.".into(),
            ));
        }
        Ok(t.to_string())
    }

    pub fn save_redirect(&self, mut rule: RedirectRule) -> Result<RedirectRule, CoreError> {
        let slug = Self::normalize_redirect_slug(&rule.slug);
        if slug.is_empty() {
            return Err(CoreError::InvalidRedirect("Slug darf nicht leer sein.".into()));
        }
        let target = Self::validate_redirect_target(&rule.target)?;
        if !matches!(rule.status_code, 301 | 302 | 307 | 308) {
            return Err(CoreError::InvalidRedirect(
                "Statuscode muss 301, 302, 307 oder 308 sein.".into(),
            ));
        }
        rule.slug = slug.clone();
        rule.target = target.clone();

        // Schleifenerkennung bei internen Zielen
        if target.starts_with('/') {
            let mut visited = HashSet::new();
            visited.insert(slug.to_lowercase());
            let mut next_slug = Self::normalize_redirect_slug(&target);
            for _ in 0..10 {
                let lower = next_slug.to_lowercase();
                if visited.contains(&lower) {
                    return Err(CoreError::RedirectLoop(format!("{slug} -> {target}")));
                }
                visited.insert(lower);
                if let Some(existing) = self.get_redirect(&next_slug)? {
                    if existing.active && existing.target.starts_with('/') {
                        next_slug = Self::normalize_redirect_slug(&existing.target);
                        continue;
                    }
                }
                break;
            }
        }

        let val = serde_json::to_value(&rule).unwrap_or_else(|_| json!({}));
        self.db.store_put("redirects", &slug, &val, None)?;
        Ok(rule)
    }

    pub fn delete_redirect(&self, slug: &str) -> Result<bool, CoreError> {
        let norm = Self::normalize_redirect_slug(slug);
        if norm.is_empty() {
            return Ok(false);
        }
        let mut deleted = self.db.store_delete("redirects", &norm)?;
        if !deleted {
            let lower = norm.to_lowercase();
            if lower != norm {
                deleted = self.db.store_delete("redirects", &lower)?;
            }
        }
        Ok(deleted)
    }

    pub fn get_redirect(&self, slug: &str) -> Result<Option<RedirectRule>, CoreError> {
        let norm = Self::normalize_redirect_slug(slug);
        if norm.is_empty() {
            return Ok(None);
        }
        if let Some(rec) = self.db.store_get("redirects", &norm)? {
            return Ok(serde_json::from_value(rec.data).ok());
        }
        // Case-insensitive Fallback kompatibel zu redirect.php
        let lower = norm.to_lowercase();
        if lower != norm {
            if let Some(rec) = self.db.store_get("redirects", &lower)? {
                return Ok(serde_json::from_value(rec.data).ok());
            }
        }
        Ok(None)
    }

    pub fn resolve_redirect(&self, slug: &str) -> Result<Option<ResolvedRedirect>, CoreError> {
        let Some(mut rule) = self.get_redirect(slug)? else {
            return Ok(None);
        };
        if !rule.active {
            return Ok(None);
        }
        rule.hits = rule.hits.saturating_add(1);
        rule.last_hit_at = Some(chrono::Utc::now().to_rfc3339());
        if let Ok(val) = serde_json::to_value(&rule) {
            let _ = self.db.store_put("redirects", &rule.slug, &val, None);
        }
        Ok(Some(ResolvedRedirect {
            slug: rule.slug,
            target: rule.target,
            status_code: rule.status_code,
        }))
    }
}

pub fn discover_apps_in(apps_dir: &Path) -> Vec<AppManifest> {
    let mut out = Vec::new();
    let Ok(entries) = std::fs::read_dir(apps_dir) else {
        return out;
    };
    for entry in entries.flatten() {
        let path = entry.path();
        if !path.is_dir() {
            continue;
        }
        let Some(slug) = path.file_name().and_then(|s| s.to_str()) else {
            continue;
        };
        if !slug
            .chars()
            .all(|c| c.is_ascii_lowercase() || c.is_ascii_digit() || c == '-' || c == '_')
        {
            continue;
        }
        let Ok(raw) = std::fs::read_to_string(path.join("manifest.json")) else {
            continue;
        };
        let Ok(val) = serde_json::from_str::<Value>(&raw) else {
            continue;
        };
        out.push(AppManifest {
            slug: slug.to_string(),
            name: val.get("name").and_then(|v| v.as_str()).unwrap_or(slug).to_string(),
            version: val.get("version").and_then(|v| v.as_str()).unwrap_or("1.0.0").to_string(),
            description: val.get("description").and_then(|v| v.as_str()).unwrap_or("").to_string(),
            entry: val
                .get("entry")
                .and_then(|v| v.as_str())
                .map(String::from)
                .unwrap_or_else(|| format!("/apps/{slug}/")),
            api: val.get("api").and_then(|v| v.as_str()).map(String::from),
        });
    }
    out.sort_by(|a, b| a.slug.cmp(&b.slug));
    out
}

#[cfg(test)]
mod tests {
    use super::*;
    use warp_crypto::MasterKey;

    #[test]
    fn redirects_loop_detection_and_flags() {
        let dir = tempfile::tempdir().unwrap();
        let db = WarpDb::open(dir.path().join("core.sqlite"), MasterKey::generate()).unwrap();
        let core = CoreService::new(db, dir.path().to_path_buf());

        core.flag_set("beta_editor", true).unwrap();
        assert!(core.flag_get("beta_editor", false));

        // Gültiger interner Redirect A -> /b
        core.save_redirect(RedirectRule {
            slug: "a".into(),
            target: "/b".into(),
            status_code: 301,
            active: true,
            label: "A nach B".into(),
            note: String::new(),
            locale: Some("de".into()),
            hits: 0,
            last_hit_at: None,
        })
        .unwrap();

        // Schleife B -> /a muss blockiert werden!
        let loop_err = core.save_redirect(RedirectRule {
            slug: "b".into(),
            target: "/a".into(),
            status_code: 302,
            active: true,
            label: "Loop".into(),
            note: String::new(),
            locale: None,
            hits: 0,
            last_hit_at: None,
        });
        assert!(matches!(loop_err, Err(CoreError::RedirectLoop(_))));

        // Resolve zählt Hits hoch
        let res = core.resolve_redirect("a").unwrap().unwrap();
        assert_eq!(res.status_code, 301);
        assert_eq!(res.target, "/b");
        assert_eq!(core.get_redirect("a").unwrap().unwrap().hits, 1);
    }
}
