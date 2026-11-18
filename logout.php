<?php
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/conexion.php';

$usuarioId = (int) ($_SESSION['usuario_id'] ?? 0);
$token = $_SESSION['session_token'] ?? null;

if ($usuarioId > 0 && is_string($token) && $token !== '') {
    try {
        $pdo = obtenerConexion();
        $pdo->prepare('UPDATE usuarios SET session_token = NULL WHERE id = :id AND session_token = :token')
            ->execute([':id' => $usuarioId, ':token' => $token]);
    } catch (PDOException $e) {
        error_log('Error al limpiar session_token: ' . $e->getMessage());
    }
}

$userId = (int) ($_SESSION['usuario_id'] ?? 0);

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'],
        $params['domain'],
        $params['secure'],
        $params['httponly']
    );
}

session_destroy();

echo '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>';
echo '<script>';
echo 'try { var uid="' . $userId . '"; for (var i=localStorage.length-1;i>=0;i--){var k=localStorage.key(i); if (k && k.indexOf("draft_"+uid+"_")===0) localStorage.removeItem(k);} } catch(e) {}';
echo 'window.location.href=' . json_encode(url('login.php')) . ';';
echo '</script></body></html>';
exit;
