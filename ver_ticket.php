<?php
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/tareas_helper.php';
requiereAutenticacion();

$pdo = obtenerConexion();
$stateService = new TicketStateService($pdo);

$ticket_id = (int) ($_GET['id'] ?? 0);
if ($ticket_id <= 0) {
    redirect('index.php');
    exit;
}

// Obtener ticket
$stmt = $pdo->prepare('
    SELECT t.*, c.nombre AS creador_nombre, a.nombre AS asignado_nombre, cat.nombre AS categoria_nombre
    FROM tickets t
    JOIN usuarios c ON c.id = t.creador_id
    LEFT JOIN usuarios a ON a.id = t.asignado_id
    LEFT JOIN categorias cat ON cat.id = t.categoria_id
    WHERE t.id = :id
');
$stmt->execute([':id' => $ticket_id]);
$ticket = $stmt->fetch();

if (!$ticket) {
    redirect('index.php');
    exit;
}

// Cliente solo ve sus propios tickets
if ($_SESSION['rol'] === 'cliente' && (int) $ticket['creador_id'] !== $_SESSION['usuario_id']) {
    redirect('mis_tickets.php');
    exit;
}

$is_staff = in_array($_SESSION['rol'], ['soporte', 'admin'], true);
$is_admin = $_SESSION['rol'] === 'admin';
$ticket_cerrado = $ticket['estado'] === 'cerrado';

// ---- Procesar formularios ----
$error = '';

// Solo admin puede cerrar tickets (antes lo podia hacer el cliente)
if (!$is_staff && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['accion']) && $_POST['accion'] === 'cambiar_estado') {
    $error = 'No tienes permiso para realizar esta accion.';
}

// Cambiar estado (staff)
if ($is_staff && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['accion'])) {
    $csrf_token = $_POST['csrf_token'] ?? '';

    if (!validarTokenCSRF($csrf_token)) {
        $error = 'Token de seguridad invalido.';
    } elseif ($_POST['accion'] === 'cambiar_estado') {
        $nuevo_estado = $_POST['estado'] ?? '';
        if ($nuevo_estado === 'cerrado' && !$is_admin) {
            $error = 'Solo administradores pueden cerrar tickets.';
        } elseif (in_array($nuevo_estado, ['abierto', 'en_progreso', 'resuelto', 'cerrado'], true)) {
            $resultado = cambiarEstadoTicket($pdo, $ticket_id, $nuevo_estado, (int) $_SESSION['usuario_id']);
            if ($resultado['success']) {
                $_SESSION['success_message'] = 'Estado actualizado correctamente.';
                redirect('ver_ticket.php?id=' . $ticket_id);
                exit;
            }
            $error = $resultado['error'] ?? 'No se pudo actualizar el estado.';
        } else {
            $error = 'Estado invalido.';
        }
    } elseif ($is_admin && $_POST['accion'] === 'asignar') {
        $asignado_id = (int) ($_POST['asignado_id'] ?? 0);
        if ($asignado_id > 0) {
            $check = $pdo->prepare('SELECT id, nombre, email FROM usuarios WHERE id = :id AND rol IN (\'soporte\', \'admin\')');
            $check->execute([':id' => $asignado_id]);
            $nuevoResponsable = $check->fetch();
            if ($nuevoResponsable) {
                $upd = $pdo->prepare('UPDATE tickets SET asignado_id = :asignado_id WHERE id = :id');
                $upd->execute([':asignado_id' => $asignado_id, ':id' => $ticket_id]);

                registrarHistorialTicket($pdo, $ticket_id, $_SESSION['usuario_id'], 'asignacion', "Asignado a {$nuevoResponsable['nombre']}");

                if (file_exists(__DIR__ . '/helpers/mailer.php')) {
                    require_once __DIR__ . '/helpers/mailer.php';
                    notificarAsignacion($ticket['folio'], $nuevoResponsable['nombre'], $nuevoResponsable['email'], $ticket_id);
                }

                $_SESSION['success_message'] = 'Ticket reasignado correctamente.';
                redirect('ver_ticket.php?id=' . $ticket_id);
                exit;
            }
        } elseif ($asignado_id === 0) {
            $upd = $pdo->prepare('UPDATE tickets SET asignado_id = NULL WHERE id = :id');
            $upd->execute([':id' => $ticket_id]);
            registrarHistorialTicket($pdo, $ticket_id, $_SESSION['usuario_id'], 'asignacion', 'Asignacion eliminada');
            $_SESSION['success_message'] = 'Asignacion eliminada.';
            redirect('ver_ticket.php?id=' . $ticket_id);
            exit;
        }
        $error = 'Usuario de soporte invalido.';
    }
}

// Detectar solicitud AJAX
$is_ajax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

// Anadir comentario (solicitudes no-AJAX — las AJAX se manejan abajo)
if (!$is_ajax && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['accion']) && $_POST['accion'] === 'comentar') {
    $csrf_token = $_POST['csrf_token'] ?? '';
    $mensaje    = trim($_POST['mensaje'] ?? '');

    if (!validarTokenCSRF($csrf_token)) {
        $error = 'Token de seguridad invalido.';
    } elseif ($ticket_cerrado) {
        http_response_code(409);
        $error = 'No se pueden agregar comentarios a un ticket cerrado.';
    } elseif (trim(strip_tags($mensaje)) === '') {
        $error = 'El mensaje no puede estar vacio.';
    } else {
        $mensaje = sanitizarDescripcion($mensaje);
        $es_interna = normalizarEsInterna($_POST['es_interna'] ?? 0, $_SESSION['rol']);

        try {
            $pdo->beginTransaction();

            $ins = $pdo->prepare('INSERT INTO comentarios_ticket (ticket_id, usuario_id, mensaje, es_interna) VALUES (:ticket_id, :usuario_id, :mensaje, :es_interna)');
            $ins->execute([
                ':ticket_id'   => $ticket_id,
                ':usuario_id'  => $_SESSION['usuario_id'],
                ':mensaje'     => $mensaje,
                ':es_interna'  => $es_interna,
            ]);

            if ($is_staff) {
                $transicion = $stateService->avanzarAEnProgresoSiAbierto($ticket_id, (int) $_SESSION['usuario_id'], 'comentario');
                if (empty($transicion['success'])) {
                    throw new RuntimeException($transicion['error'] ?? 'No se pudo actualizar el ticket.');
                }
                if (!$es_interna) {
                    $stateService->marcarPrimeraRespuesta($ticket_id);
                }
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Error al registrar comentario de ticket: ' . $e->getMessage());
            $error = 'No se pudo registrar el comentario.';
        }

        // Notificar por correo
        if ($error === '' && !$es_interna && file_exists(__DIR__ . '/helpers/mailer.php')) {
            require_once __DIR__ . '/helpers/mailer.php';
            $autor = $_SESSION['nombre'] ?? 'Usuario';
            if ($is_staff) {
                // Staff comenta → notificar al creador
                $destStmt = $pdo->prepare('SELECT email FROM usuarios WHERE id = :id');
                $destStmt->execute([':id' => $ticket['creador_id']]);
                $dest = $destStmt->fetch();
                if ($dest) {
                    notificarComentario($pdo, $ticket_id, $ticket['folio'], $autor, $mensaje, $dest['email']);
                }
            } else {
                // Cliente comenta → notificar al asignado
                if ($ticket['asignado_id']) {
                    $destStmt = $pdo->prepare('SELECT email FROM usuarios WHERE id = :id');
                    $destStmt->execute([':id' => $ticket['asignado_id']]);
                    $dest = $destStmt->fetch();
                    if ($dest) {
                        notificarComentario($pdo, $ticket_id, $ticket['folio'], $autor, $mensaje, $dest['email']);
                    }
                }
            }
        }

        if ($error === '') {
            redirect('ver_ticket.php?id=' . $ticket_id);
            exit;
        }
    }
}

// Obtener comentarios (preparar statement para usar tanto en AJAX como en carga inicial)
$comStmt = $pdo->prepare('
    SELECT c.*, u.nombre, u.rol
    FROM comentarios_ticket c
    JOIN usuarios u ON u.id = c.usuario_id
    WHERE c.ticket_id = :ticket_id' . ($is_staff ? '' : ' AND c.es_interna = 0') . '
    ORDER BY c.fecha ASC
');

// ── Respuestas predefinidas (Canned Responses) ──
$respuestas_predefinidas = [];
try {
    $rpStmt = $pdo->query("SELECT id, titulo, contenido FROM respuestas_predefinidas WHERE activo = 1 ORDER BY titulo");
    $respuestas_predefinidas = $rpStmt->fetchAll();
} catch (PDOException $e) {
    $respuestas_predefinidas = [];
}

// Si es AJAX y se envio un comentario, devolver solo el HTML del contenedor de comentarios
if ($is_ajax && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['accion']) && $_POST['accion'] === 'comentar') {
    if ($ticket_cerrado) {
        http_response_code(409);
        echo '<p class="text-danger">No se pueden agregar comentarios a un ticket cerrado.</p>';
        exit;
    }

    $csrf_token = $_POST['csrf_token'] ?? '';
    $mensaje    = trim($_POST['mensaje'] ?? '');

    if (validarTokenCSRF($csrf_token) && trim(strip_tags($mensaje)) !== '') {
        $mensaje = sanitizarDescripcion($mensaje);
        $es_interna = normalizarEsInterna($_POST['es_interna'] ?? 0, $_SESSION['rol']);

        try {
            $pdo->beginTransaction();

            $ins = $pdo->prepare('INSERT INTO comentarios_ticket (ticket_id, usuario_id, mensaje, es_interna) VALUES (:ticket_id, :usuario_id, :mensaje, :es_interna)');
            $ins->execute([
                ':ticket_id'   => $ticket_id,
                ':usuario_id'  => $_SESSION['usuario_id'],
                ':mensaje'     => $mensaje,
                ':es_interna'  => $es_interna,
            ]);

            if ($is_staff) {
                $transicion = $stateService->avanzarAEnProgresoSiAbierto($ticket_id, (int) $_SESSION['usuario_id'], 'comentario');
                if (empty($transicion['success'])) {
                    throw new RuntimeException($transicion['error'] ?? 'No se pudo actualizar el ticket.');
                }
                if (!$es_interna) {
                    $stateService->marcarPrimeraRespuesta($ticket_id);
                }
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Error al registrar comentario AJAX de ticket: ' . $e->getMessage());
            http_response_code(500);
            echo '<p class="text-danger">No se pudo registrar el comentario.</p>';
            exit;
        }

        if (!$es_interna && file_exists(__DIR__ . '/helpers/mailer.php')) {
            require_once __DIR__ . '/helpers/mailer.php';
            $autor = $_SESSION['nombre'] ?? 'Usuario';
            if ($is_staff) {
                $destStmt = $pdo->prepare('SELECT email FROM usuarios WHERE id = :id');
                $destStmt->execute([':id' => $ticket['creador_id']]);
                $dest = $destStmt->fetch();
                if ($dest) {
                    notificarComentario($pdo, $ticket_id, $ticket['folio'], $autor, $mensaje, $dest['email']);
                }
            } else {
                if ($ticket['asignado_id']) {
                    $destStmt = $pdo->prepare('SELECT email FROM usuarios WHERE id = :id');
                    $destStmt->execute([':id' => $ticket['asignado_id']]);
                    $dest = $destStmt->fetch();
                    if ($dest) {
                        notificarComentario($pdo, $ticket_id, $ticket['folio'], $autor, $mensaje, $dest['email']);
                    }
                }
            }
        }
    }

    // Re-fetch ticket
    $stmt->execute([':id' => $ticket_id]);
    $ticket = $stmt->fetch();

    // Re-fetch comments
    $comStmt->execute([':ticket_id' => $ticket_id]);
    $comentarios = $comStmt->fetchAll();

    // Generate fresh CSRF token
    $csrf_token = generarTokenCSRF();
    ?>
    <div class="comment-thread" data-last-id="<?= !empty($comentarios) ? (int) end($comentarios)['id'] : 0 ?>">
        <?php if (count($comentarios) === 0): ?>
            <p class="text-muted">Aún no hay avances registrados.</p>
        <?php else: ?>
            <?php foreach ($comentarios as $com): ?>
                <div class="comment<?= (int) $com['usuario_id'] === (int) $ticket['asignado_id'] ? ' assigned' : '' ?><?= !empty($com['es_interna']) ? ' is-interna' : '' ?>">
                    <div class="comment-avatar <?= $com['rol'] === 'admin' ? 'admin' : ($com['rol'] === 'soporte' ? 'staff' : '') ?>">
                        <?= htmlspecialchars(strtoupper(substr($com['nombre'], 0, 2))) ?>
                    </div>
                    <div class="comment-body">
                        <div class="comment-meta">
                            <span class="comment-author"><?= htmlspecialchars($com['nombre']) ?></span>
                            <span class="comment-role-badge <?= $com['rol'] !== 'cliente' ? 'staff' : '' ?>">
                                <?= htmlspecialchars($com['rol']) ?>
                            </span>
                            <?php if ((int) $com['usuario_id'] === (int) $ticket['asignado_id']): ?>
                                <span class="comment-role-badge assigned-badge">Responsable</span>
                            <?php endif; ?>
                            <?php if (!empty($com['es_interna'])): ?>
                                <span class="comment-role-badge is-interna">Interna</span>
                            <?php endif; ?>
                            <?php if (!empty($com['es_split_origen'])): ?>
                                <span class="comment-role-badge is-split">Split</span>
                            <?php endif; ?>
                            <span class="comment-date"><?= htmlspecialchars(date('d/m/Y H:i', strtotime($com['fecha']))) ?></span>
                        </div>
                        <div class="comment-text"><?= sanitizarDescripcion($com['mensaje']) ?></div>
                        <?php if ($is_staff && empty($com['es_interna']) && !$ticket_cerrado): ?>
                        <div class="comment-actions" style="margin-top:8px">
                            <button type="button" class="btn btn-outline btn-sm split-ticket-btn"
                                    data-comentario-id="<?= (int) $com['id'] ?>"
                                    data-ticket-id="<?= (int) $ticket_id ?>"
                                    title="Convertir este comentario en un ticket nuevo">Dividir</button>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

            <?php if ($ticket_cerrado): ?>
                <p class="text-muted">El ticket está cerrado y no admite nuevos comentarios.</p>
            <?php else: ?>
            <div class="comment-form">
                <form method="post" action="" id="formComentario">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                    <input type="hidden" name="accion" value="comentar">
                    <?php if ($is_staff && count($respuestas_predefinidas) > 0): ?>
                    <div class="form-group" style="margin-bottom:8px">
                        <select id="cannedResponseSelect" class="form-control" style="font-size:0.8rem">
                            <option value="">Insertar respuesta predefinida</option>
                            <?php foreach ($respuestas_predefinidas as $rp): ?>
                                <option value="<?= htmlspecialchars($rp['contenido'], ENT_QUOTES) ?>"><?= htmlspecialchars($rp['titulo']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endif; ?>
                    <div class="quill-wrapper">
                        <label>Registrar avance o responder</label>
                        <div class="quill-editor" data-target="mensaje" data-placeholder="Describe los avances realizados hoy..."></div>
                        <input type="hidden" name="mensaje" value="">
                    </div>
                    <div class="form-group" style="margin-top:10px">
                        <label class="flex gap-2" style="align-items:center;cursor:pointer;font-weight:400">
                            <input type="checkbox" name="es_interna" value="1">
                            <span class="inline-check"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg> Nota interna (solo visible para staff)</span>
                        </label>
                    </div>
                    <button type="submit" class="btn btn-primary">Registrar avance</button>
                </form>
            </div>
            <?php endif; ?>
    <?php
    exit;
}

// Recargar ticket despues de modificaciones
$stmt->execute([':id' => $ticket_id]);
$ticket = $stmt->fetch();
$ticket_cerrado = $ticket['estado'] === 'cerrado';

$comStmt->execute([':ticket_id' => $ticket_id]);
$comentarios = $comStmt->fetchAll();

// Obtener archivos adjuntos
$archivos = [];
try {
    $archStmt = $pdo->prepare('SELECT * FROM archivos_ticket WHERE ticket_id = :ticket_id ORDER BY fecha ASC');
    $archStmt->execute([':ticket_id' => $ticket_id]);
    $archivos = $archStmt->fetchAll();
} catch (PDOException $e) {
    // Table may not exist yet
    $archivos = [];
}

// Historial del ticket
try {
    $historial = obtenerHistorialTicket($pdo, $ticket_id);
} catch (PDOException $e) {
    $historial = [];
}
// Tareas vinculadas al ticket
$tareas_vinculadas = [];
try {
    $tareasStmt = $pdo->prepare('
        SELECT t.*, a.nombre AS asignado_nombre
        FROM tareas t
        LEFT JOIN usuarios a ON a.id = t.asignado_id
        WHERE t.ticket_id = :ticket_id
        ORDER BY t.fecha_creacion DESC
    ');
    $tareasStmt->execute([':ticket_id' => $ticket_id]);
    $tareas_vinculadas = $tareasStmt->fetchAll();
} catch (PDOException $e) {
    $tareas_vinculadas = [];
}

// Personal de soporte para asignacion
$staffStmt = $pdo->query("SELECT id, nombre FROM usuarios WHERE rol IN ('soporte', 'admin') ORDER BY nombre");
$personal_staff = $staffStmt->fetchAll();

// ── SLA: verificar si el ticket tiene SLA vencido ──
$sla_vencido = !empty($ticket['sla_vencio_respuesta']) || !empty($ticket['sla_vencio_resolucion']);

// ── Detectar primera respuesta del staff y guardar ──
if (empty($ticket['primera_respuesta_at'])) {
    $prStmt = $pdo->prepare("
        SELECT MIN(c.fecha) AS fecha FROM comentarios_ticket c
        JOIN usuarios u ON u.id = c.usuario_id
        WHERE c.ticket_id = :id AND u.rol IN ('soporte', 'admin') AND c.es_interna = 0
    ");
    $prStmt->execute([':id' => $ticket_id]);
    $prRow = $prStmt->fetch();
    if (!empty($prRow['fecha'])) {
        $stateService->marcarPrimeraRespuesta($ticket_id, (string) $prRow['fecha']);
        $ticket['primera_respuesta_at'] = $prRow['fecha'];
    }
}

$csrf_token = generarTokenCSRF();

// Success message
$success = '';
if (isset($_SESSION['success_message'])) {
    $success = $_SESSION['success_message'];
    unset($_SESSION['success_message']);
}

$page_title = 'Ticket ' . ($ticket['folio'] ?? '');
?>
<?php require_once __DIR__ . '/includes/header.php'; ?>

<?php if ($success !== ''): ?>
    <div class="alert alert-success"><?= htmlspecialchars($success) ?></div>
<?php endif; ?>
<?php if ($error !== ''): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<div class="page-header">
    <a href="<?= $is_staff ? url('panel_admin.php') : url('mis_tickets.php') ?>" class="back-link">&larr; Volver</a>
    <div class="flex-between ticket-title-row">
        <div>
            <span class="page-kicker">Detalle del ticket</span>
            <h1>Ticket <?= htmlspecialchars($ticket['folio']) ?></h1>
            <p><?= htmlspecialchars($ticket['titulo']) ?></p>
        </div>
        <?php if ($sla_vencido): ?>
            <span class="badge sla-violated">SLA vencido</span>
        <?php endif; ?>
    </div>
    <?php if ($is_staff): ?>
        <div id="presenciaIndicator" class="presencia-indicator" style="display:none;margin-top:8px"></div>
    <?php endif; ?>
</div>

<div class="split-layout">
    <!-- Left: Ticket Info + Comments -->
    <div class="ticket-col-main">
        <div class="card mb-6">
            <div class="card-header">
                <h3>Detalle del ticket</h3>
                <div class="flex gap-2">
                    <span class="badge badge-<?= htmlspecialchars($ticket['estado']) ?>">
                        <?= htmlspecialchars(ucfirst(str_replace('_', ' ', $ticket['estado']))) ?>
                    </span>
                    <span class="badge badge-<?= htmlspecialchars($ticket['prioridad']) ?>">
                        <?= htmlspecialchars(ucfirst($ticket['prioridad'])) ?>
                    </span>
                    <?php if (!empty($ticket['categoria_nombre'])): ?>
                        <span class="badge badge-cerrado"><?= htmlspecialchars($ticket['categoria_nombre']) ?></span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="card-body">
                <div class="mb-4">
                    <h3><?= htmlspecialchars($ticket['titulo']) ?></h3>
                    <p class="text-muted text-small">Creado por <strong><?= htmlspecialchars($ticket['creador_nombre']) ?></strong> el <?= htmlspecialchars(date('d/m/Y H:i', strtotime($ticket['fecha_creacion']))) ?></p>
                </div>
                <div style="font-size:0.9rem;color:var(--color-text-primary);line-height:1.7">
                    <?= sanitizarDescripcion($ticket['descripcion']) ?>
                </div>
            </div>
        </div>

        <!-- Tareas vinculadas -->
        <?php if ($is_staff && count($tareas_vinculadas) > 0): ?>
        <div class="card mt-6">
            <div class="card-header">
                <h3>Tareas vinculadas (<?= count($tareas_vinculadas) ?>)</h3>
            </div>
            <div class="card-body">
                <div class="linked-tasks-list">
                    <?php foreach ($tareas_vinculadas as $tv): ?>
                        <div class="linked-task-item">
                            <div class="linked-task-info">
                                <a href="<?= url('tarea_ver.php?id=' . (int) $tv['id']) ?>" class="linked-task-title">
                                    <?= htmlspecialchars($tv['titulo']) ?>
                                </a>
                                <span class="text-muted text-small">
                                    <?= htmlspecialchars($tv['asignado_nombre'] ?? 'Sin asignar') ?>
                                </span>
                            </div>
                            <div class="flex gap-2">
                                <?= renderEstadoBadge($tv['estado']) ?>
                                <span class="badge badge-<?= htmlspecialchars($tv['prioridad']) ?>">
                                    <?= htmlspecialchars(ucfirst($tv['prioridad'])) ?>
                                </span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- File Upload -->
        <div class="card mt-6">
            <div class="card-header">
                <h3>Archivos adjuntos</h3>
                <?php if (count($archivos) > 0): ?>
                    <span class="badge badge-cerrado"><?= count($archivos) ?> archivo(s)</span>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <?php if ($ticket_cerrado): ?>
                    <p class="text-muted">El ticket está cerrado y no admite nuevos archivos.</p>
                <?php else: ?>
                <div class="drop-zone" data-ticket-id="<?= (int) $ticket_id ?>" data-preview="filePreviewList-<?= (int) $ticket_id ?>">
                    <div class="drop-icon">
                        <svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                    </div>
                    <div class="drop-text">Arrastra archivos aquí o haz clic para seleccionar</div>
                    <div class="drop-hint">PDF, im&aacute;genes, documentos &middot; M&aacute;ximo 10 MB por archivo</div>
                    <input type="file" multiple accept="image/*,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/zip,application/x-rar-compressed,text/plain" style="display:none">
                </div>
                <div class="file-preview-list" id="filePreviewList-<?= (int) $ticket_id ?>"></div>
                <?php endif; ?>

                <?php if (count($archivos) > 0): ?>
                <div class="file-gallery">
                    <div class="file-gallery-title">Archivos subidos</div>
                    <?php foreach ($archivos as $archivo): ?>
                        <?php
                        $url = url('descargar_archivo.php?id=' . (int) $archivo['id']);
                        $es_imagen = strpos($archivo['tipo'], 'image/') === 0;
                        $puede_eliminar = $is_staff || (int) $archivo['usuario_id'] === (int) $_SESSION['usuario_id'] || (int) $ticket['creador_id'] === (int) $_SESSION['usuario_id'];
                        ?>
                        <div class="file-gallery-item-wrapper">
                            <a href="<?= $url ?>" class="file-gallery-item" target="_blank" title="<?= htmlspecialchars($archivo['nombre_original']) ?>">
                                <span class="file-icon-sm" aria-hidden="true">
                                    <?php if ($es_imagen): ?>
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/></svg>
                                    <?php else: ?>
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                                    <?php endif; ?>
                                </span>
                                <span><?= htmlspecialchars($archivo['nombre_original']) ?></span>
                                <span class="text-muted text-small">(<?= round($archivo['tamano'] / 1024) ?> KB)</span>
                            </a>
                            <?php if ($puede_eliminar && !$ticket_cerrado): ?>
                                <button type="button" class="file-delete-btn" data-file-id="<?= (int) $archivo['id'] ?>" data-filename="<?= htmlspecialchars($archivo['nombre_original']) ?>" title="Eliminar archivo">&times;</button>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Comments -->
        <div class="card mt-6">
            <div class="card-header">
                <h3>Bitácora de avances (<?= count($comentarios) ?>)</h3>
            </div>
            <div class="card-body" id="listaComentarios">
                <?php if (count($comentarios) === 0): ?>
<p class="text-muted">Aún no hay avances registrados.</p>
                <?php else: ?>
                    <div class="comment-thread" data-last-id="<?= !empty($comentarios) ? (int) end($comentarios)['id'] : 0 ?>">
                        <?php foreach ($comentarios as $com): ?>
                            <div class="comment<?= (int) $com['usuario_id'] === (int) $ticket['asignado_id'] ? ' assigned' : '' ?><?= !empty($com['es_interna']) ? ' is-interna' : '' ?>">
                                <div class="comment-avatar <?= $com['rol'] === 'admin' ? 'admin' : ($com['rol'] === 'soporte' ? 'staff' : '') ?>">
                                    <?= htmlspecialchars(strtoupper(substr($com['nombre'], 0, 2))) ?>
                                </div>
                                <div class="comment-body">
                                    <div class="comment-meta">
                                        <span class="comment-author"><?= htmlspecialchars($com['nombre']) ?></span>
                                        <span class="comment-role-badge <?= $com['rol'] !== 'cliente' ? 'staff' : '' ?>">
                                            <?= htmlspecialchars($com['rol']) ?>
                                        </span>
                                        <?php if ((int) $com['usuario_id'] === (int) $ticket['asignado_id']): ?>
                                            <span class="comment-role-badge assigned-badge">Responsable</span>
                                        <?php endif; ?>
                                        <?php if (!empty($com['es_interna'])): ?>
                                            <span class="comment-role-badge is-interna">Interna</span>
                                        <?php endif; ?>
                                        <?php if (!empty($com['es_split_origen'])): ?>
                                            <span class="comment-role-badge is-split">Split</span>
                                        <?php endif; ?>
                                        <span class="comment-date"><?= htmlspecialchars(date('d/m/Y H:i', strtotime($com['fecha']))) ?></span>
                                    </div>
                                    <div class="comment-text"><?= sanitizarDescripcion($com['mensaje']) ?></div>
                                    <?php if ($is_staff && empty($com['es_interna']) && !$ticket_cerrado): ?>
                                    <div class="comment-actions" style="margin-top:8px">
                                        <button type="button" class="btn btn-outline btn-sm split-ticket-btn"
                                                data-comentario-id="<?= (int) $com['id'] ?>"
                                                data-ticket-id="<?= (int) $ticket_id ?>"
                                                title="Convertir este comentario en un ticket nuevo">Dividir</button>
                                    </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <!-- Comment Form -->
                <?php if ($ticket_cerrado): ?>
                    <p class="text-muted">El ticket está cerrado y no admite nuevos comentarios.</p>
                <?php else: ?>
                <div class="comment-form">
                    <form method="post" action="" id="formComentario">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                        <input type="hidden" name="accion" value="comentar">

                        <?php if ($is_staff && count($respuestas_predefinidas) > 0): ?>
                        <div class="form-group" style="margin-bottom:8px">
                            <select id="cannedResponseSelect" class="form-control" style="font-size:0.8rem">
                                <option value="">Insertar respuesta predefinida</option>
                                <?php foreach ($respuestas_predefinidas as $rp): ?>
                                    <option value="<?= htmlspecialchars($rp['contenido'], ENT_QUOTES) ?>"><?= htmlspecialchars($rp['titulo']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php endif; ?>

                        <div class="quill-wrapper">
                            <label>Registrar avance o responder</label>
                            <div class="quill-editor" data-target="mensaje" data-placeholder="Describe los avances realizados hoy..."></div>
                            <input type="hidden" name="mensaje" value="">
                        </div>
                        <?php if ($is_staff): ?>
                        <div class="form-group" style="margin-top:10px">
                            <label class="flex gap-2" style="align-items:center;cursor:pointer;font-weight:400">
                                <input type="checkbox" name="es_interna" value="1">
                                <span class="inline-check"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg> Nota interna (solo visible para staff)</span>
                            </label>
                        </div>
                        <?php endif; ?>
                        <button type="submit" class="btn btn-primary">Registrar avance</button>
                    </form>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Historial -->
        <div class="card mt-6">
            <div class="card-header">
                <h3>Historial de actividad</h3>
            </div>
            <div class="card-body">
                <?php if (count($historial) === 0): ?>
                    <p class="text-muted">Aún no hay actividad registrada.</p>
                <?php else: ?>
                    <div class="historial-list">
                    <?php foreach ($historial as $h): ?>
                        <div class="historial-item">
                            <span class="historial-accion badge badge-no-dot">
                                <?= htmlspecialchars(ucfirst($h['accion'])) ?>
                            </span>
                            <span class="historial-detalle"><?= htmlspecialchars($h['detalle'] ?? '') ?></span>
                            <span class="historial-meta text-muted text-small">
                                <?= htmlspecialchars($h['nombre']) ?> — <?= htmlspecialchars(date('d/m/Y H:i', strtotime($h['fecha_creacion']))) ?>
                            </span>
                        </div>
                    <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if ($is_staff): ?>
    <!-- Right: Staff Panel -->
    <div class="ticket-col-side">
        <div class="side-panel">
            <h3>Información</h3>
            <div class="info-row">
                <span class="label">Folio</span>
                <span class="value"><?= htmlspecialchars($ticket['folio']) ?></span>
            </div>
            <div class="info-row">
                <span class="label">Creador</span>
                <span class="value"><?= htmlspecialchars($ticket['creador_nombre']) ?></span>
            </div>
            <div class="info-row">
                <span class="label">Responsable</span>
                <span class="value"><?= htmlspecialchars($ticket['asignado_nombre'] ?? 'Sin asignar') ?></span>
            </div>
            <div class="info-row">
                <span class="label">Creado</span>
                <span class="value text-small"><?= htmlspecialchars(date('d/m/Y H:i', strtotime($ticket['fecha_creacion']))) ?></span>
            </div>
            <?php if ($ticket['fecha_cierre']): ?>
            <div class="info-row">
                <span class="label">Cerrado</span>
                <span class="value text-small"><?= htmlspecialchars(date('d/m/Y H:i', strtotime($ticket['fecha_cierre']))) ?></span>
            </div>
            <?php endif; ?>
        </div>

        <!-- Change Status -->
        <div class="side-panel mt-6">
            <h3>Cambiar estado</h3>
            <form method="post" action="">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                <input type="hidden" name="accion" value="cambiar_estado">

                <div class="form-group">
                    <select name="estado" class="form-control">
                        <option value="abierto" <?= $ticket['estado'] === 'abierto' ? 'selected' : '' ?>>Abierto</option>
                        <option value="en_progreso" <?= $ticket['estado'] === 'en_progreso' ? 'selected' : '' ?>>En progreso</option>
                        <option value="resuelto" <?= $ticket['estado'] === 'resuelto' ? 'selected' : '' ?>>Resuelto</option>
                        <?php if ($is_admin): ?>
                        <option value="cerrado" <?= $ticket['estado'] === 'cerrado' ? 'selected' : '' ?>>Cerrado</option>
                        <?php endif; ?>
                    </select>
                </div>
                <button type="submit" class="btn btn-primary btn-block btn-sm">Actualizar estado</button>
            </form>
        </div>

        <?php if ($is_admin): ?>
        <!-- Edit -->
        <div class="side-panel mt-6">
            <a href="<?= url('editar_ticket.php?id=' . $ticket_id) ?>" class="btn btn-primary btn-block">Editar ticket</a>
        </div>

        <!-- Reassign -->
        <div class="side-panel mt-6">
            <h3>Reasignar</h3>
            <form method="post" action="">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                <input type="hidden" name="accion" value="asignar">

                <div class="form-group">
                    <select name="asignado_id" class="form-control">
                        <option value="0">Sin asignar</option>
                        <?php foreach ($personal_staff as $staff): ?>
                            <option value="<?= (int) $staff['id'] ?>" <?= (int) $ticket['asignado_id'] === (int) $staff['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($staff['nombre']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" class="btn btn-primary btn-block btn-sm">Reasignar</button>
            </form>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // ── Confirmar cambio de estado ──
    var estadoForm = document.querySelector('.side-panel form');
    if (estadoForm) {
        estadoForm.addEventListener('submit', function(e) {
            var select = this.querySelector('select[name="estado"]');
            if (select) {
                var val = select.value;
                var msgs = {
                    'cerrado': '¿Cerrar este ticket definitivamente? No se podrá reabrir.',
                    'resuelto': '¿Marcar este ticket como resuelto?',
                    'en_progreso': '¿Cambiar estado a En progreso?',
                    'abierto': '¿Reabrir este ticket?'
                };
                if (msgs[val] && !confirm(msgs[val])) {
                    e.preventDefault();
                }
            }
        });
    }

    // ── Timer Asíncrono ──
    document.addEventListener('submit', function(e) {
        var form = e.target;
        if (form && form.classList.contains('timer-form')) {
            e.preventDefault();
            var btn = form.querySelector('button[type="submit"]');
            if (btn) {
                btn.disabled = true;
                btn.textContent = '...';
            }
            var formData = new FormData(form);
            fetch(form.action, {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: formData
            })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (data.success) {
                    var container = document.getElementById('timeTrackerActions');
                    if (container && data.html) {
                        container.innerHTML = data.html;
                    }
                    if (data.tiempo_total) {
                        var totalEl = document.querySelector('.side-panel .info-row .value');
                        if (totalEl && totalEl.textContent.indexOf('h') !== -1) {
                            totalEl.textContent = data.tiempo_total;
                        }
                    }
                    if (window.showToast) showToast(data.message, 'success');
                } else {
                    if (window.showToast) showToast(data.error || 'Error', 'error');
                }
                if (btn) { btn.disabled = false; btn.textContent = 'Iniciar temporizador'; }
            })
            .catch(function() {
                if (window.showToast) showToast('Error de conexión', 'error');
                if (btn) { btn.disabled = false; btn.textContent = 'Iniciar temporizador'; }
            });
        }
    });

    // ── Presencia de Agentes ──
    <?php if ($is_staff): ?>
    var ticketId = <?= (int) $ticket_id ?>;
    var csrfMeta = document.querySelector('meta[name="csrf-token"]');
    var csrfToken = csrfMeta ? csrfMeta.getAttribute('content') : '';

    function enviarPing() {
        var formData = new FormData();
        formData.append('ticket_id', ticketId);
        formData.append('csrf_token', csrfToken);
        fetch(window.BASE_URL + '/ajax_presencia.php', {
            method: 'POST',
            body: formData
        }).catch(function() {});
    }

    function consultarPresencia() {
        fetch(window.BASE_URL + '/ajax_presencia.php?id=' + ticketId)
            .then(function(r) { return r.json(); })
            .then(function(data) {
                var el = document.getElementById('presenciaIndicator');
                if (!el) return;
                if (data.usuarios && data.usuarios.length > 0) {
                    el.textContent = data.usuarios.join(', ') + ' está(n) viendo este ticket';
                    el.style.display = 'block';
                } else {
                    el.style.display = 'none';
                }
            })
            .catch(function() {});
    }

    enviarPing();
    setInterval(enviarPing, 20000);
    setInterval(consultarPresencia, 15000);
    <?php endif; ?>

    // ── Canned Responses ──
    var cannedSelect = document.getElementById('cannedResponseSelect');
    if (cannedSelect) {
        cannedSelect.addEventListener('change', function() {
            if (this.value) {
                var quillEl = document.querySelector('.quill-editor');
                if (typeof quillInstances !== 'undefined') {
                    var quill = quillInstances.find(function(q) { return q.container === quillEl; });
                    if (quill) {
                        quill.root.innerHTML = this.value;
                    }
                }
                this.value = '';
            }
        });
    }

    // ── Split Ticket ──
    document.addEventListener('click', function(e) {
        var btn = e.target;
        if (btn && btn.classList.contains('split-ticket-btn')) {
            e.preventDefault();
            var comentarioId = btn.getAttribute('data-comentario-id');
            var ticketId = btn.getAttribute('data-ticket-id');
            if (!comentarioId || !ticketId) return;
            if (!confirm('¿Convertir este comentario en un ticket nuevo? Se creará un ticket separado vinculado a este.')) return;

            var formData = new FormData();
            formData.append('csrf_token', csrfToken);
            formData.append('comentario_id', comentarioId);
            formData.append('ticket_id', ticketId);

            btn.disabled = true;
            btn.textContent = '...';

            fetch(window.BASE_URL + '/ajax_split_ticket.php', {
                method: 'POST',
                body: formData
            })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (data.success && data.redirect) {
                    window.location.href = data.redirect;
                } else {
                    if (window.showToast) showToast(data.error || 'Error al dividir el ticket.', 'error');
                    btn.disabled = false;
                    btn.textContent = 'Dividir';
                }
            })
            .catch(function() {
                if (window.showToast) showToast('Error de conexión.', 'error');
                btn.disabled = false;
                btn.textContent = 'Dividir';
            });
        }
    });

    // ── Polling en Tiempo Real ──
    <?php if ($is_staff): ?>
    (function() {
        var lastId = 0;
        var commentEls = document.querySelectorAll('.comment-thread .comment .split-ticket-btn');
        if (commentEls.length > 0) {
            lastId = parseInt(commentEls[commentEls.length - 1].getAttribute('data-comentario-id')) || 0;
        }
        // Fallback: parse last comment id from data attribute if present
        var threadEl = document.querySelector('.comment-thread');
        if (threadEl && threadEl.getAttribute('data-last-id')) {
            lastId = parseInt(threadEl.getAttribute('data-last-id')) || lastId;
        }

        var polling = false;
        setInterval(function() {
            if (polling) return;
            polling = true;
            var url = window.BASE_URL + '/ajax_ticket_polling.php?id=' + ticketId + '&since_id=' + lastId;

            fetch(url)
                .then(function(r) {
                    if (r.status === 401) {
                        window.location.href = window.BASE_URL + '/login.php?expired=1';
                        throw new Error('expired');
                    }
                    return r.json();
                })
                .then(function(data) {
                    if (data.comments && data.comments.length > 0) {
                        var thread = document.querySelector('.comment-thread');
                        if (thread) {
                            data.comments.forEach(function(com) {
                                if (com.id <= lastId) return;
                                var temp = document.createElement('div');
                                temp.innerHTML = com.html;
                                var newComment = temp.firstElementChild;
                                if (newComment) {
                                    thread.appendChild(newComment);
                                }
                                lastId = com.id;
                            });
                        }
                    }
                })
                .catch(function() {})
                .finally(function() { polling = false; });
        }, 10000);
    })();
    <?php endif; ?>
});
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>


