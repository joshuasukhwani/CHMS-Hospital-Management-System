<?php
/**
 * Serves uploaded lab result files after checking authorization.
 * Files live in /uploads which is blocked from direct web access.
 */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();

$id = int_param('lab');
$lr = row('SELECT lr.result_file, c.patient_id, c.patient_code FROM lab_requests lr JOIN v_consultation_details c ON c.consultation_id = lr.consultation_id WHERE lr.lab_request_id = ?', [$id]);
if (!$lr || !$lr['result_file']) {
    http_response_code(404);
    exit('File not found.');
}
$allowed = can('lab.view') || (can('portal.self') && own_patient_id() === (int) $lr['patient_id']);
if (!$allowed) {
    deny('You are not allowed to download this file.');
}
$name = basename($lr['result_file']);
if (!preg_match('/^[a-f0-9]{32}\.(pdf|jpg|png)$/', $name)) {
    http_response_code(400);
    exit('Invalid file.');
}
$path = config('upload_dir') . '/' . $name;
if (!is_file($path)) {
    http_response_code(404);
    exit('File missing on server.');
}
audit_log('DOWNLOAD', 'lab_requests', $id, 'Downloaded result file of ' . $lr['patient_code']);
$types = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'png' => 'image/png'];
header('Content-Type: ' . $types[pathinfo($name, PATHINFO_EXTENSION)]);
header('Content-Disposition: attachment; filename="lab-result-' . $id . '.' . pathinfo($name, PATHINFO_EXTENSION) . '"');
header('Content-Length: ' . filesize($path));
readfile($path);
