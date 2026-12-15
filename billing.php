<?php
/**
 * Module 8: Billing. Bills are generated from completed visits with sp_generate_bill (transaction).
 * Every change to an existing bill holds the bill's row lock (with_bill_lock), the same lock a payment takes, so an
 * item edit, discount, void and payment on one bill are applied one at a time and re-checked under the lock.
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
require_perm('billing.view');

$action = get('action', 'list');
$id = int_param('id');
const ITEM_TYPES = ['Consultation', 'Laboratory', 'Medicine', 'Procedure', 'Other'];
const PAY_METHODS = ['Cash', 'GCash', 'Maya', 'Card', 'PhilHealth', 'HMO'];

if (is_post()) {
    verify_csrf();
    require_perm('billing.manage');
    $op = post('op');

    if ($op === 'generate') {
        $cid = int_param('consultation_id');
        $st = val('SELECT a.status FROM consultations c JOIN appointments a ON a.appointment_id = c.appointment_id WHERE c.consultation_id = ?', [$cid]);
        if ($st !== 'Completed') {
            flash('error', $st === null ? 'Consultation not found.' : "This visit is $st, not completed. Bill it after the doctor completes the consultation.");
            redirect('billing.php?action=generate');
        }
        try {
            $stmt = db()->prepare('CALL sp_generate_bill(?, ?, @bill_id)');
            $stmt->execute([$cid, uid()]);
            $stmt->closeCursor();
            $billId = (int) val('SELECT @bill_id');
            audit_log('CREATE', 'billing', $billId, "Bill generated from consultation #$cid");
            flash('success', "Bill #$billId generated. Review the items, then take the payment.");
            redirect('billing.php?action=view&id=' . $billId . '#pay');
        } catch (PDOException $e) {
            flash('error', db_error_message($e));
            redirect('billing.php?action=generate');
        }
    }

    if ($op === 'manual') {
        $pid = (int) val('SELECT patient_id FROM patients WHERE patient_code = ? AND is_archived = 0', [post('patient_code')]);
        if (!$pid) {
            flash('error', 'No active patient has the code “' . post('patient_code') . '”. Check the code on the patient chart.');
            redirect('billing.php?action=generate');
        }
        q('INSERT INTO billing (patient_id, created_by) VALUES (?, ?)', [$pid, uid()]);
        $billId = (int) db()->lastInsertId();
        audit_log('CREATE', 'billing', $billId, 'Manual bill created');
        flash('success', "Blank bill #$billId created. Add the items below.");
        redirect('billing.php?action=view&id=' . $billId);
    }

    try {
        if ($op === 'add_item') {
            $v = new Validator($_POST);
            $v->required('item_type', 'Type')->in('item_type', ITEM_TYPES)->required('description')->max('description', 150)
              ->required('quantity')->integer('quantity', 1)->required('unit_price', 'Unit price')->numeric('unit_price', 0, 1000000)
              ->regex('unit_price', '/^\d+(\.\d{1,2})?$/', 'Unit price can have at most two decimal places.');
            if ($v->fails()) {
                throw new WorkflowError($v->first(), 422);
            }
            with_bill_lock($id, function ($b) use ($id) {
                if (!bill_editable($b)) throw new WorkflowError('Items can only be changed on an unpaid bill with no payments.');
                q('INSERT INTO bill_items (bill_id, item_type, description, quantity, unit_price) VALUES (?,?,?,?,?)',
                    [$id, post('item_type'), post('description'), post('quantity'), post('unit_price')]);
            });
            audit_log('UPDATE', 'billing', $id, 'Item added: ' . post('description') . ' x' . post('quantity') . ' @ ' . post('unit_price'));
            flash('success', 'Item added.');
        }

        if ($op === 'remove_item') {
            $item = int_param('item_id');
            with_bill_lock($id, function ($b) use ($id, $item) {
                if (!bill_editable($b)) throw new WorkflowError('Items can only be changed on an unpaid bill with no payments.');
                $amt = val('SELECT quantity * unit_price FROM bill_items WHERE bill_item_id = ? AND bill_id = ?', [$item, $id]);
                if ($amt === null) throw new WorkflowError('That item is no longer on this bill.', 404);
                if ((float) $b['gross_amount'] - (float) $amt < (float) $b['discount']) {
                    throw new WorkflowError('Removing this item would make the discount larger than the bill. Reduce the discount first.');
                }
                q('DELETE FROM bill_items WHERE bill_item_id = ? AND bill_id = ?', [$item, $id]);
            });
            audit_log('UPDATE', 'billing', $id, 'Item removed #' . $item);
            flash('success', 'Item removed.');
        }

        if ($op === 'discount') {
            $disc = with_bill_lock($id, function ($b) use ($id) {
                if (!bill_editable($b)) throw new WorkflowError('A discount can only be set on an unpaid bill with no payments.');
                $d = post('discount_type') === 'senior' ? round($b['gross_amount'] * 0.20, 2) : post('discount');
                if (!is_numeric($d) || !preg_match('/^\d+(\.\d{1,2})?$/', (string) $d) || $d < 0 || $d > $b['gross_amount']) {
                    throw new WorkflowError('Discount must be between ₱0.00 and the gross amount (' . money($b['gross_amount']) . '), with at most two decimals.', 422);
                }
                q('UPDATE billing SET discount = ? WHERE bill_id = ?', [$d, $id]);
                return $d;
            });
            audit_log('UPDATE', 'billing', $id, 'Discount set to ' . $disc . (post('discount_type') === 'senior' ? ' (senior/PWD 20%)' : ''));
            flash('success', 'Discount set to ' . money($disc) . '.');
        }

        if ($op === 'void') {
            $reason = mb_substr(post('reason'), 0, 200);
            if ($reason === '') throw new WorkflowError('Give a reason for voiding the bill.', 422);
            with_bill_lock($id, function ($b) use ($id) {
                if ((float) $b['amount_paid'] > 0) throw new WorkflowError('This bill already has payments, so it cannot be voided.');
                if ($b['status'] === 'Void') throw new WorkflowError('This bill is already void.');
                q("UPDATE billing SET status = 'Void' WHERE bill_id = ?", [$id]);
            });
            audit_log('VOID', 'billing', $id, 'Bill voided. Reason: ' . $reason);
            flash('success', 'Bill voided. It can no longer receive payments.');
        }
    } catch (WorkflowError $e) {
        flash('error', $e->getMessage());
    }
    redirect('billing.php?action=view&id=' . $id);
}

// ---------- GENERATE ----------
if ($action === 'generate') {
    require_perm('billing.manage');
    [$orderBy, $sortControl] = list_sort([
    'date' => ['Visit', 'c.consultation_date', 'date'],
    'code' => ['Patient ID', 'c.patient_code', 'number'],
    'patient' => ['Patient', 'c.patient_name', 'text'],
    'doctor' => ['Doctor', 'c.doctor_name', 'text'],
    'status' => ['Status', 'CAST(a.status AS CHAR)', 'text'],
], 'c.consultation_id', "a.status = 'Completed' DESC, c.consultation_date DESC", 'Completed first');
$unbilled = rows("SELECT c.consultation_id, c.consultation_date, c.patient_name, c.patient_code, c.doctor_name, a.status,
                             (SELECT COUNT(*) FROM prescriptions rx WHERE rx.consultation_id = c.consultation_id AND rx.status = 'Pending') pending_rx
                      FROM v_consultation_details c JOIN appointments a ON a.appointment_id = c.appointment_id
                      LEFT JOIN billing b ON b.consultation_id = c.consultation_id WHERE b.bill_id IS NULL ORDER BY $orderBy LIMIT 50");
    render_header('Generate a bill', '', ['back' => ['Billing', 'billing.php'],
        'sub' => 'A bill includes the doctor\'s fee, requested lab tests and dispensed medicines of one completed visit.']);
    ?>
    <section class="panel"><div class="card-head"><h2>Visits without a bill</h2><form method="get" class="inline-form"><input type="hidden" name="action" value="generate"><?= $sortControl ?><button class="btn" type="submit">Apply</button></form></div>
      <div class="table-wrap"><table class="table table-stack"><thead><tr><th scope="col">Patient ID</th><th scope="col">Visit</th><th scope="col">Patient</th><th scope="col">Doctor</th><th scope="col">Status</th><th scope="col" class="text-right">Next step</th></tr></thead><tbody>
      <?php foreach ($unbilled as $c): ?>
        <tr><td data-label="Patient ID"><?= e($c['patient_code']) ?></td><td data-label="Visit"><?= e(fmt_date($c['consultation_date'], 'M j, g:i A')) ?></td><td data-label="Patient"><?= e($c['patient_name']) ?></td><td data-label="Doctor"><?= e($c['doctor_name']) ?></td>
          <td data-label="Status"><?= badge($c['status']) ?><?= $c['pending_rx'] ? '<span class="sub text-warn">' . (int) $c['pending_rx'] . ' prescription(s) not yet dispensed</span>' : '' ?></td>
          <td class="actions-cell"><?php if ($c['status'] === 'Completed'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="op" value="generate"><input type="hidden" name="consultation_id" value="<?= (int) $c['consultation_id'] ?>"><button class="btn btn-sm btn-primary" type="submit">Generate bill</button></form>
            <?php else: ?><span class="muted small">Waiting for the doctor</span><?php endif; ?></td></tr>
      <?php endforeach; if (!$unbilled) echo empty_row(6, 'Every visit is billed.'); ?>
      </tbody></table></div>
    </section>
    <form method="post" class="panel js-validate" novalidate><?= csrf_field() ?><input type="hidden" name="op" value="manual">
      <h2>Walk-in or pharmacy-only bill</h2>
      <div class="inline-form"><label>Patient ID<input name="patient_code" placeholder="P-2026-00001" required maxlength="20"></label>
      <button class="btn" type="submit">Create blank bill</button></div>
    </form>
    <?php render_footer();
    exit;
}

// ---------- VIEW ----------
if ($action === 'view' && $id) {
    $b = row('SELECT * FROM v_bill_summary WHERE bill_id = ?', [$id]);
    if (!$b) { flash('error', 'Bill not found.'); redirect('billing.php'); }
    audit_log('VIEW', 'billing', $id, 'Viewed bill of ' . $b['patient_code']);
    $items = rows('SELECT * FROM bill_items WHERE bill_id = ? ORDER BY FIELD(item_type, \'Consultation\',\'Laboratory\',\'Medicine\',\'Procedure\',\'Other\'), bill_item_id', [$id]);
    $pays = rows('SELECT p.*, u.username FROM payments p LEFT JOIN users u ON u.user_id = p.received_by WHERE p.bill_id = ? ORDER BY paid_at, payment_id', [$id]);
    $editable = can('billing.manage') && bill_editable($b);
    $payable = can('payments.record') && in_array($b['status'], ['Unpaid', 'Partially Paid'], true) && $b['balance'] > 0;
    $pat = row('SELECT patient_id, patient_code, first_name, middle_name, last_name, birth_date, sex FROM patients WHERE patient_id = ?', [$b['patient_id']]);
    render_header('Bill #' . $id, '', ['head' => false]);
    ?>
    <a class="back-link" href="<?= e(url('billing.php')) ?>"><?= icon('back') ?>Billing</a>
    <?= patient_band($pat, '<button class="btn js-print" type="button">' . icon('printer') . 'Print statement</button>', '<strong>Bill #' . $id . '</strong> ' . e(fmt_date($b['bill_date'], 'M j, Y g:i A')) . ' ' . badge($b['status']) . ($b['consultation_id'] ? ' <span class="muted">Visit consultation #' . (int) $b['consultation_id'] . '</span>' : ' <span class="muted">Walk-in bill</span>'), false, 'h1') ?>

    <dl class="money-row" aria-label="Bill totals">
      <div><dt>Charges (after discount)</dt><dd><?= money($b['net_amount']) ?></dd></div>
      <div><dt>Paid so far</dt><dd><?= money($b['amount_paid']) ?></dd></div>
      <div class="due"><dt><?= $b['status'] === 'Void' ? 'Void — nothing due' : 'Balance due' ?></dt><dd><?= money($b['status'] === 'Void' ? 0 : $b['balance']) ?></dd></div>
    </dl>

    <div class="layout-main-side">
      <div>
      <section class="panel printable" aria-labelledby="itTitle">
        <h2 class="print-only"><?= e(config('clinic_name')) ?> — Statement of account #<?= $id ?></h2>
        <div class="card-head"><h2 id="itTitle">Items</h2></div>
        <div class="table-wrap"><table class="table"><thead><tr><th scope="col">Type</th><th scope="col">Description</th><th scope="col" class="num">Qty</th><th scope="col" class="num">Unit price</th><th scope="col" class="num">Amount</th><?= $editable ? '<th class="no-print"><span class="sr-only">Remove</span></th>' : '' ?></tr></thead><tbody>
        <?php foreach ($items as $it): ?>
          <tr><td><?= e($it['item_type']) ?></td><td><?= e($it['description']) ?></td><td class="num"><?= (int) $it['quantity'] ?></td>
            <td class="num"><?= money($it['unit_price']) ?></td><td class="num"><?= money($it['quantity'] * $it['unit_price']) ?></td>
            <?php if ($editable): ?><td class="no-print"><form method="post" data-confirm="Remove “<?= e($it['description']) ?>” from this bill?"><?= csrf_field() ?><input type="hidden" name="op" value="remove_item"><input type="hidden" name="item_id" value="<?= (int) $it['bill_item_id'] ?>"><button class="btn btn-sm btn-ghost" type="submit" aria-label="Remove <?= e($it['description']) ?>"><?= icon('close') ?></button></form></td><?php endif; ?></tr>
        <?php endforeach; if (!$items) echo empty_row(5, 'No items yet.', $editable ? 'Add the first item below.' : ''); ?>
        </tbody>
        <tfoot>
          <tr><td colspan="4" class="text-right">Gross</td><td class="num"><?= money($b['gross_amount']) ?></td></tr>
          <tr><td colspan="4" class="text-right">Discount</td><td class="num">− <?= money($b['discount']) ?></td></tr>
          <tr class="total"><td colspan="4" class="text-right">Net amount</td><td class="num"><?= money($b['net_amount']) ?></td></tr>
          <tr><td colspan="4" class="text-right">Paid</td><td class="num"><?= money($b['amount_paid']) ?></td></tr>
          <tr class="total"><td colspan="4" class="text-right">Balance</td><td class="num"><?= money($b['balance']) ?></td></tr>
        </tfoot></table></div>
      </section>
      <section class="panel" aria-labelledby="payTitle">
        <div class="card-head"><h2 id="payTitle">Payments and receipts</h2></div>
        <div class="table-wrap"><table class="table table-stack"><thead><tr><th scope="col">Receipt</th><th scope="col">Date</th><th scope="col">Method</th><th scope="col">Reference</th><th scope="col">Received by</th><th scope="col" class="num">Amount</th></tr></thead><tbody>
        <?php foreach ($pays as $p): ?>
          <tr><td data-label="Receipt"><a href="<?= e(url('payments.php?action=receipt&id=' . $p['payment_id'])) ?>"><?= sprintf('OR-%06d', $p['payment_id']) ?></a></td><td data-label="Date"><?= e(fmt_date($p['paid_at'], 'M j, Y g:i A')) ?></td><td data-label="Method"><?= e($p['payment_method']) ?></td><td data-label="Reference"><?= e($p['reference_no'] ?: '—') ?></td><td data-label="Received by"><?= e($p['username']) ?></td><td data-label="Amount" class="num"><?= money($p['amount']) ?></td></tr>
        <?php endforeach; if (!$pays) echo empty_row(6, 'No payments yet.'); ?>
        </tbody></table></div>
      </section>
      </div>

      <div class="no-print">
      <?php if ($payable): ?>
      <section class="panel" id="pay" aria-labelledby="takeTitle">
        <h2 id="takeTitle">Take a payment</h2>
        <form method="post" action="<?= e(url('payments.php')) ?>" class="js-validate" novalidate>
          <?= csrf_field() ?><input type="hidden" name="bill_id" value="<?= $id ?>">
          <label>Amount received (₱) *<input type="number" id="payAmount" name="amount" min="0.01" max="<?= e($b['balance']) ?>" step="0.01" value="<?= e($b['balance']) ?>" required data-balance="<?= e($b['balance']) ?>" aria-describedby="payPreview"></label>
          <p class="preview" id="payPreview" aria-live="polite">Balance after this payment: <?= money(0) ?> (bill fully paid)</p>
          <label>Method *<select name="payment_method" required><?= enum_options(PAY_METHODS, 'Cash') ?></select></label>
          <label>Reference no.<input name="reference_no" maxlength="60" aria-describedby="refHint"><span class="hint" id="refHint">Required for every method except cash (e.g. the GCash reference).</span></label>
          <button class="btn btn-primary btn-lg btn-block" type="submit">Record payment and issue receipt</button>
        </form>
      </section>
      <?php elseif ($b['status'] === 'Void'): ?>
      <div class="alert alert-info"><?= icon('alert') ?><div>This bill is void and cannot receive payments.</div></div>
      <?php elseif ($b['status'] === 'Paid'): ?>
      <div class="alert alert-success"><?= icon('check') ?><div>Fully paid. Reprint a receipt from the list of payments.</div></div>
      <?php endif; ?>

      <?php if ($editable): ?>
      <section class="panel" aria-labelledby="addTitle">
        <h2 id="addTitle">Adjust the bill</h2>
        <form method="post" class="js-validate" novalidate><?= csrf_field() ?><input type="hidden" name="op" value="add_item">
          <fieldset><legend>Add an item</legend>
          <label>Type<select name="item_type"><?= enum_options(ITEM_TYPES, 'Other') ?></select></label>
          <label>Description *<input name="description" required maxlength="150"></label>
          <div class="form-grid form-grid-6"><label>Qty *<input type="number" name="quantity" min="1" value="1" required></label>
          <label>Unit price *<input type="number" name="unit_price" min="0" step="0.01" required></label></div>
          <button class="btn" type="submit">Add item</button></fieldset>
        </form>
        <form method="post" class="js-validate" novalidate><?= csrf_field() ?><input type="hidden" name="op" value="discount">
          <fieldset><legend>Discount</legend>
          <div class="inline-form"><label>Amount (₱)<input type="number" name="discount" min="0" max="<?= e($b['gross_amount']) ?>" step="0.01" value="<?= e($b['discount']) ?>"></label><button class="btn" type="submit">Apply amount</button></div></fieldset>
        </form>
        <form method="post" data-confirm="Apply the 20% senior citizen / PWD discount (<?= e(money(round($b['gross_amount'] * 0.2, 2))) ?>)?"><?= csrf_field() ?><input type="hidden" name="op" value="discount"><input type="hidden" name="discount_type" value="senior">
          <button class="btn btn-ghost" type="submit">Senior / PWD 20%</button></form>
      </section>
      <?php endif; ?>
      <?php if (can('billing.manage') && (float) $b['amount_paid'] == 0.0 && $b['status'] !== 'Void'): ?>
      <section class="panel" aria-labelledby="voidTitle">
        <h2 id="voidTitle">Void this bill</h2>
        <form method="post" class="js-validate" novalidate data-confirm="Void bill #<?= $id ?>? This cannot be undone."><?= csrf_field() ?><input type="hidden" name="op" value="void">
          <label>Reason *<input name="reason" required maxlength="200" placeholder="e.g. Duplicate bill"></label><button class="btn btn-danger" type="submit">Void bill</button></form>
      </section>
      <?php endif; ?>
      </div>
    </div>
    <?php render_footer();
    exit;
}

// ---------- LIST ----------
$params = [];
$where = ['1=1'];
$st = get('status');
if ($st === 'open') { $where[] = "status IN ('Unpaid','Partially Paid')"; }
elseif (in_array($st, ['Unpaid', 'Partially Paid', 'Paid', 'Void'], true)) { $where[] = 'status = ?'; $params[] = $st; }
else { $st = ''; }
if (get('q') !== '') { $where[] = '(patient_name LIKE ? OR patient_code LIKE ? OR bill_id = ?)'; array_push($params, '%' . get('q') . '%', '%' . get('q') . '%', (int) ltrim(get('q'), '#')); }
$w = implode(' AND ', $where);
$pg = paginate((int) val("SELECT COUNT(*) FROM v_bill_summary WHERE $w", $params));
[$orderBy, $sortControl] = list_sort([
    'date' => ['Date', 'bill_date', 'date'],
    'bill' => ['Bill ID', 'bill_id', 'number'],
    'patient' => ['Patient', 'patient_name', 'text'],
    'net' => ['Net', 'net_amount', 'number'],
    'paid' => ['Paid', 'amount_paid', 'number'],
    'balance' => ['Balance', 'balance', 'number'],
    'status' => ['Status', 'CAST(status AS CHAR)', 'text'],
], 'bill_id');
$list = rows("SELECT * FROM v_bill_summary WHERE $w ORDER BY $orderBy LIMIT {$pg['limit']} OFFSET {$pg['offset']}", $params);
render_header('Billing', '', ['sub' => 'Bills, balances and payments for each visit.',
    'actions' => can('billing.manage') ? '<a class="btn btn-primary" href="' . e(url('billing.php?action=generate')) . '">' . icon('plus') . 'Generate bill</a>' : '']);
?>
<?= filter_panel(['status' => $st === 'open' ? 'Open balance' : $st, 'q' => get('q') !== '' ? '“' . get('q') . '”' : '']) ?>
<form method="get" class="toolbar" role="search" aria-label="Filter bills">
  <div class="filters">
    <label>Status<select name="status"><option value="">All</option><option value="open"<?= selected($st, 'open') ?>>Open balance</option><?= enum_options(['Unpaid', 'Partially Paid', 'Paid', 'Void'], $st) ?></select></label>
    <label>Patient or bill #<input type="search" name="q" value="<?= e(get('q')) ?>"></label><?= $sortControl ?>
    <button class="btn" type="submit">Apply</button>
  </div>
</form>
</details>
<?= filter_chips(['status' => $st === 'open' ? 'Open balance' : $st, 'q' => get('q') !== '' ? '“' . get('q') . '”' : ''], 'billing.php') ?>
<section class="panel">
  <div class="table-wrap"><table class="table table-stack"><thead><tr><th scope="col">Bill</th><th scope="col">Date</th><th scope="col">Patient</th><th scope="col" class="num">Net</th><th scope="col" class="num">Paid</th><th scope="col" class="num">Balance</th><th scope="col">Status</th><th scope="col" class="text-right">Open</th></tr></thead><tbody>
  <?php foreach ($list as $b): ?>
    <tr><td data-label="Bill">#<?= (int) $b['bill_id'] ?></td><td data-label="Date"><?= e(fmt_date($b['bill_date'])) ?></td><td data-label="Patient"><?= e($b['patient_name']) ?><span class="sub"><?= e($b['patient_code']) ?></span></td>
      <td data-label="Net" class="num"><?= money($b['net_amount']) ?></td><td data-label="Paid" class="num"><?= money($b['amount_paid']) ?></td><td data-label="Balance" class="num"><strong><?= money($b['balance']) ?></strong></td>
      <td data-label="Status"><?= badge($b['status']) ?></td><td class="actions-cell"><a class="btn btn-sm<?= in_array($b['status'], ['Unpaid', 'Partially Paid'], true) && can('payments.record') ? ' btn-primary' : '' ?>" href="<?= e(url('billing.php?action=view&id=' . $b['bill_id'])) ?>"><?= in_array($b['status'], ['Unpaid', 'Partially Paid'], true) && can('payments.record') ? 'Take payment' : 'Open bill' ?></a></td></tr>
  <?php endforeach; if (!$list) echo empty_row(8, 'No bills match.', 'Clear a filter, or generate a bill from a completed visit.'); ?>
  </tbody></table></div>
  <?= pager($pg) ?>
</section>
<?php render_footer();
