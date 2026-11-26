<?php

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "STATE_REGRESSION_CLI_ONLY\n");
    exit(1);
}

$testRoot = getenv('HELPDESK_TEST_ROOT');
if ($testRoot === false || $testRoot === '') {
    $testRoot = rtrim((string) getenv('LOCALAPPDATA'), '\\/') . DIRECTORY_SEPARATOR . 'HelpDesk' . DIRECTORY_SEPARATOR . 'test-env';
}
$testRoot = rtrim(str_replace('/', DIRECTORY_SEPARATOR, $testRoot), DIRECTORY_SEPARATOR);
$app = $testRoot . DIRECTORY_SEPARATOR . 'app';
$serviceFile = $app . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'ticket_state_service.php';

$results = [];
$fixtureTickets = [];
$fixtureUsers = [];
$workerFile = null;
$startFile = null;
$marker = 'STATE_' . gmdate('YmdHis') . '_' . bin2hex(random_bytes(3));

function agregarResultado(array &$results, string $id, string $status, string $detail): void
{
    $results[] = ['id' => $id, 'status' => $status, 'detail' => $detail];
}

function exigir(bool $condicion, string $mensaje): void
{
    if (!$condicion) {
        throw new RuntimeException($mensaje);
    }
}

function ejecutarPrueba(array &$results, string $id, callable $prueba): void
{
    try {
        $detalle = $prueba();
        agregarResultado($results, $id, 'PASS', is_string($detalle) ? $detalle : 'Comportamiento verificado.');
    } catch (Throwable $e) {
        agregarResultado($results, $id, 'FAIL', $e->getMessage());
    }
}

function crearUsuario(PDO $pdo, string $nombre, string $email, string $rol): int
{
    $stmt = $pdo->prepare('INSERT INTO usuarios (nombre, email, password, rol, activo) VALUES (:nombre, :email, :password, :rol, 1)');
    $stmt->execute([
        ':nombre' => $nombre,
        ':email' => $email,
        ':password' => password_hash('StateTestOnly!123', PASSWORD_DEFAULT),
        ':rol' => $rol,
    ]);
    return (int) $pdo->lastInsertId();
}

function crearTicket(PDO $pdo, string $titulo, int $creadorId, ?int $asignadoId = null, ?string $estado = null, ?string $fechaCreacion = null): int
{
    $columnas = ['titulo', 'descripcion', 'prioridad', 'creador_id', 'asignado_id'];
    $params = [
        ':titulo' => $titulo,
        ':descripcion' => 'Fixture sintetico del motor de estados.',
        ':prioridad' => 'media',
        ':creador_id' => $creadorId,
        ':asignado_id' => $asignadoId,
    ];
    if ($estado !== null) {
        $columnas[] = 'estado';
        $params[':estado'] = $estado;
    }
    if ($fechaCreacion !== null) {
        $columnas[] = 'fecha_creacion';
        $params[':fecha_creacion'] = $fechaCreacion;
    }
    $marcadores = array_map(static fn(string $columna): string => ':' . $columna, $columnas);
    $stmt = $pdo->prepare('INSERT INTO tickets (' . implode(', ', $columnas) . ') VALUES (' . implode(', ', $marcadores) . ')');
    $stmt->execute($params);
    return (int) $pdo->lastInsertId();
}

function crearTarea(PDO $pdo, string $titulo, string $estado, int $creadorId, int $ticketId, ?int $asignadoId = null): int
{
    $stmt = $pdo->prepare('INSERT INTO tareas (titulo, descripcion, estado, prioridad, creador_id, asignado_id, ticket_id) VALUES (:titulo, :descripcion, :estado, :prioridad, :creador_id, :asignado_id, :ticket_id)');
    $stmt->execute([
        ':titulo' => $titulo,
        ':descripcion' => 'Fixture sintetico de tarea.',
        ':estado' => $estado,
        ':prioridad' => 'media',
        ':creador_id' => $creadorId,
        ':asignado_id' => $asignadoId,
        ':ticket_id' => $ticketId,
    ]);
    return (int) $pdo->lastInsertId();
}

function obtenerTicket(PDO $pdo, int $ticketId): array
{
    $stmt = $pdo->prepare('SELECT * FROM tickets WHERE id = :id');
    $stmt->execute([':id' => $ticketId]);
    $ticket = $stmt->fetch();
    if (!$ticket) {
        throw new RuntimeException('No se encontro el ticket de prueba.');
    }
    return $ticket;
}

function contarHistorial(PDO $pdo, int $ticketId): int
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM ticket_historial WHERE ticket_id = :id');
    $stmt->execute([':id' => $ticketId]);
    return (int) $stmt->fetchColumn();
}

function ultimaHistoria(PDO $pdo, int $ticketId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM ticket_historial WHERE ticket_id = :id ORDER BY id DESC LIMIT 1');
    $stmt->execute([':id' => $ticketId]);
    $historia = $stmt->fetch();
    return $historia ?: null;
}

function eliminarFixtures(PDO $pdo, array $ticketIds, array $userIds, ?string $worker, ?string $start): void
{
    try {
        if (!empty($ticketIds)) {
            $placeholders = implode(',', array_fill(0, count($ticketIds), '?'));
            $pdo->prepare('DELETE FROM ticket_historial WHERE ticket_id IN (' . $placeholders . ')')->execute($ticketIds);
            $pdo->prepare('DELETE FROM comentarios_ticket WHERE ticket_id IN (' . $placeholders . ')')->execute($ticketIds);
            $pdo->prepare('DELETE FROM archivos_ticket WHERE ticket_id IN (' . $placeholders . ')')->execute($ticketIds);
            $pdo->prepare('DELETE FROM tareas WHERE ticket_id IN (' . $placeholders . ')')->execute($ticketIds);
            $pdo->prepare('DELETE FROM tickets WHERE id IN (' . $placeholders . ')')->execute($ticketIds);
        }
        if (!empty($userIds)) {
            $placeholders = implode(',', array_fill(0, count($userIds), '?'));
            $pdo->prepare('DELETE FROM usuarios WHERE id IN (' . $placeholders . ')')->execute($userIds);
        }
    } catch (Throwable $e) {
        fwrite(STDERR, "STATE_CLEANUP_WARNING\n");
    }

    foreach ([$worker, $start] as $archivo) {
        if ($archivo !== null && is_file($archivo)) {
            @unlink($archivo);
        }
    }
}

try {
    if (!is_file($serviceFile)) {
        throw new RuntimeException('No se encontro TicketStateService en el entorno aislado.');
    }
    require_once $app . '/conexion.php';
    require_once $serviceFile;

    if (APP_ENV !== 'testing' || DB_NAME !== 'helpdesk_v2_dev') {
        throw new RuntimeException('La suite de estados debe ejecutarse contra APP_ENV=testing y helpdesk_v2_dev.');
    }

    $pdo = obtenerConexion();
    $servicio = new TicketStateService($pdo);

    $adminId = crearUsuario($pdo, 'Admin ' . $marker, 'state.admin.' . $marker . '@example.invalid', 'admin');
    $fixtureUsers[] = $adminId;
    $supportId = crearUsuario($pdo, 'Soporte ' . $marker, 'state.support.' . $marker . '@example.invalid', 'soporte');
    $fixtureUsers[] = $supportId;
    $clientId = crearUsuario($pdo, 'Cliente ' . $marker, 'state.client.' . $marker . '@example.invalid', 'cliente');
    $fixtureUsers[] = $clientId;

    ejecutarPrueba($results, 'STATE-001_creacion_inicial_abierto', function () use ($pdo, $clientId, $marker, &$fixtureTickets): string {
        $stmt = $pdo->prepare('INSERT INTO tickets (titulo, descripcion, creador_id) VALUES (:titulo, :descripcion, :creador_id)');
        $stmt->execute([
            ':titulo' => 'STATE-001 ' . $marker,
            ':descripcion' => 'Creacion sintetica.',
            ':creador_id' => $clientId,
        ]);
        $ticketId = (int) $pdo->lastInsertId();
        $fixtureTickets[] = $ticketId;
        $ticket = obtenerTicket($pdo, $ticketId);
        exigir($ticket['estado'] === 'abierto', 'El estado inicial no fue abierto.');
        exigir($ticket['fecha_cierre'] === null, 'La creacion inicial no debe tener fecha de cierre.');
        exigir($ticket['fecha_resolucion'] === null, 'La creacion inicial no debe tener fecha de resolucion.');
        exigir($ticket['fecha_creacion'] !== null, 'La creacion inicial no registro fecha_creacion.');
        return 'El ticket nuevo inicia abierto y sin fechas de cierre o resolucion.';
    });

    ejecutarPrueba($results, 'STATE-002_manual_abierto_a_en_progreso', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'STATE-002 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $resultado = $servicio->cambiarEstado($ticketId, 'en_progreso', $supportId);
        exigir(!empty($resultado['success']) && !empty($resultado['changed']), 'La transicion manual no se completo.');
        $ticket = obtenerTicket($pdo, $ticketId);
        exigir($ticket['estado'] === 'en_progreso', 'El ticket no quedo en progreso.');
        exigir($ticket['fecha_cierre'] === null && $ticket['fecha_resolucion'] === null, 'En progreso no debe fijar fechas de cierre o resolucion.');
        exigir(contarHistorial($pdo, $ticketId) === 1, 'La transicion no genero exactamente un evento de historial.');
        return 'Soporte movio un ticket abierto a en_progreso con historial unico.';
    });

    ejecutarPrueba($results, 'STATE-003_manual_en_progreso_a_resuelto', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $creado = '2020-02-03 04:05:06';
        $ticketId = crearTicket($pdo, 'STATE-003 ' . $marker, $clientId, null, 'abierto', $creado);
        $fixtureTickets[] = $ticketId;
        $primero = $servicio->cambiarEstado($ticketId, 'en_progreso', $supportId);
        $segundo = $servicio->cambiarEstado($ticketId, 'resuelto', $supportId);
        exigir(!empty($primero['success']) && !empty($segundo['success']), 'La secuencia de transiciones fallo.');
        $ticket = obtenerTicket($pdo, $ticketId);
        exigir($ticket['estado'] === 'resuelto', 'El ticket no quedo resuelto.');
        exigir($ticket['fecha_resolucion'] !== null, 'Resolver no registro fecha_resolucion.');
        exigir($ticket['fecha_cierre'] === null, 'Resolver no debe fijar fecha_cierre.');
        exigir($ticket['fecha_creacion'] === $creado, 'La transicion altero fecha_creacion.');
        exigir(contarHistorial($pdo, $ticketId) === 2, 'La secuencia no genero dos eventos de historial.');
        return 'Resolver registro fecha de resolucion sin alterar la creacion ni fijar cierre.';
    });

    ejecutarPrueba($results, 'STATE-004_resuelto_a_cerrado_admin', function () use ($pdo, $servicio, $adminId, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'STATE-004 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $resolver = $servicio->cambiarEstado($ticketId, 'resuelto', $supportId);
        $resolucion = obtenerTicket($pdo, $ticketId)['fecha_resolucion'];
        $resultado = $servicio->cambiarEstado($ticketId, 'cerrado', $adminId);
        exigir(!empty($resolver['success']) && !empty($resultado['success']) && !empty($resultado['changed']), 'La secuencia resuelto-cierre fallo.');
        $ticket = obtenerTicket($pdo, $ticketId);
        exigir($ticket['estado'] === 'cerrado', 'El ticket no quedo cerrado.');
        exigir($ticket['fecha_cierre'] !== null, 'Cerrar no registro fecha_cierre.');
        exigir($resolucion !== null && $ticket['fecha_resolucion'] === $resolucion, 'Cerrar altero la resolucion previa.');
        exigir(contarHistorial($pdo, $ticketId) === 2, 'La secuencia resuelto-cierre no dejo dos eventos de historial.');
        return 'Un administrador cerro un ticket resuelto conservando su fecha de resolucion.';
    });

    ejecutarPrueba($results, 'STATE-005_cierre_soporte_denegado', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'STATE-005 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $resultado = $servicio->cambiarEstado($ticketId, 'cerrado', $supportId);
        exigir(empty($resultado['success']), 'Soporte pudo cerrar un ticket.');
        exigir($resultado['error'] === 'Solo administradores pueden cerrar tickets.', 'El rechazo de cierre no fue explicito.');
        exigir(obtenerTicket($pdo, $ticketId)['estado'] === 'abierto', 'El ticket cambio de estado tras el rechazo.');
        exigir(contarHistorial($pdo, $ticketId) === 0, 'El rechazo genero historial.');
        return 'Soporte fue rechazado al intentar cerrar y no hubo cambios ni historial.';
    });

    ejecutarPrueba($results, 'STATE-006_reapertura_no_autorizada', function () use ($pdo, $servicio, $adminId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'STATE-006 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $cierre = $servicio->cambiarEstado($ticketId, 'cerrado', $adminId);
        $antes = obtenerTicket($pdo, $ticketId);
        $resultado = $servicio->cambiarEstado($ticketId, 'abierto', $clientId);
        $despues = obtenerTicket($pdo, $ticketId);
        exigir(!empty($cierre['success']), 'No se pudo preparar el ticket cerrado.');
        exigir(empty($resultado['success']), 'El cliente pudo reabrir un ticket cerrado.');
        exigir($despues['estado'] === 'cerrado', 'El ticket cambio de estado tras la reapertura no autorizada.');
        exigir($despues['fecha_cierre'] === $antes['fecha_cierre'], 'La reapertura no autorizada altero fecha_cierre.');
        exigir(contarHistorial($pdo, $ticketId) === 1, 'La reapertura no autorizada genero historial adicional.');
        return 'El cliente no pudo reabrir un ticket cerrado y no hubo efectos colaterales.';
    });

    ejecutarPrueba($results, 'STATE-007_reapertura_admin_limpia_fechas', function () use ($pdo, $servicio, $adminId, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'STATE-007 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $servicio->cambiarEstado($ticketId, 'resuelto', $supportId);
        $servicio->cambiarEstado($ticketId, 'cerrado', $adminId);
        $antes = obtenerTicket($pdo, $ticketId);
        $resultado = $servicio->cambiarEstado($ticketId, 'abierto', $adminId);
        exigir(!empty($resultado['success']) && !empty($resultado['changed']), 'La reapertura administrativa fallo.');
        $despues = obtenerTicket($pdo, $ticketId);
        exigir($despues['estado'] === 'abierto', 'El ticket no quedo abierto.');
        exigir($despues['fecha_cierre'] === null && $despues['fecha_resolucion'] === null, 'La reapertura no limpio las fechas de cierre y resolucion.');
        $historia = ultimaHistoria($pdo, $ticketId);
        exigir($historia !== null && strpos((string) $historia['detalle'], 'cierre previo: ' . $antes['fecha_cierre']) !== false, 'El historial no conservo el cierre previo.');
        exigir(strpos((string) $historia['detalle'], 'resolucion previa: ' . $antes['fecha_resolucion']) !== false, 'El historial no conservo la resolucion previa.');
        return 'La reapertura limpio fechas actuales y conservo las anteriores en el historial.';
    });

    ejecutarPrueba($results, 'STATE-008_reapertura_soporte_permitida', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'STATE-008 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $servicio->cambiarEstado($ticketId, 'resuelto', $supportId);
        $resultado = $servicio->cambiarEstado($ticketId, 'abierto', $supportId);
        exigir(!empty($resultado['success']) && !empty($resultado['changed']), 'Soporte no pudo reabrir un ticket resuelto.');
        $ticket = obtenerTicket($pdo, $ticketId);
        exigir($ticket['estado'] === 'abierto' && $ticket['fecha_resolucion'] === null, 'La reapertura de soporte no limpio la resolucion.');
        return 'Soporte conservo el flujo legitimo de reapertura manual.';
    });

    ejecutarPrueba($results, 'STATE-009_ticket_inexistente', function () use ($servicio, $supportId): string {
        $resultado = $servicio->cambiarEstado(999999999, 'en_progreso', $supportId);
        exigir(empty($resultado['success']), 'Se acepto un ticket inexistente.');
        exigir($resultado['error'] === 'Ticket no encontrado.', 'El error de ticket inexistente no fue explicito.');
        return 'El motor rechazo un ticket inexistente sin efectos.';
    });

    ejecutarPrueba($results, 'STATE-010_estado_invalido', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'STATE-010 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $resultado = $servicio->cambiarEstado($ticketId, 'perdido', $supportId);
        exigir(empty($resultado['success']), 'Se acepto un estado invalido.');
        exigir($resultado['error'] === 'Estado invalido.', 'El error de estado invalido no fue explicito.');
        exigir(contarHistorial($pdo, $ticketId) === 0, 'El estado invalido genero historial.');
        return 'El motor rechazo un estado fuera del enum sin cambios.';
    });

    ejecutarPrueba($results, 'STATE-011_mismo_estado_idempotente', function () use ($pdo, $servicio, $adminId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'STATE-011 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $servicio->cambiarEstado($ticketId, 'cerrado', $adminId);
        $antes = obtenerTicket($pdo, $ticketId);
        $historialAntes = contarHistorial($pdo, $ticketId);
        $resultado = $servicio->cambiarEstado($ticketId, 'cerrado', $adminId);
        $despues = obtenerTicket($pdo, $ticketId);
        exigir(!empty($resultado['success']) && empty($resultado['changed']), 'El cambio repetido no fue idempotente.');
        exigir(contarHistorial($pdo, $ticketId) === $historialAntes, 'El cambio repetido genero historial adicional.');
        exigir($despues['fecha_cierre'] === $antes['fecha_cierre'] && $despues['fecha_resolucion'] === $antes['fecha_resolucion'], 'El cambio repetido altero fechas.');
        return 'Repetir el mismo estado no duplico historial ni fechas.';
    });

    ejecutarPrueba($results, 'STATE-012_historial_trazable', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'STATE-012 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $servicio->cambiarEstado($ticketId, 'en_progreso', $supportId, ['origen' => 'prueba']);
        $historia = ultimaHistoria($pdo, $ticketId);
        exigir($historia !== null, 'No se registro historial.');
        exigir($historia['accion'] === 'estado', 'La accion de historial no fue estado.');
        exigir((int) $historia['usuario_id'] === $supportId, 'El historial no identifico al actor.');
        exigir(strpos((string) $historia['detalle'], 'en_progreso') !== false, 'El detalle no menciona el estado nuevo.');
        return 'El historial registro accion, actor, estado nuevo y origen.';
    });

    ejecutarPrueba($results, 'STATE-013_rollback_historial_fallido', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'STATE-013 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $sqlModeAnterior = (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        $callbackEjecutado = false;
        $resultado = [];
        try {
            $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
            $resultado = $servicio->cambiarEstado($ticketId, 'en_progreso', $supportId, [
                'detalle' => str_repeat('x', 70000),
                'on_commit' => static function () use (&$callbackEjecutado): void {
                    $callbackEjecutado = true;
                },
            ]);
        } finally {
            $pdo->exec('SET SESSION sql_mode = ' . $pdo->quote($sqlModeAnterior));
        }
        exigir(empty($resultado['success']), 'La transicion se reporto exitosa pese a fallar el historial.');
        exigir(obtenerTicket($pdo, $ticketId)['estado'] === 'abierto', 'El estado no se revirtio al fallar el historial.');
        exigir(contarHistorial($pdo, $ticketId) === 0, 'Quedo historial parcial tras el fallo.');
        exigir($callbackEjecutado === false, 'Se ejecuto la notificacion antes de confirmar el rollback.');
        return 'El fallo de historial revirtio estado y no disparo la notificacion post-commit.';
    });

    ejecutarPrueba($results, 'STATE-014_primera_respuesta_registrada', function () use ($pdo, $servicio, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'STATE-014 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $fecha = '2024-01-01 00:00:00';
        $resultado = $servicio->marcarPrimeraRespuesta($ticketId, $fecha);
        exigir(!empty($resultado['success']) && !empty($resultado['changed']), 'No se registro la primera respuesta.');
        exigir(obtenerTicket($pdo, $ticketId)['primera_respuesta_at'] === $fecha, 'La primera respuesta no conservo la fecha indicada.');
        return 'La primera respuesta publica se registro en la fecha indicada.';
    });

    ejecutarPrueba($results, 'STATE-015_primera_respuesta_no_se_sobrescribe', function () use ($pdo, $servicio, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'STATE-015 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $primera = '2024-01-01 00:00:00';
        $segunda = '2024-02-02 00:00:00';
        $servicio->marcarPrimeraRespuesta($ticketId, $primera);
        $resultado = $servicio->marcarPrimeraRespuesta($ticketId, $segunda);
        exigir(empty($resultado['changed']), 'La segunda marca indico cambio.');
        exigir(obtenerTicket($pdo, $ticketId)['primera_respuesta_at'] === $primera, 'La primera respuesta fue sobrescrita.');
        return 'La primera respuesta conservo su marca original.';
    });

    ejecutarPrueba($results, 'STATE-016_fecha_creacion_intacta', function () use ($pdo, $servicio, $adminId, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $creado = '2019-05-06 07:08:09';
        $ticketId = crearTicket($pdo, 'STATE-016 ' . $marker, $clientId, null, 'abierto', $creado);
        $fixtureTickets[] = $ticketId;
        $servicio->cambiarEstado($ticketId, 'en_progreso', $supportId);
        $servicio->cambiarEstado($ticketId, 'resuelto', $supportId);
        $servicio->cambiarEstado($ticketId, 'cerrado', $adminId);
        exigir(obtenerTicket($pdo, $ticketId)['fecha_creacion'] === $creado, 'Una transicion altero fecha_creacion.');
        return 'Todas las transiciones conservaron fecha_creacion.';
    });

    ejecutarPrueba($results, 'STATE-017_cierre_conserva_resolucion', function () use ($pdo, $servicio, $adminId, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'STATE-017 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $servicio->cambiarEstado($ticketId, 'resuelto', $supportId);
        $resolucion = obtenerTicket($pdo, $ticketId)['fecha_resolucion'];
        $servicio->cambiarEstado($ticketId, 'cerrado', $adminId);
        $ticket = obtenerTicket($pdo, $ticketId);
        exigir($resolucion !== null && $ticket['fecha_resolucion'] === $resolucion, 'Cerrar sobrescribio la fecha de resolucion.');
        exigir($ticket['fecha_cierre'] !== null, 'Cerrar no registro fecha_cierre.');
        return 'Cerrar conservo la resolucion original y agrego la fecha de cierre.';
    });

    ejecutarPrueba($results, 'STATE-018_resolver_limpia_cierre', function () use ($pdo, $servicio, $adminId, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'STATE-018 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $servicio->cambiarEstado($ticketId, 'cerrado', $adminId);
        $servicio->cambiarEstado($ticketId, 'resuelto', $supportId);
        $ticket = obtenerTicket($pdo, $ticketId);
        exigir($ticket['fecha_cierre'] === null, 'Resolver un cerrado no limpio fecha_cierre.');
        exigir($ticket['fecha_resolucion'] !== null, 'Resolver no fijo fecha_resolucion.');
        return 'Resolver un ticket cerrado limpio cierre y mantuvo una resolucion vigente.';
    });

    ejecutarPrueba($results, 'STATE-019_comentario_auto_en_progreso', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'STATE-019 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $resultado = $servicio->avanzarAEnProgresoSiAbierto($ticketId, $supportId, 'comentario');
        exigir(!empty($resultado['success']) && !empty($resultado['changed']), 'El comentario de staff no avanzo el ticket.');
        exigir(obtenerTicket($pdo, $ticketId)['estado'] === 'en_progreso', 'El ticket no quedo en progreso tras el comentario.');
        $cerradoId = crearTicket($pdo, 'STATE-019C ' . $marker, $clientId, null, 'cerrado');
        $fixtureTickets[] = $cerradoId;
        $sinCambio = $servicio->avanzarAEnProgresoSiAbierto($cerradoId, $supportId, 'comentario');
        exigir(empty($sinCambio['changed']), 'Un ticket cerrado se movio por comentario.');
        return 'El comentario de staff avanzo un abierto y no reabrio un cerrado.';
    });

    ejecutarPrueba($results, 'STATE-020_tarea_en_progreso_sincroniza', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'STATE-020 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        crearTarea($pdo, 'STATE-020-T ' . $marker, 'en_progreso', $supportId, $ticketId, $supportId);
        $resultado = $servicio->sincronizarDesdeTarea($ticketId, $supportId, 'en_progreso');
        exigir(!empty($resultado['success']) && !empty($resultado['changed']), 'La tarea en progreso no sincronizo.');
        exigir(obtenerTicket($pdo, $ticketId)['estado'] === 'en_progreso', 'El ticket no quedo en progreso desde tarea.');
        exigir(contarHistorial($pdo, $ticketId) === 1, 'La sincronizacion desde tarea no dejo historial unico.');
        return 'Una tarea en progreso movio el ticket abierto a en_progreso.';
    });

    ejecutarPrueba($results, 'STATE-021_tarea_completada_resuelve', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'STATE-021 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        crearTarea($pdo, 'STATE-021-T ' . $marker, 'completada', $supportId, $ticketId, $supportId);
        $resultado = $servicio->sincronizarDesdeTarea($ticketId, $supportId, 'completada');
        exigir(!empty($resultado['success']) && !empty($resultado['changed']), 'La tarea completada no resolvio el ticket.');
        $ticket = obtenerTicket($pdo, $ticketId);
        exigir($ticket['estado'] === 'resuelto', 'El ticket no quedo resuelto.');
        exigir($ticket['fecha_resolucion'] !== null, 'La resolucion por tarea no registro fecha.');
        return 'La ultima tarea completada resolvio el ticket con fecha.';
    });

    ejecutarPrueba($results, 'STATE-022_tarea_no_reabre_cerrado', function () use ($pdo, $servicio, $adminId, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'STATE-022 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $servicio->cambiarEstado($ticketId, 'cerrado', $adminId);
        $antes = obtenerTicket($pdo, $ticketId);
        $historialAntes = contarHistorial($pdo, $ticketId);
        crearTarea($pdo, 'STATE-022-T ' . $marker, 'completada', $supportId, $ticketId, $supportId);
        $resultado = $servicio->sincronizarDesdeTarea($ticketId, $supportId, 'completada');
        $despues = obtenerTicket($pdo, $ticketId);
        exigir(!empty($resultado['success']) && empty($resultado['changed']), 'La tarea reporto cambio en un cerrado.');
        exigir($despues['estado'] === 'cerrado', 'La tarea reabrio un ticket cerrado.');
        exigir($despues['fecha_cierre'] === $antes['fecha_cierre'] && $despues['fecha_resolucion'] === $antes['fecha_resolucion'], 'La tarea altero fechas de un cerrado.');
        exigir(contarHistorial($pdo, $ticketId) === $historialAntes, 'La tarea genero historial en un cerrado.');
        return 'La sincronizacion automatica no reabrio ni altero un ticket cerrado.';
    });

    ejecutarPrueba($results, 'STATE-023_tarea_no_degrada_resuelto', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'STATE-023 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $servicio->cambiarEstado($ticketId, 'resuelto', $supportId);
        $antes = obtenerTicket($pdo, $ticketId);
        $historialAntes = contarHistorial($pdo, $ticketId);
        crearTarea($pdo, 'STATE-023-T ' . $marker, 'en_progreso', $supportId, $ticketId, $supportId);
        $resultado = $servicio->sincronizarDesdeTarea($ticketId, $supportId, 'en_progreso');
        $despues = obtenerTicket($pdo, $ticketId);
        exigir(!empty($resultado['success']) && empty($resultado['changed']), 'La tarea reporto cambio sobre un resuelto.');
        exigir($despues['estado'] === 'resuelto', 'La tarea degrado un ticket resuelto.');
        exigir($despues['fecha_resolucion'] === $antes['fecha_resolucion'], 'La tarea altero la resolucion vigente.');
        exigir(contarHistorial($pdo, $ticketId) === $historialAntes, 'La tarea genero historial sobre un resuelto.');
        return 'La sincronizacion automatica no degrado un ticket ya resuelto.';
    });

    ejecutarPrueba($results, 'STATE-024_concurrencia_idempotente', function () use ($pdo, $testRoot, $app, $supportId, $clientId, $marker, &$fixtureTickets, &$workerFile, &$startFile): string {
        $ticketId = crearTicket($pdo, 'STATE-024 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $historialAntes = contarHistorial($pdo, $ticketId);
        $workerFile = $testRoot . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'state_worker_' . $marker . '.php';
        $startFile = $testRoot . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'state_start_' . $marker . '.txt';

        $workerSource = <<<'PHP'
<?php
$app = $argv[1];
$ticketId = (int) $argv[2];
$userId = (int) $argv[3];
$startFile = $argv[4];
require_once $app . '/conexion.php';
require_once $app . '/includes/ticket_state_service.php';
while (!is_file($startFile)) {
    usleep(10000);
}
$service = new TicketStateService(obtenerConexion());
echo json_encode($service->cambiarEstado($ticketId, 'en_progreso', $userId, ['origen' => 'concurrente']));
PHP;
        file_put_contents($workerFile, $workerSource);

        $descriptores = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $comando1 = [PHP_BINARY, $workerFile, $app, (string) $ticketId, (string) $supportId, $startFile];
        $comando2 = [PHP_BINARY, $workerFile, $app, (string) $ticketId, (string) $supportId, $startFile];
        $proceso1 = proc_open($comando1, $descriptores, $pipes1);
        $proceso2 = proc_open($comando2, $descriptores, $pipes2);
        if (!is_resource($proceso1) || !is_resource($proceso2)) {
            throw new RuntimeException('No se pudieron iniciar los procesos concurrentes.');
        }

        file_put_contents($startFile, 'start');
        $salida1 = trim((string) stream_get_contents($pipes1[1]));
        $error1 = trim((string) stream_get_contents($pipes1[2]));
        fclose($pipes1[1]);
        fclose($pipes1[2]);
        $codigo1 = proc_close($proceso1);
        $salida2 = trim((string) stream_get_contents($pipes2[1]));
        $error2 = trim((string) stream_get_contents($pipes2[2]));
        fclose($pipes2[1]);
        fclose($pipes2[2]);
        $codigo2 = proc_close($proceso2);

        $json1 = json_decode($salida1, true);
        $json2 = json_decode($salida2, true);
        exigir($codigo1 === 0 && is_array($json1), 'El primer proceso concurrente fallo: ' . $error1);
        exigir($codigo2 === 0 && is_array($json2), 'El segundo proceso concurrente fallo: ' . $error2);
        exigir(!empty($json1['success']) && !empty($json2['success']), 'Un proceso concurrente no reporto exito.');
        $cambios = (int) !empty($json1['changed']) + (int) !empty($json2['changed']);
        exigir($cambios === 1, 'La concurrencia produjo ' . $cambios . ' cambios efectivos.');
        exigir(contarHistorial($pdo, $ticketId) === $historialAntes + 1, 'La concurrencia duplico o perdio historial.');
        exigir(obtenerTicket($pdo, $ticketId)['estado'] === 'en_progreso', 'La concurrencia no dejo el estado esperado.');
        return 'Dos procesos concurrentes produjeron un solo cambio y un solo evento de historial.';
    });

    ejecutarPrueba($results, 'STATE-026_recalculo_ticket_anterior', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketConActivas = crearTicket($pdo, 'STATE-026A ' . $marker, $clientId);
        $fixtureTickets[] = $ticketConActivas;
        crearTarea($pdo, 'STATE-026A-C ' . $marker, 'completada', $supportId, $ticketConActivas, $supportId);
        $tareaActiva = crearTarea($pdo, 'STATE-026A-A ' . $marker, 'en_progreso', $supportId, $ticketConActivas, $supportId);
        $servicio->cambiarEstado($ticketConActivas, 'en_progreso', $supportId);
        $sinCambio = $servicio->recalcularEstadoDesdeTareas($ticketConActivas, $supportId);
        exigir(!empty($sinCambio['success']) && empty($sinCambio['changed']), 'El recalculo cambio un ticket con tareas activas.');
        $pdo->prepare("UPDATE tareas SET estado = 'completada' WHERE id = :id")->execute([':id' => $tareaActiva]);
        $resuelto = $servicio->recalcularEstadoDesdeTareas($ticketConActivas, $supportId);
        exigir(!empty($resuelto['success']) && !empty($resuelto['changed']), 'El recalculo no resolvio el ticket anterior.');
        exigir(obtenerTicket($pdo, $ticketConActivas)['estado'] === 'resuelto', 'El ticket anterior no quedo resuelto.');

        $ticketSinTareas = crearTicket($pdo, 'STATE-026B ' . $marker, $clientId);
        $fixtureTickets[] = $ticketSinTareas;
        $sinTareas = $servicio->recalcularEstadoDesdeTareas($ticketSinTareas, $supportId);
        exigir(!empty($sinTareas['success']) && empty($sinTareas['changed']), 'El recalculo resolvio un ticket sin tareas.');
        exigir(obtenerTicket($pdo, $ticketSinTareas)['estado'] === 'abierto', 'El ticket sin tareas cambio de estado.');
        return 'El recalculo resolvio solo cuando quedaron tareas y todas estaban completadas; no cerro tickets vacios.';
    });

    ejecutarPrueba($results, 'STATE-025_notificacion_post_commit', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'STATE-025 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $estadoObservado = null;
        $callbackEjecutado = false;
        $resultado = $servicio->cambiarEstado($ticketId, 'resuelto', $supportId, [
            'on_commit' => static function (array $resultado) use ($pdo, $ticketId, &$estadoObservado, &$callbackEjecutado): void {
                $callbackEjecutado = true;
                $stmt = $pdo->prepare('SELECT estado FROM tickets WHERE id = :id');
                $stmt->execute([':id' => $ticketId]);
                $estadoObservado = (string) $stmt->fetchColumn();
                throw new RuntimeException('fallo simulado de correo');
            },
        ]);
        exigir(!empty($resultado['success']) && !empty($resultado['changed']), 'La transicion con notificacion fallo.');
        exigir($callbackEjecutado, 'La notificacion post-commit no se ejecuto.');
        exigir($estadoObservado === 'resuelto', 'La notificacion no observo el estado ya confirmado.');
        exigir(obtenerTicket($pdo, $ticketId)['estado'] === 'resuelto', 'Un fallo de notificacion revirtio el estado.');
        exigir(contarHistorial($pdo, $ticketId) === 1, 'El fallo de notificacion afecto el historial.');
        return 'La notificacion corrio despues del commit y su fallo no revirtio estado ni historial.';
    });
} catch (Throwable $e) {
    agregarResultado($results, 'state_setup', 'FAIL', 'No se pudo preparar la suite: ' . $e->getMessage());
} finally {
    if (isset($pdo) && $pdo instanceof PDO) {
        eliminarFixtures($pdo, $fixtureTickets, $fixtureUsers, $workerFile, $startFile);
    }
}

$resultPath = $testRoot . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'state-results.json';
$json = json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
if ($json === false || file_put_contents($resultPath, $json . PHP_EOL) === false) {
    fwrite(STDERR, "STATE_RESULTS_WRITE_FAILED\n");
    exit(1);
}

foreach ($results as $resultado) {
    printf("%-42s %-5s %s\n", $resultado['id'], $resultado['status'], $resultado['detail']);
}

$expectedIds = [
    'STATE-001_creacion_inicial_abierto',
    'STATE-002_manual_abierto_a_en_progreso',
    'STATE-003_manual_en_progreso_a_resuelto',
    'STATE-004_resuelto_a_cerrado_admin',
    'STATE-005_cierre_soporte_denegado',
    'STATE-006_reapertura_no_autorizada',
    'STATE-007_reapertura_admin_limpia_fechas',
    'STATE-008_reapertura_soporte_permitida',
    'STATE-009_ticket_inexistente',
    'STATE-010_estado_invalido',
    'STATE-011_mismo_estado_idempotente',
    'STATE-012_historial_trazable',
    'STATE-013_rollback_historial_fallido',
    'STATE-014_primera_respuesta_registrada',
    'STATE-015_primera_respuesta_no_se_sobrescribe',
    'STATE-016_fecha_creacion_intacta',
    'STATE-017_cierre_conserva_resolucion',
    'STATE-018_resolver_limpia_cierre',
    'STATE-019_comentario_auto_en_progreso',
    'STATE-020_tarea_en_progreso_sincroniza',
    'STATE-021_tarea_completada_resuelve',
    'STATE-022_tarea_no_reabre_cerrado',
    'STATE-023_tarea_no_degrada_resuelto',
    'STATE-024_concurrencia_idempotente',
    'STATE-025_notificacion_post_commit',
    'STATE-026_recalculo_ticket_anterior',
];

$ids = array_column($results, 'id');
$faltantes = array_values(array_diff($expectedIds, $ids));
$inesperados = array_values(array_diff($ids, $expectedIds));
$fallidos = array_values(array_filter($results, static fn(array $r): bool => $r['status'] !== 'PASS'));

if (!empty($faltantes) || !empty($inesperados) || !empty($fallidos) || count($results) !== count($expectedIds)) {
    fwrite(STDERR, 'STATE_REGRESSION_FAILED missing=' . count($faltantes) . ' unexpected=' . count($inesperados) . ' not_pass=' . count($fallidos) . "\n");
    exit(1);
}

echo 'STATE_REGRESSION_OK tests=' . count($results) . ' results=' . $resultPath . PHP_EOL;
