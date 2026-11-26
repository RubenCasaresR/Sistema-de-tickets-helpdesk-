<?php
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/conexion.php';
requiereAutenticacion();

$id = (int) ($_GET['id'] ?? 0);
if ($id <= 0) {
    http_response_code(400);
    exit;
}

$pdo = obtenerConexion();

$stmt = $pdo->prepare('
    SELECT a.*, t.creador_id AS ticket_creador_id, t.asignado_id
    FROM archivos_ticket a
    JOIN tickets t ON t.id = a.ticket_id
    WHERE a.id = :id
');
$stmt->execute([':id' => $id]);
$archivo = $stmt->fetch();

if (!$archivo) {
    http_response_code(404);
    exit;
}

$ticket_id = (int) $archivo['ticket_id'];

// --- Permission check ---
$usuario_id = (int) $_SESSION['usuario_id'];
$rol = $_SESSION['rol'];

$tiene_acceso = false;

if ($rol === 'admin') {
    $tiene_acceso = true;
} elseif ($rol === 'soporte') {
    $tiene_acceso = true;
} elseif ((int) $archivo['ticket_creador_id'] === $usuario_id) {
    $tiene_acceso = true;
} elseif ((int) $archivo['asignado_id'] === $usuario_id) {
    $tiene_acceso = true;
} elseif ((int) $archivo['usuario_id'] === $usuario_id) {
    $tiene_acceso = true;
}

if (!$tiene_acceso) {
    http_response_code(403);
    echo 'Acceso denegado.';
    exit;
}

// --- Serve file from secure path outside public root ---
$base_dir = realpath(UPLOAD_PATH . '/tickets/' . $ticket_id);
$path = UPLOAD_PATH . '/tickets/' . $ticket_id . '/' . basename($archivo['nombre_archivo']);
$real_path = realpath($path);

if ($base_dir === false || $real_path === false
    || strncmp(strtolower($real_path), strtolower($base_dir . DIRECTORY_SEPARATOR), strlen($base_dir) + 1) !== 0
    || !is_file($real_path)) {
    http_response_code(404);
    echo 'Archivo no encontrado.';
    exit;
}

$filename = preg_replace('/[\x00-\x1F\x7F]/', '', (string) $archivo['nombre_original']);
if ($filename === '') {
    $filename = 'archivo';
}

$allowed_mime = [
    'image/jpeg', 'image/png', 'image/gif', 'image/webp',
    'application/pdf',
    'application/msword',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'application/vnd.ms-excel',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'application/zip', 'application/x-rar-compressed',
    'text/plain'
];

$mime = in_array($archivo['tipo'], $allowed_mime, true) ? $archivo['tipo'] : 'application/octet-stream';
$es_imagen = in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true);
$disposicion = $es_imagen ? 'inline' : 'attachment';
$fallback = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename);
if ($fallback === '') {
    $fallback = 'archivo';
}

header('Content-Type: ' . $mime);
header('Content-Disposition: ' . $disposicion . '; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
header('Content-Length: ' . (int) filesize($real_path));
header('Content-Security-Policy: default-src \'none\'; sandbox', true);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');

readfile($real_path);
