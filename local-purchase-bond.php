<?php
/**
 * Local Purchase - VAT Chalan Bond Review (Bond Department)
 * Review chalan items, approve/reject with raw material deduction
 */
require_once 'auth/session.php';
requirePageAccess(__FILE__);

$conn = getDBConnection();
$user = getCurrentUser();
$message = '';
$messageType = '';

// Helper: find matching raw material for an item (by HS code then name)
function findMatchingRM($item, $rawMats) {
    $itemCode = trim($item['item_code'] ?? '');
    $itemName = strtolower(trim($item['item_name'] ?? ''));
    $itemCodeNorm = str_replace(['.', ' '], '', $itemCode);

    // Try HS code matching first
    foreach ($rawMats as $rm) {
        $hsCode = trim($rm['hs_code'] ?? '');
        $hsCodeNorm = str_replace(['.', ' '], '', $hsCode);

        if ($itemCodeNorm !== '' && $hsCodeNorm !== '') {
            if ($itemCodeNorm === $hsCodeNorm) return $rm;
            if (strlen($hsCodeNorm) >= 4 && strpos($itemCodeNorm, $hsCodeNorm) === 0) return $rm;
            if (strlen($itemCodeNorm) >= 4 && strpos($hsCodeNorm, $itemCodeNorm) === 0) return $rm;
            if (strlen($itemCodeNorm) >= 4 && strlen($hsCodeNorm) >= 4 && substr($itemCodeNorm, 0, 4) === substr($hsCodeNorm, 0, 4)) return $rm;
        }
    }

    // Fallback: name matching
    foreach ($rawMats as $rm) {
        $rmName = strtolower(trim($rm['description'] ?? ''));
        if ($itemName !== '' && $rmName !== '') {
            if (strpos($itemName, $rmName) !== false || strpos($rmName, $itemName) !== false) return $rm;
        }
    }

    return null;
}

// Helper: update parent chalan status
function updateChalanStatus($conn, $chalanId) {
    $res = $conn->query("SELECT COUNT(*) as total,
        SUM(CASE WHEN bond_status = 'pending' THEN 1 ELSE 0 END) as pending
        FROM vat_chalan_items WHERE chalan_id = $chalanId");
    $row = $res->fetch_assoc();
    if ($row['pending'] == 0) {
        $status = 'completed';
    } elseif ($row['pending'] < $row['total']) {
        $status = 'partially_processed';
    } else {
        $status = 'pending';
    }
    $conn->query("UPDATE vat_chalans SET status = '$status', updated_at = NOW() WHERE id = $chalanId");
}

// Handle manual RM match save
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_rm_match'])) {
    $item_id = intval($_POST['item_id'] ?? 0);
    $rm_id = intval($_POST['rm_id'] ?? 0);
    $chalan_id = intval($_POST['chalan_id'] ?? 0);
    if ($item_id > 0 && $rm_id > 0) {
        $stmt = $conn->prepare("UPDATE vat_chalan_items SET matched_rm_id = ? WHERE id = ? AND bond_status = 'pending'");
        $stmt->bind_param("ii", $rm_id, $item_id);
        $stmt->execute();
        $stmt->close();
        $message = 'Raw material linked.';
        $messageType = 'success';
    }
}

// Handle approve item
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['approve_item'])) {
    $item_id = intval($_POST['item_id'] ?? 0);
    $chalan_id = intval($_POST['chalan_id'] ?? 0);
    $bond_remarks = trim($_POST['bond_remarks'] ?? '');

    // Fetch item (double-deduction prevention: only process if pending)
    $prevCheck = $conn->query("SELECT * FROM vat_chalan_items WHERE id = $item_id AND bond_status = 'pending'");
    $itemRow = $prevCheck ? $prevCheck->fetch_assoc() : null;

    if ($itemRow) {
        // Load raw materials
        $rmAll = [];
        $rmResult = $conn->query("SELECT id, hs_code, description, remaining_balance FROM raw_materials");
        if ($rmResult) { while ($rm = $rmResult->fetch_assoc()) { $rmAll[] = $rm; } }

        // Find match: manual match first, then auto-match
        $matched = null;
        if (!empty($itemRow['matched_rm_id'])) {
            foreach ($rmAll as $rm) {
                if ($rm['id'] == $itemRow['matched_rm_id']) { $matched = $rm; break; }
            }
        }
        if (!$matched) {
            $fakeItem = ['item_code' => $itemRow['item_hs_code'] ?? '', 'item_name' => $itemRow['item_name'] ?? ''];
            $matched = findMatchingRM($fakeItem, $rmAll);
        }

        $rmId = $matched ? $matched['id'] : null;
        $userId = intval($_SESSION['user_id']);

        $stmt = $conn->prepare("UPDATE vat_chalan_items SET bond_status = 'approved', bond_remarks = ?, matched_rm_id = ?, bond_processed_at = NOW(), bond_processed_by = ? WHERE id = ? AND bond_status = 'pending'");
        $stmt->bind_param("siii", $bond_remarks, $rmId, $userId, $item_id);
        $stmt->execute();

        if ($stmt->affected_rows > 0 && $matched) {
            // Deduct from raw materials
            $qty = floatval($itemRow['item_qty']);
            $newBalance = max(0, floatval($matched['remaining_balance']) - $qty);
            $stmtD = $conn->prepare("UPDATE raw_materials SET remaining_balance = ?, updated_at = NOW() WHERE id = ?");
            $stmtD->bind_param("di", $newBalance, $matched['id']);
            $stmtD->execute();
            $stmtD->close();
            $message = "Item approved. Deducted " . number_format($qty, 2) . " from " . htmlspecialchars($matched['description']) . ".";
        } elseif ($stmt->affected_rows > 0) {
            $message = "Item approved (no matching raw material for deduction).";
        } else {
            $message = "Item was already processed.";
        }
        $messageType = 'success';
        $stmt->close();

        updateChalanStatus($conn, $chalan_id);
    }
}

// Handle reject item
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reject_item'])) {
    $item_id = intval($_POST['item_id'] ?? 0);
    $chalan_id = intval($_POST['chalan_id'] ?? 0);
    $bond_remarks = trim($_POST['bond_remarks'] ?? '');
    $userId = intval($_SESSION['user_id']);

    $stmt = $conn->prepare("UPDATE vat_chalan_items SET bond_status = 'rejected', bond_remarks = ?, bond_processed_at = NOW(), bond_processed_by = ? WHERE id = ? AND bond_status = 'pending'");
    $stmt->bind_param("sii", $bond_remarks, $userId, $item_id);
    $stmt->execute();
    if ($stmt->affected_rows > 0) {
        $message = 'Item rejected.';
        $messageType = 'success';
    }
    $stmt->close();

    updateChalanStatus($conn, $chalan_id);
}

// Get selected chalan
$selectedChalanId = intval($_GET['chalan_id'] ?? ($_POST['chalan_id'] ?? 0));
$selectedChalan = null;
$chalanItems = [];

if ($selectedChalanId > 0) {
    $res = $conn->query("SELECT * FROM vat_chalans WHERE id = $selectedChalanId");
    if ($res) $selectedChalan = $res->fetch_assoc();

    $itemRes = $conn->query("SELECT * FROM vat_chalan_items WHERE chalan_id = $selectedChalanId ORDER BY id");
    if ($itemRes) { while ($row = $itemRes->fetch_assoc()) { $chalanItems[] = $row; } }
}

// Load raw materials for matching display
$rmAll = [];
$rmResult = $conn->query("SELECT id, hs_code, description, remaining_balance, unit_name FROM raw_materials");
if ($rmResult) { while ($rm = $rmResult->fetch_assoc()) { $rmAll[] = $rm; } }

// Get pending chalans for left panel
$pendingChalans = [];
$pendingResult = $conn->query("
    SELECT vc.*, COUNT(vci.id) as total_items,
           SUM(CASE WHEN vci.bond_status = 'pending' THEN 1 ELSE 0 END) as pending_items,
           SUM(CASE WHEN vci.bond_status = 'approved' THEN 1 ELSE 0 END) as approved_items
    FROM vat_chalans vc
    JOIN vat_chalan_items vci ON vc.id = vci.chalan_id
    GROUP BY vc.id
    HAVING pending_items > 0
    ORDER BY vc.created_at DESC
");
if ($pendingResult) { while ($row = $pendingResult->fetch_assoc()) { $pendingChalans[] = $row; } }

$conn->close();
?>

<?php include 'includes/head.php'; ?>
<?php include 'includes/sidebar.php'; ?>
<?php include 'includes/header.php'; ?>

<style>
    .alert { padding: 15px; margin-bottom: 20px; border-radius: 5px; }
    .success { background-color: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
    .error { background-color: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }

    .po-card { background: white; border: 2px solid #ddd; border-radius: 8px; padding: 15px; margin-bottom: 15px; cursor: pointer; transition: all 0.2s; }
    .po-card:hover { border-color: #9b59b6; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
    .po-card.active { border-color: #9b59b6; background: #f3e8fd; }
    .po-card h4 { margin: 0 0 8px 0; color: #2c3e50; }
    .po-card p { margin: 4px 0; font-size: 13px; color: #7f8c8d; }

    .badge { padding: 3px 10px; border-radius: 10px; font-size: 11px; font-weight: 600; display: inline-block; }
    .badge-pending { background: #ffc107; color: #000; }
    .badge-approved { background: #27ae60; color: white; }
    .badge-rejected { background: #e74c3c; color: white; }
    .badge-no-match { background: #95a5a6; color: white; }

    .po-details { background: white; border: 2px solid #9b59b6; border-radius: 8px; padding: 20px; }
    .detail-row { display: flex; gap: 30px; flex-wrap: wrap; margin-bottom: 15px; }
    .detail-item { flex: 1; min-width: 150px; }
    .detail-item label { display: block; font-size: 11px; color: #7f8c8d; text-transform: uppercase; }
    .detail-item span { font-size: 15px; font-weight: 600; color: #2c3e50; }

    .items-table { width: 100%; border-collapse: collapse; font-size: 13px; margin-top: 15px; }
    .items-table th { background: #9b59b6; color: white; padding: 10px; text-align: left; }
    .items-table td { padding: 10px; border: 1px solid #ddd; vertical-align: top; }
    .items-table tr:nth-child(even) { background: #f9f9f9; }

    .btn { padding: 8px 16px; border: none; border-radius: 5px; cursor: pointer; font-size: 13px; font-weight: 600; }
    .btn-approve { background: #27ae60; color: white; }
    .btn-reject { background: #e74c3c; color: white; }
    .btn-link-rm { background: #3498db; color: white; }
    .btn-sm { padding: 5px 10px; font-size: 11px; }
    .btn:hover { opacity: 0.9; }

    .rm-info { font-size: 12px; color: #2c3e50; background: #e8f8f5; padding: 6px 10px; border-radius: 4px; margin-top: 5px; }
    .rm-warning { font-size: 12px; color: #856404; background: #fff3cd; padding: 6px 10px; border-radius: 4px; margin-top: 5px; }
    .rm-danger { font-size: 12px; color: #721c24; background: #f8d7da; padding: 6px 10px; border-radius: 4px; margin-top: 5px; }

    .action-form { display: inline-block; }
    .action-form input[type="text"] { padding: 5px 8px; border: 1px solid #ddd; border-radius: 4px; font-size: 12px; width: 150px; }

    .rm-select { padding: 5px; border: 1px solid #ddd; border-radius: 4px; font-size: 12px; max-width: 200px; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>VAT Chalan - Bond Review</h1>
        <p style="color: #7f8c8d; margin-bottom: 20px;">Review local purchase items and approve/reject for bond deduction</p>

        <?php if ($message): ?>
            <div class="alert <?php echo $messageType; ?>"><?php echo htmlspecialchars($message); ?></div>
        <?php endif; ?>

        <div style="display: grid; grid-template-columns: 350px 1fr; gap: 20px;">
            <!-- Left Panel: Pending Chalans -->
            <div>
                <h3 style="margin-top: 0;">Pending Chalans</h3>
                <?php if (!empty($pendingChalans)): ?>
                    <?php foreach ($pendingChalans as $ch): ?>
                    <div class="po-card <?php echo ($selectedChalanId == $ch['id']) ? 'active' : ''; ?>"
                         onclick="location.href='local-purchase-bond.php?chalan_id=<?php echo $ch['id']; ?>'">
                        <h4><?php echo htmlspecialchars($ch['chalan_no']); ?></h4>
                        <p><strong>Date:</strong> <?php echo date('d-m-Y', strtotime($ch['chalan_date'])); ?></p>
                        <?php if ($ch['supplier_name']): ?>
                        <p><strong>Supplier:</strong> <?php echo htmlspecialchars($ch['supplier_name']); ?></p>
                        <?php endif; ?>
                        <p><strong>Items:</strong> <?php echo intval($ch['pending_items']); ?> of <?php echo intval($ch['total_items']); ?> pending</p>
                    </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p style="color: #7f8c8d; font-style: italic;">No chalans pending review.</p>
                <?php endif; ?>
            </div>

            <!-- Right Panel -->
            <div>
                <?php if ($selectedChalan): ?>
                <div class="po-details">
                    <h3>Chalan: <?php echo htmlspecialchars($selectedChalan['chalan_no']); ?></h3>

                    <div class="detail-row">
                        <div class="detail-item">
                            <label>Chalan Number</label>
                            <span><?php echo htmlspecialchars($selectedChalan['chalan_no']); ?></span>
                        </div>
                        <div class="detail-item">
                            <label>Chalan Date</label>
                            <span><?php echo date('d-m-Y', strtotime($selectedChalan['chalan_date'])); ?></span>
                        </div>
                        <div class="detail-item">
                            <label>Supplier</label>
                            <span><?php echo htmlspecialchars($selectedChalan['supplier_name'] ?: 'N/A'); ?></span>
                        </div>
                    </div>

                    <?php if ($selectedChalan['remarks']): ?>
                    <div style="margin-bottom: 15px; padding: 10px; background: #f8f9fa; border-radius: 5px;">
                        <small style="color: #7f8c8d;">Remarks:</small>
                        <p style="margin: 5px 0 0 0;"><?php echo htmlspecialchars($selectedChalan['remarks']); ?></p>
                    </div>
                    <?php endif; ?>

                    <h4>Items for Review</h4>
                    <table class="items-table">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Item Name</th>
                                <th>Qty</th>
                                <th>HS Code</th>
                                <th>Matched Raw Material</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($chalanItems as $i => $ci):
                                // Auto-match for display
                                $autoMatch = null;
                                if (!empty($ci['matched_rm_id'])) {
                                    foreach ($rmAll as $rm) {
                                        if ($rm['id'] == $ci['matched_rm_id']) { $autoMatch = $rm; break; }
                                    }
                                }
                                if (!$autoMatch && $ci['bond_status'] === 'pending') {
                                    $fakeItem = ['item_code' => $ci['item_hs_code'] ?? '', 'item_name' => $ci['item_name'] ?? ''];
                                    $autoMatch = findMatchingRM($fakeItem, $rmAll);
                                }
                            ?>
                            <tr>
                                <td><?php echo $i + 1; ?></td>
                                <td><?php echo htmlspecialchars($ci['item_name']); ?></td>
                                <td style="text-align: right;"><?php echo number_format($ci['item_qty'], 2); ?></td>
                                <td><code><?php echo htmlspecialchars($ci['item_hs_code'] ?: '-'); ?></code></td>
                                <td>
                                    <?php if ($autoMatch): ?>
                                        <div class="rm-info">
                                            <strong><?php echo htmlspecialchars($autoMatch['description']); ?></strong><br>
                                            Balance: <?php echo number_format($autoMatch['remaining_balance'], 2); ?> <?php echo htmlspecialchars($autoMatch['unit_name'] ?? ''); ?>
                                            <?php
                                            $afterDeduct = floatval($autoMatch['remaining_balance']) - floatval($ci['item_qty']);
                                            if ($afterDeduct < 0): ?>
                                                <br><span style="color: #e74c3c; font-weight: 600;">After: <?php echo number_format(max(0, $afterDeduct), 2); ?> (insufficient!)</span>
                                            <?php else: ?>
                                                <br><span style="color: #27ae60;">After: <?php echo number_format($afterDeduct, 2); ?></span>
                                            <?php endif; ?>
                                        </div>
                                    <?php elseif ($ci['bond_status'] === 'pending'): ?>
                                        <div class="rm-warning">No auto-match found</div>
                                        <!-- Manual RM linking -->
                                        <form method="POST" style="margin-top: 5px;">
                                            <input type="hidden" name="chalan_id" value="<?php echo $selectedChalanId; ?>">
                                            <input type="hidden" name="item_id" value="<?php echo $ci['id']; ?>">
                                            <select name="rm_id" class="rm-select" required>
                                                <option value="">-- Link RM --</option>
                                                <?php foreach ($rmAll as $rm): ?>
                                                <option value="<?php echo $rm['id']; ?>"><?php echo htmlspecialchars($rm['description']); ?> (<?php echo number_format($rm['remaining_balance'], 2); ?>)</option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" name="save_rm_match" class="btn btn-link-rm btn-sm">Link</button>
                                        </form>
                                    <?php else: ?>
                                        <span style="color: #7f8c8d;">-</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($ci['bond_status'] === 'pending'): ?>
                                        <form method="POST" class="action-form" style="margin-bottom: 5px;">
                                            <input type="hidden" name="chalan_id" value="<?php echo $selectedChalanId; ?>">
                                            <input type="hidden" name="item_id" value="<?php echo $ci['id']; ?>">
                                            <input type="text" name="bond_remarks" placeholder="Remarks" style="margin-bottom: 5px; display: block; width: 100%;">
                                            <button type="submit" name="approve_item" class="btn btn-approve btn-sm">Approve</button>
                                            <button type="submit" name="reject_item" class="btn btn-reject btn-sm">Reject</button>
                                        </form>
                                    <?php elseif ($ci['bond_status'] === 'approved'): ?>
                                        <span class="badge badge-approved">Approved</span>
                                        <?php if ($ci['bond_remarks']): ?>
                                            <small style="display: block; color: #7f8c8d; margin-top: 3px;"><?php echo htmlspecialchars($ci['bond_remarks']); ?></small>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge badge-rejected">Rejected</span>
                                        <?php if ($ci['bond_remarks']): ?>
                                            <small style="display: block; color: #7f8c8d; margin-top: 3px;"><?php echo htmlspecialchars($ci['bond_remarks']); ?></small>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else: ?>
                <div style="text-align: center; padding: 50px; color: #7f8c8d;">
                    <h3>Select a chalan from the list</h3>
                    <p>Click on any pending chalan to review its items</p>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>

<?php include 'includes/footer.php'; ?>
