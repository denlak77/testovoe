<?php

declare(strict_types=1);

namespace Test;

use PDO;
use RuntimeException;

function database(): PDO
{
    $envPath = dirname(__DIR__) . '/.env';
    $settings = is_file($envPath) ? @parse_ini_file($envPath, false, INI_SCANNER_RAW) : [];
    if ($settings === false) {
        throw new RuntimeException('Invalid database configuration.');
    }

    $setting = static function (string $key, string $default = '') use ($settings): string {
        $value = getenv($key);
        return $value === false ? ($settings[$key] ?? $default) : $value;
    };

    $host = $setting('DB_HOST', '127.0.0.1');
    $port = $setting('DB_PORT', '3306');
    $database = $setting('DB_NAME', 'test');
    $user = $setting('DB_USER', 'test');
    $password = $setting('DB_PASSWORD');
    if ($password === '') {
        throw new RuntimeException('Database password is required.');
    }

    $connection = new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4", $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $connection->exec("SET time_zone = '+03:00'");
    return $connection;
}
