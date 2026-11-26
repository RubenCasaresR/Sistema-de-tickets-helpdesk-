# Runbook — Entorno local de pruebas

## 1. Alcance

Este runbook describe el entorno aislado de HelpDesk 2.0 en Windows/XAMPP. No autoriza cambios funcionales, despliegues ni operaciones sobre `helpdesk` o producción. Las migraciones 008 y 009 se ejecutaron solo en bases de prueba mediante los scripts de `scripts/phase1a/`; no se han aplicado a `helpdesk`.

## 2. Rutas

- Copia oficial de desarrollo: `%LOCALAPPDATA%\HelpDesk\dev-repo`.
- Aplicación de pruebas: `%LOCALAPPDATA%\HelpDesk\test-env\app`.
- Aplicación para validar la restauración: `%LOCALAPPDATA%\HelpDesk\test-env\app-restore` (apunta solo a `helpdesk_phase1a_restore`).
- Router: `%LOCALAPPDATA%\HelpDesk\test-env\router.php`.
- Credenciales de BD: `%LOCALAPPDATA%\HelpDesk\test-env\secrets\db-app.env` y `db-migrator.env`.
- Usuarios sintéticos: `%LOCALAPPDATA%\HelpDesk\test-env\secrets\test-users.env`.
- Resultados: `%LOCALAPPDATA%\HelpDesk\test-env\tests\smoke-results.json`, `registration-results.json`, `security-results.json` y `password-reset-results.json`.
- Uploads: `%LOCALAPPDATA%\HelpDesk\test-env\storage\uploads`.
- Sesiones: `%LOCALAPPDATA%\HelpDesk\test-env\runtime\sessions`.
- Logs: `%LOCALAPPDATA%\HelpDesk\test-env\storage\logs` y `%LOCALAPPDATA%\HelpDesk\test-env\logs`.
- Correo capturado: `%LOCALAPPDATA%\HelpDesk\test-env\storage\logs\mail-captured.log` (solo pruebas).

Las credenciales y sesiones son privadas; no deben copiarse a documentación, tickets, repositorios ni servicios externos.

## 3. Requisitos

- MariaDB local con `helpdesk_v2_dev`, `helpdesk_phase1a_partial`, `helpdesk_phase1a_edge`, `helpdesk_phase1a_fresh` y `helpdesk_phase1a_restore` aisladas.
- PHP XAMPP `C:\xampp\php\php.exe`.
- Router de pruebas y configuración `.env` de pruebas ya preparados.
- Base `helpdesk` intacta; el entorno debe rechazar cualquier configuración que apunte a ella.

## 4. Inicio del servidor

El servidor debe iniciarse siempre con el router. Sin router, el servidor embebido sirve `.env`, SQL y otros archivos privados, y las suites reportan fallos falsos.

```powershell
$TestRoot = Join-Path $env:LOCALAPPDATA 'HelpDesk\test-env'
$App = Join-Path $TestRoot 'app'
$Router = Join-Path $TestRoot 'router.php'
if (-not (Test-Path -LiteralPath $App)) { throw 'No existe la aplicación de pruebas.' }
if (-not (Test-Path -LiteralPath $Router)) { throw 'No existe el router de pruebas.' }
Start-Process -FilePath 'C:\xampp\php\php.exe' `
  -ArgumentList @('-S', '127.0.0.1:8099', '-t', $App, $Router) `
  -WorkingDirectory $App `
  -RedirectStandardOutput (Join-Path $TestRoot 'logs\php-server.out.log') `
  -RedirectStandardError (Join-Path $TestRoot 'logs\php-server.err.log') `
  -PassThru
```

Usar `127.0.0.1:8099` únicamente. Las advertencias SNMP de PHP pueden aparecer en stderr y no son parte de la aplicación.

## 5. Sincronización de la aplicación de pruebas

La copia de pruebas debe recibir los archivos de aplicación de `dev-repo` que se estén validando, excepto las diferencias locales de prueba:

- `helpers/mailer.php`: bloquea el correo real y escribe JSON completo en `storage/logs/mail-captured.log`; no copiar a `dev-repo`.
- `includes/header.php`: llama a las cabeceras centralizadas sin cargar CDNs; se mantiene parcheado solo en pruebas.
- `includes/footer.php`: se conserva la versión de pruebas.
- `includes/intranet_sso.php`: se conserva la versión de pruebas.
- `conexion.php`: la copia de pruebas coincide con `dev-repo`.

No copiar logs, sesiones, uploads, secretos, la captura de correo ni resultados de pruebas a `dev-repo`.

## 6. Suites y secuencia

Las suites comparten usuarios sintéticos y sesión única. Ejecutarlas en secuencia, nunca en paralelo, porque cada login invalida la sesión anterior.

```powershell
$Dev = Join-Path $env:LOCALAPPDATA 'HelpDesk\dev-repo'
powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $Dev 'scripts\phase1a\run_phase1a_regression.ps1')
powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $Dev 'scripts\registration\run_registration_regression.ps1')
powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $Dev 'scripts\security\run_security_regression.ps1')
powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $Dev 'scripts\security\run_password_reset_regression.ps1')
& 'C:\xampp\php\php.exe' (Join-Path $Dev 'scripts\state\run_state_regression.php')
& 'C:\xampp\php\php.exe' (Join-Path $Dev 'scripts\state\run_consistency_regression.php')
powershell -NoProfile -ExecutionPolicy Bypass -File (Join-Path $Dev 'scripts\sla\run_sla_regression.ps1')
```

El smoke usa exclusivamente usuarios y datos sintéticos, crea tickets/tareas de prueba y escribe resultados JSON; no debe apuntarse a `helpdesk`. Incluye las 26 pruebas base y las cinco pruebas ampliadas de Fase 1A: `tarea_sync_ticket`, `cron_sla`, `rutas_sensibles`, `archivo_aislado` e `integridad_original`. El ejecutor exige conservar los 31 identificadores y compara cada resultado contra `scripts/phase1a/regression-baseline.json`; las mejoras se informan y no se consideran regresiones.

## 7. Resultados esperados tras la Fase 0D

- Smoke funcional: 31 PASS.
- Registro: 15 PASS.
- Seguridad prioritaria: 28 PASS.
- Contraseñas: 12 PASS.
- Estados: 26 PASS.
- Consistencia transaccional: 16 PASS.
- SLA: 5 PASS.
- La app activa, `source`, `helpdesk` y producción no reciben estos cambios.
- Las migraciones 008 y 009 siguen aplicadas solo en bases de prueba; no se aplican a `helpdesk` en este runbook.

## 8. Detención

```powershell
Get-CimInstance Win32_Process -Filter "Name='php.exe'" |
  Where-Object { $_.CommandLine -match '127\.0\.0\.1:8099' } |
  ForEach-Object { Stop-Process -Id $_.ProcessId -Force }
```

Detener solo el proceso del puerto `8099`; no detener Apache ni otros servicios.

## 9. Reglas

- No ejecutar `migrate.php`, 008 ni 009 fuera de las bases de prueba autorizadas.
- Para 008/009 usar `scripts/phase1a/run_migration.php` con variables de entorno explícitas; el runner normal no tiene guarda de base.
- Validar las bases con `scripts/phase1a/validate_database.php` y comparar con `scripts/phase1a/compare_schemas.php`.
- No usar `--force` en importaciones.
- No modificar `helpdesk`.
- No reutilizar datos personales ni correo real.
- No publicar uploads, sesiones, secretos, logs ni respaldos.
- No hacer commits, push, merge ni deploy durante las pruebas.
- No ejecutar suites en paralelo.
