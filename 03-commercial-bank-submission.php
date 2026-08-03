<?php
/**
 * Step 3: Commercial Department - Bank Submission & LC
 * After Bond approval, Commercial submits to bank and shares draft LC
 */
require_once 'auth/session.php';
requirePageAccess(__FILE__);

$conn = getDBConnection();
$user = getCurrentUser();
$message = '';
$messageType = '';

// Helper: column exists
function tableExists($conn, $table) {
    $safeTable = $conn->real_escape_string($table);
    $res = $conn->query("SHOW TABLES LIKE '$safeTable'");
    return $res && $res->num_rows > 0;
}

function columnExists($conn, $table, $column) {
    $safeTable = $conn->real_escape_string($table);
    $safeCol = $conn->real_escape_string($column);
    $res = $conn->query("SHOW COLUMNS FROM `$safeTable` LIKE '$safeCol'");
    return $res && $res->num_rows > 0;
}

$hasPaymentType = columnExists($conn, 'purchase_orders', 'payment_type');
$hasLcType = columnExists($conn, 'purchase_orders', 'lc_type');
$hasDeferredDays = columnExists($conn, 'purchase_orders', 'lc_deferred_days');
$hasPoLcAmount = columnExists($conn, 'purchase_orders', 'po_lc_amount');
$hasBankName = columnExists($conn, 'purchase_orders', 'bank_name');
$hasLienBankId = columnExists($conn, 'purchase_orders', 'lien_bank_id');
$hasLienBanks = tableExists($conn, 'lien_banks');

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_commercial'])) {
    $po_id = intval($_POST['po_id'] ?? 0);
    $action = trim($_POST['action'] ?? 'submit');
    $bank_submission_date = !empty($_POST['bank_submission_date']) ? $_POST['bank_submission_date'] : null;
    $draft_lc_sharing_date = !empty($_POST['draft_lc_sharing_date']) ? $_POST['draft_lc_sharing_date'] : null;
    $commercial_remarks = trim($_POST['commercial_remarks'] ?? '');
    $payment_type = trim($_POST['payment_type'] ?? '');
    $lc_type = trim($_POST['lc_type'] ?? '');
    $lc_deferred_days = trim($_POST['lc_deferred_days'] ?? '');
    $lc_deferred_days = $lc_deferred_days === '' ? null : intval($lc_deferred_days);

    if ($po_id > 0) {
        $sql = "UPDATE purchase_orders SET
            bank_submission_date = ?, draft_lc_sharing_date = ?, commercial_remarks = ?";
        $types = "sss";
        $params = [$bank_submission_date, $draft_lc_sharing_date, $commercial_remarks];

        if ($hasPaymentType) {
            $sql .= ", payment_type = ?";
            $types .= "s";
            $params[] = $payment_type;
        }
        if ($hasLcType) {
            $sql .= ", lc_type = ?";
            $types .= "s";
            $params[] = $lc_type;
        }
        if ($hasDeferredDays) {
            $sql .= ", lc_deferred_days = ?";
            $types .= "i";
            $params[] = $lc_deferred_days;
        }

        $sql .= ", updated_at = NOW() WHERE id = ?";
        $types .= "i";
        $params[] = $po_id;

        $stmt = $conn->prepare($sql);
        if ($stmt) {
            $bind = [$types];
            foreach ($params as $k => $v) {
                $bind[] = &$params[$k];
            }
            call_user_func_array([$stmt, 'bind_param'], $bind);
        }

        if ($stmt && $stmt->execute()) {
            $message = 'Commercial details saved successfully!';
            $messageType = 'success';

            if ($action === 'submit') {
                $conn->query("UPDATE purchase_orders SET commercial_status='submitted', status='commercial_processing', updated_at=NOW() WHERE id=$po_id");

                // For local import type, auto-create shipment record for per-shipment workflow
                $poCheck = $conn->query("SELECT import_type, current_shipment_id FROM purchase_orders WHERE id = $po_id");
                $poData = $poCheck ? $poCheck->fetch_assoc() : null;
                if ($poData && $poData['import_type'] === 'local' && empty($poData['current_shipment_id'])) {
                    $stmtShip = $conn->prepare("INSERT INTO shipments (po_id, shipment_number, shipment_mode, current_step, created_at, updated_at) VALUES (?, 1, 'from_local_warehouse', 'local_bank_submitted', NOW(), NOW())");
                    $stmtShip->bind_param("i", $po_id);
                    if ($stmtShip->execute()) {
                        $newShipmentId = $conn->insert_id;
                        // Create shipment_items for all PO items (full ordered qty)
                        $itemsRes = $conn->query("SELECT id, ordered_qty FROM po_items WHERE po_id = $po_id");
                        if ($itemsRes) {
                            $stmtItem = $conn->prepare("INSERT INTO shipment_items (po_id, shipment_id, po_item_id, shipped_qty) VALUES (?, ?, ?, ?)");
                            while ($it = $itemsRes->fetch_assoc()) {
                                $stmtItem->bind_param("iiid", $po_id, $newShipmentId, $it['id'], $it['ordered_qty']);
                                $stmtItem->execute();
                            }
                            $stmtItem->close();
                        }
                        // Update PO tracking fields
                        $conn->query("UPDATE purchase_orders SET current_shipment_id = $newShipmentId, shipment_count = 1, shipment_mode = 'from_local_warehouse' WHERE id = $po_id");
                    }
                    $stmtShip->close();
                }
            }
        } else {
            $message = 'Error: ' . ($stmt ? $stmt->error : $conn->error);
            $messageType = 'error';
        }
        if ($stmt) $stmt->close();
    }
}

// Get selected PO
$selectedPoId = intval($_GET['po_id'] ?? 0);
$selectedPO = null;
$poItems = [];
$displayBankName = '';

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

    if ($selectedPO) {
        if ($hasBankName && !empty($selectedPO['bank_name'])) {
            $displayBankName = trim($selectedPO['bank_name']);
        } elseif ($hasLienBankId && $hasLienBanks && !empty($selectedPO['lien_bank_id'])) {
            $bankId = intval($selectedPO['lien_bank_id']);
            $bankRes = $conn->query("SELECT name FROM lien_banks WHERE id = $bankId LIMIT 1");
            if ($bankRes && $bankRow = $bankRes->fetch_assoc()) {
                $displayBankName = trim($bankRow['name']);
            }
        }
    }
}

// Get all POs approved by Bond (ready for commercial)
$pendingPOs = [];
$pendingResult = $conn->query("
    SELECT po.*, r.req_no, r.department, 
           COUNT(pi.id) as item_count, SUM(pi.total_amount) as total_amount
    FROM purchase_orders po
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    LEFT JOIN po_items pi ON po.id = pi.po_id
    WHERE (
        po.bond_status = 'approved'
        OR po.bond_type = 'no_bond'
    )
    AND (po.commercial_status IS NULL OR po.commercial_status != 'submitted')
    AND po.po_no IS NOT NULL AND po.po_no != ''
    GROUP BY po.id
    ORDER BY po.bond_approval_date DESC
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
    
    .badge { padding: 5px 12px; border-radius: 20px; font-size: 11px; font-weight: 600; }
    .badge-im4 { background: #3498db; color: white; }
    .badge-im7 { background: #9b59b6; color: white; }
    .badge-btma { background: #f39c12; color: white; }
    .badge-local { background: #27ae60; color: white; }
    .badge-submitted { background: #17a2b8; color: white; }
    .badge-pending { background: #ffc107; color: #000; }
    
    .po-details { background: white; border: 2px solid #3498db; border-radius: 8px; padding: 20px; }
    .po-details h3 { margin-top: 0; color: #2c3e50; }
    .detail-row { display: flex; gap: 30px; flex-wrap: wrap; margin-bottom: 15px; }
    .detail-item { flex: 1; min-width: 150px; }
    .detail-item label { display: block; font-size: 11px; color: #7f8c8d; text-transform: uppercase; }
    .detail-item span { font-size: 15px; font-weight: 600; color: #2c3e50; }
    
    .items-table { width: 100%; border-collapse: collapse; font-size: 13px; margin-top: 15px; }
    .items-table th { background: #2c3e50; color: white; padding: 12px; text-align: left; }
    .items-table td { padding: 10px; border: 1px solid #ddd; }
    .items-table tr:nth-child(even) { background: #f9f9f9; }
    
    .commercial-form { background: #e8f4fd; border: 2px solid #3498db; border-radius: 8px; padding: 20px; margin-top: 20px; }
    .commercial-form h4 { margin: 0 0 15px 0; color: #2c3e50; }
    
    .timeline { margin-top: 20px; }
    .timeline-item { display: flex; gap: 15px; margin-bottom: 15px; }
    .timeline-dot { width: 12px; height: 12px; border-radius: 50%; background: #ddd; margin-top: 5px; }
    .timeline-dot.completed { background: #27ae60; }
    .timeline-dot.current { background: #3498db; }
    .timeline-content { flex: 1; }
    .timeline-content strong { display: block; color: #2c3e50; }
    .timeline-content small { color: #7f8c8d; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>🏦 Commercial Department - Bank & LC</h1>
        <p style="color: #7f8c8d; margin-bottom: 20px;">Submit to bank and share draft LC with Purchase</p>
        
        <?php if ($message): ?>
            <div class="alert <?php echo $messageType; ?>"><?php echo htmlspecialchars($message); ?></div>
        <?php endif; ?>

        <div style="display: grid; grid-template-columns: 350px 1fr; gap: 20px;">
            <div>
                <h3 style="margin-top: 0;">Pending POs</h3>
                <?php if (!empty($pendingPOs)): ?>
                    <?php foreach ($pendingPOs as $po): ?>
                    <div class="po-card <?php echo ($selectedPoId == $po['id']) ? 'active' : ''; ?>" 
                         onclick="window.location.href='03-commercial-bank-submission.php?po_id=<?php echo $po['id']; ?>'">
                        <div class="po-card-header">
                            <h4>PO Number: <?php echo htmlspecialchars($po['po_no']); ?></h4>
                            <span class="badge badge-<?php echo $po['import_type'] ?? 'im4'; ?>">
                                <?php echo strtoupper($po['import_type'] ?? 'N/A'); ?>
                            </span>
                        </div>
                        <div class="po-card-body">
                            <p><strong>Req:</strong> <?php echo htmlspecialchars($po['req_no']); ?></p>
                            <p><strong>Supplier:</strong> <?php echo htmlspecialchars($po['supplier_name'] ?? 'N/A'); ?></p>
                            <p><strong>Amount:</strong> <?php echo formatCurrency($po['total_amount'] ?? 0, $po['currency'] ?? 'BDT'); ?></p>
                            <p><strong>Bond Approved:</strong> <?php echo $po['bond_approval_date'] ? date('d-m-Y', strtotime($po['bond_approval_date'])) : 'N/A'; ?></p>
                            <?php if ($po['commercial_status'] == 'submitted'): ?>
                            <span class="badge badge-submitted" style="margin-top: 5px;">✓ Bank Submitted</span>
                            <?php else: ?>
                            <span class="badge badge-pending" style="margin-top: 5px;">Pending</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p style="color: #7f8c8d; font-style: italic;">No bond-approved POs found.</p>
                <?php endif; ?>
            </div>

            <div>
                <?php if ($selectedPO): ?>
                <div class="po-details">
                    <h3>PO Details: PO Number <?php echo htmlspecialchars($selectedPO['po_no']); ?></h3>
                    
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
                            <label>PI Number</label>
                            <span><?php echo htmlspecialchars($selectedPO['pi_number'] ?? 'N/A'); ?></span>
                        </div>
                        <div class="detail-item">
                            <label>Supplier</label>
                            <span><?php echo htmlspecialchars($selectedPO['supplier_name'] ?? 'N/A'); ?></span>
                        </div>
                        <?php if ($hasPoLcAmount && !empty($selectedPO['po_lc_amount'])): ?>
                        <div class="detail-item">
                            <label>PO/LC Amount</label>
                            <span style="color:#27ae60; font-size:16px;"><?php echo formatCurrency($selectedPO['po_lc_amount'], $selectedPO['currency'] ?? 'BDT'); ?></span>
                        </div>
                        <?php endif; ?>
                    </div>
                    
                    <div class="detail-row">
                        <div class="detail-item">
                            <label>Import Type</label>
                            <span class="badge badge-<?php echo $selectedPO['import_type'] ?? 'im4'; ?>">
                                <?php echo strtoupper($selectedPO['import_type'] ?? 'N/A'); ?>
                            </span>
                            <?php if ($selectedPO['import_type'] == 'im7' && $selectedPO['im7_option']): ?>
                            <small style="display: block; margin-top: 5px; color: #9b59b6;">
                                <?php 
                                $options = [
                                    'bank_guarantee' => '🏦 Bank Guarantee',
                                    'entitlement_extension' => '📈 Entitlement Extension',
                                    'unconditional_disposal' => '✅ Unconditional Disposal'
                                ];
                                echo $options[$selectedPO['im7_option']] ?? $selectedPO['im7_option'];
                                ?>
                            </small>
                            <?php endif; ?>
                        </div>
                        <div class="detail-item">
                            <label>Bond Approval Date</label>
                            <span><?php echo $selectedPO['bond_approval_date'] ? date('d-m-Y', strtotime($selectedPO['bond_approval_date'])) : 'N/A'; ?></span>
                        </div>
                        <div class="detail-item">
                            <label>PO Date</label>
                            <span><?php echo $selectedPO['po_date'] ? date('d-m-Y', strtotime($selectedPO['po_date'])) : 'N/A'; ?></span>
                        </div>
                        <?php if ($displayBankName !== ''): ?>
                        <div class="detail-item">
                            <label>Bank Name</label>
                            <span><?php echo htmlspecialchars($displayBankName); ?></span>
                        </div>
                        <?php endif; ?>
                    </div>

                    <div class="timeline">
                        <h4 style="margin-bottom: 15px;">Progress Timeline</h4>
                        <div class="timeline-item">
                            <div class="timeline-dot completed"></div>
                            <div class="timeline-content">
                                <strong>1. Requisition Created</strong>
                                <small>Req: <?php echo htmlspecialchars($selectedPO['req_no']); ?></small>
                            </div>
                        </div>
                        <div class="timeline-item">
                            <div class="timeline-dot completed"></div>
                            <div class="timeline-content">
                                <strong>2. PO Created</strong>
                                <small><?php echo $selectedPO['po_date'] ? date('d-m-Y', strtotime($selectedPO['po_date'])) : ''; ?></small>
                            </div>
                        </div>
                        <?php if (($selectedPO['bond_type'] ?? 'bond') !== 'no_bond'): ?>
                        <div class="timeline-item">
                            <div class="timeline-dot completed"></div>
                            <div class="timeline-content">
                                <strong>2.5. Bond Approved</strong>
                                <small><?php echo $selectedPO['bond_approval_date'] ? date('d-m-Y', strtotime($selectedPO['bond_approval_date'])) : ''; ?> - <?php echo strtoupper($selectedPO['import_type'] ?? ''); ?></small>
                            </div>
                        </div>
                        <?php endif; ?>
                        <div class="timeline-item">
                            <div class="timeline-dot <?php echo $selectedPO['bank_submission_date'] ? 'completed' : 'current'; ?>"></div>
                            <div class="timeline-content">
                                <strong>3. Bank Submission</strong>
                                <small><?php echo $selectedPO['bank_submission_date'] ? date('d-m-Y', strtotime($selectedPO['bank_submission_date'])) : 'Pending...'; ?></small>
                            </div>
                        </div>
                        <div class="timeline-item">
                            <div class="timeline-dot <?php echo $selectedPO['draft_lc_sharing_date'] ? 'completed' : ''; ?>"></div>
                            <div class="timeline-content">
                                <strong>3. Draft LC Shared</strong>
                                <small><?php echo $selectedPO['draft_lc_sharing_date'] ? date('d-m-Y', strtotime($selectedPO['draft_lc_sharing_date'])) : 'Pending...'; ?></small>
                            </div>
                        </div>
                    </div>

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

                    <div class="commercial-form">
                        <h4>📋 Bank & LC Details</h4>
                        <form method="POST" action="">
                            <input type="hidden" name="po_id" value="<?php echo $selectedPoId; ?>">
                            
                            <div class="form-grid">
                                <div class="form-group">
                                    <label>Payment Type *</label>
                                    <select name="payment_type" id="payment_type" required onchange="toggleLcFields()">
                                        <option value="">-- Select Payment Type --</option>
                                        <option value="lc" <?php echo (($selectedPO['payment_type'] ?? '') === 'lc') ? 'selected' : ''; ?>>LC</option>
                                        <option value="edf" <?php echo (($selectedPO['payment_type'] ?? '') === 'edf') ? 'selected' : ''; ?>>EDF</option>
                                        <option value="tt" <?php echo (($selectedPO['payment_type'] ?? '') === 'tt') ? 'selected' : ''; ?>>TT (Telegraphic Transfer)</option>
                                        <option value="cad" <?php echo (($selectedPO['payment_type'] ?? '') === 'cad') ? 'selected' : ''; ?>>CAD (Cash Against Documents)</option>
                                    </select>
                                </div>
                                <div class="form-group" id="lc_type_group" style="display:none;">
                                    <label>LC Type</label>
                                    <select name="lc_type" id="lc_type" onchange="toggleDeferredDays()">
                                        <option value="">-- Select LC Type --</option>
                                        <option value="sight" <?php echo (($selectedPO['lc_type'] ?? '') === 'sight') ? 'selected' : ''; ?>>Sight LC</option>
                                        <option value="deferred" <?php echo (($selectedPO['lc_type'] ?? '') === 'deferred') ? 'selected' : ''; ?>>Deferred LC</option>
                                        <option value="upas" <?php echo (($selectedPO['lc_type'] ?? '') === 'upas') ? 'selected' : ''; ?>>UPAS</option>
                                    </select>
                                </div>
                                <div class="form-group" id="lc_deferred_days_group" style="display:none;">
                                    <label>Deferred Days</label>
                                    <input type="number" name="lc_deferred_days" min="0" step="1"
                                           value="<?php echo htmlspecialchars($selectedPO['lc_deferred_days'] ?? ''); ?>">
                                </div>
                                <div class="form-group">
                                    <label>Bank Submission Date</label>
                                    <input type="date" name="bank_submission_date" 
                                           value="<?php echo $selectedPO['bank_submission_date'] ?? ''; ?>">
                                    <small style="color: #7f8c8d;">Date documents submitted to bank</small>
                                </div>
                                <div class="form-group">
                                    <label>Draft LC Sharing Date</label>
                                    <input type="date" name="draft_lc_sharing_date" 
                                           value="<?php echo $selectedPO['draft_lc_sharing_date'] ?? ''; ?>">
                                    <small style="color: #7f8c8d;">Date draft LC shared with Purchase</small>
                                </div>
                            </div>
                            
                            <div class="form-group">
                                <label>Commercial Remarks</label>
                                <textarea name="commercial_remarks" rows="3" placeholder="Any notes or remarks..."><?php echo htmlspecialchars($selectedPO['commercial_remarks'] ?? ''); ?></textarea>
                            </div>
                            
                            <div style="display: flex; gap: 15px; margin-top: 15px;">
                                <input type="hidden" name="save_commercial" value="1">
                                <button type="submit" name="action" value="save" class="btn" style="background:#6c757d;color:white;">💾 Save</button>
                                <button type="submit" name="action" value="submit" class="btn btn-success">✅ Submit →</button>
                                <?php if ($selectedPO['bank_submission_date']):
                                    if (($selectedPO['import_type'] ?? '') == 'local'): ?>
                                    <a href="14-bond-department.php?po_id=<?php echo $selectedPoId; ?>&shipment_id=<?php echo intval($selectedPO['current_shipment_id'] ?? 0); ?>" class="btn btn-primary" style="text-decoration: none;">
                                        Next: Bond Department →
                                    </a>
                                    <?php else: ?>
                                    <a href="04-purchase-buyer-feedback.php?po_id=<?php echo $selectedPoId; ?>" class="btn btn-primary" style="text-decoration: none;">
                                        Next: Purchase Feedback →
                                    </a>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </form>
                    </div>
                </div>
                <?php else: ?>
                <div style="text-align: center; padding: 50px; color: #7f8c8d;">
                    <h3>👈 Select a PO from the list</h3>
                    <p>Click on any bond-approved PO to process bank submission</p>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>

<?php include 'includes/footer.php'; ?>

<script>
function toggleLcFields() {
    const paymentType = document.getElementById('payment_type');
    const lcGroup = document.getElementById('lc_type_group');
    if (!paymentType || !lcGroup) return;
    const isLc = paymentType.value === 'lc';
    lcGroup.style.display = isLc ? 'block' : 'none';
    if (!isLc) {
        document.getElementById('lc_type').value = '';
        toggleDeferredDays();
    }
}

function toggleDeferredDays() {
    const lcType = document.getElementById('lc_type');
    const deferredGroup = document.getElementById('lc_deferred_days_group');
    if (!lcType || !deferredGroup) return;
    deferredGroup.style.display = lcType.value === 'deferred' ? 'block' : 'none';
    if (lcType.value !== 'deferred') {
        const input = deferredGroup.querySelector('input');
        if (input) input.value = '';
    }
}

document.addEventListener('DOMContentLoaded', function() {
    toggleLcFields();
    toggleDeferredDays();
});
</script>
