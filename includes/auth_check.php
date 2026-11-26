<?php

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/password_policy.php';
require_once __DIR__ . '/security_headers.php';

if (session_status() === PHP_SESSION_NONE) {
    $cookiePath = defined('BASE_URL') && BASE_URL ? rtrim(BASE_URL, '/') . '/' : '/helpdesk/';
    $sessionLifetime = defined('SESSION_LIFETIME') ? (int) SESSION_LIFETIME : 28800;
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params([
        'lifetime' => $sessionLifetime,
        'path' => $cookiePath,
        'domain' => '',
        'secure' => !empty($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
    if (!isset($_SESSION['_created'])) {
        $_SESSION['_created'] = time();
    } elseif (time() - $_SESSION['_created'] > $sessionLifetime) {
        $_SESSION = [];
        session_destroy();
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_start();
        $_SESSION = [];
    }
}

enviarCabecerasSeguridad();

function esPeticionAjax(): bool
{
    return !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
        && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
}

function respuestaNoAutorizado(string $mensaje = 'Sesion expirada o no autorizada.'): never
{
    if (esPeticionAjax()) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => $mensaje]);
        exit;
    }
    redirect('login.php?expired=1');
    exit;
}

function obtenerUsuarioVigente(?PDO $pdo = null, ?int $usuarioId = null, ?string $token = null): ?array
{
    if ($pdo === null) {
        if (!function_exists('obtenerConexion')) {
            return null;
        }
        try {
            $pdo = obtenerConexion();
        } catch (Throwable $e) {
            error_log('Error obteniendo conexion para sesion: ' . $e->getMessage());
            return null;
        }
    }

    if ($usuarioId === null) {
        $usuarioId = (int) ($_SESSION['usuario_id'] ?? 0);
    }
    if ($token === null) {
        $token = $_SESSION['session_token'] ?? null;
    }

    if ($usuarioId <= 0 || !is_string($token) || $token === '') {
        return null;
    }

    try {
        $stmt = $pdo->prepare('SELECT id, nombre, email, rol, activo, session_token FROM usuarios WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $usuarioId]);
        $usuario = $stmt->fetch();
    } catch (PDOException $e) {
        error_log('Error verificando sesion: ' . $e->getMessage());
        return null;
    }

    if (!$usuario) {
        return null;
    }
    if (empty($usuario['activo'])) {
        return null;
    }
    if (!hash_equals((string) $usuario['session_token'], $token)) {
        return null;
    }

    return $usuario;
}

function invalidarSesionesUsuario(PDO $pdo, int $usuarioId): void
{
    $stmt = $pdo->prepare('UPDATE usuarios SET session_token = NULL WHERE id = :id');
    $stmt->execute([':id' => $usuarioId]);
}

function requiereAutenticacion(): void
{
    if (empty($_SESSION['logged_in']) || $_SESSION['logged_in'] !== true) {
        respuestaNoAutorizado('Debes iniciar sesion.');
    }

    if (!function_exists('obtenerConexion')) {
        respuestaNoAutorizado('No se pudo verificar la sesion.');
    }

    try {
        $pdo = obtenerConexion();
    } catch (Throwable $e) {
        error_log('Error de conexion al verificar sesion: ' . $e->getMessage());
        respuestaNoAutorizado('Error al verificar la sesion.');
    }

    $usuario = obtenerUsuarioVigente($pdo);
    if ($usuario === null) {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        respuestaNoAutorizado('Tu sesion ya no es valida.');
    }

    $_SESSION['nombre'] = $usuario['nombre'];
    $_SESSION['email'] = $usuario['email'];
    $_SESSION['rol'] = $usuario['rol'];
}

function requiereRol(array $roles): void
{
    requiereAutenticacion();

    if (!in_array($_SESSION['rol'] ?? '', $roles, true)) {
        if (esPeticionAjax()) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'error' => 'No tienes permisos para esta accion.']);
            exit;
        }
        redirect('index.php');
    }
}

function generarTokenCSRF(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function validarTokenCSRF(string $token): bool
{
    if (empty($_SESSION['csrf_token']) || empty($token)) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

function regenerarTokenCSRF(): void
{
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
