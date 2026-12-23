<?php
// Database connectivity: PHP connects to MySQL (WampServer) using PDO.
$host = 'localhost';
$db   = 'galla_petti';
$user = 'root';   // WampServer default user
$pass = '';       // WampServer default password is empty

$dsn = "mysql:host=$host;dbname=$db;charset=utf8mb4";

try {
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION, // throw on any SQL error
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,       // rows as arrays
        PDO::ATTR_EMULATE_PREPARES   => false,                  // real prepared statements
    ]);
} catch (PDOException $e) {
    die('Database connection failed: ' . htmlspecialchars($e->getMessage()));
}
