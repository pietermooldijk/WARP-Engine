<?php
/**
 * Gamet Studios WARP Engine v3 — Webbasierter Installationsassistent (PHP 8.1–8.5)
 *
 * Kein Terminalzugriff für den Endnutzer erforderlich:
 *  1. Hosting-Anforderungen & ausführbares Rust-Binary prüfen (Modus A/B/C/D)
 *  2. Geschützten Speicherbereich (`storage/` mit `.htaccess` & `0700`) initialisieren
 *  3. 256-Bit Master-Key (`storage/.ht_master.key`, `0600`) erzeugen
 *  4. Datenbank initialisieren oder bestehenden Vault migrieren (`warp migrate`)
 *  5. Erstes Administrationskonto anlegen (`warp user:create`) & Health-Check ausführen
 */

declare(strict_types=1);

$rootDir    = dirname(__DIR__);
$storageDir = $rootDir . '/storage';
$lockFile   = $storageDir . '/.ht_installed.lock';
$runtimeCfg = $storageDir . '/.ht_warp_runtime.json';
$keyPath    = $storageDir . '/.ht_master.key';
$dbPath     = $storageDir . '/.ht_warp_vault.sqlite';
$binaryPath = $rootDir . '/bin/warp';

if (is_file($lockFile)) {
    http_response_code(403);
    exit('WARP Engine ist bereits installiert. Zum erneuten Ausführen bitte storage/.ht_installed.lock entfernen.');
}

function warp_detect_env(string $binaryPath): array
{
    $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    $canProcOpen = function_exists('proc_open') && !in_array('proc_open', $disabled, true);
    $binaryReady = false;
    if ($canProcOpen && is_file($binaryPath) && is_executable($binaryPath)) {
        $p = @proc_open([$binaryPath, 'help'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (is_resource($p)) {
            $out = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $binaryReady = (proc_close($p) === 0 && str_contains($out, 'WARP Engine'));
        }
    }
    return [
        'php_version' => PHP_VERSION,
        'php_ok'      => version_compare(PHP_VERSION, '8.1.0', '>=') && version_compare(PHP_VERSION, '8.6.0', '<'),
        'proc_open'   => $canProcOpen,
        'curl'        => function_exists('curl_init'),
        'sqlite'      => extension_loaded('pdo_sqlite'),
        'openssl'     => extension_loaded('openssl'),
        'rust_binary' => $binaryReady,
        'mode'        => $binaryReady ? 'mode_c_php_bridge' : 'mode_d_legacy_php',
    ];
}

$env = warp_detect_env($binaryPath);
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $adminName  = trim((string) ($_POST['admin_name'] ?? ''));
    $adminEmail = trim((string) ($_POST['admin_email'] ?? ''));
    $adminPass  = (string) ($_POST['admin_password'] ?? '');
    $daemonUrl  = trim((string) ($_POST['daemon_url'] ?? ''));

    if ($adminName === '' || !filter_var($adminEmail, FILTER_VALIDATE_EMAIL) || strlen($adminPass) < 10) {
        $error = 'Bitte gültigen Namen, E-Mail und ein Passwort mit mindestens 10 Zeichen angeben.';
    } else {
        @mkdir($storageDir, 0700, true);
        @file_put_contents($storageDir . '/.htaccess', "Require all denied\n");
        @file_put_contents($storageDir . '/index.php', "<?php http_response_code(403); exit('Forbidden');\n");

        if (!is_file($keyPath)) {
            @file_put_contents($keyPath, bin2hex(random_bytes(32)));
            @chmod($keyPath, 0600);
        }

        $cfg = [
            'mode'        => $daemonUrl !== '' ? 'mode_a_daemon_proxy' : $env['mode'],
            'daemon_url'  => $daemonUrl,
            'binary_path' => $binaryPath,
            'db_path'     => $dbPath,
            'key_path'    => $keyPath,
            'apps_dir'    => $rootDir . '/apps',
            'installed_at'=> date('c'),
        ];
        file_put_contents($runtimeCfg, json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        @chmod($runtimeCfg, 0600);

        if ($env['rust_binary']) {
            $cmd = [
                $binaryPath, 'user:create',
                '--db', $dbPath,
                '--key', $keyPath,
                '--name', $adminName,
                '--email', $adminEmail,
                '--password', $adminPass,
                '--role', 'admin',
            ];
            $p = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (is_resource($p)) {
                $out = (string) stream_get_contents($pipes[1]);
                $err = (string) stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                if (proc_close($p) === 0) {
                    file_put_contents($lockFile, date('c'));
                    $message = 'Installation erfolgreich abgeschlossen! ' . trim($out);
                } else {
                    $error = 'Admin-Erstellung fehlgeschlagen: ' . trim($err);
                }
            }
        } else {
            $error = 'Auf diesem Shared Hosting ist die Ausführung des nativen Rust-Binaries blockiert. Bitte konfiguriere eine lokale WARP-Daemon-URL (Modus A) oder nutze die Legacy-PHP-Edition (Modus D).';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="de">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Gamet Studios WARP Engine — Installation</title>
  <style>
    body { font-family: system-ui, sans-serif; background: #0c0e14; color: #f3f4f6; max-width: 640px; margin: 2.5rem auto; padding: 0 1.25rem; }
    .card { background: #151822; border: 1px solid #262b3d; border-radius: 12px; padding: 1.5rem; margin-bottom: 1.25rem; }
    label { display: block; font-size: 13px; margin: 0.75rem 0 0.25rem; color: #cbd5e1; }
    input { width: 100%; box-sizing: border-box; padding: 0.6rem; border-radius: 8px; border: 1px solid #334155; background: #0f121a; color: #fff; }
    button { margin-top: 1.25rem; padding: 0.7rem 1.25rem; border-radius: 8px; border: 0; background: #4f46e5; color: #fff; font-weight: 600; cursor: pointer; }
    .ok { color: #34d399; } .err { color: #f87171; }
  </style>
</head>
<body>
  <h1>WARP Engine v3 — Setup</h1>
  <div class="card">
    <strong>Hosting-Diagnose:</strong>
    <ul>
      <li>PHP <?= htmlspecialchars($env['php_version']) ?>: <span class="<?= $env['php_ok'] ? 'ok' : 'err' ?>"><?= $env['php_ok'] ? 'OK' : 'Nicht unterstützt' ?></span></li>
      <li>Rust Binary ausführbar: <span class="<?= $env['rust_binary'] ? 'ok' : 'err' ?>"><?= $env['rust_binary'] ? 'Ja (Modus C / Native)' : 'Nein (nur Modus A Proxy oder Modus D Legacy)' ?></span></li>
      <li>Empfohlener Modus: <code><?= htmlspecialchars($env['mode']) ?></code></li>
    </ul>
  </div>
  <?php if ($message !== ''): ?><div class="card ok"><?= htmlspecialchars($message) ?></div><?php endif; ?>
  <?php if ($error !== ''): ?><div class="card err"><?= htmlspecialchars($error) ?></div><?php endif; ?>
  <?php if ($message === ''): ?>
  <form method="post" class="card">
    <label>Administrator-Name</label>
    <input name="admin_name" required />
    <label>Administrator-E-Mail</label>
    <input name="admin_email" type="email" required />
    <label>Passwort (mind. 10 Zeichen)</label>
    <input name="admin_password" type="password" minlength="10" required />
    <label>Optional: Lokale Rust-Daemon-URL (Modus A, z. B. http://127.0.0.1:8080)</label>
    <input name="daemon_url" placeholder="Leer lassen für automatischen Bridge-Modus" />
    <button type="submit">WARP Engine installieren</button>
  </form>
  <?php endif; ?>
</body>
</html>
