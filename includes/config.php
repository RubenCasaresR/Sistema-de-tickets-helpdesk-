<?php
/**
 * Application configuration.
 *
 * Reads from .env file via phpdotenv (vlucas/phpdotenv).
 * Falls back to defaults for local development.
 */

// ── Timezone ──
error_reporting(E_ALL);
date_default_timezone_set('UTC');

// ── Load .env ──
// Nota: se agrega PutenvAdapter para que getenv() lea las variables en
// produccion (phpdotenv por defecto solo puebla $_ENV/$_SERVER).
$repository = Dotenv\Repository\RepositoryBuilder::createWithDefaultAdapters()
    ->addAdapter(Dotenv\Repository\Adapter\PutenvAdapter::class)
    ->immutable()
    ->make();
$dotenv = Dotenv\Dotenv::create($repository, __DIR__ . '/..');
$dotenv->safeLoad();

define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
define('DB_NAME', getenv('DB_NAME') ?: 'helpdesk');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') ?: '');

define('BASE_URL', getenv('BASE_URL') ?: '/helpdesk');
define('SESSION_LIFETIME', (int) (getenv('SESSION_LIFETIME') ?: 28800));

define('UPLOAD_PATH', getenv('UPLOAD_PATH') ?: dirname(__DIR__, 2) . '/helpdesk_storage/uploads');
define('UPLOAD_URL', getenv('UPLOAD_URL') ?: BASE_URL . '/storage/uploads');

$appEnv = strtolower((string) (getenv('APP_ENV') ?: 'production'));
if (!defined('APP_ENV')) {
    define('APP_ENV', $appEnv);
}
$isDevelopment = APP_ENV === 'development';
$isTesting = APP_ENV === 'testing';

if ($isTesting) {
    if (DB_NAME !== 'helpdesk_v2_dev') {
        throw new RuntimeException('El entorno de pruebas apunta a una base de datos no autorizada.');
    }

    $sessionPath = getenv('SESSION_SAVE_PATH') ?: __DIR__ . '/../runtime/sessions';
    if (!is_dir($sessionPath)) {
        @mkdir($sessionPath, 0700, true);
    }
    if (session_status() === PHP_SESSION_NONE) {
        session_save_path($sessionPath);
        session_name(getenv('SESSION_NAME') ?: 'HELPDESK_TEST_SESSID');
    }
}

$logTarget = getenv('LOG_PATH');
if ($logTarget === false || $logTarget === '') {
    $logTarget = $isTesting ? (getenv('TEST_LOG_PATH') ?: '') : '';
}
if ($logTarget === '') {
    $logTarget = $isTesting ? __DIR__ . '/../storage/logs' : __DIR__ . '/../logs';
}
if (is_dir($logTarget) || !preg_match('/\.log$/i', $logTarget)) {
    $logTarget = rtrim(str_replace('\\', '/', $logTarget), '/') . '/php-error.log';
}
$logDir = dirname($logTarget);
if (!is_dir($logDir)) {
    @mkdir($logDir, 0700, true);
}
ini_set('error_log', $logTarget);
ini_set('log_errors', '1');
ini_set('display_errors', $isDevelopment ? '1' : '0');
ini_set('display_startup_errors', $isDevelopment ? '1' : '0');
ini_set('html_errors', $isDevelopment ? '1' : '0');

if (!$isDevelopment && !$isTesting) {
    $dbUserConfigurado = getenv('DB_USER');
    $dbPassConfigurado = getenv('DB_PASS');

    if ($dbUserConfigurado === false || trim((string) $dbUserConfigurado) === ''
        || $dbPassConfigurado === false || (string) $dbPassConfigurado === '') {
        error_log('Helpdesk: configuracion de base de datos incompleta; DB_USER y DB_PASS son obligatorios en produccion.');
        http_response_code(500);
        echo 'Error de configuracion del servidor.';
        exit(1);
    }

    if (strtolower(trim((string) $dbUserConfigurado)) === 'root') {
        error_log('Helpdesk: DB_USER root no esta permitido en produccion.');
        http_response_code(500);
        echo 'Error de configuracion del servidor.';
        exit(1);
    }
}

function url(string $path = ''): string
{
    $base = rtrim(BASE_URL, '/');
    if ($path === '') return $base;
    return $base . '/' . ltrim($path, '/');
}

function redirect(string $path): never
{
    header('Location: ' . url($path));
    exit;
}
