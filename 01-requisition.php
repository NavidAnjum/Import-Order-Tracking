<?php
require_once 'auth/session.php';
requirePageAccess(__FILE__);

$user = getCurrentUser();
$conn = getDBConnection();

$message = '';
$messageType = '';

function columnExists($conn, $table, $column) {
    $table = $conn->real_escape_string($table);
    $column = $conn->real_escape_string($column);
    $res = $conn->query("SHOW COLUMNS FROM `$table` LIKE '$column'");
    return $res && $res->num_rows > 0;
}

function ensureDivisionTracking($conn) {
    if (!columnExists($conn, 'users', 'division_name')) {
        $conn->query("ALTER TABLE users ADD COLUMN division_name VARCHAR(50) NULL AFTER department_id");
    }

    if (!columnExists($conn, 'requisitions', 'division_name')) {
        $conn->query("ALTER TABLE requisitions ADD COLUMN division_name VARCHAR(50) NULL AFTER department");
    }

    if (!columnExists($conn, 'requisitions', 'uploaded_by_user_id')) {
        $conn->query("ALTER TABLE requisitions ADD COLUMN uploaded_by_user_id INT NULL AFTER status");
    }

    if (!columnExists($conn, 'requisitions', 'uploaded_by_username')) {
        $conn->query("ALTER TABLE requisitions ADD COLUMN uploaded_by_username VARCHAR(100) NULL AFTER uploaded_by_user_id");
    }

    if (!columnExists($conn, 'requisition_details', 'category')) {
        $conn->query("ALTER TABLE requisition_details ADD COLUMN category VARCHAR(255) NULL AFTER item_name");
    }

    // Current business rule: existing requisitions are NTTML, current admin is NTTML, current Store/Warehouse is ZUAL.
    $conn->query("UPDATE requisitions SET division_name = 'NTTML' WHERE division_name IS NULL OR division_name = ''");
    $conn->query("UPDATE users u LEFT JOIN user_roles ur ON ur.user_id = u.id LEFT JOIN roles r ON r.id = ur.role_id SET u.division_name = 'NTTML' WHERE (u.id = 1 OR ur.role_id = 1 OR LOWER(r.name) LIKE '%admin%') AND (u.division_name IS NULL OR u.division_name = '')");
    $conn->query("UPDATE users SET division_name = 'ZUAL' WHERE LOWER(username) LIKE '%store%' AND (division_name IS NULL OR division_name = '')");
    $conn->query("UPDATE users u LEFT JOIN user_roles ur ON ur.user_id = u.id LEFT JOIN roles r ON r.id = ur.role_id SET u.division_name = 'ZUAL' WHERE (LOWER(u.username) LIKE '%store%' OR LOWER(r.name) LIKE '%store%' OR (r.id IS NULL AND ur.role_id = 6)) AND (u.division_name IS NULL OR u.division_name = '')");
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

function getAvailableDivisions($conn) {
    $divisions = [];
    $res = $conn->query("SELECT DISTINCT division_name FROM division_info WHERE division_name IS NOT NULL AND division_name != '' ORDER BY division_name ASC");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $divisions[] = $row['division_name'];
        }
    }

    if (empty($divisions)) {
        $divisions = ['NTTML', 'ZUAL'];
    }

    return $divisions;
}

function isValidDivision($division, $availableDivisions) {
    foreach ($availableDivisions as $availableDivision) {
        if (strcasecmp($division, $availableDivision) === 0) {
            return true;
        }
    }

    return false;
}

function formatDate($dateStr) {
    if (empty($dateStr) || $dateStr == '-') return null;
    $date = strtotime($dateStr);
    return $date ? date('Y-m-d', $date) : null;
}

function normalizeImportHeader($header) {
    $header = trim((string) $header);
    $header = preg_replace('/^\xEF\xBB\xBF/', '', $header);
    $header = preg_replace('/\s+/', ' ', $header);
    return strtolower($header);
}

ensureDivisionTracking($conn);
$assignedDivision = getAssignedUserDivision($conn, $user);
$isAdminUser = intval($user['role_id'] ?? 0) === 1;
$requiresUnitSelection = $assignedDivision === '';
$availableDivisions = getAvailableDivisions($conn);
$uploadDivision = $assignedDivision;
$unitVisibilitySql = '';
if (!$isAdminUser) {
    if ($assignedDivision !== '') {
        $visibleDivisionEsc = $conn->real_escape_string($assignedDivision);
        $unitVisibilitySql = " AND COALESCE(NULLIF(TRIM(r.division_name), ''), 'NTTML') = '$visibleDivisionEsc'";
    } else {
        $unitVisibilitySql = " AND 1 = 0";
    }
}

// --- HANDLE CSV UPLOAD ---
if (isset($_POST['upload_csv']) && isset($_FILES['csvFile'])) {
    $file = $_FILES['csvFile'];
    $selectedDivision = trim($_POST['upload_division'] ?? '');
    $uploadDivision = $requiresUnitSelection ? $selectedDivision : $assignedDivision;
    $fileExtension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    $fileHasUnitColumn = in_array($fileExtension, ['tsv', 'txt'], true);
    
    if ($requiresUnitSelection && $uploadDivision === '' && !$fileHasUnitColumn) {
        $message = "Please select a unit before uploading.";
        $messageType = "error";
    } elseif ($requiresUnitSelection && $uploadDivision !== '' && !isValidDivision($uploadDivision, $availableDivisions)) {
        $message = "Please select a valid unit before uploading.";
        $messageType = "error";
    } elseif ($file['error'] === 0) {
        if ($fileExtension === 'csv' || $fileExtension === 'tsv' || $fileExtension === 'txt') {
            $delimiter = ($fileExtension === 'tsv' || $fileExtension === 'txt') ? "\t" : ",";
            $handle = fopen($file['tmp_name'], 'r');
            $headers = fgetcsv($handle, 0, $delimiter);
            $normalizedHeaders = array_map('normalizeImportHeader', $headers ?: []);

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

            // TSV (Oracle ERP) header map — auto-detect by first header
            $firstHeader = $normalizedHeaders[0] ?? '';
            $isOracleTsv = ($firstHeader === 'requesting org' || $firstHeader === 'requesting_org');
            if ($isOracleTsv) {
                $headerMap = [
                    'Requesting Org' => 'department',
                    'Number' => 'req_no',
                    'Line' => 'sl_no',
                    'Item' => 'item_code',
                    'Description' => 'item_name',
                    'Quantity' => 'required_qty',
                    'UOM' => 'pr_uom',
                    'Price' => 'unit_price',
                    'Amount' => 'ordered_amount',
                    'Requester' => 'buyer',
                    'Need-By' => 'rr_apr_dt',
                    'Qty Delivered' => 'delivered_qty',
                    'Location' => 'supplier_site',
                    'Order Number' => 'po_no',
                    'Order Num' => 'po_no',
                    'Purchasing Org' => 'order_buyer',
                    'Contract Num' => 'customer_po_no',
                    'Category' => 'category',
                ];

                $requiredOracleHeaders = [
                    'Requesting Org',
                    'Number',
                    'Line',
                    'Rev',
                    'Item',
                    'Description',
                    'Category',
                    'Quantity',
                    'UOM',
                    'Price',
                    'Amount',
                    'Requester',
                    'Need-By',
                    'Qty Delivered',
                    'Location',
                    'Order Number',
                    'Purchasing Org',
                    'Contract Num',
                ];
                $expectedHeaderWindow = array_map('normalizeImportHeader', $requiredOracleHeaders);
                $actualHeaderWindow = array_slice($normalizedHeaders, 0, count($expectedHeaderWindow));
                if ($actualHeaderWindow !== $expectedHeaderWindow) {
                    fclose($handle);
                    $message = "Invalid Oracle TSV structure. The file must follow the standard header order from Requesting Org through Contract Num.";
                    $messageType = "error";
                }
            }

            $colIndexMap = [];
            if ($messageType !== 'error') {
                $normalizedHeaderMap = [];
                foreach ($headerMap as $header => $dbCol) {
                    $normalizedHeaderMap[normalizeImportHeader($header)] = $dbCol;
                }
                foreach ($headers as $i => $header) {
                    $normalizedHeader = $normalizedHeaders[$i] ?? normalizeImportHeader($header);
                    if (isset($normalizedHeaderMap[$normalizedHeader])) {
                        $colIndexMap[$normalizedHeaderMap[$normalizedHeader]] = $i;
                    }
                }
            }

            if ($messageType !== 'error') {
            $successCount = 0;
            $errorCount = 0;
            $skippedCount = 0;
            $updatedCount = 0;
            $bondWarnings = [];
            $reqCache = []; // Cache req_no + unit -> id

            // Load raw materials for bond checking
            $rawMaterials = [];
            $rmResult = $conn->query("SELECT id, description, remaining_balance, unit_name FROM raw_materials");
            if ($rmResult) {
                while ($rm = $rmResult->fetch_assoc()) {
                    $rawMaterials[] = $rm;
                }
            }

            while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
                if (empty(array_filter($row))) continue;

                // Extract values
                $data = [];
                foreach ($colIndexMap as $dbCol => $idx) {
                    $value = isset($row[$idx]) ? trim(str_replace('||', '', $row[$idx])) : null;
                    if (in_array($dbCol, ['rr_apr_dt','po_date','po_approval_date','mrr_date','invoice_date'])) {
                        $value = formatDate($value);
                    }
                    // Strip commas from numeric fields (e.g. "734,328.00")
                    if (in_array($dbCol, ['required_qty','ordered_qty','unit_price','ordered_amount',
                        'gate_received_qty','return_qty','net_gate_received_qty','accept_not_delivered_qty',
                        'rejected_qty','delivered_qty','available_for_delivery_qty','invoice_qty','invoice_amount'])) {
                        $value = str_replace(',', '', $value ?? '');
                    }
                    $data[$dbCol] = $value;
                }

                if ($isOracleTsv && empty($data['ordered_qty']) && !empty($data['required_qty'])) {
                    $data['ordered_qty'] = $data['required_qty'];
                }
                if ($isOracleTsv && empty($data['po_uom']) && !empty($data['pr_uom'])) {
                    $data['po_uom'] = $data['pr_uom'];
                }
                $rowUnit = ($isOracleTsv && !empty($data['supplier_site'])) ? trim($data['supplier_site']) : $uploadDivision;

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
                $reqCacheKey = $req_no . '|' . $rowUnit;
                if (!isset($reqCache[$reqCacheKey])) {
                    $req_no_escaped = $conn->real_escape_string($req_no);
                    $rowUnitEscaped = $conn->real_escape_string($rowUnit);
                    $checkReq = null;
                    if ($rowUnit !== '') {
                        $checkReq = $conn->query("SELECT id, division_name FROM requisitions WHERE req_no = '$req_no_escaped' AND division_name = '$rowUnitEscaped' LIMIT 1");
                    }
                    if (!$checkReq || $checkReq->num_rows === 0) {
                        $checkReq = $conn->query("SELECT id, division_name FROM requisitions WHERE req_no = '$req_no_escaped' AND (division_name IS NULL OR division_name = '' OR division_name = 'NTTML') LIMIT 1");
                    }
                     
                    if ($checkReq && $checkReq->num_rows > 0) {
                        $existingReq = $checkReq->fetch_assoc();
                        $reqCache[$reqCacheKey] = $existingReq['id'];
                        if ($rowUnit !== '' && $existingReq['division_name'] !== $rowUnit) {
                            $conn->query("UPDATE requisitions SET division_name = '$rowUnitEscaped' WHERE id = " . intval($existingReq['id']));
                        }
                    } else {
                        // Insert new requisition header
                        $department = $conn->real_escape_string($data['department'] ?? '');
                        $rr_apr_dt = !empty($data['rr_apr_dt']) ? "'" . $conn->real_escape_string($data['rr_apr_dt']) . "'" : "NULL";
                        $buyer = $conn->real_escape_string($data['buyer'] ?? '');
                        $customer_po_no = $conn->real_escape_string($data['customer_po_no'] ?? '');
                        $order_buyer = $conn->real_escape_string($data['order_buyer'] ?? '');
                        $comments = $conn->real_escape_string($data['comments'] ?? '');
                        $division_name = $conn->real_escape_string($rowUnit);
                        $uploaded_by_user_id = intval($user['id'] ?? 0);
                        $uploaded_by_username = $conn->real_escape_string($user['username'] ?? '');
                        
                        $insertReq = "INSERT INTO requisitions (req_no, department, division_name, rr_apr_dt, buyer, customer_po_no, order_buyer, comments, status, uploaded_by_user_id, uploaded_by_username) 
                                      VALUES ('$req_no_escaped', '$department', '$division_name', $rr_apr_dt, '$buyer', '$customer_po_no', '$order_buyer', '$comments', 'pending', $uploaded_by_user_id, '$uploaded_by_username')";
                         
                        if ($conn->query($insertReq)) {
                            $reqCache[$reqCacheKey] = $conn->insert_id;
                        } else {
                            $errorCount++;
                            continue;
                        }
                    }
                }
                
                $requisition_id = $reqCache[$reqCacheKey];

                // Step 2: Check for duplicate detail.
                // Oracle TSV keeps separate lines even when item_code + po_no repeat,
                // so it uses sl_no as part of the duplicate key.
                $item_code_escaped = $conn->real_escape_string($item_code);
                $po_no_escaped = $conn->real_escape_string($data['po_no'] ?? '');
                $slNo = intval($data['sl_no'] ?? 0);
                $duplicateWhere = "requisition_id = $requisition_id 
                                             AND item_code = '$item_code_escaped' 
                                             AND po_no = '$po_no_escaped'";
                if ($isOracleTsv) {
                    $duplicateWhere .= " AND sl_no = $slNo";
                }

                $checkDetail = $conn->query("SELECT id, ordered_qty, supplier_site FROM requisition_details 
                                             WHERE $duplicateWhere");
                 
                if ($checkDetail && $checkDetail->num_rows > 0) {
                    $existingDetail = $checkDetail->fetch_assoc();
                    $fallbackOrderedQty = floatval($data['ordered_qty'] ?? 0);
                    if ($rowUnit !== '' && trim($existingDetail['supplier_site'] ?? '') !== $rowUnit) {
                        $detailId = intval($existingDetail['id']);
                        $supplierSite = $conn->real_escape_string($rowUnit);
                        $conn->query("UPDATE requisition_details SET supplier_site = '$supplierSite' WHERE id = $detailId");
                    }
                    if ($fallbackOrderedQty > 0 && floatval($existingDetail['ordered_qty']) == 0.0) {
                        $detailId = intval($existingDetail['id']);
                        $requiredQty = floatval($data['required_qty'] ?? 0);
                        $poUom = $conn->real_escape_string($data['po_uom'] ?? '');
                        $supplierSite = $conn->real_escape_string($rowUnit);
                        $updateDetail = "UPDATE requisition_details 
                                         SET ordered_qty = $fallbackOrderedQty, required_qty = $requiredQty, po_uom = '$poUom', supplier_site = '$supplierSite'
                                         WHERE id = $detailId";
                        if ($conn->query($updateDetail)) {
                            $updatedCount++;
                        }
                    }
                    $skippedCount++;
                    continue;
                }

                // Step 3: Insert detail row
                $detailCols = ['requisition_id', 'sl_no', 'item_code', 'item_name', 'category', 'pr_uom', 'required_qty', 
                               'po_no', 'po_date', 'po_status', 'po_approval_date', 'supplier_name', 'supplier_site',
                               'po_uom', 'ordered_qty', 'unit_price', 'ordered_amount', 'lcm_shipment_number', 
                               'lc_number', 'receipt_number', 'mrr_date', 'challan_number', 'gate_received_qty',
                               'return_qty', 'net_gate_received_qty', 'accept_not_delivered_qty', 'rejected_qty',
                               'delivered_qty', 'available_for_delivery_qty', 'invoice_no', 'invoice_date',
                               'invoice_status', 'payment_method', 'invoice_qty', 'invoice_amount'];
                
                $values = [];
                $values[] = $requisition_id;
                $values[] = intval($data['sl_no'] ?? 0);
                
                foreach (['item_code', 'item_name', 'category', 'pr_uom'] as $col) {
                    $values[] = "'" . $conn->real_escape_string($data[$col] ?? '') . "'";
                }
                $values[] = floatval($data['required_qty'] ?? 0);
                
                foreach (['po_no', 'po_date', 'po_status', 'po_approval_date', 'supplier_name', 'supplier_site', 'po_uom'] as $col) {
                    if (in_array($col, ['po_date', 'po_approval_date'])) {
                        $values[] = !empty($data[$col]) ? "'" . $conn->real_escape_string($data[$col]) . "'" : "NULL";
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
                
                $values[] = !empty($data['mrr_date']) ? "'" . $conn->real_escape_string($data['mrr_date']) . "'" : "NULL";
                $values[] = "'" . $conn->real_escape_string($data['challan_number'] ?? '') . "'";
                
                foreach (['gate_received_qty', 'return_qty', 'net_gate_received_qty', 'accept_not_delivered_qty', 
                          'rejected_qty', 'delivered_qty', 'available_for_delivery_qty'] as $col) {
                    $values[] = floatval($data[$col] ?? 0);
                }
                
                $values[] = "'" . $conn->real_escape_string($data['invoice_no'] ?? '') . "'";
                $values[] = !empty($data['invoice_date']) ? "'" . $conn->real_escape_string($data['invoice_date']) . "'" : "NULL";
                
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
            }

        } else {
            $message = "Please upload a CSV or TSV file.";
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

// Search/selection state
$selectedReqId = intval($_GET['req_id'] ?? 0);
$searchReqNo = trim($_GET['search'] ?? '');
$searchWhereSql = '';
if ($searchReqNo !== '') {
    $searchEsc = $conn->real_escape_string($searchReqNo);
    $searchWhereSql = " AND r.req_no LIKE '%$searchEsc%'";
}

// Fetch requisition summary
$reqSummary = [];
$summaryResult = $conn->query("
    SELECT r.id, r.req_no, r.department, r.division_name, r.rr_apr_dt, r.buyer,
           COUNT(rd.id) as item_count,
           SUM(rd.ordered_amount) as total_amount,
           COUNT(DISTINCT rd.supplier_name) as supplier_count
    FROM requisitions r
    LEFT JOIN requisition_details rd ON rd.requisition_id = r.id
    WHERE 1=1 $unitVisibilitySql $searchWhereSql
    GROUP BY r.id
    ORDER BY r.req_no DESC, r.id DESC
");
if ($summaryResult) {
    while ($row = $summaryResult->fetch_assoc()) { $reqSummary[] = $row; }
}

// If a specific req is selected, fetch its items
$selectedReq = null;
$reqItems = [];

if ($selectedReqId > 0) {
    $reqRes = $conn->query("SELECT r.* FROM requisitions r WHERE r.id = $selectedReqId $unitVisibilitySql");
    if ($reqRes) $selectedReq = $reqRes->fetch_assoc();
    if ($selectedReq) {
        $itemsRes = $conn->query("SELECT * FROM requisition_details WHERE requisition_id = $selectedReqId ORDER BY id ASC");
        if ($itemsRes) { while ($r = $itemsRes->fetch_assoc()) { $reqItems[] = $r; } }
    }
} elseif ($searchReqNo !== '') {
    $searchEsc = $conn->real_escape_string($searchReqNo);
    $reqRes = $conn->query("SELECT r.* FROM requisitions r WHERE r.req_no LIKE '%$searchEsc%' $unitVisibilitySql ORDER BY CASE WHEN r.req_no = '$searchEsc' THEN 0 ELSE 1 END, r.id DESC LIMIT 1");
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
    .unit-select-row { margin-bottom: 12px; max-width: 360px; }
    .unit-select-row label { display: block; font-size: 12px; font-weight: 700; color: #34495e; margin-bottom: 5px; }
    .unit-select-row select { width: 100%; padding: 9px 10px; border: 1px solid #ddd; border-radius: 5px; background: #fff; }
    
    .data-table { width: 100%; overflow-x: auto; margin-top: 20px; }
    .data-table table { width: 100%; min-width: 2000px; border-collapse: collapse; font-size: 12px; }
    .data-table th { background: #f4f4f4; padding: 10px; text-align: left; border: 1px solid #ddd; font-weight: 600; color:black; }
    .data-table td { padding: 8px; border: 1px solid #ddd; }
    .data-table tr:hover { background: #f9f9f9; }
    
    .action-buttons { display: flex; gap: 5px; }
    .btn-edit { background: #ffc107; color: #000; padding: 5px 10px; border: none; border-radius: 4px; cursor: pointer; text-decoration: none; font-size: 12px; }
    .btn-delete { background: #dc3545; color: white; padding: 5px 10px; border: none; border-radius: 4px; cursor: pointer; text-decoration: none; font-size: 12px; }
    .req-workspace { display: grid; grid-template-columns: minmax(280px, 340px) minmax(0, 1fr); gap: 18px; align-items: start; }
    .req-list-title { display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; }
    .req-list-title h3 { margin: 0; font-size: 16px; }
    .req-search { width: 100%; padding: 9px 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 13px; box-sizing: border-box; }
    .req-list { max-height: 560px; overflow-y: auto; padding-right: 4px; }
    .req-card { background: #fff; border: 1px solid #dfe6e9; border-radius: 6px; padding: 12px; margin-bottom: 10px; cursor: pointer; transition: border-color .15s ease, background .15s ease; }
    .req-card.active { border-color: #1abc9c; background: #f0fff8; }
    .req-card h4 { margin: 0 0 6px 0; font-size: 14px; color: #0f2537; }
    .req-card p { margin: 3px 0; font-size: 12px; color: #6c7a89; }
    .req-detail-card { background: #fff; border: 1px solid #1abc9c; border-radius: 6px; padding: 18px; min-width: 0; }
    .req-detail-card h3 { margin: 0 0 14px 0; font-size: 17px; }
    .req-meta { display: grid; grid-template-columns: repeat(auto-fit, minmax(120px, max-content)); gap: 12px 22px; margin-bottom: 18px; align-items: start; }
    .req-meta label { font-size: 10px; color: #7f8c8d; display: block; line-height: 1.2; margin-bottom: 2px; }
    .req-meta strong { display: block; font-size: 13px; line-height: 1.25; color: #111827; }
    .req-items-heading { margin: 0 0 10px 0; font-size: 15px; color: #0f2537; }
    .req-items-table { width: 100%; border-collapse: collapse; font-size: 12px; table-layout: fixed; }
    .req-items-table th { background: #34495e; color: #fff; padding: 9px 10px; font-weight: 700; white-space: nowrap; }
    .req-items-table td { padding: 9px 10px; border-bottom: 1px solid #edf0f2; vertical-align: middle; overflow-wrap: anywhere; }
    .req-items-table th:nth-child(1), .req-items-table td:nth-child(1) { width: 34%; }
    .req-items-table th:nth-child(2), .req-items-table td:nth-child(2) { width: 44%; }
    .req-items-table th:nth-child(3), .req-items-table td:nth-child(3) { width: 12%; text-align: right; }
    .req-items-table th:nth-child(4), .req-items-table td:nth-child(4) { width: 10%; }
    .req-empty { text-align: center; padding: 70px 20px; color: #7f8c8d; background: #fff; border: 1px dashed #ccd6dd; border-radius: 6px; }
    @media (max-width: 1100px) {
        .req-workspace { grid-template-columns: 1fr; }
        .req-list { max-height: 260px; }
    }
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
            <form method="POST" enctype="multipart/form-data" onsubmit="return confirm('Are you sure you want to upload this file?');">
                <?php if ($requiresUnitSelection): ?>
                <div class="unit-select-row">
                    <label>Unit *</label>
                    <select name="upload_division" required>
                        <option value="">Select Unit</option>
                        <?php foreach ($availableDivisions as $division): ?>
                            <option value="<?php echo htmlspecialchars($division); ?>" <?php echo (($_POST['upload_division'] ?? '') === $division) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($division); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div class="file-upload-wrapper">
                    <input type="file" name="csvFile" accept=".csv,.tsv,.txt" required>
                    <button type="submit" name="upload_csv" class="btn">Upload CSV/TSV</button>
                </div>
                <p style="margin-top: 10px; font-size: 12px; color: #666;">
                    <strong>Supported formats:</strong> CSV (comma-separated) or TSV (tab-separated, Oracle ERP export).
                    <a href="templates/req_template.csv" download style="color:#007bff; text-decoration: underline;">
                        Download CSV template
                    </a>
                </p>
                <p style="margin-top: 10px; font-size: 12px; color: #666;">
                    <strong>Note:</strong> Duplicate records are automatically skipped. CSV uses the existing Req/Item/PO rule, while Oracle TSV keeps separate rows by <strong>Line</strong> when the same item appears more than once. Oracle TSV uploads must follow the standard structure from <strong>Requesting Org</strong> through <strong>Contract Num</strong>.
                </p>
                <p style="margin-top: 5px; font-size: 12px; color: #666;">
                    <strong>Unit Tracking:</strong>
                    TSV uploads are tracked from the file's <strong>Location</strong> column. CSV uploads use the selected/login unit.
                </p>
                <p style="margin-top: 5px; font-size: 12px; color: #28a745;">
                    <strong>🏦 Bond Check:</strong> System will check items against bond raw materials and show warning if quantity exceeds balance (records will still be saved).
                </p>
            </form>
        </div>

        <!-- Two Panel: Requisition List + Detail -->
        <div class="req-workspace">
            <!-- Left: Requisition List -->
            <div>
                <div class="req-list-title">
                    <h3>Requisitions (<?php echo count($reqSummary); ?>)</h3>
                </div>
                <form method="GET" style="margin-bottom:10px; display:flex; gap:8px;">
                    <input class="req-search" type="text" name="search" placeholder="Search Req No..." value="<?php echo htmlspecialchars($searchReqNo); ?>" style="flex:1;">
                    <button type="submit" style="padding:9px 16px; background:#1abc9c; color:#fff; border:none; border-radius:5px; cursor:pointer; font-size:13px; white-space:nowrap;">Search</button>
                    <?php if ($searchReqNo !== ''): ?>
                    <a href="01-requisition.php" style="padding:9px 12px; background:#eee; color:#333; border-radius:5px; text-decoration:none; font-size:13px; white-space:nowrap;">Clear</a>
                    <?php endif; ?>
                </form>
                <div class="req-list">
                <?php foreach ($reqSummary as $req): ?>
                <?php
                    $cardUrl = '01-requisition.php?req_id=' . intval($req['id']);
                    if ($searchReqNo !== '') {
                        $cardUrl .= '&search=' . urlencode($searchReqNo);
                    }
                ?>
                <div class="req-card <?php echo ($selectedReqId == $req['id']) ? 'active' : ''; ?>" onclick="location.href='<?php echo htmlspecialchars($cardUrl); ?>'">
                    <h4>Req: <?php echo htmlspecialchars($req['req_no']); ?></h4>
                    <p>
                        <strong>Dept:</strong> <?php echo htmlspecialchars($req['department']); ?>
                        &nbsp;|&nbsp; <strong>Unit:</strong> <?php echo htmlspecialchars($req['division_name'] ?: '-'); ?>
                        &nbsp;|&nbsp; <strong>Items:</strong> <?php echo $req['item_count']; ?>
                    </p>
                    <p>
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
                <div class="req-detail-card">
                    <h3>Req: <?php echo htmlspecialchars($selectedReq['req_no']); ?></h3>
                    <div class="req-meta">
                        <div><label>Department</label><strong><?php echo htmlspecialchars($selectedReq['department']); ?></strong></div>
                        <div><label>Unit</label><strong><?php echo htmlspecialchars($selectedReq['division_name'] ?: '-'); ?></strong></div>
                        <div><label>RR Date</label><strong><?php echo $selectedReq['rr_apr_dt'] ? date('d-m-Y', strtotime($selectedReq['rr_apr_dt'])) : '-'; ?></strong></div>
                        <div><label>Buyer</label><strong><?php echo htmlspecialchars($selectedReq['buyer'] ?? 'N/A'); ?></strong></div>
                        <div><label>Uploaded By</label><strong><?php echo htmlspecialchars($selectedReq['uploaded_by_username'] ?? '-'); ?></strong></div>
                        <div><label>Items</label><strong><?php echo count($reqItems); ?></strong></div>
                    </div>

                    <h4 class="req-items-heading">Items</h4>
                    <div style="overflow-x:auto;">
                    <table class="req-items-table">
                        <thead>
                            <tr>
                                <th>Item Code</th>
                                <th>Item Name</th>
                                <th>Ordered Qty</th>
                                <th>Unit</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($reqItems as $row): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($row['item_code']); ?></td>
                                <td><?php echo htmlspecialchars($row['item_name']); ?></td>
                                <td><?php echo number_format($row['ordered_qty'], 2); ?></td>
                                <td><?php echo htmlspecialchars($row['supplier_site'] ?: ($selectedReq['division_name'] ?? '')); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                </div>
                <?php else: ?>
                <div class="req-empty">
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
