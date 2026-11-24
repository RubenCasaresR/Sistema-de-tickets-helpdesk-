# Fase 1A — Resultados de migración y regresión

## 1. Resumen ejecutivo

- Aceptación formal de 0B/0B.2 registrada el 2026-11-18; base aislada, restauración y smoke verificados.
- Fase 1A.2 ejecutada solo sobre `helpdesk_v2_dev`, `helpdesk_phase1a_partial`, `helpdesk_phase1a_edge`, `helpdesk_phase1a_fresh` y `helpdesk_phase1a_restore`.
- Migración 008 aplicada y validada; respaldo post-008 restaurado, auditado y probado con una copia aislada de la aplicación.
- Migración 009 aplicada para eliminar solo el índice no único redundante `ticket_split.comentario_id`; todas las bases autorizadas convergen en 70 índices y 11 migraciones.
- Regresión final: 31 pruebas; 28 PASS, 1 KNOWN BUG y 2 BLOCKED.
- La base original `helpdesk` permaneció intacta: 22 tablas, 128 columnas, 69 índices, 28 FKs, 1 trigger, 9 migraciones y los conteos base.
- No se hicieron commits, push ni cambios en producción. Fase 1B, seguridad y aplicación a producción no están autorizadas.

## 2. Estado inicial y final de Git

- Rama: `fix/auditoria-estabilizacion`.
- HEAD: `a81083b`.
- No hay cambios en archivos rastreados; `git diff --stat` queda vacío.
- Archivos no rastreados: `AGENTS.md`, `docs/`, `scripts/phase1a/`, `sql/migrations/008_reconcile_schema.php` y `sql/migrations/009_normalize_schema_indexes.php`.
- No se hizo commit, push, merge, rebase, force-push ni descarte de cambios locales.
- No se modificaron migraciones históricas ni `database.sql`.

## 3. Archivos creados y modificados

### Migraciones

- `sql/migrations/008_reconcile_schema.php` — inmutable; SHA-256 `D894FE663B6146BB727E42FF468E38A6F0C82418BF52FEDE611277837CCF9A15`.
- `sql/migrations/009_normalize_schema_indexes.php` — nueva; SHA-256 `85C264F75EAB6FE1013CA7B96B02CD07E4741FA3E31713F8737A22D2FCF1B2FA`.

### Scripts de validación

- `scripts/phase1a/lib.php` — allowlist de bases, host local, secretos, conexión y CLI.
- `scripts/phase1a/run_migration.php` — ejecución controlada de 008/009 con postcondiciones.
- `scripts/phase1a/run_fresh_install.php` — instalación desde cero con guardas.
- `scripts/phase1a/insert_ticket.php` — folios altos y concurrencia.
- `scripts/phase1a/test_unique_constraints.php` — unicidad y rollback.
- `scripts/phase1a/validate_database.php` — validación permanente de estructura e integridad.
- `scripts/phase1a/compare_schemas.php` — comparación estructural normalizada.
- `scripts/phase1a/run_phase1a_regression.ps1` — entrada permanente de regresión que ejecuta el smoke y exige 31/28/1/2.

### Documentación

- `AGENTS.md`, `docs/roadmap.md`, `docs/audit/baseline.md`.
- `docs/migrations/008-schema-reconciliation.md` y `docs/migrations/009-normalize-schema-indexes.md`.
- `docs/testing/phase-1a-results.md`, `docs/testing/phase-1a-closure.md` y `docs/testing/baseline-smoke-tests.md`.
- `docs/runbooks/local-testing.md`, `docs/runbooks/backup-restore.md`.
- `docs/architecture/migration-runner-hardening.md`.

No se modificaron `migrate.php`, dependencias, lógica de estados/tareas/SLA ni producción.

## 4. Respaldos generados y verificados

- Respaldo original de 0B: `helpdesk_v2_dev-20261118-125944.sql`; SHA-256 `4635c6a0601b25398bc9f99e2439af1800a2de6369cbc9fb1a77793f418615dd`.
- Respaldo pre-008: `helpdesk_v2_dev-before-008-20261118-131307.sql`; 37960 bytes; SHA-256 `8A7428B43BB9E063378F697DE6AA54BDA48B1D7F38B34CE03E917C28F398ABA2`.
- Respaldo post-008: `helpdesk_v2_dev-after-008-20261118-132634.sql`; 41816 bytes; SHA-256 `F91979DE6BCA04B1037221F8E7CEE07D211AB4BF50520EF72FB7028B6F33F012`.
- Respaldo pre-009: `helpdesk_v2_dev-before-009-20261123-110757.sql`; 41816 bytes; SHA-256 `DA3532ED83E9AB2A05F89C49215B18F1C5E1C6C3A3477B816E6CFA5286CA528C`.
- Copia de la base parcial ya migrada: `helpdesk_phase1a_partial-after-008.sql`.
- Todos residen fuera del repositorio y del document root, en `%LOCALAPPDATA%\HelpDesk\test-env\backups`.
- Los respaldos pre-008, post-008 y pre-009 no contienen `CREATE DATABASE` ni `USE`; no se borró ni sobrescribió ninguno.

## 5. Estado del entorno aislado

| Base | Tablas | Columnas | Índices | FKs | Trigger | Migraciones | Tickets | Resoluciones | Primeras respuestas |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| `helpdesk_v2_dev` | 22 | 129 | 70 | 28 | 1 | 11 | 12 | 7 | 10 |
| `helpdesk_phase1a_restore` | 22 | 129 | 70 | 28 | 1 | 11 | 8 | 3 | 6 |
| `helpdesk_phase1a_partial` | 22 | 129 | 70 | 28 | 1 | 11 | 6 | 0 | 4 |
| `helpdesk_phase1a_edge` | 22 | 129 | 70 | 28 | 1 | 11 | 9 | 0 | 4 |
| `helpdesk_phase1a_fresh` | 22 | 129 | 70 | 28 | 1 | 11 | 5 | 0 | 2 |

- `helpdesk_v2_dev` contiene datos sintéticos adicionales del smoke; la secuencia de folios quedó en 12.
- `helpdesk_phase1a_edge` conserva la prueba de folios altos y concurrencia; secuencia `100012`.
- `helpdesk_phase1a_restore` conserva los conteos del respaldo post-008 y secuencia 8.
- El usuario DDL está limitado a las bases de prueba y no tiene acceso a `helpdesk`; el usuario de aplicación tiene DML solo en las bases autorizadas.
- Credenciales en `%LOCALAPPDATA%\HelpDesk\test-env\secrets`, con ACL restringida y sin exposición en este informe.

## 6. Procedimiento de restauración

1. Verificar host local, base destino, hash y tamaño del respaldo; no restaurar sobre `helpdesk`.
2. Confirmar que la base destino no existe y crearla con `utf8mb4`/`utf8mb4_unicode_ci`.
3. Importar con el cliente nativo, sin `--force`, sin `CREATE DATABASE` ni `USE`, y con el usuario limitado a esa base.
4. Verificar tablas, columnas, índices, FKs, trigger, `_migrations`, folios, secuencia y conteos contra el respaldo.
5. Validar la aplicación desde una copia aislada con SMTP bloqueado y archivos sintéticos.
6. Aplicar 009 solo tras validar la restauración y repetir las postcondiciones.
7. Confirmar que `helpdesk_v2_dev`, `helpdesk` y producción no fueron modificadas.

## 7. Resultados de validaciones

- `validate_database.php` terminó con código 0 en las cinco bases, con 22 tablas, 129 columnas, 28 FKs, 1 trigger, 11 migraciones y 70 índices.
- `compare_schemas.php`: `helpdesk_v2_dev` igual a `helpdesk_phase1a_restore`, `helpdesk_phase1a_partial` y `helpdesk_phase1a_edge`.
- `helpdesk_phase1a_fresh` difiere de `helpdesk_v2_dev` únicamente por el orden de columnas de `usuarios`; las columnas, tipos, índices, FKs y trigger son equivalentes. Es una diferencia no funcional documentada como residual.
- `php -l` sin errores en 008, 009, `lib.php`, `run_migration.php`, `validate_database.php` y `compare_schemas.php`, entre otros.
- 008 conserva `tickets.fecha_resolucion`, `tickets.folio VARCHAR(20)`, trigger con padding dinámico, índices únicos y backfill verificable.
- 009 elimina solo la copia no única del índice; la FK `ticket_split_ibfk_3` sigue cubierta por `uq_ticket_split_comentario`.
- Rutas sensibles: `migrate.php`, `database.sql`, `.env`, secrets, storage, includes y helpers respondieron 404.
- Uploads sintéticos aislados; el directorio `uploads` original no recibió el archivo de prueba.
- `composer validate` reporta que el lock está desactualizado respecto de `composer.json`; es una condición preexistente y no se actualizaron dependencias.
- El ruido de MIB/SNMP de PHP CLI no es un error de la aplicación ni de las pruebas.
- Servidor de pruebas usado durante la validación: `127.0.0.1:8099`; detenido al cierre y puertos 8098/8099 verificados cerrados.

## 8. Resultados de regresión

- 31 pruebas: 28 PASS, 1 KNOWN BUG y 2 BLOCKED.
- Entrada permanente: `scripts/phase1a/run_phase1a_regression.ps1`; ejecuta el smoke y valida el total esperado.
- Línea base de 31 pruebas preservada en `%LOCALAPPDATA%\HelpDesk\test-env\tests\smoke-results-phase0b-baseline.json`.
- Resultados actuales en `%LOCALAPPDATA%\HelpDesk\test-env\tests\smoke-results.json`.
- Cambios frente a la línea base:
  - `cambio_estado_resuelto`: KNOWN BUG → PASS.
  - `tarea_sync_ticket`: KNOWN BUG → PASS.
  - `cron_sla`: KNOWN BUG → PASS.
- `tarea_sync_ticket`: tarea vinculada completada; ticket en estado `resuelto` con `fecha_resolucion` no vacía.
- `cron_sla`: `cron_evaluar_sla.php` terminó con código 0 y sin errores de columna.
- `rutas_sensibles`: todas las rutas probadas respondieron 404.
- `archivo_aislado`: el adjunto de prueba quedó en el storage del entorno de pruebas y no en `uploads` original.
- `integridad_original`: `helpdesk` conserva 22 tablas, 28 FKs, 1 trigger, 9 migraciones, 4 tickets, 7 usuarios, 4 comentarios y 36 eventos; `fecha_resolucion` sigue ausente.
- Sigue fallando `registro_usuario` por `validarPoliticaPassword()` no definida (KNOWN BUG).
- Aprobación de usuario y login posterior quedan BLOCKED por el mismo defecto.

## 9. Evidencia de aplicación de 009

- Base canaria `helpdesk_phase1a_edge`: 1 cambio; segunda ejecución sin cambios.
- `helpdesk_v2_dev`: 1 cambio; 70 índices y 11 migraciones.
- `helpdesk_phase1a_partial`: 1 cambio; 70 índices y 11 migraciones.
- `helpdesk_phase1a_fresh`: sin cambios, porque ya tenía el esquema normalizado; 70 índices y 11 migraciones.
- `helpdesk_phase1a_restore`: 1 cambio; 70 índices y 11 migraciones; datos del respaldo intactos.
- Todas las segundas ejecuciones fueron idempotentes; no se deshabilitaron comprobaciones de FKs y no se perdió ninguna fila.
- Evidencias: `phase1a-009-*.log`, `phase1a-009-validation-*.json`, `phase1a-final-validation-*.json` y `phase1a-final-compare-*.json`.

## 10. Folios altos y concurrencia

- `helpdesk_phase1a_edge` conservó la secuencia y generó folios de seis dígitos sin errores.
- Dos procesos concurrentes generaron folios distintos y una secuencia consistente.
- No se reinició ni se redujo `folio_sequence` durante 008, 009 o las pruebas.
- Los folios existentes conservaron su formato y no se duplicaron.

## 11. Backfill de primera respuesta y resolución

- Primera respuesta: solo comentarios públicos de usuarios actualmente `soporte`/`admin`, sin sobrescritura y con fecha no futura.
- Resolución histórica: no se usó `fecha_cierre`, `NOW()` ni inferencias; los tickets heredados sin evidencia siguen con `fecha_resolucion=NULL`.
- 008 no inventó fechas de resolución; 009 no modificó datos.
- El cron y la sincronización tarea-ticket actualizan la fecha solo cuando el flujo lo determina.

## 12. Restricciones únicas

- `password_resets.token` conserva su restricción única.
- `ticket_split.comentario_id` conserva `uq_ticket_split_comentario` como único índice restante sobre esa columna.
- Las pruebas de duplicado fueron rechazadas por la base y el rollback no dejó filas residuales.
- 009 no eliminó el índice único ni ninguna FK.

## 13. Integridad de la base original

La base `helpdesk` fue verificada después de 008, 009, las restauraciones y el smoke:

- 22 tablas, 128 columnas, 69 índices, 28 FKs, 1 trigger y 9 migraciones.
- 4 tickets, 7 usuarios, 4 comentarios y 36 registros de historial.
- `tickets.fecha_resolucion` ausente (0 columnas encontradas).
- No se ejecutó 008/009 ni ninguna escritura intencional sobre la base original.
- La comprobación `integridad_original` de la regresión terminó en PASS.

## 14. Riesgos residuales

- `registro_usuario` sigue con HTTP 500 por `validarPoliticaPassword()` no definida; bloquea aprobación y login posterior.
- La aplicación aún no se ha desplegado en producción y no se ha aplicado ninguna migración a `helpdesk`.
- `migrate.php` no tiene checksums, bloqueo ni guarda de base; el endurecimiento está propuesto en `docs/architecture/migration-runner-hardening.md` y no se aplicó.
- Persiste la diferencia no funcional de orden de columnas de `usuarios` entre fresh y las bases restauradas.
- Las correcciones de seguridad (XSS, sesiones, SSO, uploads y exposiciones) siguen pendientes de autorización.
- El lock de Composer está desactualizado; no se actualizó para evitar cambios fuera de alcance.
- La restauración se validó funcionalmente antes de 009; la regresión posterior de v2 cubre la aplicación con 009, pero no se repitió el smoke contra `helpdesk_phase1a_restore`.

## 15. Operaciones que requieren autorización

- Aplicar 008/009 a `helpdesk` o a producción.
- Corregir `validarPoliticaPassword()` y otros bugs funcionales o de seguridad.
- Eliminar o recrear bases de prueba o respaldos.
- Implementar el endurecimiento de `migrate.php` y los checksums históricos.
- Cualquier commit, push, despliegue o inicio de Fase 1B.

## 16. Criterios para aprobar la fase

- Revisión y aceptación de este informe, del cierre técnico y de la documentación de 008/009.
- Confirmación de que la base original permaneció intacta y de que no hubo cambios en producción.
- Aceptación de los riesgos residuales, incluido el bug de registro y el orden de columnas.
- Aprobación de la retención propuesta y del almacenamiento privado de respaldos.
- Autorización explícita para cualquier aplicación a `helpdesk`/producción o inicio de Fase 1B.

La validación técnica de Fase 1A está completa; la aceptación formal queda pendiente de estas aprobaciones.
