<?php
/**
 * Clinic overview on the clinic manager's home (needs reports.view; money figures also need billing.view).
 * One period switch (daily: 30 days, weekly: 12 weeks, monthly: 12 months) drives the traffic, collections and missed
 * visit charts; the busiest-times heatmap covers the last 8 weeks; diagnoses cover the last 30 days.
 * Charts reuse includes/charts.php: server-drawn SVG, a "View data" table, and "unavailable" instead of a fake zero.
 */

/** Period buckets ending today. */
function ov_buckets(string $view): array
{
    $today = new DateTimeImmutable('today');
    $out = [];
    if ($view === 'weekly') {
        $first = $today->modify('monday this week')->modify('-11 weeks');
        for ($i = 0; $i < 12; $i++) {
            $f = $first->modify("+$i weeks");
            $out[] = ['from' => $f->format('Y-m-d'), 'to' => $f->modify('+6 days')->format('Y-m-d'), 'label' => $f->format('M j'), 'name' => 'Week of ' . $f->format('M j')];
        }
    } elseif ($view === 'monthly') {
        $first = $today->modify('first day of this month')->modify('-11 months');
        for ($i = 0; $i < 12; $i++) {
            $f = $first->modify("+$i months");
            $out[] = ['from' => $f->format('Y-m-d'), 'to' => $f->modify('last day of this month')->format('Y-m-d'), 'label' => $f->format('M'), 'name' => $f->format('F Y')];
        }
    } else {
        for ($i = 29; $i >= 0; $i--) {
            $d = $today->modify("-$i days");
            $out[] = ['from' => $d->format('Y-m-d'), 'to' => $d->format('Y-m-d'), 'label' => $d->format('M j'), 'name' => $d->format('D, M j')];
        }
    }
    return $out;
}

/** Per-bucket sums from one daily query each (visits exclude cancellations; money is by payment date). */
function ov_series(array $buckets, bool $money): array
{
    $from = $buckets[0]['from'];
    $to = date('Y-m-d');
    $v = array_column(rows("SELECT appointment_date d, SUM(status <> 'Cancelled') visits, SUM(status = 'Completed') completed,
        SUM(status = 'No-Show') noshow, SUM(status = 'Cancelled') cancelled, COUNT(*) booked
        FROM appointments WHERE appointment_date BETWEEN ? AND ? GROUP BY appointment_date", [$from, $to]), null, 'd');
    $p = $money ? array_column(rows('SELECT DATE(paid_at) d, SUM(amount) total FROM payments WHERE DATE(paid_at) BETWEEN ? AND ? GROUP BY DATE(paid_at)', [$from, $to]), 'total', 'd') : [];
    $out = [];
    foreach ($buckets as $b) {
        $s = ['visits' => 0, 'completed' => 0, 'noshow' => 0, 'cancelled' => 0, 'booked' => 0, 'money' => 0.0];
        foreach (chart_days($b['from'], min($b['to'], $to)) as $d) {
            foreach (['visits', 'completed', 'noshow', 'cancelled', 'booked'] as $k) {
                $s[$k] += (int) ($v[$d][$k] ?? 0);
            }
            $s['money'] += (float) ($p[$d] ?? 0);
        }
        $out[] = $b + $s + ['partial' => $b['to'] >= $to && $b['from'] <= $to && $b['from'] !== $b['to']];
    }
    return $out;
}

/** "+12%" / "-4%" / "no change"; null when there is nothing to compare with. */
function ov_change(float $now, float $before): ?string
{
    if ($before <= 0) {
        return null;
    }
    $pct = (int) round(($now - $before) / $before * 100);
    return $pct === 0 ? 'no change' : ($pct > 0 ? '+' : '') . $pct . '%';
}

/** Weekday x hour grid of visits. $cells[wd 0-6][hour] = count */
function svg_heatmap(array $cells, array $hours, string $title, string $desc, int $W = 520): string
{
    $days = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
    $padL = 38; $padT = 20; $gap = 3;
    $cw = ($W - $padL) / count($hours);
    $ch = 26;
    $H = $padT + 7 * $ch;
    $max = 0;
    foreach ($cells as $row) {
        $max = max($max, ...array_values($row ?: [0]));
    }
    $id = 'hm' . substr(md5($title . $W), 0, 8);
    $s = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" width="' . $W . '" height="' . $H . '" role="img" aria-labelledby="' . $id . 't ' . $id . 'd"><title id="' . $id . 't">' . e($title) . '</title><desc id="' . $id . 'd">' . e($desc) . '</desc>';
    foreach ($hours as $i => $h) {
        if ($i % 2 === 0) {
            $s .= svg_text($padL + $cw * $i + $cw / 2, 12, date('ga', mktime($h, 0)));
        }
    }
    foreach ($days as $wd => $name) {
        $y = $padT + $wd * $ch;
        $s .= svg_text($padL - 8, $y + $ch / 2 + 4, $name, 'end');
        foreach ($hours as $i => $h) {
            $n = (int) ($cells[$wd][$h] ?? 0);
            $level = $n === 0 || $max === 0 ? 0 : (int) max(1, ceil($n / $max * 4));
            $s .= '<rect class="heat-' . $level . '" x="' . round($padL + $cw * $i + $gap / 2, 1) . '" y="' . round($y + $gap / 2, 1) . '" width="' . round($cw - $gap, 1) . '" height="' . ($ch - $gap) . '" rx="3"><title>'
                . e($name . ' ' . date('g a', mktime($h, 0)) . '–' . date('g a', mktime($h + 1, 0)) . ': ' . $n . ' ' . ($n === 1 ? 'visit' : 'visits')) . '</title></rect>';
        }
    }
    return $s . '</svg>';
}

function ov_stat(string $label, string $value, string $note, string $ic, string $href, bool $warn = false): string
{
    return '<li><a class="admin-stat' . ($warn ? ' is-warn' : '') . '" href="' . e(url($href)) . '"><span class="st-top"><span class="st-ic">' . icon($ic) . '</span>' . e($label) . '</span>'
        . '<strong>' . e($value) . '</strong><small>' . e($note) . '</small></a></li>';
}

function clinic_overview(): void
{
    $money = can('billing.view');
    $view = get('ov', 'daily');
    $view = in_array($view, ['daily', 'weekly', 'monthly'], true) ? $view : 'daily';
    $unit = ['daily' => 'day', 'weekly' => 'week', 'monthly' => 'month'][$view];
    $span = ['daily' => 'Last 30 days', 'weekly' => 'Last 12 weeks', 'monthly' => 'Last 12 months'][$view];
    $today = date('Y-m-d');

    // ---------------- figures row
    $stats = '';
    try {
        $t = row("SELECT SUM(appointment_date = CURDATE() AND status <> 'Cancelled') today,
            SUM(appointment_date BETWEEN CURDATE() - INTERVAL 7 DAY AND CURDATE() - INTERVAL 1 DAY AND status <> 'Cancelled') / 7 avg7,
            SUM(appointment_date BETWEEN CURDATE() - INTERVAL 30 DAY AND CURDATE() - INTERVAL 1 DAY AND status IN ('No-Show','Cancelled')) missed,
            SUM(appointment_date BETWEEN CURDATE() - INTERVAL 30 DAY AND CURDATE() - INTERVAL 1 DAY) booked30
            FROM appointments WHERE appointment_date >= CURDATE() - INTERVAL 30 DAY");
        $avg = round((float) $t['avg7'], 1);
        $stats .= ov_stat('Visits today', (string) (int) $t['today'], '7-day average: ' . fmt_num($avg), 'patients', 'appointments.php?from=' . $today . '&to=' . $today);
        if ($money) {
            $m = row("SELECT IFNULL(SUM(CASE WHEN paid_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01') THEN amount END), 0) mtd,
                IFNULL(SUM(CASE WHEN paid_at >= DATE_FORMAT(CURDATE() - INTERVAL 1 MONTH, '%Y-%m-01') AND paid_at < DATE_FORMAT(CURDATE() - INTERVAL 1 MONTH, '%Y-%m-01') + INTERVAL DAY(CURDATE()) DAY THEN amount END), 0) lmtd
                FROM payments WHERE paid_at >= DATE_FORMAT(CURDATE() - INTERVAL 1 MONTH, '%Y-%m-01')");
            $chg = ov_change((float) $m['mtd'], (float) $m['lmtd']);
            $stats .= ov_stat('Collected this month', money($m['mtd']), $chg ? $chg . ' vs same days last month' : 'No payments last month to compare', 'wallet', 'payments.php');
            $o = row("SELECT IFNULL(SUM(balance), 0) bal, COUNT(*) n FROM v_bill_summary WHERE status IN ('Unpaid','Partially Paid')");
            $stats .= ov_stat('Outstanding balances', money($o['bal']), 'On ' . (int) $o['n'] . ' open ' . ((int) $o['n'] === 1 ? 'bill' : 'bills'), 'receipt', 'billing.php?status=open', (float) $o['bal'] > 0);
        }
        $rate = (int) $t['booked30'] ? round($t['missed'] / $t['booked30'] * 100) : 0;
        $stats .= ov_stat('Missed visits', $rate . '%', (int) $t['missed'] . ' of ' . (int) $t['booked30'] . ' bookings, last 30 days', 'calendar', 'appointments.php?status=No-Show&from=' . date('Y-m-d', strtotime('-30 days')) . '&to=' . $today, $rate >= 15);
    } catch (Throwable $e) {
        app_log('error', 'Clinic overview figures unavailable: ' . $e->getMessage());
        $stats = '';
    }

    $buckets = ov_buckets($view);
    $seg = '';
    foreach (['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly'] as $k => $label) {
        $seg .= '<a href="' . e(qs(['ov' => $k === 'daily' ? null : $k])) . '#overview"' . ($k === $view ? ' aria-current="page"' : '') . '>' . e($label) . '</a>';
    }
    ?>
<section class="ov" id="overview" aria-labelledby="ovTitle">
  <div class="ov-head">
    <div><h2 id="ovTitle">Clinic overview</h2><p class="meta">Live figures from appointments<?= $money ? ' and payments' : '' ?>. The period switch applies to the charts.</p></div>
    <nav class="seg" aria-label="Chart period"><?= $seg ?></nav>
  </div>
  <?php if ($stats !== ''): ?><ul class="admin-stats" aria-label="Clinic figures"><?= $stats ?></ul><?php endif; ?>
  <div class="ov-grid">
    <div class="panel ov-wide">
      <?= chart_section('How many patients came?', ['Period' => $span, 'Unit' => 'visits per ' . $unit . ' (cancellations excluded)'], function () use ($buckets, $view, $unit) {
          $s = ov_series($buckets, false);
          $done = array_values(array_filter($s, fn($b) => !$b['partial']));
          $lastFull = end($done) ?: null;
          $prevFull = count($done) > 1 ? $done[count($done) - 2] : null;
          $pts = $rows = [];
          foreach ($s as $b) {
              $tip = $b['name'] . ': ' . $b['visits'] . ' visits, ' . $b['completed'] . ' completed' . ($b['partial'] ? ' (so far)' : '');
              $pts[] = ['label' => $b['label'], 'state' => 'ok', 'tip' => $tip, 'segments' => [[$b['completed'], 'm-main', 'Completed'], [$b['visits'] - $b['completed'], 'm-light', 'Other']]];
              $rows[] = [$b['name'] . ($b['partial'] ? ' (so far)' : ''), $b['visits'], $b['completed'], $b['visits'] - $b['completed']];
          }
          $total = array_sum(array_column($s, 'visits'));
          $chg = $lastFull && $prevFull ? ov_change($lastFull['visits'], $prevFull['visits']) : null;
          return [
              'svg' => '<p class="ov-kpi"><strong>' . number_format($total) . '</strong> visits' . ($lastFull ? '. Last full ' . $unit . ': <strong>' . number_format($lastFull['visits']) . '</strong>' . ($chg ? ' (' . e($chg) . ' vs the ' . $unit . ' before)' : '') : '') . '</p>'
                  . viz(fn(int $w) => svg_columns($pts, 'Visits per ' . $unit, 'Columns of visits; the darker lower part of each column is completed visits.', false, 230, $w), 980),
              'legend' => legend([['key-main', 'Completed'], ['key-light', 'Booked but not completed (scheduled, checked in, no-show)']]),
              'table' => data_table(['Period', 'Visits', 'Completed', 'Other'], $rows, [1, 2, 3], ['Total', $total, array_sum(array_column($s, 'completed')), $total - array_sum(array_column($s, 'completed'))], 'Visits per ' . $unit),
              'empty' => $total ? '' : 'No visits in this period.',
          ];
      }) ?>
    </div>

    <?php if ($money): ?>
    <div class="panel">
      <?= chart_section('How much did the clinic collect?', ['Period' => $span, 'Unit' => 'pesos per ' . $unit . ', by payment date'], function () use ($buckets, $unit) {
          $s = ov_series($buckets, true);
          $pts = $rows = [];
          foreach ($s as $b) {
              $pts[] = ['label' => $b['label'], 'state' => 'ok', 'tip' => $b['name'] . ': ' . money($b['money']) . ($b['partial'] ? ' (so far)' : ''), 'segments' => [[$b['money'], 'm-main', 'Collected']]];
              $rows[] = [$b['name'] . ($b['partial'] ? ' (so far)' : ''), money($b['money'])];
          }
          $total = array_sum(array_column($s, 'money'));
          return [
              'svg' => '<p class="ov-kpi"><strong>' . e(money($total)) . '</strong> collected</p>' . viz(fn(int $w) => svg_columns($pts, 'Collections per ' . $unit, 'Columns of pesos collected.', true, 220, $w), 520),
              'table' => data_table(['Period', 'Collected'], $rows, [1], ['Total', money($total)], 'Collections per ' . $unit),
              'empty' => $total > 0 ? '' : 'No payments in this period.',
          ];
      }) ?>
    </div>
    <?php endif; ?>

    <div class="panel">
      <?= chart_section('When is the clinic busiest?', ['Period' => 'Last 8 weeks', 'Unit' => 'visits per weekday and hour'], function () {
          $r = rows("SELECT WEEKDAY(appointment_date) wd, HOUR(appointment_time) h, COUNT(*) n FROM appointments
              WHERE appointment_date BETWEEN CURDATE() - INTERVAL 56 DAY AND CURDATE() - INTERVAL 1 DAY AND status <> 'Cancelled' GROUP BY wd, h");
          $cells = [];
          foreach ($r as $x) { $cells[(int) $x['wd']][(int) $x['h']] = (int) $x['n']; }
          $hours = range(7, 17);
          $peak = ['n' => 0];
          $rows = [];
          foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $wd => $name) {
              $line = [$name];
              foreach ($hours as $h) {
                  $n = (int) ($cells[$wd][$h] ?? 0);
                  $line[] = $n;
                  if ($n > $peak['n']) { $peak = ['n' => $n, 'name' => $name, 'h' => $h]; }
              }
              $rows[] = $line;
          }
          return [
              'svg' => ($peak['n'] ? '<p class="ov-kpi">Busiest: <strong>' . e($peak['name'] . ' ' . date('g a', mktime($peak['h'], 0))) . '</strong>, ' . $peak['n'] . ' visits in 8 weeks</p>' : '')
                  . viz(fn(int $w) => svg_heatmap($cells, $hours, 'Visits by weekday and hour', 'Grid of weekdays by opening hours; darker cells had more visits.', $w), 520),
              'legend' => '<ul class="legend heat-legend"><li>Fewer</li><li><span class="key heat-key heat-1"></span><span class="key heat-key heat-2"></span><span class="key heat-key heat-3"></span><span class="key heat-key heat-4"></span></li><li>More</li></ul>',
              'table' => data_table(array_merge(['Day'], array_map(fn($h) => date('ga', mktime($h, 0)), $hours)), $rows, range(1, count($hours)), null, 'Visits by weekday and hour'),
              'empty' => $peak['n'] ? '' : 'No visits in the last 8 weeks.',
          ];
      }) ?>
    </div>

    <div class="panel">
      <?= chart_section('How many visits were missed?', ['Period' => $span, 'Unit' => 'no-shows and cancellations per ' . $unit], function () use ($buckets, $unit) {
          $s = ov_series($buckets, false);
          $pts = $rows = [];
          foreach ($s as $b) {
              $rate = $b['booked'] ? round(($b['noshow'] + $b['cancelled']) / $b['booked'] * 100) : 0;
              $pts[] = ['label' => $b['label'], 'state' => 'ok', 'tip' => $b['name'] . ': ' . $b['noshow'] . ' no-shows, ' . $b['cancelled'] . ' cancelled (' . $rate . '% of bookings)',
                        'segments' => [[$b['noshow'], 'm-warn', 'No-show'], [$b['cancelled'], 'm-light', 'Cancelled']]];
              $rows[] = [$b['name'], $b['noshow'], $b['cancelled'], $b['booked'], $rate . '%'];
          }
          $missed = array_sum(array_column($s, 'noshow')) + array_sum(array_column($s, 'cancelled'));
          $booked = array_sum(array_column($s, 'booked'));
          return [
              'svg' => '<p class="ov-kpi"><strong>' . ($booked ? round($missed / $booked * 100) : 0) . '%</strong> of bookings missed (' . number_format($missed) . ')</p>' . viz(fn(int $w) => svg_columns($pts, 'Missed visits per ' . $unit, 'Stacked columns: no-shows at the bottom, cancellations on top.', false, 220, $w), 520),
              'legend' => legend([['key-warn', 'No-show'], ['key-light', 'Cancelled']]),
              'table' => data_table(['Period', 'No-shows', 'Cancelled', 'Booked', 'Missed'], $rows, [1, 2, 3, 4], null, 'Missed visits per ' . $unit),
              'empty' => $missed ? '' : 'No missed visits in this period.',
          ];
      }) ?>
    </div>

    <div class="panel">
      <?= chart_section('What are patients diagnosed with?', ['Period' => 'Last 30 days', 'Unit' => 'recorded cases'], function () {
          $r = rows('SELECT d.icd_code, d.description, COUNT(*) n FROM consultation_diagnoses cd JOIN consultations c ON c.consultation_id = cd.consultation_id
              JOIN diagnoses d ON d.diagnosis_id = cd.diagnosis_id WHERE c.consultation_date >= CURDATE() - INTERVAL 30 DAY
              GROUP BY d.diagnosis_id ORDER BY n DESC, d.description LIMIT 6');
          $bars = array_map(fn($x) => ['label' => $x['description'], 'value' => (int) $x['n'], 'class' => 'm-main', 'tip' => $x['icd_code'] . ' ' . $x['description'] . ': ' . $x['n'] . ' cases'], $r);
          return [
              'svg' => $r ? viz(fn(int $w) => svg_hbars($bars, 'Most recorded diagnoses', 'Horizontal bars of cases per diagnosis', 'cases', false, $w), 520) : '',
              'table' => data_table(['Diagnosis', 'ICD-10', 'Cases'], array_map(fn($x) => [$x['description'], $x['icd_code'], (int) $x['n']], $r), [2], null, 'Most recorded diagnoses'),
              'empty' => $r ? '' : 'No diagnoses recorded in the last 30 days.',
          ];
      }) ?>
    </div>
  </div>
</section>
<?php
}
