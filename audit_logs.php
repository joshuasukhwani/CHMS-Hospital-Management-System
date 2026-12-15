<?php
/**
 * Module 13: Audit Logs (read-only; the table is append-only at database level)
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
require_perm('audit.view');

$security = ['LOGIN_FAILED', 'ACCOUNT_LOCKED', 'LOGIN_LOCKED', 'MFA_FAILED', 'ACCESS_DENIED', 'CSRF_BLOCKED', 'SESSION_HIJACK', 'UPLOAD_REJECTED', 'ACTIVATION_REFUSED', 'PASSWORD_CHANGE_FAILED'];
$accountChanges = ['ACCOUNT_CREATED', 'ACCOUNT_ACTIVATED', 'ACCOUNT_DEACTIVATED', 'ACCOUNT_UNLOCKED', 'ROLE_CHANGE', 'PERMISSION_CHANGE', 'PRIVILEGE_CHANGED', 'PASSWORD_RESET', 'PASSWORD_CHANGED', 'MFA_ENABLED', 'MFA_DISABLED', 'MFA_RESET'];
$eventViews = [
    'all' => ['All events', 'list', []],
    'security' => ['Security alerts', 'shield', $security],
    'accounts' => ['Account changes', 'usercog', $accountChanges],
];
$view = get('view', 'all');
$view = is_string($view) && isset($eventViews[$view]) ? $view : 'all';
$viewActions = $eventViews[$view][2];
$eventLabels = [
    'LOGIN' => 'Signed in', 'LOGOUT' => 'Signed out', 'LOGIN_FAILED' => 'Failed sign-in',
    'LOGIN_LOCKED' => 'Blocked sign-in', 'MFA_FAILED' => 'Failed two-factor check',
    'MFA_ENABLED' => 'Two-factor enabled', 'MFA_DISABLED' => 'Two-factor disabled',
    'MFA_RESET' => 'Two-factor reset', 'MFA_STEPUP' => 'Two-factor confirmation required',
    'ROLE_CHANGE' => 'Role changed', 'PERMISSION_CHANGE' => 'Permissions changed',
    'PRIVILEGE_CHANGED' => 'Access changed', 'SESSION_HIJACK' => 'Session ended for security',
    'SESSION_TIMEOUT' => 'Session expired', 'CSRF_BLOCKED' => 'Invalid request blocked',
    'CREATE' => 'Record created', 'UPDATE' => 'Record updated', 'SEARCH' => 'Search performed',
    'VIEW' => 'Viewed page or record', 'EXPORT' => 'Exported data', 'DOWNLOAD' => 'Downloaded file',
];
$eventName = static fn($action) => $eventLabels[$action] ?? ucfirst(strtolower(str_replace('_', ' ', $action)));
$moduleName = static fn($module) => $module === 'auth' ? 'Sign-in and security' : ucfirst(str_replace('_', ' ', $module));
$filterValue = static function (string $key): string {
    $value = get($key);
    return is_string($value) ? $value : '';
};
$from = $filterValue('from') ?: date('Y-m-d', strtotime('-7 days'));
$to = $filterValue('to') ?: date('Y-m-d');
$selected = [];
foreach (['username', 'module', 'action', 'q'] as $filter) {
    $selected[$filter] = $filterValue($filter);
}

$where = ['DATE(created_at) BETWEEN ? AND ?'];
$params = [$from, $to];
if ($viewActions) {
    $where[] = 'action IN (' . implode(', ', array_fill(0, count($viewActions), '?')) . ')';
    array_push($params, ...$viewActions);
}
foreach (['username', 'module', 'action'] as $f) {
    if ($selected[$f] !== '') { $where[] = "$f = ?"; $params[] = $selected[$f]; }
}
if ($selected['q'] !== '') {
    $where[] = '(details LIKE ? OR record_id = ? OR ip_address = ?)';
    array_push($params, '%' . $selected['q'] . '%', $selected['q'], $selected['q']);
}
$w = implode(' AND ', $where);

if (get('export') === 'csv') {
    audit_log('EXPORT', 'audit_logs', null, "Exported audit logs $from to $to");
    csv_download("audit_{$from}_{$to}.csv", ['ID', 'Time', 'User', 'Action', 'Module', 'Record', 'Details', 'IP', 'Source'],
        rows("SELECT log_id, created_at, username, action, module, record_id, details, ip_address, source FROM audit_logs WHERE $w ORDER BY log_id DESC", $params));
}

$pg = paginate((int) val("SELECT COUNT(*) FROM audit_logs WHERE $w", $params), 30);
$list = rows("SELECT * FROM audit_logs WHERE $w ORDER BY log_id DESC LIMIT {$pg['limit']} OFFSET {$pg['offset']}", $params);
// rows written by triggers/procedures carry only the user id; show that account's name
$names = array_column(rows('SELECT user_id, username FROM users'), 'username', 'user_id');
audit_log('VIEW', 'audit_logs', null, "Viewed audit log $from to $to, page {$pg['page']}");   // A-L04: reading the audit trail is itself logged
$modules = array_column(rows('SELECT DISTINCT module FROM audit_logs ORDER BY module'), 'module');
$actions = array_column(rows('SELECT DISTINCT action FROM audit_logs ORDER BY action'), 'action');
$users = array_column(rows('SELECT DISTINCT username FROM audit_logs WHERE username IS NOT NULL ORDER BY username'), 'username');
$filterActions = $viewActions ? array_intersect($actions, $viewActions) : $actions;
if ($selected['action'] !== '' && !in_array($selected['action'], $filterActions, true)) {
    $filterActions[] = $selected['action'];
}
$chips = [
    'username' => $selected['username'],
    'module' => $selected['module'] !== '' ? $moduleName($selected['module']) : '',
    'action' => $selected['action'] !== '' ? $eventName($selected['action']) : '',
    'q' => $selected['q'] !== '' ? '“' . $selected['q'] . '”' : '',
];
$total = (int) $pg['total'];
render_header('Audit logs', '', ['sub' => 'Review security events, account changes, and activity across the clinic.',
    'actions' => '<a class="btn" href="' . e(qs(['export' => 'csv', 'page' => null])) . '">' . icon('download') . 'Export CSV</a>']);
?>
<section class="panel audit-panel" aria-labelledby="audit-results">
  <div class="audit-overview list-bar">
    <div>
      <h2 id="audit-results"><?= number_format($total) ?> matching <?= $total === 1 ? 'event' : 'events' ?></h2>
      <p><?= icon('calendar') ?><span><?= e(fmt_date($from)) ?> – <?= e(fmt_date($to)) ?></span></p>
    </div>
    <nav class="audit-categories" aria-label="Event category">
      <?php foreach ($eventViews as $key => [$label, $icon]): ?>
        <a href="<?= e(url('audit_logs.php' . qs(['view' => $key === 'all' ? null : $key, 'action' => null, 'page' => null]))) ?>"<?= $key === $view ? ' aria-current="page"' : '' ?>><?= icon($icon) ?> <?= e($label) ?></a>
      <?php endforeach; ?>
    </nav>
  </div>
  <details class="audit-filters">
    <summary><?= icon('search') ?> <span>Filter by date, user, or event</span></summary>
    <form method="get" class="audit-filter-form" role="search" aria-label="Filter audit log">
      <?php if ($view !== 'all'): ?><input type="hidden" name="view" value="<?= e($view) ?>"><?php endif; ?>
      <label>From<input type="date" name="from" value="<?= e($from) ?>"></label>
      <label>To<input type="date" name="to" value="<?= e($to) ?>"></label>
      <label>User<select name="username"><?= enum_options($users, $selected['username'], 'All users') ?></select></label>
      <label>Module<select name="module"><option value="">All modules</option>
        <?php foreach ($modules as $module): ?><option value="<?= e($module) ?>"<?= selected($module, $selected['module']) ?>><?= e($moduleName($module)) ?></option><?php endforeach; ?>
      </select></label>
      <label>Event<select name="action"><option value="">All events</option>
        <?php foreach ($filterActions as $action): ?><option value="<?= e($action) ?>"<?= selected($action, $selected['action']) ?>><?= e($eventName($action)) ?></option><?php endforeach; ?>
      </select></label>
      <label class="audit-search">Details, record or IP<input type="search" name="q" value="<?= e($selected['q']) ?>"></label>
      <button class="btn btn-primary" type="submit">Apply filters</button>
    </form>
  </details>
  <?php if (array_filter($chips, static fn($value) => $value !== '')): ?>
    <div class="audit-chips"><?= filter_chips($chips, 'audit_logs.php') ?></div>
  <?php endif; ?>
  <?php if ($list): ?>
    <div class="audit-list-head" aria-hidden="true"><span>Event</span><span>Account</span><span>Time</span><span></span></div>
    <ol class="audit-events" aria-label="Matching audit events" role="list">
      <?php foreach ($list as $entry):
          $isSecurity = in_array($entry['action'], $security, true);
          $isAccountChange = in_array($entry['action'], $accountChanges, true);
          $actor = $entry['username'] ?? ($entry['user_id'] ? ($names[$entry['user_id']] ?? 'User #' . $entry['user_id']) : 'No user recorded');
          $title = $entry['action'] === 'VIEW'
              ? ($entry['record_id'] === null ? 'Opened page' : 'Opened record')
              : $eventName($entry['action']);
          ?>
        <li>
          <details class="audit-entry<?= $isSecurity ? ' is-security' : '' ?>" id="event-<?= (int) $entry['log_id'] ?>">
            <summary>
              <span class="audit-event">
                <span class="audit-event-icon"><?= icon($isSecurity ? 'alert' : ($isAccountChange ? 'usercog' : 'list')) ?></span>
                <span><strong><?= e($title) ?></strong><small><?= e($moduleName($entry['module'])) ?><?= $isSecurity ? ' · Security alert' : '' ?></small></span>
              </span>
              <span class="audit-actor"><?= e($actor) ?></span>
              <time datetime="<?= e(str_replace(' ', 'T', $entry['created_at'])) ?>"><?= e(fmt_date($entry['created_at'], 'M j, Y')) ?><small><?= e(fmt_date($entry['created_at'], 'g:i:s A')) ?></small></time>
              <span class="audit-entry-toggle"><span>Details</span></span>
            </summary>
            <div class="audit-entry-details">
              <?php if ($entry['details'] !== null && $entry['details'] !== ''): ?><p><?= e($entry['details']) ?></p><?php endif; ?>
              <dl>
                <div><dt>Event ID</dt><dd>#<?= (int) $entry['log_id'] ?></dd></div>
                <div><dt>Event code</dt><dd><code><?= e($entry['action']) ?></code></dd></div>
                <div><dt>Record</dt><dd><?= e($entry['record_id'] ?? '—') ?></dd></div>
                <div><dt>IP address</dt><dd><?= e($entry['ip_address'] ?: '—') ?></dd></div>
                <div><dt>Source</dt><dd><?= $entry['source'] === 'APP' ? 'Application' : 'Database' ?></dd></div>
              </dl>
            </div>
          </details>
        </li>
      <?php endforeach; ?>
    </ol>
  <?php else: ?>
    <?= empty_state('No matching events', 'Try a wider date range or change the filters.') ?>
  <?php endif; ?>
  <div class="audit-list-foot list-foot">
    <p><?= icon('shield') ?> Entries are read-only. Views and exports are recorded.</p>
    <?= pager($pg) ?>
  </div>
</section>
<?php render_footer();
