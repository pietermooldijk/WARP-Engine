# Gamet Studios WARP Engine (v3.0 — Rust)

Eigenständiges, Rust-basiertes Backend-Framework & Application Kernel für das Gamet-Studios-Ökosystem — **100 % unabhängig von Nordik CMS**.

## Workspace-Struktur

| Crate | Verantwortung |
| :--- | :--- |
| `warp-crypto` | Envelope Encryption (`enc:v2:` HKDF + AES-256-GCM + AAD), Legacy PHP `gs_encrypt`/`gs_decrypt`, HMAC, Argon2id + PHP `$2y$`-bcrypt, RFC 6238 TOTP, Ed25519-Signaturprüfung, `MasterKey` mit `ZeroizeOnDrop` |
| `warp-db` | Gebündeltes SQLite 3 (WAL, Foreign Keys), versionierte Migrationen (`schema_migrations`), transparent verschlüsselte Settings, Queryable Collection Store (`app_records`), TTL-Cache (`app_cache`), `VACUUM INTO`-Backups |
| `warp-auth` | Benutzerverwaltung, DB-Sessions (256-Bit, SHA-256-Hash, Remote-Revoke), RBAC + Scopes, Bearer API-Tokens (`gse_*`), TOTP-2FA, Passwort-Reset, Rate-Limiting, OIDC/PKCE (S256) |
| `warp-core` | App-Registry (`apps/*/manifest.json`), Feature Flags, App-Settings, Wartungsmodus, Redirect-Engine (301/302/307/308 + Zielvalidierung + Schleifenerkennung), System-Events |
| `warp-jobs` | Background-Job-Queue (`app_jobs`), native Discord-Webhooks & HMAC-signierte Webhooks (verschlüsselte URLs/Secrets), Audit-Log, Error-Log, reiner Rust A4-PDF-Generator |
| `warp-media` | Magic-Byte-Validierung, Bildverarbeitung (Resize, Thumbnails, WebP/PNG/JPEG, Transparenz, EXIF-Stripping), FFmpeg-Fähigkeitserkennung, Upload-Registry |
| `warp-migrate` | Versioniertes Datenmigrationstool mit Pre-Flight-Check, `VACUUM INTO`-Backup + SHA-256, In-Memory Re-Encryption sensibler Settings, Integritätsprüfung & atomarem Rollback |
| `warp-http` | Axum HTTP-Server, versionierte `/api/v1/*`-API, 100 % Legacy-kompatibler `/api/app.php`-Router, `/r/*`-Redirect-Handler & zustandsloser Bridge-Runner (`stdin`/`stdout` JSON) |
| `warp-cli` | Einheitliches Binary `warp` (`serve`, `bridge`, `migrate`, `backup`, `health`, `user:create`) |

## Build & Tests

```bash
cd warp-engine
cargo test --workspace --offline
```
