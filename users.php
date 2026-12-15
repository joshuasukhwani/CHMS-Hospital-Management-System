<?php
/**
 * Module 12: User and Role Management (account creation, approval, lockout, deactivation, password reset, MFA reset)
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
require_perm('users.manage');

$action = get('action', 'list');
$id = int_param('id');
// The installation creates its primary administrator with immutable user_id 1.
if ($id === 1) {
    deny('This account is managed through My Account.');
}
$senderReady = gmail_sender() !== null;
$errors = [];
$roles = rows('SELECT role_id, role_name FROM roles ORDER BY role_id');
$patientRole = (int) val("SELECT role_id FROM roles WHERE role_name = 'Patient'");

if (is_post()) {
    verify_csrf();
    $op = post('op');

    if ($op === 'save') {
        $v = new Validator($_POST);
        $v->required('email')->email('email')->max('email', 120)->required('role_id', 'Role')->integer('role_id', 1);
        $v->required('username')->regex('username', '/^[a-z0-9._-]{3,40}$/', 'Username: 3-40 chars, lowercase letters, numbers, dot, dash, underscore.');
        if (empty($v->errors['username']) && (int) val('SELECT COUNT(*) FROM users WHERE username = ? AND user_id <> ?', [post('username'), $id ?: 0])) {
            $v->errors['username'] = 'That username is already taken. Choose another.';
        }
        $gmail = post('gmail_otp') === '1' ? 1 : 0;
        $previous = $id ? row('SELECT email,gmail_otp_enabled FROM users WHERE user_id=?', [$id]) : null;
        if ($id && !$previous) deny('Account unavailable.');
        if ($gmail && (!$previous || !$previous['gmail_otp_enabled'] || $previous['email'] !== post('email'))) {
            if (!$senderReady) $v->errors['gmail_otp'] = 'Configure the Gmail sender before enabling this option.';
            elseif (!gmail_destination((string) post('email'))) $v->errors['email'] = 'Use a real inbox for Gmail OTP.';
        }
        $roleId = (int) post('role_id');
        $employeeId = null;
        $patientId = null;
        if ($roleId === $patientRole) {
            $patientId = (int) val('SELECT patient_id FROM patients WHERE patient_code = ?', [post('patient_code')]) ?: null;
            if (!$patientId) { $v->errors['patient_code'] = 'Patient accounts must be linked to an existing patient ID.'; }
        } else {
            $employeeId = int_param('employee_id') ?: null;
            if (!$employeeId) { $v->errors['employee_id'] = 'Staff accounts must be linked to an employee.'; }
        }
        if ($id === uid() && $roleId !== (int) $user['role_id']) {
            $v->errors['role_id'] = 'You cannot change your own role.';
        }
        if (!$v->fails()) {
            try {
                if ($id) {
                    $old = row('SELECT u.username, u.role_id, r.role_name FROM users u JOIN roles r ON r.role_id = u.role_id WHERE user_id = ?', [$id]);
                    q('UPDATE users SET username=?, email=?, role_id=?, employee_id=?, patient_id=?, gmail_otp_enabled=?, gmail_otp_digest=NULL WHERE user_id=? AND user_id<>1', [post('username'), post('email'), $roleId, $employeeId, $patientId, $gmail, $id]);
                    audit_log('UPDATE', 'users', $id, 'Account updated');
                    if ((int) $previous['gmail_otp_enabled'] !== $gmail) {
                        audit_log('GMAIL_POLICY', 'users', $id, $gmail ? 'Gmail OTP enabled' : 'Gmail OTP disabled');
                    }
                    $renamed = $old['username'] !== post('username');
                    if ($renamed) {
                        // earlier audit entries keep the old name: the log records who acted under which name at the time
                        audit_log('USERNAME_CHANGED', 'users', $id, 'Username changed from ' . $old['username'] . ' to ' . post('username'));
                        if ($id === uid()) { $_SESSION['username'] = post('username'); }
                    }
                    if ((int) $old['role_id'] !== $roleId) {
                        audit_log('ROLE_CHANGE', 'users', $id, 'Role changed from ' . $old['role_name'] . ' to ' . val('SELECT role_name FROM roles WHERE role_id = ?', [$roleId]));
                    }
                    flash('success', $renamed ? 'Account updated. This person now signs in as ' . post('username') . '.' : 'Account updated.');
                } else {
                    $temp = generate_temp_password();
                    $newId = in_tx(function () use ($temp, $roleId, $employeeId, $patientId, $gmail) {   // account and its first history row together
                        q('INSERT INTO users (username, email, password_hash, role_id, employee_id, patient_id, must_change_password, gmail_otp_enabled) VALUES (?,?,?,?,?,?,1,?)',
                            [post('username'), post('email'), hash_password($temp), $roleId, $employeeId, $patientId, $gmail]);
                        $newId = (int) db()->lastInsertId();
                        q('INSERT INTO password_history (user_id, password_hash) SELECT user_id, password_hash FROM users WHERE user_id = ?', [$newId]);
                        return $newId;
                    });
                    if ($gmail) audit_log('GMAIL_POLICY', 'users', $newId, 'Gmail OTP enabled');
                    audit_log('ACCOUNT_CREATED', 'users', $newId, 'Account ' . post('username') . ' created with role ' . val('SELECT role_name FROM roles WHERE role_id = ?', [$roleId]));
                    $_SESSION['temp_password'] = ['user' => post('username'), 'pw' => $temp];
                }
                redirect('users.php');
            } catch (PDOException $e) {
                $v->errors['username'] = db_error_message($e);
            }
        }
        $errors = $v->errors;
        $action = $id ? 'edit' : 'new';
    }

    if ($id && in_array($op, ['toggle', 'unlock', 'reset_password', 'reset_mfa'], true)) {
        $target = row('SELECT * FROM users WHERE user_id = ?', [$id]);
        if (!$target) { redirect('users.php'); }
        if ($op === 'toggle') {
            if ($id === uid()) {
                flash('error', 'You cannot deactivate your own account.');
            } elseif (!$target['is_active'] && $target['employee_id'] && val('SELECT status FROM employees WHERE employee_id = ?', [$target['employee_id']]) === 'Terminated') {
                // R04: activation is separate from unlocking, and a terminated employee's login stays off
                audit_log('ACTIVATION_REFUSED', 'users', $id, 'Refused to activate ' . $target['username'] . ': linked employee is terminated');
                flash('error', 'This account belongs to a terminated employee and cannot be activated. Change the employment record first if the person was re-hired.');
            } else {
                $to = $target['is_active'] ? 0 : 1;
                q('UPDATE users SET is_active = ? WHERE user_id = ?', [$to, $id]);
                audit_log($to ? 'ACCOUNT_ACTIVATED' : 'ACCOUNT_DEACTIVATED', 'users', $id, ($to ? 'Activated ' : 'Deactivated ') . $target['username']);
                flash('success', 'Account ' . ($to ? 'activated.' : 'deactivated.'));
            }
        }
        if ($op === 'unlock') {
            q('UPDATE users SET locked_until = NULL, failed_attempts = 0 WHERE user_id = ?', [$id]);
            audit_log('ACCOUNT_UNLOCKED', 'users', $id, 'Unlocked ' . $target['username'] . ' (activation unchanged)');
            flash('success', 'Account unlocked.' . ($target['is_active'] ? '' : ' It is still deactivated.'));
        }
        if ($op === 'reset_password') {
            $temp = generate_temp_password();
            set_password($id, $temp, true);
            audit_log('PASSWORD_RESET', 'users', $id, 'Admin reset password of ' . $target['username']);
            $_SESSION['temp_password'] = ['user' => $target['username'], 'pw' => $temp];
        }
        if ($op === 'reset_mfa') {
            q('UPDATE users SET mfa_enabled = 0, mfa_secret_enc = NULL WHERE user_id = ?', [$id]);
            audit_log('MFA_RESET', 'users', $id, 'MFA reset for ' . $target['username'] . ' (will re-enroll at next login if required)');
            flash('success', 'MFA reset.');
        }
        redirect('users.php');
    }
}

if ($action === 'new' || ($action === 'edit' && $id)) {
    $u = $id ? row('SELECT u.*, p.patient_code FROM users u LEFT JOIN patients p ON p.patient_id = u.patient_id WHERE u.user_id = ?', [$id]) : [];
    $emps = rows("SELECT e.employee_id, CONCAT(e.last_name, ', ', e.first_name, ' — ', e.position) AS label FROM employees e
                  LEFT JOIN users u ON u.employee_id = e.employee_id WHERE e.status <> 'Terminated' AND (u.user_id IS NULL OR u.user_id = ?) ORDER BY e.last_name", [$id]);
    $formRoles = rows("SELECT r.role_id, r.role_name, r.description,
                        EXISTS(SELECT 1 FROM role_permissions rp JOIN permissions p ON p.permission_id = rp.permission_id
                               WHERE rp.role_id = r.role_id AND p.perm_key = 'users.manage') AS manages_accounts,
                        EXISTS(SELECT 1 FROM role_permissions rp JOIN permissions p ON p.permission_id = rp.permission_id
                               WHERE rp.role_id = r.role_id AND p.perm_key = 'auth.mfa') AS requires_mfa
                       FROM roles r ORDER BY r.role_id");
    foreach ($formRoles as $i => $r) $formRoles[$i]['description'] = role_description($r);
    $roleMfa = [];
    foreach ($formRoles as $role) {
        $roleMfa[$role['role_id']] = mfa_required_for(
            ['role_name' => $role['role_name'], 'mfa_enabled' => $u['mfa_enabled'] ?? false],
            array_keys(array_filter(['users.manage' => $role['manages_accounts'], 'auth.mfa' => $role['requires_mfa']]))
        );
    }
    $selectedRoleId = (int) old('role_id', $u['role_id'] ?? 0);
    $selectedRole = array_column($formRoles, null, 'role_id')[$selectedRoleId] ?? null;
    $rolePrompt = 'Choose a role to see what this account can do.';
    render_header($id ? 'Edit account' : 'Create an account', '', [
        'back' => ['Users', 'users.php'],
        'sub' => $id ? 'Update access and contact details for this account.' : 'Set up sign-in for a staff member or patient.',
    ]);
    ?>
    <form method="post" class="account-form js-validate" novalidate>
      <?= csrf_field() ?><input type="hidden" name="op" value="save">
      <div class="account-form-fields">
        <section class="account-form-section" aria-labelledby="account-sign-in">
          <h2 id="account-sign-in"><?= icon('badge') ?> Sign-in details</h2>
          <div class="account-fields">
            <label>Username *
              <input name="username" required autocomplete="off" maxlength="40" pattern="[a-z0-9._\-]{3,40}" value="<?= e(old('username', $u['username'] ?? '')) ?>" aria-describedby="account-username-hint">
              <span class="hint" id="account-username-hint"><?= $id ? 'Changing it changes how this person signs in. Tell them the new username. 3–40 lowercase letters, numbers, periods, hyphens or underscores.' : '3–40 lowercase letters, numbers, periods, hyphens or underscores.' ?></span>
              <?= field_error($errors, 'username') ?>
            </label>
            <label>Email address *
              <input type="email" name="email" required maxlength="120" value="<?= e(old('email', $u['email'] ?? '')) ?>">
              <?= field_error($errors, 'email') ?>
            </label>
          </div>
          <label class="check"><input type="checkbox" name="gmail_otp" value="1"<?= checked(is_post() ? post('gmail_otp') === '1' : !empty($u['gmail_otp_enabled'])) ?> aria-describedby="gmailHelp"> Require Gmail OTP at sign-in</label>
          <p id="gmailHelp" class="hint"><?= $senderReady ? 'A code goes to this email address after any required authenticator check.' : 'Gmail sender setup is required before enabling email codes.' ?></p>
          <?= field_error($errors, 'gmail_otp') ?>
        </section>
        <section class="account-form-section" aria-labelledby="account-role-record">
          <h2 id="account-role-record"><?= icon('shield') ?> Role and clinic record</h2>
          <div class="account-fields">
            <label>Role *
              <select name="role_id" id="roleSelect" data-patient-role="<?= $patientRole ?>" required aria-describedby="account-role-description">
                <option value="" data-description="<?= e($rolePrompt) ?>">Choose a role</option>
                <?php foreach ($formRoles as $role): ?>
                <option value="<?= (int) $role['role_id'] ?>" data-description="<?= e($role['description']) ?>" data-requires-mfa="<?= $roleMfa[$role['role_id']] ? '1' : '0' ?>"<?= selected($role['role_id'], $selectedRoleId) ?>><?= e($role['role_name']) ?></option>
                <?php endforeach; ?>
              </select>
              <?= field_error($errors, 'role_id') ?>
            </label>
            <p class="account-record-prompt" id="account-record-prompt" hidden>Staff accounts use an employee record. Patient accounts use a patient ID.</p>
            <label class="js-staff">Linked employee *
              <select name="employee_id" aria-describedby="account-employee-hint"><?= options($emps, 'employee_id', 'label', old('employee_id', $u['employee_id'] ?? ''), 'Choose an employee') ?></select>
              <span class="hint" id="account-employee-hint"><?= $emps ? 'Connect this sign-in to the person’s existing employee record.' : 'No eligible employees are available. The employee needs a record that is available to link.' ?></span>
              <?= field_error($errors, 'employee_id') ?>
            </label>
            <label class="js-patient">Linked patient ID *
              <input name="patient_code" maxlength="20" placeholder="P-2026-00001" value="<?= e(old('patient_code', $u['patient_code'] ?? '')) ?>" aria-describedby="account-patient-hint">
              <span class="hint" id="account-patient-hint">Enter the code from the patient’s existing clinic record.</span>
              <?= field_error($errors, 'patient_code') ?>
            </label>
          </div>
        </section>
      </div>
      <aside class="account-form-guide" aria-labelledby="account-guide-title">
        <div class="account-role-preview">
          <h2 id="account-guide-title"><?= icon('shield') ?> Account access</h2>
          <div aria-live="polite" aria-atomic="true">
            <strong id="account-role-name"><?= e($selectedRole['role_name'] ?? 'Role permissions') ?></strong>
            <p id="account-role-description"><?= e($selectedRole['description'] ?? $rolePrompt) ?></p>
            <p class="account-role-mfa" id="account-role-mfa"<?= empty($roleMfa[$selectedRoleId]) ? ' hidden' : '' ?>><?= icon('check') ?> Authenticator required</p>
          </div>
        </div>
        <div class="account-form-note">
          <h3><?= icon($id ? 'shield' : 'clock') ?> <?= $id ? 'Changes to access' : 'First sign-in' ?></h3>
          <p><?= $id
              ? 'A role change takes effect on the user’s next action. Roles that can manage accounts must confirm with a fresh two-factor code.'
              : 'A temporary password is shown once after you create the account. Share it securely. The user must set a new password at their first sign-in.' ?></p>
        </div>
      </aside>
      <div class="account-form-actions">
        <a class="btn" href="<?= e(url('users.php')) ?>">Cancel</a>
        <button class="btn btn-primary" type="submit"><?= icon($id ? 'check' : 'plus') ?> <?= $id ? 'Save changes' : 'Create account' ?></button>
      </div>
    </form>
    <?php render_footer();
    exit;
}

$filters = [
    'all' => ['All accounts', '1=1'],
    'active' => ['Active', 'is_active = 1'],
    'locked' => ['Locked', 'locked_until > NOW()'],
    'inactive' => ['Inactive', 'is_active = 0'],
];
$search = get('q');
$search = is_string($search) ? $search : '';
$roleNames = array_column($roles, 'role_name', 'role_id');
$roleFilter = int_param('role_id');
$roleFilter = isset($roleNames[$roleFilter]) ? $roleFilter : 0;
$status = get('status', 'all');
$status = is_string($status) && isset($filters[$status]) ? $status : 'all';
$conditions = ['user_id <> 1'];
$params = [];
if ($search !== '') {
    $conditions[] = '(username LIKE ? OR email LIKE ? OR full_name LIKE ? OR role_name LIKE ?)';
    $params = array_fill(0, 4, '%' . $search . '%');
}
if ($roleFilter) {
    $conditions[] = 'role_name = ?';
    $params[] = $roleNames[$roleFilter];
}
$where = implode(' AND ', $conditions);
$counts = row("SELECT COUNT(*) AS `all`, SUM(is_active = 1) AS active,
    SUM(locked_until > NOW()) AS locked, SUM(is_active = 0) AS inactive
    FROM v_user_accounts WHERE $where", $params);
[$orderBy, $sortControl] = list_sort([
    'role' => ['Role', 'role_name', 'text'],
    'account' => ['Username', 'username', 'text'],
    'login' => ['Last sign-in', 'last_login_at', 'date'],
], 'username');
$list = rows("SELECT *, (SELECT g.gmail_otp_enabled FROM users g WHERE g.user_id=v_user_accounts.user_id) AS gmail_otp_enabled, (locked_until > NOW()) AS is_locked FROM v_user_accounts
    WHERE $where AND {$filters[$status][1]} ORDER BY $orderBy", $params);
$filterParams = array_filter(['q' => $search, 'role_id' => $roleFilter], static fn($v) => $v !== '' && $v !== 0);
if (is_string(get('sort')) && get('sort') !== '') $filterParams['sort'] = get('sort');
$temp = $_SESSION['temp_password'] ?? null;
unset($_SESSION['temp_password']);
render_header('User accounts', '', ['sub' => 'Manage sign-in access for clinic staff and patients.', 'actions' => '<a class="btn btn-primary" href="' . e(url('users.php?action=new')) . '">' . icon('plus') . 'Create account</a>']);
?>
<?php if ($temp): ?>
  <section class="users-temp alert alert-warning" aria-labelledby="temporary-password">
    <?= icon('shield') ?>
    <div><h2 id="temporary-password">Temporary password for <?= e($temp['user']) ?></h2>
      <code class="secret-inline"><?= e($temp['pw']) ?></code>
      <p>Copy it now and share it securely. The user must change it at their first sign-in.</p>
    </div>
  </section>
<?php endif; ?>
<section class="panel users-directory" aria-label="Account directory">
  <div class="list-bar">
  <nav class="users-status" aria-label="Account status">
    <?php foreach ($filters as $key => [$label]):
        $query = http_build_query($filterParams + ($key === 'all' ? [] : ['status' => $key])); ?>
      <a href="<?= e(url('users.php' . ($query !== '' ? '?' . $query : ''))) ?>"<?= $key === $status ? ' aria-current="page"' : '' ?>>
        <span><?= e($label) ?></span><strong><?= (int) $counts[$key] ?></strong>
      </a>
    <?php endforeach; ?>
  </nav>
  <form class="users-filters" method="get" aria-label="Find accounts">
    <?php if ($status !== 'all'): ?><input type="hidden" name="status" value="<?= e($status) ?>"><?php endif; ?>
    <label>
      <span>Search accounts</span>
      <span class="users-search"><?= icon('search') ?><input type="search" name="q" value="<?= e($search) ?>" placeholder="Name, username or email"></span>
    </label>
    <label><span>Role</span><select name="role_id"><?= options($roles, 'role_id', 'role_name', $roleFilter, 'All roles') ?></select></label>
    <?= $sortControl ?>
    <button class="btn" type="submit">Search</button>
    <?php if ($filterParams || $status !== 'all'): ?><a class="users-clear list-clear" href="<?= e(url('users.php')) ?>">Clear</a><?php endif; ?>
  </form>
  </div>
  <?php if (!$list): ?>
    <?= empty_state('No accounts found', 'Try a different search or change the account filters.') ?>
  <?php else: ?>
  <div class="table-wrap"><table class="table table-stack users-table"><thead><tr>
    <th scope="col">Account</th><th scope="col">Role</th><th scope="col">Access</th><th scope="col">Last sign-in</th><th scope="col" class="text-right">Actions</th>
  </tr></thead><tbody>
  <?php foreach ($list as $u):
      $locked = (bool) $u['is_locked'];
      $ownAccount = (int) $u['user_id'] === uid();
      $name = trim($u['full_name'] ?? '');
      $displayName = $name !== '' ? $name : $u['username'];
      $nameParts = preg_split('/\s+/u', $displayName, -1, PREG_SPLIT_NO_EMPTY);
      $initials = mb_strtoupper(mb_substr($nameParts[0] ?? '', 0, 1) . (count($nameParts) > 1 ? mb_substr(end($nameParts), 0, 1) : ''));
      $editUrl = url('users.php?action=edit&id=' . $u['user_id']);
      $operations = array_filter([
          $locked ? ['unlock', 'Unlock account', ''] : null,
          ['reset_password', 'Reset password', 'Generate a new temporary password?'],
          $u['mfa_enabled'] ? ['reset_mfa', 'Reset two-factor sign-in', 'Reset two-factor sign-in for this user?'] : null,
          !$ownAccount ? ['toggle', $u['is_active'] ? 'Deactivate account' : 'Activate account', $u['is_active'] ? 'Deactivate this account?' : ''] : null,
      ]);
      ?>
    <tr>
      <td class="users-identity">
        <a href="<?= e($editUrl) ?>" class="users-person">
          <span class="users-avatar" aria-hidden="true"><?= e($initials) ?></span>
          <span><strong><?= e($displayName) ?></strong>
            <?php if ($name !== '' || $ownAccount): ?><small><?= $name !== '' ? e($u['username']) : '' ?><?= $ownAccount ? ($name !== '' ? ' · ' : '') . 'You' : '' ?></small><?php endif; ?>
          </span>
        </a>
      </td>
      <td data-label="Role"><span class="users-role"><?= e($u['role_name']) ?></span></td>
      <td data-label="Access">
        <span class="users-badges"><?= badge($u['is_active'] ? 'Active' : 'Inactive') ?> <?= $locked ? badge('Locked') : '' ?></span>
        <span class="users-two-factor<?= $u['mfa_enabled'] ? ' is-enrolled' : '' ?>"><?= $u['mfa_enabled'] ? icon('shield') . 'Authenticator on' : 'Authenticator not enrolled' ?></span>
        <?php if ($u['gmail_otp_enabled']): ?><span class="users-two-factor is-enrolled"><?= icon('shield') ?>Gmail OTP required</span><?php endif; ?>
      </td>
      <td data-label="Last sign-in">
        <?php if ($u['last_login_at']): ?>
          <span class="users-sign-in"><?= e(fmt_date($u['last_login_at'], 'M j, Y')) ?><small><?= e(fmt_date($u['last_login_at'], 'g:i A')) ?></small></span>
        <?php else: ?><span class="muted">Never signed in</span><?php endif; ?>
      </td>
      <td class="text-right actions-cell">
        <details class="user-actions">
          <summary><span>Manage<span class="sr-only"> <?= e($u['username']) ?></span></span></summary>
          <div class="users-action-list">
            <a class="btn btn-sm btn-ghost" href="<?= e($editUrl) ?>">Edit account</a>
            <?php foreach ($operations as [$op, $label, $confirm]): ?>
              <form method="post" action="<?= e(url('users.php?id=' . $u['user_id'])) ?>"<?= $confirm ? ' data-confirm="' . e($confirm) . '"' : '' ?>>
                <?= csrf_field() ?><input type="hidden" name="op" value="<?= e($op) ?>"><button class="btn btn-sm btn-ghost<?= $op === 'toggle' && $u['is_active'] ? ' users-deactivate' : '' ?>" type="submit"><?= e($label) ?></button>
              </form>
            <?php endforeach; ?>
            <?php if ($locked && !$u['is_active']): ?><p>Unlocking clears failed sign-ins. The account stays inactive.</p><?php endif; ?>
            <p>Password updated <?= e(fmt_date($u['password_changed_at'])) ?></p>
          </div>
        </details>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <div class="list-foot"><div class="pager"><span class="muted"><?= count($list) ?> <?= count($list) === 1 ? 'account' : 'accounts' ?></span></div></div>
  <?php endif; ?>
</section>
<?php render_footer();
