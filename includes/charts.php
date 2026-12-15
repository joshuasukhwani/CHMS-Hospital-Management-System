<?php
/**
 * Dashboard and report charts. Data functions read the same rows the values table shows; renderers draw inline SVG
 * on the server (no script, no external library, allowed by the CSP, prints as-is).
 * Day states: 'ok' (a counted day, possibly a true zero), 'future' (after today: no data yet). A failed query is
 * shown as "unavailable", never as zero (chart_section()).
 */

// ====================================================================== data

/** Inclusive list of Y-m-d days. */
function chart_days(string $from, string $to): array
{
    $out = [];
    for ($t = strtotime($from); $t <= strtotime($to); $t += 86400) {
        $out[] = date('Y-m-d', $t);
    }
    return $out;
}

/**
 * Daily appointment volume. total = every appointment that day except Cancelled (No-Show included);
 * completed + other = total. $doctorId limits it to one clinician (the doctor's own dashboard).
 */
function appt_daily(string $from, string $to, ?int $doctorId = null): array
{
    $sql = "SELECT appointment_date d, COUNT(*) total, SUM(status = 'Completed') completed FROM appointments
            WHERE appointment_date BETWEEN ? AND ? AND status <> 'Cancelled'";
    $p = [$from, $to];
    if ($doctorId) { $sql .= ' AND doctor_id = ?'; $p[] = $doctorId; }
    $byDay = array_column(rows($sql . ' GROUP BY appointment_date', $p), null, 'd');
    $today = date('Y-m-d');
    $out = [];
    foreach (chart_days($from, $to) as $d) {
        $t = (int) ($byDay[$d]['total'] ?? 0);
        $c = (int) ($byDay[$d]['completed'] ?? 0);
        $out[] = ['date' => $d, 'label' => date('D j', strtotime($d)), 'total' => $t, 'completed' => $c, 'other' => $t - $c,
                  'state' => $d > $today ? 'future' : 'ok'];
    }
    return $out;
}

/** Appointment count per status for the period, every status listed (zero included). */
function appt_status_counts(string $from, string $to, ?int $doctorId = null): array
{
    $sql = 'SELECT status, COUNT(*) n FROM appointments WHERE appointment_date BETWEEN ? AND ?';
    $p = [$from, $to];
    if ($doctorId) { $sql .= ' AND doctor_id = ?'; $p[] = $doctorId; }
    $n = array_column(rows($sql . ' GROUP BY status', $p), 'n', 'status');
    $out = [];
    foreach (APPT_STATUSES as $s) {
        $out[] = ['status' => $s, 'count' => (int) ($n[$s] ?? 0)];
    }
    return $out;
}

/** Collections per day (sum of payments by payment date) and the method breakdown rows behind it. */
function collections_daily(string $from, string $to): array
{
    $methods = rows('SELECT DATE(paid_at) d, payment_method m, COUNT(*) n, SUM(amount) total FROM payments
                     WHERE DATE(paid_at) BETWEEN ? AND ? GROUP BY DATE(paid_at), payment_method ORDER BY d, m', [$from, $to]);
    $byDay = [];
    foreach ($methods as $r) {
        $byDay[$r['d']] = round(($byDay[$r['d']] ?? 0) + (float) $r['total'], 2);
    }
    $today = date('Y-m-d');
    $days = [];
    foreach (chart_days($from, $to) as $d) {
        $days[] = ['date' => $d, 'label' => date('D j', strtotime($d)), 'total' => $byDay[$d] ?? 0.0, 'state' => $d > $today ? 'future' : 'ok'];
    }
    return ['days' => $days, 'methods' => $methods];
}

/** Current stock of each active medicine against its own reorder level (snapshot). */
function stock_levels(): array
{
    return rows("SELECT medicine_id, generic_name, brand_name, strength, dosage_form, stock_qty, reorder_level, expiry_date
                 FROM medicines WHERE is_active = 1
                 ORDER BY stock_qty <= reorder_level DESC, stock_qty / GREATEST(reorder_level, 1), generic_name");
}

function expiring_medicines(int $days = 90): array
{
    return rows('SELECT medicine_id, generic_name, brand_name, strength, dosage_form, stock_qty, expiry_date, DATEDIFF(expiry_date, CURDATE()) AS days_left
                 FROM medicines WHERE is_active = 1 AND expiry_date IS NOT NULL AND expiry_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY)
                 ORDER BY expiry_date', [$days]);
}

// ====================================================================== rendering helpers

/** Rounded "nice" axis step for about $ticks gridlines. */
function nice_step(float $max, int $ticks = 4): float
{
    if ($max <= 0) {
        return 1;
    }
    $raw = $max / $ticks;
    $mag = 10 ** floor(log10($raw));
    foreach ([1, 2, 2.5, 5, 10] as $m) {
        if ($raw <= $m * $mag) {
            return max(1, $m * $mag);
        }
    }
    return 10 * $mag;
}

function fmt_num(float $v, bool $peso = false): string
{
    if ($peso) {
        return '₱' . ($v >= 10000 ? number_format($v / 1000, $v >= 100000 ? 0 : 1) . 'k' : number_format($v, 0));
    }
    return number_format($v, $v == floor($v) ? 0 : 1);
}

function svg_text(float $x, float $y, string $text, string $anchor = 'middle', string $class = ''): string
{
    return '<text x="' . round($x, 1) . '" y="' . round($y, 1) . '" text-anchor="' . $anchor . '"' . ($class ? ' class="' . $class . '"' : '') . '>' . e($text) . '</text>';
}

/** Rectangle with only the data end rounded (top for columns, right for bars), anchored square on the baseline. */
function svg_bar(float $x, float $y, float $w, float $h, string $class, bool $horizontal = false): string
{
    if ($w <= 0 || $h <= 0) {
        return '';
    }
    $r = min(4, $horizontal ? $h / 2 : $w / 2, $horizontal ? $w : $h);
    if ($horizontal) {
        $d = sprintf('M%.1f %.1fH%.1fa%.1f %.1f 0 0 1 %.1f %.1fV%.1fa%.1f %.1f 0 0 1 %.1f %.1fH%.1fZ',
            $x, $y, $x + $w - $r, $r, $r, $r, $r, $y + $h - $r, $r, $r, -$r, $r, $x);
    } else {
        $d = sprintf('M%.1f %.1fV%.1fa%.1f %.1f 0 0 1 %.1f %.1fH%.1fa%.1f %.1f 0 0 1 %.1f %.1fV%.1fZ',
            $x, $y + $h, $y + $r, $r, $r, $r, -$r, $x + $w - $r, $r, $r, $r, $r, $y + $h);
    }
    return '<path class="' . $class . '" d="' . $d . '"/>';
}

/**
 * Vertical columns sharing one zero-based scale.
 * $points: [label, segments: [[value, class, name], ...] bottom-up, state ok|future, tip, href?]
 */
function svg_columns(array $points, string $title, string $desc, bool $peso = false, int $height = 220, int $W = 440): string
{
    $padL = $peso ? 54 : 34; $padR = 8; $padT = 22; $padB = 34;
    $n = max(1, count($points));
    $plotW = $W - $padL - $padR; $plotH = $height - $padT - $padB;
    $max = 0;
    foreach ($points as $p) {
        $max = max($max, array_sum(array_column($p['segments'], 0)));
    }
    $step = nice_step($max);
    $top = max($step, ceil($max / $step) * $step);
    $y = fn($v) => $padT + $plotH - $v / $top * $plotH;
    $id = 'c' . substr(md5($title . $desc . $W), 0, 8);
    $s = '<svg viewBox="0 0 ' . $W . ' ' . $height . '" width="' . $W . '" height="' . $height . '" role="img" aria-labelledby="' . $id . 't ' . $id . 'd"><title id="' . $id . 't">' . e($title) . '</title><desc id="' . $id . 'd">' . e($desc) . '</desc>';
    for ($v = 0; $v <= $top + 1e-9; $v += $step) {
        $s .= '<line class="' . ($v == 0 ? 'base' : 'grid') . '" x1="' . $padL . '" x2="' . ($W - $padR) . '" y1="' . round($y($v), 1) . '" y2="' . round($y($v), 1) . '"/>';
        $s .= svg_text($padL - 6, $y($v) + 4, fmt_num($v, $peso), 'end');
    }
    $slot = $plotW / $n;
    $bw = min(44, max(4, $slot * 0.62));
    $fit = max(2, intdiv($plotW, 50));                     // day labels are ~45 px wide; never let them collide
    $labelEvery = $n <= min(14, $fit) ? 1 : (int) ceil($n / $fit);
    foreach (array_values($points) as $i => $p) {
        $cx = $padL + $slot * $i + $slot / 2;
        $x = $cx - $bw / 2;
        $total = array_sum(array_column($p['segments'], 0));
        $g = '<g><title>' . e($p['tip']) . '</title>';
        if ($p['state'] === 'future') {
            $g .= '<line class="m-none" x1="' . round($x, 1) . '" x2="' . round($x + $bw, 1) . '" y1="' . round($y(0) - 1, 1) . '" y2="' . round($y(0) - 1, 1) . '"/>';
        } elseif ($total == 0) {
            $g .= '<line class="m-zero" x1="' . round($x, 1) . '" x2="' . round($x + $bw, 1) . '" y1="' . round($y(0) - 1, 1) . '" y2="' . round($y(0) - 1, 1) . '"/>';
        } else {
            $acc = 0;
            $segs = array_values(array_filter($p['segments'], fn($sg) => $sg[0] > 0));
            foreach ($segs as $k => [$v, $class]) {
                $y1 = $y($acc + $v); $y0 = $y($acc);
                $gap = $k > 0 ? 2 : 0;                       // 2px surface gap between stacked segments
                $last = $k === count($segs) - 1;
                $g .= $last ? svg_bar($x, $y1, $bw, $y0 - $y1 - $gap, $class)
                            : '<rect class="' . $class . '" x="' . round($x, 1) . '" y="' . round($y1, 1) . '" width="' . round($bw, 1) . '" height="' . round(max(0, $y0 - $y1 - $gap), 1) . '"/>';
                $acc += $v;
            }
        }
        $g .= '<rect class="hit" x="' . round($cx - $slot / 2, 1) . '" y="' . $padT . '" width="' . round($slot, 1) . '" height="' . $plotH . '"/></g>';
        if (!empty($p['href'])) {
            $g = '<a href="' . e($p['href']) . '" aria-label="' . e($p['tip']) . '">' . $g . '</a>';
        }
        $s .= $g;
        if ($n <= 14 || $total == $max) {
            $s .= svg_text($cx, ($p['state'] === 'future' ? $y(0) : $y($total)) - 6, $p['state'] === 'future' ? '–' : fmt_num($total, $peso), 'middle', 'val');
        }
        // the last day gets its own label only when it is a full label width (50 px) from the previous one
        if ($i % $labelEvery === 0 || ($i === $n - 1 && ($i % $labelEvery) * $slot >= 50)) {
            $s .= svg_text($cx, $height - $padB + 16, $p['label']);
        }
    }
    return $s . '</svg>';
}

/** Polyline for longer periods. $points: [label, value, state, tip] */
function svg_line(array $points, string $title, string $desc, bool $peso = false, int $height = 220, int $W = 440): string
{
    $padL = $peso ? 54 : 34; $padR = 10; $padT = 18; $padB = 34;
    $n = max(2, count($points));
    $plotW = $W - $padL - $padR; $plotH = $height - $padT - $padB;
    $max = max(array_merge([0], array_column($points, 'value')));
    $step = nice_step($max);
    $top = max($step, ceil($max / $step) * $step);
    $y = fn($v) => $padT + $plotH - $v / $top * $plotH;
    $x = fn($i) => $padL + $plotW * $i / ($n - 1);
    $id = 'l' . substr(md5($title . $desc . $W), 0, 8);
    $s = '<svg viewBox="0 0 ' . $W . ' ' . $height . '" width="' . $W . '" height="' . $height . '" role="img" aria-labelledby="' . $id . 't ' . $id . 'd"><title id="' . $id . 't">' . e($title) . '</title><desc id="' . $id . 'd">' . e($desc) . '</desc>';
    for ($v = 0; $v <= $top + 1e-9; $v += $step) {
        $s .= '<line class="' . ($v == 0 ? 'base' : 'grid') . '" x1="' . $padL . '" x2="' . ($W - $padR) . '" y1="' . round($y($v), 1) . '" y2="' . round($y($v), 1) . '"/>';
        $s .= svg_text($padL - 6, $y($v) + 4, fmt_num($v, $peso), 'end');
    }
    $pts = [];
    foreach (array_values($points) as $i => $p) {
        if ($p['state'] !== 'future') {
            $pts[] = round($x($i), 1) . ',' . round($y($p['value']), 1);
        }
    }
    if (count($pts) > 1) {
        $s .= '<polyline class="line" points="' . implode(' ', $pts) . '"/>';
    }
    $every = (int) ceil(count($points) / max(2, intdiv($plotW, 55)));
    foreach (array_values($points) as $i => $p) {
        if ($p['state'] !== 'future') {
            $s .= '<g><title>' . e($p['tip']) . '</title><circle class="dot" cx="' . round($x($i), 1) . '" cy="' . round($y($p['value']), 1) . '" r="4"/></g>';
        }
        if ($i % $every === 0 || ($i === count($points) - 1 && $x($i) - $x($i - $i % $every) >= 55)) {
            $s .= svg_text($x($i), $height - $padB + 16, $p['label']);
        }
    }
    return $s . '</svg>';
}

/**
 * Sorted horizontal bars with direct value labels. $rows: [label, value, class, tip, href?, marker?]
 * marker = per-row threshold (e.g. reorder level) drawn as a labelled tick on the same scale.
 */
function svg_hbars(array $rows, string $title, string $desc, string $unit = '', bool $peso = false, int $W = 440): string
{
    $labelW = (int) min(220, $W * 0.36); $valW = 78; $rowH = 30; $padT = 6; $padB = 22;
    $plotW = $W - $labelW - $valW;
    $max = 0;
    foreach ($rows as $r) {
        $max = max($max, (float) $r['value'], (float) ($r['marker'] ?? 0));
    }
    $step = nice_step($max);
    $top = max($step, ceil($max / $step) * $step);
    $x = fn($v) => $labelW + $v / $top * $plotW;
    $H = $padT + count($rows) * $rowH + $padB;
    $id = 'h' . substr(md5($title . $desc . $W), 0, 8);
    $s = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" width="' . $W . '" height="' . $H . '" role="img" aria-labelledby="' . $id . 't ' . $id . 'd"><title id="' . $id . 't">' . e($title) . '</title><desc id="' . $id . 'd">' . e($desc) . '</desc>';
    for ($v = 0; $v <= $top + 1e-9; $v += $step) {
        $s .= '<line class="' . ($v == 0 ? 'base' : 'grid') . '" x1="' . round($x($v), 1) . '" x2="' . round($x($v), 1) . '" y1="' . $padT . '" y2="' . ($H - $padB) . '"/>';
        $s .= svg_text($x($v), $H - 6, fmt_num($v, $peso));
    }
    foreach (array_values($rows) as $i => $r) {
        $y0 = $padT + $i * $rowH;
        $max = (int) floor($labelW / 6.6);
        $label = mb_strlen($r['label']) > $max ? mb_substr($r['label'], 0, $max - 1) . '…' : $r['label'];
        $g = '<g><title>' . e($r['tip']) . '</title>' . svg_text($labelW - 8, $y0 + $rowH / 2 + 4, $label, 'end');
        $v = (float) $r['value'];
        $g .= $v > 0 ? svg_bar($labelW, $y0 + 7, $x($v) - $labelW, $rowH - 14, $r['class'], true)
                     : '<line class="m-zero" x1="' . $labelW . '" x2="' . ($labelW + 1.5) . '" y1="' . ($y0 + 7) . '" y2="' . ($y0 + $rowH - 7) . '"/>';
        if (isset($r['marker'])) {
            $mx = round($x((float) $r['marker']), 1);
            $g .= '<line class="threshold" x1="' . $mx . '" x2="' . $mx . '" y1="' . ($y0 + 3) . '" y2="' . ($y0 + $rowH - 3) . '"/>';
        }
        $g .= svg_text(max($x($v), isset($r['marker']) ? $x((float) $r['marker']) : 0) + 6, $y0 + $rowH / 2 + 4, ($peso ? money($v) : fmt_num($v)) . ($unit ? ' ' . ($v == 1 ? preg_replace('/s$/', '', $unit) : $unit) : ''), 'start', 'val');
        $g .= '<rect class="hit" x="0" y="' . $y0 . '" width="' . $W . '" height="' . $rowH . '"/></g>';
        $s .= !empty($r['href']) ? '<a href="' . e($r['href']) . '" aria-label="' . e($r['tip']) . '">' . $g . '</a>' : $g;
    }
    // a wide chart keeps a readable size on a phone and scrolls inside its own box, never the page
    return $W > 600 ? '<div class="chart-scroll" tabindex="0" role="region" aria-label="' . e($title) . ' (scrolls sideways)">' . $s . '</svg></div>' : $s . '</svg>';
}

/**
 * The same chart drawn twice from the same rows: at $wide for laptops and print, at 320 for phones (CSS shows one), so
 * labels stay readable at phone width instead of shrinking. Screen readers meet only the visible copy (display:none).
 */
function viz(callable $draw, int $wide = 560): string
{
    return '<div class="viz viz-wide">' . $draw($wide) . '</div><div class="viz viz-narrow">' . $draw(320) . '</div>';
}

/** HTML table of exact values (the accessible equivalent of a chart). $num: column indexes to right-align. */
function data_table(array $head, array $rows, array $num = [], ?array $foot = null, string $caption = ''): string
{
    $h = '<div class="table-wrap"><table class="table table-dense">' . ($caption !== '' ? '<caption class="sr-only">' . e($caption) . '</caption>' : '') . '<thead><tr>';
    foreach ($head as $i => $c) {
        $h .= '<th scope="col"' . (in_array($i, $num, true) ? ' class="num"' : '') . '>' . e($c) . '</th>';
    }
    $h .= '</tr></thead><tbody>';
    foreach ($rows as $r) {
        $h .= '<tr>';
        foreach (array_values($r) as $i => $c) {
            $h .= ($i === 0 ? '<th scope="row">' : '<td' . (in_array($i, $num, true) ? ' class="num"' : '') . '>') . e($c) . ($i === 0 ? '</th>' : '</td>');
        }
        $h .= '</tr>';
    }
    $h .= '</tbody>';
    if ($foot) {
        $h .= '<tfoot><tr class="total">';
        foreach (array_values($foot) as $i => $c) {
            $h .= '<td' . (in_array($i, $num, true) ? ' class="num"' : '') . '>' . e($c) . '</td>';
        }
        $h .= '</tr></tfoot>';
    }
    return $h . '</table></div>';
}

/**
 * One chart block: question as heading, period/unit/audience line, chart, legend, "View data" table, note.
 * $build is called inside try: it returns ['svg' => ..., 'table' => ..., 'legend' => ..., 'empty' => ?string].
 * Any exception renders an explicit "unavailable" state - a failed query is never drawn as zero.
 */
function chart_section(string $question, array $meta, callable $build, string $note = '', bool $open = false, string $id = ''): string
{
    try {
        $c = $build();
        $body = $c['svg'] . ($c['legend'] ?? '');
        if (!empty($c['empty'])) {
            $body .= '<p class="chart-note">' . e($c['empty']) . '</p>';
        }
        $body .= '<details class="data"' . ($open ? ' open' : '') . '><summary>View data</summary>' . $c['table'] . '</details>';
    } catch (Throwable $e) {
        if (function_exists('app_log')) {
            app_log('error', 'Chart "' . $question . '" unavailable: ' . $e->getMessage());
        }
        $body = '<div class="unavailable" role="alert"><strong>Data unavailable.</strong> The figures for this chart could not be read just now, so nothing is shown rather than a misleading zero. Reload the page; if it persists, check System health.</div>';
    }
    $m = '';
    foreach ($meta as $k => $v) {
        $m .= '<li><span class="muted">' . e($k) . ':</span> ' . e($v) . '</li>';
    }
    return '<figure class="chart"' . ($id ? ' id="' . e($id) . '"' : '') . '><div class="chart-head"><h3>' . e($question) . '</h3></div><ul class="chart-meta">' . $m . '</ul>'
        . $body . ($note !== '' ? '<p class="chart-note">' . e($note) . '</p>' : '') . '</figure>';
}

function legend(array $items): string
{
    $h = '<ul class="legend">';
    foreach ($items as [$class, $label]) {
        $h .= '<li><span class="key ' . e($class) . '" aria-hidden="true"></span>' . e($label) . '</li>';
    }
    return $h . '</ul>';
}

/** Weekly/period appointment volume block (dashboard and reports share it). */
function volume_chart(array $days, string $period, string $scope, string $audience, string $hrefBase = '', int $W = 440): string
{
    return chart_section('How busy was the clinic?', ['Period' => $period, 'Unit' => 'appointments per day', 'Scope' => $scope, 'Audience' => $audience],
        function () use ($days, $hrefBase, $W) {
            $pts = [];
            $rows = [];
            $sum = ['t' => 0, 'c' => 0];
            foreach ($days as $d) {
                $future = $d['state'] === 'future';
                $tip = date('D, M j', strtotime($d['date'])) . ': ' . ($future ? 'no data yet' : $d['total'] . ' appointment(s), ' . $d['completed'] . ' completed');
                $pts[] = ['label' => $d['label'], 'state' => $d['state'], 'tip' => $tip,
                          'segments' => [[$d['completed'], 'm-main', 'Completed'], [$d['other'], 'm-light', 'Other']],
                          'href' => $hrefBase && !$future ? $hrefBase . '&from=' . $d['date'] . '&to=' . $d['date'] : ''];
                $rows[] = [date('D, M j', strtotime($d['date'])), $future ? '—' : $d['total'], $future ? '—' : $d['completed'], $future ? '—' : $d['other'], $future ? 'No data yet' : ($d['total'] ? '' : 'No appointments')];
                if (!$future) { $sum['t'] += $d['total']; $sum['c'] += $d['completed']; }
            }
            $long = count($days) > 31;
            $draw = fn(int $w) => $long
                ? svg_line(array_map(fn($p, $d) => ['label' => $p['label'], 'value' => $d['total'], 'state' => $d['state'], 'tip' => $p['tip']], $pts, $days), 'Appointments per day', 'Line of daily appointment totals', false, 220, $w)
                : svg_columns($pts, 'Appointments per day', 'Columns of daily appointment totals; the darker lower part of each column is completed visits.', false, 220, $w);
            $svg = $W > 440 ? viz($draw, $W) : $draw($W);
            return [
                'svg' => $svg,
                'legend' => $long ? legend([['key-main', 'Appointments (cancellations excluded)']]) : legend([['key-main', 'Completed'], ['key-light', 'Other booked (scheduled, checked in, no-show)'], ['key-zero', 'Zero'], ['key-none', 'No data yet']]),
                'table' => data_table(['Day', 'Total', 'Completed', 'Other', 'Note'], $rows, [1, 2, 3], ['Total', $sum['t'], $sum['c'], $sum['t'] - $sum['c'], ''], 'Appointments per day'),
                'empty' => $sum['t'] === 0 ? 'No appointments were booked in this period. Each day shows a true zero.' : '',
            ];
        });
}
