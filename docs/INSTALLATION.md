# INSTALLATION — Gamet Studios WARP Engine v3 & Nordik CMS v2

## Variante 1: Plesk / Shared Hosting (Web-Installer, kein Terminal nötig)
1. Release-Archiv (`warp-nordik-linux-x86_64.zip`) entpacken und ins Webroot (`httpdocs/`) hochladen.
2. Im Browser `https://<deine-domain>/bridge/install.php` aufrufen.
3. Der Assistent erkennt automatisch den unterstützten Betriebsmodus (Modus A Reverse Proxy, Modus C PHP-Bridge oder Modus D Legacy-PHP), schützt `storage/`, erzeugt den 256-Bit Master-Key (`storage/.ht_master.key`, `0600`) und legt das erste Admin-Konto an.

## Variante 2: VPS / Plesk Reverse Proxy (Modus A — empfohlen)
1. `deploy/warp.service` nach `/etc/systemd/system/warp.service` kopieren, Pfade anpassen und starten (`systemctl enable --now warp`).
2. In Plesk unter *Apache & nginx Einstellungen* die Proxy-Regeln aus `deploy/nginx-plesk-proxy.conf` hinterlegen.

## Variante 3: Docker (optional)
```bash
cd warp-engine
docker compose up -d --build
```
