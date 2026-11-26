<?php
require_once __DIR__ . '/includes/auth_check.php';

// Si ya esta logueado, redirigir segun rol
if (isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true) {
    redirigirPorRol($_SESSION['rol'] ?? '');
    exit;
}

require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/includes/intranet_sso.php';

// Puente SSO Fase 1: si viene de la intranet (?sso=token), entra sin password
if (helpdeskTryIntranetSSO() && !empty($_SESSION['logged_in'])) {
    redirigirPorRol($_SESSION['rol'] ?? '');
    exit;
}

$error = '';
$info = '';
if (isset($_GET['expired'])) {
    $info = 'Tu sesion fue cerrada porque otro usuario inicio sesion con tu cuenta.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validarTokenCSRF($_POST['csrf_token'] ?? '')) {
        $error = 'Token de seguridad invalido.';
    } elseif (!verificarRateLimit('login', $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', 10, 15)) {
        $error = 'Demasiados intentos. Intenta de nuevo en 15 minutos.';
    } else {
        $email    = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';

        if ($email === '' || $password === '') {
            $error = 'Todos los campos son obligatorios.';
        } else {
            try {
                $pdo  = obtenerConexion();
                // Check if 'activo' column exists (pre-migration compat)
                $hasActivo = false;
                try {
                    $colCheck = $pdo->query("SHOW COLUMNS FROM usuarios LIKE 'activo'");
                    $hasActivo = (bool) $colCheck->fetch();
                } catch (PDOException $e) {
                    $hasActivo = false;
                }

                $selectCols = 'id, nombre, email, password, rol' . ($hasActivo ? ', activo' : '');
                $stmt = $pdo->prepare("SELECT {$selectCols} FROM usuarios WHERE email = :email LIMIT 1");
                $stmt->execute([':email' => $email]);
                $usuario = $stmt->fetch();

                if ($usuario && password_verify($password, $usuario['password'])) {
                    if ($hasActivo && empty($usuario['activo'])) {
                        $error = 'Tu cuenta esta pendiente de aprobacion por un administrador.';
                    } else {
                    session_regenerate_id(true);

                    $sessionToken = bin2hex(random_bytes(32));
                    $pdo->prepare('UPDATE usuarios SET session_token = :token WHERE id = :id')
                        ->execute([':token' => $sessionToken, ':id' => $usuario['id']]);

                    $_SESSION['logged_in']     = true;
                    $_SESSION['usuario_id']    = (int) $usuario['id'];
                    $_SESSION['nombre']        = $usuario['nombre'];
                    $_SESSION['email']         = $usuario['email'];
                    $_SESSION['rol']           = $usuario['rol'];
                    $_SESSION['session_token'] = $sessionToken;
                    regenerarTokenCSRF();

                    redirigirPorRol($usuario['rol']);
                        exit;
                    }
                } else {
                    registrarIntentoFallido($email, 'login');
                    $error = 'Credenciales invalidas. Verifica tu email y contrasena.';
                }
            } catch (PDOException $e) {
                error_log('Error en login: ' . $e->getMessage());
                $error = 'Error interno del servidor. Intente mas tarde.';
            }
        }
    }
}

function redirigirPorRol(string $rol): void
{
    if ($rol === 'cliente') {
        header('Location: ' . url('mis_tickets.php'));
    } else {
        header('Location: ' . url('panel_admin.php'));
    }
}
$page_title = 'Iniciar sesión';
$body_class = 'auth-body';
$csrf_token = generarTokenCSRF();
?>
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
                <h2>Un lugar claro para cada solicitud.</h2>
                <p>Centraliza tickets, conversaciones y seguimiento. Tu equipo y tus clientes siempre saben cuál es el siguiente paso.</p>
                <ul class="auth-benefits">
                    <li><span class="benefit-check" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg></span>Seguimiento compartido de cada caso</li>
                    <li><span class="benefit-check" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg></span>Prioridades y SLA visibles</li>
                    <li><span class="benefit-check" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg></span>Historial completo en un solo lugar</li>
                </ul>
            </div>
            <div class="auth-brand-foot">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                Acceso protegido y sesiones aisladas
            </div>
        </section>
        <section class="auth-card">
            <span class="auth-logo" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/><path d="M8 10h.01M12 10h.01M16 10h.01"/></svg>
            </span>
            <h1>Bienvenido de nuevo</h1>
            <p class="auth-subtitle">Inicia sesión para continuar con tu trabajo.</p>

            <?php if ($info !== ''): ?>
                <div class="alert alert-info" role="status"><?= htmlspecialchars($info) ?></div>
            <?php endif; ?>
            <?php if ($error !== ''): ?>
                <div class="alert alert-danger" role="alert"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <form method="post" action="">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                <div class="form-group">
                    <label for="email">Correo electrónico</label>
                    <input type="email" id="email" name="email" class="form-control" placeholder="tu@correo.com" required autocomplete="email">
                </div>
                <div class="form-group">
                    <label for="password">Contraseña</label>
                    <div class="password-field">
                        <input type="password" id="password" name="password" class="form-control" placeholder="Escribe tu contraseña" required autocomplete="current-password">
                        <button type="button" class="password-toggle" data-password-toggle aria-label="Mostrar contraseña" aria-pressed="false">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                        </button>
                    </div>
                </div>
                <button type="submit" class="btn btn-primary btn-block">Iniciar sesión</button>
            </form>

            <div class="auth-links">
                <a href="<?= url('recuperar.php') ?>">¿Olvidaste tu contraseña?</a>
            </div>
            <div class="auth-links">
                ¿No tienes cuenta? <a href="<?= url('register.php') ?>">Regístrate aquí</a>
            </div>
        </section>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

