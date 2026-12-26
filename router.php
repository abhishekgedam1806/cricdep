<?php
/**
 * CricketDep - Standalone Development Router
 * Allows running the project without Apache / XAMPP using PHP's built-in web server.
 * Command: php -S 0.0.0.0:8000 router.php
 */

$rawUri = $_SERVER['REQUEST_URI'];
$uriPath = parse_url($rawUri, PHP_URL_PATH);
$uri = urldecode($uriPath);

// Support legacy /cricketdep/ base path (e.g. older APK builds or XAMPP links) alongside root /
$hadPrefix = false;
if ($uri === '/cricketdep') {
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    header('Location: /cricketdep/' . ($qs !== '' ? '?' . $qs : ''), true, 302);
    exit;
}
if (stripos($uri, '/cricketdep/') === 0) {
    $hadPrefix = true;
    $uri = substr($uri, 11); // keep leading slash e.g. '/assets/...' or '/'
    if ($uri === '') $uri = '/';
}

$rootReal = realpath(__DIR__);
$targetFile = __DIR__ . $uri;

// The app shell and the officials view must revalidate together on reload.
$officialsViewAssets = [
    '/index.html' => 'text/html; charset=UTF-8',
    '/match_officials.html' => 'text/html; charset=UTF-8',
    '/app/route.js' => 'text/javascript; charset=UTF-8',
];
if ($uri === '/' || preg_match('/\.(html|htm|php|js|css)$/i', $uri)) {
    header("Cache-Control: no-cache, no-store, must-revalidate");
    header("Pragma: no-cache");
    header("Expires: 0");
}

// Returning false delegates to the built-in static server, which drops the router's headers.
if (isset($officialsViewAssets[$uri]) && is_file($targetFile)) {
    header('Content-Type: ' . $officialsViewAssets[$uri]);
    if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') readfile($targetFile);
    return;
}

// If a user opens a SPA HTML fragment directly in the browser (without AJAX ?_cb= cache buster),
// redirect cleanly to the app shell (/?v=<page>&...) so Bootstrap CSS, style.css, and JS load properly.
if (!isset($_GET['_cb']) && preg_match('#^/(scorecard|play|home|history|teams|tournaments|tournament_view|profile|leaderboard|toss|openers|lineup_0|lineup_1|create_match_wizard)\.html$#i', $uri, $m)) {
    $secDest = strtolower($_SERVER['HTTP_SEC_FETCH_DEST'] ?? '');
    $accept = strtolower($_SERVER['HTTP_ACCEPT'] ?? '');
    if ($secDest === 'document' || ($secDest === '' && strpos($accept, 'text/html') !== false)) {
        $q = $_GET;
        $q['v'] = $q['v'] ?? strtolower($m[1]);
        $basePrefix = $hadPrefix ? '/cricketdep/' : '/';
        header('Location: ' . $basePrefix . '?' . http_build_query($q), true, 302);
        exit;
    }
}

// Serve existing static file or execute PHP script
if ($uri !== '/' && file_exists($targetFile) && !is_dir($targetFile)) {
    $realTarget = realpath($targetFile);
    if ($realTarget === false || strpos($realTarget, $rootReal . DIRECTORY_SEPARATOR) !== 0) {
        http_response_code(403);
        echo 'Forbidden';
        return;
    }
    if (!$hadPrefix) {
        return false; // Handled directly by PHP built-in web server
    }
    if (preg_match('/\.php$/i', $realTarget)) {
        $_SERVER['SCRIPT_FILENAME'] = $realTarget;
        $_SERVER['SCRIPT_NAME'] = $uri;
        $_SERVER['PHP_SELF'] = $uri;
        chdir(dirname($realTarget));
        require $realTarget;
        return;
    }
    $ext = strtolower(pathinfo($realTarget, PATHINFO_EXTENSION));
    $mimeMap = [
        'css' => 'text/css; charset=UTF-8',
        'js' => 'text/javascript; charset=UTF-8',
        'mjs' => 'text/javascript; charset=UTF-8',
        'json' => 'application/json; charset=UTF-8',
        'html' => 'text/html; charset=UTF-8',
        'htm' => 'text/html; charset=UTF-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'mp3' => 'audio/mpeg',
        'wav' => 'audio/wav',
        'mp4' => 'video/mp4',
    ];
    $mime = $mimeMap[$ext] ?? (@mime_content_type($realTarget) ?: 'application/octet-stream');
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($realTarget));
    if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') readfile($realTarget);
    return;
}

// Single-Page Application entry point
include_once __DIR__ . '/index.html';

