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

    if (!empty($comentario['es_interna'])) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode(['success' => false, 'error' => 'No se puede dividir una nota interna.']);
        exit;
    }

    // Obtener ticket origen
    $stmt = $pdo->prepare('SELECT * FROM tickets WHERE id = :id FOR UPDATE');
    $stmt->execute([':id' => $ticket_origen_id]);
    $ticket_origen = $stmt->fetch();

    if (!$ticket_origen) {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Ticket origen no encontrado.']);
        exit;
    }

    if ($ticket_origen['estado'] === 'cerrado') {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode(['success' => false, 'error' => 'No se puede dividir un ticket cerrado.']);
        exit;
    }

    $splitExistente = $pdo->prepare('SELECT ticket_nuevo_id FROM ticket_split WHERE comentario_id = :comentario_id LIMIT 1');
    $splitExistente->execute([':comentario_id' => $comentario_id]);
    $nuevo_ticket_id = (int) $splitExistente->fetchColumn();
    if ($nuevo_ticket_id > 0) {
        $pdo->commit();
        echo json_encode([
            'success' => true,
            'nuevo_ticket_id' => $nuevo_ticket_id,
            'redirect' => url('ver_ticket.php?id=' . $nuevo_ticket_id)
        ]);
        exit;
    }

    if (!empty($comentario['es_split_origen'])) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode(['success' => false, 'error' => 'Este comentario ya fue dividido previamente.']);
        exit;
    }

    $tituloSplit = 'Split: ' . (string) $ticket_origen['titulo'];
    if (function_exists('mb_substr')) {
        $tituloSplit = mb_substr($tituloSplit, 0, 255, 'UTF-8');
    } else {
        $tituloSplit = substr($tituloSplit, 0, 255);
    }

    // Crear nuevo ticket con el contenido del comentario
    $ins = $pdo->prepare('
        INSERT INTO tickets (titulo, descripcion, estado, prioridad, creador_id, asignado_id, categoria_id)
        VALUES (:titulo, :descripcion, :estado, :prioridad, :creador_id, :asignado_id, :categoria_id)
    ');
    $ins->execute([
        ':titulo'       => $tituloSplit,
        ':descripcion'  => $comentario['mensaje'],
        ':estado'       => 'abierto',
        ':prioridad'    => $ticket_origen['prioridad'],
        ':creador_id'   => (int) $ticket_origen['creador_id'],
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
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if ($e instanceof PDOException && (string) $e->getCode() === '23000') {
        try {
            $splitExistente = $pdo->prepare('SELECT ticket_nuevo_id FROM ticket_split WHERE comentario_id = :comentario_id LIMIT 1');
            $splitExistente->execute([':comentario_id' => $comentario_id]);
            $nuevo_ticket_id = (int) $splitExistente->fetchColumn();
            if ($nuevo_ticket_id > 0) {
                echo json_encode([
                    'success' => true,
                    'nuevo_ticket_id' => $nuevo_ticket_id,
                    'redirect' => url('ver_ticket.php?id=' . $nuevo_ticket_id)
                ]);
                exit;
            }
        } catch (Throwable $lookupError) {
            error_log('Error verificando split existente: ' . $lookupError->getMessage());
        }
    }
    error_log('Error en split ticket: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Error interno al dividir el ticket.']);
}
