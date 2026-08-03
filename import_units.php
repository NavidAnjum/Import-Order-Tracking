<?php
/**
 * One-time importer for unit.sql.
 *
 * Creates/refreshes division_info in the current app database from the SQL
 * dump in the project root. Safe to re-run; it truncates only division_info.
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');

require_once __DIR__ . '/auth/config.php';

$sourceFile = __DIR__ . '/unit.sql';
if (!is_file($sourceFile)) {
    die("unit.sql not found.\n");
}

$sqlDump = file_get_contents($sourceFile);
if ($sqlDump === false) {
    die("Unable to read unit.sql.\n");
}

$conn = getDBConnection();
$conn->set_charset('utf8mb4');

$createSql = "
CREATE TABLE IF NOT EXISTS division_info (
    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    division_name VARCHAR(50) DEFAULT NULL,
    division_full_name VARCHAR(100) DEFAULT NULL,
    division_address VARCHAR(250) DEFAULT NULL,
    division_location VARCHAR(100) DEFAULT NULL,
    recording_person_id VARCHAR(30) DEFAULT NULL,
    recording_person_name VARCHAR(50) DEFAULT NULL,
    recording_time DATETIME DEFAULT NULL,
    KEY idx_division_name (division_name),
    KEY idx_division_location (division_location)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

if (!$conn->query($createSql)) {
    die("Failed to create division_info table: " . $conn->error . "\n");
}

if (!$conn->query("TRUNCATE TABLE division_info")) {
    die("Failed to clear division_info table: " . $conn->error . "\n");
}

if (!preg_match('/INSERT\s+INTO\s+`division_info`\s*\((.*?)\)\s+VALUES\s*(.*?);/is', $sqlDump, $matches)) {
    die("No division_info INSERT block found in unit.sql.\n");
}

$insertSql = "INSERT INTO `division_info` (" . $matches[1] . ") VALUES " . $matches[2];
if (!$conn->query($insertSql)) {
    die("Failed to import division_info rows: " . $conn->error . "\n");
}

$count = 0;
$countResult = $conn->query("SELECT COUNT(*) AS total FROM division_info");
if ($countResult && $row = $countResult->fetch_assoc()) {
    $count = intval($row['total']);
}

$conn->close();

echo "Imported {$count} unit rows into division_info.\n";
