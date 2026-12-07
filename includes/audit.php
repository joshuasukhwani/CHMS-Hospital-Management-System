<?php
/**
 * Audit trail. Every security-relevant event goes through audit_log().
 * The audit_logs table is append-only (enforced by DB triggers).
 */
function audit_log(string $action, string $module, $recordId = null, string $details = '', ?int $userId = null, ?string $username = null): void
{
    try {
        $u = $GLOBALS['CURRENT_USER'] ?? null;
        q('INSERT INTO audit_logs (user_id, username, action, module, record_id, details, ip_address, user_agent)
           VALUES (?, ?, ?, ?, ?, ?, ?, ?)', [
            $userId ?? ($u['user_id'] ?? null),
            $username ?? ($u['username'] ?? null),
            substr($action, 0, 40),
            substr($module, 0, 40),
            $recordId === null ? null : substr((string) $recordId, 0, 40),
            mb_substr($details, 0, 500),
            client_ip(),
            mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? 'cli'), 0, 255),
        ]);
    } catch (Throwable $e) {
        // never break the request because of logging, but keep a file trace
        app_log('error', 'Audit write failed: ' . $e->getMessage() . " | $action $module $recordId $details");
    }
}
