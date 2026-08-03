<?php
/**
 * Step 9.5: Finance - Shipment Amount (Per-Shipment)
 */
require_once 'auth/session.php';
requirePageAccess(__FILE__);

$conn = getDBConnection();
$message = '';
$messageType = '';

function columnExists95($conn, $table, $column) {
    $safeTable = $conn->real_escape_string($table);
    $safeCol   = $conn->real_escape_string($column);
    $res = $conn->query("SHOW COLUMNS FROM `$safeTable` LIKE '$safeCol'");
    return $res && $res->num_rows > 0;
}

$hasBankName      = columnExists95($conn, 'finance_shipment_amounts', 'bank_name');
$hasFundsAvailable = columnExists95($conn, 'finance_shipment_amounts', 'funds_available');

// Handle send-back
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_back'])) {
    $po_id       = intval($_POST['po_id'] ?? 0);
    $shipment_id = intval($_POST['shipment_id'] ?? 0);
    $resend_comment = trim($_POST['resend_comment'] ?? '');
    if ($po_id > 0 && $shipment_id > 0) {
        $conn->query("UPDATE shipments SET current_step = 'shipment_saved' WHERE id = $shipment_id");
        if ($hasFundsAvailable) {
            $esc = $conn->real_escape_string($resend_comment);
            $conn->query("UPDATE finance_shipment_amounts SET funds_available = NULL, remarks = '$esc' WHERE po_id = $po_id AND shipment_id = $shipment_id");
        }
        $message = 'Shipment sent back to pending.';
        $messageType = 'success';
    }
}

// Handle save
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_amount'])) {
    $po_id       = intval($_POST['po_id'] ?? 0);
    $action      = trim($_POST['action'] ?? 'submit');
    $shipment_id = intval($_POST['shipment_id'] ?? 0);
    $amount      = floatval($_POST['amount'] ?? 0);
    $amount_date = !empty($_POST['amount_date']) ? $_POST['amount_date'] : null;
    $remarks     = trim($_POST['remarks'] ?? '');
    $bank_name   = trim($_POST['bank_name'] ?? '');
    $funds_available = isset($_POST['funds_available']) ? 'available' : null;

    if ($po_id > 0 && $shipment_id > 0 && $amount_date) {
        // Build dynamic INSERT/UPDATE
        $cols  = "po_id, shipment_id, amount, amount_date, remarks";
        $vals  = "?, ?, ?, ?, ?";
        $upd   = "shipment_id=VALUES(shipment_id), amount=VALUES(amount), amount_date=VALUES(amount_date), remarks=VALUES(remarks)";
        $types = "iidss";
        $params = [$po_id, $shipment_id, $amount, $amount_date, $remarks];

        if ($hasBankName) {
            $cols .= ", bank_name"; $vals .= ", ?"; $upd .= ", bank_name=VALUES(bank_name)";
            $types .= "s"; $params[] = $bank_name;
        }
        if ($hasFundsAvailable && $action === 'submit') {
            $cols .= ", funds_available"; $vals .= ", ?"; $upd .= ", funds_available=VALUES(funds_available)";
            $types .= "s"; $params[] = $funds_available;
        }

        $stmt = $conn->prepare("INSERT INTO finance_shipment_amounts ($cols) VALUES ($vals) ON DUPLICATE KEY UPDATE $upd");
        if (!$stmt) {
            $message = 'DB Error: ' . $conn->error; $messageType = 'error';
            goto skip_save;
        }
        $stmt->bind_param($types, ...$params);
        if ($stmt->execute()) {
            if ($action === 'submit') {
                // Only advance step if funds are available
                if ($funds_available === 'available') {
                    $conn->query("UPDATE shipments SET current_step = 'finance_done' WHERE id = $shipment_id");
                    $conn->query("UPDATE purchase_orders SET status = 'finance_amount_recorded', updated_at = NOW() WHERE id = $po_id");
                } else {
                    $conn->query("UPDATE shipments SET current_step = 'shipment_saved' WHERE id = $shipment_id");
                }
            }
            $message = 'Finance amount saved.'; $messageType = 'success';
        } else {
            $message = 'Error: ' . $stmt->error; $messageType = 'error';
        }
        $stmt->close();
    } else {
        $message = 'Amount date is required.'; $messageType = 'error';
    }
    skip_save:
}

$selectedPoId      = intval($_GET['po_id'] ?? 0);
$selectedShipmentId = intval($_GET['shipment_id'] ?? ($_POST['shipment_id'] ?? 0));
$selectedPO        = null;
$selectedShipment  = null;
$amountData        = null;
$invoiceAmount     = 0;

if ($selectedPoId > 0) {
    $poResult = $conn->query("SELECT po.*, r.req_no, r.department FROM purchase_orders po LEFT JOIN requisitions r ON po.requisition_id = r.id WHERE po.id = $selectedPoId");
    if ($poResult) { $selectedPO = $poResult->fetch_assoc(); }

    if ($selectedShipmentId == 0) {
        $latestShip = $conn->query("SELECT id FROM shipments WHERE po_id = $selectedPoId ORDER BY shipment_number DESC LIMIT 1");
        if ($latestShip && $row = $latestShip->fetch_assoc()) { $selectedShipmentId = $row['id']; }
    }

    if ($selectedShipmentId > 0) {
        $shipRes = $conn->query("SELECT * FROM shipments WHERE id = $selectedShipmentId AND po_id = $selectedPoId");
        if ($shipRes) { $selectedShipment = $shipRes->fetch_assoc(); }
        $amtRes = $conn->query("SELECT * FROM finance_shipment_amounts WHERE po_id = $selectedPoId AND shipment_id = $selectedShipmentId");
        if ($amtRes && $amtRes->num_rows > 0) { $amountData = $amtRes->fetch_assoc(); }
    }

    $invoiceAmount = floatval($selectedShipment['invoice_amount'] ?? 0);
}

// Left panel: show both pending (shipment_saved) and approved (finance_done)
$pendingShipments = [];
$pendingResult = $conn->query("
    SELECT s.*, po.po_no, po.supplier_name, po.currency, r.req_no, r.department,
           fsa.funds_available
    FROM shipments s
    JOIN purchase_orders po ON s.po_id = po.id
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    LEFT JOIN finance_shipment_amounts fsa ON fsa.po_id = s.po_id AND fsa.shipment_id = s.id
    WHERE s.current_step IN ('shipment_saved', 'finance_done')
    ORDER BY s.ship_on_board_date DESC
");
if ($pendingResult) { while ($row = $pendingResult->fetch_assoc()) { $pendingShipments[] = $row; } }
$conn->close();
?>
<?php include 'includes/head.php'; ?>
<?php include 'includes/sidebar.php'; ?>
<?php include 'includes/header.php'; ?>

<style>
    .alert { padding: 15px; margin-bottom: 20px; border-radius: 5px; }
    .success { background-color: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
    .error { background-color: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
    .po-card { background: white; border: 2px solid #ddd; border-radius: 8px; padding: 15px; margin-bottom: 15px; cursor: pointer; }
    .po-card:hover { border-color: #3498db; }
    .po-card.active { border-color: #27ae60; background: #f0fff4; }
    .po-card h4 { margin: 0 0 10px 0; }
    .po-card p { margin: 5px 0; font-size: 13px; color: #7f8c8d; }
    .badge-done { background: #27ae60; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-pending { background: #ffc107; color: #000; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .po-details { background: white; border: 2px solid #27ae60; border-radius: 8px; padding: 20px; }
    .detail-row { display: flex; gap: 20px; flex-wrap: wrap; margin-bottom: 15px; }
    .detail-item { flex: 1; min-width: 150px; }
    .detail-item label { font-size: 11px; color: #7f8c8d; display: block; }
    .detail-item span { font-weight: 600; }
    .form-box { background: #d4edda; border: 2px solid #27ae60; border-radius: 8px; padding: 20px; margin-top: 20px; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 5px; font-weight: 600; }
    .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; }
    .btn { padding: 12px 25px; border: none; border-radius: 5px; cursor: pointer; font-weight: 600; }
    .btn-success { background: #27ae60; color: white; }
    .btn-primary { background: #3498db; color: white; text-decoration: none; }
    .form-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 15px; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>💰 Finance - Shipment Amount</h1>
        <p style="color: #7f8c8d;">Step 9.5: Record finance amount per shipment</p>

        <?php if ($message): ?><div class="alert <?php echo $messageType; ?>"><?php echo htmlspecialchars($message); ?></div><?php endif; ?>

        <div style="display: grid; grid-template-columns: 350px 1fr; gap: 20px;">
            <div>
                <h3>Shipments</h3>
                <?php foreach ($pendingShipments as $ship): ?>
                <?php $isDone = ($ship['funds_available'] ?? '') === 'available' || $ship['current_step'] === 'finance_done'; ?>
                <div class="po-card <?php echo ($selectedShipmentId == $ship['id']) ? 'active' : ''; ?>"
                     onclick="location.href='09-5-finance-amount.php?po_id=<?php echo $ship['po_id']; ?>&shipment_id=<?php echo $ship['id']; ?>'">
                    <h4><?php echo htmlspecialchars($ship['po_no']); ?> - Shipment <?php echo $ship['shipment_number']; ?>
                        <?php echo $isDone ? '<span class="badge-done">✓ Approved</span>' : '<span class="badge-pending">Pending</span>'; ?>
                    </h4>
                    <p><strong>Req:</strong> <?php echo htmlspecialchars($ship['req_no']); ?></p>
                    <p><strong>Mode:</strong> <?php echo ucwords(str_replace('_', ' ', $ship['shipment_mode'] ?? 'N/A')); ?></p>
                    <p><strong>Ship Date:</strong> <?php echo $ship['ship_on_board_date'] ? date('d-m-Y', strtotime($ship['ship_on_board_date'])) : 'N/A'; ?></p>
                    <?php if (!empty($ship['invoice_amount'])): ?>
                    <p><strong>Invoice:</strong> <?php echo formatCurrency($ship['invoice_amount'], $ship['currency'] ?? 'BDT'); ?></p>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
                <?php if (empty($pendingShipments)): ?><p style="color: #7f8c8d;">No shipments pending finance amount.</p><?php endif; ?>
            </div>

            <div>
                <?php if ($selectedPO && $selectedShipment): ?>
                <?php $isApproved = ($amountData['funds_available'] ?? '') === 'available'; ?>
                <div class="po-details">
                    <h3>PO: <?php echo htmlspecialchars($selectedPO['po_no']); ?> - Shipment <?php echo $selectedShipment['shipment_number']; ?></h3>
                    <div class="detail-row">
                        <div class="detail-item"><label>Requisition</label><span><?php echo htmlspecialchars($selectedPO['req_no']); ?></span></div>
                        <div class="detail-item"><label>Department</label><span><?php echo htmlspecialchars($selectedPO['department']); ?></span></div>
                        <div class="detail-item"><label>Supplier</label><span><?php echo htmlspecialchars($selectedPO['supplier_name'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Shipment Mode</label><span><?php echo ucwords(str_replace('_', ' ', $selectedShipment['shipment_mode'] ?? 'N/A')); ?></span></div>
                    </div>
                    <div class="detail-row">
                        <div class="detail-item"><label>Ship on Board Date</label><span><?php echo $selectedShipment['ship_on_board_date'] ? date('d-m-Y', strtotime($selectedShipment['ship_on_board_date'])) : 'N/A'; ?></span></div>
                        <div class="detail-item"><label>Invoice Amount</label><span style="color:#27ae60; font-size:16px;"><?php echo formatCurrency($invoiceAmount, $selectedPO['currency'] ?? 'BDT'); ?></span></div>
                        <div class="detail-item"><label>Import Type</label><span><?php echo strtoupper($selectedPO['import_type'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Payment Type</label><span style="color:#9b59b6;"><?php
                            $pt = strtoupper($selectedPO['payment_type'] ?? 'N/A');
                            $lt = $selectedPO['lc_type'] ?? '';
                            echo $pt;
                            if ($lt) echo ' (' . ucfirst($lt) . ')';
                            if ($lt == 'deferred' && !empty($selectedPO['lc_deferred_days'])) echo ' - ' . $selectedPO['lc_deferred_days'] . ' days';
                        ?></span></div>
                    </div>

                    <div class="form-box">
                        <h4>💵 Finance Amount - Shipment <?php echo $selectedShipment['shipment_number']; ?></h4>
                        <form method="POST">
                            <input type="hidden" name="po_id" value="<?php echo $selectedPoId; ?>">
                            <input type="hidden" name="shipment_id" value="<?php echo $selectedShipmentId; ?>">
                            <div class="form-grid" style="margin-bottom:15px;">
                                <div class="form-group">
                                    <label>Amount <small style="color:#7f8c8d;">(from invoice)</small></label>
                                    <input type="number" name="amount" step="0.01" min="0"
                                           value="<?php echo htmlspecialchars($amountData['amount'] ?? ($invoiceAmount > 0 ? $invoiceAmount : '')); ?>">
                                </div>
                                <?php if ($hasBankName): ?>
                                <div class="form-group">
                                    <label>Bank Name</label>
                                    <input type="text" name="bank_name" placeholder="e.g. Dutch-Bangla Bank"
                                           value="<?php echo htmlspecialchars($amountData['bank_name'] ?? ''); ?>">
                                </div>
                                <?php endif; ?>
                            </div>
                            <?php if ($hasFundsAvailable): ?>
                            <div class="form-group" style="margin-bottom:15px;">
                                <label style="font-weight:600; font-size:15px; display:block; margin-bottom:8px;">Funds available to approve?</label>
                                <label style="display:flex; align-items:center; gap:8px; cursor:pointer; font-size:14px;">
                                    <input type="checkbox" name="funds_available" value="1"
                                           <?php echo $isApproved ? 'checked' : ''; ?>
                                           style="width:18px; height:18px; cursor:pointer;">
                                    Yes
                                </label>
                            </div>
                            <?php endif; ?>
                            <?php if (!empty($amountData['amount_date'])): ?>
                            <div class="form-group" style="margin-bottom:15px;">
                                <label>Amount Date</label>
                                <input type="text" value="<?php echo date('d-m-Y', strtotime($amountData['amount_date'])); ?>" disabled style="background:#e9ecef; width:200px;">
                                <input type="hidden" name="amount_date" value="<?php echo htmlspecialchars($amountData['amount_date']); ?>">
                            </div>
                            <?php else: ?>
                            <div class="form-group" style="margin-bottom:15px;">
                                <label>Amount Date *</label>
                                <input type="date" name="amount_date" value="<?php echo htmlspecialchars($amountData['amount_date'] ?? ''); ?>" required>
                            </div>
                            <?php endif; ?>
                            <div class="form-group">
                                <label>Remarks / Notes</label>
                                <textarea name="remarks" rows="3" placeholder="Any remarks or notes..."><?php echo htmlspecialchars($amountData['remarks'] ?? ''); ?></textarea>
                            </div>
                            <div style="display: flex; gap: 15px;">
                                <input type="hidden" name="save_amount" value="1">
                                <button type="submit" name="action" value="save" class="btn" style="background:#6c757d;color:white;">💾 Save</button>
                                <button type="submit" name="action" value="submit" class="btn btn-success">✅ Submit →</button>
                                <?php if ($isApproved):
                                    $shipMode = $selectedShipment['shipment_mode'] ?? '';
                                    $isNonSea = in_array($shipMode, ['by_road', 'by_air', 'from_epz', 'from_local_warehouse']);
                                    $nextPage = $isNonSea ? '10-commercial-endorsed-docs.php' : '10-commercial-docs.php';
                                    $nextLabel = $isNonSea ? 'Endorsed Docs' : 'Original Docs';
                                ?>
                                <a href="<?php echo $nextPage; ?>?po_id=<?php echo $selectedPoId; ?>&shipment_id=<?php echo $selectedShipmentId; ?>" class="btn btn-primary" style="text-decoration:none;">Next: <?php echo $nextLabel; ?> →</a>
                                <?php endif; ?>
                            </div>
                        </form>

                        <?php if ($isApproved): ?>
                        <div style="margin-top:15px; background:#fff3cd; border:2px solid #ffc107; border-radius:8px; padding:15px;">
                            <h4 style="margin:0 0 10px 0; color:#856404;">↩️ Send Back to Pending</h4>
                            <p style="font-size:13px; color:#856404; margin:0 0 10px 0;">Use this to recall or correct the shipment amount. It will return to pending status.</p>
                            <form method="POST">
                                <input type="hidden" name="po_id" value="<?php echo $selectedPoId; ?>">
                                <input type="hidden" name="shipment_id" value="<?php echo $selectedShipmentId; ?>">
                                <div class="form-group" style="margin-bottom:10px;">
                                    <label>Reason for sending back *</label>
                                    <textarea name="resend_comment" rows="2" placeholder="Explain why this is being sent back..." required style="width:100%; padding:8px; border:1px solid #ddd; border-radius:5px;"></textarea>
                                </div>
                                <button type="submit" name="send_back" class="btn" style="background:#dc3545; color:white;">↩️ Send Back</button>
                            </form>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php elseif ($selectedPO): ?>
                <div style="text-align: center; padding: 50px; color: #7f8c8d;"><h3>No shipment found for this PO</h3><p>Record a shipment in Step 9 first.</p></div>
                <?php else: ?>
                <div style="text-align: center; padding: 50px; color: #7f8c8d;"><h3>👈 Select a shipment</h3></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>

<?php include 'includes/footer.php'; ?>
