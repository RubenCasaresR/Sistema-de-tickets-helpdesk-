# HelpDesk 2.0 — Release Candidate 1

Fecha: 2026-11-26

Estado: **RC1 candidato, no listo para producción**. Checkpoint de código validado en aislamiento; el push, el despliegue, las migraciones sobre `helpdesk`/producción y el endurecimiento productivo siguen pendientes de autorización y de resolver los bloqueadores indicados.

Actualización de cierre: el proveedor SSO fue localizado y el consumo único/rechazo de replay se implementó y validó en staging con 14/14 comprobaciones complementarias. Las 133 pruebas existentes volvieron a PASS. El estado actualizado y la checklist empresarial están en [Deployment Readiness](helpdesk-2.0-deployment-readiness.md); prevalece su veredicto **NO-GO**. La sesión real de intranet y los requisitos productivos siguen pendientes.

## 1. Resumen ejecutivo

Se consolidó el trabajo de seguridad, motor de estados, consistencia transaccional, SLA y rediseño visual en cuatro commits locales sobre la rama `fix/auditoria-estabilizacion`. La validación final en el entorno aislado obtuvo **133/133 PASS** en siete suites, sin regresiones de comportamiento. También se validaron operaciones reales por rol en navegador: creación de ticket por cliente, comentario de soporte con avance automático a `en_progreso` y cierre administrativo.

La base original `helpdesk` permaneció intacta. No se modificaron la aplicación activa, `source` ni producción. No se ejecutó push, merge, rebase, despliegue, migración productiva ni cambio de credenciales reales.

RC1 no se declara listo para producción porque faltan el SSO E2E desde una sesión real de intranet, el endurecimiento de Apache/PHP, una copia de respaldo nueva para el despliegue, el usuario de base de datos de producción y la validación post-despliegue. El replay ya se rechaza en staging.

## 2. Estado inicial y final de Git

- Rama: `fix/auditoria-estabilizacion`.
- Estado inicial: HEAD `489b840cc77e5781db6fa31cdca2400541a4a5bd`, árbol sucio con 47 archivos modificados, 5 eliminados y 14 no rastreados.
- Commits locales creados:
  - `8977bcf` — `fix(security): consolidar controles 0D y cierre de exposiciones` (24 archivos, +1413/−167).
  - `e067812` — `feat(tickets): centralizar estados, consistencia y SLA` (18 archivos, +3029/−285).
  - `3b345ef` — `feat(ui): aplicar rediseño visual y shell responsive` (12 archivos, +4155/−209).
  - `0f120fc` — `chore(checkpoint): registrar evidencia y cuarentena de artefactos` (10 archivos, +218/−61).
- Checkpoint de código RC1: `0f120fc`.
- Este informe se registra en un commit de documentación posterior; el SHA exacto queda en `git log`.
- No se ejecutó push, merge, rebase, force-push ni despliegue.
- El árbol de trabajo solo debe contener, antes del cierre documental, este informe y las actualizaciones de `AGENTS.md`/roadmap.

## 3. Archivos creados y modificados

### Seguridad 0D (`8977bcf`)

- Endurecimiento de autenticación, sesiones, SSO, restablecimiento de contraseña, uploads, descargas y borrado de archivos.
- Cabeceras/CSP centralizadas en `includes/security_headers.php`.
- Configuración de producción fail-closed en `includes/config.php`; `.env.example` con usuario dedicado y valores de ejemplo.
- Reglas `.htaccess` para rutas privadas, uploads y storage.
- Suites de seguridad y contraseñas actualizadas.
- Documentación: `docs/security/deployment-review.md`, `docs/testing/phase-0d-closeout.md` y actualización de la regresión de seguridad.

### Motor de estados, consistencia y SLA (`e067812`)

- Nuevo `includes/ticket_state_service.php` como punto único de transición de `tickets.estado`.
- Integración en tickets, comentarios, tareas, split, cron SLA y sincronización tarea-ticket.
- Suites `STATE-001..STATE-026`, `CONS-001..CONS-016` y `SLA-001..SLA-005`.
- Documentación de arquitectura, regresión estatal, consistencia y cierre 1B.

### Rediseño visual (`3b345ef`)

- Nueva capa `assets/css/redesign.css`.
- Shell, sidebar/topbar, navegación móvil, dark mode y componentes compartidos.
- Actualización de login/register, dashboard, tickets, detalle, tareas, reportes, perfil y administración.
- Corrección de colisión de variables del header, marca compacta `HelpDesk` y alineación móvil de cards.
- Documentación: `docs/design/visual-proposal.md`.

### Documentación, pruebas y cuarentena (`0f120fc`)

- Actualización de runbook local, evidencia de registro y cierre 1F.
- Cuarentena registrada en Git: `zmx`, `zmx-1.0.1-linux-x86_64.tar.gz`, `menu_test.html`, `_tables.php` y `.ftpquota`.
- Sin artefactos binarios, respaldos, logs, adjuntos, `.env` ni credenciales en los commits.

## 4. Respaldos generados y verificados

- Respaldo privado existente: `0d-pre-20261124-121506`, fuera del repositorio y del document root.
- Verificación registrada: hashes coincidentes, `Differences : 0` y `BACKUP_HASH_VERIFIED`.
- Cuarentena privada: `0d-20261124`, con `manifest.json` y `sha256.txt`; los hashes de los cinco artefactos coinciden.
- No se generó un respaldo nuevo durante esta ronda RC1 porque no se modificaron el esquema ni los datos de `helpdesk`.
- Antes de cualquier despliegue se exige un respaldo nuevo, verificado y con restauración de ensayo.

## 5. Estado del entorno aislado

- Aplicación de pruebas: `%LOCALAPPDATA%\HelpDesk\test-env\app`.
- Base de pruebas: `helpdesk_v2_dev`; `APP_ENV=testing`.
- Servidor de pruebas: `http://127.0.0.1:8099` con `test-env\router.php`.
- Navegador de validación: Chrome headless con CDP en `127.0.0.1:9223`.
- La aplicación de pruebas se sincronizó con los archivos versionados de RC1; se conservaron `.env`, sesiones, uploads y fixtures sintéticos fuera del repositorio.
- El mailer de pruebas conserva una captura JSON local en `mail-captured.log`; es una adaptación exclusiva del entorno aislado y no forma parte del código versionado. El mailer de producción no registra destinatarios ni cuerpos.
- La guarda de `includes/config.php` que exige `helpdesk_v2_dev` solo se activa con `APP_ENV=testing`; no afecta producción.
- No se copiaron logs, sesiones, uploads, secretos, correos capturados ni resultados de pruebas al repositorio.

## 6. Procedimiento de restauración y despliegue

### Antes del despliegue

1. Obtener autorización expresa y ventana de cambio.
2. Generar un respaldo nuevo de la base y de los archivos, fuera del repositorio y del document root, con hashes y manifiesto.
3. Restaurar ese respaldo en una base aislada y verificar tablas, filas, FKs, índices, triggers y `_migrations`.
4. Provisionar un usuario de base de datos dedicado con solo DML sobre la base de producción; retirar permisos sobre bases de prueba.
5. Configurar `.env` de producción con `APP_ENV=production`, `DB_USER`/`DB_PASS` dedicados, `BASE_URL`, `UPLOAD_PATH` fuera del document root y `MAIL_BASE_URL` HTTPS.
6. Validar HTTPS, HSTS, `ServerTokens Prod`, `ServerSignature Off`, `expose_php=Off`, una única fuente de cabeceras, `RewriteBase` y compatibilidad de `.htaccess` con el MPM/PHP de producción.

### Despliegue

1. Publicar el código del checkpoint RC1 sin `.env`, logs, uploads, respaldos ni artefactos.
2. Aplicar las migraciones `008` y `009` solo con respaldo verificado y autorización; son forward-only y no deben editarse.
3. Verificar 70 índices, 11 migraciones, el índice único `uq_ticket_split_comentario` y la ausencia de la copia no única de `comentario_id`.
4. Ejecutar smoke de login, tickets, comentarios, tareas, adjuntos, estados, SLA, correo deshabilitado/aislado y comprobaciones de seguridad.
5. Confirmar que `helpdesk` y los datos existentes conservan sus conteos y que no se exponen rutas privadas.

### Reversión

1. Activar modo mantenimiento y detener escrituras.
2. Identificar el checkpoint anterior autorizado y conservar el paquete actual; comprobar compatibilidad antes de revertir código.
3. Conservar un respaldo post-fallo y los adjuntos antes de sobrescribir datos. Identificar escrituras posteriores al corte: tickets nuevos, comentarios, historial, tareas, usuarios y archivos.
4. Evaluar rollback de código sin restaurar BD solo si su compatibilidad está demostrada. Si se necesita restauración, ensayarla en una base aislada y conciliar el delta posterior. No existe un reconciliador automático validado: mantener mantenimiento si la recuperación íntegra no está demostrada.
5. No restaurar el respaldo pre-migración sobre producción si elimina tickets nuevos sin decisión explícita del responsable de negocio. La decisión debe aprobar reparación hacia adelante, recuperación del delta o una pérdida documentada; ver la sección 12 del informe de readiness.
6. Invalidar sesiones, verificar conteos conciliados, login, tickets y adjuntos, y reabrir solo con aprobación. Registrar evidencia y conservar respaldos pre-migración y post-fallo hasta cerrar la retención.

El cierre original de este informe no ejecutó restauración ni despliegue. Los ensayos posteriores de restauración en staging están detallados en Deployment Readiness; producción sigue intacta.

## 7. Resultados de validaciones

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

- `php -l` sobre el árbol de aplicación: OK.
- `node --check assets/js/app.js`: OK.
- `composer validate --no-check-publish`: válido con warning de lock desactualizado y licencia; no se actualizaron dependencias.
- `git diff --check`: sin errores de whitespace.
- Integridad de `helpdesk`: 22 tablas, 28 FKs, 1 trigger, 9 migraciones, 4 tickets, 7 usuarios y 0 adjuntos; sin cambios.
- Validación visual: dashboard, tareas, ticket, usuarios, creación, perfil, categorías, etiquetas, edición de usuario, login/register, cliente y dark mode; sin overflow horizontal a 390 px.
- Operaciones reales en navegador con datos sintéticos: cliente creó un ticket; soporte registró un comentario y el ticket pasó a `en_progreso`; administrador lo cerró y la UI mostró el bloqueo de nuevos comentarios.
- Incidencia de validación: la primera corrida de seguridad/contraseñas falló porque la sincronización reemplazó el mailer de pruebas y perdió la captura local. Se restauró la captura JSON exclusiva de `test-env` y ambas suites volvieron a PASS; no se modificó el mailer versionado para ocultar el fallo.

## 8. Riesgos pendientes

1. SSO E2E desde sesión real pendiente. El proveedor existe y el replay fue corregido/validado en staging; persisten el token en URL, las ACL del almacén local y la necesidad de aceptar el contrato de secreto compartido sin audiencia.
2. Endurecimiento productivo no aplicado: `ServerTokens Prod`, `ServerSignature Off`, `expose_php=Off`, HSTS/HTTPS, cabeceras duplicadas y `RewriteBase`.
3. CSP mantiene `unsafe-inline` y CDNs para el JavaScript actual; es un riesgo residual aceptado solo en aislamiento.
4. La cuenta de pruebas conserva DML sobre `helpdesk_phase1a_restore`; debe retirarse al cerrar la validación.
5. Hay respaldo/restauración y rollback de esquema de staging RC1, pero falta respaldo fresco de producción y ensayo de recuperación de escrituras posteriores al corte; son requisitos previos al despliegue.
6. `composer.lock` aparece desactualizado para Composer; no se actualizó por la restricción de dependencias.
7. La validación de navegador usa Chrome headless y datos sintéticos; no sustituye una prueba E2E en el Apache/cPanel de producción.
8. La app activa y `source` no contienen estos cambios; su sincronización requiere autorización.

## 9. Operaciones que requieren autorización

- Push de los commits locales y cualquier PR/merge.
- Despliegue a producción o sincronización con la app activa/`source`.
- Aplicación de las migraciones `008`/`009` a `helpdesk` o producción.
- Creación/cambio del usuario de base de datos de producción y retiro de grants de pruebas.
- Cambios en Apache/PHP, HTTPS/HSTS, CSP, cabeceras, `RewriteBase` y `.htaccess` productivo.
- Validación E2E desde una sesión real de intranet, aceptación del contrato SSO y eventual rotación de secretos.
- Generación de respaldo nuevo, restauración de ensayo y ventana de reversión.
- Cualquier envío de correo real o cambio de credenciales.

## 10. Criterios pendientes para aprobar RC1

- Validar SSO E2E con sesión real y aceptar o resolver el riesgo del token en URL; replay ya validado en staging.
- Completar el endurecimiento de producción y validarlo en el Apache/cPanel real.
- Crear y verificar un respaldo nuevo; ejecutar restauración de ensayo.
- Provisionar el usuario de base de datos de producción y retirar permisos de pruebas.
- Ejecutar smoke y pruebas de seguridad post-despliegue con correo aislado.
- Registrar aceptación formal de 0D, 1B y RC1.
- Confirmar que `helpdesk`, la app activa y `source` permanecen intactos y que no hay regresiones.

La base original `helpdesk` permaneció intacta. No se modificó la aplicación activa, `source` ni producción. No se ejecutó push ni despliegue. **RC1 no se declara listo para producción mientras SSO, endurecimiento productivo, respaldo/restauración y aceptación formal sigan pendientes.**
