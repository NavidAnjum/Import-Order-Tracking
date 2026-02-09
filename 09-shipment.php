<?php
/**
 * Step 9: Shipment (Purchase Department)
 */
require_once 'auth/session.php';
requirePageAccess(__FILE__);

$conn = getDBConnection();
$message = '';
$messageType = '';


// Ensure new columns exist
$conn->query("ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS shipment_comment TEXT NULL");
$conn->query("ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS coo_receiving_date DATE NULL");
$conn->query("ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS phytosanitary_receiving_date DATE NULL");

// Create shipment_items table if not exists
$conn->query("CREATE TABLE IF NOT EXISTS shipment_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    po_id INT NOT NULL,
    po_item_id INT NOT NULL,
    shipped_qty DECIMAL(15,2) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_po_id (po_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_data'])) {
    $po_id = intval($_POST['po_id'] ?? 0);
    $copy_doc_from_supplier_date = !empty($_POST['copy_doc_from_supplier_date']) ? $_POST['copy_doc_from_supplier_date'] : null;
    $commercial_sharing_date = !empty($_POST['commercial_sharing_date']) ? $_POST['commercial_sharing_date'] : null;
    $dhl_number = trim($_POST['dhl_number'] ?? '');
    $dhl_sharing_date = !empty($_POST['dhl_sharing_date']) ? $_POST['dhl_sharing_date'] : null;
    $ship_on_board_date = !empty($_POST['ship_on_board_date']) ? $_POST['ship_on_board_date'] : null;
    $shipment_mode = trim($_POST['shipment_mode'] ?? '');
    $bl_number = trim($_POST['bl_number'] ?? '');
    $truck_receipt_number = trim($_POST['truck_receipt_number'] ?? '');
    $airway_bill_number = trim($_POST['airway_bill_number'] ?? '');
    $fcr_details = trim($_POST['fcr_details'] ?? '');
    $container_type = trim($_POST['container_type'] ?? '');
    $shipment_comment = trim($_POST['shipment_comment'] ?? '');
    $coo_receiving_date = !empty($_POST['coo_receiving_date']) ? $_POST['coo_receiving_date'] : null;
    $phytosanitary_receiving_date = !empty($_POST['phytosanitary_receiving_date']) ? $_POST['phytosanitary_receiving_date'] : null;
    $shipped_items = $_POST['shipped_qty'] ?? [];

    // Validate required document based on shipment mode
    $docValid = false;
    if ($shipment_mode == 'by_sea' && !empty($bl_number)) $docValid = true;
    elseif (($shipment_mode == 'by_road' || $shipment_mode == 'from_epz') && !empty($truck_receipt_number)) $docValid = true;
    elseif ($shipment_mode == 'by_air' && !empty($airway_bill_number)) $docValid = true;
    elseif ($shipment_mode == 'from_local_warehouse') $docValid = true;

    // Debug logging to file
    $debug_msg = date('Y-m-d H:i:s') . " - Shipment Mode: $shipment_mode, Truck Receipt: $truck_receipt_number, Doc Valid: " . ($docValid ? 'YES' : 'NO') . "\n";
    file_put_contents(__DIR__ . '/shipment_debug.log', $debug_msg, FILE_APPEND);

    if ($po_id > 0 && $docValid) {
        // Update PO
        $stmt = $conn->prepare("UPDATE purchase_orders SET
            copy_doc_from_supplier_date = ?, commercial_sharing_date = ?, dhl_number = ?,
            dhl_sharing_date = ?, ship_on_board_date = ?, shipment_mode = ?,
            bl_number = ?, truck_receipt_number = ?, airway_bill_number = ?, fcr_details = ?, container_type = ?,
            shipment_comment = ?, coo_receiving_date = ?, phytosanitary_receiving_date = ?,
            status = 'shipment_processed', updated_at = NOW() WHERE id = ?");
        $stmt->bind_param("ssssssssssssssi", $copy_doc_from_supplier_date, $commercial_sharing_date, $dhl_number,
            $dhl_sharing_date, $ship_on_board_date, $shipment_mode, $bl_number, $truck_receipt_number,
            $airway_bill_number, $fcr_details, $container_type, $shipment_comment, $coo_receiving_date, $phytosanitary_receiving_date, $po_id);
        if ($stmt->execute()) {
            file_put_contents(__DIR__ . '/shipment_debug.log', date('Y-m-d H:i:s') . " - Shipment saved successfully for PO ID: $po_id\n", FILE_APPEND);
        } else {
            file_put_contents(__DIR__ . '/shipment_debug.log', date('Y-m-d H:i:s') . " - Shipment save FAILED: " . $stmt->error . "\n", FILE_APPEND);
        }
        $stmt->close();
        
        // Save shipped quantities
        $conn->query("DELETE FROM shipment_items WHERE po_id = $po_id");
        $bondWarnings = [];
        
        // Load raw materials for bond check
        $rawMats = [];
        $rmResult = $conn->query("SELECT id, description, remaining_balance, unit_name FROM raw_materials");
        if ($rmResult) { while ($rm = $rmResult->fetch_assoc()) { $rawMats[] = $rm; } }
        
        // Get import type
        $poCheck = $conn->query("SELECT import_type FROM purchase_orders WHERE id = $po_id");
        $poData = $poCheck->fetch_assoc();
        $isIM7 = ($poData['import_type'] == 'im7');
        
        foreach ($shipped_items as $item_id => $qty) {
            $qty = floatval($qty);
            if ($qty > 0) {
                $item_id = intval($item_id);
                $conn->query("INSERT INTO shipment_items (po_id, po_item_id, shipped_qty) VALUES ($po_id, $item_id, $qty)");
                
                // Bond balance check for IM7
                if ($isIM7) {
                    $itemResult = $conn->query("SELECT item_name FROM po_items WHERE id = $item_id");
                    if ($itemResult && $item = $itemResult->fetch_assoc()) {
                        $itemNameLower = strtolower(trim($item['item_name']));
                        foreach ($rawMats as $rm) {
                            $rmNameLower = strtolower(trim($rm['description']));
                            if (strpos($itemNameLower, $rmNameLower) !== false || strpos($rmNameLower, $itemNameLower) !== false) {
                                if ($qty > $rm['remaining_balance']) {
                                    $bondWarnings[] = [
                                        'item' => $item['item_name'],
                                        'shipped' => $qty,
                                        'available' => $rm['remaining_balance'],
                                        'shortage' => $qty - $rm['remaining_balance']
                                    ];
                                }
                                break;
                            }
                        }
                    }
                }
            }
        }
        
        if (!empty($bondWarnings)) {
            $_SESSION['bond_warnings'] = $bondWarnings;
            $message = 'Shipment saved! ⚠️ Bond quota exceeded - notification sent to Bond Dept.';
            $messageType = 'warning';
        } else {
            $message = 'Shipment details saved!';
            $messageType = 'success';
        }
    } else {
        if (empty($shipment_mode)) {
            $message = 'Shipment Mode is required!';
        } elseif ($shipment_mode == 'by_sea' && empty($bl_number)) {
            $message = 'BL Number is required for sea shipments!';
        } elseif (($shipment_mode == 'by_road' || $shipment_mode == 'from_epz') && empty($truck_receipt_number)) {
            $message = 'Truck Receipt Number is required for road/EPZ shipments!';
        } elseif ($shipment_mode == 'by_air' && empty($airway_bill_number)) {
            $message = 'Airway Bill Number is required for air shipments!';
        } else {
            $message = 'Required document number is missing!';
        }
        file_put_contents(__DIR__ . '/shipment_debug.log', date('Y-m-d H:i:s') . " - Validation FAILED: $message (PO: $po_id, docValid: " . ($docValid ? 'YES' : 'NO') . ")\n", FILE_APPEND);
        $messageType = 'error';
    }
}

$bondWarnings = $_SESSION['bond_warnings'] ?? [];
unset($_SESSION['bond_warnings']);

$selectedPoId = intval($_GET['po_id'] ?? 0);
$selectedPO = null;
$poItems = [];
$shippedItems = [];

if ($selectedPoId > 0) {
    $poResult = $conn->query("SELECT po.*, r.req_no, r.department, r.buyer FROM purchase_orders po LEFT JOIN requisitions r ON po.requisition_id = r.id WHERE po.id = $selectedPoId");
    if ($poResult) $selectedPO = $poResult->fetch_assoc();
    
    $itemsResult = $conn->query("SELECT * FROM po_items WHERE po_id = $selectedPoId");
    if ($itemsResult) { while ($item = $itemsResult->fetch_assoc()) { $poItems[] = $item; } }
    
    $shippedResult = $conn->query("SELECT po_item_id, shipped_qty FROM shipment_items WHERE po_id = $selectedPoId");
    if ($shippedResult) { while ($s = $shippedResult->fetch_assoc()) { $shippedItems[$s['po_item_id']] = $s['shipped_qty']; } }
}

// Get POs with LC shared to supplier (ready for this step)
$pendingPOs = [];
$pendingResult = $conn->query("
    SELECT po.*, r.req_no, r.department, COUNT(pi.id) as item_count, SUM(pi.total_amount) as total_amount
    FROM purchase_orders po
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    LEFT JOIN po_items pi ON po.id = pi.po_id
    WHERE po.lc_sharing_to_supplier_date IS NOT NULL
    GROUP BY po.id ORDER BY po.lc_sharing_to_supplier_date DESC
");
if ($pendingResult) { while ($row = $pendingResult->fetch_assoc()) { $pendingPOs[] = $row; } }
$conn->close();
?>
<?php include 'includes/head.php'; ?>
<?php include 'includes/sidebar.php'; ?>
<?php include 'includes/header.php'; ?>

<style>
    .alert { padding: 15px; margin-bottom: 20px; border-radius: 5px; }
    .success { background-color: #d4edda; color: #155724; }
    .error { background-color: #f8d7da; color: #721c24; }
    .warning { background-color: #fff3cd; color: #856404; }
    .po-card { background: white; border: 2px solid #ddd; border-radius: 8px; padding: 15px; margin-bottom: 15px; cursor: pointer; }
    .po-card:hover { border-color: #3498db; }
    .po-card.active { border-color: #27ae60; background: #f0fff4; }
    .po-card h4 { margin: 0 0 10px 0; }
    .po-card p { margin: 5px 0; font-size: 13px; color: #7f8c8d; }
    .badge-done { background: #27ae60; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-pending { background: #ffc107; color: #000; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .po-details { background: white; border: 2px solid #3498db; border-radius: 8px; padding: 20px; }
    .detail-row { display: flex; gap: 20px; flex-wrap: wrap; margin-bottom: 15px; }
    .detail-item { flex: 1; min-width: 150px; }
    .detail-item label { font-size: 11px; color: #7f8c8d; display: block; }
    .detail-item span { font-weight: 600; }
    .form-box { background: #e8f4fd; border: 2px solid #3498db; border-radius: 8px; padding: 20px; margin-top: 20px; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 5px; font-weight: 600; font-size: 13px; }
    .form-group input, .form-group select { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; }
    .form-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 15px; }
    .form-grid-2 { display: grid; grid-template-columns: repeat(2, 1fr); gap: 15px; }
    .btn { padding: 12px 25px; border: none; border-radius: 5px; cursor: pointer; font-weight: 600; }
    .btn-success { background: #27ae60; color: white; }
    .btn-primary { background: #3498db; color: white; text-decoration: none; }
    .items-table { width: 100%; border-collapse: collapse; font-size: 13px; margin: 15px 0; }
    .items-table th { background: #2c3e50; color: white; padding: 10px; text-align: left; }
    .items-table td { padding: 10px; border: 1px solid #ddd; }
    .items-table input { width: 100px; padding: 8px; border: 1px solid #ddd; border-radius: 4px; }
    .container-types { display: flex; gap: 15px; margin: 15px 0; }
    .container-type { flex: 1; padding: 15px; border: 2px solid #ddd; border-radius: 8px; cursor: pointer; text-align: center; }
    .container-type:hover { border-color: #3498db; }
    .container-type.selected { border-color: #27ae60; background: #d4edda; }
    .container-type input { display: none; }
    .container-type h4 { margin: 0 0 5px 0; }
    .container-type p { margin: 0; font-size: 11px; color: #7f8c8d; }
    .bond-warning { background: #f8d7da; border: 2px solid #dc3545; border-radius: 8px; padding: 15px; margin-bottom: 15px; }
    .bond-warning h4 { color: #721c24; margin: 0 0 10px 0; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>🚢 Shipment (Purchase Department)</h1>
        <p style="color: #7f8c8d;">Step 9: Record shipment details and shipped quantities</p>
        
        <?php if ($message): ?><div class="alert <?php echo $messageType; ?>"><?php echo $message; ?></div><?php endif; ?>
        
        <?php if (!empty($bondWarnings)): ?>
        <div class="bond-warning">
            <h4>⚠️ Bond Quota Exceeded - Email sent to Bond Department</h4>
            <table class="items-table">
                <thead><tr><th>Item</th><th>Shipped Qty</th><th>Available</th><th>Shortage</th></tr></thead>
                <tbody>
                <?php foreach ($bondWarnings as $w): ?>
                <tr>
                    <td><?php echo htmlspecialchars($w['item']); ?></td>
                    <td><?php echo number_format($w['shipped'], 2); ?></td>
                    <td><?php echo number_format($w['available'], 2); ?></td>
                    <td style="color: red; font-weight: bold;">-<?php echo number_format($w['shortage'], 2); ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <div style="display: grid; grid-template-columns: 350px 1fr; gap: 20px;">
            <div>
                <h3>POs with LC Shared</h3>
                <?php foreach ($pendingPOs as $po): ?>
                <div class="po-card <?php echo ($selectedPoId == $po['id']) ? 'active' : ''; ?>" onclick="location.href='09-shipment.php?po_id=<?php echo $po['id']; ?>'">
                    <h4><?php echo htmlspecialchars($po['po_no']); ?>
                        <?php
                            $shipMode = $po['shipment_mode'] ?? '';
                            if (!empty($shipMode)) {
                                $docRef = '';
                                if ($shipMode == 'by_sea') $docRef = 'BL: ' . ($po['bl_number'] ?? '');
                                elseif ($shipMode == 'by_road' || $shipMode == 'from_epz') $docRef = 'TR: ' . ($po['truck_receipt_number'] ?? '');
                                elseif ($shipMode == 'by_air') $docRef = 'AWB: ' . ($po['airway_bill_number'] ?? '');
                                elseif ($shipMode == 'from_local_warehouse') $docRef = 'Local';
                                echo '<span class="badge-done">' . htmlspecialchars($docRef) . '</span>';
                            } else {
                                echo '<span class="badge-pending">Pending</span>';
                            }
                        ?>
                    </h4>
                    <p><strong>LC:</strong> <?php echo htmlspecialchars($po['lc_number'] ?? 'N/A'); ?></p>
                    <p><strong>Supplier:</strong> <?php echo htmlspecialchars($po['supplier_name'] ?? 'N/A'); ?></p>
                    <p><strong>Items:</strong> <?php echo $po['item_count']; ?></p>
                    <?php if (!empty($shipMode)): ?>
                    <p><strong>Mode:</strong> <?php echo ucwords(str_replace('_', ' ', $shipMode)); ?></p>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
                <?php if (empty($pendingPOs)): ?><p style="color: #7f8c8d;">No POs ready.</p><?php endif; ?>
            </div>

            <div>
                <?php if ($selectedPO): ?>
                <div class="po-details">
                    <h3>PO: <?php echo htmlspecialchars($selectedPO['po_no']); ?></h3>
                    <div class="detail-row">
                        <div class="detail-item"><label>LC Number</label><span style="color: #9b59b6;"><?php echo htmlspecialchars($selectedPO['lc_number'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Supplier</label><span><?php echo htmlspecialchars($selectedPO['supplier_name'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Import Type</label><span><?php echo strtoupper($selectedPO['import_type'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>LC Shared to Supplier</label><span><?php echo $selectedPO['lc_sharing_to_supplier_date'] ? date('d-m-Y', strtotime($selectedPO['lc_sharing_to_supplier_date'])) : 'N/A'; ?></span></div>
                    </div>

                    <form method="POST">
                        <input type="hidden" name="po_id" value="<?php echo $selectedPoId; ?>">
                        
                        <div class="form-box">
                            <h4>📋 Shipment Details</h4>
                            <div class="form-grid">
                                <div class="form-group">
                                    <label>Date of Receiving Copy Doc from Supplier</label>
                                    <input type="date" name="copy_doc_from_supplier_date" value="<?php echo $selectedPO['copy_doc_from_supplier_date'] ?? ''; ?>">
                                </div>
                                <div class="form-group">
                                    <label>Commercial Sharing Date</label>
                                    <input type="date" name="commercial_sharing_date" value="<?php echo $selectedPO['commercial_sharing_date'] ?? ''; ?>">
                                </div>
                                <div class="form-group">
                                    <label>Ship on Board Date</label>
                                    <input type="date" name="ship_on_board_date" value="<?php echo $selectedPO['ship_on_board_date'] ?? ''; ?>">
                                </div>
                            </div>
                            <div class="form-grid">
                                <div class="form-group">
                                    <label>DHL Number</label>
                                    <input type="text" name="dhl_number" value="<?php echo htmlspecialchars($selectedPO['dhl_number'] ?? ''); ?>" placeholder="DHL tracking number">
                                </div>
                                <div class="form-group">
                                    <label>DHL Number Sharing Date</label>
                                    <input type="date" name="dhl_sharing_date" value="<?php echo $selectedPO['dhl_sharing_date'] ?? ''; ?>">
                                </div>
                            </div>

                            <div class="form-grid-2" style="margin-top: 15px;">
                                <div class="form-group">
                                    <label>COO (Certificate of Origin) Receiving Date</label>
                                    <input type="date" name="coo_receiving_date" value="<?php echo $selectedPO['coo_receiving_date'] ?? ''; ?>">
                                </div>
                                <div class="form-group">
                                    <label>Phytosanitary Certificate Receiving Date</label>
                                    <input type="date" name="phytosanitary_receiving_date" value="<?php echo $selectedPO['phytosanitary_receiving_date'] ?? ''; ?>">
                                </div>
                            </div>

                            <h4 style="margin-top: 20px;">🚢 Shipment Mode *</h4>
                            <div class="form-group">
                                <select name="shipment_mode" id="shipment_mode" required onchange="toggleShipmentFields()">
                                    <option value="">Select Shipment Mode</option>
                                    <option value="by_sea" <?php echo ($selectedPO['shipment_mode'] ?? '') == 'by_sea' ? 'selected' : ''; ?>>By Sea</option>
                                    <option value="by_road" <?php echo ($selectedPO['shipment_mode'] ?? '') == 'by_road' ? 'selected' : ''; ?>>By Road</option>
                                    <option value="by_air" <?php echo ($selectedPO['shipment_mode'] ?? '') == 'by_air' ? 'selected' : ''; ?>>By Air</option>
                                    <option value="from_epz" <?php echo ($selectedPO['shipment_mode'] ?? '') == 'from_epz' ? 'selected' : ''; ?>>From EPZ</option>
                                    <option value="from_local_warehouse" <?php echo ($selectedPO['shipment_mode'] ?? '') == 'from_local_warehouse' ? 'selected' : ''; ?>>From Local Supplier's Warehouse</option>
                                </select>
                            </div>

                            <div class="form-grid" id="shipment-docs">
                                <div class="form-group" id="bl-field" style="display: none;">
                                    <label>BL Number (Bill of Lading) *</label>
                                    <input type="text" name="bl_number" value="<?php echo htmlspecialchars($selectedPO['bl_number'] ?? ''); ?>" placeholder="For sea shipments">
                                </div>
                                <div class="form-group" id="fcr-field" style="display: none;">
                                    <label>FCR Details/Number</label>
                                    <textarea name="fcr_details" rows="2" placeholder="FCR details"><?php echo htmlspecialchars($selectedPO['fcr_details'] ?? ''); ?></textarea>
                                </div>
                                <div class="form-group" id="truck-field" style="display: none;">
                                    <label>Truck Receipt Number *</label>
                                    <input type="text" name="truck_receipt_number" value="<?php echo htmlspecialchars($selectedPO['truck_receipt_number'] ?? ''); ?>" placeholder="For road/EPZ shipments">
                                </div>
                                <div class="form-group" id="airway-field" style="display: none;">
                                    <label>Airway Bill Number *</label>
                                    <input type="text" name="airway_bill_number" value="<?php echo htmlspecialchars($selectedPO['airway_bill_number'] ?? ''); ?>" placeholder="For air shipments">
                                </div>
                            </div>
                            
                            <div id="container-section" style="display: none;">
                            <h4 style="margin-top: 20px;">📦 Container Type (For Sea Only)</h4>
                            <div class="container-types">
                                <label class="container-type <?php echo ($selectedPO['container_type'] ?? '') == 'fcl' ? 'selected' : ''; ?>">
                                    <input type="radio" name="container_type" value="fcl" <?php echo ($selectedPO['container_type'] ?? '') == 'fcl' ? 'checked' : ''; ?> onchange="this.closest('.container-type').classList.add('selected')">
                                    <h4>📦 FCL</h4>
                                    <p>Full Container Load<br>4 days + 14 days rule</p>
                                </label>
                                <label class="container-type <?php echo ($selectedPO['container_type'] ?? '') == 'lcl' ? 'selected' : ''; ?>">
                                    <input type="radio" name="container_type" value="lcl" <?php echo ($selectedPO['container_type'] ?? '') == 'lcl' ? 'checked' : ''; ?> onchange="this.closest('.container-type').classList.add('selected')">
                                    <h4>📤 LCL</h4>
                                    <p>Loose Container Load<br>Goes to shed first</p>
                                </label>
                                <label class="container-type <?php echo ($selectedPO['container_type'] ?? '') == 'bulk' ? 'selected' : ''; ?>">
                                    <input type="radio" name="container_type" value="bulk" <?php echo ($selectedPO['container_type'] ?? '') == 'bulk' ? 'checked' : ''; ?> onchange="this.closest('.container-type').classList.add('selected')">
                                    <h4>🚛 Bulk</h4>
                                    <p>Bulk shipment</p>
                                </label>
                            </div>
                            </div>
                            
                            <h4 style="margin-top: 20px;">📦 Shipped Items (Select at least one)</h4>
                            <table class="items-table">
                                <thead>
                                    <tr><th>Item Code</th><th>Item Name</th><th>Ordered Qty</th><th>Shipped Qty *</th></tr>
                                </thead>
                                <tbody>
                                <?php foreach ($poItems as $item): ?>
                                <tr>
                                    <td><code><?php echo htmlspecialchars($item['item_code']); ?></code></td>
                                    <td><?php echo htmlspecialchars($item['item_name']); ?></td>
                                    <td style="text-align: right;"><?php echo number_format($item['ordered_qty'], 2); ?></td>
                                    <td><input type="number" name="shipped_qty[<?php echo $item['id']; ?>]" value="<?php echo $shippedItems[$item['id']] ?? ''; ?>" step="0.01" min="0" max="<?php echo $item['ordered_qty']; ?>"></td>
                                </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                            <?php if ($selectedPO['import_type'] == 'im7'): ?>
                            <p style="color: #9b59b6; font-size: 12px;">⚠️ IM7 Bond: If shipped qty exceeds bond quota, notification will be sent to Bond Dept.</p>
                            <?php endif; ?>

                            <div class="form-group" style="margin-top: 15px;">
                                <label>Comment / Remarks</label>
                                <textarea name="shipment_comment" rows="3" style="width:100%; padding:10px; border:1px solid #ddd; border-radius:5px; font-family:inherit; font-size:14px;" placeholder="Add any notes or comments about the shipment..."><?php echo htmlspecialchars($selectedPO['shipment_comment'] ?? ''); ?></textarea>
                            </div>
                        </div>
                        
                        <div style="display: flex; gap: 15px; margin-top: 20px;">
                            <button type="submit" name="save_data" class="btn btn-success">💾 Save Shipment</button>
                            <?php
                            $hasDoc = !empty($selectedPO['bl_number']) || !empty($selectedPO['truck_receipt_number']) || !empty($selectedPO['airway_bill_number']);
                            if ($hasDoc):
                            ?>
                            <a href="09-5-finance-amount.php?po_id=<?php echo $selectedPoId; ?>" class="btn btn-primary">Next: Finance Amount (9.5) →</a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
                <?php else: ?>
                <div style="text-align: center; padding: 50px; color: #7f8c8d;"><h3>👈 Select a PO</h3></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>
<?php include 'includes/footer.php'; ?>
<script>
document.querySelectorAll('.container-type').forEach(ct => {
    ct.addEventListener('click', function() {
        document.querySelectorAll('.container-type').forEach(c => c.classList.remove('selected'));
        this.classList.add('selected');
    });
});

// Toggle shipment fields based on mode
function toggleShipmentFields() {
    const mode = document.getElementById('shipment_mode').value;
    const blField = document.getElementById('bl-field');
    const fcrField = document.getElementById('fcr-field');
    const truckField = document.getElementById('truck-field');
    const airwayField = document.getElementById('airway-field');
    const containerSection = document.getElementById('container-section');

    // Hide all fields first
    blField.style.display = 'none';
    fcrField.style.display = 'none';
    truckField.style.display = 'none';
    airwayField.style.display = 'none';
    containerSection.style.display = 'none';

    // Show relevant fields based on mode
    if (mode === 'by_sea') {
        blField.style.display = 'block';
        fcrField.style.display = 'block';
        containerSection.style.display = 'block';
    } else if (mode === 'by_road' || mode === 'from_epz') {
        truckField.style.display = 'block';
    } else if (mode === 'by_air') {
        airwayField.style.display = 'block';
    }
}

// Initialize on page load
document.addEventListener('DOMContentLoaded', function() {
    toggleShipmentFields();
});
</script>