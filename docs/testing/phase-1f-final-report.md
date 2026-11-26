# Fase 1F — Informe final de consolidación

Fecha: 2026-11-24
Repositorio candidato: `C:\Users\ruben\AppData\Local\HelpDesk\dev-repo`
Rama: `fix/auditoria-estabilizacion`
HEAD: `a81083b`
Estado: validaciones completadas; sin commits ni push.

> Nota posterior 2026-11-25: las suites vigentes son seguridad 28 PASS, contraseñas 12 PASS, estados 26 PASS, consistencia 16 PASS y SLA 5 PASS. Los resultados de este informe corresponden al cierre de 1F; el estado actual está en `docs/testing/final-stabilization-report.md`.

## 1. Resumen ejecutivo

La Fase 1F consolidó una copia física de la fuente aislada en `dev-repo`, fuera del document root de Apache, preservando historial, rama, vendor, cambios locales y artefactos históricos. Se corrigió el `.gitignore` solo en esa copia y se completó la suite E2E de contraseñas.

Resultados finales: regresión funcional `31/31 PASS`, registro `15/15 PASS`, seguridad `12/12 PASS` y contraseñas `12/12 PASS`. La base original `helpdesk` conserva sus conteos y estructura. No se modificaron la app activa, `source`, producción, respaldos ni migraciones, y no se ejecutaron operaciones Git de escritura.

## 2. Estado inicial y final de Git

Estado inicial relevante:

- Rama `fix/auditoria-estabilizacion`, HEAD `a81083b`.
- Cambios locales de seguridad y registro presentes en la fuente aislada.
- Defecto de registro aún presente en la app activa.
- Sin commits de Fase 1F.

Estado final de `dev-repo`:

- Rama y HEAD sin cambios.
- `.gitignore` modificado.
- Se conservan los cambios de seguridad en `.htaccess`, `admin/usuarios.php`, `assets/js/app.js`, `includes/auth_check.php`, `includes/config.php` e `index.php`.
- Se conserva `register.php` modificado.
- Untracked: `AGENTS.md`, `docs/`, `includes/password_policy.php`, `scripts/phase1a/`, `scripts/registration/`, `scripts/security/`, migraciones 008 y 009.
- Sin `git add`, commit, push, merge, rebase, deploy, `reset --hard` ni `git clean`.

La app activa y `source` conservan sus estados previos. Fase 1F no añadió cambios a sus árboles de trabajo.

## 3. Fuentes auditadas

- Activa: `C:\xampp\htdocs\helpdesk`; conserva el defecto de registro y no recibió la corrección.
- Fuente aislada: `C:\Users\ruben\AppData\Local\HelpDesk\source`; contiene los cambios de seguridad, registro, migraciones y suites.
- Copia oficial candidata: `C:\Users\ruben\AppData\Local\HelpDesk\dev-repo`; creada desde `source` como copia física, no como worktree.
- Entorno de pruebas: `C:\Users\ruben\AppData\Local\HelpDesk\test-env`; no forma parte del repositorio oficial.

## 4. Ubicación oficial propuesta

La ubicación propuesta para desarrollo es:

`C:\Users\ruben\AppData\Local\HelpDesk\dev-repo`

Ventajas:

- Está fuera de `C:\xampp\htdocs` y del document root de Apache.
- Conserva `.git`, rama, commit, historial y cambios locales.
- No depende de la app activa ni de su base de datos.
- Permite trabajar sin mezclar pruebas, secretos de test y datos de producción.

No se ha declarado aceptada formalmente ni se ha cambiado el remoto. La decisión queda para revisión.

## 5. Verificación de la copia física

- Archivos en `source`: `3436`.
- Archivos en `dev-repo`: `3436`.
- Tamaño de ambas copias: `537543169` bytes.
- `ONLY_SOURCE=0`.
- `ONLY_DEV=0`.
- `DIFF_HASH=0`.
- `.git` presente y funcional.
- Vendor incluido.
- Sin `.env`.
- Sin archivos de `test-env` ni respaldos.

La copia es exacta respecto de `source`; las únicas diferencias posteriores son `.gitignore`, documentación y la suite de contraseñas dentro de `dev-repo`.

## 6. `.gitignore` corregido

- Archivo aplicado solo en `dev-repo`.
- Tamaño: `825` bytes.
- Codificación: UTF-8 sin BOM.
- Sin bytes NUL.
- `composer.lock` permanece rastreado.
- `database.sql` y migraciones permanecen rastreados.
- `.env.example` no queda ignorado.
- Se ignoran `.env` y variantes, backups, logs, caché, uploads, temporales, archivos comprimidos y configuración de máquina.
- La fuente original conserva el `.gitignore` histórico de 286 bytes, con contenido mezclado UTF-16LE y NUL; no se modificó.
- Los artefactos ya rastreados no se desrastrearon.

## 7. Archivos incluidos en la fuente oficial

- Todo el árbol de `source`, incluyendo `.git`, vendor, documentación, scripts, migraciones y artefactos históricos.
- Correcciones de seguridad y sesiones ya presentes en la fuente aislada.
- Reparación de registro y política centralizada de contraseñas.
- Suites funcional, de registro, de seguridad y de contraseñas.
- Migraciones 008 y 009 sin modificar.
- `.gitignore` corregido.
- Documentación de Fase 1F.

Cambios propios de Fase 1F en `dev-repo`:

- `.gitignore`: corregido.
- `docs/audit/gitignore-proposal.md`: actualizado para reflejar la aplicación en `dev-repo`.
- `docs/testing/phase-1f-pause-checkpoint.md`: creado y actualizado con el diagnóstico y la resolución.
- `docs/testing/phase-1f-final-report.md`: creado.
- `scripts/security/run_password_reset_regression.ps1`: creado y corregido; separador de lectura de tokens y manejo de stderr nativo.
- Sin cambios de código de aplicación durante Fase 1F.

## 8. Archivos y datos excluidos

- `.env` y secretos de aplicación.
- `.env` y secretos de `test-env`.
- Respaldos y volcados de base de datos.
- Logs, sesiones, caché y uploads de ejecución.
- Bases de datos y datos personales reales.
- Artefactos generados por pruebas fuera de `test-env`.
- El entorno `test-env` no se copió a `dev-repo`.

Siguen rastreados y no se eliminaron, a la espera de autorización:

- `zmx`.
- `zmx-1.0.1-linux-x86_64.tar.gz`.
- `menu_test.html`.
- `_tables.php`.
- `.ftpquota`.

Las reglas de cuarentena del `.gitignore` no desrastrean archivos ya versionados. Su eliminación o reubicación requiere una tarea autorizada.

## 9. Entorno aislado y datos de prueba

- Aplicación: `C:\Users\ruben\AppData\Local\HelpDesk\test-env\app`.
- Base: `helpdesk_v2_dev`.
- `APP_ENV=testing`.
- Servidor usado: `127.0.0.1:8099`.
- Servidor detenido al finalizar; sin procesos PHP escuchando en 8099.
- Correo real bloqueado por la configuración de pruebas.
- Usuarios, tokens y tickets de prueba son sintéticos.
- Sin residuos de usuarios o tokens de las suites: `0` usuarios y `0` tokens con prefijos de prueba.
- La aplicación de prueba difiere de la fuente solo en cinco archivos test-only:
  - `conexion.php`.
  - `helpers/mailer.php`.
  - `includes/header.php`.
  - `includes/footer.php`.
  - `includes/intranet_sso.php`.

Se compararon 1.697 archivos PHP comunes fuera de esas excepciones: `0` diferencias y `0` archivos faltantes en `dev-repo`.

## 10. Validaciones ejecutadas

- Corrección aplicada a la suite: lectura de tokens con separador `|` en lugar de tabs y supresión controlada de advertencias nativas de PHP/MySQL.
- Parseo PowerShell de la suite de contraseñas: `0` errores.
- PHP lint de 64 archivos no vendor: `0` fallos.
- `node --check` de 2 archivos JavaScript: `0` fallos.
- `git diff --check`: salida `0`; solo advertencias de conversión LF/CRLF.
- `composer validate --no-check-lock --no-check-publish`: esquema válido; salida `0`.
- `composer validate --no-check-publish`: salida `2` por lock desactualizado preexistente; mismo comportamiento en `source`.
- Hashes de migraciones verificados.
- Integridad de `helpdesk` verificada en modo lectura.
- Sin migraciones aplicadas.
- Sin actualización de dependencias.
- Sin commits ni push.

## 11. Resultados de las suites

- Funcional: `31/31 PASS`; `REGRESSION_OK ids=31 improvements=0`.
- Registro: `15/15 PASS`; `REGISTRATION_REGRESSION_OK tests=15`.
- Seguridad prioritaria: `12/12 PASS`; `SECURITY_REGRESSION_OK tests=12`.
- Contraseñas: `12/12 PASS`; `PASSWORD_REGRESSION_OK tests=12`.
- Evidencias:
  - `test-env\tests\smoke-results.json`.
  - `test-env\tests\registration-results.json`.
  - `test-env\tests\security-results.json`.
  - `test-env\tests\password-reset-results.json`.

La suite de contraseñas cubre solicitud, respuesta genérica, CSRF, token inválido, token vencido, política centralizada, restablecimiento válido, reutilización, rotación de login, política en perfil, cambio desde perfil y CSRF de perfil.

## 12. Base original y migraciones

`helpdesk` permaneció intacta:

- 22 tablas.
- 128 columnas.
- 69 índices.
- 28 claves foráneas.
- 1 trigger.
- 9 migraciones.
- 4 tickets.
- 7 usuarios.
- 4 comentarios en `comentarios_ticket`.
- 36 eventos en `ticket_historial`.
- `tickets.fecha_resolucion` ausente.

Hashes:

- `008_reconcile_schema.php`: `D894FE663B6146BB727E42FF468E38A6F0C82418BF52FEDE611277837CCF9A15`.
- `009_normalize_schema_indexes.php`: `85C264F75EAB6FE1013CA7B96B02CD07E4741FA3E31713F8737A22D2FCF1B2FA`.

No se aplicaron 008 ni 009 a `helpdesk` ni a producción.

## 13. Riesgos y observaciones residuales

- La corrección de registro no está sincronizada con la app activa.
- El `.gitignore` corregido solo está en `dev-repo`.
- Persisten artefactos históricos rastreados, incluido un binario y un archivo comprimido.
- El lock de Composer está desactualizado respecto de `composer.json`; es una condición preexistente.
- Se observó que `expira_en` puede quedar varias horas por delante de `NOW()` de la sesión MySQL en el entorno de pruebas. El token siguió siendo válido y no fue la causa del fallo de la suite; debe revisarse la normalización de zona horaria antes de cambiar código.
- La suite funcional cubre 31 identificadores; sesiones ampliadas, uploads, SSO y producción siguen pendientes.
- La aceptación formal y el despliegue no están autorizados.

## 14. Operaciones que requieren autorización

- Crear commits o push en `dev-repo`.
- Cambiar el remoto o publicar la rama.
- Sincronizar la corrección con la app activa.
- Aplicar migraciones a `helpdesk` o producción.
- Modificar el `.gitignore` de `source` o de la app activa.
- Desrastrear, mover o eliminar `zmx`, el tarball, `menu_test.html`, `_tables.php` o `.ftpquota`.
- Actualizar Composer o el lock.
- Restaurar, borrar o recrear bases y respaldos.
- Declarar aceptación formal o iniciar Fase 1.

## 15. Checkpoint propuesto y criterios pendientes

Checkpoint conceptual, no ejecutado:

1. `fix: consolidar endurecimiento de seguridad y sesiones`.
2. `fix: reparar registro y centralizar la política de contraseñas`.
3. `test: incorporar regresión de registro, seguridad y contraseñas`.
4. `chore: corregir .gitignore y documentar Fase 1F`.

Criterios pendientes:

- Revisar y aceptar la ubicación oficial `dev-repo`.
- Aprobar el contenido incluido y la cuarentena de artefactos.
- Aprobar el checkpoint Git y sus mensajes.
- Decidir la revisión de la observación de zona horaria.
- Autorizar cualquier sincronización con activo, producción o `helpdesk`.

No se ha declarado aceptación formal ni se ha ejecutado ninguna operación de escritura en Git.

FASE 1F — CONSOLIDACIÓN LISTA PARA REVISIÓN
