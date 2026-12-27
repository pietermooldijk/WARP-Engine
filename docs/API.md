# API — Öffentliche & Legacy-Schnittstellen (WARP Engine v3)

## Versionierte API (`/api/v1/*`)
- `GET /api/v1/health` — System-, DB-, Schema- und Medien-Diagnose
- `POST /api/v1/auth/login` — Lokale Anmeldung (+ TOTP) → setzt `warp_session`-Cookie & liefert CSRF-Token
- `POST /api/v1/auth/logout` — Widerruft Session & löscht Cookie
- `GET /api/v1/auth/me` — Aktiver Benutzer & CSRF-Token
- `GET / POST /api/v1/redirects` — Weiterleitungen listen & speichern (inkl. Loop-Erkennung)
- `GET /r/<slug>` — Serverseitige Weiterleitung (301/302/307/308, `X-Robots-Tag: noindex, nofollow`)
- `GET / POST /api/v1/webhooks` — Discord- & generische Webhooks verwalten (Admin)
- `GET /api/v1/audit` & `GET /api/v1/jobs/stats` — Audit-Log & Job-Queue-Statistiken
- `GET /api/v1/events/stream` — Authentifizierter Server-Sent-Events-Stream (`text/event-stream`)

## Legacy Compatibility Layer (Deprecation-Policy: Mind. 2 Minor-Versionen)
- `/api/app.php` (`engine_info`, `health`, `store_list`, `store_query`, `store_get`, `store_put`, `store_patch`, `store_delete`, `store_namespaces`, `tokens_list`, `token_create`, `token_revoke`, `flags_list`, `flag_set`, `jobs_stats`, `jobs_retry`, `audit_list`, `cache_flush`)
- `/api/submit.php` (`GET ?action=config`, `POST` Formular-Einsendung mit Honeypot & Turnstile)
- `/api/oidc.php` (`?action=login`, `?action=callback`)

## Nordik CMS v2 Endpunkte (`nordik-cms`)
- `GET /api/v1/nordik/status`, `GET /api/v1/nordik/journal`
- `GET / PUT /api/v1/nordik/content/*rel` (mit geschütztem Systemkern-Guard)
- `POST /api/v1/nordik/snapshots` & `POST /api/v1/nordik/snapshots/:id/restore`
- Legacy: `GET /api/cms.php?action=public_status|journal_search`
