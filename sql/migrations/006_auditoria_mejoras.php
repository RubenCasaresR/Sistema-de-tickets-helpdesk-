<?php
/**
 * Migration 006: AuditorÃ­a de Mejoras (Jun 2026)
 * Run via: php migrate.php
 *
 * This migration is a PHP file because it contains multi-statement
 * SQL (DELIMITER, triggers) that PDO::exec() cannot handle directly.
 */

$pdo = obtenerConexion();

$statements = [];

// 1. Ãndices faltantes
$statements[] = "CREATE INDEX IF NOT EXISTS idx_tareas_ticket_id ON tareas(ticket_id)";
$statements[] = "CREATE INDEX IF NOT EXISTS idx_tickets_estado_prioridad ON tickets(estado, prioridad)";
$statements[] = "CREATE INDEX IF NOT EXISTS idx_tickets_fecha_creacion ON tickets(fecha_creacion)";
$statements[] = "CREATE INDEX IF NOT EXISTS idx_comentarios_fecha ON comentarios_ticket(ticket_id, fecha)";
$statements[] = "CREATE INDEX IF NOT EXISTS idx_historial_fecha ON ticket_historial(ticket_id, fecha_creacion)";
$statements[] = "CREATE INDEX IF NOT EXISTS idx_archivos_ticket_id ON archivos_ticket(ticket_id)";
$statements[] = "CREATE INDEX IF NOT EXISTS idx_tarea_tiempo_fin ON tarea_tiempo(tarea_id, fecha_fin)";

// 2. Tabla de secuencia para folios
$statements[] = "
    CREATE TABLE IF NOT EXISTS folio_sequence (
        last_id INT UNSIGNED NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
";
$statements[] = "INSERT IGNORE INTO folio_sequence (last_id) SELECT COALESCE(MAX(id), 0) FROM tickets";

// 3. Trigger para folios automÃ¡ticos (BEFORE INSERT)
$statements[] = "DROP TRIGGER IF EXISTS trg_tickets_before_insert";
$statements[] = "
    CREATE TRIGGER trg_tickets_before_insert
    BEFORE INSERT ON tickets
    FOR EACH ROW
    BEGIN
        DECLARE next_id INT UNSIGNED;
        UPDATE folio_sequence SET last_id = LAST_INSERT_ID(last_id + 1);
        SET next_id = LAST_INSERT_ID();
        SET NEW.folio = CONCAT('TCK-', next_id);
    END
";

// 4. Tabla de presencia de agentes
$statements[] = "
    CREATE TABLE IF NOT EXISTS ticket_presencia (
        ticket_id INT UNSIGNED NOT NULL,
        usuario_id INT UNSIGNED NOT NULL,
        ultimo_ping DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (ticket_id, usuario_id),
        FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
        FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
";

// 5. Tabla de polÃ­ticas SLA
$statements[] = "
    CREATE TABLE IF NOT EXISTS sla_politicas (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        prioridad ENUM('baja','media','alta','urgente') NOT NULL UNIQUE,
        tiempo_respuesta_minutos INT UNSIGNED NOT NULL COMMENT 'Tiempo maximo para primera respuesta',
        tiempo_resolucion_minutos INT UNSIGNED DEFAULT NULL COMMENT 'Tiempo maximo para resolucion',
        activo TINYINT(1) NOT NULL DEFAULT 1
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
";
$statements[] = "
    INSERT IGNORE INTO sla_politicas (prioridad, tiempo_respuesta_minutos, tiempo_resolucion_minutos) VALUES
    ('baja', 1440, 10080),
    ('media', 480, 4320),
    ('alta', 120, 1440),
    ('urgente', 30, 360)
";

// Columnas SLA en tickets
$columns = [
    "ALTER TABLE tickets ADD COLUMN IF NOT EXISTS sla_vencio_respuesta TINYINT(1) NOT NULL DEFAULT 0",
    "ALTER TABLE tickets ADD COLUMN IF NOT EXISTS sla_vencio_resolucion TINYINT(1) NOT NULL DEFAULT 0",
    "ALTER TABLE tickets ADD COLUMN IF NOT EXISTS primera_respuesta_at DATETIME DEFAULT NULL",
    "ALTER TABLE tickets ADD COLUMN IF NOT EXISTS fecha_resolucion DATETIME DEFAULT NULL",
];
$statements = array_merge($statements, $columns);
$statements[] = "ALTER TABLE tickets MODIFY COLUMN folio VARCHAR(20) NOT NULL";

// 6. Tabla de respuestas predefinidas
$statements[] = "
    CREATE TABLE IF NOT EXISTS respuestas_predefinidas (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        titulo VARCHAR(100) NOT NULL,
        contenido TEXT NOT NULL,
        categoria VARCHAR(50) DEFAULT NULL,
        activo TINYINT(1) NOT NULL DEFAULT 1,
        fecha_creacion DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
";
$statements[] = "
    INSERT IGNORE INTO respuestas_predefinidas (titulo, contenido, categoria) VALUES
    ('Solicitud recibida', '<p>Hemos recibido su solicitud y sera atendida a la brevedad. Gracias por contactarnos.</p>', 'general'),
    ('Solicitud escalada', '<p>Su caso ha sido escalado al departamento correspondiente para su revision. Le mantendremos informado.</p>', 'general'),
    ('Solicitud resuelta', '<p>Informamos que su solicitud ha sido resuelta. Por favor confirme si queda satisfecho con la solucion.</p>', 'general'),
    ('Solicitar mas informacion', '<p>Para poder dar seguimiento a su caso, necesitamos que nos proporcione mas detalles sobre el problema que esta experimentando.</p>', 'general'),
    ('Ticket cerrado por inactividad', '<p>Debido a la falta de respuesta, procederemos a cerrar este ticket. Si requiere ayuda adicional, no dude en abrir un nuevo ticket.</p>', 'general')
";

// 7. Tabla de artÃ­culos de base de conocimientos
$statements[] = "
    CREATE TABLE IF NOT EXISTS articulos_base (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        titulo VARCHAR(255) NOT NULL,
        contenido TEXT NOT NULL,
        palabras_clave TEXT COMMENT 'Terminos separados por coma para busqueda',
        activo TINYINT(1) NOT NULL DEFAULT 1,
        fecha_creacion DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FULLTEXT INDEX idx_articulos_busqueda (titulo, contenido, palabras_clave)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
";
$statements[] = "
    INSERT IGNORE INTO articulos_base (titulo, contenido, palabras_clave) VALUES
    ('Como restablecer tu contrasena', '<p>Para restablecer tu contrasena, ve a la pagina de inicio y haz clic en \"Olvidaste tu contrasena?\". Ingresa tu correo electronico y recibiras un enlace para crear una nueva contrasena.</p>', 'contrasena, password, olvide, acceso, login, restablecer'),
    ('Como crear un nuevo ticket', '<p>Para crear un nuevo ticket, haz clic en el boton \"Nuevo Ticket\" desde el Dashboard o desde Mis Tickets. Completa el formulario con el titulo y descripcion de tu solicitud y selecciona la prioridad adecuada.</p>', 'ticket, crear, nuevo, solicitud, abrir, reportar'),
    ('Tiempos de respuesta del soporte', '<p>Nuestro equipo de soporte se compromete a responder dentro de los siguientes plazos segun la prioridad: Baja (24h), Media (8h), Alta (2h), Urgente (30min).</p>', 'sla, tiempo, respuesta, soporte, prioridad, espera')
";

// 8. Tabla de split de tickets
$statements[] = "
    CREATE TABLE IF NOT EXISTS ticket_split (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        ticket_origen_id INT UNSIGNED NOT NULL,
        ticket_nuevo_id INT UNSIGNED NOT NULL,
        comentario_id INT UNSIGNED NOT NULL,
        usuario_id INT UNSIGNED NOT NULL,
        fecha_creacion DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (ticket_origen_id) REFERENCES tickets(id) ON DELETE CASCADE,
        FOREIGN KEY (ticket_nuevo_id) REFERENCES tickets(id) ON DELETE CASCADE,
        FOREIGN KEY (comentario_id) REFERENCES comentarios_ticket(id) ON DELETE CASCADE,
        FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
";
$statements[] = "ALTER TABLE comentarios_ticket ADD COLUMN IF NOT EXISTS es_split_origen TINYINT(1) NOT NULL DEFAULT 0";

// â”€â”€ Ejecutar todas las sentencias â”€â”€
$count = 0;
foreach ($statements as $sql) {
    $sql = trim($sql);
    if (empty($sql)) continue;
    try {
        $pdo->exec($sql);
        $count++;
    } catch (PDOException $e) {
        // Ignore "duplicate column" or "duplicate key" errors for IF NOT EXISTS patterns
        if (strpos($e->getMessage(), 'Duplicate column') !== false) {
            $count++;
            continue;
        }
        if (strpos($e->getMessage(), 'Duplicate key name') !== false) {
            $count++;
            continue;
        }
        // Re-throw for real errors
        throw $e;
    }
}

echo "OK - Applied {$count} database changes.\n";

