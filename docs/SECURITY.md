# SECURITY — Sicherheits- & Verschlüsselungskonzept (WARP Engine v3)

- **Ruhezustand (Encryption at Rest):** Alle sensiblen Settings (`discord_webhook_url`, `gemini_api_key`, `oidc_client_secret`, `smtp_pass`, `turnstile_secret_key`, `cloud_core_secret`, `gs_engine_app_secret`) sowie Webhook-URLs/-Secrets werden mit `enc:v2:` (HKDF-SHA256 + AES-256-GCM + Kontext-AAD) verschlüsselt.
- **Key Management:** 256-Bit `MasterKey` liegt außerhalb der SQLite-DB (`WARP_MASTER_KEY` Env-Var oder `storage/.ht_master.key` mit `0600`) und wird per `ZeroizeOnDrop` aus dem RAM gelöscht.
- **Passwörter:** Argon2id für neue Passwörter; bestehende PHP-`$2y$`-bcrypt-Hashes werden beim Login verifiziert und transparent auf Argon2id aktualisiert.
- **Sessions & CSRF:** 256-Bit zufällige Session-IDs (nur SHA-256-Hash in `user_sessions`), `HttpOnly` + `SameSite=Lax`, 24h Idle-Timeout, Remote-Revoke, CSRF-Schutz für Cookie-Sessions.
- **Updates & Integrität:** Ed25519-signierte `SignedUpdateManifest`s; `PROTECTED_INSTANCE_PREFIXES` blockieren das Überschreiben von `storage/`, `data/`, `uploads/`, `.ht_master.key` und `control/` auch bei gültiger Signatur.
- **Packaging-Gate:** `scripts/build-dist.sh` bricht ab, falls `control/`, `*.pem`, `*.key`, `*.sqlite` oder `.env*` im Zielpaket auftauchen.
- **Web-Härtung:** Parametrisierte SQL-Queries, Pfad-Kanonisierung, Magic-Byte-Upload-Prüfung, strikte `403`-Sperren für `/storage`, `/includes`, `/tools`, `/control`, Dotfiles und sensible Dateiendungen, `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`.
