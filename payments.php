<?php
/**
 * Module 9: Payment records and official receipts. Payments are recorded through sp_record_payment, which locks the
 * bill row and refuses an overpayment, a void bill or a paid bill. A patient may open receipts of their own bills.
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
const METHODS = ['Cash', 'GCash', 'Maya', 'Card', 'PhilHealth', 'HMO'];

// ---------- RECEIPT (staff, or the patient it belongs to) ----------
if (get('action') === 'receipt') {
    $pid = int_param('id');
    $p = row('SELECT p.*, u.username, b.patient_id, b.patient_name, b.patient_code, b.net_amount, b.status AS bill_status
              FROM payments p JOIN v_bill_summary b ON b.bill_id = p.bill_id LEFT JOIN users u ON u.user_id = p.received_by WHERE p.payment_id = ?', [$pid]);
    $own = can('portal.self') && $p && own_patient_id() === (int) $p['patient_id'];
    if (!$p || !($own || can_any(['payments.record', 'billing.view']))) {
        deny('This receipt is not available to you.');
    }
    // balance right after this payment: net minus every payment up to and including this one
    $paidTo = (float) val('SELECT SUM(amount) FROM payments WHERE bill_id = ? AND payment_id <= ?', [$p['bill_id'], $pid]);
    $after = round((float) $p['net_amount'] - $paidTo, 2);
    audit_log('VIEW', 'payments', $pid, 'Opened receipt ' . sprintf('OR-%06d', $pid) . ' of ' . $p['patient_code'] . ($own ? ' (patient)' : ''));
    render_header('Receipt ' . sprintf('OR-%06d', $pid), '', [
        'back' => $own ? ['My health records', 'portal.php'] : ['Bill #' . $p['bill_id'], 'billing.php?action=view&id=' . $p['bill_id']],
        'actions' => '<button class="btn btn-primary js-print" type="button">' . icon('printer') . 'Print receipt</button>'
            . (!$own && can('billing.view') ? '<a class="btn" href="' . e(url('billing.php?action=view&id=' . $p['bill_id'])) . '">Back to bill</a>' : ''),
    ]);
    ?>
    <article class="receipt" aria-labelledby="rcTitle">
      <div class="receipt-head">
        <div><h2 id="rcTitle">Official receipt</h2><span class="muted"><?= e(config('clinic_name')) ?></span></div>
        <div class="text-right"><strong><?= sprintf('OR-%06d', $pid) ?></strong><span class="sub"><?= e(fmt_date($p['paid_at'], 'M j, Y g:i A')) ?></span></div>
      </div>
      <p class="muted" id="rcAmountLabel">Amount received</p>
      <p class="receipt-amount" aria-labelledby="rcAmountLabel"><?= money($p['amount']) ?></p>
      <dl class="dl">
        <dt>Received from</dt><dd><?= e($p['patient_name']) ?> (<?= e($p['patient_code']) ?>)</dd>
        <dt>For</dt><dd>Bill #<?= (int) $p['bill_id'] ?></dd>
        <dt>Method</dt><dd><?= e($p['payment_method']) ?><?= $p['reference_no'] ? ', ref. ' . e($p['reference_no']) : '' ?></dd>
        <dt>Bill total</dt><dd><?= money($p['net_amount']) ?></dd>
        <dt>Paid to date</dt><dd><?= money($paidTo) ?></dd>
        <dt>Balance after this payment</dt><dd><strong><?= money($after) ?></strong><?= $after <= 0 ? ' — fully paid' : '' ?></dd>
        <dt>Received by</dt><dd><?= e($p['username'] ?? '—') ?></dd>
      </dl>
      <p class="small muted">Computer-generated receipt from the clinic records. Keep it for your reference.</p>
    </article>
    <?php render_footer();
    exit;
}

require_perm('payments.record', 'billing.view');

if (is_post()) {
    verify_csrf();
    require_perm('payments.record');
    $billId = int_param('bill_id');
    $v = new Validator($_POST);
    $v->required('amount')->numeric('amount', 0.01, 10000000)->regex('amount', '/^\d+(\.\d{1,2})?$/', 'Amount can have at most two decimal places.')
      ->required('payment_method', 'Payment method')->in('payment_method', METHODS)->max('reference_no', 60);
    if (post('payment_method') !== 'Cash' && post('reference_no') === '') {
        $v->errors['reference_no'] = 'Reference number is required for non-cash payments.';
    }
    if ($v->fails()) {
        flash('error', 'Payment not recorded: ' . $v->first());
        redirect('billing.php?action=view&id=' . $billId . '#pay');
    }
    // sp_record_payment cannot return the new id. Every app payment takes this per-bill lock around the call and the lookup,
    // so the one payment added to the bill in between is exactly the one this request saved (the procedure's own bill row
    // lock and checks are unchanged).
    if ((int) val('SELECT GET_LOCK(?, 15)', ["chms_pay_$billId"]) !== 1) {
        flash('error', 'Another payment on this bill is still being recorded. Nothing was changed; try again.');
        redirect('billing.php?action=view&id=' . $billId . '#pay');
    }
    try {
        try {
            $before = (int) val('SELECT IFNULL(MAX(payment_id), 0) FROM payments WHERE bill_id = ?', [$billId]);
            call_proc('CALL sp_record_payment(?, ?, ?, ?, ?)', [$billId, post('amount'), post('payment_method'), nullable(post('reference_no')), uid()]);
            $made = rows('SELECT payment_id, amount FROM payments WHERE bill_id = ? AND payment_id > ?', [$billId, $before]);
        } finally {
            q('SELECT RELEASE_LOCK(?)', ["chms_pay_$billId"]);
        }
        if (count($made) !== 1) {
            throw new RuntimeException('The payment was saved but its receipt could not be identified. Open the bill to see its payments.');
        }
        $payId = (int) $made[0]['payment_id'];
        $or = sprintf('OR-%06d', $payId);
        audit_log('PAYMENT', 'payments', $payId, 'Recorded ' . post('payment_method') . ' payment of ' . $made[0]['amount'] . " on bill #$billId as $or");
        flash('success', 'Payment of ' . money($made[0]['amount']) . " recorded. Receipt $or is ready to print.");
        redirect('payments.php?action=receipt&id=' . $payId);
    } catch (PDOException $e) {
        audit_log('PAYMENT_FAILED', 'payments', $billId, db_error_message($e));
        flash('error', 'Payment not recorded: ' . db_error_message($e) . ' Nothing was changed.');
        redirect('billing.php?action=view&id=' . $billId . '#pay');
    }
}

$from = valid_ymd(get('from')) ? get('from') : date('Y-m-01');
$to = valid_ymd(get('to')) ? get('to') : date('Y-m-d');
$method = in_array(get('method'), METHODS, true) ? get('method') : '';
$params = [$from, $to];
$where = 'DATE(p.paid_at) BETWEEN ? AND ?';
if ($method !== '') { $where .= ' AND p.payment_method = ?'; $params[] = $method; }
[$orderBy, $sortControl] = list_sort([
    'date' => ['Date', 'p.paid_at', 'date'],
    'receipt' => ['Receipt ID', 'p.payment_id', 'number'],
    'bill' => ['Bill ID', 'p.bill_id', 'number'],
    'patient' => ['Patient', 'b.patient_name', 'text'],
    'amount' => ['Amount', 'p.amount', 'number'],
    'method' => ['Method', 'CAST(p.payment_method AS CHAR)', 'text'],
    'cashier' => ['Cashier', 'u.username', 'text'],
], 'p.payment_id');
$sql = "SELECT p.payment_id, p.paid_at, p.bill_id, b.patient_name, p.payment_method, p.reference_no, u.username, p.amount
        FROM payments p JOIN v_bill_summary b ON b.bill_id = p.bill_id LEFT JOIN users u ON u.user_id = p.received_by
        WHERE $where ORDER BY $orderBy";

if (get('export') === 'csv') {
    audit_log('EXPORT', 'payments', null, "Exported payments $from to $to");
    csv_download("payments_{$from}_{$to}.csv", ['Payment ID', 'Date', 'Bill #', 'Patient', 'Method', 'Reference', 'Received by', 'Amount'], rows($sql, $params));
}
$list = rows($sql, $params);
$byMethod = rows("SELECT p.payment_method, COUNT(*) n, SUM(p.amount) total FROM payments p WHERE $where GROUP BY p.payment_method ORDER BY total DESC", $params);
$total = array_sum(array_column($list, 'amount'));
render_header('Payments', '', ['sub' => 'Payments received from ' . fmt_date($from) . ' to ' . fmt_date($to) . '.',
    'actions' => '<a class="btn" href="' . e(qs(['export' => 'csv'])) . '">' . icon('download') . 'Export CSV</a>']);
?>
<?= filter_panel(['period' => fmt_date($from) . ' – ' . fmt_date($to), 'method' => $method]) ?>
<form method="get" class="toolbar" role="search" aria-label="Filter payments">
  <div class="filters">
    <label>From<input type="date" name="from" value="<?= e($from) ?>"></label><label>To<input type="date" name="to" value="<?= e($to) ?>"></label>
    <label>Method<select name="method"><?= enum_options(METHODS, $method, 'All methods') ?></select></label>
    <?= $sortControl ?>
    <button class="btn" type="submit">Apply</button>
  </div>
</form>
</details>
<?= filter_chips(['method' => $method], 'payments.php') ?>
<ul class="counts">
  <li><div><strong><?= money($total) ?></strong><span>Total received (<?= count($list) ?> payments)</span></div></li>
  <?php foreach ($byMethod as $m): ?><li><div><strong><?= money($m['total']) ?></strong><span><?= e($m['payment_method']) ?> (<?= (int) $m['n'] ?>)</span></div></li><?php endforeach; ?>
</ul>
<section class="panel">
  <div class="table-wrap"><table class="table table-stack"><thead><tr><th scope="col">Receipt</th><th scope="col">Date</th><th scope="col">Bill</th><th scope="col">Patient</th><th scope="col">Method</th><th scope="col">Reference</th><th scope="col">Cashier</th><th scope="col" class="num">Amount</th></tr></thead><tbody>
  <?php foreach ($list as $p): ?>
    <tr><td data-label="Receipt"><a href="<?= e(url('payments.php?action=receipt&id=' . $p['payment_id'])) ?>"><?= sprintf('OR-%06d', $p['payment_id']) ?></a></td><td data-label="Date" class="nowrap"><?= e(fmt_date($p['paid_at'], 'M d, Y g:i A')) ?></td>
      <td data-label="Bill"><a href="<?= e(url('billing.php?action=view&id=' . $p['bill_id'])) ?>">#<?= (int) $p['bill_id'] ?></a></td><td data-label="Patient"><?= e($p['patient_name']) ?></td>
      <td data-label="Method"><?= e($p['payment_method']) ?></td><td data-label="Reference"><?= e($p['reference_no'] ?: '—') ?></td><td data-label="Cashier"><?= e($p['username']) ?></td><td data-label="Amount" class="num"><?= money($p['amount']) ?></td></tr>
  <?php endforeach; if (!$list) echo empty_row(8, 'No payments in this period.', 'Widen the dates or choose all methods.'); ?>
  </tbody></table></div>
</section>
<?php render_footer();
