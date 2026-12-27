<?php
/**
 * Gamet Studios — Visual CMS API (api/cms.php)
 * Liest und speichert alle JSON-Daten, Seiten-Layouts, Sektions-Übergänge,
 * Journal-Markdown-Artikel sowie Bilduploads und triggert bei Bedarf tools/build.py.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/engine.php';
require_once __DIR__ . '/../includes/discord.php';
require_once __DIR__ . '/../includes/oidc.php';
require_once __DIR__ . '/../includes/gemini_seo.php';

header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

set_exception_handler(static function (Throwable $e): void {
    if (function_exists('gs_log_error')) {
        gs_log_error('php-exception', $e->getMessage(), [
            'file' => basename($e->getFile()),
            'line' => $e->getLine(),
        ]);
    }
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode(['ok' => false, 'error' => 'Interner Serverfehler (im Error-Log protokolliert).'], JSON_UNESCAPED_UNICODE);
    exit;
});

$root = dirname(__DIR__);
$pdo = get_db();

function cms_json(array $payload, int $status = 200): never
{
    gs_json($payload, $status);
}

function cms_read_json(string $relPath): array
{
    global $root;
    $full = $root . '/' . ltrim($relPath, '/');
    if (!is_file($full)) {
        return [];
    }
    $decoded = json_decode(file_get_contents($full) ?: '{}', true);
    return is_array($decoded) ? $decoded : [];
}

function cms_write_json(string $relPath, array $data): bool
{
    global $root;
    $full = $root . '/' . ltrim($relPath, '/');
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }
    return file_put_contents($full, $json . "\n", LOCK_EX) !== false;
}

function cms_load_journal_posts(): array
{
    global $root;
    $dir = $root . '/data/journal/de';
    $indexFile = $dir . '/index.json';
    $slugs = is_file($indexFile) ? (json_decode(file_get_contents($indexFile) ?: '[]', true) ?: []) : [];

    $posts = [];
    foreach ($slugs as $slug) {
        $mdFile = $dir . '/' . basename((string) $slug) . '.md';
        if (!is_file($mdFile)) {
            continue;
        }
        $raw = file_get_contents($mdFile) ?: '';
        $meta = [
            'slug'         => $slug,
            'title'        => $slug,
            'date'         => date('Y-m-d'),
            'excerpt'      => '',
            'category'     => 'Essay',
            'author'       => 'Gamet Studios',
            'cover'        => '',
            'cover_credit' => '',
            'body'         => $raw,
        ];
        if (preg_match('/^---\R(.*?)\R---\R?(.*)$/s', $raw, $m)) {
            $front = $m[1];
            $meta['body'] = ltrim($m[2]);
            foreach (preg_split('/\R/', $front) as $line) {
                if (strpos($line, ':') !== false) {
                    [$k, $v] = explode(':', $line, 2);
                    $k = trim($k);
                    $v = trim($v);
                    if (array_key_exists($k, $meta)) {
                        $meta[$k] = $v;
                    }
                }
            }
        }
        $meta['builtHtmlExists'] = is_file($root . '/de/journal/' . basename((string) $slug) . '.html');
        $posts[] = $meta;
    }
    return $posts;
}

function cms_save_journal_posts(array $posts): array
{
    global $root;
    $dir = $root . '/data/journal/de';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }

    $slugs = [];
    foreach ($posts as $p) {
        $slug = preg_replace('/[^a-z0-9-]+/', '-', strtolower(trim((string) ($p['slug'] ?? ''))));
        $slug = trim($slug ?: 'post-' . time(), '-');
        if ($slug === 'post-template') {
            $slug = 'post-template-artikel';
        }
        $slugs[] = $slug;

        $frontLines = [
            '---',
            'title: ' . str_replace(["\r", "\n"], ' ', trim((string) ($p['title'] ?? $slug))),
            'date: ' . str_replace(["\r", "\n"], ' ', trim((string) ($p['date'] ?? date('Y-m-d')))),
            'excerpt: ' . str_replace(["\r", "\n"], ' ', trim((string) ($p['excerpt'] ?? ''))),
            'category: ' . str_replace(["\r", "\n"], ' ', trim((string) ($p['category'] ?? 'Essay'))),
            'author: ' . str_replace(["\r", "\n"], ' ', trim((string) ($p['author'] ?? 'Gamet Studios'))),
        ];
        if (!empty($p['cover'])) {
            $frontLines[] = 'cover: ' . str_replace(["\r", "\n"], ' ', trim((string) $p['cover']));
        }
        if (!empty($p['cover_credit'])) {
            $frontLines[] = 'cover_credit: ' . str_replace(["\r", "\n"], ' ', trim((string) $p['cover_credit']));
        }
        $frontLines[] = '---';
        $frontLines[] = '';
        $body = rtrim((string) ($p['body'] ?? '')) . "\n";

        file_put_contents($dir . '/' . $slug . '.md', implode("\n", $frontLines) . $body, LOCK_EX);
    }

    $uniqueSlugs = array_values(array_unique($slugs));

    // Verwaiste .md Dateien aufräumen, falls ein Artikel im CMS gelöscht oder umbenannt wurde
    foreach (scandir($dir) ?: [] as $existing) {
        if (substr($existing, -3) === '.md') {
            $existingSlug = substr($existing, 0, -3);
            if (!in_array($existingSlug, $uniqueSlugs, true)) {
                @unlink($dir . '/' . $existing);
            }
        }
    }

    file_put_contents(
        $dir . '/index.json',
        json_encode($uniqueSlugs, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n",
        LOCK_EX
    );

    // tools/build.py ausführen, um vollwertige Blog-Posts (/de/journal/<slug>.html + /en/journal/<slug>.html) zu generieren
    $buildScript = $root . '/tools/build.py';
    $buildOut = [];
    $buildCode = -1;
    if (is_file($buildScript) && function_exists('exec')) {
        @exec('python3 ' . escapeshellarg($buildScript) . ' 2>&1', $buildOut, $buildCode);
    }

    return [
        'ok'     => ($buildCode === 0),
        'code'   => $buildCode,
        'output' => implode("\n", $buildOut),
        'slugs'  => $uniqueSlugs,
    ];
}

function cms_list_images(): array
{
    global $root;
    $folders = [
        ['key' => 'icons', 'dir' => '/assets/icons'],
        ['key' => 'backgrounds', 'dir' => '/assets/images/backgrounds'],
        ['key' => 'projects', 'dir' => '/assets/images/projects'],
        ['key' => 'members', 'dir' => '/assets/images/members'],
        ['key' => 'journal', 'dir' => '/assets/images/journal'],
        ['key' => 'og', 'dir' => '/assets/images/og'],
    ];
    $out = [];
    foreach ($folders as $f) {
        $dir = $root . $f['dir'];
        if (!is_dir($dir)) {
            continue;
        }
        foreach (scandir($dir) ?: [] as $file) {
            if ($file[0] === '.') {
                continue;
            }
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            if (preg_match('/-(400w|800w|1600w)\.webp$/i', $file) || preg_match('/-poster\.jpg$/i', $file)) {
                continue;
            }
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'svg', 'ico', 'mp4', 'webm', 'mov'], true)) {
                $out[] = [
                    'folder' => $f['key'],
                    'name'   => $file,
                    'url'    => $f['dir'] . '/' . $file,
                    'type'   => in_array($ext, ['mp4', 'webm', 'mov'], true) ? 'video' : 'image',
                ];
            }
        }
    }
    return $out;
}

function cms_media_trash_dir(): string
{
    global $root;
    $dir = $root . '/assets/images/.trash';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $ht = $dir . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "Require all denied\nDeny from all\n");
    }
    return $dir;
}

function cms_list_media_trash(): array
{
    $dir = cms_media_trash_dir();
    $idxFile = $dir . '/.ht_trash.json';
    $items = is_file($idxFile) ? (json_decode((string) file_get_contents($idxFile), true) ?: []) : [];
    $now = time();
    $kept = [];
    $changed = false;
    foreach ($items as $it) {
        if (!is_array($it) || empty($it['id']) || empty($it['trashFile'])) {
            $changed = true;
            continue;
        }
        $exp = (int) ($it['expiresTs'] ?? 0);
        $absTrash = $dir . '/' . basename((string) $it['trashFile']);
        if (($exp > 0 && $now > $exp) || !is_file($absTrash)) {
            @unlink($absTrash);
            $changed = true;
            continue;
        }
        $kept[] = $it;
    }
    if ($changed) {
        @file_put_contents($idxFile, json_encode($kept, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }
    return $kept;
}

function cms_load_media_meta(): array
{
    return cms_read_json('data/media-meta.json');
}

function cms_dsgvo_apply_retention(bool $force = false): int
{
    global $pdo;
    $days = (int) get_setting('dsgvo_retention_days', '0');
    if ($days <= 0) {
        return 0;
    }
    $lastRun = (int) get_setting('gs_dsgvo_last_run', '0');
    if (!$force && (time() - $lastRun) < 3600) {
        return 0;
    }
    set_setting('gs_dsgvo_last_run', (string) time());
    $cutoff = date('c', time() - ($days * 86400));
    $mode = get_setting('dsgvo_mode', 'anonymize') === 'delete' ? 'delete' : 'anonymize';

    if ($mode === 'delete') {
        $stmt = $pdo->prepare('DELETE FROM submissions WHERE created_at < :cutoff');
        $stmt->execute([':cutoff' => $cutoff]);
        $cnt = $stmt->rowCount();
    } else {
        $stmt = $pdo->prepare(
            "UPDATE submissions
             SET name = '[Anonymisiert]', email = '', subject = '[DSGVO anonymisiert]', data_json = '{\"hinweis\":\"Automatisch nach Aufbewahrungsfrist anonymisiert\"}'
             WHERE created_at < :cutoff AND name != '[Anonymisiert]'"
        );
        $stmt->execute([':cutoff' => $cutoff]);
        $cnt = $stmt->rowCount();
    }
    if ($cnt > 0) {
        cms_safe_log_audit(null, 'dsgvo_cleanup', $cnt . ' Einsendungen (' . $mode . ', älter als ' . $days . ' Tage)');
    }
    return $cnt;
}

function cms_load_active_sessions(array $user): array
{
    global $pdo;
    if (function_exists('gs_prune_dead_sessions')) {
        gs_prune_dead_sessions($pdo);
    }
    $curSid = session_id();
    if (is_admin()) {
        $rows = $pdo->query('SELECT id, session_id, user_id, user_email, user_name, ip, user_agent, created_at, last_seen FROM user_sessions WHERE revoked_at IS NULL ORDER BY last_seen DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $st = $pdo->prepare('SELECT id, session_id, user_id, user_email, user_name, ip, user_agent, created_at, last_seen FROM user_sessions WHERE revoked_at IS NULL AND user_id = :uid ORDER BY last_seen DESC LIMIT 20');
        $st->execute([':uid' => (int) ($user['id'] ?? 0)]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    }
    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'id'        => (int) $r['id'],
            'userName'  => (string) $r['user_name'],
            'userEmail' => (string) $r['user_email'],
            'ip'        => (string) $r['ip'],
            'userAgent' => (string) $r['user_agent'],
            'createdAt' => (string) $r['created_at'],
            'lastSeen'  => (string) $r['last_seen'],
            'isCurrent' => ($curSid !== '' && $r['session_id'] === $curSid),
        ];
    }
    return $out;
}

function cms_user_totp_enabled(array $user): bool
{
    global $pdo;
    if (($user['auth_provider'] ?? 'local') !== 'local') {
        return false;
    }
    $st = $pdo->prepare('SELECT totp_enabled FROM users WHERE id = :id LIMIT 1');
    $st->execute([':id' => (int) ($user['id'] ?? 0)]);
    return (int) $st->fetchColumn() === 1;
}

function cms_finalize_uploaded_media(string $converted, string $targetDir, string &$finalUrl): array
{
    $cloudOptimized = false;
    if (gs_cloud_configured() && is_file($converted)) {
        $convExt = strtolower(pathinfo($converted, PATHINFO_EXTENSION));
        $baseNoExt = pathinfo($converted, PATHINFO_FILENAME);
        $fSize = (int) @filesize($converted);
        if (in_array($convExt, ['jpg', 'jpeg', 'png', 'webp'], true) && $fSize > 0 && $fSize <= 10 * 1024 * 1024) {
            $opt = gs_cloud_call('/v1/media/optimize-image', [
                'imageBase64' => base64_encode((string) file_get_contents($converted)),
                'ext'         => $convExt,
            ], 20);
            if (!empty($opt['ok']) && is_array($opt['json']['variants'] ?? null)) {
                foreach ($opt['json']['variants'] as $wKey => $b64) {
                    $bin = base64_decode((string) $b64, true);
                    if ($bin !== false && strlen($bin) > 64) {
                        @file_put_contents($targetDir . '/' . $baseNoExt . '-' . preg_replace('/[^0-9a-z]/i', '', (string) $wKey) . '.webp', $bin, LOCK_EX);
                        $cloudOptimized = true;
                    }
                }
            }
        } elseif (in_array($convExt, ['mp4', 'webm', 'mov'], true) && $fSize > 0 && $fSize <= 11 * 1024 * 1024) {
            $vOpt = gs_cloud_call('/v1/media/optimize-video', [
                'videoBase64' => base64_encode((string) file_get_contents($converted)),
                'ext'         => $convExt,
            ], 60);
            if (!empty($vOpt['ok']) && !empty($vOpt['json']['mp4Base64'])) {
                $mp4Bin = base64_decode((string) $vOpt['json']['mp4Base64'], true);
                if ($mp4Bin !== false && strlen($mp4Bin) > 512) {
                    $mp4Dest = $targetDir . '/' . $baseNoExt . '.mp4';
                    if ($mp4Dest !== $converted) {
                        @unlink($converted);
                    }
                    @file_put_contents($mp4Dest, $mp4Bin, LOCK_EX);
                    @chmod($mp4Dest, 0644);
                    $finalUrl = dirname($finalUrl) . '/' . basename($mp4Dest);
                    $cloudOptimized = true;
                    if (!empty($vOpt['json']['posterBase64'])) {
                        $posBin = base64_decode((string) $vOpt['json']['posterBase64'], true);
                        if ($posBin !== false && strlen($posBin) > 64) {
                            @file_put_contents($targetDir . '/' . $baseNoExt . '-poster.jpg', $posBin, LOCK_EX);
                        }
                    }
                }
            }
        }
    }

    $mediaMeta = cms_load_media_meta();
    $upExt = strtolower(pathinfo($converted, PATHINFO_EXTENSION));
    if (in_array($upExt, ['jpg', 'jpeg', 'png', 'webp'], true) && empty($mediaMeta[$finalUrl]['alt'])) {
        $genAlt = gs_gemini_image_alt($converted, 'de');
        if ($genAlt !== null && $genAlt !== '') {
            $curEntry = is_array($mediaMeta[$finalUrl] ?? null) ? $mediaMeta[$finalUrl] : [];
            $curEntry['alt'] = $genAlt;
            $curEntry['updatedAt'] = date('c');
            $mediaMeta[$finalUrl] = $curEntry;
            cms_write_json('data/media-meta.json', $mediaMeta);
        }
    }

    return ['cloudOptimized' => $cloudOptimized, 'mediaMeta' => $mediaMeta];
}

function cms_load_submissions(): array
{
    global $pdo;
    cms_dsgvo_apply_retention(false);
    $rows = $pdo->query('SELECT * FROM submissions ORDER BY created_at DESC')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['id'] = (int) $r['id'];
        $r['fields'] = json_decode((string) ($r['data_json'] ?? '{}'), true) ?: [];
    }
    return $rows;
}

function cms_require_admin(): void
{
    if (!is_admin()) {
        cms_json(['ok' => false, 'error' => 'Diese Aktion erfordert Admin-Rechte.'], 403);
    }
}

function cms_safe_log_audit(?array $user, string $action, string $summary = ''): void
{
    if (function_exists('log_audit')) {
        log_audit($user, $action, $summary);
    }
}

function cms_safe_get_audit_log(int $limit = 60): array
{
    return function_exists('get_audit_log') ? get_audit_log($limit) : [];
}

function cms_load_changelog(): array
{
    global $root;
    $path = $root . '/cms/changelog.json';
    if (!is_file($path)) {
        return ['latestId' => '', 'releases' => []];
    }
    $data = json_decode((string) file_get_contents($path), true);
    return is_array($data) ? $data : ['latestId' => '', 'releases' => []];
}

function cms_snapshot_dir(): string
{
    return STORAGE_DIR . '/snapshots';
}

function cms_snapshot_files(): array
{
    return [
        'site'       => 'data/site.json',
        'layout'     => 'data/layout.json',
        'pagesDe'    => 'data/de/pages.json',
        'pagesEn'    => 'data/en/pages.json',
        'projectsDe' => 'data/de/projects.json',
        'projectsEn' => 'data/en/projects.json',
        'membersDe'  => 'data/de/members.json',
        'membersEn'  => 'data/en/members.json',
    ];
}

function cms_is_excluded_export_path(string $relPath): bool
{
    $rel = str_replace('\\', '/', $relPath);
    $base = basename($rel);
    if ($base === '' || $base === '.DS_Store' || str_starts_with($base, '.env')) {
        return true;
    }
    if (stripos($rel, 'conflicted copy') !== false) {
        return true;
    }
    if (str_starts_with($rel, 'control/')) {
        return true;
    }
    if (preg_match('/\.(bak|old|backup|orig|swp|log|lock)$/i', $base)) {
        return true;
    }
    return false;
}

/**
 * Prüft Binärdateien auf eingebettete PHP-/Phar-Payloads (auch am Ende großer Dateien / Polyglots).
 */
function cms_file_contains_executable_payload(string $filePath): bool
{
    $fp = @fopen($filePath, 'rb');
    if (!$fp) {
        return true;
    }
    $tail = '';
    while (!feof($fp)) {
        $chunk = (string) fread($fp, 262144);
        if ($chunk === '') {
            break;
        }
        $buf = $tail . $chunk;
        if (preg_match('/<\?(?:php|=)/i', $buf) || stripos($buf, 'phar://') !== false) {
            fclose($fp);
            return true;
        }
        $tail = substr($chunk, -64);
    }
    fclose($fp);
    return false;
}

/**
 * Bereinigt SVG-Dateien strikt gegen Stored-XSS, XXE und externe Skript-/Event-Injektionen.
 */
function cms_sanitize_svg_file(string $filePath): bool
{
    $size = (int) @filesize($filePath);
    if ($size <= 0 || $size > 4 * 1024 * 1024) {
        return false;
    }
    $raw = (string) @file_get_contents($filePath);
    if ($raw === '' || preg_match('/<!ENTITY|<!DOCTYPE|<\?(?:php|=)/i', $raw)) {
        return false;
    }
    $prev = libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $loaded = $dom->loadXML($raw, LIBXML_NONET | LIBXML_NOENT | LIBXML_COMPACT);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    if (!$loaded || !$dom->documentElement || strtolower($dom->documentElement->localName ?? '') !== 'svg') {
        return false;
    }

    $blockedTags = ['script', 'foreignobject', 'iframe', 'object', 'embed', 'applet', 'meta', 'base', 'link', 'audio', 'video'];
    $xpath = new DOMXPath($dom);
    foreach ($xpath->query('//*') ?: [] as $node) {
        if (!($node instanceof DOMElement)) {
            continue;
        }
        $tag = strtolower($node->localName ?: $node->nodeName);
        if (in_array($tag, $blockedTags, true)) {
            $node->parentNode?->removeChild($node);
            continue;
        }
        $toRemove = [];
        foreach ($node->attributes as $attr) {
            $aName = strtolower($attr->nodeName);
            $aLocal = strtolower($attr->localName ?: $attr->nodeName);
            $aVal = trim($attr->nodeValue);
            if (str_starts_with($aName, 'on') || str_starts_with($aLocal, 'on')) {
                $toRemove[] = $attr->nodeName;
                continue;
            }
            if (in_array($aLocal, ['href', 'src', 'action', 'formaction', 'xlink:href'], true) || str_ends_with($aName, ':href')) {
                $normVal = preg_replace('/[\s\x00-\x1F]+/', '', strtolower($aVal)) ?? '';
                if (
                    str_starts_with($normVal, 'javascript:') ||
                    str_starts_with($normVal, 'vbscript:') ||
                    (str_starts_with($normVal, 'data:') && !preg_match('#^data:image/(png|jpeg|webp|gif);base64,[a-z0-9+/=]+$#i', $normVal)) ||
                    preg_match('#^https?://#i', $normVal) ||
                    str_starts_with($normVal, '//')
                ) {
                    $toRemove[] = $attr->nodeName;
                }
            }
            if ($aLocal === 'style' && preg_match('/expression\s*\(|javascript\s*:|url\s*\(\s*["\']?\s*(?:https?:|javascript:|data:(?!image\/(?:png|jpeg|webp|gif);base64))/i', $aVal)) {
                $toRemove[] = $attr->nodeName;
            }
        }
        foreach ($toRemove as $rmName) {
            $node->removeAttribute($rmName);
        }
    }

    $cleanXml = $dom->saveXML($dom->documentElement);
    if (!is_string($cleanXml) || $cleanXml === '') {
        return false;
    }
    return file_put_contents($filePath, $cleanXml . "\n", LOCK_EX) !== false;
}

/**
 * Validiert echte Datei-Magic-Bytes (MIME), Bildstruktur, SVG-Sicherheit & Abwesenheit von PHP-Code.
 * Gibt null bei Erfolg oder eine Fehlermeldung zurück.
 */
function cms_validate_and_sanitize_media(string $filePath, string $ext): ?string
{
    $ext = strtolower($ext);
    $allowedMimeMap = [
        'jpg'  => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png'  => ['image/png'],
        'webp' => ['image/webp'],
        'gif'  => ['image/gif'],
        'ico'  => ['image/x-icon', 'image/vnd.microsoft.icon', 'image/png'],
        'svg'  => ['image/svg+xml', 'text/xml', 'application/xml', 'text/plain'],
        'mp4'  => ['video/mp4'],
        'webm' => ['video/webm'],
        'mov'  => ['video/quicktime', 'video/mp4'],
    ];
    if (!isset($allowedMimeMap[$ext])) {
        return 'Dateiendung nicht erlaubt (' . $ext . ').';
    }
    if (!is_file($filePath) || (int) @filesize($filePath) <= 0) {
        return 'Hochgeladene Datei ist leer.';
    }
    if ((int) @filesize($filePath) > 64 * 1024 * 1024) {
        return 'Datei überschreitet das Sicherheitslimit von 64 MB.';
    }
    if (cms_file_contains_executable_payload($filePath)) {
        return 'Datei wurde abgelehnt (ausführbarer Code / PHP-Tags erkannt).';
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $realMime = strtolower((string) $finfo->file($filePath));
    if (!in_array($realMime, $allowedMimeMap[$ext], true)) {
        return 'Dateiinhalt (' . $realMime . ') passt nicht zur Endung .' . $ext . '.';
    }

    if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
        if (@getimagesize($filePath) === false) {
            return 'Ungültige oder manipulierte Bilddatei.';
        }
    } elseif ($ext === 'svg') {
        if (!cms_sanitize_svg_file($filePath)) {
            return 'Ungültige oder unsichere SVG-Datei.';
        }
    }
    return null;
}

function cms_create_snapshot(?array $user, string $reason = 'Speichern'): ?string
{
    global $root;
    $dir = cms_snapshot_dir();
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    } else {
        @chmod($dir, 0700);
    }
    if (!is_dir($dir) || !is_writable($dir)) {
        return null;
    }
    $files = [];
    foreach (cms_snapshot_files() as $key => $rel) {
        $abs = $root . '/' . $rel;
        if (is_file($abs)) {
            $files[$key] = json_decode((string) file_get_contents($abs), true);
        }
    }
    $id = date('Ymd-His') . '-' . bin2hex(random_bytes(3));
    $payload = [
        'id'        => $id,
        'createdAt' => date('c'),
        'user'      => $user['name'] ?? 'System',
        'reason'    => $reason,
        'files'     => $files,
    ];
    @file_put_contents($dir . '/.ht_snap_' . $id . '.json', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    @chmod($dir . '/.ht_snap_' . $id . '.json', 0600);

    // Nur die letzten 15 Snapshots behalten
    $all = glob($dir . '/.ht_snap_*.json') ?: [];
    rsort($all);
    foreach (array_slice($all, 15) as $old) {
        @unlink($old);
    }
    return $id;
}

function cms_list_snapshots(): array
{
    $dir = cms_snapshot_dir();
    if (!is_dir($dir)) {
        return [];
    }
    $all = glob($dir . '/.ht_snap_*.json') ?: [];
    rsort($all);
    $out = [];
    foreach (array_slice($all, 0, 15) as $file) {
        $data = json_decode((string) @file_get_contents($file), true);
        if (is_array($data) && !empty($data['id'])) {
            $out[] = [
                'id'        => (string) $data['id'],
                'createdAt' => (string) ($data['createdAt'] ?? ''),
                'user'      => (string) ($data['user'] ?? ''),
                'reason'    => (string) ($data['reason'] ?? ''),
            ];
        }
    }
    return $out;
}

function cms_generate_sitemap(): bool
{
    global $root;
    $baseUrl = rtrim(get_setting('site_url', defined('SITE_URL') ? SITE_URL : ''), '/');
    if ($baseUrl === '' && function_exists('gs_trusted_base_url')) {
        $baseUrl = gs_trusted_base_url();
    }
    if ($baseUrl === '') {
        return false;
    }
    $layout = cms_read_json('data/layout.json');
    $urls = [];
    foreach (($layout['pages'] ?? []) as $pKey => $pCfg) {
        foreach (['pathDe', 'pathEn'] as $pk) {
            $path = trim((string) ($pCfg[$pk] ?? ''));
            if ($path !== '') {
                $urls[] = $baseUrl . '/' . ltrim($path, '/');
            }
        }
    }
    foreach (cms_load_journal_posts() as $post) {
        if (($post['status'] ?? 'published') === 'draft') {
            continue;
        }
        $slug = trim((string) ($post['slug'] ?? ''));
        if ($slug !== '') {
            $urls[] = $baseUrl . '/de/journal/' . $slug;
            $urls[] = $baseUrl . '/en/journal/' . $slug;
        }
    }
    $urls = array_values(array_unique($urls));
    $today = date('Y-m-d');
    $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
    foreach ($urls as $u) {
        $xml .= "  <url><loc>" . htmlspecialchars($u, ENT_XML1, 'UTF-8') . "</loc><lastmod>{$today}</lastmod></url>\n";
    }
    $xml .= "</urlset>\n";
    $ok = @file_put_contents($root . '/sitemap.xml', $xml, LOCK_EX) !== false;
    if ($ok) {
        @chmod($root . '/sitemap.xml', 0644);
    }
    return $ok;
}

function cms_find_unused_images(): array
{
    global $root;
    $images = cms_list_images();
    $haystack = '';
    foreach (glob($root . '/data/*.json') ?: [] as $f) {
        $haystack .= @file_get_contents($f);
    }
    foreach (['de', 'en'] as $lang) {
        foreach (glob($root . '/data/' . $lang . '/*.json') ?: [] as $f) {
            $haystack .= @file_get_contents($f);
        }
        foreach (glob($root . '/' . $lang . '/*.html') ?: [] as $f) {
            $haystack .= @file_get_contents($f);
        }
    }
    $unused = [];
    foreach ($images as $img) {
        $url = (string) ($img['url'] ?? '');
        if ($url === '' || ($img['folder'] ?? '') === 'icons' || ($img['folder'] ?? '') === 'og') {
            continue;
        }
        if (!str_contains($haystack, $url)) {
            $unused[] = $url;
        }
    }
    return $unused;
}

function cms_health_check(): array
{
    global $root;
    $oidcCfg = oidc_config();
    $checks = [
        ['label' => 'PHP-Version', 'ok' => version_compare(PHP_VERSION, '8.1.0', '>='), 'detail' => 'PHP ' . PHP_VERSION],
        ['label' => 'SQLite Datenbank (644)', 'ok' => is_file(DB_PATH) && is_writable(DB_PATH), 'detail' => is_writable(DB_PATH) ? 'Beschreibbar' : 'Nicht beschreibbar (chmod 644 prüfen)'],
        ['label' => 'Ordner storage/ & data/', 'ok' => is_writable(STORAGE_DIR) && is_writable($root . '/data'), 'detail' => (is_writable(STORAGE_DIR) && is_writable($root . '/data')) ? 'Beschreibbar' : 'Schreibrechte fehlen'],
        ['label' => 'Ordner assets/images/', 'ok' => is_writable($root . '/assets/images'), 'detail' => is_writable($root . '/assets/images') ? 'Beschreibbar' : 'Schreibrechte fehlen'],
        ['label' => 'ZipArchive (Backup/Core-Update)', 'ok' => class_exists('ZipArchive'), 'detail' => class_exists('ZipArchive') ? 'Aktiv' : 'Fehlt'],
        ['label' => 'cURL (Authentik/Discord/Turnstile)', 'ok' => function_exists('curl_init'), 'detail' => function_exists('curl_init') ? 'Aktiv' : 'Fehlt'],
        ['label' => 'GD WebP-Konvertierung', 'ok' => function_exists('imagewebp'), 'detail' => function_exists('imagewebp') ? 'Aktiv (JPG/PNG → WebP)' : 'Nicht verfügbar (Upload ohne Konvertierung)'],
        ['label' => 'Authentik SSO (OIDC)', 'ok' => oidc_is_ready(), 'detail' => oidc_is_ready() ? 'Aktiv & konfiguriert' : ($oidcCfg['enabled'] ? 'Unvollständig' : 'Deaktiviert')],
    ];
    return $checks;
}

function cms_maybe_convert_webp(string $destPath, string $folder): string
{
    if ($folder === 'icons' || !function_exists('imagewebp')) {
        return $destPath;
    }
    $ext = strtolower(pathinfo($destPath, PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
        return $destPath;
    }
    $src = ($ext === 'png') ? @imagecreatefrompng($destPath) : @imagecreatefromjpeg($destPath);
    if (!$src) {
        return $destPath;
    }
    $w = imagesx($src);
    $h = imagesy($src);
    $maxW = 1920;
    $target = $src;
    if ($w > $maxW && $w > 0 && $h > 0) {
        $newH = (int) round($h * ($maxW / $w));
        $resized = imagecreatetruecolor($maxW, $newH);
        imagealphablending($resized, false);
        imagesavealpha($resized, true);
        imagecopyresampled($resized, $src, 0, 0, 0, 0, $maxW, $newH, $w, $h);
        imagedestroy($src);
        $target = $resized;
    } else {
        imagepalettetotruecolor($target);
        imagealphablending($target, true);
        imagesavealpha($target, true);
    }
    $webpPath = preg_replace('/\.(jpe?g|png)$/i', '.webp', $destPath);
    $ok = @imagewebp($target, $webpPath, 84);
    imagedestroy($target);
    if ($ok && is_file($webpPath)) {
        if ($webpPath !== $destPath) {
            @unlink($destPath);
        }
        @chmod($webpPath, 0644);
        return $webpPath;
    }
    return $destPath;
}

function cms_load_users(): array
{
    global $pdo;
    $rows = $pdo->query('SELECT id, name, email, role, created_at FROM users ORDER BY created_at ASC')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$u) {
        $u['id'] = (int) $u['id'];
        $u['role'] = in_array(($u['role'] ?? 'admin'), ['admin', 'editor'], true) ? $u['role'] : 'admin';
    }
    return $rows;
}

function cms_load_system_settings(): array
{
    return [
        'discord_webhook_url'      => get_setting('discord_webhook_url', ''),
        'discord_role_id'          => get_setting('discord_role_id', ''),
        'site_url'                 => get_setting('site_url', defined('SITE_URL') ? SITE_URL : ''),
        'turnstile_site_key'       => get_setting('turnstile_site_key', ''),
        'turnstile_secret_key'     => '',
        'turnstile_secret_key_set' => (trim(get_setting('turnstile_secret_key', '')) !== ''),
        'gemini_api_key'           => '',
        'gemini_api_key_set'       => (trim(get_setting('gemini_api_key', '')) !== ''),
        'cloud_core_url'           => get_setting('cloud_core_url', ''),
        'cloud_core_secret'        => '',
        'cloud_core_secret_set'    => (trim(get_setting('cloud_core_secret', '')) !== ''),
        'cloud_core_last_backup'   => get_setting('gs_cloud_last_backup_date', ''),
        'smtp_host'                => get_setting('smtp_host', ''),
        'smtp_port'                => get_setting('smtp_port', '587'),
        'smtp_encryption'          => get_setting('smtp_encryption', 'tls'),
        'smtp_user'                => get_setting('smtp_user', ''),
        'smtp_pass'                => '',
        'smtp_pass_set'            => (trim(get_setting('smtp_pass', '')) !== ''),
        'smtp_from'                => get_setting('smtp_from', 'noreply@gametstudios.media'),
        'dsgvo_retention_days'     => get_setting('dsgvo_retention_days', '0'),
        'dsgvo_mode'               => get_setting('dsgvo_mode', 'anonymize'),
        'oidc_enabled'             => get_setting('oidc_enabled', '0'),
        'oidc_issuer'              => get_setting('oidc_issuer', ''),
        'oidc_client_id'           => get_setting('oidc_client_id', ''),
        'oidc_client_secret'       => '',
        'oidc_client_secret_set'   => (trim(get_setting('oidc_client_secret', '')) !== ''),
        'oidc_admin_group'         => get_setting('oidc_admin_group', get_setting('oidc_allowed_group', '')),
        'oidc_editor_group'        => get_setting('oidc_editor_group', ''),
        'oidc_allow_local_fallback'=> get_setting('oidc_allow_local_fallback', '0'),
        'oidc_redirect_uri'        => oidc_redirect_uri(),
        'nordik_ui_theme'          => get_setting('nordik_ui_theme', 'default'),
    ];
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if (($_GET['action'] ?? '') === 'hub_sync') {
    $hub = gs_telemetry_sync(true);
    cms_json([
        'ok'       => true,
        'disabled' => $hub['disabled'],
    ]);
}

if (($_GET['action'] ?? '') !== 'public_status') {
    $tamper = gs_verify_integrity();
    if ($tamper['tampered']) {
        cms_json([
            'ok'    => false,
            'error' => 'Integritätsprüfung fehlgeschlagen (Code-Manipulation erkannt: ' . $tamper['file'] . '). System gesperrt.',
        ], 403);
    }
    $hub = gs_is_instance_disabled();
    if ($hub['disabled']) {
        cms_json([
            'ok'    => false,
            'error' => 'Diese Nordik-Instanz wurde deaktiviert' . ($hub['reason'] !== '' ? ': ' . $hub['reason'] : '.'),
        ], 403);
    }
}

if ($method === 'GET') {
    $user = current_user();
    if (($_GET['action'] ?? '') === 'public_status') {
        $tamper = gs_verify_integrity();
        if ($tamper['tampered']) {
            cms_json([
                'ok'          => true,
                'isTeam'      => false,
                'hubDisabled' => true,
                'hubReason'   => 'Integritätsprüfung fehlgeschlagen (unzulässige Code-Änderung erkannt).',
            ]);
        }
        $hub = gs_is_instance_disabled();
        $sitePub = cms_read_json('data/site.json');
        cms_json([
            'ok'          => true,
            'isTeam'      => ($user !== null),
            'maintenance' => $sitePub['maintenance'] ?? ['enabled' => false, 'message' => ''],
            'hubDisabled' => $hub['disabled'],
            'hubReason'   => $hub['reason'],
        ]);
    }
    if (($_GET['action'] ?? '') === 'journal_search') {
        if (!gs_rate_limit('journal_search', 30, 60)) {
            cms_json(['ok' => false, 'error' => 'Zu viele Suchanfragen. Bitte kurz warten.'], 429);
        }
        $q = trim((string) ($_GET['q'] ?? ''));
        if ($q === '') {
            cms_json(['ok' => true, 'engine' => 'none', 'hits' => []]);
        }
        if (gs_cloud_configured()) {
            $res = gs_cloud_call('/v1/search/query', ['q' => $q, 'limit' => 20], 4);
            if (!empty($res['ok']) && is_array($res['json']['hits'] ?? null)) {
                cms_json(['ok' => true, 'engine' => 'cloud-core', 'hits' => $res['json']['hits']]);
            }
        }
        $needle = mb_strtolower($q, 'UTF-8');
        $hits = [];
        foreach (cms_load_journal_posts() as $post) {
            if (($post['status'] ?? 'published') === 'draft') {
                continue;
            }
            $hay = mb_strtolower(
                ($post['title'] ?? '') . "\n" . ($post['excerpt'] ?? '') . "\n" . ($post['content'] ?? '') . "\n" . ($post['tags'] ?? ''),
                'UTF-8'
            );
            $score = substr_count($hay, $needle);
            if ($score > 0) {
                $hits[] = [
                    'id'    => 'journal:' . ($post['slug'] ?? ''),
                    'slug'  => (string) ($post['slug'] ?? ''),
                    'title' => (string) ($post['title'] ?? ''),
                    'score' => $score,
                ];
            }
        }
        usort($hits, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        cms_json(['ok' => true, 'engine' => 'local', 'hits' => array_slice($hits, 0, 20)]);
    }
    if (($_GET['action'] ?? '') === 'submission_pdf') {
        if (!$user) {
            cms_json(['ok' => false, 'error' => 'Nicht angemeldet.'], 401);
        }
        $subId = (int) ($_GET['id'] ?? 0);
        if ($subId <= 0) {
            cms_json(['ok' => false, 'error' => 'Ungültige Anfrage-ID.'], 400);
        }
        $stmt = $pdo->prepare('SELECT * FROM submissions WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $subId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            cms_json(['ok' => false, 'error' => 'Anfrage nicht gefunden.'], 404);
        }
        $fields = json_decode((string) ($row['data_json'] ?? '{}'), true) ?: [];
        $title = 'Anfrage #' . $subId . ' - ' . strtoupper((string) ($row['form_type'] ?? 'Kontakt'));
        $lines = [
            'Formular: ' . (string) ($row['form_type'] ?? 'kontakt'),
            'Eingegangen: ' . (string) ($row['created_at'] ?? ''),
            'Status: ' . (string) ($row['status'] ?? 'neu'),
            'Sprache: ' . (string) ($row['lang'] ?? 'de'),
            str_repeat('-', 48),
        ];
        foreach ($fields as $k => $v) {
            $valStr = is_scalar($v) ? (string) $v : (string) json_encode($v, JSON_UNESCAPED_UNICODE);
            $lines[] = $k . ': ' . $valStr;
        }
        $textBody = implode("\n", $lines);
        $pdfBytes = '';
        if (gs_cloud_configured()) {
            $res = gs_cloud_call('/v1/pdf/submission', ['title' => $title, 'text' => $textBody], 10);
            if (!empty($res['ok']) && is_string($res['body'] ?? null) && str_starts_with($res['body'], '%PDF-')) {
                $pdfBytes = $res['body'];
            }
        }
        if ($pdfBytes === '') {
            $pdfBytes = gs_build_a4_pdf($title, $lines);
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="anfrage-' . $subId . '.pdf"');
        header('Content-Length: ' . strlen($pdfBytes));
        header('Cache-Control: no-store');
        echo $pdfBytes;
        exit;
    }
    if (($_GET['action'] ?? '') === 'dsgvo_export') {
        if (!$user) {
            cms_json(['ok' => false, 'error' => 'Nicht angemeldet.'], 401);
        }
        $targetEmail = strtolower(trim((string) ($_GET['email'] ?? '')));
        if ($targetEmail === '' || !filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
            cms_json(['ok' => false, 'error' => 'Ungültige E-Mail-Adresse.'], 400);
        }
        $rows = $pdo->query('SELECT * FROM submissions ORDER BY created_at DESC')->fetchAll(PDO::FETCH_ASSOC);
        $matches = [];
        foreach ($rows as $r) {
            $fields = json_decode((string) ($r['data_json'] ?? '{}'), true) ?: [];
            $rowEmail = strtolower(trim((string) ($r['email'] ?? ($fields['email'] ?? ''))));
            if ($rowEmail === $targetEmail) {
                $matches[] = ['row' => $r, 'fields' => $fields];
            }
        }
        $retDays = (int) get_setting('dsgvo_retention_days', '0');
        $title = 'DSGVO-Datenauskunft (Art. 15) - ' . $targetEmail;
        $lines = [
            'Betroffene Person (E-Mail): ' . $targetEmail,
            'Erstellt am: ' . date('Y-m-d H:i:s'),
            'Aufbewahrungsfrist: ' . ($retDays > 0 ? $retDays . ' Tage' : 'Manuelle Verwaltung'),
            'Gefundene Datensätze: ' . count($matches),
            str_repeat('=', 52),
        ];
        foreach ($matches as $idx => $m) {
            $r = $m['row'];
            $lines[] = '';
            $lines[] = 'Datensatz #' . ($idx + 1) . ' (ID ' . $r['id'] . ' | ' . ($r['form_type'] ?? 'kontakt') . ' | ' . ($r['created_at'] ?? '') . ')';
            foreach ($m['fields'] as $k => $v) {
                $lines[] = '  ' . $k . ': ' . (is_scalar($v) ? (string) $v : (string) json_encode($v, JSON_UNESCAPED_UNICODE));
            }
        }
        $textBody = implode("\n", $lines);
        $pdfBytes = '';
        if (gs_cloud_configured()) {
            $res = gs_cloud_call('/v1/pdf/submission', ['title' => $title, 'text' => $textBody], 10);
            if (!empty($res['ok']) && is_string($res['body'] ?? null) && str_starts_with($res['body'], '%PDF-')) {
                $pdfBytes = $res['body'];
            }
        }
        if ($pdfBytes === '') {
            $pdfBytes = gs_build_a4_pdf($title, $lines);
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="dsgvo-auskunft-' . substr(hash('sha256', $targetEmail), 0, 8) . '.pdf"');
        header('Content-Length: ' . strlen($pdfBytes));
        header('Cache-Control: no-store');
        echo $pdfBytes;
        exit;
    }
    $userCount = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $siteData = cms_read_json('data/site.json');

    // Vollständiges ZIP-Backup herunterladen (nur mit gültigem Login!)
    if (($_GET['action'] ?? '') === 'export_zip') {
        if (!$user) {
            cms_json(['ok' => false, 'error' => 'Nicht angemeldet.'], 401);
        }
        cms_require_admin();
        if (!class_exists('ZipArchive')) {
            cms_json(['ok' => false, 'error' => 'PHP ZipArchive-Erweiterung ist auf diesem Server nicht aktiv.'], 500);
        }

        // WAL-Journal in die Haupt-SQLite-Datei flushen, damit die DB in der ZIP 100% vollständig ist
        $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');

        $tmpZip = STORAGE_DIR . '/.ht_export_' . bin2hex(random_bytes(6)) . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            cms_json(['ok' => false, 'error' => 'ZIP-Archiv konnte nicht erstellt werden.'], 500);
        }

        $addFolderToZip = function (string $relFolder) use ($zip, $root): void {
            $absDir = $root . '/' . trim($relFolder, '/');
            if (!is_dir($absDir)) {
                return;
            }
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($absDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($it as $file) {
                if (!$file->isFile()) {
                    continue;
                }
                $absPath = $file->getPathname();
                $relPath = ltrim(str_replace('\\', '/', substr($absPath, strlen($root))), '/');
                if (cms_is_excluded_export_path($relPath)) {
                    continue;
                }
                $zip->addFile($absPath, $relPath);
            }
        };

        $addFolderToZip('data');
        $addFolderToZip('assets/images');
        $addFolderToZip('assets/icons');

        if (is_file(DB_PATH)) {
            $dbRel = ltrim(str_replace('\\', '/', substr(DB_PATH, strlen($root))), '/');
            $zip->addFile(DB_PATH, $dbRel);
        }

        $zip->addFromString('gs-cmss-backup.json', json_encode([
            'type'       => 'gs-cmss-full-backup',
            'version'    => $siteData['version'] ?? '1.0',
            'brand'      => $siteData['brand']['name'] ?? 'Website',
            'exportedAt' => date('c'),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        $zip->close();

        $brandSlug = preg_replace('/[^a-z0-9-]+/i', '-', strtolower((string) ($siteData['brand']['name'] ?? 'website'))) ?: 'website';
        $downloadName = trim($brandSlug, '-') . '-nordik-vollbackup-' . date('Y-m-d') . '.zip';

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $downloadName . '"');
        header('Content-Length: ' . filesize($tmpZip));
        header('Cache-Control: no-store');
        readfile($tmpZip);
        @unlink($tmpZip);
        exit;
    }

    // Systemordner-Export als schlanke Core-Update-ZIP (NUR auf der Master-Instanz mit RSA-2048-Signatur)
    if (($_GET['action'] ?? '') === 'export_core_zip') {
        if (!$user) {
            cms_json(['ok' => false, 'error' => 'Nicht angemeldet.'], 401);
        }
        cms_require_admin();
        if (!class_exists('ZipArchive')) {
            cms_json(['ok' => false, 'error' => 'PHP ZipArchive-Erweiterung ist auf diesem Server nicht aktiv.'], 500);
        }
        $privPath = $root . '/control/.ht_hub_private.pem';
        if (!is_file($privPath) || !function_exists('openssl_sign')) {
            cms_json(['ok' => false, 'error' => 'Core-Update-ZIPs können aus Sicherheitsgründen ausschließlich auf der Master-Instanz (mit RSA-2048 Private Key) signiert und exportiert werden.'], 403);
        }

        $tmpZip = STORAGE_DIR . '/.ht_core_export_' . bin2hex(random_bytes(6)) . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            cms_json(['ok' => false, 'error' => 'Core-ZIP konnte nicht erstellt werden.'], 500);
        }

        $manifestFiles = [];
        $addCoreFolder = function (string $relFolder) use ($zip, $root, &$manifestFiles): void {
            $absDir = $root . '/' . trim($relFolder, '/');
            if (!is_dir($absDir)) {
                return;
            }
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($absDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($it as $file) {
                if (!$file->isFile()) {
                    continue;
                }
                $absPath = $file->getPathname();
                $relPath = ltrim(str_replace('\\', '/', substr($absPath, strlen($root))), '/');
                if ($relPath === 'includes/config.php' || cms_is_excluded_export_path($relPath)) {
                    continue;
                }
                $zip->addFile($absPath, $relPath);
                $manifestFiles[$relPath] = (string) hash_file('sha256', $absPath);
            }
        };

        foreach (['cms', 'api', 'includes', 'assets/js', 'assets/css', 'tools', 'admin'] as $coreDir) {
            $addCoreFolder($coreDir);
        }
        foreach (['.htaccess', 'assets/.htaccess', 'data/.htaccess', 'storage/.htaccess'] as $htRel) {
            if (is_file($root . '/' . $htRel)) {
                $zip->addFile($root . '/' . $htRel, $htRel);
                $manifestFiles[$htRel] = (string) hash_file('sha256', $root . '/' . $htRel);
            }
        }

        ksort($manifestFiles);
        $ver = preg_replace('/[^a-z0-9._-]+/i', '', (string) ($siteData['version'] ?? '1.8')) ?: '1.8';
        $metaJson = (string) json_encode([
            'type'       => 'gs-cmss-core-update',
            'version'    => $ver,
            'exportedAt' => date('c'),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        $zip->addFromString('gs-cmss-core.json', $metaJson);
        $manifestFiles['gs-cmss-core.json'] = hash('sha256', $metaJson);

        $manifestPayload = (string) json_encode([
            'type'     => 'gs-cmss-core-update',
            'version'  => $ver,
            'issuedAt' => time(),
            'files'    => $manifestFiles,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $privKey = (string) @file_get_contents($privPath);
        $sigBin = '';
        if ($privKey === '' || !@openssl_sign($manifestPayload, $sigBin, $privKey, OPENSSL_ALGO_SHA256)) {
            $zip->close();
            @unlink($tmpZip);
            cms_json(['ok' => false, 'error' => 'RSA-2048-Signierung des Core-Updates fehlgeschlagen.'], 500);
        }
        $zip->addFromString('gs-cmss-core.sig.json', (string) json_encode([
            'payload'   => $manifestPayload,
            'signature' => base64_encode($sigBin),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $coreSecret = defined('CMSS_CORE_ZIP_SECRET') ? (string) CMSS_CORE_ZIP_SECRET : '';
        if ($coreSecret !== '' && defined('ZipArchive::EM_AES_256')) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $zip->setEncryptionIndex($i, ZipArchive::EM_AES_256, $coreSecret);
            }
        }

        $zip->close();

        $downloadName = 'gs-nordik-core-v' . $ver . '-' . date('Y-m-d') . '.zip';
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $downloadName . '"');
        header('Content-Length: ' . filesize($tmpZip));
        header('Cache-Control: no-store');
        readfile($tmpZip);
        @unlink($tmpZip);
        exit;
    }

    // Standalone Gamet Studios Engine Export (NUR auf der Master-Instanz mit geheimem Key in control/hub.php)
    if (($_GET['action'] ?? '') === 'export_engine_zip') {
        if (!$user) {
            cms_json(['ok' => false, 'error' => 'Nicht angemeldet.'], 401);
        }
        cms_require_admin();
        $hubFile = $root . '/control/hub.php';
        $privFile = $root . '/control/.ht_hub_private.pem';
        if (!is_file($hubFile) || !is_file($privFile)) {
            cms_json(['ok' => false, 'error' => 'Engine-Export ist ausschließlich auf der Master-Instanz erlaubt.'], 403);
        }
        require_once $hubFile;
        $expectedKeyHash = 'ca0d9e8c5c7c6109bb24896a538100ad87fe7effce322b504d5960e427f81413';
        if (!defined('GS_MASTER_EXPORT_KEY') || !hash_equals($expectedKeyHash, hash('sha256', (string) GS_MASTER_EXPORT_KEY))) {
            cms_json(['ok' => false, 'error' => 'Ungültiger Master-Export-Schlüssel.'], 403);
        }
        if (!class_exists('ZipArchive')) {
            cms_json(['ok' => false, 'error' => 'PHP ZipArchive-Erweiterung ist auf diesem Server nicht aktiv.'], 500);
        }

        $tmpZip = STORAGE_DIR . '/.ht_engine_export_' . bin2hex(random_bytes(6)) . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            cms_json(['ok' => false, 'error' => 'Engine-ZIP konnte nicht erstellt werden.'], 500);
        }

        $addEngineFolder = function (string $relFolder, ?callable $filter = null) use ($zip, $root): void {
            $absDir = $root . '/' . trim($relFolder, '/');
            if (!is_dir($absDir)) {
                return;
            }
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($absDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($it as $file) {
                if (!$file->isFile()) {
                    continue;
                }
                $absPath = $file->getPathname();
                $relPath = ltrim(str_replace('\\', '/', substr($absPath, strlen($root))), '/');
                if (cms_is_excluded_export_path($relPath)) {
                    continue;
                }
                if ($filter && !$filter($relPath)) {
                    continue;
                }
                $zip->addFile($absPath, $relPath);
            }
        };

        $addEngineFolder('includes', function (string $relPath) {
            return $relPath !== 'includes/config.php';
        });
        if (is_file($root . '/includes/config.php')) {
            $cfgContent = (string) file_get_contents($root . '/includes/config.php');
            $cfgContent = preg_replace("/define\('SITE_URL',\s*'[^']*'\);/", "define('SITE_URL', '');", $cfgContent);
            $zip->addFromString('includes/config.php', $cfgContent);
        }

        foreach (['api/app.php', 'api/oidc.php', 'api/submit.php', 'tools/router.php', 'tools/warp.php', 'tools/cron.php', 'tools/manage-users.php', '.htaccess', 'assets/.htaccess', 'data/.htaccess', 'storage/.htaccess', 'storage/index.php', 'LICENSE'] as $single) {
            if (is_file($root . '/' . $single)) {
                $zip->addFile($root . '/' . $single, $single);
            }
        }
        $addEngineFolder('assets/js/core');
        foreach (['tokens.css', 'reset.css', 'base.css', 'utilities.css', 'fonts.css'] as $cssFile) {
            if (is_file($root . '/assets/css/' . $cssFile)) {
                $zip->addFile($root . '/assets/css/' . $cssFile, 'assets/css/' . $cssFile);
            }
        }
        $addEngineFolder('apps/example-notes');

        $ver = preg_replace('/[^a-z0-9._-]+/i', '', (string) ($siteData['version'] ?? '1.4')) ?: '1.4';
        $zip->addFromString('ENGINE.md', <<<ENG
# Gamet Studios Engine (v{$ver})

Modulare PHP- & Vanilla-JS-App-Basis (ohne Build-Server, ohne MySQL) mit SQLite-Store, Auth/RBAC, Authentik OIDC SSO, CSRF-/Rate-Limit-Schutz, Integritätssiegel und Masterserver-Lizenzierung.

## Schnellstart
1. Lokal starten:
   ```bash
   php -S localhost:8080 tools/router.php
   ```
2. Beispiel-App öffnen: `http://localhost:8080/apps/example-notes/`

## Eigene App bauen (`apps/<mein-projekt>/`)
1. Lege `apps/<mein-projekt>/manifest.json` an (`name`, `version`, `description`).
2. Backend-Endpunkt `apps/<mein-projekt>/api.php` anlegen — aufgerufen über `/api/app.php?app=<mein-projekt>&action=...`:
   - `\$engine` steht bereit (`gs_boot_engine()` ist bereits gelaufen).
   - `gs_require_auth('admin')`, `gs_require_csrf()`, `gs_rate_limit(...)`
   - Persistenter SQLite-Store ohne SQL-Migration: `gs_store_put(\$ns, \$key, \$data)`, `gs_store_get(\$ns, \$key)`, `gs_store_list(\$ns)`, `gs_store_delete(\$ns, \$key)`.
3. Frontend-SDK in HTML/JS einbinden:
   ```js
   import { gsEngine } from '/assets/js/core/engine.js';
   const info = await gsEngine.auth();
   await gsEngine.store.put('mein-ns', 'item-1', { title: 'Hallo Welt' });
   ```
ENG
        );

        $zip->close();
        $downloadName = 'gs-engine-v' . $ver . '-' . date('Y-m-d') . '.zip';
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $downloadName . '"');
        header('Content-Length: ' . filesize($tmpZip));
        header('Cache-Control: no-store');
        readfile($tmpZip);
        @unlink($tmpZip);
        exit;
    }

    // Blanko GS CMSS Framework Export (komplett funktionierendes Starter-Paket mit leeren DBs, 0 Accounts, Platzhalter-Seiten & SETUP.md)
    if (($_GET['action'] ?? '') === 'export_blanko_framework_zip') {
        if (!$user) {
            cms_json(['ok' => false, 'error' => 'Nicht angemeldet.'], 401);
        }
        cms_require_admin();
        if (!class_exists('ZipArchive')) {
            cms_json(['ok' => false, 'error' => 'PHP ZipArchive-Erweiterung ist auf diesem Server nicht aktiv.'], 500);
        }

        $tmpZip = STORAGE_DIR . '/.ht_blanko_export_' . bin2hex(random_bytes(6)) . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            cms_json(['ok' => false, 'error' => 'Blanko-Framework-ZIP konnte nicht erstellt werden.'], 500);
        }

        $addFolderFiltered = function (string $relFolder, ?callable $filter = null) use ($zip, $root): void {
            $absDir = $root . '/' . trim($relFolder, '/');
            if (!is_dir($absDir)) {
                return;
            }
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($absDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($it as $file) {
                if (!$file->isFile()) {
                    continue;
                }
                $absPath = $file->getPathname();
                $relPath = ltrim(str_replace('\\', '/', substr($absPath, strlen($root))), '/');
                if (cms_is_excluded_export_path($relPath)) {
                    continue;
                }
                if ($filter && !$filter($relPath)) {
                    continue;
                }
                $zip->addFile($absPath, $relPath);
            }
        };

        // 1) Alle System-Ordner & statischen Seiten-Shells übernehmen (Engine-Kernel läuft im CMSS mit, ohne apps/ & ohne Engine-Export)
        foreach (['cms', 'api', 'includes', 'assets/js', 'assets/css', 'assets/fonts', 'tools', 'admin'] as $sysDir) {
            $addFolderFiltered($sysDir, function (string $relPath) {
                return $relPath !== 'includes/config.php';
            });
        }
        if (is_file($root . '/includes/config.php')) {
            $cfgContent = (string) file_get_contents($root . '/includes/config.php');
            $cfgContent = preg_replace("/define\('SITE_URL',\s*'[^']*'\);/", "define('SITE_URL', '');", $cfgContent);
            $zip->addFromString('includes/config.php', $cfgContent);
        }
        foreach (['de', 'en'] as $langDir) {
            $addFolderFiltered($langDir, function (string $relPath) {
                // Generierte Blogposts der aktuellen Seite weglassen (post-template.html bleibt)
                if (preg_match('#^(de|en)/journal/[^/]+\.html$#', $relPath) && !str_ends_with($relPath, '/post-template.html')) {
                    return false;
                }
                return true;
            });
        }

        foreach (['.htaccess', 'assets/.htaccess', 'data/.htaccess', 'index.html', 'storage/.htaccess', 'storage/index.php'] as $singleFile) {
            if (is_file($root . '/' . $singleFile)) {
                $zip->addFile($root . '/' . $singleFile, $singleFile);
            }
        }
        if (is_file($root . '/assets/icons/favicon.png')) {
            $zip->addFile($root . '/assets/icons/favicon.png', 'assets/icons/favicon.png');
        }
        foreach (['backgrounds', 'projects', 'members', 'journal'] as $emptyImgDir) {
            $zip->addEmptyDir('assets/images/' . $emptyImgDir);
        }

        // 2) UI-Übersetzungen übernehmen, falls vorhanden
        foreach (['data/de/ui.json', 'data/en/ui.json'] as $uiRel) {
            if (is_file($root . '/' . $uiRel)) {
                $zip->addFile($root . '/' . $uiRel, $uiRel);
            }
        }

        // 3) Saubere Blanko-Platzhalter-Daten (3 Seiten, neutrales Branding, 1 Beispiel-Projekt/Mitglied/Journal)
        $ver = preg_replace('/[^a-z0-9._-]+/i', '', (string) ($siteData['version'] ?? '1.2')) ?: '1.2';
        $zip->addFromString('data/site.json', json_encode([
            'version' => $ver,
            'brand'   => [
                'name'    => 'Meine Marke',
                'logo'    => ['mode' => 'text', 'dark' => '', 'light' => '', 'height' => '2.2rem'],
                'favicon' => '/assets/icons/favicon.png',
                'tagline' => [
                    'de' => 'Eine kurze Beschreibung deines Projekts oder Unternehmens.',
                    'en' => 'A short description of your project or company.',
                ],
            ],
            'contact' => ['email' => 'kontakt@beispiel.de', 'endpoint' => '/api/submit.php'],
            'nav'     => [
                'de' => [
                    ['label' => 'Start', 'href' => '/de/'],
                    ['label' => 'Über uns', 'href' => '/de/ueber-uns'],
                    ['label' => 'Kontakt', 'href' => '/de/kontakt'],
                ],
                'en' => [
                    ['label' => 'Home', 'href' => '/en/'],
                    ['label' => 'About', 'href' => '/en/about'],
                    ['label' => 'Contact', 'href' => '/en/contact'],
                ],
            ],
            'pageMap' => [
                '/de/'            => '/en/',
                '/de/ueber-uns'   => '/en/about',
                '/de/kontakt'     => '/en/contact',
                '/de/impressum'   => '/en/imprint',
                '/de/datenschutz' => '/en/privacy',
                '/en/'            => '/de/',
                '/en/about'       => '/de/ueber-uns',
                '/en/contact'     => '/de/kontakt',
                '/en/imprint'     => '/de/impressum',
                '/en/privacy'     => '/de/datenschutz',
            ],
            'footer' => [
                'tagline' => [
                    'de' => 'Erstellt mit dem Gamet Studios Nordik Framework.',
                    'en' => 'Built with the Gamet Studios Nordik Framework.',
                ],
                'columns' => [
                    'de' => [[
                        'title' => 'Navigation',
                        'links' => [
                            ['label' => 'Startseite', 'href' => '/de/'],
                            ['label' => 'Über uns', 'href' => '/de/ueber-uns'],
                            ['label' => 'Kontakt', 'href' => '/de/kontakt'],
                        ],
                    ]],
                    'en' => [[
                        'title' => 'Navigation',
                        'links' => [
                            ['label' => 'Home', 'href' => '/en/'],
                            ['label' => 'About', 'href' => '/en/about'],
                            ['label' => 'Contact', 'href' => '/en/contact'],
                        ],
                    ]],
                ],
                'social'    => [],
                'legal'     => [
                    'de' => [['label' => 'Impressum', 'href' => '/de/impressum'], ['label' => 'Datenschutz', 'href' => '/de/datenschutz']],
                    'en' => [['label' => 'Imprint', 'href' => '/en/imprint'], ['label' => 'Privacy', 'href' => '/en/privacy']],
                ],
                'copyright' => [
                    'de' => '© {year} Meine Marke – Alle Rechte vorbehalten',
                    'en' => '© {year} My Brand – All rights reserved',
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");

        $zip->addFromString('data/layout.json', json_encode([
            'version'        => 1,
            'themeOverrides' => [
                'accentDark'      => '#ba52ba',
                'accentLight'     => '#A84DA8',
                'accentSecondary' => '#2dcdff',
                'accentGoldDark'  => '#e8b64a',
                'bgDark'          => '#060607',
                'bgLight'         => '#fafaf9',
                'cinemaDeco'      => false,
                'radiusStyle'     => 'default',
            ],
            'pages' => [
                'home' => [
                    'label'    => 'Startseite (Platzhalter 1)',
                    'pathDe'   => '/de/',
                    'pathEn'   => '/en/',
                    'sections' => [
                        ['id' => 'home-hero', 'component' => 'gs-hero', 'key' => 'home', 'transition' => 'none', 'visible' => true],
                        ['id' => 'home-features', 'component' => 'gs-feature-cards', 'key' => 'home', 'transition' => 'stage-curtain', 'visible' => true],
                        ['id' => 'home-cta', 'component' => 'gs-cta', 'key' => 'join', 'transition' => 'glow-bridge', 'visible' => true],
                    ],
                ],
                'about' => [
                    'label'    => 'Über uns (Platzhalter 2)',
                    'pathDe'   => '/de/ueber-uns',
                    'pathEn'   => '/en/about',
                    'sections' => [
                        ['id' => 'about-hero', 'component' => 'gs-hero', 'key' => 'about', 'variant' => 'sm', 'transition' => 'none', 'visible' => true],
                        ['id' => 'about-text', 'component' => 'gs-text-block', 'key' => 'about', 'transition' => 'stage-curtain', 'visible' => true],
                    ],
                ],
                'contact' => [
                    'label'    => 'Kontakt (Platzhalter 3)',
                    'pathDe'   => '/de/kontakt',
                    'pathEn'   => '/en/contact',
                    'sections' => [
                        ['id' => 'contact-hero', 'component' => 'gs-hero', 'key' => 'contact', 'variant' => 'sm', 'transition' => 'none', 'visible' => true],
                        ['id' => 'contact-form', 'component' => 'gs-contact-form', 'key' => 'contact', 'transition' => 'none', 'visible' => true],
                    ],
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");

        $zip->addFromString('data/de/pages.json', json_encode([
            'home' => [
                'hero' => [
                    'eyebrow'  => 'Willkommen',
                    'title'    => 'Deine neue <span class="accent">Webseite</span> mit Nordik.',
                    'subtitle' => 'Dies ist ein blanko Starter-Template. Öffne /cms, lege deinen ersten Account an und passe Texte, Farben, Logos und Abschnitte direkt live an.',
                    'ctas'     => [['label' => 'Über uns', 'href' => '/de/ueber-uns'], ['label' => 'Kontakt', 'href' => '/de/kontakt']],
                    'meta'     => [
                        ['value' => 'MODULAR', 'label' => 'Frei kombinierbare Blöcke'],
                        ['value' => 'WEISS-LABEL', 'label' => 'Eigene Farben & Logos'],
                        ['value' => 'SCHNELL', 'label' => 'Fertig für den Live-Gang'],
                    ],
                ],
                'features' => [
                    'eyebrow' => 'Platzhalter-Bereich',
                    'title'   => 'Drei Dinge, die dieses Template kann.',
                    'intro'   => 'Bearbeite diese Karten in Nordik oder füge weitere Abschnitte hinzu.',
                    'items'   => [
                        ['icon' => '✦', 'title' => 'Visueller Baukasten', 'body' => 'In /cms Texte, Übergänge und Hintergründe live anpassen.'],
                        ['icon' => '◐', 'title' => 'Eigene Marke & Farben', 'body' => 'Logos, Schriften und Akzentfarben unter Design & Framework ändern.'],
                        ['icon' => '△', 'title' => 'Postfach & Spam-Schutz', 'body' => 'Integriertes Postfach mit eigenem Discord-Webhook & Cloudflare Turnstile.'],
                    ],
                ],
            ],
            'about' => [
                'hero' => ['eyebrow' => 'Über uns', 'title' => 'Platzhalter-Seite für deine <span class="accent">Geschichte</span>.', 'subtitle' => 'Hier kannst du beschreiben, wer du bist.'],
                'text' => ['eyebrow' => 'Vorstellung', 'title' => 'Ein sauberer Text-Abschnitt.', 'body' => ['Dieser Text ist ein Platzhalter und kann direkt in Gamet Studios Nordik bearbeitet werden.']],
            ],
            'join' => [
                'cta' => ['eyebrow' => 'Nächster Schritt', 'title' => 'Bereit für deine eigene Seite?', 'subtitle' => 'Öffne /cms und lege deinen ersten Admin-Account an.', 'ctas' => [['label' => 'Zum Kontaktformular', 'href' => '/de/kontakt']]],
            ],
            'contact' => [
                'hero' => ['eyebrow' => 'Kontakt', 'title' => 'Schreib uns eine <span class="accent">Nachricht</span>.', 'subtitle' => 'Alle Einsendungen landen im geschützten Postfach unter /cms.'],
                'form' => [
                    'title'    => 'Kontaktformular',
                    'intro'    => 'Sende eine Test-Nachricht an dein Postfach.',
                    'endpoint' => '/api/submit.php',
                    'consent'  => 'Ich bin mit der Verarbeitung meiner Daten zum Zweck der Beantwortung einverstanden.',
                    'fields'   => [
                        ['name' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'placeholder' => 'Dein Name'],
                        ['name' => 'email', 'label' => 'E-Mail', 'type' => 'email', 'required' => true, 'placeholder' => 'name@beispiel.de'],
                        ['name' => 'subject', 'label' => 'Betreff', 'type' => 'text', 'required' => false, 'full' => true, 'placeholder' => 'Worum geht es?'],
                        ['name' => 'message', 'label' => 'Nachricht', 'type' => 'textarea', 'required' => true, 'full' => true, 'rows' => 5, 'placeholder' => 'Deine Nachricht…'],
                    ],
                ],
            ],
            'privacy' => ['hero' => ['eyebrow' => 'Rechtliches', 'title' => 'Datenschutzerklärung', 'subtitle' => 'Informationen zum Umgang mit deinen Daten.']],
            'imprint' => ['hero' => ['eyebrow' => 'Rechtliches', 'title' => 'Impressum', 'subtitle' => 'Angaben gemäß § 5 DDG.']],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");

        $zip->addFromString('data/en/pages.json', json_encode([
            'home' => [
                'hero' => [
                    'eyebrow'  => 'Welcome',
                    'title'    => 'Your new <span class="accent">website</span> powered by Nordik.',
                    'subtitle' => 'This is a blank starter template. Open /cms, create your first admin account, and customize everything live.',
                    'ctas'     => [['label' => 'About us', 'href' => '/en/about'], ['label' => 'Contact', 'href' => '/en/contact']],
                    'meta'     => [
                        ['value' => 'MODULAR', 'label' => 'Composable blocks'],
                        ['value' => 'WHITE-LABEL', 'label' => 'Custom brand & colors'],
                        ['value' => 'FAST', 'label' => 'Ready to launch'],
                    ],
                ],
                'features' => [
                    'eyebrow' => 'Placeholder section',
                    'title'   => 'Three things this template gives you.',
                    'intro'   => 'Edit these cards in Nordik or add more sections.',
                    'items'   => [
                        ['icon' => '✦', 'title' => 'Visual page builder', 'body' => 'Edit copy, transitions, and backgrounds live in /cms.'],
                        ['icon' => '◐', 'title' => 'Custom brand & colors', 'body' => 'Customize logos, fonts, and colors under Design & Framework.'],
                        ['icon' => '△', 'title' => 'Inbox & spam protection', 'body' => 'Built-in inbox with custom Discord webhook & Cloudflare Turnstile.'],
                    ],
                ],
            ],
            'about' => [
                'hero' => ['eyebrow' => 'About us', 'title' => 'Placeholder page for your <span class="accent">story</span>.', 'subtitle' => 'Share who you are.'],
                'text' => ['eyebrow' => 'Introduction', 'title' => 'A clean text block.', 'body' => ['This is placeholder text you can edit directly in Gamet Studios Nordik.']],
            ],
            'join' => [
                'cta' => ['eyebrow' => 'Next step', 'title' => 'Ready to build your site?', 'subtitle' => 'Open /cms and create your first admin account.', 'ctas' => [['label' => 'Go to contact form', 'href' => '/en/contact']]],
            ],
            'contact' => [
                'hero' => ['eyebrow' => 'Contact', 'title' => 'Send us a <span class="accent">message</span>.', 'subtitle' => 'All submissions appear in your protected inbox at /cms.'],
                'form' => [
                    'title'    => 'Contact form',
                    'intro'    => 'Send a test message to your inbox.',
                    'endpoint' => '/api/submit.php',
                    'consent'  => 'I agree to the processing of my data for the purpose of answering my inquiry.',
                    'fields'   => [
                        ['name' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'placeholder' => 'Your name'],
                        ['name' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true, 'placeholder' => 'name@example.com'],
                        ['name' => 'subject', 'label' => 'Subject', 'type' => 'text', 'required' => false, 'full' => true, 'placeholder' => 'What is this about?'],
                        ['name' => 'message', 'label' => 'Message', 'type' => 'textarea', 'required' => true, 'full' => true, 'rows' => 5, 'placeholder' => 'Your message…'],
                    ],
                ],
            ],
            'privacy' => ['hero' => ['eyebrow' => 'Legal', 'title' => 'Privacy Policy', 'subtitle' => 'How we handle your personal data.']],
            'imprint' => ['hero' => ['eyebrow' => 'Legal', 'title' => 'Imprint', 'subtitle' => 'Legal disclosure.']],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");

        $zip->addFromString('data/de/projects.json', json_encode(['items' => [['slug' => 'beispiel-projekt', 'title' => 'Beispiel-Projekt', 'tagline' => 'Ein Platzhalter-Projekt.', 'tags' => ['Platzhalter'], 'image' => '', 'status' => 'Aktiv', 'year' => '2026', 'role' => 'Konzept', 'website' => 'https://beispiel.de', 'body' => ['Beispieltext im Gamet Studios Nordik Framework.']]]], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
        $zip->addFromString('data/en/projects.json', json_encode(['items' => [['slug' => 'beispiel-projekt', 'title' => 'Sample Project', 'tagline' => 'A placeholder project.', 'tags' => ['Placeholder'], 'image' => '', 'status' => 'Active', 'year' => '2026', 'role' => 'Concept', 'website' => 'https://example.com', 'body' => ['Sample text inside Gamet Studios Nordik Framework.']]]], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
        $zip->addFromString('data/de/members.json', json_encode(['items' => [['slug' => 'beispiel-mitglied', 'name' => 'Max Mustermann', 'role' => 'Gründer / Beispiel-Mitglied', 'since' => '2026', 'quote' => 'Ein kurzes Zitat als Platzhalter.', 'bio' => ['Hier steht eine kurze Biografie.'], 'skills' => [], 'links' => []]]], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
        $zip->addFromString('data/en/members.json', json_encode(['items' => [['slug' => 'beispiel-mitglied', 'name' => 'Alex Example', 'role' => 'Founder / Sample Member', 'since' => '2026', 'quote' => 'A short placeholder quote.', 'bio' => ['A short biography.'], 'skills' => [], 'links' => []]]], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
        $zip->addFromString('data/journal/de/willkommen.md', "---\ntitle: Willkommen im Journal\ndate: " . date('Y-m-d') . "\nexcerpt: Ein erster Platzhalter-Artikel im Markdown-Format.\ncategory: Info\nauthor: Redaktion\n---\n\n## Dein erster Blog-Post\n\nDies ist ein **Platzhalter-Artikel** im Gamet Studios Nordik Framework.\n");
        $zip->addFromString('data/journal/de/index.json', json_encode(['willkommen'], JSON_PRETTY_PRINT) . "\n");

        // 4) Dokumentation & Lizenz (SETUP.md, README.md, LICENSE) immer aktuell aus dem System einbinden
        $docFiles = [
            'SETUP.md' => <<<'STP'
# Gamet Studios Nordik — Setup & Erste Schritte

Dieses Dokument beschreibt Schritt für Schritt, wie du auf Basis von **Gamet Studios Nordik** eine komplett neue, eigene Webseite aufsetzt, konfigurierst und live schaltest.

---

## 1. Voraussetzungen auf dem Server (oder lokal)

- **PHP 8.1+** mit aktivierten Erweiterungen `pdo_sqlite`, `sqlite3` und `curl` (für Datenbank, Bild-Uploads, Discord-Webhook, Social-Feed & Turnstile)
- **Apache / Plesk** mit aktiviertem `mod_rewrite` (damit `.htaccess` saubere URLs ohne `.html` ausliefert und `/storage`, `/includes`, `/tools` sperrt)
- **Python 3** (optional, aber empfohlen für `tools/build.py` zur Generierung statischer Journal-Blogposts & SEO-/OpenGraph-Karten)
- **Schreibrechte** für den Webserver-Benutzer auf:
  - `storage/` (SQLite-Tresor-Datenbank)
  - `data/` (Seiten-, Layout-, Projekt-, Mitglieder- & Journal-Dateien)
  - `assets/icons/` & `assets/images/` (Medien-Uploads aus Nordik)
  - `de/` & `en/` (für neue Seiten und generierte Journal-HTMLs)

### Lokal auf dem Mac testen
Im Projektordner im Terminal ausführen:
```bash 
php -S localhost:8080 tools/router.php
```
Danach erreichst du:
- Webseite: `http://localhost:8080/de/`
- Gamet Studios Nordik: `http://localhost:8080/cms`

---

## 2. Ersten Administrator-Account anlegen (`/cms`)

1. Öffne im Browser **`https://deine-domain.de/cms`** (oder lokal `http://localhost:8080/cms`, funktioniert bewusst nur am Desktop).
2. Beim ersten Start mit einer frischen Blanko-Datenbank (`0` Accounts) erscheint automatisch der Einrichtungs-Screen **„Ersten Administrator-Account anlegen“** (Name, E-Mail, Passwort mit mind. 10 Zeichen).
3. Sobald du auf **„Account anlegen & Nordik starten“** klickst, wird dein Admin-Konto erstellt, du wirst direkt eingeloggt und die neue Instanz meldet sich beim Lizenz-Hub.
4. Weitere Team-Mitglieder (als `Admin` oder `Editor`) kannst du jederzeit unter **„Postfach & Accounts“ → „Accounts“** anlegen oder später **Authentik SSO (OIDC)** verbinden.

---

## 3. Marke, Logos, Farben & Version einstellen

Öffne oben in Nordik den Reiter **„System“ → „Marke & Farben“**:

1. **Webseiten- / Markenname & Version (`v:`):**
   - Ändere „Meine Marke“ auf deinen Projektnamen.
   - Rechts neben dem Logo in der oberen Nordik-Leiste (oder hier im Tab) kannst du über `v:` deine eigene Versionsnummer eintragen (z. B. `1.0`).
2. **Logos & Favicon hochladen:**
   - Wähle bei „Logo-Darstellung“ entweder **Text-Logo** oder **Eigenes Logo-Bild (Dark / Light)**.
   - Lade ein helles Logo für den Dark Mode, ein dunkles Logo für den Light Mode sowie dein **Favicon** hoch.
3. **Farbschema festlegen:**
   - Wähle eine der 1-Klick-Farbpaletten oder stelle **Akzentfarbe (Dark/Light)**, **Zweitfarbe** und **Hintergründe** individuell per Farbwähler ein.
4. **Kino-Dekorationen & Ecken:**
   - Entscheide, ob die filmischen Deko-Elemente (Klammern/Filmklappen-Optik) an oder aus sein sollen (`Aus` für neutrale Unternehmens-/Portfolio-Seiten).
5. **Navigation & Footer (`Menü & Footer`):**
   - Passe die Menüpunkte für **DE** und **EN** (oben rechts umschaltbar) sowie den Footer-Text an.

---

## 4. Seiten, Übergänge, Hintergründe & Social-Media-Feed

Öffne den Reiter **„Seiten“**:

- **Seiten bearbeiten:** Wähle oben links eine der 3 Platzhalter-Seiten (`Startseite`, `Über uns`, `Kontakt`) oder klicke auf **`+ Neue Seite anlegen`**, um weitere Seiten (z. B. Leistungen, Portfolio, Team) zu erzeugen. Beim Speichern werden automatisch die passenden HTML-Dateien angelegt.
- **Abschnitte hinzufügen & sortieren:** Unten über **`Neuen Abschnitt unten anfügen`** kannst du Bausteine wie Hero, Feature-Karten, Projekte-Auswahl, Team, Text-Block, CTA, Journal-Übersicht, Formular oder den **Social-Media Live-Feed (`<gs-social-feed>`)** hinzufügen und mit `↑` / `↓` sortieren.
- **Klick in die Vorschau:** Klicke rechts in der Live-Vorschau direkt auf einen Abschnitt, um ihn links zu öffnen.
- **Übergang & Hintergrund:**
  - Im Tab **„Übergang“** wählst du die Überblendung zum vorherigen Abschnitt.
  - Im Tab **„Hintergrund“** kannst du pro Abschnitt ein **Bild oder Video** hochladen und exakt festlegen, welche Ränder weich auslaufen sollen (alle Seiten, nur oben/unten, nur unten, links/rechts oder Wolken-Spotlight).
- **Social-Media-Live-Feed einrichten:**
  - Plattform wählen (**YouTube, Instagram, X, TikTok, Bluesky, Mastodon, RSS**), Kanal-/Account-URL eintragen und auf **„↻ Jetzt testen & neusten Inhalt ziehen“** klicken. Bei 1 Kanal entsteht ein großes Spotlight, ab 2 Kanälen ein Grid.

---

## 5. Journal-Artikel in Markdown schreiben

Öffne den Reiter **„Journal“**:

1. Klicke auf **`+ Neuer Artikel`** (oder bearbeite den Platzhalter-Artikel `Willkommen im Journal`).
2. Nutze die **Markdown-Leiste** (`H2`, `H3`, `B`, `I`, `❝ Zitat`, `• Liste`, `Link`, `Code`) und den Assistenten **„🖼 + Bild in Text einbauen“**, um Bilder direkt hochzuladen und inklusive Bildunterschrift/Quelle sowie Größe (*Standard*, *Breit*, *Schmal*) an der Cursor-Position einzufügen.
3. Klicke unten auf **„✦ Speichern & Blog-Post generieren (`build.py`)“**, damit daraus eine vollwertige statische Blog-Seite (`/de/journal/<slug>`) samt SEO-/OpenGraph-Tags generiert wird.

---

## 6. Postfach, Discord-Webhook & Cloudflare Turnstile einrichten

Öffne den Reiter **„Postfach & Accounts“**:

- **Tab `Postfach`:** Hier landen alle Einsendungen der Kontakt- und Bewerbungsformulare. Du kannst sie als gelesen/beantwortet markieren, direkt per `mailto:` antworten oder löschen.
- **Tab `Discord Webhook`:**
  1. **Discord Webhook-URL:** Trage hier den Webhook **deines eigenen** Discord-Kanals ein (falls gewünscht), optional mit **Rollen-ID** für Pings und deiner **öffentlichen Webseiten-URL**. Leer lassen = keine Discord-Benachrichtigungen. Mit **„🔔 Test-Nachricht an Discord senden“** direkt testen.
  2. **Cloudflare Turnstile (CAPTCHA):** Erstelle in deinem Cloudflare-Dashboard ein Turnstile-Widget für deine Domain und trage **Site Key** + **Secret Key** ein. Danach erscheint Turnstile automatisch in allen Formularen und wird serverseitig vor dem Speichern geprüft.
- **Tab `Accounts`:** Team-Mitglieder hinzufügen, eigene Passwörter ändern oder alte Accounts entfernen. Diese Accounts gelten gemeinsam für `/cms` und `/admin/`.

---

## 7. Rechtliches & Domain vor dem Live-Gang anpassen

Bevor die Seite öffentlich geht, unbedingt noch folgende Dateien mit deinen eigenen Daten aktualisieren:

1. **Impressum:** `de/impressum.html` und `en/imprint.html` (Name, Anschrift, E-Mail, Vertretungsberechtigte)
2. **Datenschutz:** `de/datenschutz.html` und `en/privacy.html` (Verantwortlicher in Abschnitt 1, ggf. eingesetzte Dienste prüfen)
3. **Domain für SEO / OpenGraph / Discord:**
   - In `includes/config.php`: `SITE_URL` auf deine Domain setzen (z. B. `https://meine-domain.de`)
   - In `tools/build.py`: `SITE_URL` prüfen/anpassen und danach einmal `python3 tools/build.py` ausführen, damit alle `<meta property="og:...">` und Canonical-URLs auf deine neue Domain zeigen.

---

## 8. Sicherheits-Checkliste vor dem Go-Live

- [ ] **HTTPS / SSL** aktivieren (Session-Cookies setzen dann automatisch das `Secure`-Flag).
- [ ] Prüfen, dass **`https://deine-domain.de/storage/`**, **`/includes/`** und **`/tools/`** im Browser mit **`403 Forbidden`** blockiert werden (`.htaccess` muss aktiv sein).
- [ ] Alle Änderungen in Nordik über **`● Speichern`** oben rechts sichern.
- [ ] Optionales Test-Postfach prüfen und Test-Einsendungen löschen.
STP,
            'README.md' => <<<'RDM'
# Gamet Studios Nordik (v1.8)

Ein schnelles, modulares **Visual-CMS & Multi-Site-Framework** ohne Build-Server, ohne Node.js-Pflicht im Hosting und ohne MySQL — entwickelt für klassisches Shared-Hosting (Plesk, Apache, nginx) sowie lokale Entwicklung.

> **Lizenz:** Source-Available — siehe [`LICENSE`](LICENSE).  
> **Setup-Anleitung:** Siehe [`SETUP.md`](SETUP.md).  
> **Dokumentation:** Siehe [`DOCUMENTATION.md`](DOCUMENTATION.md).  
> **Updates & Community:** Die neusten verschlüsselten Core-Updates gibt es immer auf unserem [Discord](https://dsc.gg/gametstudios).

> **Wichtiger Hinweis zu System-Logos:** Die **Gamet Studios Nordik**-Logos und Icons in den Systemdateien (`cms/`, `admin/`, `includes/`, `assets/js/` usw.) sind fester Bestandteil des geschützten Systemkerns und **dürfen nicht einfach ausgetauscht, entfernt oder verändert werden**. Das eigene Kunden-Logo und Kunden-Favicon für die öffentliche Webseite werden ausschließlich in den Einstellungen unter *Marke & Farben* (`data/site.json`) gepflegt.

---

## Was dieses System besonders macht

- **Start-Dashboard & automatische Update-Benachrichtigung:** Übersicht über Seiten, Projekte, Mitglieder, Journal, Postfach und Medien. Zeigt automatisch ein Banner an, sobald eine neuere Nordik-Version verfügbar ist, plus Changelog-Modal nach jedem Update oder Hotfix.
- **Visual Drag & Drop Page Builder:**
  - Abschnitte direkt in der Live-Vorschau per **`⠿ Ziehen`** verschieben, duplizieren oder löschen.
  - **Bausteine-Palette:** `Spalten-Layout` (1–4 Spalten mit *Auto*-Sizing), `Textblock`, `Bild`, `Bild + Text`, `Video (YouTube/MP4)`, `Buttons`, `Zitat`, `FAQ / Accordion`, `Trenner / Abstand`, `CTA-Banner`, `Features`, `Projekte-Grid`, `Team-Grid`.
  - Bausteine lassen sich per Drag & Drop **ober-/unterhalb** oder **links/rechts neben** bestehende Elemente ziehen (erweitert automatisch um eine Spalte).
- **Siri-Style Command Palette (`Cmd + K` / `Strg + K`):** Natürliche Befehle wie *„Wartungsmodus an“*, *„Neuer Blogpost“*, *„Bild einfügen“*, *„Handy-Vorschau“* oder Seitennamen eintippen und direkt ausführen.
- **Cinema-Transition-Engine & Apple-Style Startbildschirm:** Flüssige Seitenübergänge, Scroll-Reveals (im Preview-Modus deaktiviert), Video-/Bild-Hintergründe pro Abschnitt (Blur, Opacity, Edge-Masking) und schneller Startbildschirm beim ersten Besuch / Neuladen.
- **Authentik SSO (OIDC) & Rollenmodell (`Admin` / `Editor`):**
  - OpenID Connect (PKCE) direkt in PHP ohne Composer.
  - Gruppen-Mapping für **Admins** (Vollzugriff) und **Editoren** (Inhalte, Journal, Medien & Postfach ohne System/Accounts/Export).
- **Medien & SEO-Automatisierung:**
  - Chunked Uploads (`512 KB` Multipart) + automatische **WebP-Konvertierung & Skalierung** (max. `1920px`).
  - Markierung ungenutzter Medien (`⚠ Ungenutzt`).
  - Pro-Seite **SEO- & OpenGraph-Editor**, **Redirect-Manager**, optional in Nordik editierbare **Rechtstexte** und automatische **`sitemap.xml`** beim Speichern.
- **Betrieb & Sicherheit:**
  - **System-Health-Check**, **automatische JSON-Snapshots** (letzte 15 Stände mit 1-Klick-Rollback), **SQLite-Audit-Log** und **Wartungsmodus** (Team arbeitet weiter normal).
  - Geschützte SQLite-Datenbank in `storage/.ht_gs_vault_9f4c2a8e1b7d3e6f.sqlite`, `.htaccess`-Sperren, Brute-Force-Rate-Limit, Cloudflare Turnstile, **SHA-256-Integritätssiegel** & **signierte Lizenz-Prüfung**.
- **Multi-Site & verschlüsselte Core-Updates:**
  - Strikte Trennung von System (`cms/`, `api/`, `includes/`, `assets/js/`, `assets/css/`, `tools/`, `admin/`) und Inhalten (`data/`, `assets/images/`, `storage/`).
  - **AES-256-verschlüsselte Core-Update-ZIPs** + **1-Klick-Blanko-Framework-Export** inkl. `SETUP.md`, `README.md`, `DOCUMENTATION.md` und `LICENSE`.

---

## Verzeichnisstruktur

```text
├── index.html               # Einstieg (Standard: /de/)
├── .htaccess                # Clean URLs & Schutz für storage/, includes/, tools/
├── SETUP.md                 # Schritt-für-Schritt-Setup (Plesk / Server / Lokal)
├── DOCUMENTATION.md         # Vollständiges Nordik-Handbuch
├── LICENSE                  # Gamet Studios Source-Available License
├── cms/                     # Visual Nordik Oberfläche (cms.js, index.php, changelog.json)
├── api/                     # Backend-Endpunkte (cms.php, oidc.php, submit.php, social-feed.php)
├── includes/                # DB, Auth/RBAC, OIDC, Discord, Integritäts- & Lizenzprüfung
├── admin/                   # Klassisches Postfach- & Formular-Dashboard
├── assets/
│   ├── css/                 # Design-Tokens, Reset, Base, Components
│   ├── js/                  # Web Components (<gs-*>) & Core-Module
│   ├── images/              # Medien-Ordner (backgrounds, projects, members, journal, og)
│   └── icons/               # Logos & Favicon
├── data/                    # JSON-Inhalte (site.json, layout.json, de/, en/, journal/)
├── storage/                 # Geschützte SQLite-DB & automatische Snapshots
└── tools/                   # Python Markdown-Builder (build.py) & Dev-Router (router.php)
```

---

## Schnellstart (Plesk / Hosting)

1. Dateien auf den Webserver (z. B. `httpdocs/`) hochladen.
2. Dateirechte setzen: **Ordner `755`**, **Dateien `644`** (inkl. `storage/.ht_gs_vault_9f4c2a8e1b7d3e6f.sqlite`).
3. `https://deine-domain.de/cms` öffnen und anmelden (Details in [`SETUP.md`](SETUP.md)).

### Lokaler Testserver
```bash
php -S localhost:8080 tools/router.php
```
Danach im Browser **`http://localhost:8080/cms`** öffnen.
RDM,
            'LICENSE' => <<<'LIC'
# Gamet Studios Nordik — Source-Available License (v1.0)

Copyright (c) 2026 Gamet Studios – Pieter Mooldijk (`contact@gametstudios.media`)  
All Rights Reserved. / Alle Rechte vorbehalten.

---

## DEUTSCHE FASSUNG (Maßgebliche Bedingungen)

Diese Software („Gamet Studios Nordik“ bzw. „die Software“) ist **Source-Available** (der Quellcode ist einsehbar), jedoch **keine Open-Source-Software** im Sinne von MIT, Apache oder GPL. Mit dem Herunterladen, Kopieren, Installieren oder Betreiben der Software erklären Sie sich mit den folgenden Bedingungen einverstanden:

### 1. Erlaubte Nutzung
Ihnen wird ein einfaches, widerrufliches, nicht übertragbares und nicht unterlizenzierbares Recht eingeräumt, die Software auf einem eigenen Webserver oder Webhosting für **private, nicht-kommerzielle oder ausdrücklich von Gamet Studios freigegebene Projekte** zu betreiben. Sie dürfen eigene Inhalte (`data/`), eigene Medien (`assets/images/`, `assets/icons/`) sowie eigene Inhaltsseiten (`de/`, `en/`) frei erstellen und pflegen.

### 2. Verbotene Handlungen (Kein Eingriff in den Kern & kein Missbrauch)
Ohne vorherige schriftliche Genehmigung durch Gamet Studios ist es **ausdrücklich untersagt**:
1. **Veränderung des Systemkerns:** Dateien des Nordik-Systemkerns (`cms/`, `api/`, `includes/`, `assets/js/`, `assets/css/`, `tools/`, `admin/`) zu verändern, zu manipulieren, zu umgehen oder in abgeleiteter Form weiterzuverbreiten.
2. **Umgehung von Schutzmechanismen:** Die Integritätsprüfung (`includes/integrity.php`, `GS_INTEGRITY_SEAL`), den stündlichen Lizenz-Heartbeat (`includes/telemetry.php`), die Remote-Deaktivierung oder den Core-Update-Schutz zu entfernen, zu blockieren, zu verfälschen oder zu deaktivieren.
3. **Kommerzielle Nutzung & Weiterverkauf:** Die Software gegen Entgelt weiterzuverkaufen, zu vermieten, als eigene White-Label-Lösung oder als gehosteten Dienst (SaaS) Dritten anzubieten oder für kommerzielle Kundenprojekte einzusetzen.
4. **Missbrauch:** Die Software für rechtswidrige Zwecke, Phishing, Spam, Malware-Verbreitung, Betrug, Urheberrechtsverletzungen oder sonstige missbräuchliche Inhalte zu nutzen.

### 3. Telemetrie, Integritätsprüfung & Remote-Deaktivierung
1. Jede betriebene Instanz übermittelt zur Lizenz-, Versions- und Integritätsprüfung einmal pro Stunde sowie bei explizitem Abgleich technische Betriebsdaten (`site_id`, Domain/URL, Markenname, Nordik-Version, PHP-Version, Server-IP) an den zentralen Lizenz-Server von Gamet Studios (`https://gametstudios.media/control/api.php`).
2. Bei einem Verstoß gegen diese Lizenzbedingungen, bei Manipulation am geschützten Systemkern oder bei missbräuchlicher Nutzung der Software erlischt Ihr Nutzungsrecht automatisch mit sofortiger Wirkung. Gamet Studios ist in diesem Fall berechtigt, die betroffene Instanz technisch über den Remote-Notschalter zu deaktivieren.

### 4. Gewährleistungs- und Haftungsausschluss
DIE SOFTWARE WIRD „WIE BESEHEN“ („AS IS“) OHNE JEGLICHE AUSDRÜCKLICHE ODER STILLSCHWEIGENDE GEWÄHRLEISTUNG BEREITGESTELLT. IN KEINEM FALL HAFTET GAMET STUDIOS FÜR SCHÄDEN, DATENVERLUSTE ODER ENTGANGENEN GEWINN AUS DER NUTZUNG ODER NICHTNUTZBARKEIT DER SOFTWARE, SOWEIT GESETZLICH ZULÄSSIG.

### 5. Anwendbares Recht
Es gilt das Recht der Bundesrepublik Deutschland unter Ausschluss des UN-Kaufrechts.

---

## ENGLISH VERSION

This software ("Gamet Studios Nordik" or "the Software") is **Source-Available**, NOT Open Source (not MIT, Apache, or GPL). By downloading, copying, installing, or operating the Software, you agree to the following terms:

### 1. Permitted Use
You are granted a non-exclusive, revocable, non-transferable, non-sublicensable right to install and operate the Software on your own hosting/server for **personal, non-commercial, or explicitly Gamet Studios-approved projects**. You may freely create and edit your own content (`data/`), media (`assets/images/`, `assets/icons/`), and page shells (`de/`, `en/`).

### 2. Prohibited Actions (No Core Modification & No Abuse)
Without prior written permission from Gamet Studios, you are **strictly prohibited** from:
1. **Modifying the Core:** Modifying, patching, bypassing, or redistributing modified versions of the Nordik core files (`cms/`, `api/`, `includes/`, `assets/js/`, `assets/css/`, `tools/`, `admin/`).
2. **Bypassing Protections:** Removing, blocking, spoofing, or disabling the integrity check (`includes/integrity.php`, `GS_INTEGRITY_SEAL`), the hourly telemetry heartbeat (`includes/telemetry.php`), remote deactivation, or Core Update encryption.
3. **Commercial Use & Resale:** Selling, renting, sublicensing, rebranding as your own product, offering as SaaS, or deploying for commercial client projects.
4. **Abuse:** Using the Software for unlawful purposes, phishing, spam, malware distribution, fraud, copyright infringement, or abusive content.

### 3. Telemetry, Integrity & Remote Deactivation
1. Each active instance transmits technical status metadata (`site_id`, domain/URL, brand name, Nordik version, PHP version, server IP) once per hour and on explicit sync to Gamet Studios (`https://gametstudios.media/control/api.php`) to verify license and integrity status.
2. Any violation of these terms, tampering with protected core files, or abusive operation immediately terminates your license. Gamet Studios reserves the right to remotely deactivate non-compliant or abusive instances at any time.

### 4. Disclaimer of Warranty & Limitation of Liability
THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR IMPLIED. TO THE MAXIMUM EXTENT PERMITTED BY LAW, GAMET STUDIOS SHALL NOT BE LIABLE FOR ANY DAMAGES, DATA LOSS, OR LOSS OF PROFITS ARISING FROM THE USE OR INABILITY TO USE THE SOFTWARE.

### 5. Governing Law
This license is governed by the laws of the Federal Republic of Germany.

---

Kontakt / Licensing Inquiries: `contact@gametstudios.media`
LIC,
            'DOCUMENTATION.md' => <<<'DOC'
# Gamet Studios Nordik — Dokumentation (v1.8)

Vollständiges Handbuch für Redakteure und Administratoren.  
Für die Erstinstallation siehe [`SETUP.md`](SETUP.md) · Lizenzbedingungen siehe [`LICENSE`](LICENSE) · Kurzüberblick siehe [`README.md`](README.md).

---

## 1. System-Überblick

Das **Gamet Studios Nordik** besteht aus zwei klar getrennten Schichten:
1. **Systemkern (updatefähig per Core-Update):** `cms/`, `api/`, `includes/`, `assets/js/`, `assets/css/`, `tools/`, `admin/`, `.htaccess`
2. **Deine Inhalte & Daten (bleiben bei Updates erhalten):** `data/`, `assets/images/`, `assets/icons/`, `storage/`, `de/`, `en/`

---

## 2. Start-Dashboard, Update-Hinweise & Command Palette

### Start-Dashboard
Direkt nach dem Login unter `/cms` landest du auf dem **Start-Dashboard** mit:
- Schnellstatistiken (Seiten, Projekte, Mitglieder, Journal-Posts, ungelesene Postfach-Nachrichten, Medien)
- Direktaktionen (*Seiten bearbeiten*, *Neuer Blogpost*, *Design & Marke*, *System & Backups*)
- **Automatischer Update-Benachrichtigung:** Sobald auf `gametstudios.media` eine neuere Nordik-Version verfügbar ist, erscheint ein Hinweis-Banner mit direktem Link zum Discord (`https://dsc.gg/gametstudios`).

### Siri-Style Command Palette (`Cmd + K` / `Strg + K`)
Drücke überall in Nordik **`Cmd + K`** (Mac) bzw. **`Strg + K`** (Windows/Linux), um Aktionen per natürlicher Sprache auszuführen, z. B.:
- *„Startseite“*, *„Journal“*, *„Medien“*, *„Postfach“*
- *„Wartungsmodus an“* / *„Wartungsmodus aus“*
- *„Neuer Blogpost“*, *„Bild einfügen“*, *„Handy-Vorschau“*, *„Desktop-Vorschau“*
- *„Speichern“*

---

## 3. Visual Drag & Drop Page Builder

Im Reiter **„Seiten“** bearbeitest du bestehende Seiten oder legst über **`+ Neue Seite anlegen`** neue Seiten (DE & EN) an.

- **Direkt in der Live-Vorschau arbeiten:**
  - Klicke auf einen Abschnitt in der Vorschau, um ihn links im Editor zu öffnen.
  - Ziehe Abschnitte per **`⠿ Ziehen`** direkt an eine neue Position oder nutze die Toolbar (`↑`, `↓`, Duplizieren, Löschen).
- **Bausteine-Palette:**
  - `Spalten-Layout` (1–4 Spalten mit *Auto*-Sizing), `Textblock`, `Bild`, `Bild + Text`, `Video (YouTube/MP4)`, `Buttons`, `Zitat`, `FAQ / Accordion`, `Trenner / Abstand`, `CTA-Banner`, `Features`, `Projekte-Grid`, `Team-Grid`, `Social-Media-Feed`, `Kontaktformular`.
  - Bausteine lassen sich **ober-/unterhalb** oder **links/rechts neben** bestehende Elemente ziehen (erweitert automatisch um eine Spalte).
- **Übergänge & Hintergründe:** Pro Abschnitt lassen sich Überblendungen (`stage-curtain`, `glow-bridge` etc.) sowie Bild-/Video-Hintergründe inkl. Blur, Opacity und Edge-Masking konfigurieren.

---

## 4. Inhalte, Journal, Medien & SEO

### Journal (Markdown-Blog)
- Artikel liegen als Markdown unter `data/journal/{de,en}/`.
- Der Editor bietet eine Markdown-Toolbar, direkten Bild-Upload in den Text und **Draft-/Zeitplan-Steuerung** (`publishAt`).
- Beim Speichern erzeugt `tools/build.py` (falls Python 3 verfügbar) statische HTML-Blogposts samt OpenGraph-/Twitter-Karten.

### Medien-Manager
- **Chunked Uploads (`512 KB` Multipart):** Funktioniert zuverlässig auch bei großen Dateien auf Shared-Hosting.
- **Automatische WebP-Konvertierung & Skalierung:** Hochgeladene Bilder werden automatisch optimiert (max. `1920px`).
- **Ungenutzte Medien:** Bilder, die auf keiner Seite/Projekt/Mitglied/Journal verlinkt sind, werden mit `⚠ Ungenutzt` markiert.

### SEO, Redirects, Rechtstexte & Sitemap
- Pro Seite lassen sich **Meta-Title**, **Meta-Description** und **OpenGraph-Bild** pflegen.
- **Redirect-Manager:** Weiterleitungen (`von` → `nach`) direkt in Nordik pflegen.
- **Rechtstexte:** Impressum und Datenschutz können optional direkt in Nordik (`legalHtml`) bearbeitet werden.
- **`sitemap.xml`:** Wird beim Speichern in Nordik automatisch aktualisiert.

---

## 5. Benutzer, Authentik SSO & Sicherheit

### Rollenmodell (`Admin` vs. `Editor`)
- **`Admin`:** Vollzugriff inklusive Design/Framework, Accounts, System-Einstellungen, Snapshots, Audit-Log und ZIP-Import/-Export.
- **`Editor`:** Kann Seiten, Projekte, Mitglieder, Journal, Medien und Postfach bearbeiten — kein Zugriff auf System, Accounts oder Exporte.

### Authentik SSO (OIDC / PKCE)
- Unter *System / Einstellungen* konfigurierbar (`Issuer`, `Client ID`, `Client Secret`, `Admin-Gruppe`, `Editor-Gruppe`).
- Optionaler lokaler Notfall-Login über einstellbares Flag (`oidc_allow_local_fallback`).

### Betrieb & Notfall-Funktionen
- **Automatische Snapshots:** Vor jedem Speichern und Rollback wird automatisch ein JSON-Snapshot unter `storage/snapshots/` abgelegt (letzte 15 Stände, 1-Klick-Rollback).
- **System-Health-Check:** Prüft PHP-Version, Erweiterungen (`pdo_sqlite`, `gd`, `curl`, `zip`, `openssl`), Schreibrechte und Python-Verfügbarkeit.
- **Audit-Log:** Protokolliert alle wichtigen Änderungen (Speichern, Uploads, Rollback, Imports) in SQLite.
- **Wartungsmodus:** Sperrt das öffentliche Frontend mit individueller Meldung; eingeloggte Team-Mitglieder sehen die Seite normal weiter.

---

## 6. Core-Updates & Backups

- **Komplettes Backup (`.zip`):** Sichert `data/`, `assets/images/`, `assets/icons/` und `storage/` (inkl. SQLite-DB).
- **Core-Update (`.zip`):** Aktualisiert ausschließlich den Systemkern (`cms/`, `api/`, `includes/`, `assets/js/`, `assets/css/`, `tools/`, `admin/`, `.htaccess`). Alle Seiteninhalte und Bilder bleiben vollständig erhalten. Core-Update-ZIPs sind **AES-256-verschlüsselt** und werden vor dem Einspielen gegen Integrität und Hub-Status geprüft.
- **Blanko-Framework-Export:** Exportiert ein sauberes Starter-Paket ohne Kundendaten (`0` Accounts → automatischer Einrichtungs-Screen beim ersten Aufruf von `/cms`).

---

## 7. Lizenz & Integritätsschutz

Diese Software unterliegt der **Gamet Studios Nordik Source-Available License** ([`LICENSE`](LICENSE)).  
Der Systemkern ist durch ein **SHA-256-Integritätssiegel** (`includes/integrity.php`, `GS_INTEGRITY_SEAL`) sowie eine **signierte Lizenzprüfung** (`includes/telemetry.php`) geschützt. Veränderungen am geschützten Systemkern oder Umgehungen der Schutzmechanismen führen zur automatischen Deaktivierung der Instanz.
DOC,
        ];
        foreach ($docFiles as $docName => $docContent) {
            $zip->addFromString($docName, $docContent);
        }

        $zip->close();

        $downloadName = 'gs-nordik-blanko-framework-v' . $ver . '-' . date('Y-m-d') . '.zip';
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $downloadName . '"');
        header('Content-Length: ' . filesize($tmpZip));
        header('Cache-Control: no-store');
        readfile($tmpZip);
        @unlink($tmpZip);
        exit;
    }

    // Ohne Login werden KEINERLEI interne CMSS-Daten, Dateilisten, Accounts oder Postfach-Inhalte ausgeliefert!
    if (!$user) {
        $oidcReady = oidc_is_ready();
        $allowLocal = gs_is_local_auth_allowed();
        cms_json([
            'ok'        => true,
            'user'      => null,
            'bootstrap' => gs_is_bootstrap_allowed(),
            'oidc'      => [
                'ready'      => $oidcReady,
                'allowLocal' => $allowLocal,
            ],
            'site'      => ['version' => $siteData['version'] ?? '1.2'],
            'uiTheme'   => get_setting('nordik_ui_theme', 'default'),
        ]);
    }

    $changelogData = cms_load_changelog();
    cms_json([
        'ok'              => true,
        'user'            => $user,
        'uiTheme'         => get_setting('nordik_ui_theme', 'default'),
        'bootstrap'       => false,
        'masterConsent'   => gs_has_master_consent(),
        'masterConsentAt' => get_setting('gs_master_consent_at', ''),
        'csrf'            => csrf_token(),
        'site'            => $siteData,
        'layout'          => cms_read_json('data/layout.json'),
        'pagesDe'         => cms_read_json('data/de/pages.json'),
        'pagesEn'         => cms_read_json('data/en/pages.json'),
        'projectsDe'      => cms_read_json('data/de/projects.json'),
        'projectsEn'      => cms_read_json('data/en/projects.json'),
        'membersDe'       => cms_read_json('data/de/members.json'),
        'membersEn'       => cms_read_json('data/en/members.json'),
        'journal'         => cms_load_journal_posts(),
        'images'          => cms_list_images(),
        'mediaTrash'      => cms_list_media_trash(),
        'mediaMeta'       => cms_load_media_meta(),
        'submissions'     => cms_load_submissions(),
        'changelog'       => $changelogData,
        'updateNotice'    => gs_get_update_notice($changelogData),
        'unusedImages'    => cms_find_unused_images(),
        'users'           => is_admin() ? cms_load_users() : [],
        'systemSettings'  => is_admin() ? cms_load_system_settings() : [],
        'snapshots'       => is_admin() ? cms_list_snapshots() : [],
        'auditLog'        => is_admin() ? cms_safe_get_audit_log(60) : [],
        'errorLogs'       => is_admin() ? gs_get_error_logs(100) : [],
        'activeSessions'  => cms_load_active_sessions($user),
        'totpEnabled'     => cms_user_totp_enabled($user),
        'health'          => is_admin() ? cms_health_check() : [],
        'seoGeo'          => is_admin() ? cms_read_json('data/seo-geo.json') : [],
        'hasControlHub'   => is_admin() && is_dir($root . '/control'),
    ]);
}

if ($method === 'POST') {
    // 0) Chunked ZIP-Import (Komplettes Daten-Backup ODER Framework-Core-Update)
    if (($_GET['action'] ?? '') === 'import_zip_chunk') {
        if (!current_user()) {
            cms_json(['ok' => false, 'error' => 'Nicht angemeldet.'], 401);
        }
        cms_require_admin();
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf'] ?? ($_GET['csrf'] ?? ''));
        if (!csrf_check((string) $token)) {
            cms_json(['ok' => false, 'error' => 'Ungültiges CSRF-Token.'], 403);
        }
        if (!class_exists('ZipArchive')) {
            cms_json(['ok' => false, 'error' => 'PHP ZipArchive-Erweiterung ist nicht aktiv.'], 500);
        }

        $mode = ($_GET['mode'] ?? 'full') === 'core' ? 'core' : 'full';
        if ($mode === 'core') {
            $tamperCore = gs_verify_integrity();
            if (!empty($tamperCore['tampered'])) {
                cms_json(['ok' => false, 'error' => 'Core-Update verweigert: Integritätsprüfung fehlgeschlagen (' . $tamperCore['file'] . ').'], 403);
            }
            $hubCore = gs_telemetry_sync(true);
            if (!empty($hubCore['disabled'])) {
                cms_json(['ok' => false, 'error' => 'Core-Update verweigert: Diese Instanz ist im Lizenz-Hub gesperrt.'], 403);
            }
        }
        $chunkIndex = (int) ($_GET['index'] ?? 0);
        $totalChunks = max(1, (int) ($_GET['total'] ?? 1));
        $tmpZip = STORAGE_DIR . '/.ht_import_' . (session_id() ?: bin2hex(random_bytes(4))) . '.zip';

        if (!empty($_FILES['chunk']['tmp_name']) && is_uploaded_file($_FILES['chunk']['tmp_name'])) {
            $chunkData = file_get_contents($_FILES['chunk']['tmp_name']);
        } else {
            $chunkData = file_get_contents('php://input');
        }
        if ($chunkData === false || $chunkData === '') {
            cms_json(['ok' => false, 'error' => 'ZIP-Chunk konnte nicht gelesen werden.'], 400);
        }

        $flags = ($chunkIndex === 0) ? LOCK_EX : (FILE_APPEND | LOCK_EX);
        if (file_put_contents($tmpZip, $chunkData, $flags) === false) {
            cms_json(['ok' => false, 'error' => 'ZIP-Chunk konnte nicht gespeichert werden.'], 500);
        }

        if (($chunkIndex + 1) < $totalChunks) {
            cms_json(['ok' => true, 'done' => false]);
        }

        $zip = new ZipArchive();
        if ($zip->open($tmpZip) !== true) {
            @unlink($tmpZip);
            cms_json(['ok' => false, 'error' => 'Ungültige oder beschädigte ZIP-Datei.'], 400);
        }

        if ($zip->numFiles > 1500) {
            $zip->close();
            @unlink($tmpZip);
            cms_json(['ok' => false, 'error' => 'ZIP-Archiv enthält zu viele Dateien (ZIP-Bomb-Schutz).'], 413);
        }

        $coreSecret = defined('CMSS_CORE_ZIP_SECRET') ? (string) CMSS_CORE_ZIP_SECRET : '';
        if ($mode === 'core' && $coreSecret !== '') {
            $zip->setPassword($coreSecret);
        }

        // Prüfen, ob alle Einträge in einem einzigen Unterordner (z. B. "GS CMSS FRAMEWORK/") liegen
        $stripPrefix = '';
        if ($zip->numFiles > 0) {
            $firstEntry = str_replace('\\', '/', (string) $zip->getNameIndex(0));
            $slashPos = strpos($firstEntry, '/');
            if ($slashPos !== false) {
                $candidate = substr($firstEntry, 0, $slashPos + 1);
                $knownRoots = ['data/', 'cms/', 'api/', 'includes/', 'assets/', 'tools/', 'admin/', 'storage/'];
                if (!in_array($candidate, $knownRoots, true)) {
                    $allMatch = true;
                    for ($i = 0; $i < $zip->numFiles; $i++) {
                        $n = str_replace('\\', '/', (string) $zip->getNameIndex($i));
                        if (!str_starts_with($n, $candidate) && $n !== rtrim($candidate, '/')) {
                            $allMatch = false;
                            break;
                        }
                    }
                    if ($allMatch) {
                        $stripPrefix = $candidate;
                    }
                }
            }
        }

        // PFLICHT bei Core-Updates: Kryptografische RSA-2048-Signaturprüfung des Datei-Manifests gegen GS_HUB_PUBLIC_KEY!
        $signedCoreManifest = null;
        if ($mode === 'core') {
            if (!function_exists('openssl_verify') || !defined('GS_HUB_PUBLIC_KEY')) {
                $zip->close();
                @unlink($tmpZip);
                cms_json(['ok' => false, 'error' => 'Core-Update abgelehnt: OpenSSL RSA-Verifizierung nicht verfügbar.'], 500);
            }
            $sigEntryName = $stripPrefix . 'gs-cmss-core.sig.json';
            $sigIdx = $zip->locateName($sigEntryName);
            if ($sigIdx === false && $stripPrefix !== '') {
                $sigIdx = $zip->locateName('gs-cmss-core.sig.json');
            }
            if ($sigIdx === false) {
                $zip->close();
                @unlink($tmpZip);
                cms_json(['ok' => false, 'error' => 'Core-Update abgelehnt: RSA-2048-Signaturmanifest (gs-cmss-core.sig.json) fehlt! Unsignierte Core-ZIPs werden nicht akzeptiert.'], 403);
            }
            $sigStat = $zip->statIndex($sigIdx);
            if ($coreSecret !== '' && is_array($sigStat) && (int) ($sigStat['encryption_method'] ?? 0) === 0) {
                $zip->close();
                @unlink($tmpZip);
                cms_json(['ok' => false, 'error' => 'Core-Update abgelehnt: Unverschlüsseltes Signaturmanifest.'], 403);
            }
            $sigRaw = $zip->getFromIndex($sigIdx);
            $sigObj = is_string($sigRaw) ? json_decode($sigRaw, true) : null;
            $manifestPayload = (string) ($sigObj['payload'] ?? '');
            $sigBin = base64_decode((string) ($sigObj['signature'] ?? ''), true);
            if (
                $manifestPayload === '' ||
                $sigBin === false ||
                @openssl_verify($manifestPayload, $sigBin, GS_HUB_PUBLIC_KEY, OPENSSL_ALGO_SHA256) !== 1
            ) {
                $zip->close();
                @unlink($tmpZip);
                cms_json(['ok' => false, 'error' => 'Core-Update abgelehnt: RSA-2048-Signatur ungültig! Manipulationsversuch blockiert.'], 403);
            }
            $manifestDecoded = json_decode($manifestPayload, true);
            if (!is_array($manifestDecoded) || ($manifestDecoded['type'] ?? '') !== 'gs-cmss-core-update' || !is_array($manifestDecoded['files'] ?? null)) {
                $zip->close();
                @unlink($tmpZip);
                cms_json(['ok' => false, 'error' => 'Core-Update abgelehnt: Ungültiges Manifest-Format.'], 403);
            }
            $signedCoreManifest = $manifestDecoded['files'];
        }

        $allowedPrefixes = ($mode === 'core')
            ? ['cms/', 'api/', 'includes/', 'assets/js/', 'assets/css/', 'tools/', 'admin/', '.htaccess', 'assets/.htaccess', 'data/.htaccess', 'storage/.htaccess']
            : ['data/', 'assets/images/', 'assets/icons/', 'storage/'];

        $totalBytesExtracted = 0;
        $maxTotalBytes = 250 * 1024 * 1024;
        $extractedCount = 0;

        cms_create_snapshot(current_user(), 'Vor ZIP-Import (' . $mode . ')');

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!is_array($stat)) {
                continue;
            }
            // Symlinks in ZIP-Archiven strikt ablehnen
            if ((($stat['opsys'] ?? -1) === ZipArchive::OPSYS_UNIX) && (((($stat['external_attributes'] ?? 0) >> 16) & 0170000) === 0120000)) {
                continue;
            }
            $entrySize = (int) ($stat['size'] ?? 0);
            if ($entrySize < 0 || ($totalBytesExtracted + $entrySize) > $maxTotalBytes) {
                $zip->close();
                @unlink($tmpZip);
                cms_json(['ok' => false, 'error' => 'ZIP-Entpacklimit (250 MB) überschritten.'], 413);
            }

            $rawName = str_replace('\\', '/', (string) $zip->getNameIndex($i));
            if ($stripPrefix !== '' && str_starts_with($rawName, $stripPrefix)) {
                $relPath = substr($rawName, strlen($stripPrefix));
            } else {
                $relPath = $rawName;
            }
            $relPath = ltrim($relPath, '/');

            // Ordner-Einträge, Null-Bytes, Konfliktdateien und Path-Traversal überspringen
            if (
                $relPath === '' ||
                str_ends_with($relPath, '/') ||
                str_contains($relPath, '..') ||
                preg_match('/[\x00-\x1F]/', $relPath) ||
                stripos($relPath, 'conflicted copy') !== false ||
                str_starts_with($relPath, 'control/')
            ) {
                continue;
            }

            if ($mode === 'core' && in_array($relPath, ['gs-cmss-core.json', 'gs-cmss-core.sig.json', 'includes/config.php'], true)) {
                continue;
            }

            $isAllowed = false;
            foreach ($allowedPrefixes as $pref) {
                if ($relPath === $pref || str_starts_with($relPath, $pref)) {
                    $isAllowed = true;
                    break;
                }
            }
            if (!$isAllowed) {
                continue;
            }

            // Im Full-Backup STRIKTE Whitelist pro Zielordner (KEINE PHP-/Skript-/Server-Konfig-Dateien möglich!)
            $fullExt = strtolower(pathinfo($relPath, PATHINFO_EXTENSION));
            $baseFile = basename($relPath);
            if ($mode === 'full') {
                if (
                    preg_match('/\.(php[0-9]?|phtml|phar|inc|cgi|pl|py|sh|asp|aspx|jsp|shtml|htaccess|ini|pem|key)(\.|$)/i', $baseFile) ||
                    (str_starts_with($baseFile, '.') && !str_starts_with($relPath, 'storage/'))
                ) {
                    continue;
                }
                if (str_starts_with($relPath, 'data/')) {
                    if (!in_array($fullExt, ['json', 'md'], true)) {
                        continue;
                    }
                    if ($fullExt === 'md' && !preg_match('#^data/journal/(de|en)/[a-z0-9_-]+\.md$#', $relPath)) {
                        continue;
                    }
                } elseif (str_starts_with($relPath, 'assets/images/') || str_starts_with($relPath, 'assets/icons/')) {
                    if (!in_array($fullExt, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'svg', 'ico', 'mp4', 'webm', 'mov'], true)) {
                        continue;
                    }
                } elseif (str_starts_with($relPath, 'storage/')) {
                    $isSqlite = str_ends_with($relPath, '.sqlite') && substr_count($relPath, '/') === 1;
                    $isSnap = (bool) preg_match('#^storage/snapshots/\.ht_snap_[a-zA-Z0-9_-]+\.json$#', $relPath);
                    if (!$isSqlite && !$isSnap) {
                        continue;
                    }
                } else {
                    continue;
                }
            }

            if ($mode === 'core') {
                if ($coreSecret !== '' && (int) ($stat['encryption_method'] ?? 0) === 0) {
                    $zip->close();
                    @unlink($tmpZip);
                    cms_json(['ok' => false, 'error' => 'Core-Update abgelehnt: Nur verschlüsselte Core-Update-ZIPs sind erlaubt.'], 403);
                }
                if (!isset($signedCoreManifest[$relPath])) {
                    $zip->close();
                    @unlink($tmpZip);
                    cms_json(['ok' => false, 'error' => 'Core-Update abgelehnt: Nicht signierte Datei im Archiv (' . $relPath . ').'], 403);
                }
            }

            $stream = $zip->getStream($zip->getNameIndex($i));
            if (!$stream) {
                if ($mode === 'core') {
                    $zip->close();
                    @unlink($tmpZip);
                    cms_json(['ok' => false, 'error' => 'Core-Update konnte nicht entschlüsselt werden (falsches Master-Passwort oder manipulierte ZIP).'], 403);
                }
                continue;
            }

            $stageFile = STORAGE_DIR . '/.ht_stage_' . bin2hex(random_bytes(8)) . '.tmp';
            $out = @fopen($stageFile, 'wb');
            if (!$out) {
                fclose($stream);
                continue;
            }
            $copied = stream_copy_to_stream($stream, $out);
            fclose($out);
            fclose($stream);
            @chmod($stageFile, 0600);

            if ($copied === false || ($totalBytesExtracted + $copied) > $maxTotalBytes) {
                @unlink($stageFile);
                $zip->close();
                @unlink($tmpZip);
                cms_json(['ok' => false, 'error' => 'ZIP-Entpacklimit überschritten.'], 413);
            }
            $totalBytesExtracted += $copied;

            if ($mode === 'core') {
                $actualHash = (string) hash_file('sha256', $stageFile);
                if (!hash_equals((string) $signedCoreManifest[$relPath], $actualHash)) {
                    @unlink($stageFile);
                    $zip->close();
                    @unlink($tmpZip);
                    cms_json(['ok' => false, 'error' => 'Core-Update abgelehnt: SHA-256-Hashabweichung bei ' . $relPath . '!'], 403);
                }
            } else {
                if (str_starts_with($relPath, 'data/')) {
                    if (cms_file_contains_executable_payload($stageFile)) {
                        @unlink($stageFile);
                        continue;
                    }
                    if ($fullExt === 'json' && json_decode((string) file_get_contents($stageFile), true) === null && json_last_error() !== JSON_ERROR_NONE) {
                        @unlink($stageFile);
                        continue;
                    }
                } elseif (str_starts_with($relPath, 'assets/')) {
                    if (cms_validate_and_sanitize_media($stageFile, $fullExt) !== null) {
                        @unlink($stageFile);
                        continue;
                    }
                } elseif (str_starts_with($relPath, 'storage/') && str_ends_with($relPath, '.sqlite')) {
                    $hdr = (string) @file_get_contents($stageFile, false, null, 0, 16);
                    if ($hdr !== "SQLite format 3\0") {
                        @unlink($stageFile);
                        continue;
                    }
                } elseif (str_starts_with($relPath, 'storage/snapshots/')) {
                    if (cms_file_contains_executable_payload($stageFile) || !is_array(json_decode((string) file_get_contents($stageFile), true))) {
                        @unlink($stageFile);
                        continue;
                    }
                }
            }

            $destPath = $root . '/' . $relPath;
            $isStorageFile = str_starts_with($relPath, 'storage/');
            if ($mode === 'full' && $isStorageFile && str_ends_with($relPath, '.sqlite')) {
                $destPath = DB_PATH;
                @unlink(DB_PATH . '-wal');
                @unlink(DB_PATH . '-shm');
            }
            $destDir = dirname($destPath);
            if (!is_dir($destDir)) {
                mkdir($destDir, $isStorageFile ? 0700 : 0755, true);
            }
            if (@rename($stageFile, $destPath)) {
                @chmod($destPath, $isStorageFile ? 0600 : 0644);
                $extractedCount++;
            } else {
                @unlink($stageFile);
            }
        }

        $zip->close();
        @unlink($tmpZip);

        // Bei Core-Updates automatisch die aktuelle Version aus cms/changelog.json in data/site.json übernehmen
        if ($mode === 'core') {
            $cl = cms_load_changelog();
            $newVer = trim((string) ($cl['releases'][0]['version'] ?? ''));
            if ($newVer !== '') {
                $curSite = cms_read_json('data/site.json');
                if (($curSite['version'] ?? '') !== $newVer) {
                    $curSite['version'] = $newVer;
                    cms_write_json('data/site.json', $curSite);
                }
            }
        }

        // Nach Import/Update Journal & SEO-Tags neu generieren
        $buildScript = $root . '/tools/build.py';
        if (is_file($buildScript) && function_exists('exec')) {
            @exec('python3 ' . escapeshellarg($buildScript) . ' >/dev/null 2>&1');
        }

        cms_safe_log_audit(current_user(), 'import_zip', $mode . ' (' . $extractedCount . ' Dateien)');
        cms_json([
            'ok'             => true,
            'done'           => true,
            'mode'           => $mode,
            'extractedCount' => $extractedCount,
        ]);
    }

    // 1) Chunked Binary Upload (umgeht das 2MB upload_max_filesize Limit von PHP für große Bilder & Videos)
    if (($_GET['action'] ?? '') === 'upload_chunk') {
        if (!current_user()) {
            cms_json(['ok' => false, 'error' => 'Nicht angemeldet.'], 401);
        }
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf'] ?? ($_GET['csrf'] ?? ''));
        if (!csrf_check((string) $token)) {
            cms_json(['ok' => false, 'error' => 'Ungültiges CSRF-Token.'], 403);
        }

        $folder = in_array($_GET['folder'] ?? '', ['icons', 'backgrounds', 'projects', 'members', 'journal'], true)
            ? (string) $_GET['folder']
            : 'backgrounds';
        $origName = (string) ($_GET['name'] ?? 'upload.png');
        $chunkIndex = (int) ($_GET['index'] ?? 0);
        $totalChunks = max(1, (int) ($_GET['total'] ?? 1));

        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'svg', 'ico', 'mp4', 'webm', 'mov'], true)) {
            cms_json(['ok' => false, 'error' => 'Ungültiges Dateiformat (' . $ext . '). Erlaubt: jpg, png, webp, gif, svg, ico, mp4, webm, mov.'], 415);
        }

        $safeBase = preg_replace('/[^a-z0-9_-]+/i', '_', pathinfo($origName, PATHINFO_FILENAME)) ?: 'media';
        $safeBase = substr($safeBase, 0, 80);
        $fileName = strtolower($safeBase) . '.' . $ext;
        $relDir = ($folder === 'icons') ? '/assets/icons' : ('/assets/images/' . $folder);
        $targetDir = $root . $relDir;
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }
        $dest = $targetDir . '/' . $fileName;

        $stageKey = hash('sha256', (session_id() ?: 'anon') . '|' . $folder . '|' . $fileName);
        $stageFile = STORAGE_DIR . '/.ht_chunk_' . substr($stageKey, 0, 24) . '.part';

        if (!empty($_FILES['chunk']['tmp_name']) && is_uploaded_file($_FILES['chunk']['tmp_name'])) {
            $chunkData = file_get_contents($_FILES['chunk']['tmp_name']);
        } else {
            $chunkData = file_get_contents('php://input');
        }
        if ($chunkData === false) {
            cms_json(['ok' => false, 'error' => 'Chunk konnte nicht gelesen werden.'], 400);
        }
        if ($chunkIndex > 0 && is_file($stageFile) && ((int) filesize($stageFile) + strlen($chunkData)) > 64 * 1024 * 1024) {
            @unlink($stageFile);
            cms_json(['ok' => false, 'error' => 'Upload überschreitet das Größenlimit (max. 64 MB).'], 413);
        }

        $flags = ($chunkIndex === 0) ? LOCK_EX : (FILE_APPEND | LOCK_EX);
        if (file_put_contents($stageFile, $chunkData, $flags) === false) {
            cms_json(['ok' => false, 'error' => 'Datei-Chunk konnte nicht zwischengespeichert werden.'], 500);
        }
        @chmod($stageFile, 0600);

        $isDone = ($chunkIndex + 1) >= $totalChunks;
        $finalUrl = $relDir . '/' . $fileName;
        if ($isDone) {
            $valErr = cms_validate_and_sanitize_media($stageFile, $ext);
            if ($valErr !== null) {
                @unlink($stageFile);
                cms_json(['ok' => false, 'error' => $valErr], 415);
            }
            if (!@rename($stageFile, $dest)) {
                @unlink($stageFile);
                cms_json(['ok' => false, 'error' => 'Datei konnte nicht ins Zielverzeichnis übernommen werden.'], 500);
            }
            @chmod($dest, 0644);
            $converted = cms_maybe_convert_webp($dest, $folder);
            $finalUrl = $relDir . '/' . basename($converted);
            $fin = cms_finalize_uploaded_media($converted, $targetDir, $finalUrl);
            cms_safe_log_audit(current_user(), 'upload_image', $finalUrl . ($fin['cloudOptimized'] ? ' (Cloud Core)' : ''));
        }
        cms_json([
            'ok'             => true,
            'done'           => $isDone,
            'uploaded'       => $finalUrl,
            'cloudOptimized' => !empty($fin['cloudOptimized']),
            'images'         => $isDone ? cms_list_images() : [],
            'mediaMeta'      => $isDone ? ($fin['mediaMeta'] ?? cms_load_media_meta()) : [],
            'unusedImages'   => $isDone ? cms_find_unused_images() : [],
        ]);
    }

    // 2) Fallback: Klassischer Multipart Image Upload
    if (!empty($_FILES['file'])) {
        if (!current_user()) {
            cms_json(['ok' => false, 'error' => 'Nicht angemeldet.'], 401);
        }
        $token = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        if (!csrf_check((string) $token)) {
            cms_json(['ok' => false, 'error' => 'Ungültiges CSRF-Token.'], 403);
        }
        $folder = in_array($_POST['folder'] ?? '', ['backgrounds', 'projects', 'members', 'journal'], true)
            ? (string) $_POST['folder']
            : 'backgrounds';
        $origName = (string) $_FILES['file']['name'];
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'svg', 'mp4', 'webm', 'mov'], true)) {
            cms_json(['ok' => false, 'error' => 'Ungültiges Dateiformat. Erlaubt sind Bilder und Videos (mp4/webm/mov).'], 415);
        }
        $safeBase = preg_replace('/[^a-z0-9_-]+/i', '_', pathinfo($origName, PATHINFO_FILENAME)) ?: 'image';
        $safeBase = substr($safeBase, 0, 80);
        $fileName = strtolower($safeBase) . '.' . $ext;
        $targetDir = $root . '/assets/images/' . $folder;
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }
        if (empty($_FILES['file']['tmp_name']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
            cms_json(['ok' => false, 'error' => 'Ungültiger Upload.'], 400);
        }
        $stageFile = STORAGE_DIR . '/.ht_up_' . bin2hex(random_bytes(8)) . '.part';
        if (!move_uploaded_file($_FILES['file']['tmp_name'], $stageFile)) {
            cms_json(['ok' => false, 'error' => 'Datei konnte nicht gespeichert werden.'], 500);
        }
        @chmod($stageFile, 0600);
        $valErr = cms_validate_and_sanitize_media($stageFile, $ext);
        if ($valErr !== null) {
            @unlink($stageFile);
            cms_json(['ok' => false, 'error' => $valErr], 415);
        }
        $dest = $targetDir . '/' . $fileName;
        if (!@rename($stageFile, $dest)) {
            @unlink($stageFile);
            cms_json(['ok' => false, 'error' => 'Datei konnte nicht übernommen werden.'], 500);
        }
        @chmod($dest, 0644);
        $converted = cms_maybe_convert_webp($dest, $folder);
        $finalUrl = '/assets/images/' . $folder . '/' . basename($converted);
        $fin = cms_finalize_uploaded_media($converted, $targetDir, $finalUrl);
        cms_safe_log_audit(current_user(), 'upload_image', $finalUrl . ($fin['cloudOptimized'] ? ' (Cloud Core)' : ''));
        cms_json([
            'ok'             => true,
            'uploaded'       => $finalUrl,
            'cloudOptimized' => $fin['cloudOptimized'],
            'images'         => cms_list_images(),
            'mediaMeta'      => $fin['mediaMeta'],
            'unusedImages'   => cms_find_unused_images(),
        ]);
    }

    $contentLen = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($contentLen > 26 * 1024 * 1024) {
        cms_json(['ok' => false, 'error' => 'Anfrage zu groß (DDoS-/Größenlimit).'], 413);
    }

    $raw = file_get_contents('php://input') ?: '{}';
    $input = json_decode($raw, true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    $action = $input['action'] ?? '';

    if ($action === 'forgot_password') {
        if (!gs_is_local_auth_allowed()) {
            cms_json(['ok' => false, 'error' => 'Lokaler Passwort-Reset ist deaktiviert. Bitte über Authentik SSO anmelden.'], 403);
        }
        if (!gs_rate_limit('forgot_pw_ip', 3, 900)) {
            cms_json(['ok' => false, 'error' => 'Zu viele Passwort-Reset-Anfragen. Bitte warte 15 Minuten.'], 429);
        }
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            cms_json(['ok' => false, 'error' => 'Bitte eine gültige E-Mail-Adresse eingeben.'], 422);
        }
        if (!gs_rate_limit('forgot_pw_mail_' . substr(hash('sha256', $email), 0, 16), 2, 900)) {
            cms_json(['ok' => false, 'error' => 'Für diese E-Mail wurde bereits ein Reset gesendet. Bitte warte 15 Minuten.'], 429);
        }
        $stmt = $pdo->prepare('SELECT id, name, email FROM users WHERE lower(email) = :email LIMIT 1');
        $stmt->execute([':email' => $email]);
        $uRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($uRow) {
            $pdo->prepare('UPDATE password_resets SET used_at = :ts WHERE user_id = :uid AND used_at IS NULL')
                ->execute([':ts' => date('c'), ':uid' => (int) $uRow['id']]);
            $token = bin2hex(random_bytes(24));
            $pdo->prepare(
                'INSERT INTO password_resets (user_id, token_hash, expires_at, created_at)
                 VALUES (:uid, :th, :exp, :ts)'
            )->execute([
                ':uid' => (int) $uRow['id'],
                ':th'  => hash('sha256', $token),
                ':exp' => time() + 1800,
                ':ts'  => date('c'),
            ]);
            $baseUrl = function_exists('gs_trusted_base_url') ? gs_trusted_base_url() : 'http://localhost';
            $resetUrl = $baseUrl . '/cms/?reset_token=' . urlencode($token);
            $html = '<p>Hallo ' . htmlspecialchars((string) $uRow['name'], ENT_QUOTES) . ',</p>'
                  . '<p>für deinen Nordik-Team-Zugang wurde ein Passwort-Reset angefordert.</p>'
                  . '<p><a href="' . htmlspecialchars($resetUrl, ENT_QUOTES) . '">Passwort jetzt zurücksetzen (30 Minuten gültig)</a></p>'
                  . '<p>Oder kopiere diesen Code ins Reset-Feld: <code>' . htmlspecialchars($token, ENT_QUOTES) . '</code></p>';
            $sent = gs_mail((string) $uRow['email'], 'Gamet Studios Nordik — Passwort zurücksetzen', $html, ['from' => 'noreply@gametstudios.media']);
            if (!$sent) {
                gs_log_error('mail', 'Passwort-Reset-E-Mail konnte nicht versendet werden (SMTP prüfen)', ['email' => $email], 'warn');
            }
        }
        cms_json(['ok' => true, 'message' => 'Falls ein Account mit dieser E-Mail existiert, wurde ein Reset-Link von noreply@gametstudios.media gesendet.']);
    }

    if ($action === 'reset_password') {
        if (!gs_is_local_auth_allowed()) {
            cms_json(['ok' => false, 'error' => 'Lokaler Passwort-Reset ist deaktiviert. Bitte über Authentik SSO anmelden.'], 403);
        }
        if (!gs_rate_limit('reset_pw_ip', 5, 900)) {
            cms_json(['ok' => false, 'error' => 'Zu viele Reset-Versuche. Bitte warte 15 Minuten.'], 429);
        }
        $token = trim((string) ($input['token'] ?? ''));
        $newPw = (string) ($input['password'] ?? '');
        if ($token === '') {
            cms_json(['ok' => false, 'error' => 'Ungültiger Reset-Code.'], 422);
        }
        if ($pwErr = gs_validate_password_strength($newPw)) {
            cms_json(['ok' => false, 'error' => $pwErr], 422);
        }
        $stmt = $pdo->prepare(
            'SELECT id, user_id, expires_at, used_at FROM password_resets WHERE token_hash = :th LIMIT 1'
        );
        $stmt->execute([':th' => hash('sha256', $token)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || !empty($row['used_at']) || (int) $row['expires_at'] < time()) {
            cms_json(['ok' => false, 'error' => 'Reset-Code ist ungültig oder abgelaufen.'], 400);
        }
        $pdo->prepare('UPDATE users SET password_hash = :h WHERE id = :uid')->execute([
            ':h'   => password_hash($newPw, gs_password_algo()),
            ':uid' => (int) $row['user_id'],
        ]);
        $pdo->prepare('UPDATE password_resets SET used_at = :ts WHERE user_id = :uid AND used_at IS NULL')->execute([
            ':ts'  => date('c'),
            ':uid' => (int) $row['user_id'],
        ]);
        $pdo->prepare('UPDATE user_sessions SET revoked_at = :ts WHERE user_id = :uid AND revoked_at IS NULL')->execute([
            ':ts'  => date('c'),
            ':uid' => (int) $row['user_id'],
        ]);
        cms_json(['ok' => true]);
    }

    // Bootstrap: Ersten Account für eine frisch aufgesetzte Framework-Webseite anlegen (strikter Einweg-Schutz über gs_is_bootstrap_allowed)
    if ($action === 'bootstrap_first_user') {
        if (!gs_rate_limit('bootstrap_first_user', 5, 900)) {
            cms_json(['ok' => false, 'error' => 'Zu viele Versuche. Bitte warte 15 Minuten.'], 429);
        }
        if (!gs_is_bootstrap_allowed()) {
            cms_json(['ok' => false, 'error' => 'Erst-Einrichtung ist gesperrt. Es existiert bereits eine aktive Konfiguration oder Authentik SSO.'], 403);
        }
        $name = trim((string) ($input['name'] ?? ''));
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $password = (string) ($input['password'] ?? '');
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            cms_json(['ok' => false, 'error' => 'Bitte einen Namen und eine gültige E-Mail-Adresse angeben.'], 422);
        }
        if ($pwErr = gs_validate_password_strength($password)) {
            cms_json(['ok' => false, 'error' => $pwErr], 422);
        }
        $stmt = $pdo->prepare('INSERT INTO users (name, email, password_hash, role, created_at) VALUES (:name, :email, :hash, :role, :created_at)');
        $stmt->execute([
            ':name'       => mb_substr($name, 0, 120),
            ':email'      => $email,
            ':hash'       => password_hash($password, gs_password_algo()),
            ':role'       => 'admin',
            ':created_at' => date('c'),
        ]);
        $newId = (int) $pdo->lastInsertId();
        set_setting('gs_bootstrap_locked', '1');
        $user = ['id' => $newId, 'name' => $name, 'email' => $email, 'role' => 'admin'];
        login($user);
        cms_safe_log_audit($user, 'bootstrap_admin', 'Initialer Admin-Account eingerichtet');
        $sessionUser = current_user();
        $csrf = csrf_token();
        session_write_close();
        try {
            gs_telemetry_sync(true);
        } catch (Throwable $e) {
            // Telemetrie darf den ersten Login niemals blockieren
        }
        cms_json([
            'ok'   => true,
            'user' => $sessionUser,
            'csrf' => $csrf,
        ]);
    }

    if ($action === 'login') {
        if (!gs_is_local_auth_allowed()) {
            cms_json(['ok' => false, 'error' => 'Lokaler Login ist deaktiviert. Bitte über Authentik anmelden.'], 403);
        }
        $clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $password = (string) ($input['password'] ?? '');
        $acctKey = 'acct:' . $email;
        if (!check_login_rate_limit($clientIp) || ($email !== '' && !check_login_rate_limit($acctKey, 8))) {
            cms_json(['ok' => false, 'error' => 'Zu viele fehlgeschlagene Anmeldeversuche. Bitte warte 15 Minuten.'], 429);
        }
        $stmt = $pdo->prepare('SELECT * FROM users WHERE LOWER(email) = LOWER(:email) LIMIT 1');
        $stmt->execute([':email' => $email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        $dummyHash = '$2y$12$012345678901234567890uQ8yA2xK5mP7vN4wR9zT1bC3dE6fG8hI';
        $validPw = strlen($password) <= 256 && password_verify($password, $user ? (string) $user['password_hash'] : $dummyHash) && $user !== false;

        if ($validPw) {
            if ((int) ($user['totp_enabled'] ?? 0) === 1 && ($user['totp_secret'] ?? '') !== '') {
                $totpCode = trim((string) ($input['totp_code'] ?? ''));
                if ($totpCode === '') {
                    cms_json([
                        'ok'            => false,
                        'totp_required' => true,
                        'error'         => 'Bitte den 6-stelligen 2FA-Code aus deiner Authenticator-App eingeben.',
                    ], 401);
                }
                if (!gs_totp_verify((string) $user['totp_secret'], $totpCode, 1)) {
                    record_failed_login($clientIp);
                    record_failed_login($acctKey);
                    cms_json([
                        'ok'            => false,
                        'totp_required' => true,
                        'error'         => '2FA-Code ungültig.',
                    ], 401);
                }
            }
            clear_failed_logins($clientIp);
            clear_failed_logins($acctKey);
            $algo = gs_password_algo();
            if (password_needs_rehash((string) $user['password_hash'], $algo)) {
                $pdo->prepare('UPDATE users SET password_hash = :h WHERE id = :id')
                    ->execute([':h' => password_hash($password, $algo), ':id' => (int) $user['id']]);
            }
            login($user);
            cms_safe_log_audit(current_user(), 'local_login', 'Lokaler Login (/cms)');
            cms_json([
                'ok'   => true,
                'user' => current_user(),
                'csrf' => csrf_token(),
            ]);
        }
        record_failed_login($clientIp);
        if ($email !== '') {
            record_failed_login($acctKey);
        }
        cms_json(['ok' => false, 'error' => 'E-Mail oder Passwort falsch.'], 401);
    }

    if ($action === 'logout') {
        $u = current_user();
        $isOidc = ($u['auth_provider'] ?? '') === 'authentik';
        if ($isOidc) {
            cms_json(['ok' => true, 'redirect' => '/api/oidc.php?action=logout&app=cms']);
        }
        logout();
        cms_json(['ok' => true]);
    }

    if (!current_user()) {
        cms_json(['ok' => false, 'error' => 'Bitte zuerst im CMS anmelden.'], 401);
    }

    $token = $input['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!csrf_check((string) $token)) {
        cms_json(['ok' => false, 'error' => 'Ungültiges CSRF-Token.'], 403);
    }

    if ($action === 'accept_master_consent') {
        set_setting('gs_master_consent', '1');
        set_setting('gs_master_consent_at', date('c'));
        set_setting('gs_master_consent_ip', (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $hub = gs_telemetry_sync(true);
        cms_safe_log_audit(current_user(), 'accept_master_consent', 'Datenschutz-Einwilligung für Masterserver & Cloud Core erteilt');
        cms_json([
            'ok'              => true,
            'masterConsent'   => true,
            'masterConsentAt' => get_setting('gs_master_consent_at', ''),
            'hubDisabled'     => !empty($hub['disabled']),
            'hubReason'       => (string) ($hub['reason'] ?? ''),
        ]);
    }

    if ($action === 'log_error') {
        if (!gs_rate_limit('log_error', 25, 60)) {
            cms_json(['ok' => false, 'error' => 'Error-Log Rate-Limit erreicht.'], 429);
        }
        $msg = trim((string) ($input['message'] ?? ''));
        if ($msg !== '') {
            gs_log_error(
                (string) ($input['source'] ?? 'cms-ui'),
                $msg,
                is_array($input['context'] ?? null) ? $input['context'] : [],
                (string) ($input['level'] ?? 'error')
            );
        }
        cms_json(['ok' => true, 'errorLogs' => is_admin() ? gs_get_error_logs(100) : []]);
    }

    if ($action === 'clear_error_logs') {
        cms_require_admin();
        $pdo->exec('DELETE FROM error_logs');
        cms_json(['ok' => true, 'errorLogs' => []]);
    }

    if (!gs_has_master_consent()) {
        cms_json(['ok' => false, 'error' => 'Bitte zuerst im Onboarding der Datenschutz-Erklärung zustimmen.'], 403);
    }

    if ($action === 'remote_core_update') {
        cms_require_admin();
        $tamperRemote = gs_verify_integrity();
        if (!empty($tamperRemote['tampered'])) {
            cms_json(['ok' => false, 'error' => 'Remote-Update verweigert: Integritätsprüfung fehlgeschlagen (' . $tamperRemote['file'] . ').'], 403);
        }
        $hubRemote = gs_telemetry_sync(true);
        if (!empty($hubRemote['disabled'])) {
            cms_json(['ok' => false, 'error' => 'Remote-Update verweigert: Diese Instanz ist im Lizenz-Hub gesperrt.'], 403);
        }
        if (!class_exists('ZipArchive')) {
            cms_json(['ok' => false, 'error' => 'PHP ZipArchive-Erweiterung ist auf diesem Server nicht aktiv.'], 500);
        }
        if (!function_exists('curl_init')) {
            cms_json(['ok' => false, 'error' => 'PHP cURL ist auf diesem Server nicht aktiv.'], 500);
        }

        $respHeaders = [];
        $ch = curl_init(GS_HUB_ENDPOINT);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode([
                'action'  => 'download_core_update',
                'site_id' => gs_instance_id(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$respHeaders): int {
                $parts = explode(':', $header, 2);
                if (count($parts) === 2) {
                    $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($header);
            },
        ]);
        $zipBytes = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        unset($ch);

        if (!is_string($zipBytes) || $zipBytes === '' || $httpCode < 200 || $httpCode >= 300) {
            cms_json(['ok' => false, 'error' => 'Core-Update konnte nicht von der Masterseite geladen werden (' . ($curlErr ?: 'HTTP ' . $httpCode) . ').'], 502);
        }

        $sigB64 = $respHeaders['x-gs-update-signature'] ?? '';
        if ($sigB64 === '' || !function_exists('openssl_verify')) {
            cms_json(['ok' => false, 'error' => 'Remote-Update abgelehnt: Signatur vom Masterserver fehlt.'], 403);
        }
        $sigBin = base64_decode($sigB64, true);
        if ($sigBin === false || @openssl_verify($zipBytes, $sigBin, GS_HUB_PUBLIC_KEY, OPENSSL_ALGO_SHA256) !== 1) {
            cms_json(['ok' => false, 'error' => 'Remote-Update abgelehnt: RSA-SHA256-Signatur ungültig!'], 403);
        }

        $tmpZip = STORAGE_DIR . '/.ht_remote_core_' . bin2hex(random_bytes(6)) . '.zip';
        file_put_contents($tmpZip, $zipBytes, LOCK_EX);

        $zip = new ZipArchive();
        if ($zip->open($tmpZip) !== true) {
            @unlink($tmpZip);
            cms_json(['ok' => false, 'error' => 'Heruntergeladene Core-Update-ZIP ist beschädigt.'], 400);
        }
        $coreSecret = defined('CMSS_CORE_ZIP_SECRET')
            ? (string) CMSS_CORE_ZIP_SECRET
            : (defined('GS_CORE_UPDATE_SECRET') ? (string) GS_CORE_UPDATE_SECRET : '');
        if ($coreSecret !== '') {
            $zip->setPassword($coreSecret);
        }
        if ($zip->numFiles > 1500) {
            $zip->close();
            @unlink($tmpZip);
            cms_json(['ok' => false, 'error' => 'Remote-Update abgelehnt: Zu viele Dateien im Archiv.'], 413);
        }

        cms_create_snapshot(current_user(), 'Vor Remote-Core-Update');
        $allowedPrefixes = ['cms/', 'api/', 'includes/', 'assets/js/', 'assets/css/', 'tools/', 'admin/', '.htaccess', 'assets/.htaccess', 'data/.htaccess', 'storage/.htaccess'];
        $extractedCount = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (is_array($stat) && (($stat['opsys'] ?? -1) === ZipArchive::OPSYS_UNIX) && (((($stat['external_attributes'] ?? 0) >> 16) & 0170000) === 0120000)) {
                continue;
            }
            $relPath = ltrim(str_replace('\\', '/', (string) $zip->getNameIndex($i)), '/');
            if (
                $relPath === '' ||
                str_ends_with($relPath, '/') ||
                str_contains($relPath, '..') ||
                preg_match('/[\x00-\x1F]/', $relPath) ||
                stripos($relPath, 'conflicted copy') !== false ||
                str_starts_with($relPath, 'control/') ||
                in_array($relPath, ['includes/config.php', 'gs-cmss-core.json', 'gs-cmss-core.sig.json'], true)
            ) {
                continue;
            }
            $isAllowed = false;
            foreach ($allowedPrefixes as $pref) {
                if ($relPath === $pref || str_starts_with($relPath, $pref)) {
                    $isAllowed = true;
                    break;
                }
            }
            if (!$isAllowed) {
                continue;
            }
            if ($coreSecret !== '') {
                $stat = $zip->statIndex($i);
                if (is_array($stat) && (int) ($stat['encryption_method'] ?? 0) === 0) {
                    $zip->close();
                    @unlink($tmpZip);
                    cms_json(['ok' => false, 'error' => 'Remote-Update abgelehnt: Unverschlüsselter ZIP-Eintrag.'], 403);
                }
            }
            $stream = $zip->getStream($zip->getNameIndex($i));
            if (!$stream) {
                $zip->close();
                @unlink($tmpZip);
                cms_json(['ok' => false, 'error' => 'Remote-Update konnte nicht entschlüsselt werden.'], 403);
            }
            $destPath = $root . '/' . $relPath;
            $destDir = dirname($destPath);
            if (!is_dir($destDir)) {
                mkdir($destDir, 0755, true);
            }
            $out = fopen($destPath, 'wb');
            if ($out) {
                stream_copy_to_stream($stream, $out);
                fclose($out);
                @chmod($destPath, 0644);
                $extractedCount++;
            }
            fclose($stream);
        }
        $zip->close();
        @unlink($tmpZip);

        $remoteVer = $respHeaders['x-gs-update-version'] ?? '';
        cms_safe_log_audit(current_user(), 'remote_core_update', 'Remote-Core-Update installiert (' . $extractedCount . ' Dateien' . ($remoteVer ? ', v' . $remoteVer : '') . ')');
        cms_json([
            'ok'        => true,
            'extracted' => $extractedCount,
            'version'   => $remoteVer,
        ]);
    }

    if ($action === 'save_all') {
        $saveTamper = gs_verify_integrity();
        if (!empty($saveTamper['tampered'])) {
            cms_json(['ok' => false, 'error' => 'Speichern blockiert: Integritätsprüfung fehlgeschlagen.'], 403);
        }
        $saveHub = gs_is_instance_disabled();
        if (!empty($saveHub['disabled'])) {
            cms_json(['ok' => false, 'error' => 'Speichern blockiert: Instanz deaktiviert.'], 403);
        }
        cms_create_snapshot(current_user(), 'Vor Speichern');
        if (!is_admin()) {
            $rawSaveCheck = (string) json_encode([
                $input['site'] ?? null,
                $input['pagesDe'] ?? null,
                $input['pagesEn'] ?? null,
                $input['projectsDe'] ?? null,
                $input['projectsEn'] ?? null,
                $input['membersDe'] ?? null,
                $input['membersEn'] ?? null,
                $input['journal'] ?? null,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (preg_match('/<\s*script\b|javascript\s*:|\bon[a-z]+\s*=/i', $rawSaveCheck)) {
                cms_json(['ok' => false, 'error' => 'Aus Sicherheitsgründen dürfen Editoren keinen aktiven Skript-Code (<script>, javascript:, Event-Handler) speichern.'], 403);
            }
        }
        if (isset($input['site']) && is_array($input['site'])) {
            if (!is_admin()) {
                $existingSite = cms_read_json('data/site.json');
                foreach (['version', 'redirects', 'maintenance'] as $adminOnlySiteKey) {
                    if (array_key_exists($adminOnlySiteKey, $existingSite)) {
                        $input['site'][$adminOnlySiteKey] = $existingSite[$adminOnlySiteKey];
                    } else {
                        unset($input['site'][$adminOnlySiteKey]);
                    }
                }
            } elseif (isset($input['site']['redirects']) && is_array($input['site']['redirects'])) {
                $cleanRedirects = [];
                foreach ($input['site']['redirects'] as $rRule) {
                    if (!is_array($rRule)) {
                        continue;
                    }
                    $rTo = trim((string) ($rRule['to'] ?? ''));
                    if ($rTo !== '' && ((str_starts_with($rTo, '/') && !str_starts_with($rTo, '//')) || preg_match('#^https?://#i', $rTo)) && !preg_match('/[\r\n\0]/', $rTo)) {
                        $cleanRedirects[] = $rRule;
                    }
                }
                $input['site']['redirects'] = $cleanRedirects;
            }
            cms_write_json('data/site.json', $input['site']);
        }
        if (isset($input['layout']) && is_array($input['layout'])) {
            $oldLayout = cms_read_json('data/layout.json');
            $oldPages = is_array($oldLayout['pages'] ?? null) ? array_keys($oldLayout['pages']) : [];
            $newPages = is_array($input['layout']['pages'] ?? null) ? array_keys($input['layout']['pages']) : [];
            $addedPages = array_diff($newPages, $oldPages);
            if (!empty($addedPages) && !gs_rate_limit('create_page', 1, 1800)) {
                cms_json([
                    'ok'    => false,
                    'error' => 'Seitenerstellungs-Cooldown aktiv: Pro IP-Adresse kann nur alle 30 Minuten eine neue Seite erstellt werden.',
                ], 429);
            }
            cms_write_json('data/layout.json', $input['layout']);
            $brandName = $input['site']['brand']['name'] ?? 'Gamet Studios';
            foreach (($input['layout']['pages'] ?? []) as $pKey => $pCfg) {
                foreach ([['lang' => 'de', 'path' => $pCfg['pathDe'] ?? ''], ['lang' => 'en', 'path' => $pCfg['pathEn'] ?? '']] as $loc) {
                    $p = trim((string) $loc['path'], '/');
                    if ($p === '' || $p === 'de' || $p === 'en') {
                        continue;
                    }
                    if (str_contains($p, '..') || !preg_match('#^(de|en)/[a-z0-9][a-z0-9/-]{0,80}$#', $p)) {
                        continue;
                    }
                    $htmlFile = $root . '/' . $p . '.html';
                    if (!is_file($htmlFile)) {
                        $dir = dirname($htmlFile);
                        if (!is_dir($dir)) {
                            mkdir($dir, 0755, true);
                        }
                        $title = htmlspecialchars(($pCfg['label'] ?? $pKey) . ' - ' . $brandName, ENT_QUOTES);
                        $shell = "<!doctype html>\n<html lang=\"{$loc['lang']}\" data-theme=\"dark\">\n<head>\n  <meta charset=\"utf-8\" />\n  <meta name=\"viewport\" content=\"width=device-width,initial-scale=1\" />\n  <title>{$title}</title>\n  <link rel=\"icon\" type=\"image/png\" href=\"/assets/icons/favicon.png\" />\n  <link rel=\"stylesheet\" href=\"/assets/css/fonts.css\" />\n  <link rel=\"stylesheet\" href=\"/assets/css/tokens.css\" />\n  <link rel=\"stylesheet\" href=\"/assets/css/reset.css\" />\n  <link rel=\"stylesheet\" href=\"/assets/css/base.css\" />\n  <link rel=\"stylesheet\" href=\"/assets/css/utilities.css\" />\n  <link rel=\"stylesheet\" href=\"/assets/css/components.css\" />\n  <script type=\"text/plain\" data-gs-src=\"https://cdn.jsdelivr.net/npm/@studio-freight/lenis@1.0.42/dist/lenis.min.js\"></script>\n  <script type=\"text/plain\" data-gs-src=\"https://cdn.jsdelivr.net/npm/gsap@3.12.5/dist/gsap.min.js\"></script>\n  <script type=\"text/plain\" data-gs-src=\"https://cdn.jsdelivr.net/npm/gsap@3.12.5/dist/ScrollTrigger.min.js\"></script>\n  <script type=\"module\" src=\"/assets/js/main.js\"></script>\n</head>\n<body>\n  <a class=\"skip-link\" href=\"#main\">Skip</a>\n  <gs-header></gs-header>\n  <main id=\"main\"></main>\n  <gs-footer></gs-footer>\n  <gs-cookie-banner></gs-cookie-banner>\n</body>\n</html>\n";
                        file_put_contents($htmlFile, $shell, LOCK_EX);
                    }
                }
            }
        }
        if (isset($input['pagesDe']) && is_array($input['pagesDe'])) {
            cms_write_json('data/de/pages.json', $input['pagesDe']);
        }
        if (isset($input['pagesEn']) && is_array($input['pagesEn'])) {
            cms_write_json('data/en/pages.json', $input['pagesEn']);
        }
        if (isset($input['projectsDe']) && is_array($input['projectsDe'])) {
            cms_write_json('data/de/projects.json', $input['projectsDe']);
        }
        if (isset($input['projectsEn']) && is_array($input['projectsEn'])) {
            cms_write_json('data/en/projects.json', $input['projectsEn']);
        }
        if (isset($input['membersDe']) && is_array($input['membersDe'])) {
            cms_write_json('data/de/members.json', $input['membersDe']);
        }
        if (isset($input['membersEn']) && is_array($input['membersEn'])) {
            cms_write_json('data/en/members.json', $input['membersEn']);
        }
        if (is_admin() && isset($input['systemSettings']) && is_array($input['systemSettings'])) {
            $s = $input['systemSettings'];
            foreach (['discord_webhook_url', 'discord_role_id', 'site_url', 'turnstile_site_key', 'cloud_core_url', 'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_user', 'smtp_from', 'dsgvo_retention_days', 'dsgvo_mode', 'nordik_ui_theme'] as $sk) {
                if (array_key_exists($sk, $s)) {
                    set_setting($sk, (string) $s[$sk]);
                }
            }
            if (array_key_exists('turnstile_secret_key', $s)) {
                $tsVal = trim((string) $s['turnstile_secret_key']);
                $tsSite = trim((string) ($s['turnstile_site_key'] ?? get_setting('turnstile_site_key', '')));
                if ($tsVal !== '' || $tsSite === '') {
                    set_setting('turnstile_secret_key', $tsVal);
                }
            }
            if (!empty($s['gemini_api_key'])) {
                set_setting('gemini_api_key', trim((string) $s['gemini_api_key']));
            }
            if (!empty($s['cloud_core_secret'])) {
                set_setting('cloud_core_secret', trim((string) $s['cloud_core_secret']));
            }
            if (!empty($s['smtp_pass'])) {
                set_setting('smtp_pass', (string) $s['smtp_pass']);
            }
        }

        $curSite = is_array($input['site'] ?? null) ? $input['site'] : cms_read_json('data/site.json');
        $curLayout = is_array($input['layout'] ?? null) ? $input['layout'] : cms_read_json('data/layout.json');
        $curProjDe = is_array($input['projectsDe'] ?? null) ? $input['projectsDe'] : cms_read_json('data/de/projects.json');
        $curProjEn = is_array($input['projectsEn'] ?? null) ? $input['projectsEn'] : cms_read_json('data/en/projects.json');

        $buildResult = null;
        if (isset($input['journal']) && is_array($input['journal'])) {
            $buildResult = cms_save_journal_posts($input['journal']);
        }
        $curJournal = cms_load_journal_posts();

        $sitemapOk = cms_generate_sitemap();
        $llmsOk = gs_generate_llms_txt($root, $curSite, $curLayout, $curProjDe, $curJournal);
        cms_safe_log_audit(current_user(), 'save_all', 'Inhalte & Konfiguration gespeichert');

        $needsBg = (trim(get_setting('gemini_api_key', '')) !== '') || gs_cloud_configured();
        cms_json([
            'ok'             => true,
            'savedAt'        => date('H:i:s'),
            'needsBgEnrich'  => $needsBg,
            'build'          => $buildResult,
            'sitemap'        => $sitemapOk,
            'llmsTxt'        => $llmsOk,
            'seoGeo'         => cms_read_json('data/seo-geo.json'),
            'journal'        => $curJournal,
            'projectsEn'     => $curProjEn,
            'mediaMeta'      => cms_load_media_meta(),
            'submissions'    => cms_load_submissions(),
            'unusedImages'   => cms_find_unused_images(),
            'systemSettings' => is_admin() ? cms_load_system_settings() : [],
            'snapshots'      => is_admin() ? cms_list_snapshots() : [],
            'auditLog'       => is_admin() ? cms_safe_get_audit_log(60) : [],
            'errorLogs'      => is_admin() ? gs_get_error_logs(100) : [],
        ]);
    }

    if ($action === 'run_bg_enrich') {
        ignore_user_abort(true);
        @set_time_limit(90);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $curSite = cms_read_json('data/site.json');
        $curLayout = cms_read_json('data/layout.json');
        $curPagesDe = cms_read_json('data/de/pages.json');
        $curPagesEn = cms_read_json('data/en/pages.json');
        $curProjDe = cms_read_json('data/de/projects.json');
        $curProjEn = cms_read_json('data/en/projects.json');
        $curJournal = cms_load_journal_posts();

        // 1. Journal Excerpt & Kategorie (nur wenn leer)
        if (trim(get_setting('gemini_api_key', '')) !== '') {
            $jBudget = 2;
            $jChanged = false;
            foreach ($curJournal as &$jPost) {
                if ($jBudget <= 0 || !is_array($jPost) || ($jPost['status'] ?? 'published') === 'draft') {
                    continue;
                }
                $needEx = trim((string) ($jPost['excerpt'] ?? '')) === '';
                $needCat = trim((string) ($jPost['category'] ?? '')) === '';
                if (($needEx || $needCat) && trim((string) ($jPost['content'] ?? '')) !== '') {
                    $filled = gs_gemini_journal_fill((string) ($jPost['title'] ?? ''), (string) $jPost['content'], (($jPost['lang'] ?? 'de') === 'en' ? 'en' : 'de'));
                    if ($filled) {
                        if ($needEx && !empty($filled['excerpt'])) {
                            $jPost['excerpt'] = $filled['excerpt'];
                        }
                        if ($needCat && !empty($filled['category'])) {
                            $jPost['category'] = $filled['category'];
                        }
                        $jChanged = true;
                        $jBudget--;
                    }
                }
            }
            unset($jPost);
            if ($jChanged) {
                cms_save_journal_posts($curJournal);
                $curJournal = cms_load_journal_posts();
            }

            // 2. Fehlende, leere oder noch unübersetzte EN-Projekte aus DE übertragen
            if (!empty($curProjDe['items']) && is_array($curProjDe['items'])) {
                if (!isset($curProjEn['items']) || !is_array($curProjEn['items'])) {
                    $curProjEn['items'] = [];
                }
                $enBySlug = [];
                foreach ($curProjEn['items'] as $idx => $ep) {
                    if (!empty($ep['slug'])) {
                        $enBySlug[(string) $ep['slug']] = $idx;
                    }
                }
                $trBudget = 3;
                $enChanged = false;
                foreach ($curProjDe['items'] as $dp) {
                    if ($trBudget <= 0 || empty($dp['slug'])) {
                        continue;
                    }
                    $slug = (string) $dp['slug'];
                    $hasIdx = $enBySlug[$slug] ?? null;
                    $deTagline = trim((string) ($dp['tagline'] ?? ''));
                    $deTitle = trim((string) ($dp['title'] ?? ''));

                    $needTr = false;
                    if ($hasIdx === null) {
                        $needTr = true;
                    } else {
                        $ep = $curProjEn['items'][$hasIdx];
                        $enTagline = trim((string) ($ep['tagline'] ?? ''));
                        $enTitle = trim((string) ($ep['title'] ?? ''));
                        // Übersetzen wenn EN leer ist ODER noch 1:1 der deutsche Klon drinsteht
                        if (
                            ($deTagline !== '' && ($enTagline === '' || $enTagline === $deTagline)) ||
                            ($deTitle !== '' && $enTitle === '')
                        ) {
                            $needTr = true;
                        }
                    }

                    if ($needTr) {
                        $tr = gs_gemini_translate_project($dp);
                        if ($tr) {
                            if ($hasIdx === null) {
                                $clone = $dp;
                                $clone['title'] = $tr['title'];
                                $clone['tagline'] = $tr['tagline'];
                                if ($tr['tags'] !== []) {
                                    $clone['tags'] = $tr['tags'];
                                }
                                if ($tr['status'] !== '') {
                                    $clone['status'] = $tr['status'];
                                }
                                if ($tr['role'] !== '') {
                                    $clone['role'] = $tr['role'];
                                }
                                if ($tr['body'] !== []) {
                                    $clone['body'] = $tr['body'];
                                }
                                if (isset($dp['summary']) && $tr['summary'] !== '') {
                                    $clone['summary'] = $tr['summary'];
                                }
                                $curProjEn['items'][] = $clone;
                            } else {
                                $ep = &$curProjEn['items'][$hasIdx];
                                if (trim((string) ($ep['title'] ?? '')) === '' || trim((string) ($ep['title'] ?? '')) === $deTitle) {
                                    $ep['title'] = $tr['title'];
                                }
                                if (trim((string) ($ep['tagline'] ?? '')) === '' || trim((string) ($ep['tagline'] ?? '')) === $deTagline) {
                                    $ep['tagline'] = $tr['tagline'];
                                }
                                if ($tr['tags'] !== [] && (empty($ep['tags']) || $ep['tags'] === ($dp['tags'] ?? []))) {
                                    $ep['tags'] = $tr['tags'];
                                }
                                if ($tr['status'] !== '' && (trim((string) ($ep['status'] ?? '')) === '' || trim((string) ($ep['status'] ?? '')) === trim((string) ($dp['status'] ?? '')))) {
                                    $ep['status'] = $tr['status'];
                                }
                                if ($tr['role'] !== '' && (trim((string) ($ep['role'] ?? '')) === '' || trim((string) ($ep['role'] ?? '')) === trim((string) ($dp['role'] ?? '')))) {
                                    $ep['role'] = $tr['role'];
                                }
                                if ($tr['body'] !== [] && (empty($ep['body']) || $ep['body'] === ($dp['body'] ?? []))) {
                                    $ep['body'] = $tr['body'];
                                }
                                if (isset($dp['summary']) && $tr['summary'] !== '') {
                                    $ep['summary'] = $tr['summary'];
                                }
                                unset($ep);
                            }
                            $enChanged = true;
                            $trBudget--;
                        }
                    }
                }
                if ($enChanged) {
                    cms_write_json('data/en/projects.json', $curProjEn);
                }
            }
        }

        // 3. Gemini Auto-SEO & GEO + /llms.txt
        $geminiStats = gs_gemini_enrich_workspace($root, $curSite, $curLayout, $curPagesDe, $curPagesEn, $curProjDe, $curProjEn, $curJournal);
        if (!empty($geminiStats['generated']) || !empty($geminiStats['cached'])) {
            cms_write_json('data/de/projects.json', $curProjDe);
            cms_write_json('data/en/projects.json', $curProjEn);
        }
        $llmsOk = gs_generate_llms_txt($root, $curSite, $curLayout, $curProjDe, $curJournal);

        // 4. Cloud Core (Suchindex, OG-Images, tägliches Backup)
        $cloudStats = ['configured' => gs_cloud_configured(), 'indexed' => 0, 'ogGenerated' => 0, 'backup' => false];
        if (gs_cloud_configured()) {
            foreach ($curJournal as $post) {
                if (($post['status'] ?? 'published') === 'draft' || empty($post['slug'])) {
                    continue;
                }
                $idxRes = gs_cloud_call('/v1/search/index', [
                    'id'    => 'journal:' . (string) $post['slug'],
                    'title' => (string) ($post['title'] ?? ''),
                    'body'  => trim((string) ($post['excerpt'] ?? '') . "\n" . (string) ($post['content'] ?? '') . "\n" . (string) ($post['tags'] ?? '')),
                ], 4);
                if (!empty($idxRes['ok'])) {
                    $cloudStats['indexed']++;
                }
            }
            $seoGeo = cms_read_json('data/seo-geo.json');
            if (is_array($seoGeo) && !empty($seoGeo)) {
                $ogDir = $root . '/assets/images/og';
                if (!is_dir($ogDir)) {
                    @mkdir($ogDir, 0775, true);
                }
                $brandName = (string) ($curSite['brand']['name'] ?? 'Gamet Studios');
                $seoChanged = false;
                $ogBudget = 4;
                foreach ($seoGeo as $key => &$entry) {
                    if ($ogBudget <= 0 || !is_array($entry) || empty($entry['seo_title'])) {
                        continue;
                    }
                    $safeName = preg_replace('/[^a-zA-Z0-9_-]/', '-', (string) $key);
                    $relOg = '/assets/images/og/' . $safeName . '.png';
                    $absOg = $root . $relOg;
                    if (!empty($entry['og_image']) && is_file($root . $entry['og_image'])) {
                        continue;
                    }
                    $ogRes = gs_cloud_call('/v1/og/render', [
                        'title'    => (string) ($entry['og_title'] ?? $entry['seo_title']),
                        'subtitle' => (string) ($entry['meta_description'] ?? ''),
                        'brand'    => $brandName,
                        'badge'    => str_starts_with((string) $key, 'journal:') ? 'JOURNAL' : 'PROJEKT',
                    ], 8);
                    if (!empty($ogRes['ok']) && !empty($ogRes['json']['pngBase64'])) {
                        $png = base64_decode((string) $ogRes['json']['pngBase64'], true);
                        if ($png !== false && strlen($png) > 100) {
                            file_put_contents($absOg, $png);
                            $entry['og_image'] = $relOg;
                            $seoChanged = true;
                            $cloudStats['ogGenerated']++;
                            $ogBudget--;
                        }
                    }
                }
                unset($entry);
                if ($seoChanged) {
                    cms_write_json('data/seo-geo.json', $seoGeo);
                }
            }
            $today = date('Y-m-d');
            if (get_setting('gs_cloud_last_backup_date', '') !== $today) {
                $bkpRes = gs_cloud_call('/v1/backup/put', [
                    'date' => $today,
                    'data' => [
                        'site'       => $curSite,
                        'layout'     => $curLayout,
                        'pagesDe'    => $curPagesDe,
                        'pagesEn'    => $curPagesEn,
                        'projectsDe' => $curProjDe,
                        'projectsEn' => $curProjEn,
                        'journal'    => $curJournal,
                        'seoGeo'     => cms_read_json('data/seo-geo.json'),
                    ],
                ], 10);
                if (!empty($bkpRes['ok'])) {
                    set_setting('gs_cloud_last_backup_date', $today);
                    $cloudStats['backup'] = true;
                }
            }
        }

        // 5. Bestands-Nachholung: Alt-Texte & Postfach-Triage
        if (trim(get_setting('gemini_api_key', '')) !== '') {
            $mediaMeta = cms_load_media_meta();
            $imgBudget = 3;
            $metaChanged = false;
            foreach (cms_list_images() as $imgItem) {
                if ($imgBudget <= 0 || ($imgItem['type'] ?? '') !== 'image') {
                    continue;
                }
                $relUrl = (string) ($imgItem['url'] ?? '');
                if ($relUrl === '' || !empty($mediaMeta[$relUrl]['alt'])) {
                    continue;
                }
                $genAlt = gs_gemini_image_alt($root . $relUrl, 'de');
                if ($genAlt !== null && $genAlt !== '') {
                    $curEntry = is_array($mediaMeta[$relUrl] ?? null) ? $mediaMeta[$relUrl] : [];
                    $curEntry['alt'] = $genAlt;
                    $curEntry['updatedAt'] = date('c');
                    $mediaMeta[$relUrl] = $curEntry;
                    $metaChanged = true;
                    $imgBudget--;
                }
            }
            if ($metaChanged) {
                cms_write_json('data/media-meta.json', $mediaMeta);
            }

            $subBudget = 3;
            foreach (cms_load_submissions() as $subRow) {
                if ($subBudget <= 0) {
                    break;
                }
                $f = is_array($subRow['fields'] ?? null) ? $subRow['fields'] : [];
                if (!empty($f['_ai_tag']) || ($subRow['name'] ?? '') === '[Anonymisiert]') {
                    continue;
                }
                $aiTag = gs_gemini_triage_submission((string) ($subRow['form_key'] ?? 'contact'), $f);
                if ($aiTag !== null && $aiTag !== '') {
                    $f['_ai_tag'] = $aiTag;
                    $pdo->prepare('UPDATE submissions SET data_json = :dj WHERE id = :id')
                        ->execute([':dj' => json_encode($f, JSON_UNESCAPED_UNICODE), ':id' => (int) $subRow['id']]);
                    $subBudget--;
                }
            }
        }

        cms_json([
            'ok'           => true,
            'geminiSeo'    => $geminiStats,
            'cloudCore'    => $cloudStats,
            'llmsTxt'      => $llmsOk,
            'seoGeo'       => cms_read_json('data/seo-geo.json'),
            'journal'      => cms_load_journal_posts(),
            'projectsEn'   => $curProjEn,
            'mediaMeta'    => cms_load_media_meta(),
            'submissions'  => cms_load_submissions(),
        ]);
    }

    if ($action === 'restore_snapshot') {
        cms_require_admin();
        $snapId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($input['id'] ?? ''));
        $snapFile = cms_snapshot_dir() . '/.ht_snap_' . $snapId . '.json';
        if ($snapId === '' || !is_file($snapFile)) {
            cms_json(['ok' => false, 'error' => 'Snapshot nicht gefunden.'], 404);
        }
        $snap = json_decode((string) file_get_contents($snapFile), true);
        if (!is_array($snap) || !is_array($snap['files'] ?? null)) {
            cms_json(['ok' => false, 'error' => 'Ungültige Snapshot-Datei.'], 400);
        }
        cms_create_snapshot(current_user(), 'Vor Rollback auf ' . $snapId);
        foreach (cms_snapshot_files() as $key => $rel) {
            if (isset($snap['files'][$key]) && is_array($snap['files'][$key])) {
                cms_write_json($rel, $snap['files'][$key]);
            }
        }
        cms_generate_sitemap();
        cms_safe_log_audit(current_user(), 'restore_snapshot', 'Rollback auf Snapshot ' . $snapId);
        cms_json(['ok' => true]);
    }

    if ($action === 'publish_journal') {
        $posts = isset($input['journal']) && is_array($input['journal']) ? $input['journal'] : [];
        $buildResult = cms_save_journal_posts($posts);
        cms_json([
            'ok'      => true,
            'savedAt' => date('H:i:s'),
            'build'   => $buildResult,
            'journal' => cms_load_journal_posts(),
        ]);
    }

    // --- POSTFACH (Formular-Einsendungen) ---
    if ($action === 'mark_submission_read') {
        $id = (int) ($input['id'] ?? 0);
        $stmt = $pdo->prepare('UPDATE submissions SET read_at = COALESCE(read_at, :now) WHERE id = :id');
        $stmt->execute([':now' => date('c'), ':id' => $id]);
        cms_json(['ok' => true, 'submissions' => cms_load_submissions()]);
    }

    if ($action === 'toggle_submission_answered') {
        $id = (int) ($input['id'] ?? 0);
        $answered = !empty($input['answered']);
        $stmt = $pdo->prepare('UPDATE submissions SET answered_at = :val, read_at = COALESCE(read_at, :now) WHERE id = :id');
        $stmt->execute([
            ':val' => $answered ? date('c') : null,
            ':now' => date('c'),
            ':id'  => $id,
        ]);
        cms_json(['ok' => true, 'submissions' => cms_load_submissions()]);
    }

    if ($action === 'delete_submission') {
        $id = (int) ($input['id'] ?? 0);
        $stmt = $pdo->prepare('DELETE FROM submissions WHERE id = :id');
        $stmt->execute([':id' => $id]);
        cms_json(['ok' => true, 'submissions' => cms_load_submissions()]);
    }

    // --- ACCOUNTS & TEAM-ZUGÄNGE (Gemeinsame Accounts für CMSS & Postfach) ---
    if ($action === 'create_user') {
        cms_require_admin();
        $name = trim((string) ($input['name'] ?? ''));
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $password = (string) ($input['password'] ?? '');
        $role = in_array(($input['role'] ?? 'editor'), ['admin', 'editor'], true) ? (string) $input['role'] : 'editor';
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            cms_json(['ok' => false, 'error' => 'Bitte einen Namen und eine gültige E-Mail-Adresse angeben.'], 422);
        }
        if ($pwErr = gs_validate_password_strength($password)) {
            cms_json(['ok' => false, 'error' => $pwErr], 422);
        }
        $exists = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = LOWER(:em) LIMIT 1');
        $exists->execute([':em' => $email]);
        if ($exists->fetchColumn()) {
            cms_json(['ok' => false, 'error' => 'Diese E-Mail-Adresse ist bereits vergeben.'], 409);
        }
        try {
            $stmt = $pdo->prepare('INSERT INTO users (name, email, password_hash, role, created_at) VALUES (:name, :email, :hash, :role, :created_at)');
            $stmt->execute([
                ':name'       => mb_substr($name, 0, 120),
                ':email'      => $email,
                ':hash'       => password_hash($password, gs_password_algo()),
                ':role'       => $role,
                ':created_at' => date('c'),
            ]);
            set_setting('gs_bootstrap_locked', '1');
            cms_safe_log_audit(current_user(), 'create_user', $email . ' (' . $role . ')');
        } catch (Throwable $e) {
            cms_json(['ok' => false, 'error' => 'Diese E-Mail-Adresse ist bereits vergeben.'], 409);
        }
        cms_json(['ok' => true, 'users' => cms_load_users()]);
    }

    if ($action === 'update_user_role') {
        cms_require_admin();
        $id = (int) ($input['id'] ?? 0);
        $role = in_array(($input['role'] ?? ''), ['admin', 'editor'], true) ? (string) $input['role'] : '';
        if ($id <= 0 || $role === '') {
            cms_json(['ok' => false, 'error' => 'Ungültige Parameter.'], 422);
        }
        $cur = current_user();
        if ($id === (int) ($cur['id'] ?? 0) && $role !== 'admin') {
            cms_json(['ok' => false, 'error' => 'Du kannst dir nicht selbst die Admin-Rolle entziehen.'], 400);
        }
        if ($role !== 'admin' && !oidc_is_ready()) {
            $adminCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND id != " . (int) $id)->fetchColumn();
            if ($adminCount < 1) {
                cms_json(['ok' => false, 'error' => 'Mindestens ein lokaler Administrator muss erhalten bleiben.'], 400);
            }
        }
        $stmt = $pdo->prepare('UPDATE users SET role = :role WHERE id = :id');
        $stmt->execute([':role' => $role, ':id' => $id]);
        $pdo->prepare('UPDATE user_sessions SET revoked_at = :now WHERE user_id = :uid AND revoked_at IS NULL')
            ->execute([':now' => date('c'), ':uid' => $id]);
        cms_safe_log_audit($cur, 'update_user_role', 'Account #' . $id . ' -> ' . $role);
        cms_json(['ok' => true, 'users' => cms_load_users()]);
    }

    if ($action === 'change_password') {
        $curId = (int) (current_user()['id'] ?? 0);
        $targetId = (int) ($input['id'] ?? $curId);
        if ($targetId !== $curId) {
            cms_require_admin();
        }
        if ($targetId <= 0) {
            cms_json(['ok' => false, 'error' => 'Passwortänderung ist für SSO-Accounts nicht verfügbar.'], 400);
        }
        if ($targetId === $curId) {
            $curPw = (string) ($input['currentPassword'] ?? '');
            $stCur = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id LIMIT 1');
            $stCur->execute([':id' => $curId]);
            $curHash = (string) $stCur->fetchColumn();
            if ($curHash === '' || !password_verify($curPw, $curHash)) {
                cms_json(['ok' => false, 'error' => 'Bitte gib dein aktuelles Passwort korrekt ein.'], 401);
            }
        }
        $password = (string) ($input['password'] ?? '');
        if ($pwErr = gs_validate_password_strength($password)) {
            cms_json(['ok' => false, 'error' => $pwErr], 422);
        }
        $stmt = $pdo->prepare('UPDATE users SET password_hash = :hash WHERE id = :id');
        $stmt->execute([
            ':hash' => password_hash($password, gs_password_algo()),
            ':id'   => $targetId,
        ]);
        $curSid = session_id();
        $pdo->prepare('UPDATE user_sessions SET revoked_at = :now WHERE user_id = :uid AND session_id != :sid AND revoked_at IS NULL')
            ->execute([':now' => date('c'), ':uid' => $targetId, ':sid' => $curSid]);
        cms_safe_log_audit(current_user(), 'change_password', 'Passwort aktualisiert (Account #' . $targetId . ')');
        cms_json(['ok' => true, 'users' => is_admin() ? cms_load_users() : []]);
    }

    if ($action === 'delete_user') {
        cms_require_admin();
        $id = (int) ($input['id'] ?? 0);
        $cur = current_user();
        if ($id === (int) ($cur['id'] ?? 0)) {
            cms_json(['ok' => false, 'error' => 'Du kannst deinen eigenen Account nicht selbst löschen.'], 400);
        }
        $count = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        if ($count <= 1) {
            cms_json(['ok' => false, 'error' => 'Der letzte verbleibende Account kann nicht gelöscht werden.'], 400);
        }
        if (!oidc_is_ready()) {
            $adminCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND id != " . (int) $id)->fetchColumn();
            if ($adminCount < 1) {
                cms_json(['ok' => false, 'error' => 'Der letzte lokale Administrator kann nicht gelöscht werden.'], 400);
            }
        }
        $pdo->prepare('UPDATE user_sessions SET revoked_at = :now WHERE user_id = :uid AND revoked_at IS NULL')
            ->execute([':now' => date('c'), ':uid' => $id]);
        $pdo->prepare('DELETE FROM api_tokens WHERE user_id = :uid')->execute([':uid' => $id]);
        $stmt = $pdo->prepare('DELETE FROM users WHERE id = :id');
        $stmt->execute([':id' => $id]);
        cms_safe_log_audit($cur, 'delete_user', 'Account #' . $id . ' gelöscht');
        cms_json(['ok' => true, 'users' => cms_load_users()]);
    }

    // --- FORMULAR-BENACHRICHTIGUNGEN & DISCORD WEBHOOK & TURNSTILE ---
    if ($action === 'save_system_settings') {
        cms_require_admin();
        $settings = isset($input['systemSettings']) && is_array($input['systemSettings']) ? $input['systemSettings'] : [];
        $allowedSettings = [
            'discord_webhook_url',
            'discord_role_id',
            'site_url',
            'turnstile_site_key',
            'turnstile_secret_key',
            'gemini_api_key',
            'cloud_core_url',
            'cloud_core_secret',
            'smtp_host',
            'smtp_port',
            'smtp_encryption',
            'smtp_user',
            'smtp_pass',
            'smtp_from',
            'dsgvo_retention_days',
            'dsgvo_mode',
            'oidc_enabled',
            'oidc_issuer',
            'oidc_client_id',
            'oidc_client_secret',
            'oidc_admin_group',
            'oidc_editor_group',
            'oidc_allow_local_fallback',
            'nordik_ui_theme',
        ];
        foreach ($allowedSettings as $sk) {
            if (array_key_exists($sk, $settings)) {
                $val = trim((string) $settings[$sk]);
                if (in_array($sk, ['gemini_api_key', 'cloud_core_secret', 'smtp_pass', 'oidc_client_secret'], true) && $val === '') {
                    continue;
                }
                if ($sk === 'turnstile_secret_key' && $val === '') {
                    $tsSite = trim((string) ($settings['turnstile_site_key'] ?? get_setting('turnstile_site_key', '')));
                    if ($tsSite !== '') {
                        continue;
                    }
                }
                set_setting($sk, $val);
            }
        }
        if (get_setting('oidc_enabled', '0') === '1') {
            set_setting('gs_bootstrap_locked', '1');
        }
        unset($_SESSION['oidc_discovery'], $_SESSION['oidc_jwks']);
        cms_safe_log_audit(current_user(), 'save_system_settings', 'System- & Authentik-Konfiguration aktualisiert');
        cms_json([
            'ok'             => true,
            'systemSettings' => cms_load_system_settings(),
        ]);
    }

    if ($action === 'run_gemini_seo') {
        cms_require_admin();
        if (!empty($input['gemini_api_key'])) {
            set_setting('gemini_api_key', trim((string) $input['gemini_api_key']));
        }
        $curSite = cms_read_json('data/site.json');
        $curLayout = cms_read_json('data/layout.json');
        $curPagesDe = cms_read_json('data/de/pages.json');
        $curPagesEn = cms_read_json('data/en/pages.json');
        $curProjDe = cms_read_json('data/de/projects.json');
        $curProjEn = cms_read_json('data/en/projects.json');
        $curJournal = cms_load_journal_posts();

        $stats = gs_gemini_enrich_workspace($root, $curSite, $curLayout, $curPagesDe, $curPagesEn, $curProjDe, $curProjEn, $curJournal);
        if (!empty($stats['generated'])) {
            cms_write_json('data/de/projects.json', $curProjDe);
            cms_write_json('data/en/projects.json', $curProjEn);
            cms_save_journal_posts($curJournal);
        }
        $llmsOk = gs_generate_llms_txt($root, $curSite, $curLayout, $curProjDe, $curJournal);
        cms_json([
            'ok'             => true,
            'geminiSeo'      => $stats,
            'llmsTxt'        => $llmsOk,
            'seoGeo'         => cms_read_json('data/seo-geo.json'),
            'systemSettings' => cms_load_system_settings(),
        ]);
    }

    if ($action === 'test_discord_webhook') {
        cms_require_admin();
        $settings = isset($input['systemSettings']) && is_array($input['systemSettings']) ? $input['systemSettings'] : [];
        if (array_key_exists('discord_webhook_url', $settings)) {
            set_setting('discord_webhook_url', (string) $settings['discord_webhook_url']);
        }
        if (array_key_exists('discord_role_id', $settings)) {
            set_setting('discord_role_id', (string) $settings['discord_role_id']);
        }
        if (array_key_exists('site_url', $settings)) {
            set_setting('site_url', (string) $settings['site_url']);
        }
        $res = notify_discord('test', ['subject' => 'Webhook-Test aus Gamet Studios Nordik'], true);
        cms_json([
            'ok'             => $res['ok'],
            'error'          => $res['error'] ?? '',
            'systemSettings' => cms_load_system_settings(),
        ]);
    }

    // --- MEDIEN LÖSCHEN ---
    if ($action === 'delete_media') {
        $relUrl = trim((string) ($input['url'] ?? ''));
        if ($relUrl === '' || str_contains($relUrl, '..') || str_contains($relUrl, '\\')) {
            cms_json(['ok' => false, 'error' => 'Ungültiger Dateipfad.'], 400);
        }
        $allowedDirs = [
            '/assets/icons/',
            '/assets/images/backgrounds/',
            '/assets/images/projects/',
            '/assets/images/members/',
            '/assets/images/journal/',
            '/assets/images/og/',
        ];
        $allowed = false;
        foreach ($allowedDirs as $prefix) {
            if (str_starts_with($relUrl, $prefix)) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed) {
            cms_json(['ok' => false, 'error' => 'Dieser Ordner darf nicht gelöscht werden.'], 403);
        }

        $target = realpath($root . $relUrl);
        $assetsRoot = realpath($root . '/assets');
        if (!$target || !$assetsRoot || !str_starts_with($target, $assetsRoot . DIRECTORY_SEPARATOR) || !is_file($target)) {
            cms_json(['ok' => false, 'error' => 'Datei wurde nicht gefunden.'], 404);
        }

        $trashDir = cms_media_trash_dir();
        $trashId = bin2hex(random_bytes(8));
        $trashFile = $trashId . '_' . basename($target);
        if (!@rename($target, $trashDir . '/' . $trashFile)) {
            cms_json(['ok' => false, 'error' => 'Datei konnte nicht in den Papierkorb verschoben werden.'], 500);
        }
        // Responsive Varianten mit entfernen
        $dirPath = dirname($target);
        $baseNoExt = pathinfo($target, PATHINFO_FILENAME);
        foreach (['-400w.webp', '-800w.webp', '-1600w.webp', '-poster.jpg'] as $suf) {
            $varFile = $dirPath . '/' . $baseNoExt . $suf;
            if (is_file($varFile)) {
                @unlink($varFile);
            }
        }

        $trashItems = cms_list_media_trash();
        $u = current_user();
        $trashItems[] = [
            'id'        => $trashId,
            'name'      => basename($target),
            'url'       => $relUrl,
            'trashFile' => $trashFile,
            'trashedAt' => date('c'),
            'trashedBy' => (string) ($u['name'] ?? 'Team'),
            'expiresTs' => time() + (30 * 86400),
        ];
        file_put_contents($trashDir . '/.ht_trash.json', json_encode($trashItems, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        cms_safe_log_audit($u, 'trash_media', $relUrl);

        cms_json([
            'ok'           => true,
            'images'       => cms_list_images(),
            'mediaTrash'   => cms_list_media_trash(),
            'unusedImages' => cms_find_unused_images(),
        ]);
    }

    if ($action === 'restore_media') {
        $id = preg_replace('/[^a-f0-9]/i', '', (string) ($input['id'] ?? ''));
        $trashDir = cms_media_trash_dir();
        $items = cms_list_media_trash();
        $restoredUrl = '';
        $next = [];
        foreach ($items as $it) {
            if (($it['id'] ?? '') === $id && $restoredUrl === '') {
                $src = $trashDir . '/' . basename((string) ($it['trashFile'] ?? ''));
                $relUrl = (string) ($it['url'] ?? '');
                if ($relUrl !== '' && !str_contains($relUrl, '..') && is_file($src)) {
                    $dest = $root . $relUrl;
                    if (!is_dir(dirname($dest))) {
                        mkdir(dirname($dest), 0755, true);
                    }
                    if (@rename($src, $dest)) {
                        $restoredUrl = $relUrl;
                        continue;
                    }
                }
            }
            $next[] = $it;
        }
        if ($restoredUrl === '') {
            cms_json(['ok' => false, 'error' => 'Datei im Papierkorb nicht gefunden.'], 404);
        }
        file_put_contents($trashDir . '/.ht_trash.json', json_encode($next, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        cms_safe_log_audit(current_user(), 'restore_media', $restoredUrl);
        cms_json([
            'ok'           => true,
            'images'       => cms_list_images(),
            'mediaTrash'   => cms_list_media_trash(),
            'unusedImages' => cms_find_unused_images(),
        ]);
    }

    if ($action === 'purge_media') {
        $id = preg_replace('/[^a-f0-9]/i', '', (string) ($input['id'] ?? ''));
        $trashDir = cms_media_trash_dir();
        $items = cms_list_media_trash();
        $next = [];
        foreach ($items as $it) {
            if ($id === 'all' || ($it['id'] ?? '') === $id) {
                $src = $trashDir . '/' . basename((string) ($it['trashFile'] ?? ''));
                if (is_file($src)) {
                    @unlink($src);
                }
                continue;
            }
            $next[] = $it;
        }
        file_put_contents($trashDir . '/.ht_trash.json', json_encode($next, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
        cms_json([
            'ok'         => true,
            'mediaTrash' => cms_list_media_trash(),
        ]);
    }

    if ($action === 'dsgvo_anonymize') {
        $id = (int) ($input['id'] ?? 0);
        if ($id <= 0) {
            cms_json(['ok' => false, 'error' => 'Ungültige ID.'], 400);
        }
        $pdo->prepare(
            "UPDATE submissions
             SET name = '[Anonymisiert]', email = '', subject = '[DSGVO anonymisiert]', data_json = '{\"hinweis\":\"Manuell nach DSGVO anonymisiert\"}'
             WHERE id = :id"
        )->execute([':id' => $id]);
        cms_safe_log_audit(current_user(), 'dsgvo_anonymize', 'Einsendung #' . $id . ' anonymisiert');
        cms_json(['ok' => true, 'submissions' => cms_load_submissions()]);
    }

    if ($action === 'setup_totp') {
        gs_ensure_session();
        $cur = current_user();
        if (($cur['auth_provider'] ?? 'local') !== 'local') {
            cms_json(['ok' => false, 'error' => '2FA ist für lokale Accounts gedacht (Authentik regelt 2FA zentral).'], 400);
        }
        $secret = gs_totp_secret(20);
        $_SESSION['pending_totp_secret'] = $secret;
        cms_json([
            'ok'     => true,
            'secret' => $secret,
            'uri'    => gs_totp_uri((string) ($cur['email'] ?? 'admin'), $secret),
        ]);
    }

    if ($action === 'verify_enable_totp') {
        gs_ensure_session();
        $cur = current_user();
        $pending = (string) ($_SESSION['pending_totp_secret'] ?? '');
        $code = trim((string) ($input['code'] ?? ''));
        if ($pending === '' || !gs_totp_verify($pending, $code, 1)) {
            cms_json(['ok' => false, 'error' => 'Der 6-stellige Code stimmt nicht.'], 422);
        }
        $pdo->prepare('UPDATE users SET totp_secret = :sec, totp_enabled = 1 WHERE id = :id')
            ->execute([':sec' => $pending, ':id' => (int) ($cur['id'] ?? 0)]);
        unset($_SESSION['pending_totp_secret']);
        cms_safe_log_audit($cur, 'enable_totp', '2FA (Authenticator-App) aktiviert');
        cms_json(['ok' => true, 'totpEnabled' => true]);
    }

    if ($action === 'disable_totp') {
        $cur = current_user();
        $pw = (string) ($input['password'] ?? '');
        $st = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id LIMIT 1');
        $st->execute([':id' => (int) ($cur['id'] ?? 0)]);
        $hash = (string) $st->fetchColumn();
        if ($hash === '' || !password_verify($pw, $hash)) {
            cms_json(['ok' => false, 'error' => 'Passwort ist falsch.'], 403);
        }
        $pdo->prepare('UPDATE users SET totp_secret = "", totp_enabled = 0 WHERE id = :id')
            ->execute([':id' => (int) ($cur['id'] ?? 0)]);
        cms_safe_log_audit($cur, 'disable_totp', '2FA deaktiviert');
        cms_json(['ok' => true, 'totpEnabled' => false]);
    }

    if ($action === 'revoke_session') {
        $cur = current_user();
        $target = (string) ($input['id'] ?? '');
        $curSid = session_id();
        $now = date('c');
        if ($target === 'others') {
            $pdo->prepare('UPDATE user_sessions SET revoked_at = :now WHERE user_id = :uid AND session_id != :sid AND revoked_at IS NULL')
                ->execute([':now' => $now, ':uid' => (int) ($cur['id'] ?? 0), ':sid' => $curSid]);
            cms_safe_log_audit($cur, 'revoke_sessions', 'Alle anderen Geräte abgemeldet');
        } else {
            $sidId = (int) $target;
            if (is_admin()) {
                $pdo->prepare('UPDATE user_sessions SET revoked_at = :now WHERE id = :id')
                    ->execute([':now' => $now, ':id' => $sidId]);
            } else {
                $pdo->prepare('UPDATE user_sessions SET revoked_at = :now WHERE id = :id AND user_id = :uid')
                    ->execute([':now' => $now, ':id' => $sidId, ':uid' => (int) ($cur['id'] ?? 0)]);
            }
        }
        cms_json(['ok' => true, 'activeSessions' => cms_load_active_sessions($cur)]);
    }

    if ($action === 'save_media_meta') {
        $relUrl = trim((string) ($input['url'] ?? ''));
        if ($relUrl === '' || str_contains($relUrl, '..')) {
            cms_json(['ok' => false, 'error' => 'Ungültige Medien-URL.'], 400);
        }
        $meta = cms_load_media_meta();
        $author = trim((string) ($input['author'] ?? ''));
        $license = trim((string) ($input['license'] ?? ''));
        $expiresAt = trim((string) ($input['expiresAt'] ?? ''));
        $alt = trim((string) ($input['alt'] ?? ''));
        if ($author === '' && $license === '' && $expiresAt === '' && $alt === '') {
            unset($meta[$relUrl]);
        } else {
            $meta[$relUrl] = [
                'alt'       => $alt,
                'author'    => $author,
                'license'   => $license,
                'expiresAt' => $expiresAt,
                'updatedAt' => date('c'),
            ];
        }
        cms_write_json('data/media-meta.json', $meta);
        cms_json([
            'ok'        => true,
            'mediaMeta' => $meta,
        ]);
    }

    if ($action === 'move_media') {
        $relUrl = trim((string) ($input['url'] ?? ''));
        $targetFolder = trim((string) ($input['targetFolder'] ?? ''));
        $folderPaths = [
            'icons'       => '/assets/icons/',
            'backgrounds' => '/assets/images/backgrounds/',
            'projects'    => '/assets/images/projects/',
            'members'     => '/assets/images/members/',
            'journal'     => '/assets/images/journal/',
            'og'          => '/assets/images/og/',
        ];
        if ($relUrl === '' || str_contains($relUrl, '..') || str_contains($relUrl, '\\') || !isset($folderPaths[$targetFolder])) {
            cms_json(['ok' => false, 'error' => 'Ungültiger Pfad oder Zielordner.'], 400);
        }
        $allowed = false;
        foreach ($folderPaths as $prefix) {
            if (str_starts_with($relUrl, $prefix)) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed) {
            cms_json(['ok' => false, 'error' => 'Dieser Ordner darf nicht verschoben werden.'], 403);
        }
        $src = realpath($root . $relUrl);
        $assetsRoot = realpath($root . '/assets');
        if (!$src || !$assetsRoot || !str_starts_with($src, $assetsRoot . DIRECTORY_SEPARATOR) || !is_file($src)) {
            cms_json(['ok' => false, 'error' => 'Quelldatei wurde nicht gefunden.'], 404);
        }
        $destDir = $root . $folderPaths[$targetFolder];
        if (!is_dir($destDir)) {
            mkdir($destDir, 0775, true);
        }
        $base = basename($src);
        $dest = $destDir . $base;
        if (is_file($dest)) {
            $ext = pathinfo($base, PATHINFO_EXTENSION);
            $stem = pathinfo($base, PATHINFO_FILENAME);
            $dest = $destDir . $stem . '-' . substr(bin2hex(random_bytes(3)), 0, 5) . ($ext ? '.' . $ext : '');
        }
        if (!@rename($src, $dest)) {
            cms_json(['ok' => false, 'error' => 'Datei konnte nicht verschoben werden.'], 500);
        }
        $newUrl = $folderPaths[$targetFolder] . basename($dest);
        cms_safe_log_audit(current_user(), 'move_media', $relUrl . ' -> ' . $newUrl);
        cms_json([
            'ok'           => true,
            'movedTo'      => $newUrl,
            'images'       => cms_list_images(),
            'unusedImages' => cms_find_unused_images(),
        ]);
    }

    cms_json(['ok' => false, 'error' => 'Unbekannte Aktion.'], 400);
}
