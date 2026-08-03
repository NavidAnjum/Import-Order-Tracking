<?php require_once 'auth/session.php';
requirePageAccess(__FILE__);

ini_set('display_errors', 1);
error_reporting(E_ALL);

$user = getCurrentUser();
$conn = getDBConnection();

$message = '';
$messageType = '';

function getBondMasterFilterUrl(array $overrides = []): string {
    $params = array_merge($_GET, $overrides);
    if (!array_key_exists('edit', $overrides)) {
        unset($params['edit']);
    }
    if (!array_key_exists('delete', $overrides)) {
        unset($params['delete']);
    }
    foreach ($params as $key => $value) {
        if ($value === null || $value === '') {
            unset($params[$key]);
        }
    }
    $query = http_build_query($params);
    return 'bond_master.php' . ($query !== '' ? '?' . $query : '');
}

function redirectBondMasterWithMessage(string $message, string $type, array $overrides = []): void {
    $_SESSION['message'] = $message;
    $_SESSION['messageType'] = $type;
    header('Location: ' . getBondMasterFilterUrl($overrides));
    exit();
}

function ensureBondMasterColumns(mysqli $conn): void {
    $required = [
        'local_import_im4' => "ALTER TABLE raw_materials ADD COLUMN local_import_im4 DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER import_bond_benefits",
    ];

    foreach ($required as $column => $sql) {
        $safeColumn = $conn->real_escape_string($column);
        $check = $conn->query("SHOW COLUMNS FROM raw_materials LIKE '{$safeColumn}'");
        if (!$check || $check->num_rows === 0) {
            $conn->query($sql);
        }
    }
}

ensureBondMasterColumns($conn);

// Handle CSV Upload
if (isset($_POST['upload_csv']) && isset($_FILES['csvFile'])) {
    $file = $_FILES['csvFile'];
    
    if ($file['error'] == 0) {
        $fileExtension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        
        if ($fileExtension == 'csv') {
            $handle = fopen($file['tmp_name'], 'r');
            $header = fgetcsv($handle);
            
            $successCount = 0;
            $errorCount = 0;
            $skippedCount = 0;
            
            while (($data = fgetcsv($handle)) !== FALSE) {
                if (empty(array_filter($data))) continue;
                
                $sl_no = $data[0];
                $description = $data[1];
                $startDate = !empty($data[3]) ? date('Y-m-d', strtotime($data[3])) : NULL;
                $expiryDate = !empty($data[4]) ? date('Y-m-d', strtotime($data[4])) : NULL;
                
                // Check if record already exists (same sl_no, description, start_date, expiry_date)
                $checkSql = "SELECT id FROM raw_materials WHERE sl_no = ? AND description = ? AND prappota_start_date = ? AND prappota_expiry_date = ?";
                $checkStmt = $conn->prepare($checkSql);
                $checkStmt->bind_param("isss", $sl_no, $description, $startDate, $expiryDate);
                $checkStmt->execute();
                $checkResult = $checkStmt->get_result();
                
                if ($checkResult->num_rows > 0) {
                    // Record already exists, skip it
                    $skippedCount++;
                    $checkStmt->close();
                    continue;
                }
                $checkStmt->close();
                
                // Insert main material
                $sql = "INSERT INTO raw_materials (sl_no, description, prappota_start_date, prappota_expiry_date, total_import, import_bond_benefits, local_import_im4, remaining_balance, unit_name, bonded_ware_house_1, bonded_ware_house_2, bonded_ware_house_3) 
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
                
                $stmt = $conn->prepare($sql);
                $localImportIm4 = $data[7] ?? 0;
                $remainingBalance = $data[8] ?? 0;
                $unitName = $data[9] ?? '';
                $warehouse1 = $data[10] ?? '';
                $warehouse2 = $data[11] ?? '';
                $warehouse3 = $data[12] ?? '';
                $stmt->bind_param("isssddddssss", $data[0], $data[1], $startDate, $expiryDate, $data[5], $data[6], $localImportIm4, $remainingBalance, $unitName, $warehouse1, $warehouse2, $warehouse3);
                
                if ($stmt->execute()) {
                    $materialId = $stmt->insert_id;
                    
                    // Insert HS codes (column 2 contains HS codes, can be multiple)
                    $hsCodes = !empty($data[2]) ? explode("\n", $data[2]) : [];
                    foreach ($hsCodes as $hsCode) {
                        $hsCode = trim($hsCode);
                        if (!empty($hsCode)) {
                            $hsStmt = $conn->prepare("INSERT INTO material_hs_codes (material_id, hs_code) VALUES (?, ?)");
                            $hsStmt->bind_param("is", $materialId, $hsCode);
                            $hsStmt->execute();
                            $hsStmt->close();
                        }
                    }
                    
                    $successCount++;
                } else {
                    $errorCount++;
                }
                $stmt->close();
            }
            
            fclose($handle);
            
            if ($errorCount == 0 && $skippedCount == 0) {
                $message = "âœ… Successfully imported $successCount records!";
                $messageType = "success";
            } else if ($skippedCount > 0 && $errorCount == 0) {
                $message = "âœ… Imported $successCount new records. Skipped $skippedCount duplicate records.";
                $messageType = "success";
            } else {
                $message = "âš ï¸ Imported $successCount records, skipped $skippedCount duplicates, $errorCount errors.";
                $messageType = "warning";
            }
        } else {
            $message = "âŒ Please upload a CSV file only.";
            $messageType = "error";
        }
    } else {
        $message = "âŒ Error uploading file.";
        $messageType = "error";
    }
}

// Handle Add New Item
if (isset($_POST['add_item'])) {
    $sl_no = $_POST['sl_no'] ?? null;
    $description = $_POST['description'] ?? '';
    $start_date = $_POST['start_date'] ?? null;
    $expiry_date = $_POST['expiry_date'] ?? null;
    $total_import = $_POST['total_import'] ?? 0;
    $import_benefits = $_POST['import_benefits'] ?? 0;
    $local_import_im4 = $_POST['local_import_im4'] ?? 0;
    $remaining_balance = $_POST['remaining_balance'] ?? 0;
    $unit_name = $_POST['unit_name'] ?? '';
    $warehouse_1 = $_POST['warehouse_1'] ?? '';
    $warehouse_2 = $_POST['warehouse_2'] ?? '';
    $warehouse_3 = $_POST['warehouse_3'] ?? '';
    $hs_codes = $_POST['hs_codes'] ?? []; // Array of HS codes
    
    $sql = "INSERT INTO raw_materials (sl_no, description, prappota_start_date, prappota_expiry_date, total_import, import_bond_benefits, local_import_im4, remaining_balance, unit_name, bonded_ware_house_1, bonded_ware_house_2, bonded_ware_house_3) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
    
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("isssddddssss", $sl_no, $description, $start_date, $expiry_date, $total_import, $import_benefits, $local_import_im4, $remaining_balance, $unit_name, $warehouse_1, $warehouse_2, $warehouse_3);
    
    if ($stmt->execute()) {
        $materialId = $stmt->insert_id;
        
        // Insert HS codes
        foreach ($hs_codes as $hsCode) {
            $hsCode = trim($hsCode);
            if (!empty($hsCode)) {
                $hsStmt = $conn->prepare("INSERT INTO material_hs_codes (material_id, hs_code) VALUES (?, ?)");
                $hsStmt->bind_param("is", $materialId, $hsCode);
                $hsStmt->execute();
                $hsStmt->close();
            }
        }
        
        redirectBondMasterWithMessage('Item added successfully!', 'success');
    } else {
        $message = "âŒ Error adding item: " . $conn->error;
        $messageType = "error";
    }
    $stmt->close();
}

// Handle Delete
if (isset($_GET['delete'])) {
    $id = intval($_GET['delete']);
    // HS codes will be automatically deleted due to CASCADE
    $sql = "DELETE FROM raw_materials WHERE id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $id);
    
    if ($stmt->execute()) {
        $_SESSION['message'] = "âœ… Item deleted successfully!";
        $_SESSION['messageType'] = "success";
    } else {
        $_SESSION['message'] = "âŒ Error deleting item.";
        $_SESSION['messageType'] = "error";
    }
    $stmt->close();
    
    // Redirect to prevent form resubmission
    header('Location: bond_master.php');
    exit();
}

// Check for session messages
if (isset($_SESSION['message'])) {
    $message = $_SESSION['message'];
    $messageType = $_SESSION['messageType'];
    unset($_SESSION['message']);
    unset($_SESSION['messageType']);
}

// Handle Update
if (isset($_POST['update_item'])) {
    $id = $_POST['id'];
    $sl_no = $_POST['sl_no'];
    $description = $_POST['description'];
    $start_date = $_POST['start_date'];
    $expiry_date = $_POST['expiry_date'];
    $total_import = $_POST['total_import'];
    $import_benefits = $_POST['import_benefits'];
    $local_import_im4 = $_POST['local_import_im4'] ?? 0;
    $remaining_balance = $_POST['remaining_balance'];
    $unit_name = $_POST['unit_name'];
    $warehouse_1 = $_POST['warehouse_1'];
    $warehouse_2 = $_POST['warehouse_2'];
    $warehouse_3 = $_POST['warehouse_3'];
    $hs_codes = $_POST['hs_codes'] ?? [];
    
    $sql = "UPDATE raw_materials SET sl_no=?, description=?, prappota_start_date=?, prappota_expiry_date=?, total_import=?, import_bond_benefits=?, local_import_im4=?, remaining_balance=?, unit_name=?, bonded_ware_house_1=?, bonded_ware_house_2=?, bonded_ware_house_3=? WHERE id=?";
    
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("isssddddssssi", $sl_no, $description, $start_date, $expiry_date, $total_import, $import_benefits, $local_import_im4, $remaining_balance, $unit_name, $warehouse_1, $warehouse_2, $warehouse_3, $id);
    
    if ($stmt->execute()) {
        // Delete old HS codes
        $conn->query("DELETE FROM material_hs_codes WHERE material_id = $id");
        
        // Insert new HS codes
        foreach ($hs_codes as $hsCode) {
            $hsCode = trim($hsCode);
            if (!empty($hsCode)) {
                $hsStmt = $conn->prepare("INSERT INTO material_hs_codes (material_id, hs_code) VALUES (?, ?)");
                $hsStmt->bind_param("is", $id, $hsCode);
                $hsStmt->execute();
                $hsStmt->close();
            }
        }
        
        redirectBondMasterWithMessage('Item updated successfully!', 'success');
    } else {
        $message = "âŒ Error updating item.";
        $messageType = "error";
    }
    $stmt->close();
}

// Get edit data if editing
$editData = null;
$editHsCodes = [];
if (isset($_GET['edit'])) {
    $id = intval($_GET['edit']);
    $sql = "SELECT * FROM raw_materials WHERE id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $result = $stmt->get_result();
    $editData = $result->fetch_assoc();
    $stmt->close();
    
    // Get HS codes
    $hsResult = $conn->query("SELECT hs_code FROM material_hs_codes WHERE material_id = $id");
    while ($row = $hsResult->fetch_assoc()) {
        $editHsCodes[] = $row['hs_code'];
    }
}

$itemSearch = trim($_GET['item_name'] ?? '');
$hsCodeSearch = trim($_GET['hs_code'] ?? '');
$yearFilter = trim($_GET['year'] ?? '');
$yearOptions = [];
$yearResult = $conn->query("
    SELECT DISTINCT year_value
    FROM (
        SELECT YEAR(prappota_start_date) AS year_value FROM raw_materials WHERE prappota_start_date IS NOT NULL
        UNION
        SELECT YEAR(prappota_expiry_date) AS year_value FROM raw_materials WHERE prappota_expiry_date IS NOT NULL
    ) years
    WHERE year_value IS NOT NULL
    ORDER BY year_value DESC
");
if ($yearResult) {
    while ($yearRow = $yearResult->fetch_assoc()) {
        $yearOptions[] = $yearRow['year_value'];
    }
}

$whereParts = [];
if ($itemSearch !== '') {
    $itemSearchEscaped = $conn->real_escape_string($itemSearch);
    $whereParts[] = "rm.description LIKE '%{$itemSearchEscaped}%'";
}
if ($hsCodeSearch !== '') {
    $hsCodeSearchEscaped = $conn->real_escape_string($hsCodeSearch);
    $whereParts[] = "EXISTS (
        SELECT 1
        FROM material_hs_codes mhc_filter
        WHERE mhc_filter.material_id = rm.id
          AND mhc_filter.hs_code LIKE '%{$hsCodeSearchEscaped}%'
    )";
}
if ($yearFilter !== '' && ctype_digit($yearFilter)) {
    $yearValue = intval($yearFilter);
    $whereParts[] = "(
        YEAR(rm.prappota_start_date) = {$yearValue}
        OR YEAR(rm.prappota_expiry_date) = {$yearValue}
    )";
}
$whereParts[] = "NOT EXISTS (
    SELECT 1
    FROM raw_materials newer
    WHERE newer.description = rm.description
      AND EXISTS (
          SELECT 1
          FROM material_hs_codes newer_hs, material_hs_codes current_hs
          WHERE newer_hs.material_id = newer.id
            AND current_hs.material_id = rm.id
            AND newer_hs.hs_code = current_hs.hs_code
      )
      AND (
          COALESCE(newer.prappota_start_date, '0000-00-00') > COALESCE(rm.prappota_start_date, '0000-00-00')
          OR (
              COALESCE(newer.prappota_start_date, '0000-00-00') = COALESCE(rm.prappota_start_date, '0000-00-00')
              AND COALESCE(newer.prappota_expiry_date, '0000-00-00') > COALESCE(rm.prappota_expiry_date, '0000-00-00')
          )
          OR (
              COALESCE(newer.prappota_start_date, '0000-00-00') = COALESCE(rm.prappota_start_date, '0000-00-00')
              AND COALESCE(newer.prappota_expiry_date, '0000-00-00') = COALESCE(rm.prappota_expiry_date, '0000-00-00')
              AND newer.id > rm.id
          )
      )
)";

$whereSql = !empty($whereParts) ? 'WHERE ' . implode(' AND ', $whereParts) : '';

// Fetch filtered items with their HS codes
$sql = "SELECT rm.*, hs.hs_codes
        FROM raw_materials rm
        LEFT JOIN (
            SELECT material_id, GROUP_CONCAT(hs_code ORDER BY hs_code SEPARATOR ', ') AS hs_codes
            FROM material_hs_codes
            GROUP BY material_id
        ) hs ON rm.id = hs.material_id
        {$whereSql}
        ORDER BY rm.prappota_start_date DESC, rm.prappota_expiry_date DESC, rm.id DESC";
$result = $conn->query($sql);
if (!$result) {
    $message = "Query error loading Bond Master: " . $conn->error;
    $messageType = "error";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bond Master Data - Import Order Tracking</title>
    <link rel="stylesheet" href="style.css">
    <style>
        .message {
            padding: 15px;
            border-radius: 5px;
            margin-bottom: 20px;
        }
        .success {
            background: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }
        .error {
            background: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }
        .warning {
            background: #fff3cd;
            color: #856404;
            border: 1px solid #ffeaa7;
        }
        .csv-upload-section {
            background: #f8f9fa;
            padding: 20px;
            border-radius: 8px;
            margin-bottom: 30px;
            border: 2px dashed #667eea;
        }
        .hs-codes-container {
            border: 1px solid #ddd;
            padding: 15px;
            border-radius: 5px;
            background: #f9f9f9;
        }
        .hs-code-input {
            display: flex;
            gap: 10px;
            margin-bottom: 10px;
        }
        .hs-code-input input {
            flex: 1;
        }
        .btn-add-hs {
            background: #28a745;
            color: white;
            padding: 8px 15px;
            border: none;
            border-radius: 4px;
            cursor: pointer;
        }
        .btn-remove-hs {
            background: #dc3545;
            color: white;
            padding: 8px 15px;
            border: none;
            border-radius: 4px;
            cursor: pointer;
        }
        .action-buttons {
            display: flex;
            gap: 10px;
        }
        .btn-edit {
            background: #ffc107;
            color: white;
            padding: 6px 12px;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            text-decoration: none;
            font-size: 14px;
        }
        .btn-delete {
            background: #dc3545;
            color: white;
            padding: 6px 12px;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            text-decoration: none;
            font-size: 14px;
        }
        .form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 15px;
        }
        .data-table {
            width: 100%;
            overflow-x: auto;
        }
        .data-table table {
            width: 100%;
            min-width: 1200px;
        }
        .hs-codes-display {
            max-width: 200px;
            white-space: normal;
            word-wrap: break-word;
        }
        .filter-bar {
            background: #f8f9fa;
            border: 1px solid #dfe6e9;
            border-radius: 8px;
            padding: 16px;
            margin-bottom: 20px;
        }
        .filter-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 12px;
            align-items: end;
        }
        .filter-actions {
            display: flex;
            gap: 10px;
            align-items: center;
            flex-wrap: wrap;
        }
        .muted-note {
            margin-top: 10px;
            font-size: 12px;
            color: #6c757d;
        }
    </style>
</head>
<body>
    <div class="app-container">
        <!-- Sidebar -->
        <div class="sidebar">
            <h2>Import Order Tracking</h2>
            <ul>
                <li><a href="dashboard.php">Dashboard</a></li>
                <li><a href="bond_master.php" class="active">Bond Master Data</a></li>
                <li><a href="01-requisition.php">New Workflow</a></li>
            </ul>
        </div>

        <!-- Main Content Wrapper -->
        <div class="main-wrapper">
            <!-- Header -->
            <header class="app-header">
                <div class="user-info">
                    <span>Welcome, <?php echo htmlspecialchars($user['full_name']); ?>!</span>
                    <a href="auth/logout.php">Logout</a>
                </div>
            </header>

            <!-- Main Content -->
            <main class="main-content">
                <div class="content-box">
                    <h1>Bond Master Data</h1>
                    
                    <?php if ($message): ?>
                        <div class="message <?php echo $messageType; ?>">
                            <?php echo $message; ?>
                        </div>
                    <?php endif; ?>

                    <!-- CSV Upload Section -->
                    <div class="csv-upload-section">
                        <h3>ðŸ“¤ Upload CSV File</h3>
                        <form method="POST" enctype="multipart/form-data" onsubmit="return confirm('Are you sure you want to upload this CSV file? This will add new records to the database.');">
                            <div class="file-upload-wrapper">
                                <input type="file" name="csvFile" accept=".csv" required>
                                <button type="submit" name="upload_csv" class="btn">Upload CSV</button>
                            </div>
                            <p style="margin-top: 10px; font-size: 12px; color: #666;">
                                <strong>CSV Format:</strong> SL NO, Description, HS Codes (multiple codes separated by line breaks in same cell), Start Date, Expiry Date, Total Import (KG), Import Benefits (KG), Remaining Balance (KG), Unit, Warehouse 1, Warehouse 2, Warehouse 3
                            </p>

                             <p style="margin-top: 10px; font-size: 12px; color: #666;">
    <strong>CSV Template:</strong>
    <a href="templates/items-template.csv" download style="color:#007bff; text-decoration: underline;">
        Download this to add items
    </a>
</p>

                        </form>
                    </div>

                    <!-- Add/Edit Form -->
                    <form class="form-section" method="POST" id="edit-form">
                        <h3><?php echo $editData ? 'Edit Bond Group / Item' : 'Add New Bond Group / Item'; ?></h3>
                        <?php if ($editData): ?>
                            <input type="hidden" name="id" value="<?php echo $editData['id']; ?>">
                        <?php endif; ?>
                        
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="sl_no">SL No</label>
                                <input type="number" id="sl_no" name="sl_no" value="<?php echo $editData['sl_no'] ?? ''; ?>">
                            </div>
                            <div class="form-group">
                                <label for="description">Group / Item Description *</label>
                                <input type="text" id="description" name="description" required value="<?php echo $editData['description'] ?? ''; ?>">
                            </div>
                            <div class="form-group">
                                <label for="start_date">Start Date</label>
                                <input type="date" id="start_date" name="start_date" value="<?php echo $editData['prappota_start_date'] ?? ''; ?>">
                            </div>
                            <div class="form-group">
                                <label for="expiry_date">Expiry Date</label>
                                <input type="date" id="expiry_date" name="expiry_date" value="<?php echo $editData['prappota_expiry_date'] ?? ''; ?>">
                            </div>
                            <div class="form-group">
                                <label for="total_import">Total Import PRAPPOTA (KG)</label>
                                <input type="number" step="0.01" id="total_import" name="total_import" value="<?php echo $editData['total_import'] ?? ''; ?>">
                            </div>
                            <div class="form-group">
                                <label for="import_benefits">Import (bond benefits) IM-7 (KG)</label>
                                <input type="number" step="0.01" id="import_benefits" name="import_benefits" value="<?php echo $editData['import_bond_benefits'] ?? ''; ?>">
                            </div>
                            <div class="form-group">
                                <label for="local_import_im4">Local Import / IM-4 (KG)</label>
                                <input type="number" step="0.01" id="local_import_im4" name="local_import_im4" value="<?php echo $editData['local_import_im4'] ?? ''; ?>">
                            </div>
                            <div class="form-group">
                                <label for="remaining_balance">Import Remaining Balance IM-7 (KG)</label>
                                <input type="number" step="0.01" id="remaining_balance" name="remaining_balance" value="<?php echo $editData['remaining_balance'] ?? ''; ?>">
                            </div>
                            <div class="form-group">
                                <label for="unit_name">Unit Name</label>
                                <input type="text" id="unit_name" name="unit_name" value="<?php echo $editData['unit_name'] ?? ''; ?>">
                            </div>
                            <div class="form-group">
                                <label for="warehouse_1">Warehouse 1</label>
                                <input type="text" id="warehouse_1" name="warehouse_1" value="<?php echo $editData['bonded_ware_house_1'] ?? ''; ?>">
                            </div>
                            <div class="form-group">
                                <label for="warehouse_2">Warehouse 2</label>
                                <input type="text" id="warehouse_2" name="warehouse_2" value="<?php echo $editData['bonded_ware_house_2'] ?? ''; ?>">
                            </div>
                            <div class="form-group">
                                <label for="warehouse_3">Warehouse 3</label>
                                <input type="text" id="warehouse_3" name="warehouse_3" value="<?php echo $editData['bonded_ware_house_3'] ?? ''; ?>">
                            </div>
                        </div>
                        
                        <!-- HS Codes Section -->
                        <div class="form-group" style="margin-top: 20px;">
                            <label>Covered HS Codes *</label><p style="margin: 8px 0 12px; font-size: 12px; color: #666;">All listed HS codes share the same total import and remaining balance for this record.</p>
                            <div class="hs-codes-container" id="hsCodesContainer">
                                <?php if (!empty($editHsCodes)): ?>
                                    <?php foreach ($editHsCodes as $index => $hsCode): ?>
                                        <div class="hs-code-input">
                                            <input type="text" name="hs_codes[]" value="<?php echo htmlspecialchars($hsCode); ?>" placeholder="Enter Covered HS Code" required>
                                            <?php if ($index > 0): ?>
                                                <button type="button" class="btn-remove-hs" onclick="removeHsCode(this)">Remove</button>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="hs-code-input">
                                        <input type="text" name="hs_codes[]" placeholder="Enter Covered HS Code" required>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <button type="button" class="btn-add-hs" onclick="addHsCode()" style="margin-top: 10px;">+ Add Another Covered HS Code</button>
                        </div>
                        
                        <div style="margin-top: 20px; display: flex; gap: 10px;">
                            <button type="submit" name="<?php echo $editData ? 'update_item' : 'add_item'; ?>" class="btn">
                                <?php echo $editData ? 'Update Group / Item' : 'Add Group / Item'; ?>
                            </button>
                            <?php if ($editData): ?>
                                <a href="<?php echo htmlspecialchars(getBondMasterFilterUrl()); ?>" class="btn" style="background: #6c757d; text-decoration: none; display: inline-block;">Cancel</a>
                            <?php endif; ?>
                        </div>
                    </form>
            
                    <h3>Existing Bond Groups / Items (<?php echo $result ? $result->num_rows : 0; ?>)</h3>
                    <form method="GET" action="bond_master.php" class="filter-bar">
                        <div class="filter-grid">
                            <div class="form-group">
                                <label for="item_name">Search by Item Name</label>
                                <input type="text" id="item_name" name="item_name" value="<?php echo htmlspecialchars($itemSearch); ?>" placeholder="e.g. Fabrics">
                            </div>
                            <div class="form-group">
                                <label for="hs_code">Search by HS Code</label>
                                <input type="text" id="hs_code" name="hs_code" value="<?php echo htmlspecialchars($hsCodeSearch); ?>" placeholder="e.g. 3902.10.00">
                            </div>
                            <div class="form-group">
                                <label for="year">Filter by Year</label>
                                <select id="year" name="year">
                                    <option value="">All years</option>
                                    <?php foreach ($yearOptions as $yearOption): ?>
                                        <option value="<?php echo htmlspecialchars((string)$yearOption); ?>" <?php echo $yearFilter === (string)$yearOption ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars((string)$yearOption); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="filter-actions">
                                <button type="submit" class="btn">Apply</button>
                                <a href="bond_master.php" class="btn" style="background: #6c757d; text-decoration: none;">Reset</a>
                            </div>
                        </div>
                        <div class="muted-note">
                            Only the latest updated record for the same item and HS code is shown.
                        </div>
                    </form>
                    <div class="data-table">
                        <table>
                            <thead>
                                <tr>
                                    <th>SL No</th>
                                    <th>Group / Item</th>
                                    <th>Covered HS Codes</th>
                                    <th>Start Date</th>
                                    <th>Expiry Date</th>
                                    <th>Total Import PRAPPOTA (KG)</th>
                                    <th>Import (bond benefits) IM-7 (KG)</th>
                                    <th>Local Import / IM-4 (KG)</th>
                                    <th>Import Remaining Balance IM-7 (KG)</th>
                                    <th>Unit Name</th>
                                    <th>Last Updated</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($result && $result->num_rows > 0): ?>
                                    <?php while($row = $result->fetch_assoc()): ?>
                                        <tr>
                                            <td><?php echo htmlspecialchars($row['sl_no']); ?></td>
                                            <td><?php echo htmlspecialchars($row['description']); ?></td>
                                            <td class="hs-codes-display"><?php echo htmlspecialchars($row['hs_codes'] ?? '-'); ?></td>
                                            <td><?php echo $row['prappota_start_date'] ? date('d-m-Y', strtotime($row['prappota_start_date'])) : '-'; ?></td>
                                            <td><?php echo $row['prappota_expiry_date'] ? date('d-m-Y', strtotime($row['prappota_expiry_date'])) : '-'; ?></td>
                                            <td><?php echo number_format($row['total_import'], 2); ?></td>
                                            <td><?php echo number_format($row['import_bond_benefits'], 2); ?></td>
                                            <td><?php echo number_format($row['local_import_im4'] ?? 0, 2); ?></td>
                                            <td><?php echo number_format($row['remaining_balance'], 2); ?></td>
                                            <td><?php echo htmlspecialchars($row['unit_name']); ?></td>
                                            <td><?php echo !empty($row['updated_at']) ? date('d-m-Y H:i', strtotime($row['updated_at'])) : '-'; ?></td>
                                            <td class="action-buttons">
                                                <a href="<?php echo htmlspecialchars(getBondMasterFilterUrl(['edit' => $row['id']]) . '#edit-form'); ?>" class="btn-edit">Edit</a>
                                                <a href="<?php echo htmlspecialchars(getBondMasterFilterUrl(['delete' => $row['id']])); ?>" class="btn-delete" onclick="return confirm('Are you sure you want to delete this item?');">Delete</a>
                                            </td>
                                        </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="12" style="text-align: center; padding: 20px;">No items found for the selected filters.</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </main>

            <!-- Footer -->
            <footer class="app-footer">
                <p>&copy; 2024 Supply Chain Management Portal. All Rights Reserved.</p>
            </footer>
        </div>
    </div>

    <script>
        function addHsCode() {
            const container = document.getElementById('hsCodesContainer');
            const newInput = document.createElement('div');
            newInput.className = 'hs-code-input';
            newInput.innerHTML = `
                <input type="text" name="hs_codes[]" placeholder="Enter Covered HS Code" required>
                <button type="button" class="btn-remove-hs" onclick="removeHsCode(this)">Remove</button>
            `;
            container.appendChild(newInput);
        }

        function removeHsCode(button) {
            button.parentElement.remove();
        }

        document.addEventListener('DOMContentLoaded', function() {
            const editForm = document.getElementById('edit-form');
            const isEditing = <?php echo $editData ? 'true' : 'false'; ?>;
            if (isEditing && editForm) {
                editForm.scrollIntoView({ behavior: 'smooth', block: 'start' });
                const firstEditable = editForm.querySelector('#start_date') || editForm.querySelector('input, select, textarea');
                if (firstEditable) {
                    firstEditable.focus();
                }
            }
        });
    </script>
</body>
</html>
<?php $conn->close(); ?>
