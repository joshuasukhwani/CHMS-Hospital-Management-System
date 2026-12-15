<?php
/**
 * Employee records. Terminating an employee automatically deactivates the linked user account (DB trigger).
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
require_perm('employees.manage');

const EMP_STATUS = ['Active', 'On Leave', 'Terminated'];
const DEPARTMENTS = ['Administration', 'Medical', 'Nursing', 'Front Office', 'Pharmacy', 'Finance', 'Laboratory', 'IT'];
$action = get('action', 'list');
$id = int_param('id');
$errors = [];
if ($id && val('SELECT 1 FROM users WHERE user_id=1 AND employee_id=?', [$id])) {
    deny('This employee record is protected.');
}

if (is_post()) {
    verify_csrf();
    $v = new Validator($_POST);
    $v->required('first_name')->max('first_name', 60)->required('last_name')->max('last_name', 60)
      ->required('position')->max('position', 60)->required('department')->in('department', DEPARTMENTS)
      ->phone('contact_no')->email('email')->required('hire_date', 'Hire date')->date('hire_date', true)
      ->required('status')->in('status', EMP_STATUS);
    if ($v->fails()) {
        $errors = $v->errors;
        $action = $id ? 'edit' : 'new';
    } else {
        $data = [post('first_name'), post('last_name'), post('position'), post('department'), nullable(post('contact_no')),
                 nullable(post('email')), post('hire_date'), post('status')];
        try {
            if ($id) {
                $old = val('SELECT status FROM employees WHERE employee_id = ?', [$id]);
                $data[] = $id;
                q('UPDATE employees SET first_name=?, last_name=?, position=?, department=?, contact_no=?, email=?, hire_date=?, status=? WHERE employee_id=?', $data);
                audit_log('UPDATE', 'employees', $id, 'Employee updated' . ($old !== post('status') ? " (status $old → " . post('status') . ')' : ''));
                if (post('status') === 'Terminated' && $old !== 'Terminated') {
                    flash('warning', 'Employee terminated. Linked user account was deactivated automatically.');
                }
            } else {
                q('INSERT INTO employees (first_name, last_name, position, department, contact_no, email, hire_date, status) VALUES (?,?,?,?,?,?,?,?)', $data);
                $id = (int) db()->lastInsertId();
                audit_log('CREATE', 'employees', $id, 'Employee added');
            }
            flash('success', 'Employee saved.');
            redirect('employees.php');
        } catch (PDOException $e) {
            $errors['email'] = db_error_message($e);
            $action = $id ? 'edit' : 'new';
        }
    }
}

if ($action === 'new' || $action === 'edit') {
    $r = $id ? row('SELECT * FROM employees WHERE employee_id = ?', [$id]) : [];
    $f = fn($k, $d = '') => e(old($k, $r[$k] ?? $d));
    render_header($id ? 'Edit employee' : 'Add an employee', '', ['back' => ['Employees', 'employees.php']]);
    ?>
    <form method="post" class="card js-validate" novalidate>
      <?= csrf_field() ?>
      <div class="form-grid">
        <label>First name *<input name="first_name" required maxlength="60" value="<?= $f('first_name') ?>"><?= field_error($errors, 'first_name') ?></label>
        <label>Last name *<input name="last_name" required maxlength="60" value="<?= $f('last_name') ?>"><?= field_error($errors, 'last_name') ?></label>
        <label>Position *<input name="position" required maxlength="60" value="<?= $f('position') ?>"><?= field_error($errors, 'position') ?></label>
        <label>Department *<select name="department" required><?= enum_options(DEPARTMENTS, old('department', $r['department'] ?? ''), '— Select —') ?></select></label>
        <label>Mobile no.<input name="contact_no" data-pattern="^(\+63|0)9\d{9}$" data-msg="Use 09XXXXXXXXX" value="<?= $f('contact_no') ?>"><?= field_error($errors, 'contact_no') ?></label>
        <label>Email<input type="email" name="email" maxlength="120" value="<?= $f('email') ?>"><?= field_error($errors, 'email') ?></label>
        <label>Hire date *<input type="date" name="hire_date" required max="<?= date('Y-m-d') ?>" value="<?= $f('hire_date', date('Y-m-d')) ?>"><?= field_error($errors, 'hire_date') ?></label>
        <label>Status *<select name="status"><?= enum_options(EMP_STATUS, old('status', $r['status'] ?? 'Active')) ?></select></label>
      </div>
      <p class="small muted">Setting status to <strong>Terminated</strong> immediately deactivates the employee's login (Account Management Policy).</p>
      <div class="form-actions"><button class="btn btn-primary" type="submit">Save</button><a class="btn" href="<?= e(url('employees.php')) ?>">Cancel</a></div>
    </form>
    <?php render_footer();
    exit;
}

$search = get('q');
$params = [];
$where = '1=1';
if ($search !== '') {
    $where = '(e.first_name LIKE ? OR e.last_name LIKE ? OR e.position LIKE ? OR e.department LIKE ?)';
    $params = array_fill(0, 4, "%$search%");
}
// sort choices: only these fixed ORDER BY clauses reach SQL; anything else falls back to name A-Z
$sorts = [
    'name' => ['Name (A–Z)', 'e.last_name ASC, e.first_name ASC'],
    'name_desc' => ['Name (Z–A)', 'e.last_name DESC, e.first_name DESC'],
    'hired_new' => ['Newest hires first', 'e.hire_date DESC'],
    'hired_old' => ['Oldest hires first', 'e.hire_date ASC'],
    'position' => ['Position', 'e.position ASC, e.last_name ASC'],
    'department' => ['Department', 'e.department ASC, e.last_name ASC'],
    'status' => ['Status', 'e.status ASC, e.last_name ASC'],
];
$sort = get('sort', 'name');
$sort = is_string($sort) && isset($sorts[$sort]) ? $sort : 'name';
$pg = paginate((int) val("SELECT COUNT(*) FROM employees e WHERE $where", $params));
$list = rows("SELECT e.*, (u.user_id=1) AS protected_login, IF(u.user_id=1,NULL,u.username) AS username, u.is_active FROM employees e LEFT JOIN users u ON u.employee_id = e.employee_id
              WHERE $where ORDER BY {$sorts[$sort][1]}, e.employee_id LIMIT {$pg['limit']} OFFSET {$pg['offset']}", $params);
render_header('Employees', '', ['sub' => 'Terminating an employee switches off their login at once.',
    'actions' => '<a class="btn btn-primary" href="' . e(url('employees.php?action=new')) . '">' . icon('plus') . 'Add employee</a>']);
?>
<section class="panel list-panel" aria-label="Employees">
  <form method="get" class="list-bar" role="search" aria-label="Search employees">
    <label class="field-search"><span class="sr-only">Search employees</span><?= icon('search') ?><input type="search" name="q" value="<?= e($search) ?>" placeholder="Search by name, position or department"></label>
    <label class="list-select"><span class="sr-only">Sort by</span><select name="sort">
      <?php foreach ($sorts as $key => [$label]): ?><option value="<?= e($key) ?>"<?= selected($key, $sort) ?>>Sort: <?= e($label) ?></option><?php endforeach; ?>
    </select></label>
    <button class="btn" type="submit">Search</button>
    <?php if ($search !== '' || $sort !== 'name'): ?><a class="list-clear" href="<?= e(url('employees.php')) ?>">Clear</a><?php endif; ?>
  </form>
  <div class="table-wrap"><table class="table table-stack"><thead><tr><th>Name</th><th>Position</th><th>Department</th><th>Hired</th><th>Status</th><th>Login</th><th><span class="sr-only">Actions</span></th></tr></thead><tbody>
  <?php foreach ($list as $r): ?>
    <tr><td data-label="Name"><strong class="cell-strong"><?= e($r['last_name'] . ', ' . $r['first_name']) ?></strong></td><td data-label="Position"><?= e($r['position']) ?></td><td data-label="Department"><?= e($r['department']) ?></td>
      <td data-label="Hired"><?= e(fmt_date($r['hire_date'])) ?></td><td data-label="Status"><?= badge($r['status']) ?></td>
      <td data-label="Login"><?= $r['protected_login'] ? '<span class="muted">Restricted</span>' : ($r['username'] ? e($r['username']) . ' ' . badge($r['is_active'] ? 'Active' : 'Inactive') : '<span class="muted">none</span>') ?></td>
      <td class="actions-cell text-right"><?php if (!$r['protected_login']): ?><a class="btn btn-sm" href="<?= e(url('employees.php?action=edit&id=' . $r['employee_id'])) ?>">Edit</a><?php endif; ?></td></tr>
  <?php endforeach; if (!$list) echo empty_row(7, 'No employees match.', 'Clear the search to see everyone.'); ?>
  </tbody></table></div>
  <div class="list-foot"><?= pager($pg) ?></div>
</section>
<?php render_footer();
