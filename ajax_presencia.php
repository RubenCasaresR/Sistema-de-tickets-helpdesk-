<?php
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/conexion.php';
requiereAutenticacion();

$pdo = obtenerConexion();
$usuario_id = (int) $_SESSION['usuario_id'];

// POST: actualizar ping de presencia
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');

    $csrf_token = $_POST['csrf_token'] ?? '';
    if (!validarTokenCSRF($csrf_token)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Token invalido.']);
        exit;
    }

    $ticket_id = (int) ($_POST['ticket_id'] ?? 0);
    if ($ticket_id <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'ID de ticket invalido.']);
        exit;
    }

    // Verificar acceso al ticket
    $tktStmt = $pdo->prepare('SELECT creador_id, asignado_id FROM tickets WHERE id = :id');
    $tktStmt->execute([':id' => $ticket_id]);
    $tkt = $tktStmt->fetch();
    if (!$tkt) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Ticket no encontrado.']);
        exit;
    }
    $rol = $_SESSION['rol'];
    $uid = (int) $_SESSION['usuario_id'];
    $tiene_acceso = $rol === 'admin' || $rol === 'soporte'
        || (int) $tkt['creador_id'] === $uid
        || (int) $tkt['asignado_id'] === $uid;
    if (!$tiene_acceso) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Acceso denegado.']);
        exit;
    }

    // Actualizar o insertar ping
    $pdo->prepare('REPLACE INTO ticket_presencia (ticket_id, usuario_id, ultimo_ping) VALUES (:ticket_id, :usuario_id, NOW())')
        ->execute([':ticket_id' => $ticket_id, ':usuario_id' => $usuario_id]);

    // Limpiar pings antiguos (>30 segundos)
    $pdo->exec("DELETE FROM ticket_presencia WHERE ultimo_ping < NOW() - INTERVAL 30 SECOND");

    echo json_encode(['success' => true]);
    exit;
}

// GET: consultar usuarios viendo un ticket
header('Content-Type: application/json');

$ticket_id = (int) ($_GET['id'] ?? 0);
if ($ticket_id <= 0) {
    http_response_code(400);
    echo json_encode(['usuarios' => []]);
    exit;
}

// Verificar acceso al ticket
$tktStmt = $pdo->prepare('SELECT creador_id, asignado_id FROM tickets WHERE id = :id');
$tktStmt->execute([':id' => $ticket_id]);
$tkt = $tktStmt->fetch();
if (!$tkt) {
    http_response_code(404);
    echo json_encode(['usuarios' => []]);
    exit;
}
$rol = $_SESSION['rol'];
$uid = (int) $_SESSION['usuario_id'];
$tiene_acceso = $rol === 'admin' || $rol === 'soporte'
    || (int) $tkt['creador_id'] === $uid
    || (int) $tkt['asignado_id'] === $uid;
if (!$tiene_acceso) {
    http_response_code(403);
    echo json_encode(['usuarios' => []]);
    exit;
}

// Limpiar pings antiguos
$pdo->exec("DELETE FROM ticket_presencia WHERE ultimo_ping < NOW() - INTERVAL 30 SECOND");

$stmt = $pdo->prepare('
    SELECT u.nombre FROM ticket_presencia tp
    JOIN usuarios u ON u.id = tp.usuario_id
    WHERE tp.ticket_id = :id AND tp.usuario_id != :uid
');
$stmt->execute([':id' => $ticket_id, ':uid' => $usuario_id]);
$usuarios = $stmt->fetchAll(PDO::FETCH_COLUMN);

echo json_encode(['usuarios' => $usuarios]);
