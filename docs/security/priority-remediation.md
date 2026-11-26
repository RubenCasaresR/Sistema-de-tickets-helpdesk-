# Intervención prioritaria de seguridad SEC-001/SEC-004

Fecha de ejecución: 2026-11-23

> Actualización 2026-11-25: la suite se amplió a 28 PASS con las comprobaciones de logging PII y enlaces del mailer, tickets cerrados, reglas de split y OOXML. Ver `docs/testing/security-regression.md`. El resultado inicial de 12 PASS se conserva como referencia histórica.

## 1. Alcance

Esta intervención se ejecutó únicamente sobre el repositorio local y una copia aislada de la aplicación (`test-env/app`) conectada a `helpdesk_v2_dev`. No se modificó la base original `helpdesk`, no se aplicaron migraciones, no se tocó producción y no se crearon commits.

Objetivos cubiertos:

- SEC-001: XSS almacenado en la confirmación de desactivación de usuarios.
- SEC-002: exposición de archivos, directorios y artefactos legacy.
- SEC-003: errores internos expuestos en respuestas HTTP.
- SEC-004: autorización por recurso además de por rol.

## 2. Resultado ejecutivo

| Hallazgo | Estado | Evidencia |
|---|---|---|
| SEC-001 XSS almacenado | Corregido y probado | Payload sintético escapado; sin JavaScript inline. |
| SEC-002 rutas y artefactos expuestos | Mitigado en código y entorno de pruebas | Rutas privadas devuelven 404/302; activos públicos siguen disponibles. |
| SEC-003 errores internos expuestos | Corregido y probado | Error HTTP 500 sin cuerpo con trazas; marcador solo en log aislado. |
| SEC-004 autorización por recurso | Validado sin cambios de código | Accesos ajenos denegados para cliente; staff conserva alcance global. |

Resultado de la suite prioritaria: 12 pruebas PASS, 0 FAIL.

## 3. SEC-001 — XSS almacenado

### Causa raíz

`admin/usuarios.php` construía un `onsubmit` inline interpolando un nombre de usuario escapado con `htmlspecialchars()` dentro de una cadena JavaScript. El navegador decodifica las entidades HTML antes de ejecutar el atributo, por lo que un nombre con comillas podía romper la cadena y ejecutar código.

### Corrección

- Se eliminó el `onsubmit` inline.
- El mensaje se construye en PHP con `htmlspecialchars(..., ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')` y se coloca en el atributo `data-confirm`.
- `assets/js/app.js` captura el evento `submit` de formularios con `data-confirm`, muestra `window.confirm()` y cancela el envío si el usuario rechaza.
- Se corrigió además el texto corrupto `Â¿` del mensaje.

### Prueba

La prueba `sec_xss_almacenado` usa un nombre sintético con comillas, apóstrofes y etiquetas. Verifica que la página no contiene el payload sin escapar, que no queda `onsubmit` y que el mensaje aparece escapado en el atributo.

## 4. SEC-002 — Exposiciones y artefactos

### Causa raíz

El router del entorno de pruebas servía `menu_test.html` con HTTP 200 y no bloqueaba todos los directorios ni extensiones sensibles. El `.htaccess` del proyecto tampoco cubría varios artefactos y rutas privadas. Además, los archivos `zmx`, su archivo comprimido, `.ftpquota` y `menu_test.html` siguen presentes y rastreados en el repositorio; no se eliminaron porque esa operación requiere autorización.

### Corrección

- `.htaccess` añade `Options -Indexes` y bloquea:
  - `.ftpquota`, `zmx`, `menu_test.html`;
  - archivos `.tar.gz`, `.tgz`, `.zip`, `.rar`, `.7z`;
  - directorios `sql`, `logs`, `cache`, `helpdesk_storage`, `vendor`, `storage`, `uploads`, `includes`, `helpers`, `docs`, `tests`, `backups`, `secrets` y `runtime`.
- El router de pruebas bloquea las mismas rutas, artefactos y archivos comprimidos, y devuelve 404 para directorios distintos de la raíz.

### Pruebas

Las pruebas `sec_rutas_privadas`, `sec_listados` y `sec_assets_publicos` verifican rutas privadas, directorios y activos públicos. `uploads/`, `storage/`, `includes/`, `docs/`, `tests/`, `admin/` y `assets/` quedan bloqueados; CSS público responde 200.

### Límite

El servidor embebido de PHP no procesa `.htaccess`. La protección efectiva de Apache debe comprobarse en el entorno de despliegue con autorización. La limpieza o cuarentena de los artefactos versionados sigue pendiente.

## 5. SEC-003 — Errores internos

### Causa raíz

La configuración de `display_errors` estaba duplicada y dependía de una variable de entorno no centralizada. En el entorno de pruebas, un error interno podía devolver trazas al cliente.

### Corrección

`includes/config.php` centraliza:

- `APP_ENV` con valores `development`, `testing` y `production`.
- `display_errors` y `display_startup_errors` solo activos en `development`.
- `log_errors` y `error_log` con destino configurable mediante `LOG_PATH` o `TEST_LOG_PATH`.
- creación del directorio de logs con permisos restrictivos.
- guarda de seguridad: `APP_ENV=testing` solo se acepta si `DB_NAME` es `helpdesk_v2_dev`.

`includes/auth_check.php` carga `vendor/autoload.php` y `config.php` antes de iniciar la sesión. `index.php` ya no duplica la configuración.

### Prueba

Se creó un endpoint temporal que provocó una excepción. La respuesta fue HTTP 500 con cuerpo vacío y el marcador apareció únicamente en el log aislado. El endpoint temporal se eliminó.

## 6. SEC-004 — Autorización por recurso

Se revisaron los endpoints de tickets, comentarios, notas internas, archivos, tareas y administración. No se identificó un bypass concreto en el alcance revisado y las comprobaciones existentes de propietario, asignación y rol se mantuvieron.

Pruebas añadidas:

- cliente no accede a ticket ajeno ni a su polling o presencia;
- cliente no escribe comentarios en ticket ajeno;
- nota interna oculta al cliente y visible para soporte;
- archivo ajeno devuelve 403 al cliente, 200 al administrador y 200 al propietario;
- cliente no accede a tareas de soporte;
- cliente no accede a administración de usuarios.

No se añadieron restricciones nuevas porque las pruebas no demostraron una elevación de privilegios. El alcance global del staff se mantiene como política existente. Otros endpoints no cubiertos por estas pruebas requieren revisión en el resto de Fase 0D.

## 7. Archivos modificados

- `.htaccess`
- `admin/usuarios.php`
- `assets/js/app.js`
- `includes/auth_check.php`
- `includes/config.php`
- `index.php`
- `scripts/security/run_security_regression.ps1` (nuevo)
- `scripts/phase1a/regression-baseline.json` (nuevo)
- `scripts/phase1a/run_phase1a_regression.ps1` (actualizado)
- `docs/security/priority-remediation.md` (nuevo)
- `docs/testing/security-regression.md` (nuevo)
- `AGENTS.md` y `docs/roadmap.md` (actualizados)

Los cambios también se copiaron a `test-env/app` para su validación. `test-env/router.php` se endureció. No se sincronizó `app-restore`.

## 8. Riesgos residuales

- `zmx`, su archivo comprimido, `.ftpquota` y `menu_test.html` siguen en el repositorio; deben cuarentenarse o eliminarse con autorización.
- Las reglas de `.htaccess` no se ejecutan en el servidor embebido; falta validarlas en Apache/cPanel.
- La suite de seguridad no sustituye una revisión completa de sesiones, SSO, restablecimiento de contraseña, uploads y cabeceras.
- El error de `register.php` por `validarPoliticaPassword()` no definida estaba fuera del alcance de esta intervención. Fue corregido posteriormente en una fuente aislada y validado con REG-001..REG-015; ver `docs/testing/registration-regression.md`. La app activa no se ha sincronizado.
- La base original fue verificada después de las pruebas: conserva 22 tablas, 128 columnas, 69 índices, 28 FKs, 1 trigger, 9 migraciones y los conteos base; no tiene `tickets.fecha_resolucion`.

## 9. Reversión

Los cambios de código están sin commit. La reversión requiere autorización y debe hacerse archivo por archivo desde una copia de referencia o desde Git, sin usar comandos destructivos sobre cambios locales no revisados. Los archivos nuevos de pruebas y documentación pueden retirarse de forma controlada. La copia aislada puede restaurarse desde `test-env/app-restore`.

## 10. Confirmaciones

- No se ejecutaron escrituras sobre `helpdesk`.
- No se aplicaron migraciones.
- No se modificaron `008_reconcile_schema.php` ni `009_normalize_schema_indexes.php`.
- No se hicieron commits, push ni despliegues.
- Los resultados de pruebas no contienen credenciales ni datos personales.
