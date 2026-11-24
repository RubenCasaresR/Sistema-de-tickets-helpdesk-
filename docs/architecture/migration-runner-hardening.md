# Propuesta — Endurecimiento de `migrate.php`

## 1. Estado y alcance

Documento de diseño; no se ha aplicado. `migrate.php` no se modificó en Fase 1A. La propuesta busca evitar ejecuciones accidentales, estados parciales y deriva de esquema sin cambiar el historial de migraciones ya aplicado.

## 2. Hallazgos de la revisión

- `migrate.php` no valida una allowlist de bases ni rechaza explícitamente `helpdesk` o producción.
- No verifica que `SELECT DATABASE()` coincida con la base esperada antes del bootstrap o de cada migración.
- No tiene checksums de migraciones ni detecta archivos modificados después de su aplicación.
- No usa un lock de ejecución; dos procesos podrían intentar migrar o registrar la misma migración.
- El bootstrap aplica `database.sql` cuando no existe `usuarios`; ese archivo contiene operaciones destructivas y no es un mecanismo incremental seguro para una base existente.
- En MariaDB, el DDL provoca commits implícitos; una migración no es atómica y un fallo intermedio puede dejar cambios parciales.
- La migración 008 no tiene allowlist interna de base; depende del wrapper `scripts/phase1a/run_migration.php`.
- El trigger de 008 se elimina y recrea en cada ejecución; es idempotente por diseño, pero no es una operación atómica.
- 009 elimina solo un índice redundante y sí verifica postcondiciones; no usa `FOREIGN_KEY_CHECKS=0`.
- El runner actual registra en `_migrations` después de ejecutar el archivo, sin un journal de pasos ni reconciliación de fallos.

## 3. Objetivos de la propuesta

- Fallar cerrado ante entornos no autorizados.
- Impedir ejecuciones concurrentes.
- Detectar migraciones modificadas.
- Hacer explícitos los estados parciales y el procedimiento de recuperación.
- Evitar el bootstrap destructivo en producción.
- Mantener compatibilidad con PHP 8.1+, MariaDB 10.4 y cPanel.

## 4. Diseño propuesto

### 4.1 Guardas de entorno

- Ejecutar solo desde CLI.
- Exigir una variable explícita de entorno, por ejemplo `MIGRATIONS_ENABLED=1`.
- Exigir una allowlist de bases y hosts; rechazar `helpdesk`, `production`, hosts remotos y nombres no esperados.
- Verificar `SELECT DATABASE()` y la versión del motor antes de actuar.
- No aceptar credenciales por argumentos visibles; usar archivo privado o variables seguras.
- Registrar un identificador de operador y un `run_id` sin secretos.

### 4.2 Bloqueo de concurrencia

- Adquirir `GET_LOCK` de MariaDB con un nombre único por base y un timeout corto.
- Liberar el lock en un bloque `finally`.
- Si no se adquiere, terminar con código distinto de cero y sin aplicar cambios.

### 4.3 Checksums

- Crear un manifiesto de checksums para migraciones nuevas.
- No asignar checksums retroactivos a migraciones históricas ya aplicadas sin una revisión y autorización específicas.
- Comparar el hash del archivo con el registro de ejecución; si difiere, abortar y pedir revisión.
- Registrar el checksum después de una ejecución exitosa y verificar las postcondiciones.

### 4.4 Estado y fallos parciales

- Antes de ejecutar, registrar `starting`, base, migración, checksum y `run_id`.
- Después, registrar `completed` solo con postcondiciones verificadas.
- En error, registrar `failed` con la etapa y los objetos potencialmente afectados, sin credenciales ni datos personales.
- Proporcionar una verificación de reconciliación que compare el esquema real con el esperado por la migración.
- No reintentar automáticamente una migración fallida sin revisar el estado real.
- Diseñar cada migración con introspección y operaciones idempotentes; no depender de rollback transaccional para DDL.

### 4.5 Bootstrap controlado

- Separar el bootstrap de la ejecución incremental.
- No ejecutar el `database.sql` histórico de forma automática en una base existente.
- Exigir una acción explícita y un flag separado para instalaciones desde cero.
- Rechazar el bootstrap si la base contiene tablas de la aplicación distintas de las esperadas.
- Verificar antes y después tablas, filas, FKs, trigger y `_migrations`.

### 4.6 Postcondiciones y pruebas

- Añadir postcondiciones por migración y una validación posterior con `validate_database.php`.
- Probar en bases aisladas: desde cero, parcial, restauración post-008, rerun y fallo simulado.
- Verificar que `helpdesk` y producción son rechazadas por las guardas.
- Documentar rollback por restauración y por migración compensatoria; no prometer rollback DDL transaccional.
- Mantener las migraciones 008 y 009 sin ediciones; cualquier corrección va en una migración nueva.

## 5. Criterios de aceptación propuestos

- Un destino no autorizado falla antes de cualquier cambio.
- Dos ejecuciones concurrentes producen una sola aplicación o una sola comprobación idempotente.
- Un archivo modificado se detecta y no se aplica.
- Un fallo deja un registro `failed` y un procedimiento de reconciliación reproducible.
- La instalación desde cero y una base restaurada convergen en el esquema esperado.
- La validación posterior termina con código 0 y sin cambios en la base original.

## 6. Relación con Fase 1A

La Fase 1A utilizó wrappers externos (`run_migration.php` y `run_fresh_install.php`) con allowlist y validaciones. La presente propuesta no altera la evidencia de 008/009 ni autoriza su aplicación a `helpdesk` o producción. Cualquier implementación requiere una tarea autorizada y pruebas en bases aisladas.
