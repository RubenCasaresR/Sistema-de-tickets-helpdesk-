<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';
phase1a_cli_only();

$database = $argv[1] ?? '';
$expectedMigrations = null;
$expectedIndexes = null;
$secretPath = null;
foreach (array_slice($argv, 2) as $arg) {
    if (str_starts_with($arg, '--expected-migrations=')) {
        $expectedMigrations = (int) substr($arg, strlen('--expected-migrations='));
    } elseif (str_starts_with($arg, '--expected-indexes=')) {
        $expectedIndexes = (int) substr($arg, strlen('--expected-indexes='));
    } elseif (!str_starts_with($arg, '--')) {
        $secretPath = $arg;
    }
}

if ($database === '') {
    fwrite(STDERR, "Uso: php validate_database.php <base> [--expected-migrations=N] [--expected-indexes=N] [secreto]\n");
    exit(2);
}

try {
    $pdo = phase1a_connect($database, phase1a_resolve_secret_path($secretPath));
} catch (Throwable $e) {
    fwrite(STDERR, 'VALIDATION_ERROR=' . $e->getMessage() . "\n");
    exit(2);
}

$checks = [];
$check = function (string $name, bool $ok, $actual = null, $expected = null) use (&$checks): void {
    $checks[$name] = [
        'ok' => $ok,
        'actual' => $actual,
        'expected' => $expected,
    ];
};

$tables = (int) $pdo->query(
    'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
)->fetchColumn();
$columns = (int) $pdo->query(
    'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'
)->fetchColumn();
$indexes = (int) $pdo->query(
    'SELECT COUNT(DISTINCT TABLE_NAME, INDEX_NAME) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()'
)->fetchColumn();
$fks = (int) $pdo->query(
    'SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
     WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL'
)->fetchColumn();
$triggers = (int) $pdo->query(
    'SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()'
)->fetchColumn();
$migrations = $pdo->query('SELECT filename FROM _migrations ORDER BY filename')->fetchAll(PDO::FETCH_COLUMN);
$migrationCount = count($migrations);

$check('tables', $tables === 22, $tables, 22);
$check('columns', $columns === 129, $columns, 129);
$check('fks', $fks === 28, $fks, 28);
$check('triggers', $triggers === 1, $triggers, 1);
$check('migration_008', in_array('008_reconcile_schema.php', $migrations, true), null, 'present');
if ($expectedMigrations !== null) {
    $check('migration_count', $migrationCount === $expectedMigrations, $migrationCount, $expectedMigrations);
}
if ($expectedIndexes !== null) {
    $check('index_count', $indexes === $expectedIndexes, $indexes, $expectedIndexes);
}

$requiredColumns = $pdo->query(
    "SELECT COLUMN_NAME FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tickets'
       AND COLUMN_NAME IN ('fecha_resolucion', 'primera_respuesta_at', 'folio')"
)->fetchAll(PDO::FETCH_COLUMN);
$check('required_ticket_columns', count(array_unique($requiredColumns)) === 3, $requiredColumns, ['fecha_resolucion', 'primera_respuesta_at', 'folio']);

$folioColumn = $pdo->query(
    "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tickets' AND COLUMN_NAME = 'folio'"
)->fetchColumn();
$check('folio_varchar20', is_string($folioColumn) && str_starts_with(strtolower($folioColumn), 'varchar(20)'), $folioColumn, 'varchar(20)');

$uniqueTargets = [
    'tickets' => 'folio',
    'password_resets' => 'token',
    'ticket_split' => 'comentario_id',
];
foreach ($uniqueTargets as $table => $column) {
    $count = (int) $pdo->query(
        sprintf(
            "SELECT COUNT(*) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '%s'
               AND COLUMN_NAME = '%s' AND NON_UNIQUE = 0",
            $table,
            $column
        )
    )->fetchColumn();
    $check("unique_{$table}_{$column}", $count >= 1, $count, '>=1');
}

$splitIndexes = $pdo->query(
    "SELECT INDEX_NAME, NON_UNIQUE FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ticket_split'
     GROUP BY INDEX_NAME, NON_UNIQUE ORDER BY INDEX_NAME"
)->fetchAll(PDO::FETCH_KEY_PAIR);
$check('ticket_split_unique', ((int) ($splitIndexes['uq_ticket_split_comentario'] ?? 1)) === 0, $splitIndexes['uq_ticket_split_comentario'] ?? null, 0);
if ($expectedIndexes === 70) {
    $check('ticket_split_redundant_index_absent', !array_key_exists('comentario_id', $splitIndexes), array_keys($splitIndexes), 'no comentario_id');
}

$triggerStatement = (string) $pdo->query(
    "SELECT ACTION_STATEMENT FROM information_schema.TRIGGERS
     WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'trg_tickets_before_insert'"
)->fetchColumn();
$check('trigger_dynamic_padding', str_contains($triggerStatement, 'GREATEST') && str_contains($triggerStatement, 'CHAR_LENGTH'), null, 'dynamic padding');

$duplicateFolios = (int) $pdo->query(
    'SELECT COUNT(*) FROM (SELECT folio FROM tickets GROUP BY folio HAVING COUNT(*) > 1) d'
)->fetchColumn();
$duplicateTokens = (int) $pdo->query(
    'SELECT COUNT(*) FROM (SELECT token FROM password_resets GROUP BY token HAVING COUNT(*) > 1) d'
)->fetchColumn();
$duplicateSplits = (int) $pdo->query(
    'SELECT COUNT(*) FROM (SELECT comentario_id FROM ticket_split GROUP BY comentario_id HAVING COUNT(*) > 1) d'
)->fetchColumn();
$check('duplicate_folios', $duplicateFolios === 0, $duplicateFolios, 0);
$check('duplicate_tokens', $duplicateTokens === 0, $duplicateTokens, 0);
$check('duplicate_splits', $duplicateSplits === 0, $duplicateSplits, 0);

$orphanSplits = (int) $pdo->query(
    'SELECT COUNT(*) FROM ticket_split ts
     LEFT JOIN tickets o ON o.id = ts.ticket_origen_id
     LEFT JOIN tickets n ON n.id = ts.ticket_nuevo_id
     LEFT JOIN comentarios_ticket c ON c.id = ts.comentario_id
     LEFT JOIN usuarios u ON u.id = ts.usuario_id
     WHERE o.id IS NULL OR n.id IS NULL OR c.id IS NULL OR u.id IS NULL'
)->fetchColumn();
$orphanComments = (int) $pdo->query(
    'SELECT COUNT(*) FROM comentarios_ticket c
     LEFT JOIN tickets t ON t.id = c.ticket_id
     LEFT JOIN usuarios u ON u.id = c.usuario_id
     WHERE t.id IS NULL OR u.id IS NULL'
)->fetchColumn();
$orphanHistory = (int) $pdo->query(
    'SELECT COUNT(*) FROM ticket_historial h
     LEFT JOIN tickets t ON t.id = h.ticket_id WHERE t.id IS NULL'
)->fetchColumn();
$check('orphan_splits', $orphanSplits === 0, $orphanSplits, 0);
$check('orphan_comments', $orphanComments === 0, $orphanComments, 0);
$check('orphan_history', $orphanHistory === 0, $orphanHistory, 0);

$sequence = (int) $pdo->query('SELECT last_id FROM folio_sequence WHERE id = 1')->fetchColumn();
$maxFolio = (int) $pdo->query(
    "SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(folio, '-', -1) AS UNSIGNED)), 0)
     FROM tickets WHERE folio REGEXP '^TCK-[0-9]+$'"
)->fetchColumn();
$check('folio_sequence_not_below_max', $sequence >= $maxFolio, ['sequence' => $sequence, 'max_folio' => $maxFolio], 'sequence >= max');

$engines = $pdo->query(
    "SELECT DISTINCT ENGINE FROM information_schema.TABLES
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'"
)->fetchAll(PDO::FETCH_COLUMN);
$check('engines_innodb', $engines === ['InnoDB'], $engines, ['InnoDB']);

$counts = [
    'tickets' => (int) $pdo->query('SELECT COUNT(*) FROM tickets')->fetchColumn(),
    'resolutions' => (int) $pdo->query('SELECT COUNT(*) FROM tickets WHERE fecha_resolucion IS NOT NULL')->fetchColumn(),
    'first_responses' => (int) $pdo->query('SELECT COUNT(*) FROM tickets WHERE primera_respuesta_at IS NOT NULL')->fetchColumn(),
    'folios' => $maxFolio,
    'sequence' => $sequence,
];

$passed = !in_array(false, array_column($checks, 'ok'), true);
$result = [
    'database' => $database,
    'passed' => $passed,
    'counts' => $counts,
    'migrations' => $migrations,
    'checks' => $checks,
];
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
exit($passed ? 0 : 1);
