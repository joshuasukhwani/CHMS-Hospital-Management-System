<?php
/**
 * Emergency admin tool — COMMAND LINE ONLY (blocked from the web by tools/.htaccess and the SAPI check).
 *
 *   php tools/admin_cli.php unlock <username>
 *   php tools/admin_cli.php reset-mfa <username>
 *   php tools/admin_cli.php reset-password <username>
 *   php tools/admin_cli.php check            (tests DB connection + config)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
require dirname(__DIR__) . '/includes/bootstrap.php';

[$script, $cmd, $username] = $argv + [null, null, null];
if ($cmd === 'check') {
    echo 'DB: ' . val('SELECT VERSION()') . " OK\n";
    echo 'Tables: ' . val('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()') . "\n";
    echo 'Encryption key: ' . (strlen(enc_key()) === 32 ? 'OK' : 'BAD') . "\n";
    echo 'Users: ' . val('SELECT COUNT(*) FROM users') . "\n";
    exit(0);
}
$u = $username ? row('SELECT * FROM users WHERE username = ?', [$username]) : null;
if (!$u) {
    fwrite(STDERR, "Usage: php tools/admin_cli.php unlock|reset-mfa|reset-password <username>   |   check\n");
    exit(1);
}
switch ($cmd) {
    case 'unlock':
        // Unlock clears the failed-login lock only; it never re-activates a deactivated account (or a terminated employee's).
        q('UPDATE users SET locked_until = NULL, failed_attempts = 0 WHERE user_id = ?', [$u['user_id']]);
        audit_log('ACCOUNT_UNLOCKED', 'users', $u['user_id'], 'Unlocked from server console (activation unchanged)', null, 'console');
        echo "Unlocked {$u['username']}" . ($u['is_active'] ? '' : ' (account is still deactivated; activate it in Users if appropriate)') . "\n";
        break;
    case 'reset-mfa':
        q('UPDATE users SET mfa_enabled = 0, mfa_secret_enc = NULL WHERE user_id = ?', [$u['user_id']]);
        audit_log('MFA_RESET', 'users', $u['user_id'], 'MFA reset from server console', null, 'console');
        echo "MFA reset for {$u['username']} (re-enrolls at next login)\n";
        break;
    case 'reset-password':
        $temp = generate_temp_password();
        set_password((int) $u['user_id'], $temp, true);
        audit_log('PASSWORD_RESET', 'users', $u['user_id'], 'Password reset from server console', null, 'console');
        echo "Temporary password for {$u['username']}: $temp\n";
        break;
    default:
        fwrite(STDERR, "Unknown command\n");
        exit(1);
}
