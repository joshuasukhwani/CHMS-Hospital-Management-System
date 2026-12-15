<?php
/**
 * Module 1 + 4: Patient registration and the patient chart (electronic patient record).
 * Registration rules are shared with the API (save_patient() in includes/workflow.php).
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
require_perm('patients.view');

$action = get('action', 'list');
$id = int_param('id');
$errors = [];
$scope = patient_scope();

// ---------- POST handlers ----------
if (is_post()) {
    verify_csrf();
    $op = post('op');

    if ($op === 'save') {
        $id ? require_perm('patients.edit') : require_perm('patients.create');
        try {
            $new = !$id;
            $id = save_patient($_POST, $id);
            flash('success', $new ? 'Patient registered as ' . val('SELECT patient_code FROM patients WHERE patient_id = ?', [$id]) . '. Next: book an appointment.' : 'Patient details saved.');
            redirect('patients.php?action=view&id=' . $id);
        } catch (WorkflowError $e) {
            $errors = $e->fields ?: ['first_name' => $e->getMessage()];
            $action = $id ? 'edit' : 'new';
        }
    }

    if ($op === 'archive' && $id) {
        require_perm('patients.archive');
        $to = post('archived') === '1' ? 1 : 0;
        q('UPDATE patients SET is_archived = ? WHERE patient_id = ?', [$to, $id]);
        audit_log($to ? 'ARCHIVE' : 'RESTORE', 'patients', $id, $to ? 'Patient record archived' : 'Patient record restored');
        flash('success', $to ? 'Patient archived. The record is kept but hidden from active lists.' : 'Patient restored.');
        redirect('patients.php?action=view&id=' . $id);
    }
}

$backToList = $_SESSION['return']['patients'] ?? 'patients.php';

// ---------- CHART ----------
if ($action === 'view' && $id) {
    $p = row('SELECT * FROM patients WHERE patient_id = ?', [$id]);
    if (!$p) { flash('error', 'Patient not found.'); redirect('patients.php'); }

    $reveal = $scope['sensitive'] && get('reveal') === '1';
    audit_log($reveal ? 'VIEW_SENSITIVE' : 'VIEW', 'patients', $id, ($reveal ? 'Revealed PhilHealth no. on chart ' : 'Opened patient chart ') . $p['patient_code']);
    $phil = decrypt_value($p['philhealth_no_enc']);
    $pv = patient_fields($p);

    $appts = can('appointments.view') ? rows('SELECT * FROM v_appointment_details WHERE patient_id = ? ORDER BY appointment_date DESC, appointment_time DESC LIMIT 30', [$id]) : [];
    $cons  = can('consultations.view') ? rows("SELECT c.*, (SELECT GROUP_CONCAT(dg.icd_code, ' ', dg.description SEPARATOR '; ') FROM consultation_diagnoses cd JOIN diagnoses dg ON dg.diagnosis_id = cd.diagnosis_id WHERE cd.consultation_id = c.consultation_id) AS dx FROM v_consultation_details c WHERE c.patient_id = ? ORDER BY consultation_date DESC", [$id]) : [];
    $labs  = can('lab.view') ? rows('SELECT lr.*, t.test_name FROM lab_requests lr JOIN lab_tests t ON t.lab_test_id = lr.lab_test_id JOIN consultations c ON c.consultation_id = lr.consultation_id JOIN appointments a ON a.appointment_id = c.appointment_id WHERE a.patient_id = ? ORDER BY lr.requested_at DESC', [$id]) : [];
    $rxs   = can('prescriptions.view') ? rows("SELECT rx.*, (SELECT GROUP_CONCAT(m.generic_name, ' ', m.strength SEPARATOR ', ') FROM prescription_items pi JOIN medicines m ON m.medicine_id = pi.medicine_id WHERE pi.prescription_id = rx.prescription_id) AS meds FROM prescriptions rx JOIN consultations c ON c.consultation_id = rx.consultation_id JOIN appointments a ON a.appointment_id = c.appointment_id WHERE a.patient_id = ? ORDER BY rx.prescribed_at DESC", [$id]) : [];

    // Today's (or the next) visit: status and the next step this user may take
    $visit = can('appointments.view') ? row("SELECT * FROM v_appointment_details WHERE patient_id = ? AND appointment_date >= CURDATE() AND status <> 'Cancelled'
                                             ORDER BY appointment_date, appointment_time LIMIT 1", [$id]) : null;
    $visitHtml = '';
    if ($visit) {
        $isToday = $visit['appointment_date'] === date('Y-m-d');
        $visitHtml = '<strong>' . ($isToday ? 'Today' : 'Next visit') . ':</strong> ' . e(($isToday ? '' : fmt_date($visit['appointment_date'], 'D, M j') . ', ') . fmt_time($visit['appointment_time']))
            . ' with ' . e($visit['doctor_name']) . ' ' . badge($visit['status']);
        $next = next_visit_action($visit, $user);
        if ($next) {
            $visitHtml .= ' <a class="btn btn-sm' . ($next[2] ? ' btn-primary' : '') . '" href="' . e(url($next[1])) . '">' . e($next[0]) . '</a>';
        } elseif (can('appointments.manage') && $isToday && $visit['status'] === 'Scheduled') {
            $visitHtml .= ' <form method="post" action="' . e(url('appointments.php')) . '">' . csrf_field() . '<input type="hidden" name="op" value="status"><input type="hidden" name="to" value="Checked-In"><input type="hidden" name="id" value="' . (int) $visit['appointment_id'] . '"><input type="hidden" name="back" value="dashboard.php"><button class="btn btn-sm btn-primary" type="submit">Check in</button></form>';
        }
    } elseif (can('appointments.view')) {
        $visitHtml = '<span class="muted">No upcoming visit booked.</span>';
    }
    $latest = $cons[0] ?? null;

    // Recent activity: one dated list of what happened to this patient, limited to what this role may see
    $events = [];
    foreach ($appts as $a) {
        if ($a['appointment_date'] >= date('Y-m-d') && in_array($a['status'], ['Scheduled', 'Checked-In'], true)) {
            $events[] = ['t' => $a['appointment_date'] . ' ' . $a['appointment_time'], 'kind' => 'Next appointment', 'cls' => 't-next',
                'title' => fmt_time($a['appointment_time']) . ' with ' . $a['doctor_name'], 'text' => $a['reason'], 'badge' => $a['status'], 'href' => ''];
        }
    }
    foreach ($cons as $c) {
        $events[] = ['t' => $c['consultation_date'], 'kind' => 'Visit', 'cls' => 't-visit', 'title' => 'Seen by ' . $c['doctor_name'],
            'text' => $c['chief_complaint'] . ($c['dx'] ? ' — ' . $c['dx'] : ''), 'badge' => '', 'href' => 'consultations.php?action=view&id=' . $c['consultation_id']];
    }
    foreach ($labs as $l) {
        $events[] = ['t' => $l['completed_at'] ?: $l['requested_at'], 'kind' => $l['completed_at'] ? 'Lab result' : 'Lab request', 'cls' => 't-lab', 'title' => $l['test_name'],
            'text' => $l['priority'] === 'Urgent' ? 'Urgent' : '', 'badge' => $l['status'], 'href' => 'lab_requests.php?action=view&id=' . $l['lab_request_id']];
    }
    foreach ($rxs as $r) {
        $events[] = ['t' => $r['dispensed_at'] ?: $r['prescribed_at'], 'kind' => 'Prescription', 'cls' => 't-rx', 'title' => 'Rx-' . $r['prescription_id'],
            'text' => $r['meds'], 'badge' => $r['status'], 'href' => 'prescriptions.php?action=view&id=' . $r['prescription_id']];
    }
    usort($events, fn($x, $y) => strcmp($y['t'], $x['t']));
    $events = array_slice($events, 0, 12);

    $acts = '';
    if (can('appointments.manage') && !$p['is_archived']) $acts .= '<a class="btn btn-primary" href="' . e(url('appointments.php?patient_id=' . $id)) . '">' . icon('calendar') . 'Book appointment</a>';
    if (can('patients.edit')) $acts .= '<a class="btn" href="' . e(url('patients.php?action=edit&id=' . $id)) . '">Edit details</a>';

    render_header($p['last_name'] . ', ' . $p['first_name'], '', ['head' => false]);
    ?>
    <a class="back-link" href="<?= e(url($backToList)) ?>"><?= icon('back') ?>Patients</a>
    <?= patient_band($pv, $acts, $visitHtml) ?>

    <ul class="section-nav" aria-label="Sections of this chart">
      <li><a href="#overview">Overview</a></li>
      <li><a href="#activity">Recent activity <span class="count">(<?= count($events) ?>)</span></a></li>
      <?php if (can('consultations.view')): ?><li><a href="#visits">Visits <span class="count">(<?= count($cons) ?>)</span></a></li><?php endif; ?>
      <?php if (can('lab.view')): ?><li><a href="#labs">Laboratory <span class="count">(<?= count($labs) ?>)</span></a></li><?php endif; ?>
      <?php if (can('prescriptions.view')): ?><li><a href="#rx">Prescriptions <span class="count">(<?= count($rxs) ?>)</span></a></li><?php endif; ?>
      <?php if (can('appointments.view')): ?><li><a href="#appts">Appointments <span class="count">(<?= count($appts) ?>)</span></a></li><?php endif; ?>
      <li><a href="#details">Personal details</a></li>
    </ul>

    <div class="layout-main-side">
      <div>
        <section class="panel record-section" id="overview" aria-labelledby="ovTitle">
          <div class="card-head"><h2 id="ovTitle">Latest vitals</h2>
            <?php if ($latest): ?><span class="meta">Recorded <?= e(fmt_date($latest['consultation_date'], 'M j, Y g:i A')) ?> · <?= e($latest['doctor_name']) ?></span><?php endif; ?></div>
          <?php if (!can('consultations.view')): ?>
            <p class="muted">Clinical notes are visible to clinicians only.</p>
          <?php elseif (!$latest): echo empty_state('No vitals recorded yet.', 'Vitals appear here once a nurse or doctor records them at a visit.');
          else: ?>
          <ul class="vitals">
            <li><span>Blood pressure</span><?= e($latest['blood_pressure'] ?: '—') ?></li>
            <li><span>Temperature</span><?= $latest['temperature_c'] ? e($latest['temperature_c']) . ' °C' : '—' ?></li>
            <li><span>Pulse</span><?= $latest['pulse_rate'] ? e($latest['pulse_rate']) . ' bpm' : '—' ?></li>
            <li><span>Respiration</span><?= $latest['respiratory_rate'] ? e($latest['respiratory_rate']) . '/min' : '—' ?></li>
            <li><span>Weight</span><?= $latest['weight_kg'] ? e($latest['weight_kg']) . ' kg' : '—' ?></li>
            <li><span>Height</span><?= $latest['height_cm'] ? e($latest['height_cm']) . ' cm' : '—' ?></li>
          </ul>
          <p><strong>Last diagnosis:</strong> <?= e($latest['dx'] ?: 'Not yet recorded') ?></p>
          <?php endif; ?>
        </section>

        <section class="panel record-section" id="activity" aria-labelledby="actTitle">
          <div class="card-head"><h2 id="actTitle">Recent activity</h2><span class="meta">Newest first<?= count($events) === 12 ? ', last 12 entries' : '' ?></span></div>
          <?php if (!$events): echo empty_state('Nothing recorded yet.', 'Visits, lab tests and prescriptions appear here as they happen.'); else: ?>
          <ol class="timeline">
            <?php foreach ($events as $ev): ?>
            <li class="<?= e($ev['cls']) ?>">
              <p class="tl-date"><?= e(date('j M', strtotime($ev['t']))) ?><small><?= e(date('Y', strtotime($ev['t'])) === date('Y') ? date('g:i A', strtotime($ev['t'])) : date('Y', strtotime($ev['t']))) ?></small></p>
              <div class="tl-body"><span class="tl-kind"><?= e($ev['kind']) ?></span>
                <?= $ev['href'] ? '<a href="' . e(url($ev['href'])) . '">' . e($ev['title']) . '</a>' : '<strong>' . e($ev['title']) . '</strong>' ?> <?= $ev['badge'] ? badge($ev['badge']) : '' ?>
                <?php if ($ev['text'] !== ''): ?><p><?= e($ev['text']) ?></p><?php endif; ?></div>
            </li>
            <?php endforeach; ?>
          </ol>
          <?php endif; ?>
        </section>

        <?php if (can('consultations.view')): ?>
        <section class="panel record-section" id="visits" aria-labelledby="visTitle">
          <div class="card-head"><h2 id="visTitle">Visit history</h2></div>
          <div class="table-wrap"><table class="table table-stack"><thead><tr><th scope="col">Date</th><th scope="col">Doctor</th><th scope="col">Complaint</th><th scope="col">Diagnosis</th><th scope="col" class="text-right">Record</th></tr></thead><tbody>
          <?php foreach ($cons as $c): ?>
            <tr><td data-label="Date" class="nowrap"><?= e(fmt_date($c['consultation_date'])) ?></td><td data-label="Doctor"><?= e($c['doctor_name']) ?></td><td data-label="Complaint"><?= e($c['chief_complaint']) ?></td><td data-label="Diagnosis"><?= e($c['dx'] ?: '—') ?></td>
                <td class="actions-cell"><a class="btn btn-sm" href="<?= e(url('consultations.php?action=view&id=' . $c['consultation_id'])) ?>">Open visit</a></td></tr>
          <?php endforeach; if (!$cons) echo empty_row(5, 'No visits yet.'); ?>
          </tbody></table></div>
        </section>
        <?php endif; ?>

        <?php if (can('lab.view')): ?>
        <section class="panel record-section" id="labs" aria-labelledby="labTitle">
          <div class="card-head"><h2 id="labTitle">Laboratory</h2></div>
          <div class="table-wrap"><table class="table table-stack"><thead><tr><th scope="col">Test</th><th scope="col">Requested</th><th scope="col">Priority</th><th scope="col">Status</th></tr></thead><tbody>
          <?php foreach ($labs as $l): ?>
            <tr><td data-label="Test"><a href="<?= e(url('lab_requests.php?action=view&id=' . $l['lab_request_id'])) ?>"><?= e($l['test_name']) ?></a></td><td data-label="Requested"><?= e(fmt_date($l['requested_at'])) ?></td><td data-label="Priority"><?= badge($l['priority']) ?></td><td data-label="Status"><?= badge($l['status']) ?></td></tr>
          <?php endforeach; if (!$labs) echo empty_row(4, 'No laboratory requests.'); ?>
          </tbody></table></div>
        </section>
        <?php endif; ?>

        <?php if (can('prescriptions.view')): ?>
        <section class="panel record-section" id="rx" aria-labelledby="rxTitle">
          <div class="card-head"><h2 id="rxTitle">Prescriptions</h2></div>
          <div class="table-wrap"><table class="table table-stack"><thead><tr><th scope="col">Rx</th><th scope="col">Date</th><th scope="col">Medicines</th><th scope="col">Status</th></tr></thead><tbody>
          <?php foreach ($rxs as $r): ?>
            <tr><td data-label="Rx"><a href="<?= e(url('prescriptions.php?action=view&id=' . $r['prescription_id'])) ?>">Rx-<?= (int) $r['prescription_id'] ?></a></td><td data-label="Date"><?= e(fmt_date($r['prescribed_at'])) ?></td><td data-label="Medicines"><?= e($r['meds']) ?></td><td data-label="Status"><?= badge($r['status']) ?></td></tr>
          <?php endforeach; if (!$rxs) echo empty_row(4, 'No prescriptions.'); ?>
          </tbody></table></div>
        </section>
        <?php endif; ?>

        <?php if (can('appointments.view')): ?>
        <section class="panel record-section" id="appts" aria-labelledby="apTitle">
          <div class="card-head"><h2 id="apTitle">Appointments</h2></div>
          <div class="table-wrap"><table class="table table-stack"><thead><tr><th scope="col">Date</th><th scope="col">Time</th><th scope="col">Doctor</th><th scope="col">Reason</th><th scope="col">Status</th></tr></thead><tbody>
          <?php foreach ($appts as $a): ?>
            <tr><td data-label="Date" class="nowrap"><?= e(fmt_date($a['appointment_date'])) ?></td><td data-label="Time"><?= e(fmt_time($a['appointment_time'])) ?></td><td data-label="Doctor"><?= e($a['doctor_name']) ?></td><td data-label="Reason"><?= e($a['reason']) ?></td><td data-label="Status"><?= badge($a['status']) ?></td></tr>
          <?php endforeach; if (!$appts) echo empty_row(5, 'No appointments.', '', can('appointments.manage') ? '<a class="btn btn-primary" href="' . e(url('appointments.php?patient_id=' . $id)) . '">Book appointment</a>' : ''); ?>
          </tbody></table></div>
        </section>
        <?php endif; ?>
      </div>

      <aside class="panel record-section" id="details" aria-labelledby="detTitle">
        <h2 id="detTitle">Personal details</h2>
        <dl class="dl">
          <?php if ($scope['contact']): ?>
          <dt>Civil status</dt><dd><?= e($p['civil_status']) ?></dd>
          <dt>Mobile</dt><dd><?= e($p['contact_no'] ?: '—') ?></dd>
          <dt>Email</dt><dd><?= e($p['email'] ?: '—') ?></dd>
          <dt>Address</dt><dd><?= e($p['address'] ?: '—') ?></dd>
          <dt>Emergency contact</dt><dd><?= e($p['emergency_contact_name'] ?: '—') ?><?= $p['emergency_contact_no'] ? '<br>' . e($p['emergency_contact_no']) : '' ?></dd>
          <?php endif; ?>
          <dt>PhilHealth no.</dt>
          <dd><?= e($reveal ? ($phil ?? '—') : mask($phil)) ?>
            <?php if ($phil && $scope['sensitive'] && !$reveal): ?><br><a class="small" href="<?= e(url('patients.php?action=view&id=' . $id . '&reveal=1')) ?>">Show full number (logged)</a><?php endif; ?></dd>
          <dt>Registered</dt><dd><?= e(fmt_date($p['created_at'])) ?></dd>
        </dl>
        <?php if (can('patients.archive')): ?>
          <form method="post" data-confirm="<?= $p['is_archived'] ? 'Restore this patient to the active list?' : 'Archive this patient? The record is kept and can be restored; it is never deleted.' ?>">
            <?= csrf_field() ?><input type="hidden" name="op" value="archive"><input type="hidden" name="archived" value="<?= $p['is_archived'] ? 0 : 1 ?>">
            <button class="btn btn-ghost" type="submit"><?= $p['is_archived'] ? 'Restore patient' : 'Archive patient' ?></button>
          </form>
        <?php endif; ?>
      </aside>
    </div>
    <?php
    render_footer();
    exit;
}

// ---------- FORM ----------
if ($action === 'new' || ($action === 'edit' && $id)) {
    $action === 'new' ? require_perm('patients.create') : require_perm('patients.edit');
    $p = $id ? row('SELECT * FROM patients WHERE patient_id = ?', [$id]) : [];
    if ($id && !$p) { redirect('patients.php'); }
    if ($id && !is_post()) {
        audit_log('VIEW', 'patients', $id, 'Opened patient record for editing ' . $p['patient_code']);   // A-M04: edit load is a chart read
    }
    $f = fn($k) => e(old($k, $p[$k] ?? ''));
    render_header($id ? 'Edit patient details' : 'Register a patient', '', [
        'back' => $id ? ['Back to chart', 'patients.php?action=view&id=' . $id] : ['Patients', $backToList],
        'sub' => $id ? $p['last_name'] . ', ' . $p['first_name'] . ' (' . $p['patient_code'] . ')' : 'Fields marked * are required. A patient ID is assigned when you save.',
    ]);
    ?>
    <form method="post" class="panel js-validate" novalidate>
      <?= csrf_field() ?><input type="hidden" name="op" value="save">
      <?php if ($errors): ?><div class="alert alert-error" role="alert"><?= icon('alert') ?><div><strong>The patient was not saved.</strong> Correct <?= count($errors) === 1 ? 'the highlighted field' : 'the ' . count($errors) . ' highlighted fields' ?>; everything else you typed is kept.</div></div><?php endif; ?>
      <fieldset>
        <legend>Identity</legend>
        <div class="form-grid">
          <label>First name *<input name="first_name" required maxlength="60" autocomplete="off" value="<?= $f('first_name') ?>"><?= field_error($errors, 'first_name') ?></label>
          <label>Middle name<input name="middle_name" maxlength="60" autocomplete="off" value="<?= $f('middle_name') ?>"><?= field_error($errors, 'middle_name') ?></label>
          <label>Last name *<input name="last_name" required maxlength="60" autocomplete="off" value="<?= $f('last_name') ?>"><?= field_error($errors, 'last_name') ?></label>
          <label>Birth date *<input type="date" name="birth_date" required min="1900-01-01" max="<?= date('Y-m-d') ?>" value="<?= $f('birth_date') ?>"><?= field_error($errors, 'birth_date') ?></label>
          <label>Sex *<select name="sex" required><?= enum_options(PATIENT_SEX, old('sex', $p['sex'] ?? ''), '— Select —') ?></select><?= field_error($errors, 'sex') ?></label>
          <label>Civil status<select name="civil_status"><?= enum_options(PATIENT_CIVIL, old('civil_status', $p['civil_status'] ?? 'Single')) ?></select><?= field_error($errors, 'civil_status') ?></label>
        </div>
      </fieldset>
      <fieldset>
        <legend>Clinical alerts</legend>
        <div class="form-grid">
          <label>Blood type<select name="blood_type"><?= enum_options(PATIENT_BLOOD, old('blood_type', $p['blood_type'] ?? 'Unknown')) ?></select><?= field_error($errors, 'blood_type') ?></label>
          <label class="span-2">Allergies<input name="allergies" maxlength="255" value="<?= $f('allergies') ?>" placeholder="e.g. Penicillin; leave blank if none known" aria-describedby="allergyHint">
            <span class="hint" id="allergyHint">Shown in red on the chart, consultation, prescription and dispensing screens.</span><?= field_error($errors, 'allergies') ?></label>
        </div>
      </fieldset>
      <fieldset>
        <legend>Contact</legend>
        <div class="form-grid">
          <label>Mobile no.<input name="contact_no" inputmode="tel" data-pattern="^(\+63|0)9\d{9}$" data-msg="Use 09XXXXXXXXX or +639XXXXXXXXX." maxlength="13" placeholder="09XXXXXXXXX" value="<?= $f('contact_no') ?>"><?= field_error($errors, 'contact_no') ?></label>
          <label>Email<input type="email" name="email" maxlength="120" value="<?= $f('email') ?>"><?= field_error($errors, 'email') ?></label>
          <label class="span-2">Address<input name="address" maxlength="255" value="<?= $f('address') ?>"><?= field_error($errors, 'address') ?></label>
          <label>Emergency contact name<input name="emergency_contact_name" maxlength="120" value="<?= $f('emergency_contact_name') ?>"><?= field_error($errors, 'emergency_contact_name') ?></label>
          <label>Emergency contact no.<input name="emergency_contact_no" inputmode="tel" data-pattern="^(\+63|0)9\d{9}$" data-msg="Use 09XXXXXXXXX or +639XXXXXXXXX." maxlength="13" value="<?= $f('emergency_contact_no') ?>"><?= field_error($errors, 'emergency_contact_no') ?></label>
        </div>
      </fieldset>
      <fieldset>
        <legend>Sensitive identifier</legend>
        <div class="form-grid">
          <label>PhilHealth no.<input name="philhealth_no" maxlength="14" autocomplete="off" placeholder="<?= $id && !empty($p['philhealth_no_enc']) ? 'Saved — leave blank to keep' : '12-345678901-2' ?>" aria-describedby="philHint">
            <span class="hint" id="philHint">Stored encrypted; shown masked on the chart.</span><?= field_error($errors, 'philhealth_no') ?></label>
          <?php if ($id && !empty($p['philhealth_no_enc'])): ?><label class="check"><input type="checkbox" name="clear_philhealth" value="1"> Remove the saved PhilHealth no.</label><?php endif; ?>
        </div>
      </fieldset>
      <div class="form-actions">
        <button class="btn btn-primary" type="submit"><?= $id ? 'Save changes' : 'Register patient' ?></button>
        <a class="btn" href="<?= e(url($id ? 'patients.php?action=view&id=' . $id : $backToList)) ?>">Cancel</a>
      </div>
    </form>
    <?php
    render_footer();
    exit;
}

// ---------- Search and paged list ----------
$search = get('q');
$archived = can('patients.archive') && get('archived') === '1';
$_SESSION['return']['patients'] = 'patients.php' . qs();      // "Back to patients" returns to this search/page
[$orderBy, $sortControl] = list_sort([
    'name' => ['Name', ['last_name', 'first_name', 'middle_name'], 'text'],
    'code' => ['Patient ID', 'patient_code', 'number'],
    'age' => ['Age', 'age', 'age'],
    'sex' => ['Sex', 'CAST(sex AS CHAR)', 'text'],
    'mobile' => ['Mobile', 'contact_no', 'text'],
], 'patient_id');
$where = $archived ? '1=1' : 'is_archived = 0';
$params = [];
if ($search !== '') {
    $where .= " AND (patient_code LIKE ? OR first_name LIKE ? OR last_name LIKE ?
                OR CONCAT(first_name, ' ', last_name) LIKE ? OR contact_no LIKE ?)";
    $params = array_fill(0, 5, "%$search%");
}
$pg = paginate((int) val("SELECT COUNT(*) FROM patients WHERE $where", $params));
$list = rows("SELECT patient_id, patient_code, first_name, middle_name, last_name, birth_date, sex, contact_no, is_archived,
                    TIMESTAMPDIFF(YEAR, birth_date, CURDATE()) AS age
              FROM patients WHERE $where ORDER BY $orderBy LIMIT {$pg['limit']} OFFSET {$pg['offset']}", $params);
if ($search !== '') {
    audit_log('SEARCH', 'patients', null, 'Searched patients: ' . mb_substr($search, 0, 60) . ' (' . $pg['total'] . ' found)');
}

render_header('Patients', '', [
    'sub' => 'Search by name, patient ID or mobile number.',
    'actions' => can('patients.create') ? '<a class="btn btn-primary" href="' . e(url('patients.php?action=new')) . '">' . icon('plus') . 'Register patient</a>' : '',
]);
?>
<form method="get" class="toolbar" role="search" aria-label="Search patients">
  <div class="filters">
    <label>Search<input type="search" name="q" value="<?= e($search) ?>" placeholder="Name, ID or mobile" maxlength="100"></label>
    <?php if (can('patients.archive')): ?><label class="check"><input type="checkbox" name="archived" value="1"<?= checked($archived) ?>> Include archived</label><?php endif; ?>
    <?= $sortControl ?>
    <button class="btn" type="submit"><?= icon('search') ?>Search</button>
  </div>
</form>
<?= filter_chips(['q' => $search !== '' ? '“' . $search . '”' : '', 'archived' => $archived ? 'Including archived' : ''], 'patients.php') ?>
<section class="panel" aria-labelledby="plTitle">
  <div class="card-head"><h2 id="plTitle"><?= $search !== '' ? 'Search results' : 'All patients' ?></h2><span class="meta"><?= (int) $pg['total'] ?> <?= (int) $pg['total'] === 1 ? 'patient' : 'patients' ?></span></div>
  <div class="table-wrap"><table class="table table-stack">
    <thead><tr><th scope="col">Patient ID</th><th scope="col">Patient</th><th scope="col">Sex</th><th scope="col">Age</th><th scope="col">Mobile</th><th scope="col" class="text-right">Chart</th></tr></thead>
    <tbody>
    <?php foreach ($list as $r): ?>
      <tr>
        <td data-label="Patient ID"><?= e($r['patient_code']) ?></td>
        <td data-label="Patient"><a href="<?= e(url('patients.php?action=view&id=' . $r['patient_id'])) ?>"><strong><?= e($r['last_name'] . ', ' . $r['first_name'] . ' ' . ($r['middle_name'] ?? '')) ?></strong></a> <?= $r['is_archived'] ? badge('Archived') : '' ?></td>
        <td data-label="Sex"><?= e($r['sex']) ?></td><td data-label="Age"><?= (int) $r['age'] ?></td><td data-label="Mobile"><?= e($r['contact_no'] ?: '—') ?></td>
        <td class="actions-cell"><a class="btn btn-sm" href="<?= e(url('patients.php?action=view&id=' . $r['patient_id'])) ?>">Open chart</a></td>
      </tr>
    <?php endforeach;
    if (!$list) echo empty_row(6, $search !== '' ? 'No patient matches “' . $search . '”.' : 'No patients registered yet.',
        $search !== '' ? 'Check the spelling, try the patient ID or mobile number, or register a new patient.' : '',
        can('patients.create') ? '<a class="btn btn-primary" href="' . e(url('patients.php?action=new')) . '">Register patient</a>' : ''); ?>
    </tbody>
  </table></div>
  <?= pager($pg) ?>
</section>
<?php render_footer();
