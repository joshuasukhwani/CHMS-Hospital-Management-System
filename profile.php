<?php
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();

if (is_post()) {
    verify_csrf();
    $action = post('action');
    if ($action === 'primary_gmail' && uid() === 1) {
        $enable = post('gmail_otp') === '1';
        $email = post('email');
        $sender = gmail_sender();
        if (!password_verify((string) ($_POST['password'] ?? ''), $user['password_hash'])) {
            flash('error', 'Current password is incorrect.');
        } elseif (!$enable) {
            unset($_SESSION['primary_setup']);
            q('UPDATE users SET gmail_otp_enabled=0, gmail_otp_digest=NULL WHERE user_id=1');
            audit_log('GMAIL_POLICY', 'users', 1, 'Primary Gmail OTP disabled');
            flash('success', 'Email verification is off. Authenticator is still required.');
        } elseif (!$sender || !is_string($email) || !gmail_destination($email) || strlen($email)>120) {
            flash('error', 'Configure the Gmail sender and enter a working email address first.');
        } elseif (!q('UPDATE users SET gmail_otp_sent=? WHERE user_id=1 AND gmail_otp_sent<=?', [time(), time()-60])->rowCount()) {
            flash('error', 'Wait 60 seconds before requesting another code.');
        } else {
            unset($_SESSION['primary_setup']);
            $code = sprintf('%06d', random_int(0, 999999));
            if (gmail_deliver($sender, $email, $code)) {
                $_SESSION['primary_setup'] = ['hash'=>password_hash($code, PASSWORD_DEFAULT), 'email'=>$email, 'expires'=>time()+300, 'tries'=>0];
                flash('success', 'Enter the code from your email to confirm this change.');
            } else flash('error', 'Email delivery failed. Your settings have not changed.');
        }
    } elseif ($action === 'confirm_primary' && uid() === 1 && isset($_SESSION['primary_setup'])) {
        $pending = &$_SESSION['primary_setup'];
        if (time() >= $pending['expires'] || ++$pending['tries'] > 5) {
            unset($_SESSION['primary_setup']);
            flash('error', 'Request a new code.');
        } elseif (password_verify((string) post('code'), $pending['hash'])) {
            $dest = $pending['email'];
            unset($_SESSION['primary_setup']);
            try {
                q('UPDATE users SET gmail_otp_enabled=1, email=?, gmail_otp_digest=NULL WHERE user_id=1', [$dest]);
                audit_log('GMAIL_POLICY', 'users', 1, 'Primary Gmail OTP enabled with verified email');
                flash('success', 'Email verified. Gmail OTP is now required in addition to your authenticator.');
            } catch (PDOException $ex) { flash('error', 'Could not save this email. Check that it is not already in use.'); }
        } else {
            if ($pending['tries'] >= 5) unset($_SESSION['primary_setup']);
            flash('error', 'Incorrect confirmation code.');
        }
    } elseif ($action === 'mfa_start') {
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
        if (in_array($user['role_name'], config('mfa_required_roles'), true) || can('users.manage') || can('auth.mfa')) {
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
    <p>Gmail OTP: <?= $user['gmail_otp_enabled'] ? 'Required at sign-in' : 'Off' ?></p>
    <?php if (uid() === 1): ?>
      <?php if (!gmail_sender()): ?><p class="small muted">Run Configure Gmail on this laptop to set up sending.</p><?php endif; ?>
      <?php if (isset($_SESSION['primary_setup'])): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="confirm_primary">
          <label>Six-digit email code<input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required></label>
          <button class="btn btn-primary">Confirm email and enable OTP</button>
        </form>
      <?php endif; ?>
      <details><summary>Gmail OTP settings</summary>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="primary_gmail">
          <label class="check"><input type="checkbox" name="gmail_otp" value="1"<?= checked((bool) $user['gmail_otp_enabled']) ?>> Require Gmail OTP at sign-in</label>
          <label>Account email<input type="email" name="email" maxlength="120" value="<?= e($user['email']) ?>"></label>
          <p class="hint">To enable, verify your inbox before the new address and setting take effect. Unchecking keeps the existing address.</p>
          <label>Current password<input type="password" name="password" autocomplete="current-password" required></label>
          <button class="btn">Save Gmail settings</button>
        </form>
      </details>
    <?php endif; ?>
    <?php if ($user['mfa_enabled']): ?>
      <p><?= badge('Active') ?> MFA is enabled on your account.</p>
      <?php if (!in_array($user['role_name'], config('mfa_required_roles'), true) && !can('users.manage') && !can('auth.mfa')): ?>
        <form method="post" class="inline-form"><?= csrf_field() ?>
          <input type="hidden" name="action" value="mfa_disable">
          <input type="password" name="password" aria-label="Confirm password" placeholder="Confirm password" required>
          <button class="btn btn-danger" type="submit">Disable MFA</button>
        </form>
      <?php else: ?><p class="small muted">Required for your role.</p><?php endif; ?>
    <?php elseif (!empty($_SESSION['profile_mfa_secret'])): ?>
      <p>Add this key to your authenticator app, then enter the code:</p>
      <div class="secret-box"><?= e(trim(chunk_split($_SESSION['profile_mfa_secret'], 4, ' '))) ?></div>
      <form method="post" class="inline-form"><?= csrf_field() ?>
        <input type="hidden" name="action" value="mfa_confirm">
        <input type="text" name="code" inputmode="numeric" maxlength="6" aria-label="Authenticator code" placeholder="123456" required>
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
  <table class="table table-stack"><thead><tr><th>When</th><th>Event</th><th>IP address</th></tr></thead><tbody>
  <?php foreach ($recent as $r): ?>
    <tr><td data-label="When"><?= e(fmt_date($r['created_at'], 'M d, Y g:i A')) ?></td><td data-label="Event"><?= e($r['action']) ?></td><td data-label="IP address"><?= e($r['ip_address']) ?></td></tr>
  <?php endforeach; ?>
  </tbody></table>
</div>
<?php render_footer();
