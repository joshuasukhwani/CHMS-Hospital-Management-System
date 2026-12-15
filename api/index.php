<?php
/**
 * CHMS REST API (JSON).
 *
 *   GET    /api/session                      seconds left in this session (does NOT extend it)
 *   GET    /api/me
 *   GET    /api/stats                        7 daily appointment totals; a doctor gets their own, others clinic-wide
 *   GET    /api/doctors
 *   GET    /api/doctors/{id}/slots?date=YYYY-MM-DD[&except=appointment_id]
 *   GET    /api/patients?search=...          GET /api/patients/{id}   (fields limited by role, see patient_scope())
 *   POST   /api/patients                     PUT /api/patients/{id}   (same rules as the registration form)
 *   GET    /api/appointments?date=|from=&to=&doctor_id=&status=&q=&all=1
 *   GET    /api/appointments/{id}
 *   POST   /api/appointments
 *   PUT    /api/appointments/{id}            {status} or {appointment_date, appointment_time}
 *   DELETE /api/appointments/{id}            (soft delete = cancel)
 *   GET    /api/medicines?search=&low=1      PUT /api/medicines/{id}  (stock adjustment)
 *
 * Auth: session cookie (same login as the web app). Non-GET requests need header X-CSRF-Token.
 * Authorization: RBAC permissions + ownership checks for patients. Workflow rules: includes/workflow.php.
 */
define('IS_API', true);
require dirname(__DIR__) . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
$method = $_SERVER['REQUEST_METHOD'];
$route = trim((string) ($_GET['route'] ?? ($_SERVER['PATH_INFO'] ?? '')), '/');
$parts = $route === '' ? [] : explode('/', $route);
$resource = $parts[0] ?? '';
$rid = isset($parts[1]) && ctype_digit($parts[1]) ? (int) $parts[1] : null;
$sub = $parts[2] ?? null;

// Session status for the browser's inactivity warning. Read-only: it does not count as activity.
if ($resource === 'session' && $method === 'GET') {
    if (empty($_SESSION['uid']) || ($_SESSION['fingerprint'] ?? '') !== session_fingerprint()) {
        json_out(['authenticated' => false, 'remaining' => 0], 401);
    }
    $left = (int) config('session_timeout') - (time() - (int) ($_SESSION['last_activity'] ?? 0));
    json_out(['authenticated' => $left > 0, 'remaining' => max(0, $left)], $left > 0 ? 200 : 401);
}

$user = require_login();
if ($method !== 'GET') {
    verify_csrf();
}

function body(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '[]', true);
    if (!is_array($data)) {
        json_out(['error' => 'Invalid JSON body'], 400);
    }
    return $data;
}

function need(string ...$perms): void
{
    if (!can_any($perms)) {
        audit_log('ACCESS_DENIED', 'api', null, 'API ' . $_SERVER['REQUEST_METHOD'] . ' ' . ($_GET['route'] ?? '') . ' requires ' . implode('|', $perms));
        json_out(['error' => 'Forbidden'], 403);
    }
}

function fail422(array $errors): void
{
    json_out(['error' => 'Validation failed', 'fields' => $errors], 422);
}

function appointment_out(int $id): ?array
{
    return row('SELECT * FROM v_appointment_details WHERE appointment_id = ?', [$id]);
}

/** Run a shared workflow step and turn its refusal into the matching JSON error. */
function attempt(callable $fn)
{
    try {
        return $fn();
    } catch (WorkflowError $e) {
        json_out(['error' => $e->getMessage()] + ($e->fields ? ['fields' => $e->fields] : []), $e->status);
    }
}

switch ($resource) {

    // ------------------------------------------------------------ me
    case 'me':
        json_out(['user_id' => $user['user_id'], 'username' => $user['username'], 'name' => $user['full_name'],
                  'role' => $user['role_name'], 'permissions' => $GLOBALS['PERMISSIONS']]);

    // ------------------------------------------------------------ stats
    case 'stats':
        need('appointments.view');
        // Same audience rule as the dashboard: a doctor sees only their own appointments.
        $doc = $user['doctor_id'] ? (int) $user['doctor_id'] : null;
        $from = date('Y-m-d', strtotime('-6 days'));
        $days = appt_daily($from, date('Y-m-d'), $doc);
        json_out(['scope' => $doc ? 'doctor:' . $doc : 'clinic', 'scope_label' => $doc ? 'My appointments' : 'All clinicians',
                  'from' => $from, 'to' => date('Y-m-d'), 'excludes' => 'Cancelled',
                  'appointments_last_7_days' => array_map(fn($d) => ['date' => $d['date'], 'label' => date('D', strtotime($d['date'])),
                      'total' => $d['total'], 'completed' => $d['completed'], 'other' => $d['other']], $days)]);

    // ------------------------------------------------------------ doctors
    case 'doctors':
        need('appointments.view', 'doctors.view', 'portal.self');
        if ($rid && $sub === 'slots') {
            need('appointments.view', 'portal.self');
            $date = (string) ($_GET['date'] ?? '');
            if (!valid_ymd($date) || $date < date('Y-m-d')) {
                json_out(['error' => 'date must be today or later (YYYY-MM-DD)'], 422);
            }
            json_out(['doctor_id' => $rid, 'date' => $date, 'slots' => doctor_slots($rid, $date, (int) ($_GET['except'] ?? 0))]);
        }
        json_out(['data' => rows("SELECT doctor_id, doctor_name, specialization, consultation_fee, room_no FROM v_doctors WHERE employee_status = 'Active' ORDER BY doctor_name")]);

    // ------------------------------------------------------------ patients
    case 'patients':
        if ($method === 'GET') {
            need('patients.view', 'appointments.manage');
            if ($rid) {
                $p = row('SELECT * FROM patients WHERE patient_id = ?', [$rid]);
                if (!$p) { json_out(['error' => 'Not found'], 404); }
                audit_log('VIEW', 'patients', $rid, 'Patient record read via API (' . implode(',', array_keys(array_filter(patient_scope()))) . ')');
                json_out(['data' => patient_fields($p)]);
            }
            $s = trim((string) ($_GET['search'] ?? ''));
            if (mb_strlen($s) < 2) {
                json_out(['data' => []]);
            }
            $list = call_proc('CALL sp_search_patients(?, 0)', [$s])[0] ?? [];
            audit_log('SEARCH', 'patients', null, 'API patient search: ' . mb_substr($s, 0, 60) . ' (' . count($list) . ' found)');
            json_out(['data' => array_map(fn($p) => ['patient_id' => $p['patient_id'], 'patient_code' => $p['patient_code'],
                'name' => $p['last_name'] . ', ' . $p['first_name'], 'age' => $p['age'], 'sex' => $p['sex']], array_slice($list, 0, 15))]);
        }
        if ($method === 'POST' || ($method === 'PUT' && $rid)) {
            $method === 'POST' ? need('patients.create') : need('patients.edit');
            $b = body();
            if ($method === 'PUT') {
                $cur = row('SELECT * FROM patients WHERE patient_id = ?', [$rid]);
                if (!$cur) { json_out(['error' => 'Not found'], 404); }
                unset($cur['philhealth_no_enc']);
                $b = array_merge($cur, $b);          // fields not sent keep their saved value
            }
            try {
                $id = save_patient($b, $method === 'PUT' ? $rid : 0, 'api');
            } catch (WorkflowError $e) {
                $e->status === 422 ? fail422($e->fields ?: ['_' => $e->getMessage()]) : json_out(['error' => $e->getMessage()], $e->status);
            }
            json_out(['data' => row('SELECT patient_id, patient_code FROM patients WHERE patient_id = ?', [$id]) + ['updated' => $method === 'PUT']], $method === 'POST' ? 201 : 200);
        }
        json_out(['error' => 'Method not allowed'], 405);

    // ------------------------------------------------------------ appointments
    case 'appointments':
        $ownPid = can('portal.self') ? own_patient_id() : null;
        if (!$ownPid) {
            need('appointments.view');
        }

        if ($method === 'GET') {
            if ($rid) {
                $a = appointment_out($rid);
                if (!$a || ($ownPid && (int) $a['patient_id'] !== $ownPid)) { json_out(['error' => 'Not found'], 404); }
                json_out(['data' => $a]);
            }
            $where = ['1=1'];
            $params = [];
            if ($ownPid) { $where[] = 'patient_id = ?'; $params[] = $ownPid; }
            if (empty($_GET['all'])) {
                $from = (string) ($_GET['from'] ?? $_GET['date'] ?? date('Y-m-d'));
                $to = (string) ($_GET['to'] ?? $_GET['date'] ?? $from);
                if (!valid_ymd($from) || !valid_ymd($to) || $from > $to) { fail422(['from' => 'Use a valid date range (YYYY-MM-DD, from ≤ to).']); }
                $where[] = 'appointment_date BETWEEN ? AND ?'; array_push($params, $from, $to);
            }
            if (!empty($_GET['doctor_id'])) { $where[] = 'doctor_id = ?'; $params[] = (int) $_GET['doctor_id']; }
            if (!empty($_GET['status'])) {
                $st = (string) $_GET['status'];
                if ($st === 'active') { $where[] = "status <> 'Cancelled'"; }
                elseif (in_array($st, APPT_STATUSES, true)) { $where[] = 'status = ?'; $params[] = $st; }
                else { fail422(['status' => 'Unknown status.']); }
            }
            if (!empty($_GET['patient_id'])) { $where[] = 'patient_id = ?'; $params[] = (int) $_GET['patient_id']; }
            if (!empty($_GET['q'])) { $where[] = '(patient_name LIKE ? OR patient_code LIKE ?)'; $params[] = '%' . $_GET['q'] . '%'; $params[] = '%' . $_GET['q'] . '%'; }
            $total = (int) val('SELECT COUNT(*) FROM v_appointment_details WHERE ' . implode(' AND ', $where), $params);
            $list = rows('SELECT * FROM v_appointment_details WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . appointment_sort()[0] . ' LIMIT 200', $params);
            json_out(['data' => $list, 'total' => $total, 'truncated' => $total > count($list)]);
        }

        if ($method === 'POST') {
            if (!$ownPid) { need('appointments.manage'); }
            $b = body();
            $id = attempt(fn() => book_appointment($b, $ownPid));
            json_out(['data' => appointment_out($id)], 201);
        }

        if (($method === 'PUT' || $method === 'DELETE') && $rid) {
            if ($method === 'DELETE') {
                if (!$ownPid) { need('appointments.manage'); }
                attempt(fn() => change_appointment_status($rid, 'Cancelled', $ownPid));
                json_out(['data' => appointment_out($rid)]);
            }
            need('appointments.manage');
            $b = body();
            if (isset($b['status'])) {
                attempt(fn() => change_appointment_status($rid, (string) $b['status']));
                json_out(['data' => appointment_out($rid)]);
            }
            if (isset($b['appointment_date'], $b['appointment_time'])) {
                attempt(fn() => reschedule_appointment($rid, (string) $b['appointment_date'], (string) $b['appointment_time']));
                json_out(['data' => appointment_out($rid)]);
            }
            fail422(['status' => 'Provide status, or appointment_date and appointment_time.']);
        }
        json_out(['error' => 'Method not allowed'], 405);

    // ------------------------------------------------------------ medicines
    case 'medicines':
        if ($method === 'GET') {
            need('medicines.view', 'prescriptions.create');
            $where = ['is_active = 1'];
            $params = [];
            if (!empty($_GET['low'])) { $where[] = 'stock_qty <= reorder_level'; }
            if (!empty($_GET['search'])) { $where[] = '(generic_name LIKE ? OR brand_name LIKE ?)'; $params[] = '%' . $_GET['search'] . '%'; $params[] = '%' . $_GET['search'] . '%'; }
            json_out(['data' => rows('SELECT medicine_id, generic_name, brand_name, dosage_form, strength, unit_price, stock_qty, reorder_level, expiry_date FROM medicines WHERE '
                . implode(' AND ', $where) . ' ORDER BY generic_name', $params)]);
        }
        if ($method === 'PUT' && $rid) {
            need('medicines.manage');
            $b = body();
            $adj = filter_var($b['adjust'] ?? null, FILTER_VALIDATE_INT);
            $reason = trim((string) ($b['reason'] ?? ''));
            if ($adj === false || $adj === 0 || $reason === '') { fail422(['adjust' => 'adjust (non-zero integer) and reason are required.']); }
            [$cur, $new] = attempt(fn() => adjust_stock($rid, $adj, $reason, 'API'));
            json_out(['data' => ['medicine_id' => $rid, 'stock_qty' => $new, 'previous' => $cur]]);
        }
        json_out(['error' => 'Method not allowed'], 405);

    default:
        json_out(['error' => 'Unknown endpoint', 'endpoints' => ['session', 'me', 'stats', 'doctors', 'patients', 'appointments', 'medicines']], 404);
}
