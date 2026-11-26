<?php
require_once __DIR__ . '/includes/auth_check.php';
require_once __DIR__ . '/conexion.php';
requiereAutenticacion();

header('Content-Type: application/json');

function validarDocumentoOOXML(string $ruta, string $extension): bool
{
    if (!class_exists('ZipArchive')) {
        return false;
    }

    $zip = new ZipArchive();
    if ($zip->open($ruta, ZipArchive::CHECKCONS) !== true) {
        return false;
    }

    try {
        $requeridos = ['[Content_Types].xml', '_rels/.rels'];
        $requeridos[] = $extension === 'docx' ? 'word/document.xml' : 'xl/workbook.xml';
        $maxDescomprimido = 50 * 1024 * 1024;
        $totalDescomprimido = 0;
        $contentTypes = '';

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                return false;
            }
            $nombre = str_replace('\\', '/', (string) $stat['name']);
            if ($nombre === '' || str_starts_with($nombre, '/') || str_contains($nombre, '..')) {
                return false;
            }
            if (preg_match('/(^|\/)(vbaProject\.bin|activeX)(\/|$)/i', $nombre)) {
                return false;
            }
            $totalDescomprimido += (int) $stat['size'];
            if ($totalDescomprimido > $maxDescomprimido) {
                return false;
            }
            if ($nombre === '[Content_Types].xml') {
                if ((int) $stat['size'] > 1024 * 1024) {
                    return false;
                }
                $contenido = $zip->getFromIndex($i);
                $contentTypes = is_string($contenido) ? $contenido : '';
            }
        }

        foreach ($requeridos as $requerido) {
            if ($zip->locateName($requerido) === false) {
                return false;
            }
        }

        if ($contentTypes === '' || stripos($contentTypes, 'macroEnabled') !== false || stripos($contentTypes, 'vbaProject') !== false) {
            return false;
        }

        $tipoPrincipal = $extension === 'docx'
            ? 'wordprocessingml.document.main+xml'
            : 'spreadsheetml.sheet.main+xml';

        return stripos($contentTypes, $tipoPrincipal) !== false;
    } finally {
        $zip->close();
    }
}

$csrf_token = $_POST['csrf_token'] ?? '';
if (!validarTokenCSRF($csrf_token)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Token de seguridad invalido.']);
    exit;
}

$ticket_id = (int) ($_POST['ticket_id'] ?? 0);
if ($ticket_id <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'ID de ticket invalido.']);
    exit;
}

// Verificar que el ticket existe
$pdo = obtenerConexion();
$stmt = $pdo->prepare('SELECT id, creador_id, estado FROM tickets WHERE id = :id');
$stmt->execute([':id' => $ticket_id]);
$ticket = $stmt->fetch();

if (!$ticket) {
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Ticket no encontrado.']);
    exit;
}

if ($ticket['estado'] === 'cerrado') {
    http_response_code(409);
    echo json_encode(['success' => false, 'error' => 'El ticket esta cerrado y no admite nuevos archivos.']);
    exit;
}

// Cliente solo sube a sus propios tickets
if ($_SESSION['rol'] === 'cliente' && (int) $ticket['creador_id'] !== $_SESSION['usuario_id']) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'No tienes permiso para subir archivos a este ticket.']);
    exit;
}

if (!isset($_FILES['archivo']) || $_FILES['archivo']['error'] !== UPLOAD_ERR_OK) {
    $error_msg = 'Error al subir el archivo.';
    if (isset($_FILES['archivo'])) {
        switch ($_FILES['archivo']['error']) {
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                $error_msg = 'El archivo excede el tamano maximo permitido.';
                break;
            case UPLOAD_ERR_PARTIAL:
                $error_msg = 'La subida del archivo se interrumpio.';
                break;
            case UPLOAD_ERR_NO_FILE:
                $error_msg = 'No se selecciono ningun archivo.';
                break;
        }
    }
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $error_msg]);
    exit;
}

$archivo = $_FILES['archivo'];

if (!is_uploaded_file($archivo['tmp_name'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Archivo de subida invalido.']);
    exit;
}

$nombre_original = basename((string) $archivo['name']);
$nombre_original = preg_replace('/[\x00-\x1F\x7F]/', '', $nombre_original);
if ($nombre_original === '') {
    $nombre_original = 'archivo';
}
if (strlen($nombre_original) > 255) {
    $nombre_original = substr($nombre_original, 0, 255);
}

// Validar tipo por contenido real (no confiar en $_FILES['type'])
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

$allowed_ext = ['jpg','jpeg','png','gif','webp','pdf','doc','docx','xls','xlsx','zip','rar','txt'];

$ext = strtolower(pathinfo($nombre_original, PATHINFO_EXTENSION));
if (!in_array($ext, $allowed_ext)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Extension de archivo no permitida.']);
    exit;
}

$finfo = finfo_open(FILEINFO_MIME_TYPE);
if ($finfo === false) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'No se pudo validar el archivo.']);
    exit;
}
$detected_mime = finfo_file($finfo, $archivo['tmp_name']);
finfo_close($finfo);

if (in_array($ext, ['docx', 'xlsx'], true)) {
    if (!validarDocumentoOOXML($archivo['tmp_name'], $ext)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'El documento de Office no es valido o contiene macros no permitidas.']);
        exit;
    }
    $detected_mime = $ext === 'docx'
        ? 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
        : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
} elseif ($detected_mime === false || !in_array($detected_mime, $allowed_mime)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Tipo de archivo no permitido.']);
    exit;
}

// Force correct extension per MIME
$mime_to_ext = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/gif' => 'gif',
    'image/webp' => 'webp',
    'application/pdf' => 'pdf',
    'application/msword' => 'doc',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    'application/vnd.ms-excel' => 'xls',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
    'application/zip' => 'zip',
    'application/x-rar-compressed' => 'rar',
    'text/plain' => 'txt',
];
$forced_ext = $mime_to_ext[$detected_mime] ?? $ext;

// Validar tamano real del archivo (10 MB)
$archivo_size = (int) filesize($archivo['tmp_name']);
$max_size = 10 * 1024 * 1024;
if ($archivo_size <= 0 || $archivo_size > $max_size) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'El archivo excede el limite de 10 MB.']);
    exit;
}

// Crear directorio de uploads (ruta segura fuera de raíz pública)
$upload_dir = UPLOAD_PATH . '/tickets/' . $ticket_id;
if (!is_dir($upload_dir)) {
    if (!mkdir($upload_dir, 0750, true) && !is_dir($upload_dir)) {
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Error al crear el directorio de uploads.']);
        exit;
    }
}

// Generar nombre unico (usando extension forzada por MIME)
$nombre_archivo = bin2hex(random_bytes(16)) . '.' . $forced_ext;
$ruta_destino = $upload_dir . '/' . $nombre_archivo;

if (!move_uploaded_file($archivo['tmp_name'], $ruta_destino)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Error al guardar el archivo.']);
    exit;
}
@chmod($ruta_destino, 0640);

// Guardar en DB
try {
    $ins = $pdo->prepare('
        INSERT INTO archivos_ticket (ticket_id, usuario_id, nombre_original, nombre_archivo, tipo, tamano)
        VALUES (:ticket_id, :usuario_id, :nombre_original, :nombre_archivo, :tipo, :tamano)
    ');
    $ins->execute([
        ':ticket_id'       => $ticket_id,
        ':usuario_id'      => $_SESSION['usuario_id'],
        ':nombre_original' => $nombre_original,
        ':nombre_archivo'  => $nombre_archivo,
        ':tipo'            => $detected_mime,
        ':tamano'          => $archivo_size,
    ]);

    $file_id = (int) $pdo->lastInsertId();

    echo json_encode([
        'success' => true,
        'archivo' => [
            'id'              => $file_id,
            'nombre_original' => $nombre_original,
            'nombre_archivo'  => $nombre_archivo,
            'tipo'            => $detected_mime,
            'tamano'          => $archivo_size,
            'url'             => url('descargar_archivo.php?id=' . $file_id),
        ]
    ]);
} catch (PDOException $e) {
    error_log('Error al registrar archivo en DB: ' . $e->getMessage());
    // Delete the file if DB insert fails
    @unlink($ruta_destino);
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Error interno del servidor.']);
}
