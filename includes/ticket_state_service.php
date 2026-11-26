<?php

class TicketStateService
{
    public const ESTADOS = ['abierto', 'en_progreso', 'resuelto', 'cerrado'];
    public const ESTADOS_TAREA = ['pendiente', 'en_progreso', 'en_revision', 'completada', 'cancelada'];

    private PDO $pdo;
    private array $notificacionesPendientes = [];

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function cambiarEstado(int $ticketId, string $nuevoEstado, int $usuarioId, array $opciones = []): array
    {
        if ($ticketId <= 0) {
            return $this->fallo('Ticket no encontrado.');
        }
        if (!in_array($nuevoEstado, self::ESTADOS, true)) {
            return $this->fallo('Estado invalido.');
        }

        $actor = $this->obtenerActor($usuarioId);
        if ($actor === null) {
            return $this->fallo('Usuario no autorizado.');
        }
        if (!$this->esStaff($actor['rol'])) {
            return $this->fallo('No tienes permisos para esta accion.');
        }
        if ($nuevoEstado === 'cerrado' && $actor['rol'] !== 'admin') {
            return $this->fallo('Solo administradores pueden cerrar tickets.');
        }

        $origen = (string) ($opciones['origen'] ?? 'manual');
        $detalle = isset($opciones['detalle']) ? (string) $opciones['detalle'] : null;
        $onCommit = $opciones['on_commit'] ?? null;
        $callback = is_callable($onCommit) ? $onCommit : null;

        return $this->ejecutarTransaccion(function () use ($ticketId, $nuevoEstado, $actor, $origen, $detalle): array {
            $ticket = $this->bloquearTicket($ticketId);
            if ($ticket === null) {
                return $this->fallo('Ticket no encontrado.');
            }

            if ($ticket['estado'] === $nuevoEstado) {
                return $this->sinCambios($ticket);
            }

            return $this->aplicarTransicion($ticket, $nuevoEstado, $actor, $origen, $detalle);
        }, $callback);
    }

    public function avanzarAEnProgresoSiAbierto(int $ticketId, int $usuarioId, string $origen = 'comentario'): array
    {
        if ($ticketId <= 0) {
            return $this->fallo('Ticket no encontrado.');
        }

        $actor = $this->obtenerActor($usuarioId);
        if ($actor === null) {
            return $this->fallo('Usuario no autorizado.');
        }
        if (!$this->esStaff($actor['rol'])) {
            return $this->fallo('No tienes permisos para esta accion.');
        }

        return $this->ejecutarTransaccion(function () use ($ticketId, $actor, $origen): array {
            $ticket = $this->bloquearTicket($ticketId);
            if ($ticket === null) {
                return $this->fallo('Ticket no encontrado.');
            }
            if ($ticket['estado'] !== 'abierto') {
                return $this->sinCambios($ticket);
            }

            return $this->aplicarTransicion(
                $ticket,
                'en_progreso',
                $actor,
                $origen,
                'Estado cambiado a en_progreso (staff comento)'
            );
        });
    }

    public function sincronizarDesdeTarea(int $ticketId, int $usuarioId, string $estadoTarea, ?int $tareaId = null): array
    {
        if ($ticketId <= 0) {
            return $this->fallo('Ticket no encontrado.');
        }
        if (!in_array($estadoTarea, self::ESTADOS_TAREA, true)) {
            return $this->fallo('Estado de tarea invalido.');
        }
        if ($tareaId !== null && $tareaId <= 0) {
            return $this->fallo('Contexto de tarea invalido.');
        }

        $actor = $this->obtenerActor($usuarioId);
        if ($actor === null) {
            return $this->fallo('Usuario no autorizado.');
        }
        if (!$this->esStaff($actor['rol'])) {
            return $this->fallo('No tienes permisos para esta accion.');
        }

        return $this->ejecutarTransaccion(function () use ($ticketId, $actor, $estadoTarea, $tareaId): array {
            if ($tareaId !== null) {
                $stmt = $this->pdo->prepare('SELECT ticket_id, estado FROM tareas WHERE id = :id FOR UPDATE');
                $stmt->execute([':id' => $tareaId]);
                $tareaContexto = $stmt->fetch();
                if (!$tareaContexto
                    || (int) $tareaContexto['ticket_id'] !== $ticketId
                    || (string) $tareaContexto['estado'] !== $estadoTarea
                ) {
                    return $this->fallo('Contexto de tarea invalido.');
                }
            }

            $ticket = $this->bloquearTicket($ticketId);
            if ($ticket === null) {
                return $this->fallo('Ticket no encontrado.');
            }
            if ($ticket['estado'] === 'cerrado') {
                return $this->sinCambios($ticket);
            }

            if ($estadoTarea === 'completada') {
                $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM tareas WHERE ticket_id = :ticket_id AND estado NOT IN ('completada', 'cancelada')");
                $stmt->execute([':ticket_id' => $ticketId]);
                if ((int) $stmt->fetchColumn() > 0) {
                    return $this->sinCambios($ticket);
                }
                if ($ticket['estado'] === 'resuelto') {
                    return $this->sinCambios($ticket);
                }

                return $this->aplicarTransicion(
                    $ticket,
                    'resuelto',
                    $actor,
                    'tarea',
                    'Estado sincronizado a resuelto desde tareas vinculadas'
                );
            }

            if ($estadoTarea === 'en_progreso' && $ticket['estado'] === 'abierto') {
                return $this->aplicarTransicion(
                    $ticket,
                    'en_progreso',
                    $actor,
                    'tarea',
                    'Estado sincronizado a en_progreso desde tarea vinculada'
                );
            }

            return $this->sinCambios($ticket);
        });
    }

    public function recalcularEstadoDesdeTareas(int $ticketId, int $usuarioId, string $origen = 'tarea'): array
    {
        if ($ticketId <= 0) {
            return $this->fallo('Ticket no encontrado.');
        }

        $actor = $this->obtenerActor($usuarioId);
        if ($actor === null) {
            return $this->fallo('Usuario no autorizado.');
        }
        if (!$this->esStaff($actor['rol'])) {
            return $this->fallo('No tienes permisos para esta accion.');
        }

        return $this->ejecutarTransaccion(function () use ($ticketId, $actor, $origen): array {
            $ticket = $this->bloquearTicket($ticketId);
            if ($ticket === null) {
                return $this->fallo('Ticket no encontrado.');
            }
            if ($ticket['estado'] === 'cerrado' || $ticket['estado'] === 'resuelto') {
                return $this->sinCambios($ticket);
            }

            $stmt = $this->pdo->prepare("
                SELECT COUNT(*) AS total,
                       SUM(CASE WHEN estado NOT IN ('completada', 'cancelada') THEN 1 ELSE 0 END) AS activas
                FROM tareas
                WHERE ticket_id = :ticket_id
            ");
            $stmt->execute([':ticket_id' => $ticketId]);
            $conteo = $stmt->fetch();
            $total = (int) ($conteo['total'] ?? 0);
            $activas = (int) ($conteo['activas'] ?? 0);

            if ($total <= 0 || $activas > 0) {
                return $this->sinCambios($ticket);
            }

            return $this->aplicarTransicion(
                $ticket,
                'resuelto',
                $actor,
                $origen,
                'Estado recalculado a resuelto desde las tareas restantes'
            );
        });
    }

    public function marcarPrimeraRespuesta(int $ticketId, ?string $fecha = null): array
    {
        if ($ticketId <= 0) {
            return $this->fallo('Ticket no encontrado.');
        }

        if ($fecha === null || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $fecha)) {
            $fecha = gmdate('Y-m-d H:i:s');
        }

        $stmt = $this->pdo->prepare('UPDATE tickets SET primera_respuesta_at = :fecha WHERE id = :id AND primera_respuesta_at IS NULL');
        $stmt->execute([':fecha' => $fecha, ':id' => $ticketId]);

        return [
            'success' => true,
            'changed' => $stmt->rowCount() > 0,
            'primera_respuesta_at' => $fecha,
        ];
    }

    public function ejecutarNotificacionesPendientes(): array
    {
        if ($this->pdo->inTransaction()) {
            return ['success' => false, 'error' => 'La transaccion externa sigue abierta.'];
        }

        $pendientes = $this->notificacionesPendientes;
        $this->notificacionesPendientes = [];
        $enviadas = 0;
        $omitidas = 0;
        $fallidas = 0;

        foreach ($pendientes as $pendiente) {
            $ticketId = (int) ($pendiente['ticket_id'] ?? 0);
            $estadoEsperado = (string) ($pendiente['estado_esperado'] ?? '');
            $historialId = (int) ($pendiente['historial_id'] ?? 0);
            $stmt = $this->pdo->prepare('SELECT estado FROM tickets WHERE id = :id');
            $stmt->execute([':id' => $ticketId]);
            $estadoActual = $stmt->fetchColumn();
            if ($estadoActual === false || (string) $estadoActual !== $estadoEsperado) {
                $omitidas++;
                continue;
            }
            if ($historialId > 0) {
                $stmt = $this->pdo->prepare('SELECT id FROM ticket_historial WHERE ticket_id = :ticket_id AND accion = :accion ORDER BY id DESC LIMIT 1');
                $stmt->execute([':ticket_id' => $ticketId, ':accion' => 'estado']);
                if ((int) $stmt->fetchColumn() !== $historialId) {
                    $omitidas++;
                    continue;
                }
            }

            try {
                $pendiente['callback']($pendiente['resultado']);
                $enviadas++;
            } catch (Throwable $e) {
                $fallidas++;
                error_log('TicketStateService: fallo posterior al commit externo: ' . $e->getMessage());
            }
        }

        return [
            'success' => $fallidas === 0,
            'enviadas' => $enviadas,
            'omitidas' => $omitidas,
            'fallidas' => $fallidas,
        ];
    }

    public function descartarNotificacionesPendientes(): int
    {
        $cantidad = count($this->notificacionesPendientes);
        $this->notificacionesPendientes = [];
        return $cantidad;
    }

    public function tieneNotificacionesPendientes(): bool
    {
        return !empty($this->notificacionesPendientes);
    }

    private function aplicarTransicion(array $ticket, string $nuevoEstado, array $actor, string $origen, ?string $detalle): array
    {
        $ahora = gmdate('Y-m-d H:i:s');

        if ($nuevoEstado === 'cerrado') {
            $stmt = $this->pdo->prepare('
                UPDATE tickets
                SET estado = :estado, fecha_cierre = :ahora_cierre, fecha_resolucion = COALESCE(fecha_resolucion, :ahora_resolucion)
                WHERE id = :id
            ');
            $stmt->execute([
                ':estado' => $nuevoEstado,
                ':ahora_cierre' => $ahora,
                ':ahora_resolucion' => $ahora,
                ':id' => (int) $ticket['id'],
            ]);
        } elseif ($nuevoEstado === 'resuelto') {
            $stmt = $this->pdo->prepare('
                UPDATE tickets
                SET estado = :estado, fecha_resolucion = :ahora, fecha_cierre = NULL
                WHERE id = :id
            ');
            $stmt->execute([':estado' => $nuevoEstado, ':ahora' => $ahora, ':id' => (int) $ticket['id']]);
        } else {
            $stmt = $this->pdo->prepare('
                UPDATE tickets
                SET estado = :estado, fecha_cierre = NULL, fecha_resolucion = NULL
                WHERE id = :id
            ');
            $stmt->execute([':estado' => $nuevoEstado, ':id' => (int) $ticket['id']]);
        }

        if ($stmt->rowCount() !== 1) {
            return $this->fallo('No se pudo actualizar el estado del ticket.');
        }

        $detalle = $detalle ?? "Estado cambiado a {$nuevoEstado} desde {$ticket['estado']} ({$origen})";
        if ($nuevoEstado === 'abierto' || $nuevoEstado === 'en_progreso') {
            if (!empty($ticket['fecha_cierre'])) {
                $detalle .= "; cierre previo: {$ticket['fecha_cierre']}";
            }
            if (!empty($ticket['fecha_resolucion'])) {
                $detalle .= "; resolucion previa: {$ticket['fecha_resolucion']}";
            }
        }

        $hist = $this->pdo->prepare('
            INSERT INTO ticket_historial (ticket_id, usuario_id, accion, detalle)
            VALUES (:ticket_id, :usuario_id, :accion, :detalle)
        ');
        $hist->execute([
            ':ticket_id' => (int) $ticket['id'],
            ':usuario_id' => (int) $actor['id'],
            ':accion' => 'estado',
            ':detalle' => $detalle,
        ]);

        return [
            'success' => true,
            'changed' => true,
            'estado_anterior' => $ticket['estado'],
            'estado_nuevo' => $nuevoEstado,
            'historial_id' => (int) $this->pdo->lastInsertId(),
            'ticket' => [
                'id' => (int) $ticket['id'],
                'folio' => $ticket['folio'],
                'creador_id' => (int) $ticket['creador_id'],
                'asignado_id' => $ticket['asignado_id'] !== null ? (int) $ticket['asignado_id'] : null,
            ],
        ];
    }

    private function bloquearTicket(int $ticketId): ?array
    {
        $stmt = $this->pdo->prepare('
            SELECT id, folio, estado, creador_id, asignado_id, fecha_cierre, fecha_resolucion
            FROM tickets
            WHERE id = :id
            FOR UPDATE
        ');
        $stmt->execute([':id' => $ticketId]);
        $ticket = $stmt->fetch();
        return $ticket ?: null;
    }

    private function obtenerActor(int $usuarioId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, rol, activo FROM usuarios WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $usuarioId]);
        $actor = $stmt->fetch();
        if (!$actor || (int) $actor['activo'] !== 1) {
            return null;
        }
        return $actor;
    }

    private function esStaff(string $rol): bool
    {
        return $rol === 'soporte' || $rol === 'admin';
    }

    private function sinCambios(array $ticket): array
    {
        return [
            'success' => true,
            'changed' => false,
            'estado_anterior' => $ticket['estado'],
            'estado_nuevo' => $ticket['estado'],
            'ticket' => [
                'id' => (int) $ticket['id'],
                'folio' => $ticket['folio'],
                'creador_id' => (int) $ticket['creador_id'],
                'asignado_id' => $ticket['asignado_id'] !== null ? (int) $ticket['asignado_id'] : null,
            ],
        ];
    }

    private function fallo(string $mensaje): array
    {
        return ['success' => false, 'error' => $mensaje];
    }

    private function ejecutarTransaccion(callable $operacion, ?callable $onCommit = null): array
    {
        $propia = !$this->pdo->inTransaction();
        if ($propia) {
            $this->pdo->beginTransaction();
        }

        try {
            $resultado = $operacion();
            $resultado['transaction_owner'] = $propia ? 'service' : 'caller';
            $resultado['committed'] = false;

            if (!empty($resultado['success']) && !empty($resultado['changed'])) {
                if ($propia) {
                    $this->pdo->commit();
                    $resultado['committed'] = true;
                    if ($onCommit !== null) {
                        try {
                            $onCommit($resultado);
                        } catch (Throwable $e) {
                            error_log('TicketStateService: fallo posterior al commit: ' . $e->getMessage());
                        }
                    }
                } else {
                    $resultado['pending_commit'] = true;
                    if ($onCommit !== null) {
                        $this->notificacionesPendientes[] = [
                            'callback' => $onCommit,
                            'resultado' => $resultado,
                            'ticket_id' => (int) ($resultado['ticket']['id'] ?? 0),
                            'estado_esperado' => (string) ($resultado['estado_nuevo'] ?? ''),
                            'historial_id' => (int) ($resultado['historial_id'] ?? 0),
                        ];
                    }
                }
            } elseif ($propia) {
                $this->pdo->commit();
                $resultado['committed'] = true;
            }

            return $resultado;
        } catch (Throwable $e) {
            if ($propia) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                error_log('TicketStateService: transicion revertida: ' . $e->getMessage());
                return $this->fallo('Error interno del servidor.');
            }
            throw $e;
        }
    }
}
