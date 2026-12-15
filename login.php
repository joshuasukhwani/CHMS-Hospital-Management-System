<?php
require __DIR__ . '/includes/bootstrap.php';

if (!empty($_SESSION['uid'])) {
    redirect('index.php');
}

$error = '';
$messages = [
    'otp' => 'Too many incorrect email codes. Sign in again to request a new code.',
    'timeout'  => 'You were signed out after ' . (int) (config('session_timeout') / 60) . ' minutes without activity. Sign in again to continue.',
    'disabled' => 'Your account is disabled or locked.',
    'invalid'  => 'Your session was invalid and has been closed.',
    'logout'   => 'You have signed out.',
];
$info = $messages[get('m')] ?? '';

if (is_post()) {
    $_SESSION['portal_section'] = get('entry') === 'patient' ? get('section') : '';
    verify_csrf();
    unset($_SESSION['gmail'], $_SESSION['mfa_pending'], $_SESSION['mfa_started'], $_SESSION['mfa_tries'], $_SESSION['mfa_setup_secret'], $_SESSION['mfa_reason']);
    $username = post('username');
    $password = (string) ($_POST['password'] ?? '');
    $policy = config('password');

    $user = $username !== '' ? row('SELECT u.*, r.role_name FROM users u JOIN roles r ON r.role_id = u.role_id WHERE u.username = ?', [$username]) : null;

    // same work whether or not the user exists (prevents username enumeration by timing)
    $hash = $user['password_hash'] ?? '$2y$12$JDsPiXxQIwFQl2jPkAzPiedYDFOK47PICu3uuDYNSiidtEuCH3jfO';
    $ok = password_verify($password, $hash);

    if (!$user) {
        audit_log('LOGIN_FAILED', 'auth', null, 'Unknown username: ' . mb_substr($username, 0, 40), null, mb_substr($username, 0, 40));
        $error = 'Invalid username or password.';
    } elseif ($user['locked_until'] && strtotime($user['locked_until']) > time()) {
        $mins = (int) ceil((strtotime($user['locked_until']) - time()) / 60);
        audit_log('LOGIN_LOCKED', 'auth', $user['user_id'], 'Login attempt on locked account', (int) $user['user_id'], $user['username']);
        $error = "Account locked due to repeated failed logins. Try again in $mins minute(s) or contact the administrator.";
    } elseif (!$ok) {
        $attempts = (int) $user['failed_attempts'] + 1;
        if ($attempts >= $policy['max_attempts']) {
            q('UPDATE users SET failed_attempts = 0, locked_until = DATE_ADD(NOW(), INTERVAL ? MINUTE) WHERE user_id = ?', [$policy['lockout_minutes'], $user['user_id']]);
            audit_log('ACCOUNT_LOCKED', 'auth', $user['user_id'], "Locked after $attempts failed attempts", (int) $user['user_id'], $user['username']);
            $error = "Too many failed attempts. Account locked for {$policy['lockout_minutes']} minutes.";
        } else {
            q('UPDATE users SET failed_attempts = ? WHERE user_id = ?', [$attempts, $user['user_id']]);
            audit_log('LOGIN_FAILED', 'auth', $user['user_id'], "Wrong password (attempt $attempts of {$policy['max_attempts']})", (int) $user['user_id'], $user['username']);
            $left = $policy['max_attempts'] - $attempts;
            $error = "Invalid username or password. $left attempt(s) left before lockout.";
        }
    } elseif (!$user['is_active']) {
        audit_log('LOGIN_FAILED', 'auth', $user['user_id'], 'Login attempt on deactivated account', (int) $user['user_id'], $user['username']);
        $error = 'This account has been deactivated. Contact the administrator.';
    } else {
        if (password_needs_rehash($user['password_hash'], PASSWORD_BCRYPT, ['cost' => 12])) {
            $user['password_hash'] = hash_password($password);
            q('UPDATE users SET password_hash = ? WHERE user_id = ?', [$user['password_hash'], $user['user_id']]);
        }
        if (mfa_required_for($user)) {
            session_regenerate_id(true);
            $_SESSION['mfa_pending'] = (int) $user['user_id'];
            $_SESSION['mfa_started'] = time();
            redirect('mfa.php');
        }
        complete_login($user);
        redirect('index.php');
    }
}

$entry = match (get('entry')) {
    'patient' => 'Patient sign in',
    'staff' => 'Staff sign in',
    default => 'Sign in',
};
render_header($entry);
?>
<?php auth_frame_open(); ?>
    <h1><?= e($entry) ?></h1>
    <p class="login-lead">For clinic staff and registered patients.</p>
    <?php if ($info): ?><div class="alert alert-info" role="status"><?= icon('alert') ?><div><?= e($info) ?></div></div><?php endif; ?>
    <?php if ($error): ?><div class="alert alert-error" role="alert" id="loginError"><?= icon('alert') ?><div><?= e($error) ?></div></div><?php endif; ?>
    <form method="post" class="js-validate" novalidate>
      <?= csrf_field() ?>
      <label for="signin-user">Username
        <span class="entry-field">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21v-2a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v2"/></svg>
          <input id="signin-user" type="text" name="username" placeholder="Enter your username" required maxlength="40" autocomplete="username" autocapitalize="none" spellcheck="false" value="<?= e(post('username')) ?>"<?= $error ? ' aria-describedby="loginError"' : '' ?>>
        </span>
      </label>
      <label for="signin-password">Password
        <span class="pw-field entry-field">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="3"/><path d="M7 10V7a5 5 0 0 1 10 0v3M12 14v3"/></svg>
          <input id="signin-password" type="password" name="password" placeholder="Enter your password" required maxlength="128" autocomplete="current-password"<?= $error ? ' aria-describedby="loginError"' : '' ?>><button type="button" class="pw-toggle" aria-label="Show password" aria-pressed="false">Show</button>
        </span>
        <span class="caps-hint" role="status" hidden>Caps Lock is on</span>
      </label>
      <button class="btn btn-primary btn-block btn-lg signin-submit" type="submit">Sign in <svg viewBox="0 0 24 24" aria-hidden="true" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" fill="none"><path d="M4 12h16m-6-6 6 6-6 6"/></svg></button>
    </form>
    <p class="small"><a href="<?= e(url('index.php')) ?>">← Back to Kalinga home</a></p>
    <details class="login-help">
      <summary>Need help signing in?</summary>
      <div class="help-body">
        <p><strong>Forgot your password?</strong> Ask the clinic administrator for a temporary password. You’ll choose a new one when you sign in.</p>
        <p><strong>Missing an email code?</strong> Check Spam and the address shown. After 60 seconds, select Resend code. Only the latest code works, for five minutes.</p>
        <p><strong>Using an authenticator?</strong> Open your authenticator app and enter the current six-digit code. Set your phone’s clock to automatic if codes fail.</p>
        <p><strong>Account locked?</strong> After <?= (int) config('password.max_attempts') ?> incorrect passwords, wait <?= (int) config('password.lockout_minutes') ?> minutes or contact the clinic administrator.</p>
      </div>
    </details>
    <div class="login-note">
      <p><?= icon('shield') ?>Sign-in attempts are logged. Sign out on shared devices.</p>
      <?php if (!is_https()): ?><p class="login-warn"><?= icon('alert') ?>This connection is not encrypted (HTTP).</p><?php endif; ?>
    </div>
<?php auth_frame_close(); ?>
<?php render_footer();
