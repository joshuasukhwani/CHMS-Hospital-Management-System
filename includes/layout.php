<?php
/**
 * Page layout: shell with role-filtered navigation, flash messages, footer, and the shared interface pieces
 * (page header, patient identity band, empty states, filter chips) used by every screen.
 */

function nav_items(): array
{
    return [
        'Main' => [
            ['Dashboard', 'dashboard.php', ['dashboard.view'], 'home'],
            ['My health records', 'portal.php', ['portal.self'], 'heart'],
        ],
        'Clinic' => [
            ['Patients', 'patients.php', ['patients.view'], 'patients'],
            ['Appointments', 'appointments.php', ['appointments.view'], 'calendar'],
            ['Consultations', 'consultations.php', ['consultations.view'], 'stethoscope'],
            ['Prescriptions', 'prescriptions.php', ['prescriptions.view'], 'pill'],
            ['Laboratory', 'lab_requests.php', ['lab.view'], 'flask'],
        ],
        'Pharmacy & finance' => [
            ['Billing', 'billing.php', ['billing.view'], 'receipt'],
            ['Payments', 'payments.php', ['payments.record', 'billing.view'], 'wallet'],
            ['Medicine inventory', 'medicines.php', ['medicines.view'], 'box'],
        ],
        'Management' => [
            ['Doctors', 'doctors.php', ['doctors.view', 'doctors.manage'], 'badge'],
            ['Employees', 'employees.php', ['employees.manage'], 'briefcase'],
            ['Reports', 'reports.php', ['reports.view'], 'chart'],
        ],
        'Administration' => [
            ['Users', 'users.php', ['users.manage'], 'usercog'],
            ['Roles & permissions', 'roles.php', ['users.manage'], 'shield'],
            ['Audit logs', 'audit_logs.php', ['audit.view'], 'list'],
            ['System health', 'system_health.php', ['system.health'], 'pulse'],
        ],
    ];
}

function icon(string $name, string $class = 'i'): string
{
    return '<svg class="' . e($class) . '" aria-hidden="true" focusable="false"><use href="' . e(url('assets/img/icons.svg#' . $name)) . '"></use></svg>';
}

/**
 * $opts: 'sub' => subtitle text, 'actions' => trusted HTML for the header buttons, 'back' => [label, path],
 *        'head' => false to skip the visible page header (the page renders its own, e.g. a patient band).
 * Signed-in pages use the workspace layout: a light two-row header (brand, patient search, account; labelled navigation)
 * that becomes a Menu sheet on phones. Styles: assets/css/style.css (components) + assets/css/workspace.css (layout).
 */
function render_header(string $title, string $active = '', array $opts = []): void
{
    $u = current_user();
    $active = $active ?: basename($_SERVER['SCRIPT_NAME'] ?? '');
    $timeout = (int) config('session_timeout');
    ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<meta name="base-url" content="<?= e(base_url()) ?>">
<meta name="session-timeout" content="<?= $timeout ?>">
<title><?= e($title) ?> · <?= e(config('app_name')) ?></title>
<link rel="icon" href="<?= e(url('assets/img/favicon.svg')) ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= e(url('assets/css/style.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/css/workspace.css')) ?>">
</head>
<body class="ws">
<a class="skip-link" href="#main">Skip to main content</a>
<?php if ($u): ?>
<header class="ws-head">
  <div class="ws-bar">
    <a class="ws-brand" href="<?= e(url('index.php')) ?>">
      <svg class="brand-mark" aria-hidden="true" focusable="false"><use href="<?= e(url('assets/img/icons.svg#mark')) ?>"></use></svg>
      <span><strong><?= e(config('clinic_name')) ?></strong><small><?= e(config('app_name')) ?> · <?= e($u['role_name']) ?></small></span>
    </a>
    <?php if (can('patients.view')): ?>
    <form class="ws-search" method="get" action="<?= e(url('patients.php')) ?>" role="search">
      <label class="sr-only" for="quickSearch">Find a patient</label>
      <?= icon('search') ?><input type="search" id="quickSearch" name="q" placeholder="Find a patient by name, code or mobile" maxlength="100" autocomplete="off">
    </form>
    <?php endif; ?>
    <div class="ws-user">
      <span class="session-timer" id="sessionTimer"></span>
      <a href="<?= e(url('profile.php')) ?>" class="user-name"><?= e($u['full_name']) ?><small><?= e($u['role_name']) ?></small></a>
      <form method="post" action="<?= e(url('logout.php')) ?>"><?= csrf_field() ?><button class="btn btn-sm btn-ghost" type="submit"><?= icon('logout') ?><span>Sign out</span></button></form>
    </div>
    <button class="btn ws-menu" id="menuBtn" type="button" aria-controls="sidebar" aria-expanded="false"><?= icon('menu') ?><span>Menu</span></button>
  </div>
  <nav class="ws-nav" id="sidebar" aria-label="Main navigation">
    <div class="ws-nav-head"><strong>Go to</strong><button class="btn btn-icon" id="navClose" type="button" aria-label="Close menu"><?= icon('close') ?></button></div>
    <?php foreach (nav_items() as $section => $items):
        $visible = array_filter($items, fn($i) => can_any($i[2]));
        if (!$visible) continue; ?>
    <div class="ws-group" role="group" aria-label="<?= e($section) ?>"><span class="ws-group-label" aria-hidden="true"><?= e($section) ?></span>
      <?php foreach ($visible as [$label, $href, , $ic]): ?><a class="nav-link" href="<?= e(url($href)) ?>"<?= $active === $href ? ' aria-current="page"' : '' ?>><?= icon($ic) ?><span><?= e($label) ?></span></a><?php endforeach; ?>
    </div>
    <?php endforeach; ?>
    <div class="ws-nav-user"><a href="<?= e(url('profile.php')) ?>" class="nav-link"><?= icon('usercog') ?><span><?= e($u['full_name']) ?>, my account</span></a>
      <form method="post" action="<?= e(url('logout.php')) ?>"><?= csrf_field() ?><button class="btn btn-block" type="submit"><?= icon('logout') ?><span>Sign out</span></button></form></div>
  </nav>
</header>
<div class="backdrop" id="navBackdrop"></div>
<main class="ws-main" id="main" tabindex="-1">
<?php else: ?>
<div class="auth-wrap"><main class="auth-inner" id="main" tabindex="-1">
<?php endif; ?>
    <?php $fl = take_flashes(); if ($fl): ?><div class="flash-region" role="status"><?php foreach ($fl as $f): ?>
      <div class="alert alert-<?= e($f['type']) ?>"><?= icon($f['type'] === 'success' ? 'check' : 'alert') ?><div><?= e($f['message']) ?></div></div>
    <?php endforeach; ?></div><?php endif;
    if ($u && ($opts['head'] ?? true)) {
        page_head($title, $opts);
    }
}

function page_head(string $title, array $opts = []): void
{ ?>
    <div class="page-head">
      <div>
        <?php if (!empty($opts['back'])): ?><a class="back-link" href="<?= e(url($opts['back'][1])) ?>"><?= icon('back') ?><?= e($opts['back'][0]) ?></a><?php endif; ?>
        <h1><?= e($title) ?></h1>
        <?php if (!empty($opts['sub'])): ?><p class="sub"><?= e($opts['sub']) ?></p><?php endif; ?>
      </div>
      <?php if (!empty($opts['actions'])): ?><div class="actions"><?= $opts['actions'] ?></div><?php endif; ?>
    </div>
<?php }

function render_footer(): void
{
    $u = current_user();
    if ($u): ?>
</main>
<footer class="ws-foot"><?= e(config('clinic_name')) ?>. Authorized personnel only; access to records is logged.</footer>
<dialog class="session" id="sessionDialog" aria-labelledby="sessionTitle">
  <h2 id="sessionTitle">Still there?</h2>
  <p>You will be signed out in <strong id="sessionLeft">1:00</strong> because of inactivity. Unsaved changes on this page will be lost.</p>
  <div class="form-actions"><button class="btn btn-primary" type="button" id="sessionStay">Stay signed in</button>
    <form method="post" action="<?= e(url('logout.php')) ?>"><?= csrf_field() ?><button class="btn" type="submit">Sign out now</button></form></div>
</dialog>
<?php else: ?>
</main></div>
<?php endif; ?>
<script src="<?= e(url('assets/js/app.js')) ?>"></script>
</body>
</html>
<?php
}

/** Empty state: what is missing and the next step. $action is trusted HTML (a link or button) or ''. */
function empty_state(string $title, string $text = '', string $action = ''): string
{
    return '<div class="empty"><strong>' . e($title) . '</strong>' . ($text !== '' ? '<p>' . e($text) . '</p>' : '') . $action . '</div>';
}

function empty_row(int $cols, string $title, string $text = '', string $action = ''): string
{
    return '<tr><td colspan="' . $cols . '" class="empty">' . empty_state($title, $text, $action) . '</td></tr>';
}

/**
 * Filter panel: open on wide screens (app.js), collapsed behind a labelled "Filters" control on phones.
 * $active: [param => label] as for filter_chips(); the summary repeats what is applied. Close with '</details>'.
 */
function filter_panel(array $active, string $none = 'none applied'): string
{
    $on = array_values(array_filter($active, fn($v) => $v !== null && $v !== ''));
    return '<details class="filter-panel" data-open-wide><summary><span>Filters</span><span class="filter-now">' . e($on ? implode(', ', $on) : $none) . '</span></summary>';
}

/** Active-filter chips; each removes one filter. $filters: [param => label shown] */
function filter_chips(array $filters, string $page): string
{
    $out = '';
    foreach ($filters as $param => $label) {
        if ($label === null || $label === '') continue;
        $out .= '<a class="chip" href="' . e(url($page . qs([$param => null, 'page' => null]))) . '" aria-label="Remove filter: ' . e($label) . '">' . e($label) . icon('close') . '</a>';
    }
    return $out ? '<div class="chips"><span>Filtered by</span>' . $out . '<a href="' . e(url($page)) . '">Clear all</a></div>' : '';
}

/**
 * Patient identity band, shown wherever staff act on one patient.
 * $p needs patient_id, patient_code, first_name, last_name, birth_date, sex. blood_type/allergies are shown only when
 * the caller includes them (callers pass them only to roles allowed the clinical fields, see patient_fields()).
 */
function patient_band(array $p, string $actions = '', string $visit = '', bool $link = false, string $tag = 'h1'): string
{
    $name = trim($p['last_name'] . ', ' . $p['first_name'] . ' ' . ($p['middle_name'] ?? ''));
    $nameHtml = $link && can('patients.view') ? '<a href="' . e(url('patients.php?action=view&id=' . $p['patient_id'])) . '">' . e($name) . '</a>' : e($name);
    $h = '<section class="band" aria-label="Patient">';
    $h .= '<div><' . $tag . ' class="band-name">' . $nameHtml . '</' . $tag . '><ul class="band-facts">'
        . '<li><strong>' . e($p['patient_code']) . '</strong></li>'
        . '<li>' . e($p['sex']) . ', <strong>' . e(age($p['birth_date'])) . '</strong> yrs</li>'
        . '<li>Born ' . e(fmt_date($p['birth_date'])) . '</li>'
        . (array_key_exists('blood_type', $p) ? '<li>Blood type <strong>' . e($p['blood_type']) . '</strong></li>' : '')
        . (!empty($p['is_archived']) ? '<li>' . badge('Archived') . '</li>' : '')
        . '</ul></div>';
    $h .= '<div class="band-actions">' . $actions . '</div>';
    if (array_key_exists('allergies', $p)) {
        $h .= $p['allergies'] !== null && trim((string) $p['allergies']) !== ''
            ? '<p class="allergy allergy-yes">' . icon('alert') . '<span><strong>Allergies:</strong> ' . e($p['allergies']) . '</span></p>'
            : '<p class="allergy allergy-none">No allergies recorded. Confirm with the patient.</p>';
    }
    if ($visit !== '') {
        $h .= '<div class="visit-line">' . $visit . '</div>';
    }
    return $h . '</section>';
}

/** Small helper for <select> options from rows */
function options(array $rows, string $valueKey, string $labelKey, $selected = null, string $placeholder = '— Select —'): string
{
    $html = $placeholder !== '' ? '<option value="">' . e($placeholder) . '</option>' : '';
    foreach ($rows as $r) {
        $html .= '<option value="' . e($r[$valueKey]) . '"' . selected($r[$valueKey], $selected) . '>' . e($r[$labelKey]) . '</option>';
    }
    return $html;
}

function enum_options(array $values, $selected = null, string $placeholder = ''): string
{
    $html = $placeholder !== '' ? '<option value="">' . e($placeholder) . '</option>' : '';
    foreach ($values as $v) {
        $html .= '<option value="' . e($v) . '"' . selected($v, $selected) . '>' . e($v) . '</option>';
    }
    return $html;
}
