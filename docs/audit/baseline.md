# Línea base de auditoría — HelpDesk 2.0

## 1. Alcance y estado

- Fecha de referencia: 2026-11-18; actualización técnica de Fase 1A: 2026-11-23.
- Fase auditada: 0A; Fase 0B.2 aceptada el 2026-11-18; Fase 1A técnicamente validada y lista para aceptación formal, con migraciones 008 y 009 aplicadas solo en bases de prueba.
- Rama: `fix/auditoria-estabilizacion`.
- Commit de referencia: `a81083b`.
- No existe una rama independiente exclusiva de HelpDesk 2.0; solo `main` y la rama de trabajo actual.
- La base de datos original no fue modificada durante la auditoría ni durante la restauración de prueba.
- Las migraciones 008 y 009 están implementadas en `sql/migrations/` y fueron aplicadas solo en bases de prueba; no se aplicaron a `helpdesk` ni a producción.
- La restauración del respaldo post-008 se verificó en `helpdesk_phase1a_restore`; la regresión quedó en 31 pruebas: 28 PASS, 1 KNOWN BUG y 2 BLOCKED.
- No se instalaron dependencias. Las migraciones de Fase 1A se ejecutaron únicamente en bases de prueba autorizadas.

## 2. Entorno verificado

- Windows/XAMPP; Apache 2.4.58; document root `C:/xampp/htdocs`.
- PHP XAMPP 8.2.12 con PDO MySQL disponible.
- MariaDB 10.4.32; host local; base `helpdesk`; puerto 3306.
- `@@time_zone=SYSTEM`; `@@system_time_zone=America/Mexico_City`.
- La aplicación normaliza la sesión a UTC mediante `SET time_zone='+00:00'` y presenta fechas en `America/Mexico_City`.
- `sql_mode` activo: `NO_ZERO_IN_DATE,NO_ZERO_DATE,NO_ENGINE_SUBSTITUTION`; no incluye modo estricto.
- Composer 2.9.3; dependencias declaradas: phpdotenv, PHPMailer, mPDF y HTMLPurifier.
- Sin PHPUnit ni suite de pruebas propia.

## 3. Inventario de base de datos

- 22 tablas, todas InnoDB; collation general `utf8mb4_unicode_ci`, excepto `_migrations` (`utf8mb4_general_ci`).
- Un trigger: `trg_tickets_before_insert`.
- Sin rutinas ni eventos registrados.
- 9 filas en `_migrations`.
- Conteos actuales:
  - `tickets=4`, `usuarios=7`, `comentarios_ticket=4`, `ticket_historial=36`.
  - `categorias=5`, `etiquetas=6`, `articulos_base=3`, `respuestas_predefinidas=5`, `sla_politicas=4`.
  - `login_attempts=11`, `folio_sequence=1`, `_migrations=9`.
  - `archivos_ticket`, `tareas`, `tarea_*`, `ticket_presencia`, `ticket_split`, `password_resets` en 0.
- FKs verificadas: `CASCADE`/`SET NULL` según relación; 28 restricciones, sin huérfanos.

## 4. Integridad observada

- 0 tickets sin folio.
- 0 folios duplicados.
- 0 folios fuera de formato; todos los existentes tienen 9 caracteres.
- 0 tickets abiertos o en progreso con fecha de cierre.
- 0 tickets cerrados sin fecha de cierre.
- 1 ticket cerrado sin primera respuesta.
- 0 tickets resueltos sin primera respuesta.
- 0 comentarios internos registrados actualmente.
- 2 tickets con comentarios públicos de soporte, pero 4 tickets con `primera_respuesta_at=NULL`.
- 0 inconsistencias visibles de tareas, subtareas o cronómetros; no hay tareas registradas.
- La integridad referencial actual no demuestra que los flujos de escritura sean correctos.

## 5. Hallazgos críticos de esquema

### P0 — Drift de la migración 006

- `006_auditoria_mejoras.php` figura aplicada el `2026-08-12 10:12:59`.
- El archivo fue modificado posteriormente: `LastWriteTime=2026-11-12 12:30:19`.
- El esquema real no contiene todos los cambios que declara el fuente actual.

### P0 — Falta `tickets.fecha_resolucion`

- La consulta directa devuelve `SQLSTATE[42S22] Unknown column 'fecha_resolucion'`.
- `conexion.php:238-242` usa la columna para cerrar y resolver tickets.
- `tareas_helper.php:316` la usa al sincronizar una tarea completada con el ticket.
- `cron_evaluar_sla.php:31,42` la usa para evaluar resolución.
- Consecuencia: cerrar/resolver puede fallar, la sincronización tarea-ticket falla y el cron de SLA aborta.

### P0 — Trigger y folio divergentes

- Trigger real: `CONCAT('TCK-', LPAD(CAST(next_id AS CHAR), 5, '0'))`.
- Fuente actual de 006: `CONCAT('TCK-', next_id)` sin padding.
- `tickets.folio` real: `VARCHAR(10)`.
- `006_auditoria_mejoras.php` y `database.sql` esperan `VARCHAR(20)`.
- Consecuencia: una instalación nueva y la base actual pueden generar folios distintos; el historial de migraciones no es suficiente para reproducir el esquema.

### P1 — Historial de migraciones incompleto

- `_migrations` contiene 9 filas, incluidas `006_auditoria_mejoras.php`, `006_auditoria_mejoras.sql`, `007_folio_sequence_unicidad.php` y `2026-06-08-add-usuarios-activo.php`.
- No hay checksums; el runner no detecta ediciones de migraciones ya aplicadas.
- `database.sql` es un bootstrap histórico y contiene `DROP TABLE`; no debe usarse sobre una base existente.
- `migrate.php` aplica `database.sql` si `usuarios` no existe, lo que puede reconstruir tablas de forma destructiva.

## 6. Hallazgos funcionales y de seguridad

### P0/P1 — SLA y primera respuesta

- `cron_evaluar_sla.php` actualiza primero `sla_vencio_respuesta`, luego falla en la consulta de resolución por la columna ausente; no hay transacción y el proceso termina sin completar la actualización de primeras respuestas.
- `ver_ticket.php:368-380` calcula la primera respuesta sin filtrar `es_interna`; una nota interna puede contar como respuesta pública.
- El alta de comentarios sí filtra `es_interna` en `ver_ticket.php:133`.
- Hay 2 tickets con comentarios públicos de soporte y `primera_respuesta_at=NULL`; el cron es la causa operativa probable.

### P1 — Errores de estado

- `ver_ticket.php:68` sobrescribe cualquier error con `Estado invalido.`, ocultando la causa real.
- `conexion.php:244` no limpia `fecha_resolucion` al reabrir un ticket; `cambiarEstadoTicket()` tampoco la selecciona en la lectura inicial.
- `tarea_ver.php` no limpia `fecha_completada` al salir de `completada`.
- `crear_ticket.php` hace `commit()` antes de registrar historial; un fallo posterior no puede revertir la transacción.
- Varios flujos de tareas y timers no usan transacción.

### P1 — XSS almacenado

- `admin/usuarios.php:134` interpola el nombre en `onsubmit="confirm('...')"`.
- `htmlspecialchars(..., ENT_QUOTES)` no impide que el parser HTML decodifique entidades antes de ejecutar JavaScript.
- El evento se dispara al pulsar “Desactivar”.

### P1 — Sesiones y autenticación

- Cambiar contraseña, rol o estado no invalida `session_token`.
- `session.use_strict_mode=0`; `session.gc_maxlifetime=1440` frente a `SESSION_LIFETIME=28800`.
- El check de “último admin” es check-then-act sin transacción.
- Los tokens de restablecimiento se guardan en texto plano y no tienen restricción UNIQUE; se permiten múltiples tokens.

### P1 — Exposición y configuración

- `display_errors=On` y `display_startup_errors=On` en el PHP local.
- Listados públicos de `admin/`, `helpers/`, `includes/`, `assets/` y archivos de prueba.
- `zmx` y `zmx-1.0.1-linux-x86_64.tar.gz` son accesibles públicamente y están rastreados.
- `zmx` es un binario Linux desconocido; no debe ejecutarse.
- SSO por token en GET; sin nonce de un solo uso.
- CSP con `unsafe-inline` y CDNs sin SRI; faltan cabeceras de framing y HSTS.
- Uploads legacy en `uploads/tickets/5` y `uploads/tickets/6` sin filas correspondientes en `archivos_ticket`; no se deben publicar.

### P1/P2 — Datos y operaciones

- `password_resets.token` no tiene UNIQUE ni índice dedicado.
- `ticket_split.comentario_id` no tiene UNIQUE; un doble POST puede duplicar splits.
- `tareas.php` permite borrado físico de tareas por cualquier staff; se pierde historial por cascada y no se audita el borrado.
- `tickets.creador_id` usa `ON DELETE CASCADE`; borrar un usuario elimina tickets.
- `ticket_historial.usuario_id` y `tarea_historial.usuario_id` usan `CASCADE`; se pierde auditoría al borrar usuarios.
- `admin/categorias.php` pierde el error al redirigir; duplicados únicos pueden producir 500.
- `admin/etiquetas.php` no valida color y puede producir 500 por duplicados.
- `panel_admin.php` pagina 50 tickets totales, no 50 por estado.

## 7. Falsos positivos y correcciones de la auditoría

- `tareas.php` y `tarea_form.php` sí validan staff.
- `admin/usuarios.php:69` usa campos dinámicos controlados; no se confirmó SQLi.
- `tarea_ver.php:157` no es XSS en el flujo normal porque `tarea_form.php` aplica HTMLPurifier; queda como defensa en profundidad para datos legacy.
- `generar_csv.php` mitiga fórmulas; `reportes.php` carga comentarios por lote.
- `.htaccess` es UTF-8 válido sin BOM.

## 8. Higiene de Git y `.gitignore`

- Working tree limpio al inicio de Fase 0B.
- No hay archivos no rastreados al inicio.
- `.gitignore` confirma codificación mixta: contenido UTF-8 y una sección UTF-16LE con `helpdesk.zip`.
- `composer.lock` está rastreado pero también aparece en `.gitignore`; debe mantenerse bajo control de versiones y retirarse de la regla de ignorado.
- `vendor/`, `zmx`, el tarball, SQL de migraciones y archivos de uploads están rastreados o expuestos; la propuesta está en `docs/audit/gitignore-proposal.md`.
- No se modificó `.gitignore` ni el índice en esta fase.

## 9. Respaldos y entorno aislado

- El respaldo privado de Fase 0B está fuera del repositorio y de `C:/xampp/htdocs`, con copia persistente en `%LOCALAPPDATA%\HelpDesk\backups\helpdesk-phase0b-20261118-115533`.
- Incluye código, configuración, adjuntos, volcado de BD, trigger, historial de migraciones y manifiesto SHA-256.
- Hashes SHA-256 del volcado, metadata, manifiesto y archivo fuente verificados; la copia persistente coincide con la fuente.
- `helpdesk_v2_dev` fue creada e importada sin `--force`; la importación terminó con código 0.
- Restauración verificada: 22 tablas, 128 columnas, 69 índices, 28 FKs, 1 trigger y 9 migraciones; huellas y `SHOW CREATE TABLE` idénticos; 0 huérfanos.
- Conteos restaurados idénticos al origen: 4 tickets, 7 usuarios, 4 comentarios, 36 eventos de historial, 11 intentos de login y 0 archivos/tareas/timers.
- Folios y `folio_sequence` idénticos; sin duplicados; trigger probado con rollback.
- El usuario aislado de aplicación solo tiene DML sobre `helpdesk_v2_dev`; el acceso a `helpdesk` está denegado.
- La aplicación de prueba se ejecuta desde una copia separada con uploads, sesiones y logs fuera del document root; correo bloqueado y SSO deshabilitado.
- En la línea base inicial no se ejecutó `migrate.php` ni la migración 008. En Fase 1A posterior, el runner real, 008 y 009 se ejecutaron solo en bases de prueba.
- El respaldo post-008 se importó en `helpdesk_phase1a_restore` sin `--force`; la aplicación aislada autenticó y sirvió el panel/estadísticas contra esa base. La restauración conservó 22 tablas, 129 columnas, 28 FKs, 1 trigger, 10 migraciones y los conteos del respaldo.
- La base original `helpdesk` conserva 22 tablas, 128 columnas, 69 índices, 28 FKs, 1 trigger, 9 migraciones, 4 tickets, 7 usuarios, 4 comentarios y 36 eventos; `tickets.fecha_resolucion` sigue ausente.

## 10. Pruebas smoke de Fase 0B.2

- Se ejecutaron pruebas HTTP con usuarios sintéticos y datos aislados; no se usaron datos personales ni correo real.
- PASS: login admin/soporte/cliente, listados, creación de ticket, asignación, comentarios público/interno, primera respuesta pública, cambio a en progreso, tareas, subtarea, cronómetro, comentario de tarea, tarea vinculada, adjunto, reportes/CSV, logout, bloqueo de correo y aislamiento de BD.
- `register.php` devuelve HTTP 500 en POST: `validarPoliticaPassword()` no está definida. La aprobación y el login posterior de una cuenta nueva quedaron bloqueados.
- Línea base: la resolución fallaba por la columna `fecha_resolucion` ausente. Tras 008 en bases de prueba, `cambio_estado_resuelto` es PASS.
- Línea base: completar una tarea vinculada devolvía HTTP 500 y no sincronizaba el ticket. Tras 008, `tarea_sync_ticket` es PASS.
- Línea base: `cron_evaluar_sla.php` terminaba con código 1 por `Unknown column 't.fecha_resolucion'`. Tras 008, `cron_sla` es PASS.
- Las rutas `migrate.php`, `database.sql`, `.env`, `secrets`, `storage`, `includes` y `helpers` devuelven 404 en el entorno de prueba.
- Tras 009, las cinco bases autorizadas tienen 22 tablas, 129 columnas, 28 FKs, 1 trigger, 11 migraciones y 70 índices; `helpdesk_phase1a_restore` conserva los conteos del respaldo post-008.
- Regresión final: 31 pruebas, 28 PASS, 1 KNOWN BUG y 2 BLOCKED. Las cinco pruebas ampliadas (`tarea_sync_ticket`, `cron_sla`, `rutas_sensibles`, `archivo_aislado`, `integridad_original`) pasan.
- Evidencia local: `%LOCALAPPDATA%\HelpDesk\test-env\tests\smoke-results.json` (sin credenciales).

## 11. Criterios pendientes

- Las migraciones 008 y 009 fueron probadas en bases aisladas; falta autorizar su aplicación a `helpdesk`/producción.
- Corregir los bugs funcionales y de seguridad en una fase autorizada, incluido el registro de usuarios.
- Mantener la regresión de 31 pruebas en 28 PASS, 1 KNOWN BUG y 2 BLOCKED mientras el registro siga sin corregirse.
- Definir la retención y el borrado seguro del entorno de pruebas y del respaldo.
- Fase 0B/0B.2 ya cuenta con aceptación formal registrada; Fase 1A está técnicamente validada y lista para aceptación formal.
