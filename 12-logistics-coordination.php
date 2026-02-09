<?php
/**
 * Step 12: Logistics Department - Coordination (FCL/LCL/Bulk)
 */
require_once 'auth/session.php';
requirePageAccess(__FILE__);

$conn = getDBConnection();
$message = '';
$messageType = '';

// Ensure new columns exist
$conn->query("ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS port_demurrage_amount DECIMAL(15,2) NULL");
$conn->query("ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS container_demurrage_amount DECIMAL(15,2) NULL");

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_data'])) {
    $po_id = intval($_POST['po_id'] ?? 0);
    $container_landing_date = !empty($_POST['container_landing_date']) ? $_POST['container_landing_date'] : null;
    $detention_charge_date = !empty($_POST['detention_charge_date']) ? $_POST['detention_charge_date'] : null;
    $port_demurrage_start_date = !empty($_POST['port_demurrage_start_date']) ? $_POST['port_demurrage_start_date'] : null;
    $port_demurrage_amount = floatval($_POST['port_demurrage_amount'] ?? 0);
    $container_demurrage_amount = floatval($_POST['container_demurrage_amount'] ?? 0);
    $logistics_remarks = trim($_POST['logistics_remarks'] ?? '');

    if ($po_id > 0) {
        $stmt = $conn->prepare("UPDATE purchase_orders SET
            container_landing_date = ?, detention_charge_date = ?, port_demurrage_start_date = ?,
            port_demurrage_amount = ?, container_demurrage_amount = ?, logistics_remarks = ?,
            status = 'logistics_processing', updated_at = NOW() WHERE id = ?");
        $stmt->bind_param("sssddsi", $container_landing_date, $detention_charge_date, $port_demurrage_start_date, $port_demurrage_amount, $container_demurrage_amount, $logistics_remarks, $po_id);
        if ($stmt->execute()) {
            $message = 'Logistics details saved!';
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

// Get POs with CNF agent assigned (including those returning from Bond/Finance)
$pendingPOs = [];
$pendingResult = $conn->query("
    SELECT po.*, r.req_no, r.department,
           DATEDIFF(CURDATE(), po.container_landing_date) as days_elapsed
    FROM purchase_orders po
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    WHERE (po.cnf_agent_name IS NOT NULL AND po.cnf_agent_name != '')
       OR po.bond_type_selection IS NOT NULL
    ORDER BY po.doc_sent_to_cnf_date DESC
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
    .badge-fcl { background: #3498db; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-lcl { background: #e67e22; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-bulk { background: #95a5a6; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-done { background: #27ae60; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .po-details { background: white; border: 2px solid #e67e22; border-radius: 8px; padding: 20px; }
    .detail-row { display: flex; gap: 20px; flex-wrap: wrap; margin-bottom: 15px; }
    .detail-item { flex: 1; min-width: 150px; }
    .detail-item label { font-size: 11px; color: #7f8c8d; display: block; }
    .detail-item span { font-weight: 600; }
    .form-box { background: #fef5e7; border: 2px solid #e67e22; border-radius: 8px; padding: 20px; margin-top: 20px; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 5px; font-weight: 600; font-size: 13px; }
    .form-group input, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; }
    .form-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 15px; }
    .btn { padding: 12px 25px; border: none; border-radius: 5px; cursor: pointer; font-weight: 600; }
    .btn-success { background: #27ae60; color: white; }
    .btn-primary { background: #3498db; color: white; text-decoration: none; }
    .container-info { padding: 15px; border-radius: 8px; margin-bottom: 15px; }
    .container-info.fcl { background: #e8f4fd; border: 2px solid #3498db; }
    .container-info.lcl { background: #fef5e7; border: 2px solid #e67e22; }
    .container-info.bulk { background: #f8f9fa; border: 2px solid #95a5a6; }
    .deadline-warning { color: #dc3545; font-weight: bold; }
    .deadline-ok { color: #27ae60; font-weight: bold; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>📦 Logistics Coordination</h1>
        <p style="color: #7f8c8d;">Step 12: Track container landing and demurrage dates (4-day free rule)</p>
        
        <?php if ($message): ?><div class="alert <?php echo $messageType; ?>"><?php echo $message; ?></div><?php endif; ?>

        <div style="display: grid; grid-template-columns: 350px 1fr; gap: 20px;">
            <div>
                <h3>POs with CNF</h3>
                <?php foreach ($pendingPOs as $po): 
                    $daysElapsed = intval($po['days_elapsed'] ?? 0);
                    $isOverdue = $daysElapsed > 4;
                    
                    // Check if cleared through Bond/Finance
                    $bondTypeSet = !empty($po['bond_type_selection']);
                    $btmaApproved = ($po['btma_money_status'] == 'available');
                    $bondProaptoSet = ($po['bond_type_selection'] == 'bond_proapto');
                    $isCleared = $bondTypeSet && ($btmaApproved || $bondProaptoSet);
                ?>
                <div class="po-card <?php echo ($selectedPoId == $po['id']) ? 'active' : ''; ?>" onclick="location.href='12-logistics-coordination.php?po_id=<?php echo $po['id']; ?>'">
                    <h4><?php echo htmlspecialchars($po['po_no']); ?></h4>
                    <p>
                        <span class="badge-<?php echo $po['container_type'] ?? 'bulk'; ?>"><?php echo strtoupper($po['container_type'] ?? 'N/A'); ?></span>
                        <?php if ($isCleared): ?>
                            <span style="background: #27ae60; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px;">✓ Cleared</span>
                        <?php elseif ($po['container_landing_date']): ?>
                            <?php if ($isOverdue): ?>
                            <span style="background: #dc3545; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px;"><?php echo $daysElapsed; ?> days ⚠️</span>
                            <?php else: ?>
                            <span style="background: #27ae60; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px;"><?php echo $daysElapsed; ?> days ✓</span>
                            <?php endif; ?>
                        <?php endif; ?>
                    </p>
                    <p><strong>CNF:</strong> <?php echo htmlspecialchars($po['cnf_agent_name']); ?></p>
                    <p><strong>BL:</strong> <?php echo htmlspecialchars($po['bl_number'] ?? 'N/A'); ?></p>
                </div>
                <?php endforeach; ?>
                <?php if (empty($pendingPOs)): ?><p style="color: #7f8c8d;">No POs ready.</p><?php endif; ?>
            </div>

            <div>
                <?php if ($selectedPO): 
                    $containerType = $selectedPO['container_type'] ?? 'bulk';
                    $landingDate = $selectedPO['container_landing_date'] ?? null;
                    $daysElapsed = $landingDate ? floor((time() - strtotime($landingDate)) / 86400) : 0;
                    $isOverdue = $daysElapsed > 4;
                    
                    // Check if already cleared through Bond/Finance
                    // If bond_type_selection is set, it means it went through Bond Dept
                    $bondTypeSet = !empty($selectedPO['bond_type_selection']);
                    $btmaApproved = ($selectedPO['btma_money_status'] == 'available');
                    $bondProaptoSet = ($selectedPO['bond_type_selection'] == 'bond_proapto');
                    
                    // Is cleared = went through bond AND (BTMA approved OR Bond Proapto selected)
                    $isCleared = $bondTypeSet && ($btmaApproved || $bondProaptoSet);
                ?>
                <div class="po-details">
                    <h3>PO: <?php echo htmlspecialchars($selectedPO['po_no']); ?></h3>
                    
                    <!-- Container Type Info -->
                    <div class="container-info <?php echo $containerType; ?>">
                        <?php if ($containerType == 'fcl'): ?>
                        <h4>📦 FCL - Full Container Load</h4>
                        <p><strong>Rules:</strong> 4 days free depot charge, then detention starts. Port demurrage after 14 days.</p>
                        <?php if ($landingDate): ?>
                        <p>Days since landing: <span class="<?php echo $isOverdue ? 'deadline-warning' : 'deadline-ok'; ?>"><?php echo $daysElapsed; ?> days</span>
                        <?php echo $isOverdue ? ' ⚠️ Charges may apply!' : ' ✓ Within free period'; ?></p>
                        <?php endif; ?>
                        <?php elseif ($containerType == 'lcl'): ?>
                        <h4>📤 LCL - Loose Container Load</h4>
                        <p><strong>Rules:</strong> Goes to shed first. Port demurrage starts after 4 days. Unstuffing required before receiving.</p>
                        <?php else: ?>
                        <h4>🚛 Bulk Shipment</h4>
                        <p><strong>Rules:</strong> Load onto truck within 4 days to avoid charges.</p>
                        <?php endif; ?>
                    </div>
                    
                    <div class="detail-row">
                        <div class="detail-item"><label>CNF Agent</label><span><?php echo htmlspecialchars($selectedPO['cnf_agent_name']); ?></span></div>
                        <div class="detail-item"><label>BL Number</label><span><?php echo htmlspecialchars($selectedPO['bl_number'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Sent to CNF</label><span><?php echo $selectedPO['doc_sent_to_cnf_date'] ? date('d-m-Y', strtotime($selectedPO['doc_sent_to_cnf_date'])) : 'N/A'; ?></span></div>
                    </div>

                    <form method="POST">
                        <input type="hidden" name="po_id" value="<?php echo $selectedPoId; ?>">
                        
                        <div class="form-box">
                            <h4>📋 Container/Port Details</h4>
                            <div class="form-grid">
                                <div class="form-group">
                                    <label>Container Landing Date</label>
                                    <input type="date" name="container_landing_date" value="<?php echo $selectedPO['container_landing_date'] ?? ''; ?>" onchange="calculateDates()">
                                    <small style="color: #7f8c8d;">From CNF agent</small>
                                </div>
                                <?php if ($containerType == 'fcl'): ?>
                                <div class="form-group">
                                    <label>Detention Charge Date</label>
                                    <input type="date" name="detention_charge_date" value="<?php echo $selectedPO['detention_charge_date'] ?? ''; ?>" id="detention_date">
                                    <small style="color: #7f8c8d;">Landing + 4 days</small>
                                </div>
                                <?php endif; ?>
                                <div class="form-group">
                                    <label>Port Demurrage Start Date</label>
                                    <input type="date" name="port_demurrage_start_date" value="<?php echo $selectedPO['port_demurrage_start_date'] ?? ''; ?>" id="demurrage_date">
                                    <small style="color: #7f8c8d;"><?php echo $containerType == 'fcl' ? 'Landing + 14 days' : 'After 4 days'; ?></small>
                                </div>
                            </div>
                            <div class="form-grid" style="margin-top: 15px; grid-template-columns: repeat(2, 1fr);">
                                <div class="form-group">
                                    <label>Port Demurrage Amount (৳)</label>
                                    <input type="number" name="port_demurrage_amount" value="<?php echo $selectedPO['port_demurrage_amount'] ?? ''; ?>" step="0.01" min="0" placeholder="0.00">
                                    <small style="color: #7f8c8d;">Amount charged for port demurrage</small>
                                </div>
                                <div class="form-group">
                                    <label>Container Demurrage Amount (৳)</label>
                                    <input type="number" name="container_demurrage_amount" value="<?php echo $selectedPO['container_demurrage_amount'] ?? ''; ?>" step="0.01" min="0" placeholder="0.00">
                                    <small style="color: #7f8c8d;">Amount charged for container detention</small>
                                </div>
                            </div>
                            <div class="form-group" style="margin-top: 15px;">
                                <label>Logistics Remarks</label>
                                <textarea name="logistics_remarks" rows="3" style="width:100%; padding:10px; border:1px solid #ddd; border-radius:5px; font-family:inherit; font-size:14px;" placeholder="Any notes..."><?php echo htmlspecialchars($selectedPO['logistics_remarks'] ?? ''); ?></textarea>
                            </div>
                        </div>
                        
                        <div style="display: flex; gap: 15px; margin-top: 20px;">
                            <button type="submit" name="save_data" class="btn btn-success">💾 Save</button>
                            <?php if ($selectedPO['container_landing_date']): ?>
                                <a href="14-bond-department.php?po_id=<?php echo $selectedPoId; ?>" class="btn btn-primary">
                                    Next: Bond Department →
                                </a>
                            <?php endif; ?>
                        </div>
                        
                        <?php if ($isCleared): ?>
                        <div style="background: #d4edda; border: 2px solid #27ae60; border-radius: 8px; padding: 15px; margin-top: 15px;">
                            <h4 style="color: #155724; margin: 0 0 10px 0;">✅ Cleared through Bond/Finance</h4>
                            <p style="margin: 0; color: #155724;">
                                Bond Type: <strong><?php echo strtoupper(str_replace('_', ' ', $selectedPO['bond_type_selection'])); ?></strong>
                                <?php if ($selectedPO['bond_type_selection'] == 'btma'): ?>
                                | Money Status: <strong><?php echo ucfirst($selectedPO['btma_money_status']); ?></strong>
                                <?php endif; ?>
                                <br>Ready for truck loading. Proceed to Step 13.
                            </p>
                        </div>
                        <?php elseif ($isOverdue): ?>
                        <div style="background: #f8d7da; border: 2px solid #dc3545; border-radius: 8px; padding: 15px; margin-top: 15px;">
                            <h4 style="color: #721c24; margin: 0 0 10px 0;">⚠️ Over 4 Days - Charges Apply!</h4>
                            <p style="margin: 0; color: #721c24;">
                                Days elapsed: <strong><?php echo $daysElapsed; ?> days</strong><br>
                                Must go to <strong>Bond Department (Step 14)</strong> for clearance before truck loading.
                            </p>
                        </div>
                        <?php endif; ?>
                    </form>
                </div>
                
                <script>
                function calculateDates() {
                    const landingDate = document.querySelector('[name="container_landing_date"]').value;
                    if (landingDate) {
                        const landing = new Date(landingDate);
                        <?php if ($containerType == 'fcl'): ?>
                        const detention = new Date(landing);
                        detention.setDate(detention.getDate() + 4);
                        document.getElementById('detention_date').value = detention.toISOString().split('T')[0];
                        
                        const demurrage = new Date(landing);
                        demurrage.setDate(demurrage.getDate() + 14);
                        document.getElementById('demurrage_date').value = demurrage.toISOString().split('T')[0];
                        <?php else: ?>
                        const demurrage = new Date(landing);
                        demurrage.setDate(demurrage.getDate() + 4);
                        document.getElementById('demurrage_date').value = demurrage.toISOString().split('T')[0];
                        <?php endif; ?>
                    }
                }
                </script>
                <?php else: ?>
                <div style="text-align: center; padding: 50px; color: #7f8c8d;"><h3>👈 Select a PO</h3></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>
<?php include 'includes/footer.php'; ?>