<?php
/**
 * Step 13: Logistics Department - Truck Loading
 * This step is reached when container is loaded within 4 days (NO charges)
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
    $truck_load_date = !empty($_POST['truck_load_date']) ? $_POST['truck_load_date'] : null;
    $transport_agency = trim($_POST['transport_agency'] ?? '');
    $assessment_date = !empty($_POST['assessment_date']) ? $_POST['assessment_date'] : null;
    $truck_loading_comment = trim($_POST['truck_loading_comment'] ?? '');
    $delivery_date = !empty($_POST['delivery_date']) ? $_POST['delivery_date'] : null;
    $no_of_trucks = !empty($_POST['no_of_trucks']) ? intval($_POST['no_of_trucks']) : null;

    if ($po_id > 0) {
        $stmt = $conn->prepare("UPDATE purchase_orders SET
            truck_load_date = ?, transport_agency = ?, assessment_date = ?,
            delivery_date = ?, no_of_trucks = ?, truck_loading_comment = ?,
            updated_at = NOW() WHERE id = ?");
        $stmt->bind_param("ssssisi", $truck_load_date, $transport_agency, $assessment_date, $delivery_date, $no_of_trucks, $truck_loading_comment, $po_id);
        if ($stmt->execute()) {
            $message = 'Truck loading saved!';
            $messageType = 'success';
            if ($action === 'submit') {
                $conn->query("UPDATE purchase_orders SET status='truck_loaded', updated_at=NOW() WHERE id=$po_id");
                if ($shipment_id > 0) {
                    $conn->query("UPDATE shipments SET current_step = 'truck_loaded' WHERE id = $shipment_id");
                }
                $message = 'Truck loading saved! Ready for Store Receiving.';
            }
        }
        $stmt->close();
    }
}

$selectedPoId = intval($_GET['po_id'] ?? 0);
$selectedShipmentId = intval($_GET['shipment_id'] ?? ($_POST['shipment_id'] ?? 0));
$selectedPO = null;
if ($selectedPoId > 0) {
    $poResult = $conn->query("SELECT po.*, r.req_no, r.department FROM purchase_orders po LEFT JOIN requisitions r ON po.requisition_id = r.id WHERE po.id = $selectedPoId");
    if ($poResult) $selectedPO = $poResult->fetch_assoc();
}

// Fetch selected shipment
$selectedShipment = null;
if ($selectedShipmentId > 0) {
    $shipRes = $conn->query("SELECT * FROM shipments WHERE id = $selectedShipmentId AND po_id = $selectedPoId");
    if ($shipRes) $selectedShipment = $shipRes->fetch_assoc();
}

// Get shipments ready for truck loading: current_step = 'btma_done'
$pendingShipments = [];
$pendingResult = $conn->query("
    SELECT s.*, po.po_no, po.supplier_name, po.container_type, po.bl_number,
           po.container_landing_date, po.cnf_agent_name, po.truck_load_date,
           po.transport_agency, po.assessment_date, po.delivery_date, po.no_of_trucks,
           po.truck_loading_comment, po.bond_type_selection, po.btma_money_status,
           po.endorsed_copy_sharing_date, po.payment_type, po.lc_type, po.lc_deferred_days,
           po.truck_receipt_number, po.airway_bill_number, po.lc_number,
           r.req_no, r.department,
           DATEDIFF(CURDATE(), po.container_landing_date) as days_elapsed
    FROM shipments s
    JOIN purchase_orders po ON s.po_id = po.id
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    WHERE s.current_step = 'btma_done'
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
    .po-card:hover { border-color: #3498db; }
    .po-card.active { border-color: #27ae60; background: #f0fff4; }
    .po-card h4 { margin: 0 0 10px 0; }
    .po-card p { margin: 5px 0; font-size: 13px; color: #7f8c8d; }
    .badge-done { background: #27ae60; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-pending { background: #ffc107; color: #000; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-ok { background: #27ae60; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .po-details { background: white; border: 2px solid #27ae60; border-radius: 8px; padding: 20px; }
    .detail-row { display: flex; gap: 20px; flex-wrap: wrap; margin-bottom: 15px; }
    .detail-item { flex: 1; min-width: 150px; }
    .detail-item label { font-size: 11px; color: #7f8c8d; display: block; }
    .detail-item span { font-weight: 600; }
    .form-box { background: #d4edda; border: 2px solid #27ae60; border-radius: 8px; padding: 20px; margin-top: 20px; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 5px; font-weight: 600; font-size: 13px; }
    .form-group input { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; }
    .form-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 15px; }
    .btn { padding: 12px 25px; border: none; border-radius: 5px; cursor: pointer; font-weight: 600; }
    .btn-success { background: #27ae60; color: white; }
    .btn-primary { background: #3498db; color: white; text-decoration: none; }
    .status-ok { background: #d4edda; border: 2px solid #27ae60; border-radius: 8px; padding: 15px; margin-bottom: 15px; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>🚛 Truck Loading</h1>
        <p style="color: #7f8c8d;">Step 13: Load products onto truck (within 4 days - no charges)</p>
        
        <?php if ($message): ?><div class="alert <?php echo $messageType; ?>"><?php echo $message; ?></div><?php endif; ?>

        <div style="display: grid; grid-template-columns: 350px 1fr; gap: 20px;">
            <div>
                <h3>Pending Shipments</h3>
                <?php foreach ($pendingShipments as $ship):
                    $isNonSea = in_array($ship['shipment_mode'] ?? '', ['by_road', 'by_air', 'from_epz', 'from_local_warehouse']);
                    $isCleared = !empty($ship['bond_type_selection']) &&
                                 (($ship['btma_money_status'] == 'available') || ($ship['bond_type_selection'] == 'bond_proapto'));
                ?>
                <div class="po-card <?php echo ($selectedShipmentId == $ship['id']) ? 'active' : ''; ?>" onclick="location.href='13-logistics-truck-loading.php?po_id=<?php echo $ship['po_id']; ?>&shipment_id=<?php echo $ship['id']; ?>'">
                    <h4><?php echo htmlspecialchars($ship['po_no']); ?> - Shipment <?php echo $ship['shipment_number']; ?>
                        <?php if ($ship['truck_load_date']): ?>
                            <span class="badge-done">✓ Loaded</span>
                        <?php elseif ($isCleared): ?>
                            <span style="background: #9b59b6; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px;">Bond Cleared</span>
                        <?php elseif ($isNonSea): ?>
                            <span class="badge-pending">Non-Sea</span>
                        <?php else: ?>
                            <span class="badge-ok">≤4 days</span>
                        <?php endif; ?>
                    </h4>
                    <?php if ($isNonSea): ?>
                    <p><strong>Mode:</strong> <?php echo strtoupper(str_replace('_', ' ', $ship['shipment_mode'])); ?></p>
                    <p><strong>Endorsed Shared:</strong> <?php echo $ship['endorsed_copy_sharing_date'] ? date('d-m-Y', strtotime($ship['endorsed_copy_sharing_date'])) : 'N/A'; ?></p>
                    <?php else: ?>
                    <p><strong>Container:</strong> <?php echo strtoupper($ship['container_type'] ?? 'N/A'); ?></p>
                    <p><strong>Landed:</strong> <?php echo $ship['container_landing_date'] ? date('d-m-Y', strtotime($ship['container_landing_date'])) : 'N/A'; ?></p>
                    <p><strong>Days:</strong> <?php echo $ship['days_elapsed'] ?? 0; ?> days</p>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
                <?php if (empty($pendingShipments)): ?><p style="color: #7f8c8d;">No shipments ready.</p><?php endif; ?>
            </div>

            <div>
                <?php if ($selectedPO && $selectedShipment):
                    $isNonSea = in_array($selectedShipment['shipment_mode'] ?? '', ['by_road', 'by_air', 'from_epz', 'from_local_warehouse']);
                    $landingDate = $selectedPO['container_landing_date'];
                    $daysElapsed = $landingDate ? floor((time() - strtotime($landingDate)) / 86400) : 0;
                    $isCleared = !empty($selectedPO['bond_type_selection']) &&
                                 (($selectedPO['btma_money_status'] == 'available') || ($selectedPO['bond_type_selection'] == 'bond_proapto'));
                ?>
                <div class="po-details">
                    <h3>PO: <?php echo htmlspecialchars($selectedPO['po_no']); ?>
                        <span style="background: #3498db; color: white; padding: 3px 12px; border-radius: 10px; font-size: 13px; margin-left: 10px;">Shipment <?php echo $selectedShipment['shipment_number']; ?></span>
                    </h3>

                    <?php if ($isNonSea): ?>
                    <div style="background: #e8f4fd; border: 2px solid #17a2b8; border-radius: 8px; padding: 15px; margin-bottom: 15px;">
                        <h4 style="color: #0c5460; margin: 0;">📄 Non-Sea Shipment - <?php echo strtoupper(str_replace('_', ' ', $selectedShipment['shipment_mode'])); ?></h4>
                        <p style="margin: 10px 0 0 0;">Endorsed copy docs shared. Ready for truck loading.</p>
                    </div>
                    <?php elseif ($isCleared): ?>
                    <div style="background: #f3e8fd; border: 2px solid #9b59b6; border-radius: 8px; padding: 15px; margin-bottom: 15px;">
                        <h4 style="color: #9b59b6; margin: 0;">✅ Cleared through Bond/Finance</h4>
                        <p style="margin: 10px 0 0 0;">
                            Bond Type: <strong><?php echo strtoupper(str_replace('_', ' ', $selectedPO['bond_type_selection'])); ?></strong>
                            <?php if ($selectedPO['bond_type_selection'] == 'btma'): ?>
                            | Money: <strong><?php echo ucfirst($selectedPO['btma_money_status']); ?></strong>
                            <?php endif; ?>
                        </p>
                    </div>
                    <?php else: ?>
                    <div class="status-ok">
                        <h4 style="color: #155724; margin: 0;">✅ Within Free Period - No Charges</h4>
                        <p style="margin: 10px 0 0 0;">Days since landing: <strong><?php echo $daysElapsed; ?> days</strong> (≤4 days allowed)</p>
                    </div>
                    <?php endif; ?>

                    <div class="detail-row">
                        <?php if ($isNonSea): ?>
                        <div class="detail-item"><label>Shipment Mode</label><span style="color: #17a2b8;"><?php echo strtoupper(str_replace('_', ' ', $selectedShipment['shipment_mode'])); ?></span></div>
                        <div class="detail-item"><label>Document Number</label><span><?php echo htmlspecialchars($selectedPO['truck_receipt_number'] ?? $selectedPO['airway_bill_number'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Endorsed Docs Shared</label><span><?php echo $selectedPO['endorsed_copy_sharing_date'] ? date('d-m-Y', strtotime($selectedPO['endorsed_copy_sharing_date'])) : 'N/A'; ?></span></div>
                        <div class="detail-item"><label>LC Number</label><span><?php echo htmlspecialchars($selectedPO['lc_number'] ?? 'N/A'); ?></span></div>
                        <?php else: ?>
                        <div class="detail-item"><label>Container Type</label><span><?php echo strtoupper($selectedPO['container_type'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Container Landing</label><span><?php echo $landingDate ? date('d-m-Y', strtotime($landingDate)) : 'N/A'; ?></span></div>
                        <div class="detail-item"><label>BL Number</label><span><?php echo htmlspecialchars($selectedPO['bl_number'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>CNF Agent</label><span><?php echo htmlspecialchars($selectedPO['cnf_agent_name'] ?? 'N/A'); ?></span></div>
                        <?php endif; ?>
                        <div class="detail-item"><label>Payment Type</label><span style="color: #9b59b6;"><?php
                            $pt = strtoupper($selectedPO['payment_type'] ?? 'N/A');
                            $lt = $selectedPO['lc_type'] ?? '';
                            echo $pt;
                            if ($lt) echo ' (' . ucfirst($lt) . ')';
                            if ($lt == 'deferred' && !empty($selectedPO['lc_deferred_days'])) echo ' - ' . $selectedPO['lc_deferred_days'] . ' days';
                        ?></span></div>
                        <?php if (!empty($selectedShipment['invoice_amount']) && floatval($selectedShipment['invoice_amount']) > 0): ?>
                        <div class="detail-item"><label>Invoice Amount</label><span style="color: #27ae60; font-size: 16px; font-weight: 700;"><?php echo formatCurrency($selectedShipment['invoice_amount'], $selectedPO['currency'] ?? 'BDT'); ?></span></div>
                        <?php endif; ?>
                    </div>

                    <form method="POST">
                        <input type="hidden" name="po_id" value="<?php echo $selectedPoId; ?>">
                        <input type="hidden" name="shipment_id" value="<?php echo $selectedShipmentId; ?>">

                        <div class="form-box">
                            <h4>🚛 Truck Loading Details</h4>
                            <div class="form-grid">
                                <div class="form-group">
                                    <label>Truck Load Date *</label>
                                    <input type="date" name="truck_load_date" value="<?php echo $selectedPO['truck_load_date'] ?? ''; ?>" required>
                                </div>
                                <div class="form-group">
                                    <label>Transport Agency</label>
                                    <input type="text" name="transport_agency" value="<?php echo htmlspecialchars($selectedPO['transport_agency'] ?? ''); ?>" placeholder="Transport agency name">
                                </div>
                                <div class="form-group">
                                    <label>Assessment Date</label>
                                    <input type="date" name="assessment_date" value="<?php echo $selectedPO['assessment_date'] ?? ''; ?>">
                                </div>
                            </div>
                            <div class="form-grid" style="margin-top: 15px;">
                                <div class="form-group">
                                    <label>No. of Trucks</label>
                                    <input type="number" name="no_of_trucks" value="<?php echo $selectedPO['no_of_trucks'] ?? ''; ?>" min="1" placeholder="Number of trucks">
                                </div>
                                <div class="form-group">
                                    <label>Delivery Date</label>
                                    <input type="date" name="delivery_date" value="<?php echo $selectedPO['delivery_date'] ?? ''; ?>">
                                    <small style="color: #155724;">Expected/actual delivery to warehouse</small>
                                </div>
                            </div>
                            <div class="form-group" style="margin-top: 15px;">
                                <label>Comment / Remarks</label>
                                <textarea name="truck_loading_comment" rows="3" style="width:100%; padding:10px; border:1px solid #ddd; border-radius:5px; font-family:inherit; font-size:14px;" placeholder="Add any notes or comments..."><?php echo htmlspecialchars($selectedPO['truck_loading_comment'] ?? ''); ?></textarea>
                            </div>
                        </div>

                        <div style="display: flex; gap: 15px; margin-top: 20px;">
                            <input type="hidden" name="save_data" value="1">
                            <button type="submit" name="action" value="save" class="btn" style="background:#6c757d;color:white;">💾 Save</button>
                            <button type="submit" name="action" value="submit" class="btn btn-success">✅ Submit →</button>
                            <?php if ($selectedPO['truck_load_date']): ?>
                            <a href="16-store-receiving.php?po_id=<?php echo $selectedPoId; ?>&shipment_id=<?php echo $selectedShipmentId; ?>" class="btn btn-primary">Next: Store Receiving →</a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
                <?php else: ?>
                <div style="text-align: center; padding: 50px; color: #7f8c8d;"><h3>👈 Select a shipment</h3></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>
<?php include 'includes/footer.php'; ?>
