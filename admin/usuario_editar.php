<?php
require_once __DIR__ . '/../includes/auth_check.php';
require_once __DIR__ . '/../conexion.php';
requiereRol(['admin']);

$pdo = obtenerConexion();
$error = '';
$success = '';

function invalidarSesionEditada(PDO $pdo, bool $esNuevo, int $usuarioId, bool $cambioPassword, string $rolNuevo, ?string $rolOriginal): void
{
    if ($esNuevo || (!$cambioPassword && $rolNuevo === $rolOriginal)) {
        return;
    }

    invalidarSesionesUsuario($pdo, $usuarioId);

    if ($usuarioId === (int) ($_SESSION['usuario_id'] ?? 0)) {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        redirect('login.php?changed=1');
        exit;
    }
}

$editar_id = (int) ($_GET['id'] ?? 0);
$es_nuevo = $editar_id === 0;
$page_title = $es_nuevo ? 'Nuevo usuario' : 'Editar usuario';
$rolOriginal = null;

$nombre = '';
$email  = '';
$rol    = 'cliente';

if (!$es_nuevo) {
    $stmt = $pdo->prepare('SELECT nombre, email, rol FROM usuarios WHERE id = :id');
    $stmt->execute([':id' => $editar_id]);
    $usuario = $stmt->fetch();
    if (!$usuario) {
        redirect('admin/usuarios.php');
        exit;
    }
    $nombre = $usuario['nombre'];
    $email  = $usuario['email'];
    $rol    = $usuario['rol'];
    $rolOriginal = $usuario['rol'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validarTokenCSRF($_POST['csrf_token'] ?? '')) {
        $error = 'Token de seguridad invalido.';
    } else {
        $nombre = trim($_POST['nombre'] ?? '');
        $email  = trim($_POST['email'] ?? '');
        $rol    = $_POST['rol'] ?? 'cliente';
        $password = $_POST['password'] ?? '';

        if ($nombre === '' || $email === '') {
            $error = 'El nombre y el correo son obligatorios.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Formato de correo invalido.';
        } elseif (!in_array($rol, ['cliente', 'soporte', 'admin'], true)) {
            $error = 'Rol invalido.';
        } elseif ($es_nuevo && $password === '') {
            $error = 'La contrasena es obligatoria para nuevos usuarios.';
        } elseif ($password !== '' && !validarPoliticaPassword($password)) {
            $error = mensajePoliticaPassword();
        } else {
            // Verificar email unico
            $dup = $pdo->prepare('SELECT id FROM usuarios WHERE email = :email' . ($es_nuevo ? '' : ' AND id != :id') . ' LIMIT 1');
            $params = [':email' => $email];
            if (!$es_nuevo) $params[':id'] = $editar_id;
            $dup->execute($params);
            if ($dup->fetch()) {
                $error = 'El correo ya esta registrado.';
            } elseif (!$es_nuevo && $rol !== 'admin') {
                $rolStmt = $pdo->prepare('SELECT rol FROM usuarios WHERE id = :id');
                $rolStmt->execute([':id' => $editar_id]);
                $rolActual = $rolStmt->fetchColumn();
                $adminsActivos = (int) $pdo->query("SELECT COUNT(*) FROM usuarios WHERE rol = 'admin' AND activo = 1")->fetchColumn();
                if ($rolActual === 'admin' && $adminsActivos <= 1) {
                    $error = 'No puedes degradar al ultimo administrador activo.';
                } else {
                    try {
                        if ($es_nuevo) {
                            $hash = password_hash($password, PASSWORD_DEFAULT);
                            $ins = $pdo->prepare('INSERT INTO usuarios (nombre, email, password, rol) VALUES (:nombre, :email, :password, :rol)');
                            $ins->execute([':nombre' => $nombre, ':email' => $email, ':password' => $hash, ':rol' => $rol]);
                            $_SESSION['success_message'] = 'Usuario creado correctamente.';
                        } else {
                            if ($password !== '') {
                                $hash = password_hash($password, PASSWORD_DEFAULT);
                                $upd = $pdo->prepare('UPDATE usuarios SET nombre = :nombre, email = :email, password = :password, rol = :rol WHERE id = :id');
                                $upd->execute([':nombre' => $nombre, ':email' => $email, ':password' => $hash, ':rol' => $rol, ':id' => $editar_id]);
                            } else {
                                $upd = $pdo->prepare('UPDATE usuarios SET nombre = :nombre, email = :email, rol = :rol WHERE id = :id');
                                $upd->execute([':nombre' => $nombre, ':email' => $email, ':rol' => $rol, ':id' => $editar_id]);
                            }
                            invalidarSesionEditada($pdo, $es_nuevo, $editar_id, $password !== '', $rol, $rolOriginal);
                            $_SESSION['success_message'] = 'Usuario actualizado correctamente.';
                        }
                        redirect('admin/usuarios.php');
                        exit;
                    } catch (PDOException $e) {
                        error_log('Error al guardar usuario: ' . $e->getMessage());
                        $error = 'Error al guardar. Intente mas tarde.';
                    }
                }
            } else {
                try {
                    if ($es_nuevo) {
                        $hash = password_hash($password, PASSWORD_DEFAULT);
                        $ins = $pdo->prepare('INSERT INTO usuarios (nombre, email, password, rol) VALUES (:nombre, :email, :password, :rol)');
                        $ins->execute([':nombre' => $nombre, ':email' => $email, ':password' => $hash, ':rol' => $rol]);
                        $_SESSION['success_message'] = 'Usuario creado correctamente.';
                    } else {
                        if ($password !== '') {
                            $hash = password_hash($password, PASSWORD_DEFAULT);
                            $upd = $pdo->prepare('UPDATE usuarios SET nombre = :nombre, email = :email, password = :password, rol = :rol WHERE id = :id');
                            $upd->execute([':nombre' => $nombre, ':email' => $email, ':password' => $hash, ':rol' => $rol, ':id' => $editar_id]);
                        } else {
                            $upd = $pdo->prepare('UPDATE usuarios SET nombre = :nombre, email = :email, rol = :rol WHERE id = :id');
                            $upd->execute([':nombre' => $nombre, ':email' => $email, ':rol' => $rol, ':id' => $editar_id]);
                        }
                        invalidarSesionEditada($pdo, $es_nuevo, $editar_id, $password !== '', $rol, $rolOriginal);
                        $_SESSION['success_message'] = 'Usuario actualizado correctamente.';
                    }
                    redirect('admin/usuarios.php');
                    exit;
                } catch (PDOException $e) {
                    error_log('Error al guardar usuario: ' . $e->getMessage());
                    $error = 'Error al guardar. Intente mas tarde.';
                }
            }
        }
    }
}

$csrf_token = generarTokenCSRF();
?>
<?php require_once __DIR__ . '/../includes/header.php'; ?>

<div class="page-header">
    <span class="page-kicker">Administración</span>
    <h1><?= $es_nuevo ? 'Nuevo usuario' : 'Editar usuario' ?></h1>
    <p><?= $es_nuevo ? 'Crea una nueva cuenta en el sistema.' : 'Modifica los datos y permisos de la cuenta.' ?></p>
</div>

<div class="card" style="max-width:520px">
    <div class="card-header">
        <h3><?= $es_nuevo ? 'Datos del nuevo usuario' : 'Datos del usuario' ?></h3>
    </div>
    <div class="card-body">
        <?php if ($error !== ''): ?>
            <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <form method="post" action="">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">

            <div class="form-group">
                <label for="nombre">Nombre completo</label>
                <input type="text" id="nombre" name="nombre" class="form-control" required value="<?= htmlspecialchars($nombre) ?>">
            </div>

            <div class="form-group">
                <label for="email">Correo electrónico</label>
                <input type="email" id="email" name="email" class="form-control" required value="<?= htmlspecialchars($email) ?>">
            </div>

            <div class="form-group">
                <label for="rol">Rol</label>
                <select id="rol" name="rol" class="form-control">
                    <option value="cliente" <?= $rol === 'cliente' ? 'selected' : '' ?>>Cliente</option>
                    <option value="soporte" <?= $rol === 'soporte' ? 'selected' : '' ?>>Soporte</option>
                    <option value="admin" <?= $rol === 'admin' ? 'selected' : '' ?>>Admin</option>
                </select>
            </div>

            <div class="form-group">
                <label for="password">Contraseña <?= $es_nuevo ? '' : '<span class="text-muted">(dejar vacío para mantener)</span>' ?></label>
                <div class="password-field">
                    <input type="password" id="password" name="password" class="form-control" placeholder="<?= $es_nuevo ? 'Entre 8 y 72 caracteres' : 'Nueva contraseña (opcional)' ?>" <?= $es_nuevo ? 'required' : '' ?> minlength="8" maxlength="72" autocomplete="new-password">
                    <button type="button" class="password-toggle" data-password-toggle aria-label="Mostrar contraseña" aria-pressed="false">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                </div>
            </div>

            <div class="form-actions">
                <button type="submit" class="btn btn-primary"><?= $es_nuevo ? 'Crear usuario' : 'Guardar cambios' ?></button>
                <a href="<?= url('admin/usuarios.php') ?>" class="btn btn-outline">Cancelar</a>
            </div>
        </form>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
