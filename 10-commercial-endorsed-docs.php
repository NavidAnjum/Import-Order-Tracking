<?php
/**
 * Step 10 (Alternative): Commercial Department - Endorsed Copy Documents
 * For By Road/Air/EPZ/Local shipments (NOT By Sea)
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
    $endorsed_copy_receiving_date = !empty($_POST['endorsed_copy_receiving_date']) ? $_POST['endorsed_copy_receiving_date'] : null;
    $endorsed_copy_sharing_date = !empty($_POST['endorsed_copy_sharing_date']) ? $_POST['endorsed_copy_sharing_date'] : null;
    $endorsed_docs_comment = trim($_POST['endorsed_docs_comment'] ?? '');

    if ($po_id > 0) {
        $stmt = $conn->prepare("UPDATE purchase_orders SET
            endorsed_copy_receiving_date = ?, endorsed_copy_sharing_date = ?, endorsed_docs_comment = ?,
            updated_at = NOW() WHERE id = ?");
        $stmt->bind_param("sssi", $endorsed_copy_receiving_date, $endorsed_copy_sharing_date, $endorsed_docs_comment, $po_id);
        if ($stmt->execute()) {
            $message = 'Endorsed copy document details saved!';
            $messageType = 'success';
        }
        $stmt->close();

        if ($action === 'submit') {
            $conn->query("UPDATE purchase_orders SET status='endorsed_docs_received', updated_at=NOW() WHERE id=$po_id");
            // Update shipment current_step
            if ($shipment_id > 0) {
                $stmtShip = $conn->prepare("UPDATE shipments SET current_step = 'docs_endorsed_shared' WHERE id = ?");
                $stmtShip->bind_param("i", $shipment_id);
                $stmtShip->execute();
                $stmtShip->close();
            }
        }
    }
}

$selectedPoId = intval($_GET['po_id'] ?? ($_POST['po_id'] ?? 0));
$selectedShipmentId = intval($_GET['shipment_id'] ?? ($_POST['shipment_id'] ?? 0));
$selectedPO = null;
$selectedShipment = null;

if ($selectedPoId > 0) {
    $poResult = $conn->query("SELECT po.*, r.req_no, r.department FROM purchase_orders po LEFT JOIN requisitions r ON po.requisition_id = r.id WHERE po.id = $selectedPoId");
    if ($poResult) $selectedPO = $poResult->fetch_assoc();
}

// Load selected shipment data
if ($selectedShipmentId > 0) {
    $shipRes = $conn->query("SELECT * FROM shipments WHERE id = $selectedShipmentId");
    if ($shipRes) $selectedShipment = $shipRes->fetch_assoc();
}

// Get shipment count for this PO
$shipmentCount = 0;
if ($selectedPO) {
    $scRes = $conn->query("SELECT COUNT(*) as cnt FROM shipments WHERE po_id = $selectedPoId");
    if ($scRes && $scRow = $scRes->fetch_assoc()) $shipmentCount = intval($scRow['cnt']);
    if ($shipmentCount == 0) $shipmentCount = 1;
}

// Get pending shipments: finance_done + non-sea modes
$pendingPOs = [];
$pendingResult = $conn->query("
    SELECT po.*, r.req_no, r.department, s.id as shipment_id, s.shipment_number, s.shipment_mode,
           s.bl_number as s_bl_number, s.ship_on_board_date as s_ship_date, s.truck_receipt_number as s_truck_receipt,
           s.airway_bill_number as s_airway_bill, s.invoice_amount as s_invoice_amount
    FROM shipments s
    JOIN purchase_orders po ON po.id = s.po_id
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    WHERE s.current_step = 'finance_done'
      AND s.shipment_mode != 'by_sea'
    ORDER BY s.ship_on_board_date DESC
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
    .po-card { background: white; border: 2px solid #ddd; border-radius: 8px; padding: 15px; margin-bottom: 15px; cursor: pointer; }
    .po-card:hover { border-color: #17a2b8; }
    .po-card.active { border-color: #27ae60; background: #f0fff4; }
    .po-card h4 { margin: 0 0 10px 0; }
    .po-card p { margin: 5px 0; font-size: 13px; color: #7f8c8d; }
    .badge-done { background: #27ae60; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-pending { background: #ffc107; color: #000; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-road { background: #6c757d; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-air { background: #007bff; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-epz { background: #9b59b6; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-local { background: #28a745; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .po-details { background: white; border: 2px solid #17a2b8; border-radius: 8px; padding: 20px; }
    .detail-row { display: flex; gap: 20px; flex-wrap: wrap; margin-bottom: 15px; }
    .detail-item { flex: 1; min-width: 150px; }
    .detail-item label { font-size: 11px; color: #7f8c8d; display: block; }
    .detail-item span { font-weight: 600; }
    .form-box { background: #d1ecf1; border: 2px solid #17a2b8; border-radius: 8px; padding: 20px; margin-top: 20px; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 5px; font-weight: 600; font-size: 13px; }
    .form-group input, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-family: inherit; font-size: 14px; }
    .form-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 15px; }
    .btn { padding: 12px 25px; border: none; border-radius: 5px; cursor: pointer; font-weight: 600; }
    .btn-success { background: #27ae60; color: white; }
    .btn-primary { background: #3498db; color: white; text-decoration: none; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>📄 Commercial - Endorsed Copy Documents</h1>
        <p style="color: #7f8c8d;">Step 10 (Alternative): For Road/Air/EPZ/Local Warehouse shipments</p>

        <?php if ($message): ?><div class="alert <?php echo $messageType; ?>"><?php echo $message; ?></div><?php endif; ?>

        <div style="display: grid; grid-template-columns: 350px 1fr; gap: 20px;">
            <div>
                <h3>Pending Shipments</h3>
                <?php foreach ($pendingPOs as $po): ?>
                <div class="po-card <?php echo ($selectedPoId == $po['id'] && $selectedShipmentId == $po['shipment_id']) ? 'active' : ''; ?>" onclick="location.href='10-commercial-endorsed-docs.php?po_id=<?php echo $po['id']; ?>&shipment_id=<?php echo $po['shipment_id']; ?>'">
                    <h4><?php echo htmlspecialchars($po['po_no']); ?> - Shipment <?php echo intval($po['shipment_number']); ?>
                        <span class="badge-pending">Pending</span>
                    </h4>
                    <p><strong>Mode:</strong>
                        <?php
                        $mode = strtoupper(str_replace('_', ' ', $po['shipment_mode']));
                        $badgeClass = 'badge-road';
                        if ($po['shipment_mode'] == 'by_air') $badgeClass = 'badge-air';
                        elseif ($po['shipment_mode'] == 'from_epz') $badgeClass = 'badge-epz';
                        elseif ($po['shipment_mode'] == 'from_local_warehouse') $badgeClass = 'badge-local';
                        ?>
                        <span class="<?php echo $badgeClass; ?>"><?php echo $mode; ?></span>
                    </p>
                    <p><strong>Doc:</strong> <?php echo htmlspecialchars($po['s_truck_receipt'] ?? $po['s_airway_bill'] ?? 'N/A'); ?></p>
                    <p><strong>Shipment:</strong> <?php echo $po['s_ship_date'] ? date('d-m-Y', strtotime($po['s_ship_date'])) : 'N/A'; ?></p>
                </div>
                <?php endforeach; ?>
                <?php if (empty($pendingPOs)): ?><p style="color: #7f8c8d;">No shipments ready.</p><?php endif; ?>
            </div>

            <div>
                <?php if ($selectedPO && $selectedShipment): ?>
                <div class="po-details">
                    <h3>PO: <?php echo htmlspecialchars($selectedPO['po_no']); ?>
                        <span style="background: #3498db; color: white; padding: 3px 12px; border-radius: 10px; font-size: 13px; margin-left: 10px;">Shipment <?php echo intval($selectedShipment['shipment_number']); ?> of <?php echo $shipmentCount; ?></span>
                    </h3>
                    <div class="detail-row">
                        <div class="detail-item"><label>Shipment Mode</label><span style="color: #17a2b8;"><?php echo strtoupper(str_replace('_', ' ', $selectedShipment['shipment_mode'])); ?></span></div>
                        <div class="detail-item"><label>Document Number</label><span><?php echo htmlspecialchars($selectedShipment['truck_receipt_number'] ?? $selectedShipment['airway_bill_number'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>LC Number</label><span><?php echo htmlspecialchars($selectedPO['lc_number'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Shipment Date</label><span><?php echo $selectedShipment['ship_on_board_date'] ? date('d-m-Y', strtotime($selectedShipment['ship_on_board_date'])) : 'N/A'; ?></span></div>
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
                            <h4>📋 Endorsed Copy Document Tracking</h4>
                            <div class="form-grid">
                                <div class="form-group">
                                    <label>Endorsed Copy Doc Receiving Date</label>
                                    <input type="date" name="endorsed_copy_receiving_date" value="<?php echo $selectedPO['endorsed_copy_receiving_date'] ?? ''; ?>">
                                    <small style="color: #0c5460;">Received from bank</small>
                                </div>
                                <div class="form-group">
                                    <label>Endorsed Copy Doc Sharing Date to Logistics</label>
                                    <input type="date" name="endorsed_copy_sharing_date" value="<?php echo $selectedPO['endorsed_copy_sharing_date'] ?? ''; ?>">
                                    <small style="color: #0c5460;">Forwarded to Logistics Dept</small>
                                </div>
                            </div>
                            <div class="form-group" style="margin-top: 15px;">
                                <label>Comment / Remarks</label>
                                <textarea name="endorsed_docs_comment" rows="3" placeholder="Add any notes or comments..."><?php echo htmlspecialchars($selectedPO['endorsed_docs_comment'] ?? ''); ?></textarea>
                            </div>
                        </div>

                        <div style="display: flex; gap: 15px; margin-top: 20px;">
                            <input type="hidden" name="save_data" value="1">
                            <button type="submit" name="action" value="save" class="btn" style="background:#6c757d;color:white;">💾 Save</button>
                            <button type="submit" name="action" value="submit" class="btn btn-success">✅ Submit →</button>
                            <?php if ($selectedPO['endorsed_copy_sharing_date']): ?>
                            <a href="14-bond-department.php?po_id=<?php echo $selectedPoId; ?>&shipment_id=<?php echo $selectedShipmentId; ?>" class="btn btn-primary">Next: Bond Department →</a>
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
