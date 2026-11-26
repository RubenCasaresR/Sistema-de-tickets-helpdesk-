<?php
// Puente SSO Fase 1: intranet → Helpdesk (pestaña nueva, ?sso=token HMAC).
// Replica el login normal: session_regenerate_id + session_token nuevo en BD
// (single-session se mantiene: si había otra sesión viva, queda expulsada).
// Login directo con password intacto. BASE_URL ya viene de .env (sin cambios).
// Usuarios nuevos se crean como cliente activo (fuente confiable = intranet).

function helpdeskTryIntranetSSO(): bool
{
    if (!empty($_SESSION['logged_in']) && $_SESSION['logged_in'] === true) return true;
    $token = $_GET['sso'] ?? '';
    if (!is_string($token) || $token === '' || strlen($token) > 4096) return false;
    $ssoFile = dirname(__DIR__, 2) . '/interfaz_intranet/src/SSO.php';
    if (!is_file($ssoFile) || !function_exists('obtenerConexion')) return false;
    require_once $ssoFile;
    try {
        $secreto = (string) SSO::secret();
    } catch (Throwable $e) {
        error_log('SSO helpdesk deshabilitado: secreto no disponible.');
        return false;
    }
    if ($secreto === '' || $secreto === 'dev-only-change-me' || strlen($secreto) < 32) {
        error_log('SSO helpdesk deshabilitado: secreto no configurado o inseguro.');
        return false;
    }
    $u = SSO::verify($token);
    if (!$u) return false;
    try {
        $pdo = obtenerConexion();
        $hasActivo = false;
        try {
            $hasActivo = (bool)$pdo->query("SHOW COLUMNS FROM usuarios LIKE 'activo'")->fetch();
        } catch (PDOException $e) { /* compat pre-migración */
        }
        $cols = 'id, nombre, email, rol' . ($hasActivo ? ', activo' : '');
        $st = $pdo->prepare("SELECT {$cols} FROM usuarios WHERE email = :email LIMIT 1");
        $st->execute([':email' => $u['email']]);
        $row = $st->fetch();
        if ($row) {
            if ($hasActivo && empty($row['activo'])) return false; // pendiente de aprobación
        } else {
            // Alta espejo de register.php, pero activa (viene de intranet autenticada)
            $hash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
            if ($hasActivo) {
                $ins = $pdo->prepare('INSERT INTO usuarios (nombre, email, password, rol, activo) VALUES (:n, :e, :p, :r, 1)');
            } else {
                $ins = $pdo->prepare('INSERT INTO usuarios (nombre, email, password, rol) VALUES (:n, :e, :p, :r)');
            }
            $ins->execute([
                ':n' => $u['name'] !== '' ? $u['name'] : $u['email'],
                ':e' => $u['email'],
                ':p' => $hash,
                ':r' => 'cliente',
            ]);
            $row = ['id' => (int)$pdo->lastInsertId(), 'nombre' => $u['name'] !== '' ? $u['name'] : $u['email'], 'email' => $u['email'], 'rol' => 'cliente'];
        }
        session_regenerate_id(true);
        $sessionToken = bin2hex(random_bytes(32));
        $pdo->prepare('UPDATE usuarios SET session_token = :token WHERE id = :id')
            ->execute([':token' => $sessionToken, ':id' => $row['id']]);
        $_SESSION['logged_in'] = true;
        $_SESSION['usuario_id'] = (int)$row['id'];
        $_SESSION['nombre'] = $row['nombre'];
        $_SESSION['email'] = $row['email'];
        $_SESSION['rol'] = $row['rol'];
        $_SESSION['session_token'] = $sessionToken;
        $_SESSION['sso_intranet'] = $u['email'];
        if (function_exists('regenerarTokenCSRF')) {
            regenerarTokenCSRF();
        }
        return true;
    } catch (Throwable $e) {
        error_log('SSO helpdesk error: ' . $e->getMessage());
        return false;
    }
}
