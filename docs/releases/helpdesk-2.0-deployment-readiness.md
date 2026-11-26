# HelpDesk 2.0 — Deployment Readiness

Fecha: 2026-11-26
Estado: **NO-GO**
Alcance: staging aislado, validación técnica y preparación de despliegue. No autoriza producción.

## 1. Resumen ejecutivo

La RC1 fue validada en un staging aislado con base propia, Apache/HTTPS, proveedor SSO real localizado y copiado, migraciones 008/009, respaldo/restauración y pruebas funcionales. Las 133 pruebas existentes volvieron a PASS, el flujo E2E de staging completó ticket, adjunto, comentarios, tarea, resolución, cierre, reportes y SLA, y las pruebas SSO complementarias obtuvieron 14/14 PASS.

El veredicto es **NO-GO** porque todavía no se validó el login SSO real desde la intranet, no existe un respaldo fresco autorizado de producción, no se provisionó el usuario de BD de producción y no se aplicó el endurecimiento de Apache/TLS en el entorno real. La base `helpdesk` no se modificó.

## 2. Estado de Git

- Rama: `fix/auditoria-estabilizacion`.
- Base de esta tarea: HEAD `04560ed6ba5936f33669288ae64af86cd3cad286` (`docs(release): preparar informe RC1`).
- El cierre incluye `includes/intranet_sso.php`, este informe y la actualización de `docs/releases/helpdesk-2.0-rc1.md` en un único commit local.
- El SHA del commit de cierre se reporta en la entrega al administrador; no se incluye dentro del propio archivo para evitar autorreferencia.
- Después del commit el árbol queda limpio; no se ejecutó push, merge, rebase, force-push ni despliegue.
- `git diff --check`: sin errores de whitespace antes del commit.
- La copia de `test-env` recibió únicamente `includes/intranet_sso.php`; no se alteró el mailer de pruebas ni el código versionado para ocultar fallos.

## 3. Archivos y alcance

- Código modificado en desarrollo: `includes/intranet_sso.php` (replay SSO single-use y logging de error sin PII; incluido en el commit local de cierre).
- Documentación incluida en el mismo commit: este informe y la actualización de `docs/releases/helpdesk-2.0-rc1.md`.
- Staging: `%LOCALAPPDATA%\HelpDesk\staging-rc1`.
- Staging app: `%LOCALAPPDATA%\HelpDesk\staging-rc1\app`.
- Apache aislado: `%LOCALAPPDATA%\HelpDesk\staging-rc1\apache\conf\httpd-rc1.conf`.
- Runner temporal de migraciones: `%LOCALAPPDATA%\HelpDesk\staging-rc1\tools\run_staging_migration.php` (fuera del repo).
- Secretos de staging: `%LOCALAPPDATA%\HelpDesk\staging-rc1\secrets\` (fuera del repo; no reproducir).
- Base de staging: `helpdesk_rc1_staging`.
- Bases de ensayo: `helpdesk_rc1_restore` y `helpdesk_rc1_rollback`.
- No se modificaron `helpdesk`, la app activa, `source`, Apache activo ni producción.
- No se cambiaron credenciales reales. Los usuarios de BD creados son solo de staging.

## 4. Entorno de staging

- `APP_ENV=production`, `DB_NAME=helpdesk_rc1_staging`, `DB_USER=hd2_rc1_app`, `BASE_URL=/helpdesk`.
- Usuario de aplicación `hd2_rc1_app`@localhost: solo DML sobre `helpdesk_rc1_staging`.
- Usuario de migraciones `hd2_rc1_migrator`@localhost: DDL/DML solo sobre `helpdesk_rc1_staging`.
- `UPLOAD_PATH`, `LOG_PATH` y `SSO_REPLAY_PATH` fuera del app root.
- Correo desactivado: `MAIL_USER`/`MAIL_PASS` vacíos y puerto 1; no se envió correo real.
- Usuarios sintéticos: admin, soporte y cliente de staging; credenciales solo en `staging-rc1\secrets\staging-users.env`.
- La base de staging se importó desde el respaldo de pruebas pre-008 `helpdesk_v2_dev-before-008-20261118-131307.sql`; contiene datos restaurados y debe tratarse como privada.

## 5. SSO

### 5.1 Componente real

- El proveedor real existe en `<INTRANET_ROOT>\src\SSO.php` y `<INTRANET_ROOT>\public\sso.php`; esto corrige el hallazgo previo de componente ausente.
- Contrato: token `base64url(payload).base64url(HMAC-SHA256)`, payload `email|name|role|exp`, TTL por defecto 120 s.
- `SSO::verify()` valida firma con `hash_equals`, email válido y expiración.
- Secreto desde `INTRANET_SSO_SECRET` o `.env` de la intranet; fallback `dev-only-change-me`.
- El secreto real está configurado en el `.env` de la intranet con longitud 44; no se reproduce su valor.
- Staging usa una copia de la intranet en `%LOCALAPPDATA%\HelpDesk\staging-rc1\interfaz_intranet` con un secreto de prueba de longitud 64; no usa el `.env` real.
- La intranet registra `helpdesk` con `sso=1` y URL `/helpdesk/index.php`.
- `public/sso.php` exige sesión/rol de la intranet antes de emitir el token.

### 5.2 Puente HelpDesk

- `includes/intranet_sso.php` resuelve `dirname(__DIR__, 2) . '/interfaz_intranet/src/SSO.php'`.
- `index.php` y `login.php` intentan SSO antes del login local.
- Rechaza secreto vacío, `dev-only-change-me` o longitud menor a 32.
- Usuario existente: conserva rol y estado; usuario inactivo es rechazado.
- Usuario nuevo: se crea activo con rol `cliente` y password aleatorio; los roles staff/admin deben preexistir.
- Tras autenticar: `session_regenerate_id(true)`, nuevo `session_token` en BD y regeneración de CSRF.
- El token viaja en la URL; el log de staging no registra query string.
- Los errores internos del puente registran un mensaje genérico, sin `$e->getMessage()`, para no filtrar correos ni valores de BD a los logs.

### 5.3 Replay single-use

- Implementado en `includes/intranet_sso.php`:
  - `helpdeskSsoReplayPath()`
  - `helpdeskSsoTokenExpiry()`
  - `helpdeskSsoReplayConsume()`
- Almacén: `SSO_REPLAY_PATH` o `dirname(UPLOAD_PATH)/sso_replay`.
- Archivo por `hash('sha256', token)`, apertura atómica con `fopen(..., 'x')`, expiración, permisos 0600 intentados y limpieza probabilística.
- Falla cerrado si no puede crear el directorio o el marcador exclusivo; no crea usuario ni sesión. El marcador creado bloquea usos posteriores aunque falle la escritura de sus metadatos de expiración; ese caso puede dejar un archivo sin limpieza automática.
- El token se consume antes de consultar o crear el usuario; un fallo posterior de BD exige un token nuevo.
- Solo guarda hash y expiración; no guarda el token.
- Limitación: almacén local de un solo host; multi-nodo requeriría almacén compartido.
- En Windows/NTFS `chmod 0600` no impone ACL; el directorio está fuera del webroot y debe restringirse por ACL.

### 5.4 Resultados SSO en staging

- Token de cliente nuevo: primer acceso terminó en `mis_tickets.php`; usuario creado como `cliente` activo.
- El ID de sesión cambió después del SSO y `usuarios.session_token` quedó poblado.
- Token de administrador existente: terminó en `panel_admin.php` y conservó el rol.
- Token con rol `admin` para un correo nuevo: el usuario se creó como `cliente`, sin escalada de privilegios.
- Replay con cookie jar nuevo: segundo acceso terminó en `login.php`; token rechazado.
- Token expirado: rechazado y sin creación de usuario.
- Almacén de replay no disponible: rechazo fail-closed, sin creación de usuario; almacén restaurado después.
- Secreto inseguro `dev-only-change-me`: token rechazado y formulario local mostrado.
- Login local con SSO deshabilitado: admin accedió a `panel_admin.php`.
- Logs revisados: sin token, sin query `sso=` y sin correos sintéticos.
- Resultado complementario: `SSO_RC1=14/14 PASS`.
- No se validó el login real desde la intranet: requiere una cuenta/sesión real autorizada y no se modificó la intranet.

### 5.5 Riesgos residuales SSO

- El token viaja en la URL y puede quedar en historial, `Referer` o proxies. Mitigaciones actuales: TTL 120 s, single-use, `Referrer-Policy`, logs sin query y HTTPS; la solución definitiva sería POST/código de un solo uso.
- El almacén de replay es local y de un solo host; en multi-nodo requiere almacén compartido. En Windows/NTFS la protección efectiva depende de ACL, no de `chmod 0600`.
- El login real desde la intranet sigue pendiente; la copia de staging no sustituye una prueba con sesión real.
- El contrato no incluye `audience`/`issuer`: el secreto es compartido con los legados y su compromiso permitiría forjar tokens. La rotación debe coordinarse y evaluarse un identificador de audiencia.
- El token se consume antes de completar la BD; un fallo transitorio obliga a emitir uno nuevo.
- Los usuarios nuevos desde SSO se crean activos como `cliente`; staff/admin deben pre-provisionarse y aprobarse por el procedimiento interno.

## 6. Apache, HTTPS y cabeceras

- Apache 2.4.58 aislado en `127.0.0.1:8089` (HTTP) y `127.0.0.1:8443` (HTTPS).
- `Alias /helpdesk` a la app staging; `AllowOverride All`; SSL con certificado self-signed de XAMPP.
- `ServerTokens Prod`, `ServerSignature Off`, `expose_php Off`, `display_errors Off`, `log_errors On`.
- Log de acceso sin query string (`%m %U %H`) para no registrar `sso=`.
- `httpd -t`: `Syntax OK`.
- HTTP `8089` responde 301 a `https://127.0.0.1:8443/helpdesk/login.php`.
- HTTPS login responde 200; `Server: Apache` sin versión; sin `X-Powered-By`.
- Cabeceras en respuestas dinámicas: HSTS, `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, COOP/CORP y CSP.
- Cabeceras en estáticos: misma política mediante el bloque estático de `.htaccess`.
- HSTS: `max-age=31536000; includeSubDomains`; no se envía por HTTP.
- Cookie: `PHPSESSID=...; path=/helpdesk/; secure; HttpOnly; SameSite=Strict`; `Max-Age=28800`.
- Rutas sensibles devolvieron 403: `.env`, `vendor/autoload.php`, `migrate.php`, `storage/.htaccess`, `uploads/tickets/test.php`, `includes/config.php`, `composer.json`, `docs/releases/helpdesk-2.0-rc1.md`.
- Listados de directorio devolvieron 403: `/uploads/`, `/storage/`, `/vendor/`, `/includes/`, `/docs/`.
- Asset público `/assets/css/style.css` devolvió 200.
- Logout respondió 200 y el acceso posterior a `mis_tickets.php` redirigió a `login.php?expired=1`.

### 6.1 Observaciones de Apache

- El `.htaccess` de RC1 todavía define cabeceras globales; la app también las envía. En staging se validó la variante de una sola fuente limitando `.htaccess` a estáticos. Antes de producción debe consolidarse una sola fuente para respuestas dinámicas.
- `SESSION_NAME` solo se aplica con `APP_ENV=testing`; en staging/producción la cookie sigue siendo `PHPSESSID`. Los flags son correctos, pero el nombre debe revisarse si se requiere aislamiento por aplicación.
- CSP mantiene `unsafe-inline` y CDNs para el JavaScript actual; es un riesgo residual aceptado solo en staging.
- `uploads/tickets/.htaccess` usa `php_flag engine off`; con PHP-FPM puede no existir. La regla raíz que deniega `uploads/` sigue siendo la protección principal.
- `RewriteBase /helpdesk` y `BASE_URL=/helpdesk` asumen subdirectorio; si se publica en la raíz del dominio deben cambiarse juntos.
- El certificado de staging es self-signed; no sirve como validación de TLS productivo.

## 7. Base de datos y migraciones

### 7.1 Esquema de staging

- Origen: respaldo de pruebas pre-008, no respaldo de producción.
- Pre-008: 22 tablas, 128 columnas, 69 índices, 28 FKs, 1 trigger, 9 migraciones.
- Post-008/009: 22 tablas, 129 columnas, 70 índices, 28 FKs, 1 trigger, 11 migraciones.
- Pre-008 ya tenía `tickets.primera_respuesta_at`; 008 agregó `tickets.fecha_resolucion`.
- 008 agregó índices únicos `uq_tickets_folio`, `uq_password_resets_token` y `uq_ticket_split_comentario`.
- 009 retiró la copia no única de `ticket_split.comentario_id` y conservó el índice único.
- Postcondiciones verificadas: `uq_ticket_split_comentario` con `NON_UNIQUE=0`; sin índice `comentario_id`; trigger de folios presente.
- Idempotencia: re-ejecutar 008 reporta 1 cambio por recreación del trigger; 009 no reporta cambios. El resultado final es idempotente, pero 008 no es un no-op estricto.

### 7.2 Restauración y rollback

- `helpdesk_rc1_restore` se creó desde el dump post-008/009 y reprodujo 22/129/70/28/1/11, con las mismas columnas, índice único y trigger.
- `helpdesk_rc1_rollback` se creó desde el respaldo pre-008 y reprodujo 22/128/69/28/1/9, sin `fecha_resolucion`, sin índice único de split y con el índice no único original.
- Los conteos de filas de `tickets`, `usuarios`, `comentarios_ticket`, `archivos_ticket`, `tareas` y `_migrations` coincidieron entre staging y restore.
- El rollback de aplicación requiere además revertir el código a la versión compatible; no se probó un rollback productivo.

### 7.3 Base original

- `helpdesk` conserva 22 tablas, 28 FKs, 1 trigger, 9 migraciones, 4 tickets, 7 usuarios, 4 comentarios, 0 archivos y 0 tareas.
- No se aplicaron 008/009 a `helpdesk`.
- No se escribió en `helpdesk` durante esta ronda.
- `helpdesk_v2_dev` conserva 22 tablas y 11 migraciones.

## 8. Respaldo y restauración

- Dump de staging post-008/009: `helpdesk_rc1_staging-post-008-20261126-102224.sql`.
- Ubicación: `%LOCALAPPDATA%\HelpDesk\staging-rc1\backups` (fuera del repo y del document root).
- Tamaño: 43,697 bytes.
- SHA-256: `0D83187CBCB6CED29BC7A455C23A998381D91B73FDE2EA39DBBF2FBC3430F460`.
- Manifiesto: `helpdesk_rc1_staging-post-008-20261126-102224.manifest.json`.
- Hash auxiliar: `helpdesk_rc1_staging-post-008-20261126-102224.sha256`.
- Restauración verificada en `helpdesk_rc1_restore`.
- Rollback de esquema verificado en `helpdesk_rc1_rollback` desde el pre-008.
- No existe un respaldo fresco autorizado de producción. El dump de staging no es autorización para producción.
- Las bases `helpdesk_rc1_restore` y `helpdesk_rc1_rollback` son evidencia de staging; no recrear ni eliminar sin autorización.
- En el cierre de versionado no se generó un dump nuevo ni se repitieron restauraciones: se revalidó el SHA-256 del respaldo existente. Las pruebas SSO añadieron únicamente usuarios sintéticos a staging, posteriores a ese dump; no se afirma que el dump represente esos fixtures nuevos.

## 9. Pruebas

### 9.1 Suites existentes

| Suite | Resultado |
|---|---|
| Funcional `phase1a` | 31/31 PASS |
| Registro `REG-001..REG-015` | 15/15 PASS |
| Seguridad prioritaria | 28/28 PASS |
| Contraseñas `PW-001..PW-012` | 12/12 PASS |
| Estados `STATE-001..STATE-026` | 26/26 PASS |
| Consistencia `CONS-001..CONS-016` | 16/16 PASS |
| SLA `SLA-001..SLA-005` | 5/5 PASS |
| **Total** | **133/133 PASS** |

- Las suites se ejecutaron contra `test-env` y `helpdesk_v2_dev` después de sincronizar el fix SSO.
- `php -l` sobre 67 archivos PHP de la app (sin `vendor/`): 0 errores.
- Los 20 fallos de `php -l` en `vendor/` corresponden a archivos `.phpt`/legacy de HTMLPurifier, no a código de ejecución de la app.
- `composer validate --no-check-publish`: válido con warning de `composer.lock` desactualizado y licencia no declarada; no se actualizaron dependencias.
- `git diff --check`: sin errores.
- `helpdesk` permaneció intacta: 22 tablas, 28 FKs, 1 trigger, 9 migraciones, 4 tickets, 7 usuarios, 4 comentarios, 0 archivos y 0 tareas; 008/009 no están aplicadas.

### 9.2 E2E de staging

- Ticket sintético `TCK-00010` creado por cliente; estado inicial `abierto`.
- Adjunto subido y descargado por cliente y soporte; registro en `archivos_ticket` y archivo en storage de staging.
- Comentario público de soporte: visible al cliente y avance a `en_progreso`; `primera_respuesta_at` registrada.
- Nota interna: visible a soporte, oculta al cliente.
- Tarea vinculada creada y completada; el ticket pasó a `resuelto`.
- Resolución por soporte y cierre por administrador con fechas `fecha_resolucion` y `fecha_cierre`.
- Ticket cerrado: comentario y subida rechazados con HTTP 409; UI sin formulario de comentario.
- Reporte de soporte incluyó el ticket; cron SLA ejecutó sin errores.
- Cliente no pudo abrir `admin/usuarios.php`.
- Resultado: `E2E_RESULT=PASS`.

### 9.3 Pruebas SSO complementarias

- `SSO_RC1=14/14 PASS` en staging, sin alterar las 133 suites existentes.
- Cubre login de cliente, rol, estado activo, regeneración de sesión, rotación de `session_token`, replay, expiración, mapeo de roles, administrador existente, almacén no disponible y restauración del almacén.
- La prueba usa la copia de intranet de staging y su secreto de prueba; no usa el secreto real.
- Ejecutor privado del ensayo: `%LOCALAPPDATA%\HelpDesk\staging-rc1\runtime\sso_rc1_tests.php`, ejecutado con PHP 8.2.12 de XAMPP. Permanece fuera del repositorio junto con la configuración aislada.
- Incidencia del ensayo: la primera corrida apuntó al emisor local equivocado y los accesos válidos fallaron por firma distinta. Se corrigió únicamente la ruta del emisor del fixture hacia la copia aislada; la corrida final obtuvo 14/14 PASS sin cambiar criterios ni el secreto real.

## 10. Bloqueadores y riesgos

| ID | Bloqueador | Estado | Acción requerida |
|---|---|---|---|
| B1 | SSO real end-to-end no validado | Abierto | Probar con cuenta/sesión real de intranet y aprobar mapeo de roles |
| B2 | Sin respaldo fresco autorizado de producción | Abierto | Generar, hashear y restaurar en base aislada antes de migrar |
| B3 | Usuario de BD de producción no provisionado | Abierto | Crear usuario DML dedicado; migrador separado; sin root |
| B4 | Apache/TLS/headers de producción no aplicados | Abierto | Configurar HTTPS real, HSTS, headers únicos, logs sin token y `RewriteBase` |
| B5 | Despliegue y smoke productivo no ejecutados | Abierto | Autorizar ventana, publicar, migrar y validar |
| B6 | SMTP real no validado | Abierto | Configurar y probar correo con destinatarios controlados |
| B7 | Cabeceras duplicadas en `.htaccess` de RC1 | Abierto | Consolidar una sola fuente antes de producción |
| B8 | `SESSION_NAME` no se aplica fuera de testing | Abierto | Decidir si se requiere nombre de cookie distinto |
| B9 | CSP con `unsafe-inline` y CDNs | Residual | Aceptar formalmente o planificar nonces/hashes y autoalojamiento |
| B10 | `composer.lock` desactualizado | Residual | Resolver con autorización; no se actualizó en esta fase |
| B11 | `SSO_REPLAY_PATH` local y ACL NTFS | Residual | Restringir ACL; usar almacén compartido si hay multi-nodo |
| B12 | `hd2_test_app` con DML extra en restore y mailer PII en `app-restore` | Residual | Limpiar permisos y logging de pruebas con autorización |
| B13 | Docs antiguos con rutas locales | Residual | Sanear antes de publicar documentación |
| B14 | Publicación remota de RC1 no autorizada | Abierto | Commit local autorizado en este cierre; push/PR/merge requieren autorización separada |

## 11. Procedimiento de despliegue propuesto

### 11.1 Checklist ejecutable por tipo de acceso

**Realizables en staging**

- [x] Ejecutar secuencialmente las siete suites existentes: 133/133 PASS, conservando identificadores y criterios.
- [x] Comprobar SSO con secreto de prueba: consumo único, replay, expiración, sesión, roles y almacén no disponible: 14/14 PASS.
- [x] Ejecutar E2E de ticket, adjunto, comentarios, tarea, resolución, cierre, reporte y SLA.
- [x] Verificar HTTPS aislado, cabeceras, cookie, redirección y rutas privadas/listados bloqueados.
- [x] Ensayar respaldo, restauración post-008/009 y recuperación del esquema pre-008 en bases independientes.
- [x] Revisar documentación para excluir credenciales, tokens, correos y rutas personales.
- [ ] Ensayar el paquete exacto que se desplegará después de resolver o aceptar los residuales; adjuntar SHA y evidencia.

**Requieren acceso administrativo real**

- [ ] Aprobar política de roles y probar SSO desde una sesión real de intranet, con replay y expiración.
- [ ] Generar respaldo fresco de producción con manifiesto/SHA-256, acceso restringido, retención y restauración aislada verificada.
- [ ] Crear cuenta DML de aplicación y migrador separado; verificar grants sin publicar credenciales.
- [ ] Configurar secretos, rutas privadas y ACL del almacén de replay para la identidad de PHP; validar persistencia y capacidad de escritura.
- [ ] Configurar DNS/TLS, Apache/cPanel/PHP, cabeceras únicas, logs sin query, bloqueo web de scripts CLI y compatibilidad de `.htaccess`.
- [ ] Configurar SMTP con destinatarios controlados, cron SLA sin solapamiento, monitoreo y retención de logs.
- [ ] Resolver o aceptar por escrito CSP, cookie, lock de Composer y riesgos residuales SSO; autorizar separadamente cualquier cambio pendiente.

**Necesitan ventana de mantenimiento**

- [ ] Identificar responsable técnico, decisor de negocio y plazo máximo para rollback.
- [ ] Bloquear escrituras web y pausar cron/integraciones antes del respaldo final; registrar hora de corte UTC y conteos.
- [ ] Verificar el respaldo final, publicar el commit aprobado y aplicar 008/009 por CLI con el migrador.
- [ ] Recargar Apache/PHP, comprobar esquema y ejecutar smoke controlado antes de reabrir escrituras.
- [ ] Si falla, conservar dump y adjuntos del estado fallido y aplicar la decisión de reversión de la sección 12.
- [ ] Reabrir servicio solo con aprobación, monitoreo activo y evidencia firmada.

**Evidencia necesaria para GO**

- [ ] Autorización del cambio, commit exacto y paquete reproducible; nunca incluir secretos en el paquete.
- [ ] Manifiesto, hashes y restauración aislada del respaldo final; conteos y esquema comparados.
- [ ] 133 pruebas existentes PASS, pruebas SSO complementarias y E2E del paquete final; logs privados conservados fuera del repo.
- [ ] SSO real, rol correcto, sesión regenerada, token único, expiración y fallo cerrado del almacén comprobados en el entorno objetivo.
- [ ] TLS/certificado real, cookies, cabeceras únicas, 403/estáticos y logs sin datos personales verificados.
- [ ] Esquema objetivo validado: 70 índices, 11 migraciones, FKs y trigger conservados; conteos/datos conciliados con las escrituras de smoke.
- [ ] Correo controlado, cron y monitoreo operativos; rollback ensayado incluyendo tratamiento de escrituras posteriores.
- [ ] B1–B6 cerrados, restantes riesgos resueltos o aceptados formalmente y aprobación empresarial registrada.

La autorización para abrir una ventana de instalación no equivale a GO de servicio: se mantiene NO-GO hasta verificar la evidencia anterior.

### 11.2 Antes del despliegue

1. Obtener autorización expresa, ventana de cambio y responsable de rollback.
2. Congelar cambios y confirmar rama/commit que se desplegará.
3. Generar respaldo nuevo de archivos y BD de producción, fuera del repo y del document root, con manifiesto y SHA-256.
4. Restaurar ese respaldo en una base aislada y verificar tablas, filas, FKs, índices, trigger y `_migrations`.
5. Provisionar usuario de aplicación con DML únicamente y usuario de migración separado; no usar root.
6. Configurar `.env` de producción: `APP_ENV=production`, `DB_*`, `BASE_URL`, `UPLOAD_PATH`, `LOG_PATH`, `SSO_REPLAY_PATH`, `INTRANET_SSO_SECRET`, `MAIL_*` y `MAIL_BASE_URL` HTTPS.
7. Validar Apache/cPanel: HTTPS, certificado real, HSTS, `ServerTokens Prod`, `ServerSignature Off`, `expose_php=Off`, headers únicos, logs sin query y `RewriteBase`.
8. Confirmar que `migrate.php` y `cron_evaluar_sla.php` no son accesibles por web.

### 11.3 Despliegue

1. Publicar el código autorizado sin `.env`, logs, uploads, respaldos, secretos ni artefactos.
2. Mantener `composer.lock`; no ejecutar `composer update` sin autorización. Usar el `vendor` validado o `composer install --no-dev --optimize-autoloader` sin alterar el lock.
3. Aplicar 008 y 009 por CLI con el usuario migrador, solo después del respaldo verificado.
4. Verificar 70 índices, 11 migraciones, `uq_ticket_split_comentario` único y ausencia del índice no único `comentario_id`.
5. Configurar/recargar Apache y PHP; verificar `Server`, `X-Powered-By`, HSTS y rutas 403.
6. Ejecutar smoke: login local, SSO real, crear ticket, adjuntar, comentar público/interno, tarea, resolver, cerrar, reporte, SLA y logout.
7. Verificar que `helpdesk`/producción conserva conteos y que no hay errores ni PII en logs.
8. Programar el cron SLA con bloqueo para evitar solapamiento.

### 11.4 Criterios de smoke

- HTTPS obligatorio y redirección HTTP correcta.
- Cookie Secure/HttpOnly/SameSite y sesión regenerada.
- SSO real single-use; replay rechazado; rol correcto.
- Ticket, adjunto, comentarios, tarea, estados, reporte y SLA funcionando.
- Rutas privadas 403; estáticos 200; sin listados.
- Sin trazas, secretos, tokens ni datos personales en logs.
- `helpdesk` y datos existentes intactos.

## 12. Reversión

1. Activar mantenimiento, detener escrituras y pausar cron/integraciones. Registrar hora UTC del incidente y del respaldo pre-migración; conservar los registros de corte.
2. Antes de sobrescribir nada, generar y hashear un respaldo del estado posterior al fallo y preservar los adjuntos. Compararlo con el corte para identificar tickets nuevos, comentarios, historial, tareas, usuarios y archivos creados o modificados después de migrar.
3. Evaluar primero rollback de código sin restaurar BD, únicamente si se demostró compatibilidad del código anterior con el esquema resultante. Las migraciones son forward-only: no editar 008/009 ni improvisar SQL inverso.
4. Si se necesita restaurar BD, hacerlo primero en una base independiente y ensayar la conciliación de las escrituras posteriores. El responsable de negocio debe decidir explícitamente entre reparación hacia adelante, restauración con recuperación del delta o pérdida de datos documentada y autorizada. **No restaurar el backup pre-migración sobre producción si eso elimina tickets nuevos sin esa decisión explícita.**
5. Si hubo escrituras posteriores, conservar relaciones, IDs/folios, usuarios, comentarios, historial, tareas y adjuntos al recuperar el delta; evitar duplicados y verificar referencias. No existe un reconciliador automático validado: si no se puede demostrar recuperación íntegra, mantener mantenimiento y escalar la decisión.
6. Solo después del ensayo y aprobación, restaurar producción y el código compatible según el procedimiento autorizado. Si no hubo escrituras posteriores, registrar igualmente evidencia de delta cero antes de restaurar.
7. Invalidar sesiones y limpiar cachés; verificar conteos conciliados, login, tickets, adjuntos y reportes. Reabrir solo con aceptación técnica y empresarial; mantener cron/integraciones detenidos hasta entonces.
8. Conservar respaldos pre-migración y post-fallo y su evidencia hasta cerrar la retención. No usar `reset --hard`, descartar cambios locales ni borrar respaldos sin autorización.

El ensayo realizado en staging valida restauración y esquema; no demuestra recuperación de un delta productivo. Esa capacidad y su responsable deben quedar acordados antes de la ventana.

## 13. GO/NO-GO

**NO-GO.**

La RC1 está técnicamente estable en staging y mantiene 133/133 PASS, pero no cumple las condiciones para producción:

- SSO real desde la intranet sin validar.
- Respaldo fresco de producción sin generar ni restaurar.
- Usuario de BD de producción sin provisionar.
- Apache/TLS/headers productivos sin aplicar.
- Despliegue y smoke productivo sin ejecutar.
- SMTP real sin validar.
- Residuales de cabeceras, CSP, `SESSION_NAME`, `composer.lock` y limpieza de pruebas.

El veredicto cambiará a GO solo cuando B1–B6 estén cerrados, B7–B14 estén resueltos o aceptados formalmente, y exista evidencia de smoke productivo y rollback ensayado.

## 14. Acciones que requieren autorización

1. Autorizar el uso de una cuenta/sesión real de intranet para validar SSO y aprobar la política de roles: nuevos usuarios SSO como `cliente`; staff/admin pre-provisionados.
2. Autorizar un respaldo fresco de producción, su restauración aislada, verificación y retención.
3. Autorizar la creación del usuario de aplicación y del usuario migrador de producción, con grants mínimos.
4. Autorizar cambios de Apache/cPanel: HTTPS real, HSTS, headers únicos, logs sin query, `ServerTokens Prod`, `ServerSignature Off`, `expose_php=Off`, `RewriteBase` y compatibilidad de `.htaccess`.
5. Autorizar la ventana de despliegue y la aplicación de 008/009 a producción después del respaldo verificado.
6. Autorizar la prueba SMTP con destinatarios controlados y el smoke post-despliegue.
7. Autorizar el ensayo de rollback y la política de mantenimiento.
8. Autorizar separadamente push/PR/merge de RC1; esta tarea autoriza únicamente un commit local de SSO y documentación.
9. Autorizar la limpieza de permisos de pruebas, mailer de `app-restore`, rutas locales en documentación y artefactos de staging cuando corresponda.
10. Aprobar responsables, corte de escrituras y política de recuperación del delta; cualquier pérdida de tickets posteriores requiere decisión empresarial explícita, nunca implícita en la autorización de rollback.

## 15. Criterios pendientes para aprobar

- SSO real validado con replay y rol correcto.
- Respaldo de producción verificado con restauración aislada.
- Usuarios de BD de producción con privilegios mínimos.
- Apache/TLS/headers validados en el entorno real.
- Migraciones 008/009 aplicadas con evidencia.
- Smoke y rollback productivos aprobados.
- Residuales aceptados por escrito o corregidos.
- Aceptación formal de la fase y autorización de despliegue.
