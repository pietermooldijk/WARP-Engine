<?php
/**
 * Gamet Studios CMSS — Google Gemini 2.5 Flash Auto-SEO & GEO Engine
 *
 * Generiert aus realen Seiten-, Projekt- und Journal-Inhalten automatisch:
 * - SEO Meta-Title, Meta-Description, OpenGraph-Tags & Keywords
 * - GEO-Zusammenfassung, Fakten-Liste & FAQ-Paare (Schema.org JSON-LD + /llms.txt)
 *
 * Arbeitet mit striktem JSON-Schema (`responseSchema`), niedrigem Temperature-Wert (0.2)
 * und Content-Hash-Caching, damit beim Speichern nur geänderte Inhalte angefragt werden.
 */

declare(strict_types=1);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/engine.php';

define('GS_GEMINI_MODELS', [
    'gemini-flash-latest',
    'gemini-2.5-flash',
    'gemini-2.5-flash-lite',
    'gemini-3.5-flash',
    'gemini-3.8-flash',
    'gemini-3.5-flash-lite',
]);

/**
 * Ermittelt automatisch funktionierende Gemini-Flash-Modelle für den hinterlegten API-Key
 * (12h gecacht in SQLite app_cache) und stellt das zuletzt erfolgreiche Modell nach vorn.
 */
function gs_gemini_resolve_models(string $apiKey): array
{
    $models = [];
    $preferred = function_exists('gs_cache_get') ? gs_cache_get('gemini_preferred_model', '') : '';
    if (is_string($preferred) && $preferred !== '') {
        $models[] = $preferred;
    }

    $discovered = function_exists('gs_cache_get') ? gs_cache_get('gemini_live_models', null) : null;
    if (!is_array($discovered)) {
        $discovered = [];
        $res = gs_http('GET', 'https://generativelanguage.googleapis.com/v1beta/models?key=' . rawurlencode($apiKey), [
            'timeout'        => 6,
            'connectTimeout' => 4,
        ]);
        if (!empty($res['ok']) && is_array($res['json']['models'] ?? null)) {
            $flash = [];
            foreach ($res['json']['models'] as $m) {
                $name = (string) ($m['name'] ?? '');
                $methods = is_array($m['supportedGenerationMethods'] ?? null) ? $m['supportedGenerationMethods'] : [];
                if (!str_starts_with($name, 'models/') || !in_array('generateContent', $methods, true)) {
                    continue;
                }
                $id = substr($name, 7);
                // Nur schnelle, günstige Flash-Modelle für Text/Multimodal (keine Audio/TTS/Image-only/Embedding)
                if (
                    str_contains($id, 'flash') &&
                    !preg_match('/(tts|audio|image|live|thinking|robotics|computer-use|exp|001|002)$/i', $id)
                ) {
                    $flash[] = $id;
                }
            }
            // Neueste Flash-Modelle (höhere Versionsnummer) bevorzugen, Lite als schnellen Fallback dahinter
            usort($flash, static function (string $a, string $b): int {
                $aLite = str_contains($a, 'lite') ? 1 : 0;
                $bLite = str_contains($b, 'lite') ? 1 : 0;
                if ($aLite !== $bLite) {
                    return $aLite <=> $bLite;
                }
                return strnatcasecmp($b, $a);
            });
            $discovered = array_slice(array_values(array_unique($flash)), 0, 5);
        }
        if (function_exists('gs_cache_set')) {
            gs_cache_set('gemini_live_models', $discovered, $discovered !== [] ? 43200 : 900);
        }
    }

    foreach ($discovered as $d) {
        if (is_string($d) && $d !== '' && !in_array($d, $models, true)) {
            $models[] = $d;
        }
    }
    foreach (GS_GEMINI_MODELS as $fallback) {
        if (!in_array($fallback, $models, true)) {
            $models[] = $fallback;
        }
    }
    return array_slice($models, 0, 6);
}

/**
 * Parst JSON aus Gemini-Antworten robust (entfernt ggf. ```json-Codeblöcke).
 */
function gs_gemini_decode_json(string $rawText): ?array
{
    $clean = trim($rawText);
    if ($clean === '') {
        return null;
    }
    if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/si', $clean, $m)) {
        $clean = trim($m[1]);
    }
    $decoded = json_decode($clean, true);
    if (is_array($decoded)) {
        return $decoded;
    }
    $start = strpos($clean, '{');
    $end = strrpos($clean, '}');
    if ($start !== false && $end !== false && $end > $start) {
        $decoded = json_decode(substr($clean, $start, $end - $start + 1), true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }
    return null;
}

/**
 * Ruft Google Gemini 2.5 Flash mit striktem JSON-Schema für SEO + GEO auf.
 */
function gs_gemini_generate_seo_geo(string $kind, string $title, string $contentText, string $lang = 'de', string $brandName = 'Gamet Studios', ?string &$errorOut = null): ?array
{
    $errorOut = null;
    $apiKey = trim(get_setting('gemini_api_key', ''));
    $contentText = trim(preg_replace('/\s+/', ' ', strip_tags($contentText)) ?? '');
    if ($apiKey === '' || $contentText === '') {
        return null;
    }

    $contentSlice = mb_substr($contentText, 0, 6000);
    $langLabel = ($lang === 'en') ? 'Englisch (en)' : 'Deutsch (de)';

    $systemPrompt = <<<PROMPT
Du bist eine präzise SEO- und GEO-Analyse-Engine (Generative Engine Optimization für Google, ChatGPT, Perplexity und AI Overviews).
Regeln (STRENG EINHALTEN):
1. Nutze AUSSCHLIESSLICH Fakten, Begriffe und Aussagen aus dem gelieferten Inhalt und dem Markennamen.
2. Erfinde NIEMALS Preise, Zahlen, Kunden, Auszeichnungen, Standorte oder Features, die nicht im Text stehen.
3. Schreibe konsequent in der Sprache: {$langLabel}.
4. Halte alle Längen strikt ein:
   - seo_title: max. 60 Zeichen (inkl. Markenname am Ende mit " — {$brandName}", falls sinnvoll).
   - meta_description: 120–160 Zeichen, konkret und ohne leere Marketing-Floskeln.
   - og_title: max. 65 Zeichen.
   - og_description: max. 160 Zeichen.
   - keywords: 5 bis 8 präzise Suchbegriffe aus dem Inhalt.
   - geo_summary: 2–3 sachliche, direkt zitierfähige Sätze über Thema, Nutzen und Fakten.
   - geo_facts: 3 bis 5 kurze, faktenbasierte Stichpunkte (nur belegte Fakten aus dem Text).
   - geo_faq: 2 bis 3 präzise Frage-Antwort-Paare, die reale Nutzer/KIs stellen würden (Antwort max. 2 Sätze).
PROMPT;

    $userPrompt = "Typ: {$kind}\nMarke: {$brandName}\nTitel: {$title}\n\nInhalt:\n{$contentSlice}";

    $payload = [
        'systemInstruction' => [
            'parts' => [['text' => $systemPrompt]],
        ],
        'contents' => [
            [
                'role'  => 'user',
                'parts' => [['text' => $userPrompt]],
            ],
        ],
        'generationConfig' => [
            'temperature'      => 0.2,
            'responseMimeType' => 'application/json',
            'responseSchema'   => [
                'type'       => 'OBJECT',
                'properties' => [
                    'seo_title'        => ['type' => 'STRING'],
                    'meta_description' => ['type' => 'STRING'],
                    'og_title'         => ['type' => 'STRING'],
                    'og_description'   => ['type' => 'STRING'],
                    'keywords'         => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                    'geo_summary'      => ['type' => 'STRING'],
                    'geo_facts'        => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                    'geo_faq'          => [
                        'type'  => 'ARRAY',
                        'items' => [
                            'type'       => 'OBJECT',
                            'properties' => [
                                'q' => ['type' => 'STRING'],
                                'a' => ['type' => 'STRING'],
                            ],
                            'required' => ['q', 'a'],
                        ],
                    ],
                ],
                'required' => ['seo_title', 'meta_description', 'og_title', 'og_description', 'keywords', 'geo_summary', 'geo_facts', 'geo_faq'],
            ],
        ],
    ];

    $parsed = null;
    $usedModel = '';
    $lastErr = 'Unbekannter Gemini-API-Fehler';

    foreach (gs_gemini_resolve_models($apiKey) as $model) {
        $endpoint = 'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent?key=' . rawurlencode($apiKey);
        $res = null;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $res = gs_http('POST', $endpoint, [
                'json'           => $payload,
                'timeout'        => 18,
                'connectTimeout' => 6,
            ]);
            $code = (int) ($res['status'] ?? 0);
            if (!empty($res['ok']) || !in_array($code, [0, 429, 500, 502, 503, 504], true)) {
                break;
            }
            usleep(350000);
        }
        if (empty($res['ok']) || !is_array($res['json'])) {
            $apiErr = (string) ($res['json']['error']['message'] ?? $res['error'] ?? ('HTTP ' . ($res['status'] ?? 0)));
            $lastErr = $model . ': ' . (trim($apiErr) ?: 'HTTP-Fehler');
            continue;
        }
        $rawText = (string) ($res['json']['candidates'][0]['content']['parts'][0]['text'] ?? '');
        $candidate = gs_gemini_decode_json($rawText);
        if (is_array($candidate) && !empty($candidate['seo_title']) && !empty($candidate['meta_description'])) {
            $parsed = $candidate;
            $usedModel = $model;
            if (function_exists('gs_cache_set')) {
                gs_cache_set('gemini_preferred_model', $model, 21600);
            }
            break;
        }
        $lastErr = $model . ': Unvollständiges SEO/GEO-JSON.';
    }

    if (!$parsed) {
        $errorOut = $lastErr;
        return null;
    }

    return [
        'seo_title'        => mb_substr(trim((string) $parsed['seo_title']), 0, 70),
        'meta_description' => mb_substr(trim((string) $parsed['meta_description']), 0, 175),
        'og_title'         => mb_substr(trim((string) ($parsed['og_title'] ?? $parsed['seo_title'])), 0, 70),
        'og_description'   => mb_substr(trim((string) ($parsed['og_description'] ?? $parsed['meta_description'])), 0, 175),
        'keywords'         => array_slice(array_values(array_filter(array_map('strval', (array) ($parsed['keywords'] ?? [])))), 0, 8),
        'geo_summary'      => trim((string) ($parsed['geo_summary'] ?? '')),
        'geo_facts'        => array_slice(array_values(array_filter(array_map('strval', (array) ($parsed['geo_facts'] ?? [])))), 0, 6),
        'geo_faq'          => array_slice(array_values(array_filter((array) ($parsed['geo_faq'] ?? []), fn($x) => is_array($x) && !empty($x['q']) && !empty($x['a']))), 0, 4),
        'generatedAt'      => date('c'),
        'model'            => $usedModel,
    ];
}

/**
 * Extrahiert lesbaren Volltext aus beliebigen JSON-Strukturen (Seiten, Projekte).
 */
function gs_extract_plain_text(mixed $node): string
{
    if (is_string($node)) {
        return trim(strip_tags($node));
    }
    if (!is_array($node)) {
        return '';
    }
    $parts = [];
    foreach ($node as $k => $v) {
        if (in_array((string) $k, ['id', 'component', 'transition', 'bgImage', 'bgVideo', 'image', 'href', 'src', 'slug', 'contentHash', 'generatedAt', 'model'], true)) {
            continue;
        }
        $t = gs_extract_plain_text($v);
        if ($t !== '') {
            $parts[] = $t;
        }
    }
    return implode(' ', $parts);
}

/**
 * Reichert Projekte, Journal-Posts und Seiten per Gemini 2.5 Flash an (nur bei geändertem Content-Hash).
 */
function gs_gemini_enrich_workspace(string $root, array $site, array $layout, array $pagesDe, array $pagesEn, array &$projectsDe, array &$projectsEn, array $journalPosts): array
{
    $apiKey = trim(get_setting('gemini_api_key', ''));
    $brandName = (string) ($site['brand']['name'] ?? 'Gamet Studios');
    $seoGeoPath = $root . '/data/seo-geo.json';
    $store = is_file($seoGeoPath) ? (json_decode((string) file_get_contents($seoGeoPath), true) ?: []) : [];
    if (!is_array($store)) {
        $store = [];
    }

    $stats = ['enabled' => ($apiKey !== ''), 'generated' => 0, 'cached' => 0, 'errors' => [], 'items' => []];
    if ($apiKey === '') {
        return $stats;
    }

    $maxCallsPerSave = 6; // Verhindert Timeouts beim gleichzeitigen Erst-Speichern vieler Einträge

    $processEntry = function (string $storeKey, string $kind, string $title, string $text, string $lang) use (&$store, &$stats, $brandName, $maxCallsPerSave): ?array {
        $hash = hash('sha256', $kind . '|' . $lang . '|' . $title . '|' . $text);
        if (!empty($store[$storeKey]['contentHash']) && $store[$storeKey]['contentHash'] === $hash) {
            $stats['cached']++;
            $stats['items'][] = [
                'key'              => $storeKey,
                'title'            => $title,
                'status'           => 'cached',
                'seo_title'        => $store[$storeKey]['seo_title'] ?? '',
                'meta_description' => $store[$storeKey]['meta_description'] ?? '',
                'geo_summary'      => $store[$storeKey]['geo_summary'] ?? '',
            ];
            return $store[$storeKey];
        }
        if ($stats['generated'] >= $maxCallsPerSave) {
            return $store[$storeKey] ?? null;
        }
        $err = null;
        $gen = gs_gemini_generate_seo_geo($kind, $title, $text, $lang, $brandName, $err);
        if ($gen) {
            $gen['contentHash'] = $hash;
            $store[$storeKey] = $gen;
            $stats['generated']++;
            $stats['items'][] = [
                'key'              => $storeKey,
                'title'            => $title,
                'status'           => 'generated',
                'seo_title'        => $gen['seo_title'],
                'meta_description' => $gen['meta_description'],
                'geo_summary'      => $gen['geo_summary'],
            ];
            return $gen;
        }
        if ($err) {
            $stats['errors'][] = $storeKey . ': ' . $err;
        }
        return $store[$storeKey] ?? null;
    };

    // 1) Projekte (DE + EN) — höchste Priorität
    foreach (['de' => &$projectsDe, 'en' => &$projectsEn] as $lang => &$projWrap) {
        if (empty($projWrap['items']) || !is_array($projWrap['items'])) {
            continue;
        }
        foreach ($projWrap['items'] as &$item) {
            if (!is_array($item) || empty($item['slug'])) {
                continue;
            }
            $slug = (string) $item['slug'];
            $title = (string) ($item['title'] ?? $slug);
            $text = gs_extract_plain_text($item);
            $res = $processEntry('project:' . $lang . ':' . $slug, 'Projekt', $title, $text, $lang);
            if ($res) {
                $item['seo'] = [
                    'title'       => $res['seo_title'],
                    'description' => $res['meta_description'],
                    'keywords'    => $res['keywords'],
                ];
                $item['geo'] = [
                    'summary' => $res['geo_summary'],
                    'facts'   => $res['geo_facts'],
                    'faq'     => $res['geo_faq'],
                ];
            }
        }
        unset($item);
    }
    unset($projWrap);

    // 2) Journal-Blogposts — höchste Priorität
    foreach ($journalPosts as $post) {
        if (!is_array($post) || empty($post['slug'])) {
            continue;
        }
        $slug = (string) $post['slug'];
        $lang = (($post['lang'] ?? 'de') === 'en') ? 'en' : 'de';
        $title = (string) ($post['title'] ?? $slug);
        $text = trim(((string) ($post['excerpt'] ?? '')) . "\n\n" . ((string) ($post['body'] ?? '')));
        $processEntry('journal:' . $lang . ':' . $slug, 'Blogpost / Journal-Artikel', $title, $text, $lang);
    }

    // 3) Statische Seiten aus layout.json + pages.json
    foreach (($layout['pages'] ?? []) as $pageKey => $pageCfg) {
        if (!is_array($pageCfg)) {
            continue;
        }
        $label = (string) ($pageCfg['label'] ?? $pageKey);
        foreach (['de' => $pagesDe, 'en' => $pagesEn] as $lang => $pagesData) {
            $path = (string) ($lang === 'en' ? ($pageCfg['pathEn'] ?? '') : ($pageCfg['pathDe'] ?? ''));
            if ($path === '') {
                continue;
            }
            $pageContent = $pagesData[$pageKey] ?? [];
            $text = gs_extract_plain_text($pageContent);
            if ($text === '') {
                continue;
            }
            $processEntry('page:' . $lang . ':' . $pageKey, 'Webseite', $label, $text, $lang);
        }
    }

    file_put_contents($seoGeoPath, json_encode($store, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    return $stats;
}

/**
 * Generiert /llms.txt (kompakter Index) UND /llms-full.txt (vollständiger Wissensdump)
 * im Webroot für KI-Suchmaschinen (GEO: ChatGPT Search, Perplexity, Claude, Gemini).
 */
function gs_generate_llms_txt(string $root, array $site, array $layout, array $projectsDe, array $journalPosts): bool
{
    $brand = (string) ($site['brand']['name'] ?? 'Gamet Studios');
    $taglineDe = (string) ($site['brand']['tagline']['de'] ?? '');
    $taglineEn = (string) ($site['brand']['tagline']['en'] ?? '');
    $baseUrl = rtrim(get_setting('site_url', defined('SITE_URL') ? SITE_URL : ''), '/');
    $seoGeoPath = $root . '/data/seo-geo.json';
    $store = is_file($seoGeoPath) ? (json_decode((string) @file_get_contents($seoGeoPath), true) ?: []) : [];
    $membersDe = is_file($root . '/data/de/members.json')
        ? (json_decode((string) @file_get_contents($root . '/data/de/members.json'), true) ?: [])
        : [];
    $email = trim((string) ($site['contact']['email'] ?? ''));

    // --- 1) /llms.txt (strukturierter GEO-Index) ---
    $lines = [
        '# ' . $brand,
        '',
        '> ' . ($taglineDe !== '' ? $taglineDe : 'Offizielle Webseite von ' . $brand),
    ];
    if ($taglineEn !== '') {
        $lines[] = '> ' . $taglineEn;
    }
    if ($baseUrl !== '') {
        $lines[] = '';
        $lines[] = '- Vollständiger Kontext: ' . $baseUrl . '/llms-full.txt';
        $lines[] = '- Sitemap: ' . $baseUrl . '/sitemap.xml';
    }
    if ($email !== '') {
        $lines[] = '- Kontakt: ' . $email;
    }

    $lines[] = '';
    $lines[] = '## Seiten';
    foreach (($layout['pages'] ?? []) as $key => $cfg) {
        $p = (string) ($cfg['pathDe'] ?? '');
        if ($p === '') {
            continue;
        }
        $url = ($baseUrl !== '' ? $baseUrl : '') . $p;
        $g = $store['page:de:' . $key]['geo_summary'] ?? '';
        $lines[] = '- [' . ($cfg['label'] ?? $key) . '](' . $url . ')' . ($g !== '' ? ': ' . $g : '');
    }

    $lines[] = '';
    $lines[] = '## Projekte';
    foreach (($projectsDe['items'] ?? []) as $proj) {
        if (!is_array($proj) || empty($proj['slug'])) {
            continue;
        }
        $slug = (string) $proj['slug'];
        $url = ($baseUrl !== '' ? $baseUrl : '') . '/de/projekte/' . $slug;
        $g = $store['project:de:' . $slug]['geo_summary'] ?? ($proj['tagline'] ?? '');
        $lines[] = '- [' . ($proj['title'] ?? $slug) . '](' . $url . ')' . ($g !== '' ? ': ' . $g : '');
    }

    if (!empty($membersDe['items']) && is_array($membersDe['items'])) {
        $lines[] = '';
        $lines[] = '## Mitglieder & Team';
        foreach ($membersDe['items'] as $mem) {
            if (!is_array($mem) || empty($mem['slug'])) {
                continue;
            }
            $slug = (string) $mem['slug'];
            $url = ($baseUrl !== '' ? $baseUrl : '') . '/de/mitglieder/' . $slug;
            $role = trim((string) ($mem['role'] ?? ''));
            $lines[] = '- [' . ($mem['name'] ?? $slug) . '](' . $url . ')' . ($role !== '' ? ': ' . $role : '');
        }
    }

    $lines[] = '';
    $lines[] = '## Journal';
    foreach ($journalPosts as $post) {
        if (!is_array($post) || empty($post['slug'])) {
            continue;
        }
        $slug = (string) $post['slug'];
        $lang = (($post['lang'] ?? 'de') === 'en') ? 'en' : 'de';
        $url = ($baseUrl !== '' ? $baseUrl : '') . '/' . $lang . '/journal/' . $slug;
        $g = $store['journal:' . $lang . ':' . $slug]['geo_summary'] ?? ($post['excerpt'] ?? '');
        $lines[] = '- [' . ($post['title'] ?? $slug) . '](' . $url . ')' . ($g !== '' ? ': ' . $g : '');
    }

    if (!empty($site['footer']['social']) && is_array($site['footer']['social'])) {
        $lines[] = '';
        $lines[] = '## Offizielle Kanäle';
        foreach ($site['footer']['social'] as $soc) {
            $href = trim((string) ($soc['href'] ?? ''));
            $lbl = trim((string) ($soc['label'] ?? $soc['platform'] ?? ''));
            if ($href !== '' && $lbl !== '') {
                $lines[] = '- ' . $lbl . ': ' . $href;
            }
        }
    }

    $okIndex = @file_put_contents($root . '/llms.txt', implode("\n", $lines) . "\n", LOCK_EX) !== false;

    // --- 2) /llms-full.txt (vollständiger sauberer Markdown-Kontext für LLMs) ---
    $full = [
        '# ' . $brand . ' — Vollständiger Wissenskontext (GEO)',
        '',
        '> ' . ($taglineDe !== '' ? $taglineDe : 'Offizielle Webseite von ' . $brand),
    ];
    if ($taglineEn !== '') {
        $full[] = '> ' . $taglineEn;
    }
    $full[] = '';
    $full[] = 'Stand: ' . date('Y-m-d') . ($baseUrl !== '' ? ' · URL: ' . $baseUrl : '') . ($email !== '' ? ' · Kontakt: ' . $email : '');

    // Projekte mit Volltext
    if (!empty($projectsDe['items']) && is_array($projectsDe['items'])) {
        $full[] = '';
        $full[] = '---';
        $full[] = '## Projekte im Detail';
        foreach ($projectsDe['items'] as $proj) {
            if (!is_array($proj) || empty($proj['slug'])) {
                continue;
            }
            $slug = (string) $proj['slug'];
            $url = ($baseUrl !== '' ? $baseUrl : '') . '/de/projekte/' . $slug;
            $full[] = '';
            $full[] = '### ' . ($proj['title'] ?? $slug);
            $full[] = 'URL: ' . $url;
            if (!empty($proj['status'])) {
                $full[] = 'Status: ' . (string) $proj['status'];
            }
            if (!empty($proj['tagline'])) {
                $full[] = '';
                $full[] = (string) $proj['tagline'];
            }
            $body = gs_extract_plain_text($proj['description'] ?? ($proj['body'] ?? ($proj['story'] ?? '')));
            if ($body !== '') {
                $full[] = '';
                $full[] = mb_substr($body, 0, 2000);
            }
        }
    }

    // Mitglieder mit Bio
    if (!empty($membersDe['items']) && is_array($membersDe['items'])) {
        $full[] = '';
        $full[] = '---';
        $full[] = '## Mitglieder & Team';
        foreach ($membersDe['items'] as $mem) {
            if (!is_array($mem) || empty($mem['slug'])) {
                continue;
            }
            $full[] = '';
            $full[] = '### ' . ($mem['name'] ?? $mem['slug']) . (!empty($mem['role']) ? ' — ' . $mem['role'] : '');
            $bio = gs_extract_plain_text($mem['bio'] ?? ($mem['description'] ?? ''));
            if ($bio !== '') {
                $full[] = mb_substr($bio, 0, 1200);
            }
        }
    }

    // Journal-Artikel im Volltext
    if ($journalPosts !== []) {
        $full[] = '';
        $full[] = '---';
        $full[] = '## Journal-Beiträge (Volltext)';
        foreach (array_slice($journalPosts, 0, 30) as $post) {
            if (!is_array($post) || empty($post['slug'])) {
                continue;
            }
            $slug = (string) $post['slug'];
            $lang = (($post['lang'] ?? 'de') === 'en') ? 'en' : 'de';
            $mdPath = $root . '/data/journal/' . $lang . '/' . $slug . '.md';
            $url = ($baseUrl !== '' ? $baseUrl : '') . '/' . $lang . '/journal/' . $slug;
            $full[] = '';
            $full[] = '### ' . ($post['title'] ?? $slug) . ' (' . strtoupper($lang) . ')';
            $full[] = 'URL: ' . $url . (!empty($post['date']) ? ' · Datum: ' . $post['date'] : '');
            if (is_file($mdPath)) {
                $rawMd = (string) @file_get_contents($mdPath);
                $bodyMd = preg_replace('/\A---\r?\n.*?\r?\n---\r?\n/s', '', $rawMd);
                $full[] = '';
                $full[] = mb_substr(trim((string) $bodyMd), 0, 3500);
            } elseif (!empty($post['excerpt'])) {
                $full[] = '';
                $full[] = (string) $post['excerpt'];
            }
        }
    }

    // Gesammelte FAQs aus seo-geo.json
    $faqs = [];
    foreach ($store as $entry) {
        if (!empty($entry['faq']) && is_array($entry['faq'])) {
            foreach ($entry['faq'] as $f) {
                if (!empty($f['q']) && !empty($f['a'])) {
                    $faqs[] = $f;
                }
            }
        }
    }
    if ($faqs !== []) {
        $full[] = '';
        $full[] = '---';
        $full[] = '## Häufige Fragen (FAQ)';
        foreach (array_slice($faqs, 0, 25) as $f) {
            $full[] = '';
            $full[] = '**' . trim((string) $f['q']) . '**';
            $full[] = trim((string) $f['a']);
        }
    }

    @file_put_contents($root . '/llms-full.txt', implode("\n", $full) . "\n", LOCK_EX);
    return $okIndex;
}

/**
 * Generiert eine vollständige, mehrsprachige sitemap.xml (inkl. hreflang,
 * aller Seiten, Projekte, Mitglieder und Journal-Beiträge).
 */
function gs_generate_sitemap_xml(string $root): bool
{
    $baseUrl = rtrim(get_setting('site_url', defined('SITE_URL') ? SITE_URL : ''), '/');
    if ($baseUrl === '' || !str_starts_with($baseUrl, 'http')) {
        return false;
    }

    $today = date('Y-m-d');
    $entries = []; // each: ['loc' => ..., 'lastmod' => ..., 'priority' => ..., 'alternates' => ['de' => ..., 'en' => ...]]

    $addPair = static function (string $pathDe, string $pathEn, string $lastmod, string $priority) use (&$entries, $baseUrl): void {
        $locDe = $baseUrl . $pathDe;
        $locEn = $baseUrl . $pathEn;
        $alts = ['de' => $locDe, 'en' => $locEn, 'x-default' => $locDe];
        $entries[$locDe] = ['loc' => $locDe, 'lastmod' => $lastmod, 'priority' => $priority, 'alternates' => $alts];
        if ($locEn !== $locDe) {
            $entries[$locEn] = ['loc' => $locEn, 'lastmod' => $lastmod, 'priority' => $priority, 'alternates' => $alts];
        }
    };

    // 1) Statische Seiten aus data/layout.json
    $layout = is_file($root . '/data/layout.json') ? (json_decode((string) @file_get_contents($root . '/data/layout.json'), true) ?: []) : [];
    foreach (($layout['pages'] ?? []) as $key => $cfg) {
        $pDe = (string) ($cfg['pathDe'] ?? '');
        $pEn = (string) ($cfg['pathEn'] ?? $pDe);
        if ($pDe === '') {
            continue;
        }
        $prio = ($key === 'home') ? '1.0' : '0.8';
        $addPair($pDe, $pEn, $today, $prio);
    }

    // 2) Projekte aus data/de/projects.json
    $projDe = is_file($root . '/data/de/projects.json') ? (json_decode((string) @file_get_contents($root . '/data/de/projects.json'), true) ?: []) : [];
    foreach (($projDe['items'] ?? []) as $proj) {
        if (!is_array($proj) || empty($proj['slug'])) {
            continue;
        }
        $slug = rawurlencode((string) $proj['slug']);
        $addPair('/de/projekte/' . $slug, '/en/projects/' . $slug, $today, '0.7');
    }

    // 3) Mitglieder aus data/de/members.json
    $memDe = is_file($root . '/data/de/members.json') ? (json_decode((string) @file_get_contents($root . '/data/de/members.json'), true) ?: []) : [];
    foreach (($memDe['items'] ?? []) as $mem) {
        if (!is_array($mem) || empty($mem['slug'])) {
            continue;
        }
        $slug = rawurlencode((string) $mem['slug']);
        $addPair('/de/mitglieder/' . $slug, '/en/members/' . $slug, $today, '0.6');
    }

    // 4) Journal-Beiträge (de & en)
    $journalSlugs = [];
    foreach (['de', 'en'] as $lang) {
        $idxFile = $root . '/data/journal/' . $lang . '/index.json';
        if (!is_file($idxFile)) {
            continue;
        }
        $idx = json_decode((string) @file_get_contents($idxFile), true);
        if (!is_array($idx)) {
            continue;
        }
        foreach ($idx as $slug) {
            if (!is_string($slug) || $slug === '') {
                continue;
            }
            $md = $root . '/data/journal/' . $lang . '/' . $slug . '.md';
            $date = $today;
            if (is_file($md)) {
                $raw = (string) @file_get_contents($md);
                if (preg_match('/^draft\s*:\s*true\b/mi', $raw)) {
                    continue;
                }
                if (preg_match('/^date\s*:\s*(\d{4}-\d{2}-\d{2})/mi', $raw, $dm)) {
                    $date = $dm[1];
                }
            }
            $journalSlugs[$slug][$lang] = $date;
        }
    }
    foreach ($journalSlugs as $slug => $langs) {
        $enc = rawurlencode($slug);
        $d = $langs['de'] ?? ($langs['en'] ?? $today);
        if (isset($langs['de'], $langs['en'])) {
            $addPair('/de/journal/' . $enc, '/en/journal/' . $enc, $d, '0.7');
        } else {
            $onlyLang = isset($langs['de']) ? 'de' : 'en';
            $loc = $baseUrl . '/' . $onlyLang . '/journal/' . $enc;
            $entries[$loc] = ['loc' => $loc, 'lastmod' => $d, 'priority' => '0.7', 'alternates' => []];
        }
    }

    if ($entries === []) {
        return false;
    }

    $e = static fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $xml = [
        '<?xml version="1.0" encoding="UTF-8"?>',
        '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">',
    ];
    foreach ($entries as $item) {
        $xml[] = '  <url>';
        $xml[] = '    <loc>' . $e($item['loc']) . '</loc>';
        $xml[] = '    <lastmod>' . $e($item['lastmod']) . '</lastmod>';
        $xml[] = '    <priority>' . $e($item['priority']) . '</priority>';
        foreach ($item['alternates'] as $hl => $href) {
            $xml[] = '    <xhtml:link rel="alternate" hreflang="' . $e($hl) . '" href="' . $e($href) . '" />';
        }
        $xml[] = '  </url>';
    }
    $xml[] = '</urlset>';

    return @file_put_contents($root . '/sitemap.xml', implode("\n", $xml) . "\n", LOCK_EX) !== false;
}

function gs_gemini_json_call(array $payload, int $timeout = 20): ?array
{
    $apiKey = trim(get_setting('gemini_api_key', ''));
    if ($apiKey === '') {
        return null;
    }
    $lastErr = '';
    foreach (gs_gemini_resolve_models($apiKey) as $model) {
        $endpoint = 'https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent?key=' . rawurlencode($apiKey);
        $res = null;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $res = gs_http('POST', $endpoint, [
                'json'           => $payload,
                'timeout'        => max(8, $timeout),
                'connectTimeout' => 6,
            ]);
            $code = (int) ($res['status'] ?? 0);
            if (!empty($res['ok']) || !in_array($code, [0, 429, 500, 502, 503, 504], true)) {
                break;
            }
            usleep(350000);
        }
        if (empty($res['ok']) || !is_array($res['json'])) {
            $lastErr = $model . ': ' . ($res['json']['error']['message'] ?? $res['error'] ?? ('HTTP ' . ($res['status'] ?? 0)));
            continue;
        }
        $rawText = (string) ($res['json']['candidates'][0]['content']['parts'][0]['text'] ?? '');
        $parsed = gs_gemini_decode_json($rawText);
        if (is_array($parsed)) {
            if (function_exists('gs_cache_set')) {
                gs_cache_set('gemini_preferred_model', $model, 21600);
            }
            return $parsed;
        }
        $lastErr = $model . ': Ungültiges JSON von Gemini';
    }
    if ($lastErr !== '' && function_exists('gs_log_error')) {
        gs_log_error('gemini', $lastErr);
    }
    return null;
}

/**
 * 1. Stiller Alt-Text-Generator für hochgeladene Bilder (Multimodal).
 */
function gs_gemini_image_alt(string $absFilePath, string $lang = 'de'): ?string
{
    if (!is_file($absFilePath) || filesize($absFilePath) > 4 * 1024 * 1024) {
        return null;
    }
    $ext = strtolower(pathinfo($absFilePath, PATHINFO_EXTENSION));
    $mimeMap = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    if (!isset($mimeMap[$ext])) {
        return null;
    }
    $bytes = @file_get_contents($absFilePath);
    if (!is_string($bytes) || $bytes === '') {
        return null;
    }
    $langPrompt = $lang === 'en' ? 'Englisch' : 'Deutsch';
    $parsed = gs_gemini_json_call([
        'contents' => [[
            'role'  => 'user',
            'parts' => [
                ['text' => "Erstelle einen sachlichen, barrierefreien Alt-Text auf {$langPrompt} (max. 120 Zeichen, ohne 'Ein Bild von...' davor). Antworte als JSON {\"alt\":\"...\"}."],
                ['inlineData' => ['mimeType' => $mimeMap[$ext], 'data' => base64_encode($bytes)]],
            ],
        ]],
        'generationConfig' => [
            'temperature'      => 0.2,
            'responseMimeType' => 'application/json',
            'responseSchema'   => [
                'type'       => 'OBJECT',
                'properties' => ['alt' => ['type' => 'STRING']],
                'required'   => ['alt'],
            ],
        ],
    ], 12);
    $alt = trim((string) ($parsed['alt'] ?? ''));
    return $alt !== '' ? mb_substr($alt, 0, 140) : null;
}

/**
 * 2. Excerpt & Kategorie für Journal-Posts (nur wenn leer gelassen).
 */
function gs_gemini_journal_fill(string $title, string $content, string $lang = 'de'): ?array
{
    $plain = trim(preg_replace('/\s+/', ' ', strip_tags($content)) ?? '');
    if ($plain === '') {
        return null;
    }
    $langLabel = $lang === 'en' ? 'Englisch' : 'Deutsch';
    $parsed = gs_gemini_json_call([
        'contents' => [[
            'role'  => 'user',
            'parts' => [['text' => "Fasse diesen eigenen Artikel sachlich auf {$langLabel} in 1–2 Sätzen als Teaser (excerpt, max. 180 Zeichen) zusammen und wähle 1 kurzes Thema als category (1–2 Wörter, z.B. Design, Produktion, Essay). Nichts erfinden.\n\nTitel: {$title}\nInhalt:\n" . mb_substr($plain, 0, 4000)]],
        ]],
        'generationConfig' => [
            'temperature'      => 0.2,
            'responseMimeType' => 'application/json',
            'responseSchema'   => [
                'type'       => 'OBJECT',
                'properties' => [
                    'excerpt'  => ['type' => 'STRING'],
                    'category' => ['type' => 'STRING'],
                ],
                'required' => ['excerpt', 'category'],
            ],
        ],
    ], 10);
    if (!$parsed || empty($parsed['excerpt'])) {
        return null;
    }
    return [
        'excerpt'  => mb_substr(trim((string) $parsed['excerpt']), 0, 200),
        'category' => mb_substr(trim((string) ($parsed['category'] ?? 'Essay')), 0, 40),
    ];
}

/**
 * 3. Vollständige EN-Übersetzung für Projekte (title, tagline, tags, status, role, body, summary).
 */
function gs_gemini_translate_project(array $projDe): ?array
{
    $title = trim((string) ($projDe['title'] ?? ''));
    $tagline = trim((string) ($projDe['tagline'] ?? ''));
    $summary = trim((string) ($projDe['summary'] ?? ''));
    $status = trim((string) ($projDe['status'] ?? ''));
    $role = trim((string) ($projDe['role'] ?? ''));
    $tags = is_array($projDe['tags'] ?? null)
        ? array_values(array_filter(array_map(static fn ($t): string => trim((string) $t), $projDe['tags'])))
        : [];
    $body = is_array($projDe['body'] ?? null)
        ? array_values(array_filter(array_map(static fn ($p): string => trim((string) $p), $projDe['body'])))
        : [];

    if ($title === '' && $tagline === '' && $summary === '' && $body === []) {
        return null;
    }

    $sourceJson = json_encode([
        'title'   => $title,
        'tagline' => $tagline,
        'summary' => $summary,
        'status'  => $status,
        'role'    => $role,
        'tags'    => $tags,
        'body'    => array_slice($body, 0, 12),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $parsed = gs_gemini_json_call([
        'contents' => [[
            'role'  => 'user',
            'parts' => [[
                'text' => "Übersetze die folgenden Projekt-Felder stilgetreu, natürlich und präzise vom Deutschen ins Englische. Behalte Markennamen/Eigennamen (z.B. Gamet Studios, Greenforce, Inside26) bei, erfinde nichts hinzu und liefere für jedes leere Feld wieder einen leeren String bzw. ein leeres Array.\n\nJSON:\n{$sourceJson}",
            ]],
        ]],
        'generationConfig' => [
            'temperature'      => 0.2,
            'responseMimeType' => 'application/json',
            'responseSchema'   => [
                'type'       => 'OBJECT',
                'properties' => [
                    'title'   => ['type' => 'STRING'],
                    'tagline' => ['type' => 'STRING'],
                    'summary' => ['type' => 'STRING'],
                    'status'  => ['type' => 'STRING'],
                    'role'    => ['type' => 'STRING'],
                    'tags'    => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                    'body'    => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
                ],
                'required' => ['title', 'tagline', 'summary', 'status', 'role', 'tags', 'body'],
            ],
        ],
    ], 22);

    if (!$parsed || (trim((string) ($parsed['title'] ?? '')) === '' && trim((string) ($parsed['tagline'] ?? '')) === '')) {
        return null;
    }

    return [
        'title'   => trim((string) ($parsed['title'] ?? $title)),
        'tagline' => trim((string) ($parsed['tagline'] ?? $tagline)),
        'summary' => trim((string) ($parsed['summary'] ?? $summary)),
        'status'  => trim((string) ($parsed['status'] ?? $status)),
        'role'    => trim((string) ($parsed['role'] ?? $role)),
        'tags'    => is_array($parsed['tags'] ?? null)
            ? array_values(array_filter(array_map(static fn ($t): string => trim((string) $t), $parsed['tags'])))
            : $tags,
        'body'    => is_array($parsed['body'] ?? null)
            ? array_values(array_filter(array_map(static fn ($p): string => trim((string) $p), $parsed['body'])))
            : $body,
    ];
}

/**
 * 4. Stille Postfach-Triage (1 kurzes Stichwort-Label für neue Einsendungen).
 */
function gs_gemini_triage_submission(string $formKey, array $fields): ?string
{
    $txt = trim(json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
    if ($txt === '') {
        return null;
    }
    $parsed = gs_gemini_json_call([
        'contents' => [[
            'role'  => 'user',
            'parts' => [['text' => "Vergib für diese Formular-Einsendung (Typ: {$formKey}) genau 1 kurzes deutsches Stichwort-Label (max. 28 Zeichen, z.B. 'Bewerbung · Regie', 'Projektanfrage · Video', 'Presse', 'Support').\n\nDaten:\n" . mb_substr($txt, 0, 1500)]],
        ]],
        'generationConfig' => [
            'temperature'      => 0.1,
            'responseMimeType' => 'application/json',
            'responseSchema'   => [
                'type'       => 'OBJECT',
                'properties' => ['tag' => ['type' => 'STRING']],
                'required'   => ['tag'],
            ],
        ],
    ], 5);
    $tag = trim((string) ($parsed['tag'] ?? ''));
    return $tag !== '' ? mb_substr($tag, 0, 32) : null;
}
