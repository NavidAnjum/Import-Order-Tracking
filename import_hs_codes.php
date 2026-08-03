<?php
/**
 * One-time importer for HS CODE.xlsx.
 *
 * Creates/refreshes the read-only HS code reference table from the workbook
 * in the project root. Safe to re-run; it truncates only hs_codes.
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');

require_once __DIR__ . '/auth/config.php';

$sourceFile = __DIR__ . '/HS CODE.xlsx';
if (!is_file($sourceFile)) {
    die("HS CODE.xlsx not found.\n");
}

function hsCodeCellValue($cell, array $sharedStrings) {
    $type = (string)$cell['t'];

    if ($type === 's') {
        $idx = isset($cell->v) ? intval((string)$cell->v) : -1;
        return $sharedStrings[$idx] ?? '';
    }

    if ($type === 'inlineStr') {
        if (isset($cell->is->t)) {
            return (string)$cell->is->t;
        }
        $parts = [];
        if (isset($cell->is->r)) {
            foreach ($cell->is->r as $run) {
                $parts[] = (string)$run->t;
            }
        }
        return implode('', $parts);
    }

    return isset($cell->v) ? (string)$cell->v : '';
}

function hsCodeReadWorkbookRows($filePath) {
    $zip = new ZipArchive();
    if ($zip->open($filePath) !== true) {
        throw new RuntimeException('Unable to open workbook.');
    }

    $sharedStrings = [];
    $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
    if ($sharedXml !== false) {
        $shared = simplexml_load_string($sharedXml);
        if ($shared) {
            foreach ($shared->si as $si) {
                $parts = [];
                if (isset($si->t)) {
                    $parts[] = (string)$si->t;
                }
                if (isset($si->r)) {
                    foreach ($si->r as $run) {
                        $parts[] = (string)$run->t;
                    }
                }
                $sharedStrings[] = trim(implode('', $parts));
            }
        }
    }

    $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
    if ($sheetXml === false) {
        $zip->close();
        throw new RuntimeException('sheet1.xml not found in workbook.');
    }

    $sheet = simplexml_load_string($sheetXml);
    $rows = [];
    foreach ($sheet->sheetData->row as $row) {
        $rowNo = intval((string)$row['r']);
        $values = [];
        foreach ($row->c as $cell) {
            $ref = (string)$cell['r'];
            $col = preg_replace('/\d+/', '', $ref);
            $values[$col] = trim(hsCodeCellValue($cell, $sharedStrings));
        }

        $description = $values['B'] ?? '';
        $code = $values['C'] ?? '';
        $descriptionUpper = strtoupper(trim($description));
        $codeTrimmed = trim($code);
        if (
            $rowNo < 4 ||
            $description === '' ||
            $codeTrimmed === '' ||
            $descriptionUpper === 'DESCRIPTION OF GOODS' ||
            $descriptionUpper === 'TOTAL' ||
            $descriptionUpper === 'TOTAL =' ||
            ($codeTrimmed === '-' && strpos($descriptionUpper, 'TOTAL') === 0)
        ) {
            continue;
        }

        $rows[] = [
            'sl_no' => isset($values['A']) && $values['A'] !== '' ? intval($values['A']) : null,
            'description' => preg_replace('/\s+/', ' ', $description),
            'code' => preg_replace('/\s+/', ' ', $code),
            'remarks' => isset($values['D']) ? preg_replace('/\s+/', ' ', $values['D']) : '',
        ];
    }

    $zip->close();
    return $rows;
}

$rows = hsCodeReadWorkbookRows($sourceFile);
if (empty($rows)) {
    die("No HS code rows found.\n");
}

$conn = getDBConnection();
$conn->set_charset('utf8mb4');

$createSql = "
CREATE TABLE IF NOT EXISTS hs_codes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    sl_no INT NULL,
    code VARCHAR(100) NOT NULL,
    description VARCHAR(255) NOT NULL,
    remarks TEXT NULL,
    duty_rate DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    vat_rate DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    source_file VARCHAR(255) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_description_code (description, code),
    KEY idx_code (code),
    KEY idx_description (description)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

if (!$conn->query($createSql)) {
    die("Failed to create hs_codes table: " . $conn->error . "\n");
}

function hsCodeColumnExists($conn, $column) {
    $safe = $conn->real_escape_string($column);
    $res = $conn->query("SHOW COLUMNS FROM hs_codes LIKE '$safe'");
    return $res && $res->num_rows > 0;
}

$columnMigrations = [
    'sl_no' => "ALTER TABLE hs_codes ADD COLUMN sl_no INT NULL AFTER id",
    'remarks' => "ALTER TABLE hs_codes ADD COLUMN remarks TEXT NULL AFTER description",
    'duty_rate' => "ALTER TABLE hs_codes ADD COLUMN duty_rate DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER remarks",
    'vat_rate' => "ALTER TABLE hs_codes ADD COLUMN vat_rate DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER duty_rate",
    'source_file' => "ALTER TABLE hs_codes ADD COLUMN source_file VARCHAR(255) NULL AFTER vat_rate",
    'created_at' => "ALTER TABLE hs_codes ADD COLUMN created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER source_file",
    'updated_at' => "ALTER TABLE hs_codes ADD COLUMN updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at",
];

foreach ($columnMigrations as $column => $sql) {
    if (!hsCodeColumnExists($conn, $column) && !$conn->query($sql)) {
        die("Failed to migrate hs_codes.$column: " . $conn->error . "\n");
    }
}

$indexResult = $conn->query("SHOW INDEX FROM hs_codes");
$indexes = [];
if ($indexResult) {
    while ($idx = $indexResult->fetch_assoc()) {
        $keyName = $idx['Key_name'];
        if (!isset($indexes[$keyName])) {
            $indexes[$keyName] = ['unique' => intval($idx['Non_unique']) === 0, 'columns' => []];
        }
        $indexes[$keyName]['columns'][intval($idx['Seq_in_index'])] = $idx['Column_name'];
    }
}
foreach ($indexes as $keyName => $idx) {
    ksort($idx['columns']);
    $columns = array_values($idx['columns']);
    if ($keyName !== 'PRIMARY' && $idx['unique'] && $columns === ['code']) {
        $safeKey = str_replace('`', '``', $keyName);
        if (!$conn->query("ALTER TABLE hs_codes DROP INDEX `$safeKey`")) {
            die("Failed to drop old unique code index: " . $conn->error . "\n");
        }
    }
}

if (!isset($indexes['uniq_description_code'])) {
    @$conn->query("ALTER TABLE hs_codes ADD UNIQUE KEY uniq_description_code (description, code)");
}

if (!$conn->query("TRUNCATE TABLE hs_codes")) {
    die("Failed to clear hs_codes table: " . $conn->error . "\n");
}

$stmt = $conn->prepare("INSERT INTO hs_codes (sl_no, description, code, remarks, source_file) VALUES (?, ?, ?, ?, ?)");
if (!$stmt) {
    die("Failed to prepare insert: " . $conn->error . "\n");
}

$inserted = 0;
$sourceName = basename($sourceFile);
foreach ($rows as $row) {
    $slNo = $row['sl_no'];
    $stmt->bind_param('issss', $slNo, $row['description'], $row['code'], $row['remarks'], $sourceName);
    if (!$stmt->execute()) {
        die("Failed inserting {$row['description']} / {$row['code']}: " . $stmt->error . "\n");
    }
    $inserted++;
}

$stmt->close();
$conn->close();

echo "Imported {$inserted} HS code rows into hs_codes.\n";
