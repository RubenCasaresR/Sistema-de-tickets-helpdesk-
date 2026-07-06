<?php
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/conexion.php';
requiereAutenticacion();

header('Content-Type: application/json');

$pdo = obtenerConexion();
$ticket_id = (int) ($_GET['id'] ?? 0);
$since = $_GET['since'] ?? '';

if ($ticket_id <= 0) {
    echo json_encode(['comments' => []]);
    exit;
}

$is_staff = in_array($_SESSION['rol'], ['soporte', 'admin'], true);

// Obtener comentarios posteriores a la marca de tiempo
$params = [':ticket_id' => $ticket_id];
$sql = '
    SELECT c.*, u.nombre, u.rol
    FROM comentarios_ticket c
    JOIN usuarios u ON u.id = c.usuario_id
    WHERE c.ticket_id = :ticket_id' . ($is_staff ? '' : ' AND c.es_interna = 0');

if ($since !== '') {
    $sql .= ' AND c.fecha > :since';
    $params[':since'] = $since;
}

$sql .= ' ORDER BY c.fecha ASC';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$comentarios = $stmt->fetchAll();

$result = [];
foreach ($comentarios as $com) {
    ob_start();
    ?>
    <div class="comment slide-down<?= (int) $com['usuario_id'] === (int) ($_GET['asignado_id'] ?? 0) ? ' assigned' : '' ?><?= !empty($com['es_interna']) ? ' is-interna' : '' ?>">
        <div class="comment-avatar <?= $com['rol'] === 'admin' ? 'admin' : ($com['rol'] === 'soporte' ? 'staff' : '') ?>">
            <?= htmlspecialchars(strtoupper(substr($com['nombre'], 0, 2))) ?>
        </div>
        <div class="comment-body">
            <div class="comment-meta">
                <span class="comment-author"><?= htmlspecialchars($com['nombre']) ?></span>
                <span class="comment-role-badge <?= $com['rol'] !== 'cliente' ? 'staff' : '' ?>">
                    <?= htmlspecialchars($com['rol']) ?>
                </span>
                <?php if (!empty($com['es_interna'])): ?>
                    <span class="comment-role-badge" style="background:#dc2626;color:#fff">Interna</span>
                <?php endif; ?>
                <span class="comment-date"><?= htmlspecialchars(date('d/m/Y H:i', strtotime($com['fecha']))) ?></span>
            </div>
            <div class="comment-text"><?= sanitizarDescripcion($com['mensaje']) ?></div>
        </div>
    </div>
    <?php
    $html = ob_get_clean();
    $result[] = [
        'id' => (int) $com['id'],
        'fecha' => $com['fecha'],
        'html' => $html,
        'es_interna' => !empty($com['es_interna']),
    ];
}

echo json_encode(['comments' => $result]);
