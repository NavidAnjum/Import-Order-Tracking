<?php
/**
 * Dashboard - Import Order Tracking System
 * Shows all running processes with workflow visualization
 */
require_once 'auth/session.php';
requireLogin();

$user = getCurrentUser();
$accessiblePages = getUserAccessiblePages();
$roleName = getRoleName($user['role_id']);
$conn = getDBConnection();



// Pagination
$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$perPage = 10;
$offset = ($page - 1) * $perPage;

// Filter
$statusFilter = $_GET['status'] ?? 'active';
$searchQuery = trim($_GET['search'] ?? '');

// Build WHERE clause
$whereClause = "WHERE 1=1";
if ($statusFilter === 'active') {
    $whereClause .= " AND (po.status != 'completed' OR po.status IS NULL)";
} elseif ($statusFilter === 'completed') {
    $whereClause .= " AND po.status = 'completed'";
}

if (!empty($searchQuery)) {
    $searchEscaped = $conn->real_escape_string($searchQuery);
    $whereClause .= " AND (po.po_no LIKE '%$searchEscaped%' OR po.supplier_name LIKE '%$searchEscaped%' OR r.req_no LIKE '%$searchEscaped%' OR po.lc_number LIKE '%$searchEscaped%')";
}

// Count total
$countResult = $conn->query("SELECT COUNT(*) as total FROM purchase_orders po LEFT JOIN requisitions r ON po.requisition_id = r.id $whereClause");
$totalRecords = $countResult ? $countResult->fetch_assoc()['total'] : 0;
$totalPages = ceil($totalRecords / $perPage);

// Get POs with all workflow data
$sql = "SELECT 
    po.*,
    r.req_no,
    r.department,
    r.buyer,
    (SELECT COUNT(*) FROM po_items WHERE po_id = po.id) as item_count,
    (SELECT SUM(total_amount) FROM po_items WHERE po_id = po.id) as total_amount
FROM purchase_orders po
LEFT JOIN requisitions r ON po.requisition_id = r.id
$whereClause
ORDER BY po.updated_at DESC, po.created_at DESC
LIMIT $perPage OFFSET $offset";

$result = $conn->query($sql);
$orders = [];
if ($result) {
    while ($row = $result->fetch_assoc()) {
        $orders[] = $row;
    }
}

// Get counts for summary cards
$summaryResult = $conn->query("SELECT 
    COUNT(*) as total,
    SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed,
    SUM(CASE WHEN status != 'completed' OR status IS NULL THEN 1 ELSE 0 END) as active,
    SUM(CASE WHEN bl_number IS NOT NULL AND product_receiving_date IS NULL THEN 1 ELSE 0 END) as in_transit
FROM purchase_orders");
$summary = $summaryResult ? $summaryResult->fetch_assoc() : ['total' => 0, 'completed' => 0, 'active' => 0, 'in_transit' => 0];

// Function to determine current step and progress
function getWorkflowProgress($po) {
    $steps = [
        ['key' => 'po_date', 'name' => 'Requisition', 'short' => 'REQ', 'dept' => 'Purchase', 'icon' => '📋', 'step' => 1],
        ['key' => 'pi_date', 'name' => 'PI/PO Created', 'short' => 'PI/PO', 'dept' => 'Purchase', 'icon' => '📝', 'step' => 2],
        ['key' => 'bank_submission_date', 'name' => 'Bank Submission', 'short' => 'BANK', 'dept' => 'Commercial', 'icon' => '🏦', 'step' => 3],
        ['key' => 'buyer_feedback_date', 'name' => 'Buyer Feedback', 'short' => 'FDBK', 'dept' => 'Purchase', 'icon' => '💬', 'step' => 4],
        ['key' => 'feedback_submission_date', 'name' => 'Feedback Submitted', 'short' => 'SUBM', 'dept' => 'Commercial', 'icon' => '📤', 'step' => 5],
        ['key' => 'clearing_date', 'name' => 'Finance Clearing', 'short' => 'FIN', 'dept' => 'Finance', 'icon' => '💰', 'step' => 6],
        ['key' => 'transmitted_lc_date', 'name' => 'LC Transmitted', 'short' => 'LC', 'dept' => 'Commercial', 'icon' => '📄', 'step' => 7],
        ['key' => 'lc_sharing_to_supplier_date', 'name' => 'LC to Supplier', 'short' => 'SUPP', 'dept' => 'Purchase', 'icon' => '✉️', 'step' => 8],
        ['key' => 'ship_on_board_date', 'name' => 'Shipment', 'short' => 'SHIP', 'dept' => 'Shipment', 'icon' => '🚢', 'step' => 9],
        ['key' => 'original_doc_receiving_date', 'name' => 'Docs Received', 'short' => 'DOCS', 'dept' => 'Commercial', 'icon' => '📑', 'step' => 10],
        ['key' => 'doc_sent_to_cnf_date', 'name' => 'CNF Agent', 'short' => 'CNF', 'dept' => 'Logistics', 'icon' => '🏢', 'step' => 11],
        ['key' => 'container_landing_date', 'name' => 'Container Landed', 'short' => 'LAND', 'dept' => 'Logistics', 'icon' => '⚓', 'step' => 12],
        ['key' => 'truck_load_date', 'name' => 'Truck Loading', 'short' => 'TRCK', 'dept' => 'Logistics', 'icon' => '🚛', 'step' => 13],
        ['key' => 'bond_clearance_date', 'name' => 'Bond Clearance', 'short' => 'BOND', 'dept' => 'Bond', 'icon' => '🔐', 'step' => 14],
        ['key' => 'btma_finance_date', 'name' => 'BTMA Finance', 'short' => 'BTMA', 'dept' => 'Finance', 'icon' => '💵', 'step' => 15],
        ['key' => 'product_receiving_date', 'name' => 'Store Received', 'short' => 'STORE', 'dept' => 'Store', 'icon' => '📦', 'step' => 16],
    ];
    
    $completedSteps = 0;
    $currentStep = null;
    $currentStepName = 'Not Started';
    $currentDept = '-';
    
    foreach ($steps as $i => $step) {
        if (!empty($po[$step['key']])) {
            $completedSteps = $step['step'];
            $steps[$i]['completed'] = true;
            $steps[$i]['date'] = $po[$step['key']];
        } else {
            $steps[$i]['completed'] = false;
            if ($currentStep === null) {
                $currentStep = $step['step'];
                $currentStepName = $step['name'];
                $currentDept = $step['dept'];
                $steps[$i]['current'] = true;
            }
        }
    }
    
    // If po_date exists, at least step 1 is done
    if (empty($po['po_date']) && !empty($po['id'])) {
        $completedSteps = 1;
        $steps[0]['completed'] = true;
        $currentStep = 2;
        $currentStepName = $steps[1]['name'];
        $currentDept = $steps[1]['dept'];
    }
    
    $progress = ($completedSteps / 16) * 100;
    
    return [
        'steps' => $steps,
        'completedSteps' => $completedSteps,
        'totalSteps' => 16,
        'progress' => $progress,
        'currentStep' => $currentStep ?? 1,
        'currentStepName' => $currentStepName,
        'currentDept' => $currentDept,
        'isCompleted' => $po['status'] === 'completed' || $completedSteps >= 16
    ];
}

// Selected PO for detail view
$selectedPoId = isset($_GET['view']) ? intval($_GET['view']) : null;
$selectedPO = null;
$selectedWorkflow = null;
$poItems = [];

if ($selectedPoId) {
    $poResult = $conn->query("SELECT po.*, r.req_no, r.department, r.buyer FROM purchase_orders po LEFT JOIN requisitions r ON po.requisition_id = r.id WHERE po.id = $selectedPoId");
    if ($poResult && $poResult->num_rows > 0) {
        $selectedPO = $poResult->fetch_assoc();
        $selectedWorkflow = getWorkflowProgress($selectedPO);
        
        $itemsResult = $conn->query("SELECT * FROM po_items WHERE po_id = $selectedPoId");
        if ($itemsResult) {
            while ($item = $itemsResult->fetch_assoc()) {
                $poItems[] = $item;
            }
        }
    }
}
?>
<?php include 'includes/head.php'; ?>
<?php include 'includes/sidebar.php'; ?>
<?php include 'includes/header.php'; ?>

    <style>
        .dashboard-grid {
            display: grid;
            grid-template-columns: 1fr;
            gap: 20px;
        }
        
        .summary-cards {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 15px;
            margin-bottom: 20px;
        }
        
        .summary-card {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 20px;
            border-radius: 12px;
            text-align: center;
            box-shadow: 0 4px 15px rgba(102, 126, 234, 0.3);
        }
        
        .summary-card.active { background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%); }
        .summary-card.transit { background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%); }
        .summary-card.completed { background: linear-gradient(135deg, #4facfe 0%, #00f2fe 100%); }
        
        .summary-card h3 { font-size: 32px; margin: 0; }
        .summary-card p { margin: 5px 0 0; opacity: 0.9; font-size: 14px; }
        
        .filters-bar {
            display: flex;
            gap: 15px;
            margin-bottom: 20px;
            flex-wrap: wrap;
            align-items: center;
        }
        
        .filters-bar input[type="text"] {
            padding: 10px 15px;
            border: 1px solid #ddd;
            border-radius: 8px;
            min-width: 250px;
            font-size: 14px;
        }
        
        .filters-bar select {
            padding: 10px 15px;
            border: 1px solid #ddd;
            border-radius: 8px;
            font-size: 14px;
            background: white;
        }
        
        .filters-bar button {
            padding: 10px 20px;
            background: #3498db;
            color: white;
            border: none;
            border-radius: 8px;
            cursor: pointer;
            font-size: 14px;
        }
        
        .orders-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            background: white;
            border-radius: 12px;
            overflow: hidden;
            box-shadow: 0 2px 10px rgba(0,0,0,0.08);
        }
        
        .orders-table th {
            background: #2c3e50;
            color: white;
            padding: 15px;
            text-align: left;
            font-weight: 500;
            font-size: 13px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        
        .orders-table td {
            padding: 15px;
            border-bottom: 1px solid #eee;
            font-size: 14px;
        }
        
        .orders-table tr:hover { background: #f8f9fa; }
        .orders-table tr.clickable { cursor: pointer; }
        
        .progress-bar-mini {
            width: 100%;
            height: 8px;
            background: #e9ecef;
            border-radius: 4px;
            overflow: hidden;
        }
        
        .progress-bar-mini .fill {
            height: 100%;
            border-radius: 4px;
            transition: width 0.3s ease;
        }
        
        .progress-bar-mini .fill.low { background: linear-gradient(90deg, #ff6b6b, #ffa502); }
        .progress-bar-mini .fill.mid { background: linear-gradient(90deg, #ffa502, #2ed573); }
        .progress-bar-mini .fill.high { background: linear-gradient(90deg, #2ed573, #1dd1a1); }
        
        .step-badge {
            display: inline-block;
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 600;
            white-space: nowrap;
        }
        
        .step-badge.purchase { background: #dfe6e9; color: #2d3436; }
        .step-badge.commercial { background: #a29bfe; color: white; }
        .step-badge.finance { background: #55efc4; color: #00695c; }
        .step-badge.logistics { background: #fd79a8; color: white; }
        .step-badge.bond { background: #ffeaa7; color: #d35400; }
        .step-badge.store { background: #74b9ff; color: white; }
        .step-badge.shipment { background: #fab1a0; color: #d63031; }
        
        .pagination {
            display: flex;
            justify-content: center;
            gap: 5px;
            margin-top: 20px;
        }
        
        .pagination a, .pagination span {
            padding: 8px 14px;
            border: 1px solid #ddd;
            border-radius: 6px;
            text-decoration: none;
            color: #333;
            font-size: 14px;
        }
        
        .pagination a:hover { background: #3498db; color: white; border-color: #3498db; }
        .pagination .current { background: #3498db; color: white; border-color: #3498db; }
        .pagination .disabled { color: #aaa; cursor: not-allowed; }
        
        /* Workflow Modal */
        .modal-overlay {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: rgba(0,0,0,0.6);
            display: flex;
            align-items: center;
            justify-content: center;
            z-index: 1000;
            padding: 20px;
        }
        
        .modal-content {
            background: white;
            border-radius: 16px;
            max-width: 1100px;
            width: 100%;
            max-height: 90vh;
            overflow-y: auto;
            box-shadow: 0 20px 60px rgba(0,0,0,0.3);
        }
        
        .modal-header {
            padding: 25px 30px;
            background: linear-gradient(135deg, #2c3e50 0%, #34495e 100%);
            color: white;
            border-radius: 16px 16px 0 0;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        
        .modal-header h2 { margin: 0; font-size: 22px; }
        .modal-header .close-btn {
            background: rgba(255,255,255,0.2);
            border: none;
            color: white;
            width: 36px;
            height: 36px;
            border-radius: 50%;
            cursor: pointer;
            font-size: 20px;
            display: flex;
            align-items: center;
            justify-content: center;
            text-decoration: none;
        }
        
        .modal-header .close-btn:hover { background: rgba(255,255,255,0.3); }
        
        .modal-body { padding: 30px; }
        
        .po-summary {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 15px;
            margin-bottom: 30px;
            padding: 20px;
            background: #f8f9fa;
            border-radius: 12px;
        }
        
        .po-summary-item label {
            display: block;
            font-size: 11px;
            color: #7f8c8d;
            text-transform: uppercase;
            margin-bottom: 4px;
        }
        
        .po-summary-item span {
            font-size: 15px;
            font-weight: 600;
            color: #2c3e50;
        }
        
        /* Workflow Timeline */
        .workflow-timeline {
            position: relative;
            padding: 20px 0;
        }
        
        .workflow-progress-bar {
            position: relative;
            height: 16px;
            background: #e9ecef;
            border-radius: 8px;
            margin-bottom: 40px;
            overflow: hidden;
        }
        
        .workflow-progress-fill {
            height: 100%;
            background: linear-gradient(90deg, #11998e, #38ef7d);
            border-radius: 8px;
            transition: width 0.5s ease;
            position: relative;
        }
        
        .workflow-progress-fill::after {
            content: '';
            position: absolute;
            right: 0;
            top: 0;
            bottom: 0;
            width: 30px;
            background: linear-gradient(90deg, transparent, rgba(255,255,255,0.3));
        }
        
        .progress-text {
            position: absolute;
            right: 10px;
            top: 50%;
            transform: translateY(-50%);
            font-size: 11px;
            font-weight: 700;
            color: #2c3e50;
        }
        
        .workflow-steps {
            display: grid;
            grid-template-columns: repeat(8, 1fr);
            gap: 10px;
        }
        
        .workflow-step {
            text-align: center;
            position: relative;
        }
        
        .step-icon {
            width: 50px;
            height: 50px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 10px;
            font-size: 22px;
            border: 3px solid #e9ecef;
            background: white;
            transition: all 0.3s ease;
        }
        
        .workflow-step.completed .step-icon {
            background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
            border-color: #11998e;
            color: white;
            box-shadow: 0 4px 15px rgba(17, 153, 142, 0.3);
        }
        
        .workflow-step.current .step-icon {
            background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);
            border-color: #f093fb;
            color: white;
            animation: pulse 2s infinite;
            box-shadow: 0 4px 15px rgba(240, 147, 251, 0.4);
        }
        
        .workflow-step.pending .step-icon {
            background: #f8f9fa;
            border-color: #dee2e6;
            color: #adb5bd;
        }
        
        @keyframes pulse {
            0%, 100% { transform: scale(1); }
            50% { transform: scale(1.08); }
        }
        
        .step-label {
            font-size: 11px;
            font-weight: 600;
            color: #2c3e50;
            margin-bottom: 3px;
        }
        
        .step-dept {
            font-size: 10px;
            color: #7f8c8d;
            margin-bottom: 3px;
        }
        
        .step-date {
            font-size: 10px;
            color: #27ae60;
            font-weight: 500;
        }
        
        .workflow-step.pending .step-label { color: #adb5bd; }
        .workflow-step.pending .step-dept { color: #ced4da; }
        
        /* Items Table */
        .items-section { margin-top: 30px; }
        .items-section h4 { margin-bottom: 15px; color: #2c3e50; }
        
        .items-table-modal {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }
        
        .items-table-modal th {
            background: #f8f9fa;
            padding: 12px;
            text-align: left;
            font-weight: 600;
            color: #2c3e50;
            border-bottom: 2px solid #e9ecef;
        }
        
        .items-table-modal td {
            padding: 12px;
            border-bottom: 1px solid #f1f2f6;
        }
        
        .no-data {
            text-align: center;
            padding: 40px;
            color: #7f8c8d;
        }
        
        .quick-actions {
            display: flex;
            gap: 10px;
            margin-top: 25px;
            padding-top: 20px;
            border-top: 1px solid #eee;
        }
        
        .quick-actions a {
            padding: 10px 20px;
            background: #3498db;
            color: white;
            text-decoration: none;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 500;
        }
        
        .quick-actions a:hover { background: #2980b9; }
        .quick-actions a.secondary { background: #95a5a6; }
        .quick-actions a.secondary:hover { background: #7f8c8d; }
    </style>
</head>


            <main class="main-content">
                <div class="content-box">
                    <h1>📊 Workflow Dashboard</h1>
                    
                    <!-- Summary Cards -->
                    <div class="summary-cards">
                        <div class="summary-card">
                            <h3><?php echo number_format($summary['total']); ?></h3>
                            <p>Total Orders</p>
                        </div>
                        <div class="summary-card active">
                            <h3><?php echo number_format($summary['active']); ?></h3>
                            <p>Active / In Progress</p>
                        </div>
                        <div class="summary-card transit">
                            <h3><?php echo number_format($summary['in_transit']); ?></h3>
                            <p>In Transit</p>
                        </div>
                        <div class="summary-card completed">
                            <h3><?php echo number_format($summary['completed']); ?></h3>
                            <p>Completed</p>
                        </div>
                    </div>
                    
                    <!-- Filters -->
                    <form method="GET" class="filters-bar">
                        <input type="text" name="search" placeholder="🔍 Search PO, Supplier, LC Number..." value="<?php echo htmlspecialchars($searchQuery); ?>">
                        <select name="status">
                            <option value="active" <?php echo $statusFilter === 'active' ? 'selected' : ''; ?>>Active Orders</option>
                            <option value="completed" <?php echo $statusFilter === 'completed' ? 'selected' : ''; ?>>Completed</option>
                            <option value="all" <?php echo $statusFilter === 'all' ? 'selected' : ''; ?>>All Orders</option>
                        </select>
                        <button type="submit">Filter</button>
                        <?php if (!empty($searchQuery) || $statusFilter !== 'active'): ?>
                        <a href="dashboard.php" style="color: #e74c3c; text-decoration: none;">✕ Clear</a>
                        <?php endif; ?>
                    </form>
                    
                    <!-- Orders Table -->
                    <?php if (empty($orders)): ?>
                    <div class="no-data">
                        <h3>No orders found</h3>
                        <p>Try adjusting your filters or <a href="01-requisition.php">create a new workflow</a></p>
                    </div>
                    <?php else: ?>
                    <table class="orders-table">
                        <thead>
                            <tr>
                                <th>PO Number</th>
                                <th>Req No</th>
                                <th>Supplier</th>
                                <th>LC Number</th>
                                <th>Items</th>
                                <th>Progress</th>
                                <th>Current Step</th>
                                <th>Last Updated</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($orders as $order): 
                                $workflow = getWorkflowProgress($order);
                                $progressClass = $workflow['progress'] < 33 ? 'low' : ($workflow['progress'] < 66 ? 'mid' : 'high');
                                $deptClass = strtolower(str_replace(' ', '', $workflow['currentDept']));
                            ?>
                            <tr class="clickable" onclick="window.location='?view=<?php echo $order['id']; ?>&status=<?php echo $statusFilter; ?>&search=<?php echo urlencode($searchQuery); ?>&page=<?php echo $page; ?>'">
                                <td><strong><?php echo htmlspecialchars($order['po_no'] ?: '-'); ?></strong></td>
                                <td><?php echo htmlspecialchars($order['req_no'] ?: '-'); ?></td>
                                <td><?php echo htmlspecialchars($order['supplier_name'] ?: '-'); ?></td>
                                <td><?php echo htmlspecialchars($order['lc_number'] ?: '-'); ?></td>
                                <td><?php echo $order['item_count']; ?> items</td>
                                <td style="min-width: 120px;">
                                    <div class="progress-bar-mini">
                                        <div class="fill <?php echo $progressClass; ?>" style="width: <?php echo $workflow['progress']; ?>%"></div>
                                    </div>
                                    <small style="color: #7f8c8d;"><?php echo $workflow['completedSteps']; ?>/16 steps</small>
                                </td>
                                <td>
                                    <span class="step-badge <?php echo $deptClass; ?>">
                                        <?php echo $workflow['currentStepName']; ?>
                                    </span>
                                </td>
                                <td><?php echo $order['updated_at'] ? date('d M Y', strtotime($order['updated_at'])) : '-'; ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    
                    <!-- Pagination -->
                    <?php if ($totalPages > 1): ?>
                    <div class="pagination">
                        <?php if ($page > 1): ?>
                        <a href="?page=<?php echo $page - 1; ?>&status=<?php echo $statusFilter; ?>&search=<?php echo urlencode($searchQuery); ?>">← Prev</a>
                        <?php else: ?>
                        <span class="disabled">← Prev</span>
                        <?php endif; ?>
                        
                        <?php 
                        $startPage = max(1, $page - 2);
                        $endPage = min($totalPages, $page + 2);
                        
                        if ($startPage > 1): ?>
                        <a href="?page=1&status=<?php echo $statusFilter; ?>&search=<?php echo urlencode($searchQuery); ?>">1</a>
                        <?php if ($startPage > 2): ?><span>...</span><?php endif; ?>
                        <?php endif; ?>
                        
                        <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
                        <?php if ($i == $page): ?>
                        <span class="current"><?php echo $i; ?></span>
                        <?php else: ?>
                        <a href="?page=<?php echo $i; ?>&status=<?php echo $statusFilter; ?>&search=<?php echo urlencode($searchQuery); ?>"><?php echo $i; ?></a>
                        <?php endif; ?>
                        <?php endfor; ?>
                        
                        <?php if ($endPage < $totalPages): ?>
                        <?php if ($endPage < $totalPages - 1): ?><span>...</span><?php endif; ?>
                        <a href="?page=<?php echo $totalPages; ?>&status=<?php echo $statusFilter; ?>&search=<?php echo urlencode($searchQuery); ?>"><?php echo $totalPages; ?></a>
                        <?php endif; ?>
                        
                        <?php if ($page < $totalPages): ?>
                        <a href="?page=<?php echo $page + 1; ?>&status=<?php echo $statusFilter; ?>&search=<?php echo urlencode($searchQuery); ?>">Next →</a>
                        <?php else: ?>
                        <span class="disabled">Next →</span>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
            </main>

            <footer class="app-footer">
                <p>&copy; 2024 Import Order Tracking System. All Rights Reserved.</p>
            </footer>
        </div>
    </div>

    <?php if ($selectedPO && $selectedWorkflow): ?>
    <!-- Workflow Detail Modal -->
    <div class="modal-overlay" onclick="if(event.target === this) window.location='?status=<?php echo $statusFilter; ?>&search=<?php echo urlencode($searchQuery); ?>&page=<?php echo $page; ?>'">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h2>📋 <?php echo htmlspecialchars($selectedPO['po_no'] ?: 'PO Details'); ?></h2>
                    <p style="margin: 5px 0 0; opacity: 0.8; font-size: 14px;">
                        <?php echo $selectedWorkflow['isCompleted'] ? '✅ Completed' : '🔄 In Progress - Step ' . $selectedWorkflow['currentStep'] . ' of 16'; ?>
                    </p>
                </div>
                <a href="?status=<?php echo $statusFilter; ?>&search=<?php echo urlencode($searchQuery); ?>&page=<?php echo $page; ?>" class="close-btn">×</a>
            </div>
            
            <div class="modal-body">
                <!-- PO Summary -->
                <div class="po-summary">
                    <div class="po-summary-item">
                        <label>PO Number</label>
                        <span><?php echo htmlspecialchars($selectedPO['po_no'] ?: '-'); ?></span>
                    </div>
                    <div class="po-summary-item">
                        <label>Requisition</label>
                        <span><?php echo htmlspecialchars($selectedPO['req_no'] ?: '-'); ?></span>
                    </div>
                    <div class="po-summary-item">
                        <label>Supplier</label>
                        <span><?php echo htmlspecialchars($selectedPO['supplier_name'] ?: '-'); ?></span>
                    </div>
                    <div class="po-summary-item">
                        <label>LC Number</label>
                        <span><?php echo htmlspecialchars($selectedPO['lc_number'] ?: '-'); ?></span>
                    </div>
                    <div class="po-summary-item">
                        <label>BL Number</label>
                        <span><?php echo htmlspecialchars($selectedPO['bl_number'] ?: '-'); ?></span>
                    </div>
                    <div class="po-summary-item">
                        <label>Department</label>
                        <span><?php echo htmlspecialchars($selectedPO['department'] ?: '-'); ?></span>
                    </div>
                </div>
                
                <!-- Progress Bar -->
                <div class="workflow-progress-bar">
                    <div class="workflow-progress-fill" style="width: <?php echo $selectedWorkflow['progress']; ?>%"></div>
                    <span class="progress-text"><?php echo round($selectedWorkflow['progress']); ?>%</span>
                </div>
                
                <!-- Workflow Steps - Row 1 -->
                <div class="workflow-steps" style="margin-bottom: 25px;">
                    <?php foreach (array_slice($selectedWorkflow['steps'], 0, 8) as $step): 
                        $stepClass = $step['completed'] ? 'completed' : (isset($step['current']) ? 'current' : 'pending');
                    ?>
                    <div class="workflow-step <?php echo $stepClass; ?>">
                        <div class="step-icon"><?php echo $step['completed'] ? '✓' : $step['icon']; ?></div>
                        <div class="step-label"><?php echo $step['short']; ?></div>
                        <div class="step-dept"><?php echo $step['dept']; ?></div>
                        <?php if ($step['completed'] && isset($step['date'])): ?>
                        <div class="step-date"><?php echo date('d/m', strtotime($step['date'])); ?></div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
                
                <!-- Workflow Steps - Row 2 -->
                <div class="workflow-steps">
                    <?php foreach (array_slice($selectedWorkflow['steps'], 8, 8) as $step): 
                        $stepClass = $step['completed'] ? 'completed' : (isset($step['current']) ? 'current' : 'pending');
                    ?>
                    <div class="workflow-step <?php echo $stepClass; ?>">
                        <div class="step-icon"><?php echo $step['completed'] ? '✓' : $step['icon']; ?></div>
                        <div class="step-label"><?php echo $step['short']; ?></div>
                        <div class="step-dept"><?php echo $step['dept']; ?></div>
                        <?php if ($step['completed'] && isset($step['date'])): ?>
                        <div class="step-date"><?php echo date('d/m', strtotime($step['date'])); ?></div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
                
                <!-- Items -->
                <?php if (!empty($poItems)): ?>
                <div class="items-section">
                    <h4>📦 Order Items (<?php echo count($poItems); ?>)</h4>
                    <table class="items-table-modal">
                        <thead>
                            <tr>
                                <th>Item Code</th>
                                <th>Item Name</th>
                                <th>UOM</th>
                                <th>Ordered Qty</th>
                                <th>Unit Price</th>
                                <th>Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($poItems as $item): ?>
                            <tr>
                                <td><code><?php echo htmlspecialchars($item['item_code']); ?></code></td>
                                <td><?php echo htmlspecialchars($item['item_name']); ?></td>
                                <td><?php echo htmlspecialchars($item['uom']); ?></td>
                                <td style="text-align: right;"><?php echo number_format($item['ordered_qty'], 2); ?></td>
                                <td style="text-align: right;"><?php echo number_format($item['unit_price'], 2); ?></td>
                                <td style="text-align: right;"><strong><?php echo number_format($item['total_amount'], 2); ?></strong></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
                
                <!-- Quick Actions -->
                <div class="quick-actions">
                    <?php 
                    // Determine which step page to go to
                    $stepPages = [
                        1 => '01-requisition.php',
                        2 => '02-purchase-pi-po.php',
                        3 => '03-commercial-bank-submission.php',
                        4 => '04-purchase-buyer-feedback.php',
                        5 => '05-commercial-feedback-submission.php',
                        6 => '06-finance-clearing.php',
                        7 => '07-commercial-transmitted-lc.php',
                        8 => '08-purchase-lc-to-supplier.php',
                        9 => '09-shipment.php',
                        10 => '10-commercial-docs.php',
                        11 => '11-logistics-cnf.php',
                        12 => '12-logistics-coordination.php',
                        13 => '13-logistics-truck-loading.php',
                        14 => '14-bond-department.php',
                        15 => '15-finance-btma.php',
                        16 => '16-store-receiving.php'
                    ];
                    $currentStepPage = $stepPages[$selectedWorkflow['currentStep']] ?? '02-purchase-pi-po.php';
                    ?>
                    <a href="<?php echo $currentStepPage; ?>?po_id=<?php echo $selectedPoId; ?>">
                        ▶️ Continue to Step <?php echo $selectedWorkflow['currentStep']; ?>: <?php echo $selectedWorkflow['currentStepName']; ?>
                    </a>
                    <a href="02-purchase-pi-po.php?po_id=<?php echo $selectedPoId; ?>" class="secondary">✏️ Edit PO</a>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
<?php include 'includes/footer.php'; ?>