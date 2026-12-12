<?php

declare(strict_types=1);

function db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $host = (string) config('db.host', '127.0.0.1');
    $port = (string) config('db.port', '3306');
    $name = (string) config('db.name', '');
    $charset = (string) config('db.charset', 'utf8mb4');
    $user = (string) config('db.user', '');
    $pass = (string) config('db.pass', '');

    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', $host, $port, $name, $charset);

    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec('SET time_zone = ' . $pdo->quote(mysql_session_timezone_offset()));

    return $pdo;
}

function mysql_session_timezone_offset(): string
{
    $timezone = new DateTimeZone((string) config('app.timezone', 'Africa/Juba'));
    $offset = $timezone->getOffset(new DateTimeImmutable('now', $timezone));
    $sign = $offset >= 0 ? '+' : '-';
    $absolute = abs($offset);

    return sprintf('%s%02d:%02d', $sign, intdiv($absolute, 3600), intdiv($absolute % 3600, 60));
}
