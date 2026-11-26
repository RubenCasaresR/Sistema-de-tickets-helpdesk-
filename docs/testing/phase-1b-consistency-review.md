# Fase 1B.2 — Revisión de consistencia del motor de estados

## 1. Resumen ejecutivo

Se revisó y corrigió el contrato transaccional de `TicketStateService`, la sincronización tarea-ticket y la cola de notificaciones externas. La revisión agregó validación del `tarea_id` contra el ticket y su estado, una cola explícita para callbacks posteriores al commit externo y una verificación de historial que evita notificar transacciones revertidas aunque otra transacción alcance el mismo estado.

La suite `CONS-001..CONS-016` cerró con 16 PASS. Las suites históricas conservaron sus resultados: funcional 31/31, registro 15/15, seguridad 22/22, contraseñas 12/12 y estados 25/25. No se modificaron reglas de negocio, permisos empresariales, esquema, migraciones, base original, app activa ni producción. No se detectaron defectos críticos pendientes en el alcance revisado.

## 2. Estado inicial y final de Git

- Repositorio: `C:\Users\ruben\AppData\Local\HelpDesk\dev-repo`.
- Rama: `fix/auditoria-estabilizacion`.
- HEAD inicial y final: `489b840cc77e5781db6fa31cdca2400541a4a5bd`.
- No se crearon commits, no se cambió de rama, no se reescribió historial y no se descartaron cambios locales.
- El árbol de trabajo conserva cambios no commiteados de 0D, 1B y 1B.2. Los artefactos históricos cuarentenados continúan como eliminaciones no commiteadas.
- No se ejecutaron `git add`, `commit`, `push`, `merge`, `rebase` ni despliegues.

### Separación conceptual del árbol

- **0D:** `.htaccess`, `admin/usuario_editar.php`, `admin/usuarios.php`, `descargar_archivo.php`, `eliminar_archivo.php`, `includes/auth_check.php`, `includes/header.php`, `includes/intranet_sso.php`, `includes/password_policy.php`, `login.php`, `perfil.php`, `recuperar.php`, `register.php`, `restablecer.php`, `subir_archivo.php`, `includes/security_headers.php`, `storage/.htaccess`, `uploads/tickets/.htaccess`, scripts de seguridad/registro/contraseñas, documentación 0D y eliminaciones cuarentenadas.
- **1B:** `includes/ticket_state_service.php`, `conexion.php`, `crear_ticket.php`, `ver_ticket.php`, `ajax_actualizar_estado.php`, `ajax_tarea_estado.php`, `tarea_form.php`, `tarea_ver.php`, `tareas_helper.php`, `scripts/state/run_state_regression.php` y documentación 1B.
- **1B.2:** endurecimiento transaccional del servicio, contexto de tarea en los tres adaptadores, `scripts/state/run_consistency_regression.php` y este informe.
- **Compartidos:** `AGENTS.md` y `docs/roadmap.md` contienen estado de 0D, 1B y 1F; no deben prepararse completos sin separar los hunks. `docs/testing/phase-1f-final-report.md` y `docs/runbooks/local-testing.md` son cambios previos de 1F/0D ajenos a 1B.2.

### Commits propuestos, no ejecutados

1. `security(0d): endurecer sesiones, uploads, cabeceras y cuarentena`
2. `feat(1b): centralizar transiciones de tickets con historial y notificaciones`
3. `fix(1b.2): validar contexto de tarea y consistencia transaccional`
4. `docs(1b): documentar motor, regresión y revisión de consistencia`

Los cambios compartidos de `AGENTS.md` y `docs/roadmap.md` deben separarse por hunks o incluirse en el commit de documentación, nunca prepararse en bloque junto con 0D.

## 3. Archivos creados en 1B.2

- `scripts/state/run_consistency_regression.php`: suite de consistencia transaccional de 16 casos.
- `docs/testing/phase-1b-consistency-review.md`: este informe.
- Resultados generados fuera del repositorio: `test-env\tests\consistency-results.json`.

## 4. Archivos modificados en 1B.2

- `includes/ticket_state_service.php`: estados de transacción, cola de notificaciones externas, verificación de historial y contexto de tarea.
- `tareas_helper.php`: envoltorio con `tarea_id` opcional.
- `ajax_tarea_estado.php`, `tarea_form.php`, `tarea_ver.php`: envían el `tarea_id` afectado a la sincronización.
- `docs/architecture/ticket-state-engine.md`: contrato, transacciones, notificaciones, tareas, riesgos y evidencia.
- `docs/testing/ticket-state-regression.md`: suite de consistencia y criterios.
- `AGENTS.md` y `docs/roadmap.md`: estado, pruebas y límites conocidos.
- Copia aislada: los archivos de integración se sincronizaron con `test-env\app`; la suite se ejecutó contra esa copia.

No se modificaron los informes históricos de fases anteriores ni se alteraron las migraciones 008/009.

## 5. Respaldos generados y verificados

No se generó un respaldo nuevo de base de datos en 1B.2 porque no se escribieron datos ni esquema en `helpdesk`, `source` ni producción. Se conserva el respaldo privado verificado de 0D:

- Ruta: `C:\Users\ruben\AppData\Local\HelpDesk\backups\0d-pre-20261124-121506`.
- Cuarentena: `C:\Users\ruben\AppData\Local\HelpDesk\quarantine\0d-20261124`.
- Verificación previa: `Differences : 0` y `BACKUP_HASH_VERIFIED`.

No se restauró ni se recreó ninguna base durante 1B.2.

## 6. Estado del entorno aislado

- App: `C:\Users\ruben\AppData\Local\HelpDesk\test-env\app`.
- Router: `test-env\router.php`.
- URL: `http://127.0.0.1:8099`.
- Base: `helpdesk_v2_dev`, con `APP_ENV=testing`.
- Servidor de pruebas: PID 10928, ya existente antes de 1B.2; no se inició ni se detuvo un servidor nuevo en esta ejecución.
- Las suites se ejecutaron en secuencia porque comparten usuarios y sesión.
- Los fixtures sintéticos se eliminaron al finalizar; la verificación posterior no encontró usuarios, tickets, tareas ni historial `CONS-*`.

## 7. Procedimiento de restauración

No hubo cambios de datos ni de esquema que restaurar. El rollback de código de 1B/1B.2 consiste en restaurar los archivos de integración desde el respaldo privado verificado o desde una revisión autorizada:

- `includes/ticket_state_service.php`
- `conexion.php`
- `crear_ticket.php`
- `ver_ticket.php`
- `ajax_tarea_estado.php`, `tarea_form.php`, `tarea_ver.php` y `tareas_helper.php`
- `ajax_actualizar_estado.php` si se revierte la integración completa
- `scripts/state/run_state_regression.php` y `scripts/state/run_consistency_regression.php`

No se debe ejecutar un rollback destructivo, borrar datos ni recrear bases aisladas sin autorización.

## 8. Resultados de validaciones

| Validación | Resultado |
| --- | --- |
| Regresión funcional | 31/31 PASS, `REGRESSION_OK ids=31` |
| Registro | 15/15 PASS |
| Seguridad | 22/22 PASS |
| Contraseñas | 12/12 PASS |
| Estados | 25/25 PASS |
| Consistencia | 16/16 PASS |
| PHP lint | 25 archivos modificados/nuevos, 0 errores |
| Composer | `composer.json` válido; avisos preexistentes de lock/licencia, sin actualizar dependencias |
| Git diff check | `GIT_DIFF_CHECK_OK`; solo avisos de normalización LF/CRLF |
| Hash 008 | `D894FE663B6146BB727E42FF468E38A6F0C82418BF52FEDE611277837CCF9A15` |
| Hash 009 | `85C264F75EAB6FE1013CA7B96B02CD07E4741FA3E31713F8737A22D2FCF1B2FA` |
| App aislada | 9/9 archivos de integración coinciden entre `dev-repo` y `test-env` |
| Escrituras directas de estado | Solo el servicio y las creaciones iniciales de `crear_ticket.php` y `ajax_split_ticket.php` |

La salida de las suites incluye avisos ambientales de SNMP y sesión del PHP local; no son fallos. Los códigos de salida de las suites fueron `0`.

## 9. Contrato transaccional verificado

- Una transacción iniciada por el servicio se confirma una sola vez y reporta `transaction_owner=service` y `committed=true`.
- Una transacción externa no se confirma ni se revierte unilateralmente; reporta `transaction_owner=caller`, `committed=false` y `pending_commit=true` cuando hay cambio.
- Un fallo de historial dentro de una transacción propia revierte estado e historial y no ejecuta el callback.
- Un fallo de historial dentro de una transacción externa se propaga; el llamador conserva el rollback y no se envía la notificación.
- La notificación externa se ejecuta únicamente al invocar `ejecutarNotificacionesPendientes()` después del commit.
- El finalizador omite callbacks de transacciones revertidas mediante la comprobación del estado y de que el evento de historial asociado sea el último cambio de estado; no se notificó una transacción revertida aunque otra posterior alcanzara el mismo estado.
- `descartarNotificacionesPendientes()` limpia la cola cuando el llamador decide no enviarla.
- La repetición al mismo estado no duplica historial ni notificaciones.

## 10. Autorización y contexto de tarea

- Las rutas de tarea revisadas exigen sesión, rol de staff y CSRF.
- El servicio valida el actor activo en la base; no confía en un rol o ID enviado por el cliente.
- La sincronización con `tarea_id` bloquea la tarea y exige que pertenezca al ticket y que su estado coincida con el estado reportado.
- Un cliente, un actor simulado o una tarea vinculada a otro ticket se rechazan sin modificar el ticket ni generar historial.
- No se cambió la política empresarial de alcance: cualquier usuario de soporte puede operar sobre cualquier tarea o ticket. La autorización por propiedad sigue siendo una decisión funcional pendiente.

## 11. Base original y datos

La base original `helpdesk` permaneció intacta. Verificación final:

- 22 tablas base.
- 28 claves foráneas.
- 1 trigger.
- 9 migraciones.
- 4 tickets.
- 7 usuarios.
- 0 archivos de ticket.

No se aplicaron migraciones a `helpdesk` ni a producción. Los conteos no cambiaron durante las suites.

## 12. Riesgos pendientes

- La matriz de transiciones es permisiva y no valida propiedad o asignación para soporte.
- La sincronización desde tareas puede resolver un ticket no asignado al actor.
- `ajax_split_ticket.php` crea tickets con `estado='abierto'` fuera del servicio, como creación inicial.
- La cola de notificaciones externas vive en memoria y no persiste entre procesos ni se reintenta.
- El envoltorio `cambiarEstadoTicket()` no expone la cola; no debe usarse dentro de una transacción externa.
- No hay reintento automático de deadlocks de MariaDB.
- `cron_evaluar_sla.php` actualiza marcadores SLA y `primera_respuesta_at` fuera del motor, sin cambiar `tickets.estado`.
- Persisten riesgos de 0D ajenos al motor: CSP con `unsafe-inline` y ventana de reutilización de SSO.

## 13. Operaciones que requieren autorización

- Aceptación formal de la Fase 1B/1B.2.
- Commit de los cambios 0D, 1B y 1B.2 existentes.
- Cualquier migración, sincronización con la app activa, despliegue o cambio en producción.
- Refuerzo de la matriz de transiciones o de la autorización por propiedad.
- Recreación o eliminación de bases aisladas, respaldos o cuarentenas.

## 14. Criterios de aprobación

- `STATE-001..STATE-025` con 25 PASS.
- `CONS-001..CONS-016` con 16 PASS.
- Suites históricas sin regresiones.
- Cero escrituras en `helpdesk` durante la validación.
- Migraciones 008/009 sin cambios y sin migraciones nuevas.
- Documentación de arquitectura, regresión y consistencia actualizada.
- Sin commits, push, despliegues ni cambios de permisos no autorizados.

## 15. Estado final

La revisión 1B.2 no encontró problemas críticos en el alcance solicitado. El árbol de trabajo conserva los cambios locales sin commit; la base original, la app activa, `source` y producción permanecen intactas. La aceptación formal, el commit autorizado y cualquier despliegue siguen pendientes de instrucción expresa.

FASE 1B — VALIDADA Y LISTA PARA ACEPTACIÓN FORMAL.
