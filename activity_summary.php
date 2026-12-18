<?php
/**
 * Activity summary: today's and the last 7 days' recorded activity, counted from the append-only audit log.
 * Counts only; no record details are shown (audit details can contain clinical text, see trg_consultation_update).
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
require_perm('audit.view');

$today = date('Y-m-d');
$start = date('Y-m-d', strtotime('-6 days'));
$failed = array_keys(array_filter(SIGNIN_EVENTS, fn($k) => $k !== 'success'));
$in = fn(array $a) => 'action IN (' . implode(',', array_fill(0, count($a), '?')) . ')';

// One row per day. Each audit row is one recorded event; the four groups below are defined so none is counted twice
// within itself (see SIGNIN_EVENTS). They are different views of the same log, so they are not meant to add up.
$byDay = [];
foreach (rows('SELECT DATE(created_at) AS d, COUNT(*) AS total, SUM(action = \'LOGIN\') AS ok, SUM(' . $in($failed) . ') AS bad,
                      SUM(action = \'ACCOUNT_LOCKED\') AS locks, SUM(' . $in(AUDIT_ACCOUNT_EVENTS) . ') AS acct, SUM(action IN (\'VIEW\', \'SEARCH\')) AS views
               FROM audit_logs WHERE created_at >= ? AND created_at < ? + INTERVAL 1 DAY GROUP BY DATE(created_at)',
               array_merge($failed, AUDIT_ACCOUNT_EVENTS, [$start, $today])) as $r) {
    $byDay[$r['d']] = array_map('intval', $r);
}
$days = [];
foreach (chart_days($start, $today) as $d) {
    $days[$d] = $byDay[$d] ?? ['total' => 0, 'ok' => 0, 'bad' => 0, 'locks' => 0, 'acct' => 0, 'views' => 0];
}
$t = $days[$today];
$areas = rows('SELECT module, COUNT(*) AS n FROM audit_logs WHERE created_at >= ? AND created_at < ? + INTERVAL 1 DAY GROUP BY module ORDER BY n DESC, module', [$today, $today]);
$recent = rows("SELECT log_id, user_id, username, action, module, created_at FROM audit_logs WHERE action NOT IN ('VIEW', 'SEARCH') ORDER BY log_id DESC LIMIT 10");
$names = array_column(rows('SELECT user_id, username FROM users'), 'username', 'user_id');
$area = fn(string $m) => $m === 'auth' ? 'Sign-in and security' : ucfirst(str_replace('_', ' ', $m));
audit_log('VIEW', 'audit_logs', null, 'Viewed activity summary');   // logged after counting, so this view is not in today's figures

$range = fn(string $from, string $to) => ['from' => $from, 'to' => $to];
$stat = fn(string $label, int $value, string $href, string $ic, string $note, bool $warn = false) =>
    '<li><a class="admin-stat' . ($warn ? ' is-warn' : '') . '" href="' . e(url($href)) . '"><span class="st-top"><span class="st-ic">' . icon($ic) . '</span>' . e($label) . '</span>'
    . '<strong>' . number_format($value) . '</strong><small>' . e($note) . '</small></a></li>';

render_header('Activity summary', '', ['sub' => 'Snapshot of the audit log taken at ' . date('g:i A') . ' on ' . fmt_date($today, 'l, M j, Y') . ', with the last 7 days. Reload for current figures.']);
?>
<ul class="admin-stats" aria-label="Today's activity">
  <?= $stat('Events recorded today', $t['total'], 'audit_logs.php?' . http_build_query($range($today, $today)), 'list', 'As of ' . date('g:i A') . '; ' . number_format($t['views']) . ' page views or searches') ?>
  <?= $stat('Successful sign-ins', $t['ok'], 'signin_history.php?' . http_build_query(['status' => 'success'] + $range($today, $today)), 'check', 'Today') ?>
  <?= $stat('Failed sign-in attempts', $t['bad'], 'signin_history.php?' . http_build_query(['status' => 'failed'] + $range($today, $today)), 'alert',
        $t['locks'] ? number_format($t['locks']) . ' locked an account' : 'No account locked', $t['bad'] > 0) ?>
  <?= $stat('Account changes', $t['acct'], 'audit_logs.php?' . http_build_query(['view' => 'accounts'] + $range($today, $today)), 'usercog', 'Accounts, roles, permissions, sign-in settings') ?>
</ul>

<div class="admin-grid">
  <section class="panel" aria-labelledby="actTrend">
    <div class="card-head"><div><h2 id="actTrend">Last 7 days</h2><p class="meta"><?= e(fmt_date($start, 'M j') . ' – ' . fmt_date($today, 'M j, Y')) ?></p></div><a href="<?= e(url('signin_history.php?' . http_build_query($range($start, $today)))) ?>">Sign-in history</a></div>
    <?= chart_section('How many sign-in attempts were there?', ['Period' => 'Last 7 days', 'Unit' => 'attempts per day'], function () use ($days) {
        $points = [];
        foreach ($days as $d => $v) {
            $points[] = ['label' => date('D j', strtotime($d)), 'state' => 'ok', 'href' => url('signin_history.php?from=' . $d . '&to=' . $d),
                'tip' => date('D, M j', strtotime($d)) . ': ' . $v['ok'] . ' successful, ' . $v['bad'] . ' failed',
                'segments' => [[$v['ok'], 'm-main', 'Successful'], [$v['bad'], 'm-warn', 'Failed']]];
        }
        $rows = [];
        foreach ($days as $d => $v) {
            $rows[] = [date('D, M j', strtotime($d)), number_format($v['total']), number_format($v['ok']), number_format($v['bad']), number_format($v['acct'])];
        }
        $sum = fn(string $k) => number_format(array_sum(array_column($days, $k)));
        return [
            'svg' => viz(fn($w) => svg_columns($points, 'Sign-in attempts per day', 'Stacked columns: successful sign-ins at the bottom, failed attempts on top.', false, 220, $w), 520),
            'legend' => legend([['key-main', 'Successful sign-ins'], ['key-warn', 'Failed or blocked attempts']]),
            'table' => data_table(['Day', 'Events', 'Sign-ins', 'Failed', 'Account changes'], $rows, [1, 2, 3, 4],
                ['Total', $sum('total'), $sum('ok'), $sum('bad'), $sum('acct')], 'Recorded activity per day'),
        ];
    }, '', true) ?>
  </section>

  <section class="panel" aria-labelledby="actAreas">
    <div class="card-head"><div><h2 id="actAreas">Today by area</h2><p class="meta">Events recorded per module</p></div><a href="<?= e(url('audit_logs.php?' . http_build_query($range($today, $today)))) ?>">Audit log</a></div>
    <?php if (!$areas): ?>
      <p class="admin-quiet"><?= icon('check') ?> No activity recorded today.</p>
    <?php else: ?>
      <?= data_table(['Area', 'Events'], array_map(fn($r) => [$area($r['module']), number_format((int) $r['n'])], $areas), [1], null, 'Events recorded today per area') ?>
    <?php endif; ?>
  </section>
</div>

<section class="panel" aria-labelledby="actRecent">
  <div class="card-head"><div><h2 id="actRecent">Recent system activity</h2><p class="meta">Latest 10 recorded events, page views and searches left out</p></div><a href="<?= e(url('audit_logs.php')) ?>">View audit log</a></div>
  <?php if (!$recent): ?>
    <p class="admin-quiet"><?= icon('check') ?> Nothing recorded yet.</p>
  <?php else: ?>
  <ul class="admin-feed">
    <?php foreach ($recent as $ev):
        $warn = in_array($ev['action'], AUDIT_SECURITY_EVENTS, true);
        $who = $ev['username'] ?? ($ev['user_id'] ? ($names[$ev['user_id']] ?? 'User #' . $ev['user_id']) : 'No user recorded');
        $d = substr($ev['created_at'], 0, 10);
        $q = ['from' => $d, 'to' => $d, 'action' => $ev['action']] + ($ev['username'] !== null ? ['username' => $ev['username']] : []); ?>
    <li><a href="<?= e(url('audit_logs.php?' . http_build_query($q) . '#event-' . (int) $ev['log_id'])) ?>">
      <span class="feed-ic <?= $warn ? 'sev-warn' : 'sev-info' ?>"><?= icon($warn ? 'alert' : (in_array($ev['action'], AUDIT_ACCOUNT_EVENTS, true) ? 'usercog' : 'list')) ?></span>
      <span class="feed-body"><strong><?= e(audit_event_name($ev['action'])) ?></strong><small><?= e($who) ?> · <?= e($area($ev['module'])) ?></small></span>
      <time datetime="<?= e(date('c', strtotime($ev['created_at']))) ?>"><?= e(fmt_date($ev['created_at'], 'M j, g:i A')) ?></time>
    </a></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
<p class="small muted">Definitions: one event is one row in the audit log. Successful sign-ins count completed sign-ins (after every required verification step).
  Failed attempts count each rejected password, authenticator or email code, including attempts on a locked account; they are not added to the successful count.
  Account changes are the events in the audit log's Account changes view. All figures are a snapshot taken when this page opened; opening it then records one
  page view, so the audit log shows one more event than the snapshot total right afterwards.</p>
<?php render_footer();
