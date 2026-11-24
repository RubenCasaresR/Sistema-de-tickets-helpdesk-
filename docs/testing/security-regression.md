# Regresión prioritaria de seguridad

## 1. Objetivo

Validar de forma automatizada y repetible los controles SEC-001 a SEC-004 en la copia aislada de HelpDesk 2.0, sin usar la base original ni producción.

La suite no exige cantidades fijas de PASS/FAIL: verifica que cada identificador esperado exista y que su estado no retroceda. Los resultados actuales son evidencia, no un contrato de cantidades.

## 2. Requisitos

- PHP 8.1+ y MariaDB/MySQL disponibles en el entorno local.
- Aplicación aislada en `C:\Users\ruben\AppData\Local\HelpDesk\test-env\app`.
- Servidor de pruebas en `http://127.0.0.1:8099`.
- `.env` de la copia con `APP_ENV=testing` y `DB_NAME=helpdesk_v2_dev`.
- Archivo local de credenciales sintéticas `test-env\secrets\test-users.env`.
- Cliente `mysql` disponible o configurado en el `PATH`.

El runner aborta si `APP_ENV` no es `testing`, si la URL no es local o si la base no es `helpdesk_v2_dev`.

## 3. Ejecución

```powershell
cd C:\xampp\htdocs\helpdesk
powershell -NoProfile -ExecutionPolicy Bypass -File .\scripts\security\run_security_regression.ps1
```

Resultado esperado:

```text
SECURITY_REGRESSION_OK tests=12 results=C:\Users\ruben\AppData\Local\HelpDesk\test-env\tests\security-results.json
```

## 4. Pruebas incluidas

| ID | Comprobación |
|---|---|
| `sec_login_sesiones` | Login sintético y disponibilidad de sesiones. |
| `sec_rutas_privadas` | `.env`, configuración, dependencias, backups, logs y SQL no accesibles. |
| `sec_listados` | Directorios privados y artefactos no listables. |
| `sec_assets_publicos` | CSS/activos públicos siguen disponibles. |
| `sec_errores_internos` | Error 500 sin trazas ni rutas internas; marcador solo en log aislado. |
| `sec_xss_almacenado` | Nombre sintético malicioso escapado; sin `onsubmit` inline. |
| `sec_ticket_ajeno` | Cliente no accede a ticket, polling ni presencia ajenos. |
| `sec_comentario_ajeno` | Cliente no escribe comentarios en ticket ajeno. |
| `sec_nota_interna` | Nota interna oculta al cliente y visible para soporte. |
| `sec_archivo_ajeno` | Archivo ajeno: 403 al cliente, 200 a administrador y propietario. |
| `sec_tarea_ajena` | Cliente no accede a tareas de soporte. |
| `sec_admin_cliente` | Cliente no accede a administración de usuarios. |

## 5. Datos y limpieza

La suite crea fixtures sintéticos: usuarios, tickets, comentarios, una nota interna y un archivo temporal. No usa correos ni nombres reales. Al finalizar, elimina los registros y archivos que creó y deja la base de pruebas en un estado equivalente al inicial, salvo secuencias internas.

Los resultados se escriben en:

`C:\Users\ruben\AppData\Local\HelpDesk\test-env\tests\security-results.json`

Los logs de errores quedan en:

`C:\Users\ruben\AppData\Local\HelpDesk\test-env\storage\logs\php-error.log`

No deben copiarse logs ni resultados con datos sintéticos al repositorio.

## 6. Correcciones aplicadas al runner

- Se añadió `COLLATE utf8mb4_unicode_ci` a las comparaciones SQL para evitar el error `Illegal mix of collations` de MariaDB.
- Se mejoró el mensaje del bloque `catch` para mostrar la fase y el detalle del fallo sin exponer credenciales.
- El runner usa PDO/CLI de MySQL con parámetros y limpia sus fixtures en un bloque `finally`.

## 7. Limitaciones

- No sustituye pruebas de navegador real ni una revisión completa de XSS en todos los sinks.
- No ejecuta `.htaccess` porque el servidor embebido de PHP no lo procesa.
- No cubre SSO, restablecimiento de contraseña, invalidación de sesiones al cambiar rol/estado, uploads maliciosos ni cabeceras/CSP.
- No prueba producción.
- La autorización se validó en los endpoints incluidos; otros endpoints deben añadirse en el resto de Fase 0D.

## 8. Criterio de aceptación

- Todos los identificadores esperados aparecen exactamente una vez.
- Todos los controles priorizados devuelven PASS.
- No se observan trazas internas, credenciales ni datos personales en resultados.
- La base original `helpdesk` no se consulta ni se modifica.
- La regresión funcional de 31 identificadores conserva sus IDs y no presenta regresiones.
