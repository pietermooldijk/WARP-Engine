# CHANGELOG

## v3.0.0-alpha.1 (2026-12-27)
- **WARP Engine v3 (Rust):** Vollständiger Cargo-Workspace (`warp-crypto`, `warp-db`, `warp-auth`, `warp-core`, `warp-jobs`, `warp-media`, `warp-migrate`, `warp-http`, `warp-cli`).
- **Sicherheit:** Envelope AEAD (`enc:v2:`), externes 256-Bit `MasterKey`-Management (`ZeroizeOnDrop`), Argon2id + PHP-`$2y$`-Kompatibilität, RFC 6238 TOTP, Ed25519-signierte Core-Updates, Packaging-Security-Gate.
- **Systemdienste:** Nativer `lettre`-SMTP-Client, OIDC/PKCE (Authentik), Discord- & HMAC-Webhooks, SSE-Event-Stream, Redirect-Engine mit Schleifenerkennung, Magic-Byte-Medien-Engine (WebP/Resize/Thumbnails/EXIF-Strip).
- **Legacy & Hosting:** `/api/app.php`, `/api/submit.php`, `/api/oidc.php`, Clean-URLs & 403-Security-Guard, PHP 8.1–8.5 Bridge & Web-Installer (`bridge/install.php`), Docker/Systemd/Plesk-Proxy-Configs, GitHub Actions Linux-musl Release-Workflow.
- **Nordik CMS v2.0:** Eigenständiges `nordik-cms`-Crate & `nordik`-Server-Binary mit Content-Kernschutz, Markdown-Journal, atomaren Snapshots/Restore und neutralem Starter-Paket.

## [3.0.0-alpha.2] — 2026-12-27
- **Security Hardening:** Globale HTTP-Sicherheitsheader-Middleware (`nosniff`, `SAMEORIGIN`, `Referrer-Policy`, `Permissions-Policy`, `COOP`), direkte `403`-Sperre für `/admin/` und Quellcode-Dateien (`.php`, `.py`, `.rs`, `.toml`, `.bak`), dynamisches `; Secure`-Cookie-Flag hinter HTTPS-Reverse-Proxies (`X-Forwarded-Proto: https`).
- **Routing API:** Neuer authentifizierter Endpunkt `DELETE /api/v1/redirects/*slug` inkl. `CoreService::delete_redirect`.

## [3.0.2] — 2026-12-28
- **TOTP Auto-Encryption:** `WarpDb::encrypt_plaintext_secrets()` verschlüsselt beim Serverstart jetzt auch eventuell verbliebene Klartext-`totp_secret`-Einträge in `users` automatisch auf `enc:v2:`.

## [3.0.1] — 2026-12-28
- **OIDC User-Provisioning & Session-Fix:** `AuthService::provision_oidc_user()` legt Authentik/OIDC-Benutzer beim Callback sauber in `users` an (oder synchronisiert Name & Rolle bestehender Accounts), sodass `verify_session` (`JOIN users`) nicht mehr ins Leere läuft (behebt OIDC-Login-Loop).
- **HTTPS-Cookie-Härtung:** OIDC-Callback setzt das `warp_session`-Cookie hinter HTTPS-Proxies jetzt automatisch mit `; Secure` und protokolliert den SSO-Login im Audit-Log.

## [3.0.0] — 2026-12-28
- **Auto-Encryption Helper:** `WarpDb::encrypt_plaintext_secrets()` zum automatischen Hochverschlüsseln verbliebener Alt-Secrets auf `enc:v2:`.
- **Favicon-Fallback:** Automatisches Ausliefern von `/favicon.ico` aus `data/site.json → brand.favicon` (Fallback `/assets/icons/favicon.png`) in `warp-http`.
- **Release-Bump:** Workspace-Version auf `3.0.0` angehoben.
