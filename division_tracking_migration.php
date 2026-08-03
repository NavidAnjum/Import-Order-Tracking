<?php
/**
 * One-time/idempotent migration for requisition division tracking.
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');

require_once __DIR__ . '/auth/config.php';

$conn = getDBConnection();
$conn->set_charset('utf8mb4');

function migrationColumnExists($conn, $table, $column) {
    $stmt = $conn->prepare("
        SELECT COUNT(*) AS cnt
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND COLUMN_NAME = ?
    ");
    $stmt->bind_param("ss", $table, $column);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return intval($row['cnt'] ?? 0) > 0;
}

function migrationIndexExists($conn, $table, $indexName) {
    $stmt = $conn->prepare("
        SELECT COUNT(*) AS cnt
        FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND INDEX_NAME = ?
    ");
    $stmt->bind_param("ss", $table, $indexName);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return intval($row['cnt'] ?? 0) > 0;
}

function migrationFindUniqueSingleColumnIndex($conn, $table, $column) {
    $stmt = $conn->prepare("
        SELECT INDEX_NAME
        FROM INFORMATION_SCHEMA.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND NON_UNIQUE = 0
          AND INDEX_NAME <> 'PRIMARY'
        GROUP BY INDEX_NAME
        HAVING COUNT(*) = 1
           AND MAX(CASE WHEN COLUMN_NAME = ? THEN 1 ELSE 0 END) = 1
        LIMIT 1
    ");
    $stmt->bind_param("ss", $table, $column);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $row['INDEX_NAME'] ?? '';
}

function migrationUniqueIndexForColumnsExists($conn, $table, $columns) {
    $expectedColumns = implode(',', $columns);
    $stmt = $conn->prepare("
        SELECT COUNT(*) AS cnt
        FROM (
            SELECT INDEX_NAME,
                   GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS indexed_columns
            FROM INFORMATION_SCHEMA.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = ?
              AND NON_UNIQUE = 0
              AND INDEX_NAME <> 'PRIMARY'
            GROUP BY INDEX_NAME
        ) idx
        WHERE idx.indexed_columns = ?
    ");
    $stmt->bind_param("ss", $table, $expectedColumns);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return intval($row['cnt'] ?? 0) > 0;
}

$columns = [
    ['users', 'division_name', "ALTER TABLE users ADD COLUMN division_name VARCHAR(50) NULL AFTER department_id"],
    ['requisitions', 'division_name', "ALTER TABLE requisitions ADD COLUMN division_name VARCHAR(50) NULL AFTER department"],
    ['requisitions', 'uploaded_by_user_id', "ALTER TABLE requisitions ADD COLUMN uploaded_by_user_id INT NULL AFTER status"],
    ['requisitions', 'uploaded_by_username', "ALTER TABLE requisitions ADD COLUMN uploaded_by_username VARCHAR(100) NULL AFTER uploaded_by_user_id"],
];

foreach ($columns as $column) {
    if (!migrationColumnExists($conn, $column[0], $column[1])) {
        if (!$conn->query($column[2])) {
            die("Failed adding {$column[0]}.{$column[1]}: {$conn->error}\n");
        }
        echo "Added {$column[0]}.{$column[1]}\n";
    }
}

$conn->query("UPDATE requisitions SET division_name = 'NTTML' WHERE division_name IS NULL OR division_name = ''");
$conn->query("UPDATE users u LEFT JOIN user_roles ur ON ur.user_id = u.id LEFT JOIN roles r ON r.id = ur.role_id SET u.division_name = 'NTTML' WHERE (u.id = 1 OR ur.role_id = 1 OR LOWER(r.name) LIKE '%admin%') AND (u.division_name IS NULL OR u.division_name = '')");
$conn->query("UPDATE users SET division_name = 'ZUAL' WHERE LOWER(username) LIKE '%store%' AND (division_name IS NULL OR division_name = '')");
$conn->query("UPDATE users u LEFT JOIN user_roles ur ON ur.user_id = u.id LEFT JOIN roles r ON r.id = ur.role_id SET u.division_name = 'ZUAL' WHERE (LOWER(u.username) LIKE '%store%' OR LOWER(r.name) LIKE '%store%' OR (r.id IS NULL AND ur.role_id = 6)) AND (u.division_name IS NULL OR u.division_name = '')");

$oldReqNoUniqueIndex = migrationFindUniqueSingleColumnIndex($conn, 'requisitions', 'req_no');
if ($oldReqNoUniqueIndex !== '') {
    $safeIndexName = str_replace('`', '``', $oldReqNoUniqueIndex);
    if (!$conn->query("ALTER TABLE requisitions DROP INDEX `$safeIndexName`")) {
        die("Failed dropping old requisitions.$oldReqNoUniqueIndex unique index: {$conn->error}\n");
    }
    echo "Dropped old unique $oldReqNoUniqueIndex index.\n";
}

if (!migrationUniqueIndexForColumnsExists($conn, 'requisitions', ['req_no', 'division_name'])) {
    if (!$conn->query("ALTER TABLE requisitions ADD UNIQUE KEY uniq_req_no_division (req_no, division_name)")) {
        die("Failed adding requisitions req_no/division unique index: {$conn->error}\n");
    }
    echo "Added unique req_no + division_name index.\n";
}

echo "Backfilled current requisitions to NTTML.\n";
echo "Backfilled admin users to NTTML and Store/Warehouse users to ZUAL.\n";

$result = $conn->query("SELECT division_name, COUNT(*) AS total FROM requisitions GROUP BY division_name ORDER BY division_name");
if ($result) {
    while ($row = $result->fetch_assoc()) {
        echo "Requisitions {$row['division_name']}: {$row['total']}\n";
    }
}

$conn->close();
