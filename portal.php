<?php
/**
 * Patient portal: a patient sees ONLY their own records (every query is filtered by the linked patient id).
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
require_perm('portal.self');
$pid = own_patient_id();
if (!$pid) {
    deny('This account is not linked to a patient record.');
}
audit_log('VIEW', 'portal', $pid, 'Patient viewed own records');

$p = row('SELECT * FROM patients WHERE patient_id = ?', [$pid]);
$appts = rows('SELECT * FROM v_appointment_details WHERE patient_id = ? ORDER BY appointment_date DESC, appointment_time DESC', [$pid]);
$upcoming = array_values(array_filter($appts, fn($a) => $a['appointment_date'] >= date('Y-m-d') && in_array($a['status'], ['Scheduled', 'Checked-In'], true)));
usort($upcoming, fn($a, $b) => [$a['appointment_date'], $a['appointment_time']] <=> [$b['appointment_date'], $b['appointment_time']]);
$cons = rows("SELECT c.consultation_id, c.consultation_date, c.doctor_name, c.chief_complaint, c.plan,
                     (SELECT GROUP_CONCAT(dg.description SEPARATOR '; ') FROM consultation_diagnoses cd JOIN diagnoses dg ON dg.diagnosis_id = cd.diagnosis_id WHERE cd.consultation_id = c.consultation_id) AS dx
              FROM v_consultation_details c WHERE c.patient_id = ? ORDER BY c.consultation_date DESC", [$pid]);
$rx = rows("SELECT rx.prescription_id, rx.prescribed_at, rx.status, m.generic_name, m.strength, pi.dosage, pi.frequency, pi.duration_days
            FROM prescriptions rx JOIN consultations c ON c.consultation_id = rx.consultation_id JOIN appointments a ON a.appointment_id = c.appointment_id
            JOIN prescription_items pi ON pi.prescription_id = rx.prescription_id JOIN medicines m ON m.medicine_id = pi.medicine_id
            WHERE a.patient_id = ? AND rx.status <> 'Cancelled' ORDER BY rx.prescribed_at DESC", [$pid]);
$labs = rows("SELECT lr.lab_request_id, t.test_name, lr.status, lr.result_text, lr.result_file, lr.completed_at, lr.requested_at FROM lab_requests lr
              JOIN lab_tests t ON t.lab_test_id = lr.lab_test_id JOIN consultations c ON c.consultation_id = lr.consultation_id
              JOIN appointments a ON a.appointment_id = c.appointment_id WHERE a.patient_id = ? ORDER BY lr.requested_at DESC", [$pid]);
$bills = rows("SELECT * FROM v_bill_summary WHERE patient_id = ? AND status <> 'Void' ORDER BY bill_date DESC", [$pid]);
$pays = rows('SELECT p.payment_id, p.bill_id, p.amount, p.payment_method, p.paid_at FROM payments p JOIN billing b ON b.bill_id = p.bill_id WHERE b.patient_id = ? ORDER BY p.paid_at DESC', [$pid]);
$doctors = rows("SELECT doctor_id, CONCAT(doctor_name, ' — ', specialization) AS label FROM v_doctors WHERE employee_status = 'Active' ORDER BY doctor_name");
$due = array_sum(array_column(array_filter($bills, fn($b) => in_array($b['status'], ['Unpaid', 'Partially Paid'], true)), 'balance'));

render_header('My health records', '', ['head' => false]);
?>
<h1>My health dashboard</h1>
<div class="role-stats">
  <a href="#appts">Upcoming visits<strong><?= count($upcoming) ?></strong></a>
  <a href="#labs">Lab results ready<strong><?= count(array_filter($labs, fn($lab) => $lab['status'] === 'Completed')) ?></strong></a>
  <a href="#bills">Amount due<strong><?= e(money($due)) ?></strong></a>
</div>
<?= patient_band($p, '', $upcoming
    ? '<strong>Next appointment:</strong> ' . e(fmt_date($upcoming[0]['appointment_date'], 'l, M j') . ' at ' . fmt_time($upcoming[0]['appointment_time'])) . ' with ' . e($upcoming[0]['doctor_name']) . ' ' . badge($upcoming[0]['status'])
    : '<span>You have no upcoming appointment.</span> <a class="btn btn-sm btn-primary" href="#book">Book one</a>') ?>
<p class="small muted">To correct your personal details or allergies, please tell the front desk at your next visit.</p>

<ul class="section-nav" aria-label="Sections">
  <li><a href="#book">Book</a></li><li><a href="#appts">Appointments</a></li><li><a href="#visits">Visits</a></li>
  <li><a href="#meds">Medicines</a></li><li><a href="#labs">Lab results</a></li><li><a href="#bills">Bills</a></li>
</ul>

<div class="grid-2">
  <form class="panel js-validate record-section" id="portalBook" novalidate aria-labelledby="book">
    <h2 id="book">Book an appointment</h2>
    <label>Doctor *<select id="apDoctor" required><?= options($doctors, 'doctor_id', 'label') ?></select></label>
    <div class="form-grid">
      <label>Date *<input type="date" id="apDate" min="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d', strtotime('+' . PORTAL_BOOK_DAYS . ' days')) ?>" value="<?= date('Y-m-d', strtotime('+1 day')) ?>" required></label>
      <label>Time *<select id="apTime" required><option value="">Pick a doctor and date</option></select></label>
    </div>
    <label>Reason for the visit *<input id="apReason" maxlength="255" required></label>
    <button class="btn btn-primary" type="submit">Book appointment</button>
    <div id="apMsg" role="status" aria-live="polite"></div>
  </form>

  <section class="panel record-section" aria-labelledby="appts">
    <h2 id="appts">My appointments</h2>
    <div class="table-wrap"><table class="table table-stack"><thead><tr><th scope="col">When</th><th scope="col">Doctor</th><th scope="col">Status</th><th scope="col"><span class="sr-only">Action</span></th></tr></thead><tbody>
    <?php foreach ($appts as $a): ?>
      <tr><td data-label="When"><?= e(fmt_date($a['appointment_date'])) ?><span class="sub"><?= e(fmt_time($a['appointment_time'])) ?></span></td><td data-label="Doctor"><?= e($a['doctor_name']) ?></td><td data-label="Status"><?= badge($a['status']) ?></td>
        <td class="actions-cell"><?php if ($a['status'] === 'Scheduled' && $a['appointment_date'] >= date('Y-m-d')): ?>
          <button class="btn btn-sm btn-ghost js-cancel-appt" data-id="<?= (int) $a['appointment_id'] ?>" data-when="<?= e(fmt_date($a['appointment_date']) . ' ' . fmt_time($a['appointment_time'])) ?>" type="button">Cancel</button><?php endif; ?></td></tr>
    <?php endforeach; if (!$appts) echo empty_row(4, 'No appointments yet.', 'Book your first visit with the form on this page.'); ?>
    </tbody></table></div>
  </section>
</div>

<section class="panel record-section" aria-labelledby="visits"><h2 id="visits">Visits and doctor's instructions</h2>
  <div class="table-wrap"><table class="table table-stack"><thead><tr><th scope="col">Date</th><th scope="col">Doctor</th><th scope="col">Reason</th><th scope="col">Diagnosis</th><th scope="col">Instructions</th></tr></thead><tbody>
  <?php foreach ($cons as $c): ?>
    <tr><td data-label="Date"><?= e(fmt_date($c['consultation_date'])) ?></td><td data-label="Doctor"><?= e($c['doctor_name']) ?></td><td data-label="Reason"><?= e($c['chief_complaint']) ?></td><td data-label="Diagnosis"><?= e($c['dx'] ?: '—') ?></td><td data-label="Instructions"><?= e($c['plan'] ?: '—') ?></td></tr>
  <?php endforeach; if (!$cons) echo empty_row(5, 'No visits recorded yet.'); ?>
  </tbody></table></div>
</section>

<div class="grid-2">
  <section class="panel record-section" aria-labelledby="meds"><h2 id="meds">Medicines prescribed</h2>
    <div class="table-wrap"><table class="table table-stack"><thead><tr><th scope="col">Medicine</th><th scope="col">How to take it</th><th scope="col">Status</th></tr></thead><tbody>
    <?php foreach ($rx as $r): ?>
      <tr><td data-label="Medicine"><?= e($r['generic_name'] . ' ' . $r['strength']) ?><span class="sub"><?= e(fmt_date($r['prescribed_at'])) ?></span></td><td data-label="How to take it"><?= e($r['dosage'] . ', ' . $r['frequency'] . ' for ' . $r['duration_days'] . ' days') ?></td><td data-label="Status"><?= badge($r['status']) ?></td></tr>
    <?php endforeach; if (!$rx) echo empty_row(3, 'No medicines prescribed.'); ?>
    </tbody></table></div>
  </section>
  <section class="panel record-section" aria-labelledby="labs"><h2 id="labs">Laboratory results</h2>
    <div class="table-wrap"><table class="table table-stack"><thead><tr><th scope="col">Test</th><th scope="col">Status</th><th scope="col">Result</th></tr></thead><tbody>
    <?php foreach ($labs as $l): ?>
      <tr><td data-label="Test"><?= e($l['test_name']) ?><span class="sub"><?= e(fmt_date($l['requested_at'])) ?></span></td><td data-label="Status"><?= badge($l['status']) ?></td>
        <td data-label="Result"><?= $l['status'] === 'Completed' ? e($l['result_text'] ?: '') . ($l['result_file'] ? ' <a href="' . e(url('download.php?lab=' . $l['lab_request_id'])) . '">Download file</a>' : '') : '<span class="muted">Not ready yet</span>' ?></td></tr>
    <?php endforeach; if (!$labs) echo empty_row(3, 'No laboratory tests.'); ?>
    </tbody></table></div>
  </section>
</div>

<section class="panel record-section" aria-labelledby="bills"><div class="card-head"><h2 id="bills">Bills and receipts</h2><span class="meta">Amount due now: <strong><?= money($due) ?></strong></span></div>
  <div class="table-wrap"><table class="table table-stack"><thead><tr><th scope="col">Bill</th><th scope="col">Date</th><th scope="col" class="num">Amount</th><th scope="col" class="num">Paid</th><th scope="col" class="num">Balance</th><th scope="col">Status</th></tr></thead><tbody>
  <?php foreach ($bills as $b): ?>
    <tr><td data-label="Bill">#<?= (int) $b['bill_id'] ?></td><td data-label="Date"><?= e(fmt_date($b['bill_date'])) ?></td><td data-label="Amount" class="num"><?= money($b['net_amount']) ?></td><td data-label="Paid" class="num"><?= money($b['amount_paid']) ?></td><td data-label="Balance" class="num"><?= money($b['balance']) ?></td><td data-label="Status"><?= badge($b['status']) ?></td></tr>
  <?php endforeach; if (!$bills) echo empty_row(6, 'No bills.'); ?>
  </tbody></table></div>
  <?php if ($pays): ?>
  <h3>Receipts</h3>
  <ul class="plain-list">
  <?php foreach ($pays as $py): ?><li class="ready-item"><span><a href="<?= e(url('payments.php?action=receipt&id=' . $py['payment_id'])) ?>"><?= sprintf('OR-%06d', $py['payment_id']) ?></a> · <?= e(fmt_date($py['paid_at'])) ?> · <?= e($py['payment_method']) ?></span><strong><?= money($py['amount']) ?></strong></li><?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
<?php render_footer();
