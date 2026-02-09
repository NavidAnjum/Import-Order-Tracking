<?php
/**
 * Step 3: Bond Department Processing
 * Review POs, check quotas, update raw materials
 */
require_once 'auth/session.php';
requirePageAccess(__FILE__);

$conn = getDBConnection();
$user = getCurrentUser();
$message = '';
$messageType = '';

// Helper: find matching raw material for a PO item (by HS code then name)
function findMatchingRM($item, $rawMats) {
    $itemCode = trim($item['item_code'] ?? '');
    $itemName = strtolower(trim($item['item_name'] ?? ''));
    // Normalize: strip dots/spaces for comparison
    $itemCodeNorm = str_replace(['.', ' '], '', $itemCode);

    // Try HS code matching first
    foreach ($rawMats as $rm) {
        $hsCode = trim($rm['hs_code'] ?? '');
        $hsCodeNorm = str_replace(['.', ' '], '', $hsCode);

        if ($itemCodeNorm !== '' && $hsCodeNorm !== '') {
            // Exact match
            if ($itemCodeNorm === $hsCodeNorm) return $rm;
            // Prefix match (item_code starts with hs_code or vice versa)
            if (strlen($hsCodeNorm) >= 4 && strpos($itemCodeNorm, $hsCodeNorm) === 0) return $rm;
            if (strlen($itemCodeNorm) >= 4 && strpos($hsCodeNorm, $itemCodeNorm) === 0) return $rm;
            // First 4 digits match (tariff heading)
            if (strlen($itemCodeNorm) >= 4 && strlen($hsCodeNorm) >= 4 && substr($itemCodeNorm, 0, 4) === substr($hsCodeNorm, 0, 4)) return $rm;
        }
    }

    // Fallback: name matching
    foreach ($rawMats as $rm) {
        $rmName = strtolower(trim($rm['description'] ?? ''));
        if ($itemName !== '' && $rmName !== '') {
            if (strpos($itemName, $rmName) !== false || strpos($rmName, $itemName) !== false) return $rm;
        }
    }

    return null;
}

// Ensure matched_rm_id column exists on po_items
$conn->query("ALTER TABLE po_items ADD COLUMN IF NOT EXISTS matched_rm_id INT NULL");

// Auto-propagate: fill matched_rm_id for items that share item_code with already-matched items
$conn->query("UPDATE po_items p1
    JOIN (SELECT item_code, matched_rm_id FROM po_items WHERE matched_rm_id IS NOT NULL AND matched_rm_id > 0 AND item_code IS NOT NULL AND item_code != '' GROUP BY item_code) p2
    ON p1.item_code = p2.item_code
    SET p1.matched_rm_id = p2.matched_rm_id
    WHERE p1.matched_rm_id IS NULL OR p1.matched_rm_id = 0");

// Handle manual RM matching - propagate to all items with same item_code
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_rm_match'])) {
    $item_id = intval($_POST['item_id'] ?? 0);
    $rm_id = intval($_POST['rm_id'] ?? 0);
    $redirect_po = intval($_POST['redirect_po'] ?? 0);
    if ($item_id > 0 && $rm_id > 0) {
        // Get the item_code of this item
        $codeRes = $conn->query("SELECT item_code FROM po_items WHERE id = $item_id");
        $itemCode = ($codeRes && $row = $codeRes->fetch_assoc()) ? $row['item_code'] : '';

        // Update this item
        $stmt = $conn->prepare("UPDATE po_items SET matched_rm_id = ? WHERE id = ?");
        $stmt->bind_param("ii", $rm_id, $item_id);
        $stmt->execute();
        $stmt->close();

        // Propagate to ALL items with same item_code that don't have a match yet
        if ($itemCode !== '') {
            $stmt2 = $conn->prepare("UPDATE po_items SET matched_rm_id = ? WHERE item_code = ? AND (matched_rm_id IS NULL OR matched_rm_id = 0)");
            $stmt2->bind_param("is", $rm_id, $itemCode);
            $stmt2->execute();
            $stmt2->close();
        }

        if ($redirect_po > 0) {
            header("Location: 2.5-bond-processing.php?po_id=$redirect_po&msg=linked");
            exit;
        }
    }
}

// Handle quota update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_quota'])) {
    $material_id = intval($_POST['material_id'] ?? 0);
    $new_quota = floatval($_POST['new_quota'] ?? 0);
    $reason = trim($_POST['reason'] ?? '');
    
    if ($material_id > 0 && $new_quota >= 0) {
        $stmt = $conn->prepare("UPDATE raw_materials SET remaining_balance = ?, updated_at = NOW() WHERE id = ?");
        $stmt->bind_param("di", $new_quota, $material_id);
        
        if ($stmt->execute()) {
            $message = 'Quota updated successfully!';
            $messageType = 'success';
        } else {
            $message = 'Error updating quota: ' . $stmt->error;
            $messageType = 'error';
        }
        $stmt->close();
    }
}

// Handle bond approval
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['approve_bond'])) {
    $po_id = intval($_POST['po_id'] ?? 0);
    $bond_status = trim($_POST['bond_status'] ?? '');
    $bond_remarks = trim($_POST['bond_remarks'] ?? '');
    $bond_approval_date = !empty($_POST['bond_approval_date']) ? $_POST['bond_approval_date'] : date('Y-m-d');
    $import_type = trim($_POST['import_type'] ?? '');
    $im7_option = trim($_POST['im7_option'] ?? '');
    
    // Clear im7_option if not IM7
    if ($import_type != 'im7') $im7_option = '';

    // Check previous status to prevent double deduction
    $prevBondStatus = null;
    if ($po_id > 0) {
        $prevCheck = $conn->query("SELECT bond_status FROM purchase_orders WHERE id = $po_id");
        if ($prevCheck && $prevRow = $prevCheck->fetch_assoc()) {
            $prevBondStatus = $prevRow['bond_status'];
        }
    }

    if ($po_id > 0) {
        // Update with import_type and IM7 option
        $stmt = $conn->prepare("UPDATE purchase_orders SET 
            import_type = ?, im7_option = ?, bond_status = ?, bond_remarks = ?, bond_approval_date = ?,
            status = CASE WHEN ? = 'approved' THEN 'bond_approved' ELSE 'bond_rejected' END,
            updated_at = NOW() WHERE id = ?");
        $stmt->bind_param("ssssssi", $import_type, $im7_option, $bond_status, $bond_remarks, $bond_approval_date, $bond_status, $po_id);
        
        if ($stmt->execute()) {
            // Deduct from raw materials if newly approved (prevent double deduction)
            if ($bond_status == 'approved' && $prevBondStatus != 'approved') {
                // Load all raw materials for matching
                $rmAll = [];
                $rmResult = $conn->query("SELECT id, hs_code, description, remaining_balance FROM raw_materials");
                if ($rmResult) { while ($rm = $rmResult->fetch_assoc()) { $rmAll[] = $rm; } }

                // Build cross-PO item_code → rm_id lookup for deduction
                $codeRmMap = [];
                $mapRes = $conn->query("SELECT DISTINCT item_code, matched_rm_id FROM po_items WHERE matched_rm_id IS NOT NULL AND matched_rm_id > 0 AND item_code IS NOT NULL AND item_code != ''");
                if ($mapRes) { while ($mr = $mapRes->fetch_assoc()) { $codeRmMap[$mr['item_code']] = $mr['matched_rm_id']; } }

                $itemsResult = $conn->query("SELECT id, item_code, item_name, ordered_qty, matched_rm_id FROM po_items WHERE po_id = $po_id");
                while ($item = $itemsResult->fetch_assoc()) {
                    $qty = floatval($item['ordered_qty']);
                    // 1. Own manual match
                    $matched = null;
                    if (!empty($item['matched_rm_id'])) {
                        foreach ($rmAll as $rm) {
                            if ($rm['id'] == $item['matched_rm_id']) { $matched = $rm; break; }
                        }
                    }
                    // 2. Cross-PO same item_code match
                    if (!$matched && !empty($item['item_code']) && isset($codeRmMap[$item['item_code']])) {
                        foreach ($rmAll as $rm) {
                            if ($rm['id'] == $codeRmMap[$item['item_code']]) { $matched = $rm; break; }
                        }
                    }
                    // 3. Auto-match
                    if (!$matched) $matched = findMatchingRM($item, $rmAll);
                    if ($matched && $qty > 0) {
                        $newBalance = max(0, floatval($matched['remaining_balance']) - $qty);
                        $stmtD = $conn->prepare("UPDATE raw_materials SET remaining_balance = ?, updated_at = NOW() WHERE id = ?");
                        $stmtD->bind_param("di", $newBalance, $matched['id']);
                        $stmtD->execute();
                        $stmtD->close();
                        // Update local array so subsequent items see updated balance
                        foreach ($rmAll as &$r) {
                            if ($r['id'] == $matched['id']) { $r['remaining_balance'] = $newBalance; break; }
                        }
                        unset($r);
                    }
                }
            }
            
            $message = 'Bond ' . ($bond_status == 'approved' ? 'approved' : 'rejected') . ' successfully!';
            $messageType = 'success';
        } else {
            $message = 'Error: ' . $stmt->error;
            $messageType = 'error';
        }
        $stmt->close();
    }
}



// Handle redirect message
if (isset($_GET['msg']) && $_GET['msg'] === 'linked') {
    $message = 'Raw material linked successfully!';
    $messageType = 'success';
}

// Get selected PO
$selectedPoId = intval($_GET['po_id'] ?? 0);
$selectedPO = null;
$poItems = [];

if ($selectedPoId > 0) {
    $poResult = $conn->query("
        SELECT po.*, r.req_no, r.department, r.buyer 
        FROM purchase_orders po
        LEFT JOIN requisitions r ON po.requisition_id = r.id
        WHERE po.id = $selectedPoId
    ");
    if ($poResult && $poResult->num_rows > 0) {
        $selectedPO = $poResult->fetch_assoc();
    }
    
    $itemsResult = $conn->query("SELECT * FROM po_items WHERE po_id = $selectedPoId");
    if ($itemsResult) {
        while ($item = $itemsResult->fetch_assoc()) {
            $poItems[] = $item;
        }
    }
}

// Get all pending POs for bond review
$pendingPOs = [];
$pendingResult = $conn->query("
    SELECT po.*, r.req_no, r.department, 
           COUNT(pi.id) as item_count, SUM(pi.total_amount) as total_amount
    FROM purchase_orders po
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    LEFT JOIN po_items pi ON po.id = pi.po_id
    WHERE po.date_sent_to_bond IS NOT NULL 
    AND (po.bond_status IS NULL OR po.bond_status = 'pending')
    GROUP BY po.id
    ORDER BY po.date_sent_to_bond DESC
");
if ($pendingResult) {
    while ($row = $pendingResult->fetch_assoc()) {
        $pendingPOs[] = $row;
    }
}

// Get all raw materials for quota management
$rawMaterials = [];
$rmResult = $conn->query("SELECT * FROM raw_materials ORDER BY description");
if ($rmResult) {
    while ($rm = $rmResult->fetch_assoc()) {
        $rawMaterials[] = $rm;
    }
}

$conn->close();
?>

<?php include 'includes/head.php'; ?>
<?php include 'includes/sidebar.php'; ?>
<?php include 'includes/header.php'; ?>

<style>
    .alert { padding: 15px; margin-bottom: 20px; border-radius: 5px; }
    .success { background-color: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
    .error { background-color: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
    
    .tabs { display: flex; gap: 5px; margin-bottom: 20px; border-bottom: 2px solid #ddd; padding-bottom: 10px; }
    .tab-btn { padding: 12px 25px; border: none; background: #f8f9fa; cursor: pointer; border-radius: 5px 5px 0 0; font-size: 14px; font-weight: 600; }
    .tab-btn.active { background: #3498db; color: white; }
    .tab-btn:hover:not(.active) { background: #e9ecef; }
    .tab-content { display: none; }
    .tab-content.active { display: block; }
    
    .form-section { background: #f8f9fa; padding: 20px; border-radius: 8px; margin-bottom: 20px; }
    .form-section h3 { margin-top: 0; color: #2c3e50; border-bottom: 2px solid #3498db; padding-bottom: 10px; }
    .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 5px; font-weight: 600; color: #34495e; font-size: 13px; }
    .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
    
    .btn { padding: 12px 25px; border: none; border-radius: 5px; cursor: pointer; font-size: 14px; font-weight: 600; }
    .btn-success { background: #27ae60; color: white; }
    .btn-danger { background: #e74c3c; color: white; }
    .btn-primary { background: #3498db; color: white; }
    .btn:hover { opacity: 0.9; }
    
    /* PO Cards */
    .po-card { 
        background: white; border: 2px solid #ddd; border-radius: 8px; 
        padding: 15px; margin-bottom: 15px; cursor: pointer; transition: all 0.2s;
    }
    .po-card:hover { border-color: #3498db; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
    .po-card.active { border-color: #27ae60; background: #f0fff4; }
    .po-card-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; }
    .po-card-header h4 { margin: 0; color: #2c3e50; }
    .po-card-body { font-size: 13px; color: #7f8c8d; }
    .po-card-body p { margin: 5px 0; }
    
    /* Import Type Badges */
    .badge { padding: 5px 12px; border-radius: 20px; font-size: 11px; font-weight: 600; }
    .badge-im4 { background: #3498db; color: white; }
    .badge-im7 { background: #9b59b6; color: white; }
    .badge-btma { background: #f39c12; color: white; }
    .badge-local { background: #27ae60; color: white; }
    
    /* Items Table */
    .items-table { width: 100%; border-collapse: collapse; font-size: 13px; margin-top: 15px; }
    .items-table th { background: #2c3e50; color: white; padding: 12px; text-align: left; }
    .items-table td { padding: 10px; border: 1px solid #ddd; }
    .items-table tr:nth-child(even) { background: #f9f9f9; }
    
    /* PO Details */
    .po-details { background: white; border: 2px solid #3498db; border-radius: 8px; padding: 20px; }
    .po-details h3 { margin-top: 0; color: #2c3e50; }
    .detail-row { display: flex; gap: 30px; flex-wrap: wrap; margin-bottom: 15px; }
    .detail-item { flex: 1; min-width: 150px; }
    .detail-item label { display: block; font-size: 11px; color: #7f8c8d; text-transform: uppercase; }
    .detail-item span { font-size: 15px; font-weight: 600; color: #2c3e50; }
    
    /* Import Type Info Box */
    .import-info { padding: 15px; border-radius: 8px; margin: 15px 0; }
    .import-info.im4 { background: #e8f4fd; border-left: 4px solid #3498db; }
    .import-info.im7 { background: #f3e8fd; border-left: 4px solid #9b59b6; }
    .import-info.btma { background: #fef5e7; border-left: 4px solid #f39c12; }
    .import-info.local { background: #e8fdf0; border-left: 4px solid #27ae60; }
    .import-info h4 { margin: 0 0 10px 0; }
    .import-info p { margin: 5px 0; font-size: 13px; }
    
    /* Quota Table */
    .quota-table { width: 100%; border-collapse: collapse; font-size: 13px; }
    .quota-table th { background: #9b59b6; color: white; padding: 12px; text-align: left; }
    .quota-table td { padding: 10px; border: 1px solid #ddd; }
    .quota-table tr:nth-child(even) { background: #f9f9f9; }
    .quota-low { background: #f8d7da !important; }
    .quota-ok { background: #d4edda !important; }
    .edit-quota-btn { padding: 5px 10px; background: #f39c12; color: white; border: none; border-radius: 4px; cursor: pointer; font-size: 12px; }
    
    /* Approval Box */
    .approval-box { background: #fff3cd; border: 2px solid #ffc107; border-radius: 8px; padding: 20px; margin-top: 20px; }
    .approval-box h4 { margin: 0 0 15px 0; color: #856404; }
    .approval-buttons { display: flex; gap: 15px; margin-top: 15px; }
    
    /* Modal */
    .modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 1000; }
    .modal.show { display: flex; align-items: center; justify-content: center; }
    .modal-content { background: white; border-radius: 8px; padding: 25px; width: 90%; max-width: 500px; }
    .modal-content h3 { margin-top: 0; }
    .modal-close { float: right; font-size: 24px; cursor: pointer; color: #999; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>🏦 Bond Department</h1>
        <p style="color: #7f8c8d; margin-bottom: 20px;">Review POs, manage quotas, and process bond approvals</p>
        
        <?php if ($message): ?>
            <div class="alert <?php echo $messageType; ?>"><?php echo htmlspecialchars($message); ?></div>
        <?php endif; ?>

        <!-- Tabs -->
        <div class="tabs">
            <button class="tab-btn active" onclick="showTab('pending')">📋 Pending POs (<?php echo count($pendingPOs); ?>)</button>
            <button class="tab-btn" onclick="showTab('quotas')">📊 Raw Material Quotas</button>
            <button class="tab-btn" onclick="showTab('history')">📜 Approval History</button>
        </div>

        <!-- Tab 1: Pending POs -->
        <div id="tab-pending" class="tab-content active">
            <div style="display: grid; grid-template-columns: 350px 1fr; gap: 20px;">
                <!-- PO List -->
                <div>
                    <h3 style="margin-top: 0;">Pending for Bond Review</h3>
                    <?php if (!empty($pendingPOs)): ?>
                        <?php foreach ($pendingPOs as $po): ?>
                        <div class="po-card <?php echo ($selectedPoId == $po['id']) ? 'active' : ''; ?>" 
                             onclick="window.location.href='2.5-bond-processing.php?po_id=<?php echo $po['id']; ?>'">
                            <div class="po-card-header">
                                <h4><?php echo htmlspecialchars($po['po_no']); ?></h4>
                                <span class="badge badge-<?php echo $po['import_type'] ?? 'im4'; ?>">
                                    <?php echo strtoupper($po['import_type'] ?? 'N/A'); ?>
                                </span>
                            </div>
                            <div class="po-card-body">
                                <p><strong>Req:</strong> <?php echo htmlspecialchars($po['req_no']); ?></p>
                                <p><strong>Supplier:</strong> <?php echo htmlspecialchars($po['supplier_name'] ?? 'N/A'); ?></p>
                                <p><strong>Items:</strong> <?php echo $po['item_count']; ?> | <strong>Amount:</strong> ৳<?php echo number_format($po['total_amount'] ?? 0, 2); ?></p>
                                <p><strong>Sent:</strong> <?php echo $po['date_sent_to_bond'] ? date('d-m-Y', strtotime($po['date_sent_to_bond'])) : 'N/A'; ?></p>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <p style="color: #7f8c8d; font-style: italic;">No pending POs for bond review.</p>
                    <?php endif; ?>
                </div>

                <!-- PO Details -->
                <div>
                    <?php if ($selectedPO): ?>
                    <div class="po-details">
                        <h3>PO Details: <?php echo htmlspecialchars($selectedPO['po_no']); ?></h3>
                        
                        <div class="detail-row">
                            <div class="detail-item">
                                <label>Requisition</label>
                                <span><?php echo htmlspecialchars($selectedPO['req_no']); ?></span>
                            </div>
                            <div class="detail-item">
                                <label>Department</label>
                                <span><?php echo htmlspecialchars($selectedPO['department']); ?></span>
                            </div>
                            <div class="detail-item">
                                <label>PI Number</label>
                                <span><?php echo htmlspecialchars($selectedPO['pi_number'] ?? 'N/A'); ?></span>
                            </div>
                            <div class="detail-item">
                                <label>Supplier</label>
                                <span><?php echo htmlspecialchars($selectedPO['supplier_name'] ?? 'N/A'); ?></span>
                            </div>
                        </div>
                        
                        <div class="detail-row">
                            <div class="detail-item">
                                <label>PO Date</label>
                                <span><?php echo $selectedPO['po_date'] ? date('d-m-Y', strtotime($selectedPO['po_date'])) : 'N/A'; ?></span>
                            </div>
                            <div class="detail-item">
                                <label>PI Date</label>
                                <span><?php echo $selectedPO['pi_date'] ? date('d-m-Y', strtotime($selectedPO['pi_date'])) : 'N/A'; ?></span>
                            </div>
                            <div class="detail-item">
                                <label>Sent to Bond</label>
                                <span><?php echo $selectedPO['date_sent_to_bond'] ? date('d-m-Y', strtotime($selectedPO['date_sent_to_bond'])) : 'N/A'; ?></span>
                            </div>
                        </div>

                        <!-- Items Table with Bond Quota -->
                        <h4 style="margin-top: 20px;">PO Items & Bond Quota Check</h4>
                        <table class="items-table">
                            <thead>
                                <tr>
                                    <th>Item Code</th>
                                    <th>Item Name</th>
                                    <th>Ordered Qty</th>
                                    <th style="background: #9b59b6;">Bond Balance</th>
                                    <th style="background: #9b59b6;">After Order</th>
                                    <th style="background: #9b59b6;">Status</th>
                                    <th>Unit Price</th>
                                    <th>Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php 
                                $grandTotal = 0;
                                $hasQuotaIssue = false;
                                
                                // Load raw materials for matching
                                $rawMatsConn = getDBConnection();
                                $rawMatsResult = $rawMatsConn->query("SELECT id, hs_code, description, remaining_balance, unit_name FROM raw_materials");
                                $rawMats = [];
                                if ($rawMatsResult) {
                                    while ($rm = $rawMatsResult->fetch_assoc()) {
                                        $rawMats[] = $rm;
                                    }
                                }
                                $rawMatsConn->close();
                                
                                // Build lookup: item_code → matched_rm_id from any item with same code
                                $codeToRmId = [];
                                foreach ($poItems as $pi) {
                                    if (!empty($pi['matched_rm_id']) && !empty($pi['item_code'])) {
                                        $codeToRmId[$pi['item_code']] = $pi['matched_rm_id'];
                                    }
                                }
                                // Also check across all POs for same item_code matches
                                $allMatchConn = getDBConnection();
                                $allMatchRes = $allMatchConn->query("SELECT DISTINCT item_code, matched_rm_id FROM po_items WHERE matched_rm_id IS NOT NULL AND matched_rm_id > 0 AND item_code IS NOT NULL AND item_code != ''");
                                if ($allMatchRes) {
                                    while ($mr = $allMatchRes->fetch_assoc()) {
                                        if (!isset($codeToRmId[$mr['item_code']])) {
                                            $codeToRmId[$mr['item_code']] = $mr['matched_rm_id'];
                                        }
                                    }
                                }
                                $allMatchConn->close();

                                foreach ($poItems as $item):
                                    $grandTotal += $item['total_amount'];
                                    $orderedQty = floatval($item['ordered_qty']);

                                    // 1. Check own manual match
                                    $matchedRM = null;
                                    if (!empty($item['matched_rm_id'])) {
                                        foreach ($rawMats as $rm) {
                                            if ($rm['id'] == $item['matched_rm_id']) { $matchedRM = $rm; break; }
                                        }
                                    }
                                    // 2. Check if another item with same item_code has a match
                                    if (!$matchedRM && !empty($item['item_code']) && isset($codeToRmId[$item['item_code']])) {
                                        $lookupId = $codeToRmId[$item['item_code']];
                                        foreach ($rawMats as $rm) {
                                            if ($rm['id'] == $lookupId) { $matchedRM = $rm; break; }
                                        }
                                    }
                                    // 3. Auto-match by HS code / name
                                    if (!$matchedRM) {
                                        $matchedRM = findMatchingRM($item, $rawMats);
                                    }

                                    $bondBalance = $matchedRM ? floatval($matchedRM['remaining_balance']) : null;
                                    $afterOrder = $bondBalance !== null ? $bondBalance - $orderedQty : null;
                                    $isInsufficient = ($afterOrder !== null && $afterOrder < 0);
                                    if ($isInsufficient) $hasQuotaIssue = true;
                                    $unit = $matchedRM ? $matchedRM['unit_name'] : $item['uom'];
                                ?>
                                <tr style="<?php echo $isInsufficient ? 'background: #f8d7da;' : ''; ?>">
                                    <td><code><?php echo htmlspecialchars($item['item_code']); ?></code></td>
                                    <td>
                                        <?php echo htmlspecialchars($item['item_name']); ?>
                                        <?php if ($matchedRM): ?>
                                        <br><small style="color: #9b59b6;">↳ <?php echo htmlspecialchars($matchedRM['description']); ?> (HS: <?php echo htmlspecialchars($matchedRM['hs_code'] ?? ''); ?>)</small>
                                        <?php endif; ?>
                                    </td>
                                    <td style="text-align: right; font-weight: 600;"><?php echo number_format($orderedQty, 2); ?> <?php echo $unit; ?></td>
                                    <td style="text-align: right; background: #f3e8fd;">
                                        <?php if ($bondBalance !== null): ?>
                                            <strong><?php echo number_format($bondBalance, 2); ?></strong> <?php echo $unit; ?>
                                        <?php else: ?>
                                            <span style="color: #999;">No match</span>
                                            <br><small><a href="#" onclick="this.nextElementSibling.style.display='block'; this.style.display='none'; return false;" style="color:#9b59b6; font-size:10px;">Link RM</a>
                                            <form method="POST" style="display:none; margin-top:3px;">
                                                <input type="hidden" name="item_id" value="<?php echo $item['id']; ?>">
                                                <input type="hidden" name="redirect_po" value="<?php echo $selectedPoId; ?>">
                                                <select name="rm_id" style="font-size:10px; padding:2px; max-width:140px;" onchange="if(this.value) this.form.submit();">
                                                    <option value="">-- Select --</option>
                                                    <?php foreach ($rawMats as $rm): ?>
                                                    <option value="<?php echo $rm['id']; ?>"><?php echo htmlspecialchars($rm['description']); ?> (<?php echo number_format($rm['remaining_balance'], 0); ?>)</option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <input type="hidden" name="save_rm_match" value="1">
                                            </form></small>
                                        <?php endif; ?>
                                    </td>
                                    <td style="text-align: right; background: #f3e8fd; font-weight: 600; color: <?php echo $isInsufficient ? '#dc3545' : '#27ae60'; ?>;">
                                        <?php if ($afterOrder !== null): ?>
                                            <?php echo number_format($afterOrder, 2); ?> <?php echo $unit; ?>
                                        <?php else: ?>
                                            -
                                        <?php endif; ?>
                                    </td>
                                    <td style="text-align: center; background: #f3e8fd;">
                                        <?php if ($bondBalance === null): ?>
                                            <span style="color: #f39c12;">⚠️ N/A</span>
                                        <?php elseif ($isInsufficient): ?>
                                            <span style="color: #dc3545; font-weight: 600;">❌ Insufficient</span>
                                        <?php else: ?>
                                            <span style="color: #27ae60; font-weight: 600;">✅ OK</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="text-align: right;">৳<?php echo number_format($item['unit_price'], 2); ?></td>
                                    <td style="text-align: right; font-weight: 600;">৳<?php echo number_format($item['total_amount'], 2); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr style="background: #2c3e50; color: white;">
                                    <td colspan="7" style="text-align: right; font-weight: 600;">Grand Total:</td>
                                    <td style="text-align: right; font-weight: 600;">৳<?php echo number_format($grandTotal, 2); ?></td>
                                </tr>
                            </tfoot>
                        </table>
                        
                        <?php if ($hasQuotaIssue && ($selectedPO['import_type'] ?? '') == 'im7'): ?>
                        <div style="background: #f8d7da; border: 2px solid #dc3545; border-radius: 8px; padding: 15px; margin-top: 15px;">
                            <h4 style="color: #721c24; margin: 0 0 10px 0;">⚠️ Quota Insufficient Warning</h4>
                            <p style="margin: 0; color: #721c24;">
                                One or more items exceed available bond quota. Options:
                            </p>
                            <ul style="margin: 10px 0; color: #721c24;">
                                <li><strong>Entitlement Extension:</strong> Go to "Raw Material Quotas" tab and increase quota</li>
                                <li><strong>Bank Guarantee:</strong> Process with bank guarantee instead</li>
                                <li><strong>Reject:</strong> Return to Purchase Dept to adjust quantities</li>
                            </ul>
                        </div>
                        <?php endif; ?>

                        <!-- Approval Box -->
                        <div class="approval-box">
                            <h4>🔐 Bond Processing & Approval</h4>
                            <form method="POST" action="">
                                <input type="hidden" name="po_id" value="<?php echo $selectedPoId; ?>">
                                
                                <!-- Import Type Selection -->
                                <div style="background: #fff; border: 2px solid #3498db; border-radius: 8px; padding: 15px; margin-bottom: 15px;">
                                    <h4 style="margin: 0 0 15px 0; color: #2c3e50;">1️⃣ Select Import Type *</h4>
                                    
                                    <div style="display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px;">
                                        <label class="import-type-card <?php echo ($selectedPO['import_type'] ?? '') == 'im4' ? 'selected' : ''; ?>" style="padding: 15px; border: 2px solid #ddd; border-radius: 8px; cursor: pointer; text-align: center; background: white;">
                                            <input type="radio" name="import_type" value="im4" <?php echo ($selectedPO['import_type'] ?? '') == 'im4' ? 'checked' : ''; ?> onchange="selectImportType('im4')" required style="display: none;">
                                            <div style="font-size: 24px;">🔵</div>
                                            <strong>IM4</strong>
                                            <small style="display: block; color: #7f8c8d;">Duty Paid (Full)</small>
                                        </label>
                                        
                                        <label class="import-type-card <?php echo ($selectedPO['import_type'] ?? '') == 'im7' ? 'selected' : ''; ?>" style="padding: 15px; border: 2px solid #ddd; border-radius: 8px; cursor: pointer; text-align: center; background: white;">
                                            <input type="radio" name="import_type" value="im7" <?php echo ($selectedPO['import_type'] ?? '') == 'im7' ? 'checked' : ''; ?> onchange="selectImportType('im7')" style="display: none;">
                                            <div style="font-size: 24px;">🟣</div>
                                            <strong>IM7</strong>
                                            <small style="display: block; color: #7f8c8d;">Bonded (Duty Free)</small>
                                        </label>
                                        
                                        <label class="import-type-card <?php echo ($selectedPO['import_type'] ?? '') == 'btma' ? 'selected' : ''; ?>" style="padding: 15px; border: 2px solid #ddd; border-radius: 8px; cursor: pointer; text-align: center; background: white;">
                                            <input type="radio" name="import_type" value="btma" <?php echo ($selectedPO['import_type'] ?? '') == 'btma' ? 'checked' : ''; ?> onchange="selectImportType('btma')" style="display: none;">
                                            <div style="font-size: 24px;">🟠</div>
                                            <strong>BTMA</strong>
                                            <small style="display: block; color: #7f8c8d;">Reduced Duty</small>
                                        </label>
                                        
                                        <label class="import-type-card <?php echo ($selectedPO['import_type'] ?? '') == 'local' ? 'selected' : ''; ?>" style="padding: 15px; border: 2px solid #ddd; border-radius: 8px; cursor: pointer; text-align: center; background: white;">
                                            <input type="radio" name="import_type" value="local" <?php echo ($selectedPO['import_type'] ?? '') == 'local' ? 'checked' : ''; ?> onchange="selectImportType('local')" style="display: none;">
                                            <div style="font-size: 24px;">🟢</div>
                                            <strong>Local</strong>
                                            <small style="display: block; color: #7f8c8d;">Domestic Purchase</small>
                                        </label>
                                    </div>
                                </div>
                                
                                <!-- IM7 Sub-options - Shows only when IM7 selected -->
                                <div id="im7OptionsBox" style="background: #f3e8fd; border: 2px solid #9b59b6; border-radius: 8px; padding: 15px; margin-bottom: 15px; display: <?php echo ($selectedPO['import_type'] ?? '') == 'im7' ? 'block' : 'none'; ?>;">
                                    <h4 style="margin: 0 0 15px 0; color: #9b59b6;">2️⃣ IM7 Bond Option (Required for IM7)</h4>
                                    
                                    <div style="display: flex; flex-direction: column; gap: 10px;">
                                        <label style="display: flex; align-items: center; gap: 10px; padding: 12px; background: white; border: 2px solid #ddd; border-radius: 8px; cursor: pointer;">
                                            <input type="radio" name="im7_option" value="bank_guarantee" <?php echo ($selectedPO['im7_option'] ?? '') == 'bank_guarantee' ? 'checked' : ''; ?>>
                                            <div>
                                                <strong>🏦 Bank Guarantee</strong>
                                                <small style="display: block; color: #7f8c8d;">Full duty kept with bank. Refundable if quota fully used.</small>
                                            </div>
                                        </label>
                                        
                                        <label style="display: flex; align-items: center; gap: 10px; padding: 12px; background: white; border: 2px solid #ddd; border-radius: 8px; cursor: pointer;">
                                            <input type="radio" name="im7_option" value="entitlement_extension" <?php echo ($selectedPO['im7_option'] ?? '') == 'entitlement_extension' ? 'checked' : ''; ?>>
                                            <div>
                                                <strong>📈 Entitlement Extension</strong>
                                                <small style="display: block; color: #7f8c8d;">Increase quota based on average monthly usage.</small>
                                            </div>
                                        </label>
                                        
                                        <label style="display: flex; align-items: center; gap: 10px; padding: 12px; background: white; border: 2px solid #ddd; border-radius: 8px; cursor: pointer;">
                                            <input type="radio" name="im7_option" value="unconditional_disposal" <?php echo ($selectedPO['im7_option'] ?? '') == 'unconditional_disposal' ? 'checked' : ''; ?>>
                                            <div>
                                                <strong>✅ Advance Entitlement </strong>
                                                <small style="display: block; color: #7f8c8d;">Advance Entitlement</small>
                                            </div>
                                        </label>
                                    </div>
                                    
                                    <p style="margin: 15px 0 0 0; color: #9b59b6; font-size: 12px;">
                                        ⚠️ IM7 will deduct from raw material quota upon approval.
                                    </p>
                                </div>
                                
                                <!-- Approval Details -->
                                <div style="background: #f8f9fa; border-radius: 8px; padding: 15px; margin-bottom: 15px;">
                                    <h4 style="margin: 0 0 15px 0; color: #2c3e50;">3️⃣ Approval Details</h4>
                                    
                                    <div class="form-group">
                                        <label>Bond Approval Date</label>
                                        <input type="date" name="bond_approval_date" value="<?php echo date('Y-m-d'); ?>">
                                    </div>
                                    
                                    <div class="form-group">
                                        <label>Remarks / Notes</label>
                                        <textarea name="bond_remarks" rows="3" placeholder="Add any remarks or conditions..."><?php echo htmlspecialchars($selectedPO['bond_remarks'] ?? ''); ?></textarea>
                                    </div>
                                </div>
                                
                                <div class="approval-buttons">
                                    <button type="submit" name="approve_bond" class="btn btn-success" onclick="document.querySelector('[name=bond_status]').value='approved'">
                                        ✅ Approve Bond
                                    </button>
                                    <button type="submit" name="approve_bond" class="btn btn-danger" onclick="document.querySelector('[name=bond_status]').value='rejected'">
                                        ❌ Reject
                                    </button>
                                    <input type="hidden" name="bond_status" value="approved">
                                </div>
                            </form>
                        </div>
                    </div>
                    <?php else: ?>
                    <div style="text-align: center; padding: 50px; color: #7f8c8d;">
                        <h3>👈 Select a PO from the list</h3>
                        <p>Click on any pending PO to view details and process bond approval</p>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Tab 2: Raw Material Quotas -->
        <div id="tab-quotas" class="tab-content">
            <div class="form-section">
                <h3>📊 Raw Material Quotas (Bond Items)</h3>
                <p style="color: #7f8c8d; margin-bottom: 15px;">Manage and update raw material quotas for IM7 bonded imports</p>
                
                <?php if (!empty($rawMaterials)): ?>
                <table class="quota-table">
                    <thead>
                        <tr>
                            <th>Material Description</th>
                            <th>HS Code</th>
                            <th>Unit</th>
                            <th>Initial Quota</th>
                            <th>Remaining Balance</th>
                            <th>Usage %</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rawMaterials as $rm): 
                            $initial = floatval($rm['initial_quantity'] ?? $rm['remaining_balance']);
                            $remaining = floatval($rm['remaining_balance']);
                            $usagePercent = $initial > 0 ? (($initial - $remaining) / $initial) * 100 : 0;
                            $isLow = $usagePercent > 80;
                        ?>
                        <tr class="<?php echo $isLow ? 'quota-low' : ''; ?>">
                            <td><strong><?php echo htmlspecialchars($rm['description']); ?></strong></td>
                            <td><?php echo htmlspecialchars($rm['hs_code'] ?? 'N/A'); ?></td>
                            <td><?php echo htmlspecialchars($rm['unit_name'] ?? 'KG'); ?></td>
                            <td style="text-align: right;"><?php echo number_format($initial, 2); ?></td>
                            <td style="text-align: right; font-weight: 600;"><?php echo number_format($remaining, 2); ?></td>
                            <td style="text-align: right;">
                                <span style="color: <?php echo $isLow ? '#dc3545' : '#27ae60'; ?>; font-weight: 600;">
                                    <?php echo number_format($usagePercent, 1); ?>%
                                </span>
                            </td>
                            <td>
                                <button type="button" class="edit-quota-btn" 
                                        onclick="openQuotaModal(<?php echo $rm['id']; ?>, '<?php echo htmlspecialchars($rm['description']); ?>', <?php echo $remaining; ?>)">
                                    ✏️ Update
                                </button>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php else: ?>
                <p style="color: #7f8c8d; font-style: italic;">No raw materials found. Please add raw materials first.</p>
                <?php endif; ?>
            </div>
        </div>

        <!-- Tab 3: Approval History -->
        <div id="tab-history" class="tab-content">
            <div class="form-section">
                <h3>📜 Bond Approval History</h3>
                <?php
                $historyResult = $conn = getDBConnection();
                $historyQuery = $conn->query("
                    SELECT po.*, r.req_no 
                    FROM purchase_orders po
                    LEFT JOIN requisitions r ON po.requisition_id = r.id
                    WHERE po.bond_status IS NOT NULL
                    ORDER BY po.bond_approval_date DESC
                    LIMIT 50
                ");
                ?>
                
                <?php if ($historyQuery && $historyQuery->num_rows > 0): ?>
                <table class="items-table">
                    <thead>
                        <tr>
                            <th>PO Number</th>
                            <th>Req No</th>
                            <th>Import Type</th>
                            <th>Status</th>
                            <th>Approval Date</th>
                            <th>Remarks</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php while ($h = $historyQuery->fetch_assoc()): ?>
                        <tr>
                            <td><strong><?php echo htmlspecialchars($h['po_no']); ?></strong></td>
                            <td><?php echo htmlspecialchars($h['req_no']); ?></td>
                            <td><span class="badge badge-<?php echo $h['import_type'] ?? 'im4'; ?>"><?php echo strtoupper($h['import_type'] ?? 'N/A'); ?></span></td>
                            <td>
                                <?php if ($h['bond_status'] == 'approved'): ?>
                                <span style="color: #27ae60; font-weight: 600;">✅ Approved</span>
                                <?php else: ?>
                                <span style="color: #dc3545; font-weight: 600;">❌ Rejected</span>
                                <?php endif; ?>
                            </td>
                            <td><?php echo $h['bond_approval_date'] ? date('d-m-Y', strtotime($h['bond_approval_date'])) : 'N/A'; ?></td>
                            <td><?php echo htmlspecialchars($h['bond_remarks'] ?? '-'); ?></td>
                        </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
                <?php else: ?>
                <p style="color: #7f8c8d; font-style: italic;">No approval history found.</p>
                <?php endif; ?>
                <?php $conn->close(); ?>
            </div>
        </div>
    </div>
</main>

<!-- Quota Update Modal -->
<div class="modal" id="quotaModal">
    <div class="modal-content">
        <span class="modal-close" onclick="closeQuotaModal()">&times;</span>
        <h3>Update Quota</h3>
        <form method="POST" action="">
            <input type="hidden" name="material_id" id="modal_material_id">
            
            <div class="form-group">
                <label>Material</label>
                <input type="text" id="modal_material_name" disabled style="background: #f8f9fa;">
            </div>
            
            <div class="form-group">
                <label>New Quota / Remaining Balance</label>
                <input type="number" name="new_quota" id="modal_new_quota" step="0.01" min="0" required>
            </div>
            
            <div class="form-group">
                <label>Reason for Update</label>
                <textarea name="reason" rows="2" placeholder="Entitlement extension, correction, etc."></textarea>
            </div>
            
            <button type="submit" name="update_quota" class="btn btn-success">💾 Update Quota</button>
        </form>
    </div>
</div>


<script>
function showTab(tabName) {
    document.querySelectorAll('.tab-content').forEach(t => t.classList.remove('active'));
    document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
    
    document.getElementById('tab-' + tabName).classList.add('active');
    event.target.classList.add('active');
}

function selectImportType(type) {
    // Update card styles
    document.querySelectorAll('.import-type-card').forEach(c => {
        c.style.borderColor = '#ddd';
        c.style.background = 'white';
    });
    event.target.closest('.import-type-card').style.borderColor = '#27ae60';
    event.target.closest('.import-type-card').style.background = '#d4edda';
    
    // Show/hide IM7 options
    const im7Box = document.getElementById('im7OptionsBox');
    if (type === 'im7') {
        im7Box.style.display = 'block';
    } else {
        im7Box.style.display = 'none';
        document.querySelectorAll('input[name="im7_option"]').forEach(r => r.checked = false);
    }
}

function openQuotaModal(id, name, current) {
    document.getElementById('modal_material_id').value = id;
    document.getElementById('modal_material_name').value = name;
    document.getElementById('modal_new_quota').value = current;
    document.getElementById('quotaModal').classList.add('show');
}

function closeQuotaModal() {
    document.getElementById('quotaModal').classList.remove('show');
}

// Close modal on outside click
document.getElementById('quotaModal').addEventListener('click', function(e) {
    if (e.target === this) closeQuotaModal();
});

// Initialize import type card styles on page load
document.addEventListener('DOMContentLoaded', function() {
    const selectedType = document.querySelector('input[name="import_type"]:checked');
    if (selectedType) {
        const card = selectedType.closest('.import-type-card');
        if (card) {
            card.style.borderColor = '#27ae60';
            card.style.background = '#d4edda';
        }
    }
});
</script>
<?php include 'includes/footer.php'; ?>
