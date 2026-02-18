<?php
/**
 * Step 6: Finance Department - Clearing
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

$hasFinanceComment = columnExists($conn, 'purchase_orders', 'finance_comment');

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_data'])) {
    $po_id = intval($_POST['po_id'] ?? 0);
    $clearing_date = date('Y-m-d'); // Auto system date
    $money_available = isset($_POST['funds_available']) ? 'available' : null;
    $finance_comment = trim($_POST['finance_comment'] ?? '');

    if ($po_id > 0) {
        $newStatus = ($money_available === 'available') ? 'finance_cleared' : 'finance_pending';
        $stmt = $conn->prepare("UPDATE purchase_orders SET clearing_date = ?, money_available = ?, finance_comment = ?, status = ?, updated_at = NOW() WHERE id = ?");
        if ($stmt) {
            $stmt->bind_param("ssssi", $clearing_date, $money_available, $finance_comment, $newStatus, $po_id);
        }
        if ($stmt && $stmt->execute()) {
            $message = 'Finance clearing saved!';
            $messageType = 'success';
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

// Get POs ready for finance clearing (feedback submitted OR already pending in finance)
$pendingPOs = [];
$pendingResult = $conn->query("
    SELECT po.*, r.req_no, r.department, COUNT(pi.id) as item_count, SUM(pi.total_amount) as total_amount
    FROM purchase_orders po
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    LEFT JOIN po_items pi ON po.id = pi.po_id
    WHERE (po.feedback_submission_date IS NOT NULL OR po.status = 'finance_pending')
      AND (po.money_available IS NULL OR po.money_available != 'available')
    GROUP BY po.id ORDER BY po.feedback_submission_date DESC
");
if ($pendingResult) { while ($row = $pendingResult->fetch_assoc()) { $pendingPOs[] = $row; } }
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
        <h1>💰 Finance Department - Clearing</h1>
        <p style="color: #7f8c8d;">Step 6: Record clearing date and fund availability</p>
        
        <?php if ($message): ?><div class="alert <?php echo $messageType; ?>"><?php echo $message; ?></div><?php endif; ?>

        <div style="display: grid; grid-template-columns: 350px 1fr; gap: 20px;">
            <div>
                <h3>Pending POs</h3>
                <?php foreach ($pendingPOs as $po): ?>
                <div class="po-card <?php echo ($selectedPoId == $po['id']) ? 'active' : ''; ?>" onclick="location.href='06-finance-clearing.php?po_id=<?php echo $po['id']; ?>'">
                    <h4><?php echo htmlspecialchars($po['po_no']); ?> 
                        <?php echo (($po['money_available'] ?? '') === 'available') ? '<span class="badge-done">✓ Cleared</span>' : '<span class="badge-pending">Pending</span>'; ?>
                    </h4>
                    <p><strong>Req:</strong> <?php echo htmlspecialchars($po['req_no']); ?></p>
                    <p><strong>Feedback Submitted:</strong> <?php echo $po['feedback_submission_date'] ? date('d-m-Y', strtotime($po['feedback_submission_date'])) : 'N/A'; ?></p>
                    <p><strong>Amount:</strong> ৳<?php echo number_format($po['total_amount'] ?? 0, 2); ?></p>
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
                    </div>
                    <div class="detail-row">
                        <div class="detail-item"><label>Bank Submission</label><span><?php echo $selectedPO['bank_submission_date'] ? date('d-m-Y', strtotime($selectedPO['bank_submission_date'])) : 'N/A'; ?></span></div>
                        <div class="detail-item"><label>Buyer Feedback</label><span><?php echo $selectedPO['buyer_feedback_date'] ? date('d-m-Y', strtotime($selectedPO['buyer_feedback_date'])) : 'N/A'; ?></span></div>
                        <div class="detail-item"><label>Feedback Submitted</label><span><?php echo $selectedPO['feedback_submission_date'] ? date('d-m-Y', strtotime($selectedPO['feedback_submission_date'])) : 'N/A'; ?></span></div>
                        <div class="detail-item"><label>Payment Type</label><span style="color: #9b59b6;"><?php
                            $pt = strtoupper($selectedPO['payment_type'] ?? 'N/A');
                            $lt = $selectedPO['lc_type'] ?? '';
                            echo $pt;
                            if ($lt) echo ' (' . ucfirst($lt) . ')';
                            if ($lt == 'deferred' && !empty($selectedPO['lc_deferred_days'])) echo ' - ' . $selectedPO['lc_deferred_days'] . ' days';
                        ?></span></div>
                    </div>

                    <div class="form-box">
                        <h4>💵 Finance Clearing Details</h4>
                        <form method="POST">
                            <input type="hidden" name="po_id" value="<?php echo $selectedPoId; ?>">
                            <div class="form-group" style="margin-bottom:15px;">
                                <label style="display:flex; align-items:center; gap:10px; cursor:pointer; font-size:15px;">
                                    <input type="checkbox" name="funds_available" value="1"
                                           <?php echo (($selectedPO['money_available'] ?? '') === 'available') ? 'checked' : ''; ?>
                                           style="width:20px; height:20px; cursor:pointer;">
                                    Is funds available to collect document from bank?
                                </label>
                            </div>
                            <?php if (!empty($selectedPO['clearing_date'])): ?>
                            <div class="form-group" style="margin-bottom:15px;">
                                <label>Clearing Date</label>
                                <input type="text" value="<?php echo date('d-m-Y', strtotime($selectedPO['clearing_date'])); ?>" disabled style="background:#e9ecef; width:200px;">
                            </div>
                            <?php endif; ?>
                            <div class="form-group">
                                <label>Remarks / Notes</label>
                                <textarea name="finance_comment" rows="3" placeholder="Any remarks or notes..."><?php echo htmlspecialchars($selectedPO['finance_comment'] ?? ''); ?></textarea>
                            </div>
                            <div style="display: flex; gap: 15px;">
                                <button type="submit" name="save_data" class="btn btn-success">💾 Save</button>
                                <?php if (!empty($selectedPO['clearing_date'])): ?>
                                <a href="07-commercial-transmitted-lc.php?po_id=<?php echo $selectedPoId; ?>" class="btn btn-primary" style="text-decoration:none;">Next: Transmitted LC →</a>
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

