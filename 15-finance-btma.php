<?php
/**
 * Step 15: Finance Department - Fund Availability
 */
require_once 'auth/session.php';
requirePageAccess(__FILE__);

$conn = getDBConnection();
$message = '';
$messageType = '';

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_data'])) {
    $po_id = intval($_POST['po_id'] ?? 0);
    $action = trim($_POST['action'] ?? 'submit');
    $shipment_id = intval($_POST['shipment_id'] ?? 0);
    $btma_money_status = isset($_POST['funds_available']) ? 'available' : 'pending';
    $btma_finance_date = date('Y-m-d'); // Auto system date
    $btma_finance_remarks = trim($_POST['btma_finance_remarks'] ?? '');
    $btma_amount = floatval($_POST['btma_amount'] ?? 0);

    if ($po_id > 0) {
        $stmt = $conn->prepare("UPDATE purchase_orders SET
            btma_money_status = ?, btma_finance_date = ?, btma_finance_remarks = ?,
            btma_amount = ?, updated_at = NOW() WHERE id = ?");
        $stmt->bind_param("sssdi", $btma_money_status, $btma_finance_date, $btma_finance_remarks, $btma_amount, $po_id);
        if ($stmt->execute()) {
            $message = 'Finance details saved!';
            $messageType = 'success';
            if ($action === 'submit') {
                $newStatus = ($btma_money_status == 'available') ? 'btma_approved' : 'btma_pending_funds';
                $conn->query("UPDATE purchase_orders SET status='$newStatus', updated_at=NOW() WHERE id=$po_id");
                // Advance shipment current_step
                if ($shipment_id > 0) {
                    $conn->query("UPDATE shipments SET current_step = 'btma_done' WHERE id = $shipment_id");
                }
                $message = 'Finance details saved! Ready for Truck Loading.';
            }
        }
        $stmt->close();
    }
}

$selectedPoId = intval($_GET['po_id'] ?? 0);
$selectedShipmentId = intval($_GET['shipment_id'] ?? ($_POST['shipment_id'] ?? 0));
$selectedPO = null;
if ($selectedPoId > 0) {
    $poResult = $conn->query("SELECT po.*, r.req_no, r.department, po.btma_amount FROM purchase_orders po LEFT JOIN requisitions r ON po.requisition_id = r.id WHERE po.id = $selectedPoId");
    if ($poResult) $selectedPO = $poResult->fetch_assoc();
}

// Fetch the selected shipment
$selectedShipment = null;
if ($selectedShipmentId > 0) {
    $shipRes = $conn->query("SELECT * FROM shipments WHERE id = $selectedShipmentId AND po_id = $selectedPoId");
    if ($shipRes) $selectedShipment = $shipRes->fetch_assoc();
}

// Get all shipments that have been through bond department (current_step = 'bond_cleared')
$pendingShipments = [];
$pendingResult = $conn->query("
    SELECT s.*, po.po_no, po.supplier_name, po.bl_number, po.lc_number,
           po.import_type, po.bond_type_selection, po.bond_clearance_date, po.bond_clearance_remarks,
           po.btma_money_status, po.btma_finance_date, po.btma_finance_remarks, po.btma_amount,
           po.payment_type, po.lc_type, po.lc_deferred_days,
           r.req_no, r.department
    FROM shipments s
    JOIN purchase_orders po ON s.po_id = po.id
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    WHERE s.current_step = 'bond_cleared'
    AND (po.import_type IS NULL OR po.import_type != 'local')
    ORDER BY s.updated_at DESC
");
if ($pendingResult) { while ($row = $pendingResult->fetch_assoc()) { $pendingShipments[] = $row; } }
$conn->close();
?>
<?php include 'includes/head.php'; ?>
<?php include 'includes/sidebar.php'; ?>
<?php include 'includes/header.php'; ?>

<style>
    .alert { padding: 15px; margin-bottom: 20px; border-radius: 5px; }
    .success { background-color: #d4edda; color: #155724; }
    .po-card { background: white; border: 2px solid #ddd; border-radius: 8px; padding: 15px; margin-bottom: 15px; cursor: pointer; }
    .po-card:hover { border-color: #f39c12; }
    .po-card.active { border-color: #f39c12; background: #fef5e7; }
    .po-card h4 { margin: 0 0 10px 0; }
    .po-card p { margin: 5px 0; font-size: 13px; color: #7f8c8d; }
    .badge-available { background: #27ae60; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-pending { background: #ffc107; color: #000; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-not-available { background: #dc3545; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .po-details { background: white; border: 2px solid #f39c12; border-radius: 8px; padding: 20px; }
    .detail-row { display: flex; gap: 20px; flex-wrap: wrap; margin-bottom: 15px; }
    .detail-item { flex: 1; min-width: 150px; }
    .detail-item label { font-size: 11px; color: #7f8c8d; display: block; }
    .detail-item span { font-weight: 600; }
    .form-box { background: #fef5e7; border: 2px solid #f39c12; border-radius: 8px; padding: 20px; margin-top: 20px; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 5px; font-weight: 600; font-size: 13px; }
    .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; }
    .form-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 15px; }
    .btn { padding: 12px 25px; border: none; border-radius: 5px; cursor: pointer; font-weight: 600; }
    .btn-success { background: #27ae60; color: white; }
    .btn-primary { background: #3498db; color: white; text-decoration: none; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>💰 Finance Department</h1>
        <p style="color: #7f8c8d;">Step 15: Record fund availability before truck loading</p>
        
        <?php if ($message): ?><div class="alert <?php echo $messageType; ?>"><?php echo $message; ?></div><?php endif; ?>

        <div style="display: grid; grid-template-columns: 350px 1fr; gap: 20px;">
            <div>
                <h3>Pending Shipments</h3>
                <?php foreach ($pendingShipments as $ship): ?>
                <div class="po-card <?php echo ($selectedShipmentId == $ship['id']) ? 'active' : ''; ?>" onclick="location.href='15-finance-btma.php?po_id=<?php echo $ship['po_id']; ?>&shipment_id=<?php echo $ship['id']; ?>'">
                    <h4><?php echo htmlspecialchars($ship['po_no']); ?> - Shipment <?php echo intval($ship['shipment_number']); ?>
                        <?php if ($ship['btma_money_status'] == 'available'): ?>
                            <span class="badge-available">✓ Available</span>
                        <?php elseif ($ship['btma_money_status'] == 'pending'): ?>
                            <span class="badge-pending">Pending</span>
                        <?php else: ?>
                            <span class="badge-pending">Pending</span>
                        <?php endif; ?>
                    </h4>
                    <p><strong>BL:</strong> <?php echo htmlspecialchars($ship['bl_number'] ?? 'N/A'); ?></p>
                    <p><strong>Bond Clearance:</strong> <?php echo $ship['bond_clearance_date'] ? date('d-m-Y', strtotime($ship['bond_clearance_date'])) : 'N/A'; ?></p>
                </div>
                <?php endforeach; ?>
                <?php if (empty($pendingShipments)): ?><p style="color: #7f8c8d;">No shipments ready for finance.</p><?php endif; ?>
            </div>

            <div>
                <?php if ($selectedPO && $selectedShipment): ?>
                <div class="po-details">
                    <h3>PO: <?php echo htmlspecialchars($selectedPO['po_no']); ?>
                        <span style="background: #3498db; color: white; padding: 3px 12px; border-radius: 10px; font-size: 13px; margin-left: 10px;">Shipment <?php echo intval($selectedShipment['shipment_number']); ?></span>
                    </h3>

                    <div class="detail-row">
                        <div class="detail-item"><label>BL Number</label><span><?php echo htmlspecialchars($selectedPO['bl_number'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>LC Number</label><span><?php echo htmlspecialchars($selectedPO['lc_number'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Import Type</label><span><?php echo strtoupper($selectedPO['import_type'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Bond Type</label><span style="color: #f39c12;"><?php echo strtoupper(str_replace('_', ' ', $selectedPO['bond_type_selection'] ?? 'N/A')); ?></span></div>
                    </div>
                    <div class="detail-row">
                        <div class="detail-item"><label>Payment Type</label><span style="color: #9b59b6;"><?php echo strtoupper($selectedPO['payment_type'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>LC Type</label><span style="color: #9b59b6;"><?php
                            $lt = $selectedPO['lc_type'] ?? '';
                            echo $lt ? ucfirst($lt) : 'N/A';
                            if ($lt == 'deferred' && !empty($selectedPO['lc_deferred_days'])) echo ' - ' . $selectedPO['lc_deferred_days'] . ' days';
                        ?></span></div>
                        <div class="detail-item"><label>Supplier</label><span><?php echo htmlspecialchars($selectedPO['supplier_name'] ?? 'N/A'); ?></span></div>
                        <?php if (!empty($selectedShipment['invoice_amount']) && floatval($selectedShipment['invoice_amount']) > 0): ?>
                        <div class="detail-item"><label>Invoice Amount</label><span style="color: #27ae60; font-size: 16px; font-weight: 700;"><?php echo formatCurrency($selectedShipment['invoice_amount'], $selectedPO['currency'] ?? 'BDT'); ?></span></div>
                        <?php endif; ?>
                        <?php if (!empty($selectedPO['btma_amount']) && floatval($selectedPO['btma_amount']) > 0): ?>
                        <div class="detail-item"><label>BTMA Amount</label><span style="color: #f39c12; font-size: 16px; font-weight: 700;"><?php echo formatCurrency($selectedPO['btma_amount'], $selectedPO['currency'] ?? 'BDT'); ?></span></div>
                        <?php endif; ?>
                    </div>

                    <form method="POST">
                        <input type="hidden" name="po_id" value="<?php echo $selectedPoId; ?>">
                        <input type="hidden" name="shipment_id" value="<?php echo $selectedShipmentId; ?>">
                        
                        <div class="form-box">
                            <h4>💵 Finance Clearing Details</h4>
                            <div class="form-grid" style="margin-bottom:15px;">
                                <div class="form-group">
                                    <label>Amount</label>
                                    <input type="number" name="btma_amount" step="0.01" min="0" placeholder="0.00"
                                           value="<?php echo htmlspecialchars($selectedPO['btma_amount'] ?? ''); ?>">
                                </div>
                            </div>
                            <div class="form-group" style="margin-bottom:15px;">
                                <label style="font-weight:600; font-size:15px; display:block; margin-bottom:8px;">Funds available?</label>
                                <label style="display:flex; align-items:center; gap:8px; cursor:pointer; font-size:14px;">
                                    <input type="checkbox" name="funds_available" value="1"
                                           <?php echo (($selectedPO['btma_money_status'] ?? '') === 'available') ? 'checked' : ''; ?>
                                           style="width:18px; height:18px; cursor:pointer;">
                                    Yes
                                </label>
                            </div>
                            <?php if (!empty($selectedPO['btma_finance_date'])): ?>
                            <div class="form-group" style="margin-bottom:15px;">
                                <label>Finance Date</label>
                                <input type="text" value="<?php echo date('d-m-Y', strtotime($selectedPO['btma_finance_date'])); ?>" disabled style="background:#e9ecef; width:200px;">
                            </div>
                            <?php endif; ?>
                            <div class="form-group">
                                <label>Remarks / Notes</label>
                                <textarea name="btma_finance_remarks" rows="3" placeholder="Any remarks or notes..."><?php echo htmlspecialchars($selectedPO['btma_finance_remarks'] ?? ''); ?></textarea>
                            </div>
                        </div>
                        
                        <div style="display: flex; gap: 15px; margin-top: 20px;">
                            <input type="hidden" name="save_data" value="1">
                            <button type="submit" name="action" value="save" class="btn" style="background:#6c757d;color:white;">💾 Save</button>
                            <button type="submit" name="action" value="submit" class="btn btn-success">✅ Submit →</button>
                            <?php if ($selectedPO['btma_money_status'] == 'available'): ?>
                            <a href="13-logistics-truck-loading.php?po_id=<?php echo $selectedPoId; ?>&shipment_id=<?php echo $selectedShipmentId; ?>" class="btn btn-primary">Next: Truck Loading →</a>
                            <?php endif; ?>
                        </div>
                        
                        <div style="background: #f8f9fa; border-radius: 8px; padding: 15px; margin-top: 15px;">
                            <p style="margin: 0; font-size: 13px; color: #7f8c8d;">
                                <strong>Next:</strong> After confirming money availability, proceed to <strong>Truck Loading</strong> → Store Receiving.
                            </p>
                        </div>
                    </form>
                </div>
                <?php else: ?>
                <div style="text-align: center; padding: 50px; color: #7f8c8d;"><h3>👈 Select a Shipment</h3></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>
<?php include 'includes/footer.php'; ?>
