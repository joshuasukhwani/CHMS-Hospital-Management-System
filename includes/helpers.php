<?php
/**
 * General helpers: output escaping, input, flash messages, validation, pagination.
 */

/** Escape output for HTML -> XSS protection. Use on EVERY dynamic value. */
function e($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirect(string $path): void
{
    header('Location: ' . (preg_match('#^https?://#', $path) ? $path : url($path)));
    exit;
}

function input(string $key, $default = '')
{
    $v = $_POST[$key] ?? $_GET[$key] ?? $default;
    return is_string($v) ? trim($v) : $v;
}

function post(string $key, $default = '')
{
    $v = $_POST[$key] ?? $default;
    return is_string($v) ? trim($v) : $v;
}

function get(string $key, $default = '')
{
    $v = $_GET[$key] ?? $default;
    return is_string($v) ? trim($v) : $v;
}

function int_param(string $key): int
{
    $v = $_POST[$key] ?? $_GET[$key] ?? 0;
    return filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
}

function nullable(string $v): ?string
{
    return $v === '' ? null : $v;
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
}

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function take_flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

/** Keep submitted values to refill a form after a validation error */
function old(string $key, $fallback = '')
{
    return $_POST[$key] ?? $fallback;
}

function money($v): string
{
    return ((float) $v < 0 ? '−₱' : '₱') . number_format(abs((float) $v), 2);
}

function fmt_date(?string $d, string $format = 'M d, Y'): string
{
    return $d ? date($format, strtotime($d)) : '—';
}

function fmt_time(?string $t): string
{
    return $t ? date('g:i A', strtotime($t)) : '—';
}

function age(?string $birthDate): string
{
    if (!$birthDate) {
        return '—';
    }
    return (string) (new DateTime($birthDate))->diff(new DateTime())->y;
}

function badge(string $status): string
{
    $map = [
        'Scheduled' => 'blue', 'Checked-In' => 'amber', 'Completed' => 'green', 'Cancelled' => 'gray', 'No-Show' => 'red',
        'Pending' => 'amber', 'Dispensed' => 'green', 'Requested' => 'blue', 'In Progress' => 'amber',
        'Unpaid' => 'red', 'Partially Paid' => 'amber', 'Paid' => 'green', 'Void' => 'gray', 'Not dispensed' => 'amber', 'In stock' => 'green', 'Short' => 'red',
        'Active' => 'green', 'On Leave' => 'amber', 'Terminated' => 'red', 'Inactive' => 'gray', 'Locked' => 'red',
        'Urgent' => 'red', 'Routine' => 'gray', 'Archived' => 'gray',
    ];
    $c = $map[$status] ?? 'gray';
    return '<span class="badge badge-' . $c . '">' . e($status) . '</span>';
}

function selected($a, $b): string
{
    return (string) $a === (string) $b ? ' selected' : '';
}

function checked(bool $c): string
{
    return $c ? ' checked' : '';
}

/** Build a query string keeping current filters */
function qs(array $overrides = []): string
{
    $params = array_merge($_GET, $overrides);
    $params = array_filter($params, fn($v) => $v !== '' && $v !== null);
    return $params ? '?' . http_build_query($params) : '';
}

/** Simple pagination. Returns [limit, offset, page, pages, total] */
function paginate(int $total, int $perPage = 15): array
{
    $pages = max(1, (int) ceil($total / $perPage));
    $page = min($pages, max(1, (int) ($_GET['page'] ?? 1)));
    return ['limit' => $perPage, 'offset' => ($page - 1) * $perPage, 'page' => $page, 'pages' => $pages, 'total' => $total];
}

function pager(array $p): string
{
    if ($p['pages'] <= 1) {
        return '<div class="pager"><span class="muted">' . $p['total'] . ($p['total'] === 1 ? ' record' : ' records') . '</span></div>';
    }
    $html = '<div class="pager"><span class="muted">' . $p['total'] . ($p['total'] === 1 ? ' record' : ' records') . '</span><div>';
    if ($p['page'] > 1) {
        $html .= '<a class="btn btn-sm" href="' . e(qs(['page' => $p['page'] - 1])) . '">‹ Prev</a>';
    }
    $html .= '<span class="pager-num">Page ' . $p['page'] . ' of ' . $p['pages'] . '</span>';
    if ($p['page'] < $p['pages']) {
        $html .= '<a class="btn btn-sm" href="' . e(qs(['page' => $p['page'] + 1])) . '">Next ›</a>';
    }
    return $html . '</div></div>';
}

function csv_download(string $filename, array $header, array $data): void
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $filename) . '"');
    $out = fopen('php://output', 'w');
    fputcsv($out, $header);
    foreach ($data as $r) {
        // prevent CSV/formula injection when opened in Excel
        $r = array_map(fn($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v, array_values($r));
        fputcsv($out, $r);
    }
    fclose($out);
    exit;
}

/**
 * Server-side validation.
 *   $v = new Validator($_POST);
 *   $v->required('first_name', 'First name')->max('first_name', 60);
 *   if ($v->fails()) { ... $v->errors ... }
 */
class Validator
{
    public array $errors = [];
    private array $data;
    private array $labels = [];

    public function __construct(array $data)
    {
        $this->data = $data;
    }

    private function v(string $f): string
    {
        $x = $this->data[$f] ?? '';
        return is_string($x) ? trim($x) : '';
    }

    private function label(string $f): string
    {
        return $this->labels[$f] ?? ucwords(str_replace('_', ' ', $f));
    }

    private function add(string $f, string $msg): void
    {
        if (!isset($this->errors[$f])) {
            $this->errors[$f] = $msg;
        }
    }

    public function required(string $f, ?string $label = null): self
    {
        if ($label) {
            $this->labels[$f] = $label;
        }
        if ($this->v($f) === '') {
            $this->add($f, $this->label($f) . ' is required.');
        }
        return $this;
    }

    public function max(string $f, int $n): self
    {
        if (mb_strlen($this->v($f)) > $n) {
            $this->add($f, $this->label($f) . " must be at most $n characters.");
        }
        return $this;
    }

    public function email(string $f): self
    {
        if ($this->v($f) !== '' && !filter_var($this->v($f), FILTER_VALIDATE_EMAIL)) {
            $this->add($f, $this->label($f) . ' must be a valid email address.');
        }
        return $this;
    }

    public function phone(string $f): self
    {
        if ($this->v($f) !== '' && !preg_match('/^(\+63|0)9\d{9}$/', $this->v($f))) {
            $this->add($f, $this->label($f) . ' must be a PH mobile number (09XXXXXXXXX).');
        }
        return $this;
    }

    public function date(string $f, bool $notFuture = false): self
    {
        $d = $this->v($f);
        if ($d === '') {
            return $this;
        }
        $dt = DateTime::createFromFormat('Y-m-d', $d);
        if (!$dt || $dt->format('Y-m-d') !== $d) {
            $this->add($f, $this->label($f) . ' must be a valid date.');
        } elseif ($notFuture && $d > date('Y-m-d')) {
            $this->add($f, $this->label($f) . ' cannot be in the future.');
        }
        return $this;
    }

    public function time(string $f): self
    {
        if ($this->v($f) !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $this->v($f))) {
            $this->add($f, $this->label($f) . ' must be a valid time.');
        }
        return $this;
    }

    public function in(string $f, array $allowed): self
    {
        if ($this->v($f) !== '' && !in_array($this->v($f), $allowed, true)) {
            $this->add($f, $this->label($f) . ' has an invalid value.');
        }
        return $this;
    }

    public function numeric(string $f, ?float $min = null, ?float $max = null): self
    {
        $x = $this->v($f);
        if ($x === '') {
            return $this;
        }
        if (!is_numeric($x)) {
            $this->add($f, $this->label($f) . ' must be a number.');
        } elseif ($min !== null && (float) $x < $min) {
            $this->add($f, $this->label($f) . " must be at least $min.");
        } elseif ($max !== null && (float) $x > $max) {
            $this->add($f, $this->label($f) . " must be at most $max.");
        }
        return $this;
    }

    public function integer(string $f, int $min = 0): self
    {
        $x = $this->v($f);
        if ($x !== '' && (filter_var($x, FILTER_VALIDATE_INT) === false || (int) $x < $min)) {
            $this->add($f, $this->label($f) . " must be a whole number of at least $min.");
        }
        return $this;
    }

    public function regex(string $f, string $pattern, string $message): self
    {
        if ($this->v($f) !== '' && !preg_match($pattern, $this->v($f))) {
            $this->add($f, $message);
        }
        return $this;
    }

    public function fails(): bool
    {
        return !empty($this->errors);
    }

    public function first(): string
    {
        return (string) reset($this->errors);
    }
}


// Only fixed column expressions from the page can enter ORDER BY.
function list_sort(array $fields, string $tie, string $default = '', string $label = ''): array
{
    $choices = $default === '' ? [] : ['default' => [$label, $default]];
    foreach ($fields as $key => [$title, $column, $kind]) {
        $directions = match ($kind) {
            'schedule' => ['asc' => 'earliest first', 'desc' => 'latest first'],
            'date' => ['desc' => 'newest first', 'asc' => 'oldest first'],
            'number' => ['asc' => 'low to high', 'desc' => 'high to low'],
            'age' => ['asc' => 'youngest first', 'desc' => 'oldest first'],
            default => ['asc' => 'A–Z', 'desc' => 'Z–A'],
        };
        foreach ($directions as $dir => $description) {
            $order = implode(', ', array_map(fn($col) => $col . ' ' . strtoupper($dir), (array) $column));
            $choices[$key . '_' . $dir] = [$title . ' · ' . $description, $order];
        }
    }
    $key = get('sort');
    if (!is_string($key) || !isset($choices[$key])) $key = array_key_first($choices);
    $html = '<label class="list-select"><span class="sr-only">Sort by</span><select name="sort" data-list-sort>';
    foreach ($choices as $value => [$text]) {
        $html .= '<option value="' . e($value) . '"' . selected($value, $key) . '>Sort: ' . e($text) . '</option>';
    }
    return [$choices[$key][1] . ', ' . $tie, $html . '</select></label>'];
}

function appointment_sort(): array
{
    return list_sort([
        'date' => ['Date', ['appointment_date', 'appointment_time'], 'schedule'],
        'code' => ['Patient ID', 'patient_code', 'number'],
        'patient' => ['Patient', 'patient_name', 'text'],
        'doctor' => ['Doctor', 'doctor_name', 'text'],
        'status' => ['Status', 'CAST(status AS CHAR)', 'text'],
    ], 'appointment_id');
}

/** Render field error under an input */
function field_error(array $errors, string $f): string
{
    // id + aria wiring: app.js links the message to its input (aria-describedby, aria-invalid) and focuses the first one
    return isset($errors[$f]) ? '<div class="field-error" id="err-' . e(preg_replace('/[^a-z0-9_-]/i', '', $f)) . '">' . e($errors[$f]) . '</div>' : '';
}
