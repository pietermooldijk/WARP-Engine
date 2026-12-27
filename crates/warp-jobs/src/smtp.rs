//! Nativer Rust SMTP-Client (`lettre` mit `rustls`) für die WARP Engine.
//! Liest SMTP-Zugangsdaten (inkl. verschlüsseltem `smtp_pass`) direkt aus dem `WarpDb`-Vault.

use lettre::{
    message::{header::ContentType, Mailbox},
    transport::smtp::authentication::Credentials,
    AsyncSmtpTransport, AsyncTransport, Message, Tokio1Executor,
};
use thiserror::Error;
use warp_db::WarpDb;

#[derive(Debug, Error)]
pub enum SmtpError {
    #[error("SMTP ist nicht konfiguriert (smtp_host oder smtp_from fehlt)")]
    NotConfigured,
    #[error("Ungültige E-Mail-Adresse: {0}")]
    InvalidAddress(String),
    #[error("E-Mail-Erstellung fehlgeschlagen: {0}")]
    Build(String),
    #[error("SMTP-Versand fehlgeschlagen: {0}")]
    Send(String),
}

#[derive(Debug, Clone)]
pub struct SmtpConfig {
    pub host: String,
    pub port: u16,
    pub user: String,
    pub pass: String,
    pub from: String,
    pub encryption: String,
}

impl SmtpConfig {
    pub fn from_db(db: &WarpDb) -> Self {
        let host = db.get_setting("smtp_host").ok().flatten().unwrap_or_default();
        let port = db
            .get_setting("smtp_port")
            .ok()
            .flatten()
            .and_then(|s| s.parse::<u16>().ok())
            .unwrap_or(587);
        let user = db.get_setting("smtp_user").ok().flatten().unwrap_or_default();
        let pass = db.get_setting("smtp_pass").ok().flatten().unwrap_or_default();
        let from = db.get_setting("smtp_from").ok().flatten().unwrap_or_default();
        let encryption = db
            .get_setting("smtp_encryption")
            .ok()
            .flatten()
            .unwrap_or_else(|| "tls".into());
        Self {
            host,
            port,
            user,
            pass,
            from,
            encryption,
        }
    }

    pub fn is_configured(&self) -> bool {
        !self.host.trim().is_empty() && !self.from.trim().is_empty()
    }
}

pub async fn send_html_mail(
    cfg: &SmtpConfig,
    to: &str,
    subject: &str,
    html_body: &str,
) -> Result<(), SmtpError> {
    if !cfg.is_configured() {
        return Err(SmtpError::NotConfigured);
    }
    let from_mb: Mailbox = cfg
        .from
        .parse()
        .map_err(|_| SmtpError::InvalidAddress(cfg.from.clone()))?;
    let to_mb: Mailbox = to
        .parse()
        .map_err(|_| SmtpError::InvalidAddress(to.to_string()))?;

    let email = Message::builder()
        .from(from_mb)
        .to(to_mb)
        .subject(subject)
        .header(ContentType::TEXT_HTML)
        .body(html_body.to_string())
        .map_err(|e| SmtpError::Build(e.to_string()))?;

    let mut builder = match cfg.encryption.to_lowercase().as_str() {
        "ssl" | "smtps" => AsyncSmtpTransport::<Tokio1Executor>::relay(&cfg.host)
            .map_err(|e| SmtpError::Send(e.to_string()))?,
        "none" => AsyncSmtpTransport::<Tokio1Executor>::builder_dangerous(&cfg.host),
        _ => AsyncSmtpTransport::<Tokio1Executor>::starttls_relay(&cfg.host)
            .map_err(|e| SmtpError::Send(e.to_string()))?,
    }
    .port(cfg.port);

    if !cfg.user.is_empty() {
        builder = builder.credentials(Credentials::new(cfg.user.clone(), cfg.pass.clone()));
    }

    let mailer = builder.build();
    mailer
        .send(email)
        .await
        .map_err(|e| SmtpError::Send(e.to_string()))?;
    Ok(())
}
