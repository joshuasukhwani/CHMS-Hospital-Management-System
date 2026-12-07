<?php
/**
 * TOTP (RFC 6238) for MFA - works with Google Authenticator, Microsoft Authenticator, Authy.
 * No external libraries needed.
 */

spl_autoload_register(static function (string $class): void {
    $map = ['BaconQrCode\\' => '/vendor/bacon-qr-code/src/', 'DASPRiD\\Enum\\' => '/vendor/enum/src/'];
    foreach ($map as $prefix => $dir) {
        if (strncmp($class, $prefix, strlen($prefix)) === 0) {
            require __DIR__ . $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        }
    }
});

function base32_encode(string $data): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($data) as $c) {
        $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        $out .= $alphabet[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
    }
    return $out;
}

function base32_decode(string $b32): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $b32 = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $b32));
    $bits = '';
    foreach (str_split($b32) as $c) {
        $bits .= str_pad(decbin(strpos($alphabet, $c)), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $out .= chr(bindec($byte));
        }
    }
    return $out;
}

function totp_new_secret(): string
{
    return base32_encode(random_bytes(20));
}

function totp_code(string $secret, ?int $timeSlice = null): string
{
    $timeSlice ??= intdiv(time(), 30);
    $key = base32_decode($secret);
    $hash = hash_hmac('sha1', pack('N*', 0) . pack('N*', $timeSlice), $key, true);
    $offset = ord($hash[19]) & 0x0F;
    $num = ((ord($hash[$offset]) & 0x7F) << 24) | ((ord($hash[$offset + 1]) & 0xFF) << 16)
         | ((ord($hash[$offset + 2]) & 0xFF) << 8) | (ord($hash[$offset + 3]) & 0xFF);
    return str_pad((string) ($num % 1000000), 6, '0', STR_PAD_LEFT);
}

/** Accepts the current code and +/- 1 time step (30 s clock drift) */
function totp_verify(string $secret, string $code): bool
{
    $code = preg_replace('/\D/', '', $code);
    if (strlen($code) !== 6) {
        return false;
    }
    $slice = intdiv(time(), 30);
    for ($i = -1; $i <= 1; $i++) {
        if (hash_equals(totp_code($secret, $slice + $i), $code)) {
            return true;
        }
    }
    return false;
}

/** QR code of the otpauth URI as an SVG data URI. Generated locally (BaconQrCode, copied from XAMPP's phpMyAdmin) so the secret never leaves the server. */
function totp_qr_data_uri(string $uri): string
{
    $renderer = new \BaconQrCode\Renderer\ImageRenderer(
        new \BaconQrCode\Renderer\RendererStyle\RendererStyle(220, 2),
        new \BaconQrCode\Renderer\Image\SvgImageBackEnd()
    );
    return 'data:image/svg+xml;base64,' . base64_encode((new \BaconQrCode\Writer($renderer))->writeString($uri));
}

function totp_uri(string $secret, string $account): string
{
    $issuer = rawurlencode(config('app_name'));
    return 'otpauth://totp/' . $issuer . ':' . rawurlencode($account) . '?secret=' . $secret . '&issuer=' . $issuer . '&digits=6&period=30';
}
