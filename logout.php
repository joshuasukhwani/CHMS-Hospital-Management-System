<?php
require __DIR__ . '/includes/bootstrap.php';

if (is_post() && !empty($_SESSION['uid'])) {
    verify_csrf();
    audit_log('LOGOUT', 'auth', $_SESSION['uid'], 'User logged out', (int) $_SESSION['uid'], $_SESSION['username'] ?? null);
    end_session();
    redirect('login.php?m=logout');
}
redirect('index.php');
