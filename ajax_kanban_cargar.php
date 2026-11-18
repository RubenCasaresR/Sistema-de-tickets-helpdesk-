<?php
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/conexion.php';
requiereRol(['soporte', 'admin']);

header('Content-Type: application/json');

$pdo = obtenerConexion();

$estado = $_GET['estado'] ?? '';
$offset = max(0, (int) ($_GET['offset'] ?? 0));
$limit = max(1, min(50, (int) ($_GET['limit'] ?? 10)));

if (!in_array($estado, ['abierto', 'en_progreso', 'resuelto', 'cerrado'], true)) {
    echo json_encode(['html' => '', 'count' => 0, 'has_more' => false]);
    exit;
}

// Build conditions (same filters as panel_admin.php)
$conditions = [];
$params = [];

$filtro_estado = $_GET['filtro_estado'] ?? '';
$filtro_prioridad = $_GET['filtro_prioridad'] ?? '';
$filtro_categoria = (int) ($_GET['filtro_categoria'] ?? 0);
$filtro_q = trim($_GET['filtro_q'] ?? '');

if ($filtro_estado !== '' && in_array($filtro_estado, ['abierto', 'en_progreso', 'resuelto', 'cerrado'], true)) {
    $conditions[] = 't.estado = :filtro_estado';
    $params[':filtro_estado'] = $filtro_estado;
}
if ($filtro_prioridad !== '' && in_array($filtro_prioridad, ['baja', 'media', 'alta', 'urgente'], true)) {
    $conditions[] = 't.prioridad = :filtro_prioridad';
    $params[':filtro_prioridad'] = $filtro_prioridad;
}
if ($filtro_categoria > 0) {
    $conditions[] = 't.categoria_id = :filtro_categoria';
    $params[':filtro_categoria'] = $filtro_categoria;
}
if ($filtro_q !== '') {
    $conditions[] = '(t.folio LIKE :q_folio OR t.titulo LIKE :q_titulo OR t.descripcion LIKE :q_desc OR c.nombre LIKE :q_creador)';
    $params[':q_folio'] = '%' . $filtro_q . '%';
    $params[':q_titulo'] = '%' . $filtro_q . '%';
    $params[':q_desc'] = '%' . $filtro_q . '%';
    $params[':q_creador'] = '%' . $filtro_q . '%';
}

$conditions[] = 't.estado = :estado';
$params[':estado'] = $estado;

$sql = '
    SELECT t.id, t.folio, t.titulo, t.estado, t.prioridad, t.fecha_creacion,
           c.nombre AS creador_nombre,
           a.nombre AS asignado_nombre,
           cat.nombre AS categoria_nombre
    FROM tickets t
    JOIN usuarios c ON c.id = t.creador_id
    LEFT JOIN usuarios a ON a.id = t.asignado_id
    LEFT JOIN categorias cat ON cat.id = t.categoria_id
    WHERE ' . implode(' AND ', $conditions) . '
    ORDER BY FIELD(t.prioridad, \'urgente\', \'alta\', \'media\', \'baja\'),
              t.fecha_creacion DESC
    LIMIT :limit OFFSET :offset
';

$stmt = $pdo->prepare($sql);
foreach ($params as $k => $v) $stmt->bindValue($k, $v);
$stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$tickets = $stmt->fetchAll();

// Check if there are more results
$countSql = 'SELECT COUNT(*) FROM tickets t JOIN usuarios c ON c.id = t.creador_id WHERE ' . implode(' AND ', $conditions);
$countStmt = $pdo->prepare($countSql);
foreach ($params as $k => $v) $countStmt->bindValue($k, $v);
$countStmt->execute();
$total = (int) $countStmt->fetchColumn();
$has_more = ($offset + $limit) < $total;

// Generate HTML
ob_start();
foreach ($tickets as $ticket):
?>
<div class="kanban-card" data-ticket-id="<?= (int) $ticket['id'] ?>">
    <div class="kanban-card-folio"><?= htmlspecialchars($ticket['folio']) ?></div>
    <div class="kanban-card-title">
        <a href="<?= url('ver_ticket.php?id=' . (int) $ticket['id']) ?>" style="color:inherit;text-decoration:none">
            <?= htmlspecialchars($ticket['titulo']) ?>
        </a>
    </div>
    <div class="kanban-card-meta">
        <span><strong>Creador:</strong> <?= htmlspecialchars($ticket['creador_nombre']) ?></span>
        <span><strong>Asignado:</strong> <?= htmlspecialchars($ticket['asignado_nombre'] ?? '—') ?></span>
        <?php if (!empty($ticket['categoria_nombre'])): ?>
            <span class="badge badge-cerrado text-small" style="font-size:0.7rem"><?= htmlspecialchars($ticket['categoria_nombre']) ?></span>
        <?php endif; ?>
        <span class="flex-between">
            <span class="text-small"><?= htmlspecialchars(date('d/m/Y H:i', strtotime($ticket['fecha_creacion']))) ?></span>
            <span class="badge badge-<?= htmlspecialchars($ticket['prioridad']) ?>"><?= htmlspecialchars(ucfirst($ticket['prioridad'])) ?></span>
        </span>
    </div>
</div>
<?php
endforeach;
$html = ob_get_clean();

echo json_encode([
    'html' => $html,
    'count' => count($tickets),
    'has_more' => $has_more,
    'total' => $total,
]);
