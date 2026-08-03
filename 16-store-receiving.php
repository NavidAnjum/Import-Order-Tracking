<?php
/**
 * Step 16: Store Department - Receiving
 * Handles full and partial receiving
 */
require_once 'auth/session.php';
requirePageAccess(__FILE__);

$conn = getDBConnection();
$message = '';
$messageType = '';
$user = getCurrentUser();

function columnExists($conn, $table, $column) {
    $table = $conn->real_escape_string($table);
    $column = $conn->real_escape_string($column);
    $res = $conn->query("SHOW COLUMNS FROM `$table` LIKE '$column'");
    return $res && $res->num_rows > 0;
}

function getAssignedUserDivision($conn, $user) {
    if (!empty($user['id']) && columnExists($conn, 'users', 'division_name')) {
        $userId = intval($user['id']);
        $res = $conn->query("SELECT division_name FROM users WHERE id = $userId LIMIT 1");
        if ($res && $row = $res->fetch_assoc()) {
            $division = trim($row['division_name'] ?? '');
            if ($division !== '') {
                return $division;
            }
        }
    }
    return '';
}

$isAdminUser = intval($user['role_id'] ?? 0) === 1;
$assignedDivision = $isAdminUser ? '' : getAssignedUserDivision($conn, $user);
$hasAssignedDivision = $assignedDivision !== '';
$unitVisibilitySql = '';
if ($isAdminUser) {
    $unitVisibilitySql = '';
} elseif ($hasAssignedDivision) {
    $assignedDivisionEsc = $conn->real_escape_string($assignedDivision);
    $unitVisibilitySql = " AND COALESCE(NULLIF(TRIM(r.division_name), ''), 'NTTML') = '$assignedDivisionEsc'";
} else {
    $unitVisibilitySql = " AND 1 = 0";
}


// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_data'])) {
    $po_id = intval($_POST['po_id'] ?? 0);
    $action = trim($_POST['action'] ?? 'submit');
    $shipment_id = intval($_POST['shipment_id'] ?? 0);
    $store_name = trim($_POST['store_name'] ?? '');
    $product_receiving_date = !empty($_POST['product_receiving_date']) ? $_POST['product_receiving_date'] : null;
    $store_remarks = trim($_POST['store_remarks'] ?? '');
    $received_items = $_POST['received_qty'] ?? [];

    $poAccessAllowed = false;
    if ($po_id > 0) {
        $poAccessResult = $conn->query("
            SELECT po.id, COALESCE(NULLIF(TRIM(r.division_name), ''), 'NTTML') AS req_division
            FROM purchase_orders po
            LEFT JOIN requisitions r ON po.requisition_id = r.id
            WHERE po.id = $po_id
            LIMIT 1
        ");
        if ($poAccessResult && $poAccessRow = $poAccessResult->fetch_assoc()) {
            $poDivision = trim($poAccessRow['req_division'] ?? '');
            if ($isAdminUser) {
                $poAccessAllowed = true;
            } elseif ($hasAssignedDivision) {
                $poAccessAllowed = (strcasecmp($poDivision, $assignedDivision) === 0);
            }
        }
    }

    if ($po_id > 0 && $poAccessAllowed) {
        if ($store_name === '') {
            $bondTypeRes = $conn->query("SELECT bond_type FROM purchase_orders WHERE id = $po_id LIMIT 1");
            if ($bondTypeRes && $bondTypeRow = $bondTypeRes->fetch_assoc()) {
                $store_name = (($bondTypeRow['bond_type'] ?? 'bond') === 'no_bond') ? 'non_bond' : 'bond';
            }
        }

        // Calculate total ordered, shipped and received
        $totalOrdered = 0;
        $totalShipped = 0;
        $totalReceived = 0;

        // Get ordered quantities
        $orderedResult = $conn->query("SELECT SUM(ordered_qty) as total FROM po_items WHERE po_id = $po_id");
        if ($orderedResult && $row = $orderedResult->fetch_assoc()) {
            $totalOrdered = floatval($row['total']);
        }

        // Get shipped quantities
        $shippedResult = $conn->query("SELECT SUM(shipped_qty) as total FROM shipment_items WHERE po_id = $po_id");
        if ($shippedResult && $row = $shippedResult->fetch_assoc()) {
            $totalShipped = floatval($row['total']);
        }

        // Save received quantities
        $conn->query("DELETE FROM received_items WHERE po_id = $po_id");
        foreach ($received_items as $item_id => $qty) {
            $qty = floatval($qty);
            if ($qty > 0) {
                $item_id = intval($item_id);
                $conn->query("INSERT INTO received_items (po_id, po_item_id, received_qty, receiving_date) VALUES ($po_id, $item_id, $qty, '$product_receiving_date')");
                $totalReceived += $qty;
            }
        }

        // Determine receiving status: compare against ORDERED qty, not shipped
        if ($totalReceived == 0) {
            $receiving_status = 'pending';
            $status = 'awaiting_receiving';
        } elseif ($totalReceived < $totalOrdered) {
            $receiving_status = 'partial';
            $status = 'partial_received';
        } else {
            $receiving_status = 'completed';
            $status = 'completed';
        }

        $stmt = $conn->prepare("UPDATE purchase_orders SET
            store_name = ?, product_receiving_date = ?, store_remarks = ?,
            receiving_status = ?, updated_at = NOW() WHERE id = ?");
        $stmt->bind_param("ssssi", $store_name, $product_receiving_date, $store_remarks, $receiving_status, $po_id);
        $stmt->execute();
        $stmt->close();

        if ($action === 'submit') {
            $conn->query("UPDATE purchase_orders SET status='$status', updated_at=NOW() WHERE id=$po_id");
            // Advance shipment workflow step
            if ($shipment_id > 0) {
                $conn->query("UPDATE shipments SET current_step = 'received' WHERE id = $shipment_id");
            }
        }

        if ($receiving_status == 'completed') {
            $message = '✅ All items received! Order is now COMPLETE.';
        } else {
            $message = '⚠️ Partial receiving saved. Remaining items pending.';
        }
        $messageType = 'success';
    } elseif ($po_id > 0) {
        $message = 'Access denied: you can only receive shipments for your assigned unit.';
        $messageType = 'error';
    }
}

$selectedPoId = intval($_GET['po_id'] ?? 0);
$selectedShipmentId = intval($_GET['shipment_id'] ?? ($_POST['shipment_id'] ?? 0));
$selectedPO = null;
$selectedShipment = null;
$poItems = [];
$receivedItems = [];
$totalShipped = 0;
$totalReceived = 0;

$totalOrdered = 0;
if ($selectedPoId > 0) {
    $poResult = $conn->query("SELECT po.*, r.req_no, r.department FROM purchase_orders po LEFT JOIN requisitions r ON po.requisition_id = r.id WHERE po.id = $selectedPoId $unitVisibilitySql");
    if ($poResult) $selectedPO = $poResult->fetch_assoc();

    if ($selectedPO) {
        // Fetch selected shipment
        if ($selectedShipmentId > 0) {
            $shipRes = $conn->query("SELECT * FROM shipments WHERE id = $selectedShipmentId AND po_id = $selectedPoId");
            if ($shipRes) $selectedShipment = $shipRes->fetch_assoc();
        }

        $itemsResult = $conn->query("SELECT pi.*, si.shipped_qty FROM po_items pi LEFT JOIN shipment_items si ON pi.id = si.po_item_id AND si.shipment_id = $selectedShipmentId WHERE pi.po_id = $selectedPoId");
        if ($itemsResult) {
            while ($item = $itemsResult->fetch_assoc()) {
                $poItems[] = $item;
                $totalOrdered += floatval($item['ordered_qty'] ?? 0);
                $totalShipped += floatval($item['shipped_qty'] ?? 0);
            }
        }

        $receivedResult = $conn->query("SELECT po_item_id, SUM(received_qty) as received_qty FROM received_items WHERE po_id = $selectedPoId GROUP BY po_item_id");
        if ($receivedResult) {
            while ($r = $receivedResult->fetch_assoc()) {
                $receivedItems[$r['po_item_id']] = floatval($r['received_qty']);
                $totalReceived += floatval($r['received_qty']);
            }
        }
    }
}

// Get shipments ready for store receiving
$pendingShipments = [];
$pendingResult = $conn->query("
    SELECT s.*, po.po_no, po.supplier_name, po.bl_number, po.lc_number,
           po.container_type, po.truck_load_date, po.store_name, po.bond_type,
           po.payment_type, po.lc_type, po.lc_deferred_days,
           r.req_no, r.department,
           COALESCE((SELECT SUM(ordered_qty) FROM po_items WHERE po_id = po.id), 0) as total_ordered,
           COALESCE((SELECT SUM(si2.shipped_qty) FROM shipment_items si2 WHERE si2.shipment_id = s.id), 0) as total_shipped,
           COALESCE((SELECT SUM(ri.received_qty) FROM received_items ri WHERE ri.po_id = po.id), 0) as total_received
    FROM shipments s
    JOIN purchase_orders po ON s.po_id = po.id
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    WHERE s.current_step = 'truck_loaded' $unitVisibilitySql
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
    .po-card:hover { border-color: #27ae60; }
    .po-card.active { border-color: #27ae60; background: #d4edda; }
    .po-card h4 { margin: 0 0 10px 0; }
    .po-card p { margin: 5px 0; font-size: 13px; color: #7f8c8d; }
    .badge-completed { background: #27ae60; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-partial { background: #f39c12; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-pending { background: #ffc107; color: #000; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-bond { background: #9b59b6; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-nonbond { background: #3498db; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .po-details { background: white; border: 2px solid #27ae60; border-radius: 8px; padding: 20px; }
    .detail-row { display: flex; gap: 20px; flex-wrap: wrap; margin-bottom: 15px; }
    .detail-item { flex: 1; min-width: 150px; }
    .detail-item label { font-size: 11px; color: #7f8c8d; display: block; }
    .detail-item span { font-weight: 600; }
    .form-box { background: #d4edda; border: 2px solid #27ae60; border-radius: 8px; padding: 20px; margin-top: 20px; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 5px; font-weight: 600; font-size: 13px; }
    .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; }
    .form-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 15px; }
    .btn { padding: 12px 25px; border: none; border-radius: 5px; cursor: pointer; font-weight: 600; }
    .btn-success { background: #27ae60; color: white; }
    .btn-primary { background: #3498db; color: white; text-decoration: none; }
    .items-table { width: 100%; border-collapse: collapse; font-size: 13px; margin: 15px 0; }
    .items-table th { background: #27ae60; color: white; padding: 10px; text-align: left; }
    .items-table td { padding: 10px; border: 1px solid #ddd; }
    .items-table input { width: 100px; padding: 8px; border: 1px solid #ddd; border-radius: 4px; }
    .store-cards { display: flex; gap: 20px; margin: 15px 0; }
    .store-card { flex: 1; padding: 20px; border: 3px solid #ddd; border-radius: 10px; cursor: pointer; text-align: center; }
    .store-card:hover { border-color: #27ae60; }
    .store-card.selected { border-color: #27ae60; background: #d4edda; }
    .store-card input { display: none; }
    .completed-banner { background: linear-gradient(135deg, #27ae60, #2ecc71); color: white; padding: 20px; border-radius: 10px; text-align: center; margin-bottom: 20px; }
    .completed-banner h2 { margin: 0; }
    .partial-banner { background: linear-gradient(135deg, #f39c12, #e67e22); color: white; padding: 20px; border-radius: 10px; text-align: center; margin-bottom: 20px; }
    .partial-banner h2 { margin: 0; }
    .qty-status { font-size: 11px; margin-top: 5px; }
    .qty-ok { color: #27ae60; }
    .qty-partial { color: #f39c12; }
    .qty-pending { color: #dc3545; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>📦 Store Department - Receiving</h1>
        <p style="color: #7f8c8d;">Step 16: Final step - Record product receiving (supports partial receiving)</p>
        
        <?php if ($message): ?><div class="alert <?php echo $messageType; ?>"><?php echo $message; ?></div><?php endif; ?>

        <div style="display: grid; grid-template-columns: 350px 1fr; gap: 20px;">
            <div>
                <h3>Pending Shipments</h3>
                <?php foreach ($pendingShipments as $ship):
                    $shipTotalOrdered = floatval($ship['total_ordered']);
                    $shipTotalShipped = floatval($ship['total_shipped']);
                    $shipTotalReceived = floatval($ship['total_received']);
                    if ($shipTotalReceived == 0) {
                        $shipStatus = 'pending';
                    } elseif ($shipTotalReceived < $shipTotalOrdered) {
                        $shipStatus = 'partial';
                    } else {
                        $shipStatus = 'completed';
                    }
                ?>
                <?php $shipStoreName = $ship['store_name'] ?: (($ship['bond_type'] ?? 'bond') === 'no_bond' ? 'non_bond' : 'bond'); ?>
                <div class="po-card <?php echo ($selectedShipmentId == $ship['id']) ? 'active' : ''; ?>" onclick="location.href='16-store-receiving.php?po_id=<?php echo $ship['po_id']; ?>&shipment_id=<?php echo $ship['id']; ?>'">
                    <h4><?php echo htmlspecialchars($ship['po_no']); ?> - Shipment <?php echo intval($ship['shipment_number']); ?>
                        <?php if ($shipStatus == 'completed'): ?>
                            <span class="badge-completed">✓ Completed</span>
                        <?php elseif ($shipStatus == 'partial'): ?>
                            <span class="badge-partial">⚠️ Partial</span>
                        <?php else: ?>
                            <span class="badge-pending">Pending</span>
                        <?php endif; ?>
                    </h4>
                    <p>
                        <?php if ($shipStoreName == 'bond'): ?>
                            <span class="badge-bond">Bond Store</span>
                        <?php elseif ($shipStoreName == 'non_bond'): ?>
                            <span class="badge-nonbond">Non-Bond Store</span>
                        <?php endif; ?>
                    </p>
                    <p><strong>BL:</strong> <?php echo htmlspecialchars($ship['bl_number'] ?? 'N/A'); ?></p>
                    <p><strong>Shipped:</strong> <?php echo number_format($shipTotalShipped, 0); ?> / <?php echo number_format($shipTotalOrdered, 0); ?> ordered</p>
                </div>
                <?php endforeach; ?>
                <?php if (empty($pendingShipments)): ?><p style="color: #7f8c8d;">No shipments ready.</p><?php endif; ?>
            </div>

            <div>
                <?php if ($selectedPO && $selectedShipment):
                    $defaultStoreName = (($selectedPO['bond_type'] ?? 'bond') === 'no_bond') ? 'non_bond' : 'bond';
                    $selectedStoreName = $selectedPO['store_name'] ?: $defaultStoreName;
                    // Calculate actual receiving status based on quantities vs ORDERED
                    $allShippedReceived = ($totalReceived >= $totalShipped && $totalShipped > 0);
                    if ($totalReceived == 0) {
                        $calculatedStatus = 'pending';
                    } elseif ($totalReceived >= $totalOrdered && $totalOrdered > 0) {
                        $calculatedStatus = 'completed';
                    } else {
                        $calculatedStatus = 'partial';
                    }
                ?>

                <?php if ($calculatedStatus == 'completed'): ?>
                <div class="completed-banner">
                    <h2>✅ ORDER COMPLETED</h2>
                    <p>All items received on <?php echo $selectedPO['product_receiving_date'] ? date('d-m-Y', strtotime($selectedPO['product_receiving_date'])) : 'N/A'; ?> at <?php echo ucfirst(str_replace('_', '-', $selectedPO['store_name'] ?? 'Store')); ?></p>
                </div>
                <?php elseif ($calculatedStatus == 'partial'): ?>
                <div class="partial-banner">
                    <h2>⚠️ PARTIALLY RECEIVED</h2>
                    <p>Received: <?php echo number_format($totalReceived, 2); ?> / Ordered: <?php echo number_format($totalOrdered, 2); ?>
                    <?php if ($totalOrdered > 0): ?> (<?php echo round(($totalReceived/$totalOrdered)*100, 1); ?>%)<?php endif; ?>
                    <?php if ($allShippedReceived && $totalShipped < $totalOrdered): ?>
                    <br>All shipped items received. Awaiting remaining shipment.
                    <?php endif; ?>
                    </p>
                </div>
                <?php endif; ?>
                
                <div class="po-details">
                    <h3>PO: <?php echo htmlspecialchars($selectedPO['po_no']); ?>
                        <span style="background: #3498db; color: white; padding: 3px 12px; border-radius: 10px; font-size: 13px; margin-left: 10px;">Shipment <?php echo intval($selectedShipment['shipment_number']); ?></span>
                    </h3>

                    <div class="detail-row">
                        <div class="detail-item"><label>BL Number</label><span><?php echo htmlspecialchars($selectedPO['bl_number'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>LC Number</label><span><?php echo htmlspecialchars($selectedPO['lc_number'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Container</label><span><?php echo strtoupper($selectedPO['container_type'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Truck Load Date</label><span><?php echo $selectedPO['truck_load_date'] ? date('d-m-Y', strtotime($selectedPO['truck_load_date'])) : 'N/A'; ?></span></div>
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
                            <h4>🏪 Store Selection</h4>
                            
                            <div class="store-cards">
                                <label class="store-card <?php echo $selectedStoreName == 'non_bond' ? 'selected' : ''; ?>">
                                    <input type="radio" name="store_name" value="non_bond" <?php echo $selectedStoreName == 'non_bond' ? 'checked' : ''; ?> required>
                                    <h4 style="color: #3498db;">🏠 Non-Bond Store</h4>
                                    <p style="font-size: 12px; color: #7f8c8d;">Regular warehouse storage</p>
                                </label>
                                
                                <label class="store-card <?php echo $selectedStoreName == 'bond' ? 'selected' : ''; ?>">
                                    <input type="radio" name="store_name" value="bond" <?php echo $selectedStoreName == 'bond' ? 'checked' : ''; ?>>
                                    <h4 style="color: #9b59b6;">🏛️ Bond Store</h4>
                                    <p style="font-size: 12px; color: #7f8c8d;">Bonded warehouse storage</p>
                                </label>
                            </div>
                            
                            <div class="form-group">
                                <label>Product Receiving Date *</label>
                                <input type="date" name="product_receiving_date" value="<?php echo $selectedPO['product_receiving_date'] ?? ''; ?>" required>
                            </div>
                            
                            <h4 style="margin-top: 20px;">📦 Items Received</h4>
                            <table class="items-table">
                                <thead>
                                    <tr>
                                        <th>Item</th>
                                        <th>Ordered</th>
                                        <th>Shipped</th>
                                        <th>Received Qty *</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($poItems as $item): 
                                    $shipped = floatval($item['shipped_qty'] ?? 0);
                                    $received = floatval($receivedItems[$item['id']] ?? 0);
                                    $remaining = $shipped - $received;
                                    
                                    if ($received >= $shipped && $shipped > 0) {
                                        $statusClass = 'qty-ok';
                                        $statusText = '✓ Complete';
                                    } elseif ($received > 0) {
                                        $statusClass = 'qty-partial';
                                        $statusText = "⚠️ Remaining: " . number_format($remaining, 2);
                                    } else {
                                        $statusClass = 'qty-pending';
                                        $statusText = '❌ Not received';
                                    }
                                ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($item['item_name']); ?></td>
                                    <td style="text-align: right;"><?php echo number_format($item['ordered_qty'], 2); ?></td>
                                    <td style="text-align: right;"><?php echo number_format($shipped, 2); ?></td>
                                    <td>
                                        <input type="number" name="received_qty[<?php echo $item['id']; ?>]"
                                               value="<?php echo $received > 0 ? $received : ($shipped > 0 ? $shipped : ''); ?>"
                                               step="0.01" min="0" max="<?php echo $shipped; ?>"
                                               placeholder="0">
                                    </td>
                                    <td class="<?php echo $statusClass; ?>"><?php echo $statusText; ?></td>
                                </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                            
                            <div class="form-group">
                                <label>Store Remarks</label>
                                <textarea name="store_remarks" rows="3" placeholder="Any notes about receiving (e.g., partial delivery, damaged items, etc.)..."><?php echo htmlspecialchars($selectedPO['store_remarks'] ?? ''); ?></textarea>
                            </div>
                        </div>
                        
                        <div style="display: flex; gap: 15px; margin-top: 20px;">
                            <input type="hidden" name="save_data" value="1">
                            <button type="submit" name="action" value="save" class="btn" style="background:#6c757d;color:white;">💾 Save</button>
                            <button type="submit" name="action" value="submit" class="btn btn-success">✅ Submit →</button>
                            <a href="dashboard.php" class="btn btn-primary">Back to Dashboard</a>
                        </div>
                        
                        <?php if ($calculatedStatus == 'partial'): ?>
                        <div style="background: #fff3cd; border: 2px solid #f39c12; border-radius: 8px; padding: 15px; margin-top: 15px;">
                            <p style="margin: 0; color: #856404;">
                                <strong>⚠️ Partial Receiving:</strong> Some items have not been fully received. 
                                Update the received quantities when remaining items arrive.
                            </p>
                        </div>
                        <?php endif; ?>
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
document.querySelectorAll('.store-card').forEach(card => {
    card.addEventListener('click', function() {
        document.querySelectorAll('.store-card').forEach(c => c.classList.remove('selected'));
        this.classList.add('selected');
    });
});
</script>
<?php include 'includes/footer.php'; ?>
