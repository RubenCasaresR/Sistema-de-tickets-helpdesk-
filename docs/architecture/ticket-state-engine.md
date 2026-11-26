# Motor centralizado de estados de tickets

## 1. Estado y alcance

Este documento describe la implementación de la Fase 1B y su revisión 1B.2 en la fuente aislada `dev-repo`. El cambio centraliza las transiciones de `tickets.estado` en `includes/ticket_state_service.php`, sin modificar el esquema, las migraciones 008/009, la base original ni producción. Las suites `STATE-001..STATE-026` y `CONS-001..CONS-016` se ejecutan contra `helpdesk_v2_dev` y cerraron con 26 PASS y 16 PASS respectivamente.

La Fase 1B no redefine la política funcional del HelpDesk. Conserva la matriz de transiciones observada en la aplicación y añade las protecciones necesarias para que las escrituras sean autorizadas, atómicas, trazables e idempotentes. Una matriz más restrictiva requiere una tarea funcional autorizada.

## 2. Componentes

| Componente | Responsabilidad |
| --- | --- |
| `includes/ticket_state_service.php` | Único motor para cambiar el estado de un ticket, validar al actor, aplicar fechas, registrar historial y coordinar la transacción. |
| `conexion.php` | Envoltorio compatible `cambiarEstadoTicket()` y callback de notificación posterior al commit. |
| `ajax_actualizar_estado.php` | Adaptador AJAX para staff; valida entrada, CSRF y delega en el envoltorio. |
| `ver_ticket.php` | Cambio manual de staff, avance automático por comentario, primera respuesta pública y notificación de tareas. |
| `tareas_helper.php` | Envoltorio `sincronizarEstadoTicketDesdeTarea()` para la sincronización tarea-ticket con contexto de tarea. |
| `ajax_tarea_estado.php`, `tarea_form.php`, `tarea_ver.php` | Actualizan la tarea y llaman a la sincronización, con `tarea_id`, dentro de la misma transacción. |
| `crear_ticket.php`, `ajax_split_ticket.php` | Crean tickets con estado inicial `abierto`; son las únicas escrituras directas de `estado` fuera del servicio. |
| `cron_evaluar_sla.php` | Actualiza marcadores SLA y `primera_respuesta_at`; no cambia `tickets.estado` y queda fuera del motor de transiciones. |

## 3. Contrato del servicio

### Métodos públicos

- `cambiarEstado(int $ticketId, string $nuevoEstado, int $usuarioId, array $opciones = []): array`
  - Cambia el estado de un ticket existente.
  - Acepta `origen`, `detalle` y `on_commit` como opciones.
  - Rechaza IDs inválidos, estados fuera del enum, actores inexistentes/inactivos, clientes y cierres por soporte.
- `avanzarAEnProgresoSiAbierto(int $ticketId, int $usuarioId, string $origen = 'comentario'): array`
  - Avanza solo un ticket `abierto` a `en_progreso`.
  - No degrada tickets en otros estados.
- `sincronizarDesdeTarea(int $ticketId, int $usuarioId, string $estadoTarea, ?int $tareaId = null): array`
  - Sincroniza el estado del ticket después de un cambio de tarea.
  - Si recibe `tareaId`, bloquea la tarea y exige que pertenezca al ticket y que su estado coincida con `estadoTarea`; un contexto falso se rechaza.
  - No modifica tickets cerrados.
- `marcarPrimeraRespuesta(int $ticketId, ?string $fecha = null): array`
  - Registra `primera_respuesta_at` solo si está vacío.
  - No sobrescribe una marca anterior.

### Forma de resultado

Las transiciones devuelven un arreglo con `success`, `changed`, `estado_anterior`, `estado_nuevo`, `historial_id` y un resumen del ticket cuando hay cambio. También incluyen `transaction_owner` (`service` o `caller`) y `committed`; una transición externa con cambio agrega `pending_commit => true`. Los rechazos devuelven `success => false` y `error`; los no-ops devuelven `success => true` y `changed => false`. Los errores internos no exponen trazas al cliente y se registran con `error_log`.

## 4. Estados y matriz vigente

Estados de ticket: `abierto`, `en_progreso`, `resuelto`, `cerrado`.

Estados de tarea: `pendiente`, `en_progreso`, `en_revision`, `completada`, `cancelada`.

Matriz objetivo y observada:

| Origen | Destino | Actor | Fechas | Historial | Notificación |
| --- | --- | --- | --- | --- | --- |
| Creación | `abierto` | Cliente/staff autorizado | `fecha_creacion` por valor por defecto; sin cierre ni resolución | Sin evento inicial | No |
| Cualquiera | Mismo estado | Staff activo | Sin cambios | Sin evento | No |
| Cualquiera | `en_progreso` | Staff activo | Limpia cierre y resolución | Sí | Post-commit |
| Cualquiera | `resuelto` | Staff activo | Fija resolución; limpia cierre | Sí | Post-commit |
| Cualquiera | `cerrado` | Solo admin activo | Fija cierre; conserva resolución previa o crea una | Sí | Post-commit |
| `resuelto` o `cerrado` | `abierto` | Staff activo | Limpia cierre y resolución; conserva marcas anteriores en el detalle | Sí | Post-commit |
| `abierto` | `en_progreso` por comentario de staff | Staff activo | Sin fechas de cierre/resolución | Sí | No |
| `abierto` | `en_progreso` por tarea en progreso | Staff activo | Sin fechas de cierre/resolución | Sí | No |
| Ticket abierto con última tarea completada | `resuelto` | Staff activo | Fija resolución | Sí | No |
| `resuelto` | `en_progreso` por tarea | Staff activo | Sin cambio | Sin evento | No |
| `cerrado` | Cualquiera por tarea | Staff activo | Sin cambio | Sin evento | No |
| Cliente o usuario inactivo | Cualquiera | Denegado | Sin cambio | Sin evento | No |

La matriz es permisiva entre estados para staff: no impone una secuencia estricta `abierto -> en_progreso -> resuelto -> cerrado`. Las protecciones activas son el cierre exclusivo de administrador, el bloqueo de clientes, la idempotencia y la protección de tickets cerrados frente a la sincronización automática.

## 5. Autorización

- El servicio consulta el actor en `usuarios` y exige `activo = 1`; no confía en el rol enviado por el cliente.
- Solo `soporte` y `admin` pueden ejecutar transiciones.
- `cerrado` exige rol `admin`; soporte recibe un rechazo explícito.
- Los controladores conservan sus comprobaciones de sesión, rol y CSRF antes de llamar al servicio.
- No existe todavía una comprobación de propiedad o asignación para que soporte mueva cualquier ticket; es un límite conocido de la política actual.

## 6. Fechas

- `fecha_creacion` se establece al crear el ticket y no se modifica en ninguna transición.
- `resuelto` fija `fecha_resolucion` con la hora UTC actual y limpia `fecha_cierre`.
- `cerrado` fija `fecha_cierre`; usa `COALESCE(fecha_resolucion, ahora)` para conservar una resolución previa o crearla si no existía.
- `abierto` y `en_progreso` limpian las fechas de cierre y resolución vigentes. Si existían, el detalle del historial conserva los valores anteriores.
- `primera_respuesta_at` solo se escribe si estaba vacío. En el flujo de comentarios públicos de staff se marca después de insertar el comentario y dentro de la misma transacción externa.
- Las fechas se generan con `gmdate('Y-m-d H:i:s')`; la presentación convierte a la zona local.

## 7. Transacciones y concurrencia

- Cada transición bloquea la fila del ticket con `SELECT ... FOR UPDATE` antes de decidir.
- Si el servicio inicia la transacción, actualiza el ticket e inserta `ticket_historial` dentro de la misma transacción y confirma al final.
- Si ya existe una transacción externa, el servicio no confirma ni revierte por sí mismo; el llamador conserva la responsabilidad del commit o rollback. Un fallo interno se propaga al llamador y no se convierte en un falso éxito.
- Una transición externa exitosa con cambio no ejecuta `on_commit`; el callback queda en `notificacionesPendientes` hasta que el llamador invoque `ejecutarNotificacionesPendientes()` después de confirmar.
- Si el llamador revierte, debe invocar `descartarNotificacionesPendientes()` o ejecutar el finalizador; el finalizador comprueba el estado actual y omite callbacks de transiciones no confirmadas.
- Un fallo al insertar historial revierte la transacción propia o se propaga dentro de la transacción externa; en ningún caso se ejecuta la notificación post-commit.
- Repetir el mismo estado devuelve `changed => false` y no genera historial, notificación ni altera fechas.
- Dos procesos concurrentes sobre el mismo ticket producen un solo cambio efectivo y un solo evento de historial.
- No hay reintento automático ante deadlocks; el llamador recibe un error interno y debe reintentar la operación completa.

## 8. Historial

Cada transición efectiva inserta en `ticket_historial`:

- `ticket_id` del ticket afectado.
- `usuario_id` del actor autenticado.
- `accion = 'estado'`.
- `detalle` con el estado nuevo y el origen.
- Cuando una reapertura limpia fechas, el detalle incluye `cierre previo` y `resolucion previa`.

La creación inicial no inserta historial; el primer evento corresponde a la primera transición efectiva. La suite estatal verifica actor, acción, estado nuevo, origen y conservación de fechas anteriores en el texto.

## 9. Notificaciones

- `cambiarEstadoTicket()` registra un callback `on_commit` que envía la notificación al creador del ticket.
- El callback se ejecuta únicamente después del commit y solo cuando hubo un cambio efectivo.
- Un fallo del correo se registra y no revierte el estado ni el historial.
- En una transacción externa, el callback queda en cola; `ejecutarNotificacionesPendientes()` lo ejecuta después del commit y omite el envío si el ticket ya no está en el estado esperado o si el evento de historial asociado ya no es el último cambio de estado. `descartarNotificacionesPendientes()` limpia la cola tras un rollback.
- El finalizador no se ejecuta mientras la transacción externa siga abierta. Si el llamador no lo invoca, la notificación no se envía; es una obligación explícita del contrato. La cola vive en memoria y no persiste entre procesos.
- Las tareas no generan notificación de cambio de estado.
- Las pruebas usan callbacks simulados o correo deshabilitado; no se envía correo real.

## 10. Integración con tareas

- Los tres puntos de cambio de tarea actualizan la tarea y el historial de la tarea.
- Después, dentro de la misma transacción, llaman a `sincronizarDesdeTarea()` con el `tarea_id` afectado.
- El servicio bloquea la tarea y verifica que pertenezca al ticket y que su estado coincida con el estado reportado; si no, rechaza la sincronización.
- Una tarea `en_progreso` mueve un ticket `abierto` a `en_progreso`.
- Una tarea `completada` resuelve el ticket solo si no quedan tareas no completadas/no canceladas.
- Una tarea no reabre un ticket cerrado ni degrada un ticket resuelto.
- Si la sincronización devuelve error, el adaptador revierte también el cambio de la tarea y su historial.
- No se notifica al creador por cambios originados desde tareas.

## 11. Riesgos y decisiones pendientes

- La matriz permite saltos directos y no implementa una secuencia estricta por rol.
- Soporte puede operar sobre tickets no asignados; no hay autorización por propiedad. Los cambios de tarea siguen la misma política de staff.
- La sincronización automática puede resolver un ticket desde una tarea aunque el actor no sea el asignado.
- No hay reintento automático de deadlocks.
- La primera respuesta se marca en el flujo de comentarios de staff y también mediante el cron SLA; el cron no pasa por el servicio de estados.
- La creación inicial sigue siendo un `INSERT` directo en `crear_ticket.php` y en `ajax_split_ticket.php`; ambos fijan `abierto` y no generan historial inicial.
- `cron_evaluar_sla.php` actualiza marcadores SLA y `primera_respuesta_at` sin transacción; no cambia `tickets.estado`.
- El envoltorio `cambiarEstadoTicket()` no está diseñado para transacciones externas: crea un servicio local y no expone su cola de notificaciones. Los flujos externos deben usar `TicketStateService` directamente y finalizar la cola.
- Si un llamador externo no descarta ni ejecuta la cola, la notificación permanece en memoria hasta el final del proceso; el finalizador omite eventos revertidos mediante la verificación del historial, pero el contrato sigue exigiendo finalizar o descartar la cola tras cada transacción externa.
- La cola de notificaciones externas no se persiste: un reinicio del proceso pierde los envíos pendientes. Los flujos actuales no usan transacciones externas para notificar cambios manuales.
- La Fase 1B no cambia la base ni el esquema; `fecha_resolucion` depende de la migración 008 ya validada en aislamiento.
- La CSP y el SSO conservan riesgos residuales de 0D ajenos a este motor.

## 12. Rollback

El motor no modifica el esquema. Para revertir la Fase 1B se deben restaurar únicamente los archivos de la integración desde el respaldo privado verificado o desde una revisión autorizada:

- `includes/ticket_state_service.php`
- `conexion.php`
- `crear_ticket.php` si se revierte su ajuste asociado
- `ver_ticket.php`
- `ajax_tarea_estado.php`, `tarea_form.php`, `tarea_ver.php` y `tareas_helper.php`
- `ajax_actualizar_estado.php` si corresponde a la integración
- `scripts/state/run_state_regression.php`
- `scripts/state/run_consistency_regression.php`

No se debe ejecutar un rollback destructivo ni eliminar datos. La base original y `helpdesk` no forman parte del alcance de este rollback.

## 13. Evidencia

- Suites: `scripts/state/run_state_regression.php` y `scripts/state/run_consistency_regression.php`.
- Resultados: `STATE-001..STATE-026` con 26 PASS y `CONS-001..CONS-016` con 16 PASS en `helpdesk_v2_dev`.
- Documento de pruebas: `docs/testing/ticket-state-regression.md`.
- Revisión de consistencia: `docs/testing/phase-1b-consistency-review.md`.
- Informe de cierre 1B: `docs/testing/phase-1b-final-report.md`.
