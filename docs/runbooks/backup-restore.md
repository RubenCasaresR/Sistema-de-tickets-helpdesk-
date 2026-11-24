# Runbook — Respaldo y restauración

## 1. Alcance

Este procedimiento cubre el respaldo privado de HelpDesk 2.0 y la restauración de prueba en una base aislada. No autoriza migraciones, cambios funcionales ni operaciones sobre producción.

## 2. Reglas de seguridad

- El respaldo debe estar fuera de `C:\xampp\htdocs` y fuera del repositorio Git.
- No guardar respaldos en `uploads/`, `storage/`, `cache/` ni en el document root.
- No imprimir ni registrar contraseñas, tokens o contenido de tickets.
- No restaurar sobre `helpdesk`.
- No recrear, sobrescribir ni eliminar `helpdesk_v2_dev` sin autorización explícita.
- No recrear, sobrescribir ni eliminar `helpdesk_phase1a_restore`, `helpdesk_phase1a_partial`, `helpdesk_phase1a_edge` ni `helpdesk_phase1a_fresh` sin autorización explícita.
- Verificar siempre el nombre de la base antes de ejecutar una importación.
- Los datos restaurados son privados; usar acceso restringido y borrado seguro al finalizar la retención.

## 3. Identidad previa obligatoria

Antes de respaldar, confirmar:

- Host local: `127.0.0.1` o `localhost`.
- Base: `helpdesk`.
- Motor: MariaDB 10.4.32.
- Ruta del proyecto: `C:\xampp\htdocs\helpdesk`.
- Document root de Apache: `C:/xampp/htdocs`.
- Servidor y base esperados; detenerse si no coincide.

La identidad se obtiene con una conexión de solo lectura y sin mostrar credenciales. No continuar si la base responde con otro nombre, otro host o un entorno no reconocido.

## 4. Respaldo del proyecto

Variables de referencia:

```powershell
$Repo = 'C:\xampp\htdocs\helpdesk'
$BackupRoot = 'C:\Users\<usuario>\AppData\Local\Temp\opencode\helpdesk-backups'
$Stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
$BackupDir = Join-Path $BackupRoot "helpdesk-$Stamp"
New-Item -ItemType Directory -Path $BackupDir -ErrorAction Stop | Out-Null
```

Comprobaciones obligatorias:

```powershell
if ($BackupDir.StartsWith($Repo, [StringComparison]::OrdinalIgnoreCase)) { throw 'Respaldo dentro del repositorio' }
if ($BackupDir.StartsWith('C:\xampp\htdocs', [StringComparison]::OrdinalIgnoreCase)) { throw 'Respaldo dentro del document root' }
```

Archivo de código, configuración, adjuntos, historial de migraciones y `.git`:

```powershell
tar.exe -czf (Join-Path $BackupDir "helpdesk-source-$Stamp.tar.gz") -C $Repo .
```

## 5. Respaldo de la base de datos

Leer las credenciales desde `.env` sin imprimirlas. Usar `MYSQL_PWD` para evitar la contraseña en la línea de comandos:

```powershell
$env:MYSQL_PWD = $DbPass
& 'C:\xampp\mysql\bin\mysqldump.exe' `
  --user=$DbUser --host=$DbHost --port=$DbPort --protocol=TCP `
  --single-transaction --routines --triggers --events --hex-blob `
  --default-character-set=utf8mb4 `
  --result-file=(Join-Path $BackupDir "helpdesk-db-$Stamp.sql") `
  $DbName
$dumpExit = $LASTEXITCODE
Remove-Item Env:MYSQL_PWD
if ($dumpExit -ne 0) { throw "mysqldump falló con código $dumpExit" }
```

El volcado no debe incluir `CREATE DATABASE` ni `USE helpdesk`; se importará explícitamente en la base aislada. Si se necesita conservar la identidad de la base, registrarla en el manifiesto, no dentro del SQL.

## 6. Manifiesto y verificación

Generar un manifiesto con:

- Fecha y hora.
- Rama y commit.
- Host, puerto, base, versión del motor y zona horaria.
- Componentes incluidos.
- Tamaño y SHA-256 de cada archivo.
- Conteo de tablas, filas, triggers, FKs y migraciones.
- Estado de restauración: pendiente o verificado.

Verificar:

```powershell
Get-FileHash -Algorithm SHA256 (Join-Path $BackupDir "helpdesk-source-$Stamp.tar.gz")
Get-FileHash -Algorithm SHA256 (Join-Path $BackupDir "helpdesk-db-$Stamp.sql")
tar.exe -tzf (Join-Path $BackupDir "helpdesk-source-$Stamp.tar.gz") | Measure-Object
Select-String -Path (Join-Path $BackupDir "helpdesk-db-$Stamp.sql") -Pattern '^CREATE DATABASE|^USE '
```

Comprobar que el archivo fuente contiene `.env`, `uploads/`, `sql/migrations/` y `database.sql`, sin listar credenciales. El respaldo no se considera verificado hasta completar la restauración en una base aislada.

## 7. Entorno aislado ejecutado

- Bases: `helpdesk_v2_dev`, `helpdesk_phase1a_partial`, `helpdesk_phase1a_edge`, `helpdesk_phase1a_fresh` y `helpdesk_phase1a_restore`, creadas con `utf8mb4`/`utf8mb4_unicode_ci`; no se deben recrear sin autorización.
- Copia de la aplicación en `%LOCALAPPDATA%\HelpDesk\test-env\app`, fuera del repositorio y del document root.
- Copia de la aplicación para validar la restauración en `%LOCALAPPDATA%\HelpDesk\test-env\app-restore`, apuntando únicamente a `helpdesk_phase1a_restore`.
- Configuración `.env` propia con `DB_NAME` de la base aislada, `APP_ENV=testing`, uploads, sesiones y logs independientes; SMTP bloqueado.
- Usuario aislado de aplicación con DML únicamente sobre las bases de prueba; sin privilegios globales ni acceso a `helpdesk`.
- Copia de código separada; la aplicación original no se apunta a la base de pruebas.
- Guardas: rechazar `DB_NAME` fuera de la lista de pruebas, `APP_ENV=production` y hosts no locales.
- Datos funcionales sintéticos; los datos restaurados se anonimizaron antes de las pruebas.

## 8. Restauración de prueba ejecutada

### 8.1 Verificación previa

Se comprobó que `helpdesk_v2_dev` no existía antes de crearla. No se sobrescribió ninguna base.

### 8.2 Creación e importación

La base se creó con `utf8mb4`/`utf8mb4_unicode_ci` y se importó con el cliente nativo de MySQL/MariaDB, sin `--force`. La importación terminó con código 0.

### 8.3 Verificación estructural

- 22 tablas, 128 columnas, 69 índices, 28 FKs, 1 trigger y 9 migraciones.
- Huellas SHA-256 de estructura e `information_schema` idénticas a la base original.
- `SHOW CREATE TABLE` idéntico para las 22 tablas.
- 0 filas huérfanas; folios y `folio_sequence` idénticos; 0 duplicados.
- Trigger probado en transacción con rollback; no dejó filas ni secuencia modificada.

### 8.4 Verificación funcional aislada

- Aplicación de prueba con login admin, soporte y cliente.
- Flujos ejecutados: tickets, asignación, comentarios, primera respuesta, estados, tareas, subtareas, cronómetros, adjuntos, reportes/CSV y logout.
- Correo bloqueado con registro local; no se usó SMTP real.
- `migrate.php`, `database.sql`, `.env`, secretos, storage, includes y helpers bloqueados por el router de pruebas.
- Resultados y bugs esperados: `%LOCALAPPDATA%\HelpDesk\test-env\tests\smoke-results.json`.
- Línea base: la resolución, la sincronización tarea-ticket y el cron SLA fallaban por `tickets.fecha_resolucion` ausente; el registro devuelve 500 por `validarPoliticaPassword()` no definida.
- Tras 008 en bases de prueba, resolución, sincronización y cron SLA son PASS; el registro sigue siendo el único KNOWN BUG y bloquea aprobación/login posterior.
- La base original permaneció intacta y conserva sus conteos iniciales y la ausencia de `tickets.fecha_resolucion`.

### 8.5 Restauración post-008 ejecutada

- Se verificó que `helpdesk_phase1a_restore` no existía antes de crearla; no se sobrescribió ninguna base.
- Se importó el respaldo post-008 `helpdesk_v2_dev-after-008-20261118-132634.sql` con cliente nativo, sin `--force`; hash SHA-256 verificado y sin `CREATE DATABASE`/`USE`.
- Antes de 009 se generó `helpdesk_v2_dev-before-009-20261123-110757.sql`, 41816 bytes, SHA-256 `DA3532ED83E9AB2A05F89C49215B18F1C5E1C6C3A3477B816E6CFA5286CA528C`, sin `CREATE DATABASE`/`USE`.
- Resultado previo a 009: 22 tablas, 129 columnas, 71 índices, 28 FKs, 1 trigger, 10 migraciones; 8 tickets, 3 resoluciones, 6 primeras respuestas; 0 huérfanos y secuencia 8.
- Se validó la aplicación aislada contra la restauración: login administrativo, panel y estadísticas respondieron 200.
- La estructura de restore fue igual a `helpdesk_v2_dev` antes de 009; después de 009 ambas conservan 70 índices y 11 migraciones.
- No se restauró sobre `helpdesk_v2_dev`, `helpdesk` ni producción.

## 9. Criterio de respaldo verificado

El respaldo solo se considera verificado cuando la restauración aislada reproduce tablas, filas, FKs, índices, trigger y `_migrations`, y la aplicación de prueba funciona sin tocar la base original.

## 10. Rollback

- Si una prueba falla, descartar únicamente la base aislada y su copia de aplicación.
- No restaurar sobre `helpdesk`.
- No ejecutar `DROP DATABASE` sin autorización explícita y sin confirmar el nombre.
- Si se modificó código, revertir mediante el control de versiones autorizado; no usar `reset --hard` ni descartar cambios locales sin instrucción.

## 11. Propuesta de retención

- Mantener el respaldo original de 0B, el pre-008, el post-008 y el pre-009 hasta la aceptación formal de Fase 1A y durante al menos 30 días posteriores; no borrar ninguno en esta fase.
- Conservar el respaldo post-008 y el pre-009 mientras siga pendiente cualquier decisión sobre `helpdesk`/producción.
- Crear un respaldo previo a cualquier migración futura y un respaldo estable después de la aceptación; conservar el manifiesto con hashes, fecha, ruta y alcance junto con cada respaldo.
- Restringir acceso a los respaldos con datos personales a usuario/SYSTEM/Administrators y mantenerlos fuera del repositorio y del document root.
- Verificar periódicamente la existencia y el hash de cada respaldo; una verificación de restauración debe repetirse antes de usarlo como rollback.
- Antes de cualquier borrado, verificar que exista una copia vigente y un manifiesto válido; eliminar todas las copias conocidas y registrar fecha, operador y hashes eliminados.
- El borrado y cualquier limpieza no están autorizados en esta fase. Requieren autorización explícita y una ventana de retención definida.
