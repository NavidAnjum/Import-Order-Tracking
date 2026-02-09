<?php
require_once 'auth/session.php';
requirePageAccess(__FILE__);

$user = getCurrentUser();
$conn = getDBConnection();

$message = '';
$messageType = '';

function formatDate($dateStr) {
    if (empty($dateStr) || $dateStr == '-') return null;
    $date = strtotime($dateStr);
    return $date ? date('Y-m-d', $date) : null;
}

// --- HANDLE CSV UPLOAD ---
if (isset($_POST['upload_csv']) && isset($_FILES['csvFile'])) {
    $file = $_FILES['csvFile'];
    
    if ($file['error'] === 0) {
        $fileExtension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        
        if ($fileExtension === 'csv') {
            $handle = fopen($file['tmp_name'], 'r');
            $headers = fgetcsv($handle);
            
            // Map CSV headers to DB columns
            $headerMap = [
                'S. No.' => 'sl_no',
                'Req No' => 'req_no',
                'Department' => 'department',
                'RR Apr Dt' => 'rr_apr_dt',
                'Item Code' => 'item_code',
                'Item Name' => 'item_name',
                'PR UOM' => 'pr_uom',
                'Buyer' => 'buyer',
                'Customer PO Num' => 'customer_po_no',
                'Order Buyer' => 'order_buyer',
                'Required Qty' => 'required_qty',
                'PO Num' => 'po_no',
                'PO Date' => 'po_date',
                'Comments' => 'comments',
                'PO Status' => 'po_status',
                'PO Approval Date' => 'po_approval_date',
                'Supplier Name' => 'supplier_name',
                'Supplier Site' => 'supplier_site',
                'PO UOM' => 'po_uom',
                'Ordered Qty' => 'ordered_qty',
                'Unit Price' => 'unit_price',
                'Ordered Amount' => 'ordered_amount',
                'LCM Shipment Number' => 'lcm_shipment_number',
                'LC Number' => 'lc_number',
                'Receipt Number' => 'receipt_number',
                'MRR Date' => 'mrr_date',
                'Challan Number' => 'challan_number',
                'Gate Received Qty' => 'gate_received_qty',
                'Return Qty' => 'return_qty',
                'Net Gate Received Qty' => 'net_gate_received_qty',
                'Accept – Not Delivered Qty' => 'accept_not_delivered_qty',
                'Rejected Qty' => 'rejected_qty',
                'Delivered Qty' => 'delivered_qty',
                'Available For Delivery Qty' => 'available_for_delivery_qty',
                'Invoice No' => 'invoice_no',
                'Invoice Date' => 'invoice_date',
                'Invoice Status' => 'invoice_status',
                'Payment Method' => 'payment_method',
                'Invoice Qty' => 'invoice_qty',
                'Invoice Amt' => 'invoice_amount',
            ];

            $colIndexMap = [];
            foreach ($headers as $i => $header) {
                $header = trim($header);
                if (isset($headerMap[$header])) {
                    $colIndexMap[$headerMap[$header]] = $i;
                }
            }

            $successCount = 0;
            $errorCount = 0;
            $skippedCount = 0;
            $bondWarnings = [];
            $reqCache = []; // Cache req_no -> id

            // Load raw materials for bond checking
            $rawMaterials = [];
            $rmResult = $conn->query("SELECT id, description, remaining_balance, unit_name FROM raw_materials");
            if ($rmResult) {
                while ($rm = $rmResult->fetch_assoc()) {
                    $rawMaterials[] = $rm;
                }
            }

            while (($row = fgetcsv($handle)) !== false) {
                if (empty(array_filter($row))) continue;

                // Extract values
                $data = [];
                foreach ($colIndexMap as $dbCol => $idx) {
                    $value = isset($row[$idx]) ? trim(str_replace('||', '', $row[$idx])) : null;
                    if (in_array($dbCol, ['rr_apr_dt','po_date','po_approval_date','mrr_date','invoice_date'])) {
                        $value = formatDate($value);
                    }
                    $data[$dbCol] = $value;
                }

                $req_no = trim($data['req_no'] ?? '');
                $item_code = trim($data['item_code'] ?? '');
                
                if (empty($req_no)) {
                    $skippedCount++;
                    continue;
                }

                // ========== BOND BALANCE CHECK (Warning only, still save) ==========
                $item_name = trim($data['item_name'] ?? '');
                $required_qty = floatval($data['required_qty'] ?? 0);
                
                if (!empty($item_name) && $required_qty > 0) {
                    $itemNameLower = strtolower($item_name);
                    
                    foreach ($rawMaterials as $rm) {
                        $rmNameLower = strtolower(trim($rm['description']));
                        
                        if (strpos($itemNameLower, $rmNameLower) !== false || 
                            strpos($rmNameLower, $itemNameLower) !== false) {
                            
                            if ($required_qty > $rm['remaining_balance']) {
                                $key = $item_name . '|' . $rm['description'];
                                if (!isset($bondWarnings[$key])) {
                                    $bondWarnings[$key] = [
                                        'item' => $item_name,
                                        'material' => $rm['description'],
                                        'required' => $required_qty,
                                        'available' => $rm['remaining_balance'],
                                        'unit' => $rm['unit_name'],
                                        'shortage' => $required_qty - $rm['remaining_balance']
                                    ];
                                }
                            }
                            break;
                        }
                    }
                }
                // ========== END BOND CHECK ==========

                // Step 1: Get or Create requisition header
                if (!isset($reqCache[$req_no])) {
                    $req_no_escaped = $conn->real_escape_string($req_no);
                    $checkReq = $conn->query("SELECT id FROM requisitions WHERE req_no = '$req_no_escaped'");
                    
                    if ($checkReq && $checkReq->num_rows > 0) {
                        $reqCache[$req_no] = $checkReq->fetch_assoc()['id'];
                    } else {
                        // Insert new requisition header
                        $department = $conn->real_escape_string($data['department'] ?? '');
                        $rr_apr_dt = $data['rr_apr_dt'] ? "'" . $conn->real_escape_string($data['rr_apr_dt']) . "'" : "NULL";
                        $buyer = $conn->real_escape_string($data['buyer'] ?? '');
                        $customer_po_no = $conn->real_escape_string($data['customer_po_no'] ?? '');
                        $order_buyer = $conn->real_escape_string($data['order_buyer'] ?? '');
                        $comments = $conn->real_escape_string($data['comments'] ?? '');
                        
                        $insertReq = "INSERT INTO requisitions (req_no, department, rr_apr_dt, buyer, customer_po_no, order_buyer, comments, status) 
                                      VALUES ('$req_no_escaped', '$department', $rr_apr_dt, '$buyer', '$customer_po_no', '$order_buyer', '$comments', 'pending')";
                        
                        if ($conn->query($insertReq)) {
                            $reqCache[$req_no] = $conn->insert_id;
                        } else {
                            $errorCount++;
                            continue;
                        }
                    }
                }
                
                $requisition_id = $reqCache[$req_no];

                // Step 2: Check for duplicate detail (req_id + item_code + po_no)
                $item_code_escaped = $conn->real_escape_string($item_code);
                $po_no_escaped = $conn->real_escape_string($data['po_no'] ?? '');
                
                $checkDetail = $conn->query("SELECT id FROM requisition_details 
                                             WHERE requisition_id = $requisition_id 
                                             AND item_code = '$item_code_escaped' 
                                             AND po_no = '$po_no_escaped'");
                
                if ($checkDetail && $checkDetail->num_rows > 0) {
                    $skippedCount++;
                    continue;
                }

                // Step 3: Insert detail row
                $detailCols = ['requisition_id', 'sl_no', 'item_code', 'item_name', 'pr_uom', 'required_qty', 
                               'po_no', 'po_date', 'po_status', 'po_approval_date', 'supplier_name', 'supplier_site',
                               'po_uom', 'ordered_qty', 'unit_price', 'ordered_amount', 'lcm_shipment_number', 
                               'lc_number', 'receipt_number', 'mrr_date', 'challan_number', 'gate_received_qty',
                               'return_qty', 'net_gate_received_qty', 'accept_not_delivered_qty', 'rejected_qty',
                               'delivered_qty', 'available_for_delivery_qty', 'invoice_no', 'invoice_date',
                               'invoice_status', 'payment_method', 'invoice_qty', 'invoice_amount'];
                
                $values = [];
                $values[] = $requisition_id;
                $values[] = intval($data['sl_no'] ?? 0);
                
                foreach (['item_code', 'item_name', 'pr_uom'] as $col) {
                    $values[] = "'" . $conn->real_escape_string($data[$col] ?? '') . "'";
                }
                $values[] = floatval($data['required_qty'] ?? 0);
                
                foreach (['po_no', 'po_date', 'po_status', 'po_approval_date', 'supplier_name', 'supplier_site', 'po_uom'] as $col) {
                    if (in_array($col, ['po_date', 'po_approval_date'])) {
                        $values[] = $data[$col] ? "'" . $conn->real_escape_string($data[$col]) . "'" : "NULL";
                    } else {
                        $values[] = "'" . $conn->real_escape_string($data[$col] ?? '') . "'";
                    }
                }
                
                foreach (['ordered_qty', 'unit_price', 'ordered_amount'] as $col) {
                    $values[] = floatval($data[$col] ?? 0);
                }
                
                foreach (['lcm_shipment_number', 'lc_number', 'receipt_number'] as $col) {
                    $values[] = "'" . $conn->real_escape_string($data[$col] ?? '') . "'";
                }
                
                $values[] = $data['mrr_date'] ? "'" . $conn->real_escape_string($data['mrr_date']) . "'" : "NULL";
                $values[] = "'" . $conn->real_escape_string($data['challan_number'] ?? '') . "'";
                
                foreach (['gate_received_qty', 'return_qty', 'net_gate_received_qty', 'accept_not_delivered_qty', 
                          'rejected_qty', 'delivered_qty', 'available_for_delivery_qty'] as $col) {
                    $values[] = floatval($data[$col] ?? 0);
                }
                
                $values[] = "'" . $conn->real_escape_string($data['invoice_no'] ?? '') . "'";
                $values[] = $data['invoice_date'] ? "'" . $conn->real_escape_string($data['invoice_date']) . "'" : "NULL";
                
                foreach (['invoice_status', 'payment_method'] as $col) {
                    $values[] = "'" . $conn->real_escape_string($data[$col] ?? '') . "'";
                }
                
                foreach (['invoice_qty', 'invoice_amount'] as $col) {
                    $values[] = floatval($data[$col] ?? 0);
                }
                
                $sql = "INSERT INTO requisition_details (" . implode(", ", $detailCols) . ") VALUES (" . implode(", ", $values) . ")";
                
                if ($conn->query($sql)) {
                    $successCount++;
                } else {
                    $errorCount++;
                }
            }

            fclose($handle);

            if ($errorCount === 0 && $skippedCount === 0) {
                $message = "✅ Successfully imported $successCount records!";
                $messageType = "success";
            } elseif ($skippedCount > 0 && $errorCount === 0) {
                $message = "✅ Imported $successCount new records. Skipped $skippedCount duplicates.";
                $messageType = "success";
            } else {
                $message = "⚠️ Imported $successCount records, skipped $skippedCount duplicates, $errorCount errors.";
                $messageType = "warning";
            }

            // Store bond warnings (just alert, records are saved)
            if (!empty($bondWarnings)) {
                $_SESSION['bond_warnings'] = array_values($bondWarnings);
            }

        } else {
            $message = "❌ Please upload a CSV file only.";
            $messageType = "error";
        }
    } else {
        $message = "❌ Error uploading file.";
        $messageType = "error";
    }
}

// --- HANDLE DELETE ---
if (isset($_GET['delete'])) {
    $id = intval($_GET['delete']);
    $stmt = $conn->prepare("DELETE FROM requisition_details WHERE id = ?");
    $stmt->bind_param("i", $id);
    
    if ($stmt->execute()) {
        $_SESSION['message'] = "✅ Record deleted successfully!";
        $_SESSION['messageType'] = "success";
    } else {
        $_SESSION['message'] = "❌ Error deleting record.";
        $_SESSION['messageType'] = "error";
    }
    $stmt->close();
    
    header('Location: requisition_master.php');
    exit();
}

// Check for session messages
if (isset($_SESSION['message'])) {
    $message = $_SESSION['message'];
    $messageType = $_SESSION['messageType'];
    unset($_SESSION['message']);
    unset($_SESSION['messageType']);
}

// Get bond warnings from session
$bondWarnings = $_SESSION['bond_warnings'] ?? [];
unset($_SESSION['bond_warnings']);

// Fetch requisition summary
$reqSummary = [];
$summaryResult = $conn->query("
    SELECT r.id, r.req_no, r.department, r.rr_apr_dt, r.buyer,
           COUNT(rd.id) as item_count,
           SUM(rd.ordered_amount) as total_amount,
           COUNT(DISTINCT rd.supplier_name) as supplier_count
    FROM requisitions r
    LEFT JOIN requisition_details rd ON rd.requisition_id = r.id
    GROUP BY r.id
    ORDER BY r.req_no DESC
");
if ($summaryResult) {
    while ($row = $summaryResult->fetch_assoc()) { $reqSummary[] = $row; }
}

// If a specific req is selected, fetch its items
$selectedReqId = intval($_GET['req_id'] ?? 0);
$searchReqNo = trim($_GET['search'] ?? '');
$selectedReq = null;
$reqItems = [];

if ($selectedReqId > 0) {
    $reqRes = $conn->query("SELECT * FROM requisitions WHERE id = $selectedReqId");
    if ($reqRes) $selectedReq = $reqRes->fetch_assoc();
    $itemsRes = $conn->query("SELECT * FROM requisition_details WHERE requisition_id = $selectedReqId ORDER BY id ASC");
    if ($itemsRes) { while ($r = $itemsRes->fetch_assoc()) { $reqItems[] = $r; } }
} elseif ($searchReqNo !== '') {
    $searchEsc = $conn->real_escape_string($searchReqNo);
    $reqRes = $conn->query("SELECT * FROM requisitions WHERE req_no LIKE '%$searchEsc%' LIMIT 1");
    if ($reqRes && $reqRes->num_rows > 0) {
        $selectedReq = $reqRes->fetch_assoc();
        $selectedReqId = $selectedReq['id'];
        $itemsRes = $conn->query("SELECT * FROM requisition_details WHERE requisition_id = $selectedReqId ORDER BY id ASC");
        if ($itemsRes) { while ($r = $itemsRes->fetch_assoc()) { $reqItems[] = $r; } }
    }
}
?>

<!-- Sidebar -->
<?php include 'includes/head.php'; ?>
<?php include 'includes/sidebar.php'; ?>

<!-- Header -->
<?php include 'includes/header.php'; ?>

<style>
    .message { padding: 15px; border-radius: 5px; margin-bottom: 20px; }
    .success { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
    .error { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
    .warning { background: #fff3cd; color: #856404; border: 1px solid #ffeaa7; }
    
    .bond-warning-box {
        background: #fff3cd;
        border: 2px solid #ffc107;
        border-radius: 8px;
        padding: 20px;
        margin-bottom: 20px;
    }
    .bond-warning-box h4 { color: #856404; margin: 0 0 15px 0; font-size: 18px; }
    .bond-warning-box table { width: 100%; border-collapse: collapse; font-size: 13px; }
    .bond-warning-box th { background: #ffc107; color: #000; padding: 10px; text-align: left; }
    .bond-warning-box td { padding: 10px; border-bottom: 1px solid #ffe69c; }
    .bond-warning-box .shortage { color: #dc3545; font-weight: bold; }
    
    .csv-upload-section {
        background: #f8f9fa;
        padding: 20px;
        border-radius: 8px;
        margin-bottom: 30px;
        border: 2px dashed #28a745;
    }
    .file-upload-wrapper { display: flex; gap: 10px; align-items: center; }
    .file-upload-wrapper input[type="file"] { flex: 1; padding: 8px; border: 1px solid #ddd; border-radius: 4px; }
    
    .data-table { width: 100%; overflow-x: auto; margin-top: 20px; }
    .data-table table { width: 100%; min-width: 2000px; border-collapse: collapse; font-size: 12px; }
    .data-table th { background: #f4f4f4; padding: 10px; text-align: left; border: 1px solid #ddd; font-weight: 600; color:black; }
    .data-table td { padding: 8px; border: 1px solid #ddd; }
    .data-table tr:hover { background: #f9f9f9; }
    
    .action-buttons { display: flex; gap: 5px; }
    .btn-edit { background: #ffc107; color: #000; padding: 5px 10px; border: none; border-radius: 4px; cursor: pointer; text-decoration: none; font-size: 12px; }
    .btn-delete { background: #dc3545; color: white; padding: 5px 10px; border: none; border-radius: 4px; cursor: pointer; text-decoration: none; font-size: 12px; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>Requisition Workflow Management</h1>
        
        <?php if ($message): ?>
            <div class="message <?php echo $messageType; ?>"><?php echo $message; ?></div>
        <?php endif; ?>
        
        <?php if (!empty($bondWarnings)): ?>
        <div class="bond-warning-box">
            <h4>⚠️ Bond Balance Warning - Items Exceed Available Quantity (Records Saved)</h4>
            <table>
                <thead>
                    <tr>
                        <th>Item Name</th>
                        <th>Matched Material</th>
                        <th>Required Qty</th>
                        <th>Available</th>
                        <th>Shortage</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($bondWarnings as $warn): ?>
                    <tr>
                        <td><?php echo htmlspecialchars($warn['item']); ?></td>
                        <td><?php echo htmlspecialchars($warn['material']); ?></td>
                        <td><?php echo number_format($warn['required'], 2); ?> <?php echo $warn['unit']; ?></td>
                        <td><?php echo number_format($warn['available'], 2); ?> <?php echo $warn['unit']; ?></td>
                        <td class="shortage">-<?php echo number_format($warn['shortage'], 2); ?> <?php echo $warn['unit']; ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <p style="margin-top: 15px; font-size: 12px;">
                ⚡ <strong>Note:</strong> Records have been saved. Please contact Bond Department for entitlement extension.
            </p>
        </div>
        <?php endif; ?>

        <!-- CSV Upload Section -->
        <div class="csv-upload-section">
            <h3>📤 Bulk Import Requisitions</h3>
            <form method="POST" enctype="multipart/form-data" onsubmit="return confirm('Are you sure you want to upload this CSV file?');">
                <div class="file-upload-wrapper">
                    <input type="file" name="csvFile" accept=".csv" required>
                    <button type="submit" name="upload_csv" class="btn">Upload Full CSV</button>
                </div>
                <p style="margin-top: 10px; font-size: 12px; color: #666;">
                    <strong>CSV Template:</strong>
                    <a href="templates/req_template.csv" download style="color:#007bff; text-decoration: underline;">
                        Download this to add items
                    </a>
                </p>
                <p style="margin-top: 10px; font-size: 12px; color: #666;">
                    <strong>Note:</strong> CSV must contain 40 columns matching the requisition template format. Duplicate records (same Req No + Item Code + PO No) will be automatically skipped.
                </p>
                <p style="margin-top: 5px; font-size: 12px; color: #28a745;">
                    <strong>🏦 Bond Check:</strong> System will check items against bond raw materials and show warning if quantity exceeds balance (records will still be saved).
                </p>
            </form>
        </div>

        <!-- Two Panel: Requisition List + Detail -->
        <div style="display: grid; grid-template-columns: 400px 1fr; gap: 20px;">
            <!-- Left: Requisition List -->
            <div>
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                    <h3 style="margin:0;">Requisitions (<?php echo count($reqSummary); ?>)</h3>
                </div>
                <form method="GET" style="margin-bottom:10px;">
                    <input type="text" name="search" placeholder="Search Req No..." value="<?php echo htmlspecialchars($searchReqNo); ?>" style="width:100%; padding:10px; border:1px solid #ddd; border-radius:5px; font-size:14px;">
                </form>
                <div style="max-height:600px; overflow-y:auto;">
                <?php foreach ($reqSummary as $req): ?>
                <div style="background:white; border:2px solid <?php echo ($selectedReqId == $req['id']) ? '#1abc9c' : '#ddd'; ?>; border-radius:8px; padding:12px; margin-bottom:10px; cursor:pointer; <?php echo ($selectedReqId == $req['id']) ? 'background:#f0fff4;' : ''; ?>" onclick="location.href='01-requisition.php?req_id=<?php echo $req['id']; ?>'">
                    <h4 style="margin:0 0 5px 0;">Req: <?php echo htmlspecialchars($req['req_no']); ?></h4>
                    <p style="margin:3px 0; font-size:12px; color:#7f8c8d;">
                        <strong>Dept:</strong> <?php echo htmlspecialchars($req['department']); ?>
                        &nbsp;|&nbsp; <strong>Items:</strong> <?php echo $req['item_count']; ?>
                    </p>
                    <p style="margin:3px 0; font-size:12px; color:#7f8c8d;">
                        <strong>RR Date:</strong> <?php echo $req['rr_apr_dt'] ? date('d-m-Y', strtotime($req['rr_apr_dt'])) : '-'; ?>
                        &nbsp;|&nbsp; <strong>Total:</strong> ৳<?php echo number_format($req['total_amount'] ?? 0, 2); ?>
                    </p>
                </div>
                <?php endforeach; ?>
                <?php if (empty($reqSummary)): ?><p style="color:#7f8c8d;">No requisitions found.</p><?php endif; ?>
                </div>
            </div>

            <!-- Right: Selected Requisition Items -->
            <div>
                <?php if ($selectedReq): ?>
                <div style="background:white; border:2px solid #1abc9c; border-radius:8px; padding:20px;">
                    <h3 style="margin:0 0 10px 0;">Req: <?php echo htmlspecialchars($selectedReq['req_no']); ?></h3>
                    <div style="display:flex; gap:20px; flex-wrap:wrap; margin-bottom:15px;">
                        <div><label style="font-size:11px; color:#7f8c8d; display:block;">Department</label><strong><?php echo htmlspecialchars($selectedReq['department']); ?></strong></div>
                        <div><label style="font-size:11px; color:#7f8c8d; display:block;">RR Date</label><strong><?php echo $selectedReq['rr_apr_dt'] ? date('d-m-Y', strtotime($selectedReq['rr_apr_dt'])) : '-'; ?></strong></div>
                        <div><label style="font-size:11px; color:#7f8c8d; display:block;">Buyer</label><strong><?php echo htmlspecialchars($selectedReq['buyer'] ?? 'N/A'); ?></strong></div>
                        <div><label style="font-size:11px; color:#7f8c8d; display:block;">Items</label><strong><?php echo count($reqItems); ?></strong></div>
                    </div>

                    <h4>Items</h4>
                    <div style="overflow-x:auto;">
                    <table style="width:100%; border-collapse:collapse; font-size:12px;">
                        <thead>
                            <tr style="background:#34495e; color:white;">
                                <th style="padding:8px;">Action</th>
                                <th style="padding:8px;">Item Code</th>
                                <th style="padding:8px;">Item Name</th>
                                <th style="padding:8px;">PO No</th>
                                <th style="padding:8px;">PO Date</th>
                                <th style="padding:8px;">Supplier</th>
                                <th style="padding:8px; text-align:right;">Ordered Qty</th>
                                <th style="padding:8px; text-align:right;">Unit Price</th>
                                <th style="padding:8px; text-align:right;">Amount</th>
                                <th style="padding:8px;">LC Number</th>
                                <th style="padding:8px;">MRR Date</th>
                                <th style="padding:8px; text-align:right;">Gate Rec.</th>
                                <th style="padding:8px; text-align:right;">Delivered</th>
                                <th style="padding:8px;">Invoice No</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php
                        $totalAmt = 0;
                        foreach ($reqItems as $row):
                            $totalAmt += floatval($row['ordered_amount']);
                        ?>
                            <tr style="border-bottom:1px solid #eee;">
                                <td style="padding:6px;" class="action-buttons">
                                    <a href="edit_01-requisition.php?id=<?php echo $row['id']; ?>" class="btn-edit">Edit</a>
                                    <a href="?delete=<?php echo $row['id']; ?>&req_id=<?php echo $selectedReqId; ?>" class="btn-delete" onclick="return confirm('Delete this item?');">Del</a>
                                </td>
                                <td style="padding:6px; font-size:10px;"><?php echo htmlspecialchars($row['item_code']); ?></td>
                                <td style="padding:6px; max-width:180px;"><?php echo htmlspecialchars($row['item_name']); ?></td>
                                <td style="padding:6px;"><?php echo htmlspecialchars($row['po_no']); ?></td>
                                <td style="padding:6px;"><?php echo $row['po_date'] ? date('d-m-Y', strtotime($row['po_date'])) : '-'; ?></td>
                                <td style="padding:6px;"><?php echo htmlspecialchars($row['supplier_name']); ?></td>
                                <td style="padding:6px; text-align:right;"><?php echo number_format($row['ordered_qty'], 2); ?></td>
                                <td style="padding:6px; text-align:right;"><?php echo number_format($row['unit_price'], 2); ?></td>
                                <td style="padding:6px; text-align:right;"><?php echo number_format($row['ordered_amount'], 2); ?></td>
                                <td style="padding:6px;"><?php echo htmlspecialchars($row['lc_number']); ?></td>
                                <td style="padding:6px;"><?php echo $row['mrr_date'] ? date('d-m-Y', strtotime($row['mrr_date'])) : '-'; ?></td>
                                <td style="padding:6px; text-align:right;"><?php echo number_format($row['gate_received_qty'], 2); ?></td>
                                <td style="padding:6px; text-align:right;"><?php echo number_format($row['delivered_qty'], 2); ?></td>
                                <td style="padding:6px;"><?php echo htmlspecialchars($row['invoice_no']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                        <tfoot>
                            <tr style="background:#2c3e50; color:white; font-weight:600;">
                                <td colspan="8" style="padding:8px; text-align:right;">Total:</td>
                                <td style="padding:8px; text-align:right;">৳<?php echo number_format($totalAmt, 2); ?></td>
                                <td colspan="5"></td>
                            </tr>
                        </tfoot>
                    </table>
                    </div>
                </div>
                <?php else: ?>
                <div style="text-align:center; padding:80px 20px; color:#7f8c8d;">
                    <h3>Select a requisition to view items</h3>
                    <p>Click on a requisition from the list or search by Req No.</p>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>

<!-- Footer -->
<?php include 'includes/footer.php'; ?>
<?php $conn->close(); ?>