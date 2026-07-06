<?php
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/tareas_helper.php';
requiereAutenticacion();

header('Content-Type: application/json');

$is_staff = in_array($_SESSION['rol'], ['soporte', 'admin'], true);
if (!$is_staff) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Acceso denegado.']);
    exit;
}

$pdo = obtenerConexion();
$csrf_token = $_POST['csrf_token'] ?? '';

if (!validarTokenCSRF($csrf_token)) {
    echo json_encode(['success' => false, 'error' => 'Token invalido.']);
    exit;
}

$tarea_id = (int) ($_POST['tarea_id'] ?? 0);
$accion = $_POST['accion'] ?? '';
$usuario_id = $_SESSION['usuario_id'];

if ($tarea_id <= 0) {
    echo json_encode(['success' => false, 'error' => 'ID de tarea invalido.']);
    exit;
}

try {
    if ($accion === 'iniciar') {
        try {
            $pdo->beginTransaction();
            $chk = $pdo->prepare('SELECT id FROM tarea_tiempo WHERE usuario_id = :uid AND fecha_fin IS NULL FOR UPDATE');
            $chk->execute([':uid' => $usuario_id]);
            if ($chk->fetch()) {
                $pdo->rollBack();
                echo json_encode(['success' => false, 'error' => 'Ya tienes un timer activo. Detenlo antes de iniciar otro.']);
                exit;
            }
            $ins = $pdo->prepare('INSERT INTO tarea_tiempo (tarea_id, usuario_id, fecha_inicio) VALUES (:tarea_id, :usuario_id, NOW())');
            $ins->execute([':tarea_id' => $tarea_id, ':usuario_id' => $usuario_id]);
            registrarHistorial($pdo, $tarea_id, $usuario_id, 'tiempo', 'Inicio timer');
            $pdo->commit();

            // Obtener timestamp de inicio para el JS
            $stmt = $pdo->prepare('SELECT fecha_inicio FROM tarea_tiempo WHERE tarea_id = :tarea_id AND usuario_id = :usuario_id AND fecha_fin IS NULL ORDER BY id DESC LIMIT 1');
            $stmt->execute([':tarea_id' => $tarea_id, ':usuario_id' => $usuario_id]);
            $timer = $stmt->fetch();
            $startTs = $timer ? strtotime($timer['fecha_inicio']) : time();

            echo json_encode([
                'success' => true,
                'message' => 'Timer iniciado.',
                'accion' => 'iniciar',
                'start' => $startTs,
                'html' => renderTimerActiveHtml($tarea_id, $csrf_token, $startTs, $pdo)
            ]);
            exit;
        } catch (PDOException $e) {
            $pdo->rollBack();
            error_log('Error al iniciar timer: ' . $e->getMessage());
            echo json_encode(['success' => false, 'error' => 'Error con el timer.']);
            exit;
        }
    } elseif ($accion === 'detener') {
        $upd = $pdo->prepare("UPDATE tarea_tiempo SET fecha_fin = NOW() WHERE tarea_id = :tarea_id AND usuario_id = :usuario_id AND fecha_fin IS NULL ORDER BY id DESC LIMIT 1");
        $upd->execute([':tarea_id' => $tarea_id, ':usuario_id' => $usuario_id]);
        if ($upd->rowCount() > 0) {
            registrarHistorial($pdo, $tarea_id, $usuario_id, 'tiempo', 'Detuvo timer');
        }
        $tiempoTotal = calcularTiempoTotalTarea($pdo, $tarea_id);
        echo json_encode([
            'success' => true,
            'message' => 'Timer detenido.',
            'accion' => 'detener',
            'html' => renderTimerStoppedHtml($tarea_id, $csrf_token, $tiempoTotal, $pdo),
            'tiempo_total' => formatoTiempo($tiempoTotal)
        ]);
        exit;
    }
} catch (PDOException $e) {
    error_log('Error ajax_tarea_tiempo_async: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Error con el timer.']);
    exit;
}

echo json_encode(['success' => false, 'error' => 'Accion no valida.']);
exit;

// ── Helpers ──

function renderTimerActiveHtml(int $tarea_id, string $csrf_token, int $inicio, PDO $pdo): string {
    $transcurrido = time() - $inicio;
    $h = floor($transcurrido / 3600);
    $m = floor(($transcurrido % 3600) / 60);
    $s = $transcurrido % 60;
    $display = ($h > 0 ? $h . ':' : '') . str_pad($m, 2, '0', STR_PAD_LEFT) . ':' . str_pad($s, 2, '0', STR_PAD_LEFT);
    $url = url('ajax_tarea_tiempo_async.php');
    return '
    <form method="post" action="' . $url . '" class="timer-form" data-tarea-id="' . $tarea_id . '">
        <input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrf_token) . '">
        <input type="hidden" name="accion" value="detener">
        <input type="hidden" name="tarea_id" value="' . $tarea_id . '">
        <div class="timer-active">
            <span class="timer-display fade-in" data-start="' . $inicio . '">' . $display . '</span>
            <button type="submit" class="btn btn-danger btn-sm">Detener</button>
        </div>
    </form>';
}

function renderTimerStoppedHtml(int $tarea_id, string $csrf_token, int $tiempoTotal, PDO $pdo): string {
    $url = url('ajax_tarea_tiempo_async.php');
    return '
    <form method="post" action="' . $url . '" class="timer-form" data-tarea-id="' . $tarea_id . '">
        <input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrf_token) . '">
        <input type="hidden" name="accion" value="iniciar">
        <input type="hidden" name="tarea_id" value="' . $tarea_id . '">
        <button type="submit" class="btn btn-primary btn-sm timer-btn-start">Iniciar Timer</button>
    </form>';
}
