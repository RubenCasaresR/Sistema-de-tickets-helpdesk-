<?php
require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../conexion.php';
requiereRol(['admin']);

$pdo = obtenerConexion();
$error = '';
$success = '';

if (isset($_SESSION['success_message'])) {
    $success = $_SESSION['success_message'];
    unset($_SESSION['success_message']);
}

// Aprobar usuario (only if 'activo' column exists)
$hasActivo = false;
try {
    $colCheck = $pdo->query("SHOW COLUMNS FROM usuarios LIKE 'activo'");
    $hasActivo = (bool) $colCheck->fetch();
} catch (PDOException $e) {
    $hasActivo = false;
}

if ($hasActivo && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['aprobar_id'])) {
    $csrf_token = $_POST['csrf_token'] ?? '';
    $aprobar_id = (int) $_POST['aprobar_id'];
    if (validarTokenCSRF($csrf_token) && $aprobar_id > 0) {
        $pdo->prepare('UPDATE usuarios SET activo = 1 WHERE id = :id')->execute([':id' => $aprobar_id]);
        $_SESSION['success_message'] = 'Usuario activado correctamente.';
        redirect('admin/usuarios.php');
        exit;
    }
    $error = 'Token de seguridad invalido.';
}

// Desactivar usuario (baja logica)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['desactivar_id'])) {
    $csrf_token = $_POST['csrf_token'] ?? '';
    $desactivar_id = (int) $_POST['desactivar_id'];

    if (!validarTokenCSRF($csrf_token)) {
        $error = 'Token de seguridad invalido.';
    } elseif ($desactivar_id === (int) $_SESSION['usuario_id']) {
        $error = 'No puedes desactivarte a ti mismo.';
    } else {
        $stmt = $pdo->prepare('SELECT rol, activo FROM usuarios WHERE id = :id');
        $stmt->execute([':id' => $desactivar_id]);
        $target = $stmt->fetch();

        if (!$target) {
            $error = 'Usuario no encontrado.';
        } else {
            $adminActivoCount = (int) $pdo->query("SELECT COUNT(*) FROM usuarios WHERE rol = 'admin' AND activo = 1")->fetchColumn();
            if ($target['rol'] === 'admin' && !empty($target['activo']) && $adminActivoCount <= 1) {
                $error = 'No puedes desactivar al ultimo administrador activo.';
            } else {
                $pdo->prepare('UPDATE usuarios SET activo = 0, session_token = NULL WHERE id = :id')
                    ->execute([':id' => $desactivar_id]);
                $_SESSION['success_message'] = 'Usuario desactivado correctamente.';
                redirect('admin/usuarios.php');
                exit;
            }
        }
    }
}

$selectFields = 'id, nombre, email, rol, fecha_creacion' . ($hasActivo ? ', activo' : '');
$orderPrefix = $hasActivo ? 'activo ASC, ' : '';
$stmt = $pdo->query("SELECT {$selectFields} FROM usuarios ORDER BY {$orderPrefix}fecha_creacion DESC");
$usuarios = $stmt->fetchAll();
$csrf_token = generarTokenCSRF();
$pendientes = $hasActivo ? count(array_filter($usuarios, fn($u) => empty($u['activo']))) : 0;
?>
<?php require_once __DIR__ . '/../includes/header.php'; ?>

<div class="page-header flex-between">
    <div>
        <h1>Usuarios</h1>
        <p>Gestion de cuentas del sistema.</p>
    </div>
    <a href="<?= url('admin/usuario_editar.php') ?>" class="btn btn-primary">+ Nuevo Usuario</a>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>
<?php if ($pendientes > 0): ?>
    <div class="alert alert-info">Hay <strong><?= $pendientes ?></strong> usuario(s) pendiente(s) de aprobacion.</div>
<?php endif; ?>
<?php if ($success !== ''): ?>
    <div class="alert alert-success"><?= htmlspecialchars($success) ?></div>
<?php endif; ?>

<div class="card">
    <div class="card-body" style="padding:0">
        <table class="table">
            <thead>
                <tr>
                    <th>Nombre</th>
                    <th>Email</th>
                    <th>Rol</th>
                    <?php if ($hasActivo): ?><th>Estado</th><?php endif; ?>
                    <th>Registro</th>
                    <th>Acciones</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($usuarios as $u): ?>
                <tr<?php if ($hasActivo): ?> class="<?= empty($u['activo']) ? 'row-pending' : '' ?>"<?php endif; ?>>
                    <td><?= htmlspecialchars($u['nombre']) ?></td>
                    <td><?= htmlspecialchars($u['email']) ?></td>
                    <td><span class="badge badge-<?= $u['rol'] === 'admin' ? 'urgente' : ($u['rol'] === 'soporte' ? 'en_progreso' : 'cerrado') ?>"><?= htmlspecialchars($u['rol']) ?></span></td>
                    <?php if ($hasActivo): ?>
                    <td>
                        <?php if (empty($u['activo'])): ?>
                            <span class="badge badge-cerrado">Pendiente</span>
                        <?php else: ?>
                            <span class="badge badge-resuelto">Activo</span>
                        <?php endif; ?>
                    </td>
                    <?php endif; ?>
                    <td class="text-small text-muted"><?= htmlspecialchars(date('d/m/Y', strtotime($u['fecha_creacion']))) ?></td>
                    <td>
                        <div class="flex gap-2">
                            <?php if ($hasActivo && empty($u['activo'])): ?>
                            <form method="post" action="" style="display:inline">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                                <input type="hidden" name="aprobar_id" value="<?= (int) $u['id'] ?>">
                                <button type="submit" class="btn btn-primary btn-sm">Aprobar</button>
                            </form>
                            <?php endif; ?>
                            <a href="<?= url('admin/usuario_editar.php?id=' . (int) $u['id']) ?>" class="btn btn-outline btn-sm">Editar</a>
                            <?php if ((int) $u['id'] !== (int) $_SESSION['usuario_id']): ?>
                            <form method="post" action="" data-confirm="<?= htmlspecialchars('¿Desactivar a ' . $u['nombre'] . '? El usuario no podrá iniciar sesión ni conservará sesiones activas. Sus tickets, comentarios e historial se conservarán.', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" style="display:inline">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                                <input type="hidden" name="desactivar_id" value="<?= (int) $u['id'] ?>">
                                <button type="submit" class="btn btn-danger btn-sm">Desactivar</button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>

