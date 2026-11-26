# Fase 1B — Informe de cierre del motor de estados

## 1. Resumen ejecutivo

Se implementó y validó técnicamente el motor centralizado de estados de tickets en la fuente aislada `dev-repo`. Las transiciones de `tickets.estado` pasan por `includes/ticket_state_service.php`, que valida al actor, aplica el cierre exclusivo de administrador, bloquea la fila, actualiza fechas e historial en una transacción y difiere las notificaciones al post-commit. La suite estatal `STATE-001..STATE-025` cerró con 25 PASS, y las suites históricas mantuvieron sus resultados: funcional 31/31, registro 15/15, seguridad 22/22 y contraseñas 12/12.

No se modificaron la base original, `helpdesk`, la app activa, `source` ni producción. No se ejecutaron migraciones, cambios de esquema, instalación de dependencias, commits, push, merge ni despliegue. La Fase 1B queda lista para revisión y aceptación formal, no para producción.

## 2. Estado inicial de Git

- Repositorio: `C:\Users\ruben\AppData\Local\HelpDesk\dev-repo`.
- Rama: `fix/auditoria-estabilizacion`.
- HEAD inicial y final: `489b840cc77e5781db6fa31cdca2400541a4a5bd`.
- El árbol ya contenía cambios no commiteados de 0D y de la implementación estatal previa; no se descartó, revirtió ni mezcló ningún cambio.
- No se crearon commits, no se cambió de rama y no se alteró el historial.
- Los artefactos históricos continuaron como eliminaciones no commiteadas y permanecieron en cuarentena privada.

## 3. Archivos creados

- `includes/ticket_state_service.php`: servicio central de transiciones.
- `scripts/state/run_state_regression.php`: suite estatal de 25 casos.
- `docs/architecture/ticket-state-engine.md`: diseño, contrato, matriz y riesgos.
- `docs/testing/ticket-state-regression.md`: ejecución y trazabilidad de STATE-001..STATE-025.
- `docs/testing/phase-1b-final-report.md`: este informe.

## 4. Archivos modificados

Integración del motor:

- `conexion.php`: envoltorio compatible `cambiarEstadoTicket()` y callback de notificación.
- `ver_ticket.php`: cambio manual, avance por comentario y primera respuesta.
- `crear_ticket.php`: ajuste asociado a la creación inicial.
- `ajax_tarea_estado.php`, `tarea_form.php`, `tarea_ver.php`: sincronización dentro de la transacción de tarea.
- `tareas_helper.php`: envoltorio de sincronización tarea-ticket.

Documentación:

- `AGENTS.md`: estado 1B, arquitectura, pruebas, criterios y riesgos.
- `docs/roadmap.md`: nueva sección de Fase 1B.

No se modificaron `sql/migrations/008_reconcile_schema.php` ni `sql/migrations/009_normalize_schema_indexes.php`; sus hashes se verificaron sin cambios.

## 5. Diseño e implementación

El servicio expone:

- `cambiarEstado()`: transición manual validada.
- `avanzarAEnProgresoSiAbierto()`: avance automático por comentario de staff.
- `sincronizarDesdeTarea()`: sincronización desde tareas.
- `marcarPrimeraRespuesta()`: marca idempotente de primera respuesta.

El flujo es: validar entrada y actor, bloquear el ticket con `FOR UPDATE`, comprobar idempotencia, actualizar estado y fechas, insertar historial, confirmar y ejecutar la notificación post-commit. Los errores internos se registran y no exponen trazas al cliente.

La creación inicial de un ticket sigue siendo un `INSERT` directo en `crear_ticket.php` con el valor por defecto `abierto`. No se encontró otro `UPDATE tickets ... SET estado` fuera del servicio y sus envoltorios.

## 6. Matriz de transiciones y permisos

La matriz conserva el comportamiento funcional observado y es permisiva entre estados para staff:

- `soporte` y `admin` pueden mover tickets entre `abierto`, `en_progreso`, `resuelto` y `cerrado`, salvo el cierre.
- Solo `admin` puede cerrar.
- Clientes y usuarios inactivos no pueden cambiar estados.
- El mismo estado es idempotente: no genera historial ni altera fechas.
- Las tareas no reabren tickets cerrados ni degradan tickets resueltos.
- No se implementó una matriz estricta por secuencia ni autorización por propiedad/asignación.

## 7. Fechas e historial

- `fecha_creacion` no se altera en ninguna transición.
- `resuelto` fija `fecha_resolucion` y limpia `fecha_cierre`.
- `cerrado` fija `fecha_cierre` y conserva la resolución previa o crea una.
- `abierto` y `en_progreso` limpian las fechas vigentes; las anteriores quedan en el detalle del historial.
- Cada cambio efectivo inserta `ticket_historial` con ticket, actor, acción `estado` y detalle.
- La primera respuesta solo se escribe si estaba vacía.

## 8. Transacciones y concurrencia

- El bloqueo `FOR UPDATE` serializa cambios sobre el mismo ticket.
- Estado e historial se confirman o revierten juntos.
- Si el servicio encuentra una transacción externa, no confirma ni revierte por sí mismo.
- Un fallo de historial revierte el estado y no ejecuta la notificación.
- La prueba concurrente produjo un solo cambio efectivo y un solo evento de historial.
- No hay reintento automático de deadlocks; el llamador debe reintentar la operación completa.

## 9. Integración tarea-ticket

- Los cambios de tarea se confirman o revierten junto con la sincronización.
- Una tarea `en_progreso` mueve un ticket abierto a `en_progreso`.
- La última tarea completada resuelve el ticket si no quedan tareas pendientes.
- Un ticket cerrado no se reabre y uno resuelto no se degrada por tareas.
- Los cambios originados por tareas no generan notificación de estado al creador.

## 10. Notificaciones y rollback

- La notificación se ejecuta después del commit y solo cuando hubo cambio.
- Un fallo de correo no revierte estado ni historial.
- El fallo de historial ocurre antes del callback y revierte la transición.
- Las pruebas no envían correo real; usan captura local o fallo simulado.
- El rollback de código se documenta por archivos; no se ejecutó un rollback de base de datos porque 1B no cambia el esquema.

## 11. Pruebas estatales

La suite `scripts/state/run_state_regression.php` validó 25 identificadores:

- Creación inicial, transiciones manuales y cierre administrativo.
- Reapertura autorizada y no autorizada.
- Cierre denegado a soporte, ticket inexistente, estado inválido, usuario no autorizado e idempotencia.
- Fechas de creación, resolución y cierre; limpieza y conservación en historial.
- Historial trazable, rollback de historial, primera respuesta y no sobrescritura.
- Sincronización tarea-ticket y protección de cerrados/resueltos.
- Concurrencia, idempotencia y notificación post-commit.

Resultado final: `STATE_REGRESSION_OK tests=25`, 25 PASS, 0 FAIL. La salida incluye avisos de SNMP y sesión del PHP local; no son fallos y el código de salida fue 0.

## 12. Validaciones ejecutadas

| Validación | Resultado |
| --- | --- |
| Regresión funcional | 31/31 PASS, `REGRESSION_OK ids=31` |
| Registro | 15/15 PASS |
| Seguridad | 22/22 PASS |
| Contraseñas | 12/12 PASS |
| Estados | 25/25 PASS |
| PHP lint | Sin errores de sintaxis en los 10 archivos revisados |
| Composer | `composer.json` válido; avisos preexistentes de lock/licencia |
| Git diff check | `GIT_DIFF_CHECK_OK`; solo avisos de normalización LF/CRLF |
| Hashes 008/009 | Sin cambios: `D894FE66...9A15` y `85C264F7...F1B2FA` |
| Hash de app aislada | 8/8 archivos de la integración coinciden entre `dev-repo` y `test-env` |
| Escrituras directas de estado | Solo el servicio, más el `INSERT` inicial documentado |

## 13. Estado del entorno aislado

- App: `C:\Users\ruben\AppData\Local\HelpDesk\test-env\app`.
- Router: `test-env\router.php`.
- URL: `http://127.0.0.1:8099`.
- Base: `helpdesk_v2_dev`, con datos sintéticos y limpieza de fixtures.
- Servidor de pruebas activo con PID 10928.
- Las suites se ejecutaron en secuencia por compartir sesión única.
- La suite estatal exige `APP_ENV=testing` y `DB_NAME=helpdesk_v2_dev`.

## 14. Respaldos y restauración

No se generó un respaldo nuevo en 1B porque no se modificaron datos ni esquema. Se conserva el respaldo privado verificado de 0D:

- Ruta: `C:\Users\ruben\AppData\Local\HelpDesk\backups\0d-pre-20261124-121506`.
- Contenido: 3513 archivos, 537,771,768 bytes.
- Verificación: `Differences : 0`, `BACKUP_HASH_VERIFIED`.
- Cuarentena: `C:\Users\ruben\AppData\Local\HelpDesk\quarantine\0d-20261124`.

No se ejecutó restauración de base de datos en 1B. La restauración de referencia sigue siendo la documentada para 0B/0D; el rollback de 1B es únicamente de archivos y no debe ser destructivo.

## 15. Base original

La base original `helpdesk` permaneció intacta. Verificación final:

- 22 tablas base.
- 28 claves foráneas.
- 1 trigger.
- 9 migraciones.
- 4 tickets.
- 7 usuarios.
- 0 archivos de ticket.

La regresión funcional confirmó `integridad_original` y los conteos base. No se aplicaron migraciones a `helpdesk` ni a producción.

## 16. Riesgos residuales

- Matriz de transiciones permisiva y sin autorización por propiedad para soporte.
- La sincronización de tareas puede resolver tickets no asignados al actor.
- Sin reintento automático de deadlocks.
- Notificaciones de cambios de estado originados por tareas no implementadas.
- Creación inicial fuera del servicio, aunque solo fija el estado por defecto.
- `cron_evaluar_sla.php` actualiza marcadores SLA y primera respuesta fuera del motor; no cambia estado.
- CSP con `unsafe-inline` y replay de SSO dentro de 120 segundos, heredados de 0D.
- Avisos ambientales de SNMP/sesión en la CLI local.

## 17. Operaciones que requieren autorización

- Revisión y aceptación formal de la Fase 1B.
- Commit de los cambios 0D/1B existentes.
- Cualquier migración, sincronización con la app activa, despliegue o cambio en producción.
- Reforzar la matriz de transiciones o la autorización por propiedad.
- Eliminar o recrear bases aisladas o cuarentenas.
- Aplicar cambios de seguridad de 0D a producción.

## 18. Criterios pendientes y estado final

La implementación y las pruebas acordadas están completas en aislamiento. Quedan pendientes la revisión formal, la aceptación, el commit autorizado y cualquier trabajo de 1C o despliegue. El árbol de trabajo conserva los cambios locales; no se han descartado ni commiteado.

Estado final de Git: rama `fix/auditoria-estabilizacion`, HEAD `489b840cc77e5781db6fa31cdca2400541a4a5bd`, cambios 0D/1B no commiteados y documentación 1B sin trackear. No se modificaron la base original, `helpdesk`, la app activa, `source` ni producción.

FASE 1B — MOTOR DE ESTADOS LISTO PARA REVISIÓN
