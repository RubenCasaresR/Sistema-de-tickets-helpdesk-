<?php
declare(strict_types=1);

$pdo = $GLOBALS['phase1a_pdo'] ?? (isset($pdo) && $pdo instanceof PDO ? $pdo : null);
if (!($pdo instanceof PDO)) {
    throw new RuntimeException('No hay una conexion PDO disponible para la migracion 009.');
}

$database = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($database === '') {
    throw new RuntimeException('La migracion 009 requiere una base de datos seleccionada.');
}

if (!function_exists('phase1a_009_ticket_split_indexes')) {
    function phase1a_009_ticket_split_indexes(PDO $pdo): array
    {
        $stmt = $pdo->query(
            "SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ticket_split'
             ORDER BY INDEX_NAME, SEQ_IN_INDEX"
        );
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('phase1a_009_table_exists')) {
    function phase1a_009_table_exists(PDO $pdo, string $table): bool
    {
        $stmt = $pdo->prepare(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table LIMIT 1'
        );
        $stmt->execute([':table' => $table]);
        return (bool) $stmt->fetchColumn();
    }
}

if (!phase1a_009_table_exists($pdo, 'ticket_split')) {
    echo "OK - 009 normalize schema indexes (tabla ausente, sin cambios)\n";
    return;
}

$indexes = phase1a_009_ticket_split_indexes($pdo);
$uniqueComment = false;
$redundantComment = false;
$grouped = [];
foreach ($indexes as $row) {
    $grouped[$row['INDEX_NAME']][] = $row;
}
foreach ($grouped as $name => $rows) {
    if ($name === 'uq_ticket_split_comentario'
        && count($rows) === 1
        && (int) $rows[0]['NON_UNIQUE'] === 0
        && $rows[0]['COLUMN_NAME'] === 'comentario_id') {
        $uniqueComment = true;
    }
    if ($name === 'comentario_id'
        && count($rows) === 1
        && (int) $rows[0]['NON_UNIQUE'] === 1
        && $rows[0]['COLUMN_NAME'] === 'comentario_id') {
        $redundantComment = true;
    }
}

if (!$uniqueComment) {
    throw new RuntimeException('No existe el indice unico uq_ticket_split_comentario; no se elimina el indice no unico.');
}
if (!$redundantComment) {
    echo "OK - 009 normalize schema indexes (sin cambios)\n";
    return;
}

$rowsBefore = (int) $pdo->query('SELECT COUNT(*) FROM ticket_split')->fetchColumn();
$fksBefore = (int) $pdo->query(
    "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ticket_split'
       AND REFERENCED_TABLE_NAME IS NOT NULL"
)->fetchColumn();

try {
    $pdo->exec('ALTER TABLE ticket_split DROP INDEX comentario_id');
} catch (Throwable $e) {
    throw new RuntimeException('No se pudo eliminar el indice redundante ticket_split.comentario_id: ' . $e->getMessage());
}

$indexesAfter = phase1a_009_ticket_split_indexes($pdo);
$uniqueAfter = false;
$redundantAfter = false;
foreach ($indexesAfter as $row) {
    if ($row['INDEX_NAME'] === 'uq_ticket_split_comentario'
        && (int) $row['NON_UNIQUE'] === 0
        && $row['COLUMN_NAME'] === 'comentario_id') {
        $uniqueAfter = true;
    }
    if ($row['INDEX_NAME'] === 'comentario_id') {
        $redundantAfter = true;
    }
}
$rowsAfter = (int) $pdo->query('SELECT COUNT(*) FROM ticket_split')->fetchColumn();
$fksAfter = (int) $pdo->query(
    "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ticket_split'
       AND REFERENCED_TABLE_NAME IS NOT NULL"
)->fetchColumn();

if (!$uniqueAfter || $redundantAfter || $rowsBefore !== $rowsAfter || $fksBefore !== $fksAfter) {
    throw new RuntimeException('Las poscondiciones de 009 no se cumplieron.');
}

echo "OK - 009 normalize schema indexes (1 cambio)\n";
echo "  - indice no unico redundante ticket_split.comentario_id eliminado\n";
