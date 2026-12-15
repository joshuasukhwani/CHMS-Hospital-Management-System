<?php
require __DIR__ . '/includes/bootstrap.php';
$pending = $_SESSION['gmail'] ?? [];
if (!empty($_SESSION['uid'])) redirect('index.php');
if (!$pending || time() - $pending['start'] >= 600) {
    unset($_SESSION['gmail']);
    redirect('login.php?m=timeout');
}
$user = load_user($pending['id']);
if (!$user || !$user['is_active'] || strtotime($user['locked_until'] ?? '') > time()
    || !$user['gmail_otp_enabled'] || !hash_equals($pending['stamp'], gmail_stamp($user))) {
    end_session();
    redirect('login.php?m=invalid');
}
$error = $pending['error'] ?? '';
unset($_SESSION['gmail']['error']);
if (is_post()) {
    verify_csrf();
    if (isset($_POST['cancel'])) {
        end_session();
        redirect('login.php');
    }
    if (isset($_POST['resend'])) {
        $_SESSION['gmail']['error'] = gmail_send_code($user);
        redirect('gmail_otp.php');
    }
    $code = post('code');
    if (is_string($code) && gmail_verify($user, $code)) {
        gmail_audit($user, 'GMAIL_VERIFIED');
        unset($_SESSION['gmail']);
        finish_verified_login($user);
        redirect('index.php');
    }
    gmail_audit($user, 'GMAIL_FAILED');
    if (++$_SESSION['gmail']['attempts'] >= 5) {
        end_session();
        redirect('login.php?m=otp');
    }
    $error = 'Invalid or expired code. Use the latest email or request a new code.';
}
$remaining = max(0, (int) $user['gmail_otp_sent'] + 60 - time());
$address = explode('@', $user['email'], 2);
$masked = substr($address[0], 0, 1) . '***@' . ($address[1] ?? '');
render_header('Email verification');
auth_frame_open();
?>
<h1><?= empty($_SESSION['gmail']['nonce']) ? 'Email verification' : 'Check your email' ?></h1>
<?php if ($error): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if (!empty($_SESSION['gmail']['nonce'])): ?>
<p class="login-lead">Enter the six-digit code sent to <strong><?= e($masked) ?></strong>. It expires in five minutes.</p>
<form method="post">
  <?= csrf_field() ?>
  <label>Email code<input class="login-code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" required autofocus></label>
  <button type="submit" class="btn btn-primary btn-block btn-lg">Verify and sign in</button>
</form>
<?php else: ?><p>Request a new code for <?= e($masked) ?> to continue.</p><?php endif; ?>
<form method="post" class="form-actions">
  <?= csrf_field() ?>
  <button type="submit" class="btn" name="resend" value="1" data-resend-delay="<?= $remaining ?>">Resend code</button>
  <button type="submit" class="btn btn-ghost" name="cancel" value="1">Back to sign in</button>
</form>
<p class="small muted">Wait 60 seconds between requests. Five incorrect attempts end this sign-in.</p>
<?php auth_frame_close(); render_footer();
