-- 006_auditoria_mejoras.sql
-- ============================================================
-- Migration: Auditoría de Mejoras (Jun 2026)
-- 1. Índices faltantes
-- 2. Trigger para folios automáticos
-- 3. Tabla de secuencia de folios
-- 4. Tabla presencia de agentes
-- 5. Tabla SLA políticas
-- 6. Tabla respuestas predefinidas
-- 7. Tabla artículos base de conocimientos
-- 8. Tabla split de tickets
-- ============================================================

-- 1. ÍNDICES FALTANTES
-- ============================================================
CREATE INDEX IF NOT EXISTS idx_tareas_ticket_id ON tareas(ticket_id) COMMENT 'Optimiza JOIN con tickets';
CREATE INDEX IF NOT EXISTS idx_tickets_estado_prioridad ON tickets(estado, prioridad);
CREATE INDEX IF NOT EXISTS idx_tickets_fecha_creacion ON tickets(fecha_creacion);
CREATE INDEX IF NOT EXISTS idx_comentarios_fecha ON comentarios_ticket(ticket_id, fecha);
CREATE INDEX IF NOT EXISTS idx_historial_fecha ON ticket_historial(ticket_id, fecha_creacion);
CREATE INDEX IF NOT EXISTS idx_archivos_ticket_id ON archivos_ticket(ticket_id);
CREATE INDEX IF NOT EXISTS idx_tarea_tiempo_fin ON tarea_tiempo(tarea_id, fecha_fin);

-- 2. TABLA DE SECUENCIA PARA FOLIOS
-- ============================================================
CREATE TABLE IF NOT EXISTS folio_sequence (
    last_id INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB;

INSERT IGNORE INTO folio_sequence (last_id) VALUES ((SELECT COALESCE(MAX(id), 0) FROM tickets));

-- 3. TRIGGER PARA FOLIOS AUTOMÁTICOS (BEFORE INSERT)
-- ============================================================
DELIMITER //
DROP TRIGGER IF EXISTS trg_tickets_before_insert//
CREATE TRIGGER trg_tickets_before_insert
BEFORE INSERT ON tickets
FOR EACH ROW
BEGIN
    DECLARE next_id INT UNSIGNED;
    UPDATE folio_sequence SET last_id = LAST_INSERT_ID(last_id + 1);
    SET next_id = LAST_INSERT_ID();
    SET NEW.folio = CONCAT('TCK-', LPAD(CAST(next_id AS CHAR), 5, '0'));
END//
DELIMITER ;

-- 4. TABLA DE PRESENCIA DE AGENTES
-- ============================================================
CREATE TABLE IF NOT EXISTS ticket_presencia (
    ticket_id INT UNSIGNED NOT NULL,
    usuario_id INT UNSIGNED NOT NULL,
    ultimo_ping DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (ticket_id, usuario_id),
    FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. TABLA DE POLÍTICAS SLA
-- ============================================================
CREATE TABLE IF NOT EXISTS sla_politicas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    prioridad ENUM('baja','media','alta','urgente') NOT NULL UNIQUE,
    tiempo_respuesta_minutos INT UNSIGNED NOT NULL COMMENT 'Tiempo máximo para primera respuesta',
    tiempo_resolucion_minutos INT UNSIGNED DEFAULT NULL COMMENT 'Tiempo máximo para resolución',
    activo TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO sla_politicas (prioridad, tiempo_respuesta_minutos, tiempo_resolucion_minutos) VALUES
('baja', 1440, 10080),
('media', 480, 4320),
('alta', 120, 1440),
('urgente', 30, 360);

ALTER TABLE tickets ADD COLUMN IF NOT EXISTS sla_vencio_respuesta TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE tickets ADD COLUMN IF NOT EXISTS sla_vencio_resolucion TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE tickets ADD COLUMN IF NOT EXISTS primera_respuesta_at DATETIME DEFAULT NULL;

-- 6. TABLA DE RESPUESTAS PREDEFINIDAS
-- ============================================================
CREATE TABLE IF NOT EXISTS respuestas_predefinidas (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    titulo VARCHAR(100) NOT NULL,
    contenido TEXT NOT NULL,
    categoria VARCHAR(50) DEFAULT NULL,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    fecha_creacion DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO respuestas_predefinidas (titulo, contenido, categoria) VALUES
('Solicitud recibida', '<p>Hemos recibido su solicitud y será atendida a la brevedad. Gracias por contactarnos.</p>', 'general'),
('Solicitud escalada', '<p>Su caso ha sido escalado al departamento correspondiente para su revisión. Le mantendremos informado.</p>', 'general'),
('Solicitud resuelta', '<p>Informamos que su solicitud ha sido resuelta. Por favor confirme si queda satisfecho con la solución.</p>', 'general'),
('Solicitar más información', '<p>Para poder dar seguimiento a su caso, necesitamos que nos proporcione más detalles sobre el problema que está experimentando.</p>', 'general'),
('Ticket cerrado por inactividad', '<p>Debido a la falta de respuesta, procederemos a cerrar este ticket. Si requiere ayuda adicional, no dude en abrir un nuevo ticket.</p>', 'general');

-- 7. TABLA DE ARTÍCULOS DE BASE DE CONOCIMIENTOS
-- ============================================================
CREATE TABLE IF NOT EXISTS articulos_base (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    titulo VARCHAR(255) NOT NULL,
    contenido TEXT NOT NULL,
    palabras_clave TEXT COMMENT 'Términos separados por coma para búsqueda',
    activo TINYINT(1) NOT NULL DEFAULT 1,
    fecha_creacion DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FULLTEXT INDEX idx_articulos_busqueda (titulo, contenido, palabras_clave)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO articulos_base (titulo, contenido, palabras_clave) VALUES
('Cómo restablecer tu contraseña', '<p>Para restablecer tu contraseña, ve a la página de inicio y haz clic en "¿Olvidaste tu contraseña?". Ingresa tu correo electrónico y recibirás un enlace para crear una nueva contraseña.</p>', 'contraseña, password, olvidé, acceso, login, restablecer'),
('Cómo crear un nuevo ticket', '<p>Para crear un nuevo ticket, haz clic en el botón "Nuevo Ticket" desde el Dashboard o desde Mis Tickets. Completa el formulario con el título y descripción de tu solicitud y selecciona la prioridad adecuada.</p>', 'ticket, crear, nuevo, solicitud, abrir, reportar'),
('Tiempos de respuesta del soporte', '<p>Nuestro equipo de soporte se compromete a responder dentro de los siguientes plazos según la prioridad: Baja (24h), Media (8h), Alta (2h), Urgente (30min).</p>', 'sla, tiempo, respuesta, soporte, prioridad, espera');

-- 8. TABLA DE SPLIT DE TICKETS
-- ============================================================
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE comentarios_ticket ADD COLUMN IF NOT EXISTS es_split_origen TINYINT(1) NOT NULL DEFAULT 0;
