//! `warp-crypto`: Kryptografie, Key-Management, Passwort-Hashing, TOTP & Signaturprüfung.
//!
//! - Envelope Encryption (`enc:v2:`) mit HKDF-SHA256 + AES-256-GCM + AAD
//! - 100 % Legacy-Kompatibilität zu PHP `gs_encrypt`/`gs_decrypt` & `gs_hmac_sign`/`gs_hmac_verify`
//! - Passwort-Verifikation für PHP `$2y$`-bcrypt + Argon2id-Upgrade
//! - RFC 6238 TOTP (SHA-1, 6 Stellen, 30s, Base32) kompatibel zu `gs_totp_*`
//! - Ed25519-Signaturprüfung für Core-Updates & Integritäts-Manifeste
//! - Sicheres Master-Key-Management mit `ZeroizeOnDrop`

use aes_gcm::{
    aead::{Aead, KeyInit, Payload},
    Aes256Gcm, Nonce,
};
use argon2::{
    password_hash::{PasswordHash, PasswordHasher, PasswordVerifier, SaltString},
    Argon2,
};
use base64::{
    engine::general_purpose::{STANDARD as B64_STD, URL_SAFE_NO_PAD as B64_URL},
    Engine,
};
use data_encoding::BASE32_NOPAD;
use ed25519_dalek::{Signature, Signer, SigningKey, Verifier, VerifyingKey};
use hkdf::Hkdf;
use hmac::{Hmac, Mac};
use rand::RngCore;
use serde_json::Value;
use sha1::Sha1;
use sha2::{Digest, Sha256};
use std::path::Path;
use thiserror::Error;
use zeroize::{Zeroize, ZeroizeOnDrop};

type HmacSha256 = Hmac<Sha256>;
type HmacSha1 = Hmac<Sha1>;

#[derive(Debug, Error)]
pub enum CryptoError {
    #[error("Verschlüsselung fehlgeschlagen")]
    EncryptFailed,
    #[error("Entschlüsselung fehlgeschlagen oder Daten manipuliert")]
    DecryptFailed,
    #[error("Ungültiges Token- oder Signaturformat")]
    InvalidToken,
    #[error("Passwort-Hashing fehlgeschlagen")]
    PasswordHashFailed,
    #[error("Ungültiger Master-Key")]
    InvalidMasterKey,
    #[error("Ungültige Ed25519-Signatur oder Schlüssel")]
    InvalidSignature,
    #[error("E/A-Fehler beim Key-Management: {0}")]
    Io(#[from] std::io::Error),
}

/// 256-Bit Master-Key (KEK) — wird beim Drop sicher aus dem RAM gelöscht (`ZeroizeOnDrop`).
#[derive(Clone, Zeroize, ZeroizeOnDrop)]
pub struct MasterKey([u8; 32]);

impl MasterKey {
    pub fn generate() -> Self {
        let mut key = [0u8; 32];
        rand::thread_rng().fill_bytes(&mut key);
        Self(key)
    }

    pub fn from_bytes(bytes: [u8; 32]) -> Self {
        Self(bytes)
    }

    pub fn from_hex(hex_str: &str) -> Result<Self, CryptoError> {
        let raw = hex::decode(hex_str.trim()).map_err(|_| CryptoError::InvalidMasterKey)?;
        if raw.len() != 32 {
            return Err(CryptoError::InvalidMasterKey);
        }
        let mut arr = [0u8; 32];
        arr.copy_from_slice(&raw);
        Ok(Self(arr))
    }

    pub fn to_hex(&self) -> String {
        hex::encode(self.0)
    }

    pub fn as_bytes(&self) -> &[u8; 32] {
        &self.0
    }

    /// Lädt den Master-Key bevorzugt aus `WARP_MASTER_KEY` (Hex) oder aus `key_file`.
    /// Existiert weder Env-Var noch Datei, wird ein neuer 256-Bit-Key sicher mit `0600` angelegt.
    pub fn load_or_create(key_file: &Path) -> Result<Self, CryptoError> {
        if let Ok(env_val) = std::env::var("WARP_MASTER_KEY") {
            if !env_val.trim().is_empty() {
                return Self::from_hex(&env_val);
            }
        }
        if key_file.is_file() {
            let content = std::fs::read_to_string(key_file)?;
            return Self::from_hex(&content);
        }
        if let Some(parent) = key_file.parent() {
            std::fs::create_dir_all(parent)?;
        }
        let key = Self::generate();
        std::fs::write(key_file, key.to_hex())?;
        #[cfg(unix)]
        {
            use std::os::unix::fs::PermissionsExt;
            let _ = std::fs::set_permissions(key_file, std::fs::Permissions::from_mode(0o600));
        }
        Ok(key)
    }
}

/// Envelope Encryption (`enc:v2:<b64url(iv[12] || ct || tag[16])>`):
/// HKDF-SHA256 leitet einen kontextgebundenen DEK ab; AAD verhindert Ciphertext-Swapping.
pub fn encrypt_v2(
    plaintext: &str,
    master_key: &MasterKey,
    context_aad: &str,
) -> Result<String, CryptoError> {
    let hk = Hkdf::<Sha256>::new(Some(b"warp-engine-v2-aead"), master_key.as_bytes());
    let mut dek = [0u8; 32];
    hk.expand(context_aad.as_bytes(), &mut dek)
        .map_err(|_| CryptoError::EncryptFailed)?;

    let cipher = Aes256Gcm::new_from_slice(&dek).map_err(|_| CryptoError::EncryptFailed)?;
    dek.zeroize();

    let mut iv = [0u8; 12];
    rand::thread_rng().fill_bytes(&mut iv);

    let ct_and_tag = cipher
        .encrypt(
            Nonce::from_slice(&iv),
            Payload {
                msg: plaintext.as_bytes(),
                aad: context_aad.as_bytes(),
            },
        )
        .map_err(|_| CryptoError::EncryptFailed)?;

    let mut out = Vec::with_capacity(12 + ct_and_tag.len());
    out.extend_from_slice(&iv);
    out.extend_from_slice(&ct_and_tag);

    Ok(format!("enc:v2:{}", B64_URL.encode(out)))
}

pub fn decrypt_v2(
    encoded: &str,
    master_key: &MasterKey,
    context_aad: &str,
) -> Result<String, CryptoError> {
    let payload_b64 = encoded
        .strip_prefix("enc:v2:")
        .ok_or(CryptoError::DecryptFailed)?;
    let raw = B64_URL
        .decode(payload_b64)
        .map_err(|_| CryptoError::DecryptFailed)?;
    if raw.len() < 28 {
        return Err(CryptoError::DecryptFailed);
    }

    let hk = Hkdf::<Sha256>::new(Some(b"warp-engine-v2-aead"), master_key.as_bytes());
    let mut dek = [0u8; 32];
    hk.expand(context_aad.as_bytes(), &mut dek)
        .map_err(|_| CryptoError::DecryptFailed)?;

    let cipher = Aes256Gcm::new_from_slice(&dek).map_err(|_| CryptoError::DecryptFailed)?;
    dek.zeroize();

    let plain = cipher
        .decrypt(
            Nonce::from_slice(&raw[0..12]),
            Payload {
                msg: &raw[12..],
                aad: context_aad.as_bytes(),
            },
        )
        .map_err(|_| CryptoError::DecryptFailed)?;

    String::from_utf8(plain).map_err(|_| CryptoError::DecryptFailed)
}

pub fn is_encrypted_v2(val: &str) -> bool {
    val.starts_with("enc:v2:")
}

/// 100 % kompatibel zu PHP `gs_encrypt($plain, $secret)` (`base64(iv[12] || tag[16] || ct)`).
pub fn encrypt_legacy_php(plaintext: &str, secret: &str) -> Result<String, CryptoError> {
    let key = Sha256::digest(secret.as_bytes());
    let cipher = Aes256Gcm::new_from_slice(&key).map_err(|_| CryptoError::EncryptFailed)?;

    let mut iv = [0u8; 12];
    rand::thread_rng().fill_bytes(&mut iv);
    let ct_and_tag = cipher
        .encrypt(Nonce::from_slice(&iv), plaintext.as_bytes())
        .map_err(|_| CryptoError::EncryptFailed)?;

    let tag_start = ct_and_tag.len() - 16;
    let mut combined = Vec::with_capacity(12 + 16 + tag_start);
    combined.extend_from_slice(&iv);
    combined.extend_from_slice(&ct_and_tag[tag_start..]);
    combined.extend_from_slice(&ct_and_tag[..tag_start]);

    Ok(B64_STD.encode(combined))
}

/// 100 % kompatibel zu PHP `gs_decrypt($encoded, $secret)`.
pub fn decrypt_legacy_php(encoded: &str, secret: &str) -> Result<String, CryptoError> {
    let raw = B64_STD
        .decode(encoded.trim())
        .map_err(|_| CryptoError::DecryptFailed)?;
    if raw.len() < 28 {
        return Err(CryptoError::DecryptFailed);
    }

    let iv = &raw[0..12];
    let tag = &raw[12..28];
    let ct = &raw[28..];

    let mut ct_and_tag = Vec::with_capacity(ct.len() + 16);
    ct_and_tag.extend_from_slice(ct);
    ct_and_tag.extend_from_slice(tag);

    let key = Sha256::digest(secret.as_bytes());
    let cipher = Aes256Gcm::new_from_slice(&key).map_err(|_| CryptoError::DecryptFailed)?;
    let plain = cipher
        .decrypt(Nonce::from_slice(iv), ct_and_tag.as_slice())
        .map_err(|_| CryptoError::DecryptFailed)?;

    String::from_utf8(plain).map_err(|_| CryptoError::DecryptFailed)
}

/// 100 % kompatibel zu PHP `gs_hmac_sign($payload, $secret, $ttlSeconds)`.
pub fn hmac_sign(mut payload: Value, secret: &str, ttl_seconds: i64) -> Result<String, CryptoError> {
    let exp = chrono::Utc::now().timestamp() + ttl_seconds.max(1);
    let obj = payload.as_object_mut().ok_or(CryptoError::InvalidToken)?;
    obj.insert("_exp".to_string(), Value::from(exp));

    let json = serde_json::to_string(&payload).map_err(|_| CryptoError::InvalidToken)?;
    let b64 = B64_URL.encode(json.as_bytes());

    let mut mac = <HmacSha256 as Mac>::new_from_slice(secret.as_bytes())
        .map_err(|_| CryptoError::InvalidToken)?;
    mac.update(b64.as_bytes());
    let sig_hex = hex::encode(mac.finalize().into_bytes());

    Ok(format!("{b64}.{sig_hex}"))
}

/// 100 % kompatibel zu PHP `gs_hmac_verify($token, $secret)`.
pub fn hmac_verify(token: &str, secret: &str) -> Result<Value, CryptoError> {
    let (b64, sig_hex) = token.split_once('.').ok_or(CryptoError::InvalidToken)?;
    let sig_bytes = hex::decode(sig_hex).map_err(|_| CryptoError::InvalidToken)?;

    let mut mac = <HmacSha256 as Mac>::new_from_slice(secret.as_bytes())
        .map_err(|_| CryptoError::InvalidToken)?;
    mac.update(b64.as_bytes());
    mac.verify_slice(&sig_bytes)
        .map_err(|_| CryptoError::InvalidToken)?;

    let json_bytes = B64_URL.decode(b64).map_err(|_| CryptoError::InvalidToken)?;
    let val: Value = serde_json::from_slice(&json_bytes).map_err(|_| CryptoError::InvalidToken)?;
    let exp = val.get("_exp").and_then(|v| v.as_i64()).unwrap_or(0);
    if exp < chrono::Utc::now().timestamp() {
        return Err(CryptoError::InvalidToken);
    }
    Ok(val)
}

/// Webhook-Signatur (HMAC-SHA256 Hex) für ausgehende & eingehende Webhooks.
pub fn webhook_hmac_hex(raw_body: &[u8], secret: &str) -> Result<String, CryptoError> {
    let mut mac = <HmacSha256 as Mac>::new_from_slice(secret.as_bytes())
        .map_err(|_| CryptoError::InvalidToken)?;
    mac.update(raw_body);
    Ok(hex::encode(mac.finalize().into_bytes()))
}

pub fn webhook_hmac_verify(raw_body: &[u8], secret: &str, hex_sig: &str) -> bool {
    let Ok(sig_bytes) = hex::decode(hex_sig.trim()) else {
        return false;
    };
    let Ok(mut mac) = <HmacSha256 as Mac>::new_from_slice(secret.as_bytes()) else {
        return false;
    };
    mac.update(raw_body);
    mac.verify_slice(&sig_bytes).is_ok()
}

/// Prüft Passwörter gegen Argon2id sowie bestehende PHP-`$2y$`-bcrypt-Hashes.
pub fn verify_password(password: &str, stored_hash: &str) -> bool {
    if stored_hash.starts_with("$argon2") {
        let Ok(parsed) = PasswordHash::new(stored_hash) else {
            return false;
        };
        Argon2::default()
            .verify_password(password.as_bytes(), &parsed)
            .is_ok()
    } else if stored_hash.starts_with("$2y$")
        || stored_hash.starts_with("$2b$")
        || stored_hash.starts_with("$2a$")
    {
        bcrypt::verify(password, stored_hash).unwrap_or(false)
    } else {
        false
    }
}

/// Gibt `true` zurück, wenn der gespeicherte Hash beim Login auf Argon2id aktualisiert werden sollte.
pub fn password_needs_rehash(stored_hash: &str) -> bool {
    !stored_hash.starts_with("$argon2id$")
}

pub fn hash_password(password: &str) -> Result<String, CryptoError> {
    let salt = SaltString::generate(&mut rand::thread_rng());
    Argon2::default()
        .hash_password(password.as_bytes(), &salt)
        .map(|h| h.to_string())
        .map_err(|_| CryptoError::PasswordHashFailed)
}

/// RFC 6238 TOTP (SHA-1, 6 Stellen, 30s-Intervall), 100 % kompatibel zu PHP `gs_totp_*`.
pub fn totp_generate_secret() -> String {
    let mut bytes = [0u8; 20];
    rand::thread_rng().fill_bytes(&mut bytes);
    BASE32_NOPAD.encode(&bytes)
}

pub fn totp_code_for_slice(base32_secret: &str, slice: u64) -> Result<String, CryptoError> {
    let normalized: String = base32_secret
        .chars()
        .filter(|c| !c.is_whitespace() && *c != '=')
        .map(|c| c.to_ascii_uppercase())
        .collect();
    let key = BASE32_NOPAD
        .decode(normalized.as_bytes())
        .map_err(|_| CryptoError::InvalidToken)?;

    let mut mac =
        <HmacSha1 as Mac>::new_from_slice(&key).map_err(|_| CryptoError::InvalidToken)?;
    mac.update(&slice.to_be_bytes());
    let hash = mac.finalize().into_bytes();
    let offset = (hash[19] & 0x0f) as usize;
    let code_u32 = (((hash[offset] as u32) & 0x7f) << 24)
        | ((hash[offset + 1] as u32) << 16)
        | ((hash[offset + 2] as u32) << 8)
        | (hash[offset + 3] as u32);
    Ok(format!("{:06}", code_u32 % 1_000_000))
}

pub fn totp_verify(base32_secret: &str, code: &str, window: i64) -> bool {
    let clean: String = code.chars().filter(|c| c.is_ascii_digit()).collect();
    if clean.len() != 6 {
        return false;
    }
    let now_slice = (chrono::Utc::now().timestamp().max(0) as u64) / 30;
    let w = window.clamp(0, 3);
    for delta in -w..=w {
        let Some(slice) = now_slice.checked_add_signed(delta) else {
            continue;
        };
        if let Ok(expected) = totp_code_for_slice(base32_secret, slice) {
            if constant_time_eq(expected.as_bytes(), clean.as_bytes()) {
                return true;
            }
        }
    }
    false
}

/// Ed25519-Signaturprüfung für Core-Updates & Integritäts-Manifeste.
pub fn ed25519_generate_keypair() -> (String, String) {
    let mut seed = [0u8; 32];
    rand::thread_rng().fill_bytes(&mut seed);
    let sk = SigningKey::from_bytes(&seed);
    let vk = sk.verifying_key();
    seed.zeroize();
    (hex::encode(sk.to_bytes()), hex::encode(vk.to_bytes()))
}

pub fn ed25519_sign(message: &[u8], signing_key_hex: &str) -> Result<String, CryptoError> {
    let raw = hex::decode(signing_key_hex.trim()).map_err(|_| CryptoError::InvalidSignature)?;
    let arr: [u8; 32] = raw
        .try_into()
        .map_err(|_| CryptoError::InvalidSignature)?;
    let sk = SigningKey::from_bytes(&arr);
    let sig = sk.sign(message);
    Ok(B64_STD.encode(sig.to_bytes()))
}

pub fn ed25519_verify(
    message: &[u8],
    sig_b64: &str,
    verifying_key_hex: &str,
) -> Result<(), CryptoError> {
    let vk_raw = hex::decode(verifying_key_hex.trim()).map_err(|_| CryptoError::InvalidSignature)?;
    let vk_arr: [u8; 32] = vk_raw
        .try_into()
        .map_err(|_| CryptoError::InvalidSignature)?;
    let vk = VerifyingKey::from_bytes(&vk_arr).map_err(|_| CryptoError::InvalidSignature)?;

    let sig_raw = B64_STD
        .decode(sig_b64.trim())
        .map_err(|_| CryptoError::InvalidSignature)?;
    let sig_arr: [u8; 64] = sig_raw
        .try_into()
        .map_err(|_| CryptoError::InvalidSignature)?;
    let sig = Signature::from_bytes(&sig_arr);

    vk.verify(message, &sig)
        .map_err(|_| CryptoError::InvalidSignature)
}

pub fn sha256_hex(input: &[u8]) -> String {
    hex::encode(Sha256::digest(input))
}

pub fn random_hex(num_bytes: usize) -> String {
    let mut buf = vec![0u8; num_bytes];
    rand::thread_rng().fill_bytes(&mut buf);
    hex::encode(buf)
}

pub fn random_b64url(num_bytes: usize) -> String {
    let mut buf = vec![0u8; num_bytes];
    rand::thread_rng().fill_bytes(&mut buf);
    B64_URL.encode(buf)
}

pub fn constant_time_eq(a: &[u8], b: &[u8]) -> bool {
    if a.len() != b.len() {
        return false;
    }
    let mut diff = 0u8;
    for (x, y) in a.iter().zip(b.iter()) {
        diff |= x ^ y;
    }
    diff == 0
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn master_key_load_or_create_persists() {
        let dir = tempfile::tempdir().unwrap();
        let path = dir.path().join(".ht_master.key");
        let k1 = MasterKey::load_or_create(&path).unwrap();
        let k2 = MasterKey::load_or_create(&path).unwrap();
        assert_eq!(k1.to_hex(), k2.to_hex());
    }

    #[test]
    fn envelope_v2_and_legacy_php_roundtrip() {
        let mk = MasterKey::generate();
        let enc = encrypt_v2("secret-value", &mk, "setting:smtp_pass").unwrap();
        assert!(is_encrypted_v2(&enc));
        assert_eq!(decrypt_v2(&enc, &mk, "setting:smtp_pass").unwrap(), "secret-value");
        assert!(decrypt_v2(&enc, &mk, "setting:other").is_err());

        let leg = encrypt_legacy_php("legacy-data", "app-secret").unwrap();
        assert_eq!(decrypt_legacy_php(&leg, "app-secret").unwrap(), "legacy-data");
    }

    #[test]
    fn totp_and_ed25519_and_hmac() {
        let secret = totp_generate_secret();
        let now_slice = (chrono::Utc::now().timestamp() as u64) / 30;
        let code = totp_code_for_slice(&secret, now_slice).unwrap();
        assert_eq!(code.len(), 6);
        assert!(totp_verify(&secret, &code, 1));
        assert!(!totp_verify(&secret, "000000", 0) || code == "000000");

        let (sk, vk) = ed25519_generate_keypair();
        let sig = ed25519_sign(b"warp-core-update-v3.0.0", &sk).unwrap();
        assert!(ed25519_verify(b"warp-core-update-v3.0.0", &sig, &vk).is_ok());
        assert!(ed25519_verify(b"tampered-update", &sig, &vk).is_err());

        let tok = hmac_sign(json!({"sub": 42}), "sec", 60).unwrap();
        assert_eq!(hmac_verify(&tok, "sec").unwrap()["sub"], 42);
    }

    #[test]
    fn password_verify_and_rehash_detection() {
        let legacy = bcrypt::hash("pw123456", 4).unwrap().replace("$2b$", "$2y$");
        assert!(verify_password("pw123456", &legacy));
        assert!(password_needs_rehash(&legacy));

        let modern = hash_password("pw123456").unwrap();
        assert!(verify_password("pw123456", &modern));
        assert!(!password_needs_rehash(&modern));
    }
}
