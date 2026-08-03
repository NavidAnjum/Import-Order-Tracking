<?php
/**
 * Step 5: Commercial Department - Feedback Submission to Bank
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
    $feedback_submission_date = !empty($_POST['feedback_submission_date']) ? $_POST['feedback_submission_date'] : null;
    $feedback_submission_comment = trim($_POST['feedback_submission_comment'] ?? '');

    if ($po_id > 0 && ($action === 'save' || $feedback_submission_date)) {
        $stmt = $conn->prepare("UPDATE purchase_orders SET feedback_submission_date = ?, feedback_submission_comment = ?, updated_at = NOW() WHERE id = ?");
        $stmt->bind_param("ssi", $feedback_submission_date, $feedback_submission_comment, $po_id);
        if ($stmt->execute()) {
            $message = 'Saved!';
            $messageType = 'success';
            if ($action === 'submit' && $feedback_submission_date) {
                $conn->query("UPDATE purchase_orders SET status='feedback_submitted', updated_at=NOW() WHERE id=$po_id");
                $message = 'Feedback submission date saved!';
            } elseif ($action === 'submit' && !$feedback_submission_date) {
                $message = 'Please enter the Feedback Submission Date to submit.';
                $messageType = 'error';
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

// Get POs with buyer feedback (ready for this step)
$pendingPOs = [];
$pendingResult = $conn->query("
    SELECT po.*, r.req_no, r.department, COUNT(pi.id) as item_count, SUM(pi.total_amount) as total_amount
    FROM purchase_orders po
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    LEFT JOIN po_items pi ON po.id = pi.po_id
    WHERE po.buyer_feedback_date IS NOT NULL AND po.feedback_submission_date IS NULL
    GROUP BY po.id ORDER BY po.buyer_feedback_date DESC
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
    
    .form-section { background: #f8f9fa; padding: 20px; border-radius: 8px; margin-bottom: 20px; }
    .form-section h3 { margin-top: 0; color: #2c3e50; border-bottom: 2px solid #3498db; padding-bottom: 10px; }
    .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 5px; font-weight: 600; color: #34495e; font-size: 13px; }
    .form-group input, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
    
    .btn { padding: 12px 25px; border: none; border-radius: 5px; cursor: pointer; font-size: 14px; font-weight: 600; }
    .btn-success { background: #27ae60; color: white; }
    .btn-primary { background: #3498db; color: white; text-decoration: none; }
    .btn:hover { opacity: 0.9; }
    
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
    
    .badge-done { background: #27ae60; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-pending { background: #ffc107; color: #000; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    
    .po-details { background: white; border: 2px solid #3498db; border-radius: 8px; padding: 20px; }
    .detail-row { display: flex; gap: 20px; flex-wrap: wrap; margin-bottom: 15px; }
    .detail-item { flex: 1; min-width: 150px; }
    .detail-item label { font-size: 11px; color: #7f8c8d; display: block; text-transform: uppercase; }
    .detail-item span { font-weight: 600; color: #2c3e50; }
    
    .feedback-form { background: #fff3cd; border: 2px solid #ffc107; border-radius: 8px; padding: 20px; margin-top: 20px; }
    .feedback-form h4 { margin: 0 0 15px 0; color: #856404; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>🏦 Commercial - Feedback Submission</h1>
        <p style="color: #7f8c8d;">Step 5: Submit feedback to bank</p>
        
        <?php if ($message): ?><div class="alert <?php echo $messageType; ?>"><?php echo $message; ?></div><?php endif; ?>

        <div style="display: grid; grid-template-columns: 350px 1fr; gap: 20px;">
            <div>
                <h3>Pending POs</h3>
                <?php foreach ($pendingPOs as $po): ?>
                <div class="po-card <?php echo ($selectedPoId == $po['id']) ? 'active' : ''; ?>" onclick="location.href='05-commercial-feedback-submission.php?po_id=<?php echo $po['id']; ?>'">
                    <div class="po-card-header">
                        <h4><?php echo htmlspecialchars($po['po_no']); ?></h4>
                        <?php echo $po['feedback_submission_date'] ? '<span class="badge-done">✓ Done</span>' : '<span class="badge-pending">Pending</span>'; ?>
                    </div>
                    <div class="po-card-body">
                        <p><strong>Req:</strong> <?php echo htmlspecialchars($po['req_no']); ?></p>
                        <p><strong>Buyer Feedback:</strong> <?php echo $po['buyer_feedback_date'] ? date('d-m-Y', strtotime($po['buyer_feedback_date'])) : 'N/A'; ?></p>
                        <p><strong>Amount:</strong> <?php echo formatCurrency($po['total_amount'] ?? 0, $po['currency'] ?? 'BDT'); ?></p>
                    </div>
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
                        <div class="detail-item"><label>Draft LC Shared</label><span><?php echo $selectedPO['draft_lc_sharing_date'] ? date('d-m-Y', strtotime($selectedPO['draft_lc_sharing_date'])) : 'N/A'; ?></span></div>
                        <div class="detail-item"><label>Buyer Feedback</label><span><?php echo $selectedPO['buyer_feedback_date'] ? date('d-m-Y', strtotime($selectedPO['buyer_feedback_date'])) : 'N/A'; ?></span></div>
                        <div class="detail-item"><label>Payment Type</label><span style="color: #9b59b6;"><?php
                            $pt = strtoupper($selectedPO['payment_type'] ?? 'N/A');
                            $lt = $selectedPO['lc_type'] ?? '';
                            echo $pt;
                            if ($lt) echo ' (' . ucfirst($lt) . ')';
                            if ($lt == 'deferred' && !empty($selectedPO['lc_deferred_days'])) echo ' - ' . $selectedPO['lc_deferred_days'] . ' days';
                        ?></span></div>
                    </div>

                    <div class="feedback-form">
                        <h4>📝 Feedback Submission to Bank</h4>
                        <form method="POST">
                            <input type="hidden" name="po_id" value="<?php echo $selectedPoId; ?>">
                            <div class="form-grid">
                                <div class="form-group">
                                    <label>Feedback Submission Date *</label>
                                    <input type="date" name="feedback_submission_date" value="<?php echo $selectedPO['feedback_submission_date'] ?? ''; ?>" id="feedback_submission_date">
                                    <small style="color: #7f8c8d;">Date feedback submitted from Commercial to Bank</small>
                                </div>
                            </div>
                            <div class="form-group">
                                <label>Comment</label>
                                <textarea name="feedback_submission_comment" rows="3" placeholder="Any comments..."><?php echo htmlspecialchars($selectedPO['feedback_submission_comment'] ?? ''); ?></textarea>
                            </div>
                            <div style="display: flex; gap: 15px;">
                                <input type="hidden" name="save_data" value="1">
                                <button type="submit" name="action" value="save" class="btn" style="background:#6c757d;color:white;">⏳ Waiting</button>
                                <button type="submit" name="action" value="submit" class="btn btn-success">✅ Submit →</button>
                                <?php if ($selectedPO['feedback_submission_date']): ?>
                                <a href="06-finance-clearing.php?po_id=<?php echo $selectedPoId; ?>" class="btn btn-primary">Next: Finance Clearing →</a>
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
<script>
document.querySelectorAll('button[name="action"]').forEach(function(btn) {
    btn.addEventListener('click', function() {
        var dateField = document.getElementById('feedback_submission_date');
        if (this.value === 'submit' && !dateField.value) {
            alert('Please enter the Feedback Submission Date before submitting.');
            dateField.focus();
            event.preventDefault();
        }
    });
});
</script>
<?php include 'includes/footer.php'; ?>
