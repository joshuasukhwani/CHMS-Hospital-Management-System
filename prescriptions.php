<?php
/**
 * Module 6: Prescription Management.
 * Doctors write prescriptions; pharmacists dispense them via stored procedure sp_dispense_prescription (one
 * transaction: all lines are deducted or none, and a second dispense of the same prescription is refused).
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
require_perm('prescriptions.view', 'prescriptions.create');

$action = get('action', 'list');
$id = int_param('id');
$errors = [];

function consultation_for_doctor(int $cid, array $user): array
{
    $c = row('SELECT c.*, a.status AS appt_status FROM v_consultation_details c JOIN appointments a ON a.appointment_id = c.appointment_id WHERE c.consultation_id = ?', [$cid]);
    if (!$c) {
        deny('Consultation not found.');
    }
    if (!can('prescriptions.create') || (int) $c['doctor_id'] !== (int) $user['doctor_id']) {
        deny('Only the attending doctor can write a prescription for this consultation.');
    }
    if (in_array($c['appt_status'], ['Cancelled', 'No-Show'], true)) {
        flash('error', 'This visit is closed (' . $c['appt_status'] . '), so no prescription can be added.');
        redirect('consultations.php?action=view&id=' . $cid);
    }
    return $c;
}

if (is_post()) {
    verify_csrf();
    $op = post('op');

    if ($op === 'create') {
        $cid = int_param('consultation_id');
        consultation_for_doctor($cid, $user);
        $items = [];
        $meds = (array) ($_POST['medicine_id'] ?? []);
        $active = array_map('intval', array_column(rows('SELECT medicine_id FROM medicines WHERE is_active = 1'), 'medicine_id'));
        foreach ($meds as $i => $mid) {
            $mid = (int) $mid;
            if (!$mid) continue;
            $line = [
                'medicine_id' => $mid,
                'dosage' => trim((string) ($_POST['dosage'][$i] ?? '')),
                'frequency' => trim((string) ($_POST['frequency'][$i] ?? '')),
                'duration_days' => filter_var($_POST['duration_days'][$i] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 365]]),
                'quantity' => filter_var($_POST['quantity'][$i] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]),
            ];
            if (!in_array($mid, $active, true)) {
                $errors[] = 'Line ' . ($i + 1) . ': choose an active medicine from the list.';
            }
            if ($line['dosage'] === '' || $line['frequency'] === '' || $line['duration_days'] === false || $line['quantity'] === false
                || mb_strlen($line['dosage']) > 60 || mb_strlen($line['frequency']) > 60) {
                $errors[] = 'Line ' . ($i + 1) . ': dosage, frequency, days (1–365) and quantity (1–1000) are required.';
            }
            if (isset($items[$mid])) {
                $errors[] = 'The same medicine is listed twice. Combine the lines.';
            }
            $items[$mid] = $line;
        }
        if (!$items) {
            $errors[] = 'Add at least one medicine.';
        }
        if (!$errors) {
            try {
                $rxId = in_tx(function () use ($cid, $items) {
                    q('INSERT INTO prescriptions (consultation_id, notes) VALUES (?, ?)', [$cid, nullable(mb_substr(post('notes'), 0, 255))]);
                    $rxId = (int) db()->lastInsertId();
                    foreach ($items as $it) {
                        q('INSERT INTO prescription_items (prescription_id, medicine_id, dosage, frequency, duration_days, quantity) VALUES (?,?,?,?,?,?)',
                            [$rxId, $it['medicine_id'], $it['dosage'], $it['frequency'], $it['duration_days'], $it['quantity']]);
                    }
                    return $rxId;
                });
                audit_log('CREATE', 'prescriptions', $rxId, count($items) . ' item(s) prescribed for consultation #' . $cid);
                flash('success', 'Prescription Rx-' . $rxId . ' saved and sent to the pharmacy.');
                redirect('prescriptions.php?action=view&id=' . $rxId);
            } catch (PDOException $e) {
                $errors[] = db_error_message($e);
            }
        }
        $action = 'new';
        $_GET['consultation_id'] = $cid;
    }

    if ($op === 'dispense' && $id) {
        require_perm('prescriptions.dispense');
        try {
            call_proc('CALL sp_dispense_prescription(?, ?)', [$id, uid()]);
            audit_log('DISPENSE', 'prescriptions', $id, 'Prescription dispensed, stock deducted');
            flash('success', 'Rx-' . $id . ' dispensed and stock deducted. The visit can now be billed with these medicines.');
        } catch (PDOException $e) {
            audit_log('DISPENSE_FAILED', 'prescriptions', $id, db_error_message($e));
            flash('error', db_error_message($e));
        }
        redirect('prescriptions.php?action=view&id=' . $id);
    }

    if ($op === 'cancel' && $id) {
        $rx = row('SELECT rx.*, c.doctor_id FROM prescriptions rx JOIN v_consultation_details c ON c.consultation_id = rx.consultation_id WHERE rx.prescription_id = ?', [$id]);
        if (!$rx || !can('prescriptions.create') || (int) $rx['doctor_id'] !== (int) $user['doctor_id']) {
            deny('Only the prescribing doctor can cancel this prescription.');
        }
        $n = q("UPDATE prescriptions SET status = 'Cancelled' WHERE prescription_id = ? AND status = 'Pending'", [$id])->rowCount();
        if ($n) {
            audit_log('CANCEL', 'prescriptions', $id, 'Prescription cancelled');
            flash('success', 'Prescription cancelled.');
        } else {
            flash('error', 'Only a pending prescription can be cancelled; this one is already ' . strtolower((string) $rx['status']) . '.');
        }
        redirect('prescriptions.php?action=view&id=' . $id);
    }
}

// ---------- NEW ----------
if ($action === 'new') {
    $cid = int_param('consultation_id');
    $c = consultation_for_doctor($cid, $user);
    $meds = rows("SELECT medicine_id, CONCAT(generic_name, IFNULL(CONCAT(' (', brand_name, ')'), ''), ' ', strength, ' ', dosage_form, ' — ', stock_qty, ' in stock') AS label
                  FROM medicines WHERE is_active = 1 ORDER BY generic_name");
    $pat = patient_fields(row('SELECT * FROM patients WHERE patient_id = ?', [$c['patient_id']]));
    $old = fn($k, $i, $d = '') => e($_POST[$k][$i] ?? $d);
    $lines = max(1, count(array_filter((array) ($_POST['medicine_id'] ?? []))));
    render_header('New prescription — ' . $c['patient_name'], '', ['head' => false]);
    ?>
    <a class="back-link" href="<?= e(url('consultations.php?action=view&id=' . $cid)) ?>"><?= icon('back') ?>Back to visit</a>
    <?= patient_band($pat, '', '<strong>Visit:</strong> ' . e(fmt_date($c['consultation_date'], 'M j, Y')) . ' with ' . e($c['doctor_name']), true, 'p') ?>
    <form method="post" class="panel" id="rxForm" aria-labelledby="rxTitle">
      <h1 id="rxTitle">New prescription</h1>
      <?= csrf_field() ?><input type="hidden" name="op" value="create"><input type="hidden" name="consultation_id" value="<?= $cid ?>">
      <?php if ($errors): ?><div class="alert alert-error" role="alert"><?= icon('alert') ?><div><strong>Not saved.</strong><ul><?php foreach ($errors as $er): ?><li><?= e($er) ?></li><?php endforeach; ?></ul></div></div><?php endif; ?>
      <div class="table-wrap"><table class="table rx-table">
        <thead><tr><th scope="col">Medicine</th><th scope="col">Dosage</th><th scope="col">Frequency</th><th scope="col">Days</th><th scope="col">Qty</th><th scope="col"><span class="sr-only">Remove</span></th></tr></thead>
        <tbody id="rxRows">
        <?php for ($i = 0; $i < $lines; $i++): ?>
          <tr class="rx-row">
            <td><select name="medicine_id[]" required aria-label="Medicine"><?= options($meds, 'medicine_id', 'label', $_POST['medicine_id'][$i] ?? '') ?></select></td>
            <td><input name="dosage[]" maxlength="60" placeholder="500 mg" required aria-label="Dosage" value="<?= $old('dosage', $i) ?>"></td>
            <td><input name="frequency[]" maxlength="60" placeholder="Every 8 hours" required aria-label="Frequency" value="<?= $old('frequency', $i) ?>"></td>
            <td><input type="number" name="duration_days[]" min="1" max="365" required aria-label="Days" value="<?= $old('duration_days', $i, '7') ?>"></td>
            <td><input type="number" name="quantity[]" min="1" max="1000" required aria-label="Quantity" value="<?= $old('quantity', $i, '21') ?>"></td>
            <td><button type="button" class="btn btn-sm btn-ghost js-remove-row" aria-label="Remove this line"><?= icon('close') ?></button></td>
          </tr>
        <?php endfor; ?>
        </tbody>
      </table></div>
      <p><button type="button" class="btn btn-sm" id="addRxRow"><?= icon('plus') ?>Add another medicine</button></p>
      <label>Notes for the pharmacist<input name="notes" maxlength="255" value="<?= e(post('notes')) ?>"></label>
      <div class="form-actions"><button class="btn btn-primary" type="submit">Save and send to pharmacy</button>
        <a class="btn" href="<?= e(url('consultations.php?action=view&id=' . $cid)) ?>">Cancel</a></div>
    </form>
    <?php render_footer();
    exit;
}

// ---------- VIEW (pharmacy dispensing view) ----------
if ($action === 'view' && $id) {
    $rx = row('SELECT rx.*, c.patient_id, c.patient_name, c.patient_code, c.doctor_name, c.doctor_id, c.consultation_date, u.username AS dispensed_by_name
               FROM prescriptions rx JOIN v_consultation_details c ON c.consultation_id = rx.consultation_id
               LEFT JOIN users u ON u.user_id = rx.dispensed_by WHERE rx.prescription_id = ?', [$id]);
    if (!$rx) { flash('error', 'Prescription not found.'); redirect('prescriptions.php'); }
    audit_log('VIEW', 'prescriptions', $id, 'Viewed prescription of ' . $rx['patient_code']);
    $items = rows('SELECT pi.*, m.generic_name, m.brand_name, m.strength, m.dosage_form, m.stock_qty FROM prescription_items pi JOIN medicines m ON m.medicine_id = pi.medicine_id WHERE pi.prescription_id = ?', [$id]);
    $short = array_filter($items, fn($it) => $it['stock_qty'] < $it['quantity']);
    $pending = $rx['status'] === 'Pending';
    $pat = patient_fields(row('SELECT * FROM patients WHERE patient_id = ?', [$rx['patient_id']]));
    $acts = '<button class="btn js-print" type="button">' . icon('printer') . 'Print</button>';
    render_header('Prescription Rx-' . $id, '', ['head' => false]);
    ?>
    <link rel="stylesheet" media="print" href="<?= e(asset('assets/css/prescription-print.css')) ?>">
    <header class="print-only rx-heading">
      <img src="<?= e(asset('assets/img/kalinga.png')) ?>" alt="Kalinga Community Health Management System">
      <div><strong>Prescription</strong><span>Rx-<?= (int) $id ?> &nbsp; / &nbsp; <?= e($rx['status']) ?></span></div>
    </header>
    <div class="print-only rx-author">
      <div>Prescribed by<strong><?= e($rx['doctor_name']) ?></strong></div>
      <div>Date issued<strong><?= e(fmt_date($rx['prescribed_at'], 'M j, Y g:i A')) ?></strong></div>
    </div>
    <a class="back-link no-print" href="<?= e(url(can('prescriptions.dispense') ? 'dashboard.php' : 'prescriptions.php')) ?>"><?= icon('back') ?><?= can('prescriptions.dispense') ? 'Dispensing queue' : 'Prescriptions' ?></a>
    <?= patient_band($pat, $acts, '<strong>Rx-' . $id . '</strong> ' . badge($rx['status']) . ' prescribed by ' . e($rx['doctor_name']) . ', ' . e(fmt_date($rx['prescribed_at'], 'M j, Y g:i A')), true, 'h1') ?>
    <div class="layout-main-side">
      <section class="panel printable" aria-labelledby="linesTitle">
        <div class="card-head"><h2 id="linesTitle">Medicines</h2><?php if ($pending): ?><span class="meta no-print">Stock checked <?= e(date('g:i A')) ?></span><?php endif; ?></div>
        <div class="table-wrap"><table class="table table-stack"><thead><tr><th scope="col">Medicine</th><th scope="col">Dosage</th><th scope="col">Frequency</th><th scope="col" class="num">Days</th><th scope="col" class="num">Qty</th><?= $pending ? '<th scope="col" class="num no-print">In stock</th>' : '' ?></tr></thead><tbody>
        <?php foreach ($items as $it): $isShort = $it['stock_qty'] < $it['quantity']; ?>
          <tr><td data-label="Medicine"><strong><?= e($it['generic_name']) ?></strong> <?= e($it['brand_name'] ? '(' . $it['brand_name'] . ')' : '') ?><span class="sub"><?= e($it['strength'] . ' ' . $it['dosage_form']) ?></span></td>
            <td data-label="Dosage"><?= e($it['dosage']) ?></td><td data-label="Frequency"><?= e($it['frequency']) ?></td><td data-label="Days" class="num"><?= (int) $it['duration_days'] ?></td><td data-label="Qty" class="num"><strong><?= (int) $it['quantity'] ?></strong></td>
            <?php if ($pending): ?><td data-label="In stock" class="num no-print"><?= $isShort ? '<span class="text-danger">' . (int) $it['stock_qty'] . ' — short by ' . ((int) $it['quantity'] - (int) $it['stock_qty']) . '</span>' : (int) $it['stock_qty'] ?></td><?php endif; ?></tr>
        <?php endforeach; ?>
        </tbody></table></div>
        <?php if ($rx['notes']): ?><p><strong>Notes:</strong> <?= e($rx['notes']) ?></p><?php endif; ?>
        <?php if ($rx['status'] === 'Dispensed'): ?><p class="muted small">Dispensed by <?= e($rx['dispensed_by_name']) ?> on <?= e(fmt_date($rx['dispensed_at'], 'M j, Y g:i A')) ?>.</p><?php endif; ?>
      </section>
      <div class="no-print">
        <?php if ($pending && can('prescriptions.dispense')): ?>
        <section class="panel" aria-labelledby="dispTitle">
          <h2 id="dispTitle">Dispense</h2>
          <?php if ($short): ?>
            <div class="alert alert-error" role="alert"><?= icon('alert') ?><div><strong>Not enough stock.</strong> <?= e(implode(', ', array_map(fn($it) => $it['generic_name'] . ' ' . $it['strength'], $short))) ?>. Nothing can be dispensed until stock is received; the whole prescription is dispensed at once.</div></div>
            <?php if (can('medicines.manage')): ?><a class="btn" href="<?= e(url('medicines.php?low=1')) ?>">Receive stock</a><?php endif; ?>
          <?php else: ?>
            <p>Check the allergies above, then hand over every line. Stock is deducted for all lines together.</p>
            <form method="post" data-confirm="Dispense all <?= count($items) ?> item(s) of Rx-<?= $id ?> and deduct them from stock?"><?= csrf_field() ?><input type="hidden" name="op" value="dispense"><button class="btn btn-primary btn-lg btn-block" type="submit">Dispense and deduct stock</button></form>
          <?php endif; ?>
        </section>
        <?php endif; ?>
        <?php if ($pending && can('prescriptions.create') && (int) $rx['doctor_id'] === (int) $user['doctor_id']): ?>
          <form method="post" class="panel" data-confirm="Cancel Rx-<?= $id ?>? The pharmacy will no longer dispense it."><?= csrf_field() ?><input type="hidden" name="op" value="cancel"><h2>Cancel prescription</h2><button class="btn btn-danger" type="submit">Cancel prescription</button></form>
        <?php endif; ?>
      </div>
    </div>
    <footer class="print-only rx-end">
      <span>Confidential &middot; Patient copy</span>
      <span>Rx-<?= (int) $id ?> &nbsp; / &nbsp; <?= e($pat['patient_code']) ?></span>
    </footer>
    <?php render_footer();
    exit;
}

// ---------- LIST ----------
$params = [];
$where = ['1=1'];
$st = in_array(get('status'), ['Pending', 'Dispensed', 'Cancelled'], true) ? get('status') : '';
if ($st !== '') { $where[] = 'rx.status = ?'; $params[] = $st; }
if (get('q') !== '') { $where[] = '(c.patient_name LIKE ? OR c.patient_code LIKE ?)'; $params[] = '%' . get('q') . '%'; $params[] = '%' . get('q') . '%'; }
$w = implode(' AND ', $where);
$pg = paginate((int) val("SELECT COUNT(*) FROM prescriptions rx JOIN v_consultation_details c ON c.consultation_id = rx.consultation_id WHERE $w", $params));
[$orderBy, $sortControl] = list_sort([
    'date' => ['Date', 'rx.prescribed_at', 'date'],
    'code' => ['Patient ID', 'c.patient_code', 'number'],
    'rx' => ['Rx ID', 'rx.prescription_id', 'number'],
    'patient' => ['Patient', 'c.patient_name', 'text'],
    'doctor' => ['Doctor', 'c.doctor_name', 'text'],
    'items' => ['Items', 'items', 'number'],
    'status' => ['Status', 'CAST(rx.status AS CHAR)', 'text'],
], 'rx.prescription_id', "rx.status = 'Pending' DESC, rx.prescribed_at DESC", 'Pending first');
$list = rows("SELECT rx.*, c.patient_name, c.patient_code, c.doctor_name,
                     (SELECT COUNT(*) FROM prescription_items pi WHERE pi.prescription_id = rx.prescription_id) AS items
              FROM prescriptions rx JOIN v_consultation_details c ON c.consultation_id = rx.consultation_id
              WHERE $w ORDER BY $orderBy LIMIT {$pg['limit']} OFFSET {$pg['offset']}", $params);
render_header('Prescriptions', '', ['sub' => 'Pending prescriptions appear first by default.']);
?>
<?= filter_panel(['status' => $st, 'q' => get('q') !== '' ? '“' . get('q') . '”' : '']) ?>
<form method="get" class="toolbar" role="search" aria-label="Filter prescriptions">
  <div class="filters">
    <label>Status<select name="status"><?= enum_options(['Pending', 'Dispensed', 'Cancelled'], $st, 'All statuses') ?></select></label>
    <label>Patient<input type="search" name="q" value="<?= e(get('q')) ?>" placeholder="Patient name or ID"></label><?= $sortControl ?>
    <button class="btn" type="submit">Apply</button>
  </div>
</form>
</details>
<?= filter_chips(['status' => $st, 'q' => get('q') !== '' ? '“' . get('q') . '”' : ''], 'prescriptions.php') ?>
<section class="panel">
  <div class="table-wrap"><table class="table table-stack"><thead><tr><th scope="col">Patient ID</th><th scope="col">Rx</th><th scope="col">Date</th><th scope="col">Patient</th><th scope="col">Doctor</th><th scope="col" class="num">Items</th><th scope="col">Status</th><th scope="col" class="text-right">Open</th></tr></thead><tbody>
  <?php foreach ($list as $r): ?>
    <tr><td data-label="Patient ID"><?= e($r['patient_code']) ?></td><td data-label="Rx">Rx-<?= (int) $r['prescription_id'] ?></td><td data-label="Date"><?= e(fmt_date($r['prescribed_at'], 'M d, Y g:i A')) ?></td><td data-label="Patient"><?= e($r['patient_name']) ?></td>
      <td data-label="Doctor"><?= e($r['doctor_name']) ?></td><td data-label="Items" class="num"><?= (int) $r['items'] ?></td><td data-label="Status"><?= badge($r['status']) ?></td>
      <td class="actions-cell"><a class="btn btn-sm<?= $r['status'] === 'Pending' && can('prescriptions.dispense') ? ' btn-primary' : '' ?>" href="<?= e(url('prescriptions.php?action=view&id=' . $r['prescription_id'])) ?>"><?= $r['status'] === 'Pending' && can('prescriptions.dispense') ? 'Review & dispense' : 'Open' ?></a></td></tr>
  <?php endforeach; if (!$list) echo empty_row(8, 'No prescriptions match.', 'Clear a filter to see all prescriptions.'); ?>
  </tbody></table></div>
  <?= pager($pg) ?>
</section>
<?php render_footer();
