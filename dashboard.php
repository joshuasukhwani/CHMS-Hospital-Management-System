<?php
/**
 * Role home screens, laid out as the day's work sheet (approved Front Desk design, M3 round 2):
 *   front desk / doctor - Waiting now (queue tickets in check-in order) and Upcoming (time rail) with the next
 *                                 permitted step; doctors see only their own patients
 *   pharmacist                  - prescriptions to dispense with a stock check; medicines to reorder
 *   cashier                     - visits ready to bill and open balances; today's collections
 *   clinic manager              - the clinic's queue (read-only) and open work; administrator - account security
 * Status buttons post to appointments.php (change_appointment_status), so every rule is enforced on the server.
 */
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/overview.php';
$watch = get('watch') === '1';
$user = require_login(false, $watch);
if (can('portal.self')) redirect('portal.php');
$today = date('Y-m-d');
$date = valid_ymd(get('date')) ? get('date') : $today;
$isToday = $date === $today;
$doc = $user['doctor_id'] ? (int) $user['doctor_id'] : null;
[$mode, $title] = match ($user['role_name']) {
    'Doctor' => ['doctor', 'Doctor dashboard'],
    'Nurse' => ['nurse', 'Nurse station'],
    'Receptionist' => ['desk', 'Front desk'],
    'Clinic Manager' => ['manager', 'Clinic overview'],
    'Pharmacist' => ['pharmacy', 'Pharmacy dashboard'],
    'Cashier' => ['cashier', 'Cashier dashboard'],
    'System Administrator' => ['admin', 'Administration'],
    default => ['limited', 'My dashboard'],
};
$first = explode(' ', $user['full_name'])[0];
$hour = (int) date('H');
$greet = ($hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening')) . ", $first.";
$plural = fn(int $n, string $one, string $many) => $n === 1 ? "1 $one" : "$n $many";
$mins = fn(string $from) => max(0, (int) floor((time() - strtotime($from)) / 60));
$dur = fn(int $m) => $m < 60 ? "$m min" : intdiv($m, 60) . ' h ' . ($m % 60) . ' min';
$ord = fn(int $n) => $n . (in_array($n % 100, [11, 12, 13], true) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th'));
$self = 'dashboard.php' . qs();
$patientLink = fn(array $a) => can('patients.view')
    ? '<a class="fd-name" href="' . e(url('patients.php?action=view&id=' . $a['patient_id'])) . '">' . e($a['patient_name']) . '</a>'
    : '<span class="fd-name">' . e($a['patient_name']) . '</span>';
$statusForm = function (array $a, string $to, string $label, string $class = '') use ($self): string {
    $confirm = $to === 'No-Show' ? ' data-confirm="Mark ' . e($a['patient_name']) . ' as a no-show?"' : '';
    return '<form method="post" action="' . e(url('appointments.php')) . '">' . csrf_field()
        . '<input type="hidden" name="op" value="status"><input type="hidden" name="id" value="' . (int) $a['appointment_id'] . '">'
        . '<input type="hidden" name="to" value="' . e($to) . '"><input type="hidden" name="back" value="' . e($self) . '">'
        . '<button class="btn ' . $class . '" type="submit"' . $confirm . '>' . e($label) . '</button></form>';
};
$dayHeading = e($isToday ? date('l, j F', strtotime($date)) : fmt_date($date, 'l, j F Y'));

/** Hero: the day as the heading, one sentence on the work, the main actions. */
function hero(string $day, string $summary, string $actions = ''): void
{ ?>
<section class="fd-hero" aria-labelledby="fdDay">
  <div><h1 id="fdDay"><?= $day ?></h1><p class="fd-summary"><?= $summary ?></p></div>
  <?php if ($actions): ?><div class="fd-actions"><?= $actions ?></div><?php endif; ?>
</section>
<?php }

/** Phone shortcut bar: jump straight to a section (e.g. Upcoming, where Check in is). $links: [id, label, count|null] */
function jump_bar(array $links): void
{ ?>
<nav class="jump-bar" aria-label="Jump to a section">
  <?php foreach ($links as [$id, $label, $n]): ?><a href="#<?= e($id) ?>"><?= e($label) ?><?= $n === null ? '' : ' <span class="fd-count">' . (int) $n . '</span>' ?></a><?php endforeach; ?>
</nav>
<?php }

/** This week strip under the queue; links to Reports only for roles that may open it. */
function week_strip(?int $doc, string $today): void
{
    $week = appt_daily(date('Y-m-d', strtotime('-6 days')), $today, $doc);
    $max = max(1, max(array_column($week, 'total')));
    $from = $week[0]['date'];
    $link = can('reports.view') ? ['reports.php?preset=last7', 'Open the full report']
        : (can('appointments.view') ? ['appointments.php?' . http_build_query(array_filter(['from' => $from, 'to' => $today, 'status' => 'active', 'doctor_id' => $doc])), 'Open these appointments'] : null); ?>
<section class="fd-week" aria-labelledby="fdWeek" id="fdWeekSec" tabindex="-1">
  <div class="fd-week-head"><h2 id="fdWeek">This week</h2>
    <p class="fd-note">Appointments per day, cancellations excluded, <?= $doc ? 'your patients only' : 'all clinicians' ?>.
      <?php if ($link): ?><a href="<?= e(url($link[0])) ?>"><?= e($link[1]) ?></a><?php endif; ?></p></div>
  <ol class="fd-days">
    <?php foreach ($week as $d): ?>
    <li class="fd-day<?= $d['date'] === $today ? ' is-today' : '' ?>">
      <span class="fd-day-name"><?= e(date('D j', strtotime($d['date']))) ?></span>
      <strong><?= (int) $d['total'] ?></strong>
      <span class="fd-day-sub"><?= (int) $d['completed'] ?> seen</span>
      <span class="meter" aria-hidden="true"><span class="meter-bar" data-width="<?= round($d['total'] / $max * 100) ?>"></span></span>
    </li>
    <?php endforeach; ?>
  </ol>
</section>
<?php }

$available = match ($mode) {
    'doctor' => $doc && can('appointments.view'),
    'desk', 'manager' => can('appointments.view'),
    'nurse' => can('consultations.view'),
    'pharmacy' => can('prescriptions.view') && can('medicines.view'),
    'cashier' => can('billing.view'),
    'admin' => true,
    default => false,
};
if ($watch && (!$available || $mode !== 'nurse')) {
    http_response_code(204);
    exit;
}
if (!$watch) render_header($title, 'dashboard.php', ['head' => false]);
if (!$available) {
    page_head($title, ['sub' => $mode === 'doctor' && !$doc
        ? 'Ask an administrator to link your account to your doctor record to see your patient queue.'
        : 'Use the menu to open your available tools. Contact the administrator if you need additional access.']);
    if ($mode === 'manager' && can('reports.view')) clinic_overview();
    render_footer();
    exit;
}

if ($mode === 'nurse'):
    $queue = rows("SELECT v.*, a.updated_at FROM v_appointment_details v
        JOIN appointments a ON a.appointment_id = v.appointment_id
        WHERE v.appointment_date = ? AND v.status = 'Checked-In'
        ORDER BY a.updated_at, v.appointment_id", [$today]);
    $waiting = $started = [];
    foreach ($queue as $a) {
        if ($a['consultation_id']) $started[] = $a;
        else $waiting[] = $a;
    }
    if (!$watch) hero('Nurse station', e($greet) . ' Patients appear here after front desk check-in.');
    ?>
<div id="nurseQueue" data-account="<?= (int) uid() ?>">
  <div class="role-stats">
    <a href="#intake">Awaiting intake<strong><?= count($waiting) ?></strong></a>
    <a href="#started">Visit started<strong><?= count($started) ?></strong></a>
    <?php if (can('lab.view')): ?><a href="<?= e(url('lab_requests.php?status=open')) ?>">Open lab requests<strong><?= (int) val("SELECT COUNT(*) FROM lab_requests WHERE status IN ('Requested','In Progress')") ?></strong></a><?php endif; ?>
  </div>
  <p class="small muted"><span id="queueTime">Updated <?= date('g:i:s A') ?> · Refreshes every 15 seconds</span> · <a href="<?= e(url('dashboard.php')) ?>">Refresh now</a></p>
  <?php foreach ([['intake', 'Awaiting intake', $waiting, 'No patients waiting for intake.'], ['started', 'Visit started', $started, 'Visits appear here once vitals or consultation notes are saved.']] as [$anchor, $label, $items, $empty]): ?>
  <section class="fd-waiting" id="<?= $anchor ?>">
    <h2><?= $label ?> <span class="fd-count"><?= count($items) ?></span></h2>
    <?php if (!$items): ?><p class="fd-empty"><?= $empty ?></p><?php endif; ?>
    <ol class="fd-tickets">
      <?php foreach ($items as $i => $a): $next = next_visit_action($a, $user); ?>
      <li class="fd-ticket" data-visit="<?= (int) $a['appointment_id'] ?>">
        <p class="fd-qno"><?= $i + 1 ?></p>
        <div class="fd-who">
          <p class="fd-meta"><?= e($a['patient_code']) ?></p>
          <?= $patientLink($a) ?>
          <p class="fd-meta"><span><?= e($a['doctor_name']) ?></span><span><?= e($a['reason']) ?></span></p>
          <p class="fd-meta">Checked in <?= date('g:i A', strtotime($a['updated_at'])) ?> · <?= e($dur($mins($a['updated_at']))) ?> ago</p>
        </div>
        <?php if ($next): ?><div class="fd-do"><a class="btn<?= $next[2] ? ' btn-primary' : '' ?>" href="<?= e(url($next[1])) ?>"><?= e($next[0]) ?></a></div><?php endif; ?>
      </li>
      <?php endforeach; ?>
    </ol>
  </section>
  <?php endforeach; ?>
</div>
<?php
    if ($watch) exit;
endif;

if (in_array($mode, ['desk', 'doctor', 'manager'], true)):
    $docF = $mode === 'doctor' ? $doc : (int_param('doctor_id') ?: null);
    $p = [$date];
    $sql = 'SELECT v.*, a.updated_at FROM v_appointment_details v JOIN appointments a ON a.appointment_id = v.appointment_id WHERE v.appointment_date = ?';
    if ($docF) { $sql .= ' AND v.doctor_id = ?'; $p[] = $docF; }
    $q = rows($sql . ' ORDER BY v.appointment_time, v.patient_name', $p);
    $waiting = array_values(array_filter($q, fn($a) => $a['status'] === 'Checked-In'));
    usort($waiting, fn($a, $b) => strcmp($a['updated_at'], $b['updated_at']));      // queue order = order of check-in
    $upcoming = array_values(array_filter($q, fn($a) => $a['status'] === 'Scheduled'));
    $finished = array_values(array_filter($q, fn($a) => !in_array($a['status'], ['Checked-In', 'Scheduled'], true)));
    $seen = count(array_filter($finished, fn($a) => $a['status'] === 'Completed'));
    $manage = can('appointments.manage');
    $doctorsAll = rows("SELECT doctor_id, doctor_name FROM v_doctors WHERE employee_status = 'Active' ORDER BY doctor_name");
    $inClinic = rows("SELECT d.doctor_id, d.doctor_name, d.specialization, d.room_no, s.start_time, s.end_time,
                             (SELECT COUNT(*) FROM appointments x WHERE x.doctor_id = d.doctor_id AND x.appointment_date = ? AND x.status <> 'Cancelled') booked
                      FROM v_doctors d JOIN doctor_schedules s ON s.doctor_id = d.doctor_id AND s.day_of_week = ?
                      WHERE d.employee_status = 'Active'" . ($mode === 'doctor' ? ' AND d.doctor_id = ' . (int) $doc : '') . ' ORDER BY s.start_time, d.doctor_name',
                     [$date, (int) date('N', strtotime($date))]);
    $who = ['desk' => 'Front desk', 'doctor' => 'Your clinic', 'manager' => 'The clinic'][$mode];
    $summary = e($greet) . ' ' . e($who) . ($isToday ? ' today' : ' on this day') . ': <strong>' . e($plural(count($waiting), 'patient waiting', 'patients waiting')) . '</strong>, '
        . e($plural(count($upcoming), 'still to arrive', 'still to arrive')) . ', ' . e($plural($seen, 'seen', 'seen')) . '.';
    $actions = (can('patients.create') ? '<a class="btn btn-lg" href="' . e(url('patients.php?action=new')) . '">' . icon('plus') . 'Register patient</a>' : '')
        . ($manage ? '<a class="btn btn-lg btn-primary" href="' . e(url('appointments.php?new=1')) . '">' . icon('calendar') . 'Book appointment</a>' : '')
        . ($mode === 'manager' && can('reports.view') ? '<a class="btn btn-lg btn-primary" href="' . e(url('reports.php')) . '">' . icon('chart') . 'Open reports</a>' : '');
    if ($mode === 'desk' && $manage && $isToday) $summary = e($greet) . ' Check in arriving patients to send them to the nurse station.';
    if ($mode === 'doctor' && $isToday) $summary = e($greet) . ' Your checked-in patients are listed in order of arrival.';
    hero(e($title) . ' · ' . $dayHeading, $summary, $actions);
    if ($mode === 'desk' || $mode === 'doctor'): ?>
    <div class="role-stats staff-totals">
        <a href="#fdWaitSec"><?= $mode === 'doctor' ? 'My waiting patients' : 'Checked in' ?><strong><?= count($waiting) ?></strong></a>
        <a href="#fdNextSec"><?= $mode === 'doctor' ? 'My upcoming visits' : 'To check in' ?><strong><?= count($upcoming) ?></strong></a>
        <div>Visits completed<strong><?= $seen ?></strong></div>
    </div>
    <?php endif;
    if ($mode === 'manager' && can('reports.view')) {
        clinic_overview();
    }
    jump_bar([['fdWaitSec', $isToday ? 'Waiting now' : 'Checked in', count($waiting)], ['fdNextSec', 'Upcoming', count($upcoming)], ['fdDocsSec', $mode === 'doctor' ? 'Hours' : 'Doctors', null]]);
    ?>
<details class="filter-panel fd-filters" data-open-wide>
  <summary><span>Filters</span><span class="filter-now"><?= e($isToday ? 'Today' : fmt_date($date, 'M j')) ?>, <?= e($docF ? (array_column($doctorsAll, 'doctor_name', 'doctor_id')[$docF] ?? 'one clinician') : 'all clinicians') ?></span></summary>
  <form method="get" class="fd-filter-form" aria-label="Queue filters">
    <label>Date<input type="date" name="date" value="<?= e($date) ?>"></label>
    <?php if ($mode !== 'doctor'): ?><label>Clinician<select name="doctor_id"><?= options($doctorsAll, 'doctor_id', 'doctor_name', $docF, 'All clinicians') ?></select></label><?php endif; ?>
    <button class="btn" type="submit">Show queue</button>
    <?php if (!$isToday || ($docF && $mode !== 'doctor')): ?><a class="btn btn-ghost" href="<?= e(url('dashboard.php')) ?>">Back to today</a><?php endif; ?>
  </form>
</details>

<div class="fd-grid">
  <div class="fd-queue">
    <section class="fd-waiting" aria-labelledby="fdWait" id="fdWaitSec" tabindex="-1">
      <h2 id="fdWait"><?= $isToday ? 'Waiting now' : 'Checked in' ?> <span class="fd-count"><?= count($waiting) ?></span></h2>
      <?php if (!$waiting): ?>
        <p class="fd-empty"><?= $manage ? 'No one is waiting. Patients appear here as soon as they are checked in.' : 'No one is waiting yet. Checked-in patients appear here.' ?></p>
      <?php else: ?>
      <ol class="fd-tickets">
        <?php foreach ($waiting as $i => $a):
            $w = $isToday ? $mins($a['updated_at']) : null;
            $next = next_visit_action($a, $user); ?>
        <li class="fd-ticket">
          <p class="fd-qno" aria-label="<?= e($ord($i + 1)) ?> in line"><?= $i + 1 ?><small>in line</small></p>
          <div class="fd-who">
            <?= $patientLink($a) ?>
            <p class="fd-meta"><span><?= e($a['patient_code']) ?></span><span><?= e($a['reason']) ?></span></p>
            <p class="fd-meta"><span>Booked <strong><?= e(fmt_time($a['appointment_time'])) ?></strong><?= $mode === 'doctor' ? '' : ' with ' . e($a['doctor_name']) ?></span></p>
            <p class="fd-meta"><?= badge('Checked-In') ?><span>at <?= e(date('g:i A', strtotime($a['updated_at']))) ?></span>
              <?php if ($w !== null): ?><span class="fd-wait">Waiting <?= e($dur($w)) ?></span><?php endif; ?></p>
          </div>
          <div class="fd-do">
            <?php if ($next): ?><a class="btn<?= $next[2] ? ' btn-primary' : '' ?>" href="<?= e(url($next[1])) ?>"><?= e($next[0]) ?></a><?php endif; ?>
            <?php if ($manage && !$a['consultation_id']): ?><?= $statusForm($a, 'Scheduled', 'Undo check-in', 'btn-ghost btn-sm fd-undo') ?><?php elseif ($a['consultation_id'] && !$next): ?><span class="fd-note">With the nurse or doctor</span><?php endif; ?>
          </div>
        </li>
        <?php endforeach; ?>
      </ol>
      <?php endif; ?>
    </section>

    <section class="fd-upcoming" aria-labelledby="fdNext" id="fdNextSec" tabindex="-1">
      <h2 id="fdNext"><?= $isToday ? 'Upcoming today' : 'Booked' ?> <span class="fd-count"><?= count($upcoming) ?></span></h2>
      <?php if (!$upcoming): ?>
        <div class="fd-empty"><p>No more appointments booked<?= $isToday ? ' for today' : '' ?>.<?= $manage ? ' Walk-in patients can be booked into a free slot.' : '' ?></p>
          <?php if ($manage): ?><a class="btn btn-primary" href="<?= e(url('appointments.php?new=1')) ?>">Book appointment</a><?php endif; ?></div>
      <?php else: ?>
      <ol class="fd-timeline">
        <?php foreach ($upcoming as $a):
            $at = strtotime($a['appointment_date'] . ' ' . $a['appointment_time']);
            $late = $isToday && $at < time() ? $dur($mins(date('Y-m-d H:i:s', $at))) : null;
            $next = next_visit_action($a, $user); ?>
        <li class="fd-row<?= $late ? ' is-late' : '' ?>">
          <p class="fd-time"><?= e(date('g:i', $at)) ?><small><?= e(date('A', $at)) ?></small></p>
          <div class="fd-who">
            <?= $patientLink($a) ?>
            <p class="fd-meta"><span><?= e($a['patient_code']) ?></span><span><?= e($a['reason']) ?></span></p>
          </div>
          <p class="fd-doc"><?= e($a['doctor_name']) ?><small><?= e($a['specialization']) ?></small></p>
          <p class="fd-state"><?= $late ? '<span class="badge badge-red">Late ' . e($late) . '</span>' : badge('Scheduled') ?></p>
          <div class="fd-do">
            <?php if ($manage && $isToday): ?><?= $statusForm($a, 'Checked-In', 'Check in', 'btn-primary') ?><?php endif; ?>
            <?php if ($next && !$manage): ?><a class="btn" href="<?= e(url($next[1])) ?>"><?= e($next[0]) ?></a><?php endif; ?>
            <?php if ($manage && ($late || $date < $today)): ?><?= $statusForm($a, 'No-Show', 'No-show', 'btn-ghost') ?><?php endif; ?>
            <?php if ($manage): ?><a class="btn btn-ghost" href="<?= e(url('appointments.php?' . http_build_query(['from' => $date, 'to' => $date, 'q' => $a['patient_code']]))) ?>">Reschedule</a><?php endif; ?>
          </div>
        </li>
        <?php endforeach; ?>
      </ol>
      <?php endif; ?>
    </section>

    <details class="fd-finished">
      <summary>Finished <?= $isToday ? 'today' : 'on this day' ?> <span class="fd-count"><?= count($finished) ?></span> <span class="fd-note">seen, no-show or cancelled</span></summary>
      <?php if (!$finished): ?><p class="fd-empty">Nothing finished yet.</p><?php else: ?>
      <ul class="fd-done-list">
        <?php foreach ($finished as $a): $next = next_visit_action($a, $user); ?>
        <li><span class="fd-time-s"><?= e(fmt_time($a['appointment_time'])) ?></span><?= $patientLink($a) ?><span class="fd-note"><?= e($a['doctor_name']) ?></span><?= badge($a['status']) ?>
          <?php if ($next): ?><a class="btn btn-sm" href="<?= e(url($next[1])) ?>"><?= e($next[0]) ?></a><?php endif; ?></li>
        <?php endforeach; ?>
      </ul><?php endif; ?>
    </details>
  </div>

  <aside class="fd-rail" aria-labelledby="fdDocs" id="fdDocsSec" tabindex="-1">
    <h2 id="fdDocs"><?= $mode === 'doctor' ? 'Your clinic hours' : 'Doctors in clinic' ?> <?= $isToday ? 'today' : 'that day' ?></h2>
    <?php if (!$inClinic): ?><p class="fd-empty"><?= $mode === 'doctor' ? 'You have no clinic hours on this day.' : 'No doctor has clinic hours on this day.' ?></p><?php endif; ?>
    <ul>
      <?php foreach ($inClinic as $d): $free = $date >= $today ? doctor_slots((int) $d['doctor_id'], $date) : []; ?>
      <li class="fd-doc-item">
        <p class="fd-doc-name"><?= e($d['doctor_name']) ?></p>
        <p class="fd-meta"><span><?= e($d['specialization']) ?></span><?php if ($d['room_no']): ?><span>Room <?= e($d['room_no']) ?></span><?php endif; ?></p>
        <p class="fd-meta"><span><?= e(fmt_time($d['start_time']) . ' – ' . fmt_time($d['end_time'])) ?></span><span><?= (int) $d['booked'] ?> booked</span></p>
        <p class="fd-free"><?= $free ? 'Next free: <strong>' . e(implode(', ', array_map(fn($s) => date('g:i A', strtotime($s)), array_slice($free, 0, 2)))) . '</strong>' : 'No free slots left' ?></p>
        <?php if ($free && $manage): ?><a class="btn btn-sm" href="<?= e(url('appointments.php?new=1&book_doctor=' . $d['doctor_id'])) ?>" aria-label="Book with <?= e($d['doctor_name']) ?>">Book</a><?php endif; ?>
      </li>
      <?php endforeach; ?>
    </ul>
    <?php if ($mode === 'manager'): ?>
    <h2 class="fd-rail-sub">Open work</h2>
    <ul class="fd-open">
      <?php foreach (array_filter([
          can('prescriptions.view') ? [(int) val("SELECT COUNT(*) FROM prescriptions WHERE status = 'Pending'"), 'prescriptions to dispense', 'prescriptions.php?status=Pending'] : null,
          can('billing.view') ? [money(val("SELECT IFNULL(SUM(balance), 0) FROM v_bill_summary WHERE status IN ('Unpaid','Partially Paid')")), 'open balances', 'billing.php?status=open'] : null,
          can('lab.view') ? [(int) val("SELECT COUNT(*) FROM lab_requests WHERE status IN ('Requested','In Progress')"), 'open lab requests', 'lab_requests.php?status=open'] : null,
          can('medicines.view') ? [(int) val('SELECT COUNT(*) FROM v_low_stock_medicines'), 'medicines at or below reorder level', 'medicines.php?low=1'] : null,
      ]) as [$n, $label, $href]): ?>
      <li><a href="<?= e(url($href)) ?>"><strong><?= e($n) ?></strong> <?= e($label) ?></a></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </aside>
</div>
<?php if ($mode !== 'manager') { week_strip($mode === 'doctor' ? $doc : null, $today); }
endif;

// ======================================================================== pharmacy
if ($mode === 'pharmacy'):
    $rx = rows("SELECT rx.prescription_id, rx.prescribed_at, c.patient_name, c.patient_code, c.patient_id, c.doctor_name,
                       COUNT(pi.rx_item_id) items, SUM(m.stock_qty < pi.quantity) short,
                       GROUP_CONCAT(IF(m.stock_qty < pi.quantity, CONCAT(m.generic_name, ' ', m.strength), NULL) SEPARATOR ', ') short_names
                FROM prescriptions rx JOIN v_consultation_details c ON c.consultation_id = rx.consultation_id
                JOIN prescription_items pi ON pi.prescription_id = rx.prescription_id JOIN medicines m ON m.medicine_id = pi.medicine_id
                WHERE rx.status = 'Pending' GROUP BY rx.prescription_id ORDER BY rx.prescribed_at");
    $low = rows('SELECT * FROM v_low_stock_medicines ORDER BY stock_qty / GREATEST(reorder_level, 1), generic_name');
    $exp = expiring_medicines();
    $short = count(array_filter($rx, fn($r) => $r['short']));
    hero(e($title) . ' · ' . $dayHeading, e($greet) . ' Pharmacy: <strong>' . e($plural(count($rx), 'prescription to dispense', 'prescriptions to dispense')) . '</strong>'
        . ($short ? ', ' . e($plural($short, 'short of stock', 'short of stock')) : '') . ', ' . e($plural(count($low), 'medicine', 'medicines')) . ' at or below reorder level.',
        '<a class="btn btn-lg" href="' . e(url('medicines.php')) . '">' . icon('box') . 'Medicine inventory</a>');
    jump_bar([['phRxSec', 'To dispense', count($rx)], ['phLowSec', 'Reorder', count($low)], ['phExpSec', 'Expiring', count($exp)]]); ?>
<div class="fd-grid">
  <section class="fd-waiting" aria-labelledby="phRx" id="phRxSec" tabindex="-1">
    <h2 id="phRx">To dispense <span class="fd-count"><?= count($rx) ?></span></h2>
    <?php if (!$rx): ?><p class="fd-empty">Nothing to dispense. New prescriptions appear here as soon as a doctor saves them.</p><?php else: ?>
    <ol class="fd-tickets">
      <?php foreach ($rx as $r): ?>
      <li class="fd-ticket">
        <p class="fd-qno fd-qno-rx"><span class="sr-only">Prescription </span>Rx-<?= (int) $r['prescription_id'] ?><small><?= e(fmt_date($r['prescribed_at'], 'g:i A')) ?></small></p>
        <div class="fd-who">
          <span class="fd-name"><?= e($r['patient_name']) ?></span>
          <p class="fd-meta"><span><?= e($r['patient_code']) ?></span><span>Prescribed by <?= e($r['doctor_name']) ?></span><span><?= $plural((int) $r['items'], 'item', 'items') ?></span></p>
          <p class="fd-meta"><?= $r['short'] ? badge('Short') . '<span class="text-danger">' . e($r['short_names']) . '</span>' : badge('In stock') . '<span>All items available</span>' ?></p>
        </div>
        <div class="fd-do"><a class="btn btn-primary" href="<?= e(url('prescriptions.php?action=view&id=' . $r['prescription_id'])) ?>"><?= can('prescriptions.dispense') ? 'Review &amp; dispense' : 'Review prescription' ?></a></div>
      </li>
      <?php endforeach; ?>
    </ol><?php endif; ?>
  </section>
  <aside class="fd-rail" aria-labelledby="phLow" id="phLowSec" tabindex="-1">
    <h2 id="phLow">Reorder now</h2>
    <p class="fd-note">As of <?= e(date('g:i A')) ?>, at or below each medicine's reorder level.</p>
    <?php if (!$low): ?><p class="fd-empty">Every active medicine is above its reorder level.</p><?php endif; ?>
    <ul>
      <?php foreach ($low as $m): ?>
      <li class="fd-doc-item"><p class="fd-doc-name"><?= e($m['generic_name'] . ' ' . $m['strength']) ?></p>
        <p class="fd-meta"><span><strong><?= (int) $m['stock_qty'] ?></strong> in stock</span><span>reorder at <?= (int) $m['reorder_level'] ?></span></p>
        <span class="meter" aria-hidden="true"><span class="meter-bar danger" data-width="<?= round(min(100, $m['stock_qty'] / max(1, $m['reorder_level']) * 100)) ?>"></span></span></li>
      <?php endforeach; ?>
    </ul>
    <p><a class="btn btn-sm" href="<?= e(url('medicines.php?low=1')) ?>"><?= can('medicines.manage') ? 'Receive stock' : 'Review stock' ?></a></p>
  </aside>
</div>
<section class="fd-week" aria-labelledby="phExp" id="phExpSec" tabindex="-1">
  <div class="fd-week-head"><h2 id="phExp">Expiring within 90 days</h2><p class="fd-note">As of <?= e(date('M j, Y')) ?>. <a href="<?= e(url('medicines.php?expiring=1')) ?>">Open in inventory</a></p></div>
  <?php if (!$exp): ?><p class="fd-empty">No active medicine expires in the next 90 days.</p><?php else: ?>
  <ul class="fd-chips-list"><?php foreach ($exp as $m): ?><li><strong><?= e($m['generic_name'] . ' ' . $m['strength']) ?></strong> <span><?= (int) $m['stock_qty'] ?> in stock</span> <span class="<?= $m['days_left'] <= 30 ? 'text-danger' : 'text-warn' ?>">expires <?= e(fmt_date($m['expiry_date'])) ?> (<?= (int) $m['days_left'] ?> days)</span></li><?php endforeach; ?></ul>
  <?php endif; ?>
</section>
<?php endif;

// ======================================================================== cashier
if ($mode === 'cashier'):
    $open = rows("SELECT * FROM v_bill_summary WHERE status IN ('Unpaid','Partially Paid') ORDER BY bill_date");
    $openTotal = array_sum(array_column($open, 'balance'));
    $ready = can('billing.manage') ? rows("SELECT c.consultation_id, c.consultation_date, c.patient_name, c.patient_code, c.doctor_name,
                        (SELECT COUNT(*) FROM prescriptions rx WHERE rx.consultation_id = c.consultation_id AND rx.status = 'Pending') pending_rx
                 FROM v_consultation_details c JOIN appointments a ON a.appointment_id = c.appointment_id
                 LEFT JOIN billing b ON b.consultation_id = c.consultation_id
                 WHERE b.bill_id IS NULL AND a.status = 'Completed' ORDER BY c.consultation_date") : [];
    $byMethod = rows('SELECT payment_method, COUNT(*) n, SUM(amount) total FROM payments WHERE DATE(paid_at) = CURDATE() GROUP BY payment_method ORDER BY total DESC');
    $collected = array_sum(array_column($byMethod, 'total'));
    hero(e($title) . ' · ' . $dayHeading, e($greet) . ' Cashier: <strong>' . e(money($openTotal)) . ' open</strong> on ' . e($plural(count($open), 'bill', 'bills')) . ', '
        . e($plural(count($ready), 'visit', 'visits')) . ' ready to bill, ' . e(money($collected)) . ' collected today.',
        can('billing.manage') ? '<a class="btn btn-lg" href="' . e(url('billing.php?action=generate')) . '">' . icon('receipt') . 'Generate a bill</a>' : '');
    jump_bar([['caReadySec', 'Ready to bill', count($ready)], ['caOpenSec', 'Open balances', count($open)], ['caPaidSec', 'Collected', null]]); ?>
<div class="fd-grid">
  <div class="fd-queue">
    <?php if (can('billing.manage')): ?>
    <section class="fd-waiting" aria-labelledby="caReady" id="caReadySec" tabindex="-1">
      <h2 id="caReady">Ready to bill <span class="fd-count"><?= count($ready) ?></span></h2>
      <?php if (!$ready): ?><p class="fd-empty">No completed visit is waiting for a bill.</p><?php else: ?>
      <ol class="fd-tickets">
        <?php foreach ($ready as $i => $c): ?>
        <li class="fd-ticket">
          <p class="fd-qno"><?= $i + 1 ?><small>to bill</small></p>
          <div class="fd-who"><span class="fd-name"><?= e($c['patient_name']) ?></span>
            <p class="fd-meta"><span><?= e($c['patient_code']) ?></span><span><?= e($c['doctor_name']) ?></span><span>Seen <?= e(fmt_date($c['consultation_date'], 'M j, g:i A')) ?></span></p>
            <?php if ($c['pending_rx']): ?><p class="fd-meta"><span class="text-warn"><?= $plural((int) $c['pending_rx'], 'prescription', 'prescriptions') ?> not yet dispensed: medicines are billed once dispensed.</span></p><?php endif; ?></div>
          <div class="fd-do"><form method="post" action="<?= e(url('billing.php')) ?>"><?= csrf_field() ?><input type="hidden" name="op" value="generate"><input type="hidden" name="consultation_id" value="<?= (int) $c['consultation_id'] ?>">
            <button class="btn btn-primary" type="submit">Generate bill</button></form></div>
        </li>
        <?php endforeach; ?>
      </ol><?php endif; ?>
    </section>
    <?php endif; ?>
    <section class="fd-upcoming" aria-labelledby="caOpen" id="caOpenSec" tabindex="-1">
      <h2 id="caOpen">Open balances <span class="fd-count"><?= count($open) ?></span></h2>
      <?php if (!$open): ?><p class="fd-empty">No open balances. Every bill is paid or void.</p><?php else: ?>
      <ol class="fd-timeline fd-money">
        <?php foreach ($open as $b): ?>
        <li class="fd-row">
          <p class="fd-time">#<?= (int) $b['bill_id'] ?><small><?= e(fmt_date($b['bill_date'], 'M j')) ?></small></p>
          <div class="fd-who"><span class="fd-name"><?= e($b['patient_name']) ?></span><p class="fd-meta"><span><?= e($b['patient_code']) ?></span><span>Charges <?= money($b['net_amount']) ?></span><span>Paid <?= money($b['amount_paid']) ?></span></p></div>
          <p class="fd-doc"><span class="fd-balance"><?= money($b['balance']) ?></span><small>balance due</small></p>
          <p class="fd-state"><?= badge($b['status']) ?></p>
          <div class="fd-do"><a class="btn<?= can('payments.record') ? ' btn-primary' : '' ?>" href="<?= e(url('billing.php?action=view&id=' . $b['bill_id'] . '#pay')) ?>"><?= can('payments.record') ? 'Take payment' : 'Open bill' ?></a></div>
        </li>
        <?php endforeach; ?>
      </ol><?php endif; ?>
    </section>
  </div>
  <aside class="fd-rail" aria-labelledby="caPaid" id="caPaidSec" tabindex="-1">
    <h2 id="caPaid">Collected today</h2>
    <p class="fd-big"><?= money($collected) ?></p>
    <ul><?php foreach ($byMethod as $m): ?><li class="fd-doc-item fd-line"><span><?= e($m['payment_method']) ?> (<?= (int) $m['n'] ?>)</span><strong><?= money($m['total']) ?></strong></li><?php endforeach; ?></ul>
    <?php if (!$byMethod): ?><p class="fd-empty">No payments yet today.</p><?php endif; ?>
    <p><a class="btn btn-sm" href="<?= e(url('payments.php?from=' . $today . '&to=' . $today)) ?>">Today's payments and receipts</a></p>
  </aside>
</div>
<?php endif;

// ======================================================================== administrator
if ($mode === 'admin'):
    $manageAccounts = can('users.manage');
    $viewAudit = can('audit.view');
    page_head('Administration dashboard', ['sub' => 'Accounts, access and security for ' . config('app_name') . '.', 'actions' =>
        ($manageAccounts ? '<a class="btn btn-primary" href="' . e(url('users.php?action=new')) . '">' . icon('plus') . 'Create account</a>' : '')
    ]);
    $ago = function (string $ts): string {
        $s = max(0, time() - strtotime($ts));
        if ($s < 60) { return 'just now'; }
        if ($s < 3600) { return intdiv($s, 60) . ' min ago'; }
        if ($s < 86400) { return intdiv($s, 3600) . ' h ago'; }
        $d = intdiv($s, 86400);
        return $d === 1 ? 'yesterday' : "$d days ago";
    };
    if ($manageAccounts) {
        $accessRoles = rows('SELECT r.role_id, r.role_name, COUNT(u.user_id) AS accounts,
            SUM(CASE WHEN u.is_active = 1 THEN 1 ELSE 0 END) AS active
            FROM roles r LEFT JOIN users u ON u.role_id = r.role_id AND u.user_id <> 1 GROUP BY r.role_id, r.role_name ORDER BY r.role_id');
        $active = array_sum(array_column($accessRoles, 'active'));
        $inactive = array_sum(array_column($accessRoles, 'accounts')) - $active;
        $maxRoleAccounts = max(1, ...array_column($accessRoles, 'accounts'));
        $locked = rows('SELECT username, locked_until FROM users WHERE user_id <> 1 AND locked_until > NOW() ORDER BY locked_until');
        $noMfa = rows("SELECT u.username, r.role_name FROM users u JOIN roles r ON r.role_id = u.role_id
            JOIN role_permissions rp ON rp.role_id = u.role_id JOIN permissions p ON p.permission_id = rp.permission_id
            WHERE u.user_id <> 1 AND p.perm_key IN ('users.manage', 'auth.mfa') AND u.mfa_enabled = 0 AND u.is_active = 1 GROUP BY u.user_id, u.username, r.role_name ORDER BY u.username");
    }
    if ($viewAudit) {
        $eventLabels = [
            'LOGIN_FAILED' => 'Failed sign-in', 'ACCOUNT_LOCKED' => 'Account locked', 'LOGIN_LOCKED' => 'Blocked sign-in',
            'MFA_FAILED' => 'Failed two-factor check', 'MFA_RESET' => 'Two-factor reset',
            'PASSWORD_RESET' => 'Password reset', 'ROLE_CHANGE' => 'Role changed',
            'PERMISSION_CHANGE' => 'Permissions changed', 'SESSION_HIJACK' => 'Session ended for security',
        ];
        $eventKeys = array_keys($eventLabels);
        $eventSlots = implode(',', array_fill(0, count($eventKeys), '?'));
        $recentEvents = rows("SELECT action, username, created_at FROM audit_logs WHERE action IN ($eventSlots)
            AND created_at >= CURDATE() - INTERVAL 6 DAY ORDER BY log_id DESC LIMIT 6", $eventKeys);
        $failed = (int) val("SELECT COUNT(*) FROM audit_logs WHERE action IN ('LOGIN_FAILED','MFA_FAILED')
            AND created_at >= NOW() - INTERVAL 1 DAY");
    }
    ?>
<?php if ($manageAccounts && $noMfa): ?>
<div class="admin-callout" role="status">
  <?= icon('alert') ?>
  <div><strong><?= e($plural(count($noMfa), 'account that requires', 'accounts that require')) ?> two-factor sign-in <?= count($noMfa) === 1 ? 'has' : 'have' ?> not set it up yet.</strong>
    <span>They will be asked to set it up at their next sign-in: <?= e(implode(', ', array_column($noMfa, 'username'))) ?>.</span></div>
  <a class="btn btn-sm" href="<?= e(url('users.php' . (count($noMfa) === 1 ? '?q=' . urlencode($noMfa[0]['username']) : ''))) ?>">Review accounts</a>
</div>
<?php endif; ?>
<?php if ($manageAccounts && $locked): ?>
<div class="admin-callout" role="status">
  <?= icon('alert') ?>
  <div><strong><?= e($plural(count($locked), 'account is', 'accounts are')) ?> locked after repeated wrong passwords.</strong>
    <span><?= e(implode(', ', array_column($locked, 'username'))) ?></span></div>
  <a class="btn btn-sm" href="<?= e(url('users.php?status=locked')) ?>">Review locked accounts</a>
</div>
<?php endif; ?>

<?php
    $stat = fn(string $label, int $value, string $href, string $ic, string $note, bool $warn = false) =>
        '<li><a class="admin-stat' . ($warn ? ' is-warn' : '') . '" href="' . e(url($href)) . '"><span class="st-top"><span class="st-ic">' . icon($ic) . '</span>' . e($label) . '</span>'
        . '<strong>' . $value . '</strong><small>' . e($note) . '</small></a></li>';
    $stats = '';
    if ($manageAccounts) {
        $stats .= $stat('Active accounts', $active, 'users.php?status=active', 'patients', 'of ' . ($active + $inactive) . ' accounts')
            . $stat('Inactive accounts', $inactive, 'users.php?status=inactive', 'usercog', $inactive ? 'Cannot sign in' : 'None deactivated')
            . $stat('Roles', count($accessRoles), 'roles.php', 'badge', 'With set permissions')
            . $stat('Locked accounts', count($locked), 'users.php?status=locked', 'clock', $locked ? 'Needs review' : 'None locked', (bool) $locked)
            . $stat('Missing two-factor', count($noMfa), 'users.php', 'shield', $noMfa ? 'Not set up yet' : 'All set up', (bool) $noMfa);
    }
    if ($viewAudit) {
        $stats .= $stat('Failed sign-ins', $failed, 'audit_logs.php?action=LOGIN_FAILED', 'alert', 'Last 24 hours', $failed > 0);
    }
    if ($stats !== ''): ?>
<ul class="admin-stats" aria-label="Account and security summary"><?= $stats ?></ul>
<?php endif; ?>

<div class="admin-grid">
  <?php if ($manageAccounts): ?>
  <section class="panel" aria-labelledby="adRoles">
    <div class="card-head"><h2 id="adRoles">Accounts by role</h2><a href="<?= e(url('roles.php')) ?>">Roles &amp; permissions</a></div>
    <table class="table table-stack admin-roles">
      <thead><tr><th scope="col">Role</th><th scope="col" class="num">Accounts</th><th scope="col" class="num">Active</th><th scope="col"><span class="sr-only">Accounts in this role</span></th></tr></thead>
      <tbody>
      <?php foreach ($accessRoles as $role): ?>
        <tr>
          <td data-label="Role"><a href="<?= e(url('roles.php?role=' . $role['role_id'])) ?>"><?= e($role['role_name']) ?></a></td>
          <td class="num" data-label="Accounts"><?= (int) $role['accounts'] ?></td>
          <td class="num" data-label="Active"><?= (int) $role['active'] ?></td>
          <td class="admin-row-link"><?php if ((int) $role['accounts'] > 0): ?><a href="<?= e(url('users.php?role_id=' . $role['role_id'])) ?>">View users</a><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </section>
  <?php endif; ?>

  <?php if ($viewAudit): ?>
  <section class="panel" aria-labelledby="adEvents">
    <div class="card-head"><div><h2 id="adEvents">Recent activity</h2><p class="meta">Security alerts and access changes, last 7 days</p></div><a href="<?= e(url('audit_logs.php')) ?>">View audit log</a></div>
    <?php if (!$recentEvents): ?>
    <p class="admin-quiet"><?= icon('check') ?> No security alerts or access changes.</p>
    <?php else: ?>
    <ul class="admin-feed">
      <?php foreach ($recentEvents as $event):
          $warn = in_array($event['action'], ['LOGIN_FAILED', 'ACCOUNT_LOCKED', 'LOGIN_LOCKED', 'MFA_FAILED', 'SESSION_HIJACK'], true);
          $ic = $warn ? 'alert' : ($event['action'] === 'MFA_RESET' ? 'shield' : 'usercog');
          // failed sign-ins record the name that was typed, which may not be a real account
          $who = $event['action'] === 'LOGIN_FAILED' ? 'Tried as ' . ($event['username'] ?: 'an empty name') : ($event['username'] ?: 'Unknown account'); ?>
      <li><a href="<?= e(url('audit_logs.php?' . http_build_query(['action' => $event['action'], 'username' => $event['username']]))) ?>">
        <span class="feed-ic <?= $warn ? 'sev-warn' : 'sev-info' ?>"><?= icon($ic) ?></span>
        <span class="feed-body"><strong><?= e($eventLabels[$event['action']]) ?></strong><small><?= e($who) ?></small></span>
        <time datetime="<?= e(date('c', strtotime($event['created_at']))) ?>" title="<?= e(fmt_date($event['created_at'], 'M j, Y g:i A')) ?>"><?= e($ago($event['created_at'])) ?></time>
      </a></li>
      <?php endforeach; ?>
    </ul>
    <?php endif; ?>
  </section>
  <?php endif; ?>
</div>
<?php if (can('reports.view')) {
    clinic_overview();
}
endif;

render_footer();
