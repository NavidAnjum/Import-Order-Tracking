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
    $action = trim($_POST['action'] ?? 'submit');
    $shipment_id = intval($_POST['shipment_id'] ?? 0);
    $import_type = trim($_POST['import_type'] ?? '');
    $im7_option = trim($_POST['im7_option'] ?? '');
    $bond_clearance_date = !empty($_POST['bond_clearance_date']) ? $_POST['bond_clearance_date'] : null;
    $bond_clearance_remarks = trim($_POST['bond_clearance_remarks'] ?? '');
    $duty_amount = in_array($import_type, ['im4', 'btma']) ? floatval($_POST['duty_amount'] ?? 0) : null;

    if ($po_id > 0 && $import_type) {
        $stmt = $conn->prepare("UPDATE purchase_orders SET
            import_type = ?, im7_option = ?, bond_clearance_date = ?, bond_clearance_remarks = ?,
            duty_amount = ?, updated_at = NOW() WHERE id = ?");
        $stmt->bind_param("ssssdi", $import_type, $im7_option, $bond_clearance_date, $bond_clearance_remarks, $duty_amount, $po_id);
        if ($stmt->execute()) {
            $message = 'Bond clearance saved!';
            $messageType = 'success';
            if ($action === 'submit') {
                $conn->query("UPDATE purchase_orders SET status='bond_cleared', updated_at=NOW() WHERE id=$po_id");
                // Advance shipment current_step
                if ($shipment_id > 0) {
                    if ($import_type === 'local') {
                        // Local POs skip Finance (step 15) & Truck Loading (step 13) — straight to Store
                        $conn->query("UPDATE shipments SET current_step = 'truck_loaded' WHERE id = $shipment_id");
                        $message = 'Bond clearance saved! Ready for Store Receiving.';
                    } else {
                        $conn->query("UPDATE shipments SET current_step = 'bond_cleared' WHERE id = $shipment_id");
                        $message = 'Bond clearance saved! Ready for Finance.';
                    }
                }
            }
        }
        $stmt->close();
    }
}

$selectedPoId = intval($_GET['po_id'] ?? 0);
$selectedShipmentId = intval($_GET['shipment_id'] ?? ($_POST['shipment_id'] ?? 0));
$selectedPO = null;
$selectedShipment = null;
$poItems = [];

if ($selectedPoId > 0) {
    $poResult = $conn->query("SELECT po.*, r.req_no, r.department FROM purchase_orders po LEFT JOIN requisitions r ON po.requisition_id = r.id WHERE po.id = $selectedPoId");
    if ($poResult) $selectedPO = $poResult->fetch_assoc();

    $itemsResult = $conn->query("SELECT pi.*, si.shipped_qty FROM po_items pi LEFT JOIN shipment_items si ON pi.id = si.po_item_id AND si.shipment_id = $selectedShipmentId WHERE pi.po_id = $selectedPoId");
    if ($itemsResult) { while ($item = $itemsResult->fetch_assoc()) { $poItems[] = $item; } }
}

// Fetch selected shipment
if ($selectedShipmentId > 0 && $selectedPoId > 0) {
    $shipRes = $conn->query("SELECT * FROM shipments WHERE id = $selectedShipmentId AND po_id = $selectedPoId");
    if ($shipRes) $selectedShipment = $shipRes->fetch_assoc();
}

// Get shipments needing bond clearance:
// Sea shipments come from step 12 (coordination_done), non-sea from step 10b (docs_endorsed_shared)
$pendingShipments = [];
$pendingResult = $conn->query("
    SELECT s.*, po.po_no, po.supplier_name, po.import_type, po.container_type, po.bl_number,
           po.lc_number, po.payment_type, po.lc_type, po.lc_deferred_days,
           po.bond_type_selection, po.bond_clearance_date, po.bond_clearance_remarks,
           r.req_no, r.department
    FROM shipments s
    JOIN purchase_orders po ON s.po_id = po.id
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    WHERE s.current_step IN ('coordination_done', 'docs_endorsed_shared', 'local_bank_submitted')
    AND (po.bond_type IS NULL OR po.bond_type = 'bond')
    ORDER BY s.updated_at DESC
");
if ($pendingResult) { while ($row = $pendingResult->fetch_assoc()) { $pendingShipments[] = $row; } }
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
                <h3>Pending Shipments</h3>
                <?php foreach ($pendingShipments as $ship): ?>
                <div class="po-card <?php echo ($selectedShipmentId == $ship['id']) ? 'active' : ''; ?>" onclick="location.href='14-bond-department.php?po_id=<?php echo $ship['po_id']; ?>&shipment_id=<?php echo $ship['id']; ?>'">
                    <h4><?php echo htmlspecialchars($ship['po_no']); ?> - Shipment <?php echo $ship['shipment_number']; ?>
                        <?php if ($ship['bond_type_selection'] == 'btma'): ?>
                            <span class="badge-btma">BTMA</span>
                        <?php elseif ($ship['bond_type_selection'] == 'bond_proapto'): ?>
                            <span class="badge-proapto">Proapto</span>
                        <?php else: ?>
                            <span class="badge-pending">Pending</span>
                        <?php endif; ?>
                    </h4>
                    <p><strong>Mode:</strong> <?php echo ucwords(str_replace('_', ' ', $ship['shipment_mode'] ?? 'N/A')); ?></p>
                    <p><strong>Container:</strong> <?php echo strtoupper($ship['container_type'] ?? 'N/A'); ?></p>
                    <p><strong>BL:</strong> <?php echo htmlspecialchars($ship['bl_number'] ?? 'N/A'); ?></p>
                </div>
                <?php endforeach; ?>
                <?php if (empty($pendingShipments)): ?><p style="color: #7f8c8d;">No shipments need clearance.</p><?php endif; ?>
            </div>

            <div>
                <?php if ($selectedPO && $selectedShipment): ?>
                <div class="po-details">
                    <h3>PO: <?php echo htmlspecialchars($selectedPO['po_no']); ?>
                        <span style="background: #3498db; color: white; padding: 3px 12px; border-radius: 10px; font-size: 13px; margin-left: 10px;">Shipment <?php echo $selectedShipment['shipment_number']; ?></span>
                    </h3>

                    <div class="detail-row">
                        <div class="detail-item"><label>Import Type</label><span><?php echo strtoupper($selectedPO['import_type'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Shipment Mode</label><span><?php echo ucwords(str_replace('_', ' ', $selectedShipment['shipment_mode'] ?? $selectedPO['shipment_mode'] ?? 'N/A')); ?></span></div>
                        <div class="detail-item"><label>Container Type</label><span><?php echo strtoupper($selectedPO['container_type'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>BL Number</label><span><?php echo htmlspecialchars($selectedShipment['bl_number'] ?? $selectedPO['bl_number'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>LC Number</label><span><?php echo htmlspecialchars($selectedPO['lc_number'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Payment Type</label><span style="color: #9b59b6;"><?php
                            $pt = strtoupper($selectedPO['payment_type'] ?? 'N/A');
                            $lt = $selectedPO['lc_type'] ?? '';
                            echo $pt;
                            if ($lt) echo ' (' . ucfirst($lt) . ')';
                            if ($lt == 'deferred' && !empty($selectedPO['lc_deferred_days'])) echo ' - ' . $selectedPO['lc_deferred_days'] . ' days';
                        ?></span></div>
                        <?php if (!empty($selectedShipment['invoice_amount']) && floatval($selectedShipment['invoice_amount']) > 0): ?>
                        <div class="detail-item"><label>Invoice Amount</label><span style="color: #27ae60; font-size: 16px; font-weight: 700;"><?php echo formatCurrency($selectedShipment['invoice_amount'], $selectedPO['currency'] ?? 'BDT'); ?></span></div>
                        <?php endif; ?>
                        <?php if (!empty($selectedPO['duty_amount']) && floatval($selectedPO['duty_amount']) > 0): ?>
                        <div class="detail-item"><label>Duty Amount</label><span style="color: #e67e22; font-size: 16px; font-weight: 700;"><?php echo formatCurrency($selectedPO['duty_amount'], $selectedPO['currency'] ?? 'BDT'); ?></span></div>
                        <?php endif; ?>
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
                        <input type="hidden" name="shipment_id" value="<?php echo $selectedShipmentId; ?>">

                        <!-- 1. Import Type Selection -->
                        <div style="background: #fff; border: 2px solid #3498db; border-radius: 8px; padding: 15px; margin-top: 20px; margin-bottom: 15px;">
                            <?php if (($selectedPO['import_type'] ?? '') === 'local'): ?>
                            <h4 style="margin: 0 0 15px 0; color: #2c3e50;">1️⃣ Bond Type *</h4>
                            <div style="display: grid; grid-template-columns: 1fr; gap: 10px; max-width: 250px;">
                                <label class="import-type-card selected" style="padding: 15px; border: 2px solid #27ae60; border-radius: 8px; cursor: pointer; text-align: center; background: #d4edda;">
                                    <input type="radio" name="import_type" value="local" checked style="display: none;">
                                    <div style="font-size: 24px;">🟢</div>
                                    <strong>Vat Chalan</strong>
                                    <small style="display: block; color: #7f8c8d;">Local Purchase</small>
                                </label>
                            </div>
                            <?php else: ?>
                            <h4 style="margin: 0 0 15px 0; color: #2c3e50;">1️⃣ Select Import Type *</h4>
                            <div style="display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px;">
                                <label class="import-type-card <?php echo ($selectedPO['import_type'] ?? '') == 'im4' ? 'selected' : ''; ?>" style="padding: 15px; border: 2px solid #ddd; border-radius: 8px; cursor: pointer; text-align: center; background: white;">
                                    <input type="radio" name="import_type" value="im4" <?php echo ($selectedPO['import_type'] ?? '') == 'im4' ? 'checked' : ''; ?> onchange="selectImportType()" required style="display: none;">
                                    <div style="font-size: 24px;">🔵</div>
                                    <strong>IM4</strong>
                                    <small style="display: block; color: #7f8c8d;">Duty Paid (Full)</small>
                                </label>
                                <label class="import-type-card <?php echo ($selectedPO['import_type'] ?? '') == 'im7' ? 'selected' : ''; ?>" style="padding: 15px; border: 2px solid #ddd; border-radius: 8px; cursor: pointer; text-align: center; background: white;">
                                    <input type="radio" name="import_type" value="im7" <?php echo ($selectedPO['import_type'] ?? '') == 'im7' ? 'checked' : ''; ?> onchange="selectImportType()" style="display: none;">
                                    <div style="font-size: 24px;">🟣</div>
                                    <strong>IM7</strong>
                                    <small style="display: block; color: #7f8c8d;">Bonded (Duty Free)</small>
                                </label>
                                <label class="import-type-card <?php echo ($selectedPO['import_type'] ?? '') == 'btma' ? 'selected' : ''; ?>" style="padding: 15px; border: 2px solid #ddd; border-radius: 8px; cursor: pointer; text-align: center; background: white;">
                                    <input type="radio" name="import_type" value="btma" <?php echo ($selectedPO['import_type'] ?? '') == 'btma' ? 'checked' : ''; ?> onchange="selectImportType()" style="display: none;">
                                    <div style="font-size: 24px;">🟠</div>
                                    <strong>BTMA</strong>
                                    <small style="display: block; color: #7f8c8d;">Reduced Duty</small>
                                </label>
                            </div>
                            <?php endif; ?>
                        </div>

                        <!-- IM7 Sub-options -->
                        <div id="im7OptionsBox" style="background: #f3e8fd; border: 2px solid #9b59b6; border-radius: 8px; padding: 15px; margin-bottom: 15px; display: <?php echo ($selectedPO['import_type'] ?? '') == 'im7' ? 'block' : 'none'; ?>;">
                            <h4 style="margin: 0 0 15px 0; color: #9b59b6;">2️⃣ IM7 Bond Option (Required for IM7)</h4>
                            <div style="display: flex; flex-direction: column; gap: 10px;">
                                <label style="display: flex; align-items: center; gap: 10px; padding: 12px; background: white; border: 2px solid #ddd; border-radius: 8px; cursor: pointer;">
                                    <input type="radio" name="im7_option" value="bank_guarantee" <?php echo ($selectedPO['im7_option'] ?? '') == 'bank_guarantee' ? 'checked' : ''; ?>>
                                    <div>
                                        <strong>🏦 Bank Guarantee</strong>
                                        <small style="display: block; color: #7f8c8d;">Full duty kept with bank. Refundable if quota fully used.</small>
                                    </div>
                                </label>
                                <label style="display: flex; align-items: center; gap: 10px; padding: 12px; background: white; border: 2px solid #ddd; border-radius: 8px; cursor: pointer;">
                                    <input type="radio" name="im7_option" value="entitlement_extension" <?php echo ($selectedPO['im7_option'] ?? '') == 'entitlement_extension' ? 'checked' : ''; ?>>
                                    <div>
                                        <strong>📈 Entitlement Extension</strong>
                                        <small style="display: block; color: #7f8c8d;">Increase quota based on average monthly usage.</small>
                                    </div>
                                </label>
                                <label style="display: flex; align-items: center; gap: 10px; padding: 12px; background: white; border: 2px solid #ddd; border-radius: 8px; cursor: pointer;">
                                    <input type="radio" name="im7_option" value="unconditional_disposal" <?php echo ($selectedPO['im7_option'] ?? '') == 'unconditional_disposal' ? 'checked' : ''; ?>>
                                    <div>
                                        <strong>✅Deferment Condition </strong>
                                        <small style="display: block; color: #7f8c8d;"> Biyojon Shorto </small>
                                    </div>
                                </label>
                                <label style="display: flex; align-items: center; gap: 10px; padding: 12px; background: white; border: 2px solid #ddd; border-radius: 8px; cursor: pointer;">
                                    <input type="radio" name="im7_option" value="current_entitlement" <?php echo ($selectedPO['im7_option'] ?? '') == 'current_entitlement' ? 'checked' : ''; ?>>
                                    <div>
                                        <strong>🟠 Current Entitlement</strong>
                                        <small style="display: block; color: #7f8c8d;">From Current Entitlement</small>
                                    </div>
                                </label>
                            </div>
                            <p style="margin: 15px 0 0 0; color: #9b59b6; font-size: 12px;">⚠️ IM7 will deduct from raw material quota upon approval.</p>
                        </div>

                        <!-- 2. Clearance Details -->
                        <div style="background: #f8f9fa; border-radius: 8px; padding: 15px; margin-bottom: 15px;">
                            <h4 style="margin: 0 0 15px 0; color: #2c3e50;">2️⃣ Clearance Details</h4>
                            <div class="form-group">
                                <label>Bond Clearance Date</label>
                                <input type="date" name="bond_clearance_date" value="<?php echo $selectedPO['bond_clearance_date'] ?? ''; ?>">
                            </div>
                            <div id="dutyAmountBox" class="form-group" style="display:<?php echo in_array($selectedPO['import_type'] ?? '', ['im4','btma']) ? 'block' : 'none'; ?>;">
                                <label>Duty Amount</label>
                                <input type="number" name="duty_amount" step="0.01" min="0" placeholder="0.00"
                                       value="<?php echo htmlspecialchars($selectedPO['duty_amount'] ?? ''); ?>">
                            </div>
                            <div class="form-group">
                                <label>Remarks</label>
                                <textarea name="bond_clearance_remarks" rows="3" placeholder="Any notes..."><?php echo htmlspecialchars($selectedPO['bond_clearance_remarks'] ?? ''); ?></textarea>
                            </div>
                        </div>

                        <div style="display: flex; gap: 15px; margin-top: 20px;">
                            <input type="hidden" name="save_data" value="1">
                            <button type="submit" name="action" value="save" class="btn" style="background:#6c757d;color:white;">💾 Save</button>
                            <button type="submit" name="action" value="submit" class="btn btn-success">✅ Submit →</button>
                            <a href="15-finance-btma.php?po_id=<?php echo $selectedPoId; ?>&shipment_id=<?php echo $selectedShipmentId; ?>" class="btn btn-primary">Next: Finance →</a>
                        </div>

                        <div style="background: #f8f9fa; border-radius: 8px; padding: 15px; margin-top: 15px;">
                            <p style="margin: 0; font-size: 13px; color: #7f8c8d;">
                                <strong>Next:</strong> Finance → Truck Loading → Store Receiving
                            </p>
                        </div>
                    </form>
                </div>
                <?php else: ?>
                <div style="text-align: center; padding: 50px; color: #7f8c8d;"><h3>👈 Select a Shipment</h3></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>
<script>
function selectImportType() {
    document.querySelectorAll('input[name="import_type"]').forEach(r => {
        const card = r.closest('.import-type-card');
        if (r.checked) {
            card.style.borderColor = '#27ae60';
            card.style.background = '#d4edda';
        } else {
            card.style.borderColor = '#ddd';
            card.style.background = 'white';
        }
    });
    const im7Checked = document.querySelector('input[name="import_type"][value="im7"]')?.checked;
    const box = document.getElementById('im7OptionsBox');
    if (box) box.style.display = im7Checked ? 'block' : 'none';
}

document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('input[name="import_type"]').forEach(r => {
        const card = r.closest('.import-type-card');
        if (r.checked) {
            card.style.borderColor = '#27ae60';
            card.style.background = '#d4edda';
        }
        r.addEventListener('change', selectImportType);
    });
    selectImportType();
});
</script>
<?php include 'includes/footer.php'; ?>
