<?php
/**
 * Step 12: Logistics Department - Coordination (Sea: FCL/LCL/Bulk)
 * Per-shipment workflow: shows shipments where current_step = 'cnf_done'
 */
require_once 'auth/session.php';
requirePageAccess(__FILE__);

$conn = getDBConnection();
$message = '';
$messageType = '';

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_data'])) {
    $po_id = intval($_POST['po_id'] ?? 0);
    $container_landing_date = !empty($_POST['container_landing_date']) ? $_POST['container_landing_date'] : null;
    $detention_charge_date = !empty($_POST['detention_charge_date']) ? $_POST['detention_charge_date'] : null;
    $port_demurrage_start_date = !empty($_POST['port_demurrage_start_date']) ? $_POST['port_demurrage_start_date'] : null;
    $destuffing_date = !empty($_POST['destuffing_date']) ? $_POST['destuffing_date'] : null;
    $port_demurrage_amount = floatval($_POST['port_demurrage_amount'] ?? 0);
    $container_demurrage_amount = floatval($_POST['container_demurrage_amount'] ?? 0);
    $depot_charge_amount = floatval($_POST['depot_charge_amount'] ?? 0);
    $logistics_remarks = trim($_POST['logistics_remarks'] ?? '');

    if ($po_id > 0) {
        $stmt = $conn->prepare("UPDATE purchase_orders SET
            container_landing_date = ?, detention_charge_date = ?, port_demurrage_start_date = ?,
            destuffing_date = ?, port_demurrage_amount = ?, container_demurrage_amount = ?, depot_charge_amount = ?,
            logistics_remarks = ?,
            status = 'logistics_processing', updated_at = NOW() WHERE id = ?");
        $stmt->bind_param("ssssdddsi", $container_landing_date, $detention_charge_date, $port_demurrage_start_date, $destuffing_date, $port_demurrage_amount, $container_demurrage_amount, $depot_charge_amount, $logistics_remarks, $po_id);
        if ($stmt->execute()) {
            $message = 'Logistics details saved!';
            $messageType = 'success';
        }
        $stmt->close();

        // Update shipment current_step
        $shipment_id = intval($_POST['shipment_id'] ?? 0);
        if ($shipment_id > 0) {
            $conn->query("UPDATE shipments SET current_step = 'coordination_done' WHERE id = $shipment_id");
        }
    }
}

// Get selected PO and shipment
$selectedPoId = intval($_GET['po_id'] ?? ($_POST['po_id'] ?? 0));
$selectedShipmentId = intval($_GET['shipment_id'] ?? ($_POST['shipment_id'] ?? 0));
$selectedPO = null;
$selectedShipment = null;

if ($selectedPoId > 0) {
    $poResult = $conn->query("SELECT po.*, r.req_no, r.department FROM purchase_orders po LEFT JOIN requisitions r ON po.requisition_id = r.id WHERE po.id = $selectedPoId");
    if ($poResult) $selectedPO = $poResult->fetch_assoc();
}

if ($selectedShipmentId > 0) {
    $shResult = $conn->query("SELECT * FROM shipments WHERE id = $selectedShipmentId");
    if ($shResult) $selectedShipment = $shResult->fetch_assoc();
}

// Get total shipment count for this PO
$shipmentCount = 0;
if ($selectedPO) {
    $scRes = $conn->query("SELECT COUNT(*) as cnt FROM shipments WHERE po_id = $selectedPoId");
    if ($scRes && $scRow = $scRes->fetch_assoc()) $shipmentCount = intval($scRow['cnt']);
    if ($shipmentCount == 0) $shipmentCount = 1;
}

// Get pending shipments where current_step = 'cnf_done' (sea route only)
$pendingShipments = [];
$pendingResult = $conn->query("
    SELECT po.*, r.req_no, r.department, s.id as shipment_id, s.shipment_number, s.shipment_mode,
           s.bl_number as s_bl_number, s.ship_on_board_date as s_ship_date, s.container_type as s_container_type
    FROM shipments s
    JOIN purchase_orders po ON po.id = s.po_id
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    WHERE s.current_step = 'cnf_done'
    ORDER BY s.ship_on_board_date DESC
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
    .po-card:hover { border-color: #3498db; }
    .po-card.active { border-color: #27ae60; background: #f0fff4; }
    .po-card h4 { margin: 0 0 10px 0; }
    .po-card p { margin: 5px 0; font-size: 13px; color: #7f8c8d; }
    .badge-fcl { background: #3498db; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-lcl { background: #e67e22; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-bulk { background: #95a5a6; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-road { background: #6c757d; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-air { background: #007bff; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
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
    .container-info.road { background: #f8f9fa; border: 2px solid #6c757d; }
    .container-info.air { background: #e8f0fe; border: 2px solid #007bff; }
    .deadline-warning { color: #dc3545; font-weight: bold; }
    .deadline-ok { color: #27ae60; font-weight: bold; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>Logistics Coordination</h1>
        <p style="color: #7f8c8d;">Step 12: Track container/consignment landing and coordination</p>

        <?php if ($message): ?><div class="alert <?php echo $messageType; ?>"><?php echo $message; ?></div><?php endif; ?>

        <div style="display: grid; grid-template-columns: 350px 1fr; gap: 20px;">
            <div>
                <h3>Pending Shipments</h3>
                <?php foreach ($pendingShipments as $po):
                    $sMode = $po['s_container_type'] ?? 'bulk';
                    $shipMode = $po['shipment_mode'] ?? 'by_sea';
                ?>
                <div class="po-card <?php echo ($selectedPoId == $po['id'] && $selectedShipmentId == $po['shipment_id']) ? 'active' : ''; ?>" onclick="location.href='12-logistics-coordination.php?po_id=<?php echo $po['id']; ?>&shipment_id=<?php echo $po['shipment_id']; ?>'">
                    <h4><?php echo htmlspecialchars($po['po_no']); ?> - Shipment <?php echo intval($po['shipment_number']); ?></h4>
                    <p>
                        <?php if ($shipMode == 'by_sea'): ?>
                            <span class="badge-<?php echo $sMode; ?>"><?php echo strtoupper($sMode ?: 'N/A'); ?></span>
                        <?php else: ?>
                            <span class="badge-bulk"><?php echo strtoupper(str_replace('_', ' ', $shipMode ?: 'N/A')); ?></span>
                        <?php endif; ?>
                    </p>
                    <p><strong>Mode:</strong> <?php echo strtoupper(str_replace('_', ' ', $shipMode ?: 'N/A')); ?></p>
                    <p><strong>BL:</strong> <?php echo htmlspecialchars($po['s_bl_number'] ?? 'N/A'); ?></p>
                    <?php if (!empty($po['s_ship_date'])): ?>
                    <p><strong>Ship Date:</strong> <?php echo date('d-m-Y', strtotime($po['s_ship_date'])); ?></p>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
                <?php if (empty($pendingShipments)): ?><p style="color: #7f8c8d;">No shipments ready.</p><?php endif; ?>
            </div>

            <div>
                <?php if ($selectedPO && $selectedShipment):
                    $shipmentMode = $selectedShipment['shipment_mode'] ?? ($selectedShipment['container_type'] ?? 'by_sea');
                    $isRoadAir = in_array($shipmentMode, ['by_road', 'by_air']);
                    $containerType = $isRoadAir ? $shipmentMode : ($selectedShipment['container_type'] ?? 'bulk');
                    $landingDate = $selectedPO['container_landing_date'] ?? null;
                    $daysElapsed = $landingDate ? floor((time() - strtotime($landingDate)) / 86400) : 0;
                    $isOverdue = $daysElapsed > 4;

                    // Check if already cleared through Bond/Finance
                    $bondTypeSet = !empty($selectedPO['bond_type_selection']);
                    $btmaApproved = ($selectedPO['btma_money_status'] == 'available');
                    $bondProaptoSet = ($selectedPO['bond_type_selection'] == 'bond_proapto');
                    $isCleared = $bondTypeSet && ($btmaApproved || $bondProaptoSet);
                ?>
                <div class="po-details">
                    <h3>PO: <?php echo htmlspecialchars($selectedPO['po_no']); ?>
                        <span style="background: #3498db; color: white; padding: 3px 12px; border-radius: 10px; font-size: 13px; margin-left: 10px;">Shipment <?php echo intval($selectedShipment['shipment_number']); ?> of <?php echo $shipmentCount; ?></span>
                    </h3>

                    <!-- Container/Shipment Type Info -->
                    <div class="container-info <?php echo $isRoadAir ? ($shipmentMode == 'by_road' ? 'road' : 'air') : $containerType; ?>">
                        <?php if ($shipmentMode == 'by_road'): ?>
                        <h4>By Road Shipment</h4>
                        <p><strong>Info:</strong> Track consignment landing date.</p>
                        <?php elseif ($shipmentMode == 'by_air'): ?>
                        <h4>By Air Shipment</h4>
                        <p><strong>Info:</strong> Track consignment landing date.</p>
                        <?php elseif ($containerType == 'fcl'): ?>
                        <h4>FCL - Full Container Load</h4>
                        <p><strong>Rules:</strong> Port demurrage starts after 4 days. Container detention charge starts after 14 days.</p>
                        <?php if ($landingDate): ?>
                        <p>Days since landing: <span class="<?php echo $isOverdue ? 'deadline-warning' : 'deadline-ok'; ?>"><?php echo $daysElapsed; ?> days</span>
                        <?php echo $isOverdue ? ' - Charges may apply!' : ' - Within free period'; ?></p>
                        <?php endif; ?>
                        <?php elseif ($containerType == 'lcl'): ?>
                        <h4>LCL - Loose Container Load</h4>
                        <p><strong>Rules:</strong> Goes to shed first. Charge starts after 4 days of Destuffing. Destuffing required before receiving.</p>
                        <?php else: ?>
                        <h4>Bulk Shipment</h4>
                        <p><strong>Rules:</strong> Ship berthing date and demurrage tracking only.</p>
                        <?php endif; ?>
                    </div>

                    <div class="detail-row">
                        <?php if ($isRoadAir): ?>
                        <div class="detail-item"><label>Shipment Mode</label><span style="color: #17a2b8;"><?php echo strtoupper(str_replace('_', ' ', $shipmentMode)); ?></span></div>
                        <div class="detail-item"><label>Document Number</label><span><?php echo htmlspecialchars($selectedPO['truck_receipt_number'] ?? $selectedPO['airway_bill_number'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Endorsed Docs Shared</label><span><?php echo $selectedPO['endorsed_copy_sharing_date'] ? date('d-m-Y', strtotime($selectedPO['endorsed_copy_sharing_date'])) : 'N/A'; ?></span></div>
                        <?php else: ?>
                        <div class="detail-item"><label>CNF Agent</label><span><?php echo htmlspecialchars($selectedPO['cnf_agent_name'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>BL Number</label><span><?php echo htmlspecialchars($selectedShipment['bl_number'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Sent to CNF</label><span><?php echo $selectedPO['doc_sent_to_cnf_date'] ? date('d-m-Y', strtotime($selectedPO['doc_sent_to_cnf_date'])) : 'N/A'; ?></span></div>
                        <?php endif; ?>
                        <div class="detail-item"><label>Payment Type</label><span style="color: #9b59b6;"><?php
                            $pt = strtoupper($selectedPO['payment_type'] ?? 'N/A');
                            $lt = $selectedPO['lc_type'] ?? '';
                            echo $pt;
                            if ($lt) echo ' (' . ucfirst($lt) . ')';
                            if ($lt == 'deferred' && !empty($selectedPO['lc_deferred_days'])) echo ' - ' . $selectedPO['lc_deferred_days'] . ' days';
                        ?></span></div>
                    </div>

                    <form method="POST">
                        <input type="hidden" name="po_id" value="<?php echo $selectedPoId; ?>">
                        <input type="hidden" name="shipment_id" value="<?php echo $selectedShipmentId; ?>">

                        <div class="form-box">
                            <h4><?php echo $isRoadAir ? 'Consignment Details' : ($containerType == 'bulk' ? 'Berthing & Demurrage' : 'Container/Port Details'); ?></h4>

                            <?php if ($isRoadAir): ?>
                            <!-- ROAD/AIR: Consignment Landing Date only -->
                            <div style="display: grid; grid-template-columns: 1fr; gap: 15px; max-width: 350px;">
                                <div class="form-group">
                                    <label>Consignment Landing Date</label>
                                    <input type="date" name="container_landing_date" value="<?php echo $selectedPO['container_landing_date'] ?? ''; ?>">
                                    <small style="color: #7f8c8d;">Date consignment arrived</small>
                                </div>
                            </div>

                            <?php elseif ($containerType == 'bulk'): ?>
                            <!-- BULK: Ship Berthing Date + Demurrage Amount only -->
                            <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 15px;">
                                <div class="form-group">
                                    <label>Ship Berthing Date</label>
                                    <input type="date" name="container_landing_date" value="<?php echo $selectedPO['container_landing_date'] ?? ''; ?>">
                                    <small style="color: #7f8c8d;">Date ship berthed at port</small>
                                </div>
                                <div class="form-group">
                                    <label>Demurrage Amount (BDT)</label>
                                    <input type="number" name="port_demurrage_amount" value="<?php echo $selectedPO['port_demurrage_amount'] ?? ''; ?>" step="0.01" min="0" placeholder="0.00">
                                    <small style="color: #7f8c8d;">Demurrage charge amount</small>
                                </div>
                            </div>

                            <?php elseif ($containerType == 'lcl'): ?>
                            <!-- LCL: Landing + Demurrage Start + Destuffing Date -->
                            <div class="form-grid">
                                <div class="form-group">
                                    <label>Container Landing Date</label>
                                    <input type="date" name="container_landing_date" value="<?php echo $selectedPO['container_landing_date'] ?? ''; ?>" onchange="calculateDates()">
                                    <small style="color: #7f8c8d;">From CNF agent</small>
                                </div>
                                <div class="form-group">
                                    <label>Port Demurrage Start Date (after 4 days)</label>
                                    <input type="date" name="port_demurrage_start_date" value="<?php echo $selectedPO['port_demurrage_start_date'] ?? ''; ?>" id="demurrage_date">
                                    <small style="color: #7f8c8d;">Landing + 4 days</small>
                                </div>
                                <div class="form-group">
                                    <label>Destuffing Date (after 4 days)</label>
                                    <input type="date" name="destuffing_date" value="<?php echo $selectedPO['destuffing_date'] ?? ''; ?>" id="destuffing_date">
                                    <small style="color: #7f8c8d;">Landing + 4 days</small>
                                </div>
                            </div>
                            <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 15px; margin-top: 15px;">
                                <div class="form-group">
                                    <label>Port Demurrage Amount (BDT)</label>
                                    <input type="number" name="port_demurrage_amount" value="<?php echo $selectedPO['port_demurrage_amount'] ?? ''; ?>" step="0.01" min="0" placeholder="0.00">
                                    <small style="color: #7f8c8d;">Amount charged for port demurrage</small>
                                </div>
                                <div class="form-group">
                                    <label>Depot Charge Amount (BDT)</label>
                                    <input type="number" name="depot_charge_amount" value="<?php echo $selectedPO['depot_charge_amount'] ?? ''; ?>" step="0.01" min="0" placeholder="0.00">
                                    <small style="color: #7f8c8d;">Depot/warehouse charge amount</small>
                                </div>
                            </div>

                            <?php else: ?>
                            <!-- FCL: Full set of fields -->
                            <div class="form-grid">
                                <div class="form-group">
                                    <label>Container Landing Date</label>
                                    <input type="date" name="container_landing_date" value="<?php echo $selectedPO['container_landing_date'] ?? ''; ?>" onchange="calculateDates()">
                                    <small style="color: #7f8c8d;">From CNF agent</small>
                                </div>
                                <div class="form-group">
                                    <label>Port Demurrage Start Date (after 4 days)</label>
                                    <input type="date" name="port_demurrage_start_date" value="<?php echo $selectedPO['port_demurrage_start_date'] ?? ''; ?>" id="demurrage_date">
                                    <small style="color: #7f8c8d;">Landing + 4 days</small>
                                </div>
                                <div class="form-group">
                                    <label>Container Detention Charge Start Date (after 14 days)</label>
                                    <input type="date" name="detention_charge_date" value="<?php echo $selectedPO['detention_charge_date'] ?? ''; ?>" id="detention_date">
                                    <small style="color: #7f8c8d;">Landing + 14 days</small>
                                </div>
                            </div>
                            <div class="form-grid" style="margin-top: 15px;">
                                <div class="form-group">
                                    <label>Port Demurrage Amount (BDT)</label>
                                    <input type="number" name="port_demurrage_amount" value="<?php echo $selectedPO['port_demurrage_amount'] ?? ''; ?>" step="0.01" min="0" placeholder="0.00">
                                    <small style="color: #7f8c8d;">Amount charged for port demurrage</small>
                                </div>
                                <div class="form-group">
                                    <label>Container Detention Amount (BDT)</label>
                                    <input type="number" name="container_demurrage_amount" value="<?php echo $selectedPO['container_demurrage_amount'] ?? ''; ?>" step="0.01" min="0" placeholder="0.00">
                                    <small style="color: #7f8c8d;">Amount charged for container detention</small>
                                </div>
                                <div class="form-group">
                                    <label>Depot Charge Amount (BDT)</label>
                                    <input type="number" name="depot_charge_amount" value="<?php echo $selectedPO['depot_charge_amount'] ?? ''; ?>" step="0.01" min="0" placeholder="0.00">
                                    <small style="color: #7f8c8d;">Depot/warehouse charge amount</small>
                                </div>
                            </div>
                            <?php endif; ?>

                            <div class="form-group" style="margin-top: 15px;">
                                <label>Logistics Remarks</label>
                                <textarea name="logistics_remarks" rows="3" style="width:100%; padding:10px; border:1px solid #ddd; border-radius:5px; font-family:inherit; font-size:14px;" placeholder="Any notes..."><?php echo htmlspecialchars($selectedPO['logistics_remarks'] ?? ''); ?></textarea>
                            </div>
                        </div>

                        <div style="display: flex; gap: 15px; margin-top: 20px;">
                            <button type="submit" name="save_data" class="btn btn-success">Save</button>
                            <?php if ($selectedPO['container_landing_date']): ?>
                                <a href="14-bond-department.php?po_id=<?php echo $selectedPoId; ?>" class="btn btn-primary">
                                    Next: Bond Department
                                </a>
                            <?php endif; ?>
                        </div>

                        <?php if ($isCleared): ?>
                        <div style="background: #d4edda; border: 2px solid #27ae60; border-radius: 8px; padding: 15px; margin-top: 15px;">
                            <h4 style="color: #155724; margin: 0 0 10px 0;">Cleared through Bond/Finance</h4>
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
                            <h4 style="color: #721c24; margin: 0 0 10px 0;">Over 4 Days - Charges Apply!</h4>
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
                        const demurrageEl = document.getElementById('demurrage_date');
                        if (demurrageEl) {
                            const demurrage = new Date(landing);
                            demurrage.setDate(demurrage.getDate() + 4);
                            demurrageEl.value = demurrage.toISOString().split('T')[0];
                        }
                        <?php if ($containerType == 'fcl'): ?>
                        const detentionEl = document.getElementById('detention_date');
                        if (detentionEl) {
                            const detention = new Date(landing);
                            detention.setDate(detention.getDate() + 14);
                            detentionEl.value = detention.toISOString().split('T')[0];
                        }
                        <?php elseif ($containerType == 'lcl'): ?>
                        const destuffingEl = document.getElementById('destuffing_date');
                        if (destuffingEl) {
                            const destuffing = new Date(landing);
                            destuffing.setDate(destuffing.getDate() + 4);
                            destuffingEl.value = destuffing.toISOString().split('T')[0];
                        }
                        <?php endif; ?>
                    }
                }
                </script>
                <?php else: ?>
                <div style="text-align: center; padding: 50px; color: #7f8c8d;"><h3>Select a shipment from the left panel</h3></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>
<?php include 'includes/footer.php'; ?>
