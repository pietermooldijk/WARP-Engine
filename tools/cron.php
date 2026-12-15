#!/usr/bin/env php
<?php
/**
 * Gamet Studios WARP Engine & CMSS — Zentraler Plesk Cron-Runner (tools/cron.php)
 *
 * Für Plesk -> "Geplante Aufgaben" -> "Ein PHP-Skript ausführen":
 *   Skriptpfad: tools/cron.php   (keine Argumente nötig!)
 *   Zeitplan:   Alle 5 Minuten (Plesk Cron-Stil: 5-Minuten-Intervall)
 *
 * Steuert alle Hintergrundaufgaben eigenständig nach internem Zeitplan:
 *   1. jobs            (alle 5 Min)  — WARP Engine Background-Job-Queue abarbeiten
 *   2. scheduled_posts (alle 5 Min)  — Geplante Journal-Posts (publishAt) freischalten + SEO-Build
 *   3. social_warm     (alle 15 Min) — Social-Feed-Cache im Hintergrund vorwärmen
 *   4. hub_monitor     (alle 15 Min) — Master Control Hub: alle Instanzen pingen + Discord-Alarm bei Ausfall
 *   5. hygiene         (alle 6 Std)  — DSGVO-Fristen, 30-Tage-Papierkorb, Cache, Sessions, Tokens & SQLite-Optimize
 *   6. backup          (alle 24 Std) — Konsistentes SQLite-Backup (VACUUM INTO) + data/-ZIP mit 14-Tage-Rotation
 *   7. digest          (alle 24 Std) — Lizenz-/Copyright-Ablaufcheck, Error-Log- & Speicher-Check -> Discord-Warnung
 *
 * Optionale CLI-Flags für manuelle Tests:
 *   php tools/cron.php --force
 *   php tools/cron.php --task=backup --force
 *   php tools/cron.php --quiet
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

@set_time_limit(180);

$root = dirname(__DIR__);
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

require_once $root . '/includes/engine.php';

$cliArgs = array_slice($argv ?? [], 1);
$forceAll = in_array('--force', $cliArgs, true);
$quiet = in_array('--quiet', $cliArgs, true);
$onlyTask = null;
foreach ($cliArgs as $arg) {
    if (str_starts_with($arg, '--task=')) {
        $onlyTask = trim(substr($arg, 7));
    }
}

$log = static function (string $msg) use ($quiet): void {
    if (!$quiet) {
        fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL);
    }
};

// ============================================================================
// File-Lock gegen parallele Doppelausführungen in Plesk
// ============================================================================
$lockFile = STORAGE_DIR . '/.ht_cron.lock';
$lockFp = @fopen($lockFile, 'c+');
if ($lockFp === false || !flock($lockFp, LOCK_EX | LOCK_NB)) {
    $log('Cron läuft bereits (Lock aktiv) — übersprungen.');
    exit(0);
}

register_shutdown_function(static function () use ($lockFp): void {
    if (is_resource($lockFp)) {
        @flock($lockFp, LOCK_UN);
        @fclose($lockFp);
    }
});

// ============================================================================
// Hilfsfunktionen: Discord-Alerts & Scheduler-Check
// ============================================================================

function gs_cron_discord_notify(string $message, bool $pingRole = false): bool
{
    $webhookUrl = trim((string) get_setting('discord_webhook_url', ''));
    if ($webhookUrl === '') {
        return false;
    }
    $roleId = preg_replace('/[^0-9]/', '', trim((string) get_setting('discord_role_id', '')));
    $prefix = ($pingRole && $roleId !== '') ? ('<@&' . $roleId . '> ') : '';

    $payload = [
        'content'          => mb_substr($prefix . $message, 0, 1950),
        'allowed_mentions' => ($pingRole && $roleId !== '')
            ? ['roles' => [$roleId]]
            : ['parse' => []],
    ];

    $res = gs_http('POST', $webhookUrl, [
        'json'           => $payload,
        'timeout'        => 6,
        'connectTimeout' => 3,
    ]);
    return !empty($res['ok']);
}

function gs_cron_is_due(string $task, int $intervalSeconds, bool $force): bool
{
    if ($force) {
        return true;
    }
    $last = (int) get_setting('gs_cron_last_' . $task, '0');
    return (time() - $last) >= max(60, $intervalSeconds);
}

function gs_cron_mark_done(string $task): void
{
    set_setting('gs_cron_last_' . $task, (string) time());
}

// ============================================================================
// Task 1: WARP Engine Background-Jobs (alle 5 Min)
// ============================================================================
function gs_cron_task_jobs(): array
{
    $processed = gs_job_run_pending(25, 'default');
    return [
        'ok'      => true,
        'summary' => count($processed) . ' Jobs verarbeitet',
        'count'   => count($processed),
    ];
}

// ============================================================================
// Task 2: Geplante Journal-Posts veröffentlichen + SEO-Build (alle 5 Min)
// ============================================================================
function gs_cron_task_scheduled_posts(string $root): array
{
    $journalBase = $root . '/data/journal';
    if (!is_dir($journalBase)) {
        return ['ok' => true, 'summary' => 'Kein Journal vorhanden (übersprungen)', 'published' => 0];
    }

    $now = time();
    $published = [];

    foreach (['de', 'en'] as $lang) {
        $dir = $journalBase . '/' . $lang;
        if (!is_dir($dir)) {
            continue;
        }
        $idxFile = $dir . '/index.json';
        $index = is_file($idxFile) ? (json_decode((string) @file_get_contents($idxFile), true) ?: []) : [];
        if (!is_array($index)) {
            $index = [];
        }
        $indexChanged = false;

        foreach (glob($dir . '/*.md') ?: [] as $mdPath) {
            $slug = basename($mdPath, '.md');
            $raw = (string) @file_get_contents($mdPath);
            if (!preg_match('/\A---\r?\n(.*?)\r?\n---\r?\n/s', $raw, $fmMatch)) {
                continue;
            }
            $fm = $fmMatch[1];
            if (!preg_match('/^(?:publishAt|publish_at)\s*:\s*(.+)$/mi', $fm, $pMatch)) {
                continue;
            }
            $ts = strtotime(trim($pMatch[1], " \t\r\n\"'"));
            if ($ts === false || $ts > $now) {
                continue;
            }

            $isDraft = preg_match('/^draft\s*:\s*true\b/mi', $fm) === 1;
            $inIndex = in_array($slug, $index, true);
            if (!$isDraft && $inIndex) {
                continue;
            }

            // Frontmatter aktualisieren: draft entfernen/auf false setzen
            if ($isDraft) {
                $newFm = preg_replace('/^draft\s*:\s*true\s*$/mi', 'draft: false', $fm);
                $newRaw = substr_replace($raw, "---\n" . $newFm . "\n---\n", 0, strlen($fmMatch[0]));
                @file_put_contents($mdPath, $newRaw, LOCK_EX);
            }
            if (!$inIndex) {
                array_unshift($index, $slug);
                $indexChanged = true;
            }
            $published[] = $lang . '/' . $slug;
        }

        if ($indexChanged) {
            @file_put_contents($idxFile, json_encode(array_values(array_unique($index)), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL, LOCK_EX);
        }
    }

    if ($published !== []) {
        // Optionales Static/SEO-Build über tools/build.py anstoßen
        $buildPy = $root . '/tools/build.py';
        if (is_file($buildPy) && function_exists('exec')) {
            @exec('python3 ' . escapeshellarg($buildPy) . ' 2>&1', $outLines, $rc);
        }
        gs_audit('cron_publish', 'Geplante Beiträge veröffentlicht: ' . implode(', ', $published));
        gs_cron_discord_notify('📰 **Geplante Beiträge automatisch veröffentlicht:** ' . implode(', ', $published));
    }

    return [
        'ok'        => true,
        'summary'   => count($published) > 0 ? (count($published) . ' veröffentlicht: ' . implode(', ', $published)) : 'Keine fälligen Beiträge',
        'published' => count($published),
    ];
}

// ============================================================================
// Task 3: Social-Feed-Cache vorwärmen (alle 15 Min)
// ============================================================================
function gs_cron_task_social_warm(string $root): array
{
    $siteUrl = rtrim(trim((string) get_setting('site_url', defined('SITE_URL') ? SITE_URL : '')), '/');
    $siteJsonPath = $root . '/data/site.json';
    if ($siteUrl === '' || !is_file($root . '/api/social-feed.php') || !is_file($siteJsonPath)) {
        return ['ok' => true, 'summary' => 'Übersprungen (kein site_url oder social-feed.php)', 'warmed' => 0];
    }

    $urls = [];
    $site = json_decode((string) @file_get_contents($siteJsonPath), true);
    if (is_array($site['footer']['social'] ?? null)) {
        foreach ($site['footer']['social'] as $s) {
            $href = trim((string) ($s['href'] ?? ''));
            $plat = strtolower(trim((string) ($s['platform'] ?? 'auto')));
            if ($href !== '' && str_starts_with($href, 'http') && !in_array($plat, ['discord', 'email', 'mail'], true)) {
                $urls[$href] = $plat ?: 'auto';
            }
        }
    }

    $layoutPath = $root . '/data/layout.json';
    if (is_file($layoutPath)) {
        $layoutRaw = (string) @file_get_contents($layoutPath);
        if (preg_match_all('#https://(?:www\.)?(?:youtube\.com|instagram\.com|x\.com|twitter\.com|tiktok\.com|bsky\.app)/[^\s"\'<>]+#i', $layoutRaw, $m)) {
            foreach (array_unique($m[0]) as $foundUrl) {
                $urls[$foundUrl] = $urls[$foundUrl] ?? 'auto';
            }
        }
    }

    $warmed = 0;
    $failed = 0;
    foreach (array_slice($urls, 0, 12, true) as $accountUrl => $platform) {
        $endpoint = $siteUrl . '/api/social-feed.php?platform=' . rawurlencode($platform) . '&url=' . rawurlencode($accountUrl) . '&refresh=1';
        $res = gs_http('GET', $endpoint, ['timeout' => 10, 'connectTimeout' => 4]);
        if (!empty($res['ok'])) {
            $warmed++;
        } else {
            $failed++;
        }
    }

    return [
        'ok'      => true,
        'summary' => "{$warmed} Feeds vorgewärmt" . ($failed > 0 ? " ({$failed} fehlgeschlagen)" : ''),
        'warmed'  => $warmed,
    ];
}

// ============================================================================
// Task 4: Master Control Hub Uptime-Monitor + Discord-Alarm (alle 15 Min)
// ============================================================================
function gs_cron_task_hub_monitor(string $root): array
{
    $hubFile = $root . '/control/hub.php';
    if (!is_file($hubFile)) {
        return ['ok' => true, 'summary' => 'Kein Master Control Hub (übersprungen)', 'checked' => 0];
    }

    require_once $hubFile;
    if (!function_exists('hub_list_sites') || !function_exists('hub_ping_client')) {
        return ['ok' => true, 'summary' => 'Hub-Funktionen nicht verfügbar', 'checked' => 0];
    }

    $sites = hub_list_sites();
    $prevRaw = (string) get_setting('gs_cron_hub_state', '{}');
    $prevState = json_decode($prevRaw, true);
    if (!is_array($prevState)) {
        $prevState = [];
    }
    $nextState = [];

    $checked = 0;
    $wentDown = [];
    $recovered = [];

    foreach ($sites as $s) {
        if (($s['status'] ?? 'active') === 'disabled') {
            continue;
        }
        $url = trim((string) ($s['url'] ?? ''));
        $siteId = (string) ($s['site_id'] ?? $s['id'] ?? '');
        $domain = (string) ($s['domain'] ?? $url);
        if ($url === '' || !str_starts_with($url, 'http') || str_contains($domain, 'localhost') || str_contains($domain, '127.0.0.1')) {
            continue;
        }

        $ping = hub_ping_client($url);
        $isOk = !empty($ping['ok']);
        if (function_exists('hub_set_ping_status') && isset($s['id'])) {
            hub_set_ping_status((int) $s['id'], $isOk);
        }
        $checked++;

        $wasOk = $prevState[$siteId] ?? true;
        $nextState[$siteId] = $isOk;

        if (!$isOk && $wasOk) {
            $detail = trim((string) ($ping['detail'] ?? ('HTTP ' . ($ping['status'] ?? 0))));
            $wentDown[] = "• **{$domain}** — " . mb_substr($detail, 0, 120);
        } elseif ($isOk && !$wasOk) {
            $recovered[] = "• **{$domain}**";
        }
    }

    set_setting('gs_cron_hub_state', (string) json_encode($nextState, JSON_UNESCAPED_UNICODE));

    if ($wentDown !== []) {
        gs_cron_discord_notify("🔴 **Control Hub Alarm — Instanz nicht erreichbar:**\n" . implode("\n", $wentDown), true);
        gs_log_error('cron-hub-monitor', 'Instanzen offline: ' . implode(' | ', $wentDown), [], 'warning');
    }
    if ($recovered !== []) {
        gs_cron_discord_notify("🟢 **Control Hub — Wieder erreichbar:**\n" . implode("\n", $recovered), false);
    }

    return [
        'ok'      => true,
        'summary' => "{$checked} Instanzen geprüft" . (count($wentDown) > 0 ? ', ' . count($wentDown) . ' neu offline' : '') . (count($recovered) > 0 ? ', ' . count($recovered) . ' wieder online' : ''),
        'checked' => $checked,
    ];
}

// ============================================================================
// Task 5: DSGVO, 30-Tage-Papierkorb & Datenbank-Hygiene (alle 6 Std)
// ============================================================================
function gs_cron_task_hygiene(string $root): array
{
    $pdo = get_db();
    $stats = [];

    // 5a) DSGVO Aufbewahrungsfrist für Postfach-Einsendungen
    $days = (int) get_setting('dsgvo_retention_days', '0');
    $dsgvoCount = 0;
    if ($days > 0) {
        $cutoff = date('c', time() - ($days * 86400));
        $mode = get_setting('dsgvo_mode', 'anonymize') === 'delete' ? 'delete' : 'anonymize';
        if ($mode === 'delete') {
            $st = $pdo->prepare('DELETE FROM submissions WHERE created_at < :c');
            $st->execute([':c' => $cutoff]);
            $dsgvoCount = $st->rowCount();
        } else {
            $st = $pdo->prepare(
                "UPDATE submissions
                 SET name = '[Anonymisiert]', email = '', subject = '[DSGVO anonymisiert]', data_json = '{\"hinweis\":\"Automatisch nach Aufbewahrungsfrist anonymisiert\"}'
                 WHERE created_at < :c AND name != '[Anonymisiert]'"
            );
            $st->execute([':c' => $cutoff]);
            $dsgvoCount = $st->rowCount();
        }
        set_setting('gs_dsgvo_last_run', (string) time());
        if ($dsgvoCount > 0) {
            gs_audit('dsgvo_cleanup', $dsgvoCount . ' Einsendungen (' . $mode . ', älter als ' . $days . ' Tage)');
        }
    }
    $stats[] = "DSGVO: {$dsgvoCount}";

    // 5b) 30-Tage-Medien-Papierkorb bereinigen
    $trashDir = $root . '/assets/images/.trash';
    $trashIdx = $trashDir . '/.ht_trash.json';
    $trashPurged = 0;
    if (is_file($trashIdx)) {
        $items = json_decode((string) @file_get_contents($trashIdx), true) ?: [];
        $now = time();
        $kept = [];
        foreach ($items as $it) {
            if (!is_array($it) || empty($it['trashFile'])) {
                continue;
            }
            $exp = (int) ($it['expiresTs'] ?? 0);
            $abs = $trashDir . '/' . basename((string) $it['trashFile']);
            if (($exp > 0 && $now > $exp) || !is_file($abs)) {
                @unlink($abs);
                $trashPurged++;
            } else {
                $kept[] = $it;
            }
        }
        if ($trashPurged > 0) {
            @file_put_contents($trashIdx, json_encode($kept, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        }
    }
    $stats[] = "Papierkorb: {$trashPurged}";

    // 5c) WARP Cache, alte Jobs, Sessions, Password-Resets, Login-Attempts & abgelaufene API-Tokens
    $cachePruned = gs_cache_prune();
    $jobsPruned = gs_job_prune(14);

    $pdo->prepare('DELETE FROM login_attempts WHERE attempted_at < :c')->execute([':c' => time() - 86400]);
    $pdo->prepare('DELETE FROM password_resets WHERE expires_at < :c OR used_at IS NOT NULL')->execute([':c' => time()]);
    $pdo->prepare('DELETE FROM user_sessions WHERE revoked_at IS NOT NULL OR last_seen < :c')->execute([':c' => date('c', time() - 30 * 86400)]);
    $pdo->prepare('DELETE FROM api_tokens WHERE expires_at IS NOT NULL AND expires_at < :c')->execute([':c' => date('c')]);

    // 5d) SQLite Query-Planner optimieren
    @$pdo->exec('PRAGMA optimize');

    $stats[] = "Cache: {$cachePruned}";
    $stats[] = "Jobs: {$jobsPruned}";

    return [
        'ok'      => true,
        'summary' => implode(' · ', $stats),
    ];
}

// ============================================================================
// Task 6: Automatisches Backup (SQLite VACUUM INTO + data/-ZIP, 14-Tage-Rotation)
// ============================================================================
function gs_cron_task_backup(string $root): array
{
    $backupDir = STORAGE_DIR . '/backups';
    if (!is_dir($backupDir)) {
        @mkdir($backupDir, 0750, true);
    }
    $ht = $backupDir . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "Require all denied\nDeny from all\n");
    }

    $stamp = date('Y-m-d');
    $dbBackup = $backupDir . '/db-' . $stamp . '.sqlite';
    $dataZip = $backupDir . '/data-' . $stamp . '.zip';
    $parts = [];

    // Konsistentes Online-SQLite-Backup via VACUUM INTO
    $pdo = get_db();
    if (is_file($dbBackup)) {
        @unlink($dbBackup);
    }
    try {
        $pdo->exec('VACUUM INTO ' . $pdo->quote($dbBackup));
        $parts[] = 'DB (' . round(((int) @filesize($dbBackup)) / 1024, 1) . ' KB)';
    } catch (Throwable $e) {
        // Fallback: einfache Kopie falls ältere SQLite-Version
        if (is_file(DB_PATH) && @copy(DB_PATH, $dbBackup)) {
            $parts[] = 'DB-Copy';
        } else {
            gs_log_error('cron-backup', 'SQLite-Backup fehlgeschlagen: ' . $e->getMessage());
        }
    }

    // data/ Verzeichnis als ZIP sichern (falls vorhanden)
    $dataDir = $root . '/data';
    if (is_dir($dataDir) && class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($dataZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dataDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($it as $file) {
                if (!$file->isFile()) {
                    continue;
                }
                $abs = $file->getPathname();
                $rel = ltrim(str_replace('\\', '/', substr($abs, strlen($dataDir))), '/');
                $zip->addFile($abs, $rel);
            }
            $zip->close();
            $parts[] = 'data.zip (' . round(((int) @filesize($dataZip)) / 1024, 1) . ' KB)';
        }
    }

    // 14-Tage-Rotation
    $cutoff = time() - (14 * 86400);
    $rotated = 0;
    foreach (glob($backupDir . '/*.{sqlite,zip}', GLOB_BRACE) ?: [] as $f) {
        if ((int) @filemtime($f) < $cutoff) {
            @unlink($f);
            $rotated++;
        }
    }
    if ($rotated > 0) {
        $parts[] = "{$rotated} alte Backups entfernt";
    }

    return [
        'ok'      => true,
        'summary' => $parts !== [] ? implode(' · ', $parts) : 'Kein Backup erstellt',
    ];
}

// ============================================================================
// Task 7: Täglicher Health-, Error- & Lizenz-Check -> Discord (alle 24 Std)
// ============================================================================
function gs_cron_task_digest(string $root): array
{
    $warnings = [];
    $now = time();

    // 7a) Medien-Lizenzen prüfen (data/media-meta.json)
    $metaPath = $root . '/data/media-meta.json';
    if (is_file($metaPath)) {
        $meta = json_decode((string) @file_get_contents($metaPath), true);
        if (is_array($meta)) {
            $expiring = 0;
            $expired = 0;
            foreach ($meta as $file => $info) {
                $expStr = trim((string) ($info['expiresAt'] ?? ''));
                if ($expStr === '') {
                    continue;
                }
                $expTs = strtotime($expStr);
                if ($expTs === false) {
                    continue;
                }
                if ($expTs < $now) {
                    $expired++;
                } elseif ($expTs <= ($now + 14 * 86400)) {
                    $expiring++;
                }
            }
            if ($expired > 0 || $expiring > 0) {
                $warnings[] = "⚠️ **Medien-Lizenzen:** {$expired} abgelaufen, {$expiring} laufen in den nächsten 14 Tagen ab.";
            }
        }
    }

    // 7b) Neue Fehler in error_logs (letzte 24h)
    $pdo = get_db();
    try {
        $st = $pdo->prepare('SELECT COUNT(*) FROM error_logs WHERE created_at >= :since');
        $st->execute([':since' => date('c', $now - 86400)]);
        $errCount = (int) $st->fetchColumn();
        if ($errCount > 0) {
            $warnings[] = "🚨 **Error-Log (24h):** {$errCount} neue Einträge im System-Tab.";
        }
    } catch (Throwable) {
    }

    // 7c) Speicherplatz prüfen (< 500 MB)
    $health = gs_health();
    $freeMb = (int) ($health['diskFreeMb'] ?? 0);
    if ($freeMb > 0 && $freeMb < 500) {
        $warnings[] = "💾 **Speicherplatz knapp:** Nur noch {$freeMb} MB frei.";
    }

    if ($warnings !== []) {
        $siteUrl = rtrim(trim((string) get_setting('site_url', defined('SITE_URL') ? SITE_URL : '')), '/');
        $header = '📋 **Gamet Studios System-Digest' . ($siteUrl !== '' ? ' (' . $siteUrl . ')' : '') . '**';
        gs_cron_discord_notify($header . "\n" . implode("\n", $warnings), false);
    } elseif (gs_flag('cron_daily_ok_report', false)) {
        gs_cron_discord_notify('✅ **Gamet Studios System-Digest:** Alles grün, keine Warnungen in den letzten 24h.', false);
    }

    return [
        'ok'       => true,
        'summary'  => $warnings === [] ? 'Alles grün (0 Warnungen)' : (count($warnings) . ' Warnung(en) gemeldet'),
        'warnings' => count($warnings),
    ];
}

// ============================================================================
// Orchestrierung & Status-Report speichern
// ============================================================================

$schedule = [
    'jobs'            => ['interval' => 240,   'fn' => static fn (): array => gs_cron_task_jobs()],
    'scheduled_posts' => ['interval' => 240,   'fn' => static fn (): array => gs_cron_task_scheduled_posts($root)],
    'social_warm'     => ['interval' => 900,   'fn' => static fn (): array => gs_cron_task_social_warm($root)],
    'hub_monitor'     => ['interval' => 900,   'fn' => static fn (): array => gs_cron_task_hub_monitor($root)],
    'hygiene'         => ['interval' => 21600, 'fn' => static fn (): array => gs_cron_task_hygiene($root)],
    'backup'          => ['interval' => 86400, 'fn' => static fn (): array => gs_cron_task_backup($root)],
    'digest'          => ['interval' => 86400, 'fn' => static fn (): array => gs_cron_task_digest($root)],
];

$existingReport = json_decode((string) get_setting('gs_cron_report', '{}'), true);
if (!is_array($existingReport)) {
    $existingReport = [];
}

$ranCount = 0;
foreach ($schedule as $name => $cfg) {
    if ($onlyTask !== null && $onlyTask !== '' && $onlyTask !== $name) {
        continue;
    }
    if (!gs_cron_is_due($name, (int) $cfg['interval'], $forceAll)) {
        continue;
    }

    $t0 = microtime(true);
    try {
        $result = ($cfg['fn'])();
        gs_cron_mark_done($name);
        $ms = (int) round((microtime(true) - $t0) * 1000);
        $existingReport[$name] = [
            'ok'      => !empty($result['ok']),
            'summary' => (string) ($result['summary'] ?? 'OK'),
            'lastRun' => date('c'),
            'ms'      => $ms,
        ];
        $log(sprintf('%-16s OK (%dms) — %s', $name, $ms, $existingReport[$name]['summary']));
    } catch (Throwable $e) {
        $ms = (int) round((microtime(true) - $t0) * 1000);
        $existingReport[$name] = [
            'ok'      => false,
            'summary' => $e->getMessage(),
            'lastRun' => date('c'),
            'ms'      => $ms,
        ];
        gs_log_error('cron-' . $name, $e->getMessage());
        $log(sprintf('%-16s FEHLER (%dms) — %s', $name, $ms, $e->getMessage()));
    }
    $ranCount++;
}

set_setting('gs_cron_last_run', date('c'));
set_setting('gs_cron_report', (string) json_encode($existingReport, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

if ($ranCount === 0) {
    $log('Alle Aufgaben aktuell — nichts fällig.');
}
exit(0);
