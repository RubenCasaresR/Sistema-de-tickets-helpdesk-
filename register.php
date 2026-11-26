<?php
require_once __DIR__ . '/includes/auth_check.php';

if (isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true) {
    if ($_SESSION['rol'] === 'cliente') {
        header('Location: ' . url('mis_tickets.php'));
    } else {
        header('Location: ' . url('panel_admin.php'));
    }
    exit;
}

require_once __DIR__ . '/conexion.php';

$error   = '';
$success = '';
$nombre  = '';
$email   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    if (!is_string($csrfToken)) {
        $csrfToken = '';
    }

    if (!verificarRateLimit('register', $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', 5, 60)) {
        $error = 'Demasiados intentos. Intenta de nuevo en una hora.';
    } elseif (!validarTokenCSRF($csrfToken)) {
        $error = 'Token de seguridad invalido.';
    } else {
        $nombre  = is_string($_POST['nombre'] ?? null) ? trim($_POST['nombre']) : '';
        $email   = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
        $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        $confirmar = is_string($_POST['confirmar_password'] ?? null) ? $_POST['confirmar_password'] : '';
        $nombreLongitud = function_exists('mb_strlen') ? mb_strlen($nombre, 'UTF-8') : strlen($nombre);

        if ($nombre === '' || $email === '' || $password === '' || $confirmar === '') {
            $error = 'Todos los campos son obligatorios.';
        } elseif ($nombreLongitud > 100) {
            $error = 'El nombre no puede superar los 100 caracteres.';
        } elseif (strlen($email) > 255) {
            $error = 'El correo electronico no puede superar los 255 caracteres.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'El formato del correo electronico no es valido.';
        } elseif (!validarPoliticaPassword($password)) {
            $error = mensajePoliticaPassword();
        } elseif ($password !== $confirmar) {
            $error = 'Las contrasenas no coinciden.';
        } else {
            try {
                $pdo = obtenerConexion();

                $hash = password_hash($password, PASSWORD_DEFAULT);

                // Check if 'activo' column exists (pre-migration compat)
                $hasActivo = false;
                try {
                    $colCheck = $pdo->query("SHOW COLUMNS FROM usuarios LIKE 'activo'");
                    $hasActivo = (bool) $colCheck->fetch();
                } catch (PDOException $e) {
                    $hasActivo = false;
                }

                $check = $pdo->prepare('SELECT id FROM usuarios WHERE email = :email LIMIT 1');
                $check->execute([':email' => $email]);

                if (!$check->fetch()) {
                    if ($hasActivo) {
                        $stmt = $pdo->prepare('INSERT INTO usuarios (nombre, email, password, rol, activo) VALUES (:nombre, :email, :password, :rol, 0)');
                    } else {
                        $stmt = $pdo->prepare('INSERT INTO usuarios (nombre, email, password, rol) VALUES (:nombre, :email, :password, :rol)');
                    }
                    $stmt->execute([
                        ':nombre'   => $nombre,
                        ':email'    => $email,
                        ':password' => $hash,
                        ':rol'      => 'cliente',
                    ]);
                }

                $success = $hasActivo
                    ? 'Cuenta creada exitosamente. Ahora un administrador debe aprobar tu registro antes de que puedas iniciar sesion.'
                    : 'Cuenta creada exitosamente. Ahora puedes iniciar sesion.';
                $nombre  = '';
                $email   = '';
            } catch (PDOException $e) {
                error_log('Error en registro: ' . $e->getMessage());
                $error = 'Error interno del servidor. Intente mas tarde.';
            }
        }
    }
}
$csrf_token = generarTokenCSRF();
$page_title = 'Registro';
?>
<?php $body_class = 'auth-body'; ?>
<?php require_once __DIR__ . '/includes/header.php'; ?>

<div class="auth-page">
    <div class="auth-shell">
        <section class="auth-brand" aria-label="HelpDesk">
            <div class="sidebar-brand" style="min-height:0;padding:0;border:0">
                <span class="brand-mark" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/><path d="M9 10h.01M12 10h.01M15 10h.01"/></svg>
                </span>
                <span class="brand-copy">
                    <strong>HelpDesk</strong>
                    <span>Centro de soporte</span>
                </span>
            </div>
            <div class="auth-brand-copy">
                <span class="auth-eyebrow">Soporte que resuelve</span>
                <h2>Tu solicitud, en las mejores manos.</h2>
                <p>Crea tu cuenta para abrir tickets, seguir avances y conversar directamente con el equipo de soporte.</p>
                <ul class="auth-benefits">
                    <li><span class="benefit-check" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg></span>Historial de cada solicitud</li>
                    <li><span class="benefit-check" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg></span>Respuestas y archivos compartidos</li>
                    <li><span class="benefit-check" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg></span>Seguimiento transparente</li>
                </ul>
            </div>
            <div class="auth-brand-foot">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                Acceso protegido y sesiones aisladas
            </div>
        </section>
        <section class="auth-card">
            <span class="auth-logo" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg>
            </span>
            <h1>Crea tu cuenta</h1>
            <p class="auth-subtitle">Regístrate como cliente para abrir y seguir tus tickets.</p>

            <?php if ($error !== ''): ?>
                <div class="alert alert-danger" role="alert"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>
            <?php if ($success !== ''): ?>
                <div class="alert alert-success" role="status"><?= htmlspecialchars($success) ?></div>
            <?php endif; ?>

            <form method="post" action="">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                <div class="form-group">
                    <label for="nombre">Nombre completo</label>
                    <input type="text" id="nombre" name="nombre" class="form-control" placeholder="Tu nombre" required value="<?= htmlspecialchars($nombre) ?>">
                </div>
                <div class="form-group">
                    <label for="email">Correo electrónico</label>
                    <input type="email" id="email" name="email" class="form-control" placeholder="tu@correo.com" required value="<?= htmlspecialchars($email) ?>">
                </div>
                <div class="form-group">
                    <label for="password">Contraseña</label>
                    <div class="password-field">
                        <input type="password" id="password" name="password" class="form-control" placeholder="Entre 8 y 72 caracteres" required minlength="8" maxlength="72">
                        <button type="button" class="password-toggle" data-password-toggle aria-label="Mostrar contraseña" aria-pressed="false">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                        </button>
                    </div>
                </div>
                <div class="form-group">
                    <label for="confirmar_password">Confirmar contraseña</label>
                    <div class="password-field">
                        <input type="password" id="confirmar_password" name="confirmar_password" class="form-control" placeholder="Repite la contraseña" required minlength="8" maxlength="72">
                        <button type="button" class="password-toggle" data-password-toggle aria-label="Mostrar contraseña" aria-pressed="false">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                        </button>
                    </div>
                </div>
                <button type="submit" class="btn btn-primary btn-block">Crear cuenta</button>
            </form>

            <div class="auth-links">
                ¿Ya tienes cuenta? <a href="<?= url('login.php') ?>">Inicia sesión</a>
            </div>
        </section>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

