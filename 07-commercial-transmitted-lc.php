<?php
/**
 * Step 7: Commercial Department - Transmitted LC
 */
require_once 'auth/session.php';
requirePageAccess(__FILE__);

$conn = getDBConnection();
$message = '';
$messageType = '';

// Helper: column exists
function columnExists($conn, $table, $column) {
    $safeTable = $conn->real_escape_string($table);
    $safeCol = $conn->real_escape_string($column);
    $res = $conn->query("SHOW COLUMNS FROM `$safeTable` LIKE '$safeCol'");
    return $res && $res->num_rows > 0;
}

$hasLcComment = columnExists($conn, 'purchase_orders', 'transmitted_lc_comment');
$hasSendbackComment = columnExists($conn, 'purchase_orders', 'lc_sendback_comment');

// Handle send back to Step 6
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_back'])) {
    $po_id = intval($_POST['po_id'] ?? 0);
    $sendback_comment = trim($_POST['sendback_comment'] ?? '');
    if ($po_id > 0) {
        $comment_sql = $hasSendbackComment ? ", lc_sendback_comment = ?" : "";
        $sql = "UPDATE purchase_orders SET money_available = 'not_available', clearing_date = NULL, status = 'returned_from_lc', updated_at = NOW()$comment_sql WHERE id = ?";
        if ($hasSendbackComment) {
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("si", $sendback_comment, $po_id);
        } else {
            $stmt = $conn->prepare($sql);
            $stmt->bind_param("i", $po_id);
        }
        if ($stmt && $stmt->execute()) {
            header("Location: 06-finance-clearing.php?po_id=$po_id");
            exit();
        } else {
            $message = 'Error sending back: ' . ($stmt ? $stmt->error : $conn->error);
            $messageType = 'error';
        }
        if ($stmt) $stmt->close();
    }
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_data'])) {
    $po_id = intval($_POST['po_id'] ?? 0);
    $action = trim($_POST['action'] ?? 'submit');
    $transmitted_lc_date = !empty($_POST['transmitted_lc_date']) ? $_POST['transmitted_lc_date'] : null;
    $lc_number = trim($_POST['lc_number'] ?? '');
    $lc_opening_date = !empty($_POST['lc_opening_date']) ? $_POST['lc_opening_date'] : null;
    $transmitted_lc_comment = trim($_POST['transmitted_lc_comment'] ?? '');

    if ($po_id > 0) {
        if ($hasLcComment) {
            $stmt = $conn->prepare("UPDATE purchase_orders SET transmitted_lc_date = ?, lc_number = ?, lc_opening_date = ?, transmitted_lc_comment = ?, updated_at = NOW() WHERE id = ?");
            if ($stmt) {
                $stmt->bind_param("ssssi", $transmitted_lc_date, $lc_number, $lc_opening_date, $transmitted_lc_comment, $po_id);
            }
        } else {
            $stmt = $conn->prepare("UPDATE purchase_orders SET transmitted_lc_date = ?, lc_number = ?, lc_opening_date = ?, updated_at = NOW() WHERE id = ?");
            if ($stmt) {
                $stmt->bind_param("sssi", $transmitted_lc_date, $lc_number, $lc_opening_date, $po_id);
            }
        }
        if ($stmt && $stmt->execute()) {
            $message = 'LC details saved!';
            $messageType = 'success';
            if ($action === 'submit') {
                $conn->query("UPDATE purchase_orders SET status='lc_transmitted', updated_at=NOW() WHERE id=$po_id");
            }
        } else {
            $message = 'Error: ' . ($stmt ? $stmt->error : $conn->error);
            $messageType = 'error';
        }
        if ($stmt) $stmt->close();
    }
}

$selectedPoId = intval($_GET['po_id'] ?? 0);
$selectedPO = null;
if ($selectedPoId > 0) {
    $poResult = $conn->query("SELECT po.*, r.req_no, r.department, r.buyer FROM purchase_orders po LEFT JOIN requisitions r ON po.requisition_id = r.id WHERE po.id = $selectedPoId");
    if ($poResult) $selectedPO = $poResult->fetch_assoc();
}
// If user opens a Pending PO directly, send them back to Finance step
if ($selectedPO && (($selectedPO['money_available'] ?? '') !== 'available')) {
    header('Location: 06-finance-clearing.php?po_id=' . intval($selectedPO['id']));
    exit();
}

// Get POs with finance cleared (ready for this step)
$pendingPOs = [];
$pendingResult = $conn->query("
    SELECT po.*, r.req_no, r.department, COUNT(pi.id) as item_count, SUM(pi.total_amount) as total_amount
    FROM purchase_orders po
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    LEFT JOIN po_items pi ON po.id = pi.po_id
    WHERE po.clearing_date IS NOT NULL AND po.money_available = 'available'
      AND (po.lc_number IS NULL OR po.lc_number = '')
    GROUP BY po.id ORDER BY po.clearing_date DESC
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
    .po-card { background: white; border: 2px solid #ddd; border-radius: 8px; padding: 15px; margin-bottom: 15px; cursor: pointer; }
    .po-card:hover { border-color: #3498db; }
    .po-card.active { border-color: #27ae60; background: #f0fff4; }
    .po-card h4 { margin: 0 0 10px 0; }
    .po-card p { margin: 5px 0; font-size: 13px; color: #7f8c8d; }
    .badge-done { background: #27ae60; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-pending { background: #ffc107; color: #000; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .po-details { background: white; border: 2px solid #9b59b6; border-radius: 8px; padding: 20px; }
    .detail-row { display: flex; gap: 20px; flex-wrap: wrap; margin-bottom: 15px; }
    .detail-item { flex: 1; min-width: 150px; }
    .detail-item label { font-size: 11px; color: #7f8c8d; display: block; }
    .detail-item span { font-weight: 600; }
    .form-box { background: #f3e8fd; border: 2px solid #9b59b6; border-radius: 8px; padding: 20px; margin-top: 20px; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 5px; font-weight: 600; }
    .form-group input, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; }
    .btn { padding: 12px 25px; border: none; border-radius: 5px; cursor: pointer; font-weight: 600; }
    .btn-success { background: #27ae60; color: white; }
    .btn-primary { background: #3498db; color: white; text-decoration: none; }
    .form-grid { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 15px; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>📄 Commercial - Transmitted LC</h1>
        <p style="color: #7f8c8d;">Step 7: Share transmitted LC with Purchase, record LC details</p>
        
        <?php if ($message): ?><div class="alert <?php echo $messageType; ?>"><?php echo $message; ?></div><?php endif; ?>

        <div style="display: grid; grid-template-columns: 350px 1fr; gap: 20px;">
            <div>
                <h3>Pending POs</h3>
                <?php foreach ($pendingPOs as $po): ?>
                <div class="po-card <?php echo ($selectedPoId == $po['id']) ? 'active' : ''; ?>" onclick="location.href='07-commercial-transmitted-lc.php?po_id=<?php echo $po['id']; ?>'">
                    <h4><?php echo htmlspecialchars($po['po_no']); ?> 
                        <?php echo $po['lc_number'] ? '<span class="badge-done">✓ LC: '.$po['lc_number'].'</span>' : '<span class="badge-pending">Pending</span>'; ?>
                    </h4>
                    <p><strong>Req:</strong> <?php echo htmlspecialchars($po['req_no']); ?></p>
                    <p><strong>Cleared:</strong> <?php echo $po['clearing_date'] ? date('d-m-Y', strtotime($po['clearing_date'])) : 'N/A'; ?></p>
                    <p><strong>Money:</strong> <?php echo ucfirst($po['money_available'] ?? 'N/A'); ?></p>
                    <p><strong>Amount:</strong> <?php echo formatCurrency($po['total_amount'] ?? 0, $po['currency'] ?? 'BDT'); ?></p>
                </div>
                <?php endforeach; ?>
                <?php if (empty($pendingPOs)): ?><p style="color: #7f8c8d;">No POs ready for this step.</p><?php endif; ?>
            </div>

            <div>
                <?php if ($selectedPO): ?>
                <div class="po-details">
                    <h3>PO: <?php echo htmlspecialchars($selectedPO['po_no']); ?></h3>
                    <div class="detail-row">
                        <div class="detail-item"><label>Requisition</label><span><?php echo htmlspecialchars($selectedPO['req_no']); ?></span></div>
                        <div class="detail-item"><label>Department</label><span><?php echo htmlspecialchars($selectedPO['department']); ?></span></div>
                        <div class="detail-item"><label>Supplier</label><span><?php echo htmlspecialchars($selectedPO['supplier_name'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Import Type</label><span><?php echo strtoupper($selectedPO['import_type'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Payment Type</label><span style="color: #9b59b6;"><?php
                            $pt = strtoupper($selectedPO['payment_type'] ?? 'N/A');
                            $lt = $selectedPO['lc_type'] ?? '';
                            echo $pt;
                            if ($lt) echo ' (' . ucfirst($lt) . ')';
                            if ($lt == 'deferred' && !empty($selectedPO['lc_deferred_days'])) echo ' - ' . $selectedPO['lc_deferred_days'] . ' days';
                        ?></span></div>
                    </div>
                    <div class="detail-row">
                        <div class="detail-item"><label>Clearing Date</label><span><?php echo $selectedPO['clearing_date'] ? date('d-m-Y', strtotime($selectedPO['clearing_date'])) : 'N/A'; ?></span></div>
                        <div class="detail-item"><label>Money Available</label><span style="color: <?php echo ($selectedPO['money_available'] ?? '') == 'available' ? '#27ae60' : '#e74c3c'; ?>;"><?php echo ucfirst($selectedPO['money_available'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>PI Number</label><span><?php echo htmlspecialchars($selectedPO['pi_number'] ?? 'N/A'); ?></span></div>
                        <?php if (!empty($selectedPO['lc_amount']) && floatval($selectedPO['lc_amount']) > 0): ?>
                        <div class="detail-item"><label>LC Amount</label><span style="color: #27ae60; font-size: 16px; font-weight: 700;"><?php echo formatCurrency($selectedPO['lc_amount'], $selectedPO['currency'] ?? 'BDT'); ?></span></div>
                        <?php endif; ?>
                    </div>

                    <?php if (($selectedPO['money_available'] ?? '') === 'available'): ?>
                    <div class="form-box">
                        <h4>📋 LC Details</h4>
                        <form method="POST">
                            <input type="hidden" name="po_id" value="<?php echo $selectedPoId; ?>">
                            <div class="form-grid">
                                <div class="form-group">
                                    <label>LC Number *</label>
                                    <input type="text" name="lc_number" value="<?php echo htmlspecialchars($selectedPO['lc_number'] ?? ''); ?>" placeholder="e.g. LC-2026-001" required>
                                    <small style="color: #7f8c8d;">LC reference number</small>
                                </div>
                                <div class="form-group">
                                    <label>LC Opening Date *</label>
                                    <input type="date" name="lc_opening_date" value="<?php echo $selectedPO['lc_opening_date'] ?? ''; ?>" required>
                                    <small style="color: #7f8c8d;">Date LC was opened</small>
                                </div>
                                <div class="form-group">
                                    <label>Transmitted LC Sharing Date *</label>
                                    <input type="date" name="transmitted_lc_date" value="<?php echo $selectedPO['transmitted_lc_date'] ?? ''; ?>" required>
                                    <small style="color: #7f8c8d;">Date LC shared with Purchase</small>
                                </div>
                            </div>
                            <div class="form-group">
                                <label>Comment</label>
                                <textarea name="transmitted_lc_comment" rows="3" placeholder="Any comments..."><?php echo htmlspecialchars($selectedPO['transmitted_lc_comment'] ?? ''); ?></textarea>
                            </div>
                            <div style="display: flex; gap: 15px; flex-wrap: wrap;">
                                <input type="hidden" name="save_data" value="1">
                                <button type="submit" name="action" value="save" class="btn" style="background:#6c757d;color:white;">💾 Save</button>
                                <button type="submit" name="action" value="submit" class="btn btn-success">✅ Submit →</button>
                                <?php if ($selectedPO['lc_number']): ?>
                                <a href="08-purchase-lc-to-supplier.php?po_id=<?php echo $selectedPoId; ?>" class="btn btn-primary">Next: LC to Supplier →</a>
                                <?php endif; ?>
                            </div>
                        </form>
                        <form method="POST" style="margin-top:12px; display:flex; gap:10px; align-items:flex-start; flex-wrap:wrap;">
                            <input type="hidden" name="po_id" value="<?php echo $selectedPoId; ?>">
                            <textarea name="sendback_comment" rows="1" placeholder="Reason for sending back..." style="flex:1; min-width:200px; padding:10px; border:1px solid #e74c3c; border-radius:5px; resize:vertical;"></textarea>
                            <button type="submit" name="send_back" value="1" class="btn" style="background:#e74c3c;color:white;white-space:nowrap;" onclick="return confirm('Send this PO back to Finance (Step 6)?');">↩ Send Back</button>
                        </form>
                    </div>
                    <?php else: ?>
                    <div class="form-box" style="background:#fff3cd; border-color:#ffc107;">
                        <h4>⏳ Waiting for Finance</h4>
                        <p style="color:#856404; margin:0;">This PO is Pending in Finance. LC can be transmitted after funds are available.</p>
                    </div>
                    <?php endif; ?>
                </div>
                <?php else: ?>
                <div style="text-align: center; padding: 50px; color: #7f8c8d;"><h3>👈 Select a PO</h3></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>
<?php include 'includes/footer.php'; ?>
