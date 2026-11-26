# Informe final de estabilización — HelpDesk 2.0

Fecha: 2026-11-25
Ámbito: `C:\Users\ruben\AppData\Local\HelpDesk\dev-repo`, `test-env` y pruebas aisladas.
Estado: estabilización técnica validada en aislamiento; aceptación formal y despliegue pendientes de autorización.

## 1. Resumen ejecutivo

Se completó la ronda final de estabilización sobre la copia aislada: correcciones P1, validación de seguridad, revisión de despliegue Apache, comprobación de privilegios de base de datos, propuesta visual y regresión completa.

Resultado principal: **133/133 PASS** en siete suites, sin regresiones de comportamiento detectadas. La base original `helpdesk` permaneció intacta: 22 tablas, 28 FKs, 1 trigger, 9 migraciones, 4 tickets, 7 usuarios y 0 archivos. No se aplicaron migraciones, no se crearon commits y no se modificó producción.

Se incorporaron dos controles relevantes:

- `includes/config.php` falla de forma cerrada en producción si faltan credenciales o si se intenta usar `root`.
- La instancia Apache aislada confirmó el bloqueo de rutas privadas, uploads y listados; también expuso pendientes de endurecimiento de producción.

El veredicto es: **estabilización técnica completada en aislamiento; despliegue bloqueado**. No se declara producción lista porque el SSO real no está disponible, la app activa no está sincronizada y el endurecimiento de infraestructura sigue pendiente.

## 2. Estado inicial y final de Git

### Inicio

- Rama: `fix/auditoria-estabilizacion`.
- HEAD: `489b840cc77e5781db6fa31cdca2400541a4a5bd`.
- El árbol ya contenía los cambios de las fases anteriores; no se partió de un árbol limpio.
- No se cambiaron ramas, no se reescribió historial y no se descartaron cambios locales.

### Final

- Rama y HEAD sin cambios.
- Sin commits, push, merge, rebase ni despliegue.
- 44 archivos rastreados modificados o eliminados y 13 archivos no rastreados.
- `git diff --check` terminó con código 0; solo emitió avisos de conversión LF/CRLF.
- Las eliminaciones de artefactos históricos siguen sin commit: `zmx`, `zmx-1.0.1-linux-x86_64.tar.gz`, `menu_test.html`, `_tables.php` y `.ftpquota`.
- Los cambios y archivos untracked se conservaron; no se hizo limpieza destructiva.

## 3. Archivos creados y modificados

### Documentación creada en esta ronda

- `docs/design/visual-proposal.md`: propuesta visual integral, sistema de diseño, pantallas, responsive, accesibilidad y plan por capas.
- `docs/security/deployment-review.md`: revisión de despliegue, prueba Apache aislada, privilegios y hallazgos.
- `docs/testing/final-stabilization-report.md`: este informe.

### Documentación actualizada

- `AGENTS.md`: criterios, resultados y bloqueos de despliegue.
- `docs/roadmap.md`: estado de Fase 0D y evidencia de la revisión de despliegue.
- `docs/runbooks/local-testing.md`: conteos de suites y comandos.
- `docs/security/priority-remediation.md`: alcance actualizado de seguridad.
- `docs/testing/registration-regression.md`, `security-regression.md` y `ticket-state-regression.md`: conteos y evidencias.
- `docs/architecture/ticket-state-engine.md`: contrato de estados.
- `docs/testing/phase-0d-closeout.md`, `phase-1b-consistency-review.md`, `phase-1b-final-report.md`: evidencia histórica conservada.

### Código y configuración relevante

- `includes/config.php`: guarda de producción y ruta de uploads por defecto fuera del app root.
- `includes/header.php`: corrección del separador de título y del chevron Admin; se eliminó el mojibake visible.
- `includes/security_headers.php`: cabeceras centralizadas.
- `includes/ticket_state_service.php`: recálculo de estado desde tareas.
- `tarea_form.php`, `ajax_split_ticket.php`, `ver_ticket.php`, `subir_archivo.php`, `eliminar_archivo.php`: reglas P1.
- `register.php` y `helpers/mailer.php`: registro y privacidad de logs.
- `.htaccess`, `storage/.htaccess`, `uploads/tickets/.htaccess`: exposición y ejecución de archivos.
- `scripts/state/`, `scripts/sla/`, `scripts/security/`, `scripts/registration/` y `scripts/phase1a/`: suites de validación.
- `.env.example`, `login.php`, `recuperar.php`, `restablecer.php`, `perfil.php`, `admin/usuarios.php`, `admin/usuario_editar.php`, `conexion.php`, `crear_ticket.php`, `descargar_archivo.php`, `cron_evaluar_sla.php`, `tarea_ver.php`, `tareas_helper.php`, `includes/auth_check.php`, `includes/password_policy.php`, `includes/intranet_sso.php`: cambios consolidados de fases previas.

La copia `test-env\app` se sincronizó con los archivos corregidos; sus secretos, logs, sesiones y resultados no forman parte del repositorio.

## 4. Respaldos generados y verificados

- No se generó un respaldo nuevo durante esta ronda final.
- Los respaldos existentes permanecen fuera del repositorio y fuera del document root; no se copiaron datos personales a documentación.
- No se ejecutó una restauración en esta ronda.
- La restauración post-008 en `helpdesk_phase1a_restore` fue verificada en fases previas contra tablas, filas, FKs, triggers, índices y `_migrations`.
- Las migraciones `008_reconcile_schema.php` y `009_normalize_schema_indexes.php` no se modificaron; sus hashes se mantuvieron respecto de las verificaciones previas.
- Los artefactos históricos autorizados fueron cuarentenados con manifiesto y hashes; sus eliminaciones del árbol siguen sin commit.
- La integridad de `helpdesk` se verificó durante el smoke y la suite de consistencia; permaneció intacta.

## 5. Estado del entorno aislado

- Aplicación: `C:\Users\ruben\AppData\Local\HelpDesk\test-env\app`.
- Base de pruebas: `helpdesk_v2_dev`.
- URL de pruebas: `http://127.0.0.1:8099` con `test-env\router.php`.
- `APP_ENV=testing`; `DB_NAME=helpdesk_v2_dev`; `BASE_URL=/`.
- Uploads y sesiones fuera del app root.
- La cuenta de aplicación de pruebas solo tiene SELECT/INSERT/UPDATE/DELETE sobre `helpdesk_v2_dev` y `helpdesk_phase1a_restore`; no tiene DDL ni acceso a `helpdesk`.
- El servidor PHP de pruebas, la instancia Apache aislada en `127.0.0.1:8089` y Chrome headless se detuvieron al cierre. Los puertos 8099, 8089 y 9223 quedaron sin listener.
- La instancia Apache aislada usó un document root sintético y no tocó el Apache activo ni el puerto 80.
- `composer.json` es válido, pero `composer validate --no-check-publish` termina con código 2 por el lock desactualizado y la ausencia de licencia; son advertencias preexistentes, no se ejecutó `composer update`.

## 6. Procedimiento de restauración

No se restauró ninguna base en esta ronda. El procedimiento validado en fases previas es:

1. Verificar el respaldo, sus hashes y el manifiesto fuera del repositorio y del document root.
2. Restaurar en una base aislada, nunca sobre `helpdesk` ni producción.
3. Comparar tablas, filas, FKs, índices, triggers y `_migrations`.
4. Ejecutar el smoke y las suites contra la base restaurada.
5. Documentar la evidencia y mantener la base original intacta.
6. Aplicar a producción solo con respaldo vigente, ventana autorizada y rollback probado.

## 7. Resultados de validaciones

| Suite | Resultado | Evidencia |
|---|---:|---|
| Funcional Fase 1A | 31/31 PASS | `test-env\tests\smoke-results.json` |
| Registro REG-001..REG-015 | 15/15 PASS | `test-env\tests\registration-results.json` |
| Seguridad prioritaria | 28/28 PASS | `test-env\tests\security-results.json` |
| Restablecimiento de contraseña | 12/12 PASS | `test-env\tests\password-reset-results.json` |
| Estados | 26/26 PASS | `test-env\tests\state-results.json` |
| Consistencia transaccional | 16/16 PASS | `test-env\tests\consistency-results.json` |
| SLA | 5/5 PASS | `test-env\tests\sla-results.json` |
| **Total** | **133/133 PASS** | Ejecución secuencial del 2026-11-25 |

Validaciones adicionales:

- `php -l` sin errores en los archivos PHP modificados.
- Guarda de producción: sin credenciales o con valores vacíos devuelve 500 y exit 1; `DB_USER=root` devuelve 500 y exit 1; credenciales dummy no root permiten continuar.
- Apache aislado: 29 rutas representativas; 25 rutas privadas o de mantenimiento con 403; 4 rutas públicas con 200; listado de directorios bloqueado; PHP en uploads bloqueado.
- Cabeceras: aplicación elimina `X-Powered-By`; Apache por sí solo no lo hizo. Se observaron cabeceras duplicadas y `Server` expone versiones de Apache/PHP.
- Integridad: `helpdesk` conserva 22 tablas, 28 FKs, 1 trigger, 9 migraciones, 4 tickets, 7 usuarios y 0 archivos.
- Codificación: se corrigió el título y el chevron Admin visibles; quedan caracteres corruptos en comentarios CSS y en la migración histórica 006, sin efecto visual y sin editar la migración aplicada.
- Git: sin commits y sin errores de whitespace; solo avisos LF/CRLF.

## 8. Riesgos pendientes

1. **SSO real:** falta `interfaz_intranet/src/SSO.php`; no se validó un SSO legítimo ni replay dentro de la ventana de 120 segundos. El token sigue viajando en la URL.
2. **Producción:** no se creó el usuario de BD dedicado, no se retiró el DML de pruebas sobre `helpdesk_phase1a_restore` y no se aplicó el endurecimiento de Apache/PHP.
3. **Cabeceras:** `Server` expone versiones; hay duplicidad entre Apache y la aplicación. Se requiere `ServerTokens Prod`, `ServerSignature Off`, `expose_php=Off` y una única fuente para cabeceras dinámicas.
4. **CSP:** mantiene `unsafe-inline` y CDNs por el JavaScript actual.
5. **Apache/PHP-FPM:** `php_flag engine off` puede no ser válido bajo PHP-FPM; la protección raíz de `uploads/` debe mantenerse. La regla de `storage/` mezcla sintaxis 2.2/2.4.
6. **Ruta de despliegue:** `RewriteBase /helpdesk` y `BASE_URL` por defecto asumen subdirectorio.
7. **Datos históricos:** normalización de timestamps anteriores a `2026-11-18` pendiente de autorización.
8. **App de restauración:** `test-env\app-restore\helpers\mailer.php` conserva logging PII antiguo, aunque no es la app activa.
9. **Dependencias:** `composer.lock` está desactualizado respecto de `composer.json`; no se modificó.
10. **Visual:** la propuesta no está implementada; la app activa conserva la interfaz anterior. No se validaron capturas móviles y modo oscuro finales.
11. **Sincronización:** `source` y la app activa no contienen estos cambios.
12. **Codificación:** comentarios de CSS y de la migración 006 conservan texto corrupto; no es visible, pero debe limpiarse solo en artefactos no inmutables.

## 9. Operaciones que requieren autorización

- Commit y push de los cambios actuales.
- Sincronización de `source` y de la app activa.
- Aplicación de migraciones 008/009 a `helpdesk` o producción, con respaldo verificado.
- Creación del usuario de BD de producción y retiro del acceso de pruebas a `helpdesk_phase1a_restore`.
- Endurecimiento de Apache/PHP y despliegue en producción.
- Resolución del contrato SSO y provisión del archivo/secreto reales.
- Normalización de timestamps históricos.
- Limpieza del logging PII de la app de restauración.
- Implementación de la propuesta visual por capas.
- Aceptación formal de Fase 0D/0E y autorización de Fase 1.

## 10. Criterios pendientes para aprobar la fase

- Aceptación formal de las suites y del presente informe.
- Validación de SSO legítimo y replay con el archivo real.
- Verificación de la app activa y de producción con el endurecimiento aplicado.
- Confirmación de que no hay PII en logs, documentación ni capturas publicadas.
- Migración desde cero y restauración de ensayo con rollback.
- Respaldo vigente, hashes y manifiesto antes de cualquier despliegue.
- Revisión y aprobación de commits; no se declara cierre de Fase 1 sin autorización expresa.

## Conclusión

La copia aislada queda técnicamente estable y con evidencia de 133/133 PASS. La base original `helpdesk` permaneció intacta. La app activa, `source`, producción, el SSO real y el despliegue no se tocaron.

**Veredicto: estabilización técnica completada en aislamiento; despliegue bloqueado hasta autorización y cierre de los riesgos de producción.**
