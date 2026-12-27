# ARCHITECTURE — Gamet Studios WARP Engine v3 & Nordik CMS v2

## Schichten- und Trennungsprinzip
- **`warp-engine/` (Rust Cargo Workspace, 9 Crates):** Eigenständiges Backend-Framework & Application Kernel ohne jede Nordik-Abhängigkeit.
- **`nordik-cms/` (Rust Plugin + Build-freies Frontend):** Baut einseitig auf `warp-*` auf; keine redundanten Backend-Kernfunktionen.
- **`gametstudios-hub` (Privat, strikt getrennt):** Master Control Hub & Ed25519/RSA-Signaturserver — niemals Bestandteil öffentlicher Pakete.

## Crate-Übersicht
- `warp-crypto`: `MasterKey` (`ZeroizeOnDrop`), Envelope AEAD `enc:v2:`, Legacy PHP AES-256-GCM & HMAC, Argon2id + PHP `$2y$`-bcrypt, RFC 6238 TOTP, Ed25519.
- `warp-db`: Gebündeltes SQLite 3 (WAL, Foreign Keys), versionierte `schema_migrations`, verschlüsselte Settings, Collection Store (`app_records`), TTL-Cache, `VACUUM INTO`-Backups.
- `warp-auth`: Lokale User, DB-Sessions (SHA-256-Hash, Remote-Revoke), RBAC + Scopes, Bearer API-Tokens (`gse_*`), TOTP, Passwort-Reset, Rate-Limiting, OIDC/PKCE (Authentik).
- `warp-core`: App-Registry (`apps/*/manifest.json`), Feature Flags, App-Settings, Redirect-Engine (301/302/307/308 + Loop-Erkennung), signierte Core-Updates (`SignedUpdateManifest`).
- `warp-jobs`: Background-Job-Queue (`app_jobs`), nativer SMTP-Client (`lettre`), Discord-/HMAC-Webhooks (verschlüsselte URLs), Audit-/Error-Logs, A4-PDF.
- `warp-media`: Magic-Byte-Validierung, Bildverarbeitung (Resize, Thumbnails, WebP/PNG/JPEG, EXIF-Strip), FFmpeg-Fähigkeitserkennung.
- `warp-migrate`: Rollback-sicheres Datenmigrationstool mit Pre-Flight-Check, `VACUUM INTO`-Backup & In-Memory Re-Encryption.
- `warp-http` & `warp-cli`: Axum HTTP-Server (`/api/v1/*`, SSE, `/r/*`, Legacy `/api/app.php`, `/api/submit.php`, `/api/oidc.php`, Clean-URLs & 403-Security-Guard), Bridge-Runner (`stdin`/`stdout` JSON) & einheitliches `warp`-Binary.

Siehe auch [ADR-0001](adr/0001-rust-workspace-and-hosting-modes.md).
