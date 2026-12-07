<?php
/**
 * Role home screens, laid out as the day's work sheet (approved Front Desk design, M3 round 2):
 *   front desk / nurse / doctor - Waiting now (queue tickets in check-in order) and Upcoming (time rail) with the next
 *                                 permitted step; doctors see only their own patients
 *   pharmacist                  - prescriptions to dispense with a stock check; medicines to reorder
 *   cashier                     - visits ready to bill and open balances; today's collections
 *   clinic manager              - the clinic's queue (read-only) and open work; administrator - account security
 * Status buttons post to appointments.php (change_appointment_status), so every rule is enforced on the server.
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
if (can('portal.self')) {
    redirect('portal.php');
}
require_perm('dashboard.view');

$today = date('Y-m-d');
$date = valid_ymd(get('date')) ? get('date') : $today;
$isToday = $date === $today;
$doc = $user['doctor_id'] ? (int) $user['doctor_id'] : null;
$mode = match (true) {
    can('consultations.manage') && $doc !== null => 'doctor',
    can('appointments.manage') => can('consultations.vitals') ? 'nurse' : 'desk',
    can('prescriptions.dispense') => 'pharmacy',
    can('payments.record') => 'cashier',
    can('reports.view') => 'manager',
    default => 'admin',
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

render_header($mode === 'admin' ? 'Administration' : 'Home', 'dashboard.php', ['head' => false]);

// ======================================================================== queue: front desk, nurse, doctor, manager
if (in_array($mode, ['desk', 'nurse', 'doctor', 'manager'], true)):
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
    $who = ['desk' => 'Front desk', 'nurse' => 'Nurse station', 'doctor' => 'Your clinic', 'manager' => 'The clinic'][$mode];
    $summary = e($greet) . ' ' . e($who) . ($isToday ? ' today' : ' on this day') . ': <strong>' . e($plural(count($waiting), 'patient waiting', 'patients waiting')) . '</strong>, '
        . e($plural(count($upcoming), 'still to arrive', 'still to arrive')) . ', ' . e($plural($seen, 'seen', 'seen')) . '.';
    $actions = (can('patients.create') ? '<a class="btn btn-lg" href="' . e(url('patients.php?action=new')) . '">' . icon('plus') . 'Register patient</a>' : '')
        . ($manage ? '<a class="btn btn-lg btn-primary" href="' . e(url('appointments.php?new=1')) . '">' . icon('calendar') . 'Book appointment</a>' : '')
        . ($mode === 'manager' ? '<a class="btn btn-lg btn-primary" href="' . e(url('reports.php')) . '">' . icon('chart') . 'Open reports</a>' : '');
    hero($dayHeading, $summary, $actions);
    jump_bar([['fdWaitSec', $isToday ? 'Waiting now' : 'Checked in', count($waiting)], ['fdNextSec', 'Upcoming', count($upcoming)], ['fdDocsSec', $mode === 'doctor' ? 'Hours' : 'Doctors', null]]);
    ?>
<details class="filter-panel fd-filters" data-open-wide>
  <summary><span>Filters</span><span class="filter-now"><?= e($isToday ? 'Today' : fmt_date($date, 'M j')) ?>, <?= e($docF ? (array_column($doctorsAll, 'doctor_name', 'doctor_id')[$docF] ?? 'one clinician') : 'all clinicians') ?></span></summary>
  <form method="get" class="fd-filter-form" aria-label="Queue filters">
    <label>Day<input type="date" name="date" value="<?= e($date) ?>"></label>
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
<?php week_strip($mode === 'doctor' ? $doc : null, $today);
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
    hero($dayHeading, e($greet) . ' Pharmacy: <strong>' . e($plural(count($rx), 'prescription to dispense', 'prescriptions to dispense')) . '</strong>'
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
        <div class="fd-do"><a class="btn btn-primary" href="<?= e(url('prescriptions.php?action=view&id=' . $r['prescription_id'])) ?>">Review &amp; dispense</a></div>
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
    <p><a class="btn btn-sm" href="<?= e(url('medicines.php?low=1')) ?>">Receive stock</a></p>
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
    hero($dayHeading, e($greet) . ' Cashier: <strong>' . e(money($openTotal)) . ' open</strong> on ' . e($plural(count($open), 'bill', 'bills')) . ', '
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
    page_head('Administration', ['actions' =>
        ($manageAccounts ? '<a class="btn btn-primary" href="' . e(url('users.php?action=new')) . '">' . icon('plus') . 'Create account</a>' : '')
        . (can('system.health') ? '<a class="btn" href="' . e(url('system_health.php')) . '">' . icon('pulse') . 'System health</a>' : '')
    ]);
    if ($manageAccounts) {
        $accessRoles = rows('SELECT r.role_id, r.role_name, COUNT(u.user_id) AS accounts,
            SUM(CASE WHEN u.is_active = 1 THEN 1 ELSE 0 END) AS active
            FROM roles r LEFT JOIN users u ON u.role_id = r.role_id GROUP BY r.role_id, r.role_name ORDER BY r.role_id');
        $active = array_sum(array_column($accessRoles, 'active'));
        $inactive = array_sum(array_column($accessRoles, 'accounts')) - $active;
        $maxRoleAccounts = max(1, ...array_column($accessRoles, 'accounts'));
        $locked = rows('SELECT username, locked_until FROM users WHERE locked_until > NOW() ORDER BY locked_until');
        $noMfa = rows("SELECT u.username, r.role_name FROM users u JOIN roles r ON r.role_id = u.role_id
            JOIN role_permissions rp ON rp.role_id = u.role_id JOIN permissions p ON p.permission_id = rp.permission_id
            WHERE p.perm_key = 'users.manage' AND u.mfa_enabled = 0 AND u.is_active = 1 ORDER BY u.username");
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
            AND created_at >= CURDATE() - INTERVAL 6 DAY ORDER BY log_id DESC LIMIT 4", $eventKeys);
        $failed = (int) val("SELECT COUNT(*) FROM audit_logs WHERE action IN ('LOGIN_FAILED','MFA_FAILED')
            AND created_at >= NOW() - INTERVAL 1 DAY");
    }
    ?>
<div class="admin-grid">
  <?php if ($manageAccounts): ?>
  <section class="panel admin-access" aria-labelledby="adAccess">
    <header class="admin-access-head">
      <div>
        <h2 id="adAccess"><?= icon('shield') ?> Account access</h2>
        <div class="admin-access-count"><strong><?= $active ?></strong> active <?= $active === 1 ? 'account' : 'accounts' ?></div>
        <p><?= $inactive ?> inactive · <?= count($accessRoles) ?> roles</p>
      </div>
      <a class="btn" href="<?= e(url('users.php')) ?>">Manage accounts</a>
    </header>
    <div class="admin-role-body">
      <div class="admin-section-heading"><h3>Accounts by role</h3><a href="<?= e(url('roles.php')) ?>">Roles &amp; permissions</a></div>
      <ul class="admin-role-links">
        <?php foreach ($accessRoles as $role): ?>
        <li><a href="<?= e(url('roles.php?role=' . $role['role_id'])) ?>">
          <span><?= e($role['role_name']) ?></span><small><?= e($plural((int) $role['accounts'], 'account', 'accounts')) ?></small>
          <meter class="admin-role-bar" aria-hidden="true" min="0" max="<?= $maxRoleAccounts ?>" value="<?= (int) $role['accounts'] ?>"></meter>
        </a></li>
        <?php endforeach; ?>
      </ul>
    </div>
  </section>
  <?php endif; ?>

  <?php if ($manageAccounts || $viewAudit): ?>
  <div class="admin-review">
    <section class="panel admin-security" aria-labelledby="adSecurity">
      <h2 id="adSecurity">Security checks</h2>
      <ul class="admin-checks">
        <?php if ($manageAccounts): ?>
        <li><span>Locked accounts</span><strong<?= $locked ? ' class="admin-warn"' : '' ?>><?= count($locked) ?></strong></li>
        <li><span>Account managers missing two-factor sign-in</span><strong<?= $noMfa ? ' class="admin-warn"' : '' ?>><?= count($noMfa) ?></strong></li>
        <?php endif; ?>
        <?php if ($viewAudit): ?><li><span>Failed sign-ins in the last 24 hours</span><strong<?= $failed ? ' class="admin-warn"' : '' ?>><?= $failed ?></strong></li><?php endif; ?>
      </ul>
      <?php if ($manageAccounts && ($locked || $noMfa)): ?>
      <details class="admin-account-issues">
        <summary>Review affected accounts</summary>
        <ul>
          <?php foreach ($locked as $account): ?><li><a href="<?= e(url('users.php?q=' . urlencode($account['username']))) ?>"><?= e($account['username']) ?></a><span>Locked until <?= e(fmt_date($account['locked_until'], 'M j, g:i A')) ?></span></li><?php endforeach; ?>
          <?php foreach ($noMfa as $account): ?><li><a href="<?= e(url('users.php?q=' . urlencode($account['username']))) ?>"><?= e($account['username']) ?></a><span><?= e($account['role_name']) ?> · Two-factor sign-in pending</span></li><?php endforeach; ?>
        </ul>
      </details>
      <?php endif; ?>
    </section>
    <?php if ($viewAudit): ?>
    <section class="panel admin-events" aria-labelledby="adEvents">
      <div class="admin-section-heading"><div><h2 id="adEvents">Recent alerts and changes</h2><p>Last 7 days</p></div><a href="<?= e(url('audit_logs.php')) ?>">View audit log</a></div>
      <?php if (!$recentEvents): ?>
      <p class="admin-quiet"><?= icon('check') ?> No security alerts or access changes.</p>
      <?php else: ?>
      <ul class="admin-event-list">
        <?php foreach ($recentEvents as $event): ?>
        <li><a href="<?= e(url('audit_logs.php?' . http_build_query(['action' => $event['action'], 'username' => $event['username']]))) ?>">
          <strong><?= e($eventLabels[$event['action']]) ?></strong>
          <small><?= e($event['username'] ?: 'Unknown account') ?> · <?= e(fmt_date($event['created_at'], 'M j, g:i A')) ?></small>
        </a></li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
    </section>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</div>
<?php endif;

render_footer();
