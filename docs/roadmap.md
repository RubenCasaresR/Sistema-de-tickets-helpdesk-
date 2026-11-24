# Roadmap — HelpDesk 2.0

## Fase 0A — Auditoría técnica y validación de BD

Estado: completada en modo lectura.

- Inventario de arquitectura, autenticación, sesiones, uploads, tareas, SLA, reportes y migraciones.
- Validación de conectividad local y del esquema real.
- Detección de drift de la migración 006, ausencia de `fecha_resolucion`, divergencia de folio y trigger.
- Validación de integridad y recopilación de hallazgos.
- Sin cambios en la base original.

## Fase 0B — Salvaguarda, aislamiento y línea base

Estado: 0B.2 ejecutada; restauración verificada y smoke tests completados; aceptación formal registrada el 2026-11-18. Las migraciones 008 y 009 se ejecutaron después de la aceptación, solo en bases de prueba.

- Crear `AGENTS.md` y documentación de baseline, respaldo/restauración y roadmap.
- Generar respaldo privado fuera del repositorio y del document root; copia persistente verificada.
- Verificar identidad de la base local y registrar conteos.
- Crear `helpdesk_v2_dev`, restaurar el volcado y comparar estructura, datos, FKs, índices, trigger y migraciones.
- Crear usuario de aplicación aislado y copia de la aplicación con guardas de configuración.
- Aislar uploads, sesiones, logs y correo; anonimizar datos y crear usuarios sintéticos.
- Ejecutar smoke tests sin corregir bugs; registrar PASS, KNOWN BUG y BLOCKED.
- Las migraciones 008 y 009 quedaron fuera de 0B; se ejecutaron posteriormente solo en bases de prueba (Fase 1A).

Criterio de salida: respaldo con hashes y manifiesto; restauración de prueba completada en una base aislada; base original intacta; evidencia de smoke y aceptación formal.

## Fase 0C — Migraciones correctivas 008/009 y reparación funcional

Estado: Fase 1A técnicamente validada y consolidada en `dev-repo`. Las migraciones 008 y 009 fueron aplicadas y validadas solo en bases de prueba; el respaldo post-008 fue restaurado en `helpdesk_phase1a_restore`. El resultado histórico de la regresión fue 28 PASS, 1 KNOWN BUG y 2 BLOCKED. En una fuente aislada se corrigió el registro y se verificó el flujo completo: 31 PASS, con REG-001..REG-015 y seguridad 12 PASS. La aplicación a `helpdesk`/producción, la sincronización de la corrección a la app activa y la aceptación formal de despliegue están pendientes de autorización.

- Crear una migración nueva, forward-only e idempotente.
- Añadir `tickets.fecha_resolucion`, ampliar `folio` y normalizar el trigger.
- Reparar cierre, resolución, reapertura, SLA y sincronización tarea-ticket.
- Añadir restricciones únicas para tokens y splits tras depurar duplicados.
- Normalizar con 009 el índice no único redundante de `ticket_split.comentario_id`, conservando el índice único y las FKs.
- Probar primero en `helpdesk_v2_dev` y en bases sintéticas autorizadas.

Criterio de salida: migraciones idempotentes probadas; flujos de cierre/resolución/reapertura y SLA aceptados; restauración post-008 validada; sin pérdida de folios, tickets, usuarios, historial ni adjuntos.

## Fase 0D — Endurecimiento de seguridad

Estado: intervención prioritaria SEC-001/SEC-004 ejecutada en copia aislada y consolidada en `dev-repo`. Se corrigió el XSS almacenado de `admin/usuarios.php`, se bloquearon exposiciones en el router de pruebas y en `.htaccess`, se centralizó la visualización/registro de errores y se validó la autorización por recurso. La suite prioritaria tiene 12 PASS. El resto de la fase (sesiones, SSO, uploads, cabeceras, CSP, limpieza autorizada de artefactos y endurecimiento de producción) sigue pendiente.

- [x] Corregir XSS almacenado en la confirmación de desactivación de usuarios.
- [x] Bloquear listados, `menu_test.html`, `zmx`, archivos comprimidos y rutas privadas en el router de pruebas y `.htaccess`.
- [x] Ocultar errores internos y registrar trazas en archivos aislados.
- [x] Validar autorización de tickets, comentarios, notas internas, archivos, tareas y administración.
- [ ] Invalidar sesiones al cambiar contraseña, rol o estado.
- [ ] Revisar SSO, tokens y flujo de restablecimiento.
- [ ] Restringir uploads, descargas y archivos legacy más allá de lo validado.
- [ ] Retirar o cuarentenar artefactos versionados y revisar cabeceras/CSP.
- [ ] Repetir las validaciones en producción con autorización expresa.

Criterio de salida: pruebas de XSS, sesiones, uploads y exposiciones aprobadas, sin artefactos públicos ni errores visibles en producción.

## Fase 0E — Pruebas, regresión y aceptación

Estado: parcial. Existe regresión funcional por identificadores (31/31), suite prioritaria de seguridad (12/12), suite de registro REG-001..REG-015 (15/15) y suite de contraseñas (12/12); falta la cobertura completa de sesiones, uploads, SSO y primera respuesta pública, y la aceptación formal de despliegue.

- [x] Incorporar regresión funcional por identificadores desde el smoke aislado.
- [x] Incorporar suite prioritaria de seguridad para XSS, exposiciones, errores y autorización por recurso.
- [x] Incorporar suite de registro, aprobación, login pendiente/aprobado, rol, XSS, hash y error de BD.
- [ ] Cubrir de forma completa sesiones, uploads, SSO y primera respuesta pública.
- [ ] Validar migración desde cero y sobre una copia restaurada con la suite ampliada.
- [ ] Documentar evidencia de aceptación y riesgos residuales del resto de fases.

Criterio de salida: suite reproducible, sin regresiones críticas y aceptación funcional registrada.

## Fase 1F — Consolidación y checkpoint

Estado: aceptada técnicamente. La copia oficial de desarrollo es `C:\Users\ruben\AppData\Local\HelpDesk\dev-repo`, fuera del document root de Apache y separada de la app activa, `source`, `test-env` y producción.

- Consolidar la fuente aislada y el `.gitignore` corregido en `dev-repo`.
- Completar la suite de contraseñas y conservar las evidencias de las suites funcional, registro, seguridad y contraseñas.
- Documentar la consolidación y preparar los commits locales de estabilización.
- Mantener intactas la base original, la app activa, `source` y producción.
- No se ha ejecutado push, despliegue ni migración sobre `helpdesk`.

Criterio de salida: commits locales revisados, sin secretos ni artefactos históricos nuevos, con evidencia de regresión y sin cambios en la base original ni en la app activa.

## Fase 1 — Operación controlada y despliegue

Estado: pendiente de autorización expresa.

- Preparar runbook de despliegue y rollback.
- Verificar respaldo y restauración antes de producción.
- Desplegar en ventana controlada, con monitoreo y criterio de reversión.

Criterio de salida: despliegue autorizado, respaldo vigente y rollback probado.
