<?php
/**
 * Step 11: Logistics Department - CNF Agent
 */
require_once 'auth/session.php';
requirePageAccess(__FILE__);

$conn = getDBConnection();
$message = '';
$messageType = '';

// Ensure cnf_comment column exists
$conn->query("ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS cnf_comment TEXT NULL");

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_data'])) {
    $po_id = intval($_POST['po_id'] ?? 0);
    $doc_sent_to_cnf_date = !empty($_POST['doc_sent_to_cnf_date']) ? $_POST['doc_sent_to_cnf_date'] : null;
    $cnf_agent_name = trim($_POST['cnf_agent_name'] ?? '');
    $cnf_advance_amount = floatval($_POST['cnf_advance_amount'] ?? 0);
    $cnf_comment = trim($_POST['cnf_comment'] ?? '');

    if ($po_id > 0) {
        $stmt = $conn->prepare("UPDATE purchase_orders SET
            doc_sent_to_cnf_date = ?, cnf_agent_name = ?, cnf_advance_amount = ?, cnf_comment = ?,
            status = 'cnf_processing', updated_at = NOW() WHERE id = ?");
        $stmt->bind_param("ssdsi", $doc_sent_to_cnf_date, $cnf_agent_name, $cnf_advance_amount, $cnf_comment, $po_id);
        if ($stmt->execute()) {
            $message = 'CNF details saved!';
            $messageType = 'success';
        }
        $stmt->close();
    }
}

$selectedPoId = intval($_GET['po_id'] ?? 0);
$selectedPO = null;
if ($selectedPoId > 0) {
    $poResult = $conn->query("SELECT po.*, r.req_no, r.department FROM purchase_orders po LEFT JOIN requisitions r ON po.requisition_id = r.id WHERE po.id = $selectedPoId");
    if ($poResult) $selectedPO = $poResult->fetch_assoc();
}

// Get POs with docs shared to logistics
$pendingPOs = [];
$pendingResult = $conn->query("
    SELECT po.*, r.req_no, r.department
    FROM purchase_orders po
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    WHERE po.doc_shared_to_logistics_date IS NOT NULL
    ORDER BY po.doc_shared_to_logistics_date DESC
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
    .po-card:hover { border-color: #3498db; }
    .po-card.active { border-color: #27ae60; background: #f0fff4; }
    .po-card h4 { margin: 0 0 10px 0; }
    .po-card p { margin: 5px 0; font-size: 13px; color: #7f8c8d; }
    .badge-done { background: #27ae60; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-pending { background: #ffc107; color: #000; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .po-details { background: white; border: 2px solid #6c757d; border-radius: 8px; padding: 20px; }
    .detail-row { display: flex; gap: 20px; flex-wrap: wrap; margin-bottom: 15px; }
    .detail-item { flex: 1; min-width: 150px; }
    .detail-item label { font-size: 11px; color: #7f8c8d; display: block; }
    .detail-item span { font-weight: 600; }
    .form-box { background: #e9ecef; border: 2px solid #6c757d; border-radius: 8px; padding: 20px; margin-top: 20px; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 5px; font-weight: 600; font-size: 13px; }
    .form-group input { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; }
    .form-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 15px; }
    .btn { padding: 12px 25px; border: none; border-radius: 5px; cursor: pointer; font-weight: 600; }
    .btn-success { background: #27ae60; color: white; }
    .btn-primary { background: #3498db; color: white; text-decoration: none; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>🚚 Logistics - CNF Agent</h1>
        <p style="color: #7f8c8d;">Step 11: Send documents to CNF Agent</p>
        
        <?php if ($message): ?><div class="alert <?php echo $messageType; ?>"><?php echo $message; ?></div><?php endif; ?>

        <div style="display: grid; grid-template-columns: 350px 1fr; gap: 20px;">
            <div>
                <h3>POs with Docs</h3>
                <?php foreach ($pendingPOs as $po): ?>
                <div class="po-card <?php echo ($selectedPoId == $po['id']) ? 'active' : ''; ?>" onclick="location.href='11-logistics-cnf.php?po_id=<?php echo $po['id']; ?>'">
                    <h4><?php echo htmlspecialchars($po['po_no']); ?> 
                        <?php echo $po['cnf_agent_name'] ? '<span class="badge-done">✓ '.$po['cnf_agent_name'].'</span>' : '<span class="badge-pending">Pending</span>'; ?>
                    </h4>
                    <p><strong>BL:</strong> <?php echo htmlspecialchars($po['bl_number'] ?? 'N/A'); ?></p>
                    <p><strong>Container:</strong> <?php echo strtoupper($po['container_type'] ?? 'N/A'); ?></p>
                    <p><strong>Docs Received:</strong> <?php echo $po['doc_shared_to_logistics_date'] ? date('d-m-Y', strtotime($po['doc_shared_to_logistics_date'])) : 'N/A'; ?></p>
                </div>
                <?php endforeach; ?>
                <?php if (empty($pendingPOs)): ?><p style="color: #7f8c8d;">No POs ready.</p><?php endif; ?>
            </div>

            <div>
                <?php if ($selectedPO): ?>
                <div class="po-details">
                    <h3>PO: <?php echo htmlspecialchars($selectedPO['po_no']); ?></h3>
                    <div class="detail-row">
                        <div class="detail-item"><label>BL Number</label><span><?php echo htmlspecialchars($selectedPO['bl_number'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>LC Number</label><span><?php echo htmlspecialchars($selectedPO['lc_number'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Container Type</label><span><?php echo strtoupper($selectedPO['container_type'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Docs Received</label><span><?php echo $selectedPO['doc_shared_to_logistics_date'] ? date('d-m-Y', strtotime($selectedPO['doc_shared_to_logistics_date'])) : 'N/A'; ?></span></div>
                    </div>

                    <form method="POST">
                        <input type="hidden" name="po_id" value="<?php echo $selectedPoId; ?>">
                        
                        <div class="form-box">
                            <h4>📋 CNF Agent Details</h4>
                            <div class="form-grid">
                                <div class="form-group">
                                    <label>Document Sent to CNF Date</label>
                                    <input type="date" name="doc_sent_to_cnf_date" value="<?php echo $selectedPO['doc_sent_to_cnf_date'] ?? ''; ?>">
                                </div>
                                <div class="form-group">
                                    <label>CNF Agent Name</label>
                                    <input type="text" name="cnf_agent_name" value="<?php echo htmlspecialchars($selectedPO['cnf_agent_name'] ?? ''); ?>" placeholder="Enter CNF agent name">
                                </div>
                                <div class="form-group">
                                    <label>Advance Amount (৳)</label>
                                    <input type="number" name="cnf_advance_amount" value="<?php echo $selectedPO['cnf_advance_amount'] ?? ''; ?>" step="0.01" placeholder="CNF advance">
                                </div>
                            </div>
                            <div class="form-group" style="margin-top: 15px;">
                                <label>Comment / Remarks</label>
                                <textarea name="cnf_comment" rows="3" style="width:100%; padding:10px; border:1px solid #ddd; border-radius:5px; font-family:inherit; font-size:14px;" placeholder="Add any notes or comments..."><?php echo htmlspecialchars($selectedPO['cnf_comment'] ?? ''); ?></textarea>
                            </div>
                        </div>

                        <div style="display: flex; gap: 15px; margin-top: 20px;">
                            <button type="submit" name="save_data" class="btn btn-success">💾 Save</button>
                            <?php if ($selectedPO['cnf_agent_name']): ?>
                            <a href="12-logistics-coordination.php?po_id=<?php echo $selectedPoId; ?>" class="btn btn-primary">Next: Logistics Coordination →</a>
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