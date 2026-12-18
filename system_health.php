<?php
/**
 * System Administration: server monitoring, disk space, backups, logs.
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
require_perm('system.health');
audit_log('VIEW', 'system', null, 'Viewed system health');

function human_bytes(float $b): string
{
    $u = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    while ($b >= 1024 && $i < 4) { $b /= 1024; $i++; }
    return round($b, 1) . ' ' . $u[$i];
}

function tail_file(string $path, int $lines = 15): array
{
    if (!is_readable($path)) {
        return [];
    }
    $data = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    return array_slice($data, -$lines);
}

$diskTotal = @disk_total_space(APP_ROOT);
$diskFree = @disk_free_space(APP_ROOT);
$diskUsedPct = $diskTotal && $diskFree !== false ? round(100 - $diskFree / $diskTotal * 100, 1) : null;
$diskWarningAt = 85;
$dbVersion = val('SELECT VERSION()');
$dbSize = val('SELECT SUM(data_length + index_length) FROM information_schema.tables WHERE table_schema = DATABASE()');
// Database overview: only metadata the application's own least-privilege account can read (no rows, no SQL input).
$tables = rows('SELECT table_name AS t, engine AS eng, table_rows AS r, data_length AS d, index_length AS i FROM information_schema.tables
                WHERE table_schema = DATABASE() AND table_type = \'BASE TABLE\' ORDER BY data_length + index_length DESC, table_name');
$views = array_column(rows('SELECT table_name AS v FROM information_schema.views WHERE table_schema = DATABASE() ORDER BY table_name'), 'v');
$procCount = (int) val("SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema = DATABASE() AND routine_type = 'PROCEDURE'");
$schema = row('SELECT default_character_set_name AS cs, default_collation_name AS coll FROM information_schema.schemata WHERE schema_name = DATABASE()') ?? [];
$engines = implode(', ', array_unique(array_filter(array_column($tables, 'eng'))));
$dataBytes = array_sum(array_column($tables, 'd'));
$indexBytes = array_sum(array_column($tables, 'i'));
$uptime = row("SHOW GLOBAL STATUS LIKE 'Uptime'");
$conns = row("SHOW GLOBAL STATUS LIKE 'Threads_connected'");
$uptimeSeconds = isset($uptime['Value']) ? (int) $uptime['Value'] : null;
$dbUptime = match (true) {
    $uptimeSeconds === null => '—',
    $uptimeSeconds < 60 => '< 1 min',
    $uptimeSeconds < 3600 => intdiv($uptimeSeconds, 60) . ' min',
    default => round($uptimeSeconds / 3600, 1) . ' h',
};

// Written by `setup.bat backup-full | backup-incremental | backup-verify` (Milestone 2): one line per recent run.
$backupDir = config('backup_dir');
$status = json_decode((string) @file_get_contents($backupDir . '/backup-status.json'), true) ?: [];
$backups = array_slice($status['recent'] ?? [], 0, 15);
$lastFull = isset($status['last_full']) ? strtotime($status['last_full']) : false;
$lastVerify = $status['last_verify_result'] ?? null;
$backupRecent = $lastFull !== false && time() - $lastFull < 8 * 86400;
$https = is_https();
$debug = (bool) config('debug');
$uploadProtectionFile = is_file(config('upload_dir') . '/.htaccess');

$checks = [
    ['Database connection', true, 'The app can read the database.'],
    ['HTTPS', $https, $https ? 'This request is encrypted in transit.' : 'This visit uses HTTP. Configure HTTPS for hosted use.'],
    ['Disk space', $diskUsedPct !== null && $diskUsedPct < $diskWarningAt, $diskUsedPct === null
        ? 'Disk usage could not be read.' : $diskUsedPct . '% used. Review capacity at ' . $diskWarningAt . '%.'],
    ['Full backup', $backupRecent, $lastFull === false ? 'No successful full backup recorded.'
        : ($backupRecent ? 'Successful full backup within the last 8 days.' : 'The last successful full backup is 8 or more days old.')],
    ['Debug mode', !$debug, $debug ? 'Debug output is on. Turn it off before hosted use.' : 'Debug output is off.'],
    ['Upload protection file', $uploadProtectionFile, $uploadProtectionFile ? 'The uploads .htaccess file is present.' : 'The uploads .htaccess file is missing. Restore it before use.'],
    ['PHP version', PHP_VERSION_ID >= 80000, 'PHP ' . PHP_VERSION . ' · minimum 8.0.'],
];
$needsReview = array_filter($checks, fn($check) => !$check[1]);
$passed = array_filter($checks, fn($check) => $check[1]);
$reviewCount = count($needsReview);
render_header('System health', '', [
    'sub' => 'Checked ' . date('M j, Y g:i A') . '.',
    'actions' => '<a class="btn" href="' . e(url('system_health.php')) . '">' . icon('pulse') . 'Refresh checks</a>',
]);
?>
<div class="health-layout">
  <section class="health-overview<?= $reviewCount ? ' is-warn' : '' ?>" aria-labelledby="health-overview-title">
    <span class="health-status-ic"><?= icon($reviewCount ? 'alert' : 'check') ?></span>
    <div>
      <p class="health-kicker"><?= icon('pulse') ?> Current checks</p>
      <h2 id="health-overview-title"><?= $reviewCount
          ? $reviewCount . ($reviewCount === 1 ? ' check needs review' : ' checks need review')
          : 'All checks passed' ?></h2>
      <p><?= count($passed) ?> of <?= count($checks) ?> checks passed.</p>
    </div>
    <a class="btn" href="<?= $reviewCount ? '#health-checks' : '#backups' ?>"><?= $reviewCount ? 'Review checks' : 'View backups' ?></a>
  </section>

  <section class="panel health-storage" aria-labelledby="health-storage-title">
    <div class="health-heading"><h2 id="health-storage-title"><?= icon('chart') ?> Storage and database</h2></div>
    <?php if ($diskUsedPct !== null): ?>
    <div class="health-capacity"><strong><?= e($diskUsedPct) ?>% disk used</strong><span><?= e(human_bytes($diskFree)) ?> free</span></div>
    <meter min="0" max="100" high="<?= $diskWarningAt ?>" optimum="0" value="<?= e($diskUsedPct) ?>" aria-label="Disk used"></meter>
    <?php else: ?><p class="health-capacity">Disk usage unavailable</p><?php endif; ?>
    <dl class="health-facts">
      <div><dt>Database size</dt><dd><?= $dbSize !== null && $dbSize !== false ? e(human_bytes((float) $dbSize)) : '—' ?></dd></div>
      <div><dt>DB uptime</dt><dd><?= e($dbUptime) ?></dd></div>
      <div><dt>Connections</dt><dd><?= e($conns['Value'] ?? '—') ?></dd></div>
    </dl>
  </section>

  <section class="panel health-checks" id="health-checks" aria-labelledby="health-checks-title">
    <div class="health-heading"><h2 id="health-checks-title"><?= icon('shield') ?> Health checks</h2></div>
    <ul class="health-check-list">
    <?php foreach (array_merge($needsReview, $passed) as [$name, $ok, $msg]): ?>
      <li>
        <div><strong><?= e($name) ?></strong><p><?= e($msg) ?></p></div>
        <span class="badge <?= $ok ? 'badge-green' : 'badge-amber' ?>"><?= $ok ? 'Passed' : 'Review' ?></span>
      </li>
    <?php endforeach; ?>
    </ul>
  </section>

  <section class="panel health-backups" id="backups" aria-labelledby="health-backups-title">
    <div class="health-heading"><h2 id="health-backups-title"><?= icon('box') ?> Backups</h2></div>
    <dl class="health-backup-facts">
      <div>
        <dt>Last successful full backup</dt>
        <dd><strong><?= $lastFull === false ? 'None recorded' : e(date('M j, Y g:i A', $lastFull)) ?></strong>
        <span class="badge <?= $backupRecent ? 'badge-green' : 'badge-amber' ?>"><?= $backupRecent ? 'Recent' : 'Review' ?></span></dd>
      </div>
      <div>
        <dt>Latest restore verification</dt>
        <dd><strong><?= $lastVerify ? e(fmt_date($lastVerify['at'] ?? null, 'M j, Y g:i A')) : 'None recorded' ?></strong>
        <?php if ($lastVerify): ?><span class="badge <?= !empty($lastVerify['ok']) ? 'badge-green' : 'badge-amber' ?>"><?= !empty($lastVerify['ok']) ? 'Passed' : 'Failed' ?></span><?php endif; ?></dd>
      </div>
    </dl>
    <?php if (!$backupRecent): ?>
      <div class="health-backup-next"><p>To create a full backup, run <code>setup.bat backup-full</code> from the release folder.</p></div>
    <?php endif; ?>
    <?php if ($backups): ?>
      <details class="health-detail">
        <summary><span>Recent backup activity</span><small><?= count($backups) ?> runs</small></summary>
        <ul class="health-backup-runs">
          <?php foreach ($backups as $backup): ?>
            <li>
              <div><strong><?= e(ucfirst($backup['type'] ?? 'Backup')) ?></strong>
              <span class="badge <?= !empty($backup['ok']) ? 'badge-green' : 'badge-amber' ?>"><?= !empty($backup['ok']) ? 'Succeeded' : 'Failed' ?></span></div>
              <p><?= e(fmt_date($backup['at'] ?? null, 'M j, Y g:i A')) ?><?php if (isset($backup['bytes'])): ?> · <?= e(human_bytes((float) $backup['bytes'])) ?><?php endif; ?></p>
              <?php if (!empty($backup['name'])): ?><code><?= e($backup['name']) ?></code><?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      </details>
    <?php endif; ?>
  </section>
</div>

<section class="panel health-database" id="database" aria-labelledby="health-database-title">
  <div class="health-heading"><h2 id="health-database-title"><?= icon('badge') ?> Database overview</h2></div>
  <dl class="health-facts health-db-facts">
    <div><dt>Engine and version</dt><dd><?= e($dbVersion) ?></dd></div>
    <div><dt>Storage engine</dt><dd><?= e($engines ?: '—') ?></dd></div>
    <div><dt>Character set</dt><dd><?= e($schema['cs'] ?? '—') ?></dd></div>
    <div><dt>Database collation</dt><dd><?= e($schema['coll'] ?? '—') ?></dd></div>
    <div><dt>Size (data + indexes)</dt><dd><?= e(human_bytes((float) $dataBytes)) ?> + <?= e(human_bytes((float) $indexBytes)) ?></dd></div>
    <div><dt>Tables</dt><dd><?= count($tables) ?></dd></div>
    <div><dt>Views</dt><dd><?= count($views) ?></dd></div>
    <div><dt>Stored procedures</dt><dd><?= $procCount ?></dd></div>
    <div><dt>Last full backup</dt><dd><a href="#backups"><?= $lastFull === false ? 'None recorded' : e(date('M j, Y g:i A', $lastFull)) ?></a></dd></div>
  </dl>
  <div class="table-wrap"><table class="table table-dense health-tables">
    <caption>Storage by table, largest first. Row counts are estimates from InnoDB statistics and can differ from the exact number of rows.</caption>
    <thead><tr><th scope="col">Table</th><th scope="col" class="num">Estimated rows</th><th scope="col" class="num">Data</th><th scope="col" class="num">Indexes</th><th scope="col" class="num">Total</th></tr></thead>
    <tbody><?php foreach ($tables as $tb): ?><tr><th scope="row"><?= e($tb['t']) ?></th><td class="num">≈ <?= number_format((int) $tb['r']) ?></td>
      <td class="num"><?= e(human_bytes((float) $tb['d'])) ?></td><td class="num"><?= e(human_bytes((float) $tb['i'])) ?></td><td class="num"><?= e(human_bytes((float) $tb['d'] + (float) $tb['i'])) ?></td></tr><?php endforeach; ?></tbody>
  </table></div>
  <p class="health-db-note">Views: <?= e(implode(', ', $views) ?: 'none') ?>.</p>
  <p class="health-db-note">Triggers and scheduled events are not visible to the application's database account, which has only the privileges the clinic pages need, so they are not listed here. They are described in the database documentation.</p>
</section>

<section class="panel health-diagnostics" aria-labelledby="health-diagnostics-title">
  <div class="health-heading"><h2 id="health-diagnostics-title"><?= icon('list') ?> Diagnostics</h2></div>
  <div class="health-diagnostics-list">
    <details class="health-detail health-diagnostic">
      <summary><span>Server and policy</span></summary>
      <dl class="health-server">
        <div><dt>Operating system</dt><dd><?= e(php_uname('s') . ' ' . php_uname('r')) ?></dd></div>
        <div><dt>Web server</dt><dd><?= e($_SERVER['SERVER_SOFTWARE'] ?? 'n/a') ?></dd></div>
        <div><dt>PHP</dt><dd><?= e(PHP_VERSION) ?> (<?= e(PHP_SAPI) ?>)</dd></div>
        <div><dt>Database</dt><dd><?= e($dbVersion) ?></dd></div>
        <div><dt>Database account</dt><dd><?= e(config('db.user')) ?> on <?= e(config('db.name')) ?></dd></div>
        <div><dt>Session timeout</dt><dd><?= (int) config('session_timeout') / 60 ?> minutes</dd></div>
        <div><dt>Password policy</dt><dd><?= (int) config('password.min_length') ?>+ characters, expires after <?= (int) config('password.expire_days') ?> days, history of <?= (int) config('password.history') ?>, lockout after <?= (int) config('password.max_attempts') ?> failed attempts</dd></div>
        <div><dt>Server time</dt><dd><?= date('M j, Y g:i:s A T') ?></dd></div>
      </dl>
    </details>
    <?php foreach (['app.log' => 'Application log', 'monitor.log' => 'Monitoring log (scripts/monitor)', 'backup.log' => 'Backup log', 'php_error.log' => 'PHP errors'] as $file => $label): ?>
      <details class="health-detail health-diagnostic">
        <summary><span><?= e($label) ?></span></summary>
        <?php $lines = tail_file(config('log_dir') . '/' . $file); ?>
        <?php if ($lines): ?><pre class="log" tabindex="0" aria-label="<?= e($label) ?>, latest entries"><?= e(implode("\n", $lines)) ?></pre>
        <?php else: ?><p class="health-log-empty">No recent entries to display.</p><?php endif; ?>
      </details>
    <?php endforeach; ?>
  </div>
</section>
<?php render_footer();
