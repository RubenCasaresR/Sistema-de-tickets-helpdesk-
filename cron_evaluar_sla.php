<?php
/**
 * Script CRON para evaluar SLA de tickets.
 *
 * Ejecutar cada 5 minutos desde el planificador del sistema:
 *   php cron_evaluar_sla.php
 *
 * Este script:
 * 1. Marca tickets cuya primera respuesta ha vencido según la política SLA
 * 2. Marca tickets cuya resolución ha vencido
 * 3. Registra en logs las evaluaciones realizadas
 */

require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/conexion.php';

$pdo = obtenerConexion();
$start = microtime(true);
$log = [];

try {
    // 1. Evaluar SLA de primera respuesta
    $stmt1 = $pdo->exec("
        UPDATE tickets t
        JOIN sla_politicas sp ON sp.prioridad = t.prioridad AND sp.activo = 1
        SET t.sla_vencio_respuesta = 1
        WHERE t.estado IN ('abierto', 'en_progreso')
          AND t.primera_respuesta_at IS NULL
          AND TIMESTAMPDIFF(MINUTE, t.fecha_creacion, NOW()) > sp.tiempo_respuesta_minutos
          AND t.sla_vencio_respuesta = 0
    ");
    $log[] = "SLA respuesta vencida: {$stmt1} tickets marcados";

    // 2. Evaluar SLA de resolución
    $stmt2 = $pdo->exec("
        UPDATE tickets t
        JOIN sla_politicas sp ON sp.prioridad = t.prioridad AND sp.activo = 1
        SET t.sla_vencio_resolucion = 1
        WHERE t.estado NOT IN ('cerrado')
          AND TIMESTAMPDIFF(MINUTE, t.fecha_creacion, NOW()) > sp.tiempo_resolucion_minutos
          AND t.sla_vencio_resolucion = 0
    ");
    $log[] = "SLA resolucion vencida: {$stmt2} tickets marcados";

    // 3. Primera respuesta: detectar y guardar timestamp
    $pdo->exec("
        UPDATE tickets t
        SET t.primera_respuesta_at = (
            SELECT MIN(c.fecha) FROM comentarios_ticket c
            JOIN usuarios u ON u.id = c.usuario_id
            WHERE c.ticket_id = t.id AND u.rol IN ('soporte', 'admin')
        )
        WHERE t.primera_respuesta_at IS NULL
          AND EXISTS (
            SELECT 1 FROM comentarios_ticket c
            JOIN usuarios u ON u.id = c.usuario_id
            WHERE c.ticket_id = t.id AND u.rol IN ('soporte', 'admin')
        )
    ");
    $log[] = "Primeras respuestas actualizadas";

    $elapsed = round((microtime(true) - $start) * 1000, 2);
    $log[] = "Tiempo de ejecucion: {$elapsed}ms";

    error_log('[SLA CRON] ' . implode(' | ', $log));
    echo implode("\n", $log) . "\n";

} catch (Exception $e) {
    error_log('[SLA CRON ERROR] ' . $e->getMessage());
    echo "Error: " . $e->getMessage() . "\n";
    exit(1);
}
