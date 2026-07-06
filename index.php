<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);
session_start();
require_once __DIR__ . '/conexion.php';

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
