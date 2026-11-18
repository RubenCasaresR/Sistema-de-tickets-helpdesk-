<?php
/**
 * Application configuration.
 *
 * Reads from .env file via phpdotenv (vlucas/phpdotenv).
 * Falls back to defaults for local development.
 */

// ── Timezone ──
error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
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

define('UPLOAD_PATH', getenv('UPLOAD_PATH') ?: __DIR__ . '/../storage/uploads');
define('UPLOAD_URL', getenv('UPLOAD_URL') ?: BASE_URL . '/storage/uploads');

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
