<?php
/**
 * Nur für lokale Entwicklung mit `php -S` gedacht:
 *   php -S localhost:8080 tools/router.php
 *
 * Bildet dieselbe Logik inkl. Sicherheits-Sperren wie die .htaccess nach.
 */

if (PHP_SAPI !== 'cli-server') {
    http_response_code(403);
    exit('Forbidden');
}

$root = dirname(__DIR__);
$uri = rawurldecode((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH));
if (str_contains($uri, "\0") || str_contains($uri, '..')) {
    http_response_code(403);
    exit('403 Forbidden');
}
$cleanUri = rtrim($uri, '/');
$file = $root . $uri;

// Sicherheits-Sperre: Niemals Zugriff auf interne Ordner, Schlüssel, Datenbanken, Doku oder PHP in Inhaltsordnern!
if (
    preg_match('#^/(storage|includes|tools|out|src|node_modules|static|\.svelte-kit|\.git|\.vscode|gametstudios\.media)(/|$)#i', $uri) ||
    preg_match('#^/control/(hub\.php|\.ht)#i', $uri) ||
    preg_match('#^/data/(media-meta|seo-geo)\.json$#i', $uri) ||
    preg_match('#conflicted\s+copy#i', $uri) ||
    preg_match('#^/(AI_CONTEXT|ENGINE|README|SETUP|DOCUMENTATION|CHANGELOG)\.md$#i', $uri) ||
    preg_match('#^/(LICENSE|package(-lock)?\.json|composer\.(json|lock)|serve\.json|server\.js)$#i', $uri) ||
    preg_match('#(^|/)\.(?!well-known/)#', $uri) ||
    preg_match('#\.(db|sqlite|sqlite3|wal|shm|pem|key|crt|csr|py|sh|sql|env|log|lock|bak|old|backup|orig|swp|ini|phar|phtml|inc)$#i', $uri) ||
    preg_match('#^/(assets|data|de|en|storage)/.*\.(php[0-9]?|phtml|phar|cgi|pl|py|sh)(\.|$)#i', $uri)
) {
    http_response_code(403);
    exit('403 Forbidden');
}

// Existierende Datei (css/js/php/bilder/…) direkt ausliefern bzw. ausführen lassen.
if ($uri !== '/' && file_exists($file) && !is_dir($file)) {
    return false;
}

// Dynamisches /robots.txt über die WARP Engine (SEO & GEO)
if (strtolower($uri) === '/robots.txt') {
    require_once $root . '/includes/engine.php';
    gs_send_robots_txt();
}

// Saubere URL ohne .html -> passende .html-Datei ausliefern (z.B. /de/projekte -> de/projekte.html)
if ($cleanUri !== '' && file_exists($root . $cleanUri . '.html')) {
    readfile($root . $cleanUri . '.html');
    return true;
}

// Verzeichnis -> index.html oder index.php (wie DirectoryIndex index.html index.php)
if (is_dir($file)) {
    $index = rtrim($file, '/') . '/index.html';
    if (file_exists($index)) {
        readfile($index);
        return true;
    }
    $indexPhp = rtrim($file, '/') . '/index.php';
    if (file_exists($indexPhp)) {
        require $indexPhp;
        return true;
    }
}

// WARP Engine 404-Handler (umgeht Standard-404 des eingebauten PHP-Servers)
require_once $root . '/includes/engine.php';
gs_send_404($uri);
