<?php
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}
require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/conexion.php';

$pdo = obtenerConexion();
$start = microtime(true);
$log = [];

try {
    $pdo->beginTransaction();

    $backfill = $pdo->exec("
        UPDATE tickets t
        JOIN (
            SELECT c.ticket_id, MIN(c.fecha) AS primera
            FROM comentarios_ticket c
            JOIN usuarios u ON u.id = c.usuario_id
            WHERE u.rol IN ('soporte', 'admin')
              AND c.es_interna = 0
            GROUP BY c.ticket_id
        ) respuestas ON respuestas.ticket_id = t.id
        SET t.primera_respuesta_at = respuestas.primera
        WHERE t.primera_respuesta_at IS NULL
    ");
    $log[] = "Primeras respuestas actualizadas: {$backfill} tickets";

    $stmt1 = $pdo->exec("
        UPDATE tickets t
        JOIN sla_politicas sp ON sp.prioridad = t.prioridad AND sp.activo = 1
        SET t.sla_vencio_respuesta = 1
        WHERE t.sla_vencio_respuesta = 0
          AND (
              (t.estado IN ('abierto', 'en_progreso')
               AND t.primera_respuesta_at IS NULL
               AND TIMESTAMPDIFF(MINUTE, t.fecha_creacion, NOW()) > sp.tiempo_respuesta_minutos)
              OR
              (t.primera_respuesta_at IS NOT NULL
               AND TIMESTAMPDIFF(MINUTE, t.fecha_creacion, t.primera_respuesta_at) > sp.tiempo_respuesta_minutos)
          )
    ");
    $log[] = "SLA respuesta vencida: {$stmt1} tickets marcados";

    $resetRespuesta = $pdo->exec("
        UPDATE tickets t
        JOIN sla_politicas sp ON sp.prioridad = t.prioridad AND sp.activo = 1
        SET t.sla_vencio_respuesta = 0
        WHERE t.estado IN ('abierto', 'en_progreso')
          AND t.primera_respuesta_at IS NOT NULL
          AND TIMESTAMPDIFF(MINUTE, t.fecha_creacion, t.primera_respuesta_at) <= sp.tiempo_respuesta_minutos
          AND t.sla_vencio_respuesta = 1
    ");
    $log[] = "SLA respuesta normalizada: {$resetRespuesta} tickets sin vencimiento";

    $stmt2 = $pdo->exec("
        UPDATE tickets t
        JOIN sla_politicas sp ON sp.prioridad = t.prioridad AND sp.activo = 1
        SET t.sla_vencio_resolucion = 1
        WHERE t.estado IN ('abierto', 'en_progreso')
          AND t.fecha_resolucion IS NULL
          AND TIMESTAMPDIFF(MINUTE, t.fecha_creacion, NOW()) > sp.tiempo_resolucion_minutos
          AND t.sla_vencio_resolucion = 0
    ");
    $log[] = "SLA resolucion vencida (activos): {$stmt2} tickets marcados";

    $stmt2b = $pdo->exec("
        UPDATE tickets t
        JOIN sla_politicas sp ON sp.prioridad = t.prioridad AND sp.activo = 1
        SET t.sla_vencio_resolucion = 1
        WHERE t.estado IN ('resuelto', 'cerrado')
          AND t.fecha_resolucion IS NOT NULL
          AND TIMESTAMPDIFF(MINUTE, t.fecha_creacion, t.fecha_resolucion) > sp.tiempo_resolucion_minutos
          AND t.sla_vencio_resolucion = 0
    ");
    $log[] = "SLA resolucion vencida (cerrados/resueltos): {$stmt2b} tickets marcados";

    $pdo->commit();

    $elapsed = round((microtime(true) - $start) * 1000, 2);
    $log[] = "Tiempo de ejecucion: {$elapsed}ms";

    error_log('[SLA CRON] ' . implode(' | ', $log));
    echo implode("\n", $log) . "\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[SLA CRON ERROR] ' . $e->getMessage());
    echo "Error: " . $e->getMessage() . "\n";
    exit(1);
}
