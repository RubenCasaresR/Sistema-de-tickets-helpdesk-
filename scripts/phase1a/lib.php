<?php
declare(strict_types=1);

function phase1a_allowed_databases(): array
{
    return [
        'helpdesk_v2_dev',
        'helpdesk_phase1a_partial',
        'helpdesk_phase1a_edge',
        'helpdesk_phase1a_fresh',
        'helpdesk_phase1a_restore',
    ];
}

function phase1a_default_secret_path(): string
{
    $localAppData = getenv('LOCALAPPDATA') ?: '';
    return rtrim($localAppData, '\\/') . '\\HelpDesk\\test-env\\secrets\\db-migrator.env';
}

function phase1a_resolve_secret_path(?string $path = null): string
{
    if ($path !== null && $path !== '' && !str_starts_with($path, '--')) {
        return $path;
    }
    $env = getenv('PHASE1A_SECRETS') ?: '';
    return $env !== '' ? $env : phase1a_default_secret_path();
}

function phase1a_load_settings(string $secretPath): array
{
    if (!is_file($secretPath)) {
        throw new RuntimeException('No existe el archivo de credenciales del migrador.');
    }
    $settings = [];
    foreach (file($secretPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (str_starts_with(trim($line), '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $settings[trim($key)] = trim($value);
    }
    foreach (['DB_HOST', 'DB_PORT', 'DB_USER', 'DB_PASS'] as $key) {
        if (!array_key_exists($key, $settings)) {
            throw new RuntimeException("Credencial incompleta: {$key}");
        }
    }
    return $settings;
}

function phase1a_assert_local_host(string $host): void
{
    $normalized = strtolower(trim($host));
    if (!in_array($normalized, ['localhost', '127.0.0.1', '::1'], true)) {
        throw new RuntimeException('El host de base de datos no es local; operacion rechazada.');
    }
}

function phase1a_connect(string $database, string $secretPath): PDO
{
    if (!in_array($database, phase1a_allowed_databases(), true)) {
        throw new RuntimeException("Base no autorizada: {$database}");
    }
    $settings = phase1a_load_settings($secretPath);
    phase1a_assert_local_host($settings['DB_HOST']);
    $pdo = new PDO(
        sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $settings['DB_HOST'],
            $settings['DB_PORT'],
            $database
        ),
        $settings['DB_USER'],
        $settings['DB_PASS'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    $pdo->exec("SET time_zone = '+00:00'");
    $selected = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    if ($selected !== $database || !in_array($selected, phase1a_allowed_databases(), true)) {
        throw new RuntimeException("Conexion apuntando a una base no autorizada: {$selected}");
    }
    return $pdo;
}

function phase1a_cli_only(): void
{
    if (PHP_SAPI !== 'cli') {
        http_response_code(403);
        exit('Forbidden');
    }
}
