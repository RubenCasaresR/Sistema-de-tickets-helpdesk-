# Phase 1F — Pause checkpoint

Fecha: 2026-11-24
Estado: checkpoint histórico; pausa reanudada y validaciones finales completadas.
Repositorio de trabajo: `C:\Users\ruben\AppData\Local\HelpDesk\dev-repo`
Rama: `fix/auditoria-estabilizacion`
HEAD: `a81083b`
Servidor aislado: detenido; puerto 8099 sin procesos PHP.

> Resolución posterior: la causa del fallo de lectura se corrigió cambiando el separador de `Get-LatestReset()` y `Get-ResetById()` y suprimiendo la conversión de advertencias nativas en errores. La suite de contraseñas quedó en 12 PASS y las suites funcional, de registro y de seguridad también pasaron. El estado final está en `docs/testing/phase-1f-final-report.md`. Las secciones siguientes conservan el diagnóstico y el resultado del momento de la pausa.

## 1. Objetivo de la Fase 1F

Consolidar una fuente oficial de desarrollo fuera de Apache, preservando historial, rama, cambios locales y correcciones previas, sin modificar la aplicación activa, la base `helpdesk`, producción, respaldos ni migraciones. La fase incluye validar las suites consolidadas, completar la prueba E2E de contraseñas y preparar el informe final de 15 secciones sin commits ni push.

## 2. Estado de las fuentes

- Activa: `C:\xampp\htdocs\helpdesk`; no modificada en esta fase.
- Fuente aislada original: `C:\Users\ruben\AppData\Local\HelpDesk\source`; no modificada en esta fase.
- Fuente oficial propuesta: `C:\Users\ruben\AppData\Local\HelpDesk\dev-repo`; copia física exacta de `source`, creada con `robocopy /E`, fuera de Apache.
- Verificación de copia: `3436` archivos y `537543169` bytes en ambas fuentes; `ONLY_SOURCE=0`, `ONLY_DEV=0`, `DIFF_HASH=0`.
- `dev-repo` conserva `.git`, rama, commit, historial, cambios locales y vendor; no contiene `.env`.
- Test app: `C:\Users\ruben\AppData\Local\HelpDesk\test-env\app`; usa `APP_ENV=testing` y `helpdesk_v2_dev`. No se copió su `.env` ni secretos.
- No se modificaron `C:\xampp\htdocs\helpdesk`, `source`, `helpdesk`, respaldos ni migraciones.
- No se ejecutaron `git add`, commit, push, merge, deploy, `reset --hard`, `git clean` ni force-push.

## 3. Estado Git de dev-repo

Archivos modificados:

- `.gitignore`
- `.htaccess`
- `admin/usuarios.php`
- `assets/js/app.js`
- `includes/auth_check.php`
- `includes/config.php`
- `index.php`
- `register.php`

Archivos no rastreados relevantes:

- `AGENTS.md`
- `docs/`
- `includes/password_policy.php`
- `scripts/phase1a/`
- `scripts/registration/`
- `scripts/security/`
- `sql/migrations/008_reconcile_schema.php`
- `sql/migrations/009_normalize_schema_indexes.php`

No se ha creado ningún commit. El `.gitignore` corregido solo está aplicado en `dev-repo`; la fuente original conserva la versión histórica.

## 4. Trabajo completado

- Auditoría de active, source y test-env: ramas, commit, remotos, estados, hashes, archivos faltantes, diferencias test-only y artefactos.
- Creación y verificación de la copia oficial candidata en `dev-repo`.
- `.gitignore` corregido en `dev-repo`: UTF-8 sin BOM, sin NUL, reglas de exclusión y `composer.lock` rastreado.
- Documentación de la corrección en `docs/audit/gitignore-proposal.md` dentro de `dev-repo`.
- Reparación de registro previamente completada:
  - REG-001..REG-015: `15 PASS`.
  - Smoke funcional: `31/31 PASS`.
  - Seguridad prioritaria: `12/12 PASS`.
  - Baseline funcional actualizado a 31 PASS.
- Suite E2E de contraseñas creada en `scripts/security/run_password_reset_regression.ps1`.
- Suite de contraseñas parseada sin errores de sintaxis.
- Servidor aislado detenido; sin procesos PHP en 8099.
- Fixtures sintéticos de la prueba y del diagnóstico eliminados: `0` usuarios y `0` tokens residuales con prefijos de prueba.

## 5. Resultado de la suite de contraseñas durante la pausa

Archivo: `scripts/security/run_password_reset_regression.ps1`
Hash SHA-256 registrado antes de la corrección pendiente:

`58A751D27191F01CFB86C14A1F73E8D346033570F49BF4D75FDEFD72A0182DDF`

Resultado de la última ejecución:

- `PW-001 FAIL`: la solicitud no creó el token esperado.
- `PW-002 PASS`: correo inexistente devolvió respuesta genérica y no creó token.
- `PW-003 PASS`: CSRF inválido rechazado sin crear token.
- `PW-004 PASS`: token inexistente rechazado sin formulario.
- `PW-005 FAIL`: no se pudo comprobar el token vencido.
- `PW-006 FAIL`: no se pudo comprobar la política en el restablecimiento.
- `PW-007 FAIL`: no se pudo completar el restablecimiento válido.
- `PW-008 FAIL`: no se pudo comprobar la reutilización del token.
- `PW-009 FAIL`: la rotación de contraseña no se reflejó en el login.
- `PW-010 BLOCKED`: no hay sesión válida para probar el perfil.
- `PW-011 BLOCKED`: no hay sesión válida para cambiar la contraseña del perfil.
- `PW-012 BLOCKED`: no hay sesión válida para probar errores del perfil.

Resumen en la pausa: `3 PASS`, `6 FAIL`, `3 BLOCKED`; `no_pass=9`. La suite lanzó su excepción de línea base y el servidor se detuvo correctamente al finalizar.

Estado tras reanudar: `12 PASS`, `0 FAIL`, `0 BLOCKED`; evidencia final en `phase-1f-final-report.md`.

## 6. Causa identificada del bloqueo

La solicitud de recuperación sí crea el token y este es válido. El diagnóstico directo confirmó una fila en `password_resets` con `usado=0` y `expira_en` futuro; no se registraron valores de token ni contraseñas.

El fallo está en la lectura de resultados de la suite, no en el flujo HTTP:

- `mysql.exe --batch` escapa los tabs reales como la secuencia literal `\t`.
- `Get-LatestReset()` consulta con `CONCAT(..., '\t', ...)` y luego divide por un tab real.
- Como recibe `\t` literal, no obtiene las cuatro partes y devuelve `$null`.
- `Get-ResetById()` tiene el mismo problema.
- Al quedar sin token, fallan PW-001, PW-005, PW-006, PW-007 y PW-008; PW-009, PW-010, PW-011 y PW-012 quedan sin sesión válida.

Funciones afectadas:

- `scripts/security/run_password_reset_regression.ps1:164` — `Get-LatestReset()`.
- `scripts/security/run_password_reset_regression.ps1:176` — `Get-ResetById()`.

## 7. Corrección aplicada tras la pausa

1. Cambiar el separador de esas consultas a `|` o consultar cada campo por separado.
2. Ajustar los `split` correspondientes; evitar tabs como separador cuando se use `mysql --batch`.
3. Repetir el parseo del script.
4. Iniciar el servidor aislado en 8099 y ejecutar PW-001..PW-012.
5. Revisar los textos exactos de éxito/error si aparece una aserción distinta:
   - `Si la cuenta existe`.
   - `Contrasena actualizada correctamente`.
   - `Perfil actualizado correctamente`.
6. Si PW-006 falla por la consulta de estado, verificar la subconsulta del token no usado más reciente.
7. Si PW-010/PW-011 fallan, confirmar los campos y mensajes reales de `perfil.php`.
8. Detener el servidor aislado al terminar.

## 8. Observación secundaria

En el diagnóstico, `expira_en` apareció aproximadamente 7 horas por delante de `NOW()` de la sesión MySQL, aunque el token seguía siendo válido. No fue la causa del fallo de PW-001. Antes de modificar código de aplicación, verificar la normalización de zona horaria en `conexion.php` y el valor real de `date.timezone`; no se autoriza cambiar el código para “corregir” esto sin una tarea específica.

## 9. Validaciones pendientes

- Ejecutar la suite E2E de contraseñas corregida y confirmar los 12 IDs.
- Ejecutar desde `dev-repo`:
  - Regresión funcional: `31/31 PASS`.
  - Registro: `15/15 PASS`.
  - Seguridad prioritaria: `12/12 PASS`.
- Ejecutar `php -l` sobre PHP modificado o relevante.
- Ejecutar `node --check` sobre JavaScript modificado o relevante.
- Ejecutar `git diff --check`.
- Ejecutar `composer validate`; documentar la advertencia esperada por `composer.lock`/`.gitignore`.
- Revalidar hashes de migraciones 008 y 009.
- Revalidar integridad de la base original `helpdesk`.
- Actualizar documentación de Phase 1F y preparar checkpoint Git conceptual.
- Emitir informe final de 15 secciones.
- Confirmar expresamente que la app activa y `helpdesk` permanecieron intactas.

## 10. Restricciones que siguen vigentes

- No modificar `C:\xampp\htdocs\helpdesk`.
- No modificar `helpdesk`, producción ni respaldos.
- No aplicar migraciones.
- No hacer commits, push, merge, rebase, deploy ni force-push.
- No eliminar ni sobrescribir archivos existentes.
- No usar datos personales reales ni enviar correo real.
- No exponer credenciales, tokens, contraseñas, correos ni datos empresariales en documentos o logs.
- No desrastrear ni eliminar artefactos históricos sin autorización.
- Mantener PHP 8.1+/MariaDB/PDO, compatibilidad XAMPP/cPanel y la zona horaria de la aplicación en UTC.

## 11. Punto exacto de reanudación

Reanudar en la corrección de `Get-LatestReset()` y `Get-ResetById()` dentro de:

`C:\Users\ruben\AppData\Local\HelpDesk\dev-repo\scripts\security\run_password_reset_regression.ps1`

Después:

1. Parsear el script.
2. Iniciar el servidor aislado 8099 contra `test-env\app`.
3. Ejecutar la suite de contraseñas.
4. Corregir únicamente la suite o los fixtures de prueba.
5. Continuar con las tres suites y las validaciones de cierre de Phase 1F.

No se debe reanudar modificando la aplicación activa ni la base original.
