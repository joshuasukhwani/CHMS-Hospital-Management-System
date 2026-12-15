<?php
/**
 * Module 7: Laboratory requests and results (with secure file upload).
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();
require_perm('lab.view');

$action = get('action', 'list');
$id = int_param('id');
const LAB_STATUS = ['Requested', 'In Progress', 'Completed', 'Cancelled'];

if (is_post()) {
    verify_csrf();
    $op = post('op');

    if ($op === 'request') {
        require_perm('lab.request');
        $cid = int_param('consultation_id');
        $c = row('SELECT c.*, a.status AS appt_status FROM v_consultation_details c JOIN appointments a ON a.appointment_id = c.appointment_id WHERE c.consultation_id = ?', [$cid]);
        if (!$c || (int) $c['doctor_id'] !== (int) $user['doctor_id']) {
            deny('Only the attending doctor can request tests for this consultation.');
        }
        if (in_array($c['appt_status'], ['Cancelled', 'No-Show'], true)) {
            flash('error', 'This visit is closed (' . $c['appt_status'] . '), so no tests can be requested.');
            redirect('consultations.php?action=view&id=' . $cid);
        }
        $tests = array_unique(array_filter(array_map('intval', (array) ($_POST['lab_test_id'] ?? []))));
        $priority = in_array(post('priority'), ['Routine', 'Urgent'], true) ? post('priority') : 'Routine';
        $added = 0;
        foreach ($tests as $t) {
            try {
                q('INSERT INTO lab_requests (consultation_id, lab_test_id, priority, clinical_notes, requested_by) VALUES (?,?,?,?,?)',
                    [$cid, $t, $priority, nullable(mb_substr(post('clinical_notes'), 0, 255)), uid()]);
                audit_log('CREATE', 'lab_requests', db()->lastInsertId(), "Lab test #$t requested for consultation #$cid");
                $added++;
            } catch (PDOException $e) {
                flash('warning', db_error_message($e));
            }
        }
        flash($added ? 'success' : 'warning', $added ? "$added test(s) requested. The laboratory sees them in its open list." : 'No tests were selected.');
        redirect('consultations.php?action=view&id=' . $cid);
    }

    if ($op === 'result' && $id) {
        require_perm('lab.result');
        $lr = row('SELECT * FROM lab_requests WHERE lab_request_id = ?', [$id]);
        if (!$lr || $lr['status'] === 'Cancelled') { deny('Request not found or cancelled.'); }
        $status = post('status');
        if (!in_array($status, LAB_STATUS, true)) {
            flash('error', 'Choose a valid status.');
            redirect('lab_requests.php?action=view&id=' . $id);
        }
        $result = mb_substr(post('result_text'), 0, 10000);
        if ($status === 'Completed' && $result === '' && empty($_FILES['result_file']['name']) && !$lr['result_file']) {
            flash('error', 'Enter the result or attach the result file before marking the test completed.');
            redirect('lab_requests.php?action=view&id=' . $id);
        }
        $file = $lr['result_file'];
        if (!empty($_FILES['result_file']['name'])) {
            try {
                $file = store_upload($_FILES['result_file']);
                audit_log('UPLOAD', 'lab_requests', $id, 'Result file uploaded');
            } catch (RuntimeException $e) {
                audit_log('UPLOAD_REJECTED', 'lab_requests', $id, $e->getMessage());
                flash('error', $e->getMessage() . ' Nothing was saved.');
                redirect('lab_requests.php?action=view&id=' . $id);
            }
        }
        q('UPDATE lab_requests SET status=?, result_text=?, result_file=?, completed_by=IF(?, ?, completed_by), completed_at=IF(?, NOW(), completed_at) WHERE lab_request_id=?',
            [$status, nullable($result), $file, (int) ($status === 'Completed'), uid(), (int) ($status === 'Completed'), $id]);
        audit_log('UPDATE', 'lab_requests', $id, "Status set to $status");
        flash('success', $status === 'Completed' ? 'Result saved. The doctor and the patient can now see it.' : 'Laboratory request updated.');
        redirect('lab_requests.php?action=view&id=' . $id);
    }
}

if ($action === 'view' && $id) {
    $lr = row('SELECT lr.*, t.test_name, t.price, c.patient_name, c.patient_code, c.doctor_name, c.patient_id, ur.username AS req_by, uc.username AS comp_by
               FROM lab_requests lr JOIN lab_tests t ON t.lab_test_id = lr.lab_test_id
               JOIN v_consultation_details c ON c.consultation_id = lr.consultation_id
               LEFT JOIN users ur ON ur.user_id = lr.requested_by LEFT JOIN users uc ON uc.user_id = lr.completed_by
               WHERE lr.lab_request_id = ?', [$id]);
    if (!$lr) { flash('error', 'Lab request not found.'); redirect('lab_requests.php'); }
    audit_log('VIEW', 'lab_requests', $id, 'Viewed lab request of ' . $lr['patient_code']);
    $pat = patient_fields(row('SELECT * FROM patients WHERE patient_id = ?', [$lr['patient_id']]));
    render_header('Lab request #' . $id, '', ['head' => false]);
    ?>
    <a class="back-link" href="<?= e(url('lab_requests.php')) ?>"><?= icon('back') ?>Laboratory</a>
    <?= patient_band($pat, can('consultations.view') ? '<a class="btn" href="' . e(url('consultations.php?action=view&id=' . $lr['consultation_id'])) . '">Open visit</a>' : '',
        '<strong>' . e($lr['test_name']) . '</strong> ' . badge($lr['status']) . ' ' . badge($lr['priority']) . ' requested by ' . e($lr['doctor_name']) . ', ' . e(fmt_date($lr['requested_at'], 'M j, Y g:i A')), true, 'h1') ?>
    <div class="layout-main-side">
      <section class="panel" aria-labelledby="resTitle">
        <h2 id="resTitle">Result</h2>
        <dl class="dl">
          <dt>Clinical notes</dt><dd><?= e($lr['clinical_notes'] ?: '—') ?></dd>
          <dt>Result</dt><dd class="pre"><?= e($lr['result_text'] ?: 'Not yet available') ?></dd>
          <dt>Attachment</dt><dd><?= $lr['result_file'] ? '<a href="' . e(url('download.php?lab=' . $id)) . '">' . icon('download') . ' Download result file</a> <span class="small muted">(logged)</span>' : '—' ?></dd>
          <dt>Completed</dt><dd><?= $lr['completed_at'] ? e(fmt_date($lr['completed_at'], 'M j, Y g:i A') . ' by ' . $lr['comp_by']) : '—' ?></dd>
        </dl>
      </section>
      <?php if (can('lab.result') && $lr['status'] !== 'Cancelled'): ?>
      <form method="post" enctype="multipart/form-data" class="panel js-validate" novalidate aria-labelledby="encTitle">
        <?= csrf_field() ?><input type="hidden" name="op" value="result">
        <h2 id="encTitle">Encode the result</h2>
        <label>Status<select name="status"><?= enum_options(LAB_STATUS, $lr['status']) ?></select></label>
        <label>Result<textarea name="result_text" rows="5" maxlength="10000"><?= e($lr['result_text']) ?></textarea></label>
        <label>Attach result file<input type="file" name="result_file" accept=".pdf,.jpg,.jpeg,.png" data-max="<?= (int) config('upload_max_size') ?>" aria-describedby="fileHint">
          <span class="hint" id="fileHint">PDF, JPG or PNG, up to <?= (int) (config('upload_max_size') / 1048576) ?> MB.</span></label>
        <div class="form-actions"><button class="btn btn-primary" type="submit">Save result</button></div>
      </form>
      <?php endif; ?>
    </div>
    <?php render_footer();
    exit;
}

$params = [];
$where = ['1=1'];
$status = get('status', can('lab.result') ? 'open' : '');
if ($status === 'open') { $where[] = "lr.status IN ('Requested','In Progress')"; }
elseif (in_array($status, LAB_STATUS, true)) { $where[] = 'lr.status = ?'; $params[] = $status; }
else { $status = ''; }
if (get('q') !== '') { $where[] = '(c.patient_name LIKE ? OR c.patient_code LIKE ? OR t.test_name LIKE ?)'; array_push($params, '%' . get('q') . '%', '%' . get('q') . '%', '%' . get('q') . '%'); }
$w = implode(' AND ', $where);
$base = "FROM lab_requests lr JOIN lab_tests t ON t.lab_test_id = lr.lab_test_id JOIN v_consultation_details c ON c.consultation_id = lr.consultation_id WHERE $w";
$pg = paginate((int) val("SELECT COUNT(*) $base", $params));
[$orderBy, $sortControl] = list_sort([
    'date' => ['Requested', 'lr.requested_at', 'date'],
    'code' => ['Patient ID', 'c.patient_code', 'number'],
    'patient' => ['Patient', 'c.patient_name', 'text'],
    'doctor' => ['Doctor', 'c.doctor_name', 'text'],
    'test' => ['Test', 't.test_name', 'text'],
    'status' => ['Status', 'CAST(lr.status AS CHAR)', 'text'],
], 'lr.lab_request_id', "lr.priority = 'Urgent' DESC, lr.requested_at DESC", 'Urgent first');
$list = rows("SELECT lr.*, t.test_name, c.patient_name, c.patient_code, c.doctor_name $base ORDER BY $orderBy LIMIT {$pg['limit']} OFFSET {$pg['offset']}", $params);
render_header('Laboratory', '', ['sub' => 'Urgent requests appear first by default.']);
?>
<?= filter_panel(['status' => $status === 'open' ? 'Open' : $status, 'q' => get('q') !== '' ? '“' . get('q') . '”' : '']) ?>
<form method="get" class="toolbar" role="search" aria-label="Filter laboratory requests">
  <div class="filters">
    <label>Status<select name="status"><option value="all"<?= selected($status, '') ?>>All statuses</option><option value="open"<?= selected($status, 'open') ?>>Open (requested or in progress)</option><?= enum_options(LAB_STATUS, $status) ?></select></label>
    <label>Patient or test<input type="search" name="q" value="<?= e(get('q')) ?>"></label><?= $sortControl ?>
    <button class="btn" type="submit">Apply</button>
  </div>
</form>
</details>
<?= filter_chips(['status' => $status === 'open' ? 'Open' : $status, 'q' => get('q') !== '' ? '“' . get('q') . '”' : ''], 'lab_requests.php') ?>
<section class="panel">
  <div class="table-wrap"><table class="table table-stack"><thead><tr><th scope="col">Patient ID</th><th scope="col">Requested</th><th scope="col">Patient</th><th scope="col">Test</th><th scope="col">Doctor</th><th scope="col">Priority</th><th scope="col">Status</th><th scope="col" class="text-right">Open</th></tr></thead><tbody>
  <?php foreach ($list as $l): ?>
    <tr><td data-label="Patient ID"><?= e($l['patient_code']) ?></td><td data-label="Requested" class="nowrap"><?= e(fmt_date($l['requested_at'], 'M d, g:i A')) ?></td><td data-label="Patient"><?= e($l['patient_name']) ?></td>
      <td data-label="Test"><?= e($l['test_name']) ?></td><td data-label="Doctor"><?= e($l['doctor_name']) ?></td><td data-label="Priority"><?= badge($l['priority']) ?></td><td data-label="Status"><?= badge($l['status']) ?></td>
      <td class="actions-cell"><a class="btn btn-sm<?= can('lab.result') && in_array($l['status'], ['Requested', 'In Progress'], true) ? ' btn-primary' : '' ?>" href="<?= e(url('lab_requests.php?action=view&id=' . $l['lab_request_id'])) ?>"><?= can('lab.result') && in_array($l['status'], ['Requested', 'In Progress'], true) ? 'Encode result' : 'Open' ?></a></td></tr>
  <?php endforeach; if (!$list) echo empty_row(8, $status === 'open' ? 'No open laboratory requests.' : 'No laboratory requests match.', 'Requests appear here when a doctor orders a test.'); ?>
  </tbody></table></div>
  <?= pager($pg) ?>
</section>
<?php render_footer();
