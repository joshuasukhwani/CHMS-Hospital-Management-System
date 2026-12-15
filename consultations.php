<?php
/**
 * Module 5: Consultation Records (vitals, findings, diagnoses).
 * Nurses record vitals; the attending doctor completes findings, plan and diagnoses for their own appointments.
 * A visit can be written only while it is open (scheduled or checked in, on or before today); a completed visit stays
 * editable by its doctor; cancelled and no-show visits are closed.
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
require_perm('consultations.view');

$action = get('action', 'list');
$id = int_param('id');
$isDoctor = can('consultations.manage');
$errors = [];

/** Doctors may only write consultations for their own appointments */
function assert_can_write(array $appt, bool $isDoctor, array $user): void
{
    if ($isDoctor) {
        if ((int) $appt['doctor_id'] !== (int) $user['doctor_id']) {
            deny('Doctors can only write consultations for their own patients.');
        }
    } elseif (!can('consultations.vitals')) {
        deny();
    }
}

/** Why this visit cannot be written by this user now, or null when it can. */
function visit_closed_reason(array $appt, bool $isDoctor): ?string
{
    if ($appt['status'] === 'Scheduled') {
        return 'The front desk must check this patient in before the visit can start.';
    }
    if (in_array($appt['status'], ['Cancelled', 'No-Show'], true)) {
        return "This visit is {$appt['status']} and closed. Book a new appointment instead.";
    }
    if ($appt['appointment_date'] > date('Y-m-d')) {
        return 'This visit is booked for ' . fmt_date($appt['appointment_date']) . '. Vitals and notes can be recorded from that day.';
    }
    if (!$isDoctor && $appt['status'] === 'Completed') {
        return 'The doctor has completed this visit, so its vitals can no longer be changed.';
    }
    return null;
}

if (is_post()) {
    verify_csrf();
    $apptId = int_param('appointment_id');
    $appt = row('SELECT a.*, c.consultation_id FROM appointments a LEFT JOIN consultations c ON c.appointment_id = a.appointment_id WHERE a.appointment_id = ?', [$apptId]);
    if (!$appt) {
        deny('Appointment not found.');
    }
    assert_can_write($appt, $isDoctor, $user);

    $v = new Validator($_POST);
    $v->required('chief_complaint', 'Chief complaint')->max('chief_complaint', 255)
      ->regex('blood_pressure', '/^\d{2,3}\/\d{2,3}$/', 'Blood pressure must look like 120/80.')
      ->numeric('temperature_c', 30, 45)->integer('pulse_rate', 20)->integer('respiratory_rate', 5)
      ->numeric('weight_kg', 0.5, 400)->numeric('height_cm', 20, 250)->max('findings', 5000)->max('plan', 5000);
    foreach (['pulse_rate' => 250, 'respiratory_rate' => 80] as $k => $mx) {
        if (!isset($v->errors[$k]) && post($k) !== '' && (int) post($k) > $mx) $v->errors[$k] = "Must be at most $mx.";
    }
    $dx = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['diagnosis_id'] ?? [])))));
    if ($dx && (int) val('SELECT COUNT(*) FROM diagnoses WHERE diagnosis_id IN (' . implode(',', array_fill(0, count($dx), '?')) . ')', $dx) !== count($dx)) {
        $v->errors['diagnosis_id'] = 'Choose diagnoses from the list.';
    }
    if ($isDoctor && post('findings') !== '' && !$dx) {
        $v->errors['diagnosis_id'] = 'Add at least one diagnosis to complete the consultation.';
    }

    if ($v->fails()) {
        $errors = $v->errors;
        $action = $appt['consultation_id'] ? 'edit' : 'new';
        $id = (int) $appt['consultation_id'];
    } else {
        $vitals = [post('chief_complaint'), nullable(post('blood_pressure')), nullable(post('temperature_c')), nullable(post('pulse_rate')),
                   nullable(post('respiratory_rate')), nullable(post('weight_kg')), nullable(post('height_cm'))];
        try {
            [$cid, $created, $completed] = in_tx(function () use ($apptId, $isDoctor, $vitals, $dx) {
                // re-read under lock: a concurrent cancel or completion is seen here, not after the write
                $a = row('SELECT a.*, c.consultation_id FROM appointments a LEFT JOIN consultations c ON c.appointment_id = a.appointment_id WHERE a.appointment_id = ? FOR UPDATE', [$apptId]);
                if ($why = visit_closed_reason($a, $isDoctor)) {
                    throw new WorkflowError($why);
                }
                if ($a['consultation_id']) {
                    $cid = (int) $a['consultation_id'];
                    q('UPDATE consultations SET chief_complaint=?, blood_pressure=?, temperature_c=?, pulse_rate=?, respiratory_rate=?, weight_kg=?, height_cm=? WHERE consultation_id=?',
                        array_merge($vitals, [$cid]));
                } else {
                    q('INSERT INTO consultations (appointment_id, chief_complaint, blood_pressure, temperature_c, pulse_rate, respiratory_rate, weight_kg, height_cm, recorded_by)
                       VALUES (?,?,?,?,?,?,?,?,?)', array_merge([$apptId], $vitals, [uid()]));
                    $cid = (int) db()->lastInsertId();
                }
                $completed = false;
                if ($isDoctor) {
                    q('UPDATE consultations SET findings=?, plan=?, recorded_by=? WHERE consultation_id=?', [nullable(post('findings')), nullable(post('plan')), uid(), $cid]);
                    q('DELETE FROM consultation_diagnoses WHERE consultation_id = ?', [$cid]);
                    foreach ($dx as $i => $d) {
                        q('INSERT INTO consultation_diagnoses (consultation_id, diagnosis_id, diagnosis_type) VALUES (?,?,?)', [$cid, $d, $i === 0 ? 'Primary' : 'Secondary']);
                    }
                    if (post('findings') !== '') {
                        q("UPDATE appointments SET status = 'Completed' WHERE appointment_id = ?", [$apptId]);
                        $completed = $a['status'] !== 'Completed';
                    }
                }
                return [$cid, !$a['consultation_id'], $completed];
            });
            audit_log($created ? 'CREATE' : 'UPDATE', 'consultations', $cid,
                ($isDoctor ? 'Consultation saved by doctor' : 'Vitals recorded') . ' for appointment #' . $apptId . ($completed ? '; visit completed' : ''));
            flash('success', $completed ? 'Consultation saved and the visit marked completed. The patient can go to pharmacy and the cashier.'
                : ($isDoctor ? 'Consultation saved. Add findings and a diagnosis to complete the visit.' : 'Vitals saved. The patient is ready for the doctor.'));
            redirect('consultations.php?action=view&id=' . $cid);
        } catch (WorkflowError $e) {
            flash('error', $e->getMessage());
            redirect('dashboard.php');
        }
    }
}

/** Patient band data for a consultation/appointment row (fields limited by role). */
function band_for(int $patientId): array
{
    return patient_fields(row('SELECT * FROM patients WHERE patient_id = ?', [$patientId]));
}

// ---------- VIEW ----------
if ($action === 'view' && $id) {
    $c = row('SELECT * FROM v_consultation_details WHERE consultation_id = ?', [$id]);
    if (!$c) { redirect('consultations.php'); }
    audit_log('VIEW', 'consultations', $id, 'Viewed consultation of ' . $c['patient_code']);
    $dx = rows('SELECT cd.*, d.icd_code, d.description FROM consultation_diagnoses cd JOIN diagnoses d ON d.diagnosis_id = cd.diagnosis_id WHERE cd.consultation_id = ? ORDER BY cd.diagnosis_type', [$id]);
    $labs = can('lab.view') ? rows('SELECT lr.*, t.test_name FROM lab_requests lr JOIN lab_tests t ON t.lab_test_id = lr.lab_test_id WHERE lr.consultation_id = ?', [$id]) : [];
    $rxs = can('prescriptions.view') ? rows('SELECT * FROM prescriptions WHERE consultation_id = ? ORDER BY prescribed_at DESC', [$id]) : [];
    $appt = row('SELECT * FROM appointments WHERE appointment_id = ?', [$c['appointment_id']]);
    $mine = $isDoctor && (int) $c['doctor_id'] === (int) $user['doctor_id'];
    $requested = array_column($labs, 'lab_test_id');
    $tests = rows('SELECT lab_test_id, test_name, price FROM lab_tests ORDER BY test_name');
    $canEdit = $mine ? !visit_closed_reason($appt, true) : (!$isDoctor && can('consultations.vitals') && !visit_closed_reason($appt, false));

    $acts = $canEdit ? '<a class="btn btn-primary" href="' . e(url('consultations.php?action=edit&id=' . $id)) . '">' . ($mine ? ($appt['status'] === 'Completed' ? 'Edit consultation' : 'Complete consultation') : 'Edit vitals') . '</a>' : '';
    $visit = '<strong>Visit:</strong> ' . e(fmt_date($c['consultation_date'], 'M j, Y g:i A')) . ' with ' . e($c['doctor_name']) . ' ' . badge($appt['status']);
    render_header('Consultation #' . $id, '', ['head' => false]);
    ?>
    <a class="back-link" href="<?= e(url(can('patients.view') ? 'patients.php?action=view&id=' . $c['patient_id'] : 'consultations.php')) ?>"><?= icon('back') ?><?= can('patients.view') ? 'Patient chart' : 'Consultations' ?></a>
    <?= patient_band(band_for((int) $c['patient_id']), $acts, $visit, true) ?>

    <div class="layout-main-side">
      <section class="panel" aria-labelledby="cTitle">
        <div class="card-head"><h2 id="cTitle">Consultation</h2><span class="meta">Consultation #<?= $id ?></span></div>
        <ul class="vitals" aria-label="Vital signs">
          <li><span>Blood pressure</span><?= e($c['blood_pressure'] ?: '—') ?></li>
          <li><span>Temperature</span><?= $c['temperature_c'] ? e($c['temperature_c']) . ' °C' : '—' ?></li>
          <li><span>Pulse</span><?= $c['pulse_rate'] ? e($c['pulse_rate']) . ' bpm' : '—' ?></li>
          <li><span>Respiration</span><?= $c['respiratory_rate'] ? e($c['respiratory_rate']) . '/min' : '—' ?></li>
          <li><span>Weight</span><?= $c['weight_kg'] ? e($c['weight_kg']) . ' kg' : '—' ?></li>
          <li><span>Height</span><?= $c['height_cm'] ? e($c['height_cm']) . ' cm' : '—' ?></li>
        </ul>
        <dl class="dl">
          <dt>Chief complaint</dt><dd><?= e($c['chief_complaint']) ?></dd>
          <dt>Findings</dt><dd class="pre"><?= e($c['findings'] ?: 'Not yet recorded') ?></dd>
          <dt>Plan</dt><dd class="pre"><?= e($c['plan'] ?: 'Not yet recorded') ?></dd>
          <dt>Diagnoses</dt><dd><?php foreach ($dx as $d): ?><div><strong><?= e($d['icd_code']) ?></strong> <?= e($d['description']) ?> <span class="muted small">(<?= e($d['diagnosis_type']) ?>)</span></div><?php endforeach; ?><?= $dx ? '' : 'Not yet recorded' ?></dd>
        </dl>
      </section>

      <div>
      <?php if (can('prescriptions.view')): ?>
      <section class="panel" aria-labelledby="rxTitle"><div class="card-head"><h2 id="rxTitle">Prescriptions</h2></div>
        <?php if ($rxs): ?><table class="table"><thead><tr><th scope="col">Rx</th><th scope="col">Date</th><th scope="col">Status</th></tr></thead><tbody>
        <?php foreach ($rxs as $r): ?><tr><td><a href="<?= e(url('prescriptions.php?action=view&id=' . $r['prescription_id'])) ?>">Rx-<?= (int) $r['prescription_id'] ?></a></td><td><?= e(fmt_date($r['prescribed_at'])) ?></td><td><?= badge($r['status']) ?></td></tr><?php endforeach; ?>
        </tbody></table><?php else: echo empty_state('No prescriptions for this visit.'); endif; ?>
        <?php if ($mine && can('prescriptions.create') && !in_array($appt['status'], ['Cancelled', 'No-Show'], true)): ?><a class="btn btn-primary" href="<?= e(url('prescriptions.php?action=new&consultation_id=' . $id)) ?>"><?= icon('plus') ?>Write prescription</a><?php endif; ?>
      </section>
      <?php endif; ?>
      <?php if (can('lab.view')): ?>
      <section class="panel" aria-labelledby="labTitle"><div class="card-head"><h2 id="labTitle">Laboratory</h2></div>
        <?php if ($labs): ?><table class="table"><thead><tr><th scope="col">Test</th><th scope="col">Priority</th><th scope="col">Status</th></tr></thead><tbody>
        <?php foreach ($labs as $l): ?><tr><td><a href="<?= e(url('lab_requests.php?action=view&id=' . $l['lab_request_id'])) ?>"><?= e($l['test_name']) ?></a></td><td><?= badge($l['priority']) ?></td><td><?= badge($l['status']) ?></td></tr><?php endforeach; ?>
        </tbody></table><?php else: echo empty_state('No tests requested.'); endif; ?>
        <?php if ($mine && can('lab.request') && !in_array($appt['status'], ['Cancelled', 'No-Show'], true)): ?>
          <form method="post" action="<?= e(url('lab_requests.php')) ?>" class="sub-form">
            <?= csrf_field() ?><input type="hidden" name="op" value="request"><input type="hidden" name="consultation_id" value="<?= $id ?>">
            <fieldset><legend>Request tests</legend>
            <div class="check-list">
            <?php foreach ($tests as $t): $done = in_array($t['lab_test_id'], $requested); ?><label class="check"><input type="checkbox" name="lab_test_id[]" value="<?= (int) $t['lab_test_id'] ?>"<?= $done ? ' disabled' : '' ?>> <?= e($t['test_name']) ?> <span class="muted small">&nbsp;<?= $done ? 'requested' : money($t['price']) ?></span></label><?php endforeach; ?>
            </div>
            <div class="form-grid">
              <label>Priority<select name="priority"><?= enum_options(['Routine', 'Urgent']) ?></select></label>
              <label>Clinical notes<input name="clinical_notes" maxlength="255" placeholder="Optional"></label>
            </div>
            <button class="btn" type="submit">Request selected tests</button></fieldset>
          </form>
        <?php endif; ?>
      </section>
      <?php endif; ?>
      </div>
    </div>
    <?php render_footer();
    exit;
}

// ---------- FORM ----------
if ($action === 'new' || ($action === 'edit' && $id)) {
    if ($action === 'edit') {
        $c = row('SELECT * FROM consultations WHERE consultation_id = ?', [$id]);
        if (!$c) { redirect('consultations.php'); }
        $apptId = (int) $c['appointment_id'];
    } else {
        $apptId = int_param('appointment_id');
        $c = [];
        $existing = val('SELECT consultation_id FROM consultations WHERE appointment_id = ?', [$apptId]);
        if ($existing) { redirect('consultations.php?action=edit&id=' . $existing); }
    }
    $appt = row('SELECT * FROM v_appointment_details WHERE appointment_id = ?', [$apptId]);
    if (!$appt) {
        flash('error', 'Appointment not found.');
        redirect('dashboard.php');
    }
    assert_can_write($appt, $isDoctor, $user);
    if ($why = visit_closed_reason($appt, $isDoctor)) {
        flash('error', $why);
        redirect($id ? 'consultations.php?action=view&id=' . $id : 'dashboard.php');
    }
    $diagList = rows("SELECT diagnosis_id, CONCAT(icd_code, ' — ', description) AS label FROM diagnoses ORDER BY icd_code");
    $selDx = $id ? array_column(rows("SELECT diagnosis_id FROM consultation_diagnoses WHERE consultation_id = ? ORDER BY diagnosis_type = 'Primary' DESC", [$id]), 'diagnosis_id') : [];
    $selDx = array_map('intval', (array) ($_POST['diagnosis_id'] ?? $selDx));
    $f = fn($k) => e(old($k, $c[$k] ?? ''));
    $visit = '<strong>Visit:</strong> ' . e(fmt_date($appt['appointment_date'], 'M j') . ', ' . fmt_time($appt['appointment_time'])) . ' with ' . e($appt['doctor_name']) . ' ' . badge($appt['status']) . ' <span class="muted">Reason: ' . e($appt['reason']) . '</span>';
    render_header(($isDoctor ? 'Consultation' : 'Record vitals') . ' — ' . $appt['patient_name'], '', ['head' => false]);
    ?>
    <a class="back-link" href="<?= e(url($id ? 'consultations.php?action=view&id=' . $id : 'dashboard.php')) ?>"><?= icon('back') ?><?= $id ? 'Back to visit' : 'Back to queue' ?></a>
    <?= patient_band(band_for((int) $appt['patient_id']), '', $visit, true, 'p') ?>
    <form method="post" class="panel js-validate" novalidate aria-labelledby="formTitle">
      <h1 id="formTitle" class="sr-only"><?= $isDoctor ? 'Consultation' : 'Record vitals' ?> for <?= e($appt['patient_name']) ?></h1>
      <?= csrf_field() ?><input type="hidden" name="appointment_id" value="<?= $apptId ?>">
      <?php if ($errors): ?><div class="alert alert-error" role="alert"><?= icon('alert') ?><div><strong>Not saved yet.</strong> Correct the highlighted <?= count($errors) === 1 ? 'field' : count($errors) . ' fields' ?>; your notes are kept.</div></div><?php endif; ?>
      <fieldset>
        <legend>Vital signs</legend>
        <label>Chief complaint *<input name="chief_complaint" required maxlength="255" value="<?= e(old('chief_complaint', $c['chief_complaint'] ?? $appt['reason'])) ?>"><?= field_error($errors, 'chief_complaint') ?></label>
        <div class="form-grid form-grid-6">
          <label>BP (mmHg)<input name="blood_pressure" inputmode="numeric" placeholder="120/80" data-pattern="^\d{2,3}/\d{2,3}$" data-msg="Use the format 120/80." value="<?= $f('blood_pressure') ?>"><?= field_error($errors, 'blood_pressure') ?></label>
          <label>Temp (°C)<input type="number" step="0.1" min="30" max="45" name="temperature_c" value="<?= $f('temperature_c') ?>"><?= field_error($errors, 'temperature_c') ?></label>
          <label>Pulse (bpm)<input type="number" min="20" max="250" name="pulse_rate" value="<?= $f('pulse_rate') ?>"><?= field_error($errors, 'pulse_rate') ?></label>
          <label>Resp. (/min)<input type="number" min="5" max="80" name="respiratory_rate" value="<?= $f('respiratory_rate') ?>"><?= field_error($errors, 'respiratory_rate') ?></label>
          <label>Weight (kg)<input type="number" step="0.01" min="0.5" max="400" name="weight_kg" value="<?= $f('weight_kg') ?>"><?= field_error($errors, 'weight_kg') ?></label>
          <label>Height (cm)<input type="number" step="0.1" min="20" max="250" name="height_cm" value="<?= $f('height_cm') ?>"><?= field_error($errors, 'height_cm') ?></label>
        </div>
      </fieldset>
      <?php if ($isDoctor): ?>
      <fieldset>
        <legend>Assessment</legend>
        <label>Findings<textarea name="findings" rows="4" maxlength="5000" aria-describedby="findHint"><?= $f('findings') ?></textarea>
          <span class="hint" id="findHint">Saving with findings and a diagnosis marks the visit completed.</span><?= field_error($errors, 'findings') ?></label>
        <label>Plan and instructions for the patient<textarea name="plan" rows="3" maxlength="5000"><?= $f('plan') ?></textarea></label>
      </fieldset>
      <fieldset>
        <legend>Diagnoses (ICD-10)</legend>
        <?= field_error($errors, 'diagnosis_id') ?>
        <div class="form-grid">
        <?php for ($i = 0; $i < 3; $i++): ?>
          <label><?= $i === 0 ? 'Primary diagnosis' : 'Secondary diagnosis ' . $i ?><select name="diagnosis_id[]"<?= $i === 0 && isset($errors['diagnosis_id']) ? ' aria-invalid="true" aria-describedby="err-diagnosis_id"' : '' ?>><?= options($diagList, 'diagnosis_id', 'label', $selDx[$i] ?? '', '— none —') ?></select></label>
        <?php endfor; ?>
        </div>
      </fieldset>
      <?php endif; ?>
      <div class="form-actions"><button class="btn btn-primary" type="submit"><?= $isDoctor ? 'Save consultation' : 'Save vitals' ?></button>
        <a class="btn" href="<?= e(url($id ? 'consultations.php?action=view&id=' . $id : 'dashboard.php')) ?>">Cancel</a></div>
    </form>
    <?php render_footer();
    exit;
}

// ---------- LIST ----------
$params = [];
$where = ['1=1'];
$mine = $isDoctor && get('scope', 'mine') === 'mine';
if ($mine) { $where[] = 'doctor_id = ?'; $params[] = $user['doctor_id']; }
$from = valid_ymd(get('from')) ? get('from') : '';
$to = valid_ymd(get('to')) ? get('to') : '';
if ($from) { $where[] = 'DATE(consultation_date) >= ?'; $params[] = $from; }
if ($to) { $where[] = 'DATE(consultation_date) <= ?'; $params[] = $to; }
if (get('q') !== '') { $where[] = '(patient_name LIKE ? OR patient_code LIKE ?)'; $params[] = '%' . get('q') . '%'; $params[] = '%' . get('q') . '%'; }
$w = implode(' AND ', $where);
[$orderBy, $sortControl] = list_sort([
    'date' => ['Visit', 'consultation_date', 'date'],
    'code' => ['Patient ID', 'patient_code', 'number'],
    'patient' => ['Patient', 'patient_name', 'text'],
    'doctor' => ['Doctor', 'doctor_name', 'text'],
], 'consultation_id');
$pg = paginate((int) val("SELECT COUNT(*) FROM v_consultation_details WHERE $w", $params));
$list = rows("SELECT * FROM v_consultation_details WHERE $w ORDER BY $orderBy LIMIT {$pg['limit']} OFFSET {$pg['offset']}", $params);
render_header('Consultations', '', ['sub' => 'Open a checked-in patient from your dashboard to start a visit.']);
?>
<?= filter_panel(['from' => $from ? 'From ' . fmt_date($from) : '', 'to' => $to ? 'To ' . fmt_date($to) : '', 'q' => get('q') !== '' ? '“' . get('q') . '”' : '']) ?>
<form method="get" class="toolbar" role="search" aria-label="Filter consultations">
  <div class="filters">
    <?php if ($isDoctor): ?><label>Show<select name="scope"><option value="mine"<?= selected(get('scope', 'mine'), 'mine') ?>>My patients</option><option value="all"<?= selected(get('scope'), 'all') ?>>All doctors</option></select></label><?php endif; ?>
    <label>From<input type="date" name="from" value="<?= e($from) ?>"></label><label>To<input type="date" name="to" value="<?= e($to) ?>"></label>
    <label>Patient<input type="search" name="q" value="<?= e(get('q')) ?>" placeholder="Patient name or ID"></label>
    <?= $sortControl ?>
    <button class="btn" type="submit">Apply</button>
  </div>
</form>
</details>
<?= filter_chips(['from' => $from ? 'From ' . fmt_date($from) : '', 'to' => $to ? 'To ' . fmt_date($to) : '', 'q' => get('q') !== '' ? '“' . get('q') . '”' : ''], 'consultations.php') ?>
<section class="panel">
  <div class="table-wrap"><table class="table table-stack"><thead><tr><th scope="col">Patient ID</th><th scope="col">Date</th><th scope="col">Patient</th><th scope="col">Doctor</th><th scope="col">Complaint</th><th scope="col">BP</th><th scope="col">Temp</th><th scope="col" class="text-right">Record</th></tr></thead><tbody>
  <?php foreach ($list as $c): ?>
    <tr><td data-label="Patient ID"><?= e($c['patient_code']) ?></td><td data-label="Date" class="nowrap"><?= e(fmt_date($c['consultation_date'], 'M d, Y g:i A')) ?></td><td data-label="Patient"><?= e($c['patient_name']) ?></td><td data-label="Doctor"><?= e($c['doctor_name']) ?></td>
      <td data-label="Complaint"><?= e($c['chief_complaint']) ?></td><td data-label="BP"><?= e($c['blood_pressure'] ?: '—') ?></td><td data-label="Temp"><?= $c['temperature_c'] ? e($c['temperature_c']) . ' °C' : '—' ?></td>
      <td class="actions-cell"><a class="btn btn-sm" href="<?= e(url('consultations.php?action=view&id=' . $c['consultation_id'])) ?>">Open visit</a></td></tr>
  <?php endforeach; if (!$list) echo empty_row(8, 'No consultations match these filters.', 'Clear a filter or widen the dates.'); ?>
  </tbody></table></div>
  <?= pager($pg) ?>
</section>
<?php render_footer();
