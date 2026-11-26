<?php

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CONSISTENCY_REGRESSION_CLI_ONLY\n");
    exit(1);
}

$testRoot = getenv('HELPDESK_TEST_ROOT');
if ($testRoot === false || $testRoot === '') {
    $testRoot = rtrim((string) getenv('LOCALAPPDATA'), '\\/') . DIRECTORY_SEPARATOR . 'HelpDesk' . DIRECTORY_SEPARATOR . 'test-env';
}
$testRoot = rtrim(str_replace('/', DIRECTORY_SEPARATOR, $testRoot), DIRECTORY_SEPARATOR);
$app = $testRoot . DIRECTORY_SEPARATOR . 'app';

$results = [];
$fixtureTickets = [];
$fixtureTasks = [];
$fixtureUsers = [];
$workerFile = null;
$startFile = null;
$marker = 'CONS_' . gmdate('YmdHis') . '_' . bin2hex(random_bytes(3));
$helpdeskBaseline = null;
$helpdeskError = null;

class ConsistencyBlocked extends RuntimeException
{
}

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
    } catch (ConsistencyBlocked $e) {
        agregarResultado($results, $id, 'BLOCKED', $e->getMessage());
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
        ':password' => password_hash('ConsistencyTestOnly!123', PASSWORD_DEFAULT),
        ':rol' => $rol,
    ]);
    return (int) $pdo->lastInsertId();
}

function crearTicket(PDO $pdo, string $titulo, int $creadorId, ?string $estado = null, ?string $fechaCreacion = null): int
{
    $columnas = ['titulo', 'descripcion', 'prioridad', 'creador_id'];
    $params = [
        ':titulo' => $titulo,
        ':descripcion' => 'Fixture sintetico de consistencia transaccional.',
        ':prioridad' => 'media',
        ':creador_id' => $creadorId,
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

function crearTarea(PDO $pdo, string $titulo, string $estado, int $creadorId, int $ticketId): int
{
    $stmt = $pdo->prepare('INSERT INTO tareas (titulo, descripcion, estado, prioridad, creador_id, ticket_id) VALUES (:titulo, :descripcion, :estado, :prioridad, :creador_id, :ticket_id)');
    $stmt->execute([
        ':titulo' => $titulo,
        ':descripcion' => 'Fixture sintetico de tarea vinculada.',
        ':estado' => $estado,
        ':prioridad' => 'media',
        ':creador_id' => $creadorId,
        ':ticket_id' => $ticketId,
    ]);
    return (int) $pdo->lastInsertId();
}

function cambiarEstadoTarea(PDO $pdo, int $tareaId, string $estado): void
{
    $pdo->prepare('UPDATE tareas SET estado = :estado WHERE id = :id')->execute([':estado' => $estado, ':id' => $tareaId]);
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

function contarHelpdesk(): array
{
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=helpdesk;charset=utf8mb4';
    $credenciales = [[DB_USER, DB_PASS]];
    if (DB_USER !== 'root') {
        $credenciales[] = ['root', ''];
    }
    $pdo = null;
    $ultimoError = null;
    foreach ($credenciales as $credencial) {
        try {
            $pdo = new PDO($dsn, $credencial[0], $credencial[1], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            break;
        } catch (Throwable $e) {
            $ultimoError = $e;
        }
    }
    if ($pdo === null) {
        throw new RuntimeException('Sin conexion de solo lectura a helpdesk.', 0, $ultimoError);
    }
    $conteos = [];
    $conteos['tablas'] = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'helpdesk' AND table_type = 'BASE TABLE'")->fetchColumn();
    $conteos['fks'] = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema = 'helpdesk'")->fetchColumn();
    $conteos['triggers'] = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = 'helpdesk'")->fetchColumn();
    $conteos['migraciones'] = (int) $pdo->query('SELECT COUNT(*) FROM helpdesk._migrations')->fetchColumn();
    $conteos['tickets'] = (int) $pdo->query('SELECT COUNT(*) FROM helpdesk.tickets')->fetchColumn();
    $conteos['usuarios'] = (int) $pdo->query('SELECT COUNT(*) FROM helpdesk.usuarios')->fetchColumn();
    $conteos['archivos'] = (int) $pdo->query('SELECT COUNT(*) FROM helpdesk.archivos_ticket')->fetchColumn();
    return $conteos;
}

function eliminarFixtures(PDO $pdo, array $ticketIds, array $taskIds, array $userIds, ?string $worker, ?string $start): void
{
    try {
        if (!empty($taskIds)) {
            $placeholders = implode(',', array_fill(0, count($taskIds), '?'));
            foreach (['tarea_historial', 'tarea_comentarios', 'tarea_subtareas', 'tarea_tiempo', 'tarea_etiquetas'] as $tabla) {
                try {
                    $pdo->prepare("DELETE FROM {$tabla} WHERE tarea_id IN ({$placeholders})")->execute($taskIds);
                } catch (Throwable $e) {
                }
            }
            $pdo->prepare("DELETE FROM tareas WHERE id IN ({$placeholders})")->execute($taskIds);
        }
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
        fwrite(STDERR, "CONSISTENCY_CLEANUP_WARNING\n");
    }

    foreach ([$worker, $start] as $archivo) {
        if ($archivo !== null && is_file($archivo)) {
            @unlink($archivo);
        }
    }
}

try {
    if (!is_file($app . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'ticket_state_service.php')) {
        throw new RuntimeException('No se encontro TicketStateService en el entorno aislado.');
    }
    require_once $app . '/conexion.php';
    require_once $app . '/includes/ticket_state_service.php';
    require_once $app . '/tareas_helper.php';

    if (APP_ENV !== 'testing' || DB_NAME !== 'helpdesk_v2_dev') {
        throw new RuntimeException('La suite de consistencia debe ejecutarse contra APP_ENV=testing y helpdesk_v2_dev.');
    }

    try {
        $helpdeskBaseline = contarHelpdesk();
    } catch (Throwable $e) {
        $helpdeskError = 'Sin acceso de lectura a la base original.';
    }

    $pdo = obtenerConexion();
    $servicio = new TicketStateService($pdo);
    $adminId = crearUsuario($pdo, 'Admin ' . $marker, 'cons.admin.' . $marker . '@example.invalid', 'admin');
    $fixtureUsers[] = $adminId;
    $supportId = crearUsuario($pdo, 'Soporte ' . $marker, 'cons.support.' . $marker . '@example.invalid', 'soporte');
    $fixtureUsers[] = $supportId;
    $clientId = crearUsuario($pdo, 'Cliente ' . $marker, 'cons.client.' . $marker . '@example.invalid', 'cliente');
    $fixtureUsers[] = $clientId;

    ejecutarPrueba($results, 'CONS-001_commit_propio_servicio', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'CONS-001 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $resultado = $servicio->cambiarEstado($ticketId, 'en_progreso', $supportId);
        exigir(!empty($resultado['success']) && !empty($resultado['changed']), 'La transicion propia fallo.');
        exigir(($resultado['transaction_owner'] ?? '') === 'service', 'El servicio no reporto propiedad de la transaccion.');
        exigir(($resultado['committed'] ?? false) === true, 'El servicio no reporto el commit propio.');
        exigir(obtenerTicket($pdo, $ticketId)['estado'] === 'en_progreso', 'El estado no quedo confirmado.');
        return 'La transaccion propia confirmo el estado y reporto committed=true.';
    });

    ejecutarPrueba($results, 'CONS-002_commit_externo_exitoso', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'CONS-002 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $pdo->beginTransaction();
        try {
            $resultado = $servicio->cambiarEstado($ticketId, 'en_progreso', $supportId);
            exigir(!empty($resultado['success']) && !empty($resultado['changed']), 'La transicion externa fallo.');
            exigir(($resultado['transaction_owner'] ?? '') === 'caller', 'El servicio no detecto la transaccion externa.');
            exigir(($resultado['committed'] ?? true) === false, 'El servicio reporto commit antes del commit externo.');
            exigir(($resultado['pending_commit'] ?? false) === true, 'El servicio no marco la transicion externa como pendiente.');
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        exigir(obtenerTicket($pdo, $ticketId)['estado'] === 'en_progreso', 'El commit externo no persistio el estado.');
        return 'El servicio respeto el commit externo y diferencio la transaccion del llamador.';
    });

    ejecutarPrueba($results, 'CONS-003_rollback_externo', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'CONS-003 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $pdo->beginTransaction();
        try {
            $resultado = $servicio->cambiarEstado($ticketId, 'en_progreso', $supportId);
            exigir(!empty($resultado['success']) && !empty($resultado['changed']), 'La transicion externa no se preparo.');
            exigir(($resultado['committed'] ?? true) === false, 'El servicio reporto commit antes del rollback externo.');
            $pdo->rollBack();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        exigir(obtenerTicket($pdo, $ticketId)['estado'] === 'abierto', 'El rollback externo no revirtio el estado.');
        exigir(contarHistorial($pdo, $ticketId) === 0, 'El rollback externo dejo historial.');
        return 'El rollback externo revirtio estado e historial sin intervencion unilateral del servicio.';
    });

    ejecutarPrueba($results, 'CONS-004_fallo_historial_propio', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'CONS-004 ' . $marker, $clientId);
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
        exigir(empty($resultado['success']), 'La transicion propia reporto exito pese al fallo de historial.');
        exigir(obtenerTicket($pdo, $ticketId)['estado'] === 'abierto', 'El estado propio no se revirtio al fallar el historial.');
        exigir(contarHistorial($pdo, $ticketId) === 0, 'Quedo historial parcial tras el fallo propio.');
        exigir($callbackEjecutado === false, 'La notificacion propia se ejecuto tras el rollback.');
        return 'El fallo de historial propio revirtio el estado y no notifico.';
    });

    ejecutarPrueba($results, 'CONS-005_fallo_historial_externo', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'CONS-005 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $sqlModeAnterior = (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
        $callbackEjecutado = false;
        $excepcion = null;
        $pdo->beginTransaction();
        try {
            $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
            try {
                $servicio->cambiarEstado($ticketId, 'en_progreso', $supportId, [
                    'detalle' => str_repeat('x', 70000),
                    'on_commit' => static function () use (&$callbackEjecutado): void {
                        $callbackEjecutado = true;
                    },
                ]);
            } catch (Throwable $e) {
                $excepcion = $e;
            }
            exigir($excepcion !== null, 'El fallo de historial externo no se propago.');
            exigir($pdo->inTransaction(), 'El servicio revirtio unilateralmente la transaccion externa.');
            $pdo->rollBack();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        } finally {
            $pdo->exec('SET SESSION sql_mode = ' . $pdo->quote($sqlModeAnterior));
        }
        exigir(obtenerTicket($pdo, $ticketId)['estado'] === 'abierto', 'El rollback externo no revirtio el estado.');
        exigir(contarHistorial($pdo, $ticketId) === 0, 'Quedo historial parcial tras el fallo externo.');
        exigir($callbackEjecutado === false, 'La notificacion externa se ejecuto tras el fallo.');
        exigir(!$servicio->tieneNotificacionesPendientes(), 'Quedo una notificacion pendiente tras el fallo externo.');
        return 'El fallo de historial externo se propago, respeto el rollback del llamador y no notifico.';
    });

    ejecutarPrueba($results, 'CONS-006_notificacion_commit_propio', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'CONS-006 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $ejecutada = false;
        $estadoObservado = null;
        $resultado = $servicio->cambiarEstado($ticketId, 'resuelto', $supportId, [
            'on_commit' => static function () use ($pdo, $ticketId, &$ejecutada, &$estadoObservado): void {
                $ejecutada = true;
                $stmt = $pdo->prepare('SELECT estado FROM tickets WHERE id = :id');
                $stmt->execute([':id' => $ticketId]);
                $estadoObservado = (string) $stmt->fetchColumn();
            },
        ]);
        exigir(!empty($resultado['success']) && !empty($resultado['changed']), 'La transicion con notificacion fallo.');
        exigir($ejecutada, 'La notificacion propia no se ejecuto.');
        exigir($estadoObservado === 'resuelto', 'La notificacion propia no observo el commit.');
        return 'La notificacion propia se ejecuto despues del commit y observo el estado confirmado.';
    });

    ejecutarPrueba($results, 'CONS-007_notificacion_commit_externo', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'CONS-007 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $ejecutada = false;
        $estadoObservado = null;
        $pdo->beginTransaction();
        try {
            $resultado = $servicio->cambiarEstado($ticketId, 'resuelto', $supportId, [
                'on_commit' => static function () use ($pdo, $ticketId, &$ejecutada, &$estadoObservado): void {
                    $ejecutada = true;
                    $stmt = $pdo->prepare('SELECT estado FROM tickets WHERE id = :id');
                    $stmt->execute([':id' => $ticketId]);
                    $estadoObservado = (string) $stmt->fetchColumn();
                },
            ]);
            exigir(!empty($resultado['success']) && !empty($resultado['changed']), 'La transicion externa con notificacion fallo.');
            exigir($ejecutada === false, 'La notificacion externa se ejecuto antes del commit.');
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        exigir($ejecutada === false, 'La notificacion externa se ejecuto antes del finalizador.');
        $flush = $servicio->ejecutarNotificacionesPendientes();
        exigir(!empty($flush['success']) && ($flush['enviadas'] ?? 0) === 1, 'No se envio la notificacion externa pendiente.');
        exigir($ejecutada, 'La notificacion externa no se ejecuto tras el commit.');
        exigir($estadoObservado === 'resuelto', 'La notificacion externa no observo el commit.');
        return 'El servicio difirio la notificacion externa y el llamador la ejecuto tras confirmar.';
    });

    ejecutarPrueba($results, 'CONS-008_sin_notificacion_rollback_externo', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'CONS-008 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $ejecutada = false;
        $pdo->beginTransaction();
        try {
            $resultado = $servicio->cambiarEstado($ticketId, 'resuelto', $supportId, [
                'on_commit' => static function () use (&$ejecutada): void {
                    $ejecutada = true;
                },
            ]);
            exigir(!empty($resultado['success']) && !empty($resultado['changed']), 'La transicion externa no se preparo.');
            $pdo->rollBack();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $pdo->beginTransaction();
        try {
            $segunda = $servicio->cambiarEstado($ticketId, 'resuelto', $supportId);
            exigir(!empty($segunda['success']) && !empty($segunda['changed']), 'La transicion posterior al rollback fallo.');
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $flush = $servicio->ejecutarNotificacionesPendientes();
        exigir($ejecutada === false, 'Se notifico una transaccion revertida externamente.');
        exigir(($flush['enviadas'] ?? -1) === 0 && ($flush['omitidas'] ?? 0) === 1, 'El finalizador no omitio la notificacion revertida.');
        exigir(obtenerTicket($pdo, $ticketId)['estado'] === 'resuelto', 'La transicion posterior no dejo el estado esperado.');
        exigir(contarHistorial($pdo, $ticketId) === 1, 'La transicion posterior no dejo un solo evento.');
        return 'La notificacion revertida se omitio aunque el ticket alcanzo el mismo estado en otra transaccion.';
    });

    ejecutarPrueba($results, 'CONS-009_fallo_correo_post_commit', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'CONS-009 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $ejecutada = false;
        $resultado = $servicio->cambiarEstado($ticketId, 'resuelto', $supportId, [
            'on_commit' => static function () use (&$ejecutada): void {
                $ejecutada = true;
                throw new RuntimeException('fallo simulado de correo');
            },
        ]);
        exigir(!empty($resultado['success']) && !empty($resultado['changed']), 'La transicion fallo por el correo.');
        exigir($ejecutada, 'El callback de correo no se ejecuto.');
        exigir(obtenerTicket($pdo, $ticketId)['estado'] === 'resuelto', 'El fallo de correo revirtio el estado.');
        exigir(contarHistorial($pdo, $ticketId) === 1, 'El fallo de correo altero el historial.');
        return 'El fallo de correo posterior al commit no revirtio la transaccion.';
    });

    ejecutarPrueba($results, 'CONS-010_idempotente_sin_notificacion', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $ticketId = crearTicket($pdo, 'CONS-010 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $notificaciones = 0;
        $primera = $servicio->cambiarEstado($ticketId, 'en_progreso', $supportId, [
            'on_commit' => static function () use (&$notificaciones): void {
                $notificaciones++;
            },
        ]);
        $segunda = $servicio->cambiarEstado($ticketId, 'en_progreso', $supportId, [
            'on_commit' => static function () use (&$notificaciones): void {
                $notificaciones++;
            },
        ]);
        exigir(!empty($primera['changed']) && empty($segunda['changed']), 'La segunda transicion no fue idempotente.');
        exigir($notificaciones === 1, 'La transicion idempotente duplico la notificacion.');
        exigir(contarHistorial($pdo, $ticketId) === 1, 'La transicion idempotente duplico el historial.');
        return 'La transicion repetida no genero historial ni notificacion adicional.';
    });

    ejecutarPrueba($results, 'CONS-011_tarea_vinculada_autorizada', function () use ($pdo, $supportId, $clientId, $marker, &$fixtureTickets, &$fixtureTasks): string {
        $ticketId = crearTicket($pdo, 'CONS-011 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $tareaId = crearTarea($pdo, 'CONS-011-T ' . $marker, 'pendiente', $supportId, $ticketId);
        $fixtureTasks[] = $tareaId;
        $pdo->beginTransaction();
        try {
            cambiarEstadoTarea($pdo, $tareaId, 'en_progreso');
            $resultado = sincronizarEstadoTicketDesdeTarea($pdo, $ticketId, $supportId, 'en_progreso', $tareaId);
            if (empty($resultado['success'])) {
                throw new RuntimeException($resultado['error'] ?? 'La sincronizacion autorizada fallo.');
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        exigir(obtenerTicket($pdo, $ticketId)['estado'] === 'en_progreso', 'La tarea autorizada no sincronizo.');
        exigir(contarHistorial($pdo, $ticketId) === 1, 'La tarea autorizada no dejo historial unico.');
        return 'La tarea vinculada fue validada y sincronizo el ticket bajo un actor de staff.';
    });

    ejecutarPrueba($results, 'CONS-012_tarea_vinculada_no_autorizada', function () use ($pdo, $supportId, $clientId, $marker, &$fixtureTickets, &$fixtureTasks): string {
        $ticketId = crearTicket($pdo, 'CONS-012 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $tareaId = crearTarea($pdo, 'CONS-012-T ' . $marker, 'pendiente', $supportId, $ticketId);
        $fixtureTasks[] = $tareaId;
        $resultado = sincronizarEstadoTicketDesdeTarea($pdo, $ticketId, $clientId, 'en_progreso', $tareaId);
        exigir(empty($resultado['success']), 'Un cliente pudo sincronizar una tarea vinculada.');
        exigir(obtenerTicket($pdo, $ticketId)['estado'] === 'abierto', 'La tarea no autorizada cambio el ticket.');
        exigir(contarHistorial($pdo, $ticketId) === 0, 'La tarea no autorizada genero historial.');
        return 'El cliente fue rechazado y la tarea no produjo cambios.';
    });

    ejecutarPrueba($results, 'CONS-013_actor_o_contexto_falsificado', function () use ($pdo, $servicio, $supportId, $clientId, $marker, &$fixtureTickets, &$fixtureTasks): string {
        $ticketA = crearTicket($pdo, 'CONS-013A ' . $marker, $clientId);
        $ticketB = crearTicket($pdo, 'CONS-013B ' . $marker, $clientId);
        $fixtureTickets[] = $ticketA;
        $fixtureTickets[] = $ticketB;
        $tareaA = crearTarea($pdo, 'CONS-013-T ' . $marker, 'en_progreso', $supportId, $ticketA);
        $fixtureTasks[] = $tareaA;
        $notificacion = false;

        $forged = $servicio->cambiarEstado($ticketA, 'en_progreso', $clientId, [
            'actor_id' => $supportId,
            'rol' => 'admin',
            'contexto' => 'tarea',
            'on_commit' => static function () use (&$notificacion): void {
                $notificacion = true;
            },
        ]);
        exigir(empty($forged['success']), 'El actor falsificado pudo cambiar el estado.');
        exigir($notificacion === false, 'El actor falsificado genero una notificacion.');
        exigir(obtenerTicket($pdo, $ticketA)['estado'] === 'abierto', 'El actor falsificado cambio el ticket.');
        exigir(contarHistorial($pdo, $ticketA) === 0, 'El actor falsificado genero historial.');

        $descontextualizado = sincronizarEstadoTicketDesdeTarea($pdo, $ticketB, $supportId, 'en_progreso', $tareaA);
        exigir(empty($descontextualizado['success']), 'Se acepto una tarea vinculada a otro ticket.');
        exigir(obtenerTicket($pdo, $ticketB)['estado'] === 'abierto', 'El contexto falsificado cambio el ticket B.');
        exigir(contarHistorial($pdo, $ticketB) === 0, 'El contexto falsificado genero historial en el ticket B.');
        return 'Se rechazaron el actor simulado y la tarea descontextualizada sin efectos.';
    });

    ejecutarPrueba($results, 'CONS-014_transiciones_concurrentes', function () use ($pdo, $supportId, $clientId, $marker, $app, $testRoot, &$fixtureTickets, &$workerFile, &$startFile): string {
        $ticketId = crearTicket($pdo, 'CONS-014 ' . $marker, $clientId);
        $fixtureTickets[] = $ticketId;
        $historialAntes = contarHistorial($pdo, $ticketId);
        $workerFile = $testRoot . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'cons_worker_' . $marker . '.php';
        $startFile = $testRoot . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'cons_start_' . $marker . '.txt';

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
        exigir($codigo1 === 0 && is_array($json1), 'El primer proceso concurrente fallo code=' . $codigo1 . ' out=' . substr($salida1, 0, 300) . ' err=' . substr($error1, 0, 300));
        exigir($codigo2 === 0 && is_array($json2), 'El segundo proceso concurrente fallo code=' . $codigo2 . ' out=' . substr($salida2, 0, 300) . ' err=' . substr($error2, 0, 300));
        exigir(!empty($json1['success']) && !empty($json2['success']), 'Un proceso concurrente no reporto exito.');
        $cambios = (int) !empty($json1['changed']) + (int) !empty($json2['changed']);
        exigir($cambios === 1, 'La concurrencia produjo ' . $cambios . ' cambios efectivos.');
        exigir(contarHistorial($pdo, $ticketId) === $historialAntes + 1, 'La concurrencia duplico o perdio historial.');
        exigir(obtenerTicket($pdo, $ticketId)['estado'] === 'en_progreso', 'La concurrencia no dejo el estado esperado.');
        return 'Dos transiciones concurrentes produjeron un solo cambio y un solo evento.';
    });

    ejecutarPrueba($results, 'CONS-015_fechas_historial_consistentes', function () use ($pdo, $servicio, $adminId, $supportId, $clientId, $marker, &$fixtureTickets): string {
        $creado = '2019-05-06 07:08:09';
        $ticketId = crearTicket($pdo, 'CONS-015 ' . $marker, $clientId, 'abierto', $creado);
        $fixtureTickets[] = $ticketId;
        $servicio->cambiarEstado($ticketId, 'en_progreso', $supportId);
        $servicio->cambiarEstado($ticketId, 'resuelto', $supportId);
        $antesCierre = obtenerTicket($pdo, $ticketId);
        $servicio->cambiarEstado($ticketId, 'cerrado', $adminId);
        $ticket = obtenerTicket($pdo, $ticketId);
        exigir($ticket['fecha_creacion'] === $creado, 'La secuencia altero fecha_creacion.');
        exigir($ticket['fecha_resolucion'] === $antesCierre['fecha_resolucion'], 'El cierre altero la resolucion vigente.');
        exigir($ticket['fecha_cierre'] !== null, 'El cierre no registro fecha_cierre.');
        exigir(contarHistorial($pdo, $ticketId) === 3, 'La secuencia no dejo tres eventos de historial.');
        return 'La secuencia mantuvo creación, resolución y cierre consistentes con tres eventos.';
    });

    ejecutarPrueba($results, 'CONS-016_sin_escrituras_helpdesk', function () use ($helpdeskBaseline, $helpdeskError): string {
        if ($helpdeskBaseline === null) {
            throw new ConsistencyBlocked($helpdeskError ?? 'No se pudo leer la base original.');
        }
        $actual = contarHelpdesk();
        exigir($actual === $helpdeskBaseline, 'Los conteos de helpdesk cambiaron durante la suite.');
        return 'Los conteos de helpdesk permanecieron identicos durante toda la suite.';
    });
} catch (Throwable $e) {
    agregarResultado($results, 'consistency_setup', 'FAIL', 'No se pudo preparar la suite: ' . $e->getMessage());
} finally {
    if (isset($pdo) && $pdo instanceof PDO) {
        eliminarFixtures($pdo, $fixtureTickets, $fixtureTasks, $fixtureUsers, $workerFile, $startFile);
    }
}

$resultPath = $testRoot . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'consistency-results.json';
$json = json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
if ($json === false || file_put_contents($resultPath, $json . PHP_EOL) === false) {
    fwrite(STDERR, "CONSISTENCY_RESULTS_WRITE_FAILED\n");
    exit(1);
}

foreach ($results as $resultado) {
    printf("%-42s %-7s %s\n", $resultado['id'], $resultado['status'], $resultado['detail']);
}

$expectedIds = [
    'CONS-001_commit_propio_servicio',
    'CONS-002_commit_externo_exitoso',
    'CONS-003_rollback_externo',
    'CONS-004_fallo_historial_propio',
    'CONS-005_fallo_historial_externo',
    'CONS-006_notificacion_commit_propio',
    'CONS-007_notificacion_commit_externo',
    'CONS-008_sin_notificacion_rollback_externo',
    'CONS-009_fallo_correo_post_commit',
    'CONS-010_idempotente_sin_notificacion',
    'CONS-011_tarea_vinculada_autorizada',
    'CONS-012_tarea_vinculada_no_autorizada',
    'CONS-013_actor_o_contexto_falsificado',
    'CONS-014_transiciones_concurrentes',
    'CONS-015_fechas_historial_consistentes',
    'CONS-016_sin_escrituras_helpdesk',
];
$ids = array_map(static fn(array $resultado): string => (string) $resultado['id'], $results);
if ($ids !== $expectedIds) {
    fwrite(STDERR, "CONSISTENCY_IDS_MISMATCH\n");
    exit(1);
}

$fallos = count(array_filter($results, static fn(array $resultado): bool => $resultado['status'] === 'FAIL'));
$bloqueos = count(array_filter($results, static fn(array $resultado): bool => $resultado['status'] === 'BLOCKED'));
if ($fallos > 0 || $bloqueos > 0) {
    printf("CONSISTENCY_REGRESSION_FAILED tests=16 fail=%d blocked=%d results=%s\n", $fallos, $bloqueos, $resultPath);
    exit(1);
}

printf("CONSISTENCY_REGRESSION_OK tests=16 results=%s\n", $resultPath);
