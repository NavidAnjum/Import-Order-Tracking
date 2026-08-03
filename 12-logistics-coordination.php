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

function coordinationTableExists($conn, $table) {
    $safe = $conn->real_escape_string($table);
    $res = @$conn->query("SHOW TABLES LIKE '$safe'");
    return $res && $res->num_rows > 0;
}

function coordinationColumnExists($conn, $table, $column) {
    $table = $conn->real_escape_string($table);
    $column = $conn->real_escape_string($column);
    $res = @$conn->query("SHOW COLUMNS FROM `$table` LIKE '$column'");
    return $res && $res->num_rows > 0;
}

function ensureAssessmentHsCodeColumn($conn) {
    if (!coordinationColumnExists($conn, 'po_items', 'assessment_hs_code')) {
        $afterHsCode = coordinationColumnExists($conn, 'po_items', 'hs_code') ? " AFTER hs_code" : "";
        @$conn->query("ALTER TABLE po_items ADD COLUMN assessment_hs_code VARCHAR(100) NULL$afterHsCode");
    }
    return coordinationColumnExists($conn, 'po_items', 'assessment_hs_code');
}

function ensureHsCodesTableForCoordination($conn) {
    $createSql = "
        CREATE TABLE IF NOT EXISTS hs_codes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            sl_no INT NULL,
            description TEXT NOT NULL,
            code VARCHAR(100) NOT NULL,
            remarks TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY unique_code_description (code, description(191))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ";
    return @$conn->query($createSql);
}

$hasAssessmentHsCode = ensureAssessmentHsCodeColumn($conn);
$hasPoItemsHsCode = coordinationColumnExists($conn, 'po_items', 'hs_code');
$hasPoItemsDeclaration = coordinationColumnExists($conn, 'po_items', 'declaration');

// AJAX: create a new HS code for assessment use.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_hs_code'])) {
    header('Content-Type: application/json');

    $code = trim($_POST['code'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $remarks = trim($_POST['remarks'] ?? '');

    if ($code === '' || $description === '') {
        echo json_encode(['success' => false, 'message' => 'HS Code and Declaration are required.']);
        exit;
    }

    if (!ensureHsCodesTableForCoordination($conn)) {
        echo json_encode(['success' => false, 'message' => 'Unable to create HS code table.']);
        exit;
    }

    $stmt = $conn->prepare("SELECT id, code, description FROM hs_codes WHERE code = ? AND description = ? LIMIT 1");
    if ($stmt) {
        $stmt->bind_param("ss", $code, $description);
        $stmt->execute();
        $existing = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($existing) {
            echo json_encode([
                'success' => true,
                'id' => intval($existing['id']),
                'code' => $existing['code'],
                'description' => $existing['description'],
                'message' => 'HS code already exists.'
            ]);
            exit;
        }
    }

    $stmt = $conn->prepare("INSERT INTO hs_codes (code, description, remarks) VALUES (?, ?, ?)");
    if (!$stmt) {
        echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
        exit;
    }
    $stmt->bind_param("sss", $code, $description, $remarks);
    if (!$stmt->execute()) {
        echo json_encode(['success' => false, 'message' => 'Unable to create HS code: ' . $stmt->error]);
        $stmt->close();
        exit;
    }

    $newId = $stmt->insert_id;
    $stmt->close();
    echo json_encode([
        'success' => true,
        'id' => intval($newId),
        'code' => $code,
        'description' => $description,
        'message' => 'HS code created.'
    ]);
    exit;
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_data'])) {
    $po_id = intval($_POST['po_id'] ?? 0);
    $action = trim($_POST['action'] ?? 'submit');
    $container_landing_date = !empty($_POST['container_landing_date']) ? $_POST['container_landing_date'] : null;
    $detention_charge_date = !empty($_POST['detention_charge_date']) ? $_POST['detention_charge_date'] : null;
    $port_demurrage_start_date = !empty($_POST['port_demurrage_start_date']) ? $_POST['port_demurrage_start_date'] : null;
    $destuffing_date = !empty($_POST['destuffing_date']) ? $_POST['destuffing_date'] : null;
    $port_demurrage_amount = floatval($_POST['port_demurrage_amount'] ?? 0);
    $container_demurrage_amount = floatval($_POST['container_demurrage_amount'] ?? 0);
    $depot_charge_amount = floatval($_POST['depot_charge_amount'] ?? 0);
    $logistics_remarks = trim($_POST['logistics_remarks'] ?? '');
    $duty_amount = floatval($_POST['duty_amount'] ?? 0);

    if ($po_id > 0) {
        $stmt = $conn->prepare("UPDATE purchase_orders SET
            container_landing_date = ?, detention_charge_date = ?, port_demurrage_start_date = ?,
            destuffing_date = ?, port_demurrage_amount = ?, container_demurrage_amount = ?, depot_charge_amount = ?,
            duty_amount = ?, logistics_remarks = ?,
            updated_at = NOW() WHERE id = ?");
        $stmt->bind_param("ssssddddsi", $container_landing_date, $detention_charge_date, $port_demurrage_start_date, $destuffing_date, $port_demurrage_amount, $container_demurrage_amount, $depot_charge_amount, $duty_amount, $logistics_remarks, $po_id);
        if ($stmt->execute()) {
            $message = 'Logistics details saved!';
            $messageType = 'success';
        }
        $stmt->close();

        if ($hasAssessmentHsCode && isset($_POST['assessment_hs_code']) && is_array($_POST['assessment_hs_code'])) {
            $declaredMap = [];
            $declaredSelect = $hasPoItemsHsCode ? "hs_code" : "'' as hs_code";
            $itemRes = $conn->query("SELECT id, $declaredSelect FROM po_items WHERE po_id = $po_id");
            if ($itemRes) {
                while ($itemRow = $itemRes->fetch_assoc()) {
                    $declaredMap[intval($itemRow['id'])] = trim((string)($itemRow['hs_code'] ?? ''));
                }
            }

            $itemStmt = $conn->prepare("UPDATE po_items SET assessment_hs_code = ? WHERE id = ? AND po_id = ?");
            if ($itemStmt) {
                foreach ($_POST['assessment_hs_code'] as $itemId => $assessmentHsCode) {
                    $itemId = intval($itemId);
                    if ($itemId <= 0 || !array_key_exists($itemId, $declaredMap)) {
                        continue;
                    }

                    $assessmentHsCode = trim((string)$assessmentHsCode);
                    if ($assessmentHsCode === $declaredMap[$itemId]) {
                        $assessmentHsCode = '';
                    }

                    $itemStmt->bind_param("sii", $assessmentHsCode, $itemId, $po_id);
                    $itemStmt->execute();
                }
                $itemStmt->close();
            }
        }

        if ($action === 'submit') {
            $conn->query("UPDATE purchase_orders SET status='logistics_processing', updated_at=NOW() WHERE id=$po_id");
            // Update shipment current_step
            $shipment_id = intval($_POST['shipment_id'] ?? 0);
            if ($shipment_id > 0) {
                $conn->query("UPDATE shipments SET current_step = 'coordination_done' WHERE id = $shipment_id");
            }
        }
    }
}

// Get selected PO and shipment
$selectedPoId = intval($_GET['po_id'] ?? ($_POST['po_id'] ?? 0));
$selectedShipmentId = intval($_GET['shipment_id'] ?? ($_POST['shipment_id'] ?? 0));
$selectedPO = null;
$selectedShipment = null;
$poItems = [];
$hsCodes = [];

if ($selectedPoId > 0) {
    $poResult = $conn->query("SELECT po.*, r.req_no, r.department FROM purchase_orders po LEFT JOIN requisitions r ON po.requisition_id = r.id WHERE po.id = $selectedPoId");
    if ($poResult) $selectedPO = $poResult->fetch_assoc();
}

if ($selectedShipmentId > 0) {
    $shResult = $conn->query("SELECT * FROM shipments WHERE id = $selectedShipmentId");
    if ($shResult) $selectedShipment = $shResult->fetch_assoc();
}

if ($selectedPoId > 0) {
    $assessmentSelect = $hasAssessmentHsCode ? "assessment_hs_code" : "'' as assessment_hs_code";
    $hsCodeSelect = $hasPoItemsHsCode ? "hs_code" : "'' as hs_code";
    $declarationSelect = $hasPoItemsDeclaration ? "declaration" : "'' as declaration";
    $itemsResult = $conn->query("SELECT id, item_code, item_name, uom, ordered_qty, $hsCodeSelect, $declarationSelect, $assessmentSelect FROM po_items WHERE po_id = $selectedPoId ORDER BY id ASC");
    if ($itemsResult) {
        while ($item = $itemsResult->fetch_assoc()) {
            $poItems[] = $item;
        }
    }
}

if (coordinationTableExists($conn, 'hs_codes')) {
    $hsRes = $conn->query("
        SELECT id, code, description
        FROM hs_codes
        WHERE TRIM(code) != ''
          AND UPPER(TRIM(description)) NOT IN ('TOTAL', 'TOTAL =')
          AND NOT (TRIM(code) = '-' AND UPPER(TRIM(description)) LIKE 'TOTAL%')
        ORDER BY id ASC
    ");
    if ($hsRes) {
        while ($hs = $hsRes->fetch_assoc()) {
            $hsCodes[] = $hs;
        }
    }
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
    .assessment-table-wrap { overflow-x: auto; margin-top: 15px; border: 1px solid #ddd; border-radius: 8px; background: #fff; }
    .assessment-table { width: 100%; border-collapse: collapse; min-width: 760px; font-size: 12px; }
    .assessment-table th { background: #2c3e50; color: #fff; padding: 10px; text-align: left; text-transform: uppercase; font-size: 11px; letter-spacing: 0.3px; }
    .assessment-table td { padding: 10px; border-bottom: 1px solid #eee; vertical-align: middle; }
    .assessment-table tr:last-child td { border-bottom: none; }
    .assessment-table select { width: 100%; padding: 8px; border: 1px solid #d5dbe0; border-radius: 5px; background: #fff; font-size: 12px; }
    .assessment-hs-cell { display: grid; grid-template-columns: minmax(180px, 1fr) 32px; gap: 6px; align-items: center; }
    .hs-create-btn { width: 32px; height: 32px; border: 0; border-radius: 5px; background: #95a5a6; color: #fff; font-weight: 700; cursor: pointer; }
    .hs-create-btn:hover { background: #16a085; }
    .declared-hs { display: inline-block; padding: 4px 8px; border-radius: 5px; background: #eef2f5; color: #2c3e50; font-weight: 700; }
    .item-code-text { display: block; max-width: 150px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-family: Consolas, monospace; font-size: 11px; }
    .item-muted { color: #7f8c8d; font-size: 11px; }
    .hs-modal-overlay { position: fixed; inset: 0; background: rgba(0,0,0,0.55); display: none; align-items: center; justify-content: center; z-index: 2000; padding: 20px; }
    .hs-modal-overlay.show { display: flex; }
    .hs-modal { width: min(520px, 100%); background: #fff; border-radius: 10px; overflow: hidden; box-shadow: 0 20px 60px rgba(0,0,0,0.3); }
    .hs-modal-header { background: #2c3e50; color: #fff; padding: 14px 18px; display: flex; justify-content: space-between; align-items: center; }
    .hs-modal-header h3 { margin: 0; font-size: 18px; }
    .hs-modal-close { border: 0; background: rgba(255,255,255,0.18); color: #fff; border-radius: 50%; width: 30px; height: 30px; cursor: pointer; }
    .hs-modal-body { padding: 18px; }
    .hs-modal-field { margin-bottom: 13px; }
    .hs-modal-field label { display: block; margin-bottom: 5px; font-weight: 600; font-size: 13px; }
    .hs-modal-field input, .hs-modal-field textarea { width: 100%; box-sizing: border-box; padding: 10px; border: 1px solid #d5dbe0; border-radius: 5px; font-family: inherit; }
    .hs-modal-actions { display: flex; gap: 10px; justify-content: flex-end; }
    .hs-modal-message { display: none; margin-bottom: 12px; padding: 10px; border-radius: 5px; font-size: 13px; }
    .hs-modal-message.error { display: block; background: #f8d7da; color: #721c24; }
    .hs-modal-message.success { display: block; background: #d4edda; color: #155724; }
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
                        <?php if (!empty($selectedShipment['invoice_amount']) && floatval($selectedShipment['invoice_amount']) > 0): ?>
                        <div class="detail-item"><label>Invoice Amount</label><span style="color: #27ae60; font-size: 16px; font-weight: 700;"><?php echo formatCurrency($selectedShipment['invoice_amount'], $selectedPO['currency'] ?? 'BDT'); ?></span></div>
                        <?php endif; ?>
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

                            <div class="form-group" style="margin-top: 15px; max-width: 350px;">
                                <label>Duty Amount (BDT)</label>
                                <input type="number" name="duty_amount" value="<?php echo $selectedPO['duty_amount'] ?? ''; ?>" step="0.01" min="0" placeholder="0.00">
                                <small style="color: #7f8c8d;">Customs duty amount paid</small>
                            </div>

                            <?php if (!empty($poItems)): ?>
                            <div style="margin-top: 20px;">
                                <h4 style="margin: 0 0 5px 0;">Assessment HS Code</h4>
                                <p style="margin: 0 0 10px 0; color: #7f8c8d; font-size: 13px;">Select only if assessment HS code is different from declared HS code.</p>
                                <div class="assessment-table-wrap">
                                    <table class="assessment-table">
                                        <thead>
                                            <tr>
                                                <th style="width: 42px;">#</th>
                                                <th style="width: 170px;">Item Code</th>
                                                <th>Item Name</th>
                                                <th style="width: 135px;">Declared HS</th>
                                                <th style="width: 230px;">Assessment HS Code</th>
                                                <th style="width: 95px; text-align:right;">PO Qty</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($poItems as $idx => $item):
                                                $declaredHs = trim((string)($item['hs_code'] ?? ''));
                                                $assessmentHs = trim((string)($item['assessment_hs_code'] ?? ''));
                                                $assessmentHsInList = false;
                                            ?>
                                            <tr>
                                                <td><?php echo $idx + 1; ?></td>
                                                <td>
                                                    <span class="item-code-text" title="<?php echo htmlspecialchars($item['item_code'] ?? ''); ?>"><?php echo htmlspecialchars($item['item_code'] ?? '-'); ?></span>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($item['item_name'] ?? '-'); ?>
                                                    <?php if (!empty($item['declaration'])): ?>
                                                    <div class="item-muted">Declaration: <?php echo htmlspecialchars($item['declaration']); ?></div>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <?php if ($declaredHs !== ''): ?>
                                                    <span class="declared-hs"><?php echo htmlspecialchars($declaredHs); ?></span>
                                                    <?php else: ?>
                                                    <span class="item-muted">Not declared</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <div class="assessment-hs-cell">
                                                        <select name="assessment_hs_code[<?php echo intval($item['id']); ?>]" class="assessment-hs-select">
                                                            <option value="">Same as declared</option>
                                                            <?php foreach ($hsCodes as $hs): ?>
                                                            <?php if ($assessmentHs !== '' && $assessmentHs === $hs['code']) { $assessmentHsInList = true; } ?>
                                                            <option value="<?php echo htmlspecialchars($hs['code']); ?>" data-code="<?php echo htmlspecialchars($hs['code']); ?>" data-description="<?php echo htmlspecialchars($hs['description'] ?? ''); ?>" <?php echo $assessmentHs === $hs['code'] ? 'selected' : ''; ?>>
                                                                <?php echo htmlspecialchars($hs['code']); ?> - <?php echo htmlspecialchars($hs['description'] ?? ''); ?>
                                                            </option>
                                                            <?php endforeach; ?>
                                                            <?php if ($assessmentHs !== '' && !$assessmentHsInList): ?>
                                                            <option value="<?php echo htmlspecialchars($assessmentHs); ?>" data-code="<?php echo htmlspecialchars($assessmentHs); ?>" data-description="" selected>
                                                                <?php echo htmlspecialchars($assessmentHs); ?>
                                                            </option>
                                                            <?php endif; ?>
                                                        </select>
                                                        <button type="button" class="hs-create-btn" onclick="openHsModal(this)" title="Create HS Code">+</button>
                                                    </div>
                                                </td>
                                                <td style="text-align:right; font-weight:600;"><?php echo number_format(floatval($item['ordered_qty'] ?? 0), 2); ?></td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            <?php endif; ?>

                            <div class="form-group" style="margin-top: 15px;">
                                <label>Logistics Remarks</label>
                                <textarea name="logistics_remarks" rows="3" style="width:100%; padding:10px; border:1px solid #ddd; border-radius:5px; font-family:inherit; font-size:14px;" placeholder="Any notes..."><?php echo htmlspecialchars($selectedPO['logistics_remarks'] ?? ''); ?></textarea>
                            </div>
                        </div>

                        <div style="display: flex; gap: 15px; margin-top: 20px;">
                            <input type="hidden" name="save_data" value="1">
                            <button type="submit" name="action" value="save" class="btn" style="background:#6c757d;color:white;">💾 Save</button>
                            <button type="submit" name="action" value="submit" class="btn btn-success">✅ Submit →</button>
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
<div class="hs-modal-overlay" id="hsModalOverlay" onclick="if(event.target === this) closeHsModal();">
    <div class="hs-modal">
        <div class="hs-modal-header">
            <h3>Create HS Code</h3>
            <button type="button" class="hs-modal-close" onclick="closeHsModal()">x</button>
        </div>
        <div class="hs-modal-body">
            <div id="hsModalMessage" class="hs-modal-message"></div>
            <div class="hs-modal-field">
                <label for="newHsCode">HS Code</label>
                <input type="text" id="newHsCode" placeholder="Example: 5208.39.00">
            </div>
            <div class="hs-modal-field">
                <label for="newHsDeclaration">Declaration</label>
                <textarea id="newHsDeclaration" rows="3" placeholder="Description / declaration for this HS code"></textarea>
            </div>
            <div class="hs-modal-field">
                <label for="newHsRemarks">Remarks</label>
                <input type="text" id="newHsRemarks" placeholder="Optional">
            </div>
            <div class="hs-modal-actions">
                <button type="button" class="btn" style="background:#6c757d;color:white;" onclick="closeHsModal()">Cancel</button>
                <button type="button" class="btn btn-success" id="saveHsCodeBtn" onclick="saveNewHsCode()">Create</button>
            </div>
        </div>
    </div>
</div>
<script>
let hsModalRow = null;

function setHsModalMessage(message, type) {
    const box = document.getElementById('hsModalMessage');
    if (!box) return;
    box.textContent = message || '';
    box.className = message ? 'hs-modal-message ' + (type || 'error') : 'hs-modal-message';
}

function openHsModal(btn) {
    hsModalRow = btn.closest('tr');
    const overlay = document.getElementById('hsModalOverlay');
    if (!overlay || !hsModalRow) return;

    const selected = hsModalRow.querySelector('.assessment-hs-select');
    const option = selected ? selected.options[selected.selectedIndex] : null;
    document.getElementById('newHsCode').value = option?.dataset?.code || '';
    document.getElementById('newHsDeclaration').value = option?.dataset?.description || '';
    document.getElementById('newHsRemarks').value = '';
    setHsModalMessage('', '');
    overlay.classList.add('show');
    document.getElementById('newHsCode').focus();
}

function closeHsModal() {
    const overlay = document.getElementById('hsModalOverlay');
    if (overlay) overlay.classList.remove('show');
    hsModalRow = null;
}

function upsertHsOption(selectEl, hs) {
    if (!selectEl || !hs) return;
    let option = Array.from(selectEl.options).find(opt => opt.value === hs.code);

    if (!option) {
        option = document.createElement('option');
        option.value = hs.code;
        selectEl.appendChild(option);
    }

    option.dataset.code = hs.code;
    option.dataset.description = hs.description;
    option.textContent = hs.code + ' - ' + hs.description;
}

async function saveNewHsCode() {
    if (!hsModalRow) return;

    const code = document.getElementById('newHsCode').value.trim();
    const description = document.getElementById('newHsDeclaration').value.trim();
    const remarks = document.getElementById('newHsRemarks').value.trim();
    const saveBtn = document.getElementById('saveHsCodeBtn');

    if (!code || !description) {
        setHsModalMessage('HS Code and Declaration are required.', 'error');
        return;
    }

    const body = new URLSearchParams();
    body.set('create_hs_code', '1');
    body.set('code', code);
    body.set('description', description);
    body.set('remarks', remarks);

    saveBtn.disabled = true;
    saveBtn.textContent = 'Creating...';
    setHsModalMessage('', '');

    try {
        const response = await fetch('12-logistics-coordination.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        });
        const result = await response.json();

        if (!result.success) {
            setHsModalMessage(result.message || 'Unable to create HS code.', 'error');
            return;
        }

        document.querySelectorAll('.assessment-hs-select').forEach(selectEl => upsertHsOption(selectEl, result));

        const rowSelect = hsModalRow.querySelector('.assessment-hs-select');
        if (rowSelect) rowSelect.value = result.code;

        setHsModalMessage(result.message || 'HS code created.', 'success');
        setTimeout(closeHsModal, 450);
    } catch (error) {
        setHsModalMessage('Unable to create HS code. Please try again.', 'error');
    } finally {
        saveBtn.disabled = false;
        saveBtn.textContent = 'Create';
    }
}
</script>
<?php include 'includes/footer.php'; ?>
