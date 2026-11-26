# Regresión prioritaria de seguridad

## 1. Objetivo

Validar de forma automatizada y repetible los controles de seguridad de la Fase 0D en la copia aislada de HelpDesk 2.0, sin usar la base original ni producción.

La suite no exige cantidades fijas de PASS/FAIL: verifica que cada identificador esperado exista exactamente una vez y que su estado no retroceda. Los resultados son evidencia de la ejecución, no un contrato de cantidades.

La suite cubre sesiones, cookies, cabeceras/CSP, XSS almacenado, exposiciones, autorización por recurso, SSO inválido, uploads, OOXML, inmutabilidad de tickets cerrados, reglas de split, descargas, eliminación de archivos y ausencia de logging PII o enlaces inseguros en el mailer. El flujo de restablecimiento de contraseña se valida en la suite independiente de contraseñas.

## 2. Requisitos

- PHP 8.1+ y MariaDB/MySQL disponibles en el entorno local.
- Aplicación aislada en `C:\Users\ruben\AppData\Local\HelpDesk\test-env\app`.
- Servidor de pruebas en `http://127.0.0.1:8099`.
- `.env` de la copia con `APP_ENV=testing` y `DB_NAME=helpdesk_v2_dev`.
- Archivo local de credenciales sintéticas `test-env\secrets\test-users.env`.
- Cliente `mysql` disponible o configurado en el `PATH`.
- Servidor iniciado con el router de pruebas. Sin router, el servidor embebido expone archivos privados y las pruebas de exposición fallan.

El runner aborta si `APP_ENV` no es `testing`, si la URL no es local o si la base no es `helpdesk_v2_dev`.

## 3. Ejecución

El servidor debe estar activo con router:

```powershell
$TestRoot = Join-Path $env:LOCALAPPDATA 'HelpDesk\test-env'
Start-Process -FilePath 'C:\xampp\php\php.exe' `
  -ArgumentList @('-S', '127.0.0.1:8099', '-t', (Join-Path $TestRoot 'app'), (Join-Path $TestRoot 'router.php')) `
  -WorkingDirectory (Join-Path $TestRoot 'app') `
  -RedirectStandardOutput (Join-Path $TestRoot 'logs\php-server.out.log') `
  -RedirectStandardError (Join-Path $TestRoot 'logs\php-server.err.log') `
  -PassThru
```

Ejecutar la suite desde la copia oficial de desarrollo:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File C:\Users\ruben\AppData\Local\HelpDesk\dev-repo\scripts\security\run_security_regression.ps1
```

Resultado esperado:

```text
SECURITY_REGRESSION_OK tests=28 results=C:\Users\ruben\AppData\Local\HelpDesk\test-env\tests\security-results.json
```

Las suites funcional, de registro, de seguridad y de contraseñas comparten los usuarios sintéticos y la sesión única. Deben ejecutarse de forma secuencial; en paralelo se invalidan las sesiones entre sí y aparecen fallos falsos.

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
| `sec_cabeceras` | Cabeceras de seguridad y CSP presentes; `X-Powered-By` ausente. |
| `sec_cookie` | Cookie de sesión con `HttpOnly`, `SameSite` y sin exposición en JavaScript. |
| `sec_sesion_password` | Cambiar la contraseña invalida la sesión anterior. |
| `sec_sesion_rol` | Cambiar el rol invalida la sesión anterior. |
| `sec_sesion_estado` | Desactivar la cuenta invalida la sesión anterior. |
| `sec_logout` | Logout invalida la sesión y protege recursos privados. |
| `sec_sso_invalido` | Token SSO inválido rechazado; secreto por defecto no autentica. |
| `sec_upload_invalido` | Upload con MIME/tamaño inválido rechazado y sin persistencia. |
| `sec_ticket_cerrado` | Un ticket cerrado bloquea comentarios, uploads, borrado y split en servidor y UI. |
| `sec_tarea_ticket_cerrado` | No se puede vincular una tarea nueva a un ticket cerrado. |
| `sec_split_reglas` | El split conserva el creador del ticket, es idempotente y rechaza notas internas. |
| `sec_upload_ooxml` | Se acepta un DOCX válido y se rechazan macros y paquetes OOXML incoherentes. |
| `sec_mailer_enlaces` | El mailer omite enlaces sin base configurada y el ejemplo no apunta a localhost. |
| `sec_eliminar_ajeno` | Usuario ajeno no puede eliminar un archivo de otro. |
| `sec_descarga_cabeceras` | Descarga con `nosniff`, CSP sandbox, `no-store` y disposición segura. |
| `sec_mailer_sin_pii` | El mailer no registra destinatarios ni cuerpos en producción y conserva la captura aislada de pruebas. |

## 5. Datos y limpieza

La suite crea fixtures sintéticos: usuarios, tickets abiertos y cerrados, comentarios, una nota interna, archivos temporales, intentos de upload inválido, paquetes DOCX válidos/maliciosos e intentos de split. No usa correos ni nombres reales. Al finalizar, elimina los registros, archivos y paquetes que creó y deja la base de pruebas en un estado equivalente al inicial, salvo secuencias internas.

Los resultados se escriben en:

`C:\Users\ruben\AppData\Local\HelpDesk\test-env\tests\security-results.json`

Los logs de errores quedan en:

`C:\Users\ruben\AppData\Local\HelpDesk\test-env\storage\logs\php-error.log`

No deben copiarse logs ni resultados con datos sintéticos al repositorio.

## 6. Correcciones aplicadas al runner

- Se añadió `COLLATE utf8mb4_unicode_ci` a las comparaciones SQL para evitar el error `Illegal mix of collations` de MariaDB.
- Se mejoró el mensaje del bloque `catch` para mostrar la fase y el detalle del fallo sin exponer credenciales.
- El runner usa PDO/CLI de MySQL con parámetros y limpia sus fixtures en un bloque `finally`.
- Se incorporaron fixtures de sesión y comprobaciones de cookies, cabeceras, SSO, uploads y eliminación de archivos.
- `Try-Request` devuelve también las cabeceras y el cuerpo de error para validar controles HTTP y mensajes 409.
- Las pruebas de exposición requieren el router de pruebas; el servidor sin router produce resultados inválidos y no debe usarse.
- Se añadieron fixtures de tickets cerrados, reglas de split, validación OOXML y configuración de enlaces del mailer.

## 7. Limitaciones

- No sustituye pruebas de navegador real ni una revisión completa de todos los sinks XSS.
- No ejecuta `.htaccess` porque el servidor embebido de PHP no lo procesa.
- No valida la reproducción de un SSO legítimo dentro de su ventana de 120 segundos; el replay y el token en URL siguen siendo riesgos residuales.
- La CSP se comprueba por cabecera, no por cumplimiento completo en navegadores; `unsafe-inline` sigue siendo necesario para el JavaScript actual.
- No cubre restablecimiento de contraseña; eso corresponde a `run_password_reset_regression.ps1`.
- La comprobación del mailer es estática: detecta patrones de logging PII, exige conservar la captura aislada y verifica la guarda de `MAIL_BASE_URL`, pero no simula un fallo real de SMTP.
- La validación OOXML cubre DOCX mínimo válido, macros y paquete incoherente; no agota todas las variantes de zip bomb ni todos los formatos de Office.
- No prueba producción.
- La autorización se validó en los endpoints incluidos; otros endpoints deben añadirse en el resto de Fase 0D.

## 8. Criterio de aceptación

- Todos los identificadores esperados aparecen exactamente una vez.
- Todos los controles priorizados devuelven PASS.
- No se observan trazas internas, credenciales ni datos personales en resultados.
- La base original `helpdesk` no se consulta ni se modifica.
- La regresión funcional de 31 identificadores conserva sus IDs y no presenta regresiones.
- La suite de seguridad mantiene 28 PASS, la de registro 15 PASS, la de contraseñas 12 PASS, la estatal 26 PASS, la de consistencia 16 PASS y la de SLA 5 PASS.
