<?php
/**
 * Step 8: Purchase Department - LC to Supplier
 */
require_once 'auth/session.php';
requirePageAccess(__FILE__);

$conn = getDBConnection();
$message = '';
$messageType = '';

function columnExists($conn, $table, $column) {
    $t = $conn->real_escape_string($table);
    $c = $conn->real_escape_string($column);
    $res = $conn->query("SHOW COLUMNS FROM `$t` LIKE '$c'");
    return $res && $res->num_rows > 0;
}

// Add column if not exist

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_data'])) {
    $po_id = intval($_POST['po_id'] ?? 0);
    $action = trim($_POST['action'] ?? 'submit');
    $lc_sharing_to_supplier_date = !empty($_POST['lc_sharing_to_supplier_date']) ? $_POST['lc_sharing_to_supplier_date'] : null;
    $lc_sharing_comment = trim($_POST['lc_sharing_comment'] ?? '');

    if ($po_id > 0) {
        if (columnExists($conn, 'purchase_orders', 'lc_sharing_comment')) {
            $stmt = $conn->prepare("UPDATE purchase_orders SET lc_sharing_to_supplier_date = ?, lc_sharing_comment = ?, updated_at = NOW() WHERE id = ?");
            $stmt->bind_param("ssi", $lc_sharing_to_supplier_date, $lc_sharing_comment, $po_id);
        } else {
            $stmt = $conn->prepare("UPDATE purchase_orders SET lc_sharing_to_supplier_date = ?, updated_at = NOW() WHERE id = ?");
            $stmt->bind_param("si", $lc_sharing_to_supplier_date, $po_id);
        }
        if ($stmt->execute()) {
            $message = 'LC sharing date saved!';
            $messageType = 'success';
            if ($action === 'submit') {
                $conn->query("UPDATE purchase_orders SET status='lc_shared_supplier', updated_at=NOW() WHERE id=$po_id");
            }
        } else {
            $message = 'Error: ' . $stmt->error;
            $messageType = 'error';
        }
        $stmt->close();
    }
}

$selectedPoId = intval($_GET['po_id'] ?? 0);
$selectedPO = null;
if ($selectedPoId > 0) {
    $poResult = $conn->query("SELECT po.*, r.req_no, r.department, r.buyer FROM purchase_orders po LEFT JOIN requisitions r ON po.requisition_id = r.id WHERE po.id = $selectedPoId");
    if ($poResult) $selectedPO = $poResult->fetch_assoc();
}

// Get POs with LC transmitted (ready for this step)
$pendingPOs = [];
$pendingResult = $conn->query("
    SELECT po.*, r.req_no, r.department, COUNT(pi.id) as item_count, SUM(pi.total_amount) as total_amount
    FROM purchase_orders po
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    LEFT JOIN po_items pi ON po.id = pi.po_id
    WHERE po.lc_number IS NOT NULL AND po.lc_number != ''
      AND po.lc_sharing_to_supplier_date IS NULL
    GROUP BY po.id ORDER BY po.transmitted_lc_date DESC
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
    .badge-lc { background: #9b59b6; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .po-details { background: white; border: 2px solid #e67e22; border-radius: 8px; padding: 20px; }
    .detail-row { display: flex; gap: 20px; flex-wrap: wrap; margin-bottom: 15px; }
    .detail-item { flex: 1; min-width: 150px; }
    .detail-item label { font-size: 11px; color: #7f8c8d; display: block; }
    .detail-item span { font-weight: 600; }
    .form-box { background: #fef5e7; border: 2px solid #e67e22; border-radius: 8px; padding: 20px; margin-top: 20px; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 5px; font-weight: 600; }
    .form-group input, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; }
    .btn { padding: 12px 25px; border: none; border-radius: 5px; cursor: pointer; font-weight: 600; }
    .btn-success { background: #27ae60; color: white; }
    .btn-primary { background: #3498db; color: white; text-decoration: none; }
    .lc-info { background: #f3e8fd; border: 2px solid #9b59b6; border-radius: 8px; padding: 15px; margin-bottom: 15px; }
    .lc-info h4 { margin: 0 0 10px 0; color: #9b59b6; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>📦 Purchase - LC to Supplier</h1>
        <p style="color: #7f8c8d;">Step 8: Share LC with Supplier</p>
        
        <?php if ($message): ?><div class="alert <?php echo $messageType; ?>"><?php echo $message; ?></div><?php endif; ?>

        <div style="display: grid; grid-template-columns: 350px 1fr; gap: 20px;">
            <div>
                <h3>Pending POs</h3>
                <?php foreach ($pendingPOs as $po): ?>
                <div class="po-card <?php echo ($selectedPoId == $po['id']) ? 'active' : ''; ?>" onclick="location.href='08-purchase-lc-to-supplier.php?po_id=<?php echo $po['id']; ?>'">
                    <h4><?php echo htmlspecialchars($po['po_no']); ?> 
                        <?php echo $po['lc_sharing_to_supplier_date'] ? '<span class="badge-done">✓ Shared</span>' : '<span class="badge-pending">Pending</span>'; ?>
                    </h4>
                    <p><span class="badge-lc">LC: <?php echo htmlspecialchars($po['lc_number']); ?></span></p>
                    <p><strong>Req:</strong> <?php echo htmlspecialchars($po['req_no']); ?></p>
                    <p><strong>Supplier:</strong> <?php echo htmlspecialchars($po['supplier_name'] ?? 'N/A'); ?></p>
                    <p><strong>Amount:</strong> <?php echo formatCurrency($po['total_amount'] ?? 0, $po['currency'] ?? 'BDT'); ?></p>
                </div>
                <?php endforeach; ?>
                <?php if (empty($pendingPOs)): ?><p style="color: #7f8c8d;">No POs ready for this step.</p><?php endif; ?>
            </div>

            <div>
                <?php if ($selectedPO): ?>
                <div class="po-details">
                    <h3>PO: <?php echo htmlspecialchars($selectedPO['po_no']); ?></h3>
                    
                    <!-- LC Info Box -->
                    <div class="lc-info">
                        <h4>📄 LC Information</h4>
                        <div class="detail-row">
                            <div class="detail-item"><label>LC Number</label><span style="font-size: 18px; color: #9b59b6;"><?php echo htmlspecialchars($selectedPO['lc_number'] ?? 'N/A'); ?></span></div>
                            <div class="detail-item"><label>LC Opening Date</label><span><?php echo $selectedPO['lc_opening_date'] ? date('d-m-Y', strtotime($selectedPO['lc_opening_date'])) : 'N/A'; ?></span></div>
                            <div class="detail-item"><label>Transmitted to Purchase</label><span><?php echo $selectedPO['transmitted_lc_date'] ? date('d-m-Y', strtotime($selectedPO['transmitted_lc_date'])) : 'N/A'; ?></span></div>
                        </div>
                    </div>
                    
                    <div class="detail-row">
                        <div class="detail-item"><label>Requisition</label><span><?php echo htmlspecialchars($selectedPO['req_no']); ?></span></div>
                        <div class="detail-item"><label>Department</label><span><?php echo htmlspecialchars($selectedPO['department']); ?></span></div>
                        <div class="detail-item"><label>Supplier</label><span><?php echo htmlspecialchars($selectedPO['supplier_name'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Import Type</label><span><?php echo strtoupper($selectedPO['import_type'] ?? 'N/A'); ?></span></div>
                    </div>
                    <div class="detail-row">
                        <div class="detail-item"><label>PI Number</label><span><?php echo htmlspecialchars($selectedPO['pi_number'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Bank Submission</label><span><?php echo $selectedPO['bank_submission_date'] ? date('d-m-Y', strtotime($selectedPO['bank_submission_date'])) : 'N/A'; ?></span></div>
                        <div class="detail-item"><label>Clearing Date</label><span><?php echo $selectedPO['clearing_date'] ? date('d-m-Y', strtotime($selectedPO['clearing_date'])) : 'N/A'; ?></span></div>
                        <div class="detail-item"><label>Payment Type</label><span style="color: #9b59b6;"><?php
                            $pt = strtoupper($selectedPO['payment_type'] ?? 'N/A');
                            $lt = $selectedPO['lc_type'] ?? '';
                            echo $pt;
                            if ($lt) echo ' (' . ucfirst($lt) . ')';
                            if ($lt == 'deferred' && !empty($selectedPO['lc_deferred_days'])) echo ' - ' . $selectedPO['lc_deferred_days'] . ' days';
                        ?></span></div>
                        <?php if (!empty($selectedPO['lc_amount']) && floatval($selectedPO['lc_amount']) > 0): ?>
                        <div class="detail-item"><label>LC Amount</label><span style="color: #27ae60; font-size: 16px; font-weight: 700;"><?php echo formatCurrency($selectedPO['lc_amount'], $selectedPO['currency'] ?? 'BDT'); ?></span></div>
                        <?php endif; ?>
                    </div>

                    <div class="form-box">
                        <h4>📤 Share LC with Supplier</h4>
                        <form method="POST">
                            <input type="hidden" name="po_id" value="<?php echo $selectedPoId; ?>">
                            <div class="form-group">
                                <label>LC Sharing Date (to Supplier) *</label>
                                <input type="date" name="lc_sharing_to_supplier_date" value="<?php echo $selectedPO['lc_sharing_to_supplier_date'] ?? ''; ?>" required>
                                <small style="color: #7f8c8d;">Date LC shared from Purchase to Supplier</small>
                            </div>
                            <div class="form-group">
                                <label>Remarks / Notes</label>
                                <textarea name="lc_sharing_comment" rows="3" placeholder="Any comments, notes, or special instructions..."><?php echo htmlspecialchars($selectedPO['lc_sharing_comment'] ?? ''); ?></textarea>
                            </div>
                            <div style="display: flex; gap: 15px;">
                                <input type="hidden" name="save_data" value="1">
                                <button type="submit" name="action" value="save" class="btn" style="background:#6c757d;color:white;">💾 Save</button>
                                <button type="submit" name="action" value="submit" class="btn btn-success">✅ Submit →</button>
                                <?php if ($selectedPO['lc_sharing_to_supplier_date']): ?>
                                <a href="09-shipment.php?po_id=<?php echo $selectedPoId; ?>" class="btn btn-primary">Next: Shipment →</a>
                                <?php endif; ?>
                            </div>
                        </form>
                    </div>
                </div>
                <?php else: ?>
                <div style="text-align: center; padding: 50px; color: #7f8c8d;"><h3>👈 Select a PO</h3></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>
<?php include 'includes/footer.php'; ?>
