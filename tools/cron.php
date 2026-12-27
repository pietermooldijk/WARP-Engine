#!/usr/bin/env php
<?php
/**
 * Gamet Studios WARP Engine & Nordik — Zentraler Plesk Cron-Runner (tools/cron.php)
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
        @mkdir($backupDir, 0700, true);
    } else {
        @chmod($backupDir, 0700);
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

    if (is_file($dbBackup)) {
        @chmod($dbBackup, 0600);
    }
    if (is_file($dataZip)) {
        @chmod($dataZip, 0600);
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
// Task 8: Geplanter Wartungsmodus (scheduledStart / scheduledEnd, alle 5 Min)
// ============================================================================
function gs_cron_task_maintenance_window(string $root): array
{
    $siteFile = $root . '/data/site.json';
    if (!is_file($siteFile)) {
        return ['ok' => true, 'summary' => 'Kein data/site.json (übersprungen)'];
    }
    $site = json_decode((string) @file_get_contents($siteFile), true);
    if (!is_array($site) || !is_array($site['maintenance'] ?? null)) {
        return ['ok' => true, 'summary' => 'Kein Wartungsfenster aktiv'];
    }

    $m = &$site['maintenance'];
    $startStr = trim((string) ($m['scheduledStart'] ?? ''));
    $endStr = trim((string) ($m['scheduledEnd'] ?? ''));
    if ($startStr === '' && $endStr === '') {
        return ['ok' => true, 'summary' => 'Kein Wartungsfenster geplant'];
    }

    $now = time();
    $startTs = $startStr !== '' ? strtotime($startStr) : false;
    $endTs = $endStr !== '' ? strtotime($endStr) : false;
    $maxDurationSec = 15 * 60; // Standard & Sicherheits-Limit: maximal 15 Minuten Downtime
    $allowExtended = !empty($m['allowExtended']);

    if ($startTs !== false) {
        if ($endTs === false) {
            $endTs = $startTs + $maxDurationSec;
            $endStr = date('c', $endTs);
            $m['scheduledEnd'] = $endStr;
        } elseif (!$allowExtended && ($endTs - $startTs) > $maxDurationSec) {
            $endTs = $startTs + $maxDurationSec;
            $endStr = date('c', $endTs);
            $m['scheduledEnd'] = $endStr;
        }
    }

    $enabled = !empty($m['enabled']);
    $action = '';

    if ($endTs !== false && $now >= $endTs) {
        if ($enabled) {
            $m['enabled'] = false;
            $action = 'Wartungsmodus automatisch beendet';
        }
        unset($m['scheduledStart'], $m['scheduledEnd'], $m['allowExtended']);
        @file_put_contents($siteFile, json_encode($site, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL, LOCK_EX);
        if ($action !== '') {
            gs_audit('cron_maintenance', $action);
            gs_cron_discord_notify('🟢 **Wartungsmodus automatisch beendet** (15-Minuten-Zeitfenster abgelaufen).');
        }
        return ['ok' => true, 'summary' => $action !== '' ? $action : 'Abgelaufenes Zeitfenster bereinigt'];
    }

    if ($startTs !== false && $now >= $startTs && !$enabled) {
        $m['enabled'] = true;
        @file_put_contents($siteFile, json_encode($site, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL, LOCK_EX);
        gs_audit('cron_maintenance', 'Wartungsmodus automatisch aktiviert (max. 15 Min)');
        gs_cron_discord_notify('🛠️ **Wartungsmodus automatisch gestartet** (endet automatisch um ' . date('H:i', (int) $endTs) . ' Uhr).');
        return ['ok' => true, 'summary' => 'Wartungsmodus aktiviert (endet ' . date('H:i', (int) $endTs) . ')'];
    }

    return ['ok' => true, 'summary' => 'Wartungsfenster noch nicht fällig'];
}

// ============================================================================
// Task 8b: SEO & GEO Auto-Sync (sitemap.xml, llms.txt & llms-full.txt, alle 6 Std)
// ============================================================================
function gs_cron_task_seo_geo_sync(string $root): array
{
    $geminiFile = $root . '/includes/gemini_seo.php';
    if (!is_file($geminiFile) || !is_dir($root . '/data')) {
        return ['ok' => true, 'summary' => 'Übersprungen (kein Nordik-Data/gemini_seo.php)'];
    }
    require_once $geminiFile;

    $site = is_file($root . '/data/site.json') ? (json_decode((string) @file_get_contents($root . '/data/site.json'), true) ?: []) : [];
    $layout = is_file($root . '/data/layout.json') ? (json_decode((string) @file_get_contents($root . '/data/layout.json'), true) ?: []) : [];
    $projDe = is_file($root . '/data/de/projects.json') ? (json_decode((string) @file_get_contents($root . '/data/de/projects.json'), true) ?: []) : [];

    $journalPosts = [];
    foreach (['de', 'en'] as $lang) {
        $idxFile = $root . '/data/journal/' . $lang . '/index.json';
        $idx = is_file($idxFile) ? (json_decode((string) @file_get_contents($idxFile), true) ?: []) : [];
        foreach (is_array($idx) ? $idx : [] as $slug) {
            if (!is_string($slug) || $slug === '') {
                continue;
            }
            $md = $root . '/data/journal/' . $lang . '/' . $slug . '.md';
            if (!is_file($md)) {
                continue;
            }
            $raw = (string) @file_get_contents($md);
            if (preg_match('/^draft\s*:\s*true\b/mi', $raw)) {
                continue;
            }
            $title = preg_match('/^title\s*:\s*(.+)$/mi', $raw, $m) ? trim($m[1], " \t\r\n\"'") : $slug;
            $excerpt = preg_match('/^excerpt\s*:\s*(.+)$/mi', $raw, $m) ? trim($m[1], " \t\r\n\"'") : '';
            $date = preg_match('/^date\s*:\s*(\d{4}-\d{2}-\d{2})/mi', $raw, $m) ? $m[1] : '';
            $journalPosts[] = [
                'slug'    => $slug,
                'lang'    => $lang,
                'title'   => $title,
                'excerpt' => $excerpt,
                'date'    => $date,
            ];
        }
    }

    $parts = [];
    if (function_exists('gs_generate_llms_txt') && gs_generate_llms_txt($root, $site, $layout, $projDe, $journalPosts)) {
        $parts[] = 'llms.txt + llms-full.txt';
    }
    if (function_exists('gs_generate_sitemap_xml') && gs_generate_sitemap_xml($root)) {
        $parts[] = 'sitemap.xml';
    }

    return [
        'ok'      => true,
        'summary' => $parts !== [] ? ('Aktualisiert: ' . implode(', ', $parts)) : 'Nichts generiert',
    ];
}

// ============================================================================
// Task 9: IndexNow Auto-Ping bei geänderter sitemap.xml (alle 6 Std)
// ============================================================================
function gs_cron_task_indexnow(string $root): array
{
    if (!gs_flag('cron_indexnow', true)) {
        return ['ok' => true, 'summary' => 'Deaktiviert per Flag'];
    }
    $siteUrl = rtrim(trim((string) get_setting('site_url', defined('SITE_URL') ? SITE_URL : '')), '/');
    $sitemapFile = $root . '/sitemap.xml';
    if ($siteUrl === '' || !str_starts_with($siteUrl, 'https://') || str_contains($siteUrl, 'localhost') || !is_file($sitemapFile)) {
        return ['ok' => true, 'summary' => 'Übersprungen (kein Live-HTTPS oder keine sitemap.xml)'];
    }

    $xml = (string) @file_get_contents($sitemapFile);
    $hash = hash('sha256', $xml);
    if ($hash === (string) get_setting('gs_cron_indexnow_hash', '')) {
        return ['ok' => true, 'summary' => 'Sitemap unverändert'];
    }

    if (!preg_match_all('#<loc>\s*(https://[^<\s]+)\s*</loc>#i', $xml, $m) || empty($m[1])) {
        return ['ok' => true, 'summary' => 'Keine URLs in sitemap.xml'];
    }
    $urls = array_values(array_unique(array_slice($m[1], 0, 100)));

    $key = trim((string) get_setting('indexnow_key', ''));
    if ($key === '' || !preg_match('/^[a-f0-9]{32}$/', $key)) {
        $key = bin2hex(random_bytes(16));
        set_setting('indexnow_key', $key);
    }
    $keyFile = $root . '/' . $key . '.txt';
    if (!is_file($keyFile)) {
        @file_put_contents($keyFile, $key, LOCK_EX);
    }

    $host = (string) parse_url($siteUrl, PHP_URL_HOST);
    $res = gs_http('POST', 'https://api.indexnow.org/indexnow', [
        'json' => [
            'host'        => $host,
            'key'         => $key,
            'keyLocation' => $siteUrl . '/' . $key . '.txt',
            'urlList'     => $urls,
        ],
        'timeout' => 8,
    ]);

    if (!empty($res['ok']) || in_array((int) ($res['status'] ?? 0), [200, 202], true)) {
        set_setting('gs_cron_indexnow_hash', $hash);
        return ['ok' => true, 'summary' => count($urls) . ' URLs an IndexNow gemeldet'];
    }

    return ['ok' => false, 'summary' => 'IndexNow HTTP ' . (int) ($res['status'] ?? 0)];
}

// ============================================================================
// Task 10: SSL-Zertifikat-Wächter im Control Hub (nur Master, alle 24 Std)
// ============================================================================
function gs_cron_task_ssl_monitor(string $root): array
{
    $hubFile = $root . '/control/hub.php';
    if (!is_file($hubFile)) {
        return ['ok' => true, 'summary' => 'Kein Master Control Hub (übersprungen)'];
    }

    require_once $hubFile;
    if (!function_exists('hub_list_sites')) {
        return ['ok' => true, 'summary' => 'Hub-Funktionen nicht verfügbar'];
    }

    $hosts = [];
    $ownUrl = trim((string) get_setting('site_url', defined('SITE_URL') ? SITE_URL : ''));
    if (str_starts_with($ownUrl, 'https://')) {
        $h = (string) parse_url($ownUrl, PHP_URL_HOST);
        if ($h !== '' && !str_contains($h, 'localhost') && !str_contains($h, '127.0.0.1')) {
            $hosts[$h] = true;
        }
    }
    foreach (hub_list_sites() as $s) {
        if (($s['status'] ?? 'active') === 'disabled') {
            continue;
        }
        $u = trim((string) ($s['url'] ?? ''));
        if (!str_starts_with($u, 'https://')) {
            continue;
        }
        $h = (string) parse_url($u, PHP_URL_HOST);
        if ($h !== '' && !str_contains($h, 'localhost') && !str_contains($h, '127.0.0.1')) {
            $hosts[$h] = true;
        }
    }

    $checked = 0;
    $alerts = [];
    $now = time();

    foreach (array_keys($hosts) as $host) {
        $ctx = stream_context_create([
            'ssl' => [
                'capture_peer_cert' => true,
                'verify_peer'       => false,
                'verify_peer_name'  => false,
                'SNI_enabled'       => true,
                'peer_name'         => $host,
            ],
        ]);
        $sock = @stream_socket_client("ssl://{$host}:443", $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $ctx);
        $checked++;
        if (!$sock) {
            $alerts[] = "• **{$host}** — TLS-Verbindung fehlgeschlagen ({$errstr})";
            continue;
        }
        $params = stream_context_get_params($sock);
        fclose($sock);
        $cert = $params['options']['ssl']['peer_certificate'] ?? null;
        $info = $cert ? @openssl_x509_parse($cert) : false;
        if (!is_array($info) || empty($info['validTo_time_t'])) {
            $alerts[] = "• **{$host}** — SSL-Zertifikat nicht lesbar";
            continue;
        }
        $daysLeft = (int) floor(((int) $info['validTo_time_t'] - $now) / 86400);
        if ($daysLeft <= 7) {
            $alerts[] = "• **{$host}** — läuft in **{$daysLeft} Tagen** ab (" . date('d.m.Y', (int) $info['validTo_time_t']) . ')';
        }
    }

    if ($alerts !== []) {
        gs_cron_discord_notify("🔒 **SSL-Zertifikat-Warnung:**\n" . implode("\n", $alerts), true);
        gs_log_error('cron-ssl-monitor', 'SSL-Warnungen: ' . implode(' | ', $alerts), [], 'warning');
    }

    return [
        'ok'      => true,
        'summary' => "{$checked} Domains geprüft" . (count($alerts) > 0 ? ', ' . count($alerts) . ' Warnung(en)' : ', alle OK'),
    ];
}

// ============================================================================
// Task 11: Sicherheits- & Webshell-Wächter (alle 24 Std)
// ============================================================================
function gs_cron_task_security_scan(string $root): array
{
    $alerts = [];

    // 11a) Upload- & Daten-Ordner nach unerwarteten PHP-Skripten durchsuchen
    $scanDirs = ['assets/images', 'storage', 'data'];
    $suspicious = [];
    foreach ($scanDirs as $relDir) {
        $absDir = $root . '/' . $relDir;
        if (!is_dir($absDir)) {
            continue;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($absDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $rel = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($root))), '/');
            if ($rel === 'storage/index.php') {
                continue;
            }
            if (preg_match('/\.(php\d?|phtml|phar)$/i', $rel)) {
                $suspicious[] = $rel;
            }
        }
    }
    if ($suspicious !== []) {
        $alerts[] = '🛑 **Unerwartete PHP-Dateien in Upload-/Datenordnern:** `' . implode('`, `', array_slice($suspicious, 0, 10)) . '`';
    }

    // 11b) Eigenes Integritäts-Siegel prüfen
    $tamper = gs_verify_integrity();
    if (!empty($tamper['tampered'])) {
        $alerts[] = '🛑 **Integritäts-Siegel verletzt:** `' . ($tamper['file'] ?? 'core') . '`';
    }

    // 11c) Auffällige Brute-Force-Aktivität (24h)
    try {
        $pdo = get_db();
        $st = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE attempted_at >= :since');
        $st->execute([':since' => time() - 86400]);
        $attempts = (int) $st->fetchColumn();
        if ($attempts >= 25) {
            $alerts[] = "⚠️ **Hohe Login-Fehlversuche (24h):** {$attempts} Versuche blockiert.";
        }
    } catch (Throwable) {
    }

    if ($alerts !== []) {
        gs_cron_discord_notify("🛡️ **Sicherheits-Wächter Alarm:**\n" . implode("\n", $alerts), true);
        gs_log_error('cron-security-scan', implode(' | ', $alerts), [], 'critical');
    }

    return [
        'ok'      => $alerts === [],
        'summary' => $alerts === [] ? 'Keine Auffälligkeiten' : (count($alerts) . ' Sicherheitswarnung(en)'),
    ];
}

// ============================================================================
// Task 12: Leise Gemini-Nachpflege über Nacht (Alt-Texte & Journal, alle 24 Std)
// ============================================================================
function gs_cron_task_gemini_backfill(string $root): array
{
    $geminiFile = $root . '/includes/gemini_seo.php';
    $apiKey = trim((string) get_setting('gemini_api_key', ''));
    if ($apiKey === '' || !is_file($geminiFile)) {
        return ['ok' => true, 'summary' => 'Übersprungen (kein Gemini API Key)'];
    }

    require_once $geminiFile;
    $altAdded = 0;
    $postsFilled = 0;

    // 12a) Bis zu 5 Bilder ohne Alt-Text in data/media-meta.json nachpflegen
    if (function_exists('gs_gemini_image_alt') && is_dir($root . '/assets/images')) {
        $metaPath = $root . '/data/media-meta.json';
        $meta = is_file($metaPath) ? (json_decode((string) @file_get_contents($metaPath), true) ?: []) : [];
        if (!is_array($meta)) {
            $meta = [];
        }
        $metaChanged = false;

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root . '/assets/images', FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $file) {
            if ($altAdded >= 5) {
                break;
            }
            if (!$file->isFile()) {
                continue;
            }
            $abs = $file->getPathname();
            $rel = '/' . ltrim(str_replace('\\', '/', substr($abs, strlen($root))), '/');
            if (str_contains($rel, '/.trash/') || str_contains($rel, '/og/') || !preg_match('/\.(webp|png|jpe?g)$/i', $rel)) {
                continue;
            }
            if (trim((string) ($meta[$rel]['alt'] ?? '')) !== '') {
                continue;
            }
            $alt = gs_gemini_image_alt($abs, 'de');
            if (is_string($alt) && trim($alt) !== '') {
                $meta[$rel] = array_merge($meta[$rel] ?? [], ['alt' => trim($alt)]);
                $metaChanged = true;
                $altAdded++;
            }
        }
        if ($metaChanged && is_dir($root . '/data')) {
            @file_put_contents($metaPath, json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL, LOCK_EX);
        }
    }

    // 12b) Bis zu 3 Journal-Posts ohne excerpt oder category ergänzen
    if (function_exists('gs_gemini_journal_fill') && is_dir($root . '/data/journal')) {
        foreach (['de', 'en'] as $lang) {
            $dir = $root . '/data/journal/' . $lang;
            if (!is_dir($dir)) {
                continue;
            }
            foreach (glob($dir . '/*.md') ?: [] as $mdPath) {
                if ($postsFilled >= 3) {
                    break 2;
                }
                $raw = (string) @file_get_contents($mdPath);
                if (!preg_match('/\A---\r?\n(.*?)\r?\n---\r?\n(.*)$/s', $raw, $m)) {
                    continue;
                }
                $fm = $m[1];
                $body = trim($m[2]);
                $hasExcerpt = preg_match('/^excerpt\s*:\s*\S+/mi', $fm) === 1;
                $hasCat = preg_match('/^category\s*:\s*\S+/mi', $fm) === 1;
                if ($hasExcerpt && $hasCat) {
                    continue;
                }
                $title = preg_match('/^title\s*:\s*(.+)$/mi', $fm, $tm) ? trim($tm[1], " \t\r\n\"'") : basename($mdPath, '.md');
                $fill = gs_gemini_journal_fill($title, $body, $lang);
                if (!is_array($fill)) {
                    continue;
                }
                $newFm = $fm;
                if (!$hasExcerpt && !empty($fill['excerpt'])) {
                    $newFm .= "\nexcerpt: " . str_replace(["\r", "\n"], ' ', trim((string) $fill['excerpt']));
                }
                if (!$hasCat && !empty($fill['category'])) {
                    $newFm .= "\ncategory: " . str_replace(["\r", "\n"], ' ', trim((string) $fill['category']));
                }
                if ($newFm !== $fm) {
                    @file_put_contents($mdPath, "---\n" . $newFm . "\n---\n" . $m[2], LOCK_EX);
                    $postsFilled++;
                }
            }
        }
    }

    return [
        'ok'      => true,
        'summary' => "{$altAdded} Alt-Texte · {$postsFilled} Journal-Posts ergänzt",
    ];
}

// ============================================================================
// Task 13: Broken-Link- & Fehlende-Bilder-Checker (wöchentlich / 7 Tage)
// ============================================================================
function gs_cron_task_link_check(string $root): array
{
    $dataDir = $root . '/data';
    if (!is_dir($dataDir)) {
        return ['ok' => true, 'summary' => 'Kein data/-Ordner (übersprungen)'];
    }

    $missingAssets = [];
    $externalUrls = [];

    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dataDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($it as $file) {
        if (!$file->isFile() || !preg_match('/\.(json|md)$/i', $file->getFilename())) {
            continue;
        }
        $relSource = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($root))), '/');
        $content = (string) @file_get_contents($file->getPathname());

        // Lokale /assets/images/... Pfade prüfen
        if (preg_match_all('#/assets/(?:images|icons)/[A-Za-z0-9_./-]+\.(?:png|jpe?g|webp|gif|svg|mp4|webm)#i', $content, $am)) {
            foreach (array_unique($am[0]) as $assetPath) {
                if (!is_file($root . $assetPath)) {
                    $missingAssets[$assetPath] = $relSource;
                }
            }
        }

        // Externe HTTP(S)-Links einsammeln
        if (preg_match_all('#https?://[A-Za-z0-9._~:/?\#\[\]@!$&\'()*+,;=%-]+#', $content, $um)) {
            foreach (array_unique($um[0]) as $u) {
                $clean = rtrim($u, '.,;)"\'');
                $host = strtolower((string) parse_url($clean, PHP_URL_HOST));
                if ($host === '' || str_contains($host, 'localhost') || preg_match('/(instagram\.com|x\.com|twitter\.com|tiktok\.com|linkedin\.com|facebook\.com|schema\.org)$/i', $host)) {
                    continue;
                }
                $externalUrls[$clean] = $relSource;
            }
        }
    }

    $brokenLinks = [];
    foreach (array_slice($externalUrls, 0, 35, true) as $url => $src) {
        $res = gs_http('HEAD', $url, ['timeout' => 4, 'connectTimeout' => 3]);
        $code = (int) ($res['status'] ?? 0);
        if ($code === 405 || $code === 403 || $code === 0) {
            $res = gs_http('GET', $url, ['timeout' => 4, 'connectTimeout' => 3]);
            $code = (int) ($res['status'] ?? 0);
        }
        if ($code === 404 || $code === 410 || $code >= 500) {
            $brokenLinks[] = "• `HTTP {$code}` {$url} *(in {$src})*";
        }
    }

    $lines = [];
    foreach (array_slice($missingAssets, 0, 10, true) as $asset => $src) {
        $lines[] = "• Fehlendes Bild: `{$asset}` *(in {$src})*";
    }
    foreach (array_slice($brokenLinks, 0, 10) as $bl) {
        $lines[] = $bl;
    }

    if ($lines !== []) {
        gs_cron_discord_notify("🔗 **Wöchentlicher Link- & Bilder-Check:**\n" . implode("\n", $lines), false);
    }

    return [
        'ok'      => true,
        'summary' => count($missingAssets) . ' fehlende Bilder · ' . count($brokenLinks) . ' tote Links',
    ];
}

// ============================================================================
// Task 14: Wöchentlicher 404-Tracker-Report & Bereinigung (7 Tage)
// ============================================================================
function gs_cron_task_notfound_report(): array
{
    $all = gs_store_list('warp_404_hits', null, 500);
    $cutoff = time() - (30 * 86400);
    $top = [];
    $pruned = 0;

    foreach ($all as $item) {
        $d = $item['data'] ?? [];
        $hits = (int) ($d['hits'] ?? 0);
        $lastTs = strtotime((string) ($d['lastSeen'] ?? '')) ?: 0;
        if ($hits <= 1 && $lastTs > 0 && $lastTs < $cutoff) {
            gs_store_delete('warp_404_hits', (string) $item['key']);
            $pruned++;
            continue;
        }
        if ($hits >= 2 && !empty($d['path'])) {
            $top[] = ['path' => (string) $d['path'], 'hits' => $hits];
        }
    }

    usort($top, static fn (array $a, array $b): int => $b['hits'] <=> $a['hits']);
    $topSlice = array_slice($top, 0, 8);

    if ($topSlice !== []) {
        $lines = array_map(
            static fn (array $row): string => "• `{$row['path']}` ({$row['hits']}×)",
            $topSlice
        );
        gs_cron_discord_notify("🧭 **Top-404-Pfade (Redirect-Vorschläge für Nordik):**\n" . implode("\n", $lines), false);
    }

    return [
        'ok'      => true,
        'summary' => count($topSlice) . ' relevante 404-Pfade · ' . $pruned . ' alte bereinigt',
    ];
}

// ============================================================================
// Orchestrierung & Status-Report speichern
// ============================================================================

$schedule = [
    'jobs'               => ['interval' => 240,    'fn' => static fn (): array => gs_cron_task_jobs()],
    'scheduled_posts'    => ['interval' => 240,    'fn' => static fn (): array => gs_cron_task_scheduled_posts($root)],
    'maintenance_window' => ['interval' => 240,    'fn' => static fn (): array => gs_cron_task_maintenance_window($root)],
    'social_warm'        => ['interval' => 900,    'fn' => static fn (): array => gs_cron_task_social_warm($root)],
    'hub_monitor'        => ['interval' => 900,    'fn' => static fn (): array => gs_cron_task_hub_monitor($root)],
    'hygiene'            => ['interval' => 21600,  'fn' => static fn (): array => gs_cron_task_hygiene($root)],
    'seo_geo_sync'       => ['interval' => 21600,  'fn' => static fn (): array => gs_cron_task_seo_geo_sync($root)],
    'indexnow'           => ['interval' => 21600,  'fn' => static fn (): array => gs_cron_task_indexnow($root)],
    'backup'             => ['interval' => 86400,  'fn' => static fn (): array => gs_cron_task_backup($root)],
    'digest'             => ['interval' => 86400,  'fn' => static fn (): array => gs_cron_task_digest($root)],
    'ssl_monitor'        => ['interval' => 86400,  'fn' => static fn (): array => gs_cron_task_ssl_monitor($root)],
    'security_scan'      => ['interval' => 86400,  'fn' => static fn (): array => gs_cron_task_security_scan($root)],
    'gemini_backfill'    => ['interval' => 86400,  'fn' => static fn (): array => gs_cron_task_gemini_backfill($root)],
    'link_check'         => ['interval' => 604800, 'fn' => static fn (): array => gs_cron_task_link_check($root)],
    'notfound_report'    => ['interval' => 604800, 'fn' => static fn (): array => gs_cron_task_notfound_report()],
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
