<?php
/**
 * Module 11: Reports. One period drives every chart, its "View data" table and its CSV, so a chart total can be traced
 * to the rows behind it. Current snapshots (receivables, stock, expiry) are marked "as of" and ignore the period.
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
require_perm('reports.view');

$today = date('Y-m-d');
$presets = [
    'last7'     => ['Last 7 days', date('Y-m-d', strtotime('-6 days')), $today],
    'month'     => ['This month to date', date('Y-m-01'), $today],
    'last30'    => ['Last 30 days', date('Y-m-d', strtotime('-29 days')), $today],
    'lastmonth' => ['Last month', date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
];
$preset = get('preset');
if (isset($presets[$preset])) {
    [, $from, $to] = $presets[$preset];
} else {
    $from = get('from', date('Y-m-01'));
    $to = get('to', $today);
}
$rangeError = '';
if (!valid_ymd($from) || !valid_ymd($to) || $from > $to) {
    $rangeError = 'That date range is not valid, so this month to date is shown instead.';
    [$from, $to] = [date('Y-m-01'), $today];
} elseif ($to > $today) {
    // reports describe what happened; future bookings would count in the status chart but not in daily volume
    $rangeError = 'Reports cover dates up to today, so the period now ends today. Future bookings are listed in Appointments.';
    $to = $today;
    $from = min($from, $today);
} elseif ((strtotime($to) - strtotime($from)) / 86400 > 366) {
    $rangeError = 'Reports cover at most one year; the period was shortened to the last 366 days before the end date.';
    $from = date('Y-m-d', strtotime($to . ' -366 days'));
}
$range = [$from, $to];
$period = fmt_date($from) . ' – ' . fmt_date($to);
$asOf = date('M j, Y g:i A');
$audience = 'Clinic manager (reports.view)';

// Every exported dataset uses exactly the same SQL and period as its on-screen table.
$reports = [
    'volume' => ['Appointments per day', ['Date', 'Total (excl. cancelled)', 'Completed', 'Other'],
        fn() => array_map(fn($d) => [$d['date'], $d['state'] === 'future' ? '' : $d['total'], $d['state'] === 'future' ? '' : $d['completed'], $d['state'] === 'future' ? '' : $d['other']], appt_daily($from, $to))],
    'appointments' => ['Appointments by status', ['Status', 'Count'], fn() => array_map(fn($r) => [$r['status'], $r['count']], appt_status_counts($from, $to))],
    'revenue' => ['Collections by day and method', ['Date', 'Method', 'Transactions', 'Total'],
        fn() => array_map(fn($r) => [$r['d'], $r['m'], $r['n'], $r['total']], collections_daily($from, $to)['methods'])],
    'workload' => ['Doctor workload', ['Doctor', 'Specialization', 'Appointments', 'Completed', 'Cancelled / No-show'],
        fn() => q("SELECT d.doctor_name, d.specialization, COUNT(a.appointment_id), IFNULL(SUM(a.status='Completed'),0), IFNULL(SUM(a.status IN ('Cancelled','No-Show')),0)
         FROM v_doctors d LEFT JOIN appointments a ON a.doctor_id = d.doctor_id AND a.appointment_date BETWEEN ? AND ?
         GROUP BY d.doctor_id, d.doctor_name, d.specialization ORDER BY 3 DESC, 1", $range)->fetchAll(PDO::FETCH_NUM)],
    'diagnoses' => ['Most recorded diagnoses', ['ICD-10', 'Diagnosis', 'Recorded cases'],
        fn() => q('SELECT dg.icd_code, dg.description, COUNT(*) AS cases FROM consultation_diagnoses cd JOIN diagnoses dg ON dg.diagnosis_id = cd.diagnosis_id
         JOIN consultations c ON c.consultation_id = cd.consultation_id WHERE DATE(c.consultation_date) BETWEEN ? AND ?
         GROUP BY dg.diagnosis_id, dg.icd_code, dg.description ORDER BY cases DESC, dg.icd_code LIMIT 10', $range)->fetchAll(PDO::FETCH_NUM)],
    'medicines' => ['Medicines dispensed', ['Medicine', 'Quantity', 'Value'],
        fn() => q("SELECT CONCAT(m.generic_name, ' ', m.strength, ' ', m.dosage_form), SUM(pi.quantity), SUM(pi.quantity * m.unit_price)
         FROM prescriptions rx JOIN prescription_items pi ON pi.prescription_id = rx.prescription_id JOIN medicines m ON m.medicine_id = pi.medicine_id
         WHERE rx.status = 'Dispensed' AND DATE(rx.dispensed_at) BETWEEN ? AND ? GROUP BY m.medicine_id, m.generic_name, m.strength, m.dosage_form ORDER BY 2 DESC", $range)->fetchAll(PDO::FETCH_NUM)],
    'receivables' => ['Outstanding balances (snapshot)', ['Bill #', 'Date', 'Patient', 'Net', 'Paid', 'Balance'],
        fn() => q("SELECT bill_id, DATE(bill_date), patient_name, net_amount, amount_paid, balance FROM v_bill_summary WHERE status IN ('Unpaid','Partially Paid') ORDER BY bill_date")->fetchAll(PDO::FETCH_NUM)],
    'stock' => ['Stock against reorder level (snapshot)', ['Medicine', 'Strength', 'Form', 'Stock', 'Reorder level', 'Expiry'],
        fn() => array_map(fn($m) => [$m['generic_name'], $m['strength'], $m['dosage_form'], $m['stock_qty'], $m['reorder_level'], $m['expiry_date']], stock_levels())],
    'expiring' => ['Expiring within 90 days (snapshot)', ['Medicine', 'Strength', 'Stock', 'Expiry', 'Days left'],
        fn() => array_map(fn($m) => [$m['generic_name'], $m['strength'], $m['stock_qty'], $m['expiry_date'], $m['days_left']], expiring_medicines())],
];

if (isset($reports[get('export')])) {
    [$title, $header, $fn] = $reports[get('export')];
    $snap = str_contains($title, 'snapshot');
    audit_log('EXPORT', 'reports', get('export'), "Exported report '$title' " . ($snap ? "as of $asOf" : "$from to $to"));
    csv_download(get('export') . ($snap ? '_asof_' . date('Y-m-d_Hi') : "_{$from}_{$to}") . '.csv', $header, $fn());
}

$summary = call_proc('CALL sp_summary_report(?, ?)', $range)[0][0] ?? [];
audit_log('VIEW', 'reports', null, "Viewed reports $from to $to");
$csv = fn($key) => '<a class="btn btn-sm no-print" href="' . e(url('reports.php' . qs(['export' => $key, 'preset' => null, 'from' => $from, 'to' => $to]))) . '">' . icon('download') . 'CSV</a>';

$low = array_filter(stock_levels(), fn($m) => $m['stock_qty'] <= $m['reorder_level']);
$exp = expiring_medicines();
$rec = ($reports['receivables'][2])();
$hb = fn(array $bars, string $title, string $desc, string $unit) => viz(fn(int $w) => svg_hbars($bars, $title, $desc, $unit, false, $w));

render_header('Reports', '', [
    'sub' => 'Period: ' . $period . '. Change it once below: every chart, table and CSV follows it. Snapshots are marked "as of".',
    'actions' => '<button class="btn js-print" type="button">' . icon('printer') . 'Print</button>',
]);
?>
<div class="report-period no-print">
  <form method="get" class="fd-filter-form" aria-label="Report period">
    <label>From<input type="date" name="from" value="<?= e($from) ?>" max="<?= e($today) ?>"></label>
    <label>To<input type="date" name="to" value="<?= e($to) ?>" max="<?= e($today) ?>"></label>
    <button class="btn btn-primary" type="submit">Update report</button>
    <span class="actions" aria-label="Quick periods">
      <?php foreach ($presets as $k => [$label]): ?><a class="btn btn-sm<?= $preset === $k ? ' btn-primary' : '' ?>" href="<?= e(url('reports.php?preset=' . $k)) ?>"<?= $preset === $k ? ' aria-current="true"' : '' ?>><?= e($label) ?></a><?php endforeach; ?>
    </span>
  </form>
  <nav class="jump-bar report-jump" aria-label="Report sections"><a href="#visits">Visits</a><a href="#collections">Collections</a><a href="#stock">Stock</a></nav>
</div>
<?php if ($rangeError): ?><div class="alert alert-warning" role="alert"><?= icon('alert') ?><div><?= e($rangeError) ?></div></div><?php endif; ?>
<h2 class="print-only"><?= e(config('clinic_name')) ?> — report for <?= e($period) ?> (printed <?= e($asOf) ?>)</h2>

<section class="panel report-lead">
  <?= volume_chart(appt_daily($from, $to), $period, 'All clinicians', $audience, url('appointments.php?status=active'), 880) ?>
  <p class="chart-note">Each day counts every appointment except cancellations, so no-shows are included; completed visits are the lower part of the same column. Select a column to open that day's list. <?= $csv('volume') ?></p>
</section>

<section class="report-group" id="visits" aria-labelledby="gVisits">
  <h2 id="gVisits">Visits</h2>
  <p class="report-sum"><strong><?= (int) ($summary['appointments'] ?? 0) ?></strong> appointments, all statuses; <strong><?= (int) ($summary['completed'] ?? 0) ?></strong> completed visits,
    <strong><?= (int) ($summary['new_patients'] ?? 0) ?></strong> new patients, <strong><?= (int) ($summary['lab_requests'] ?? 0) ?></strong> lab requests and <strong><?= (int) ($summary['prescriptions'] ?? 0) ?></strong> prescriptions in the period.</p>
  <div class="grid-2">
    <section class="panel">
      <?= chart_section('What happened to appointments?', ['Period' => $period, 'Unit' => 'appointments', 'Scope' => 'All clinicians, all statuses', 'Audience' => $audience],
          function () use ($from, $to, $hb) {
              $rows = appt_status_counts($from, $to);
              $total = array_sum(array_column($rows, 'count'));
              usort($rows, fn($a, $b) => $b['count'] <=> $a['count']);
              $bars = array_map(fn($r) => ['label' => $r['status'], 'value' => $r['count'], 'class' => 'm-main',
                  'tip' => "{$r['status']}: {$r['count']} of $total — open the list",
                  'href' => url('appointments.php?' . http_build_query(['from' => $from, 'to' => $to, 'status' => $r['status']]))], $rows);
              return ['svg' => $hb($bars, 'Appointments by status', "Horizontal bars, one per status, $total appointments in total.", 'appts'),
                      'table' => data_table(['Status', 'Appointments', 'Share'], array_map(fn($r) => [$r['status'], $r['count'], $total ? round($r['count'] / $total * 100, 1) . '%' : '—'], $rows), [1, 2], ['Total', $total, $total ? '100%' : '—']),
                      'empty' => $total ? '' : 'No appointments in this period.'];
          }, 'The status chart includes cancelled appointments. The daily volume chart excludes them. Select a status to open the matching appointments.') ?>
      <p class="chart-note"><?= $csv('appointments') ?></p>
    </section>
    <section class="panel">
      <?= chart_section('Who carried the workload?', ['Period' => $period, 'Unit' => 'appointments', 'Scope' => 'Per doctor, all statuses', 'Audience' => $audience],
          function () use ($reports, $hb) {
              $rows = ($reports['workload'][2])();
              $bars = array_map(fn($r) => ['label' => $r[0], 'value' => (int) $r[2], 'class' => 'm-main', 'tip' => "{$r[0]}: {$r[2]} appointments, {$r[3]} completed, {$r[4]} cancelled or no-show"], $rows);
              return ['svg' => $hb($bars, 'Appointments per doctor', 'Horizontal bars sorted from most to fewest appointments', 'appts'),
                      'table' => data_table(['Doctor', 'Specialization', 'Appointments', 'Completed', 'Cancelled / no-show'], $rows, [2, 3, 4])];
          }) ?>
      <p class="chart-note"><?= $csv('workload') ?></p>
    </section>
    <section class="panel">
      <?= chart_section('What were patients diagnosed with?', ['Period' => $period, 'Unit' => 'recorded cases (a visit can record more than one)', 'Scope' => 'Top 10 diagnoses', 'Audience' => $audience],
          function () use ($reports, $hb) {
              $rows = ($reports['diagnoses'][2])();
              $bars = array_map(fn($r) => ['label' => $r[0] . ' ' . $r[1], 'value' => (int) $r[2], 'class' => 'm-main', 'tip' => "{$r[0]} {$r[1]}: {$r[2]} recorded case(s)"], $rows);
              return ['svg' => $rows ? $hb($bars, 'Most recorded diagnoses', 'Horizontal bars of recorded cases per diagnosis', 'cases') : empty_state('No diagnoses recorded in this period.'),
                      'table' => data_table(['ICD-10', 'Diagnosis', 'Recorded cases'], $rows, [2])];
          }) ?>
      <p class="chart-note"><?= $csv('diagnoses') ?></p>
    </section>
  </div>
</section>

<section class="report-group" id="collections" aria-labelledby="gColl">
  <h2 id="gColl">Collections</h2>
  <p class="report-sum"><strong><?= money($summary['revenue'] ?? 0) ?></strong> collected in the period; <strong><?= money($summary['receivables'] ?? 0) ?></strong> outstanding on <?= count($rec) ?> bill(s) as of <?= e(date('M j, g:i A')) ?>.</p>
  <div class="grid-2">
    <section class="panel">
      <?= chart_section('How much did the clinic collect?', ['Period' => $period, 'Unit' => 'pesos per day, by payment date', 'Scope' => 'All payment methods', 'Audience' => $audience],
          function () use ($from, $to) {
              $c = collections_daily($from, $to);
              $sum = round(array_sum(array_column($c['days'], 'total')), 2);
              $tip = fn($d) => date('D, M j', strtotime($d['date'])) . ': ' . ($d['state'] === 'future' ? 'no data yet' : money($d['total']));
              $draw = fn(int $w) => count($c['days']) > 31
                  ? svg_line(array_map(fn($d) => ['label' => $d['label'], 'value' => $d['total'], 'state' => $d['state'], 'tip' => $tip($d)], $c['days']), 'Collections per day', 'Line of daily peso collections', true, 220, $w)
                  : svg_columns(array_map(fn($d) => ['label' => $d['label'], 'state' => $d['state'], 'tip' => $tip($d), 'segments' => [[$d['total'], 'm-main', 'Collected']]], $c['days']), 'Collections per day', 'Columns of daily peso collections', true, 220, $w);
              $rows = array_map(fn($r) => [fmt_date($r['d'], 'D, M j'), $r['m'], $r['n'], money($r['total'])], $c['methods']);
              return ['svg' => viz($draw), 'legend' => legend([['key-main', 'Collected'], ['key-zero', 'Nothing collected']]),
                      'table' => data_table(['Day', 'Method', 'Payments', 'Amount'], $rows, [2, 3], ['Total', '', array_sum(array_column($c['methods'], 'n')), money($sum)]),
                      'empty' => $sum == 0 ? 'No payments were recorded in this period.' : ''];
          }, 'Each day is the sum of payments received that day (each payment counted once); the table keeps the method breakdown.') ?>
      <p class="chart-note"><?= $csv('revenue') ?></p>
    </section>
    <section class="panel">
      <div class="card-head"><h3>Outstanding balances</h3><span class="meta">As of <?= e($asOf) ?></span></div>
      <?= $rec ? data_table(['Bill #', 'Date', 'Patient', 'Net', 'Paid', 'Balance'], array_map(fn($r) => ['#' . $r[0], fmt_date($r[1]), $r[2], money($r[3]), money($r[4]), money($r[5])], $rec), [3, 4, 5],
                  ['Total', '', count($rec) . ' bill(s)', money(array_sum(array_column($rec, 3))), money(array_sum(array_column($rec, 4))), money(array_sum(array_column($rec, 5)))])
             : empty_state('No open balances.') ?>
      <p class="chart-note">Current snapshot of every unpaid or partially paid bill, whatever its date. <?= $csv('receivables') ?></p>
    </section>
  </div>
</section>

<section class="report-group" id="stock" aria-labelledby="gStock">
  <h2 id="gStock">Stock</h2>
  <p class="report-sum">As of <?= e($asOf) ?>: <strong><?= count($low) ?></strong> medicine(s) at or below their reorder level, <strong><?= count($exp) ?></strong> expiring within 90 days.</p>
  <section class="panel">
    <?= chart_section('What should pharmacy reorder?', ['As of' => $asOf . ' (current snapshot, not the period)', 'Unit' => 'stock units', 'Scope' => 'Active medicines', 'Audience' => $audience . ', pharmacist'],
        function () {
            $meds = stock_levels();
            $bars = array_map(fn($m) => ['label' => $m['generic_name'] . ' ' . $m['strength'], 'value' => (int) $m['stock_qty'], 'marker' => (int) $m['reorder_level'],
                'class' => $m['stock_qty'] <= $m['reorder_level'] ? 'm-warn' : 'm-main',
                'tip' => "{$m['generic_name']} {$m['strength']} {$m['dosage_form']}: {$m['stock_qty']} in stock, reorder at {$m['reorder_level']}" . ($m['stock_qty'] <= $m['reorder_level'] ? ' — reorder now' : '')], $meds);
            $rows = array_map(fn($m) => [$m['generic_name'] . ($m['brand_name'] ? ' (' . $m['brand_name'] . ')' : ''), $m['strength'], $m['dosage_form'], $m['stock_qty'], $m['reorder_level'],
                $m['stock_qty'] <= $m['reorder_level'] ? 'Reorder' : 'OK', fmt_date($m['expiry_date'])], $meds);
            return ['svg' => viz(fn(int $w) => svg_hbars($bars, 'Stock against each medicine\'s reorder level', 'Bars show current stock; the black tick on each row is that medicine\'s own reorder level. Amber bars are at or below it.', 'units', false, $w), 880),
                    'legend' => legend([['key-main', 'Stock above reorder level'], ['key-warn', 'At or below reorder level'], ['key-threshold', 'Reorder level']]),
                    'table' => data_table(['Medicine', 'Strength', 'Form', 'Stock', 'Reorder level', 'Status', 'Expiry'], $rows, [3, 4])];
        }, '', false) ?>
    <p class="chart-note"><?= $csv('stock') ?></p>
  </section>
  <div class="grid-2">
    <section class="panel">
      <div class="card-head"><h3>Expiring within 90 days</h3><span class="meta">As of <?= e($asOf) ?></span></div>
      <?= $exp ? data_table(['Medicine', 'Strength', 'Stock', 'Expiry', 'Days left'], array_map(fn($m) => [$m['generic_name'], $m['strength'], $m['stock_qty'], fmt_date($m['expiry_date']), $m['days_left']], $exp), [2, 4])
               : empty_state('No active medicine expires in the next 90 days.') ?>
      <p class="chart-note">Listed separately so a well-stocked medicine that is about to expire is not hidden. <?= $csv('expiring') ?></p>
    </section>
    <section class="panel">
      <?= chart_section('Which medicines were dispensed?', ['Period' => $period, 'Unit' => 'units dispensed', 'Scope' => 'Dispensed prescriptions', 'Audience' => $audience],
          function () use ($reports, $hb) {
              $rows = ($reports['medicines'][2])();
              $bars = array_map(fn($r) => ['label' => $r[0], 'value' => (int) $r[1], 'class' => 'm-main', 'tip' => "{$r[0]}: {$r[1]} units, " . money($r[2])], $rows);
              return ['svg' => $rows ? $hb($bars, 'Units dispensed per medicine', 'Horizontal bars of units dispensed', 'units') : empty_state('Nothing was dispensed in this period.'),
                      'table' => data_table(['Medicine', 'Units', 'Value'], array_map(fn($r) => [$r[0], $r[1], money($r[2])], $rows), [1, 2])];
          }) ?>
      <p class="chart-note"><?= $csv('medicines') ?></p>
    </section>
  </div>
</section>
<?php render_footer();
