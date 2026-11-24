# Runbook — Entorno local de pruebas

## 1. Alcance

Este runbook describe el entorno aislado de HelpDesk 2.0 en Windows/XAMPP. No autoriza cambios funcionales, despliegues ni operaciones sobre `helpdesk` o producción. En Fase 1A, las migraciones 008 y 009 se ejecutaron solo en bases de prueba mediante los scripts de `scripts/phase1a/`.

## 2. Rutas

- Aplicación de pruebas: `%LOCALAPPDATA%\HelpDesk\test-env\app`.
- Aplicación para validar la restauración: `%LOCALAPPDATA%\HelpDesk\test-env\app-restore` (apunta solo a `helpdesk_phase1a_restore`).
- Router: `%LOCALAPPDATA%\HelpDesk\test-env\router.php`.
- Credenciales de BD: `%LOCALAPPDATA%\HelpDesk\test-env\secrets\db-app.env` y `db-migrator.env`.
- Usuarios sintéticos: `%LOCALAPPDATA%\HelpDesk\test-env\secrets\test-users.env`.
- Resultados: `%LOCALAPPDATA%\HelpDesk\test-env\tests\smoke-results.json`; línea base en `smoke-results-phase0b-baseline.json`.
- Uploads: `%LOCALAPPDATA%\HelpDesk\test-env\storage\uploads`.
- Sesiones: `%LOCALAPPDATA%\HelpDesk\test-env\runtime\sessions`.
- Logs: `%LOCALAPPDATA%\HelpDesk\test-env\storage\logs` y `%LOCALAPPDATA%\HelpDesk\test-env\logs`.

Las credenciales y sesiones son privadas; no deben copiarse a documentación, tickets, repositorios ni servicios externos.

## 3. Requisitos

- MariaDB local con `helpdesk_v2_dev`, `helpdesk_phase1a_partial`, `helpdesk_phase1a_edge`, `helpdesk_phase1a_fresh` y `helpdesk_phase1a_restore` aisladas.
- PHP XAMPP `C:\xampp\php\php.exe`.
- Router de pruebas y configuración `.env` de pruebas ya preparados.
- Base `helpdesk` intacta; el entorno debe rechazar cualquier configuración que apunte a ella.

## 4. Inicio del servidor

Verificar que el puerto esté libre y que la ruta de la aplicación sea la copia de pruebas:

```powershell
$TestRoot = Join-Path $env:LOCALAPPDATA 'HelpDesk\test-env'
$App = Join-Path $TestRoot 'app'
$Router = Join-Path $TestRoot 'router.php'
if (-not (Test-Path -LiteralPath $App)) { throw 'No existe la aplicación de pruebas.' }
Start-Process -FilePath 'C:\xampp\php\php.exe' `
  -ArgumentList @('-S', '127.0.0.1:8099', '-t', $App, $Router) `
  -WorkingDirectory $App `
  -RedirectStandardOutput (Join-Path $TestRoot 'logs\php-server.out.log') `
  -RedirectStandardError (Join-Path $TestRoot 'logs\php-server.err.log') `
  -PassThru
```

Usar `127.0.0.1:8099` únicamente. Las advertencias SNMP de PHP pueden aparecer en stderr y no son parte de la aplicación.

## 5. Smoke tests

Ejecutar desde PowerShell:

```powershell
$Source = Join-Path $env:LOCALAPPDATA 'HelpDesk\source'
powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $Source 'scripts\phase1a\run_phase1a_regression.ps1')
```

El smoke usa exclusivamente usuarios y datos sintéticos, crea tickets/tareas de prueba y escribe resultados JSON; no debe apuntarse a `helpdesk`. Incluye las 26 pruebas base y las cinco pruebas ampliadas de Fase 1A: `tarea_sync_ticket`, `cron_sla`, `rutas_sensibles`, `archivo_aislado` e `integridad_original`. El ejecutor exige conservar los 31 identificadores y compara cada resultado contra `scripts/phase1a/regression-baseline.json`; las mejoras se informan y no se consideran regresiones.

La suite de registro se ejecuta desde la fuente aislada:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $Source 'scripts\registration\run_registration_regression.ps1')
```

## 6. Resultados esperados tras la reparación aislada

- PASS: login de los tres roles, tickets, asignación, comentarios, primera respuesta, tareas, cronómetro, adjuntos, reportes/CSV, logout, aislamiento, resolución, sincronización tarea-ticket, cron SLA, rutas sensibles, archivo aislado e integridad original.
- PASS: registro válido, aprobación administrativa, login del usuario aprobado, rechazo de login pendiente, rol forzado, XSS, hash y error de BD.
- Smoke: 31 PASS; línea base actualizada a 31 PASS.
- Seguridad prioritaria: 12 PASS.
- Registro: 15 PASS; los fixtures propios y el trigger temporal de REG-015 se limpian al finalizar.
- La app activa y `helpdesk` no reciben estos cambios; el defecto histórico de registro solo se considera corregido en la fuente aislada.

## 7. Detención

```powershell
Get-CimInstance Win32_Process -Filter "Name='php.exe'" |
  Where-Object { $_.CommandLine -match '127\.0\.0\.1:8099' } |
  ForEach-Object { Stop-Process -Id $_.ProcessId -Force }
```

Detener solo el proceso del puerto `8099`; no detener Apache ni otros servicios.

## 8. Reglas

- No ejecutar `migrate.php`, 008 ni 009 fuera de las bases de prueba autorizadas.
- Para 008/009 usar `scripts/phase1a/run_migration.php` con variables de entorno explícitas; el runner normal no tiene guarda de base.
- Validar las bases con `scripts/phase1a/validate_database.php` y comparar con `scripts/phase1a/compare_schemas.php`.
- No usar `--force` en importaciones.
- No modificar `helpdesk`.
- No reutilizar datos personales ni correo real.
- No publicar uploads, sesiones, secretos, logs ni respaldos.
- No hacer commits, push, merge ni deploy durante las pruebas.
