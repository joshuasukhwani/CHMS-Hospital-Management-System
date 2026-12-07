<?php
/**
 * CHMS configuration.
 * This folder is blocked from the web by config/.htaccess.
 * Per-install secrets (database account, encryption key) are NOT in this file and NOT in the web folder.
 * setup/setup.php writes them once to local.php in the installation's private folder (outside Apache's DocumentRoot)
 * and puts only a pointer to that folder in config/private-path.php. local.php is merged over these defaults and must
 * never be copied between installs. (Milestone 1 installs kept config/local.php here until `setup.bat migrate`.)
 */
$pointer = __DIR__ . '/private-path.php';
$localFile = is_file($pointer) ? ((require $pointer)['private_dir'] ?? '') . DIRECTORY_SEPARATOR . 'local.php' : __DIR__ . '/local.php';
if (!is_file($localFile)) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(503);
    }
    exit('CHMS is not installed yet, or its private folder is not readable: local.php was not found. Run setup\setup.bat status from the release folder.' . PHP_EOL);
}

return array_replace_recursive([
    'app_name'    => 'CHMS',
    'clinic_name' => 'Community Health Center',
    'timezone'    => 'Asia/Manila',

    // Leave '' to auto-detect (works for http://localhost/chms). Set e.g. '/chms' if detection fails.
    'base_url'    => '',

    // Database: host/port/name/user/pass come from config/local.php (least-privilege account made by setup)
    'db' => [
        'host'    => '127.0.0.1',
        'port'    => 3306,
        'charset' => 'utf8mb4',
    ],

    // 'encryption_key' (32-byte base64, AES-256-GCM for PhilHealth no. and MFA secrets) is generated once per
    // install into config/local.php. WARNING: changing or losing it makes encrypted values unreadable.

    // Encryption in transit: set true once HTTPS is enabled in XAMPP (see README)
    'force_https' => false,

    // Session management
    'session_timeout' => 900,      // 15 minutes of inactivity

    // Password / account policy
    'password' => [
        'min_length'      => 12,
        'expire_days'     => 90,
        'history'         => 5,    // cannot reuse last 5 passwords
        'max_attempts'    => 5,    // failed logins before lockout
        'lockout_minutes' => 15,
    ],

    // Roles that MUST use MFA (TOTP authenticator app)
    'mfa_required_roles' => ['System Administrator'],

    // File uploads (lab results)
    'upload_dir'      => __DIR__ . '/../uploads',
    'upload_max_size' => 5 * 1024 * 1024,
    'upload_types'    => ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'],

    // Paths used by the System Health page
    'backup_dir'  => __DIR__ . '/../backups',
    'log_dir'     => __DIR__ . '/../logs',

    'debug' => false,   // true shows error details on screen (never in production)
], require $localFile);
