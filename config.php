<?php
$host = '127.0.0.1';
$port = 3307;
$database = 'alumni_tracker';
$username = 'root';
$password = '';
$pdo = null;

try {
    $pdo = new PDO(
        "mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",
        $username,
        $password
    );

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

} catch (PDOException $e) {
    error_log('Database connection failed: ' . $e->getMessage());
}
?>