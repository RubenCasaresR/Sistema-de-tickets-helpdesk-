<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/security_headers.php';
enviarCabecerasSeguridad();

$__authenticated = isset($_SESSION['logged_in']) && $_SESSION['logged_in'] === true;
$__rol = $_SESSION['rol'] ?? '';
$__isStaff = $__authenticated && in_array($__rol, ['soporte', 'admin'], true);
$__isAdmin = $__authenticated && $__rol === 'admin';
$__currentPage = basename($_SERVER['PHP_SELF']);
$__titles = [
    'panel_admin.php' => 'Resumen operativo',
    'mis_tickets.php' => 'Mis tickets',
    'ver_ticket.php' => 'Detalle del ticket',
    'crear_ticket.php' => 'Nuevo ticket',
    'editar_ticket.php' => 'Editar ticket',
    'tareas.php' => 'Gestor de tareas',
    'tarea_ver.php' => 'Detalle de tarea',
    'tarea_form.php' => 'Tarea',
    'reportes.php' => 'Reportes',
    'perfil.php' => 'Mi perfil',
    'login.php' => 'Iniciar sesión',
    'register.php' => 'Crear cuenta',
    'recuperar.php' => 'Recuperar acceso',
    'usuarios.php' => 'Usuarios',
    'usuario_editar.php' => 'Editar usuario',
    'categorias.php' => 'Categorías',
    'etiquetas.php' => 'Etiquetas',
];
$__displayTitle = isset($page_title) && $page_title !== '' ? $page_title : ($__titles[$__currentPage] ?? 'HelpDesk');
$__nombre = $_SESSION['nombre'] ?? '';
$__iniciales = '';
if ($__nombre !== '') {
    if (function_exists('mb_substr')) {
        $__iniciales = mb_strtoupper(mb_substr($__nombre, 0, 2, 'UTF-8'), 'UTF-8');
    } else {
        $__iniciales = strtoupper(substr($__nombre, 0, 2));
    }
}
$__roleLabels = ['admin' => 'Administrador', 'soporte' => 'Soporte', 'cliente' => 'Cliente'];
$__roleLabel = $__roleLabels[$__rol] ?? ucfirst($__rol);
$__bodyClass = trim(($body_class ?? '') . ' ' . ($__authenticated ? 'app-body is-authenticated' : 'app-body is-public'));
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($__displayTitle) ?> — Helpdesk</title>
    <link rel="icon" type="image/svg+xml" href="<?= url('assets/img/favicon.svg') ?>">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/quill@2.0.3/dist/quill.snow.css">
    <link rel="stylesheet" href="<?= url('assets/css/style.css') ?>">
    <link rel="stylesheet" href="<?= url('assets/css/redesign.css') ?>">
    <?php if (function_exists('generarTokenCSRF')): ?>
    <meta name="csrf-token" content="<?= htmlspecialchars(generarTokenCSRF()) ?>">
    <meta name="user-id" content="<?= (int) ($_SESSION['usuario_id'] ?? 0) ?>">
    <?php endif; ?>
    <script>window.BASE_URL = '<?= BASE_URL ?>';</script>
</head>
<body class="<?= htmlspecialchars($__bodyClass) ?>">
<div class="toast-container" id="toastContainer"></div>
<?php if ($__authenticated): ?>
<div class="app-shell <?= $__isStaff ? 'app-shell--staff' : 'app-shell--client' ?>">
    <?php if ($__isStaff): ?>
    <aside class="app-sidebar" id="mobileNav" aria-label="Navegación principal">
        <a href="<?= url('panel_admin.php') ?>" class="sidebar-brand">
            <span class="brand-mark" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/><path d="M9 10h.01M12 10h.01M15 10h.01"/></svg>
            </span>
            <span class="brand-copy">
                <strong>HelpDesk</strong>
                <span>Centro de soporte</span>
            </span>
        </a>
        <div class="sidebar-nav">
            <span class="nav-section-label">Operación</span>
            <nav class="main-nav">
                <a href="<?= url('panel_admin.php') ?>" class="<?= $__currentPage === 'panel_admin.php' ? 'active' : '' ?>">
                    <span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg></span>
                    <span>Panel</span>
                </a>
                <a href="<?= url('tareas.php') ?>" class="<?= $__currentPage === 'tareas.php' || strpos($__currentPage, 'tarea_') === 0 ? 'active' : '' ?>">
                    <span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3L22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg></span>
                    <span>Tareas</span>
                    <?php
                    $__navPendientes = 0;
                    $__navCacheKey = 'nav_tareas_pendientes';
                    $__navCacheTime = 30;
                    if (isset($_SESSION[$__navCacheKey . '_time']) && time() - $_SESSION[$__navCacheKey . '_time'] < $__navCacheTime) {
                        $__navPendientes = (int) ($_SESSION[$__navCacheKey] ?? 0);
                    } else {
                        try {
                            $__navPdo = obtenerConexion();
                            $__navStmt = $__navPdo->query("SELECT COUNT(*) AS c FROM tareas WHERE estado IN ('pendiente','en_progreso')");
                            $__navPendientes = (int) $__navStmt->fetch()['c'];
                            $_SESSION[$__navCacheKey] = $__navPendientes;
                            $_SESSION[$__navCacheKey . '_time'] = time();
                        } catch (Exception $e) {}
                    }
                    if ($__navPendientes > 0): ?>
                        <span class="nav-badge"><?= $__navPendientes > 99 ? '99+' : $__navPendientes ?></span>
                    <?php endif; ?>
                </a>
                <a href="<?= url('reportes.php') ?>" class="<?= $__currentPage === 'reportes.php' ? 'active' : '' ?>">
                    <span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 5-6"/></svg></span>
                    <span>Reportes</span>
                </a>
            </nav>
            <?php if ($__isAdmin): ?>
            <span class="nav-section-label">Administración</span>
            <div class="sidebar-admin" id="adminDropdown">
                <button type="button" class="nav-dropdown-btn" id="adminDropdownBtn" data-static="true" aria-expanded="true" aria-controls="adminDropdownMenu">
                    <span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6z"/><path d="M19.4 15a1.7 1.7 0 0 0 .34 1.88l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06A1.7 1.7 0 0 0 15 19.4a1.7 1.7 0 0 0-1 .6 1.7 1.7 0 0 0-.4 1.1V21a2 2 0 1 1-4 0v-.09A1.7 1.7 0 0 0 8.6 19.4a1.7 1.7 0 0 0-1.88.34l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.7 1.7 0 0 0 4.6 15a1.7 1.7 0 0 0-.6-1 1.7 1.7 0 0 0-1.1-.4H3a2 2 0 1 1 0-4h.09A1.7 1.7 0 0 0 4.6 8.6a1.7 1.7 0 0 0-.34-1.88l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.7 1.7 0 0 0 9 4.6a1.7 1.7 0 0 0 1-.6 1.7 1.7 0 0 0 .4-1.1V3a2 2 0 1 1 4 0v.09A1.7 1.7 0 0 0 15.4 4.6a1.7 1.7 0 0 0 1.88-.34l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.7 1.7 0 0 0 19.4 9c.14.36.36.7.6 1 .3.27.68.4 1.1.4H21a2 2 0 1 1 0 4h-.09a1.7 1.7 0 0 0-1.51.6z"/></svg></span>
                    <span>Administración</span>
                </button>
                <div class="sidebar-subnav open" id="adminDropdownMenu">
                    <a href="<?= url('admin/usuarios.php') ?>" class="<?= $__currentPage === 'usuarios.php' || $__currentPage === 'usuario_editar.php' ? 'active' : '' ?>">Usuarios</a>
                    <a href="<?= url('admin/categorias.php') ?>" class="<?= $__currentPage === 'categorias.php' ? 'active' : '' ?>">Categorías</a>
                    <a href="<?= url('admin/etiquetas.php') ?>" class="<?= $__currentPage === 'etiquetas.php' ? 'active' : '' ?>">Etiquetas</a>
                </div>
            </div>
            <?php endif; ?>
        </div>
        <div class="sidebar-footer">
            <a href="<?= url('perfil.php') ?>" class="sidebar-user">
                <span class="user-avatar" aria-hidden="true"><?= htmlspecialchars($__iniciales) ?></span>
                <span class="sidebar-user-copy">
                    <strong><?= htmlspecialchars($__nombre) ?></strong>
                    <span><?= htmlspecialchars($__roleLabel) ?></span>
                </span>
            </a>
        </div>
    </aside>
    <button type="button" class="sidebar-backdrop" id="sidebarBackdrop" aria-label="Cerrar menú"></button>
    <?php endif; ?>
    <div class="app-main">
        <header class="site-header" id="siteHeader">
            <div class="header-inner">
                <?php if ($__isStaff): ?>
                <button class="mobile-menu-btn" id="mobileMenuBtn" aria-label="Abrir menú" aria-expanded="false" aria-controls="mobileNav">&#9776;</button>
                <?php else: ?>
                <a href="<?= url('mis_tickets.php') ?>" class="site-logo">
                    <span class="brand-mark" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/><path d="M8 10h.01M12 10h.01M16 10h.01"/></svg>
                    </span>
                    <span class="brand-word">Help<span class="brand-accent">Desk</span></span>
                </a>
                <?php endif; ?>
                <div class="topbar-context">
                    <span class="topbar-kicker"><?= $__isStaff ? 'Centro de soporte' : 'Portal de cliente' ?></span>
                    <h1 class="topbar-title"><?= htmlspecialchars($__displayTitle) ?></h1>
                </div>
                <div class="header-actions">
                    <button class="theme-toggle" id="themeToggle" aria-label="Cambiar tema">
                        <svg id="themeIcon" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <circle cx="12" cy="12" r="5"/><path d="M12 1v2M12 21v2M4.22 4.22l1.42 1.42M18.36 18.36l1.42 1.42M1 12h2M21 12h2M4.22 19.78l1.42-1.42M18.36 5.64l1.42-1.42"/>
                        </svg>
                    </button>
                    <?php if ($__isStaff): ?>
                        <?php
                        $__navAlerts = 0;
                        $__navCacheKey = 'nav_alerts_count';
                        $__navCacheTime = 30;
                        if (isset($_SESSION[$__navCacheKey . '_time']) && time() - $_SESSION[$__navCacheKey . '_time'] < $__navCacheTime) {
                            $__navAlerts = (int) ($_SESSION[$__navCacheKey] ?? 0);
                        } else {
                            try {
                                $pdo = obtenerConexion();
                                $__navStmt2 = $pdo->query("
                                    SELECT COUNT(*) AS total FROM tickets
                                    WHERE (prioridad = 'urgente' AND asignado_id IS NULL)
                                       OR (estado = 'abierto' AND fecha_creacion <= NOW() - INTERVAL 48 HOUR)
                                ");
                                $__navAlerts = (int) $__navStmt2->fetch()['total'];
                                $_SESSION[$__navCacheKey] = $__navAlerts;
                                $_SESSION[$__navCacheKey . '_time'] = time();
                            } catch (PDOException $e) {
                                $__navAlerts = 0;
                            }
                        }
                        if (!isset($pdo)) {
                            try { $pdo = obtenerConexion(); } catch (PDOException $e) { $pdo = null; }
                        }
                        ?>
                        <div class="bell-container">
                            <button class="bell-btn" id="bellBtn" aria-label="Notificaciones">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
                            </button>
                            <span class="bell-dot <?= $__navAlerts > 0 ? 'has-alerts' : '' ?>" id="bellDot"></span>
                            <div class="notifications-dropdown" id="notifDropdown">
                                <div class="notifications-header">
                                    <span>Notificaciones</span>
                                    <span style="font-weight:400;font-size:0.78rem;color:var(--hd-text-muted)"><?= $__navAlerts ?> alertas</span>
                                </div>
                                <ul class="notifications-list" id="notifList">
                                    <?php if ($__navAlerts > 0 && $pdo): ?>
                                        <?php
                                        $__navNotifStmt = $pdo->query("
                                            (SELECT 'urgente' AS tipo, id, folio, titulo, fecha_creacion FROM tickets WHERE prioridad = 'urgente' AND asignado_id IS NULL)
                                            UNION ALL
                                            (SELECT 'vencido' AS tipo, id, folio, titulo, fecha_creacion FROM tickets WHERE estado = 'abierto' AND fecha_creacion <= NOW() - INTERVAL 48 HOUR)
                                            ORDER BY fecha_creacion DESC
                                            LIMIT 10
                                        ");
                                        while ($__navNotif = $__navNotifStmt->fetch()):
                                        ?>
                                        <a href="<?= url('ver_ticket.php?id=' . (int) $__navNotif['id']) ?>" class="notification-link">
                                            <li class="notification-item">
                                                <span class="notif-icon <?= $__navNotif['tipo'] === 'urgente' ? 'is-urgent' : 'is-late' ?>" aria-hidden="true">
                                                    <?php if ($__navNotif['tipo'] === 'urgente'): ?>
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><path d="M10.3 3.9L1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                                                    <?php else: ?>
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15.5 14"/></svg>
                                                    <?php endif; ?>
                                                </span>
                                                <div class="notif-text">
                                                    <?php if ($__navNotif['tipo'] === 'urgente'): ?>
                                                        Ticket <strong><?= htmlspecialchars($__navNotif['folio']) ?></strong> urgente sin asignar
                                                    <?php else: ?>
                                                        Ticket <strong><?= htmlspecialchars($__navNotif['folio']) ?></strong> sin actividad (+48h)
                                                    <?php endif; ?>
                                                </div>
                                                <div class="notif-time"><?= htmlspecialchars($__navNotif['titulo']) ?></div>
                                            </li>
                                        </a>
                                        <?php endwhile; ?>
                                    <?php else: ?>
                                        <li class="notification-empty">No hay alertas pendientes</li>
                                    <?php endif; ?>
                                </ul>
                            </div>
                        </div>
                    <?php endif; ?>
                    <a href="<?= url('perfil.php') ?>" class="user-chip">
                        <span class="user-avatar" aria-hidden="true"><?= htmlspecialchars($__iniciales) ?></span>
                        <span class="user-chip-copy">
                            <strong><?= htmlspecialchars($__nombre) ?></strong>
                            <span><?= htmlspecialchars($__roleLabel) ?></span>
                        </span>
                    </a>
                    <a href="<?= url('logout.php') ?>" class="logout-link">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                        <span>Salir</span>
                    </a>
                </div>
            </div>
        </header>
        <main class="page-wrapper">
<?php else: ?>
<main class="page-wrapper page-wrapper--public">
<?php endif; ?>
