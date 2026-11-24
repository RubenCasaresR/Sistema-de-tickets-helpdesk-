<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';
phase1a_cli_only();

$database = $argv[1] ?? '';
$secretPath = phase1a_resolve_secret_path($argv[2] ?? null);
if ($database !== 'helpdesk_phase1a_edge') {
    fwrite(STDERR, "Base no autorizada para esta prueba.\n");
    exit(2);
}

try {
    $pdo = phase1a_connect($database, $secretPath);
} catch (Throwable $e) {
    fwrite(STDERR, 'CONNECTION_ERROR=' . $e->getMessage() . "\n");
    exit(2);
}

$results = [];
$pdo->beginTransaction();
try {
    $token = 'phase1a-unique-' . bin2hex(random_bytes(8));
    $insert = $pdo->prepare(
        'INSERT INTO password_resets (usuario_id, token, expira_en, usado) VALUES (1, :token, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), 0)'
    );
    $insert->execute([':token' => $token]);
    $results['password_first_insert'] = 'OK';
    try {
        $insert->execute([':token' => $token]);
        $results['password_duplicate'] = 'NOT_ENFORCED';
    } catch (PDOException $e) {
        $results['password_duplicate'] = str_contains($e->getMessage(), 'Duplicate') ? 'ENFORCED' : 'UNEXPECTED_ERROR';
    }
} finally {
    $pdo->rollBack();
}

$commentId = (int) $pdo->query('SELECT id FROM comentarios_ticket ORDER BY id LIMIT 1')->fetchColumn();
$ticketIds = $pdo->query('SELECT id FROM tickets ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN);
if ($commentId > 0 && count($ticketIds) >= 2) {
    $pdo->beginTransaction();
    try {
        $insert = $pdo->prepare(
            'INSERT INTO ticket_split (ticket_origen_id, ticket_nuevo_id, comentario_id, usuario_id)
             VALUES (:origen, :nuevo, :comentario, 1)'
        );
        $insert->execute([':origen' => $ticketIds[0], ':nuevo' => $ticketIds[1], ':comentario' => $commentId]);
        $results['split_first_insert'] = 'OK';
        try {
            $insert->execute([':origen' => $ticketIds[0], ':nuevo' => $ticketIds[1], ':comentario' => $commentId]);
            $results['split_duplicate'] = 'NOT_ENFORCED';
        } catch (PDOException $e) {
            $results['split_duplicate'] = str_contains($e->getMessage(), 'Duplicate') ? 'ENFORCED' : 'UNEXPECTED_ERROR';
        }
    } finally {
        $pdo->rollBack();
    }
}

$results['password_rows_after_rollback'] = (int) $pdo->query(
    "SELECT COUNT(*) FROM password_resets WHERE token LIKE 'phase1a-unique-%'"
)->fetchColumn();
$results['split_rows_after_rollback'] = (int) $pdo->query(
    'SELECT COUNT(*) FROM ticket_split'
)->fetchColumn();

echo json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
