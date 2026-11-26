# Regresión del motor de estados

## 1. Objetivo

Validar que todas las transiciones de tickets pasen por `TicketStateService` y que mantengan permisos, fechas, historial, transacciones, concurrencia, sincronización tarea-ticket y notificaciones post-commit sin modificar la base original.

## 2. Alcance

- Suite: `scripts/state/run_state_regression.php`.
- Entorno: `APP_ENV=testing` y `DB_NAME=helpdesk_v2_dev`.
- App bajo prueba: `C:\Users\ruben\AppData\Local\HelpDesk\test-env\app`.
- Datos: usuarios, tickets, tareas e historial sintéticos con limpieza al finalizar.
- Sin correo real, sin migraciones, sin cambios de esquema y sin tocar `helpdesk` ni producción.

La suite aborta si la app no está en `testing` o si la base no es `helpdesk_v2_dev`. La comprobación de integridad de la base original se complementa con `CONS-016`, la regresión funcional `integridad_original` y los conteos de `helpdesk` registrados en el informe final.

## 3. Ejecución

```powershell
& 'C:\xampp\php\php.exe' 'C:\Users\ruben\AppData\Local\HelpDesk\dev-repo\scripts\state\run_state_regression.php'
```

Resultado esperado:

```text
STATE_REGRESSION_OK tests=26 results=...\test-env\tests\state-results.json
```

La salida puede incluir avisos de extensiones SNMP y de sesión del PHP local; no son fallos de la suite. El código de salida debe ser `0` y el JSON debe contener exactamente los 26 identificadores esperados.

## 4. Cobertura por caso

| Caso solicitado | Identificador de la suite | Verificación |
| --- | --- | --- |
| STATE-001 Creación inicial | `STATE-001_creacion_inicial_abierto` | Estado `abierto`, sin cierre ni resolución, con `fecha_creacion`. |
| STATE-002 Cambio manual abierto a en progreso | `STATE-002_manual_abierto_a_en_progreso` | Staff autorizado, fechas limpias y un evento de historial. |
| STATE-003 Cambio manual en progreso a resuelto | `STATE-003_manual_en_progreso_a_resuelto` | Resolución registrada, cierre vacío y creación intacta. |
| STATE-004 Cierre por administrador desde resuelto | `STATE-004_resuelto_a_cerrado_admin` | Cierre con resolución previa conservada y dos eventos. |
| STATE-005 Reapertura autorizada de cerrado/resuelto | `STATE-007`, `STATE-008` | Admin y soporte reabren; se limpian fechas vigentes. |
| STATE-006 Reapertura no autorizada | `STATE-006_reapertura_no_autorizada` | Cliente rechazado, sin cambio ni historial adicional. |
| STATE-007 Estado inválido | `STATE-010_estado_invalido` | Rechazo explícito y sin historial. |
| STATE-008 Ticket inexistente | `STATE-009_ticket_inexistente` | Rechazo explícito sin efectos. |
| STATE-009 Usuario sin permisos | `STATE-006`, `STATE-005` | Cliente e inactividad/rol no autorizado cubiertos por rechazo de cliente y cierre de soporte. |
| STATE-010 Cierre por soporte denegado | `STATE-005_cierre_soporte_denegado` | Solo admin cierra; sin cambios ni historial. |
| STATE-011 Mismo estado | `STATE-011_mismo_estado_idempotente` | `changed=false`, sin historial ni fechas nuevas. |
| STATE-012 Fecha de creación | `STATE-016_fecha_creacion_intacta` | Secuencia completa sin alterar `fecha_creacion`. |
| STATE-013 Fecha de resolución | `STATE-003`, `STATE-004` | Resolución al pasar a `resuelto` y conservación al cerrar. |
| STATE-014 Fecha de cierre | `STATE-004`, `STATE-017` | Cierre fija `fecha_cierre` y conserva `fecha_resolucion`. |
| STATE-015 Limpieza de fechas al reabrir | `STATE-007`, `STATE-008` | Fechas actuales nulas y marcas previas en historial. |
| STATE-016 Historial | `STATE-012_historial_trazable` | Acción, actor, estado y origen. |
| STATE-017 Rollback | `STATE-013_rollback_historial_fallido` | Estado e historial revertidos; callback no ejecutado. |
| STATE-018 Concurrencia e idempotencia | `STATE-024_concurrencia_idempotente` | Dos procesos: un cambio y un evento. |
| STATE-019 Tarea en progreso | `STATE-020_tarea_en_progreso_sincroniza` | Ticket abierto avanza a `en_progreso`. |
| STATE-020 Última tarea completada | `STATE-021_tarea_completada_resuelve` | Ticket pasa a `resuelto` con fecha. |
| STATE-021 Tarea contra cerrado | `STATE-022_tarea_no_reabre_cerrado` | No reabre ni altera fechas/historial. |
| STATE-022 Notificación posterior al commit | `STATE-025_notificacion_post_commit` | Callback observa estado confirmado. |
| STATE-023 Fallo de notificación | `STATE-013`, `STATE-025` | Fallo posterior no revierte estado/historial. |
| STATE-024 Errores sin historial | `STATE-005`, `STATE-006`, `STATE-009`, `STATE-010` | Rechazos sin efectos colaterales. |
| STATE-025 No modificar base original | Guard de entorno + `integridad_original` | La suite exige `helpdesk_v2_dev`; la regresión funcional confirma conteos de `helpdesk`. |
| STATE-026 Recálculo del ticket anterior | `STATE-026_recalculo_ticket_anterior` | Al desvincular una tarea, el ticket anterior solo pasa a `resuelto` cuando quedan tareas y todas están completadas/canceladas; nunca resuelve un ticket vacío. |

## 5. Suite de consistencia 1B.2

La revisión 1B.2 agrega `scripts/state/run_consistency_regression.php`, que valida el contrato transaccional y la autorización contextual:

```powershell
& 'C:\xampp\php\php.exe' scripts\state\run_consistency_regression.php
```

Resultado esperado:

```text
CONSISTENCY_REGRESSION_OK tests=16 results=...\test-env\tests\consistency-results.json
```

| Caso | Identificador | Verificación |
| --- | --- | --- |
| CONS-001 | `CONS-001_commit_propio_servicio` | Commit propio reportado como `service` y `committed=true`. |
| CONS-002 | `CONS-002_commit_externo_exitoso` | Transacción externa respetada y marcada como pendiente antes del commit. |
| CONS-003 | `CONS-003_rollback_externo` | Rollback externo revierte estado e historial sin intervención unilateral. |
| CONS-004 | `CONS-004_fallo_historial_propio` | Fallo de historial propio revierte estado e impide notificación. |
| CONS-005 | `CONS-005_fallo_historial_externo` | Fallo externo se propaga, respeta el rollback y no notifica. |
| CONS-006 | `CONS-006_notificacion_commit_propio` | Callback propio observa el estado confirmado. |
| CONS-007 | `CONS-007_notificacion_commit_externo` | Callback externo se difiere y se ejecuta tras confirmar. |
| CONS-008 | `CONS-008_sin_notificacion_rollback_externo` | Callback de transacción revertida se omite aunque el ticket alcance el mismo estado después. |
| CONS-009 | `CONS-009_fallo_correo_post_commit` | Fallo de correo no revierte estado ni historial. |
| CONS-010 | `CONS-010_idempotente_sin_notificacion` | Repetición sin cambio no duplica historial ni notificación. |
| CONS-011 | `CONS-011_tarea_vinculada_autorizada` | Tarea vinculada válida sincroniza con actor staff. |
| CONS-012 | `CONS-012_tarea_vinculada_no_autorizada` | Cliente rechazado sin cambios. |
| CONS-013 | `CONS-013_actor_o_contexto_falsificado` | Se rechazan actor simulado y tarea de otro ticket. |
| CONS-014 | `CONS-014_transiciones_concurrentes` | Dos procesos generan un solo cambio y un solo evento. |
| CONS-015 | `CONS-015_fechas_historial_consistentes` | Secuencia conserva creación, resolución, cierre e historial. |
| CONS-016 | `CONS-016_sin_escrituras_helpdesk` | Conteos de `helpdesk` idénticos antes y después. |

## 6. Pruebas complementarias

La ejecución final debe incluir, en secuencia:

```powershell
powershell -ExecutionPolicy Bypass -File scripts\phase1a\run_phase1a_regression.ps1
powershell -ExecutionPolicy Bypass -File scripts\registration\run_registration_regression.ps1
powershell -ExecutionPolicy Bypass -File scripts\security\run_security_regression.ps1
powershell -ExecutionPolicy Bypass -File scripts\security\run_password_reset_regression.ps1
& 'C:\xampp\php\php.exe' scripts\state\run_state_regression.php
& 'C:\xampp\php\php.exe' scripts\state\run_consistency_regression.php
```

Las suites de navegador requieren `test-env\router.php` en `http://127.0.0.1:8099`. No ejecutarlas en paralelo porque comparten usuarios y sesión.

## 7. Criterios de aprobación

- 26 resultados `PASS` con los IDs `STATE-001..STATE-026` esperados.
- 16 resultados `PASS` con los IDs `CONS-001..CONS-016` esperados.
- Código de salida `0` y JSON en `test-env\tests\state-results.json` y `consistency-results.json`.
- Cero fallos en las suites funcional, registro, seguridad y contraseñas.
- Sin cambios en `helpdesk` ni en la base original.
- Sin migraciones nuevas, sin cambios de esquema y sin correos reales.
- Revisión de que no existen `UPDATE tickets SET estado` directos fuera del servicio y que las creaciones iniciales se limitan a `crear_ticket.php` y `ajax_split_ticket.php`.

## 8. Evidencia

- Resultado estatal más reciente: 26 PASS.
- Resultado de consistencia más reciente: 16 PASS.
- Revisión 1B.2: `docs/testing/phase-1b-consistency-review.md`.
- Informe de cierre 1B: `docs/testing/phase-1b-final-report.md`.
- Arquitectura: `docs/architecture/ticket-state-engine.md`.
- Resultados de 0D conservados: funcional 31/31, registro 15/15, seguridad 28/28, contraseñas 12/12.
