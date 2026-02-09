<?php
require_once 'auth/session.php';
requirePageAccess(__FILE__);

$user = getCurrentUser();
$conn = getDBConnection();

$message = '';
$messageType = '';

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
                $sql = "INSERT INTO raw_materials (sl_no, description, prappota_start_date, prappota_expiry_date, total_import, import_bond_benefits, remaining_balance, unit_name, bonded_ware_house_1, bonded_ware_house_2, bonded_ware_house_3) 
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
                
                $stmt = $conn->prepare($sql);
                $stmt->bind_param("isssdddssss", $data[0], $data[1], $startDate, $expiryDate, $data[5], $data[6], $data[7], $data[8], $data[9], $data[10], $data[11]);
                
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
                $message = "✅ Successfully imported $successCount records!";
                $messageType = "success";
            } else if ($skippedCount > 0 && $errorCount == 0) {
                $message = "✅ Imported $successCount new records. Skipped $skippedCount duplicate records.";
                $messageType = "success";
            } else {
                $message = "⚠️ Imported $successCount records, skipped $skippedCount duplicates, $errorCount errors.";
                $messageType = "warning";
            }
        } else {
            $message = "❌ Please upload a CSV file only.";
            $messageType = "error";
        }
    } else {
        $message = "❌ Error uploading file.";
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
    $remaining_balance = $_POST['remaining_balance'] ?? 0;
    $unit_name = $_POST['unit_name'] ?? '';
    $warehouse_1 = $_POST['warehouse_1'] ?? '';
    $warehouse_2 = $_POST['warehouse_2'] ?? '';
    $warehouse_3 = $_POST['warehouse_3'] ?? '';
    $hs_codes = $_POST['hs_codes'] ?? []; // Array of HS codes
    
    $sql = "INSERT INTO raw_materials (sl_no, description, prappota_start_date, prappota_expiry_date, total_import, import_bond_benefits, remaining_balance, unit_name, bonded_ware_house_1, bonded_ware_house_2, bonded_ware_house_3) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
    
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("isssdddssss", $sl_no, $description, $start_date, $expiry_date, $total_import, $import_benefits, $remaining_balance, $unit_name, $warehouse_1, $warehouse_2, $warehouse_3);
    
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
        
        $message = "✅ Item added successfully!";
        $messageType = "success";
    } else {
        $message = "❌ Error adding item: " . $conn->error;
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
        $_SESSION['message'] = "✅ Item deleted successfully!";
        $_SESSION['messageType'] = "success";
    } else {
        $_SESSION['message'] = "❌ Error deleting item.";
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
    $remaining_balance = $_POST['remaining_balance'];
    $unit_name = $_POST['unit_name'];
    $warehouse_1 = $_POST['warehouse_1'];
    $warehouse_2 = $_POST['warehouse_2'];
    $warehouse_3 = $_POST['warehouse_3'];
    $hs_codes = $_POST['hs_codes'] ?? [];
    
    $sql = "UPDATE raw_materials SET sl_no=?, description=?, prappota_start_date=?, prappota_expiry_date=?, total_import=?, import_bond_benefits=?, remaining_balance=?, unit_name=?, bonded_ware_house_1=?, bonded_ware_house_2=?, bonded_ware_house_3=? WHERE id=?";
    
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("isssdddssssi", $sl_no, $description, $start_date, $expiry_date, $total_import, $import_benefits, $remaining_balance, $unit_name, $warehouse_1, $warehouse_2, $warehouse_3, $id);
    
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
        
        $message = "✅ Item updated successfully!";
        $messageType = "success";
    } else {
        $message = "❌ Error updating item.";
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

// Fetch all items with their HS codes
$sql = "SELECT rm.*, GROUP_CONCAT(mhc.hs_code SEPARATOR ', ') as hs_codes 
        FROM raw_materials rm 
        LEFT JOIN material_hs_codes mhc ON rm.id = mhc.material_id 
        GROUP BY rm.id 
        ORDER BY rm.id DESC";
$result = $conn->query($sql);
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
                        <h3>📤 Upload CSV File</h3>
                        <form method="POST" enctype="multipart/form-data" onsubmit="return confirm('Are you sure you want to upload this CSV file? This will add new records to the database.');">
                            <div class="file-upload-wrapper">
                                <input type="file" name="csvFile" accept=".csv" required>
                                <button type="submit" name="upload_csv" class="btn">Upload CSV</button>
                            </div>
                            <p style="margin-top: 10px; font-size: 12px; color: #666;">
                                <strong>CSV Format:</strong> SL NO, Description, HS Codes (multiple codes separated by line breaks in same cell), Start Date, Expiry Date, Total Import, Import Benefits, Remaining Balance, Unit, Warehouse 1, Warehouse 2, Warehouse 3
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
                    <form class="form-section" method="POST">
                        <h3><?php echo $editData ? 'Edit Item' : 'Add New Bond Item'; ?></h3>
                        <?php if ($editData): ?>
                            <input type="hidden" name="id" value="<?php echo $editData['id']; ?>">
                        <?php endif; ?>
                        
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="sl_no">SL No</label>
                                <input type="number" id="sl_no" name="sl_no" value="<?php echo $editData['sl_no'] ?? ''; ?>">
                            </div>
                            <div class="form-group">
                                <label for="description">Description *</label>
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
                                <label for="total_import">Total Import (MT)</label>
                                <input type="number" step="0.01" id="total_import" name="total_import" value="<?php echo $editData['total_import'] ?? ''; ?>">
                            </div>
                            <div class="form-group">
                                <label for="import_benefits">Import Benefits</label>
                                <input type="number" step="0.01" id="import_benefits" name="import_benefits" value="<?php echo $editData['import_bond_benefits'] ?? ''; ?>">
                            </div>
                            <div class="form-group">
                                <label for="remaining_balance">Remaining Balance</label>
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
                            <label>HS Codes *</label>
                            <div class="hs-codes-container" id="hsCodesContainer">
                                <?php if (!empty($editHsCodes)): ?>
                                    <?php foreach ($editHsCodes as $index => $hsCode): ?>
                                        <div class="hs-code-input">
                                            <input type="text" name="hs_codes[]" value="<?php echo htmlspecialchars($hsCode); ?>" placeholder="Enter HS Code" required>
                                            <?php if ($index > 0): ?>
                                                <button type="button" class="btn-remove-hs" onclick="removeHsCode(this)">Remove</button>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="hs-code-input">
                                        <input type="text" name="hs_codes[]" placeholder="Enter HS Code" required>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <button type="button" class="btn-add-hs" onclick="addHsCode()" style="margin-top: 10px;">+ Add Another HS Code</button>
                        </div>
                        
                        <div style="margin-top: 20px; display: flex; gap: 10px;">
                            <button type="submit" name="<?php echo $editData ? 'update_item' : 'add_item'; ?>" class="btn">
                                <?php echo $editData ? 'Update Item' : 'Add Item'; ?>
                            </button>
                            <?php if ($editData): ?>
                                <a href="bond_master.php" class="btn" style="background: #6c757d; text-decoration: none; display: inline-block;">Cancel</a>
                            <?php endif; ?>
                        </div>
                    </form>
            
                    <h3>Existing Bond Items (<?php echo $result->num_rows; ?>)</h3>
                    <div class="data-table">
                        <table>
                            <thead>
                                <tr>
                                    <th>SL No</th>
                                    <th>Description</th>
                                    <th>HS Codes</th>
                                    <th>Start Date</th>
                                    <th>Expiry Date</th>
                                    <th>Total Import</th>
                                    <th>Benefits</th>
                                    <th>Balance</th>
                                    <th>Unit</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($result->num_rows > 0): ?>
                                    <?php while($row = $result->fetch_assoc()): ?>
                                        <tr>
                                            <td><?php echo htmlspecialchars($row['sl_no']); ?></td>
                                            <td><?php echo htmlspecialchars($row['description']); ?></td>
                                            <td class="hs-codes-display"><?php echo htmlspecialchars($row['hs_codes'] ?? '-'); ?></td>
                                            <td><?php echo $row['prappota_start_date'] ? date('d-m-Y', strtotime($row['prappota_start_date'])) : '-'; ?></td>
                                            <td><?php echo $row['prappota_expiry_date'] ? date('d-m-Y', strtotime($row['prappota_expiry_date'])) : '-'; ?></td>
                                            <td><?php echo number_format($row['total_import'], 2); ?></td>
                                            <td><?php echo number_format($row['import_bond_benefits'], 2); ?></td>
                                            <td><?php echo number_format($row['remaining_balance'], 2); ?></td>
                                            <td><?php echo htmlspecialchars($row['unit_name']); ?></td>
                                            <td class="action-buttons">
                                                <a href="?edit=<?php echo $row['id']; ?>" class="btn-edit">Edit</a>
                                                <a href="?delete=<?php echo $row['id']; ?>" class="btn-delete" onclick="return confirm('Are you sure you want to delete this item?');">Delete</a>
                                            </td>
                                        </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="10" style="text-align: center; padding: 20px;">No items found. Add or upload data.</td>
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
                <input type="text" name="hs_codes[]" placeholder="Enter HS Code" required>
                <button type="button" class="btn-remove-hs" onclick="removeHsCode(this)">Remove</button>
            `;
            container.appendChild(newInput);
        }

        function removeHsCode(button) {
            button.parentElement.remove();
        }
    </script>
</body>
</html>
<?php $conn->close(); ?>