<?php
require __DIR__ . '/conexion.php';
$p = obtenerConexion();
foreach ($p->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
    echo $t . ' (' . $p->query("SELECT COUNT(*) FROM `$t`")->fetchColumn() . ')' . PHP_EOL;
}
