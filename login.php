<?php
require __DIR__ . '/includes/bootstrap.php';

if (!empty($_SESSION['uid'])) {
    redirect('index.php');
}

$error = '';
$messages = [
    'timeout'  => 'You were signed out after ' . (int) (config('session_timeout') / 60) . ' minutes without activity. Sign in again to continue.',
    'disabled' => 'Your account is disabled or locked.',
    'invalid'  => 'Your session was invalid and has been closed.',
    'logout'   => 'You have signed out.',
];
$info = $messages[get('m')] ?? '';

if (is_post()) {
    verify_csrf();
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
            q('UPDATE users SET password_hash = ? WHERE user_id = ?', [hash_password($password), $user['user_id']]);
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

render_header('Sign in');
?>
<div class="auth-card">
  <div class="auth-brand"><svg class="brand-mark" aria-hidden="true" focusable="false"><use href="<?= e(url('assets/img/icons.svg#mark')) ?>"></use></svg><div><strong><?= e(config('app_name')) ?></strong><small><?= e(config('clinic_name')) ?></small></div></div>
  <h1>Sign in</h1>
  <?php if ($info): ?><div class="alert alert-info" role="status"><?= icon('alert') ?><div><?= e($info) ?></div></div><?php endif; ?>
  <?php if ($error): ?><div class="alert alert-error" role="alert" id="loginError"><?= icon('alert') ?><div><?= e($error) ?></div></div><?php endif; ?>
  <form method="post" class="js-validate" novalidate autocomplete="off">
    <?= csrf_field() ?>
    <label>Username
      <input type="text" name="username" required maxlength="40" autocomplete="username" value="<?= e(post('username')) ?>" autofocus<?= $error ? ' aria-describedby="loginError"' : '' ?>>
    </label>
    <label>Password
      <input type="password" name="password" required maxlength="128" autocomplete="current-password"<?= $error ? ' aria-describedby="loginError"' : '' ?>>
    </label>
    <button class="btn btn-primary btn-block btn-lg" type="submit">Sign in</button>
  </form>
  <p class="auth-foot">Staff and registered patients only. Sign-in attempts are recorded; five wrong passwords lock the account for <?= (int) config('password.lockout_minutes') ?> minutes.
  <?= is_https() ? '' : '<br><strong>This connection is not using HTTPS.</strong>' ?></p>
</div>
<?php render_footer();
