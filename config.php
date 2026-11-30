<?php
declare(strict_types=1);

$dbHost = '127.0.0.1';
$dbPort = '3307';
$dbName = 'alumni_tracker';
$dbUser = 'root';
$dbPassword = '';

try {
    $pdo = new PDO(
        "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4",
        $dbUser,
        $dbPassword,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
    $dbError = null;
} catch (PDOException $exception) {
    error_log('Alumni tracker database connection failed: ' . $exception->getMessage());
    $pdo = null;
    $dbError = $exception->getMessage();
}
