# MIGRATION — Datenmigration von WARP v2.2 / Nordik v1.8 auf v3.0

## Grundregeln
- Migration **immer** zuerst auf einer isolierten Kopie ausführen — niemals direkt auf der produktiven Datenbank.
- Keine dauerhaften unverschlüsselten Kopien sensibler Daten speichern.
- Produktive Umstellung erst nach vollständiger Verifikation und ausdrücklicher Freigabe.

## Ablauf (`warp migrate`)
```bash
warp migrate \
  --source /pfad/zur/kopie/.ht_warp_vault.sqlite \
  --backup-dir /pfad/zu/backups \
  --key /pfad/zu/.ht_master.key
```

1. **Pre-Flight Check:** Prüft `PRAGMA integrity_check` der Quelldatenbank.
2. **Konsistentes Backup:** Erzeugt ein `VACUUM INTO`-Backup inkl. SHA-256-Prüfsumme.
3. **Schema-Migration:** Wendet idempotente Migrationen (`schema_migrations`) an; alle 14 bestehenden Tabellen bleiben kompatibel.
4. **In-Memory Re-Encryption:** Verschlüsselt alle Klartext-Secrets in `settings` (`discord_webhook_url`, `gemini_api_key`, `oidc_client_secret`, `smtp_pass`, `turnstile_secret_key`, `cloud_core_secret`, `gs_engine_app_secret`) automatisch nach `enc:v2:` (HKDF-SHA256 + AES-256-GCM + Kontext-AAD) und führt sofort eine Entschlüsselungsprobe durch.
5. **Passwort-Upgrade:** Bestehende PHP-`$2y$`-bcrypt-Hashes funktionieren nahtlos weiter und werden beim ersten Login automatisch auf Argon2id aktualisiert.
6. **Automatisches Rollback:** Bei jedem Fehler wird die Zieldatenbank atomar aus dem Pre-Migrate-Backup wiederhergestellt.
