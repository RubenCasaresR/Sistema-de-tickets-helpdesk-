# Regresión del registro de usuarios

> Actualización 2026-11-25: la política de contraseña quedó en 8–72 caracteres y la suite de seguridad se amplió a 28 PASS. Ver `docs/testing/security-regression.md`.

## 1. Alcance y decisión

La reparación se ejecutó en una fuente aislada, fuera del document root de Apache y separada de la instancia activa de HelpDesk. La aplicación activa, la base `helpdesk` y producción no se modificaron.

- Fuente de trabajo: `%LOCALAPPDATA%\HelpDesk\source`.
- Aplicación de pruebas: `%LOCALAPPDATA%\HelpDesk\test-env\app`.
- Servidor de pruebas: `http://127.0.0.1:8099`.
- Base de pruebas: `helpdesk_v2_dev`, con `APP_ENV=testing`.
- La corrección no se ha sincronizado al repositorio activo ni desplegado.

El smoke histórico reproducía HTTP 500 en `register.php` porque las páginas llamaban a `validarPoliticaPassword()` sin que la función estuviera definida. El commit que introdujo las llamadas no incluía una definición, y la política previa solo era demostrable por los mensajes y la interfaz: mínimo 8 caracteres.

## 2. Cambios aplicados

- `includes/password_policy.php`: política centralizada con `PASSWORD_MIN_LENGTH = 8`, `validarPoliticaPassword()` y `mensajePoliticaPassword()`.
- `includes/auth_check.php`: carga de `password_policy.php`, de modo que registro, perfil, restablecimiento y edición administrativa disponen de la función.
- `register.php`: normalización de escalares y CSRF, límites de nombre (100 caracteres UTF-8) y correo (255), uso del mensaje central, `activo=0` y rol `cliente` sin aceptar rol del cliente.
- `perfil.php`, `restablecer.php` y `admin/usuario_editar.php`: conservan sus llamadas a la misma función; no se duplicó la política.

La política no se amplió a mayúsculas, números, símbolos, longitud máxima de contraseña ni bloqueo por diccionario. El `password_hash()` y `password_verify()` existentes se mantuvieron.

## 3. Aislamiento y salvaguardas

- Se verificó que la aplicación activa estaba bajo Apache en el puerto 80, con `APP_ENV=production` y `DB_NAME=helpdesk`; no se modificó.
- La copia de trabajo se creó con código, `.git`, vendor y cambios pendientes, excluyendo `.env`, uploads, storage, logs y otros datos operativos.
- Las pruebas usan usuarios, tickets y archivos sintéticos; no se usaron correos reales ni se enviaron notificaciones.
- No se aplicaron migraciones a `helpdesk` ni a producción.
- No se hicieron commits, push, merge ni despliegues.

## 4. Casos REG-001..REG-015

| ID | Comportamiento verificado |
|---|---|
| REG-001 | Registro válido devuelve 200, crea un usuario `cliente` con `activo=0` y no muestra datos sensibles. |
| REG-002 | Contraseña de 7 caracteres es rechazada con el mensaje de mínimo 8. |
| REG-003 | Correo duplicado es rechazado y no crea una segunda cuenta. |
| REG-004 | Campos obligatorios vacíos son rechazados. |
| REG-005 | CSRF inválido es rechazado sin crear cuenta. |
| REG-006 | El usuario nuevo permanece pendiente de aprobación. |
| REG-007 | Un administrador puede aprobar el usuario. |
| REG-008 | El usuario aprobado inicia sesión y accede a sus tickets. |
| REG-009 | El usuario pendiente no puede iniciar sesión. |
| REG-010 | Un `rol` enviado por el cliente se ignora y se asigna `cliente`. |
| REG-011 | Caracteres especiales se conservan en el nombre. |
| REG-012 | Un nombre con carga XSS se almacena y se escapa en administración. |
| REG-013 | La contraseña se guarda como hash no reversible. |
| REG-014 | Una cuenta sintética existente sigue pudiendo iniciar sesión. |
| REG-015 | Un error de BD se maneja con mensaje genérico, sin cuenta creada ni traza visible. |

REG-015 utiliza un trigger temporal creado con credenciales migratorias solo en `helpdesk_v2_dev`. El trigger se elimina en `finally`; la app de pruebas no posee privilegio `TRIGGER` y el esquema queda sin el objeto temporal.

## 5. Ejecución y resultados

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File `
  "$env:LOCALAPPDATA\HelpDesk\source\scripts\registration\run_registration_regression.ps1"
```

Resultado: `REGISTRATION_REGRESSION_OK tests=15`.

- REG-001..REG-015: 15 PASS.
- Resultados: `%LOCALAPPDATA%\HelpDesk\test-env\tests\registration-results.json`.
- Fixtures propios eliminados: 0 usuarios con prefijo de registro restantes.
- Trigger temporal eliminado: 0 triggers `reg_force_db_error_%` restantes.
- No se eliminaron usuarios sintéticos preexistentes del smoke ni datos de otras pruebas.

También se verificó que `validarPoliticaPassword()` existe al cargar `auth_check.php` y que acepta 8 caracteres y rechaza 7, cubriendo las dependencias de perfil, restablecimiento y edición administrativa. No se ejecutó un flujo completo de correo/restablecimiento porque requiere un token y no forma parte de los 15 casos acordados.

## 6. Regresión relacionada

- Smoke de 31 identificadores: 31 PASS.
- Salida del ejecutor: `REGRESSION_OK ids=31 improvements=0`.
- Línea base actualizada a PASS para `registro_usuario`, `aprobacion_usuario` y `login_usuario_aprobado`.
- Suite prioritaria de seguridad: 28 PASS y `SECURITY_REGRESSION_OK tests=28` tras las comprobaciones de tickets cerrados, split, OOXML y mailer.
- La comprobación de integridad del smoke confirma que `helpdesk` conserva 22 tablas, 28 FKs, 1 trigger, 9 migraciones y los conteos originales.

## 7. Riesgos y límites

- La app activa y el repositorio activo conservan el defecto hasta que se autorice la sincronización.
- No se ha validado un restablecimiento completo con entrega de correo ni un cambio de contraseña en perfil; la dependencia de la función está verificada, pero falta cobertura end-to-end.
- En el cierre de 1A no se añadió límite máximo; la Fase 0D fijó la política en 8–72 caracteres.
- REG-015 depende de credenciales migratorias locales y de un trigger temporal; es una prueba controlada, no un cambio permanente de esquema.
- No se declara aceptación formal, despliegue ni cierre de Fase 0E.
- No se recomienda reutilizar estos resultados como prueba de producción.

## 8. Declaración

La corrección está lista para revisión en la fuente aislada. La base original `helpdesk` permaneció intacta y no se modificó la instancia activa. Cualquier integración, commit, despliegue o aplicación de cambios requiere autorización expresa.
