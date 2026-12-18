<?php
/**
 * Clinic workflow rules shared by the pages and the JSON API (R05): one implementation for patient registration,
 * booking, rescheduling, visit status, and serialized bill changes. Each function either completes the whole change
 * or throws WorkflowError and changes nothing.
 */

class WorkflowError extends RuntimeException
{
    public int $status;
    public array $fields;

    public function __construct(string $message, int $status = 409, array $fields = [])
    {
        parent::__construct($message);
        $this->status = $status;
        $this->fields = $fields;
    }
}

const PATIENT_SEX = ['Male', 'Female'];
const PATIENT_CIVIL = ['Single', 'Married', 'Widowed', 'Separated'];
const PATIENT_BLOOD = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-', 'Unknown'];
const APPT_STATUSES = ['Scheduled', 'Checked-In', 'Completed', 'Cancelled', 'No-Show'];
const PORTAL_BOOK_DAYS = 60;
const DEPARTMENTS = ['Administration', 'Medical', 'Nursing', 'Front Office', 'Pharmacy', 'Finance', 'Laboratory', 'IT'];
// Personal names: letters (any script) with single spaces, hyphens, apostrophes and periods, e.g. "Dela Cruz", "O'Neil", "Ma. Theresa".
const PERSON_NAME_PATTERN = "/^\\p{L}[\\p{L}\\p{M}'’. -]*$/u";

/**
 * Run $fn inside one transaction; roll back on any exception.
 * READ COMMITTED: after waiting for a row lock, every later read sees what the other transaction committed
 * (under the default REPEATABLE READ an earlier plain read would pin an older snapshot and miss it).
 */
function in_tx(callable $fn)
{
    $pdo = db();
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');   // applies to the next transaction only
    $pdo->beginTransaction();
    try {
        $r = $fn();
        $pdo->commit();
        return $r;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

// ====================================================================== patients

/**
 * Which patient fields the current user may see (A-P02 minimum necessary):
 *   identity  code, name, birth date, sex         - anyone who schedules or treats (patients.view / appointments.manage)
 *   contact   phone, email, address, emergency    - patients.view
 *   clinical  blood type, allergies               - clinicians, pharmacy, and the front desk that records them
 *   sensitive unmasked PhilHealth number          - patients.sensitive (each reveal is logged)
 */
function patient_scope(): array
{
    return [
        'identity'  => can_any(['patients.view', 'appointments.manage']),
        'contact'   => can('patients.view'),
        'clinical'  => can_any(['consultations.view', 'patients.edit', 'prescriptions.dispense']),
        'sensitive' => can('patients.sensitive'),
    ];
}

/** Reduce a patients row to the fields the current user may see. */
function patient_fields(array $p): array
{
    $s = patient_scope();
    $keep = ['patient_id', 'patient_code', 'first_name', 'middle_name', 'last_name', 'birth_date', 'sex', 'is_archived'];
    if ($s['contact']) {
        array_push($keep, 'civil_status', 'contact_no', 'email', 'address', 'emergency_contact_name', 'emergency_contact_no', 'created_at');
    }
    if ($s['clinical']) {
        array_push($keep, 'blood_type', 'allergies');
    }
    return array_intersect_key($p, array_flip($keep));
}

/** Server-side registration rules, identical for patients.php and POST/PUT /api/patients. */
function patient_validator(array $d): Validator
{
    $v = new Validator($d);
    $v->required('first_name', 'First name')->max('first_name', 60)
      ->required('last_name', 'Last name')->max('last_name', 60)->max('middle_name', 60)
      ->required('birth_date', 'Birth date')->date('birth_date', true)
      ->required('sex', 'Sex')->in('sex', PATIENT_SEX)->in('civil_status', PATIENT_CIVIL)->in('blood_type', PATIENT_BLOOD)
      ->phone('contact_no')->email('email')->max('email', 120)->max('address', 255)->max('allergies', 255)
      ->max('emergency_contact_name', 120)->phone('emergency_contact_no')
      ->regex('philhealth_no', '/^\d{2}-?\d{9}-?\d$/', 'PhilHealth number must look like 12-345678901-2.');
    if (!isset($v->errors['birth_date']) && trim((string) ($d['birth_date'] ?? '')) !== '' && $d['birth_date'] < '1900-01-01') {
        $v->errors['birth_date'] = 'Birth date must be on or after 1900-01-01.';
    }
    return $v;
}

/**
 * Register ($id = 0) or update a patient. $d holds the submitted fields (strings). Returns the patient id.
 * Registration runs under a named lock so the duplicate check and the trigger's next patient code are computed
 * one registration at a time (two desks registering at once can no longer collide on a code or create a duplicate).
 * Throws WorkflowError(422) with field errors.
 */
function save_patient(array $d, int $id = 0, string $via = 'web'): int
{
    $d = array_map(fn($x) => is_string($x) ? trim($x) : (is_scalar($x) ? (string) $x : ''), $d);
    $v = patient_validator($d);
    if ($v->fails()) {
        throw new WorkflowError('Please correct the highlighted fields.', 422, $v->errors);
    }
    $got = (int) val("SELECT GET_LOCK('chms_patient_register', 10)");
    if ($got !== 1) {
        throw new WorkflowError('Another registration is in progress. Try again in a moment.', 409);
    }
    try {
        $dup = val('SELECT patient_id FROM patients WHERE first_name = ? AND last_name = ? AND birth_date = ? AND patient_id <> ?',
            [$d['first_name'], $d['last_name'], $d['birth_date'], $id]);
        if ($dup) {
            throw new WorkflowError('A patient with the same name and birth date is already registered.', 422,
                ['first_name' => 'A patient with the same name and birth date already exists (' . val('SELECT patient_code FROM patients WHERE patient_id = ?', [$dup]) . ').']);
        }
        $data = [
            $d['first_name'], nullable($d['middle_name'] ?? ''), $d['last_name'], $d['birth_date'], $d['sex'],
            ($d['civil_status'] ?? '') ?: 'Single', nullable($d['contact_no'] ?? ''), nullable($d['email'] ?? ''), nullable($d['address'] ?? ''),
            ($d['blood_type'] ?? '') ?: 'Unknown', nullable($d['allergies'] ?? ''), nullable($d['emergency_contact_name'] ?? ''), nullable($d['emergency_contact_no'] ?? ''),
        ];
        $cols = 'first_name=?, middle_name=?, last_name=?, birth_date=?, sex=?, civil_status=?, contact_no=?, email=?, address=?, blood_type=?, allergies=?, emergency_contact_name=?, emergency_contact_no=?';
        $phil = $d['philhealth_no'] ?? '';
        if ($id) {
            if (!val('SELECT 1 FROM patients WHERE patient_id = ?', [$id])) {
                throw new WorkflowError('Patient not found.', 404);
            }
            if ($phil !== '' || !empty($d['clear_philhealth'])) {
                $cols .= ', philhealth_no_enc=?';
                $data[] = $phil !== '' ? encrypt_value($phil) : null;
            }
            $data[] = $id;
            q("UPDATE patients SET $cols WHERE patient_id = ?", $data);
            audit_log('UPDATE', 'patients', $id, 'Patient demographics updated' . ($via === 'api' ? ' via API' : ''));
        } else {
            $data[] = encrypt_value($phil);
            $data[] = uid();
            q("INSERT INTO patients SET $cols, philhealth_no_enc=?, created_by=?", $data);
            $id = (int) db()->lastInsertId();
            audit_log('CREATE', 'patients', $id, 'Patient registered' . ($via === 'api' ? ' via API' : '') . ' as ' . val('SELECT patient_code FROM patients WHERE patient_id = ?', [$id]));
        }
        return $id;
    } finally {
        q("SELECT RELEASE_LOCK('chms_patient_register')");
    }
}

// ====================================================================== appointments

/** Free 30-minute slots of a doctor on a date (future times only). $except: an appointment that may keep its own slot. */
function doctor_slots(int $doctorId, string $date, int $except = 0): array
{
    $dow = (int) date('N', strtotime($date));
    $sched = row('SELECT start_time, end_time FROM doctor_schedules WHERE doctor_id = ? AND day_of_week = ?', [$doctorId, $dow]);
    if (!$sched) {
        return [];
    }
    $booked = array_column(rows("SELECT TIME_FORMAT(appointment_time, '%H:%i') t FROM appointments
                                 WHERE doctor_id = ? AND appointment_date = ? AND status NOT IN ('Cancelled') AND appointment_id <> ?", [$doctorId, $date, $except]), 't');
    $slots = [];
    for ($t = strtotime("$date {$sched['start_time']}"); $t < strtotime("$date {$sched['end_time']}"); $t += 1800) {
        $hm = date('H:i', $t);
        if (!in_array($hm, $booked, true) && $t > time()) {
            $slots[] = $hm;
        }
    }
    return $slots;
}

function valid_ymd($d): bool
{
    $dt = is_string($d) ? DateTime::createFromFormat('Y-m-d', $d) : false;
    return $dt && $dt->format('Y-m-d') === $d;
}

/**
 * Book one appointment. $ownPid set = a patient booking for themselves (portal).
 * The doctor row is locked first, so two clerks booking the same doctor are served one after the other and the second
 * sees the first's booking when it checks the slot.
 */
function book_appointment(array $b, ?int $ownPid = null): int
{
    if ($ownPid) {
        $b['patient_id'] = $ownPid;
    }
    $b = array_map(fn($x) => is_scalar($x) ? trim((string) $x) : '', $b);
    $v = new Validator($b);
    $v->required('patient_id', 'Patient')->integer('patient_id', 1)->required('doctor_id', 'Doctor')->integer('doctor_id', 1)
      ->required('appointment_date', 'Date')->date('appointment_date')->required('appointment_time', 'Time')->time('appointment_time')
      ->required('reason', 'Reason for visit')->max('reason', 255);
    if (!isset($v->errors['appointment_date']) && $b['appointment_date'] !== '') {
        if ($b['appointment_date'] < date('Y-m-d')) {
            $v->errors['appointment_date'] = 'Date cannot be in the past.';
        } elseif ($ownPid && $b['appointment_date'] > date('Y-m-d', strtotime('+' . PORTAL_BOOK_DAYS . ' days'))) {
            $v->errors['appointment_date'] = 'Online booking is open up to ' . PORTAL_BOOK_DAYS . ' days ahead. Call the clinic for later dates.';
        }
    }
    if ($v->fails()) {
        throw new WorkflowError('Please correct the highlighted fields.', 422, $v->errors);
    }
    $pid = (int) $b['patient_id'];
    $did = (int) $b['doctor_id'];
    $date = $b['appointment_date'];
    $time = substr($b['appointment_time'], 0, 5);
    if (!val('SELECT 1 FROM patients WHERE patient_id = ? AND is_archived = 0', [$pid])) {
        throw new WorkflowError('Patient not found or archived.', 422, ['patient_id' => 'Patient not found or archived.']);
    }
    $id = in_tx(function () use ($pid, $did, $date, $time, $b) {
        lock_doctor($did);
        if (!in_array($time, doctor_slots($did, $date), true)) {
            throw new WorkflowError('That time slot is no longer available. Pick another slot.', 409, ['appointment_time' => 'This slot is taken or outside clinic hours.']);
        }
        if (val("SELECT 1 FROM appointments WHERE patient_id = ? AND doctor_id = ? AND appointment_date = ? AND status NOT IN ('Cancelled','No-Show')", [$pid, $did, $date])) {
            throw new WorkflowError('This patient already has an appointment with this doctor on that date.', 409);
        }
        q('INSERT INTO appointments (patient_id, doctor_id, appointment_date, appointment_time, reason, created_by) VALUES (?,?,?,?,?,?)',
            [$pid, $did, $date, $time, $b['reason'], uid()]);
        return (int) db()->lastInsertId();
    });
    audit_log('CREATE', 'appointments', $id, "Booked $date $time with doctor #$did" . ($ownPid ? ' (patient portal)' : ''));
    return $id;
}

function lock_doctor(int $did): void
{
    if (!val("SELECT d.doctor_id FROM doctors d JOIN employees e ON e.employee_id = d.employee_id WHERE d.doctor_id = ? AND e.status = 'Active' FOR UPDATE", [$did])) {
        throw new WorkflowError('Doctor not available.', 422, ['doctor_id' => 'Doctor not available.']);
    }
}

/** Load and lock one appointment; patients may only reach their own. */
function lock_appointment(int $id, ?int $ownPid = null): array
{
    $a = row('SELECT a.*, c.consultation_id FROM appointments a LEFT JOIN consultations c ON c.appointment_id = a.appointment_id WHERE a.appointment_id = ? FOR UPDATE', [$id]);
    if (!$a || ($ownPid && (int) $a['patient_id'] !== $ownPid)) {
        throw new WorkflowError('Appointment not found.', 404);
    }
    return $a;
}

/** Move a scheduled appointment to another free slot of the same doctor (same locks and duplicate rule as booking). */
function reschedule_appointment(int $id, string $date, string $time): void
{
    if (!valid_ymd($date) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d/', $time)) {
        throw new WorkflowError('Provide a valid date and time.', 422, ['appointment_date' => 'Provide a valid date and time.']);
    }
    if ($date < date('Y-m-d')) {
        throw new WorkflowError('Date cannot be in the past.', 422, ['appointment_date' => 'Date cannot be in the past.']);
    }
    $time = substr($time, 0, 5);
    $peek = row('SELECT doctor_id FROM appointments WHERE appointment_id = ?', [$id]);   // outside the transaction (doctor never changes)
    if (!$peek) {
        throw new WorkflowError('Appointment not found.', 404);
    }
    $old = in_tx(function () use ($id, $date, $time, $peek) {
        lock_doctor((int) $peek['doctor_id']);          // same lock order as booking: doctor, then appointment
        $a = lock_appointment($id);
        if ($a['status'] !== 'Scheduled') {
            throw new WorkflowError("Only scheduled appointments can be rescheduled (this one is {$a['status']}).", 409);
        }
        if (!in_array($time, doctor_slots((int) $a['doctor_id'], $date, $id), true)) {
            throw new WorkflowError('That time slot is not available.', 409, ['appointment_time' => 'This slot is taken or outside clinic hours.']);
        }
        if (val("SELECT 1 FROM appointments WHERE patient_id = ? AND doctor_id = ? AND appointment_date = ? AND appointment_id <> ? AND status NOT IN ('Cancelled','No-Show')",
            [$a['patient_id'], $a['doctor_id'], $date, $id])) {
            throw new WorkflowError('This patient already has an appointment with this doctor on that date.', 409);
        }
        q('UPDATE appointments SET appointment_date = ?, appointment_time = ? WHERE appointment_id = ?', [$date, $time, $id]);
        return $a;
    });
    audit_log('RESCHEDULE', 'appointments', $id, "Moved from {$old['appointment_date']} " . substr($old['appointment_time'], 0, 5) . " to $date $time");
}

/**
 * Front-desk status changes. Completed is set only by the attending doctor's consultation; Cancelled and No-Show are
 * closed. Once vitals or a consultation exist, the visit can no longer be reset, cancelled or marked no-show.
 */
function change_appointment_status(int $id, string $to, ?int $ownPid = null): void
{
    $from = in_tx(function () use ($id, $to, $ownPid) {
        $a = lock_appointment($id, $ownPid);
        $today = date('Y-m-d');
        $allowed = ['Scheduled' => ['Checked-In', 'No-Show', 'Cancelled'], 'Checked-In' => ['Scheduled', 'Cancelled']];
        if (!in_array($to, $allowed[$a['status']] ?? [], true)) {
            throw new WorkflowError("Cannot change status from {$a['status']} to $to.", 409);
        }
        if ($a['consultation_id']) {
            throw new WorkflowError('Vitals or a consultation are already recorded for this visit, so its status can no longer be changed here.', 409);
        }
        if ($to === 'Checked-In' && $a['appointment_date'] !== $today) {
            throw new WorkflowError('Patients can be checked in only on the day of the appointment.', 409);
        }
        if ($to === 'No-Show' && $a['appointment_date'] > $today) {
            throw new WorkflowError('A future appointment cannot be marked as a no-show.', 409);
        }
        if ($ownPid && ($to !== 'Cancelled' || $a['status'] !== 'Scheduled' || $a['appointment_date'] < $today)) {
            throw new WorkflowError('Only upcoming scheduled appointments can be cancelled online.', 409);
        }
        q('UPDATE appointments SET status = ? WHERE appointment_id = ?', [$to, $id]);
        return $a['status'];
    });
    audit_log($to === 'Cancelled' ? 'CANCEL' : 'STATUS', 'appointments', $id, "Status $from → $to" . ($ownPid ? ' (by patient)' : ''));
}

/** Next step the current user can take on a queue row: [label, url, primary?] or null. Server-side rules decide again on submit. */
function next_visit_action(array $a, array $user): ?array
{
    $mine = $user['doctor_id'] && (int) $a['doctor_id'] === (int) $user['doctor_id'];
    if ($a['consultation_id'] && can('consultations.view')) {
        $open = $mine && $a['status'] !== 'Completed';     // the attending doctor goes straight to the form; everyone else to the record
        return [$open ? 'Continue consultation' : 'Open visit', 'consultations.php?action=' . ($open ? 'edit' : 'view') . '&id=' . $a['consultation_id'], $open];
    }
    if (can('consultations.view') && $a['status'] === 'Checked-In' && $a['appointment_date'] <= date('Y-m-d')) {
        if (can('consultations.manage') && $mine) {
            return ['Start consultation', 'consultations.php?action=new&appointment_id=' . $a['appointment_id'], true];
        }
        if (can('consultations.vitals') && !can('consultations.manage') && $a['status'] === 'Checked-In') {
            return ['Record vitals', 'consultations.php?action=new&appointment_id=' . $a['appointment_id'], true];
        }
    }
    return null;
}

// ====================================================================== inventory

/** Add (+) or remove (-) stock under a row lock. A missing medicine or a removal below zero changes nothing. Returns [before, after]. */
function adjust_stock(int $id, int $qty, string $reason, string $via = ''): array
{
    if ($qty === 0 || trim($reason) === '') {
        throw new WorkflowError('Enter a non-zero quantity and a reason.', 422);
    }
    [$cur, $name] = in_tx(function () use ($id, $qty) {
        $m = row('SELECT stock_qty, generic_name, strength FROM medicines WHERE medicine_id = ? FOR UPDATE', [$id]);
        if (!$m) {
            throw new WorkflowError('Medicine not found. Nothing was changed.', 404);
        }
        if ((int) $m['stock_qty'] + $qty < 0) {
            throw new WorkflowError('Cannot remove ' . abs($qty) . ' — only ' . (int) $m['stock_qty'] . ' in stock. Nothing was changed.', 409);
        }
        q('UPDATE medicines SET stock_qty = stock_qty + ? WHERE medicine_id = ?', [$qty, $id]);
        return [(int) $m['stock_qty'], $m['generic_name'] . ' ' . $m['strength']];
    });
    audit_log('STOCK_ADJUST', 'medicines', $id, trim("$via ") . sprintf('%s %+d (%d → %d). Reason: %s', $name, $qty, $cur, $cur + $qty, mb_substr($reason, 0, 150)));
    return [$cur, $cur + $qty];
}

// ====================================================================== billing

/**
 * Change a bill while holding its row lock - the same lock sp_record_payment takes - so an edit, a void and a
 * payment on one bill run one after another. $fn receives the current v_bill_summary row.
 */
function with_bill_lock(int $billId, callable $fn)
{
    return in_tx(function () use ($billId, $fn) {
        if (!val('SELECT bill_id FROM billing WHERE bill_id = ? FOR UPDATE', [$billId])) {
            throw new WorkflowError('Bill not found.', 404);
        }
        return $fn(row('SELECT * FROM v_bill_summary WHERE bill_id = ?', [$billId]));
    });
}

function bill_editable(array $b): bool
{
    return $b['status'] === 'Unpaid' && (float) $b['amount_paid'] == 0.0;
}
