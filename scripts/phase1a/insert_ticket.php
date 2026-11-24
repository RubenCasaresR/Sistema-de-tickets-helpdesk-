<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';
phase1a_cli_only();

$database = $argv[1] ?? '';
$title = $argv[2] ?? '';
$startAt = isset($argv[3]) ? (float) $argv[3] : 0.0;
$secretPath = phase1a_resolve_secret_path($argv[4] ?? null);

if ($database !== 'helpdesk_phase1a_edge') {
    fwrite(STDERR, "Base no autorizada para esta prueba.\n");
    exit(2);
}
if ($title === '') {
    fwrite(STDERR, "Parametros incompletos.\n");
    exit(2);
}

try {
    $pdo = phase1a_connect($database, $secretPath);
} catch (Throwable $e) {
    fwrite(STDERR, 'CONNECTION_ERROR=' . $e->getMessage() . "\n");
    exit(2);
}

while (microtime(true) < $startAt) {
    usleep(1000);
}

$insert = $pdo->prepare(
    'INSERT INTO tickets (titulo, descripcion, creador_id) VALUES (:titulo, :descripcion, 1)'
);
$insert->execute([
    ':titulo' => $title,
    ':descripcion' => 'Prueba sintetica de folios y concurrencia de Fase 1A.',
]);
$select = $pdo->prepare('SELECT id, folio FROM tickets WHERE titulo = :titulo LIMIT 1');
$select->execute([':titulo' => $title]);
$ticket = $select->fetch(PDO::FETCH_ASSOC);
if (!$ticket) {
    fwrite(STDERR, "No se pudo leer el ticket insertado.\n");
    exit(1);
}

echo json_encode($ticket, JSON_UNESCAPED_UNICODE) . "\n";
