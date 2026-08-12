<?php
/**
 * Migration 007: Secuencia de folios en una sola fila con PK.
 *
 * Folio sequence estaba sin PRIMARY KEY, lo que permitía filas duplicadas.
 * Esta migración consolida a una sola fila (alineada con MAX(tickets.id))
 * y agrega una PK sobre una columna fija para impedir futuros duplicados.
 */

$pdo = obtenerConexion();

// 1. Consolidar la secuencia en una sola fila, alineada con MAX(tickets.id)
$pdo->exec('DELETE FROM folio_sequence');
$pdo->exec('INSERT INTO folio_sequence (last_id) SELECT COALESCE(MAX(id), 0) FROM tickets');

// 2. Fila única: PK sobre columna fija
$cols = $pdo->query('SHOW COLUMNS FROM folio_sequence')->fetchAll(PDO::FETCH_COLUMN);
$hasId = in_array('id', $cols, true);
if (!$hasId) {
    $pdo->exec('ALTER TABLE folio_sequence ADD COLUMN id TINYINT UNSIGNED NOT NULL DEFAULT 1 FIRST');
}

try {
    $pdo->exec('ALTER TABLE folio_sequence ADD PRIMARY KEY (id)');
} catch (PDOException $e) {
    if (strpos($e->getMessage(), 'Duplicate key') === false && strpos($e->getMessage(), 'Duplicate') === false) {
        throw $e;
    }
}

echo "OK - folio_sequence consolidada a una sola fila con PK.\n";
