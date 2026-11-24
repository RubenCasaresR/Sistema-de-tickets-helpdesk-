<?php
declare(strict_types=1);

require __DIR__ . '/lib.php';
phase1a_cli_only();

$dbA = $argv[1] ?? '';
$dbB = $argv[2] ?? '';
$secretPath = phase1a_resolve_secret_path($argv[3] ?? null);
if ($dbA === '' || $dbB === '') {
    fwrite(STDERR, "Uso: php compare_schemas.php <base_a> <base_b> [secreto]\n");
    exit(2);
}

try {
    $pdoA = phase1a_connect($dbA, $secretPath);
    $pdoB = phase1a_connect($dbB, $secretPath);
} catch (Throwable $e) {
    fwrite(STDERR, 'VALIDATION_ERROR=' . $e->getMessage() . "\n");
    exit(2);
}

function phase1a_schema_tables(PDO $pdo): array
{
    $rows = $pdo->query(
        "SELECT TABLE_NAME, ENGINE, TABLE_COLLATION
         FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'
         ORDER BY TABLE_NAME"
    )->fetchAll(PDO::FETCH_ASSOC);
    $result = [];
    foreach ($rows as $row) {
        $result[$row['TABLE_NAME']] = $row;
    }
    return $result;
}

function phase1a_schema_columns(PDO $pdo): array
{
    $rows = $pdo->query(
        "SELECT TABLE_NAME, COLUMN_NAME, ORDINAL_POSITION, COLUMN_TYPE, IS_NULLABLE,
                COLUMN_DEFAULT, EXTRA, CHARACTER_SET_NAME, COLLATION_NAME
         FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE()
         ORDER BY TABLE_NAME, ORDINAL_POSITION"
    )->fetchAll(PDO::FETCH_ASSOC);
    return $rows;
}

function phase1a_schema_indexes(PDO $pdo): array
{
    $rows = $pdo->query(
        "SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME,
                SUB_PART, INDEX_TYPE, COLLATION
         FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
         ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        $row['NON_UNIQUE'] = (int) $row['NON_UNIQUE'];
        $row['SEQ_IN_INDEX'] = (int) $row['SEQ_IN_INDEX'];
        $row['SUB_PART'] = $row['SUB_PART'] === null ? null : (int) $row['SUB_PART'];
    }
    unset($row);
    return $rows;
}

function phase1a_schema_foreign_keys(PDO $pdo): array
{
    $rows = $pdo->query(
        "SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, k.COLUMN_NAME, k.ORDINAL_POSITION,
                k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME,
                r.UPDATE_RULE, r.DELETE_RULE
         FROM information_schema.KEY_COLUMN_USAGE k
         JOIN information_schema.REFERENTIAL_CONSTRAINTS r
           ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA
          AND r.TABLE_NAME = k.TABLE_NAME
          AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
         WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL
         ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION"
    )->fetchAll(PDO::FETCH_ASSOC);
    $grouped = [];
    foreach ($rows as $row) {
        $key = $row['TABLE_NAME'] . '.' . $row['CONSTRAINT_NAME'];
        if (!isset($grouped[$key])) {
            $grouped[$key] = [
                'table' => $row['TABLE_NAME'],
                'constraint' => $row['CONSTRAINT_NAME'],
                'columns' => [],
                'referenced_table' => $row['REFERENCED_TABLE_NAME'],
                'referenced_columns' => [],
                'update_rule' => $row['UPDATE_RULE'],
                'delete_rule' => $row['DELETE_RULE'],
            ];
        }
        $grouped[$key]['columns'][] = $row['COLUMN_NAME'];
        $grouped[$key]['referenced_columns'][] = $row['REFERENCED_COLUMN_NAME'];
    }
    ksort($grouped);
    return array_values($grouped);
}

function phase1a_schema_triggers(PDO $pdo): array
{
    $rows = $pdo->query(
        "SELECT TRIGGER_NAME, EVENT_MANIPULATION, ACTION_TIMING, ACTION_STATEMENT
         FROM information_schema.TRIGGERS
         WHERE TRIGGER_SCHEMA = DATABASE()
         ORDER BY TRIGGER_NAME"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        $row['ACTION_STATEMENT'] = preg_replace('/\s+/', ' ', trim($row['ACTION_STATEMENT']));
    }
    unset($row);
    return $rows;
}

function phase1a_compare_section(string $section, array $a, array $b): array
{
    $jsonA = json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $jsonB = json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($jsonA === $jsonB) {
        return [];
    }
    return [[
        'section' => $section,
        'database_a' => $a,
        'database_b' => $b,
    ]];
}

$differences = [];
$differences = array_merge($differences, phase1a_compare_section('tables', phase1a_schema_tables($pdoA), phase1a_schema_tables($pdoB)));
$differences = array_merge($differences, phase1a_compare_section('columns', phase1a_schema_columns($pdoA), phase1a_schema_columns($pdoB)));
$differences = array_merge($differences, phase1a_compare_section('indexes', phase1a_schema_indexes($pdoA), phase1a_schema_indexes($pdoB)));
$differences = array_merge($differences, phase1a_compare_section('foreign_keys', phase1a_schema_foreign_keys($pdoA), phase1a_schema_foreign_keys($pdoB)));
$differences = array_merge($differences, phase1a_compare_section('triggers', phase1a_schema_triggers($pdoA), phase1a_schema_triggers($pdoB)));

$result = [
    'database_a' => $dbA,
    'database_b' => $dbB,
    'equal' => $differences === [],
    'differences' => $differences,
];
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
exit($differences === [] ? 0 : 1);
