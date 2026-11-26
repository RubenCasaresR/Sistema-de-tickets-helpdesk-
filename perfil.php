<?php
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/conexion.php';
requiereAutenticacion();

$pdo = obtenerConexion();
$usuario_id = (int) $_SESSION['usuario_id'];

$error   = '';
$success = '';

$stmt = $pdo->prepare('SELECT nombre, email FROM usuarios WHERE id = :id');
$stmt->execute([':id' => $usuario_id]);
$usuario = $stmt->fetch();

if (!$usuario) {
    redirect('logout.php');
    exit;
}

$nombre = $usuario['nombre'];
$email  = $usuario['email'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validarTokenCSRF($_POST['csrf_token'] ?? '')) {
        $error = 'Token de seguridad invalido.';
    } else {
        $nombre_nuevo   = trim($_POST['nombre'] ?? '');
        $email_nuevo    = trim($_POST['email'] ?? '');
        $pass_actual    = $_POST['password_actual'] ?? '';
        $pass_nueva     = $_POST['password_nueva'] ?? '';
        $pass_confirmar = $_POST['password_confirmar'] ?? '';

        if ($nombre_nuevo === '' || $email_nuevo === '') {
            $error = 'El nombre y el correo son obligatorios.';
        } elseif (!filter_var($email_nuevo, FILTER_VALIDATE_EMAIL)) {
            $error = 'El formato del correo electronico no es valido.';
        } elseif ($pass_actual === '') {
            $error = 'Debes ingresar tu contrasena actual para guardar cambios.';
        } elseif (!verificarRateLimit('password_verify', (string) $usuario_id, 5, 15)) {
            $error = 'Demasiados intentos. Intenta de nuevo en 15 minutos.';
        } else {
            $check = $pdo->prepare('SELECT password FROM usuarios WHERE id = :id');
            $check->execute([':id' => $usuario_id]);
            $row = $check->fetch();

            if (!password_verify($pass_actual, $row['password'])) {
                registrarIntentoFallido('', 'password_verify');
                $error = 'La contrasena actual no es correcta.';
            } else {
                $dup = $pdo->prepare('SELECT id FROM usuarios WHERE email = :email AND id != :id LIMIT 1');
                $dup->execute([':email' => $email_nuevo, ':id' => $usuario_id]);
                if ($dup->fetch()) {
                    $error = 'El correo electronico ya esta registrado por otro usuario.';
                } elseif ($pass_nueva !== '' && !validarPoliticaPassword($pass_nueva)) {
                    $error = mensajePoliticaPassword();
                } elseif ($pass_nueva !== '' && $pass_nueva !== $pass_confirmar) {
                    $error = 'Las contrasenas nuevas no coinciden.';
                } else {
                    try {
                        if ($pass_nueva !== '') {
                            $hash = password_hash($pass_nueva, PASSWORD_DEFAULT);
                            $nuevoToken = bin2hex(random_bytes(32));
                            $upd = $pdo->prepare('UPDATE usuarios SET nombre = :nombre, email = :email, password = :password, session_token = :token WHERE id = :id');
                            $upd->execute([':nombre' => $nombre_nuevo, ':email' => $email_nuevo, ':password' => $hash, ':token' => $nuevoToken, ':id' => $usuario_id]);
                            session_regenerate_id(true);
                            $_SESSION['session_token'] = $nuevoToken;
                            regenerarTokenCSRF();
                        } else {
                            $upd = $pdo->prepare('UPDATE usuarios SET nombre = :nombre, email = :email WHERE id = :id');
                            $upd->execute([':nombre' => $nombre_nuevo, ':email' => $email_nuevo, ':id' => $usuario_id]);
                        }
                        $_SESSION['nombre'] = $nombre_nuevo;
                        $_SESSION['email']  = $email_nuevo;
                        $success = 'Perfil actualizado correctamente.';
                        $nombre  = $nombre_nuevo;
                        $email   = $email_nuevo;
                    } catch (PDOException $e) {
                        error_log('Error al actualizar perfil: ' . $e->getMessage());
                        $error = 'Error al guardar los cambios. Intente mas tarde.';
                    }
                }
            }
        }
    }
}
$csrf_token = generarTokenCSRF();
$page_title = 'Mi perfil';
?>
<?php require_once __DIR__ . '/includes/header.php'; ?>

<div class="page-header">
    <span class="page-kicker">Cuenta</span>
    <h1>Mi perfil</h1>
    <p>Administra tu información personal y tu contraseña.</p>
</div>

<div class="card" style="max-width:560px">
    <div class="card-header">
        <h3>Datos de la cuenta</h3>
    </div>
    <div class="card-body">
        <?php if ($error !== ''): ?>
            <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        <?php if ($success !== ''): ?>
            <div class="alert alert-success"><?= htmlspecialchars($success) ?></div>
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

            <hr style="border:none;border-top:1px solid var(--hd-border);margin:24px 0">

            <p class="text-muted text-small mb-4">Ingresa tu contraseña actual para guardar cambios. Si deseas cambiarla, completa los campos siguientes.</p>

            <div class="form-group">
                <label for="password_actual">Contraseña actual</label>
                <div class="password-field">
                    <input type="password" id="password_actual" name="password_actual" class="form-control" required placeholder="Requerida para guardar cambios" autocomplete="current-password">
                    <button type="button" class="password-toggle" data-password-toggle aria-label="Mostrar contraseña" aria-pressed="false">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                </div>
            </div>

            <div class="form-group">
                <label for="password_nueva">Nueva contraseña <span class="text-muted">(opcional)</span></label>
                <div class="password-field">
                    <input type="password" id="password_nueva" name="password_nueva" class="form-control" placeholder="Entre 8 y 72 caracteres" minlength="8" maxlength="72" autocomplete="new-password">
                    <button type="button" class="password-toggle" data-password-toggle aria-label="Mostrar contraseña" aria-pressed="false">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                </div>
            </div>

            <div class="form-group">
                <label for="password_confirmar">Confirmar nueva contraseña</label>
                <div class="password-field">
                    <input type="password" id="password_confirmar" name="password_confirmar" class="form-control" placeholder="Repite la nueva contraseña" minlength="8" maxlength="72" autocomplete="new-password">
                    <button type="button" class="password-toggle" data-password-toggle aria-label="Mostrar contraseña" aria-pressed="false">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                </div>
            </div>

            <div class="form-actions">
                <button type="submit" class="btn btn-primary">Guardar cambios</button>
                <a href="javascript:history.back()" class="btn btn-outline">Cancelar</a>
            </div>
        </form>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
