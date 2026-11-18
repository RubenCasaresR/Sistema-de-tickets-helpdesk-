<?php
error_reporting(E_ALL);
if (getenv('APP_ENV') === 'development') {
    ini_set('display_errors', 1);
    ini_set('display_startup_errors', 1);
} else {
    ini_set('display_errors', 0);
    ini_set('display_startup_errors', 0);
    ini_set('log_errors', 1);
}
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/includes/intranet_sso.php';

// Puente SSO Fase 1: ?sso=token desde la intranet (pestaña nueva)
helpdeskTryIntranetSSO();

if (!isset($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
    header('Location: ' . url('login.php'));
    exit;
}

if ($_SESSION['rol'] === 'cliente') {
    header('Location: ' . url('mis_tickets.php'));
} else {
    header('Location: ' . url('panel_admin.php'));
}
exit;
