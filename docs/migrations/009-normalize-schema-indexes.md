# Migración 009 — Normalización del índice redundante

## 1. Resumen

La migración `sql/migrations/009_normalize_schema_indexes.php` elimina únicamente el índice no único redundante `ticket_split.comentario_id`, conservando el índice único `uq_ticket_split_comentario` y todas las FKs. Fue aplicada solo en bases de prueba autorizadas y no se aplicó a `helpdesk` ni a producción.

## 2. Justificación

- Las bases restauradas y la instalación desde cero diferían en un índice: `helpdesk_v2_dev`, `helpdesk_phase1a_partial`, `helpdesk_phase1a_edge` y `helpdesk_phase1a_restore` tenían 71 índices; fresh tenía 70.
- La diferencia era una copia no única de `comentario_id` en `ticket_split`, creada por el esquema heredado y ausente de la instalación limpia.
- El índice único `uq_ticket_split_comentario` cubre la misma columna, es BTREE y satisface la FK `ticket_split_ibfk_3`; la copia no única no aportaba una restricción ni una consulta adicional.
- La corrección no requería cambiar datos, columnas, FKs ni el índice único. Se implementó como migración nueva, forward-only e idempotente, sin editar 008.

## 3. Alcance y autorización

- Autorizada la Fase 1A.2 para corregir la diferencia de índices si era funcionalmente equivalente y segura.
- Permitido: crear 009, probarla en bases de prueba, documentar y ampliar validaciones.
- No permitido: aplicar 009 a `helpdesk`, tocar producción, editar 008 o migraciones históricas, deshabilitar comprobaciones de FKs, borrar bases o respaldos, hacer commits o iniciar Fase 1B.

## 4. Diseño

- Detecta la tabla y los índices mediante `information_schema`.
- Solo actúa si existe exactamente un índice único de una columna `comentario_id` llamado `uq_ticket_split_comentario` y una copia no única llamada `comentario_id`.
- Si el índice único no existe, aborta sin eliminar nada.
- Si la copia redundante no existe, termina sin cambios.
- Elimina únicamente `ticket_split.comentario_id`.
- No usa `FOREIGN_KEY_CHECKS=0`; no elimina FKs; no modifica filas; no reinicia secuencias.
- Verifica antes y después el conteo de filas de `ticket_split`, el número de FKs y la presencia del índice único.
- Es idempotente: una segunda ejecución no modifica el esquema.
- Registro en `_migrations` mediante `scripts/phase1a/run_migration.php`.

## 5. Evidencia de ejecución

| Base | Cambio | Índices finales | Migraciones finales | Segunda ejecución |
|---|---:|---:|---:|---|
| `helpdesk_phase1a_edge` | 1 | 70 | 11 | Sin cambios |
| `helpdesk_v2_dev` | 1 | 70 | 11 | Sin cambios |
| `helpdesk_phase1a_partial` | 1 | 70 | 11 | Sin cambios |
| `helpdesk_phase1a_fresh` | 0 | 70 | 11 | Sin cambios |
| `helpdesk_phase1a_restore` | 1 | 70 | 11 | Sin cambios |

- La base canaria fue `helpdesk_phase1a_edge`.
- `helpdesk_phase1a_restore` fue validada desde el respaldo post-008 antes de aplicar 009; conservó 8 tickets, 3 resoluciones, 6 primeras respuestas y secuencia 8.
- `helpdesk_v2_dev` quedó con datos sintéticos del smoke; 009 no cambió sus filas.
- Todas las ejecuciones terminaron con postcondiciones correctas y sin pérdida de datos.

## 6. Verificación posterior

- Las cinco bases autorizadas: 22 tablas, 129 columnas, 28 FKs, 1 trigger, 70 índices y 11 migraciones.
- `validate_database.php` terminó con código 0 en todas las bases.
- `compare_schemas.php` confirmó igualdad de `helpdesk_v2_dev` con restore, partial y edge.
- Fresh difiere únicamente por el orden de columnas de `usuarios`; no hay diferencia de índices.
- `ticket_split` conserva `uq_ticket_split_comentario`, la FK `ticket_split_ibfk_3` y cero duplicados/huérfanos.
- No se modificaron folios, secuencias, historiales ni adjuntos.

## 7. Rollback y respaldo

- Antes de 009 se generó `helpdesk_v2_dev-before-009-20261123-110757.sql`, 41816 bytes, SHA-256 `DA3532ED83E9AB2A05F89C49215B18F1C5E1C6C3A3477B816E6CFA5286CA528C`, sin `CREATE DATABASE`/`USE`.
- No se ejecutó un rollback automático; la reversión requeriría una migración nueva o restaurar el respaldo en una base aislada.
- No se borró ni sobrescribió el respaldo.
- No se deshabilitaron comprobaciones de integridad referencial.

## 8. Seguridad y operación

- La migración se ejecuta con `scripts/phase1a/run_migration.php`, que valida CLI, base permitida, host local, base seleccionada y `_migrations`.
- El runner no es el `migrate.php` general; no se modificó el comportamiento del runner de producción.
- No se exponen credenciales; el secreto se lee desde `%LOCALAPPDATA%\HelpDesk\test-env\secrets\db-migrator.env`.
- El usuario DDL solo tiene acceso a las bases de prueba; el acceso a `helpdesk` está denegado.
- No se aplicó 009 a `helpdesk` ni a producción.

## 9. Riesgos residuales

- Persiste una diferencia no funcional de orden de columnas en `usuarios` entre fresh y las bases restauradas.
- El runner general `migrate.php` sigue sin checksums, bloqueo ni guarda de base; la propuesta está en `docs/architecture/migration-runner-hardening.md`.
- `registro_usuario` sigue siendo el único KNOWN BUG de la regresión y bloquea aprobación/login posterior.
- No se ha probado la aplicación de 009 sobre `helpdesk`.

## 10. Autorizaciones pendientes

- Aplicar 009 a `helpdesk`/producción requiere respaldo verificado, ventana controlada y autorización explícita.
- Cualquier cambio de esquema adicional, incluida la normalización del orden de columnas de `usuarios`, requiere una nueva migración autorizada.
- No se autoriza borrar respaldos, recrear bases ni iniciar Fase 1B.
