<?php
/**
 * Step 10: Commercial Department - Original Documents
 */
require_once 'auth/session.php';
requirePageAccess(__FILE__);

$conn = getDBConnection();
$message = '';
$messageType = '';

// Ensure commercial_docs_comment column exists
$conn->query("ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS commercial_docs_comment TEXT NULL");

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_data'])) {
    $po_id = intval($_POST['po_id'] ?? 0);
    $original_doc_receiving_date = !empty($_POST['original_doc_receiving_date']) ? $_POST['original_doc_receiving_date'] : null;
    $original_doc_collection_date = !empty($_POST['original_doc_collection_date']) ? $_POST['original_doc_collection_date'] : null;
    $doc_shared_to_logistics_date = !empty($_POST['doc_shared_to_logistics_date']) ? $_POST['doc_shared_to_logistics_date'] : null;
    $commercial_docs_comment = trim($_POST['commercial_docs_comment'] ?? '');

    if ($po_id > 0) {
        $stmt = $conn->prepare("UPDATE purchase_orders SET
            original_doc_receiving_date = ?, original_doc_collection_date = ?, doc_shared_to_logistics_date = ?,
            commercial_docs_comment = ?,
            status = 'docs_received', updated_at = NOW() WHERE id = ?");
        $stmt->bind_param("ssssi", $original_doc_receiving_date, $original_doc_collection_date, $doc_shared_to_logistics_date, $commercial_docs_comment, $po_id);
        if ($stmt->execute()) {
            $message = 'Document details saved!';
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

    $finRes = $conn->query("SELECT amount_date FROM finance_shipment_amounts WHERE po_id = $selectedPoId");
    $finRow = $finRes ? $finRes->fetch_assoc() : null;
    if (!$finRow || empty($finRow['amount_date'])) {
        header('Location: 09-5-finance-amount.php?po_id=' . $selectedPoId);
        exit();
    }
}

// Get POs with BL number (shipment done)
$pendingPOs = [];
$pendingResult = $conn->query("
    SELECT po.*, r.req_no, r.department, SUM(pi.total_amount) as total_amount
    FROM purchase_orders po
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    LEFT JOIN po_items pi ON po.id = pi.po_id
    LEFT JOIN finance_shipment_amounts f ON f.po_id = po.id
    WHERE f.amount_date IS NOT NULL
    GROUP BY po.id ORDER BY po.ship_on_board_date DESC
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
    .po-details { background: white; border: 2px solid #17a2b8; border-radius: 8px; padding: 20px; }
    .detail-row { display: flex; gap: 20px; flex-wrap: wrap; margin-bottom: 15px; }
    .detail-item { flex: 1; min-width: 150px; }
    .detail-item label { font-size: 11px; color: #7f8c8d; display: block; }
    .detail-item span { font-weight: 600; }
    .form-box { background: #d1ecf1; border: 2px solid #17a2b8; border-radius: 8px; padding: 20px; margin-top: 20px; }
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
        <h1>📄 Commercial - Original Documents</h1>
        <p style="color: #7f8c8d;">Step 10: Track original document flow from bank</p>
        
        <?php if ($message): ?><div class="alert <?php echo $messageType; ?>"><?php echo $message; ?></div><?php endif; ?>

        <div style="display: grid; grid-template-columns: 350px 1fr; gap: 20px;">
            <div>
                <h3>Shipped POs</h3>
                <?php foreach ($pendingPOs as $po): ?>
                <div class="po-card <?php echo ($selectedPoId == $po['id']) ? 'active' : ''; ?>" onclick="location.href='10-commercial-docs.php?po_id=<?php echo $po['id']; ?>'">
                    <h4><?php echo htmlspecialchars($po['po_no']); ?> 
                        <?php echo $po['doc_shared_to_logistics_date'] ? '<span class="badge-done">✓ Done</span>' : '<span class="badge-pending">Pending</span>'; ?>
                    </h4>
                    <p><strong>BL:</strong> <?php echo htmlspecialchars($po['bl_number'] ?? ''); ?></p>
                    <p><strong>Ship on Board:</strong> <?php echo $po['ship_on_board_date'] ? date('d-m-Y', strtotime($po['ship_on_board_date'])) : 'N/A'; ?></p>
                    <p><strong>Container:</strong> <?php echo strtoupper($po['container_type'] ?? 'N/A'); ?></p>
                </div>
                <?php endforeach; ?>
                <?php if (empty($pendingPOs)): ?><p style="color: #7f8c8d;">No POs ready.</p><?php endif; ?>
            </div>

            <div>
                <?php if ($selectedPO): ?>
                <div class="po-details">
                    <h3>PO: <?php echo htmlspecialchars($selectedPO['po_no']); ?></h3>
                    <div class="detail-row">
                        <div class="detail-item"><label>BL Number</label><span style="color: #e67e22;"><?php echo htmlspecialchars($selectedPO['bl_number']); ?></span></div>
                        <div class="detail-item"><label>LC Number</label><span><?php echo htmlspecialchars($selectedPO['lc_number'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Container Type</label><span><?php echo strtoupper($selectedPO['container_type'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Ship on Board</label><span><?php echo $selectedPO['ship_on_board_date'] ? date('d-m-Y', strtotime($selectedPO['ship_on_board_date'])) : 'N/A'; ?></span></div>
                    </div>

                    <form method="POST">
                        <input type="hidden" name="po_id" value="<?php echo $selectedPoId; ?>">
                        
                        <div class="form-box">
                            <h4>📋 Original Document Tracking</h4>
                            <div class="form-grid">
                                <div class="form-group">
                                    <label>Original Doc Receiving Date</label>
                                    <input type="date" name="original_doc_receiving_date" value="<?php echo $selectedPO['original_doc_receiving_date'] ?? ''; ?>">
                                    <small style="color: #0c5460;">Bank receives from supplier's bank</small>
                                </div>
                                <div class="form-group">
                                    <label>Original Doc Collection Date</label>
                                    <input type="date" name="original_doc_collection_date" value="<?php echo $selectedPO['original_doc_collection_date'] ?? ''; ?>">
                                    <small style="color: #0c5460;">Commercial collects from bank</small>
                                </div>
                                <div class="form-group">
                                    <label>Doc Shared to Logistics Date</label>
                                    <input type="date" name="doc_shared_to_logistics_date" value="<?php echo $selectedPO['doc_shared_to_logistics_date'] ?? ''; ?>">
                                    <small style="color: #0c5460;">Forwarded to Logistics Dept</small>
                                </div>
                            </div>
                            <div class="form-group" style="margin-top: 15px;">
                                <label>Comment / Remarks</label>
                                <textarea name="commercial_docs_comment" rows="3" style="width:100%; padding:10px; border:1px solid #ddd; border-radius:5px; font-family:inherit; font-size:14px;" placeholder="Add any notes or comments..."><?php echo htmlspecialchars($selectedPO['commercial_docs_comment'] ?? ''); ?></textarea>
                            </div>
                        </div>

                        <div style="display: flex; gap: 15px; margin-top: 20px;">
                            <button type="submit" name="save_data" class="btn btn-success">💾 Save</button>
                            <?php if ($selectedPO['doc_shared_to_logistics_date']): ?>
                            <a href="11-logistics-cnf.php?po_id=<?php echo $selectedPoId; ?>" class="btn btn-primary">Next: Logistics CNF →</a>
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