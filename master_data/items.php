<?php
/**
 * Master Data - Item Code / HS Code Mapping
 */
require_once '../auth/session.php';
requireLogin();

$allowedPages = getUserAccessiblePages();
if (!in_array('master_data/items.php', $allowedPages, true)) {
    $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http";
    $host = $_SERVER['HTTP_HOST'];
    $baseUrl = $protocol . "://" . $host . dirname($_SERVER['PHP_SELF']);
    $baseUrl = str_replace('/master_data', '', $baseUrl);
    header('Location: ' . $baseUrl . '/auth/access-denied.php');
    exit();
}

$conn = getDBConnection();
$message = '';
$messageType = '';
$editItem = null;

// --- POST handlers ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // Add item
    if (isset($_POST['add_item'])) {
        $code = trim($_POST['item_code'] ?? '');
        $name = trim($_POST['item_name'] ?? '');
        $hs   = trim($_POST['hs_code'] ?? '') ?: null;
        if ($code !== '' && $name !== '') {
            $stmt = $conn->prepare("INSERT INTO master_items (item_code, item_name, hs_code) VALUES (?, ?, ?)");
            $stmt->bind_param("sss", $code, $name, $hs);
            if ($stmt->execute()) {
                $message = 'Item added successfully.';
                $messageType = 'success';
            } else {
                if ($conn->errno === 1062) {
                    $message = 'Item code already exists.';
                } else {
                    $message = 'Failed to add item: ' . $stmt->error;
                }
                $messageType = 'error';
            }
            $stmt->close();
        }
    }

    // Update item
    elseif (isset($_POST['update_item'])) {
        $id   = intval($_POST['item_id'] ?? 0);
        $code = trim($_POST['item_code'] ?? '');
        $name = trim($_POST['item_name'] ?? '');
        $hs   = trim($_POST['hs_code'] ?? '') ?: null;
        if ($id > 0 && $code !== '' && $name !== '') {
            $stmt = $conn->prepare("UPDATE master_items SET item_code = ?, item_name = ?, hs_code = ? WHERE id = ?");
            $stmt->bind_param("sssi", $code, $name, $hs, $id);
            if ($stmt->execute()) {
                $message = 'Item updated successfully.';
                $messageType = 'success';
            } else {
                if ($conn->errno === 1062) {
                    $message = 'Item code already exists.';
                } else {
                    $message = 'Failed to update: ' . $stmt->error;
                }
                $messageType = 'error';
            }
            $stmt->close();
        }
    }

    // Delete item
    elseif (isset($_POST['delete_item'])) {
        $id = intval($_POST['item_id'] ?? 0);
        if ($id > 0) {
            $stmt = $conn->prepare("DELETE FROM master_items WHERE id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $stmt->close();
            $message = 'Item deleted.';
            $messageType = 'success';
        }
    }

    // Bulk upload TSV/CSV
    elseif (isset($_POST['upload_items']) && isset($_FILES['itemsFile'])) {
        $file = $_FILES['itemsFile'];
        if ($file['error'] === 0) {
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            $delimiter = ($ext === 'tsv' || $ext === 'txt') ? "\t" : ",";
            $handle = fopen($file['tmp_name'], 'r');
            $headers = fgetcsv($handle, 0, $delimiter);
            if ($headers) {
                $headers = array_map('trim', $headers);
                $headers = array_map('strtolower', $headers);
                $colCode = array_search('item_code', $headers);
                $colName = array_search('item_name', $headers);
                $colHs   = array_search('hs_code', $headers);
                // Also try alternate header names
                if ($colCode === false) $colCode = array_search('item', $headers);
                if ($colName === false) $colName = array_search('description', $headers);
                if ($colName === false) $colName = array_search('name', $headers);

                if ($colCode !== false && $colName !== false) {
                    $inserted = 0; $skipped = 0;
                    $stmt = $conn->prepare("INSERT IGNORE INTO master_items (item_code, item_name, hs_code) VALUES (?, ?, ?)");
                    while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
                        $code = trim($row[$colCode] ?? '');
                        $name = trim($row[$colName] ?? '');
                        $hs   = ($colHs !== false) ? (trim($row[$colHs] ?? '') ?: null) : null;
                        if ($code === '' || $name === '') { $skipped++; continue; }
                        $stmt->bind_param("sss", $code, $name, $hs);
                        if ($stmt->execute() && $stmt->affected_rows > 0) {
                            $inserted++;
                        } else {
                            $skipped++;
                        }
                    }
                    $stmt->close();
                    $message = "Upload complete: $inserted added, $skipped skipped (duplicates/empty).";
                    $messageType = 'success';
                } else {
                    $message = 'File must have "item_code" (or "item") and "item_name" (or "description") columns.';
                    $messageType = 'error';
                }
            }
            fclose($handle);
        } else {
            $message = 'File upload error.';
            $messageType = 'error';
        }
    }
}

// Edit mode
if (isset($_GET['edit'])) {
    $eid = intval($_GET['edit']);
    $stmt = $conn->prepare("SELECT * FROM master_items WHERE id = ?");
    $stmt->bind_param("i", $eid);
    $stmt->execute();
    $editItem = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

// Search
$search = trim($_GET['q'] ?? '');
$items = [];
if ($search !== '') {
    $like = '%' . $search . '%';
    $stmt = $conn->prepare("SELECT * FROM master_items WHERE item_code LIKE ? OR item_name LIKE ? OR hs_code LIKE ? ORDER BY item_code ASC");
    $stmt->bind_param("sss", $like, $like, $like);
    $stmt->execute();
    $items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
} else {
    $result = $conn->query("SELECT * FROM master_items ORDER BY item_code ASC");
    if ($result) $items = $result->fetch_all(MYSQLI_ASSOC);
}

$totalItems = 0;
$countRes = $conn->query("SELECT COUNT(*) as cnt FROM master_items");
if ($countRes) $totalItems = $countRes->fetch_assoc()['cnt'];

$conn->close();
?>

<?php include '../includes/head.php'; ?>
<?php include __DIR__ . '/sidebar.php'; ?>
<?php include '../includes/header.php'; ?>

<style>
    .mi-section {
        background: #fff; border: 2px solid #e1e8f0; border-radius: 12px;
        padding: 20px; margin-bottom: 20px;
    }
    .mi-upload {
        border: 2px dashed #bdc3c7; border-radius: 10px; padding: 15px;
        margin-bottom: 15px; background: #f9fafb;
    }
    .mi-upload form { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
    .mi-form { display: grid; grid-template-columns: 1fr 1fr 1fr auto; gap: 10px; margin-bottom: 15px; }
    .mi-form input { padding: 8px 10px; border: 1px solid #ddd; border-radius: 6px; font-size: 14px; }
    .mi-form button, .mi-upload button {
        padding: 8px 16px; background: #2ecc71; color: white;
        border: none; border-radius: 6px; cursor: pointer; font-size: 14px; white-space: nowrap;
    }
    .mi-form button:hover, .mi-upload button:hover { background: #27ae60; }
    .mi-form .btn-update { background: #3498db; }
    .mi-form .btn-update:hover { background: #2980b9; }
    .mi-table { width: 100%; border-collapse: collapse; font-size: 13px; }
    .mi-table th { background: #f1f3f5; padding: 10px; text-align: left; border-bottom: 2px solid #dee2e6; }
    .mi-table td { padding: 8px 10px; border-bottom: 1px solid #eee; }
    .mi-table tr:hover { background: #f8f9fa; }
    .mi-actions { display: flex; gap: 5px; }
    .mi-actions button { padding: 4px 10px; border: none; border-radius: 4px; cursor: pointer; font-size: 12px; }
    .btn-edit { background: #3498db; color: white; }
    .btn-del { background: #e74c3c; color: white; }
    .mi-search { display: flex; gap: 10px; margin-bottom: 15px; }
    .mi-search input { flex: 1; padding: 8px 10px; border: 1px solid #ddd; border-radius: 6px; }
    .mi-search button { padding: 8px 16px; background: #3498db; color: white; border: none; border-radius: 6px; cursor: pointer; }
    .mi-alert.success { color: #155724; background: #d4edda; padding: 8px 12px; border-radius: 6px; margin-bottom: 10px; }
    .mi-alert.error { color: #721c24; background: #f8d7da; padding: 8px 12px; border-radius: 6px; margin-bottom: 10px; }
    .mi-count { color: #7f8c8d; font-size: 13px; margin-bottom: 10px; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>Master Items</h1>
        <p style="color:#7f8c8d;">Manage Item Code to HS Code mappings. These are used for bond quantity matching.</p>

        <?php if ($message): ?>
            <div class="mi-alert <?php echo $messageType; ?>"><?php echo htmlspecialchars($message); ?></div>
        <?php endif; ?>

        <!-- Bulk Upload -->
        <div class="mi-upload">
            <strong>Bulk Upload (TSV/CSV)</strong>
            <p style="font-size:12px; color:#7f8c8d; margin:5px 0;">File must have columns: item_code (or item), item_name (or description), hs_code (optional)</p>
            <form method="POST" enctype="multipart/form-data">
                <input type="file" name="itemsFile" accept=".tsv,.csv,.txt" required>
                <button type="submit" name="upload_items">Upload</button>
            </form>
        </div>

        <!-- Add / Edit Form -->
        <div class="mi-section">
            <h3><?php echo $editItem ? 'Edit Item' : 'Add New Item'; ?></h3>
            <form method="POST" class="mi-form">
                <?php if ($editItem): ?>
                    <input type="hidden" name="item_id" value="<?php echo $editItem['id']; ?>">
                <?php endif; ?>
                <input type="text" name="item_code" placeholder="Item Code *" required
                       value="<?php echo htmlspecialchars($editItem['item_code'] ?? ''); ?>">
                <input type="text" name="item_name" placeholder="Item Name *" required
                       value="<?php echo htmlspecialchars($editItem['item_name'] ?? ''); ?>">
                <input type="text" name="hs_code" placeholder="HS Code (e.g. 5208.11.00)"
                       value="<?php echo htmlspecialchars($editItem['hs_code'] ?? ''); ?>">
                <?php if ($editItem): ?>
                    <button type="submit" name="update_item" class="btn-update">Update</button>
                <?php else: ?>
                    <button type="submit" name="add_item">Add</button>
                <?php endif; ?>
            </form>
            <?php if ($editItem): ?>
                <a href="items.php" style="font-size:13px; color:#e74c3c;">Cancel Edit</a>
            <?php endif; ?>
        </div>

        <!-- Search + Table -->
        <div class="mi-section">
            <form method="GET" class="mi-search">
                <input type="text" name="q" placeholder="Search by item code, name, or HS code..."
                       value="<?php echo htmlspecialchars($search); ?>">
                <button type="submit">Search</button>
                <?php if ($search): ?>
                    <a href="items.php" style="padding:8px 12px; color:#e74c3c; text-decoration:none;">Clear</a>
                <?php endif; ?>
            </form>

            <div class="mi-count">
                <?php if ($search): ?>
                    Found <?php echo count($items); ?> of <?php echo $totalItems; ?> total items
                <?php else: ?>
                    Total: <?php echo $totalItems; ?> items
                <?php endif; ?>
            </div>

            <table class="mi-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Item Code</th>
                        <th>Item Name</th>
                        <th>HS Code</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($items)): ?>
                        <tr><td colspan="5" style="text-align:center; color:#999; padding:20px;">No items found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($items as $i => $item): ?>
                        <tr>
                            <td><?php echo $i + 1; ?></td>
                            <td><strong><?php echo htmlspecialchars($item['item_code']); ?></strong></td>
                            <td><?php echo htmlspecialchars($item['item_name']); ?></td>
                            <td><?php echo htmlspecialchars($item['hs_code'] ?? '-'); ?></td>
                            <td class="mi-actions">
                                <a href="?edit=<?php echo $item['id']; ?>"><button class="btn-edit">Edit</button></a>
                                <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this item?');">
                                    <input type="hidden" name="item_id" value="<?php echo $item['id']; ?>">
                                    <button type="submit" name="delete_item" class="btn-del">Del</button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</main>

<?php include '../includes/footer.php'; ?>
