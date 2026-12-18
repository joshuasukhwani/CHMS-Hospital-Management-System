<?php
/**
 * Audit trail. Every security-relevant event goes through audit_log().
 * The audit_logs table is append-only (enforced by DB triggers).
 */
/**
 * Sign-in outcomes as recorded by login.php, mfa.php and gmail_otp.php. Every submitted sign-in step writes exactly one
 * of these rows (the fifth wrong password writes ACCOUNT_LOCKED instead of LOGIN_FAILED), so counting rows never doubles up.
 * LOGIN is written once per completed sign-in, after every required factor.
 */
const SIGNIN_EVENTS = [
    'LOGIN' => 'success',
    'LOGIN_FAILED' => 'failed', 'ACCOUNT_LOCKED' => 'failed', 'MFA_FAILED' => 'failed', 'GMAIL_FAILED' => 'failed',
    'LOGIN_LOCKED' => 'blocked',
];

/** Event groups shared by Audit logs (its Security alerts / Account changes views) and the Activity summary. */
const AUDIT_SECURITY_EVENTS = ['LOGIN_FAILED', 'ACCOUNT_LOCKED', 'LOGIN_LOCKED', 'MFA_FAILED', 'ACCESS_DENIED', 'CSRF_BLOCKED', 'SESSION_HIJACK', 'UPLOAD_REJECTED', 'ACTIVATION_REFUSED', 'PASSWORD_CHANGE_FAILED', 'GMAIL_FAILED'];
const AUDIT_ACCOUNT_EVENTS = ['ACCOUNT_CREATED', 'ACCOUNT_ACTIVATED', 'ACCOUNT_DEACTIVATED', 'ACCOUNT_UNLOCKED', 'ROLE_CHANGE', 'PERMISSION_CHANGE', 'PRIVILEGE_CHANGED', 'PASSWORD_RESET', 'PASSWORD_CHANGED', 'MFA_ENABLED', 'MFA_DISABLED', 'MFA_RESET',
    'USERNAME_CHANGED', 'GMAIL_POLICY', 'PROFILE_UPDATED', 'DEACTIVATE'];
const AUDIT_EVENT_LABELS = [
    'LOGIN' => 'Signed in', 'LOGOUT' => 'Signed out', 'LOGIN_FAILED' => 'Failed sign-in',
    'LOGIN_LOCKED' => 'Blocked sign-in', 'MFA_FAILED' => 'Failed two-factor check',
    'MFA_ENABLED' => 'Two-factor enabled', 'MFA_DISABLED' => 'Two-factor disabled',
    'MFA_RESET' => 'Two-factor reset', 'MFA_STEPUP' => 'Two-factor confirmation required',
    'ROLE_CHANGE' => 'Role changed', 'PERMISSION_CHANGE' => 'Permissions changed',
    'PRIVILEGE_CHANGED' => 'Access changed', 'SESSION_HIJACK' => 'Session ended for security',
    'SESSION_TIMEOUT' => 'Session expired', 'CSRF_BLOCKED' => 'Invalid request blocked',
    'CREATE' => 'Record created', 'UPDATE' => 'Record updated', 'SEARCH' => 'Search performed',
    'VIEW' => 'Viewed page or record', 'EXPORT' => 'Exported data', 'DOWNLOAD' => 'Downloaded file',
    'PROFILE_UPDATED' => 'Display name changed', 'USERNAME_CHANGED' => 'Username changed',
    'GMAIL_POLICY' => 'Email code setting changed', 'GMAIL_FAILED' => 'Failed email code', 'DEACTIVATE' => 'Account deactivated (staff terminated)',
];

function audit_event_name(string $action): string
{
    return AUDIT_EVENT_LABELS[$action] ?? ucfirst(strtolower(str_replace('_', ' ', $action)));
}

/** Plain-language reason for a sign-in row, from its event code and the fixed text login.php writes. */
function signin_reason(array $r): string
{
    $d = (string) $r['details'];
    return match ($r['action']) {
        'LOGIN' => 'Signed in',
        'LOGIN_FAILED' => str_starts_with($d, 'Unknown username') ? 'Unknown username'
            : (str_contains($d, 'deactivated') ? 'Account deactivated' : 'Wrong password'),
        'ACCOUNT_LOCKED' => 'Wrong password; account locked',
        'LOGIN_LOCKED' => 'Account was locked',
        'MFA_FAILED' => str_starts_with($d, 'Too many') ? 'Too many authenticator codes' : 'Wrong authenticator code',
        'GMAIL_FAILED' => 'Wrong or expired email code',
        default => $r['action'],
    };
}

function audit_insert(string $action, string $module, $recordId, string $details, ?int $userId, ?string $username): void
{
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
}

/**
 * Same record as audit_log(), but a failed write throws instead of being swallowed. Call it inside in_tx() where a
 * change must never be kept without its audit record: the exception rolls the whole transaction back.
 */
function audit_log_strict(string $action, string $module, $recordId = null, string $details = ''): void
{
    audit_insert($action, $module, $recordId, $details, null, null);
}

function audit_log(string $action, string $module, $recordId = null, string $details = '', ?int $userId = null, ?string $username = null): void
{
    try {
        audit_insert($action, $module, $recordId, $details, $userId, $username);
    } catch (Throwable $e) {
        // never break the request because of logging, but keep a file trace
        app_log('error', 'Audit write failed: ' . $e->getMessage() . " | $action $module $recordId $details");
    }
}
