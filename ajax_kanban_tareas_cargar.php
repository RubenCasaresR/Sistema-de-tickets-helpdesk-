<?php
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/tareas_helper.php';
requiereRol(['soporte', 'admin']);

header('Content-Type: application/json');

$pdo = obtenerConexion();

$estado = $_GET['estado'] ?? '';
$offset = max(0, (int) ($_GET['offset'] ?? 0));
$limit = max(1, min(50, (int) ($_GET['limit'] ?? 10)));

if (!in_array($estado, ['pendiente', 'en_progreso', 'en_revision', 'completada', 'cancelada'], true)) {
    echo json_encode(['html' => '', 'count' => 0, 'has_more' => false]);
    exit;
}

$filtros = ['estado' => $estado];

// Get total count
$total = contarTareas($pdo, $filtros);
$has_more = ($offset + $limit) < $total;

$tareas = obtenerTareas($pdo, $filtros, $limit, $offset);
$all_ids = array_map(fn($t) => (int) $t['id'], $tareas);
$etiquetasPorTarea = obtenerEtiquetasParaTareas($pdo, $all_ids);

ob_start();
foreach ($tareas as $tar):
?>
<div class="task-card" data-task-id="<?= (int) $tar['id'] ?>">
    <div class="task-card-header">
        <div class="task-card-priority badge badge-<?= htmlspecialchars($tar['prioridad']) ?>">
            <?= htmlspecialchars(ucfirst($tar['prioridad'])) ?>
        </div>
        <?php if ($tar['fecha_limite']): ?>
            <span class="task-card-date <?= strtotime($tar['fecha_limite']) < time() && $tar['estado'] !== 'completada' ? 'overdue' : '' ?>">
                <?= htmlspecialchars(date('d/m', strtotime($tar['fecha_limite']))) ?>
            </span>
        <?php endif; ?>
    </div>
    <a href="<?= url('tarea_ver.php?id=' . (int) $tar['id']) ?>" class="task-card-title">
        <?= htmlspecialchars($tar['titulo']) ?>
    </a>
    <div class="task-card-meta">
        <span><?= htmlspecialchars($tar['asignado_nombre'] ?? 'Sin asignar') ?></span>
        <?php if ($tar['ticket_folio']): ?>
            <span class="text-muted" title="<?= htmlspecialchars($tar['ticket_titulo'] ?? '') ?>">[<?= htmlspecialchars(mb_substr($tar['ticket_titulo'] ?? $tar['ticket_folio'], 0, 40)) ?>]</span>
        <?php endif; ?>
    </div>
    <?php
    $tags = $etiquetasPorTarea[(int) $tar['id']] ?? [];
    if (count($tags) > 0):
    ?>
    <div class="task-card-tags">
        <?php foreach (array_slice($tags, 0, 3) as $tag): ?>
            <span class="task-tag-dot" style="background:<?= htmlspecialchars($tag['color']) ?>" title="<?= htmlspecialchars($tag['nombre']) ?>"></span>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>
<?php
endforeach;
$html = ob_get_clean();

echo json_encode([
    'html' => $html,
    'count' => count($tareas),
    'has_more' => $has_more,
    'total' => $total,
]);
