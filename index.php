<?php
require __DIR__ . '/includes/bootstrap.php';

if (empty($_SESSION['uid'])) {
    redirect('login.php');
}
$user = require_login();
redirect(can('portal.self') ? 'portal.php' : 'dashboard.php');
