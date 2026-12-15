<?php
/**
 * Authentication, session management and RBAC authorization.
 */

$GLOBALS['CURRENT_USER'] = null;
$GLOBALS['PERMISSIONS'] = [];

function load_user(int $userId): ?array
{
    return row('SELECT u.*, r.role_name,
                       COALESCE(CONCAT(e.first_name, CHAR(32), e.last_name), CONCAT(p.first_name, CHAR(32), p.last_name), u.username) AS full_name,
                       d.doctor_id
                FROM users u
                JOIN roles r ON r.role_id = u.role_id
                LEFT JOIN employees e ON e.employee_id = u.employee_id
                LEFT JOIN patients p  ON p.patient_id  = u.patient_id
                LEFT JOIN doctors d   ON d.employee_id = u.employee_id
                WHERE u.user_id = ?', [$userId]);
}

function role_description(array $role): string
{
    return match ($role['role_name']) {
        'Nurse' => 'Records vitals for checked-in patients and enters lab results.',
        'Receptionist' => 'Registers patients, manages appointments and checks patients in.',
        default => (string) $role['description'],
    };
}

// null means the administrator can configure this grant.
function fixed_role_grant(string $role, string $key): ?bool
{
    if ($key === 'dashboard.view') return $role !== 'Patient';
    if ($key === 'portal.self' && $role !== 'Patient') return false;
    if ($role === 'Nurse' && $key === 'appointments.view') return false;
    if ($key === 'appointments.manage' && $role !== 'Receptionist') return false;
    return null;
}

function load_permissions(int $roleId, string $role): array
{
    $list = rows('SELECT p.perm_key FROM role_permissions rp JOIN permissions p ON p.permission_id = rp.permission_id WHERE rp.role_id = ?', [$roleId]);
    $keys = array_fill_keys(array_column($list, 'perm_key'), true);
    $keys['dashboard.view'] = true;
    return array_values(array_filter(array_keys($keys), fn($key) => fixed_role_grant($role, $key) ?? true));
}

function current_user(): ?array
{
    return $GLOBALS['CURRENT_USER'];
}

function uid(): ?int
{
    return isset($GLOBALS['CURRENT_USER']['user_id']) ? (int) $GLOBALS['CURRENT_USER']['user_id'] : null;
}

/** RBAC check */
function can(string $perm): bool
{
    return in_array($perm, $GLOBALS['PERMISSIONS'], true);
}

function can_any(array $perms): bool
{
    foreach ($perms as $p) {
        if (can($p)) {
            return true;
        }
    }
    return false;
}

function deny(string $why = 'You do not have permission to access this page.'): void
{
    audit_log('ACCESS_DENIED', 'security', null, $why . ' URI: ' . ($_SERVER['REQUEST_URI'] ?? ''));
    if (defined('IS_API')) {
        json_out(['error' => 'Forbidden'], 403);
    }
    http_response_code(403);
    render_header('Access denied');
    echo '<div class="card"><h2>403 — Access denied</h2><p>' . e($why) . '</p><p>This attempt has been recorded in the audit log.</p>'
       . '<a class="btn" href="' . e(url('dashboard.php')) . '">Back to dashboard</a></div>';
    render_footer();
    exit;
}

function require_perm(string ...$perms): void
{
    if (!can_any($perms)) {
        deny();
    }
}

/**
 * Must be called on every protected page / API call.
 * - checks that a session exists
 * - enforces the idle timeout
 * - re-loads the user from the DB on each request (deactivated / locked users are kicked out immediately)
 * - binds the session to the browser (simple session hijacking protection)
 */
function require_login(bool $allowPasswordChange = false, bool $background = false): array
{
    $isApi = defined('IS_API');
    $fail = function (string $reason) use ($isApi) {
        if ($isApi) {
            json_out(['error' => 'Not authenticated', 'reason' => $reason], 401);
        }
        redirect('login.php' . ($reason ? '?m=' . urlencode($reason) : ''));
    };

    if (empty($_SESSION['uid'])) {
        $fail('');
    }

    $timeout = (int) config('session_timeout');
    // >= matches api/session: at exactly the limit both say expired, so the browser's last check cannot renew the session
    if (isset($_SESSION['last_activity']) && time() - $_SESSION['last_activity'] >= $timeout) {
        $id = (int) $_SESSION['uid'];
        $name = $_SESSION['username'] ?? null;
        audit_log('SESSION_TIMEOUT', 'auth', $id, 'Session expired after inactivity', $id, $name);
        end_session();
        $fail('timeout');
    }

    if (($_SESSION['fingerprint'] ?? '') !== session_fingerprint()) {
        audit_log('SESSION_HIJACK', 'security', $_SESSION['uid'], 'Session fingerprint mismatch - session destroyed', (int) $_SESSION['uid']);
        end_session();
        $fail('invalid');
    }

    $user = load_user((int) $_SESSION['uid']);
    if (!$user || !$user['is_active'] || ($user['locked_until'] && strtotime($user['locked_until']) > time())) {
        end_session();
        $fail('disabled');
    }

    if (!$background) $_SESSION['last_activity'] = time();
    // rotate session id every 10 minutes
    if (time() - ($_SESSION['rotated_at'] ?? 0) > 600) {
        session_regenerate_id(true);
        $_SESSION['rotated_at'] = time();
    }

    $GLOBALS['CURRENT_USER'] = $user;
    $GLOBALS['PERMISSIONS'] = load_permissions((int) $user['role_id'], $user['role_name']);
    db_set_actor((int) $user['user_id']);

    // R04: a role or permission change takes effect on the next request; if the new privileges need MFA, the
    // session must prove a fresh code before it may use them (sessions started before this release just record it).
    $priv = privilege_fingerprint($user, $GLOBALS['PERMISSIONS']);
    if (!isset($_SESSION['priv'])) {
        $_SESSION['priv'] = $priv;
        $_SESSION['priv_role'] = $user['role_name'];
    } elseif ($_SESSION['priv'] !== $priv) {
        $was = $_SESSION['priv_role'] ?? '?';
        if (mfa_required_for($user, $GLOBALS['PERMISSIONS'])) {
            audit_log('MFA_STEPUP', 'auth', $user['user_id'], "Privileges changed during session ($was → {$user['role_name']}); fresh MFA required");
            // drop the signed-in state; only the pending second step remains until a valid code is entered
            $_SESSION = ['mfa_pending' => (int) $user['user_id'], 'mfa_started' => time(), 'mfa_reason' => 'stepup'];
            session_regenerate_id(true);
            if ($isApi) {
                json_out(['error' => 'Fresh two-factor verification required', 'reason' => 'mfa_stepup'], 401);
            }
            redirect('mfa.php');
        }
        audit_log('PRIVILEGE_CHANGED', 'auth', $user['user_id'], "Privileges changed during session ($was → {$user['role_name']}); applied without MFA (not required for this role)");
        $_SESSION['priv'] = $priv;
        $_SESSION['priv_role'] = $user['role_name'];
    }

    if (!$allowPasswordChange && password_change_required($user)) {
        if ($isApi) {
            json_out(['error' => 'Password change required'], 403);
        }
        redirect('change_password.php');
    }
    return $user;
}

function password_change_required(array $user): bool
{
    if ($user['must_change_password']) {
        return true;
    }
    $days = (int) config('password.expire_days');
    return $days > 0 && strtotime($user['password_changed_at']) < strtotime("-$days days");
}

function session_fingerprint(): string
{
    return hash('sha256', ($_SERVER['HTTP_USER_AGENT'] ?? '') . '|chms');
}

/**
 * MFA is required for users who enrolled, for the configured roles, for any role given auth.mfa ("Require two-factor
 * sign-in", which grants nothing else), and always for any role that can manage accounts.
 */
function mfa_required_for(array $user, ?array $perms = null): bool
{
    $perms ??= load_permissions((int) $user['role_id'], $user['role_name']);
    return $user['mfa_enabled'] || in_array($user['role_name'], config('mfa_required_roles', []), true)
        || in_array('auth.mfa', $perms, true) || in_array('users.manage', $perms, true);
}

function privilege_fingerprint(array $user, array $perms): string
{
    sort($perms);
    return hash('sha256', $user['role_id'] . '|' . implode(',', $perms));
}

/** Final step of login (after password and, if needed, MFA) */
function complete_login(array $user): void
{
    $fresh = load_user((int) $user['user_id']);
    if (!$fresh || !$fresh['is_active'] || strtotime($fresh['locked_until'] ?? '') > time()
        || $fresh['password_hash'] !== $user['password_hash'] || $fresh['email'] !== $user['email']
        || (mfa_required_for($fresh) && empty($_SESSION['mfa_pending']))) {
        end_session();
        redirect('login.php?m=invalid');
    }
    if (!array_key_exists('gmail_otp_enabled', $fresh)) {
        throw new RuntimeException('Complete the CHMS Gmail database update before signing in.');
    }
    if ($fresh['gmail_otp_enabled']) {
        session_regenerate_id(true);
        $_SESSION = ['gmail' => ['id' => (int) $fresh['user_id'], 'stamp' => gmail_stamp($fresh),
            'start' => time(), 'attempts' => 0]];
        $_SESSION['gmail']['error'] = gmail_send_code($fresh);
        redirect('gmail_otp.php');
    }
    finish_verified_login($fresh);
}

function finish_verified_login(array $user): void
{
    session_regenerate_id(true);
    unset($_SESSION['mfa_pending'], $_SESSION['mfa_setup_secret'], $_SESSION['mfa_tries']);
    $_SESSION['uid'] = (int) $user['user_id'];
    $_SESSION['username'] = $user['username'];
    $_SESSION['login_at'] = time();
    $_SESSION['last_activity'] = time();
    $_SESSION['rotated_at'] = time();
    $_SESSION['fingerprint'] = session_fingerprint();
    $_SESSION['priv'] = privilege_fingerprint($user, load_permissions((int) $user['role_id'], $user['role_name']));
    $_SESSION['priv_role'] = $user['role_name'];
    unset($_SESSION['mfa_reason']);
    q('UPDATE users SET last_login_at = NOW(), failed_attempts = 0, locked_until = NULL WHERE user_id = ?', [$user['user_id']]);
    audit_log('LOGIN', 'auth', $user['user_id'], 'Successful login (' . $user['role_name'] . ')', (int) $user['user_id'], $user['username']);
}

function end_session(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

/** Ownership helper for the patient portal (prevents IDOR / broken access control) */
function own_patient_id(): ?int
{
    $u = current_user();
    return ($u && $u['patient_id']) ? (int) $u['patient_id'] : null;
}

function json_out($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
