<?php
/**
 * Step 14: Bond Department - Bond Type Selection
 */
require_once 'auth/session.php';
requirePageAccess(__FILE__);

$conn = getDBConnection();
$message = '';
$messageType = '';


// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_data'])) {
    $po_id = intval($_POST['po_id'] ?? 0);
    $bond_type_selection = trim($_POST['bond_type_selection'] ?? '');
    $bond_clearance_date = !empty($_POST['bond_clearance_date']) ? $_POST['bond_clearance_date'] : null;
    $bond_clearance_remarks = trim($_POST['bond_clearance_remarks'] ?? '');
    
    if ($po_id > 0 && $bond_type_selection) {
        $newStatus = ($bond_type_selection == 'btma') ? 'pending_finance_btma' : 'bond_proapto_processing';
        $stmt = $conn->prepare("UPDATE purchase_orders SET 
            bond_type_selection = ?, bond_clearance_date = ?, bond_clearance_remarks = ?,
            status = ?, updated_at = NOW() WHERE id = ?");
        $stmt->bind_param("ssssi", $bond_type_selection, $bond_clearance_date, $bond_clearance_remarks, $newStatus, $po_id);
        if ($stmt->execute()) {
            if ($bond_type_selection == 'btma') {
                $message = 'BTMA selected - Routing to Finance Department!';
            } else {
                $message = 'Bond Proapto selected - Update items then route to Logistics!';
            }
            $messageType = 'success';
        }
        $stmt->close();
    }
}

$selectedPoId = intval($_GET['po_id'] ?? 0);
$selectedPO = null;
$poItems = [];

if ($selectedPoId > 0) {
    $poResult = $conn->query("SELECT po.*, r.req_no, r.department FROM purchase_orders po LEFT JOIN requisitions r ON po.requisition_id = r.id WHERE po.id = $selectedPoId");
    if ($poResult) $selectedPO = $poResult->fetch_assoc();
    
    $itemsResult = $conn->query("SELECT pi.*, si.shipped_qty FROM po_items pi LEFT JOIN shipment_items si ON pi.id = si.po_item_id WHERE pi.po_id = $selectedPoId");
    if ($itemsResult) { while ($item = $itemsResult->fetch_assoc()) { $poItems[] = $item; } }
}

// Get POs needing bond clearance
$pendingPOs = [];
$pendingResult = $conn->query("
    SELECT po.*, r.req_no, r.department
    FROM purchase_orders po
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    WHERE po.needs_bond_clearance = 1 OR po.status = 'pending_bond_clearance'
    ORDER BY po.container_landing_date DESC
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
    .po-card:hover { border-color: #9b59b6; }
    .po-card.active { border-color: #9b59b6; background: #f3e8fd; }
    .po-card h4 { margin: 0 0 10px 0; }
    .po-card p { margin: 5px 0; font-size: 13px; color: #7f8c8d; }
    .badge-btma { background: #f39c12; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-proapto { background: #9b59b6; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-pending { background: #ffc107; color: #000; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .po-details { background: white; border: 2px solid #9b59b6; border-radius: 8px; padding: 20px; }
    .detail-row { display: flex; gap: 20px; flex-wrap: wrap; margin-bottom: 15px; }
    .detail-item { flex: 1; min-width: 150px; }
    .detail-item label { font-size: 11px; color: #7f8c8d; display: block; }
    .detail-item span { font-weight: 600; }
    .form-box { background: #f3e8fd; border: 2px solid #9b59b6; border-radius: 8px; padding: 20px; margin-top: 20px; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 5px; font-weight: 600; font-size: 13px; }
    .form-group input, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; }
    .btn { padding: 12px 25px; border: none; border-radius: 5px; cursor: pointer; font-weight: 600; }
    .btn-success { background: #27ae60; color: white; }
    .btn-primary { background: #3498db; color: white; text-decoration: none; }
    .btn-orange { background: #f39c12; color: white; text-decoration: none; }
    .items-table { width: 100%; border-collapse: collapse; font-size: 13px; margin: 15px 0; }
    .items-table th { background: #9b59b6; color: white; padding: 10px; text-align: left; }
    .items-table td { padding: 10px; border: 1px solid #ddd; }
    .bond-type-cards { display: flex; gap: 20px; margin: 20px 0; }
    .bond-type-card { flex: 1; padding: 20px; border: 3px solid #ddd; border-radius: 10px; cursor: pointer; text-align: center; transition: all 0.2s; }
    .bond-type-card:hover { border-color: #9b59b6; }
    .bond-type-card.selected { border-color: #27ae60; background: #d4edda; }
    .bond-type-card input { display: none; }
    .bond-type-card h3 { margin: 0 0 10px 0; }
    .bond-type-card p { margin: 0; font-size: 13px; color: #7f8c8d; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>🏛️ Bond Department - Clearance</h1>
        <p style="color: #7f8c8d;">Step 14: Select Bond Type (BTMA or Bond Proapto)</p>
        
        <?php if ($message): ?><div class="alert <?php echo $messageType; ?>"><?php echo $message; ?></div><?php endif; ?>

        <div style="display: grid; grid-template-columns: 350px 1fr; gap: 20px;">
            <div>
                <h3>POs Needing Clearance</h3>
                <?php foreach ($pendingPOs as $po): ?>
                <div class="po-card <?php echo ($selectedPoId == $po['id']) ? 'active' : ''; ?>" onclick="location.href='14-bond-department.php?po_id=<?php echo $po['id']; ?>'">
                    <h4><?php echo htmlspecialchars($po['po_no']); ?> 
                        <?php if ($po['bond_type_selection'] == 'btma'): ?>
                            <span class="badge-btma">BTMA</span>
                        <?php elseif ($po['bond_type_selection'] == 'bond_proapto'): ?>
                            <span class="badge-proapto">Proapto</span>
                        <?php else: ?>
                            <span class="badge-pending">Pending</span>
                        <?php endif; ?>
                    </h4>
                    <p><strong>Import Type:</strong> <?php echo strtoupper($po['import_type'] ?? 'N/A'); ?></p>
                    <p><strong>Container:</strong> <?php echo strtoupper($po['container_type'] ?? 'N/A'); ?></p>
                    <p><strong>BL:</strong> <?php echo htmlspecialchars($po['bl_number'] ?? 'N/A'); ?></p>
                </div>
                <?php endforeach; ?>
                <?php if (empty($pendingPOs)): ?><p style="color: #7f8c8d;">No POs need clearance.</p><?php endif; ?>
            </div>

            <div>
                <?php if ($selectedPO): ?>
                <div class="po-details">
                    <h3>PO: <?php echo htmlspecialchars($selectedPO['po_no']); ?></h3>
                    
                    <div class="detail-row">
                        <div class="detail-item"><label>Import Type</label><span><?php echo strtoupper($selectedPO['import_type'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Container Type</label><span><?php echo strtoupper($selectedPO['container_type'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>BL Number</label><span><?php echo htmlspecialchars($selectedPO['bl_number'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>LC Number</label><span><?php echo htmlspecialchars($selectedPO['lc_number'] ?? 'N/A'); ?></span></div>
                    </div>
                    
                    <!-- Items Table -->
                    <h4>Shipped Items</h4>
                    <table class="items-table">
                        <thead><tr><th>Item</th><th>Ordered</th><th>Shipped</th></tr></thead>
                        <tbody>
                        <?php foreach ($poItems as $item): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($item['item_name']); ?></td>
                            <td style="text-align: right;"><?php echo number_format($item['ordered_qty'], 2); ?></td>
                            <td style="text-align: right;"><?php echo number_format($item['shipped_qty'] ?? 0, 2); ?></td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>

                    <form method="POST">
                        <input type="hidden" name="po_id" value="<?php echo $selectedPoId; ?>">
                        
                        <div class="form-box">
                            <h4>🎯 Select Bond Type</h4>
                            
                            <div class="bond-type-cards">
                                <label class="bond-type-card <?php echo ($selectedPO['bond_type_selection'] ?? '') == 'btma' ? 'selected' : ''; ?>" onclick="this.classList.add('selected'); document.querySelector('.bond-type-card:not(:first-child)').classList.remove('selected');">
                                    <input type="radio" name="bond_type_selection" value="btma" <?php echo ($selectedPO['bond_type_selection'] ?? '') == 'btma' ? 'checked' : ''; ?> required>
                                    <h3>🟠 BTMA</h3>
                                    <p>Reduced duty rate under textile scheme.<br><strong>→ Goes to Finance Dept</strong></p>
                                </label>
                                
                                <label class="bond-type-card <?php echo ($selectedPO['bond_type_selection'] ?? '') == 'bond_proapto' ? 'selected' : ''; ?>" onclick="this.classList.add('selected'); document.querySelector('.bond-type-card:first-child').classList.remove('selected');">
                                    <input type="radio" name="bond_type_selection" value="bond_proapto" <?php echo ($selectedPO['bond_type_selection'] ?? '') == 'bond_proapto' ? 'checked' : ''; ?>>
                                    <h3>🟣 Bond Proapto</h3>
                                    <p>Update item quantities here.<br><strong>→ Returns to Logistics</strong></p>
                                </label>
                            </div>
                            
                            <div class="form-group">
                                <label>Bond Clearance Date</label>
                                <input type="date" name="bond_clearance_date" value="<?php echo $selectedPO['bond_clearance_date'] ?? ''; ?>">
                            </div>
                            
                            <div class="form-group">
                                <label>Remarks</label>
                                <textarea name="bond_clearance_remarks" rows="3" placeholder="Any notes..."><?php echo htmlspecialchars($selectedPO['bond_clearance_remarks'] ?? ''); ?></textarea>
                            </div>
                        </div>
                        
                        <div style="display: flex; gap: 15px; margin-top: 20px;">
                            <button type="submit" name="save_data" class="btn btn-success">💾 Save & Route</button>
                            <a href="15-finance-btma.php?po_id=<?php echo $selectedPoId; ?>" class="btn btn-primary">Next: Finance →</a>
                        </div>
                        
                        <div style="background: #f8f9fa; border-radius: 8px; padding: 15px; margin-top: 15px;">
                            <h4 style="margin: 0 0 10px 0;">📋 Routing Guide</h4>
                            <p style="margin: 0; font-size: 13px; color: #7f8c8d;">
                                <strong>Next:</strong> Finance → Truck Loading → Store Receiving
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
<?php include 'includes/footer.php'; ?>