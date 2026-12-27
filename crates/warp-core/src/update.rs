//! Signierte Core-Updates & Integritätsprüfung für die WARP Engine.
//!
//! Stellt sicher, dass:
//! 1. Core-Update-Manifeste kryptografisch per Ed25519 verifiziert werden.
//! 2. Core-Updates NIEMALS Instanzdaten (`storage/`, `data/`, `uploads/`, `.ht_master.key`) überschreiben.

use serde::{Deserialize, Serialize};
use thiserror::Error;
use warp_crypto::{ed25519_verify, sha256_hex};

/// Pfade, die durch ein Core-Update unter keinen Umständen überschrieben werden dürfen.
pub const PROTECTED_INSTANCE_PREFIXES: &[&str] = &[
    "storage/",
    "data/",
    "uploads/",
    "assets/images/",
    "control/",
    ".ht_master.key",
    ".env",
];

#[derive(Debug, Error)]
pub enum UpdateError {
    #[error("Signaturprüfung fehlgeschlagen")]
    InvalidSignature,
    #[error("Update versucht geschützte Instanzdaten zu überschreiben: {0}")]
    ProtectedPathViolation(String),
    #[error("Prüfsummen-Fehler bei Datei: {0}")]
    ChecksumMismatch(String),
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct UpdateFileEntry {
    pub path: String,
    pub sha256: String,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct SignedUpdateManifest {
    pub version: String,
    pub released_at: String,
    pub files: Vec<UpdateFileEntry>,
    pub signature_b64: String,
}

impl SignedUpdateManifest {
    pub fn canonical_payload(&self) -> Vec<u8> {
        let mut s = format!("warp-update:v1:{}:{}\n", self.version, self.released_at);
        for f in &self.files {
            s.push_str(&format!("{}:{}\n", f.path, f.sha256));
        }
        s.into_bytes()
    }

    /// Prüft Ed25519-Signatur UND stellt sicher, dass keine geschützten Instanzpfade enthalten sind.
    pub fn verify(&self, public_key_hex: &str) -> Result<(), UpdateError> {
        let payload = self.canonical_payload();
        ed25519_verify(&payload, &self.signature_b64, public_key_hex)
            .map_err(|_| UpdateError::InvalidSignature)?;

        for f in &self.files {
            let norm = f.path.replace('\\', "/");
            if norm.contains("..") || norm.starts_with('/') {
                return Err(UpdateError::ProtectedPathViolation(f.path.clone()));
            }
            for protected in PROTECTED_INSTANCE_PREFIXES {
                if norm == *protected || norm.starts_with(protected) {
                    return Err(UpdateError::ProtectedPathViolation(f.path.clone()));
                }
            }
        }
        Ok(())
    }

    pub fn verify_file_bytes(&self, rel_path: &str, bytes: &[u8]) -> Result<(), UpdateError> {
        let Some(entry) = self.files.iter().find(|f| f.path == rel_path) else {
            return Err(UpdateError::ChecksumMismatch(rel_path.to_string()));
        };
        let actual = sha256_hex(bytes);
        if actual != entry.sha256 {
            return Err(UpdateError::ChecksumMismatch(rel_path.to_string()));
        }
        Ok(())
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use warp_crypto::{ed25519_generate_keypair, ed25519_sign};

    #[test]
    fn signed_update_verifies_and_blocks_instance_data_overwrite() {
        let (sk, vk) = ed25519_generate_keypair();

        let mut ok_manifest = SignedUpdateManifest {
            version: "3.0.1".into(),
            released_at: "2026-12-27T17:00:00Z".into(),
            files: vec![UpdateFileEntry {
                path: "bin/warp".into(),
                sha256: sha256_hex(b"binary-bytes"),
            }],
            signature_b64: String::new(),
        };
        ok_manifest.signature_b64 = ed25519_sign(&ok_manifest.canonical_payload(), &sk).unwrap();
        assert!(ok_manifest.verify(&vk).is_ok());
        assert!(ok_manifest.verify_file_bytes("bin/warp", b"binary-bytes").is_ok());

        // Versuch, storage/ oder data/ zu überschreiben, muss trotz gültiger Signatur blockiert werden!
        let mut bad_manifest = SignedUpdateManifest {
            version: "3.0.2".into(),
            released_at: "2026-12-27T17:05:00Z".into(),
            files: vec![UpdateFileEntry {
                path: "storage/.ht_warp_vault.sqlite".into(),
                sha256: sha256_hex(b"overwrite"),
            }],
            signature_b64: String::new(),
        };
        bad_manifest.signature_b64 = ed25519_sign(&bad_manifest.canonical_payload(), &sk).unwrap();
        assert!(matches!(
            bad_manifest.verify(&vk),
            Err(UpdateError::ProtectedPathViolation(_))
        ));
    }
}
