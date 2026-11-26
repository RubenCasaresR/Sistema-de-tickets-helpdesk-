<?php
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/includes/auth_check.php';

if (isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true) {
    header('Location: ' . url('index.php'));
    exit;
}

$error   = '';
$success = '';
$token   = $_GET['token'] ?? '';
$reset   = null;

if (!is_string($token) || !preg_match('/\A[a-f0-9]{64}\z/', $token)) {
    $token = '';
}

limpiarTokensExpirados();

// Validar token
if ($token === '') {
    $error = 'El enlace es invalido o ha expirado. Solicita un nuevo restablecimiento.';
} else {
    try {
        $pdo = obtenerConexion();
        $tokenHash = hash('sha256', $token);
        $stmt = $pdo->prepare('SELECT id, usuario_id FROM password_resets WHERE token = :token AND usado = 0 AND expira_en > NOW() LIMIT 1');
        $stmt->execute([':token' => $tokenHash]);
        $reset = $stmt->fetch();

        if (!$reset) {
            $error = 'El enlace es invalido o ha expirado. Solicita un nuevo restablecimiento.';
        }
    } catch (PDOException $e) {
        error_log('Error al validar token: ' . $e->getMessage());
        $error = 'Error interno del servidor.';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $reset) {
    if (!verificarRateLimit('password_reset_submit', $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', 5, 15)) {
        $error = 'Demasiados intentos. Intenta de nuevo en 15 minutos.';
        $reset = null;
    } elseif (!validarTokenCSRF($_POST['csrf_token'] ?? '')) {
        $error = 'Token de seguridad invalido.';
    } else {
        $password = $_POST['password'] ?? '';
        $confirmar = $_POST['password_confirmar'] ?? '';

        if (!validarPoliticaPassword($password)) {
            $error = mensajePoliticaPassword();
        } elseif ($password !== $confirmar) {
            $error = 'Las contrasenas no coinciden.';
        } else {
            try {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $pdo->beginTransaction();
                $pdo->prepare('UPDATE usuarios SET password = :password, session_token = NULL WHERE id = :id')->execute([
                    ':password' => $hash,
                    ':id' => $reset['usuario_id'],
                ]);
                $pdo->prepare('UPDATE password_resets SET usado = 1 WHERE usuario_id = :usuario_id AND usado = 0')
                    ->execute([':usuario_id' => $reset['usuario_id']]);
                $pdo->commit();

                session_regenerate_id(true);
                regenerarTokenCSRF();
                $success = 'Contrasena actualizada correctamente. Ahora puedes iniciar sesion.';
                $reset = null;
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Error al restablecer contrasena: ' . $e->getMessage());
                $error = 'Error interno del servidor.';
            }
        }
    }
}
$csrf_token = generarTokenCSRF();
?>
<?php require_once __DIR__ . '/includes/header.php'; ?>

<div class="auth-page">
    <div class="auth-card">
        <h1>Restablecer Contrasena</h1>
        <p class="auth-subtitle">Ingresa tu nueva contrasena.</p>

        <?php if ($error !== ''): ?>
            <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        <?php if ($success !== ''): ?>
            <div class="alert alert-success"><?= htmlspecialchars($success) ?></div>
        <?php endif; ?>

        <?php if ($reset): ?>
        <form method="post" action="?token=<?= htmlspecialchars($token) ?>">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
            <div class="form-group">
                <label for="password">Nueva contrasena</label>
                <input type="password" id="password" name="password" class="form-control" placeholder="Entre 8 y 72 caracteres" required minlength="8" maxlength="72">
            </div>
            <div class="form-group">
                <label for="password_confirmar">Confirmar contrasena</label>
                <input type="password" id="password_confirmar" name="password_confirmar" class="form-control" placeholder="Repite la contrasena" required minlength="8" maxlength="72">
            </div>
            <button type="submit" class="btn btn-primary btn-block">Guardar Nueva Contrasena</button>
        </form>
        <?php endif; ?>

        <div class="auth-links">
            <a href="<?= url('login.php') ?>">Volver al inicio de sesion</a>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

