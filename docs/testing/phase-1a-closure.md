# Cierre técnico — Fase 1A

## 1. Decisión

Fase 1A queda técnicamente validada y lista para aceptación formal. No se declara aceptación formal ni autorización de despliegue; esas decisiones requieren revisión y aprobación explícita.

## 2. Alcance cerrado

- Migración 008 aplicada y validada solo en bases de prueba.
- Respaldo post-008 restaurado en `helpdesk_phase1a_restore` y verificado estructural, funcional y documentalmente.
- Migración 009 creada y aplicada para eliminar únicamente el índice no único redundante `ticket_split.comentario_id`.
- Convergencia de las cinco bases autorizadas en 70 índices, 11 migraciones, 22 tablas, 129 columnas, 28 FKs y 1 trigger.
- Regresión final de 31 pruebas: 28 PASS, 1 KNOWN BUG y 2 BLOCKED.
- Base original `helpdesk` intacta y sin `tickets.fecha_resolucion`.

## 3. Evidencia principal

- `docs/migrations/008-schema-reconciliation.md`.
- `docs/migrations/009-normalize-schema-indexes.md`.
- `docs/testing/phase-1a-results.md`.
- `docs/runbooks/backup-restore.md`.
- `%LOCALAPPDATA%\HelpDesk\test-env\tests\smoke-results.json`.
- `%LOCALAPPDATA%\HelpDesk\test-env\tests\smoke-results-phase0b-baseline.json`.
- `%LOCALAPPDATA%\HelpDesk\test-env\tests\phase1a-final-validation-*.json`.
- `%LOCALAPPDATA%\HelpDesk\test-env\tests\phase1a-final-compare-*.json`.

## 4. Restauración

- Base: `helpdesk_phase1a_restore`, creada solo tras confirmar ausencia.
- Fuente: `helpdesk_v2_dev-after-008-20261118-132634.sql`, 41816 bytes, SHA-256 `F91979DE6BCA04B1037221F8E7CEE07D211AB4BF50520EF72FB7028B6F33F012`.
- Importación con cliente nativo, sin `--force`, sin `CREATE DATABASE`/`USE`.
- Verificación previa a 009: 22 tablas, 129 columnas, 71 índices, 28 FKs, 1 trigger, 10 migraciones; 8 tickets, 3 resoluciones, 6 primeras respuestas; 0 huérfanos y secuencia 8.
- Aplicación aislada: login admin, panel y estadísticas respondieron 200; SMTP bloqueado.
- Tras 009: 70 índices y 11 migraciones, con los datos del respaldo intactos.

## 5. Índices y esquema

- `ticket_split.comentario_id` no único era redundante con `uq_ticket_split_comentario`.
- La FK `ticket_split_ibfk_3` queda cubierta por el índice único.
- 009 no deshabilitó comprobaciones de FKs y no eliminó el índice único.
- Todas las bases autorizadas convergen en 70 índices.
- Diferencia residual no funcional: orden de columnas de `usuarios` entre fresh y las bases restauradas.

## 6. Regresión

- 31 pruebas: 28 PASS, 1 KNOWN BUG y 2 BLOCKED.
- Entrada permanente de regresión: `scripts/phase1a/run_phase1a_regression.ps1`, que exige 31/28/1/2.
- PASS adicionales de Fase 1A: resolución, sincronización tarea-ticket, cron SLA, rutas sensibles, archivo aislado e integridad original.
- KNOWN BUG: `registro_usuario` por `validarPoliticaPassword()` no definida.
- BLOCKED: aprobación y login posterior mientras falle el registro.
- No se corrigieron bugs fuera del alcance ni se alteró la lógica de estados/tareas/SLA.

## 7. Base original

- 22 tablas, 128 columnas, 69 índices, 28 FKs, 1 trigger y 9 migraciones.
- 4 tickets, 7 usuarios, 4 comentarios y 36 eventos de historial.
- `tickets.fecha_resolucion` ausente.
- No se ejecutó 008/009 ni ninguna escritura intencional; la comprobación de integridad de la regresión es PASS.

## 8. Elementos fuera de alcance

- Aplicar migraciones a `helpdesk` o producción.
- Corregir el bug de registro y los hallazgos de seguridad.
- Cambiar la lógica funcional de tickets, tareas, SLA o estados.
- Endurecer `migrate.php`; solo existe la propuesta documentada.
- Commits, push, despliegues o inicio de Fase 1B.
- Borrar o recrear bases, respaldos o el entorno aislado.

## 9. Riesgos y aprobaciones pendientes

- Aceptación formal de Fase 1A.
- Aceptación del KNOWN BUG de registro y de los BLOCKED asociados.
- Aceptación del orden de columnas residual o autorización de una migración separada.
- Aprobación de retención, acceso y borrado seguro de respaldos.
- Autorización explícita para producción y para el endurecimiento del runner.

## 10. Declaración

La evidencia disponible respalda el cierre técnico de Fase 1A. No se ha aplicado ningún cambio a la base original ni a producción.

FASE 1A — VALIDADA TÉCNICAMENTE Y LISTA PARA ACEPTACIÓN FORMAL.

## 11. Addendum — reparación aislada del registro (2026-11-23)

- El resultado histórico de la sección 6 se conserva como evidencia de Fase 1A y no se reescribe.
- En una fuente aislada fuera del document root se corrigió `validarPoliticaPassword()` y el flujo de registro se validó con REG-001..REG-015: 15 PASS.
- El smoke de 31 identificadores quedó en 31 PASS; la línea base se actualizó a PASS para registro, aprobación y login posterior. Seguridad conserva 12 PASS.
- La base original `helpdesk` permaneció intacta. La corrección no se ha sincronizado con la app activa, el repositorio activo ni producción.
- La aceptación formal y cualquier sincronización o despliegue siguen requiriendo autorización expresa.
