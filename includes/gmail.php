<?php
// The installer keeps secrets outside the web root. Never use the public folder as a fallback.
function gmail_file(): ?string
{
    $pointer = APP_ROOT . '/config/private-path.php';
    $dir = is_file($pointer) ? (require $pointer)['private_dir'] ?? '' : '';
    return $dir && is_dir($dir) ? $dir . '/gmail-sender.enc' : null;
}

function gmail_sender(): ?array
{
    $path = gmail_file();
    if (!$path || !is_readable($path) || !function_exists('curl_init')) return null;
    $data = json_decode((string) decrypt_value(file_get_contents($path)), true);
    return !empty($data['password']) && filter_var($data['email'] ?? '', FILTER_VALIDATE_EMAIL) ? $data : null;
}

function gmail_destination(string $address): bool
{
    return filter_var($address, FILTER_VALIDATE_EMAIL) && !preg_match('/[<>\r\n]|\.(local|test|invalid|localhost)$|@example\.(com|org|net)$/i', $address);
}

function gmail_deliver(array $sender, string $to, string $code): bool
{
    if (!gmail_destination($to)) return false;
    $from = $sender['email'];
    $message = "From: Kalinga <$from>\r\nTo: <$to>\r\nDate: " . date(DATE_RFC2822)
        . "\r\nSubject: Your Kalinga sign-in code\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n"
        . "Kalinga Community Health Management System\r\n\r\nYour sign-in code is $code.\r\n"
        . "It expires in 5 minutes. Do not share this code.\r\nIf you did not request it, contact your administrator.\r\n";
    $offset = 0;
    $ch = curl_init('smtps://smtp.gmail.com:465');
    $configured = curl_setopt_array($ch, [
        CURLOPT_USERNAME => $from, CURLOPT_PASSWORD => $sender['password'],
        CURLOPT_MAIL_FROM => "<$from>", CURLOPT_MAIL_RCPT => ["<$to>"],
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 18, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_UPLOAD => true, CURLOPT_INFILESIZE => strlen($message),
        CURLOPT_READFUNCTION => static function ($handle, $file, int $length) use ($message, &$offset): string {
            $chunk = substr($message, $offset, $length);
            $offset += strlen($chunk);
            return $chunk;
        },
    ]);
    $ok = $configured && curl_exec($ch) !== false && curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 250;
    if (!$ok) app_log('error', sprintf('Gmail delivery failed: setup=%d curl=%d smtp=%d',
        $configured, curl_errno($ch), curl_getinfo($ch, CURLINFO_RESPONSE_CODE)));
    return $ok;
}

function gmail_stamp(array $u): string
{
    return hash_hmac('sha256', serialize([$u['user_id'], $u['password_hash'], $u['email'], $u['role_id'],
        $u['mfa_enabled'], $u['mfa_secret_enc'], $u['gmail_otp_enabled'], session_fingerprint(),
        privilege_fingerprint($u, load_permissions((int) $u['role_id'], $u['role_name']))]), enc_key());
}

function gmail_audit(array $u, string $event): void
{
    audit_log($event, 'auth', $u['user_id'], 'Gmail sign-in verification', (int) $u['user_id'], $u['username']);
}

function gmail_send_code(array $u): string
{
    $sender = gmail_sender();
    if (!$sender || !gmail_destination($u['email'])) {
        gmail_audit($u, 'GMAIL_UNAVAILABLE');
        return 'Email delivery is not configured for this account. Contact the administrator.';
    }
    $id = (int) $u['user_id'];
    $nonce = bin2hex(random_bytes(24));
    $code = sprintf('%06d', random_int(0, 999999));
    $digest = hash_hmac('sha256', "$id:$nonce:$code", enc_key());
    $sent = time();
    $changed = q('UPDATE users SET gmail_otp_sent=?, gmail_otp_digest=?, gmail_otp_tries=0
        WHERE user_id=? AND gmail_otp_enabled=1 AND gmail_otp_sent<=? AND is_active=1 AND email=?',
        [$sent, $digest, $id, $sent - 60, $u['email']])->rowCount();
    if (!$changed) return 'No new code was sent. Use the latest valid code or wait for Resend code.';
    unset($_SESSION['gmail']['nonce']);
    if (!gmail_deliver($sender, $u['email'], $code)) {
        q('UPDATE users SET gmail_otp_digest=NULL WHERE user_id=? AND gmail_otp_digest=?', [$id, $digest]);
        gmail_audit($u, 'GMAIL_SEND_FAILED');
        return 'Kalinga could not send the email. Retry when the timer ends. If this continues, contact the administrator.';
    }
    $_SESSION['gmail']['nonce'] = $nonce;
    gmail_audit($u, 'GMAIL_SENT');
    return '';
}

function gmail_verify(array $u, string $code): bool
{
    $id = (int) $u['user_id'];
    $nonce = $_SESSION['gmail']['nonce'] ?? '';
    if (!$nonce) return false;
    $digest = hash_hmac('sha256', "$id:$nonce:$code", enc_key());
    return in_tx(function () use ($id, $digest, $u) {
        $row = row('SELECT gmail_otp_digest, gmail_otp_sent, gmail_otp_tries, is_active, locked_until,
            gmail_otp_enabled, email, password_hash FROM users WHERE user_id=? FOR UPDATE', [$id]);
        if (!$row || !$row['is_active'] || !$row['gmail_otp_enabled'] || $row['email'] !== $u['email']
            || $row['password_hash'] !== $u['password_hash'] || strtotime($row['locked_until'] ?? '') > time()
            || !$row['gmail_otp_digest'] || $row['gmail_otp_sent'] <= time()-300 || $row['gmail_otp_tries'] >= 5) return false;
        if (!hash_equals($row['gmail_otp_digest'], $digest)) {
            q('UPDATE users SET gmail_otp_tries=gmail_otp_tries+1 WHERE user_id=?', [$id]);
            return false;
        }
        q('UPDATE users SET gmail_otp_digest=NULL WHERE user_id=?', [$id]);
        return true;
    });
}
