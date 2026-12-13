<?php
declare(strict_types=1);

// Connection settings for XAMPP's default MariaDB/MySQL (local development only).
// 127.0.0.1 is used instead of "localhost" so Windows does not try a named pipe.
const DB_HOST = '127.0.0.1';
const DB_PORT = 3306;
const DB_USER = 'root';
const DB_PASS = '';
const DB_NAME = 'todo';

/**
 * Returns a shared mysqli connection (utf8mb4, strict error reporting).
 * Throws mysqli_sql_exception on failure.
 */
function db_connect(): mysqli
{
    static $conn = null;

    if ($conn instanceof mysqli) {
        return $conn;
    }

    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
    $conn->set_charset('utf8mb4');

    return $conn;
}
