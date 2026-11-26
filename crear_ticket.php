<?php
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/conexion.php';
requiereAutenticacion();

$pdo = obtenerConexion();

$error   = '';
$success = '';
$titulo  = '';
$descripcion = '';

$is_staff = in_array($_SESSION['rol'], ['soporte', 'admin'], true);
$staffStmt = $pdo->query("SELECT id, nombre FROM usuarios WHERE rol IN ('soporte', 'admin') ORDER BY nombre");
$personal_staff = $staffStmt->fetchAll();

$categoriasStmt = $pdo->query("SELECT id, nombre FROM categorias WHERE activo = 1 ORDER BY nombre");
$categorias = $categoriasStmt->fetchAll();

// ── Base de Conocimientos: búsqueda predictiva ──
$busqueda_kb = trim($_GET['q'] ?? '');
$articulos_kb = [];
if (strlen($busqueda_kb) >= 2) {
    try {
        $stmt = $pdo->prepare("SELECT id, titulo, SUBSTRING(contenido, 1, 200) AS excerpt FROM articulos_base WHERE activo = 1 AND MATCH(titulo, contenido, palabras_clave) AGAINST (:q IN NATURAL LANGUAGE MODE) LIMIT 5");
        $stmt->execute([':q' => $busqueda_kb]);
        $articulos_kb = $stmt->fetchAll();
    } catch (PDOException $e) {
        $articulos_kb = [];
    }
}

// Si es solicitud AJAX de búsqueda KB, devolver JSON
if (strlen($busqueda_kb) >= 2 && !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
    foreach ($articulos_kb as &$articulo_kb) {
        $articulo_kb['excerpt'] = strip_tags($articulo_kb['excerpt']);
    }
    unset($articulo_kb);
    header('Content-Type: application/json');
    echo json_encode(['articulos' => $articulos_kb]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $titulo       = trim($_POST['titulo'] ?? '');
    $descripcion  = trim($_POST['descripcion'] ?? '');
    $prioridad    = $_POST['prioridad'] ?? 'media';
    $asignado_id  = $is_staff ? (int) ($_POST['asignado_id'] ?? 0) : 0;
    $categoria_id = (int) ($_POST['categoria_id'] ?? 0);
    $csrf_token   = $_POST['csrf_token'] ?? '';

    if (!validarTokenCSRF($csrf_token)) {
        $error = 'Token de seguridad invalido. Intente de nuevo.';
    } elseif ($titulo === '' || trim(strip_tags($descripcion)) === '') {
        $error = 'El título y la descripción son obligatorios.';
    } elseif (!in_array($prioridad, ['baja', 'media', 'alta', 'urgente'], true)) {
        $error = 'Prioridad invalida.';
    } elseif ($asignado_id > 0) {
        $check = $pdo->prepare('SELECT id FROM usuarios WHERE id = :id AND rol IN (\'soporte\', \'admin\')');
        $check->execute([':id' => $asignado_id]);
        if (!$check->fetch()) {
            $error = 'El usuario asignado no es valido.';
        }
    }

    if ($error === '') {
        $descripcion = sanitizarDescripcion($descripcion, '<h1><h2><h3>');

        try {
            $pdo->beginTransaction();

            // El folio se asigna automáticamente mediante trigger BEFORE INSERT
            $insert = $pdo->prepare('
                INSERT INTO tickets (titulo, descripcion, prioridad, creador_id, asignado_id, categoria_id)
                VALUES (:titulo, :descripcion, :prioridad, :creador_id, :asignado_id, :categoria_id)
            ');
            $insert->execute([
                ':titulo'       => $titulo,
                ':descripcion'  => $descripcion,
                ':prioridad'    => $prioridad,
                ':creador_id'   => $_SESSION['usuario_id'],
                ':asignado_id'  => $asignado_id > 0 ? $asignado_id : null,
                ':categoria_id' => $categoria_id > 0 ? $categoria_id : null,
            ]);

            $new_ticket_id = (int) $pdo->lastInsertId();

            // Leer el folio asignado por el trigger
            $folioStmt = $pdo->prepare('SELECT folio FROM tickets WHERE id = :id');
            $folioStmt->execute([':id' => $new_ticket_id]);
            $folio = $folioStmt->fetch()['folio'] ?? ('TCK-' . str_pad((string) $new_ticket_id, 5, '0', STR_PAD_LEFT));

            registrarHistorialTicket($pdo, $new_ticket_id, $_SESSION['usuario_id'], 'creacion', "Ticket {$folio} creado");
            $pdo->commit();

            // Notificar por correo al staff
            $ticketData = [
                'id'         => $new_ticket_id,
                'folio'      => $folio,
                'titulo'     => $titulo,
                'descripcion'=> $descripcion,
                'prioridad'  => $prioridad,
            ];
            if (file_exists(__DIR__ . '/helpers/mailer.php')) {
                require_once __DIR__ . '/helpers/mailer.php';
                notificarStaffNuevoTicket($pdo, $ticketData);
            }

            $_SESSION['success_message'] = 'Ticket creado exitosamente. Folio: ' . $folio;
            redirect('mis_tickets.php');
            exit;
        } catch (PDOException $e) {
            $pdo->rollBack();
            error_log('Error al crear ticket: ' . $e->getMessage());
            $error = 'Error al crear el ticket. Intente mas tarde.';
        }
    }
}

$csrf_token = generarTokenCSRF();
$page_title = 'Nuevo ticket';
?>
<?php require_once __DIR__ . '/includes/header.php'; ?>

<div class="page-header">
    <span class="page-kicker">Nueva solicitud</span>
    <h1>Nuevo ticket</h1>
    <p>Cuéntanos qué necesitas y te ayudaremos a resolverlo.</p>
</div>

<!-- Base de Conocimientos: Búsqueda Predictiva -->
<div class="card mb-6" id="kbSearchCard" style="max-width:860px">
    <div class="card-header">
        <h3>Busca antes de abrir un ticket</h3>
        <span class="text-muted text-small">Puede que ya tengamos una respuesta para ti</span>
    </div>
    <div class="card-body">
        <div class="form-group mb-2">
            <input type="text" id="kbSearchInput" class="form-control" placeholder="Describe tu problema para buscar soluciones..." autocomplete="off">
        </div>
        <div id="kbResults" class="kb-results" style="display:none"></div>
    </div>
</div>

<style>
.kb-results { display: flex; flex-direction: column; gap: 8px; }
.kb-result-item { padding: 12px 16px; border: 1px solid var(--hd-border); border-radius: 9px; cursor: pointer; transition: border-color 0.18s ease, background 0.18s ease; }
.kb-result-item:hover { border-color: var(--hd-brand-500); background: var(--hd-brand-50); }
.kb-result-item .kb-result-title { font-weight: 600; font-size: 0.9rem; color: var(--hd-text); margin-bottom: 4px; }
.kb-result-item .kb-result-excerpt { font-size: 0.82rem; color: var(--hd-text-secondary); line-height: 1.5; }
.kb-no-results { text-align: center; padding: 24px; color: var(--hd-text-muted); font-size: 0.85rem; }
</style>

<div class="card" style="max-width:860px">
    <div class="card-header">
        <h3>Cuéntanos qué necesitas</h3>
        <span class="text-muted text-small">Los campos marcados son obligatorios</span>
    </div>
    <div class="card-body">
        <?php if ($error !== ''): ?>
            <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <form method="post" action="" id="formNuevoTicket">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">

            <!-- Section: Informacion Basica -->
            <div class="form-section-title">
                <span class="section-icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12" y2="8"/></svg>
                </span>
Información básica
            </div>

            <div class="form-group">
                <label for="titulo">Título</label>
                <input type="text" id="titulo" name="titulo" class="form-control" placeholder="Resume tu solicitud en una línea" required value="<?= htmlspecialchars($titulo) ?>">
            </div>

            <div class="form-group">
                <label>Prioridad</label>
                <div class="priority-picker" id="priorityPicker">
                    <label class="priority-option baja">
                        <input type="radio" name="prioridad" value="baja">
                        <span class="priority-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v10M8 13l4 4 4-4"/></svg></span>
                        <span class="priority-label">Baja</span>
                        <span class="priority-badge-dot" style="background:var(--badge-baja-bg)"></span>
                        <span class="priority-check" aria-hidden="true"></span>
                    </label>
                    <label class="priority-option media selected">
                        <input type="radio" name="prioridad" value="media" checked>
                        <span class="priority-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M8 12h8"/></svg></span>
                        <span class="priority-label">Media</span>
                        <span class="priority-badge-dot" style="background:var(--badge-media-bg)"></span>
                        <span class="priority-check" aria-hidden="true"></span>
                    </label>
                    <label class="priority-option alta">
                        <input type="radio" name="prioridad" value="alta">
                        <span class="priority-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 17V7M8 11l4-4 4 4"/></svg></span>
                        <span class="priority-label">Alta</span>
                        <span class="priority-badge-dot" style="background:var(--badge-alta-bg)"></span>
                        <span class="priority-check" aria-hidden="true"></span>
                    </label>
                    <label class="priority-option urgente">
                        <input type="radio" name="prioridad" value="urgente">
                        <span class="priority-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.3 3.9L1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg></span>
                        <span class="priority-label">Urgente</span>
                        <span class="priority-badge-dot" style="background:var(--badge-urgente-bg)"></span>
                        <span class="priority-check" aria-hidden="true"></span>
                    </label>
                </div>
            <div class="form-group">
                <label for="categoria_id">Categoría</label>
                <select id="categoria_id" name="categoria_id" class="form-control">
                    <option value="">Sin categoría</option>
                    <?php foreach ($categorias as $cat): ?>
                        <option value="<?= (int) $cat['id'] ?>"><?= htmlspecialchars($cat['nombre']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <!-- Section: Descripcion -->
            <div class="form-section-title">
                <span class="section-icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                </span>
Descripción
            </div>

            <div class="quill-wrapper">
                <div class="quill-editor" data-target="descripcion" data-placeholder="Describe detalladamente el problema o solicitud..." data-content="<?= htmlspecialchars($descripcion) ?>"></div>
                <input type="hidden" name="descripcion" value="">
                <span class="form-hint">Incluye pasos para reproducir el problema si es posible.</span>
            </div>

            <?php if ($is_staff): ?>
            <!-- Section: Asignacion -->
            <div class="form-section-title">
                <span class="section-icon">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                </span>
Asignación
            </div>

            <div class="form-group">
                <label for="asignado_id">Asignar a</label>
                <select id="asignado_id" name="asignado_id" class="form-control">
                    <option value="0">Sin asignar</option>
                    <?php foreach ($personal_staff as $staff): ?>
                        <option value="<?= (int) $staff['id'] ?>"><?= htmlspecialchars($staff['nombre']) ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="form-hint">Puedes dejar sin asignar para que otro miembro del equipo lo tome.</span>
            </div>
            <?php endif; ?>

            <!-- Actions -->
            <div class="form-actions">
                <button type="submit" class="btn btn-primary">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="margin-right:6px;vertical-align:middle"><path d="M20 6L9 17l-5-5"/></svg>
                    Crear ticket
                </button>
                <a href="<?= url('mis_tickets.php') ?>" class="btn btn-outline">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="margin-right:6px;vertical-align:middle"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                    Cancelar
                </a>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // Priority picker
    var picker = document.getElementById('priorityPicker');
    if (picker) {
        var options = picker.querySelectorAll('.priority-option');
        options.forEach(function(opt) {
            opt.addEventListener('click', function() {
                options.forEach(function(o) { o.classList.remove('selected'); });
                this.classList.add('selected');
                var radio = this.querySelector('input[type="radio"]');
                if (radio) radio.checked = true;
            });
        });
    }

    // Base de Conocimientos - Búsqueda Predictiva
    var kbInput = document.getElementById('kbSearchInput');
    var kbResults = document.getElementById('kbResults');
    if (kbInput && kbResults) {
        var debounceTimer;
        kbInput.addEventListener('input', function() {
            clearTimeout(debounceTimer);
            var q = this.value.trim();
            if (q.length < 2) {
                kbResults.style.display = 'none';
                kbResults.innerHTML = '';
                return;
            }
            debounceTimer = setTimeout(function() {
                fetch(window.location.pathname + '?q=' + encodeURIComponent(q), {
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                })
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    kbResults.innerHTML = '';
                    if (data.articulos && data.articulos.length > 0) {
                        data.articulos.forEach(function(art) {
                            var item = document.createElement('div');
                            item.className = 'kb-result-item';
                            var title = document.createElement('div');
                            title.className = 'kb-result-title';
                            title.textContent = art.titulo;
                            var excerpt = document.createElement('div');
                            excerpt.className = 'kb-result-excerpt';
                            excerpt.textContent = art.excerpt + '...';
                            item.appendChild(title);
                            item.appendChild(excerpt);
                            (function (id) {
                                item.addEventListener('click', function () {
                                    window.open(window.BASE_URL + '/ver_articulo.php?id=' + id, '_blank');
                                });
                            })(art.id);
                            kbResults.appendChild(item);
                        });
                        kbResults.style.display = 'flex';
                    } else {
                        kbResults.innerHTML = '<div class="kb-no-results">No encontramos artículos relacionados. Puedes continuar con tu ticket.</div>';
                        kbResults.style.display = 'flex';
                    }
                })
                .catch(function() {
                    kbResults.style.display = 'none';
                });
            }, 400);
        });
    }
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>


