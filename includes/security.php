<?php
/**
 * Security helpers: CSRF, encryption of sensitive data, password policy, secure uploads.
 */

// ---------------- CSRF ----------------
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

/** Call at the top of every POST handler */
function verify_csrf(): void
{
    $sent = $_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        audit_log('CSRF_BLOCKED', 'security', null, 'Invalid CSRF token on ' . ($_SERVER['REQUEST_URI'] ?? ''));
        if (defined('IS_API')) {
            json_out(['error' => 'Invalid CSRF token'], 419);
        }
        http_response_code(419);
        exit('Your session form token expired. Go back, refresh the page and try again.');
    }
}

// ---------------- Encryption (AES-256-GCM) ----------------
function enc_key(): string
{
    $key = base64_decode((string) config('encryption_key'), true);
    if ($key === false || strlen($key) !== 32) {
        throw new RuntimeException('encryption_key in config.php must be 32 bytes, base64-encoded.');
    }
    return $key;
}

function encrypt_value(?string $plain): ?string
{
    if ($plain === null || $plain === '') {
        return null;
    }
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', enc_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return $iv . $tag . $cipher;
}

function decrypt_value(?string $blob): ?string
{
    if ($blob === null || strlen($blob) < 29) {
        return null;
    }
    $plain = openssl_decrypt(substr($blob, 28), 'aes-256-gcm', enc_key(), OPENSSL_RAW_DATA, substr($blob, 0, 12), substr($blob, 12, 16));
    return $plain === false ? '[unreadable]' : $plain;
}

function mask(?string $value, int $visible = 4): string
{
    if ($value === null || $value === '') {
        return '—';
    }
    $len = mb_strlen($value);
    return str_repeat('•', max(0, $len - $visible)) . mb_substr($value, -$visible);
}

// ---------------- Password policy ----------------
/** Returns a list of problems; empty array = password is acceptable */
function password_problems(string $password, ?int $userId = null, string $username = ''): array
{
    $p = config('password');
    $errors = [];
    if (mb_strlen($password) < $p['min_length']) {
        $errors[] = "At least {$p['min_length']} characters.";
    }
    if (!preg_match('/[A-Z]/', $password)) {
        $errors[] = 'At least one uppercase letter.';
    }
    if (!preg_match('/[a-z]/', $password)) {
        $errors[] = 'At least one lowercase letter.';
    }
    if (!preg_match('/\d/', $password)) {
        $errors[] = 'At least one number.';
    }
    if (!preg_match('/[^A-Za-z0-9]/', $password)) {
        $errors[] = 'At least one special character.';
    }
    if ($username !== '' && stripos($password, $username) !== false) {
        $errors[] = 'Must not contain your username.';
    }
    if ($userId) {
        $history = rows('SELECT password_hash FROM password_history WHERE user_id = ? ORDER BY history_id DESC LIMIT ' . (int) $p['history'], [$userId]);
        foreach ($history as $h) {
            if (password_verify($password, $h['password_hash'])) {
                $errors[] = "Must not be one of your last {$p['history']} passwords.";
                break;
            }
        }
    }
    return $errors;
}

function hash_password(string $password): string
{
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
}

/** Store the new password, keep history, trim history to policy size */
function set_password(int $userId, string $password, bool $mustChange = false): void
{
    $hash = hash_password($password);
    $keep = (int) config('password.history');
    // R04 / A-W03: the new password and its history row are written together or not at all
    $write = function () use ($hash, $mustChange, $userId, $keep) {
        q('UPDATE users SET password_hash = ?, password_changed_at = NOW(), must_change_password = ?, failed_attempts = 0, locked_until = NULL WHERE user_id = ?',
            [$hash, $mustChange ? 1 : 0, $userId]);
        q('INSERT INTO password_history (user_id, password_hash) VALUES (?, ?)', [$userId, $hash]);
        q("DELETE FROM password_history WHERE user_id = ? AND history_id NOT IN (
              SELECT history_id FROM (SELECT history_id FROM password_history WHERE user_id = ? ORDER BY history_id DESC LIMIT $keep) t)",
            [$userId, $userId]);
    };
    db()->inTransaction() ? $write() : in_tx($write);
}

function generate_temp_password(): string
{
    $sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '!@#$%&*?'];
    $chars = '';
    foreach ($sets as $s) {
        $chars .= $s[random_int(0, strlen($s) - 1)];
    }
    $all = implode('', $sets);
    for ($i = 0; $i < 10; $i++) {
        $chars .= $all[random_int(0, strlen($all) - 1)];
    }
    return str_shuffle($chars);
}

// ---------------- Secure file upload ----------------
/**
 * Validates and stores an uploaded file outside public access.
 * Checks: upload error, size, REAL mime type (finfo, not the browser's claim), extension whitelist.
 * Saves with a random name so the original name can never be executed or guessed.
 * Returns stored file name, or throws RuntimeException with a user-friendly message.
 */
function store_upload(array $file): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Upload failed (error code ' . (int) ($file['error'] ?? -1) . ').');
    }
    if ($file['size'] > config('upload_max_size')) {
        throw new RuntimeException('File is too large. Maximum is ' . (config('upload_max_size') / 1048576) . ' MB.');
    }
    if (!is_uploaded_file($file['tmp_name'])) {
        throw new RuntimeException('Invalid upload.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $allowed = config('upload_types');
    if (!isset($allowed[$mime])) {
        throw new RuntimeException('Only PDF, JPG and PNG files are allowed.');
    }
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['pdf', 'jpg', 'jpeg', 'png'], true)) {
        throw new RuntimeException('File extension not allowed.');
    }
    $dir = config('upload_dir');
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    $name = bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) {
        throw new RuntimeException('Could not save the file.');
    }
    return $name;
}

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'), 0, 45);
}
