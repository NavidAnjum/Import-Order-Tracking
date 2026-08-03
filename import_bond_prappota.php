<?php
declare(strict_types=1);

require_once __DIR__ . '/auth/config.php';

const DEFAULT_WORKBOOK = __DIR__ . DIRECTORY_SEPARATOR . 'ZZAL+ NTTML -PRAPPOTA for BOND.xlsx';

function fail(string $message, int $code = 1): void
{
    fwrite(STDERR, $message . PHP_EOL);
    exit($code);
}

function normalizeWhitespace(string $value): string
{
    $value = str_replace(["\r\n", "\r", "\n"], ' ', $value);
    $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
    return trim($value);
}

function excelSerialToDateString($value): ?string
{
    if ($value === null || $value === '') {
        return null;
    }

    if (is_numeric($value)) {
        $serial = (float) $value;
        if ($serial <= 0) {
            return null;
        }

        $unixTime = (int) round(($serial - 25569) * 86400);
        return gmdate('Y-m-d', $unixTime);
    }

    $text = normalizeWhitespace((string) $value);
    if ($text === '') {
        return null;
    }

    $time = strtotime($text);
    return $time ? date('Y-m-d', $time) : null;
}

function parseNumericValue($value): ?float
{
    if ($value === null) {
        return null;
    }

    $text = normalizeWhitespace((string) $value);
    if ($text === '') {
        return null;
    }

    $clean = str_replace([',', ' '], '', $text);
    return is_numeric($clean) ? (float) $clean : null;
}

function convertWorkbookMetricTonToKg(?float $value): float
{
    if ($value === null) {
        return 0.0;
    }

    return round($value * 1000, 2);
}

function parseHsCodes(?string $value): array
{
    $text = normalizeWhitespace((string) $value);
    if ($text === '') {
        return [];
    }

    preg_match_all('/\d[\d.]+(?:\d)?/', $text, $matches);
    $codes = [];
    foreach ($matches[0] ?? [] as $code) {
        $code = trim($code, " \t\n\r\0\x0B,;");
        if ($code !== '') {
            $codes[] = $code;
        }
    }

    return array_values(array_unique($codes));
}

function normalizeHeaderLabel(string $value): string
{
    $value = strtoupper(normalizeWhitespace($value));
    $value = str_replace(['-', '/', '(', ')', '.', ','], ' ', $value);
    $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
    return trim($value);
}

function detectQuotaColumnMap(array $rows): array
{
    $defaultMap = [
        'sl_no' => 1,
        'description' => 2,
        'hs_code' => 3,
        'start_date' => 4,
        'expiry_date' => 5,
        'total_import' => 6,
        'benefits' => 7,
        'local_import_im4' => 8,
        'remaining_balance' => 9,
        'unit_name' => 10,
        'warehouse_1' => 11,
        'warehouse_2' => 12,
        'warehouse_3' => 13,
    ];

    foreach ($rows as $row) {
        $cells = $row['cells'] ?? [];
        if (count($cells) < 5) {
            continue;
        }

        $map = [];
        foreach ($cells as $index => $cellValue) {
            $label = normalizeHeaderLabel((string) $cellValue);
            if ($label === '') {
                continue;
            }

            if (strpos($label, 'S L NO') !== false) {
                $map['sl_no'] = $index;
            } elseif (strpos($label, 'DESCRIPTION OF RAW MATERIALS') !== false) {
                $map['description'] = $index;
            } elseif ($label === 'HS CODE') {
                $map['hs_code'] = $index;
            } elseif (strpos($label, 'PRAPPOTA START DATE') !== false) {
                $map['start_date'] = $index;
            } elseif (strpos($label, 'PRAPPOTA EXPIRY DATE') !== false) {
                $map['expiry_date'] = $index;
            } elseif (strpos($label, 'TOTAL IMPORT PRAPPOTA') !== false) {
                $map['total_import'] = $index;
            } elseif (strpos($label, 'IMPORT BOND BENEFITS') !== false) {
                $map['benefits'] = $index;
            } elseif (strpos($label, 'LOCAL IMPORT IM 4') !== false || strpos($label, 'LOCAL IMPORT') !== false) {
                $map['local_import_im4'] = $index;
            } elseif (strpos($label, 'IMPORT REMAINING BALANCE') !== false) {
                $map['remaining_balance'] = $index;
            } elseif (strpos($label, 'UNIT NAME') !== false) {
                $map['unit_name'] = $index;
            } elseif (strpos($label, 'BONDED WARE HOUSE 1') !== false) {
                $map['warehouse_1'] = $index;
            } elseif (strpos($label, 'BONDED WARE HOUSE 2') !== false) {
                $map['warehouse_2'] = $index;
            } elseif (strpos($label, 'BONDED WARE HOUSE 3') !== false) {
                $map['warehouse_3'] = $index;
            }
        }

        $required = ['description', 'hs_code', 'start_date', 'expiry_date', 'total_import', 'benefits', 'remaining_balance', 'unit_name'];
        $hasRequired = true;
        foreach ($required as $key) {
            if (!isset($map[$key])) {
                $hasRequired = false;
                break;
            }
        }

        if ($hasRequired) {
            return array_merge($defaultMap, $map);
        }
    }

    return $defaultMap;
}

function columnLettersToIndex(string $letters): int
{
    $letters = strtoupper($letters);
    $value = 0;
    $length = strlen($letters);
    for ($i = 0; $i < $length; $i++) {
        $value = ($value * 26) + (ord($letters[$i]) - 64);
    }
    return $value;
}

function cellReferenceToColumn(string $reference): int
{
    if (!preg_match('/^([A-Z]+)/i', $reference, $matches)) {
        return 0;
    }

    return columnLettersToIndex($matches[1]);
}

function loadSharedStrings(ZipArchive $zip): array
{
    $xml = $zip->getFromName('xl/sharedStrings.xml');
    if ($xml === false) {
        return [];
    }

    $shared = simplexml_load_string($xml);
    if ($shared === false) {
        fail('Failed to parse xl/sharedStrings.xml');
    }

    $result = [];
    foreach ($shared->si as $si) {
        if (isset($si->t)) {
            $result[] = (string) $si->t;
            continue;
        }

        $parts = [];
        foreach ($si->r as $run) {
            $parts[] = (string) $run->t;
        }
        $result[] = implode('', $parts);
    }

    return $result;
}

function getWorksheetPath(ZipArchive $zip, ?string &$sheetName = null): string
{
    $workbookXml = $zip->getFromName('xl/workbook.xml');
    $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
    if ($workbookXml === false || $relsXml === false) {
        fail('Workbook metadata is missing from the XLSX file.');
    }

    $workbook = simplexml_load_string($workbookXml);
    $rels = simplexml_load_string($relsXml);
    if ($workbook === false || $rels === false) {
        fail('Failed to parse workbook metadata.');
    }

    $workbook->registerXPathNamespace('main', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    $workbook->registerXPathNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
    $rels->registerXPathNamespace('rel', 'http://schemas.openxmlformats.org/package/2006/relationships');

    $sheets = $workbook->xpath('//main:sheets/main:sheet');
    if (!$sheets || !isset($sheets[0])) {
        fail('No sheets found in workbook.');
    }

    $firstSheet = $sheets[0];
    $sheetName = (string) $firstSheet['name'];
    $relationshipId = (string) $firstSheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];

    foreach ($rels->Relationship as $relationship) {
        $id = (string) $relationship['Id'];
        if ($id !== $relationshipId) {
            continue;
        }

        $target = (string) $relationship['Target'];
        $target = ltrim($target, '/');
        if (strpos($target, 'xl/') === 0) {
            return $target;
        }
        return 'xl/' . $target;
    }

    fail('Could not resolve the first worksheet path.');
}

function readWorksheetRows(string $workbookPath): array
{
    $zip = new ZipArchive();
    if ($zip->open($workbookPath) !== true) {
        fail('Could not open workbook: ' . $workbookPath);
    }

    $sharedStrings = loadSharedStrings($zip);
    $sheetName = null;
    $worksheetPath = getWorksheetPath($zip, $sheetName);
    $worksheetXml = $zip->getFromName($worksheetPath);
    if ($worksheetXml === false) {
        $zip->close();
        fail('Could not read worksheet XML: ' . $worksheetPath);
    }

    $worksheet = simplexml_load_string($worksheetXml);
    if ($worksheet === false) {
        $zip->close();
        fail('Failed to parse worksheet XML.');
    }

    $worksheet->registerXPathNamespace('main', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
    $rows = $worksheet->xpath('//main:sheetData/main:row');

    $parsedRows = [];
    foreach ($rows ?: [] as $row) {
        $rowIndex = (int) $row['r'];
        $cells = [];

        foreach ($row->c as $cell) {
            $reference = (string) $cell['r'];
            $columnIndex = cellReferenceToColumn($reference);
            if ($columnIndex <= 0) {
                continue;
            }

            $type = (string) $cell['t'];
            $value = '';

            if ($type === 's') {
                $sharedIndex = (int) $cell->v;
                $value = $sharedStrings[$sharedIndex] ?? '';
            } elseif ($type === 'inlineStr') {
                $parts = [];
                foreach ($cell->is->t as $inlineText) {
                    $parts[] = (string) $inlineText;
                }
                foreach ($cell->is->r as $run) {
                    $parts[] = (string) $run->t;
                }
                $value = implode('', $parts);
            } else {
                $value = isset($cell->v) ? (string) $cell->v : '';
            }

            $cells[$columnIndex] = $value;
        }

        $parsedRows[] = [
            'row_index' => $rowIndex,
            'cells' => $cells,
            'sheet_name' => $sheetName ?? 'Sheet1',
        ];
    }

    $zip->close();
    return $parsedRows;
}

function buildQuotaGroups(array $rows): array
{
    $groups = [];
    $activeGroup = null;
    $activeSectionTitle = null;
    $columnMap = detectQuotaColumnMap($rows);

    $flushGroup = static function () use (&$groups, &$activeGroup): void {
        if ($activeGroup === null) {
            return;
        }

        $activeGroup['hs_codes'] = array_values(array_unique($activeGroup['hs_codes']));
        if (!empty($activeGroup['quota_note'])) {
            $activeGroup['source_notes'][] = 'Quota note: ' . $activeGroup['quota_note'];
        }

        if (!empty($activeGroup['line_items'])) {
            $activeGroup['source_notes'][] = 'Source lines: ' . implode(' | ', $activeGroup['line_items']);
        }

        $activeGroup['source_notes'] = array_values(array_unique(array_filter($activeGroup['source_notes'])));
        $groups[] = $activeGroup;
        $activeGroup = null;
    };

    foreach ($rows as $row) {
        $cells = $row['cells'];
        $a = normalizeWhitespace((string) ($cells[$columnMap['sl_no']] ?? ''));
        $b = normalizeWhitespace((string) ($cells[$columnMap['description']] ?? ''));
        $c = normalizeWhitespace((string) ($cells[$columnMap['hs_code']] ?? ''));
        $d = $cells[$columnMap['start_date']] ?? '';
        $e = $cells[$columnMap['expiry_date']] ?? '';
        $f = $cells[$columnMap['total_import']] ?? '';
        $g = $cells[$columnMap['benefits']] ?? '';
        $h = $cells[$columnMap['local_import_im4']] ?? '';
        $i = $cells[$columnMap['remaining_balance']] ?? '';
        $j = normalizeWhitespace((string) ($cells[$columnMap['unit_name']] ?? ''));
        $k = normalizeWhitespace((string) ($cells[$columnMap['warehouse_1']] ?? ''));
        $l = normalizeWhitespace((string) ($cells[$columnMap['warehouse_2']] ?? ''));
        $m = normalizeWhitespace((string) ($cells[$columnMap['warehouse_3']] ?? ''));

        $rowIsEmpty = $a === '' && $b === '' && $c === '' && normalizeWhitespace((string) $d) === '' && normalizeWhitespace((string) $f) === '' && normalizeWhitespace((string) $h) === '' && normalizeWhitespace((string) $i) === '' && $j === '';
        if ($rowIsEmpty) {
            continue;
        }

        $headerLabel = strtoupper($a);
        if ($headerLabel === 'S.L NO' || $headerLabel === '1' && strtoupper($b) === '2') {
            continue;
        }

        if (strcasecmp($b, 'Total') === 0 || strcasecmp($a, 'Total') === 0) {
            $flushGroup();
            $activeSectionTitle = null;
            continue;
        }

        if (preg_match('/^[A-Z]\)$/', $a) === 1 && $b !== '') {
            $flushGroup();
            $activeSectionTitle = rtrim($b, ':');
            continue;
        }

        $hsCodes = parseHsCodes($c);
        if (empty($hsCodes)) {
            continue;
        }

        $hasSeedMetadata = normalizeWhitespace((string) $d) !== ''
            || normalizeWhitespace((string) $e) !== ''
            || normalizeWhitespace((string) $f) !== ''
            || normalizeWhitespace((string) $g) !== ''
            || normalizeWhitespace((string) $h) !== ''
            || normalizeWhitespace((string) $i) !== ''
            || $j !== '';

        if ($activeGroup === null || $hasSeedMetadata) {
            $flushGroup();

            $quotaNote = null;
            $rawQuotaText = normalizeWhitespace((string) $f);
            if ($rawQuotaText !== '' && parseNumericValue($f) === null) {
                $quotaNote = $rawQuotaText;
            }

            $description = $activeSectionTitle !== null ? $activeSectionTitle : $b;
            if ($description === '') {
                $description = 'Imported Bond Quota Row ' . $row['row_index'];
            }

            $activeGroup = [
                'sheet_name' => $row['sheet_name'],
                'row_start' => $row['row_index'],
                'row_end' => $row['row_index'],
                'sl_no' => is_numeric($a) ? (int) $a : null,
                'description' => $description,
                'prappota_start_date' => excelSerialToDateString($d),
                'prappota_expiry_date' => excelSerialToDateString($e),
                'total_import' => convertWorkbookMetricTonToKg(parseNumericValue($f)),
                'import_bond_benefits' => convertWorkbookMetricTonToKg(parseNumericValue($g)),
                'local_import_im4' => convertWorkbookMetricTonToKg(parseNumericValue($h)),
                'remaining_balance' => convertWorkbookMetricTonToKg(parseNumericValue($i)),
                'unit_name' => trim($j),
                'bonded_ware_house_1' => $k,
                'bonded_ware_house_2' => $l,
                'bonded_ware_house_3' => $m,
                'quota_note' => $quotaNote,
                'hs_codes' => [],
                'line_items' => [],
                'source_notes' => [],
            ];
        }

        $activeGroup['row_end'] = $row['row_index'];
        $activeGroup['hs_codes'] = array_merge($activeGroup['hs_codes'], $hsCodes);

        if ($b !== '') {
            $activeGroup['line_items'][] = $b . ' [' . implode(', ', $hsCodes) . ']';
        }
    }

    $flushGroup();
    return $groups;
}

function ensureRawMaterialImportColumns(mysqli $conn): void
{
    $required = [
        'source_file' => "ALTER TABLE raw_materials ADD COLUMN source_file VARCHAR(255) NULL AFTER bonded_ware_house_3",
        'source_sheet' => "ALTER TABLE raw_materials ADD COLUMN source_sheet VARCHAR(255) NULL AFTER source_file",
        'source_row_start' => "ALTER TABLE raw_materials ADD COLUMN source_row_start INT NULL AFTER source_sheet",
        'source_row_end' => "ALTER TABLE raw_materials ADD COLUMN source_row_end INT NULL AFTER source_row_start",
        'source_notes' => "ALTER TABLE raw_materials ADD COLUMN source_notes TEXT NULL AFTER source_row_end",
        'local_import_im4' => "ALTER TABLE raw_materials ADD COLUMN local_import_im4 DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER import_bond_benefits",
    ];

    foreach ($required as $column => $sql) {
        $safeColumn = $conn->real_escape_string($column);
        $check = $conn->query("SHOW COLUMNS FROM raw_materials LIKE '{$safeColumn}'");
        if (!$check || $check->num_rows === 0) {
            if (!$conn->query($sql)) {
                fail('Failed to add raw_materials.' . $column . ': ' . $conn->error);
            }
        }
    }
}

function tableExists(mysqli $conn, string $table): bool
{
    $safeTable = $conn->real_escape_string($table);
    $result = $conn->query("SHOW TABLES LIKE '{$safeTable}'");
    return $result instanceof mysqli_result && $result->num_rows > 0;
}

function columnExists(mysqli $conn, string $table, string $column): bool
{
    if (!tableExists($conn, $table)) {
        return false;
    }

    $safeTable = $conn->real_escape_string($table);
    $safeColumn = $conn->real_escape_string($column);
    $result = $conn->query("SHOW COLUMNS FROM `{$safeTable}` LIKE '{$safeColumn}'");
    return $result instanceof mysqli_result && $result->num_rows > 0;
}

function mergeDuplicateRawMaterials(mysqli $conn): int
{
    $mergedCount = 0;
    $conn->query("UPDATE raw_materials SET unit_name = TRIM(unit_name) WHERE unit_name IS NOT NULL");

    $duplicateGroups = $conn->query(
        "SELECT
            description,
            COALESCE(unit_name, '') AS unit_name,
            COALESCE(prappota_start_date, '1000-01-01') AS start_date_key,
            COALESCE(prappota_expiry_date, '1000-01-01') AS end_date_key,
            GROUP_CONCAT(id ORDER BY (source_file IS NULL) ASC, id DESC) AS ids,
            COUNT(*) AS row_count
         FROM raw_materials
         GROUP BY description, COALESCE(unit_name, ''), COALESCE(prappota_start_date, '1000-01-01'), COALESCE(prappota_expiry_date, '1000-01-01')
         HAVING COUNT(*) > 1"
    );

    if (!$duplicateGroups) {
        fail('Failed to detect duplicate raw materials: ' . $conn->error);
    }

    $hasPoItemsMatchedRmId = columnExists($conn, 'po_items', 'matched_rm_id');
    $hasVatChalanMatchedRmId = columnExists($conn, 'vat_chalan_items', 'matched_rm_id');
    $hasBondTransactions = tableExists($conn, 'bond_transactions');

    while ($group = $duplicateGroups->fetch_assoc()) {
        $ids = array_values(array_filter(array_map('intval', explode(',', (string) $group['ids']))));
        if (count($ids) < 2) {
            continue;
        }

        $keepId = array_shift($ids);
        $dropIds = $ids;
        $allIds = array_merge([$keepId], $dropIds);
        $allIdList = implode(',', $allIds);
        $dropIdList = implode(',', $dropIds);

        $hsResult = $conn->query("SELECT DISTINCT hs_code FROM material_hs_codes WHERE material_id IN ({$allIdList}) ORDER BY hs_code");
        if (!$hsResult) {
            fail('Failed to collect duplicate HS codes: ' . $conn->error);
        }

        $hsCodes = [];
        while ($hsRow = $hsResult->fetch_assoc()) {
            $hsCodes[] = $hsRow['hs_code'];
        }

        if ($hasPoItemsMatchedRmId) {
            $conn->query("UPDATE po_items SET matched_rm_id = {$keepId} WHERE matched_rm_id IN ({$dropIdList})");
        }

        if ($hasVatChalanMatchedRmId) {
            $conn->query("UPDATE vat_chalan_items SET matched_rm_id = {$keepId} WHERE matched_rm_id IN ({$dropIdList})");
        }

        if ($hasBondTransactions) {
            $conn->query("UPDATE bond_transactions SET material_id = {$keepId} WHERE material_id IN ({$dropIdList})");
        }

        $conn->query("DELETE FROM material_hs_codes WHERE material_id = {$keepId}");
        $insertHsStmt = $conn->prepare("INSERT INTO material_hs_codes (material_id, hs_code) VALUES (?, ?)");
        if (!$insertHsStmt) {
            fail('Failed to prepare duplicate HS merge statement: ' . $conn->error);
        }

        foreach ($hsCodes as $hsCode) {
            $insertHsStmt->bind_param('is', $keepId, $hsCode);
            $insertHsStmt->execute();
        }
        $insertHsStmt->close();

        if (!$conn->query("DELETE FROM raw_materials WHERE id IN ({$dropIdList})")) {
            fail('Failed to delete duplicate raw materials: ' . $conn->error);
        }

        $mergedCount += count($dropIds);
    }

    return $mergedCount;
}

function upsertQuotaGroups(mysqli $conn, array $groups, string $sourceFile): array
{
    ensureRawMaterialImportColumns($conn);

    $selectStmt = $conn->prepare(
        "SELECT id
         FROM raw_materials
         WHERE description = ?
           AND TRIM(COALESCE(unit_name, '')) = TRIM(COALESCE(?, ''))
           AND COALESCE(prappota_start_date, '1000-01-01') = COALESCE(?, '1000-01-01')
           AND COALESCE(prappota_expiry_date, '1000-01-01') = COALESCE(?, '1000-01-01')
         LIMIT 1"
    );
    if (!$selectStmt) {
        fail('Failed to prepare lookup statement: ' . $conn->error);
    }

    $insertStmt = $conn->prepare(
        "INSERT INTO raw_materials (
            sl_no, description, prappota_start_date, prappota_expiry_date, total_import,
            import_bond_benefits, local_import_im4, remaining_balance, unit_name, bonded_ware_house_1,
            bonded_ware_house_2, bonded_ware_house_3, source_file, source_sheet,
            source_row_start, source_row_end, source_notes
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    if (!$insertStmt) {
        fail('Failed to prepare insert statement: ' . $conn->error);
    }

    $updateStmt = $conn->prepare(
        "UPDATE raw_materials SET
            sl_no = ?, total_import = ?, import_bond_benefits = ?, local_import_im4 = ?, remaining_balance = ?, unit_name = ?,
            bonded_ware_house_1 = ?, bonded_ware_house_2 = ?, bonded_ware_house_3 = ?,
            source_file = ?, source_sheet = ?, source_row_start = ?, source_row_end = ?, source_notes = ?,
            updated_at = NOW()
         WHERE id = ?"
    );
    if (!$updateStmt) {
        fail('Failed to prepare update statement: ' . $conn->error);
    }

    $deleteHsStmt = $conn->prepare("DELETE FROM material_hs_codes WHERE material_id = ?");
    $insertHsStmt = $conn->prepare("INSERT INTO material_hs_codes (material_id, hs_code) VALUES (?, ?)");
    if (!$deleteHsStmt || !$insertHsStmt) {
        fail('Failed to prepare HS code statements: ' . $conn->error);
    }

    $summary = [
        'inserted' => 0,
        'updated' => 0,
        'hs_codes' => 0,
        'duplicates_merged' => 0,
    ];

    $conn->begin_transaction();

    try {
        foreach ($groups as $group) {
            $description = $group['description'];
            $unitName = $group['unit_name'] !== '' ? $group['unit_name'] : null;
            $startDate = $group['prappota_start_date'];
            $endDate = $group['prappota_expiry_date'];

            $selectStmt->bind_param('ssss', $description, $unitName, $startDate, $endDate);
            $selectStmt->execute();
            $existing = $selectStmt->get_result()->fetch_assoc();

            $notes = implode("\n", $group['source_notes']);
            $slNo = $group['sl_no'];
            $totalImport = $group['total_import'];
            $bondBenefits = $group['import_bond_benefits'];
            $localImportIm4 = $group['local_import_im4'];
            $remainingBalance = $group['remaining_balance'];
            $warehouse1 = $group['bonded_ware_house_1'] !== '' ? $group['bonded_ware_house_1'] : null;
            $warehouse2 = $group['bonded_ware_house_2'] !== '' ? $group['bonded_ware_house_2'] : null;
            $warehouse3 = $group['bonded_ware_house_3'] !== '' ? $group['bonded_ware_house_3'] : null;
            $sheetName = $group['sheet_name'];
            $rowStart = $group['row_start'];
            $rowEnd = $group['row_end'];

            if ($existing) {
                $materialId = (int) $existing['id'];
                $updateStmt->bind_param(
                    'iddddssssssiisi',
                    $slNo,
                    $totalImport,
                    $bondBenefits,
                    $localImportIm4,
                    $remainingBalance,
                    $unitName,
                    $warehouse1,
                    $warehouse2,
                    $warehouse3,
                    $sourceFile,
                    $sheetName,
                    $rowStart,
                    $rowEnd,
                    $notes,
                    $materialId
                );
                $updateStmt->execute();
                $summary['updated']++;
            } else {
                $insertStmt->bind_param(
                    'isssddddssssssiis',
                    $slNo,
                    $description,
                    $startDate,
                    $endDate,
                    $totalImport,
                    $bondBenefits,
                    $localImportIm4,
                    $remainingBalance,
                    $unitName,
                    $warehouse1,
                    $warehouse2,
                    $warehouse3,
                    $sourceFile,
                    $sheetName,
                    $rowStart,
                    $rowEnd,
                    $notes
                );
                $insertStmt->execute();
                $materialId = (int) $insertStmt->insert_id;
                $summary['inserted']++;
            }

            $deleteHsStmt->bind_param('i', $materialId);
            $deleteHsStmt->execute();

            foreach ($group['hs_codes'] as $hsCode) {
                $insertHsStmt->bind_param('is', $materialId, $hsCode);
                $insertHsStmt->execute();
                $summary['hs_codes']++;
            }
        }

        $summary['duplicates_merged'] = mergeDuplicateRawMaterials($conn);
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        fail('Import failed and was rolled back: ' . $e->getMessage());
    }

    return $summary;
}

$workbookPath = $argv[1] ?? DEFAULT_WORKBOOK;
if (!is_file($workbookPath)) {
    fail('Workbook not found: ' . $workbookPath);
}

if (!class_exists('ZipArchive')) {
    fail('ZipArchive extension is required for XLSX import.');
}

$rows = readWorksheetRows($workbookPath);
$groups = buildQuotaGroups($rows);
if (empty($groups)) {
    fail('No importable bond quota groups were found in the workbook.');
}

$conn = getDBConnection();
$summary = upsertQuotaGroups($conn, $groups, basename($workbookPath));
$conn->close();

echo 'Workbook: ' . $workbookPath . PHP_EOL;
echo 'Groups parsed: ' . count($groups) . PHP_EOL;
echo 'Rows inserted: ' . $summary['inserted'] . PHP_EOL;
echo 'Rows updated: ' . $summary['updated'] . PHP_EOL;
echo 'HS codes imported: ' . $summary['hs_codes'] . PHP_EOL;
