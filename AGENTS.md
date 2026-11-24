# AGENTS.md — HelpDesk 2.0

## 1. Contexto y objetivos

HelpDesk 2.0 es una aplicación web de gestión de tickets para clientes, personal de soporte y administradores. El objetivo inmediato es estabilizar una base existente, preservar los datos y preparar una reparación controlada sin reconstruir la base original.

Estado actual: Fase 0A completada; aceptación formal de Fase 0B/0B.2 registrada el 2026-11-18 con base aislada y smoke verificados. Fase 1A técnicamente validada; migraciones 008 y 009 aplicadas únicamente en bases de prueba y restauración post-008 verificada. La intervención de seguridad prioritaria SEC-001/SEC-004 se ejecutó en copia aislada: XSS corregido, exposiciones bloqueadas en el router de pruebas, errores internos ocultos y autorización por recurso validada con 12 pruebas PASS. La Fase 1F consolidó la fuente oficial de desarrollo en `dev-repo`, con `.gitignore` corregido, documentación de cierre y suites de contraseñas completas. Resultados disponibles: funcional 31/31, registro 15/15, seguridad 12/12 y contraseñas 12/12. La Fase 1F fue aceptada técnicamente; la base original, la app activa, `source` y producción permanecen sin cambios, no se aplicaron migraciones a `helpdesk`, no se ha desplegado y no se ha iniciado Fase 1B.

## 2. Stack tecnológico

- PHP 8.1+; entorno local XAMPP con PHP 8.2.12.
- MariaDB 10.4.32 y PDO MySQL.
- Apache 2.4.58 en XAMPP; despliegue compatible con cPanel.
- Composer 2.9.3; dependencias principales: phpdotenv, PHPMailer, mPDF y HTMLPurifier.
- JavaScript sin framework; CSS propio.
- Windows/XAMPP como entorno de desarrollo y validación.

## 3. Arquitectura actual

- Aplicación PHP sin framework, con punto de entrada público en la raíz del proyecto.
- `includes/` concentra configuración, autenticación, cabeceras, SSO y utilidades compartidas.
- `admin/`, `ajax_*.php` y los formularios principales implementan la interfaz y las operaciones.
- `conexion.php` crea la conexión PDO, normaliza la zona horaria de sesión a UTC y contiene operaciones compartidas.
- `helpers/mailer.php` gestiona notificaciones; `helpers/` contiene además utilidades de presentación.
- `sql/migrations/` contiene el historial de migraciones; `database.sql` es un bootstrap histórico, no una migración incremental.
- `uploads/` y `storage/` contienen datos de archivos; los adjuntos y logs no deben tratarse como código fuente.
- `cron_evaluar_sla.php` es una tarea CLI separada del ciclo web.

## 4. Reglas permanentes de desarrollo

- Mantener PHP, MySQL/MariaDB, Apache, JavaScript y Composer; no introducir un framework por conveniencia.
- Preservar compatibilidad con Windows, XAMPP y cPanel.
- No modificar la base de datos original, ejecutar migraciones ni tocar producción sin autorización explícita.
- No reconstruir la base de datos original para “arreglar” el esquema.
- No cambiar funcionalidades existentes sin una tarea autorizada.
- No hacer commits, push, merge, rebase, force-push ni despliegues sin instrucción explícita.
- No usar comandos destructivos ni descartar cambios locales.
- Verificar la ruta, la rama, el entorno y el nombre de la base de datos antes de cualquier operación.
- Usar consultas preparadas, validar entradas, aplicar CSRF en formularios y escapar salida según contexto.
- Usar transacciones para operaciones que escriben en más de una tabla.
- Mantener la zona horaria de la aplicación en UTC y convertir solo en la capa de presentación.
- No añadir comentarios de código salvo que sean necesarios para explicar una decisión no obvia.
- Mantener `composer.lock` bajo control de versiones.

## 5. Restricciones de seguridad

- No exponer credenciales, tokens, contraseñas, correos, nombres de usuarios ni datos empresariales en informes, logs o documentación.
- Los respaldos deben residir fuera del repositorio y fuera del document root de Apache; deben tener acceso restringido y retención definida.
- No almacenar `.env` ni archivos de configuración privada en el repositorio.
- No ejecutar `zmx`, binarios desconocidos ni artefactos descargados.
- No confiar en validaciones solo de rol: verificar también la propiedad o el alcance del recurso.
- Deshabilitar la visualización de errores en producción y no publicar trazas, rutas internas ni credenciales.
- Invalidar sesiones al cambiar contraseña, rol o estado de una cuenta.
- No usar correo real en pruebas; aislar SMTP o deshabilitar la entrega.
- No publicar listados de directorio, respaldos, SQL, logs ni archivos temporales.

## 6. Roadmap actualizado

1. Fase 0A — Auditoría técnica y validación de BD: completada en modo lectura.
2. Fase 0B — Salvaguarda, aislamiento y línea base: 0B.2 ejecutada; restauración verificada y smoke tests completados; aceptación formal registrada el 2026-11-18.
3. Fase 0C/1A — Migraciones correctivas 008 y 009: aplicadas y validadas solo en bases de prueba; restauración post-008 verificada; cierre técnico validado. La reparación del registro fue validada y consolidada en `dev-repo`; la sincronización con la app activa, la aplicación a `helpdesk`/producción y la aceptación formal de despliegue siguen pendientes de autorización.
4. Fase 0D — Endurecimiento de seguridad: intervención prioritaria SEC-001/SEC-004 ejecutada en copia aislada y consolidada en `dev-repo`; el resto de sesiones, SSO, uploads y endurecimiento de producción sigue pendiente.
5. Fase 0E — Pruebas automatizadas, regresión y aceptación: suites funcional, de registro, de seguridad y de contraseñas creadas y validadas; la cobertura completa de sesiones, uploads, SSO y primera respuesta pública, y la aceptación formal de despliegue siguen pendientes.
6. Fase 1F — Consolidación y checkpoint: fuente oficial `dev-repo`, `.gitignore` corregido, documentación de cierre y resultados consolidados; aceptada técnicamente, sin push ni despliegue.
7. Fase 1 — Operación controlada y despliegue, solo con autorización expresa.

## 7. Metodología de pruebas

- No se instala PHPUnit en Fase 0B.
- Validaciones mínimas actuales: `php -l`, `composer validate`, revisión de Git, verificación de hashes, codificación y manifiesto de respaldo.
- Toda migración debe probarse primero en una base aislada, nunca en `helpdesk`.
- Toda restauración debe probarse en una base independiente antes de considerar válido el respaldo.
- Las pruebas funcionales deben usar datos sintéticos; no reutilizar datos personales salvo para validar una restauración aislada.
- Las pruebas obligatorias de la reparación incluyen: cierre/resolución/reapertura, SLA, primera respuesta pública, sincronización tarea-ticket, XSS almacenado, sesiones y archivos.
- La reparación del registro se valida con REG-001..REG-015 desde `scripts/registration/run_registration_regression.ps1`, la suite de contraseñas desde `scripts/security/run_password_reset_regression.ps1` y las comprobaciones de regresión y seguridad sobre la app aislada.

## 8. Reglas de migraciones inmutables

- Una migración ya aplicada no se edita, renombra ni reescribe.
- Los cambios de esquema se realizan mediante una migración nueva y forward-only.
- Las migraciones correctivas 008 y 009 fueron aplicadas y validadas solo en bases de prueba; no se aplicarán a `helpdesk` ni a producción sin respaldo verificado y autorización explícita.
- La migración 009 normaliza únicamente el índice no único redundante `ticket_split.comentario_id`; conserva el índice único y las FKs.
- Cada migración nueva debe ser idempotente, con verificación previa de columnas, índices, triggers y datos.
- El runner actual (`migrate.php`) no tiene checksums; no confiar en `_migrations` como prueba suficiente del esquema real. La propuesta de endurecimiento está en `docs/architecture/migration-runner-hardening.md` y no se ha aplicado.
- `database.sql` es un bootstrap histórico; no usarlo para alterar una base existente.
- No habilitar `migrate.php` en producción sin revisar su comportamiento de bootstrap y su control de acceso.

## 9. Criterios de aceptación

- La base original permanece intacta y con los mismos conteos verificables.
- Existe un respaldo con hashes y manifiesto, fuera del repositorio y del document root.
- La restauración en una base aislada reproduce tablas, filas, FKs, índices, triggers y `_migrations`.
- Las migraciones 008 y 009 fueron probadas en bases aisladas; su aplicación a `helpdesk`/producción sigue pendiente de autorización.
- La regresión debe conservar el conjunto de 31 identificadores y no presentar regresiones de comportamiento; el ejecutor compara cada ID contra `scripts/phase1a/regression-baseline.json` y acepta mejoras de BLOCKED a KNOWN BUG o PASS.
- No se pierden folios, tickets, usuarios, historial ni adjuntos.
- Los bugs corregidos tienen prueba de regresión y evidencia de aceptación.
- No se exponen secretos ni datos personales en documentación o reportes.
- Git no contiene commits no autorizados ni cambios locales descartados.

## 10. Política de Git

- Rama actual de trabajo: `fix/auditoria-estabilizacion`; no existe una rama independiente exclusiva de HelpDesk 2.0.
- No cambiar de rama, reescribir historial ni descartar cambios locales sin autorización.
- Antes de cualquier cambio: revisar `git status`, `git diff`, archivos rastreados e ignorados y archivos sensibles.
- Los commits deben ser pequeños, con mensaje descriptivo y solo cuando se soliciten.
- No agregar respaldos, bases de datos, `.env`, logs, adjuntos ni artefactos comprimidos al índice.

## 11. Política de protección de datos

- Los datos de la base local no deben copiarse a servicios externos ni incluirse en tickets o documentación.
- Los informes usan agregados y referencias técnicas, no nombres, correos, tokens ni contenido de tickets.
- Los respaldos que contengan datos personales requieren almacenamiento privado, control de acceso y borrado seguro al finalizar su retención.
- Los datos sintéticos son la opción preferida para pruebas funcionales.

## 12. Formato obligatorio de informes de implementación

Cada informe debe incluir:

1. Resumen ejecutivo.
2. Estado inicial y final de Git.
3. Archivos creados y modificados.
4. Respaldos generados y verificados.
5. Estado del entorno aislado.
6. Procedimiento de restauración.
7. Resultados de validaciones.
8. Riesgos pendientes.
9. Operaciones que requieren autorización.
10. Criterios pendientes para aprobar la fase.

Debe indicarse expresamente si la base original permaneció intacta. No se declara una fase completada si la restauración está pendiente o si faltan pruebas acordadas.

## 13. Bloqueos y límites conocidos

- `helpdesk_v2_dev` existe, fue restaurada y está aislada; no se debe recrear, sobrescribir ni eliminar sin autorización.
- La restauración fue verificada contra el respaldo y la base original permaneció intacta.
- El smoke de 0B.2 reprodujo HTTP 500 en `register.php` por `validarPoliticaPassword()` no definida. La causa se corrigió en la fuente aislada y quedó validada; la app activa y su repositorio no se han sincronizado y conservan el defecto hasta autorización expresa.
- La resolución, la sincronización tarea-ticket y el cron SLA fueron validados PASS tras 008 en `helpdesk_v2_dev`; la reparación funcional restante y producción siguen pendientes.
- La diferencia residual de índices quedó resuelta con 009: todas las bases autorizadas tienen 70 índices, 11 migraciones, el índice único `uq_ticket_split_comentario` y ninguna copia no única de `comentario_id`.
- Persiste una diferencia no funcional de orden de columnas en `usuarios` entre la instalación desde cero y las bases restauradas; no se corrigió para no ampliar el alcance.
- No hay PHPUnit ni suite propia; la regresión funcional se ejecuta desde `scripts/phase1a/run_phase1a_regression.ps1` contra el smoke aislado, la suite prioritaria de seguridad desde `scripts/security/run_security_regression.ps1`, la suite de registro desde `scripts/registration/run_registration_regression.ps1` y la suite de contraseñas desde `scripts/security/run_password_reset_regression.ps1`; validan identificadores y comportamiento esperado, no cantidades fijas de PASS/FAIL. Resultados disponibles: 31/31, 15/15, 12/12 y 12/12.
- Las migraciones 008 y 009 están implementadas en `sql/migrations/` y fueron aplicadas únicamente en bases de prueba autorizadas; no se aplicaron a `helpdesk` ni a producción.
- `helpdesk_phase1a_restore` existe y fue validada con el respaldo post-008; no se debe recrear, sobrescribir ni eliminar sin autorización.
