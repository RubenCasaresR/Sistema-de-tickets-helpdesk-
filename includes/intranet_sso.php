<?php
// Puente SSO Fase 1: intranet → Helpdesk (pestaña nueva, ?sso=token HMAC).
// Replica el login normal: session_regenerate_id + session_token nuevo en BD
// (single-session se mantiene: si había otra sesión viva, queda expulsada).
// Login directo con password intacto. BASE_URL ya viene de .env (sin cambios).
// Usuarios nuevos se crean como cliente activo (fuente confiable = intranet).

function helpdeskSsoReplayPath(): string
{
    $configured = getenv('SSO_REPLAY_PATH');
    if (is_string($configured) && trim($configured) !== '') {
        return rtrim($configured, '\\/');
    }
    $uploads = defined('UPLOAD_PATH') ? UPLOAD_PATH : dirname(__DIR__) . '/storage/uploads';
    return rtrim(dirname($uploads), '\\/') . DIRECTORY_SEPARATOR . 'sso_replay';
}

function helpdeskSsoTokenExpiry(string $token): int
{
    $parts = explode('.', $token, 2);
    if (count($parts) !== 2) return time() + 300;
    $encoded = strtr($parts[0], '-_', '+/');
    $encoded .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);
    $payload = base64_decode($encoded, true);
    if ($payload === false) return time() + 300;
    $fields = explode('|', $payload, 4);
    $expiresAt = (int) ($fields[3] ?? 0);
    return $expiresAt > time() ? $expiresAt + 60 : time() + 300;
}

function helpdeskSsoReplayConsume(string $token, int $expiresAt): bool
{
    $dir = helpdeskSsoReplayPath();
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
        error_log('SSO helpdesk deshabilitado: no se pudo crear el almacen de tokens.');
        return false;
    }
    $path = $dir . DIRECTORY_SEPARATOR . hash('sha256', $token);
    $handle = @fopen($path, 'x');
    if ($handle === false) {
        if (is_file($path)) {
            error_log('SSO helpdesk rechazado: token ya utilizado.');
        } else {
            error_log('SSO helpdesk deshabilitado: no se pudo registrar el token.');
        }
        return false;
    }
    @fwrite($handle, (string) $expiresAt);
    @fclose($handle);
    @chmod($path, 0600);
    if (mt_rand(1, 100) === 1) {
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            $storedExpiry = (int) @file_get_contents($file);
            if ($storedExpiry > 0 && $storedExpiry < time() - 3600) {
                @unlink($file);
            }
        }
    }
    return true;
}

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
    if (!helpdeskSsoReplayConsume($token, helpdeskSsoTokenExpiry($token))) return false;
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
        error_log('SSO helpdesk error: fallo interno al completar la autenticacion.');
        return false;
    }
}
