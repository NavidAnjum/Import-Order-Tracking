<?php
/**
 * Local Purchase - VAT Chalan Entry (Purchase Department)
 * Create and view VAT Chalans with items from bond item list
 */
require_once 'auth/session.php';
requirePageAccess(__FILE__);

$conn = getDBConnection();
$user = getCurrentUser();
$message = '';
$messageType = '';

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_chalan'])) {
    $chalan_no = trim($_POST['chalan_no'] ?? '');
    $chalan_date = !empty($_POST['chalan_date']) ? $_POST['chalan_date'] : null;
    $supplier_name = trim($_POST['supplier_name'] ?? '');
    $remarks = trim($_POST['remarks'] ?? '');
    $items = $_POST['items'] ?? [];

    if ($chalan_no && $chalan_date && !empty($items)) {
        $userId = intval($_SESSION['user_id']);
        $stmt = $conn->prepare("INSERT INTO vat_chalans (chalan_no, chalan_date, supplier_name, remarks, created_by) VALUES (?, ?, ?, ?, ?)");
        $stmt->bind_param("ssssi", $chalan_no, $chalan_date, $supplier_name, $remarks, $userId);
        if ($stmt->execute()) {
            $chalanId = $conn->insert_id;
            $stmt->close();

            $stmtItem = $conn->prepare("INSERT INTO vat_chalan_items (chalan_id, item_name, item_qty, item_hs_code, matched_rm_id) VALUES (?, ?, ?, ?, ?)");
            $itemCount = 0;
            foreach ($items as $item) {
                $rmId = intval($item['rm_id'] ?? 0);
                $qty = floatval($item['qty'] ?? 0);
                if ($rmId > 0 && $qty > 0) {
                    // Fetch RM details
                    $rmRes = $conn->query("SELECT rm.description, GROUP_CONCAT(mhc.hs_code SEPARATOR ', ') as hs_codes
                        FROM raw_materials rm LEFT JOIN material_hs_codes mhc ON rm.id = mhc.material_id
                        WHERE rm.id = $rmId GROUP BY rm.id");
                    $rmData = $rmRes ? $rmRes->fetch_assoc() : null;
                    $name = $rmData ? $rmData['description'] : 'Unknown';
                    $hs = $rmData ? ($rmData['hs_codes'] ?? '') : '';
                    $stmtItem->bind_param("isdsi", $chalanId, $name, $qty, $hs, $rmId);
                    $stmtItem->execute();
                    $itemCount++;
                }
            }
            $stmtItem->close();

            if ($itemCount > 0) {
                header("Location: local-purchase-chalan.php?chalan_id=$chalanId&saved=1");
                exit;
            } else {
                $conn->query("DELETE FROM vat_chalans WHERE id = $chalanId");
                $message = 'Please select at least one bond item with quantity.';
                $messageType = 'error';
            }
        } else {
            $message = 'Error: ' . $stmt->error;
            $messageType = 'error';
            $stmt->close();
        }
    } else {
        $message = 'Please fill chalan number, date, and at least one item.';
        $messageType = 'error';
    }
}

// Success message from redirect
if (isset($_GET['saved'])) {
    $message = 'Chalan saved successfully!';
    $messageType = 'success';
}

// Get selected chalan
$selectedChalanId = intval($_GET['chalan_id'] ?? 0);
$selectedChalan = null;
$chalanItems = [];

if ($selectedChalanId > 0) {
    $res = $conn->query("SELECT * FROM vat_chalans WHERE id = $selectedChalanId");
    if ($res) $selectedChalan = $res->fetch_assoc();

    $itemRes = $conn->query("SELECT vci.*, rm.remaining_balance, rm.unit_name
        FROM vat_chalan_items vci
        LEFT JOIN raw_materials rm ON vci.matched_rm_id = rm.id
        WHERE vci.chalan_id = $selectedChalanId ORDER BY vci.id");
    if ($itemRes) { while ($row = $itemRes->fetch_assoc()) { $chalanItems[] = $row; } }
}

// Load bond items (raw materials) for dropdown
$bondItems = [];
$bondResult = $conn->query("SELECT rm.id, rm.description, rm.remaining_balance, rm.unit_name,
    GROUP_CONCAT(mhc.hs_code SEPARATOR ', ') as hs_codes
    FROM raw_materials rm
    LEFT JOIN material_hs_codes mhc ON rm.id = mhc.material_id
    GROUP BY rm.id
    ORDER BY rm.description");
if ($bondResult) { while ($row = $bondResult->fetch_assoc()) { $bondItems[] = $row; } }

// Get all chalans for left panel
$allChalans = [];
$chalanResult = $conn->query("
    SELECT vc.*, COUNT(vci.id) as item_count,
           SUM(CASE WHEN vci.bond_status = 'pending' THEN 1 ELSE 0 END) as pending_count,
           SUM(CASE WHEN vci.bond_status = 'approved' THEN 1 ELSE 0 END) as approved_count,
           SUM(CASE WHEN vci.bond_status = 'rejected' THEN 1 ELSE 0 END) as rejected_count
    FROM vat_chalans vc
    LEFT JOIN vat_chalan_items vci ON vc.id = vci.chalan_id
    GROUP BY vc.id
    ORDER BY vc.created_at DESC
");
if ($chalanResult) { while ($row = $chalanResult->fetch_assoc()) { $allChalans[] = $row; } }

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
    .po-card:hover { border-color: #3498db; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
    .po-card.active { border-color: #27ae60; background: #f0fff4; }
    .po-card h4 { margin: 0 0 8px 0; color: #2c3e50; }
    .po-card p { margin: 4px 0; font-size: 13px; color: #7f8c8d; }

    .badge { padding: 3px 10px; border-radius: 10px; font-size: 11px; font-weight: 600; }
    .badge-pending { background: #ffc107; color: #000; }
    .badge-partial { background: #17a2b8; color: white; }
    .badge-completed { background: #27ae60; color: white; }
    .badge-approved { background: #27ae60; color: white; }
    .badge-rejected { background: #e74c3c; color: white; }

    .po-details { background: white; border: 2px solid #3498db; border-radius: 8px; padding: 20px; }
    .form-section { background: #f8f9fa; padding: 20px; border-radius: 8px; margin-bottom: 20px; }
    .form-section h3 { margin-top: 0; color: #2c3e50; border-bottom: 2px solid #3498db; padding-bottom: 10px; }
    .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 15px; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 5px; font-weight: 600; color: #34495e; font-size: 13px; }
    .form-group input, .form-group textarea, .form-group select { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; box-sizing: border-box; }

    .btn { padding: 10px 20px; border: none; border-radius: 5px; cursor: pointer; font-size: 14px; font-weight: 600; }
    .btn-success { background: #27ae60; color: white; }
    .btn-primary { background: #3498db; color: white; text-decoration: none; }
    .btn-danger { background: #e74c3c; color: white; }
    .btn-sm { padding: 6px 12px; font-size: 12px; }
    .btn:hover { opacity: 0.9; }

    .items-table { width: 100%; border-collapse: collapse; font-size: 13px; margin-top: 15px; }
    .items-table th { background: #2c3e50; color: white; padding: 10px; text-align: left; }
    .items-table td { padding: 10px; border: 1px solid #ddd; }
    .items-table tr:nth-child(even) { background: #f9f9f9; }

    .item-row { display: grid; grid-template-columns: 3fr 1fr 40px; gap: 10px; margin-bottom: 10px; align-items: start; }
    .item-row input[type="number"] { padding: 8px; border: 1px solid #ddd; border-radius: 4px; font-size: 13px; margin-top: 0; }
    .remove-btn { background: #e74c3c; color: white; border: none; border-radius: 4px; cursor: pointer; padding: 8px; font-size: 14px; margin-top: 0; }

    .detail-row { display: flex; gap: 30px; flex-wrap: wrap; margin-bottom: 15px; }
    .detail-item { flex: 1; min-width: 150px; }
    .detail-item label { display: block; font-size: 11px; color: #7f8c8d; text-transform: uppercase; }
    .detail-item span { font-size: 15px; font-weight: 600; color: #2c3e50; }

    .search-select { position: relative; }
    .search-select input[type="text"] { width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 4px; font-size: 13px; box-sizing: border-box; }
    .search-select .dropdown { position: absolute; top: 100%; left: 0; right: 0; background: white; border: 1px solid #ddd; border-top: none; border-radius: 0 0 4px 4px; max-height: 250px; overflow-y: auto; z-index: 100; display: none; box-shadow: 0 4px 12px rgba(0,0,0,0.15); }
    .search-select .dropdown .item { padding: 8px 10px; cursor: pointer; font-size: 13px; border-bottom: 1px solid #f0f0f0; }
    .search-select .dropdown .item:hover { background: #e8f4fd; }
    .search-select .dropdown .item .desc { font-weight: 600; color: #2c3e50; }
    .search-select .dropdown .item .meta { font-size: 11px; color: #7f8c8d; margin-top: 2px; }
    .search-select .dropdown .no-results { padding: 10px; color: #7f8c8d; font-style: italic; font-size: 13px; }
    .search-select .selected-info { font-size: 11px; color: #27ae60; margin-top: 3px; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>Local Purchase - VAT Chalan Entry</h1>
        <p style="color: #7f8c8d; margin-bottom: 20px;">Create VAT Chalans for local purchases (no PO required)</p>

        <?php if ($message): ?>
            <div class="alert <?php echo $messageType; ?>"><?php echo htmlspecialchars($message); ?></div>
        <?php endif; ?>

        <div style="display: grid; grid-template-columns: 350px 1fr; gap: 20px;">
            <!-- Left Panel: Chalan List -->
            <div>
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px;">
                    <h3 style="margin: 0;">Chalans</h3>
                    <a href="local-purchase-chalan.php" class="btn btn-primary btn-sm" style="text-decoration: none;">+ New</a>
                </div>

                <?php if (!empty($allChalans)): ?>
                    <?php foreach ($allChalans as $ch): ?>
                    <div class="po-card <?php echo ($selectedChalanId == $ch['id']) ? 'active' : ''; ?>"
                         onclick="location.href='local-purchase-chalan.php?chalan_id=<?php echo $ch['id']; ?>'">
                        <h4><?php echo htmlspecialchars($ch['chalan_no']); ?>
                            <?php
                            $statusClass = 'badge-pending';
                            $statusLabel = 'Pending';
                            if ($ch['status'] === 'completed') { $statusClass = 'badge-completed'; $statusLabel = 'Completed'; }
                            elseif ($ch['status'] === 'partially_processed') { $statusClass = 'badge-partial'; $statusLabel = 'Partial'; }
                            ?>
                            <span class="badge <?php echo $statusClass; ?>"><?php echo $statusLabel; ?></span>
                        </h4>
                        <p><strong>Date:</strong> <?php echo date('d-m-Y', strtotime($ch['chalan_date'])); ?></p>
                        <?php if ($ch['supplier_name']): ?>
                        <p><strong>Supplier:</strong> <?php echo htmlspecialchars($ch['supplier_name']); ?></p>
                        <?php endif; ?>
                        <p><strong>Items:</strong> <?php echo intval($ch['item_count']); ?>
                            (<?php echo intval($ch['approved_count']); ?> approved,
                             <?php echo intval($ch['pending_count']); ?> pending)
                        </p>
                    </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p style="color: #7f8c8d; font-style: italic;">No chalans created yet.</p>
                <?php endif; ?>
            </div>

            <!-- Right Panel -->
            <div>
                <?php if ($selectedChalan): ?>
                <!-- View Mode -->
                <div class="po-details">
                    <h3>Chalan: <?php echo htmlspecialchars($selectedChalan['chalan_no']); ?>
                        <?php
                        $st = $selectedChalan['status'];
                        $sc = 'badge-pending'; $sl = 'Pending';
                        if ($st === 'completed') { $sc = 'badge-completed'; $sl = 'Completed'; }
                        elseif ($st === 'partially_processed') { $sc = 'badge-partial'; $sl = 'In Progress'; }
                        ?>
                        <span class="badge <?php echo $sc; ?>"><?php echo $sl; ?></span>
                    </h3>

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
                    <div class="detail-item" style="margin-bottom: 15px;">
                        <label>Remarks</label>
                        <span style="font-size: 13px; font-weight: normal;"><?php echo htmlspecialchars($selectedChalan['remarks']); ?></span>
                    </div>
                    <?php endif; ?>

                    <h4>Items</h4>
                    <table class="items-table">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Bond Item</th>
                                <th>HS Code</th>
                                <th>Quantity</th>
                                <th>Balance</th>
                                <th>Bond Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($chalanItems as $i => $ci): ?>
                            <tr>
                                <td><?php echo $i + 1; ?></td>
                                <td><?php echo htmlspecialchars($ci['item_name']); ?></td>
                                <td><code><?php echo htmlspecialchars($ci['item_hs_code'] ?: '-'); ?></code></td>
                                <td style="text-align: right;"><?php echo number_format($ci['item_qty'], 2); ?></td>
                                <td style="text-align: right;">
                                    <?php if (isset($ci['remaining_balance'])): ?>
                                        <?php echo number_format($ci['remaining_balance'], 2); ?> <?php echo htmlspecialchars($ci['unit_name'] ?? ''); ?>
                                    <?php else: ?>
                                        -
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($ci['bond_status'] === 'approved'): ?>
                                        <span class="badge badge-approved">Approved</span>
                                    <?php elseif ($ci['bond_status'] === 'rejected'): ?>
                                        <span class="badge badge-rejected">Rejected</span>
                                    <?php else: ?>
                                        <span class="badge badge-pending">Pending</span>
                                    <?php endif; ?>
                                    <?php if ($ci['bond_remarks']): ?>
                                        <small style="display: block; color: #7f8c8d; margin-top: 3px;"><?php echo htmlspecialchars($ci['bond_remarks']); ?></small>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php else: ?>
                <!-- Create Mode -->
                <div class="po-details">
                    <h3>Create New VAT Chalan</h3>

                    <form method="POST">
                        <div class="form-section">
                            <h3>Chalan Details</h3>
                            <div class="form-grid">
                                <div class="form-group">
                                    <label>Chalan Number *</label>
                                    <input type="text" name="chalan_no" required placeholder="e.g. VC-2026-001">
                                </div>
                                <div class="form-group">
                                    <label>Chalan Date *</label>
                                    <input type="date" name="chalan_date" required value="<?php echo date('Y-m-d'); ?>">
                                </div>
                                <div class="form-group">
                                    <label>Supplier Name</label>
                                    <input type="text" name="supplier_name" placeholder="Supplier / vendor name">
                                </div>
                            </div>
                            <div class="form-group">
                                <label>Remarks</label>
                                <textarea name="remarks" rows="2" placeholder="Any notes..."></textarea>
                            </div>
                        </div>

                        <div class="form-section">
                            <h3>Items (from Bond List)</h3>
                            <div style="display: grid; grid-template-columns: 3fr 1fr 40px; gap: 10px; margin-bottom: 8px;">
                                <label style="font-size: 12px; font-weight: 600; color: #34495e;">Bond Item * (type to search)</label>
                                <label style="font-size: 12px; font-weight: 600; color: #34495e;">Quantity *</label>
                                <span></span>
                            </div>
                            <div id="items-container">
                                <div class="item-row" data-index="0">
                                    <div class="search-select">
                                        <input type="hidden" name="items[0][rm_id]" class="rm-id-field" required>
                                        <input type="text" class="search-input" placeholder="Search bond item..." autocomplete="off" onfocus="openDropdown(this)" oninput="filterDropdown(this)">
                                        <div class="dropdown"></div>
                                        <div class="selected-info"></div>
                                    </div>
                                    <input type="number" name="items[0][qty]" step="0.01" min="0.01" placeholder="Qty" required>
                                    <button type="button" class="remove-btn" onclick="removeItem(this)" title="Remove">&times;</button>
                                </div>
                            </div>
                            <button type="button" class="btn btn-primary btn-sm" onclick="addItem()" style="margin-top: 10px;">+ Add Item</button>
                        </div>

                        <button type="submit" name="save_chalan" class="btn btn-success">Save Chalan</button>
                    </form>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>

<?php include 'includes/footer.php'; ?>

<script>
const bondItems = <?php echo json_encode(array_map(function($bi) {
    return [
        'id' => $bi['id'],
        'desc' => $bi['description'],
        'hs' => $bi['hs_codes'] ?? '',
        'bal' => number_format($bi['remaining_balance'], 2),
        'unit' => $bi['unit_name'] ?? ''
    ];
}, $bondItems)); ?>;

let itemIndex = 1;

function buildDropdownHTML(filter) {
    filter = (filter || '').toLowerCase();
    let html = '';
    let count = 0;
    bondItems.forEach(function(bi) {
        const searchStr = (bi.desc + ' ' + bi.hs).toLowerCase();
        if (!filter || searchStr.indexOf(filter) !== -1) {
            html += '<div class="item" data-id="' + bi.id + '" data-desc="' + bi.desc.replace(/"/g, '&quot;') + '" data-hs="' + bi.hs.replace(/"/g, '&quot;') + '" data-bal="' + bi.bal + '" data-unit="' + bi.unit + '" onclick="selectItem(this)">';
            html += '<div class="desc">' + bi.desc + '</div>';
            html += '<div class="meta">';
            if (bi.hs) html += 'HS: ' + bi.hs + ' | ';
            html += 'Balance: ' + bi.bal + ' ' + bi.unit;
            html += '</div></div>';
            count++;
        }
    });
    if (count === 0) html = '<div class="no-results">No items found</div>';
    return html;
}

function openDropdown(input) {
    closeAllDropdowns();
    const dropdown = input.parentElement.querySelector('.dropdown');
    dropdown.innerHTML = buildDropdownHTML(input.value);
    dropdown.style.display = 'block';
}

function filterDropdown(input) {
    const dropdown = input.parentElement.querySelector('.dropdown');
    dropdown.innerHTML = buildDropdownHTML(input.value);
    dropdown.style.display = 'block';
    // Clear selection if user is typing
    const hidden = input.parentElement.querySelector('.rm-id-field');
    hidden.value = '';
    input.parentElement.querySelector('.selected-info').textContent = '';
}

function selectItem(el) {
    const wrapper = el.closest('.search-select');
    const hidden = wrapper.querySelector('.rm-id-field');
    const input = wrapper.querySelector('.search-input');
    const info = wrapper.querySelector('.selected-info');
    const dropdown = wrapper.querySelector('.dropdown');

    hidden.value = el.dataset.id;
    input.value = el.dataset.desc;
    info.textContent = (el.dataset.hs ? 'HS: ' + el.dataset.hs + ' | ' : '') + 'Balance: ' + el.dataset.bal + ' ' + el.dataset.unit;
    dropdown.style.display = 'none';
}

function closeAllDropdowns() {
    document.querySelectorAll('.search-select .dropdown').forEach(function(d) { d.style.display = 'none'; });
}

document.addEventListener('click', function(e) {
    if (!e.target.closest('.search-select')) closeAllDropdowns();
});

function addItem() {
    const container = document.getElementById('items-container');
    const row = document.createElement('div');
    row.className = 'item-row';
    row.dataset.index = itemIndex;
    row.innerHTML = `
        <div class="search-select">
            <input type="hidden" name="items[${itemIndex}][rm_id]" class="rm-id-field" required>
            <input type="text" class="search-input" placeholder="Search bond item..." autocomplete="off" onfocus="openDropdown(this)" oninput="filterDropdown(this)">
            <div class="dropdown"></div>
            <div class="selected-info"></div>
        </div>
        <input type="number" name="items[${itemIndex}][qty]" step="0.01" min="0.01" placeholder="Qty" required>
        <button type="button" class="remove-btn" onclick="removeItem(this)" title="Remove">&times;</button>
    `;
    container.appendChild(row);
    itemIndex++;
}

function removeItem(btn) {
    const container = document.getElementById('items-container');
    if (container.children.length > 1) {
        btn.closest('.item-row').remove();
    }
}
</script>
