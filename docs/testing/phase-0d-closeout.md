# Fase 0D — Cierre técnico en dev-repo

Fecha: 2026-11-24
Ámbito: `C:\Users\ruben\AppData\Local\HelpDesk\dev-repo` y entorno aislado `test-env`.
Estado: controles técnicos ejecutados y validados en aislamiento; aceptación formal, commit, despliegue y aplicación a producción pendientes de autorización.

> Nota de lectura (2026-11-25): las suites se ampliaron después del cierre de 0D a seguridad 28/28, estados 26/26, consistencia 16/16 y SLA 5/5. Los conteos de este informe son históricos; el estado vigente está en `docs/testing/final-stabilization-report.md`.

## 1. Resumen ejecutivo

Se completaron los controles técnicos pendientes de la Fase 0D en la copia oficial de desarrollo: invalidación de sesiones por cambio de contraseña, rol o estado; endurecimiento de SSO y restablecimiento de contraseña; restricción de uploads, descargas y eliminación de archivos; cabeceras de seguridad y CSP centralizadas; y cuarentena privada de artefactos históricos.

Las suites aisladas quedaron en 31/31 PASS (funcional), 15/15 PASS (registro), 22/22 PASS (seguridad) y 12/12 PASS (contraseñas). Se generó un respaldo privado verificado y no se crearon commits, no se aplicaron migraciones, no se desplegó y no se inició la Fase 1B.

La base original `helpdesk` permaneció intacta: 22 tablas, 28 FKs, 1 trigger, 9 migraciones, 4 tickets, 7 usuarios y 0 archivos; el smoke de integridad pasó. La app activa `C:\xampp\htdocs\helpdesk` y `source` no se modificaron durante esta sesión; la app activa conserva sus cambios previos no relacionados.

## 2. Estado inicial y final de Git

- Repositorio: `C:\Users\ruben\AppData\Local\HelpDesk\dev-repo`.
- Rama: `fix/auditoria-estabilizacion`.
- HEAD: `489b840`.
- Estado inicial: árbol con cambios locales sin commit del refactor de estados y una suite de seguridad de 12 identificadores.
- Estado final: se añadieron los cambios de 0D, las suites ampliadas y documentación; los artefactos cuarentenados aparecen como eliminaciones en `git status`. No se ejecutó `git add`, `commit`, `push`, `merge`, `rebase` ni `force-push`.
- Los archivos del refactor de estados preexistente se verificaron por SHA-256 contra el respaldo y permanecieron sin cambios: `ajax_tarea_estado.php`, `conexion.php`, `crear_ticket.php`, `tarea_form.php`, `tarea_ver.php`, `tareas_helper.php`, `ver_ticket.php`, `includes/ticket_state_service.php` y `scripts/state/run_state_regression.php`.
- `git diff --check` devolvió 0; solo mostró avisos de normalización LF/CRLF.

## 3. Archivos creados y modificados

Creados:

- `includes/security_headers.php`: cabeceras de seguridad, CSP y HSTS centralizados; función idempotente `enviarCabecerasSeguridad()`.
- `docs/testing/phase-0d-closeout.md`: este informe.

Modificados en `dev-repo`:

- `.htaccess`, `storage/.htaccess`, `uploads/tickets/.htaccess`: bloqueo de accesos y cabeceras de defensa en profundidad.
- `includes/auth_check.php`: modo estricto de sesión, cookie `HttpOnly`, cabeceras y `invalidarSesionesUsuario()`.
- `includes/header.php`: eliminación de la CSP duplicada y llamada a las cabeceras centrales.
- `includes/password_policy.php`: política de 8 a 72 caracteres y mensaje único.
- `includes/intranet_sso.php`: límite de token, fallo cerrado ante secreto ausente/débil y rotación de CSRF.
- `login.php`, `perfil.php`: rotación de CSRF y política de contraseña.
- `recuperar.php`, `restablecer.php`: tokens SHA-256, expiración, invalidación de tokens previos y sesiones.
- `admin/usuario_editar.php`, `admin/usuarios.php`: invalidación de sesiones al cambiar contraseña, rol, aprobación o estado.
- `subir_archivo.php`, `descargar_archivo.php`, `eliminar_archivo.php`: validación de upload, MIME, tamaño, contención de rutas, cabeceras de descarga y permisos de borrado.
- `register.php`: uso de la política centralizada.
- `scripts/security/run_security_regression.ps1`: 22 identificadores, fixtures de sesión y comprobaciones HTTP.
- `scripts/security/run_password_reset_regression.ps1`: adaptación a tokens hasheados y captura local de correo.
- `scripts/registration/run_registration_regression.ps1`: expectativa de política actualizada a 8–72 caracteres.
- `docs/roadmap.md`, `docs/testing/security-regression.md`, `docs/runbooks/local-testing.md`, `AGENTS.md`: estado, cobertura, router obligatorio y riesgos residuales.

Eliminados del árbol de trabajo y cuarentenados:

- `zmx`
- `zmx-1.0.1-linux-x86_64.tar.gz`
- `menu_test.html`
- `_tables.php`
- `.ftpquota`

No se copiaron a `dev-repo` los ajustes test-only de `test-env/app/helpers/mailer.php` ni de `test-env/app/includes/header.php`.

## 4. Respaldos generados y verificados

- Respaldo privado: `C:\Users\ruben\AppData\Local\HelpDesk\backups\0d-pre-20261124-121506`.
- Contenido: 3513 archivos, 537,771,768 bytes.
- Verificación: `Differences : 0` y `BACKUP_HASH_VERIFIED`; incluye `repo\`, `git-status.txt`, `git-head.txt`, `git-branch.txt`, `uncommitted-tracked.patch`, `sha256-source.txt` y `sha256-backup.txt`.
- El respaldo está fuera del repositorio y del document root.
- Cuarentena: `C:\Users\ruben\AppData\Local\HelpDesk\quarantine\0d-20261124`, con `manifest.json` y `sha256.txt`; los hashes coinciden con los artefactos retirados.

No se ejecutó una restauración completa en esta sesión porque 0D no cambió el esquema ni los datos de `helpdesk`. El respaldo está verificado y el procedimiento de reversión se describe abajo.

## 5. Estado del entorno aislado

- App de pruebas: `C:\Users\ruben\AppData\Local\HelpDesk\test-env\app`.
- Router obligatorio: `C:\Users\ruben\AppData\Local\HelpDesk\test-env\router.php`.
- Base: `helpdesk_v2_dev`; usuarios sintéticos en `test-env\secrets\test-users.env`.
- Servidor: PHP embebido en `127.0.0.1:8099`, iniciado con router (proceso 10928 al cierre). Sin router, el servidor expone archivos privados y las pruebas de seguridad no son válidas.
- Resultados: `test-env\tests\smoke-results.json`, `registration-results.json`, `security-results.json` y `password-reset-results.json`.
- Correo de pruebas: `test-env\storage\logs\mail-captured.log` captura el JSON completo solo en el entorno aislado; no debe copiarse al repositorio.
- La app de pruebas conserva diferencias locales en `helpers/mailer.php`, `includes/header.php`, `includes/footer.php` e `includes/intranet_sso.php`; `conexion.php` coincide con `dev-repo`.

## 6. Procedimiento de restauración

No ejecutado en esta sesión; queda documentado para una reversión autorizada:

1. Detener solo el servidor de pruebas del puerto 8099.
2. Verificar los hashes del respaldo `0d-pre-20261124-121506` contra `sha256-backup.txt`.
3. Restaurar el contenido de `repo\` en una copia de trabajo aislada, nunca directamente sobre `helpdesk` ni producción.
4. Revisar `git status` y `git diff` antes de reemplazar la copia de desarrollo.
5. Reiniciar el servidor de pruebas con el router y repetir las suites antes de cualquier promoción.

Cualquier restauración de base de datos debe hacerse primero en una base aislada y verificarse con `scripts/phase1a/validate_database.php` y `compare_schemas.php`.

## 7. Resultados de validaciones

| Validación | Resultado |
|---|---|
| Smoke funcional | 31/31 PASS; `REGRESSION_OK ids=31 improvements=0` |
| Registro | 15/15 PASS |
| Seguridad prioritaria | 22/22 PASS |
| Contraseñas | 12/12 PASS |
| PHP lint | OK en 15 archivos modificados |
| `git diff --check` | 0; solo avisos LF/CRLF |
| Composer | `composer.json` válido; aviso preexistente de `composer.lock` desactualizado y licencia no especificada; `composer.json`/`composer.lock` sin cambios |
| Integridad `helpdesk` | 22 tablas, 28 FKs, 1 trigger, 9 migraciones, 4 tickets, 7 usuarios, 0 archivos; smoke de integridad PASS |

Las primeras ejecuciones de funcional y registro se hicieron en paralelo y produjeron fallos falsos por invalidación mutua de sesiones. Las suites se repitieron en secuencia: funcional 31/31, registro 15/15, seguridad 22/22 y contraseñas 12/12.

## 8. Riesgos pendientes

- La CSP mantiene `unsafe-inline` por el JavaScript existente; no se validó cumplimiento completo en navegador real.
- El SSO válido puede reutilizarse dentro de su ventana de 120 segundos y el token viaja en la URL; requiere cambio de diseño para single-use.
- El servidor embebido no procesa `.htaccess`; las reglas Apache se validaron solo por revisión, no por ejecución.
- Los artefactos cuarentenados siguen como eliminaciones sin commit; falta autorización para registrar la limpieza en Git.
- La app activa y `source` siguen sin estos cambios; el endurecimiento de producción y la sincronización no se ejecutaron.
- No se validó la migración desde cero ni una restauración post-0D porque no hubo cambio de esquema.
- `test-env` conserva logs y captura de correo con datos sintéticos; deben permanecer privados y no copiarse al repositorio.

## 9. Operaciones que requieren autorización

- Crear commits locales, incluida la eliminación de los artefactos cuarentenados.
- Sincronizar `dev-repo` con la app activa o `source`.
- Aplicar migraciones a `helpdesk` o producción.
- Endurecer producción, desplegar o iniciar Fase 1B.
- Ejecutar una restauración de ensayo o rotar secretos reales.
- Formalizar la aceptación de Fase 0D.

## 10. Criterios pendientes para aprobar la fase

- Revisión y aceptación formal del diff por el responsable.
- Commit autorizado y verificación de que no incluye secretos, backups, logs ni adjuntos.
- Validación de las reglas `.htaccess` en Apache real o en el entorno de producción autorizado.
- Prueba de SSO legítimo y decisión sobre replay/single-use.
- Validación de la CSP en navegadores compatibles.
- Despliegue autorizado con respaldo vigente y rollback probado.

La base original permaneció intacta. No se declara completada la fase a nivel formal mientras falten la aceptación, el commit autorizado y las validaciones de producción.
