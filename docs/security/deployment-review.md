# Revisión de seguridad y despliegue

Fecha: 2026-11-25
Ámbito: `C:\Users\ruben\AppData\Local\HelpDesk\dev-repo`, `test-env` y una instancia Apache aislada.
Estado: revisión técnica en aislamiento; producción y la app activa no se modificaron.

## 1. Objetivo y método

Completar la revisión pendiente de despliegue sin tocar `helpdesk`, la aplicación activa, Apache en el puerto 80 ni producción. Se combinaron revisión estática, consultas de privilegios sobre la cuenta de pruebas, verificación de rutas de uploads y una prueba de reglas `.htaccess` con una instancia Apache 2.4.58 separada en `127.0.0.1:8089`.

La instancia Apache se construyó con un document root sintético y una copia de las reglas de `dev-repo`. No se usó la aplicación completa ni se conectó a una base de datos. La prueba valida el comportamiento de las reglas, no sustituye una prueba E2E en producción.

## 2. Resultados verificados

| Control | Resultado | Evidencia |
|---|---|---|
| Uploads fuera del app root | PASS | `UPLOAD_PATH` de pruebas resuelve fuera de la aplicación; el valor por defecto de `config.php` también queda fuera. |
| Ejecución de archivos subidos | PASS | `.htaccess` raíz deniega `uploads/`; una petición a un `.php` de prueba en `uploads/tickets` devolvió 403. |
| Listados de directorio | PASS | `Options -Indexes`; `/assets/` sin índice devolvió 403. |
| Rutas privadas | PASS | `.env`, `.git`, `vendor`, `storage`, `includes`, `helpers`, `scripts`, `logs`, `backups`, `secrets`, `runtime`, SQL, ZIP y artefactos históricos devolvieron 403. |
| Scripts de mantenimiento | PASS | `migrate.php`, `cron_evaluar_sla.php` y `_tables.php` devolvieron 403 por `.htaccess`; además tienen guarda CLI. |
| Archivos públicos | PASS | `/`, `/index.php` y `/assets/css/style.css` devolvieron 200. |
| Cabeceras centralizadas | PASS | `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, CSP, COOP/CORP y `Permissions-Policy` presentes cuando se ejecuta `enviarCabecerasSeguridad()`. |
| `X-Powered-By` | PARCIAL | La aplicación lo elimina; `Header always unset` de `.htaccess` por sí solo no lo retiró en la instancia de prueba. |
| HSTS | PARCIAL | No se envía por HTTP, que es lo correcto; depende de que HTTPS esté configurado y visible para Apache/PHP en producción. |
| Cabeceras duplicadas | PARCIAL | Apache y PHP pueden enviar el mismo valor dos veces; no rompe la prueba, pero conviene una única fuente de verdad. |
| Privilegios de BD de pruebas | PASS | La cuenta usada por la app tiene solo SELECT/INSERT/UPDATE/DELETE sobre `helpdesk_v2_dev` y `helpdesk_phase1a_restore`; no tiene DDL ni acceso a `helpdesk`. |
| Configuración de producción | PASS | `config.php` ahora falla de forma cerrada si `APP_ENV=production` no tiene `DB_USER`/`DB_PASS` o si `DB_USER=root`; desarrollo y testing no se ven afectados. |
| Sesiones y cookies | PASS | Cookie `HttpOnly`, `SameSite=Strict`, `Secure` bajo HTTPS, `use_strict_mode`, regeneración en login y `session_token` verificado en BD. |
| CSRF de formularios | PASS | Todos los formularios POST revisados incluyen `csrf_token`; los AJAX de lectura identificados no cambian estado. |
| Descargas por recurso | PASS | La suite de seguridad valida archivo ajeno, propietario, soporte y administrador, además de las cabeceras de descarga. |
| Secretos en repositorio | PASS | `.env` no está rastreado; `.env.example` contiene valores de ejemplo y no credenciales reales. |
| Respaldos y logs | PASS | Respaldos fuera del repositorio y del document root; logs y uploads privados no se sirven por HTTP. |

## 3. Prueba Apache aislada

Configuración: Apache 2.4.58, módulos `rewrite`, `headers`, `authz_core`, `access_compat`, `autoindex`, `dir`, `mime`, `env`, `setenvif` y PHP 8.2.12. Document root sintético con la misma jerarquía que la aplicación y `.htaccess` copiado de `dev-repo`.

Resultado de 29 rutas representativas:

- 4 rutas públicas respondieron 200.
- 25 rutas privadas o de mantenimiento respondieron 403.
- El listado de `/assets/` respondió 403.
- Un archivo PHP en `uploads/tickets` respondió 403 y no se ejecutó.
- `/.env` y `/.git/config` respondieron 403.
- La petición HTTP no incluyó HSTS, como corresponde.
- La aplicación eliminó `X-Powered-By`; `Server` siguió mostrando la versión de Apache y PHP.
- Las cabeceras de seguridad de Apache y PHP se duplicaron en respuestas dinámicas.

La instancia se detuvo al finalizar. No se modificó la configuración de Apache activo ni se abrió el puerto 80.

## 4. Hallazgos abiertos

1. **SSO legítimo y replay:** no existe `interfaz_intranet/src/SSO.php` en este entorno, por lo que no se puede validar un SSO legítimo ni el replay dentro de la ventana de 120 segundos. La suite solo cubre el rechazo de tokens inválidos. El token sigue viajando en la URL.
2. **Producción:** no se ha provisionado un usuario dedicado de producción, no se ha aplicado el endurecimiento de Apache/PHP y no se ha desplegado. La cuenta de pruebas conserva además DML sobre `helpdesk_phase1a_restore`, que debería retirarse al cerrar la validación.
3. **Cabeceras:** `Server` expone `Apache/2.4.58 ... PHP/8.2.12`. En producción deben configurarse `ServerTokens Prod`, `ServerSignature Off` y `expose_php=Off`; la aplicación ya elimina `X-Powered-By` en respuestas dinámicas.
4. **Duplicidad de cabeceras:** Apache y `enviarCabecerasSeguridad()` envían algunos valores duplicados. Conviene dejar una sola fuente para respuestas dinámicas y conservar `.htaccess` solo para estáticos o usar una estrategia compatible.
5. **CSP:** mantiene `unsafe-inline` y CDNs para el JavaScript actual. Es un riesgo residual aceptado en aislamiento, no una autorización para producción.
6. **Compatibilidad Apache/PHP-FPM:** `uploads/tickets/.htaccess` usa `php_flag engine off`; en un despliegue con PHP-FPM esa directiva puede no existir. La regla raíz que deniega `uploads/` sigue siendo la protección principal. `storage/.htaccess` mezcla sintaxis 2.2/2.4; conviene estandarizarla.
7. **Ruta de despliegue:** `RewriteBase /helpdesk` y el valor por defecto de `BASE_URL` asumen subdirectorio. Si se publica en la raíz del dominio, deben cambiarse de forma coordinada.
8. **App activa y `source`:** no contienen estos cambios. La sincronización, la aceptación formal y el despliegue requieren autorización.

## 5. Recomendaciones antes de producción

- Crear un usuario de BD dedicado con solo DML sobre la base de producción y retirar permisos de bases de prueba.
- Configurar HTTPS obligatorio, HSTS, `ServerTokens Prod`, `ServerSignature Off` y `expose_php=Off`.
- Validar `.htaccess` y las cabeceras en el mismo Apache/cPanel de producción, no solo en local.
- Decidir una única fuente para cabeceras dinámicas y revisar la compatibilidad de `.htaccess` con el MPM/PHP de producción.
- Aceptar formalmente el riesgo de CSP con `unsafe-inline` o planificar nonces/hashes y autoalojamiento de dependencias.
- Resolver el contrato de SSO: archivo real, secreto, single-use y token fuera de la URL.
- Mantener `migrate.php` fuera del web y ejecutar migraciones solo con respaldo verificado y autorización.
- Repetir las suites y una restauración de ensayo después de cualquier cambio de configuración de producción.

## 6. Conclusión

Los controles revisados en aislamiento son consistentes y las suites mantienen 133 PASS. La estabilización técnica no está bloqueada por un defecto funcional detectado en esta revisión. El despliegue sí queda bloqueado por autorización, por la ausencia del SSO real y por el endurecimiento de producción pendiente.

La base original `helpdesk` permaneció intacta. No se crearon commits, no se aplicaron migraciones y no se modificó la aplicación activa ni producción.
