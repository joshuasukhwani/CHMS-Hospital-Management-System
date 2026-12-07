<?php
/**
 * Second login step: TOTP verification, or first-time MFA enrollment for roles that require it.
 */
require __DIR__ . '/includes/bootstrap.php';

$pendingId = (int) ($_SESSION['mfa_pending'] ?? 0);
if (!$pendingId || time() - ($_SESSION['mfa_started'] ?? 0) > 300) {
    unset($_SESSION['mfa_pending']);
    redirect('login.php?m=timeout');
}
$user = load_user($pendingId);
if (!$user || !$user['is_active']) {
    end_session();
    redirect('login.php?m=disabled');
}

$enrolling = !$user['mfa_enabled'];
if ($enrolling && empty($_SESSION['mfa_setup_secret'])) {
    $_SESSION['mfa_setup_secret'] = totp_new_secret();
}
$secret = $enrolling ? $_SESSION['mfa_setup_secret'] : decrypt_value($user['mfa_secret_enc']);
$error = '';

if (is_post()) {
    verify_csrf();
    if (isset($_POST['cancel'])) {
        end_session();
        redirect('login.php');
    }
    $_SESSION['mfa_tries'] = ($_SESSION['mfa_tries'] ?? 0) + 1;
    if ($_SESSION['mfa_tries'] > 5) {
        audit_log('MFA_FAILED', 'auth', $user['user_id'], 'Too many wrong MFA codes - login cancelled', (int) $user['user_id'], $user['username']);
        end_session();
        redirect('login.php?m=invalid');
    }
    if ($secret && totp_verify($secret, post('code'))) {
        if ($enrolling) {
            q('UPDATE users SET mfa_enabled = 1, mfa_secret_enc = ? WHERE user_id = ?', [encrypt_value($secret), $user['user_id']]);
            audit_log('MFA_ENABLED', 'auth', $user['user_id'], 'MFA enrolled at login', (int) $user['user_id'], $user['username']);
        }
        complete_login($user);
        redirect('index.php');
    }
    audit_log('MFA_FAILED', 'auth', $user['user_id'], 'Wrong MFA code', (int) $user['user_id'], $user['username']);
    $error = 'Invalid code. Make sure your phone time is correct and try again.';
}

render_header('Two-factor authentication');
$stepUp = ($_SESSION['mfa_reason'] ?? '') === 'stepup';
?>
<div class="auth-card">
  <div class="auth-brand"><svg class="brand-mark" aria-hidden="true" focusable="false"><use href="<?= e(url('assets/img/icons.svg#mark')) ?>"></use></svg><div><strong><?= e(config('app_name')) ?></strong><small><?= e($user['username']) ?></small></div></div>
  <h1><?= $enrolling ? 'Set up two-factor authentication' : ($stepUp ? 'Confirm it is you' : 'Two-factor authentication') ?></h1>
  <?php if ($stepUp): ?><div class="alert alert-info" role="status"><?= icon('shield') ?><div>Your role or permissions changed (now <strong><?= e($user['role_name']) ?></strong>). Enter a fresh code to continue with the new access.</div></div><?php endif; ?>
  <?php if ($error): ?><div class="alert alert-error" role="alert" id="mfaError"><?= icon('alert') ?><div><?= e($error) ?></div></div><?php endif; ?>
  <?php if ($enrolling): ?>
    <p>Your role (<strong><?= e($user['role_name']) ?></strong>) requires a second sign-in step. Open <strong>Google Authenticator</strong>,
       <strong>Microsoft Authenticator</strong> or <strong>Authy</strong>, and scan this QR code:</p>
    <p class="text-center"><img src="<?= e(totp_qr_data_uri(totp_uri($secret, $user['username']))) ?>" width="220" height="220" alt="QR code for setting up two-factor authentication"></p>
    <p class="small">Can't scan? Choose <em>Enter a setup key</em> and type it (it never contains 0 or 1, so O and I are letters):</p>
    <div class="secret-box" data-setup-key><?= e(trim(chunk_split($secret, 4, ' '))) ?></div>
    <p class="small muted">Account: <?= e($user['username']) ?> · Type: Time based · Issuer: <?= e(config('app_name')) ?></p>
    <details class="small"><summary>otpauth link</summary><code class="wrap"><?= e(totp_uri($secret, $user['username'])) ?></code></details>
  <?php else: ?>
    <p>Enter the 6-digit code from your authenticator app.</p>
  <?php endif; ?>
  <form method="post" autocomplete="off">
    <?= csrf_field() ?>
    <label>6-digit code
      <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="\d{6}" maxlength="6" required autofocus<?= $error ? ' aria-describedby="mfaError" aria-invalid="true"' : '' ?>>
    </label>
    <button class="btn btn-primary btn-block" type="submit"><?= $enrolling ? 'Verify & enable' : 'Verify' ?></button>
  </form>
  <form method="post"><?= csrf_field() ?><button class="btn btn-ghost btn-block" name="cancel" value="1" type="submit">Cancel</button></form>
</div>
<?php render_footer();
