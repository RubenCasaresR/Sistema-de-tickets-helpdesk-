# Propuesta visual integral — HelpDesk 2.0

Fecha: 2026-11-25
Estado: propuesta de diseño; no implementada.
Ámbito: interfaz de cliente, soporte y administración. No cambia rutas, permisos, CSRF, endpoints ni datos.

## 1. Resumen

La interfaz actual es funcional y coherente en lo básico: tipografía Inter, tarjetas blancas, fondo claro, navegación superior y modo oscuro. La propuesta conserva esa base y la convierte en un sistema más legible, consistente y operable:

- una identidad visual sobria con acento teal, en lugar de mezclar negro e índigo;
- navegación con jerarquía clara y sin el menú Admin sin etiqueta;
- dashboard orientado a trabajo pendiente, no a una pared de tarjetas;
- detalle de ticket con conversación y contexto separados;
- tablas y formularios con acciones primarias y destructivas bien diferenciadas;
- estados vacíos, de carga, error y confirmación diseñados;
- accesibilidad, responsive y modo oscuro como requisitos, no como añadidos.

La propuesta no requiere un framework ni una reescritura. Se puede aplicar por capas sobre el CSS y las plantillas actuales.

## 2. Diagnóstico de la interfaz actual

Observaciones sobre capturas con datos sintéticos y sobre `assets/css/style.css`:

- El header ya no muestra el separador de título ni el chevron Admin con caracteres corruptos; se corrigieron ambos en `includes/header.php` aislado.
- Quedan caracteres corruptos en comentarios de `assets/css/style.css` y en la migración histórica `006_auditoria_mejoras.php`. No afectan la interfaz visible, pero deben limpiarse solo donde sea seguro; la migración aplicada no se edita.
- El enlace Admin dependía de un chevron sin etiqueta clara y el desplegable no comunicaba su estado con suficiente jerarquía.
- El dashboard muestra una tarjeta “Estadísticas” sin contenido visible cuando está plegada y sin una señal clara de que se puede desplegar.
- El login es una tarjeta correcta pero genérica: no presenta la marca, no explica el valor del producto y usa textos sin tildes (`sesion`, `Contrasena`).
- Los badges de estado, prioridad y categoría compiten entre sí; la categoría puede parecer otro estado.
- En clientes, las tarjetas son homogéneas y no jerarquizan actualización, responsable ni próxima acción.
- En usuarios, “Admin” usa un badge rojo que se confunde con una alerta; “Desactivar” se repite como botón rojo sólido en cada fila.
- En tareas, los iconos de columna son emojis dependientes del sistema operativo.
- Reportes no tiene filtros rápidos ni un estado vacío con acción; solo un texto centrado.
- El detalle de ticket acumula acciones en la columna derecha y no separa con suficiente claridad conversación, actividad, notas internas y archivos.
- No hay migas de pan en detalle, administración ni reportes.
- Los títulos de página no son consistentes: algunas rutas no definen `$page_title`.
- El CSS es un único archivo de más de 60 KB con estilos históricos acumulados; conviene introducir tokens y componentes sin duplicar reglas.

## 3. Principios

1. **Claridad operativa:** cada pantalla responde “qué requiere atención”, “qué puedo hacer” y “qué cambió”.
2. **Una acción primaria por contexto:** el resto se agrupa como secundaria o en un menú.
3. **Color con significado estable:** estado, prioridad, rol y peligro no comparten el mismo tratamiento.
4. **Consistencia antes que novedad:** los mismos componentes para cliente, soporte y administración.
5. **Accesible por defecto:** foco visible, contraste, teclado, etiquetas y mensajes.
6. **Progresiva:** la propuesta se implementa sin cambiar el backend ni romper selectores JavaScript existentes.
7. **Sin ruido:** menos bordes, menos sombras y más jerarquía tipográfica.

## 4. Sistema de diseño

### 4.1 Marca

- Wordmark: “HelpDesk”, con “Help” en tinta y “Desk” en el acento teal.
- Símbolo: cuadrado redondeado con una burbuja de conversación y una marca de verificación integrada, o monograma “HD”. Debe funcionar a 24 px y en favicon.
- Tono: profesional, cercano, sin infantilizar. “Soporte que resuelve” como mensaje principal.
- No usar el logo como texto gigante dentro de las páginas; reservado para autenticación y navegación.

### 4.2 Paleta clara

| Token | Valor | Uso |
|---|---|---|
| `--bg` | `#F6F7F9` | Fondo de aplicación |
| `--surface` | `#FFFFFF` | Tarjetas, tablas, formularios |
| `--surface-2` | `#F2F4F7` | Zonas secundarias, hover suave |
| `--text` | `#101828` | Texto principal |
| `--text-secondary` | `#475467` | Texto secundario |
| `--text-muted` | `#667085` | Metadatos y placeholders |
| `--border` | `#E4E7EC` | Bordes estándar |
| `--border-strong` | `#D0D5DD` | Inputs y separadores |
| `--brand-700` | `#115E59` | Hover de marca |
| `--brand-600` | `#0F766E` | Acción primaria, foco, enlaces |
| `--brand-500` | `#14B8A6` | Acentos gráficos |
| `--brand-50` | `#CCFBF1` | Fondos de énfasis |
| `--danger` | `#B42318` | Error y acción destructiva |
| `--danger-50` | `#FEE4E2` | Fondo de error |
| `--warning` | `#B54708` | Advertencia / SLA en riesgo |
| `--warning-50` | `#FEF0C7` | Fondo de advertencia |
| `--success` | `#067647` | Éxito / resuelto |
| `--success-50` | `#D1FADF` | Fondo de éxito |
| `--info` | `#175CD3` | Información / en progreso |
| `--info-50` | `#D1E9FF` | Fondo informativo |
| `--role-admin` | `#6941C6` | Rol administrador |
| `--role-support` | `#175CD3` | Rol soporte |
| `--role-client` | `#475467` | Rol cliente |

Reglas:
- El rojo se reserva para error, urgencia crítica y acciones destructivas.
- El estado “abierto” usa ámbar; “en progreso” azul; “resuelto” verde; “cerrado” gris.
- La prioridad usa una escala independiente: baja gris, media ámbar, alta naranja, urgente rojo.
- La categoría siempre es neutra (gris o borde), nunca un color de estado.
- Los roles usan un punto de color y texto, no un bloque de color saturado.

### 4.3 Paleta oscura

| Token | Valor |
|---|---|
| `--bg` | `#0B1220` |
| `--surface` | `#111827` |
| `--surface-2` | `#1F2937` |
| `--text` | `#F2F4F7` |
| `--text-secondary` | `#98A2B3` |
| `--text-muted` | `#667085` |
| `--border` | `#344054` |
| `--brand-500` | `#2DD4BF` |
| `--brand-600` | `#5EEAD4` |
| `--danger` | `#FDA29B` |
| `--warning` | `#FEC84B` |
| `--success` | `#75E0A7` |
| `--info` | `#84CAFF` |

En oscuro, los badges usan fondo translúcido y texto claro; nunca rojo saturado sobre negro. Los gráficos mantienen etiquetas y patrones además del color.

### 4.4 Tipografía

- Familia: Inter, autoalojada. Fallback: `system-ui, -apple-system, "Segoe UI", sans-serif`.
- Escala:
  - 12/16: caption, metadata, helper.
  - 13/18: tablas y badges.
  - 14/20: cuerpo de controles y formularios.
  - 16/24: cuerpo principal.
  - 18/26: subtítulos de tarjeta.
  - 20/28: título de sección.
  - 24/32: título de página en móvil.
  - 30/38: título de página en escritorio.
- Pesos: 400, 500, 600, 700. No usar 800.
- Métricas y folios con `font-variant-numeric: tabular-nums`.
- Evitar mayúsculas sostenidas; el énfasis se logra con peso y color.

### 4.5 Espaciado, radios y sombras

- Base 4 px: 4, 8, 12, 16, 20, 24, 32, 40, 48, 64.
- Gutter de página: 24 px móvil, 32 px tablet, 40 px escritorio.
- Ancho máximo de contenido: 1240 px; ticket y formularios: 1120 px.
- Radios: 8 px controles, 12 px tarjetas, 16 px paneles destacados, 999 px chips.
- Sombras: solo dos niveles; preferir borde a sombra.
- Foco: anillo de 2 px `--brand-600` con offset de 2 px, visible en ambos temas.

### 4.6 Iconografía

- SVG lineales de 20/24 px, trazo 1.75, esquinas redondeadas.
- Un solo set para navegación, estados y acciones. No emojis en encabezados de columnas.
- Iconos siempre con texto o `aria-label`; nunca solo color.
- Chevrons para desplegables, no triángulos de texto.

## 5. Shell y navegación

### 5.1 Staff (soporte y administración)

- Barra superior de 64 px: logo, título de sección, espacio flexible, tema, notificaciones y menú de usuario.
- Rail lateral de 232 px desde 1024 px: Panel, Tareas, Reportes y Administración.
- Administración se expande en el rail: Usuarios, Categorías, Etiquetas. No usar un desplegable sin etiqueta.
- En móvil: barra superior compacta y menú lateral deslizante; el botón debe tener `aria-expanded` y cerrar con Escape.
- Migas de pan en detalle de ticket, usuarios, tareas y reportes.
- El ítem activo se marca con fondo tenue, texto de marca y una barra vertical, no solo con subrayado.

### 5.2 Cliente

- Barra superior clara: logo, “Mis tickets”, tema, usuario y salir.
- Sin rail lateral; contenido centrado a 1120 px.
- Acción primaria “Nuevo ticket” en el encabezado de la página y en el estado vacío.
- En móvil, la navegación se reduce a logo, título y menú de usuario.

### 5.3 Patrón de página

1. Migas de pan (si aplica).
2. Encabezado: título, subtítulo de una línea y acción primaria.
3. Barra de filtros o resumen.
4. Contenido.
5. Estado vacío o paginación.

No repetir el título dentro de la tarjeta principal. No usar dos encabezados con el mismo peso.

## 6. Componentes

### Botones

- Primario: fondo `--brand-600`, texto blanco, radio 8, altura 40/44.
- Secundario: superficie blanca, borde fuerte, texto principal.
- Terciario/ghost: sin borde, hover `--surface-2`.
- Peligro: texto rojo y borde rojo; relleno rojo solo en confirmaciones destructivas.
- Tamaños: 32, 36, 40 y 44 px. En móvil, mínimo 44 px de alto.
- Icono + texto cuando la acción no es obvia. Botón solo icono con tooltip y `aria-label`.

### Badges

- Estado y prioridad: fondo suave, texto oscuro, punto de 6 px, radio completo.
- Rol: punto de color + texto, fondo neutro.
- Categoría: borde neutro, sin relleno de color.
- SLA: chip separado con reloj; “En riesgo” ámbar, “Vencido” rojo.
- No más de tres badges por tarjeta; el resto va en el detalle.

### Formularios

- Label visible arriba, ayuda debajo y error junto al campo.
- Inputs de 40/44 px, borde `--border-strong`, foco de marca.
- Selects con chevron SVG y mismo alto que inputs.
- Fechas con placeholder `dd/mm/aaaa` y calendario nativo estilizado.
- Contraseña con mostrar/ocultar y medidor de requisitos.
- Errores resumidos arriba del formulario con enlace al campo.
- No usar placeholders como única etiqueta.

### Tarjetas y tablas

- Tarjeta: borde 1 px, radio 12, padding 20/24, sin sombra fuerte.
- Tabla: encabezado sticky, filas de 56 px, hover sutil, acciones a la derecha.
- En móvil, tabla con scroll horizontal y primera columna fija; no convertir todo en tarjetas sin necesidad.
- Acciones destructivas en menú de overflow o botón outline; confirmación explícita.

### Navegación y divulgación

- Tabs con borde inferior y contador cuando aporte.
- Dropdown con `aria-expanded`, cierre con Escape y clic fuera.
- Modal centrado, ancho 480/640, foco atrapado y retorno al disparador.
- Drawer para filtros en móvil.
- Tooltip solo para iconos; no para información esencial.

### Estados

- Vacío: icono/ilustración simple, título, explicación y acción.
- Carga: skeletons con la forma del contenido; no spinner de página completa.
- Error: mensaje humano, acción “Reintentar” y código técnico solo en log.
- Confirmación: nombrar el recurso y la consecuencia; verbo específico (“Cerrar ticket”, “Desactivar usuario”).
- Toast: 4 s, `aria-live="polite"`, sin tapar acciones; error persistente hasta cerrar.

### Contenido y datos

- Fechas relativas (“hace 2 h”) con `title` absoluto y hora local.
- Folios en mono/tabular; no truncar.
- Nombres largos con dos líneas y tooltip; no desbordar badges.
- Adjuntos: nombre, tamaño, tipo, acción de descarga y previsualización cuando sea segura.
- Notas internas: fondo ámbar tenue, etiqueta “Nota interna” y borde izquierdo; nunca confundibles con respuesta pública.

## 7. Pantallas

### 7.1 Autenticación

Escritorio: panel de marca a la izquierda (52 %) con fondo teal profundo, patrón abstracto sutil y mensaje “Soporte claro. Resolución rápida.”; formulario a la derecha en tarjeta blanca de 420 px.

Contenido del formulario:
- Logo y nombre.
- “Inicia sesión en tu cuenta”.
- Correo electrónico, contraseña, mostrar/ocultar.
- “¿Olvidaste tu contraseña?”.
- Botón primario “Iniciar sesión”.
- Separador y enlace “Crear cuenta”.
- Mensajes de error inline y resumen accesible.

Móvil: se oculta el panel de marca; logo centrado, formulario a ancho completo, sin scroll horizontal. La misma plantilla sirve para recuperar y restablecer.

### 7.2 Mis tickets (cliente)

- Encabezado: “Mis tickets”, subtítulo “Consulta y da seguimiento a tus solicitudes”, primario “Nuevo ticket”.
- Filtros: búsqueda, segmento Todos/Abiertos/En progreso/Resueltos, orden por actualización.
- Tarjetas en grid de 2 columnas (1 en móvil):
  - folio y fecha de actualización;
  - título en dos líneas;
  - estado, prioridad y categoría con jerarquía;
  - responsable;
  - acción “Ver detalle” como enlace, no botón pesado.
- Estado vacío: ilustración de bandeja, “Aún no tienes tickets”, “Crear el primero”.
- Paginación o “Cargar más”; no scroll infinito sin alternativa.

### 7.3 Nuevo ticket

- Formulario en una columna de 720 px, con panel lateral de ayuda.
- Campos: título, categoría, prioridad, descripción, adjuntos.
- Contador de caracteres y requisitos visibles.
- Zona de adjuntos con arrastrar/soltar, lista de archivos y eliminar.
- Botones “Cancelar” y “Crear ticket”; el primario a la derecha.
- Confirmación con folio y enlace al ticket.

### 7.4 Panel (soporte/admin)

- Encabezado “Panel” y subtítulo “Qué necesita atención hoy”.
- Fila de 4 KPI: Abiertos, En progreso, Urgentes, Total. Números grandes, etiqueta pequeña, icono opcional; sin colores de fondo saturados.
- Banda de atención si hay usuarios pendientes o SLA vencido, con enlace a la vista filtrada.
- Sección “Requiere atención”: lista de tickets urgentes/sin asignar con folio, título, espera y acción “Asignarme” o “Abrir”.
- “Estadísticas” como sección con tabs o gráficos visibles; si está plegada, mostrar resumen y chevron. No dejar una tarjeta vacía.
- Kanban:
  - columnas Abierto, En progreso, Resuelto, Cerrado;
  - contador y límite visual;
  - tarjeta con folio, título, prioridad, SLA, responsable y actualización;
  - borde izquierdo de prioridad, no fondo completo;
  - header sticky y scroll horizontal con snap;
  - en móvil, selector de estado y una columna.
- Filtros: búsqueda, estado, prioridad, categoría, agente; “Limpiar” visible cuando haya filtros.

### 7.5 Detalle de ticket

- Migas: Panel / Tickets / TCK-XXXXX.
- Encabezado: folio, título, badges de estado/prioridad, SLA y acciones “Editar”, “Más”.
- Dos columnas:
  - izquierda 2/3: conversación, notas internas, adjuntos y tareas vinculadas;
  - derecha 1/3: información, solicitante, responsable, categoría, etiquetas, fechas y cambio de estado.
- Conversación con tabs “Conversación”, “Actividad” y “Notas internas”; la nota interna es visualmente distinta y requiere confirmación si se publica.
- Compositor fijo al final del panel izquierdo, con alternancia Público/Interno, editor y adjuntar.
- Ticket cerrado: banner “Este ticket está cerrado”, compositor deshabilitado y acción “Reabrir” si el rol lo permite; no ocultar el historial.
- Split en menú “Más”, con diálogo que explique que se crea un ticket nuevo y qué datos se copian.
- En móvil: una columna; acciones en barra inferior sticky; información en acordeón.

### 7.6 Tareas

- Encabezado “Tareas”, subtítulo y “Nueva tarea”.
- KPI: Total, Pendientes, En progreso, Completadas hoy, Vencidas. Vencidas con acento ámbar/rojo.
- Filtros: búsqueda, estado, prioridad, asignado, etiqueta; botón “Limpiar”.
- Tabs Kanban / Tabla / Calendario con estado activo claro.
- Kanban con iconos SVG: pendiente, en progreso, en revisión, completada. Tarjeta con prioridad, título, ticket vinculado, responsable y fecha.
- Arrastrar y soltar con alternativa “Mover a…” accesible por teclado.
- Columnas vacías con texto de ayuda, no un espacio muerto.

### 7.7 Reportes

- Encabezado “Reportes” y subtítulo.
- Barra de filtros: presets 7/30/90 días, rango personalizado, estado, agente y “Generar reporte”.
- Acciones “Exportar CSV” y “Exportar PDF” después de generar.
- Resumen de 3/4 KPI y gráficos con leyenda, etiquetas y tabla equivalente.
- Estado inicial: ilustración y “Elige un rango para ver resultados”, no solo texto.
- Estado sin datos: “No hay tickets en este periodo”, con “Ampliar rango”.
- Impresión: ocultar navegación y filtros, repetir cabecera de tabla.

### 7.8 Usuarios y administración

- Encabezado “Usuarios”, contador y “Nuevo usuario”.
- Banda de pendientes con “Revisar pendientes”.
- Filtros: búsqueda por nombre/correo, rol, estado; paginación.
- Tabla: usuario (avatar + nombre), correo, rol, estado, registro, acciones.
- Rol admin violeta, soporte azul, cliente neutro; estado activo verde, pendiente ámbar, inactivo gris.
- “Aprobar” como botón primario pequeño; “Editar” secundario; “Desactivar” en menú o botón outline rojo con confirmación.
- No repetir un botón rojo sólido en cada fila.
- Categorías y etiquetas con el mismo patrón de tabla y diálogo.

## 8. Wireframes de referencia

### Panel de escritorio

```
┌──────────────────────────────────────────────────────────────┐
│ HelpDesk   Panel                         Tema  Avisos  Usuario ▾ │
├──────────────┬───────────────────────────────────────────────┤
│ Panel        │ Panel                    [ + Nuevo ticket ]  │
│ Tareas       │ Qué necesita atención hoy                    │
│ Reportes     │ ┌──────┐ ┌──────┐ ┌──────┐ ┌──────┐          │
│ Admin        │ │  3   │ │  3   │ │  1   │ │ 31   │          │
│  Usuarios    │ │Abiert│ │Progr.│ │Urgent│ │Total │          │
│  Categorías  │ └──────┘ └──────┘ └──────┘ └──────┘          │
│  Etiquetas   │ ┌──────────────────────────────────────────┐ │
│              │ │ Requiere atención                 3      │ │
│              │ │ TCK-00002  Urgente  hace 2 h   Abrir   │ │
│              │ └──────────────────────────────────────────┘ │
│              │ [Buscar] [Estado] [Prioridad] [Categoría]   │
│              │ ┌────────┐ ┌────────┐ ┌────────┐ ┌────────┐ │
│              │ │Abierto │ │Progreso│ │Resuelto│ │Cerrado │ │
│              │ │  (3)   │ │  (3)   │ │  (24)  │ │  (1)   │ │
│              │ └────────┘ └────────┘ └────────┘ └────────┘ │
└──────────────┴───────────────────────────────────────────────┘
```

### Detalle de ticket

```
Panel / Tickets / TCK-00567
← Volver
Ticket TCK-00567                         [Editar] [Más ▾]
Título del ticket                 Resuelto  Media  SLA 2 h
┌───────────────────────────────────┬───────────────────────┐
│ Conversación | Actividad | Notas  │ INFORMACIÓN           │
│                                   │ Solicitante  ...      │
│ Cliente · 25/11 18:09             │ Responsable  ...      │
│ Mensaje público...                │ Categoría    ...      │
│                                   │ Creado       ...      │
│ Nota interna · Soporte            │ ───────────────────   │
│ Seguimiento...                    │ CAMBIAR ESTADO        │
│                                   │ [Resuelto ▾]          │
│ ┌───────────────────────────────┐ │ [Actualizar estado]   │
│ │ Escribe una respuesta...      │ │ ───────────────────   │
│ │ [Adjuntar] [Público ▾] [Enviar]│ │ TAREAS VINCULADAS    │
│ └───────────────────────────────┘ │ ARCHIVOS              │
└───────────────────────────────────┴───────────────────────┘
```

## 9. Responsive

- 1200+ px: rail + dos columnas en detalle; dashboard Kanban de 4 columnas.
- 1024–1199 px: rail compacto de iconos con tooltip o rail de 200 px; contenido fluido.
- 768–1023 px: sin rail fijo; menú lateral; detalle en una columna; filtros en drawer; Kanban con scroll.
- 480–767 px: una columna; page header apilado; acciones primarias a ancho completo; tablas con scroll; tarjetas de ticket apiladas.
- <480 px: tipografía de página 24 px; botones de 44 px; sin hover como única señal.
- Probar a 200 % de zoom y en 320 px de ancho.

## 10. Accesibilidad

- Landmarks: `header`, `nav`, `main`, `aside`, `footer`; un solo `h1` por página.
- Enlace “Saltar al contenido”.
- Foco visible en todos los interactivos; no eliminar outlines sin reemplazo.
- Contraste mínimo AA: 4.5:1 en texto normal, 3:1 en texto grande y componentes.
- No comunicar estado solo con color; añadir texto/icono.
- Formularios con `label for`, `aria-describedby` para ayuda/error y `aria-invalid`.
- Modales con foco atrapado, Escape y retorno de foco.
- Menús con `aria-expanded`, `aria-haspopup` y navegación por flechas.
- `aria-live` para toasts y actualizaciones asíncronas; respetar `prefers-reduced-motion`.
- Imágenes con alt útil; iconos decorativos con `aria-hidden`.
- Fechas y horas con `<time datetime>` y zona local.
- Tablas con `caption`/encabezados y scope.

## 11. Contenido y microcopy

- Corregir tildes y eñes en toda la interfaz: “sesión”, “contraseña”, “categoría”, “estadísticas”, “configuración”.
- Usar sentence case en títulos y botones: “Nuevo ticket”, no “NUEVO TICKET”.
- Verbos específicos: “Aprobar usuario”, “Cerrar ticket”, “Reasignar”, “Descargar”.
- Errores sin jerga ni datos internos: “No pudimos guardar los cambios. Intenta de nuevo.”
- Confirmaciones que nombran el recurso y el efecto.
- Fechas: “25 nov 2026, 18:09”; relativas solo como complemento.
- Estados: Abierto, En progreso, Resuelto, Cerrado; no mezclar con “Pendiente” de usuario/tarea.
- Categorías con nombre propio y color neutro.
- Evitar “— ” como separador de título si no aporta; usar `·` o `—` correctamente codificado.

## 12. Movimiento y rendimiento

- Transiciones de 120–200 ms para hover, foco y apertura; 240 ms para drawers.
- Sin animaciones infinitas; skeletons solo durante carga real.
- Respetar `prefers-reduced-motion`.
- Autoalojar Inter y eliminar la dependencia de Google Fonts si la CSP lo permite.
- Revisar Quill y CDNs; si se mantienen, documentar la excepción CSP.
- Cargar CSS crítico y diferir JS no esencial; evitar layout shift en tablas y kanban.
- Imágenes/ilustraciones SVG ligeras; no fotos de stock.

## 13. Plan de implementación por capas

1. **Tokens y tipografía:** introducir variables nuevas manteniendo alias de las antiguas; corregir textos y títulos de página.
2. **Shell:** header, rail, menú móvil, migas y page header.
3. **Componentes:** botones, badges, inputs, cards, tabs, tablas, modales, toasts y estados.
4. **Staff:** panel, kanban, detalle de ticket, tareas, reportes y administración.
5. **Cliente y autenticación:** mis tickets, nuevo ticket, detalle, login, registro y recuperación.
6. **QA:** teclado, contraste, responsive, dark mode, impresión, regresión de 133 pruebas y revisión visual.

Cada capa debe conservar IDs, nombres de campos, endpoints, tokens CSRF y contratos JavaScript. No se cambia el backend en esta propuesta.

## 14. Criterios de aceptación visual

- Sin mojibake visible ni textos sin tildes en la interfaz.
- Un solo `h1` por página y títulos de documento correctos.
- Ninguna pantalla con scroll horizontal no intencional a 320, 768 y 1440 px.
- Contraste AA en texto, badges, botones y foco.
- Navegación completa por teclado y foco visible.
- Acciones destructivas diferenciadas y con confirmación.
- Estados vacío, carga y error presentes en todas las listas y reportes.
- Modo claro y oscuro coherentes; sin combinaciones de bajo contraste.
- Las 133 pruebas siguen PASS y no se alteran rutas ni permisos.
- Capturas de aceptación en login, panel, ticket, tareas, reportes, usuarios y cliente, en claro/oscuro y móvil/escritorio.

## 15. Riesgos y dependencias

- El CSS histórico tiene selectores y estilos acoplados; introducir tokens sin romperlos requiere revisión visual página por página.
- El JavaScript actual depende de clases y estructuras; no renombrar sin buscar referencias.
- La CSP con `unsafe-inline` y CDNs limita el endurecimiento; la propuesta visual no la resuelve.
- El SSO real y el despliegue de producción siguen bloqueados por autorización y por el archivo ausente; esta propuesta no los desbloquea.
- Los datos sintéticos de las capturas no deben publicarse en documentación ni usarse como evidencia de producción.
- La migración `006` no se edita aunque tenga comentarios con codificación corrupta; solo se corrige documentación o código no aplicado.
