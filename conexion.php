<?php
function getPDO(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $host = getenv("DB_HOST") ?: "localhost";
    $port = getenv("DB_PORT") ?: "3306";
    $db   = getenv("DB_NAME") ?: "";
    $user = getenv("DB_USER") ?: "";
    $pass = getenv("DB_PASS") ?: "";

    $dsn = "mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4";
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ];

    if (defined("PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT")) {
        $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = false;
    }

    $pdo = new PDO($dsn, $user, $pass, $options);
    return $pdo;
}