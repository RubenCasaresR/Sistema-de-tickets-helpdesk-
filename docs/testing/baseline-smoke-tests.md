# Smoke tests de línea base — Fase 0B.2

## 1. Alcance

- Fecha: 2026-11-18.
- Rama: `fix/auditoria-estabilizacion`; commit `a81083b`.
- Base de pruebas: `helpdesk_v2_dev`, restaurada desde el respaldo verificado de Fase 0B.
- Aplicación: copia aislada en `%LOCALAPPDATA%\HelpDesk\test-env\app`.
- Objetivo: comprobar los flujos principales sin modificar `helpdesk`, sin ejecutar la migración 008 y sin corregir bugs.

## 2. Aislamiento aplicado

- Host y base esperados: `127.0.0.1:8099`, `helpdesk_v2_dev`.
- Usuario aislado de aplicación: solo DML sobre `helpdesk_v2_dev`; acceso a `helpdesk` denegado.
- Uploads, sesiones y logs fuera del document root.
- Correo bloqueado y registrado localmente; sin SMTP real.
- SSO deshabilitado; CDNs externos retirados de la copia de pruebas.
- Router de pruebas bloquea `migrate.php`, `database.sql`, `.env`, `secrets`, `storage`, `includes`, `helpers` y archivos sensibles.
- Datos sintéticos; no se usaron datos personales ni credenciales reales.

## 3. Resultados

| Prueba | Estado | Observación |
|---|---|---|
| Login admin | PASS | Sesión administrativa y panel disponibles. |
| Login soporte | PASS | Sesión de soporte y panel disponibles. |
| Login cliente | PASS | Listado de tickets del cliente disponible. |
| Registro de usuario | KNOWN BUG | HTTP 500: `validarPoliticaPassword()` no definida. |
| Aprobación y login posterior | BLOCKED | Bloqueado por el fallo de registro. |
| Creación de ticket | PASS | Folio de prueba generado correctamente. |
| Asignación | PASS | Ticket asignado a soporte de pruebas. |
| Comentario del cliente | PASS | Comentario público guardado. |
| Comentario interno | PASS | Comentario interno guardado. |
| Primera respuesta pública | PASS | `primera_respuesta_at` registrado. |
| Cambio a en progreso | PASS | Estado actualizado. |
| Resolución | KNOWN BUG | Falla por ausencia de `tickets.fecha_resolucion`. |
| Tarea y subtarea | PASS | Creación y persistencia correctas. |
| Cronómetro | PASS | Inicio y detención correctos. |
| Comentario de tarea | PASS | Comentario guardado. |
| Tarea vinculada | PASS | La tarea se crea y queda vinculada. |
| Sincronización tarea-ticket | KNOWN BUG | Completar la tarea devuelve 500; el ticket no se sincroniza. |
| Adjunto | PASS | Archivo guardado fuera del document root. |
| Reportes y CSV | PASS | Vista y exportación disponibles. |
| Logout | PASS | Sesión invalidada y recurso protegido redirigido. |
| Correo | PASS | Entrega bloqueada y registrada localmente. |
| Rutas sensibles | PASS | Respuestas 404 en el router de pruebas. |
| Cron SLA | KNOWN BUG | Código 1: `Unknown column 't.fecha_resolucion'`. |

## 4. Bugs reproducidos

### Registro HTTP 500

- `register.php` llama a `validarPoliticaPassword()` durante el POST.
- La función no existe en la copia de pruebas.
- Efecto: no se puede completar el registro ni probar la aprobación y el login posterior.

### Resolución y sincronización

- `tickets.fecha_resolucion` no existe en `helpdesk_v2_dev`.
- `cambiarEstadoTicket()` y `sincronizarEstadoTicketDesdeTarea()` fallan al intentar usar la columna.
- Al completar la tarea vinculada, la tarea queda `completada` pero el ticket permanece `en_progreso` y la respuesta HTTP es 500.

### Cron SLA

- `cron_evaluar_sla.php` termina con código 1 por `t.fecha_resolucion` ausente.
- No se corrigió ni se ejecutó la migración 008.

## 5. Evidencia

- Resultados: `%LOCALAPPDATA%\HelpDesk\test-env\tests\smoke-results.json`.
- Consola: `%LOCALAPPDATA%\HelpDesk\test-env\tests\smoke-console.log`.
- Log del servidor: `%LOCALAPPDATA%\HelpDesk\test-env\logs\php-server.err.log`.
- Adjuntos: `%LOCALAPPDATA%\HelpDesk\test-env\storage\uploads`.
- Sesiones: `%LOCALAPPDATA%\HelpDesk\test-env\runtime\sessions`.
- Correo bloqueado: `%LOCALAPPDATA%\HelpDesk\test-env\storage\logs\mail-blocked.log`.

## 6. Integridad de la base original

Tras las pruebas, `helpdesk` conserva:

- 22 tablas, 128 columnas, 69 índices, 28 FKs, 1 trigger y 9 migraciones.
- 4 tickets, 7 usuarios, 4 comentarios, 36 eventos de historial y 11 intentos de login.
- 0 archivos, tareas, subtareas, comentarios de tarea y timers.
- `tickets.fecha_resolucion` sigue ausente; no se aplicó ninguna migración.

No se escribió en `helpdesk` ni se modificó el respaldo.

## 7. Límites

- Las pruebas no sustituyen una suite automatizada ni la aceptación formal.
- El registro, la aprobación y el login posterior quedaron bloqueados por el bug reproducido.
- Las pruebas de UI que dependían de librerías CDN retiradas no se evaluaron en navegador.
- No se probaron correos reales, producción ni migraciones.

## 8. Actualización Fase 1A (2026-11-23)

- Aceptación técnica de 0B/0B.2 registrada.
- Las migraciones 008 y 009 se aplicaron después de esta línea base, solo en `helpdesk_v2_dev` y bases sintéticas.
- Se restauró el respaldo post-008 en `helpdesk_phase1a_restore` y se validaron estructura, datos, trigger, migraciones y aplicación aislada.
- 009 normalizó el índice no único redundante; las cinco bases autorizadas quedaron con 70 índices y 11 migraciones.
- Smoke de regresión final: 31 resultados, 28 PASS, 1 KNOWN BUG y 2 BLOCKED.
- `cambio_estado_resuelto`, `tarea_sync_ticket` y `cron_sla` pasaron de KNOWN BUG a PASS.
- Las pruebas `rutas_sensibles`, `archivo_aislado` e `integridad_original` siguen en PASS; la ampliación del smoke quedó en 31 pruebas y su entrada permanente es `scripts/phase1a/run_phase1a_regression.ps1`.
- `registro_usuario` sigue KNOWN BUG y bloquea aprobación/login posterior.
- `helpdesk` permanece intacta y sin `tickets.fecha_resolucion`.
- Evidencia detallada: `docs/testing/phase-1a-results.md` y `docs/testing/phase-1a-closure.md`.
