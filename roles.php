<?php
/**
 * Role permission editor and access comparison. Every change is audited.
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
require_perm('users.manage');

$roles = rows('SELECT * FROM roles ORDER BY role_id');
$perms = rows('SELECT * FROM permissions ORDER BY perm_key');
$matrix = [];
foreach (rows('SELECT role_id, permission_id FROM role_permissions') as $rp) {
    $matrix[$rp['role_id']][$rp['permission_id']] = true;
}

foreach ($roles as $r) {
    foreach ($perms as $p) {
        $rule = fixed_role_grant($r['role_name'], $p['perm_key']);
        if ($rule === true) $matrix[$r['role_id']][$p['permission_id']] = true;
        if ($rule === false) unset($matrix[$r['role_id']][$p['permission_id']]);
    }
}

if (is_post()) {
    verify_csrf();
    $roleId = int_param('role_id');
    $role = row('SELECT * FROM roles WHERE role_id = ?', [$roleId]);
    if (!$role) { redirect('roles.php'); }
    $new = array_map('intval', (array) ($_POST['perm'] ?? []));
    $validIds = array_map('intval', array_column($perms, 'permission_id'));
    $new = array_values(array_intersect($new, $validIds));

    foreach ($perms as $p) {
        $rule = fixed_role_grant($role['role_name'], $p['perm_key']);
        $id = (int) $p['permission_id'];
        if ($rule === true && !in_array($id, $new, true)) $new[] = $id;
        if ($rule === false) $new = array_values(array_diff($new, [$id]));
    }

    // lock-out protection: the administrator role always keeps users.manage
    $um = (int) val("SELECT permission_id FROM permissions WHERE perm_key = 'users.manage'");
    if ($role['role_name'] === 'System Administrator' && !in_array($um, $new, true)) {
        $new[] = $um;
        flash('warning', 'users.manage cannot be removed from System Administrator (lock-out protection).');
    }
    $old = array_keys($matrix[$roleId] ?? []);
    $added = array_diff($new, $old);
    $removed = array_diff($old, $new);
    $keys = array_column($perms, 'perm_key', 'permission_id');

    $pdo = db();
    $pdo->beginTransaction();
    q('DELETE FROM role_permissions WHERE role_id = ?', [$roleId]);
    foreach ($new as $pid) {
        q('INSERT INTO role_permissions (role_id, permission_id) VALUES (?, ?)', [$roleId, $pid]);
    }
    $pdo->commit();
    if ($added || $removed) {
        audit_log('PERMISSION_CHANGE', 'roles', $roleId, $role['role_name'] . ' | added: ' . implode(',', array_map(fn($i) => $keys[$i], $added))
            . ' | removed: ' . implode(',', array_map(fn($i) => $keys[$i], $removed)));
    }
    flash('success', 'Permissions for ' . $role['role_name'] . ' saved.');
    redirect('roles.php?role=' . $roleId);
}

$rolesById = array_column($roles, null, 'role_id');
$selected = $rolesById[int_param('role')] ?? $roles[0];
$sel = (int) $selected['role_id'];
$granted = $matrix[$sel] ?? [];
$accounts = array_column(rows('SELECT role_id, COUNT(*) AS total FROM users WHERE user_id <> 1 GROUP BY role_id'), 'total', 'role_id');
$groupNames = [
    'Accounts & security' => ['users', 'auth', 'audit', 'system', 'dashboard'],
    'Patients & appointments' => ['patients', 'portal', 'appointments'],
    'Clinical care' => ['consultations', 'lab', 'prescriptions'],
    'Billing & inventory' => ['billing', 'payments', 'medicines'],
    'Clinic management' => ['doctors', 'employees', 'reports'],
];
$namespaceGroup = [];
foreach ($groupNames as $heading => $namespaces) {
    foreach ($namespaces as $namespace) {
        $namespaceGroup[$namespace] = $heading;
    }
}
$groups = array_fill_keys(array_keys($groupNames), []);
foreach ($perms as $permission) {
    $namespace = explode('.', $permission['perm_key'], 2)[0];
    $groups[$namespaceGroup[$namespace] ?? 'Other permissions'][] = $permission;
}
$groups = array_filter($groups);
$groupCounts = array_map(
    fn($permissions) => count(array_intersect_key($granted, array_column($permissions, null, 'permission_id'))),
    $groups
);
$openGroup = $groupCounts ? array_search(max($groupCounts), $groupCounts, true) : null;
render_header('Roles & permissions', '', ['sub' => 'Choose a role to review and edit what its accounts can access.']);
?>
<div class="role-workspace">
  <details class="role-picker" data-open-wide>
    <summary><span>Roles</span><small><?= e($selected['role_name']) ?></small></summary>
    <nav aria-label="Choose role">
      <ul>
        <?php foreach ($roles as $role):
            $rid = (int) $role['role_id'];
            $accountCount = (int) ($accounts[$rid] ?? 0); ?>
          <li><a href="<?= e(url('roles.php?role=' . $rid)) ?>"<?= $rid === $sel ? ' aria-current="page"' : '' ?>>
            <span><strong><?= e($role['role_name']) ?></strong><small><?= $accountCount ?> <?= $accountCount === 1 ? 'account' : 'accounts' ?></small></span>
            <span class="role-arrow" aria-hidden="true">›</span>
          </a></li>
        <?php endforeach; ?>
      </ul>
      <a class="role-compare-link" href="#compare-roles"><?= icon('list') ?> Compare all roles</a>
    </nav>
  </details>

  <form method="post" class="role-editor" aria-labelledby="selected-role-title">
    <?= csrf_field() ?><input type="hidden" name="role_id" value="<?= $sel ?>">
    <div class="role-profile">
      <div>
        <h2 id="selected-role-title"><?= e($selected['role_name']) ?></h2>
        <?php if ($selected['description']): ?><p><?= e(role_description($selected)) ?></p><?php endif; ?>
      </div>
      <span class="role-grant-count"><strong><?= count($granted) ?></strong> saved permissions</span>
    </div>
    <div class="role-groups">
      <?php foreach ($groups as $heading => $permissions): ?>
        <details class="role-group"<?= $heading === $openGroup ? ' open' : '' ?>>
          <summary><span><?= e($heading) ?></span><small><?= $groupCounts[$heading] ?> of <?= count($permissions) ?> saved</small></summary>
          <div class="role-permissions">
            <?php foreach ($permissions as $permission):
                $pid = (int) $permission['permission_id'];
                $rule = fixed_role_grant($selected['role_name'], $permission['perm_key']);
                $protected = $selected['role_name'] === 'System Administrator' && $permission['perm_key'] === 'users.manage'; ?>
              <label class="role-permission">
                <input type="checkbox" name="perm[]" value="<?= $pid ?>"<?= checked($rule ?? (isset($granted[$pid]) || $protected)) ?><?= ($protected || $rule !== null) ? ' disabled' : '' ?>>
                <span><?= e($permission['description']) ?></span>
                <?php if ($rule !== null): ?><span class="role-required"><?= $rule ? 'Staff dashboard' : 'Unavailable for this role' ?></span><?php endif; ?>
                <?php if ($protected): ?><span class="role-required" id="required-permission">Required to keep administrator access</span><?php endif; ?>
              </label>
              <?php if ($protected): ?><input type="hidden" name="perm[]" value="<?= $pid ?>"><?php endif; ?>
            <?php endforeach; ?>
          </div>
        </details>
      <?php endforeach; ?>
    </div>
    <div class="role-save">
      <p>Changes take effect on the next request. Account management requires two-factor authentication.</p>
      <button class="btn btn-primary" type="submit" data-confirm="Save these permissions for <?= e($selected['role_name']) ?>? This is recorded in Audit logs."><?= icon('check') ?><span>Save permissions</span></button>
    </div>
  </form>
</div>

<details class="card role-comparison" id="compare-roles">
  <summary>Compare all roles</summary>
  <p class="small muted">A check marks a permission granted to that role.</p>
  <div class="table-wrap" tabindex="0" role="region" aria-label="Permission comparison across roles">
    <table class="table matrix">
      <thead><tr><th scope="col">Permission</th><?php foreach ($roles as $role): ?><th scope="col" class="<?= (int) $role['role_id'] === $sel ? 'role-comp-selected' : '' ?>"><?= e($role['role_name']) ?></th><?php endforeach; ?></tr></thead>
      <tbody>
        <?php foreach ($perms as $permission): ?>
          <tr><th scope="row"><?= e($permission['description']) ?></th>
            <?php foreach ($roles as $role):
                $allowed = isset($matrix[$role['role_id']][$permission['permission_id']]); ?>
              <td class="text-center<?= (int) $role['role_id'] === $sel ? ' role-comp-selected' : '' ?>">
                <span aria-hidden="true"><?= $allowed ? '✓' : '—' ?></span><span class="sr-only"><?= $allowed ? 'Granted' : 'No access' ?></span>
              </td>
            <?php endforeach; ?>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</details>
<?php render_footer();
