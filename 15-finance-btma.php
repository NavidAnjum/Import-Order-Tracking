<?php
/**
 * Step 15: Finance Department - BTMA Money Availability
 */
require_once 'auth/session.php';
requirePageAccess(__FILE__);

$conn = getDBConnection();
$message = '';
$messageType = '';

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_data'])) {
    $po_id = intval($_POST['po_id'] ?? 0);
    $btma_money_status = trim($_POST['btma_money_status'] ?? '');
    $btma_finance_date = !empty($_POST['btma_finance_date']) ? $_POST['btma_finance_date'] : null;
    $btma_finance_remarks = trim($_POST['btma_finance_remarks'] ?? '');
    
    if ($po_id > 0) {
        $newStatus = ($btma_money_status == 'available') ? 'btma_approved' : 'btma_pending_funds';
        $stmt = $conn->prepare("UPDATE purchase_orders SET 
            btma_money_status = ?, btma_finance_date = ?, btma_finance_remarks = ?,
            status = ?, updated_at = NOW() WHERE id = ?");
        $stmt->bind_param("ssssi", $btma_money_status, $btma_finance_date, $btma_finance_remarks, $newStatus, $po_id);
        if ($stmt->execute()) {
            $message = 'Finance details saved! Ready for Truck Loading.';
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

// Get all POs that have been through bond department
$pendingPOs = [];
$pendingResult = $conn->query("
    SELECT po.*, r.req_no, r.department
    FROM purchase_orders po
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    WHERE po.bond_clearance_date IS NOT NULL
       OR po.bond_type_selection IS NOT NULL
    ORDER BY po.bond_clearance_date DESC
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
    .po-card:hover { border-color: #f39c12; }
    .po-card.active { border-color: #f39c12; background: #fef5e7; }
    .po-card h4 { margin: 0 0 10px 0; }
    .po-card p { margin: 5px 0; font-size: 13px; color: #7f8c8d; }
    .badge-available { background: #27ae60; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-pending { background: #ffc107; color: #000; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-not-available { background: #dc3545; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .po-details { background: white; border: 2px solid #f39c12; border-radius: 8px; padding: 20px; }
    .detail-row { display: flex; gap: 20px; flex-wrap: wrap; margin-bottom: 15px; }
    .detail-item { flex: 1; min-width: 150px; }
    .detail-item label { font-size: 11px; color: #7f8c8d; display: block; }
    .detail-item span { font-weight: 600; }
    .form-box { background: #fef5e7; border: 2px solid #f39c12; border-radius: 8px; padding: 20px; margin-top: 20px; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 5px; font-weight: 600; font-size: 13px; }
    .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; }
    .form-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 15px; }
    .btn { padding: 12px 25px; border: none; border-radius: 5px; cursor: pointer; font-weight: 600; }
    .btn-success { background: #27ae60; color: white; }
    .btn-primary { background: #3498db; color: white; text-decoration: none; }
    .money-status-cards { display: flex; gap: 15px; margin: 15px 0; }
    .money-status-card { flex: 1; padding: 15px; border: 2px solid #ddd; border-radius: 8px; cursor: pointer; text-align: center; }
    .money-status-card:hover { border-color: #f39c12; }
    .money-status-card.selected { border-color: #27ae60; background: #d4edda; }
    .money-status-card input { display: none; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>💰 Finance - Money Availability</h1>
        <p style="color: #7f8c8d;">Step 15: Confirm money availability before truck loading</p>
        
        <?php if ($message): ?><div class="alert <?php echo $messageType; ?>"><?php echo $message; ?></div><?php endif; ?>

        <div style="display: grid; grid-template-columns: 350px 1fr; gap: 20px;">
            <div>
                <h3>POs After Bond</h3>
                <?php foreach ($pendingPOs as $po): ?>
                <div class="po-card <?php echo ($selectedPoId == $po['id']) ? 'active' : ''; ?>" onclick="location.href='15-finance-btma.php?po_id=<?php echo $po['id']; ?>'">
                    <h4><?php echo htmlspecialchars($po['po_no']); ?> 
                        <?php if ($po['btma_money_status'] == 'available'): ?>
                            <span class="badge-available">✓ Available</span>
                        <?php elseif ($po['btma_money_status'] == 'pending'): ?>
                            <span class="badge-pending">Pending</span>
                        <?php else: ?>
                            <span class="badge-pending">Pending</span>
                        <?php endif; ?>
                    </h4>
                    <p><strong>BL:</strong> <?php echo htmlspecialchars($po['bl_number'] ?? 'N/A'); ?></p>
                    <p><strong>Bond Clearance:</strong> <?php echo $po['bond_clearance_date'] ? date('d-m-Y', strtotime($po['bond_clearance_date'])) : 'N/A'; ?></p>
                </div>
                <?php endforeach; ?>
                <?php if (empty($pendingPOs)): ?><p style="color: #7f8c8d;">No POs ready for finance.</p><?php endif; ?>
            </div>

            <div>
                <?php if ($selectedPO): ?>
                <div class="po-details">
                    <h3>PO: <?php echo htmlspecialchars($selectedPO['po_no']); ?></h3>
                    
                    <div class="detail-row">
                        <div class="detail-item"><label>BL Number</label><span><?php echo htmlspecialchars($selectedPO['bl_number'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>LC Number</label><span><?php echo htmlspecialchars($selectedPO['lc_number'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Import Type</label><span><?php echo strtoupper($selectedPO['import_type'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Bond Type</label><span style="color: #f39c12;"><?php echo strtoupper(str_replace('_', ' ', $selectedPO['bond_type_selection'] ?? 'N/A')); ?></span></div>
                    </div>

                    <form method="POST">
                        <input type="hidden" name="po_id" value="<?php echo $selectedPoId; ?>">
                        
                        <div class="form-box">
                            <h4>💵 Money Availability</h4>
                            
                            <div class="money-status-cards">
                                <label class="money-status-card <?php echo ($selectedPO['btma_money_status'] ?? '') == 'available' ? 'selected' : ''; ?>">
                                    <input type="radio" name="btma_money_status" value="available" <?php echo ($selectedPO['btma_money_status'] ?? '') == 'available' ? 'checked' : ''; ?> required>
                                    <h4 style="color: #27ae60;">✅ Available</h4>
                                    <p style="font-size: 12px; color: #7f8c8d;">Funds ready for processing</p>
                                </label>
                                
                               
                                
                                <label class="money-status-card <?php echo ($selectedPO['btma_money_status'] ?? '') == 'pending' ? 'selected' : ''; ?>">
                                    <input type="radio" name="btma_money_status" value="pending" <?php echo ($selectedPO['btma_money_status'] ?? '') == 'pending' ? 'checked' : ''; ?>>
                                    <h4 style="color: #dc3545;">❌ Pending</h4>
                                    <p style="font-size: 12px; color: #7f8c8d;">Pending</p>
                                </label>
                            </div>
                            
                            <div class="form-grid">
                                <div class="form-group">
                                    <label>Finance Confirmation Date</label>
                                    <input type="date" name="btma_finance_date" value="<?php echo $selectedPO['btma_finance_date'] ?? ''; ?>">
                                </div>
                            </div>
                            
                            <div class="form-group">
                                <label>Finance Remarks</label>
                                <textarea name="btma_finance_remarks" rows="3" placeholder="Any notes..."><?php echo htmlspecialchars($selectedPO['btma_finance_remarks'] ?? ''); ?></textarea>
                            </div>
                        </div>
                        
                        <div style="display: flex; gap: 15px; margin-top: 20px;">
                            <button type="submit" name="save_data" class="btn btn-success">💾 Save</button>
                            <?php if ($selectedPO['btma_money_status'] == 'available'): ?>
                            <a href="13-logistics-truck-loading.php?po_id=<?php echo $selectedPoId; ?>" class="btn btn-primary">Next: Truck Loading →</a>
                            <?php endif; ?>
                        </div>
                        
                        <div style="background: #f8f9fa; border-radius: 8px; padding: 15px; margin-top: 15px;">
                            <p style="margin: 0; font-size: 13px; color: #7f8c8d;">
                                <strong>Next:</strong> After confirming money availability, proceed to <strong>Truck Loading</strong> → Store Receiving.
                            </p>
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
<script>
document.querySelectorAll('.money-status-card').forEach(card => {
    card.addEventListener('click', function() {
        document.querySelectorAll('.money-status-card').forEach(c => c.classList.remove('selected'));
        this.classList.add('selected');
    });
});
</script>
<?php include 'includes/footer.php'; ?>