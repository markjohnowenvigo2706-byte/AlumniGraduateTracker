<?php
$host = getenv('ALUMNI_DB_HOST') ?: '127.0.0.1';
$port = getenv('ALUMNI_DB_PORT') ?: '3307';
$database = getenv('ALUMNI_DB_NAME') ?: 'alumni_tracker';
$username = getenv('ALUMNI_DB_USER') ?: 'root';
$password = getenv('ALUMNI_DB_PASSWORD');
$password = $password === false ? '' : $password;
$pdo = null;
$databaseError = null;

try {
    if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
        throw new InvalidArgumentException('ALUMNI_DB_PORT must be a number between 1 and 65535.');
    }

    if (!preg_match('/^[A-Za-z0-9._:-]+$/', $host) || !preg_match('/^[A-Za-z0-9_]+$/', $database)) {
        throw new InvalidArgumentException('The database host or name contains unsupported characters.');
    }

    $pdo = new PDO(
        "mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
} catch (PDOException | InvalidArgumentException $exception) {
    $databaseError = $exception instanceof InvalidArgumentException
        ? $exception->getMessage()
        : "Unable to connect to MySQL/MariaDB at $host:$port using database '$database'. Check that the shared database service is running and verify the settings in config.php.";
    error_log('Database connection failed: ' . $exception->getMessage());
}
?>
