<?php
/**
 * Sign-in history: successful and failed sign-in attempts, read from the append-only audit log (no new data is stored).
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
require_perm('audit.view');

$statuses = ['' => 'All results', 'success' => 'Successful', 'failed' => 'Failed or blocked'];
$status = get('status');
$status = is_string($status) && isset($statuses[$status]) ? $status : '';
$search = get('q');
$search = is_string($search) ? mb_substr(trim($search), 0, 60) : '';
$from = get('from');
$to = get('to');
$from = valid_ymd($from) ? $from : date('Y-m-d', strtotime('-7 days'));
$to = valid_ymd($to) ? $to : date('Y-m-d');
if ($from > $to) {
    [$from, $to] = [$to, $from];
}

$all = array_keys(SIGNIN_EVENTS);
$base = ['created_at >= ?', 'created_at < ? + INTERVAL 1 DAY'];
$params = [$from, $to];
if ($search !== '') {
    $base[] = '(username LIKE ? OR ip_address = ?)';
    array_push($params, '%' . $search . '%', $search);
}
$in = fn(array $a) => 'action IN (' . implode(',', array_fill(0, count($a), '?')) . ')';

// Totals for the period and search, before the result filter (each row is one attempt; see SIGNIN_EVENTS)
$tot = row('SELECT COUNT(*) AS n, COALESCE(SUM(action = \'LOGIN\'), 0) AS ok FROM audit_logs WHERE ' . implode(' AND ', $base) . ' AND ' . $in($all),
    array_merge($params, $all));
$okCount = (int) $tot['ok'];
$failCount = (int) $tot['n'] - $okCount;

$shown = match ($status) {
    'success' => ['LOGIN'],
    'failed' => array_values(array_diff($all, ['LOGIN'])),
    default => $all,
};
$where = implode(' AND ', $base) . ' AND ' . $in($shown);
$params = array_merge($params, $shown);
$pg = paginate((int) val("SELECT COUNT(*) FROM audit_logs WHERE $where", $params), 30);
$list = rows("SELECT log_id, user_id, username, action, details, ip_address, created_at FROM audit_logs WHERE $where
              ORDER BY log_id DESC LIMIT {$pg['limit']} OFFSET {$pg['offset']}", $params);
audit_log('VIEW', 'audit_logs', null, "Viewed sign-in history $from to $to, page {$pg['page']}");

render_header('Sign-in history', '', ['sub' => 'Successful and failed sign-in attempts recorded in the audit log.']);
?>
<section class="panel list-panel signin-history" aria-label="Sign-in attempts">
  <form method="get" class="list-bar" role="search" aria-label="Filter sign-in history">
    <label class="field-search"><span class="sr-only">Search by account or IP address</span><?= icon('search') ?><input type="search" name="q" value="<?= e($search) ?>" maxlength="60" placeholder="Account or IP address"></label>
    <label class="list-select"><span class="sr-only">Result</span><select name="status">
      <?php foreach ($statuses as $key => $label): ?><option value="<?= e($key) ?>"<?= selected($key, $status) ?>>Result: <?= e($label) ?></option><?php endforeach; ?>
    </select></label>
    <label class="list-date"><span>From</span><input type="date" name="from" value="<?= e($from) ?>" max="<?= date('Y-m-d') ?>"></label>
    <label class="list-date"><span>To</span><input type="date" name="to" value="<?= e($to) ?>" max="<?= date('Y-m-d') ?>"></label>
    <button class="btn" type="submit">Apply</button>
    <?php if ($search !== '' || $status !== '' || isset($_GET['from']) || isset($_GET['to'])): ?><a class="list-clear" href="<?= e(url('signin_history.php')) ?>">Clear</a><?php endif; ?>
  </form>
  <p class="list-note" role="status"><?= e(fmt_date($from)) ?> – <?= e(fmt_date($to)) ?>:
    <strong><?= number_format($okCount) ?></strong> successful, <strong><?= number_format($failCount) ?></strong> failed or blocked</p>
  <div class="table-wrap"><table class="table table-stack"><thead><tr>
    <th scope="col">When</th><th scope="col">Account</th><th scope="col">Result</th><th scope="col">Reason</th><th scope="col">IP address</th>
  </tr></thead><tbody>
  <?php foreach ($list as $r):
      $kind = SIGNIN_EVENTS[$r['action']];
      [$label, $color] = match ($kind) { 'success' => ['Succeeded', 'green'], 'blocked' => ['Blocked', 'amber'], default => ['Failed', 'red'] }; ?>
    <tr>
      <td data-label="When"><time datetime="<?= e(str_replace(' ', 'T', $r['created_at'])) ?>"><?= e(fmt_date($r['created_at'], 'M j, Y g:i:s A')) ?></time></td>
      <td data-label="Account"><strong class="cell-strong"><?= e($r['username'] ?? '—') ?></strong><?php if ($r['user_id'] === null): ?> <span class="muted small">no such account</span><?php endif; ?></td>
      <td data-label="Result"><span class="badge badge-<?= $color ?>"><?= e($label) ?></span></td>
      <td data-label="Reason"><?= e(signin_reason($r)) ?></td>
      <td data-label="IP address"><?= e($r['ip_address'] ?: '—') ?></td>
    </tr>
  <?php endforeach; if (!$list) echo empty_row(5, 'No sign-in attempts match.', 'Try a wider date range or clear the filters.'); ?>
  </tbody></table></div>
  <div class="list-foot"><?= pager($pg) ?></div>
</section>
<p class="small muted">Each row is one attempt. A completed sign-in is recorded once, after every required verification step. <a href="<?= e(url('audit_logs.php?view=security')) ?>">Security alerts in the audit log</a></p>
<?php render_footer();
