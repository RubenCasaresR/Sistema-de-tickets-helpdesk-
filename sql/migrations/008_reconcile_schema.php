<?php
declare(strict_types=1);

$pdo = $GLOBALS['phase1a_pdo'] ?? (isset($pdo) && $pdo instanceof PDO ? $pdo : obtenerConexion());

if (!($pdo instanceof PDO)) {
    throw new RuntimeException('No hay una conexion PDO disponible para la migracion 008.');
}

$phase1aDatabase = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
if ($phase1aDatabase === '') {
    throw new RuntimeException('La migracion 008 requiere una base de datos seleccionada.');
}

if (!function_exists('phase1a_table_exists')) {
    function phase1a_table_exists(PDO $pdo, string $table): bool
    {
        $stmt = $pdo->prepare(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table LIMIT 1'
        );
        $stmt->execute([':table' => $table]);
        return (bool) $stmt->fetchColumn();
    }
}

if (!function_exists('phase1a_column')) {
    function phase1a_column(PDO $pdo, string $table, string $column): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, CHARACTER_MAXIMUM_LENGTH
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column
             LIMIT 1'
        );
        $stmt->execute([':table' => $table, ':column' => $column]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }
}

if (!function_exists('phase1a_unique_column_exists')) {
    function phase1a_unique_column_exists(PDO $pdo, string $table, string $column): bool
    {
        $stmt = $pdo->prepare(
            'SELECT 1 FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column
               AND NON_UNIQUE = 0
             LIMIT 1'
        );
        $stmt->execute([':table' => $table, ':column' => $column]);
        return (bool) $stmt->fetchColumn();
    }
}

if (!function_exists('phase1a_duplicate_count')) {
    function phase1a_duplicate_count(PDO $pdo, string $table, string $column): int
    {
        $sql = sprintf(
            'SELECT COUNT(*) FROM (SELECT `%s` FROM `%s` GROUP BY `%s` HAVING COUNT(*) > 1) AS duplicates',
            $column,
            $table,
            $column
        );
        return (int) $pdo->query($sql)->fetchColumn();
    }
}

if (!phase1a_table_exists($pdo, 'tickets')) {
    throw new RuntimeException('La tabla tickets no existe.');
}

if (!phase1a_table_exists($pdo, 'folio_sequence')) {
    $pdo->exec(
        'CREATE TABLE folio_sequence (
            id TINYINT UNSIGNED NOT NULL DEFAULT 1,
            last_id INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

$changes = [];
$warnings = [];

if (phase1a_column($pdo, 'tickets', 'primera_respuesta_at') === null) {
    $pdo->exec('ALTER TABLE tickets ADD COLUMN primera_respuesta_at DATETIME NULL DEFAULT NULL');
    $changes[] = 'primera_respuesta_at agregada';
}

if (phase1a_column($pdo, 'tickets', 'fecha_resolucion') === null) {
    $pdo->exec('ALTER TABLE tickets ADD COLUMN fecha_resolucion DATETIME NULL DEFAULT NULL AFTER primera_respuesta_at');
    $changes[] = 'fecha_resolucion agregada';
}

$folioColumn = phase1a_column($pdo, 'tickets', 'folio');
if ($folioColumn === null) {
    throw new RuntimeException('La columna tickets.folio no existe.');
}
if ((int) ($folioColumn['CHARACTER_MAXIMUM_LENGTH'] ?? 0) < 20) {
    $pdo->exec('ALTER TABLE tickets MODIFY COLUMN folio VARCHAR(20) NOT NULL');
    $changes[] = 'tickets.folio ampliado a VARCHAR(20)';
}

$sequenceColumns = $pdo->query('SHOW COLUMNS FROM folio_sequence')->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('id', $sequenceColumns, true)) {
    $pdo->exec('ALTER TABLE folio_sequence ADD COLUMN id TINYINT UNSIGNED NOT NULL DEFAULT 1 FIRST');
    $changes[] = 'folio_sequence.id agregada';
}

$sequenceIndexes = $pdo->query('SHOW INDEX FROM folio_sequence')->fetchAll(PDO::FETCH_ASSOC);
$hasPrimary = false;
foreach ($sequenceIndexes as $index) {
    if ($index['Key_name'] === 'PRIMARY') {
        $hasPrimary = true;
        break;
    }
}
if (!$hasPrimary) {
    $pdo->exec('ALTER TABLE folio_sequence ADD PRIMARY KEY (id)');
    $changes[] = 'PK de folio_sequence agregada';
}

$sequenceCount = (int) $pdo->query('SELECT COUNT(*) FROM folio_sequence')->fetchColumn();
if ($sequenceCount === 0) {
    $pdo->exec('INSERT INTO folio_sequence (id, last_id) VALUES (1, 0)');
    $changes[] = 'fila inicial de folio_sequence agregada';
} elseif ($sequenceCount > 1) {
    throw new RuntimeException('folio_sequence contiene mas de una fila; se requiere revision manual.');
}

$maxFolio = (int) $pdo->query(
    "SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(folio, '-', -1) AS UNSIGNED)), 0)
     FROM tickets
     WHERE folio REGEXP '^TCK-[0-9]+$'"
)->fetchColumn();
$currentSequence = (int) $pdo->query('SELECT last_id FROM folio_sequence WHERE id = 1')->fetchColumn();
if ($currentSequence < $maxFolio) {
    $stmt = $pdo->prepare('UPDATE folio_sequence SET last_id = :last_id WHERE id = 1');
    $stmt->execute([':last_id' => $maxFolio]);
    $changes[] = 'folio_sequence alineada con el folio maximo existente';
}

$pdo->exec('DROP TRIGGER IF EXISTS trg_tickets_before_insert');
$pdo->exec(
    "CREATE TRIGGER trg_tickets_before_insert
     BEFORE INSERT ON tickets
     FOR EACH ROW
     BEGIN
         DECLARE next_id INT UNSIGNED;
         UPDATE folio_sequence SET last_id = LAST_INSERT_ID(last_id + 1);
         SET next_id = LAST_INSERT_ID();
         SET NEW.folio = CONCAT(
             'TCK-',
             LPAD(CAST(next_id AS CHAR), GREATEST(5, CHAR_LENGTH(CAST(next_id AS CHAR))), '0')
         );
     END"
);
$changes[] = 'trigger de folios actualizado con longitud dinamica';

$stmt = $pdo->prepare(
    'SELECT c.ticket_id, MIN(c.fecha) AS primera
     FROM comentarios_ticket c
     JOIN usuarios u ON u.id = c.usuario_id
     WHERE c.es_interna = 0
       AND u.rol IN (\'soporte\', \'admin\')
       AND c.fecha <= UTC_TIMESTAMP()
     GROUP BY c.ticket_id'
);
$stmt->execute();
$firstResponses = $stmt->fetchAll(PDO::FETCH_ASSOC);
$updatedFirstResponses = 0;
$updateFirst = $pdo->prepare(
    'UPDATE tickets SET primera_respuesta_at = :primera
     WHERE id = :ticket_id AND primera_respuesta_at IS NULL'
);
foreach ($firstResponses as $row) {
    $updateFirst->execute([
        ':primera' => $row['primera'],
        ':ticket_id' => $row['ticket_id'],
    ]);
    $updatedFirstResponses += $updateFirst->rowCount();
}
if ($updatedFirstResponses > 0) {
    $changes[] = 'primera respuesta backfilled en ' . $updatedFirstResponses . ' ticket(s)';
}

if (phase1a_table_exists($pdo, 'ticket_historial')) {
    $resolutionSql = "
        UPDATE tickets t
        JOIN (
            SELECT ticket_id, MIN(fecha_creacion) AS fecha
            FROM ticket_historial
            WHERE accion = 'resolucion'
            GROUP BY ticket_id
        ) h ON h.ticket_id = t.id
        SET t.fecha_resolucion = h.fecha
        WHERE t.fecha_resolucion IS NULL
    ";
    $resolutionUpdated = $pdo->exec($resolutionSql);
    if ($resolutionUpdated > 0) {
        $changes[] = 'fecha_resolucion backfilled en ' . $resolutionUpdated . ' ticket(s)';
    }
}

if (!phase1a_unique_column_exists($pdo, 'tickets', 'folio')) {
    $duplicates = phase1a_duplicate_count($pdo, 'tickets', 'folio');
    if ($duplicates === 0) {
        $pdo->exec('ALTER TABLE tickets ADD UNIQUE INDEX uq_tickets_folio (folio)');
        $changes[] = 'indice unico de folios agregado';
    } else {
        $warnings[] = 'tickets.folio tiene duplicados; no se agrego el indice unico';
    }
}

if (phase1a_table_exists($pdo, 'password_resets') && !phase1a_unique_column_exists($pdo, 'password_resets', 'token')) {
    $duplicates = phase1a_duplicate_count($pdo, 'password_resets', 'token');
    if ($duplicates === 0) {
        $pdo->exec('ALTER TABLE password_resets ADD UNIQUE INDEX uq_password_resets_token (token)');
        $changes[] = 'indice unico de password_resets.token agregado';
    } else {
        $warnings[] = 'password_resets.token tiene duplicados; no se agrego el indice unico';
    }
}

if (phase1a_table_exists($pdo, 'ticket_split') && !phase1a_unique_column_exists($pdo, 'ticket_split', 'comentario_id')) {
    $duplicates = phase1a_duplicate_count($pdo, 'ticket_split', 'comentario_id');
    if ($duplicates === 0) {
        $pdo->exec('ALTER TABLE ticket_split ADD UNIQUE INDEX uq_ticket_split_comentario (comentario_id)');
        $changes[] = 'indice unico de ticket_split.comentario_id agregado';
    } else {
        $warnings[] = 'ticket_split.comentario_id tiene duplicados; no se agrego el indice unico';
    }
}

echo "OK - 008 reconcile schema (" . count($changes) . " cambios)\n";
foreach ($changes as $change) {
    echo "  - {$change}\n";
}
foreach ($warnings as $warning) {
    echo "  WARN: {$warning}\n";
}
