<?php
/**
 * Module 2: Doctor Management (profiles, specialization, fees, weekly schedule)
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
require_perm('doctors.view', 'doctors.manage');

const DAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
$action = get('action', 'list');
$id = int_param('id');
$errors = [];

if (is_post()) {
    verify_csrf();
    require_perm('doctors.manage');
    $op = post('op');

    if ($op === 'specialization') {
        $name = post('name');
        if ($name !== '' && mb_strlen($name) <= 80) {
            try {
                q('INSERT INTO specializations (name) VALUES (?)', [$name]);
                audit_log('CREATE', 'specializations', db()->lastInsertId(), "Added specialization $name");
                flash('success', 'Specialization added.');
            } catch (PDOException $e) {
                flash('error', db_error_message($e));
            }
        }
        redirect('doctors.php');
    }

    if ($op === 'save') {
        $v = new Validator($_POST);
        $v->required('specialization_id', 'Specialization')->integer('specialization_id', 1)
          ->required('license_no', 'PRC license no.')->max('license_no', 30)
          ->required('consultation_fee', 'Consultation fee')->numeric('consultation_fee', 0, 100000)->max('room_no', 10);
        if (!$id) {
            $v->required('employee_id', 'Employee')->integer('employee_id', 1);
        }
        if ($v->fails()) {
            $errors = $v->errors;
            $action = $id ? 'edit' : 'new';
        } else {
            $pdo = db();
            $isNew = !$id;
            try {
                $pdo->beginTransaction();
                if ($id) {
                    q('UPDATE doctors SET specialization_id=?, license_no=?, consultation_fee=?, room_no=? WHERE doctor_id=?',
                        [post('specialization_id'), post('license_no'), post('consultation_fee'), nullable(post('room_no')), $id]);
                } else {
                    q('INSERT INTO doctors (employee_id, specialization_id, license_no, consultation_fee, room_no) VALUES (?,?,?,?,?)',
                        [post('employee_id'), post('specialization_id'), post('license_no'), post('consultation_fee'), nullable(post('room_no'))]);
                    $id = (int) $pdo->lastInsertId();
                }
                // weekly schedule: replace rows
                q('DELETE FROM doctor_schedules WHERE doctor_id = ?', [$id]);
                foreach (DAYS as $n => $day) {
                    $s = $_POST['start'][$n] ?? '';
                    $en = $_POST['end'][$n] ?? '';
                    if (!empty($_POST['day'][$n]) && $s && $en) {
                        if ($en <= $s) {
                            throw new InvalidArgumentException("$day: end time must be after start time.");
                        }
                        q('INSERT INTO doctor_schedules (doctor_id, day_of_week, start_time, end_time) VALUES (?,?,?,?)', [$id, $n, $s, $en]);
                    }
                }
                $pdo->commit();
                audit_log($isNew ? 'CREATE' : 'UPDATE', 'doctors', $id, 'Doctor profile/schedule saved');
                flash('success', 'Doctor saved.');
                redirect('doctors.php');
            } catch (Throwable $e) {
                $pdo->rollBack();
                $errors['license_no'] = $e instanceof PDOException ? db_error_message($e) : $e->getMessage();
                if ($isNew) { $id = 0; }
                $action = $id ? 'edit' : 'new';
            }
        }
    }
}

if (($action === 'new' || $action === 'edit') && can('doctors.manage')) {
    $d = $id ? row('SELECT * FROM v_doctors WHERE doctor_id = ?', [$id]) : [];
    $sched = $id ? array_column(rows('SELECT * FROM doctor_schedules WHERE doctor_id = ?', [$id]), null, 'day_of_week') : [];
    $specs = rows('SELECT specialization_id, name FROM specializations ORDER BY name');
    $emps = rows("SELECT e.employee_id, CONCAT(e.last_name, ', ', e.first_name, ' — ', e.position) AS label FROM employees e
                  LEFT JOIN doctors d ON d.employee_id = e.employee_id WHERE d.doctor_id IS NULL AND e.status = 'Active' AND e.department = 'Medical' ORDER BY e.last_name");
    $dSpec = $id ? val('SELECT specialization_id FROM doctors WHERE doctor_id = ?', [$id]) : '';
    render_header($id ? 'Edit doctor' : 'Add a doctor', '', ['back' => ['Doctors', 'doctors.php']]);
    ?>
    <form method="post" class="card js-validate" novalidate>
      <?= csrf_field() ?><input type="hidden" name="op" value="save">
      <?php if ($errors): ?><div class="alert alert-error"><?= e(reset($errors)) ?></div><?php endif; ?>
      <div class="form-grid">
        <?php if ($id): ?>
          <label>Doctor<input value="<?= e($d['doctor_name']) ?>" disabled></label>
        <?php else: ?>
          <label>Employee (Medical dept.) *<select name="employee_id" required><?= options($emps, 'employee_id', 'label', old('employee_id')) ?></select>
            <span class="small muted">Add the person in Employees first.</span></label>
        <?php endif; ?>
        <label>Specialization *<select name="specialization_id" required><?= options($specs, 'specialization_id', 'name', old('specialization_id', $dSpec)) ?></select></label>
        <label>PRC license no. *<input name="license_no" required maxlength="30" value="<?= e(old('license_no', $d['license_no'] ?? '')) ?>"></label>
        <label>Consultation fee (₱) *<input type="number" step="0.01" min="0" name="consultation_fee" required value="<?= e(old('consultation_fee', $d['consultation_fee'] ?? '500')) ?>"></label>
        <label>Room<input name="room_no" maxlength="10" value="<?= e(old('room_no', $d['room_no'] ?? '')) ?>"></label>
      </div>
      <h3>Weekly clinic schedule</h3>
      <table class="table schedule">
        <thead><tr><th>Day</th><th>Available</th><th>From</th><th>To</th></tr></thead><tbody>
        <?php foreach (DAYS as $n => $day): $s = $sched[$n] ?? null; ?>
          <tr><td><?= $day ?></td>
            <td><input type="checkbox" name="day[<?= $n ?>]" value="1"<?= checked((bool) $s) ?>></td>
            <td><input type="time" name="start[<?= $n ?>]" value="<?= e($s ? substr($s['start_time'], 0, 5) : '08:00') ?>"></td>
            <td><input type="time" name="end[<?= $n ?>]" value="<?= e($s ? substr($s['end_time'], 0, 5) : '17:00') ?>"></td></tr>
        <?php endforeach; ?>
        </tbody></table>
      <div class="form-actions"><button class="btn btn-primary" type="submit">Save</button><a class="btn" href="<?= e(url('doctors.php')) ?>">Cancel</a></div>
    </form>
    <?php render_footer();
    exit;
}

[$orderBy, $sortControl] = list_sort([
    'doctor' => ['Doctor', 'd.doctor_name', 'text'],
    'license' => ['License', 'd.license_no', 'text'],
    'specialty' => ['Specialization', 'd.specialization', 'text'],
    'fee' => ['Fee', 'd.consultation_fee', 'number'],
    'room' => ['Room', 'd.room_no', 'text'],
    'status' => ['Status', 'CAST(d.employee_status AS CHAR)', 'text'],
], 'd.doctor_id');
$list = rows("SELECT d.*, (SELECT GROUP_CONCAT(CONCAT(LEFT(ELT(day_of_week,'Mon','Tue','Wed','Thu','Fri','Sat','Sun'),3), ' ', TIME_FORMAT(start_time,'%l%p'), '-', TIME_FORMAT(end_time,'%l%p')) ORDER BY day_of_week SEPARATOR ', ')
              FROM doctor_schedules s WHERE s.doctor_id = d.doctor_id) AS schedule FROM v_doctors d ORDER BY $orderBy");
render_header('Doctors', '', ['sub' => 'Clinic schedule, fees and rooms. Booking uses these schedules to offer free slots.',
    'actions' => can('doctors.manage') ? '<a class="btn btn-primary" href="' . e(url('doctors.php?action=new')) . '">' . icon('plus') . 'Add doctor</a>' : '']);
?>
<div class="toolbar">
  <label>Filter this list<input type="search" class="js-table-filter" data-table="doctorTable" data-count="docCount" placeholder="Name, specialization, room"></label>
  <form method="get" class="inline-form"><?= $sortControl ?><button class="btn" type="submit">Apply</button></form>
  <span class="muted small" id="docCount" role="status" aria-live="polite"></span>
  <?php if (can('doctors.manage')): ?>
  <div class="actions">
    <form method="post" class="inline-form"><?= csrf_field() ?><input type="hidden" name="op" value="specialization">
      <label>New specialization<input name="name" maxlength="80" required></label><button class="btn" type="submit">Add specialization</button></form>
  </div>
  <?php endif; ?>
</div>
<div class="panel">
  <div class="table-wrap"><table class="table table-stack" id="doctorTable"><thead><tr><th>License</th><th>Doctor</th><th>Specialization</th><th>Fee</th><th>Room</th><th>Schedule</th><th>Status</th><th></th></tr></thead><tbody>
  <?php foreach ($list as $d): ?>
    <tr><td data-label="License"><?= e($d['license_no']) ?></td><td data-label="Doctor"><?= e($d['doctor_name']) ?></td><td data-label="Specialization"><?= e($d['specialization']) ?></td><td data-label="Fee"><?= money($d['consultation_fee']) ?></td>
      <td data-label="Room"><?= e($d['room_no'] ?: '—') ?></td><td data-label="Schedule" class="small"><?= e($d['schedule'] ?: '—') ?></td><td data-label="Status"><?= badge($d['employee_status']) ?></td>
      <td class="actions-cell"><?php if (can('doctors.manage')): ?><a class="btn btn-sm" href="<?= e(url('doctors.php?action=edit&id=' . $d['doctor_id'])) ?>">Edit</a><?php endif; ?></td></tr>
  <?php endforeach; if (!$list) echo empty_row(8, 'No doctors yet.', 'Add the person in Employees (Medical department), then add them here.'); ?>
  </tbody></table></div>
</div>
<?php render_footer();
