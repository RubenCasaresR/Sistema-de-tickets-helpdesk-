<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';
phase1a_cli_only();

$root = dirname(__DIR__, 2);
$database = 'helpdesk_phase1a_fresh';
$secretPath = phase1a_resolve_secret_path($argv[1] ?? null);

try {
    $settings = phase1a_load_settings($secretPath);
    phase1a_assert_local_host($settings['DB_HOST']);
    $pdo = phase1a_connect($database, $secretPath);
} catch (Throwable $e) {
    fwrite(STDERR, 'CONNECTION_ERROR=' . $e->getMessage() . "\n");
    exit(2);
}

$tableCount = (int) $pdo->query(
    'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
)->fetchColumn();
$allowExisting = in_array('--allow-existing', $argv, true);
if (!$allowExisting && $tableCount !== 0) {
    fwrite(STDERR, "La base fresh no esta vacia.\n");
    exit(3);
}

putenv('DB_HOST=' . $settings['DB_HOST']);
putenv('DB_NAME=' . $database);
putenv('DB_USER=' . $settings['DB_USER']);
putenv('DB_PASS=' . $settings['DB_PASS']);

echo "DB={$database}\n";
require $root . '/migrate.php';
