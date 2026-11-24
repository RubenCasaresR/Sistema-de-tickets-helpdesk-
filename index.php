<?php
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
