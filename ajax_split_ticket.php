<?php
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/conexion.php';
requiereRol(['soporte', 'admin']);

header('Content-Type: application/json');

$pdo = obtenerConexion();

$csrf_token = $_POST['csrf_token'] ?? '';
if (!validarTokenCSRF($csrf_token)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Token invalido.']);
    exit;
}

$comentario_id = (int) ($_POST['comentario_id'] ?? 0);
$ticket_origen_id = (int) ($_POST['ticket_id'] ?? 0);

if ($comentario_id <= 0 || $ticket_origen_id <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Parametros invalidos.']);
    exit;
}

try {
    $pdo->beginTransaction();

    // Obtener comentario original
    $stmt = $pdo->prepare('SELECT * FROM comentarios_ticket WHERE id = :id AND ticket_id = :ticket_id');
    $stmt->execute([':id' => $comentario_id, ':ticket_id' => $ticket_origen_id]);
    $comentario = $stmt->fetch();

    if (!$comentario) {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Comentario no encontrado.']);
        exit;
    }

    // Obtener ticket origen
    $stmt = $pdo->prepare('SELECT * FROM tickets WHERE id = :id');
    $stmt->execute([':id' => $ticket_origen_id]);
    $ticket_origen = $stmt->fetch();

    if (!$ticket_origen) {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Ticket origen no encontrado.']);
        exit;
    }

    // Crear nuevo ticket con el contenido del comentario
    $ins = $pdo->prepare('
        INSERT INTO tickets (titulo, descripcion, estado, prioridad, creador_id, asignado_id, categoria_id)
        VALUES (:titulo, :descripcion, :estado, :prioridad, :creador_id, :asignado_id, :categoria_id)
    ');
    $ins->execute([
        ':titulo'       => 'Split: ' . $ticket_origen['titulo'],
        ':descripcion'  => $comentario['mensaje'],
        ':estado'       => 'abierto',
        ':prioridad'    => $ticket_origen['prioridad'],
        ':creador_id'   => (int) $comentario['usuario_id'],
        ':asignado_id'  => $ticket_origen['asignado_id'],
        ':categoria_id' => $ticket_origen['categoria_id'],
    ]);
    $nuevo_ticket_id = (int) $pdo->lastInsertId();

    // Vincular tickets en tabla de división
    $pdo->prepare('
        INSERT INTO ticket_split (ticket_origen_id, ticket_nuevo_id, comentario_id, usuario_id)
        VALUES (:origen, :nuevo, :comentario, :usuario)
    ')->execute([
        ':origen'    => $ticket_origen_id,
        ':nuevo'     => $nuevo_ticket_id,
        ':comentario'=> $comentario_id,
        ':usuario'   => $_SESSION['usuario_id'],
    ]);

    // Marcar comentario como origen de split
    $pdo->prepare('UPDATE comentarios_ticket SET es_split_origen = 1 WHERE id = :id')
        ->execute([':id' => $comentario_id]);

    // Registrar en historial
    if (function_exists('registrarHistorialTicket')) {
        registrarHistorialTicket($pdo, $ticket_origen_id, $_SESSION['usuario_id'], 'split', "Comentario #{$comentario_id} dividido a nuevo ticket #{$nuevo_ticket_id}");
    }

    $pdo->commit();

    echo json_encode([
        'success' => true,
        'nuevo_ticket_id' => $nuevo_ticket_id,
        'redirect' => url('ver_ticket.php?id=' . $nuevo_ticket_id)
    ]);
} catch (Exception $e) {
    $pdo->rollBack();
    error_log('Error en split ticket: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Error interno al dividir el ticket.']);
}
