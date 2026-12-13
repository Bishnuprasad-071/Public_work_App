<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/csrf.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    logoutUser(true);
    session_start();
    setFlash('info', 'You have been signed out safely.');
}

redirect('login.php');
