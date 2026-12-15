<?php
/**
 * Module 3: Appointment Scheduling.
 * The list, booking and rescheduling are clients of the REST API (api/appointments, api/doctors, api/patients) - see
 * assets/js/app.js. Status buttons on the dashboard post here (works without JavaScript). All rules: includes/workflow.php.
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
require_perm('appointments.view');

if (is_post()) {
    verify_csrf();
    require_perm('appointments.manage');
    $back = preg_match('#^(dashboard|appointments)\.php(\?[A-Za-z0-9=&_%-]*)?$#', post('back')) ? post('back') : 'appointments.php';
    try {
        if (post('op') === 'status' && in_array(post('to'), ['Checked-In', 'No-Show', 'Cancelled', 'Scheduled'], true)) {
            change_appointment_status(int_param('id'), post('to'));
            $a = row('SELECT patient_name FROM v_appointment_details WHERE appointment_id = ?', [int_param('id')]);
            flash('success', ['Checked-In' => 'Checked in', 'No-Show' => 'Marked as no-show', 'Cancelled' => 'Cancelled', 'Scheduled' => 'Check-in undone'][post('to')] . ': ' . ($a['patient_name'] ?? ''));
        }
    } catch (WorkflowError $e) {
        flash('error', $e->getMessage());
    }
    redirect($back);
}

$prePatient = null;
if (int_param('patient_id') && can('appointments.manage')) {
    $prePatient = row("SELECT patient_id, patient_code, CONCAT(last_name, ', ', first_name) AS name FROM patients WHERE patient_id = ? AND is_archived = 0", [int_param('patient_id')]);
}
$doctors = rows("SELECT doctor_id, doctor_name FROM v_doctors WHERE employee_status = 'Active' ORDER BY doctor_name");
$from = valid_ymd(get('from')) ? get('from') : (valid_ymd(get('date')) ? get('date') : date('Y-m-d'));
$to = valid_ymd(get('to')) && get('to') >= $from ? get('to') : $from;
$status = in_array(get('status'), array_merge(APPT_STATUSES, ['active']), true) ? get('status') : '';
$docSel = int_param('doctor_id') ?: ($user['doctor_id'] && !get('from') && !get('status') ? (int) $user['doctor_id'] : '');
$showForm = $prePatient || get('new') === '1';

render_header('Appointments', '', [
    'sub' => 'Find, book and update visits. Changing a filter updates the list straight away.',
    'actions' => can('appointments.manage') ? '<button class="btn btn-primary" type="button" id="newApptBtn" aria-controls="apptForm" aria-expanded="' . ($showForm ? 'true' : 'false') . '">' . icon('plus') . 'Book appointment</button>' : '',
]);
?>
<div id="appointmentsApp"
     data-can-visits="<?= can('consultations.view') ? 1 : 0 ?>"
     data-can-manage="<?= can('appointments.manage') ? 1 : 0 ?>"
     data-today="<?= date('Y-m-d') ?>"
     data-can-patients="<?= can('patients.view') ? 1 : 0 ?>">

  <?php if (can('appointments.manage')): ?>
  <form class="panel js-validate<?= $showForm ? '' : ' hidden' ?>" id="apptForm" novalidate aria-labelledby="apptFormTitle">
    <h2 id="apptFormTitle">Book an appointment</h2>
    <div class="form-grid">
      <label class="span-2">Patient *
        <input id="apPatientSearch" list="patientList" placeholder="Enter 2+ characters of a name or ID" autocomplete="off"
               value="<?= $prePatient ? e($prePatient['patient_code'] . ' — ' . $prePatient['name']) : '' ?>" required aria-describedby="apPatientHint">
        <span class="hint" id="apPatientHint">Pick from the suggestions. New patient? <a href="<?= e(url('patients.php?action=new')) ?>">Register first</a>.</span>
        <datalist id="patientList"></datalist>
        <input type="hidden" id="apPatientId" value="<?= (int) ($prePatient['patient_id'] ?? 0) ?>">
      </label>
      <label>Doctor *<select id="apDoctor" required><?= options($doctors, 'doctor_id', 'doctor_name', int_param('book_doctor') ?: null) ?></select></label>
      <label>Date *<input type="date" id="apDate" min="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>" required></label>
      <label>Time slot *<select id="apTime" required><option value="">Pick a doctor and date</option></select></label>
      <label class="span-2">Reason for visit *<input id="apReason" maxlength="255" required placeholder="e.g. Fever and cough for 3 days"></label>
    </div>
    <div class="form-actions"><button class="btn btn-primary" type="submit">Book appointment</button><button class="btn" type="button" id="apCancel">Close</button></div>
    <div id="apMsg" role="status" aria-live="polite"></div>
  </form>
  <?php endif; ?>

  <details class="filter-panel" data-open-wide><summary><span>Filters</span><span class="filter-now" id="apptFilterNow"><?= e(fmt_date($from) . ($to !== $from ? ' – ' . fmt_date($to) : '')) ?></span></summary>
  <form class="toolbar" id="apptFilters" role="search" aria-label="Filter appointments">
    <div class="filters">
      <label>From<input type="date" id="fFrom" name="from" value="<?= e($from) ?>"></label>
      <label>To<input type="date" id="fTo" name="to" value="<?= e($to) ?>"></label>
      <label>Doctor<select id="fDoctor" name="doctor_id"><?= options($doctors, 'doctor_id', 'doctor_name', $docSel, 'All doctors') ?></select></label>
      <label>Status<select id="fStatus" name="status"><option value="">All statuses</option><option value="active"<?= selected($status, 'active') ?>>All except cancelled</option><?= enum_options(APPT_STATUSES, $status) ?></select></label>
      <label>Patient<input type="search" id="fSearch" name="q" value="<?= e(get('q')) ?>" placeholder="Patient name or ID"></label>
      <?= appointment_sort()[1] ?>
    <button class="btn" type="submit">Apply</button>
    </div>
  </form>
  </details>
  <div class="chips" id="apptChips" aria-live="polite"></div>

  <section class="panel" aria-labelledby="apptListTitle">
    <div class="card-head"><h2 id="apptListTitle">Appointments</h2><span class="meta" id="apptCount" role="status" aria-live="polite"></span></div>
    <div class="table-wrap"><table class="table table-stack">
      <thead><tr><th scope="col">Patient ID</th><th scope="col">Date</th><th scope="col">Time</th><th scope="col">Patient</th><th scope="col">Doctor</th><th scope="col">Reason</th><th scope="col">Status</th><th scope="col" class="text-right">Actions</th></tr></thead>
      <tbody id="apptRows"><tr><td colspan="8" class="empty">Loading appointments…</td></tr></tbody>
    </table></div>
  </section>

  <?php if (can('appointments.manage')): ?>
  <dialog class="session" id="reschedDialog" aria-labelledby="reschedTitle">
    <form id="reschedForm" class="js-validate" novalidate>
      <h2 id="reschedTitle">Reschedule</h2>
      <p id="reschedWho" class="muted"></p>
      <label>New date *<input type="date" id="rsDate" min="<?= date('Y-m-d') ?>" required></label>
      <label>Time slot *<select id="rsTime" required><option value="">Pick a date</option></select></label>
      <div id="rsMsg" role="status" aria-live="polite"></div>
      <div class="form-actions"><button class="btn btn-primary" type="submit">Move appointment</button><button class="btn" type="button" id="rsCancel">Keep current time</button></div>
    </form>
  </dialog>
  <?php endif; ?>
</div>
<?php render_footer();
