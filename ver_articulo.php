<?php
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/conexion.php';
requiereAutenticacion();

$pdo = obtenerConexion();
$id = (int) ($_GET['id'] ?? 0);
$articulo = null;
if ($id > 0) {
    $stmt = $pdo->prepare('SELECT id, titulo, contenido, fecha_creacion FROM articulos_base WHERE id = :id AND activo = 1');
    $stmt->execute([':id' => $id]);
    $articulo = $stmt->fetch();
}
$page_title = $articulo ? $articulo['titulo'] : 'Articulo no encontrado';
?>
<?php require_once __DIR__ . '/includes/header.php'; ?>
<div class="page-header">
    <h1><?= htmlspecialchars($articulo['titulo'] ?? 'Articulo no encontrado') ?></h1>
</div>
<div class="card">
    <div class="card-body">
        <?php if ($articulo): ?>
            <p class="text-muted text-small"><?= htmlspecialchars(formatearFechaLocal($articulo['fecha_creacion'])) ?></p>
            <div><?= sanitizarDescripcion($articulo['contenido']) ?></div>
        <?php else: ?>
            <p class="text-muted">El articulo no existe o no esta activo.</p>
        <?php endif; ?>
    </div>
</div>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
