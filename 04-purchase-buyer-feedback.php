<?php
/**
 * Step 4: Purchase Department - Buyer Feedback
 * After Commercial submits to bank, Purchase records buyer feedback
 */
require_once 'auth/session.php';
requirePageAccess(__FILE__);

$conn = getDBConnection();
$user = getCurrentUser();
$message = '';
$messageType = '';



// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_feedback'])) {
    $po_id = intval($_POST['po_id'] ?? 0);
    $action = trim($_POST['action'] ?? 'submit');
    $buyer_feedback_date = !empty($_POST['buyer_feedback_date']) ? $_POST['buyer_feedback_date'] : null;
    $buyer_feedback_remarks = trim($_POST['buyer_feedback_remarks'] ?? '');

    if ($po_id > 0) {
        $stmt = $conn->prepare("UPDATE purchase_orders SET
            buyer_feedback_date = ?, buyer_feedback_remarks = ?,
            updated_at = NOW() WHERE id = ?");
        $stmt->bind_param("ssi", $buyer_feedback_date, $buyer_feedback_remarks, $po_id);

        if ($stmt->execute()) {
            $message = 'Buyer feedback saved successfully!';
            $messageType = 'success';
            if ($action === 'submit') {
                $conn->query("UPDATE purchase_orders SET status='buyer_feedback_received', updated_at=NOW() WHERE id=$po_id");
            }
        } else {
            $message = 'Error: ' . $stmt->error;
            $messageType = 'error';
        }
        $stmt->close();
    }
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

// Get all POs submitted to bank (ready for buyer feedback)
$pendingPOs = [];
$pendingResult = $conn->query("
    SELECT po.*, r.req_no, r.department, r.buyer,
           COUNT(pi.id) as item_count, SUM(pi.total_amount) as total_amount
    FROM purchase_orders po
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    LEFT JOIN po_items pi ON po.id = pi.po_id
    WHERE po.bank_submission_date IS NOT NULL AND po.buyer_feedback_date IS NULL
    GROUP BY po.id
    ORDER BY po.bank_submission_date DESC
");
if ($pendingResult) {
    while ($row = $pendingResult->fetch_assoc()) {
        $pendingPOs[] = $row;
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
    
    .form-section { background: #f8f9fa; padding: 20px; border-radius: 8px; margin-bottom: 20px; }
    .form-section h3 { margin-top: 0; color: #2c3e50; border-bottom: 2px solid #3498db; padding-bottom: 10px; }
    .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 5px; font-weight: 600; color: #34495e; font-size: 13px; }
    .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
    
    .btn { padding: 12px 25px; border: none; border-radius: 5px; cursor: pointer; font-size: 14px; font-weight: 600; }
    .btn-success { background: #27ae60; color: white; }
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
    
    /* Badges */
    .badge { padding: 5px 12px; border-radius: 20px; font-size: 11px; font-weight: 600; }
    .badge-im4 { background: #3498db; color: white; }
    .badge-im7 { background: #9b59b6; color: white; }
    .badge-btma { background: #f39c12; color: white; }
    .badge-local { background: #27ae60; color: white; }
    .badge-done { background: #27ae60; color: white; }
    .badge-pending { background: #ffc107; color: #000; }
    
    /* PO Details */
    .po-details { background: white; border: 2px solid #3498db; border-radius: 8px; padding: 20px; }
    .po-details h3 { margin-top: 0; color: #2c3e50; }
    .detail-row { display: flex; gap: 30px; flex-wrap: wrap; margin-bottom: 15px; }
    .detail-item { flex: 1; min-width: 150px; }
    .detail-item label { display: block; font-size: 11px; color: #7f8c8d; text-transform: uppercase; }
    .detail-item span { font-size: 15px; font-weight: 600; color: #2c3e50; }
    
    /* Items Table */
    .items-table { width: 100%; border-collapse: collapse; font-size: 13px; margin-top: 15px; }
    .items-table th { background: #2c3e50; color: white; padding: 12px; text-align: left; }
    .items-table td { padding: 10px; border: 1px solid #ddd; }
    .items-table tr:nth-child(even) { background: #f9f9f9; }
    
    /* Feedback Form */
    .feedback-form { background: #fff3cd; border: 2px solid #ffc107; border-radius: 8px; padding: 20px; margin-top: 20px; }
    .feedback-form h4 { margin: 0 0 15px 0; color: #856404; }
    
    /* Timeline */
    .timeline { margin-top: 20px; padding: 15px; background: #f8f9fa; border-radius: 8px; }
    .timeline h4 { margin: 0 0 15px 0; }
    .timeline-item { display: flex; gap: 15px; margin-bottom: 12px; }
    .timeline-dot { width: 12px; height: 12px; border-radius: 50%; background: #ddd; margin-top: 5px; flex-shrink: 0; }
    .timeline-dot.completed { background: #27ae60; }
    .timeline-dot.current { background: #ffc107; animation: pulse 1.5s infinite; }
    @keyframes pulse { 0%, 100% { transform: scale(1); } 50% { transform: scale(1.3); } }
    .timeline-content { flex: 1; }
    .timeline-content strong { display: block; color: #2c3e50; font-size: 13px; }
    .timeline-content small { color: #7f8c8d; font-size: 12px; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>📦 Purchase Department - Buyer Feedback</h1>
        <p style="color: #7f8c8d; margin-bottom: 20px;">Record buyer feedback after bank submission</p>
        
        <?php if ($message): ?>
            <div class="alert <?php echo $messageType; ?>"><?php echo htmlspecialchars($message); ?></div>
        <?php endif; ?>

        <div style="display: grid; grid-template-columns: 350px 1fr; gap: 20px;">
            <!-- PO List -->
            <div>
                <h3 style="margin-top: 0;">Pending POs</h3>
                <?php if (!empty($pendingPOs)): ?>
                    <?php foreach ($pendingPOs as $po): ?>
                    <div class="po-card <?php echo ($selectedPoId == $po['id']) ? 'active' : ''; ?>" 
                         onclick="window.location.href='04-purchase-buyer-feedback.php?po_id=<?php echo $po['id']; ?>'">
                        <div class="po-card-header">
                            <h4><?php echo htmlspecialchars($po['po_no']); ?></h4>
                            <?php if ($po['buyer_feedback_date']): ?>
                            <span class="badge badge-done">✓ Feedback Done</span>
                            <?php else: ?>
                            <span class="badge badge-pending">Pending</span>
                            <?php endif; ?>
                        </div>
                        <div class="po-card-body">
                            <p><strong>Req:</strong> <?php echo htmlspecialchars($po['req_no']); ?></p>
                            <p><strong>Buyer:</strong> <?php echo htmlspecialchars($po['buyer'] ?? 'N/A'); ?></p>
                            <p><strong>Bank Submitted:</strong> <?php echo $po['bank_submission_date'] ? date('d-m-Y', strtotime($po['bank_submission_date'])) : 'N/A'; ?></p>
                            <p><strong>Amount:</strong> <?php echo formatCurrency($po['total_amount'] ?? 0, $po['currency'] ?? 'BDT'); ?></p>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p style="color: #7f8c8d; font-style: italic;">No POs submitted to bank yet.</p>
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
                            <label>Buyer</label>
                            <span><?php echo htmlspecialchars($selectedPO['buyer'] ?? 'N/A'); ?></span>
                        </div>
                        <div class="detail-item">
                            <label>Supplier</label>
                            <span><?php echo htmlspecialchars($selectedPO['supplier_name'] ?? 'N/A'); ?></span>
                        </div>
                    </div>
                    
                    <div class="detail-row">
                        <div class="detail-item">
                            <label>PI Number</label>
                            <span><?php echo htmlspecialchars($selectedPO['pi_number'] ?? 'N/A'); ?></span>
                        </div>
                        <div class="detail-item">
                            <label>Import Type</label>
                            <span class="badge badge-<?php echo $selectedPO['import_type'] ?? 'im4'; ?>">
                                <?php echo strtoupper($selectedPO['import_type'] ?? 'N/A'); ?>
                            </span>
                        </div>
                        <div class="detail-item">
                            <label>Bank Submission</label>
                            <span><?php echo $selectedPO['bank_submission_date'] ? date('d-m-Y', strtotime($selectedPO['bank_submission_date'])) : 'N/A'; ?></span>
                        </div>
                        <div class="detail-item">
                            <label>Draft LC Shared</label>
                            <span><?php echo $selectedPO['draft_lc_sharing_date'] ? date('d-m-Y', strtotime($selectedPO['draft_lc_sharing_date'])) : 'N/A'; ?></span>
                        </div>
                        <div class="detail-item">
                            <label>Payment Type</label>
                            <span style="color: #9b59b6;"><?php
                                $pt = strtoupper($selectedPO['payment_type'] ?? 'N/A');
                                $lt = $selectedPO['lc_type'] ?? '';
                                echo $pt;
                                if ($lt) echo ' (' . ucfirst($lt) . ')';
                                if ($lt == 'deferred' && !empty($selectedPO['lc_deferred_days'])) echo ' - ' . $selectedPO['lc_deferred_days'] . ' days';
                            ?></span>
                        </div>
                    </div>

                    <!-- Timeline -->
                    <div class="timeline">
                        <h4>📍 Progress Timeline</h4>
                        <div class="timeline-item">
                            <div class="timeline-dot completed"></div>
                            <div class="timeline-content">
                                <strong>1. Requisition</strong>
                                <small><?php echo htmlspecialchars($selectedPO['req_no']); ?></small>
                            </div>
                        </div>
                        <div class="timeline-item">
                            <div class="timeline-dot completed"></div>
                            <div class="timeline-content">
                                <strong>2. PO Created</strong>
                                <small><?php echo $selectedPO['po_date'] ? date('d-m-Y', strtotime($selectedPO['po_date'])) : ''; ?></small>
                            </div>
                        </div>
                        <div class="timeline-item">
                            <div class="timeline-dot completed"></div>
                            <div class="timeline-content">
                                <strong>2.5. Bond Approved</strong>
                                <small><?php echo $selectedPO['bond_approval_date'] ? date('d-m-Y', strtotime($selectedPO['bond_approval_date'])) : ''; ?> - <?php echo strtoupper($selectedPO['import_type'] ?? ''); ?></small>
                            </div>
                        </div>
                        <div class="timeline-item">
                            <div class="timeline-dot completed"></div>
                            <div class="timeline-content">
                                <strong>3. Bank Submission</strong>
                                <small><?php echo $selectedPO['bank_submission_date'] ? date('d-m-Y', strtotime($selectedPO['bank_submission_date'])) : ''; ?></small>
                            </div>
                        </div>
                        <div class="timeline-item">
                            <div class="timeline-dot <?php echo $selectedPO['buyer_feedback_date'] ? 'completed' : 'current'; ?>"></div>
                            <div class="timeline-content">
                                <strong>4. Buyer Feedback</strong>
                                <small><?php echo $selectedPO['buyer_feedback_date'] ? date('d-m-Y', strtotime($selectedPO['buyer_feedback_date'])) : 'Waiting...'; ?></small>
                            </div>
                        </div>
                        <div class="timeline-item">
                            <div class="timeline-dot"></div>
                            <div class="timeline-content">
                                <strong>5. Commercial Feedback Submission</strong>
                                <small>Next step...</small>
                            </div>
                        </div>
                    </div>

                    <!-- Items Table -->
                    <h4 style="margin-top: 20px;">PO Items</h4>
                    <table class="items-table">
                        <thead>
                            <tr>
                                <th>Item Code</th>
                                <th>Item Name</th>
                                <th>Ordered Qty</th>
                                <th>Unit Price</th>
                                <th>Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php 
                            $grandTotal = 0;
                            foreach ($poItems as $item): 
                                $grandTotal += $item['total_amount'];
                            ?>
                            <tr>
                                <td><code><?php echo htmlspecialchars($item['item_code']); ?></code></td>
                                <td><?php echo htmlspecialchars($item['item_name']); ?></td>
                                <td style="text-align: right;"><?php echo number_format($item['ordered_qty'], 2); ?></td>
                                <td style="text-align: right;"><?php echo formatCurrency($item['unit_price'], $selectedPO['currency'] ?? 'BDT'); ?></td>
                                <td style="text-align: right; font-weight: 600;"><?php echo formatCurrency($item['total_amount'], $selectedPO['currency'] ?? 'BDT'); ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr style="background: #2c3e50; color: white;">
                                <td colspan="4" style="text-align: right; font-weight: 600;">Grand Total:</td>
                                <td style="text-align: right; font-weight: 600;"><?php echo formatCurrency($grandTotal, $selectedPO['currency'] ?? 'BDT'); ?></td>
                            </tr>
                        </tfoot>
                    </table>

                    <!-- Feedback Form -->
                    <div class="feedback-form">
                        <h4>📝 Buyer Feedback</h4>
                        <form method="POST" action="">
                            <input type="hidden" name="po_id" value="<?php echo $selectedPoId; ?>">
                            
                            <div class="form-grid">
                                <div class="form-group">
                                    <label>Buyer Feedback Date *</label>
                                    <input type="date" name="buyer_feedback_date" 
                                           value="<?php echo $selectedPO['buyer_feedback_date'] ?? ''; ?>" required>
                                    <small style="color: #7f8c8d;">Date feedback received from buyer</small>
                                </div>
                            </div>
                            
                            <div class="form-group">
                                <label>Feedback Remarks / Notes</label>
                                <textarea name="buyer_feedback_remarks" rows="3" placeholder="Any feedback details, changes requested, etc..."><?php echo htmlspecialchars($selectedPO['buyer_feedback_remarks'] ?? ''); ?></textarea>
                            </div>
                            
                            <div style="display: flex; gap: 15px; margin-top: 15px;">
                                <input type="hidden" name="save_feedback" value="1">
                                <button type="submit" name="action" value="save" class="btn" style="background:#6c757d;color:white;">💾 Save</button>
                                <button type="submit" name="action" value="submit" class="btn btn-success">✅ Submit →</button>
                                <?php if ($selectedPO['buyer_feedback_date']): ?>
                                <a href="05-commercial-feedback-submission.php?po_id=<?php echo $selectedPoId; ?>" class="btn btn-primary" style="text-decoration: none;">
                                    Next: Commercial Feedback →
                                </a>
                                <?php endif; ?>
                            </div>
                        </form>
                    </div>
                </div>
                <?php else: ?>
                <div style="text-align: center; padding: 50px; color: #7f8c8d;">
                    <h3>👈 Select a PO from the list</h3>
                    <p>Click on any PO to record buyer feedback</p>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>

<?php include 'includes/footer.php'; ?>
