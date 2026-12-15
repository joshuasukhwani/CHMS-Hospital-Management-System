<?php
/**
 * Loaded first by every page and API call.
 * Sets up config, error handling, security headers, HTTPS, sessions, DB and helpers.
 */
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
$GLOBALS['CONFIG'] = require APP_ROOT . '/config/config.php';

function config(string $key, $default = null)
{
    $value = $GLOBALS['CONFIG'];
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

date_default_timezone_set(config('timezone', 'Asia/Manila'));

// ---------- Error handling & logging ----------
ini_set('display_errors', config('debug') ? '1' : '0');
ini_set('log_errors', '1');
if (!is_dir(config('log_dir'))) {
    @mkdir(config('log_dir'), 0750, true);
}
ini_set('error_log', config('log_dir') . '/php_error.log');
error_reporting(E_ALL);

function app_log(string $level, string $message): void
{
    $line = sprintf("[%s] %s %s %s\n", date('Y-m-d H:i:s'), strtoupper($level),
        $_SERVER['REMOTE_ADDR'] ?? 'cli', str_replace(["\r", "\n"], ' ', $message));
    @file_put_contents(config('log_dir') . '/app.log', $line, FILE_APPEND | LOCK_EX);
}

set_exception_handler(function (Throwable $e) {
    app_log('error', get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
    }
    if (defined('IS_API')) {
        header('Content-Type: application/json');
        echo json_encode(['error' => (config('debug') || ($e instanceof RuntimeException && !($e instanceof PDOException))) ? $e->getMessage() : 'Internal server error']);
    } else {
        $friendly = $e instanceof RuntimeException && !($e instanceof PDOException);
        $msg = (config('debug') || $friendly) ? htmlspecialchars($e->getMessage()) : 'Something went wrong. The error has been logged.';
        echo "<!doctype html><meta charset='utf-8'><title>Error</title><h2>Error</h2><p>$msg</p>";
    }
    exit;
});

// ---------- Base URL ----------
function base_url(): string
{
    static $base = null;
    if ($base !== null) {
        return $base;
    }
    $base = (string) config('base_url', '');
    if ($base === '' && !empty($_SERVER['DOCUMENT_ROOT'])) {
        $docRoot = str_replace('\\', '/', (string) realpath($_SERVER['DOCUMENT_ROOT']));
        $appRoot = str_replace('\\', '/', (string) realpath(APP_ROOT));
        if ($docRoot !== '' && stripos($appRoot, $docRoot) === 0) {
            $base = substr($appRoot, strlen($docRoot));
        }
    }
    // URL-encode each segment so a folder such as "CHMS Clinic" yields valid links and a matching cookie path
    $base = implode('/', array_map(fn($s) => rawurlencode(rawurldecode($s)), explode('/', rtrim($base, '/'))));
    return $base;
}

function url(string $path = ''): string
{
    return base_url() . '/' . ltrim($path, '/');
}

/** Only Apache's own TLS flag counts: the port number and client-sent X-Forwarded-Proto headers are not trusted. */
function is_https(): bool
{
    return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
}

// ---------- Encryption in transit ----------
// https_origin (e.g. https://localhost:443) is written by `setup.bat https-activate` once the trusted certificate works.
if (PHP_SAPI !== 'cli' && config('force_https') && !is_https()) {
    $origin = rtrim((string) config('https_origin', ''), '/');
    if ($origin === '' || !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
        http_response_code(403);   // never accept form posts (e.g. a password) over plain HTTP
        exit('This page is only available over HTTPS.');
    }
    header('Location: ' . $origin . $_SERVER['REQUEST_URI'], true, 301);
    exit;
}

// ---------- Security headers ----------
if (PHP_SAPI !== 'cli') {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
    header('Cache-Control: no-store, no-cache, must-revalidate');
    // HSTS applies to a whole host name, not one port: on "localhost" it would force every other local XAMPP project
    // (phpMyAdmin, other htdocs sites) to HTTPS in the browser for a year. So it is sent only for real host names.
    $hstsHost = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    if (is_https() && !in_array($hstsHost, ['localhost', '127.0.0.1', '[::1]'], true)) {
        header('Strict-Transport-Security: max-age=31536000');
    }
    header_remove('X-Powered-By');
}

// ---------- Secure session ----------
if (PHP_SAPI !== 'cli' && session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string) config('session_timeout'));
    session_name('CHMSSESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => base_url() === '' ? '/' : base_url() . '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
}

require APP_ROOT . '/includes/db.php';
require APP_ROOT . '/includes/helpers.php';
require APP_ROOT . '/includes/security.php';
require APP_ROOT . '/includes/audit.php';
require APP_ROOT . '/includes/totp.php';
require APP_ROOT . '/includes/auth.php';
require APP_ROOT . '/includes/gmail.php';
require APP_ROOT . '/includes/layout.php';
require APP_ROOT . '/includes/workflow.php';
require APP_ROOT . '/includes/charts.php';
