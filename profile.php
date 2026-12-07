<?php
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();

if (is_post()) {
    verify_csrf();
    $action = post('action');
    if ($action === 'mfa_start') {
        $_SESSION['profile_mfa_secret'] = totp_new_secret();
    } elseif ($action === 'mfa_confirm' && !empty($_SESSION['profile_mfa_secret'])) {
        if (totp_verify($_SESSION['profile_mfa_secret'], post('code'))) {
            q('UPDATE users SET mfa_enabled = 1, mfa_secret_enc = ? WHERE user_id = ?', [encrypt_value($_SESSION['profile_mfa_secret']), $user['user_id']]);
            unset($_SESSION['profile_mfa_secret']);
            audit_log('MFA_ENABLED', 'auth', $user['user_id'], 'User enabled MFA from profile');
            flash('success', 'Two-factor authentication enabled.');
        } else {
            flash('error', 'Invalid code, try again.');
        }
    } elseif ($action === 'mfa_disable') {
        if (in_array($user['role_name'], config('mfa_required_roles'), true) || can('users.manage')) {
            flash('error', 'MFA is mandatory for your role and cannot be disabled.');
        } elseif (password_verify((string) ($_POST['password'] ?? ''), $user['password_hash'])) {
            q('UPDATE users SET mfa_enabled = 0, mfa_secret_enc = NULL WHERE user_id = ?', [$user['user_id']]);
            audit_log('MFA_DISABLED', 'auth', $user['user_id'], 'User disabled MFA');
            flash('success', 'Two-factor authentication disabled.');
        } else {
            flash('error', 'Password is incorrect.');
        }
    }
    redirect('profile.php');
}

$recent = rows("SELECT action, ip_address, created_at FROM audit_logs WHERE user_id = ? AND module = 'auth' ORDER BY log_id DESC LIMIT 8", [$user['user_id']]);
$expires = strtotime($user['password_changed_at'] . ' +' . (int) config('password.expire_days') . ' days');
render_header('My account', '', ['sub' => $user['role_name'] . ', signed in as ' . $user['username']]);
?>
<div class="grid-2">
  <div class="card">
    <h3>Account</h3>
    <dl class="dl">
      <dt>Name</dt><dd><?= e($user['full_name']) ?></dd>
      <dt>Username</dt><dd><?= e($user['username']) ?></dd>
      <dt>Email</dt><dd><?= e($user['email']) ?></dd>
      <dt>Role</dt><dd><?= e($user['role_name']) ?></dd>
      <dt>Last login</dt><dd><?= e(fmt_date($user['last_login_at'], 'M d, Y g:i A')) ?></dd>
      <dt>Password expires</dt><dd><?= e(date('M d, Y', $expires)) ?></dd>
    </dl>
    <a class="btn btn-primary" href="<?= e(url('change_password.php')) ?>">Change password</a>
  </div>

  <div class="card">
    <h3>Two-factor authentication</h3>
    <?php if ($user['mfa_enabled']): ?>
      <p><?= badge('Active') ?> MFA is enabled on your account.</p>
      <?php if (!in_array($user['role_name'], config('mfa_required_roles'), true) && !can('users.manage')): ?>
        <form method="post" class="inline-form"><?= csrf_field() ?>
          <input type="hidden" name="action" value="mfa_disable">
          <input type="password" name="password" placeholder="Confirm password" required>
          <button class="btn btn-danger" type="submit">Disable MFA</button>
        </form>
      <?php else: ?><p class="small muted">Required for your role.</p><?php endif; ?>
    <?php elseif (!empty($_SESSION['profile_mfa_secret'])): ?>
      <p>Add this key to your authenticator app, then enter the code:</p>
      <div class="secret-box"><?= e(trim(chunk_split($_SESSION['profile_mfa_secret'], 4, ' '))) ?></div>
      <form method="post" class="inline-form"><?= csrf_field() ?>
        <input type="hidden" name="action" value="mfa_confirm">
        <input type="text" name="code" inputmode="numeric" maxlength="6" placeholder="123456" required>
        <button class="btn btn-primary" type="submit">Verify</button>
      </form>
    <?php else: ?>
      <p>Add a second layer of protection using an authenticator app.</p>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="mfa_start"><button class="btn btn-primary" type="submit">Enable MFA</button></form>
    <?php endif; ?>
  </div>
</div>

<div class="card">
  <h3>Recent sign-in activity</h3>
  <table class="table"><thead><tr><th>When</th><th>Event</th><th>IP address</th></tr></thead><tbody>
  <?php foreach ($recent as $r): ?>
    <tr><td><?= e(fmt_date($r['created_at'], 'M d, Y g:i A')) ?></td><td><?= e($r['action']) ?></td><td><?= e($r['ip_address']) ?></td></tr>
  <?php endforeach; ?>
  </tbody></table>
</div>
<?php render_footer();
