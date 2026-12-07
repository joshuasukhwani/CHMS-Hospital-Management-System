<?php
require __DIR__ . '/includes/bootstrap.php';
$user = require_login(true);
$forced = password_change_required($user);
$errors = [];

if (is_post()) {
    verify_csrf();
    $current = (string) ($_POST['current_password'] ?? '');
    $new = (string) ($_POST['new_password'] ?? '');
    $confirm = (string) ($_POST['confirm_password'] ?? '');

    if (!password_verify($current, $user['password_hash'])) {
        $errors[] = 'Current password is incorrect.';
        audit_log('PASSWORD_CHANGE_FAILED', 'auth', $user['user_id'], 'Wrong current password');
    }
    if ($new !== $confirm) {
        $errors[] = 'New password and confirmation do not match.';
    }
    if (!$errors) {
        $errors = password_problems($new, (int) $user['user_id'], $user['username']);
    }
    if (!$errors) {
        set_password((int) $user['user_id'], $new);
        audit_log('PASSWORD_CHANGED', 'auth', $user['user_id'], 'User changed own password');
        session_regenerate_id(true);
        flash('success', 'Password changed successfully.');
        redirect('index.php');
    }
}

render_header('Change password', '', ['back' => $forced ? [] : ['My account', 'profile.php']]);
$p = config('password');
?>
<div class="panel narrow card">
  <?php if ($forced): ?>
    <div class="alert alert-warning">You must change your password before continuing
      (<?= $user['must_change_password'] ? 'temporary password' : 'password older than ' . (int) $p['expire_days'] . ' days' ?>).</div>
  <?php endif; ?>
  <?php if ($errors): ?><div class="alert alert-error" role="alert" id="pwErrors"><?= icon('alert') ?><div><strong>Password not changed.</strong><ul><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div></div><?php endif; ?>
  <form method="post" class="js-validate" novalidate>
    <?= csrf_field() ?>
    <label>Current password <input type="password" name="current_password" required autocomplete="current-password"></label>
    <label>New password <input type="password" name="new_password" required minlength="<?= (int) $p['min_length'] ?>" data-strength="1" autocomplete="new-password"></label>
    <div class="strength" id="strength"></div>
    <label>Confirm new password <input type="password" name="confirm_password" required data-match="new_password" autocomplete="new-password"></label>
    <ul class="policy small muted">
      <li>At least <?= (int) $p['min_length'] ?> characters, with uppercase, lowercase, number and symbol</li>
      <li>Cannot reuse your last <?= (int) $p['history'] ?> passwords; must not contain your username</li>
      <li>Expires every <?= (int) $p['expire_days'] ?> days</li>
    </ul>
    <button class="btn btn-primary" type="submit">Change password</button>
    <?php if (!$forced): ?><a class="btn" href="<?= e(url('profile.php')) ?>">Cancel</a><?php endif; ?>
  </form>
</div>
<?php render_footer();
