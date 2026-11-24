<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';
phase1a_cli_only();

$root = dirname(__DIR__, 2);
$database = $argv[1] ?? '';
$migrationFile = '008_reconcile_schema.php';
$secretArg = null;
foreach (array_slice($argv, 2) as $arg) {
    if (str_starts_with($arg, '--migration=')) {
        $migrationFile = substr($arg, strlen('--migration='));
    } elseif (!str_starts_with($arg, '--')) {
        $secretArg = $arg;
    }
}

$allowedMigrations = [
    '008_reconcile_schema.php',
    '009_normalize_schema_indexes.php',
];
if ($database === '') {
    fwrite(STDERR, "Uso: php run_migration.php <base> [--migration=NNN_file.php] [secreto]\n");
    exit(2);
}
if (!in_array($migrationFile, $allowedMigrations, true)) {
    fwrite(STDERR, "Migracion no autorizada para Fase 1A: {$migrationFile}\n");
    exit(2);
}
$migrationPath = $root . '/sql/migrations/' . $migrationFile;
if (!is_file($migrationPath)) {
    fwrite(STDERR, "No existe la migracion solicitada.\n");
    exit(2);
}

try {
    $pdo = phase1a_connect($database, phase1a_resolve_secret_path($secretArg));
} catch (Throwable $e) {
    fwrite(STDERR, 'CONNECTION_ERROR=' . $e->getMessage() . "\n");
    exit(2);
}

$selected = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($selected !== $database) {
    fwrite(STDERR, "Conexion apuntando a una base no autorizada: {$selected}\n");
    exit(3);
}
$trackingExists = (bool) $pdo->query(
    "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '_migrations'"
)->fetchColumn();
if (!$trackingExists) {
    fwrite(STDERR, "La base no tiene _migrations; use el bootstrap controlado.\n");
    exit(3);
}

$check = $pdo->prepare('SELECT 1 FROM _migrations WHERE filename = :filename');
$check->execute([':filename' => $migrationFile]);
$alreadyApplied = (bool) $check->fetchColumn();

echo "DB={$database}\n";
echo "MIGRATION={$migrationFile}\n";
echo "MODE=" . ($alreadyApplied ? 'idempotence-check' : 'apply') . "\n";

$GLOBALS['phase1a_pdo'] = $pdo;
try {
    ob_start();
    require $migrationPath;
    $migrationOutput = ob_get_clean();
    echo $migrationOutput;
} catch (Throwable $e) {
    if (ob_get_level() > 0) {
        ob_end_clean();
    }
    fwrite(STDERR, 'MIGRATION_ERROR=' . $e->getMessage() . "\n");
    exit(1);
}

if (!$alreadyApplied) {
    $insert = $pdo->prepare('INSERT INTO _migrations (filename) VALUES (:filename)');
    $insert->execute([':filename' => $migrationFile]);
    echo "RECORDED={$migrationFile}\n";
} else {
    echo "RECORDED=ALREADY_PRESENT\n";
}

if ($migrationFile === '008_reconcile_schema.php') {
    $verify = $pdo->query(
        "SELECT
            SUM(COLUMN_NAME = 'fecha_resolucion') AS fecha_resolucion,
            SUM(COLUMN_NAME = 'primera_respuesta_at') AS primera_respuesta_at
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tickets'"
    )->fetch(PDO::FETCH_ASSOC);
    $trigger = $pdo->query(
        "SELECT COUNT(*) FROM information_schema.TRIGGERS
         WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'trg_tickets_before_insert'"
    )->fetchColumn();
    if ((int) $verify['fecha_resolucion'] !== 1 || (int) $verify['primera_respuesta_at'] !== 1 || (int) $trigger !== 1) {
        fwrite(STDERR, "POSTCONDITION_FAILED\n");
        exit(4);
    }
} else {
    $indexes = $pdo->query(
        "SELECT INDEX_NAME, NON_UNIQUE FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ticket_split'
         GROUP BY INDEX_NAME, NON_UNIQUE"
    )->fetchAll(PDO::FETCH_KEY_PAIR);
    if (((int) ($indexes['uq_ticket_split_comentario'] ?? 1)) !== 0
        || array_key_exists('comentario_id', $indexes)) {
        fwrite(STDERR, "POSTCONDITION_FAILED\n");
        exit(4);
    }
}

echo "POSTCONDITIONS=OK\n";
