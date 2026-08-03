<?php
/**
 * Dashboard - Import Order Tracking System
 * Shows all running processes with workflow visualization
 */
// PHP 8.2 compatibility
error_reporting(0);
ini_set('display_errors', '0');
if (function_exists('mysqli_report')) {
    mysqli_report(MYSQLI_REPORT_OFF);
}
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

// Filters
$statusFilter = $_GET['status'] ?? 'active';
$searchQuery = trim($_GET['search'] ?? '');
$deptFilter = $_GET['dept'] ?? '';
$modeFilter = $_GET['mode'] ?? '';
$reqUnitFilter = trim($_GET['req_unit'] ?? '');
$dateFrom = $_GET['date_from'] ?? '';
$dateTo = $_GET['date_to'] ?? '';
$sortCol = $_GET['sort'] ?? '';
$sortDir = ($_GET['sort_dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
$isPdfExport = isset($_GET['download_pdf']) && $_GET['download_pdf'] === '1';
if ($isPdfExport) {
    $page = 1;
    $offset = 0;
}

function dashboardColumnExists($conn, $table, $column) {
    $table = $conn->real_escape_string($table);
    $column = $conn->real_escape_string($column);
    $res = @$conn->query("SHOW COLUMNS FROM `$table` LIKE '$column'");
    return $res && $res->num_rows > 0;
}

function dashboardTableExists($conn, $table) {
    $table = $conn->real_escape_string($table);
    $res = @$conn->query("SHOW TABLES LIKE '$table'");
    return $res && $res->num_rows > 0;
}

function dashboardUnitExpr($hasReqDivisionColumn) {
    return $hasReqDivisionColumn
        ? "COALESCE(NULLIF(TRIM(r.division_name), ''), 'Unassigned')"
        : "'Unassigned'";
}

$hasReqDivisionColumn = dashboardColumnExists($conn, 'requisitions', 'division_name');
$reqUnitExpr = dashboardUnitExpr($hasReqDivisionColumn);
$hasFinanceShipmentAmountsTable = dashboardTableExists($conn, 'finance_shipment_amounts');
$financeAmountExpr = $hasFinanceShipmentAmountsTable
    ? "(SELECT MAX(fsa.amount_date)
        FROM finance_shipment_amounts fsa
        JOIN shipments ds ON ds.id = fsa.shipment_id
        WHERE fsa.po_id = po.id
          AND ds.current_step <> 'shipment_saved')"
    : "NULL";

// Build WHERE clause
$whereClause = "WHERE 1=1";
if ($statusFilter === 'active') {
    $whereClause .= " AND (po.status != 'completed' OR po.status IS NULL)";
} elseif ($statusFilter === 'completed') {
    $whereClause .= " AND po.status = 'completed'";
} elseif ($statusFilter === 'in_transit') {
    $whereClause .= " AND po.bl_number IS NOT NULL AND po.product_receiving_date IS NULL";
}

if (!empty($searchQuery)) {
    $searchEscaped = $conn->real_escape_string($searchQuery);
    $whereClause .= " AND (po.po_no LIKE '%$searchEscaped%' OR po.supplier_name LIKE '%$searchEscaped%' OR r.req_no LIKE '%$searchEscaped%' OR po.lc_number LIKE '%$searchEscaped%')";
}
if (!empty($modeFilter)) {
    $whereClause .= " AND po.shipment_mode = '" . $conn->real_escape_string($modeFilter) . "'";
}
if ($reqUnitFilter !== '') {
    $reqUnitEscaped = $conn->real_escape_string($reqUnitFilter);
    $whereClause .= " AND $reqUnitExpr = '$reqUnitEscaped'";
}
if (!empty($dateFrom)) {
    $whereClause .= " AND po.created_at >= '" . $conn->real_escape_string($dateFrom) . "'";
}
if (!empty($dateTo)) {
    $whereClause .= " AND po.created_at <= '" . $conn->real_escape_string($dateTo) . " 23:59:59'";
}

// Dashboard-wide scope for aggregates. Keeps unit/date/mode/search filters,
// but excludes status-specific filtering so summary cards can show the split.
$scopeWhereClause = "WHERE 1=1";
if (!empty($searchQuery)) {
    $searchEscaped = $conn->real_escape_string($searchQuery);
    $scopeWhereClause .= " AND (po.po_no LIKE '%$searchEscaped%' OR po.supplier_name LIKE '%$searchEscaped%' OR r.req_no LIKE '%$searchEscaped%' OR po.lc_number LIKE '%$searchEscaped%')";
}
if (!empty($modeFilter)) {
    $scopeWhereClause .= " AND po.shipment_mode = '" . $conn->real_escape_string($modeFilter) . "'";
}
if ($reqUnitFilter !== '') {
    $reqUnitEscaped = $conn->real_escape_string($reqUnitFilter);
    $scopeWhereClause .= " AND $reqUnitExpr = '$reqUnitEscaped'";
}
if (!empty($dateFrom)) {
    $scopeWhereClause .= " AND po.created_at >= '" . $conn->real_escape_string($dateFrom) . "'";
}
if (!empty($dateTo)) {
    $scopeWhereClause .= " AND po.created_at <= '" . $conn->real_escape_string($dateTo) . " 23:59:59'";
}

// Sorting
$sortMap = ['po_no' => 'po.po_no', 'req_no' => 'r.req_no', 'unit' => $reqUnitExpr, 'supplier' => 'po.supplier_name', 'lc_number' => 'po.lc_number', 'updated_at' => 'po.updated_at'];
$orderByClause = isset($sortMap[$sortCol]) ? $sortMap[$sortCol] . ' ' . $sortDir : "$reqUnitExpr ASC, po.updated_at DESC, po.created_at DESC";

// Base query
$baseSql = "SELECT
    po.*,
    r.req_no,
    r.department,
    r.buyer,
    $reqUnitExpr as unit_name,
    (SELECT COUNT(*) FROM po_items WHERE po_id = po.id) as item_count,
    (SELECT SUM(total_amount) FROM po_items WHERE po_id = po.id) as total_amount,
    $financeAmountExpr as finance_amount_date
FROM purchase_orders po
LEFT JOIN requisitions r ON po.requisition_id = r.id
$whereClause
ORDER BY $orderByClause";

$orders = [];
$totalRecords = 0;
$totalPages = 1;
try {
    if (!empty($deptFilter)) {
        // Department filter requires post-processing (dept is computed, not a column)
        $result = $conn->query($baseSql);
        $allFiltered = [];
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $wf = getDashboardWorkflowProgress($row);
                if (strtolower($wf['currentDept']) === strtolower($deptFilter)) {
                    $allFiltered[] = $row;
                }
            }
        }
        $totalRecords = count($allFiltered);
        $totalPages = intval(ceil($totalRecords / $perPage));
        $orders = $isPdfExport ? $allFiltered : array_slice($allFiltered, $offset, $perPage);
    } else {
        $countResult = $conn->query("SELECT COUNT(*) as total FROM purchase_orders po LEFT JOIN requisitions r ON po.requisition_id = r.id $whereClause");
        $totalRecords = $countResult ? intval($countResult->fetch_assoc()['total']) : 0;
        $totalPages = intval(ceil($totalRecords / $perPage));

        $result = $conn->query($isPdfExport ? $baseSql : ($baseSql . " LIMIT $perPage OFFSET $offset"));
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $orders[] = $row;
            }
        }
    }
} catch (\Throwable $e) {
    // Prevent query errors from crashing the page on PHP 8.2
}

// Expand multi-shipment POs into per-shipment rows
try {
    $poIds = array_column($orders, 'id');
    if (!empty($poIds)) {
        $poIdList = implode(',', array_map('intval', $poIds));

        // Fetch all shipments for these POs
        $shipmentsByPo = [];
        $shipResult = @$conn->query("SELECT s.id, s.po_id, s.shipment_number, s.shipment_mode, s.current_step
            FROM shipments s WHERE s.po_id IN ($poIdList) ORDER BY s.po_id, s.shipment_number");
        if ($shipResult) {
            while ($ship = $shipResult->fetch_assoc()) {
                $shipmentsByPo[intval($ship['po_id'])][] = $ship;
            }
        }

        // Check remaining qty per PO (ordered > shipped)
        $hasRemainingQty = [];
        $remResult = @$conn->query("SELECT pi.po_id
            FROM po_items pi
            LEFT JOIN (
                SELECT po_item_id, SUM(shipped_qty) as total_shipped
                FROM shipment_items GROUP BY po_item_id
            ) si ON si.po_item_id = pi.id
            WHERE pi.po_id IN ($poIdList)
            GROUP BY pi.po_id
            HAVING SUM(pi.ordered_qty) > COALESCE(SUM(si.total_shipped), 0)");
        if ($remResult) {
            while ($rem = $remResult->fetch_assoc()) {
                $hasRemainingQty[intval($rem['po_id'])] = true;
            }
        }

        // Expand orders
        $expandedOrders = [];
        foreach ($orders as $order) {
            $poId = intval($order['id']);
            $shipments = $shipmentsByPo[$poId] ?? [];
            $hasRemaining = isset($hasRemainingQty[$poId]);

            if (count($shipments) > 1 || (count($shipments) >= 1 && $hasRemaining)) {
                foreach ($shipments as $ship) {
                    $row = $order;
                    $row['_is_shipment_row'] = true;
                    $row['_shipment_id'] = $ship['id'];
                    $row['_shipment_number'] = $ship['shipment_number'];
                    $row['_shipment_mode'] = $ship['shipment_mode'] ?: ($order['shipment_mode'] ?? '');
                    $row['_current_step'] = $ship['current_step'];
                    $row['_total_shipments'] = count($shipments);
                    $row['_has_remaining'] = $hasRemaining;
                    $expandedOrders[] = $row;
                }
            } else {
                $expandedOrders[] = $order;
            }
        }
        $orders = $expandedOrders;
    }
} catch (\Throwable $e) {
    // Shipments table may not exist; keep original orders
}

// Summary counts
$summary = ['total' => 0, 'completed' => 0, 'active' => 0, 'in_transit' => 0];
$totalValue = 0;
try {
    $summaryResult = $conn->query("SELECT
        COUNT(*) as total,
        COALESCE(SUM(CASE WHEN po.status = 'completed' THEN 1 ELSE 0 END), 0) as completed,
        COALESCE(SUM(CASE WHEN po.status != 'completed' OR po.status IS NULL THEN 1 ELSE 0 END), 0) as active,
        COALESCE(SUM(CASE WHEN po.bl_number IS NOT NULL AND po.product_receiving_date IS NULL THEN 1 ELSE 0 END), 0) as in_transit
    FROM purchase_orders po
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    $scopeWhereClause");
    if ($summaryResult) $summary = $summaryResult->fetch_assoc();

    // Total value of active orders
    $totalValueResult = $conn->query("SELECT COALESCE(SUM(pi.total_amount), 0) as total_val
        FROM po_items pi
        JOIN purchase_orders po ON pi.po_id = po.id
        LEFT JOIN requisitions r ON po.requisition_id = r.id
        $scopeWhereClause
        AND (po.status != 'completed' OR po.status IS NULL)");
    if ($totalValueResult) $totalValue = $totalValueResult->fetch_assoc()['total_val'];
} catch (\Throwable $e) {
    // Prevent query errors from crashing the page
}

// VAT Chalan summary (wrapped in try-catch for servers without vat_chalans table)
$chalanSummary = ['total' => 0, 'pending' => 0, 'completed' => 0];
$recentChalans = [];
try {
    $chalanSummaryResult = @$conn->query("SELECT
        COUNT(*) as total,
        SUM(CASE WHEN status = 'pending' OR status = 'partially_processed' THEN 1 ELSE 0 END) as pending,
        SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed
    FROM vat_chalans");
    if ($chalanSummaryResult) { $chalanSummary = $chalanSummaryResult->fetch_assoc(); }

    $chalanResult = @$conn->query("
        SELECT vc.*,
            (SELECT COUNT(*) FROM vat_chalan_items WHERE chalan_id = vc.id) as item_count,
            (SELECT COUNT(*) FROM vat_chalan_items WHERE chalan_id = vc.id AND bond_status = 'approved') as approved_count,
            (SELECT COUNT(*) FROM vat_chalan_items WHERE chalan_id = vc.id AND bond_status = 'rejected') as rejected_count,
            (SELECT COUNT(*) FROM vat_chalan_items WHERE chalan_id = vc.id AND bond_status = 'pending') as pending_count
        FROM vat_chalans vc
        ORDER BY vc.created_at DESC
        LIMIT 10
    ");
    if ($chalanResult) { while ($row = $chalanResult->fetch_assoc()) { $recentChalans[] = $row; } }
} catch (\Throwable $e) {
    // vat_chalans table may not exist yet on this server
}

// Requisition summary with unit-wise counts
$reqSummary = ['total' => 0, 'selected_total' => 0, 'unit_count' => 0, 'pending_po' => 0, 'selected_pending_po' => 0];
$reqUnitCounts = [];
$pendingReqs = [];
try {
    $reqTotalResult = @$conn->query("SELECT COUNT(*) as total FROM requisitions");
    if ($reqTotalResult) {
        $reqSummary['total'] = intval($reqTotalResult->fetch_assoc()['total'] ?? 0);
    }

    $reqUnitCountResult = @$conn->query("SELECT COUNT(*) as unit_count FROM (SELECT $reqUnitExpr as unit_name FROM requisitions r GROUP BY unit_name) unit_list");
    if ($reqUnitCountResult) {
        $reqSummary['unit_count'] = intval($reqUnitCountResult->fetch_assoc()['unit_count'] ?? 0);
    }

    $pendingPoResult = @$conn->query("
        SELECT COUNT(*) as pending_po
        FROM requisitions r
        LEFT JOIN purchase_orders po ON po.requisition_id = r.id
        WHERE po.id IS NULL
    ");
    if ($pendingPoResult) {
        $reqSummary['pending_po'] = intval($pendingPoResult->fetch_assoc()['pending_po'] ?? 0);
    }

    $reqUnitResult = @$conn->query("
        SELECT
            $reqUnitExpr as unit_name,
            COUNT(DISTINCT r.id) as total_requisitions,
            SUM(CASE WHEN po.id IS NULL THEN 1 ELSE 0 END) as pending_po
        FROM requisitions r
        LEFT JOIN purchase_orders po ON po.requisition_id = r.id
        GROUP BY unit_name
        ORDER BY unit_name ASC
    ");
    if ($reqUnitResult) {
        while ($row = $reqUnitResult->fetch_assoc()) {
            $reqUnitCounts[] = $row;
            if ($reqUnitFilter !== '' && strcasecmp($reqUnitFilter, $row['unit_name'] ?? '') === 0) {
                $reqSummary['selected_total'] = intval($row['total_requisitions'] ?? 0);
                $reqSummary['selected_pending_po'] = intval($row['pending_po'] ?? 0);
            }
        }
    }

    if ($reqUnitFilter === '') {
        $reqSummary['selected_total'] = $reqSummary['total'];
        $reqSummary['selected_pending_po'] = $reqSummary['pending_po'];
    }

    $pendingReqSql = "
        SELECT
            r.id,
            r.req_no,
            r.department,
            r.buyer,
            $reqUnitExpr as unit_name,
            r.created_at
        FROM requisitions r
        LEFT JOIN purchase_orders po ON po.requisition_id = r.id
        WHERE po.id IS NULL
    ";
    if ($reqUnitFilter !== '') {
        $pendingReqSql .= " AND $reqUnitExpr = '" . $conn->real_escape_string($reqUnitFilter) . "'";
    }
    $pendingReqSql .= " ORDER BY r.created_at DESC, r.req_no ASC";

    $pendingReqResult = @$conn->query($pendingReqSql);
    if ($pendingReqResult) {
        while ($row = $pendingReqResult->fetch_assoc()) {
            $pendingReqs[] = $row;
        }
    }
} catch (\Throwable $e) {
    // Keep dashboard usable if requisition metadata is missing.
}

// Function to determine current step and progress
function getWorkflowProgress($po) {
    $isSea = ($po['shipment_mode'] ?? '') === 'by_sea';
    $bondType = strtolower(trim((string)($po['bond_type'] ?? 'bond')));
    $requiresPurchaseBond = $bondType !== 'no_bond';

    // Main PO workflow. Bond Processing is skipped only for explicit No Bond POs.
    $steps = [
        ['key' => 'po_date', 'name' => 'Requisition', 'short' => 'REQ', 'dept' => 'Purchase', 'icon' => '📋', 'page' => '01-requisition.php'],
        ['key' => 'pi_date', 'name' => 'Purchase (PI/PO)', 'short' => 'PI/PO', 'dept' => 'Purchase', 'icon' => '📝', 'page' => '02-purchase-pi-po.php'],
        ['key' => 'bank_submission_date', 'name' => 'Commercial (Bank)', 'short' => 'BANK', 'dept' => 'Commercial', 'icon' => '🏦', 'page' => '03-commercial-bank-submission.php'],
        ['key' => 'buyer_feedback_date', 'name' => 'Purchase (Feedback)', 'short' => 'FDBK', 'dept' => 'Purchase', 'icon' => '💬', 'page' => '04-purchase-buyer-feedback.php'],
        ['key' => 'feedback_submission_date', 'name' => 'Commercial (Feedback)', 'short' => 'SUBM', 'dept' => 'Commercial', 'icon' => '📤', 'page' => '05-commercial-feedback-submission.php'],
        ['key' => 'clearing_date', 'name' => 'Finance', 'short' => 'FIN', 'dept' => 'Finance', 'icon' => '💰', 'page' => '06-finance-clearing.php'],
        ['key' => 'transmitted_lc_date', 'name' => 'Commercial (LC)', 'short' => 'LC', 'dept' => 'Commercial', 'icon' => '📄', 'page' => '07-commercial-transmitted-lc.php'],
        ['key' => 'lc_sharing_to_supplier_date', 'name' => 'Purchase (LC to Supplier)', 'short' => 'SUPP', 'dept' => 'Purchase', 'icon' => '✉️', 'page' => '08-purchase-lc-to-supplier.php'],
        ['key' => 'ship_on_board_date', 'name' => 'Shipment', 'short' => 'SHIP', 'dept' => 'Shipment', 'icon' => '🚢', 'page' => '09-shipment.php'],
        ['key' => 'finance_amount_date', 'name' => 'Finance Amount', 'short' => 'F-AMT', 'dept' => 'Finance', 'icon' => '💵', 'page' => '09-5-finance-amount.php'],
    ];

    if ($requiresPurchaseBond) {
        array_splice($steps, 2, 0, [[
            'key' => 'bond_approval_date',
            'name' => 'Bond Processing',
            'short' => 'BOND',
            'dept' => 'Bond',
            'icon' => '🔐',
            'page' => '2.5-bond-processing.php'
        ]]);
    }

    // Route-specific steps
    if ($isSea) {
        // Sea: Original Docs → CNF → Coordination
        $steps[] = ['key' => 'original_doc_receiving_date', 'name' => 'Original Docs (Sea)', 'short' => 'DOCS', 'dept' => 'Commercial', 'icon' => '📑', 'page' => '10-commercial-docs.php'];
        $steps[] = ['key' => 'doc_sent_to_cnf_date', 'name' => 'Logistics (CNF)', 'short' => 'CNF', 'dept' => 'Logistics', 'icon' => '🏢', 'page' => '11-logistics-cnf.php'];
        $steps[] = ['key' => 'container_landing_date', 'name' => 'Logistics (Coord)', 'short' => 'LAND', 'dept' => 'Logistics', 'icon' => '⚓', 'page' => '12-logistics-coordination.php'];
    } else {
        // Non-sea: Endorsed Docs only
        $steps[] = ['key' => 'endorsed_copy_sharing_date', 'name' => 'Endorsed Docs (Non-Sea)', 'short' => 'DOCS', 'dept' => 'Commercial', 'icon' => '📑', 'page' => '10-commercial-endorsed-docs.php'];
    }

    // Common final steps: Bond → Finance → Truck → Store
    $steps[] = ['key' => 'bond_clearance_date', 'name' => 'Bond Dept', 'short' => 'BOND', 'dept' => 'Bond', 'icon' => '🔐', 'page' => '14-bond-department.php'];
    $steps[] = ['key' => 'btma_finance_date', 'name' => 'Finance (BTMA)', 'short' => 'BTMA', 'dept' => 'Finance', 'icon' => '💵', 'page' => '15-finance-btma.php'];
    $steps[] = ['key' => 'truck_load_date', 'name' => 'Truck Loading', 'short' => 'TRCK', 'dept' => 'Logistics', 'icon' => '🚛', 'page' => '13-logistics-truck-loading.php'];
    $steps[] = ['key' => 'product_receiving_date', 'name' => 'Store Receiving', 'short' => 'STORE', 'dept' => 'Store', 'icon' => '📦', 'page' => '16-store-receiving.php'];

    // Assign step numbers dynamically
    foreach ($steps as $i => &$s) { $s['step'] = $i + 1; }
    unset($s);

    $totalSteps = count($steps);
    $completedSteps = 0;
    $currentStep = null;
    $currentStepName = 'Not Started';
    $currentDept = '-';
    $currentStepPage = '02-purchase-pi-po.php';

    foreach ($steps as $i => $step) {
        $isStepComplete = !empty($po[$step['key']]);
        if ($step['key'] === 'bond_approval_date') {
            $bondStatus = strtolower(trim((string)($po['bond_status'] ?? '')));
            $isStepComplete = !empty($po[$step['key']]) && ($bondStatus === '' || $bondStatus === 'approved');
        }

        if ($isStepComplete) {
            $completedSteps = $step['step'];
            $steps[$i]['completed'] = true;
            $steps[$i]['date'] = $po[$step['key']];
        } else {
            $steps[$i]['completed'] = false;
            if ($currentStep === null) {
                $currentStep = $step['step'];
                $currentStepName = $step['name'];
                $currentDept = $step['dept'];
                $currentStepPage = $step['page'];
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
        $currentStepPage = $steps[1]['page'];
    }

    $progress = ($completedSteps / $totalSteps) * 100;

    return [
        'steps' => $steps,
        'completedSteps' => $completedSteps,
        'totalSteps' => $totalSteps,
        'progress' => $progress,
        'currentStep' => $currentStep ?? 1,
        'currentStepName' => $currentStepName,
        'currentDept' => $currentDept,
        'currentStepPage' => $currentStepPage,
        'isCompleted' => ($po['status'] ?? '') === 'completed' || $completedSteps >= $totalSteps
    ];
}

function getDashboardWorkflowProgress($po) {
    $workflow = getWorkflowProgress($po);
    $isSea = ($po['shipment_mode'] ?? '') === 'by_sea';

    if ($isSea) {
        return $workflow;
    }

    $steps = $workflow['steps'] ?? [];
    $hasCnfStep = false;
    foreach ($steps as $step) {
        if (($step['page'] ?? '') === '11-logistics-cnf.php') {
            $hasCnfStep = true;
            break;
        }
    }

    if ($hasCnfStep) {
        return $workflow;
    }

    $insertAt = null;
    foreach ($steps as $idx => $step) {
        if (($step['page'] ?? '') === '10-commercial-endorsed-docs.php') {
            $insertAt = $idx + 1;
            break;
        }
    }

    if ($insertAt === null) {
        return $workflow;
    }

    $extraSteps = [
        [
            'key' => 'doc_sent_to_cnf_date',
            'name' => 'Logistics (CNF)',
            'short' => 'CNF',
            'dept' => 'Logistics',
            'icon' => '🏢',
            'page' => '11-logistics-cnf.php',
            'skipped' => true,
            'completed' => false,
        ],
        [
            'key' => 'container_landing_date',
            'name' => 'Logistics (Coord)',
            'short' => 'LAND',
            'dept' => 'Logistics',
            'icon' => '⚓',
            'page' => '12-logistics-coordination.php',
            'skipped' => true,
            'completed' => false,
        ],
    ];

    array_splice($steps, $insertAt, 0, $extraSteps);

    foreach ($steps as $i => &$step) {
        $step['step'] = $i + 1;
    }
    unset($step);

    $workflow['steps'] = $steps;

    if (!empty($workflow['currentStepPage'])) {
        foreach ($steps as $step) {
            if (($step['page'] ?? '') === $workflow['currentStepPage']) {
                $workflow['currentStep'] = $step['step'];
                break;
            }
        }
    }

    return $workflow;
}

// Helper: Map shipment current_step to step info for dashboard display
function getShipmentStepInfo($currentStep, $shipmentMode) {
    $isSea = $shipmentMode === 'by_sea';

    if ($isSea) {
        // Sea: 9 post-shipment steps (Shipment→9.5→10a→11→12→14→15→13→16)
        $stepMap = [
            'shipment_saved'      => ['next' => 'Finance Amount',     'dept' => 'Finance',    'done' => 1],
            'finance_done'        => ['next' => 'Original Docs (Sea)','dept' => 'Commercial', 'done' => 2],
            'docs_original_shared'=> ['next' => 'Logistics (CNF)',    'dept' => 'Logistics',  'done' => 3],
            'cnf_done'            => ['next' => 'Logistics (Coord)',  'dept' => 'Logistics',  'done' => 4],
            'coordination_done'   => ['next' => 'Bond Dept',          'dept' => 'Bond',       'done' => 5],
            'bond_cleared'        => ['next' => 'Finance (BTMA)',     'dept' => 'Finance',    'done' => 6],
            'btma_done'           => ['next' => 'Truck Loading',      'dept' => 'Logistics',  'done' => 7],
            'truck_loaded'        => ['next' => 'Store Receiving',    'dept' => 'Store',      'done' => 8],
            'received'            => ['next' => 'Completed',          'dept' => 'Store',      'done' => 9],
        ];
        $total = 9;
    } else {
        // Non-sea: 7 post-shipment steps (Shipment→9.5→10b→14→15→13→16)
        $stepMap = [
            'shipment_saved'       => ['next' => 'Finance Amount',    'dept' => 'Finance',    'done' => 1],
            'finance_done'         => ['next' => 'Endorsed Docs',     'dept' => 'Commercial', 'done' => 2],
            'docs_endorsed_shared' => ['next' => 'Bond Dept',         'dept' => 'Bond',       'done' => 3],
            'local_bank_submitted' => ['next' => 'Bond Dept',         'dept' => 'Bond',       'done' => 3],
            'bond_cleared'         => ['next' => 'Finance (BTMA)',    'dept' => 'Finance',    'done' => 4],
            'btma_done'            => ['next' => 'Truck Loading',     'dept' => 'Logistics',  'done' => 5],
            'truck_loaded'         => ['next' => 'Store Receiving',   'dept' => 'Store',      'done' => 6],
            'received'             => ['next' => 'Completed',         'dept' => 'Store',      'done' => 7],
        ];
        $total = 7;
    }

    $info = $stepMap[$currentStep] ?? ['next' => 'Shipment', 'dept' => 'Shipment', 'done' => 0];

    return [
        'currentStepName' => $info['next'],
        'currentDept'     => $info['dept'],
        'completedSteps'  => $info['done'],
        'totalSteps'      => $total,
        'progress'        => ($info['done'] / $total) * 100,
        'isCompleted'     => $currentStep === 'received',
    ];
}

// Map step page → comment field stored in purchase_orders
function getStepCommentField($page) {
    $map = [
        '02-purchase-pi-po.php'                => 'po_comment',
        '03-commercial-bank-submission.php'    => 'commercial_remarks',
        '04-purchase-buyer-feedback.php'       => 'buyer_feedback_remarks',
        '05-commercial-feedback-submission.php'=> 'feedback_submission_comment',
        '06-finance-clearing.php'              => 'finance_comment',
        '07-commercial-transmitted-lc.php'     => 'transmitted_lc_comment',
        '08-purchase-lc-to-supplier.php'       => 'lc_sharing_comment',
        '09-shipment.php'                      => 'shipment_comment',
        '10-commercial-docs.php'               => 'commercial_docs_comment',
        '10-commercial-endorsed-docs.php'      => 'endorsed_docs_comment',
        '11-logistics-cnf.php'                 => 'cnf_comment',
        '12-logistics-coordination.php'        => 'logistics_remarks',
        '13-logistics-truck-loading.php'       => 'truck_loading_comment',
        '14-bond-department.php'               => 'bond_clearance_remarks',
        '15-finance-btma.php'                  => 'btma_finance_remarks',
        '16-store-receiving.php'               => 'store_remarks',
    ];
    return $map[$page] ?? null;
}

// Department bottleneck counts (active POs by current department)
$deptCounts = [];
try {
    $bottleneckResult = $conn->query("SELECT po.*, r.req_no, r.department, r.buyer, $reqUnitExpr as unit_name
        FROM purchase_orders po
        LEFT JOIN requisitions r ON po.requisition_id = r.id
        $scopeWhereClause
        AND (po.status != 'completed' OR po.status IS NULL)");
    if ($bottleneckResult) {
        while ($bpo = $bottleneckResult->fetch_assoc()) {
            $bwf = getDashboardWorkflowProgress($bpo);
            $dept = $bwf['currentDept'];
            if ($dept !== '-') {
                $deptCounts[$dept] = ($deptCounts[$dept] ?? 0) + 1;
            }
        }
    }
} catch (\Throwable $e) {
    // Prevent from crashing the page
}
arsort($deptCounts);

// URL builder helpers
function buildUrl($overrides = []) {
    $defaults = [
        'status' => $_GET['status'] ?? 'active',
        'search' => $_GET['search'] ?? '',
        'dept' => $_GET['dept'] ?? '',
        'mode' => $_GET['mode'] ?? '',
        'req_unit' => $_GET['req_unit'] ?? '',
        'date_from' => $_GET['date_from'] ?? '',
        'date_to' => $_GET['date_to'] ?? '',
        'sort' => $_GET['sort'] ?? '',
        'sort_dir' => $_GET['sort_dir'] ?? '',
        'page' => $_GET['page'] ?? 1,
        'download_pdf' => $_GET['download_pdf'] ?? '',
    ];
    $params = array_merge($defaults, $overrides);
    $params = array_filter($params, function($v) { return $v !== '' && $v !== null; });
    return 'dashboard.php?' . http_build_query($params);
}
function sortUrl($col) {
    $cur = $_GET['sort'] ?? '';
    $dir = $_GET['sort_dir'] ?? 'desc';
    return buildUrl(['sort' => $col, 'sort_dir' => ($cur === $col && $dir === 'asc') ? 'desc' : 'asc', 'page' => 1]);
}
function sortIcon($col) {
    $cur = $_GET['sort'] ?? '';
    $dir = $_GET['sort_dir'] ?? 'desc';
    if ($cur !== $col) return ' <span style="opacity:0.3">⇅</span>';
    return $dir === 'asc' ? ' ▲' : ' ▼';
}

// Selected PO for detail view
$selectedPoId = isset($_GET['view']) ? intval($_GET['view']) : null;
$selectedPO = null;
$selectedWorkflow = null;
$poItems = [];

if ($selectedPoId) {
    try {
        $poSql = "SELECT po.*, r.req_no, r.department, r.buyer,
            $financeAmountExpr as finance_amount_date
            FROM purchase_orders po
            LEFT JOIN requisitions r ON po.requisition_id = r.id
            WHERE po.id = $selectedPoId";
        $poResult = $conn->query($poSql);
        if ($poResult && $poResult->num_rows > 0) {
            $selectedPO = $poResult->fetch_assoc();
            $selectedWorkflow = getDashboardWorkflowProgress($selectedPO);

            $itemsResult = $conn->query("SELECT * FROM po_items WHERE po_id = $selectedPoId");
            if ($itemsResult) {
                while ($item = $itemsResult->fetch_assoc()) {
                    $poItems[] = $item;
                }
            }
        }
    } catch (\Throwable $e) {
        // Silently handle query errors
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
            grid-template-columns: repeat(3, 1fr);
            gap: 12px;
            margin-bottom: 20px;
        }
        
        .summary-card {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            color: white;
            padding: 15px 12px;
            border-radius: 12px;
            text-align: center;
            box-shadow: 0 4px 15px rgba(102, 126, 234, 0.3);
            cursor: pointer;
            transition: transform 0.2s, box-shadow 0.2s;
        }
        .summary-card:hover { transform: translateY(-3px); box-shadow: 0 6px 20px rgba(0,0,0,0.3); }
        .summary-card.selected { outline: 3px solid #fff; outline-offset: -3px; transform: translateY(-3px); }

        .summary-card.active { background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%); }
        .summary-card.transit { background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%); }
        .summary-card.completed { background: linear-gradient(135deg, #4facfe 0%, #00f2fe 100%); }

        .summary-card h3 { font-size: 26px; margin: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .summary-card p { margin: 5px 0 0; opacity: 0.9; font-size: 13px; }

        .requisition-section {
            margin-bottom: 20px;
            padding: 16px;
            background: #f8fbfc;
            border: 1px solid #e5eef2;
            border-radius: 10px;
        }
        .requisition-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            flex-wrap: wrap;
            margin-bottom: 14px;
        }
        .requisition-header h4 { margin: 0; color: #2c3e50; font-size: 16px; }
        .requisition-filter { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
        .requisition-filter select {
            padding: 8px 12px;
            border: 1px solid #d7e1e6;
            border-radius: 8px;
            background: #fff;
            font-size: 13px;
        }
        .requisition-filter button {
            padding: 8px 14px;
            border: none;
            border-radius: 8px;
            background: #16a085;
            color: #fff;
            cursor: pointer;
            font-size: 13px;
        }
        .pdf-download-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 10px 16px;
            border-radius: 8px;
            background: #2c3e50;
            color: #fff;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
            white-space: nowrap;
        }
        .pdf-download-btn:hover {
            background: #1f2d3a;
        }
        <?php if ($isPdfExport): ?>
        @page {
            size: A4 landscape;
            margin: 10mm;
        }
        html, body {
            background: #fff !important;
            overflow: visible !important;
        }
        .sidebar,
        .app-header,
        .app-footer,
        .filters-bar,
        .requisition-filter,
        .pdf-download-btn,
        .pagination,
        .modal-overlay {
            display: none !important;
        }
        .app-container,
        .main-wrapper,
        .main-content,
        .content-box {
            display: block !important;
            width: 100% !important;
            max-width: none !important;
            min-width: 0 !important;
            overflow: visible !important;
        }
        .main-content {
            margin: 0 !important;
            padding: 0 !important;
        }
        .content-box {
            box-shadow: none !important;
            border-radius: 0 !important;
            margin: 0 !important;
            padding: 0 !important;
        }
        .summary-cards {
            grid-template-columns: repeat(3, 1fr) !important;
            gap: 10px !important;
        }
        .summary-card,
        .req-stat,
        .requisition-section,
        .bottleneck-section,
        .chalan-section {
            break-inside: avoid;
            page-break-inside: avoid;
        }
        .orders-table,
        .chalan-table {
            width: 100% !important;
            min-width: 0 !important;
            max-width: none !important;
            table-layout: auto !important;
            overflow: visible !important;
            box-shadow: none !important;
        }
        .orders-table th,
        .orders-table td,
        .chalan-table th,
        .chalan-table td {
            padding: 8px 6px !important;
            font-size: 11px !important;
            white-space: normal !important;
            word-break: break-word !important;
        }
        .step-badge {
            white-space: normal !important;
        }
        <?php endif; ?>
        @media print {
            @page {
                size: A4 landscape;
                margin: 10mm;
            }
            html, body {
                background: #fff !important;
                overflow: visible !important;
            }
            .sidebar,
            .app-header,
            .app-footer,
            .filters-bar,
            .requisition-filter,
            .pdf-download-btn,
            .pagination,
            .modal-overlay {
                display: none !important;
            }
            .app-container,
            .main-wrapper,
            .main-content,
            .content-box {
                display: block !important;
                width: 100% !important;
                max-width: none !important;
                min-width: 0 !important;
                overflow: visible !important;
            }
            .main-content {
                margin: 0 !important;
                padding: 0 !important;
            }
            .content-box {
                box-shadow: none !important;
                border-radius: 0 !important;
                margin: 0 !important;
                padding: 0 !important;
            }
            .summary-cards {
                grid-template-columns: repeat(3, 1fr) !important;
                gap: 10px !important;
            }
            .summary-card,
            .req-stat,
            .requisition-section,
            .bottleneck-section,
            .chalan-section {
                break-inside: avoid;
                page-break-inside: avoid;
            }
            .orders-table,
            .chalan-table {
                width: 100% !important;
                min-width: 0 !important;
                max-width: none !important;
                table-layout: auto !important;
                overflow: visible !important;
                box-shadow: none !important;
            }
            .orders-table th,
            .orders-table td,
            .chalan-table th,
            .chalan-table td {
                padding: 8px 6px !important;
                font-size: 11px !important;
                white-space: normal !important;
                word-break: break-word !important;
            }
            .step-badge {
                white-space: normal !important;
            }
        }
        .req-stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
            gap: 10px;
            margin-bottom: 12px;
        }
        .req-stat {
            background: #fff;
            border: 1px solid #e8eef2;
            border-radius: 8px;
            padding: 12px;
        }
        .req-stat strong { display: block; color: #12304a; font-size: 22px; line-height: 1; margin-bottom: 6px; }
        .req-stat span { color: #607582; font-size: 12px; }
        .unit-counts { display: flex; gap: 8px; flex-wrap: wrap; }
        .unit-chip {
            display: inline-flex;
            gap: 6px;
            align-items: center;
            padding: 7px 10px;
            background: #fff;
            border: 1px solid #dce8ee;
            border-radius: 18px;
            color: #2c3e50;
            text-decoration: none;
            font-size: 12px;
        }
        .unit-chip.selected { background: #16a085; border-color: #16a085; color: #fff; }
        .unit-chip b { font-size: 13px; }
        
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
        
        .route-badge {
            display: inline-block;
            padding: 4px 12px;
            border-radius: 15px;
            font-size: 12px;
            font-weight: 600;
            margin-bottom: 15px;
        }
        .route-badge.sea { background: #e3f2fd; color: #1565c0; }
        .route-badge.non-sea { background: #fff3e0; color: #e65100; }
        .route-badge.pending { background: #eef2f6; color: #607582; }

        .workflow-steps {
            display: flex;
            align-items: flex-start;
            justify-content: center;
            flex-wrap: nowrap;
            gap: 0;
            padding: 0 5px;
        }

        .workflow-step {
            text-align: center;
            position: relative;
            flex: 1;
            min-width: 0;
        }

        /* Connecting line between steps */
        .workflow-step:not(:last-child)::after {
            content: '';
            position: absolute;
            top: 22px;
            left: calc(50% + 22px);
            width: calc(100% - 44px);
            height: 3px;
            background: #dee2e6;
            z-index: 0;
        }
        .workflow-step.completed:not(:last-child)::after {
            background: linear-gradient(90deg, #11998e, #38ef7d);
        }

        .step-icon {
            width: 44px;
            height: 44px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 6px;
            font-size: 18px;
            border: 3px solid #e9ecef;
            background: white;
            transition: all 0.3s ease;
            position: relative;
            z-index: 1;
        }

        .step-number {
            position: absolute;
            top: -6px;
            right: -6px;
            width: 18px;
            height: 18px;
            border-radius: 50%;
            background: #95a5a6;
            color: white;
            font-size: 9px;
            font-weight: 700;
            display: flex;
            align-items: center;
            justify-content: center;
            z-index: 2;
            border: 2px solid white;
        }

        .workflow-step.completed .step-number { background: #11998e; }
        .workflow-step.current .step-number { background: #f5576c; }

        .workflow-step.completed .step-icon {
            background: linear-gradient(135deg, #11998e 0%, #38ef7d 100%);
            border-color: #11998e;
            color: white;
            box-shadow: 0 3px 10px rgba(17, 153, 142, 0.3);
        }

        .workflow-step.current .step-icon {
            background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);
            border-color: #f093fb;
            color: white;
            animation: pulse 2s infinite;
            box-shadow: 0 3px 10px rgba(240, 147, 251, 0.4);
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
            font-size: 10px;
            font-weight: 700;
            color: #2c3e50;
            margin-bottom: 2px;
            line-height: 1.2;
        }

        .step-dept {
            font-size: 9px;
            color: #7f8c8d;
            margin-bottom: 2px;
        }

        .step-date {
            font-size: 9px;
            color: #27ae60;
            font-weight: 600;
        }

        .step-days {
            font-size: 8px;
            font-weight: 700;
            padding: 1px 5px;
            border-radius: 8px;
            display: inline-block;
            margin-top: 2px;
        }
        .step-days.fast { background: #d4edda; color: #155724; }
        .step-days.normal { background: #fff3cd; color: #856404; }
        .step-days.slow { background: #f8d7da; color: #721c24; }
        .step-days.waiting { background: #e8daef; color: #6c3483; animation: pulse 2s infinite; }

        .workflow-step.pending .step-label { color: #adb5bd; }
        .workflow-step.pending .step-dept { color: #ced4da; }
        .workflow-step.skipped .step-icon {
            background: #f8f9fa;
            border-style: dashed;
            opacity: 0.7;
        }
        .workflow-step.skipped .step-label,
        .workflow-step.skipped .step-dept {
            color: #b0b9c3;
        }
        .workflow-step { cursor: pointer; }
        .workflow-step:hover .step-icon { transform: scale(1.15); box-shadow: 0 4px 14px rgba(0,0,0,0.2); }
        .workflow-step:hover .step-label { text-decoration: underline; }
        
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
        
        /* Step Timeline */
        .timeline-section { margin-top: 30px; }
        .timeline-section h4 { margin-bottom: 15px; color: #2c3e50; }

        .timeline-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }
        .timeline-table th {
            background: #f8f9fa;
            padding: 10px 12px;
            text-align: left;
            font-weight: 600;
            color: #2c3e50;
            border-bottom: 2px solid #e9ecef;
            font-size: 12px;
        }
        .timeline-table td {
            padding: 9px 12px;
            border-bottom: 1px solid #f1f2f6;
            vertical-align: middle;
        }
        .timeline-table tr.completed-row td { color: #2c3e50; }
        .timeline-table tr.current-row td { background: #fff8f0; font-weight: 600; }
        .timeline-table tr.pending-row td { color: #adb5bd; }

        .timeline-status {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 10px;
            font-size: 11px;
            font-weight: 600;
        }
        .timeline-status.done { background: #d4edda; color: #155724; }
        .timeline-status.active { background: #fff3cd; color: #856404; }
        .timeline-status.waiting { background: #f1f2f6; color: #adb5bd; }

        .days-badge {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 10px;
            font-size: 11px;
            font-weight: 700;
        }
        .days-badge.fast { background: #d4edda; color: #155724; }
        .days-badge.normal { background: #fff3cd; color: #856404; }
        .days-badge.slow { background: #f8d7da; color: #721c24; }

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

        /* Bottleneck Bar */
        .bottleneck-section { margin-bottom: 20px; }
        .bottleneck-section h4 { margin: 0 0 10px; font-size: 14px; color: #2c3e50; }
        .bottleneck-bars { display: flex; gap: 8px; flex-wrap: wrap; }
        .bottleneck-item {
            flex: 1; min-width: 100px; padding: 10px 14px; border-radius: 8px;
            text-align: center; cursor: pointer; transition: transform 0.2s, box-shadow 0.2s; text-decoration: none;
        }
        .bottleneck-item:hover { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(0,0,0,0.15); }
        .bottleneck-item.selected { outline: 3px solid #2c3e50; outline-offset: -3px; }
        .bottleneck-item .count { font-size: 22px; font-weight: 700; display: block; }
        .bottleneck-item .dept-name { font-size: 11px; font-weight: 600; display: block; margin-top: 2px; }
        .dept-purchase { background: #dfe6e9; color: #2d3436; }
        .dept-commercial { background: #e8daef; color: #6c3483; }
        .dept-finance { background: #d4edda; color: #155724; }
        .dept-logistics { background: #fce4ec; color: #c62828; }
        .dept-bond { background: #fff3cd; color: #856404; }
        .dept-store { background: #d6eaf8; color: #1565c0; }
        .dept-shipment { background: #fbe9e7; color: #d84315; }

        /* Aging indicator */
        .aging-badge { display: inline-block; padding: 2px 7px; border-radius: 8px; font-size: 10px; font-weight: 700; }
        .aging-badge.ok { background: #d4edda; color: #155724; }
        .aging-badge.warn { background: #fff3cd; color: #856404; }
        .aging-badge.critical { background: #f8d7da; color: #721c24; animation: pulse 2s infinite; }

        /* Sortable headers */
        .orders-table th a { color: white; text-decoration: none; }
        .orders-table th a:hover { opacity: 0.85; }

        /* Reason / comment blink button */
        @keyframes blink-pulse {
            0%, 100% { opacity: 1; box-shadow: 0 0 0 0 rgba(231,76,60,0.6); }
            50%       { opacity: 0.85; box-shadow: 0 0 0 7px rgba(231,76,60,0); }
        }
        .reason-btn {
            background: #e74c3c;
            color: white;
            border: none;
            border-radius: 14px;
            padding: 4px 10px;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            animation: blink-pulse 1.4s infinite;
            white-space: nowrap;
        }
        .reason-btn:hover { background: #c0392b; animation: none; }

        /* Step note button inside modal workflow */
        .step-note-btn {
            background: none;
            border: none;
            cursor: pointer;
            font-size: 13px;
            padding: 0;
            margin-top: 2px;
            animation: blink-pulse 1.4s infinite;
            display: inline-block;
        }
        .step-note-btn:hover { animation: none; transform: scale(1.3); }

        /* Reason popup */
        .reason-popup-overlay {
            display: none;
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0,0,0,0.52);
            z-index: 3000;
            align-items: center;
            justify-content: center;
        }
        .reason-popup-overlay.active { display: flex; }
        .reason-popup {
            background: white;
            border-radius: 12px;
            padding: 26px 28px;
            max-width: 500px;
            width: 92%;
            box-shadow: 0 12px 44px rgba(0,0,0,0.3);
            position: relative;
        }
        .reason-popup h4 { margin: 0 0 4px; color: #2c3e50; font-size: 16px; }
        .reason-popup .rp-step { font-size: 12px; color: #7f8c8d; margin-bottom: 16px; }
        .reason-popup .rp-body { background: #fdf6f6; border-left: 4px solid #e74c3c; padding: 14px 16px; border-radius: 6px; color: #2c3e50; font-size: 14px; line-height: 1.7; white-space: pre-wrap; }
        .reason-popup .rp-close { position: absolute; top: 12px; right: 14px; background: #f1f2f6; border: none; border-radius: 50%; width: 30px; height: 30px; cursor: pointer; font-size: 17px; line-height: 30px; text-align: center; color: #555; }

        /* Total value card */
        .summary-card.value { background: linear-gradient(135deg, #f7971e 0%, #ffd200 100%); }
        .summary-card.chalan { background: linear-gradient(135deg, #a18cd1 0%, #fbc2eb 100%); }
        .dashboard-scope { margin: -4px 0 18px; color: #607582; font-size: 14px; font-weight: 500; }
        .dashboard-scope strong { color: #12304a; }
        .dashboard-topbar {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 16px;
            flex-wrap: wrap;
        }
        .dashboard-topbar .requisition-filter {
            justify-content: flex-end;
        }

        /* VAT Chalan section */
        .chalan-section { margin-top: 30px; }
        .chalan-section h3 { margin-bottom: 15px; color: #2c3e50; }
        .chalan-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            background: white;
            border-radius: 12px;
            overflow: hidden;
            box-shadow: 0 2px 10px rgba(0,0,0,0.08);
        }
        .chalan-table th {
            background: #6c5ce7;
            color: white;
            padding: 12px 15px;
            text-align: left;
            font-weight: 500;
            font-size: 13px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .chalan-table td {
            padding: 12px 15px;
            border-bottom: 1px solid #eee;
            font-size: 14px;
        }
        .chalan-table tr:hover { background: #f8f9fa; }
        .chalan-status { display: inline-block; padding: 4px 10px; border-radius: 20px; font-size: 11px; font-weight: 600; }
        .chalan-status.pending { background: #fff3cd; color: #856404; }
        .chalan-status.partially_processed { background: #d6eaf8; color: #1565c0; }
        .chalan-status.completed { background: #d4edda; color: #155724; }
    </style>
</head>


            <main class="main-content">
                <div class="content-box">
                    <h1>📊 Workflow Dashboard</h1>
                    <div class="dashboard-scope">
                        <strong>Unit Scope:</strong> <?php echo $reqUnitFilter !== '' ? htmlspecialchars($reqUnitFilter) : 'All Units'; ?>
                    </div>
                    
                    <form method="GET" class="requisition-filter" style="justify-content:flex-end; margin: 0 0 14px;">
                        <input type="hidden" name="status" value="<?php echo htmlspecialchars($statusFilter); ?>">
                        <input type="hidden" name="search" value="<?php echo htmlspecialchars($searchQuery); ?>">
                        <input type="hidden" name="dept" value="<?php echo htmlspecialchars($deptFilter); ?>">
                        <input type="hidden" name="mode" value="<?php echo htmlspecialchars($modeFilter); ?>">
                        <input type="hidden" name="date_from" value="<?php echo htmlspecialchars($dateFrom); ?>">
                        <input type="hidden" name="date_to" value="<?php echo htmlspecialchars($dateTo); ?>">
                        <input type="hidden" name="sort" value="<?php echo htmlspecialchars($sortCol); ?>">
                        <input type="hidden" name="sort_dir" value="<?php echo htmlspecialchars($sortDir); ?>">
                        <?php if ($isPdfExport): ?>
                        <input type="hidden" name="download_pdf" value="1">
                        <?php endif; ?>
                        <select name="req_unit">
                            <option value="">All Units</option>
                            <?php foreach ($reqUnitCounts as $unitRow): $unitName = $unitRow['unit_name'] ?? 'Unassigned'; ?>
                            <option value="<?php echo htmlspecialchars($unitName); ?>" <?php echo strcasecmp($reqUnitFilter, $unitName) === 0 ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($unitName); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit">Check Unit</button>
                        <a href="<?php echo htmlspecialchars(buildUrl(['download_pdf' => 1, 'page' => 1])); ?>" class="pdf-download-btn" target="_blank" rel="noopener">Download PDF</a>
                        <?php if ($reqUnitFilter !== ''): ?>
                        <a href="<?php echo buildUrl(['req_unit' => '', 'page' => 1]); ?>" style="color:#e74c3c; text-decoration:none; font-size:13px;">Clear Unit</a>
                        <?php endif; ?>
                    </form>

                    <!-- Summary Cards -->
                    <div class="summary-cards">
                        <a href="<?php echo buildUrl(['status' => 'all', 'page' => 1]); ?>" class="summary-card <?php echo $statusFilter === 'all' ? 'selected' : ''; ?>" style="text-decoration:none; color:inherit;">
                            <h3><?php echo number_format(intval($summary['total'] ?? 0)); ?></h3>
                            <p>Total Orders</p>
                        </a>
                        <a href="<?php echo buildUrl(['status' => 'active', 'page' => 1]); ?>" class="summary-card active <?php echo $statusFilter === 'active' ? 'selected' : ''; ?>" style="text-decoration:none; color:inherit;">
                            <h3><?php echo number_format(intval($summary['active'] ?? 0)); ?></h3>
                            <p>Active / In Progress</p>
                        </a>
                        <a href="<?php echo buildUrl(['status' => 'in_transit', 'page' => 1]); ?>" class="summary-card transit <?php echo $statusFilter === 'in_transit' ? 'selected' : ''; ?>" style="text-decoration:none; color:inherit;">
                            <h3><?php echo number_format(intval($summary['in_transit'] ?? 0)); ?></h3>
                            <p>In Transit</p>
                        </a>
                        <a href="<?php echo buildUrl(['status' => 'completed', 'page' => 1]); ?>" class="summary-card completed <?php echo $statusFilter === 'completed' ? 'selected' : ''; ?>" style="text-decoration:none; color:inherit;">
                            <h3><?php echo number_format(intval($summary['completed'] ?? 0)); ?></h3>
                            <p>Completed</p>
                        </a>
                        <div class="summary-card value" style="cursor: default;">
                            <h3><?php echo number_format(floatval($totalValue ?? 0), 0); ?></h3>
                            <p>Active Order Value</p>
                        </div>
                        <a href="#vat-chalan-section" onclick="document.getElementById('vat-chalan-section').scrollIntoView({behavior:'smooth'});return false;" class="summary-card chalan" style="text-decoration:none; color:inherit;">
                            <h3><?php echo number_format(intval($chalanSummary['total'] ?? 0)); ?></h3>
                            <p>VAT Chalans (<?php echo intval($chalanSummary['pending'] ?? 0); ?> pending)</p>
                        </a>
                    </div>

                    <!-- Requisition Summary -->
                    <div class="requisition-section">
                        <div class="requisition-header">
                            <h4>Requisition Summary</h4>
                        </div>
                        <div class="req-stats">
                            <div class="req-stat">
                                <strong><?php echo number_format(intval($reqSummary['total'] ?? 0)); ?></strong>
                                <span>Total Requisitions</span>
                            </div>
                            <div class="req-stat">
                                <strong><?php echo number_format(intval($reqSummary['selected_total'] ?? 0)); ?></strong>
                                <span><?php echo $reqUnitFilter !== '' ? htmlspecialchars($reqUnitFilter) : 'All Units'; ?></span>
                            </div>
                            <div class="req-stat">
                                <strong><?php echo number_format(intval($reqSummary['unit_count'] ?? 0)); ?></strong>
                                <span>Units Found</span>
                            </div>
                            <div class="req-stat">
                                <strong><?php echo number_format(intval($reqSummary['selected_pending_po'] ?? 0)); ?></strong>
                                <span>Without PO<?php echo $reqUnitFilter !== '' ? ' in Unit' : ''; ?></span>
                            </div>
                        </div>
                        <?php if (!empty($reqUnitCounts)): ?>
                        <div class="unit-counts">
                            <?php foreach ($reqUnitCounts as $unitRow):
                                $unitName = $unitRow['unit_name'] ?? 'Unassigned';
                                $isReqUnitSelected = $reqUnitFilter !== '' && strcasecmp($reqUnitFilter, $unitName) === 0;
                            ?>
                            <a class="unit-chip <?php echo $isReqUnitSelected ? 'selected' : ''; ?>" href="<?php echo buildUrl(['req_unit' => $isReqUnitSelected ? '' : $unitName, 'page' => 1]); ?>">
                                <span><?php echo htmlspecialchars($unitName); ?></span>
                                <b><?php echo number_format(intval($unitRow['total_requisitions'] ?? 0)); ?></b>
                            </a>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>

                    </div>
                    
                    <!-- Department Bottleneck -->
                    <?php if (!empty($deptCounts)): ?>
                    <div class="bottleneck-section">
                        <h4>Department Workload (Active POs)</h4>
                        <div class="bottleneck-bars">
                            <?php
                            $deptColors = ['Purchase' => 'purchase', 'Commercial' => 'commercial', 'Finance' => 'finance', 'Logistics' => 'logistics', 'Bond' => 'bond', 'Store' => 'store', 'Shipment' => 'shipment'];
                            foreach ($deptCounts as $dept => $count):
                                $colorClass = $deptColors[$dept] ?? 'purchase';
                                $isSelected = (strtolower($deptFilter) === strtolower($dept));
                            ?>
                            <a href="<?php echo buildUrl(['dept' => $isSelected ? '' : $dept, 'page' => 1]); ?>"
                               class="bottleneck-item dept-<?php echo $colorClass; ?> <?php echo $isSelected ? 'selected' : ''; ?>">
                                <span class="count"><?php echo $count; ?></span>
                                <span class="dept-name"><?php echo $dept; ?></span>
                            </a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Filters -->
                    <form method="GET" class="filters-bar">
                        <input type="text" name="search" placeholder="🔍 Search PO, Supplier, LC..." value="<?php echo htmlspecialchars($searchQuery); ?>">
                        <select name="status">
                            <option value="active" <?php echo $statusFilter === 'active' ? 'selected' : ''; ?>>Active Orders</option>
                            <option value="in_transit" <?php echo $statusFilter === 'in_transit' ? 'selected' : ''; ?>>In Transit</option>
                            <option value="completed" <?php echo $statusFilter === 'completed' ? 'selected' : ''; ?>>Completed</option>
                            <option value="all" <?php echo $statusFilter === 'all' ? 'selected' : ''; ?>>All Orders</option>
                        </select>
                        <select name="mode">
                            <option value="">All Modes</option>
                            <option value="by_sea" <?php echo $modeFilter === 'by_sea' ? 'selected' : ''; ?>>By Sea</option>
                            <option value="by_road" <?php echo $modeFilter === 'by_road' ? 'selected' : ''; ?>>By Road</option>
                            <option value="by_air" <?php echo $modeFilter === 'by_air' ? 'selected' : ''; ?>>By Air</option>
                            <option value="from_epz" <?php echo $modeFilter === 'from_epz' ? 'selected' : ''; ?>>From EPZ</option>
                            <option value="from_local_warehouse" <?php echo $modeFilter === 'from_local_warehouse' ? 'selected' : ''; ?>>Local Warehouse</option>
                        </select>
                        <input type="date" name="date_from" value="<?php echo htmlspecialchars($dateFrom); ?>" title="From date" style="padding:8px 10px; border:1px solid #ddd; border-radius:8px; font-size:13px;">
                        <input type="date" name="date_to" value="<?php echo htmlspecialchars($dateTo); ?>" title="To date" style="padding:8px 10px; border:1px solid #ddd; border-radius:8px; font-size:13px;">
                        <input type="hidden" name="dept" value="<?php echo htmlspecialchars($deptFilter); ?>">
                        <input type="hidden" name="req_unit" value="<?php echo htmlspecialchars($reqUnitFilter); ?>">
                        <input type="hidden" name="sort" value="<?php echo htmlspecialchars($sortCol); ?>">
                        <input type="hidden" name="sort_dir" value="<?php echo htmlspecialchars($sortDir); ?>">
                        <button type="submit">Filter</button>
                        <?php
                        $hasFilters = !empty($searchQuery) || $statusFilter !== 'active' || !empty($deptFilter) || !empty($modeFilter) || !empty($reqUnitFilter) || !empty($dateFrom) || !empty($dateTo);
                        if ($hasFilters): ?>
                        <a href="dashboard.php" style="color: #e74c3c; text-decoration: none;">✕ Clear All</a>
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
                                    <th><a href="<?php echo sortUrl('po_no'); ?>">PO Number<?php echo sortIcon('po_no'); ?></a></th>
                                    <th><a href="<?php echo sortUrl('req_no'); ?>">Req No<?php echo sortIcon('req_no'); ?></a></th>
                                    <th><a href="<?php echo sortUrl('unit'); ?>">Unit<?php echo sortIcon('unit'); ?></a></th>
                                    <th><a href="<?php echo sortUrl('supplier'); ?>">Supplier<?php echo sortIcon('supplier'); ?></a></th>
                                    <th><a href="<?php echo sortUrl('lc_number'); ?>">LC Number<?php echo sortIcon('lc_number'); ?></a></th>
                                    <th>Items</th>
                                    <th>Progress</th>
                                    <th>Current Step</th>
                                <th>Age</th>
                                <th><a href="<?php echo sortUrl('updated_at'); ?>">Updated<?php echo sortIcon('updated_at'); ?></a></th>
                                <th>Reason</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($orders as $order): try {
                                $isShipmentRow = !empty($order['_is_shipment_row']);

                                if ($isShipmentRow) {
                                    // Per-shipment row: use shipment step info
                                    $shipInfo = getShipmentStepInfo(
                                        $order['_current_step'] ?? '',
                                        $order['_shipment_mode'] ?? ($order['shipment_mode'] ?? '')
                                    );
                                    $progressClass = $shipInfo['progress'] < 33 ? 'low' : ($shipInfo['progress'] < 66 ? 'mid' : 'high');
                                    $deptClass = strtolower(str_replace(' ', '', $shipInfo['currentDept']));
                                    $stepName = $shipInfo['currentStepName'];
                                    $completedSteps = $shipInfo['completedSteps'];
                                    $totalSteps = $shipInfo['totalSteps'];
                                    $progressPct = $shipInfo['progress'];
                                    $isCompleted = $shipInfo['isCompleted'];
                                    $agingDays = null; // skip aging for shipment rows
                                    $agingClass = '';
                                    $currentStepComment = null;
                                    $currentStepCommentLabel = '';
                                } else {
                                    // Regular PO row
                                    $workflow = getDashboardWorkflowProgress($order);
                                    $progressClass = $workflow['progress'] < 33 ? 'low' : ($workflow['progress'] < 66 ? 'mid' : 'high');
                                    $deptClass = strtolower(str_replace(' ', '', $workflow['currentDept']));
                                    $stepName = $workflow['currentStepName'];
                                    $completedSteps = $workflow['completedSteps'];
                                    $totalSteps = $workflow['totalSteps'];
                                    $progressPct = $workflow['progress'];
                                    $isCompleted = $workflow['isCompleted'];
                                    // Compute aging (days at current step)
                                    $agingDays = null;
                                    $lastDate = null;
                                    foreach ($workflow['steps'] as $ws) {
                                        if (!empty($ws['completed']) && isset($ws['date'])) {
                                            $lastDate = $ws['date'];
                                        } elseif (isset($ws['current']) && $lastDate) {
                                            try {
                                                $agingDays = (new DateTime($lastDate))->diff(new DateTime('now'))->days;
                                            } catch (\Throwable $e) {
                                                $agingDays = null;
                                            }
                                            break;
                                        }
                                    }
                                    $agingClass = $agingDays === null ? '' : ($agingDays > 7 ? 'critical' : ($agingDays > 3 ? 'warn' : 'ok'));

                                    // Show comment only if someone saved a note at the current waiting step
                                    $currentStepComment = null;
                                    $currentStepCommentLabel = '';
                                    $cmtField = getStepCommentField($workflow['currentStepPage']);
                                    if ($cmtField && !empty($order[$cmtField])) {
                                        $currentStepComment = $order[$cmtField];
                                        $currentStepCommentLabel = $workflow['currentStepName'];
                                    }
                                }
                            ?>
                            <tr class="clickable" onclick="window.location='<?php echo buildUrl(['view' => $order['id']]); ?>'">
                                <td>
                                    <strong><?php echo htmlspecialchars($order['po_no'] ?: '-'); ?></strong>
                                    <?php if ($isShipmentRow): ?>
                                    <span style="display:inline-block; background:#eef2ff; color:#4a6cf7; font-size:11px; font-weight:600; padding:1px 6px; border-radius:4px; margin-left:4px;">S<?php echo intval($order['_shipment_number']); ?></span>
                                    <?php if (!empty($order['_has_remaining']) && intval($order['_shipment_number']) === intval($order['_total_shipments'])): ?>
                                    <span style="display:inline-block; background:#fff3e0; color:#e67e22; font-size:10px; font-weight:600; padding:1px 5px; border-radius:4px; margin-left:2px;">Remaining</span>
                                    <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo htmlspecialchars($order['req_no'] ?: '-'); ?></td>
                                <td><?php echo htmlspecialchars($order['unit_name'] ?: 'Unassigned'); ?></td>
                                <td><?php echo htmlspecialchars($order['supplier_name'] ?: '-'); ?></td>
                                <td><?php echo htmlspecialchars($order['lc_number'] ?: '-'); ?></td>
                                <td><?php echo intval($order['item_count']); ?> items</td>
                                <td style="min-width: 120px;">
                                    <div class="progress-bar-mini">
                                        <div class="fill <?php echo $progressClass; ?>" style="width: <?php echo $progressPct; ?>%"></div>
                                    </div>
                                    <small style="color: #7f8c8d;"><?php echo $completedSteps; ?>/<?php echo $totalSteps; ?> steps</small>
                                </td>
                                <td>
                                    <span class="step-badge <?php echo $deptClass; ?>">
                                        <?php echo $stepName; ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($agingDays !== null): ?>
                                    <span class="aging-badge <?php echo $agingClass; ?>"><?php echo $agingDays; ?>d</span>
                                    <?php elseif ($isCompleted): ?>
                                    <span style="color:#27ae60; font-size:12px;">Done</span>
                                    <?php else: ?>-<?php endif; ?>
                                </td>
                                <td><?php echo $order['updated_at'] ? date('d M Y', strtotime($order['updated_at'])) : '-'; ?></td>
                                <td>
                                    <?php if (!empty($currentStepComment)): ?>
                                    <button class="reason-btn" onclick="event.stopPropagation(); showReason(<?php echo htmlspecialchars(json_encode($currentStepCommentLabel), ENT_QUOTES); ?>, <?php echo htmlspecialchars(json_encode($currentStepComment), ENT_QUOTES); ?>)">💬 Note</button>
                                    <?php else: ?>-<?php endif; ?>
                                </td>
                            </tr>
                            <?php } catch (\Throwable $e) { /* skip row with bad data */ } endforeach; ?>
                        </tbody>
                    </table>
                    
                    <!-- Pagination -->
                    <?php if (!$isPdfExport && $totalPages > 1): ?>
                    <div class="pagination">
                        <?php if ($page > 1): ?>
                        <a href="<?php echo buildUrl(['page' => $page - 1]); ?>">← Prev</a>
                        <?php else: ?>
                        <span class="disabled">← Prev</span>
                        <?php endif; ?>

                        <?php
                        $startPage = max(1, intval($page) - 2);
                        $endPage = min(intval($totalPages), intval($page) + 2);
                        if ($startPage > 1): ?>
                        <a href="<?php echo buildUrl(['page' => 1]); ?>">1</a>
                        <?php if ($startPage > 2): ?><span>...</span><?php endif; ?>
                        <?php endif; ?>

                        <?php for ($i = $startPage; $i <= $endPage; $i++): ?>
                        <?php if ($i == $page): ?>
                        <span class="current"><?php echo $i; ?></span>
                        <?php else: ?>
                        <a href="<?php echo buildUrl(['page' => $i]); ?>"><?php echo $i; ?></a>
                        <?php endif; ?>
                        <?php endfor; ?>

                        <?php if ($endPage < $totalPages): ?>
                        <?php if ($endPage < $totalPages - 1): ?><span>...</span><?php endif; ?>
                        <a href="<?php echo buildUrl(['page' => $totalPages]); ?>"><?php echo $totalPages; ?></a>
                        <?php endif; ?>

                        <?php if ($page < $totalPages): ?>
                        <a href="<?php echo buildUrl(['page' => $page + 1]); ?>">Next →</a>
                        <?php else: ?>
                        <span class="disabled">Next →</span>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                    <?php endif; ?>

                    <!-- VAT Chalan Section -->
                    <?php if (!empty($recentChalans)): ?>
                    <div class="chalan-section" id="vat-chalan-section">
                        <h3>VAT Chalans (Local Purchase)</h3>
                        <table class="chalan-table">
                            <thead>
                                <tr>
                                    <th>Chalan No</th>
                                    <th>Date</th>
                                    <th>Supplier</th>
                                    <th>Items</th>
                                    <th>Approved</th>
                                    <th>Rejected</th>
                                    <th>Pending</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recentChalans as $chalan): ?>
                                <tr style="cursor:pointer;" onclick="window.location='local-purchase-chalan.php?id=<?php echo $chalan['id']; ?>'">
                                    <td><strong><?php echo htmlspecialchars($chalan['chalan_no']); ?></strong></td>
                                    <td><?php echo $chalan['chalan_date'] ? date('d M Y', strtotime($chalan['chalan_date'])) : '-'; ?></td>
                                    <td><?php echo htmlspecialchars($chalan['supplier_name'] ?: '-'); ?></td>
                                    <td><?php echo intval($chalan['item_count']); ?></td>
                                    <td style="color:#27ae60; font-weight:600;"><?php echo intval($chalan['approved_count']); ?></td>
                                    <td style="color:#e74c3c; font-weight:600;"><?php echo intval($chalan['rejected_count']); ?></td>
                                    <td style="color:#f39c12; font-weight:600;"><?php echo intval($chalan['pending_count']); ?></td>
                                    <td>
                                        <span class="chalan-status <?php echo $chalan['status']; ?>">
                                            <?php echo ucwords(str_replace('_', ' ', $chalan['status'])); ?>
                                        </span>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        <div style="margin-top: 10px; display: flex; gap: 10px;">
                            <a href="local-purchase-chalan.php" style="color: #6c5ce7; text-decoration: none; font-weight: 600; font-size: 13px;">View All Chalans &rarr;</a>
                            <a href="local-purchase-bond.php" style="color: #6c5ce7; text-decoration: none; font-weight: 600; font-size: 13px;">Bond Review &rarr;</a>
                        </div>
                    </div>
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
    <div class="modal-overlay" onclick="if(event.target === this) window.location='<?php echo buildUrl(); ?>'">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h2>📋 <?php echo htmlspecialchars($selectedPO['po_no'] ?: 'PO Details'); ?></h2>
                    <p style="margin: 5px 0 0; opacity: 0.8; font-size: 14px;">
                        <?php echo $selectedWorkflow['isCompleted'] ? '✅ Completed' : '🔄 In Progress - Step ' . $selectedWorkflow['currentStep'] . ' of ' . $selectedWorkflow['totalSteps']; ?>
                    </p>
                </div>
                <div style="display: flex; align-items: center; gap: 10px;">
                    <a href="#step-timeline" onclick="document.getElementById('step-timeline').scrollIntoView({behavior:'smooth'});return false;" style="background: rgba(255,255,255,0.2); color: white; padding: 6px 14px; border-radius: 6px; text-decoration: none; font-size: 13px; font-weight: 600; white-space: nowrap;">📅 Timeline</a>
                    <a href="<?php echo buildUrl(); ?>" class="close-btn">×</a>
                </div>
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
                
                <!-- Route & Progress -->
                <?php
                    $shipmentMode = trim((string)($selectedPO['shipment_mode'] ?? ''));
                    $isSea = $shipmentMode === 'by_sea';
                    $hasRoute = $shipmentMode !== '';
                    $routeBadgeClass = !$hasRoute ? 'pending' : ($isSea ? 'sea' : 'non-sea');
                ?>
                <div style="display: flex; align-items: center; gap: 15px; margin-bottom: 10px;">
                    <span class="route-badge <?php echo $routeBadgeClass; ?>">
                        <?php echo $isSea ? '🚢 Sea Route (' . $selectedWorkflow['totalSteps'] . ' steps)' : '🚚 Non-Sea Route (' . $selectedWorkflow['totalSteps'] . ' steps)'; ?>
                    </span>
                    <?php if (!$hasRoute): ?>
                    <script>
                        document.currentScript.previousElementSibling.textContent = <?php echo json_encode('Route Pending (' . $selectedWorkflow['totalSteps'] . ' steps)'); ?>;
                    </script>
                    <?php endif; ?>
                    <span style="font-size: 13px; color: #7f8c8d;">
                        <?php echo $selectedWorkflow['completedSteps']; ?>/<?php echo $selectedWorkflow['totalSteps']; ?> completed
                    </span>
                </div>

                <div class="workflow-progress-bar">
                    <div class="workflow-progress-fill" style="width: <?php echo $selectedWorkflow['progress']; ?>%"></div>
                    <span class="progress-text"><?php echo round($selectedWorkflow['progress']); ?>%</span>
                </div>

                <!-- Workflow Steps -->
                <?php
                    $allSteps = $selectedWorkflow['steps'];
                    $half = ceil(count($allSteps) / 2);

                    // Pre-compute days held for each step
                    $stepDays = [];
                    $pDate = null;
                    foreach ($allSteps as $idx => $s) {
                        $sDate = isset($s['date']) ? $s['date'] : null;
                        try {
                            if ($s['completed'] && $sDate && $pDate) {
                                $dd1 = new DateTime($pDate);
                                $dd2 = new DateTime($sDate);
                                $stepDays[$idx] = (int)$dd1->diff($dd2)->days;
                            } elseif (isset($s['current']) && $pDate) {
                                $dd1 = new DateTime($pDate);
                                $dd2 = new DateTime('now');
                                $stepDays[$idx] = (int)$dd1->diff($dd2)->days;
                            } else {
                                $stepDays[$idx] = null;
                            }
                        } catch (\Throwable $e) {
                            $stepDays[$idx] = null;
                        }
                        if ($s['completed'] && $sDate) $pDate = $sDate;
                    }
                ?>
                <!-- Row 1 (first half) -->
                <div class="workflow-steps" style="margin-bottom: 20px;">
                    <?php foreach (array_slice($allSteps, 0, $half, true) as $idx => $step):
                        $stepClass = !empty($step['skipped']) ? 'skipped' : ($step['completed'] ? 'completed' : (isset($step['current']) ? 'current' : 'pending'));
                        $daysHeld = $stepDays[$idx];
                        $daysCls = 'fast';
                        if ($daysHeld !== null) {
                            if ($daysHeld > 7) $daysCls = 'slow';
                            elseif ($daysHeld > 3) $daysCls = 'normal';
                        }
                    ?>
                    <?php
                        $stepCmtField = getStepCommentField($step['page'] ?? '');
                        $stepComment = ($stepCmtField && !empty($selectedPO[$stepCmtField])) ? $selectedPO[$stepCmtField] : null;
                    ?>
                    <div class="workflow-step <?php echo $stepClass; ?>" onclick="window.location='<?php echo $step['page']; ?>?po_id=<?php echo $selectedPoId; ?>'" title="Go to <?php echo $step['name']; ?>">
                        <div class="step-icon">
                            <span class="step-number"><?php echo $step['step']; ?></span>
                            <?php echo $step['completed'] ? '✓' : $step['icon']; ?>
                        </div>
                        <div class="step-label"><?php echo $step['name']; ?></div>
                        <div class="step-dept"><?php echo $step['dept']; ?></div>
                        <?php if ($step['completed'] && isset($step['date'])): ?>
                        <div class="step-date"><?php echo date('d/m', strtotime($step['date'])); ?></div>
                        <?php endif; ?>
                        <?php if ($daysHeld !== null && $step['completed']): ?>
                        <div class="step-days <?php echo $daysCls; ?>"><?php echo $daysHeld; ?>d</div>
                        <?php elseif ($daysHeld !== null && isset($step['current'])): ?>
                        <div class="step-days waiting"><?php echo $daysHeld; ?>d waiting</div>
                        <?php endif; ?>
                        <?php if ($stepComment): ?>
                        <button class="step-note-btn" onclick="event.stopPropagation(); showReason(<?php echo htmlspecialchars(json_encode($step['name']), ENT_QUOTES); ?>, <?php echo htmlspecialchars(json_encode($stepComment), ENT_QUOTES); ?>)">💬</button>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>

                <!-- Row 2 (second half) -->
                <div class="workflow-steps">
                    <?php foreach (array_slice($allSteps, $half, null, true) as $idx => $step):
                        $stepClass = !empty($step['skipped']) ? 'skipped' : ($step['completed'] ? 'completed' : (isset($step['current']) ? 'current' : 'pending'));
                        $daysHeld = $stepDays[$idx];
                        $daysCls = 'fast';
                        if ($daysHeld !== null) {
                            if ($daysHeld > 7) $daysCls = 'slow';
                            elseif ($daysHeld > 3) $daysCls = 'normal';
                        }
                    ?>
                    <?php
                        $stepCmtField = getStepCommentField($step['page'] ?? '');
                        $stepComment = ($stepCmtField && !empty($selectedPO[$stepCmtField])) ? $selectedPO[$stepCmtField] : null;
                    ?>
                    <div class="workflow-step <?php echo $stepClass; ?>" onclick="window.location='<?php echo $step['page']; ?>?po_id=<?php echo $selectedPoId; ?>'" title="Go to <?php echo $step['name']; ?>">
                        <div class="step-icon">
                            <span class="step-number"><?php echo $step['step']; ?></span>
                            <?php echo $step['completed'] ? '✓' : $step['icon']; ?>
                        </div>
                        <div class="step-label"><?php echo $step['name']; ?></div>
                        <div class="step-dept"><?php echo $step['dept']; ?></div>
                        <?php if ($step['completed'] && isset($step['date'])): ?>
                        <div class="step-date"><?php echo date('d/m', strtotime($step['date'])); ?></div>
                        <?php endif; ?>
                        <?php if ($daysHeld !== null && $step['completed']): ?>
                        <div class="step-days <?php echo $daysCls; ?>"><?php echo $daysHeld; ?>d</div>
                        <?php elseif ($daysHeld !== null && isset($step['current'])): ?>
                        <div class="step-days waiting"><?php echo $daysHeld; ?>d waiting</div>
                        <?php endif; ?>
                        <?php if ($stepComment): ?>
                        <button class="step-note-btn" onclick="event.stopPropagation(); showReason(<?php echo htmlspecialchars(json_encode($step['name']), ENT_QUOTES); ?>, <?php echo htmlspecialchars(json_encode($stepComment), ENT_QUOTES); ?>)">💬</button>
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
                                <td><code><?php echo htmlspecialchars($item['item_code'] ?? ''); ?></code></td>
                                <td><?php echo htmlspecialchars($item['item_name'] ?? ''); ?></td>
                                <td><?php echo htmlspecialchars($item['uom'] ?? ''); ?></td>
                                <td style="text-align: right;"><?php echo number_format(floatval($item['ordered_qty'] ?? 0), 2); ?></td>
                                <td style="text-align: right;"><?php echo number_format(floatval($item['unit_price'] ?? 0), 2); ?></td>
                                <td style="text-align: right;"><strong><?php echo number_format(floatval($item['total_amount'] ?? 0), 2); ?></strong></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
                

                <!-- Step Timeline -->
                <div class="timeline-section" id="step-timeline">
                    <h4>📅 Step Timeline</h4>
                    <table class="timeline-table">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>Step</th>
                                <th>Department</th>
                                <th>Received On</th>
                                <th>Completed On</th>
                                <th>Days Held</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php
                            $prevDate = null;
                            $totalDays = 0;
                            foreach ($allSteps as $step):
                                $isCompleted = !empty($step['completed']);
                                $isCurrent = isset($step['current']);
                                $rowClass = $isCompleted ? 'completed-row' : ($isCurrent ? 'current-row' : 'pending-row');
                                $stepDate = isset($step['date']) ? $step['date'] : null;
                                $arrivedDate = $prevDate; // when it arrived = previous step's completion

                                // Calculate days held at this step
                                $days = null;
                                try {
                                    if ($isCompleted && $stepDate && $arrivedDate) {
                                        $d1 = new DateTime($arrivedDate);
                                        $d2 = new DateTime($stepDate);
                                        $days = (int)$d1->diff($d2)->days;
                                        $totalDays += $days;
                                    } elseif ($isCurrent && $arrivedDate) {
                                        $d1 = new DateTime($arrivedDate);
                                        $d2 = new DateTime('now');
                                        $days = (int)$d1->diff($d2)->days;
                                    }
                                } catch (\Throwable $e) {
                                    $days = null;
                                }

                                // Days badge color
                                $daysClass = 'fast';
                                if ($days !== null) {
                                    if ($days > 7) $daysClass = 'slow';
                                    elseif ($days > 3) $daysClass = 'normal';
                                }
                            ?>
                            <tr class="<?php echo $rowClass; ?>">
                                <td><?php echo $step['step']; ?></td>
                                <td><?php echo $step['icon']; ?> <?php echo htmlspecialchars($step['name']); ?></td>
                                <td><?php echo htmlspecialchars($step['dept']); ?></td>
                                <td>
                                    <?php if ($step['step'] === 1 && $isCompleted && $stepDate): ?>
                                        <?php echo date('d M Y', strtotime($stepDate)); ?>
                                    <?php elseif ($arrivedDate): ?>
                                        <?php echo date('d M Y', strtotime($arrivedDate)); ?>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($isCompleted && $stepDate): ?>
                                        <?php echo date('d M Y', strtotime($stepDate)); ?>
                                    <?php elseif ($isCurrent): ?>
                                        <span style="color: #856404;">—</span>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($days !== null): ?>
                                        <span class="days-badge <?php echo $daysClass; ?>">
                                            <?php echo $days; ?> day<?php echo $days !== 1 ? 's' : ''; ?>
                                        </span>
                                    <?php elseif ($isCompleted && $step['step'] === 1): ?>
                                        <span class="days-badge fast">Start</span>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($isCompleted): ?>
                                        <span class="timeline-status done">Completed</span>
                                    <?php elseif ($isCurrent): ?>
                                        <span class="timeline-status active">Waiting<?php echo ($days !== null ? " ({$days}d)" : ''); ?></span>
                                    <?php else: ?>
                                        <span class="timeline-status waiting">Pending</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php
                                if ($isCompleted && $stepDate) $prevDate = $stepDate;
                            endforeach;
                            ?>
                        </tbody>
                        <?php if ($totalDays > 0): ?>
                        <tfoot>
                            <tr style="background: #f8f9fa;">
                                <td colspan="5" style="text-align: right; font-weight: 700; color: #2c3e50;">Total Processing Time:</td>
                                <td colspan="2"><span class="days-badge <?php echo $totalDays > 30 ? 'slow' : ($totalDays > 14 ? 'normal' : 'fast'); ?>"><?php echo $totalDays; ?> days</span></td>
                            </tr>
                        </tfoot>
                        <?php endif; ?>
                    </table>
                </div>


                <!-- Quick Actions -->
                <div class="quick-actions">
                    <a href="<?php echo $selectedWorkflow['currentStepPage']; ?>?po_id=<?php echo $selectedPoId; ?>">
                        ▶️ Continue to Step <?php echo $selectedWorkflow['currentStep']; ?>: <?php echo $selectedWorkflow['currentStepName']; ?>
                    </a>
                    <a href="02-purchase-pi-po.php?po_id=<?php echo $selectedPoId; ?>" class="secondary">✏️ Edit PO</a>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

<?php if ($isPdfExport): ?>
<script>
window.addEventListener('load', function () {
    setTimeout(function () {
        window.print();
    }, 300);
});
</script>
<?php endif; ?>

<!-- Reason / Comment Popup -->
<div class="reason-popup-overlay" id="reasonPopupOverlay" onclick="if(event.target===this)closeReason()">
    <div class="reason-popup">
        <button class="rp-close" onclick="closeReason()">×</button>
        <h4>💬 Comment / Note</h4>
        <div class="rp-step" id="reasonStepLabel"></div>
        <div class="rp-body" id="reasonText"></div>
    </div>
</div>
<script>
function showReason(stepName, comment) {
    document.getElementById('reasonStepLabel').textContent = 'From step: ' + stepName;
    document.getElementById('reasonText').textContent = comment;
    document.getElementById('reasonPopupOverlay').classList.add('active');
}
function closeReason() {
    document.getElementById('reasonPopupOverlay').classList.remove('active');
}
document.addEventListener('keydown', function(e) { if (e.key === 'Escape') closeReason(); });
</script>
<?php include 'includes/footer.php'; ?>
