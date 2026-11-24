# Migración 008 — Reconciliación de esquema

## 1. Resumen

La migración `sql/migrations/008_reconcile_schema.php` corrige el drift de esquema que impedía resolver tickets, sincronizar tareas y ejecutar el cron SLA. Fue aplicada únicamente en `helpdesk_v2_dev` y en bases sintéticas autorizadas. La base original `helpdesk` permaneció intacta.

## 2. Alcance y autorización

- Autorizada la Fase 1A por instrucción del 2026-11-18.
- Permitido: crear la migración, scripts de validación, documentación y bases sintéticas adicionales; ejecutar solo en bases de prueba.
- No permitido: modificar `helpdesk`, editar migraciones históricas, producción, borrar/recrear bases existentes, commits, push o iniciar la Fase 1B.

## 3. Estado inicial

- `helpdesk_v2_dev`: 22 tablas, 128 columnas, 69 índices, 28 FKs, 1 trigger y 9 migraciones.
- `tickets.fecha_resolucion` ausente.
- `tickets.folio` real `VARCHAR(10)`; `database.sql` declara `VARCHAR(20)`.
- Trigger real con `LPAD(..., 5, '0')`; fuente actual de 006 con `CONCAT('TCK-', next_id)`.
- `password_resets.token` y `ticket_split.comentario_id` sin restricción única.
- `folio_sequence.last_id=6`; folios existentes `TCK-00001` a `TCK-00006`.
- 2 tickets con primera respuesta pública de staff pendiente de backfill; sin evidencia inequívoca de resolución histórica.

## 4. Diseño de la migración

- Forward-only e idempotente; introspección de columnas, índices, trigger y secuencia.
- No usa una transacción única: MariaDB ejecuta commits implícitos en DDL.
- No elimina ni recrea tablas.
- No reinicia ni reduce `folio_sequence`.
- La generación de folios usa longitud dinámica de al menos cinco dígitos.
- Las restricciones únicas solo se agregan si no existen duplicados; en caso contrario se emite advertencia y no se destruyen datos.
- No inventa fechas de resolución.

## 5. Cambios aplicados

### 5.1 Columna de resolución

Se agregó `tickets.fecha_resolucion DATETIME NULL DEFAULT NULL`.

### 5.2 Folio y trigger

- `tickets.folio` normalizado a `VARCHAR(20) NOT NULL`.
- Trigger `trg_tickets_before_insert` recreado con:

```sql
CONCAT('TCK-', LPAD(CAST(next_id AS CHAR), GREATEST(5, CHAR_LENGTH(CAST(next_id AS CHAR))), '0'))
```

- La secuencia se conserva y se eleva solo si el folio numérico máximo es mayor que `last_id`.

### 5.3 Primera respuesta

- Backfill solo desde comentarios públicos (`es_interna=0`) de usuarios con rol actual `soporte` o `admin`.
- No se sobrescriben valores ya existentes.
- Resultado en `helpdesk_v2_dev`: tickets 1 y 3 con fechas históricas verificables; tickets 2 y 4 sin candidato.

### 5.4 Resolución histórica

- No se usó `fecha_cierre` como sustituto.
- No se usó `NOW()`.
- No había transiciones históricas inequívocas; `fecha_resolucion` permanece NULL en los tickets heredados.

### 5.5 Restricciones únicas

- `password_resets.token`: índice único agregado.
- `ticket_split.comentario_id`: índice único agregado.
- Ambas tablas tenían 0 filas al aplicar la migración; no se eliminaron ni fusionaron registros.

## 6. Evidencia de ejecución

### 6.1 Base parcial

- `helpdesk_phase1a_partial` restaurada desde el respaldo pre-008.
- Aplicación: 6 cambios; 2 primeras respuestas; 2 índices únicos; trigger dinámico.
- Segunda ejecución: solo recreación idempotente del trigger, sin duplicar índices ni datos.
- Resultado: 10 migraciones, 129 columnas, 71 índices.

### 6.2 Base aislada principal

- `helpdesk_v2_dev`: migración aplicada correctamente y registrada como `008_reconcile_schema.php`.
- Ticket 3 permanece cerrado con `fecha_resolucion=NULL`; no se inventó una resolución.
- `folio_sequence.last_id=6` preservado.
- Segunda ejecución: `RECORDED=ALREADY_PRESENT`, postcondiciones correctas.

### 6.3 Instalación desde cero

- `helpdesk_phase1a_fresh` creada vacía.
- Se ejecutó el `migrate.php` real con el usuario migrador y variables de entorno apuntando a la base sintética.
- Resultado: 10 migraciones registradas, 129 columnas, 70 índices, trigger dinámico, 2 primeras respuestas, 0 resoluciones inventadas.
- Segunda ejecución: `Nothing to migrate`.

### 6.4 Folios altos y concurrencia

- Base `helpdesk_phase1a_edge` clonada de la base parcial ya migrada.
- Con `last_id=99999` se generó `TCK-100000`; con valores posteriores se generaron folios de seis dígitos.
- Dos procesos concurrentes generaron `TCK-100011` y `TCK-100012`; 2 folios, 2 valores distintos, secuencia final `100012`.
- No se truncaron folios ni se reutilizaron valores.

### 6.5 Restricciones únicas

- Inserción duplicada de `password_resets.token`: rechazada.
- Inserción duplicada de `ticket_split.comentario_id`: rechazada.
- Rollback verificado: 0 filas residuales en ambas pruebas.

## 7. Comparación desde cero

- Esquema semántico: 22 tablas, 129 columnas, 28 FKs, 1 trigger y 10 migraciones en ambos entornos.
- `helpdesk_v2_dev` y `helpdesk_phase1a_partial`: 71 índices.
- `helpdesk_phase1a_fresh`: 70 índices.
- Diferencia: el target conserva un índice no único redundante en `ticket_split.comentario_id` además del índice único; la instalación desde cero solo crea el índice único. La unicidad y las FKs están presentes en ambos casos.
- La diferencia es no funcional y queda documentada como riesgo residual de reproducibilidad exacta de índices.

## 8. Archivos relacionados

- `sql/migrations/008_reconcile_schema.php`
- `scripts/phase1a/run_migration.php`
- `scripts/phase1a/run_fresh_install.php`
- `scripts/phase1a/insert_ticket.php`
- `scripts/phase1a/test_unique_constraints.php`
- `docs/testing/phase-1a-results.md`

## 9. Riesgos residuales

- El runner `migrate.php` no tiene checksums y puede reconstruir una base si no encuentra `usuarios`.
- La diferencia de un índice redundante entre target y desde cero no se normalizó para evitar un cambio de esquema no solicitado.
- El backfill de primera respuesta usa el rol actual del usuario; no existe historial de roles.
- La migración no corrige el registro de usuarios ni los demás bugs funcionales fuera de alcance.
- La migración aún no se ha aplicado a `helpdesk` ni a producción.

## 10. Autorizaciones pendientes

- Aplicar la migración a `helpdesk` o producción requiere autorización explícita y un plan de despliegue.
- Corregir `validarPoliticaPassword()` y los bugs de seguridad corresponde a fases posteriores.
- Normalizar la diferencia del índice redundante requiere autorización si se desea reproducibilidad exacta.

## 11. Actualización Fase 1A.2 — Corrección del índice residual

- La diferencia de índices detectada en este documento fue corregida por una migración nueva y separada: `009_normalize_schema_indexes.php`.
- 008 no se editó, renombró ni reescribió; su SHA-256 permanece `D894FE663B6146BB727E42FF468E38A6F0C82418BF52FEDE611277837CCF9A15`.
- 009 elimina únicamente el índice no único `ticket_split.comentario_id`; conserva el índice único `uq_ticket_split_comentario` y la FK `ticket_split_ibfk_3`.
- 009 fue aplicada primero en `helpdesk_phase1a_edge` y después en `helpdesk_v2_dev`, `helpdesk_phase1a_partial`, `helpdesk_phase1a_fresh` y `helpdesk_phase1a_restore`.
- En fresh fue no-op; en las demás bases eliminó una copia redundante. Las segundas ejecuciones fueron idempotentes.
- Resultado final: las cinco bases autorizadas tienen 70 índices y 11 migraciones; no se alteraron filas, FKs ni datos.
- El respaldo post-008 se restauró y validó antes de 009 en `helpdesk_phase1a_restore`; la estructura de restore era igual a `helpdesk_v2_dev` antes de la normalización.
- La diferencia residual de orden de columnas en `usuarios` no forma parte de 008/009 y queda documentada como riesgo no funcional.
- Documentación específica: `docs/migrations/009-normalize-schema-indexes.md` y `docs/testing/phase-1a-closure.md`.
- La revisión de 008 confirmó que no tiene allowlist interna de base y que el trigger se recrea en cada ejecución; el wrapper de `scripts/phase1a/` aplica las guardas y postcondiciones. La mejora del runner general queda como propuesta, sin aplicar.
