<?php
/**
 * Step 2: Purchase Department - PI/PO Processing
 * Select items from MULTIPLE requisitions, create PO
 */
require_once 'auth/session.php';
requirePageAccess(__FILE__);

$conn = getDBConnection();
$user = getCurrentUser();
$message = '';
$messageType = '';

// Helper: table/column checks (schema varies by install)
function tableExists($conn, $table) {
    $safe = $conn->real_escape_string($table);
    $res = $conn->query("SHOW TABLES LIKE '$safe'");
    return $res && $res->num_rows > 0;
}
function columnExists($conn, $table, $column) {
    $safeTable = $conn->real_escape_string($table);
    $safeCol = $conn->real_escape_string($column);
    $res = $conn->query("SHOW COLUMNS FROM `$safeTable` LIKE '$safeCol'");
    return $res && $res->num_rows > 0;
}
function bindParams($stmt, $types, $params) {
    $refs = [];
    $refs[] = $types;
    foreach ($params as $k => $v) {
        $refs[] = &$params[$k];
    }
    call_user_func_array([$stmt, 'bind_param'], $refs);
}

// Check if po_items has requisition_id column (schema may vary)
$hasPoItemsReqId = false;
$colCheck = $conn->query("SHOW COLUMNS FROM po_items LIKE 'requisition_id'");
if ($colCheck && $colCheck->num_rows > 0) {
    $hasPoItemsReqId = true;
}

// Optional PO header fields (may not exist yet)
$hasPoUnitId = columnExists($conn, 'purchase_orders', 'unit_id');
$hasPoLienBankId = columnExists($conn, 'purchase_orders', 'lien_bank_id');
$hasPoLcAmount = columnExists($conn, 'purchase_orders', 'po_lc_amount');

// Get user ID safely
$userId = isset($user['id']) ? intval($user['id']) : (isset($user['user_id']) ? intval($user['user_id']) : 1);

// Handle form submission - Create/Update PO
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_po'])) {
    $po_id = intval($_POST['po_id'] ?? 0);
    $po_no = trim($_POST['po_no'] ?? '');
    $po_date = !empty($_POST['po_date']) ? $_POST['po_date'] : null;
    $po_approval_date = !empty($_POST['po_approval_date']) ? $_POST['po_approval_date'] : null;
    $pi_number = trim($_POST['pi_number'] ?? '');
    $pi_date = !empty($_POST['pi_date']) ? $_POST['pi_date'] : null;
    $date_sent_to_bond = !empty($_POST['date_sent_to_bond']) ? $_POST['date_sent_to_bond'] : null;
    $supplier_name = trim($_POST['supplier_name'] ?? '');
    $unit_id = intval($_POST['unit_id'] ?? 0);
    $lien_bank_id = intval($_POST['lien_bank_id'] ?? 0);
    $po_lc_amount = trim($_POST['po_lc_amount'] ?? '');
    $po_lc_amount = $po_lc_amount === '' ? null : floatval($po_lc_amount);
    $po_comment = trim($_POST['po_comment'] ?? '');

    $selected_items = $_POST['items'] ?? [];
    
    // Block editing if PO has progressed beyond step 2
    if ($po_id > 0) {
        $lockCheck = $conn->query("SELECT status FROM purchase_orders WHERE id = $po_id");
        if ($lockCheck && $lockRow = $lockCheck->fetch_assoc()) {
            if ($lockRow['status'] !== 'in_progress') {
                $message = 'This PO has already been processed and cannot be edited.';
                $messageType = 'error';
                goto skip_save;
            }
        }
    }

    if (empty($po_no)) {
        $message = 'PO Number is required.';
        $messageType = 'error';
    } else {
        // Check if any items selected
        $hasItems = false;
        $requisitionIds = [];
        foreach ($selected_items as $item_key => $item_data) {
            if (!empty($item_data['selected'])) {
                $hasItems = true;
                // Extract requisition ID from item key (format: reqId_detailId)
                $parts = explode('_', $item_key);
                if (count($parts) == 2) {
                    $requisitionIds[$parts[0]] = true;
                }
            }
        }
        
        if (!$hasItems) {
            $message = 'Please select at least one item.';
            $messageType = 'error';
        } else {
            // Use first requisition as primary (for backward compatibility)
            $primary_requisition_id = array_key_first($requisitionIds);
            
            if ($po_id > 0) {
                // Update existing PO
                $sql = "UPDATE purchase_orders SET
                    po_no = ?, po_date = ?, po_approval_date = ?, pi_number = ?, pi_date = ?,
                    date_sent_to_bond = ?, supplier_name = ?, po_comment = ?";
                $types = "ssssssss";
                $params = [$po_no, $po_date, $po_approval_date, $pi_number, $pi_date, $date_sent_to_bond, $supplier_name, $po_comment];
                
                if ($hasPoUnitId) {
                    $sql .= ", unit_id = ?";
                    $types .= "i";
                    $params[] = $unit_id > 0 ? $unit_id : null;
                }
                if ($hasPoLienBankId) {
                    $sql .= ", lien_bank_id = ?";
                    $types .= "i";
                    $params[] = $lien_bank_id > 0 ? $lien_bank_id : null;
                }
                if ($hasPoLcAmount) {
                    $sql .= ", po_lc_amount = ?";
                    $types .= "d";
                    $params[] = $po_lc_amount;
                }
                
                $sql .= ", status = 'in_progress', updated_at = NOW() WHERE id = ?";
                $types .= "i";
                $params[] = $po_id;
                
                $stmt = $conn->prepare($sql);
                if ($stmt === false) {
                    $message = 'Database error (UPDATE prepare): ' . $conn->error;
                    $messageType = 'error';
                } else {
                    $conn->begin_transaction();
                    bindParams($stmt, $types, $params);
                    
                    if ($stmt->execute()) {
                        // Delete old items and re-insert (transaction for consistency)
                        $conn->query("DELETE FROM po_items WHERE po_id = $po_id");
                        $itemsInserted = 0;
                        
                        foreach ($selected_items as $item_key => $item_data) {
                            if (!empty($item_data['selected'])) {
                                $parts = explode('_', $item_key);
                                if (count($parts) < 2) continue;
                                
                                $req_id = intval($parts[0]);
                                $detail_id = intval($parts[1]);
                                $ordered_qty = floatval($item_data['ordered_qty'] ?? 0);
                                $unit_price = floatval($item_data['unit_price'] ?? 0);
                                $total_amount = $ordered_qty * $unit_price;
                                
                                $itemResult = $conn->query("SELECT item_code, item_name, pr_uom, required_qty FROM requisition_details WHERE id = $detail_id");
                                if ($itemResult && $item = $itemResult->fetch_assoc()) {
                                    $item_code = $conn->real_escape_string($item['item_code']);
                                    $item_name = $conn->real_escape_string($item['item_name']);
                                    $uom = $conn->real_escape_string($item['pr_uom']);
                                    $required_qty = floatval($item['required_qty']);
                                    
                                    if ($hasPoItemsReqId) {
                                        $insertOk = $conn->query("INSERT INTO po_items (po_id, requisition_id, requisition_detail_id, item_code, item_name, uom, required_qty, ordered_qty, unit_price, total_amount) 
                                                      VALUES ($po_id, $req_id, $detail_id, '$item_code', '$item_name', '$uom', $required_qty, $ordered_qty, $unit_price, $total_amount)");
                                    } else {
                                        $insertOk = $conn->query("INSERT INTO po_items (po_id, requisition_detail_id, item_code, item_name, uom, required_qty, ordered_qty, unit_price, total_amount) 
                                                      VALUES ($po_id, $detail_id, '$item_code', '$item_name', '$uom', $required_qty, $ordered_qty, $unit_price, $total_amount)");
                                    }
                                    if ($insertOk) {
                                        $itemsInserted++;
                                    }
                                }
                            }
                        }
                        
                        if ($itemsInserted > 0) {
                            $conn->commit();
                            $message = 'PO updated successfully!';
                            $messageType = 'success';
                            logActivity('po_updated', "PO ID: $po_id, PO No: $po_no, Items: $itemsInserted, Requisitions: " . implode(',', array_keys($requisitionIds)), $userId);
                        } else {
                            $conn->rollback();
                            $message = 'PO updated but no items were added.';
                            $messageType = 'error';
                        }
                    } else {
                        $conn->rollback();
                        $message = 'Database error (UPDATE execute): ' . $stmt->error;
                        $messageType = 'error';
                    }
                    $stmt->close();
                }
            } else {
                // Insert new PO
                $sql = "INSERT INTO purchase_orders
                    (requisition_id, po_no, po_date, po_approval_date, pi_number, pi_date, date_sent_to_bond, supplier_name, po_comment";
                $types = "issssssss";
                $params = [$primary_requisition_id, $po_no, $po_date, $po_approval_date, $pi_number, $pi_date, $date_sent_to_bond, $supplier_name, $po_comment];
                
                if ($hasPoUnitId) {
                    $sql .= ", unit_id";
                    $types .= "i";
                    $params[] = $unit_id > 0 ? $unit_id : null;
                }
                if ($hasPoLienBankId) {
                    $sql .= ", lien_bank_id";
                    $types .= "i";
                    $params[] = $lien_bank_id > 0 ? $lien_bank_id : null;
                }
                if ($hasPoLcAmount) {
                    $sql .= ", po_lc_amount";
                    $types .= "d";
                    $params[] = $po_lc_amount;
                }
                
                $sql .= ", status, created_by) VALUES (" . rtrim(str_repeat("?,", count($params)), ",") . ", 'in_progress', ?)";
                $types .= "i";
                $params[] = $userId;
                
                $stmt = $conn->prepare($sql);
                if ($stmt === false) {
                    $message = 'Database error (INSERT prepare): ' . $conn->error;
                    $messageType = 'error';
                } else {
                    $conn->begin_transaction();
                    bindParams($stmt, $types, $params);
                    
                    if ($stmt->execute()) {
                        $new_po_id = $conn->insert_id;
                        
                        // Insert PO items from multiple requisitions
                        $itemsInserted = 0;
                        $errors = [];
                        
                        foreach ($selected_items as $item_key => $item_data) {
                            if (!empty($item_data['selected'])) {
                                $parts = explode('_', $item_key);
                                if (count($parts) < 2) continue;
                                
                                $req_id = intval($parts[0]);
                                $detail_id = intval($parts[1]);
                                $ordered_qty = floatval($item_data['ordered_qty'] ?? 0);
                                $unit_price = floatval($item_data['unit_price'] ?? 0);
                                $total_amount = $ordered_qty * $unit_price;
                                
                                $itemResult = $conn->query("SELECT item_code, item_name, pr_uom, required_qty FROM requisition_details WHERE id = $detail_id");
                                if ($itemResult && $item = $itemResult->fetch_assoc()) {
                                    $item_code = $conn->real_escape_string($item['item_code']);
                                    $item_name = $conn->real_escape_string($item['item_name']);
                                    $uom = $conn->real_escape_string($item['pr_uom']);
                                    $required_qty = floatval($item['required_qty']);
                                    
                                    if ($hasPoItemsReqId) {
                                        $insertItem = $conn->query("INSERT INTO po_items (po_id, requisition_id, requisition_detail_id, item_code, item_name, uom, required_qty, ordered_qty, unit_price, total_amount) 
                                                      VALUES ($new_po_id, $req_id, $detail_id, '$item_code', '$item_name', '$uom', $required_qty, $ordered_qty, $unit_price, $total_amount)");
                                    } else {
                                        $insertItem = $conn->query("INSERT INTO po_items (po_id, requisition_detail_id, item_code, item_name, uom, required_qty, ordered_qty, unit_price, total_amount) 
                                                      VALUES ($new_po_id, $detail_id, '$item_code', '$item_name', '$uom', $required_qty, $ordered_qty, $unit_price, $total_amount)");
                                    }
                                    
                                    if ($insertItem) {
                                        $itemsInserted++;
                                    } else {
                                        $errors[] = "Failed to insert item $detail_id: " . $conn->error;
                                    }
                                }
                            }
                        }
                        
                        if ($itemsInserted > 0) {
                            $conn->commit();
                            $_SESSION['message'] = "PO created successfully! ($itemsInserted items added from " . count($requisitionIds) . " requisition(s))";
                            $_SESSION['messageType'] = 'success';
                            logActivity('po_created', "PO ID: $new_po_id, PO No: $po_no, Items: $itemsInserted, Requisitions: " . implode(',', array_keys($requisitionIds)), $userId);
                        } else {
                            $conn->rollback();
                            $_SESSION['message'] = "PO created but no items were added. Errors: " . implode('; ', $errors);
                            $_SESSION['messageType'] = 'error';
                        }
                        
                        header("Location: 02-purchase-pi-po.php?po_id=$new_po_id");
                        exit();
                    } else {
                        $conn->rollback();
                        $message = 'Database error (INSERT execute): ' . $stmt->error;
                        $messageType = 'error';
                    }
                    $stmt->close();
                }
            }
        }
    }
}
skip_save:

// Check for session messages
if (isset($_SESSION['message'])) {
    $message = $_SESSION['message'];
    $messageType = $_SESSION['messageType'];
    unset($_SESSION['message']);
    unset($_SESSION['messageType']);
}

// Fetch requisitions for dropdown
$requisitions = [];
$reqResult = $conn->query("
    SELECT r.*, COUNT(rd.id) as item_count, SUM(rd.required_qty) as total_qty
    FROM requisitions r
    LEFT JOIN requisition_details rd ON r.id = rd.requisition_id
    GROUP BY r.id
    ORDER BY r.id DESC
");
if ($reqResult) {
    while ($row = $reqResult->fetch_assoc()) {
        $requisitions[] = $row;
    }
}

// Get selected requisition (can be multiple via comma-separated)
$selectedReqIds = [];
if (!empty($_GET['req_ids'])) {
    $selectedReqIds = array_map('intval', explode(',', $_GET['req_ids']));
} elseif (!empty($_GET['req_id'])) {
    $selectedReqIds = [intval($_GET['req_id'])];
}
$selectedPoId = intval($_GET['po_id'] ?? 0);

// Load selected PO and get its requisitions
$selectedPO = null;
$poItems = [];
$isLocked = false;
if ($selectedPoId > 0) {
    $poResult = $conn->query("SELECT * FROM purchase_orders WHERE id = $selectedPoId");
    if ($poResult && $poResult->num_rows > 0) {
        $selectedPO = $poResult->fetch_assoc();
        $isLocked = ($selectedPO['status'] !== 'in_progress');
        // Add primary requisition from PO
        if (!empty($selectedPO['requisition_id']) && !in_array($selectedPO['requisition_id'], $selectedReqIds)) {
            $selectedReqIds[] = intval($selectedPO['requisition_id']);
        }
    }
    
    // Get PO items - map by requisition_detail_id
    $poItemsResult = $conn->query("SELECT pi.*, rd.requisition_id as req_id FROM po_items pi 
                                   LEFT JOIN requisition_details rd ON pi.requisition_detail_id = rd.id 
                                   WHERE pi.po_id = $selectedPoId");
    if ($poItemsResult) {
        while ($item = $poItemsResult->fetch_assoc()) {
            $reqId = $item['req_id'] ?? $selectedPO['requisition_id'];
            $key = $reqId . '_' . $item['requisition_detail_id'];
            $poItems[$key] = $item;
            // Add this requisition to selected list if not already
            if ($reqId && !in_array($reqId, $selectedReqIds)) {
                $selectedReqIds[] = intval($reqId);
            }
        }
    }
}

// Fetch items from all selected requisitions
$allReqItems = [];
$reqDetailsMap = [];
foreach ($selectedReqIds as $reqId) {
    $reqResult = $conn->query("SELECT * FROM requisitions WHERE id = $reqId");
    if ($reqResult) {
        $reqDetailsMap[$reqId] = $reqResult->fetch_assoc();
    }
    
    $itemsResult = $conn->query("SELECT * FROM requisition_details WHERE requisition_id = $reqId ORDER BY sl_no");
    if ($itemsResult) {
        while ($item = $itemsResult->fetch_assoc()) {
            $item['_requisition_id'] = $reqId;
            $item['_req_no'] = $reqDetailsMap[$reqId]['req_no'] ?? 'N/A';
            $allReqItems[] = $item;
        }
    }
}

// Get existing POs (for display - show all recent POs)
$existingPOs = [];
$poListSql = "
    SELECT po.*, COUNT(pi.id) as item_count, SUM(pi.total_amount) as total_amount" . ($hasPoItemsReqId ? ", GROUP_CONCAT(DISTINCT pi.requisition_id) as req_ids" : "") . "
    FROM purchase_orders po
    LEFT JOIN po_items pi ON po.id = pi.po_id
    GROUP BY po.id
    ORDER BY po.id DESC
    LIMIT 20
";
$poResult = $conn->query($poListSql);
if ($poResult) {
    while ($row = $poResult->fetch_assoc()) {
        $existingPOs[] = $row;
    }
}

// Units and Lien Banks (optional master tables)
$units = [];
$lienBanks = [];
$unitBankMap = [];
$hasUnits = tableExists($conn, 'units');
$hasLienBanks = tableExists($conn, 'lien_banks');
$hasUnitLienBanks = tableExists($conn, 'unit_lien_banks');

if ($hasUnits) {
    $uRes = $conn->query("SELECT id, name FROM units ORDER BY name ASC");
    if ($uRes) {
        while ($row = $uRes->fetch_assoc()) {
            $units[] = $row;
        }
    }
}
if ($hasLienBanks) {
    $bRes = $conn->query("SELECT id, name FROM lien_banks ORDER BY name ASC");
    if ($bRes) {
        while ($row = $bRes->fetch_assoc()) {
            $lienBanks[] = $row;
        }
    }
}
if ($hasUnitLienBanks && $hasLienBanks) {
    $ubRes = $conn->query("SELECT ub.unit_id, b.id as bank_id, b.name as bank_name 
                           FROM unit_lien_banks ub 
                           JOIN lien_banks b ON b.id = ub.lien_bank_id
                           ORDER BY b.name ASC");
    if ($ubRes) {
        while ($row = $ubRes->fetch_assoc()) {
            $unit_id = intval($row['unit_id']);
            if (!isset($unitBankMap[$unit_id])) {
                $unitBankMap[$unit_id] = [];
            }
            $unitBankMap[$unit_id][] = [
                'id' => intval($row['bank_id']),
                'name' => $row['bank_name']
            ];
        }
    }
}

$conn->close();
?>

<?php if (!empty($_GET['debug'])): ?>
<!-- DEBUG: DB=<?php echo htmlspecialchars(DB_NAME); ?> | requisitions=<?php echo count($requisitions); ?> | selectedReqIds=<?php echo count($selectedReqIds); ?> -->
<?php endif; ?>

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
    .form-group input, .form-group select { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
    .form-group input:focus, .form-group select:focus { border-color: #3498db; outline: none; }
    
    .btn { background: #3498db; color: white; padding: 12px 30px; border: none; border-radius: 5px; cursor: pointer; font-size: 16px; }
    .btn:hover { background: #2980b9; }
    .btn-success { background: #27ae60; }
    .btn-success:hover { background: #219a52; }
    .btn-secondary { background: #95a5a6; }
    
    .req-info { background: #e8f4fd; padding: 15px; border-radius: 5px; margin-bottom: 15px; border-left: 4px solid #3498db; }
    .req-info p { margin: 5px 0; }
    
    /* Multi-Requisition Selector Styles */
    .req-selector-container {
        background: #fff;
        border: 2px solid #ddd;
        border-radius: 8px;
        padding: 15px;
        margin-bottom: 10px;
        position: relative;
        transition: all 0.3s ease;
    }
    .req-selector-container.has-items {
        border-color: #27ae60;
        background: #f0fff4;
    }
    .req-selector-container .req-badge {
        position: absolute;
        top: -10px;
        left: 15px;
        background: #3498db;
        color: white;
        padding: 2px 12px;
        border-radius: 10px;
        font-size: 12px;
        font-weight: 600;
    }
    .req-selector-container.has-items .req-badge {
        background: #27ae60;
    }
    .btn-remove-req {
        position: absolute;
        top: 10px;
        right: 10px;
        background: #e74c3c;
        color: white;
        border: none;
        border-radius: 50%;
        width: 28px;
        height: 28px;
        font-size: 14px;
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: center;
    }
    .btn-remove-req:hover {
        background: #c0392b;
    }
    .btn-add-requisition {
        background: #27ae60;
        color: white;
        border: none;
        padding: 12px 25px;
        border-radius: 5px;
        cursor: pointer;
        font-size: 14px;
        font-weight: 600;
        margin-top: 10px;
    }
    .btn-add-requisition:hover {
        background: #219a52;
    }
    
    .po-list { margin-top: 15px; }
    .po-list h4 { margin-bottom: 10px; color: #2c3e50; }
    .po-item { 
        display: flex; justify-content: space-between; align-items: center;
        padding: 12px 15px; background: #fff; border: 2px solid #ddd; 
        border-radius: 5px; margin-bottom: 8px; cursor: pointer; transition: all 0.2s;
    }
    .po-item:hover { border-color: #3498db; background: #f8f9fa; }
    .po-item.active { border-color: #3498db; background: #e8f4fd; }
    .po-item-info strong { color: #2c3e50; }
    .po-item-info small { color: #7f8c8d; display: block; margin-top: 3px; }
    .po-item-status { padding: 4px 12px; border-radius: 20px; font-size: 11px; font-weight: 600; }
    .status-in_progress { background: #fff3cd; color: #856404; }
    .status-pending { background: #e2e3e5; color: #383d41; }
    .status-completed { background: #d4edda; color: #155724; }
    
    .add-po-btn { display: inline-block; margin-top: 10px; padding: 10px 20px; background: #27ae60; color: white; border: none; border-radius: 5px; cursor: pointer; font-size: 14px; }
    .add-po-btn:hover { background: #219a52; }
    
    /* Items Table */
    .items-section { background: #fff; padding: 20px; border-radius: 8px; border: 2px solid #3498db; margin-bottom: 20px; }
    .items-section h3 { margin-top: 0; color: #2c3e50; }
    .items-table { width: 100%; border-collapse: collapse; font-size: 13px; }
    .items-table th { background: #2c3e50; color: white; padding: 12px; text-align: left; }
    .items-table td { padding: 10px; border: 1px solid #ddd; vertical-align: middle; }
    .items-table tr:nth-child(even) { background: #f9f9f9; }
    .items-table input[type="checkbox"] { width: 20px; height: 20px; cursor: pointer; }
    .items-table input[type="number"], .items-table input[type="text"] { width: 100%; padding: 8px; border: 1px solid #ddd; border-radius: 4px; }
    .items-table .qty-input { width: 100px; text-align: right; }
    .items-table .price-input { width: 120px; text-align: right; }
    .row-selected { background: #d4edda !important; }
    .row-disabled td { opacity: 0.5; }
    
    /* Requisition label in items table */
    .req-tag {
        display: inline-block;
        background: #6c757d;
        color: white;
        padding: 2px 8px;
        border-radius: 4px;
        font-size: 10px;
        margin-left: 8px;
        font-weight: 600;
    }
    
    .total-row { background: #2c3e50 !important; color: white; font-weight: bold; }
    .total-row td { border-color: #2c3e50; }

    .locked-banner { background: #f8d7da; border: 2px solid #dc3545; border-radius: 8px; padding: 15px; margin-bottom: 20px; text-align: center; }
    .locked-banner h4 { margin: 0 0 5px 0; color: #721c24; }
    .locked-banner p { margin: 0; color: #721c24; font-size: 13px; }
    .po-item-locked { opacity: 0.7; }
    .po-item-locked .po-item-status { background: #e2e3e5 !important; color: #383d41 !important; }
    
    .summary-info {
        background: #fff3cd;
        border: 1px solid #ffc107;
        border-radius: 5px;
        padding: 10px 15px;
        margin-bottom: 15px;
        font-size: 14px;
    }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>📦 Purchase Department - PI/PO</h1>
        <p style="color: #7f8c8d; margin-bottom: 20px;">Select items from <strong>multiple requisitions</strong> and create Purchase Order</p>
        
        <?php if ($message): ?>
            <div class="alert <?php echo $messageType; ?>"><?php echo htmlspecialchars($message); ?></div>
        <?php endif; ?>

        <!-- Requisition Selection - Multiple -->
        <div class="form-section">
            <h3>1️⃣ Select Requisition(s)</h3>
            <p style="color: #7f8c8d; margin-bottom: 15px;">You can add multiple requisitions to create a single PO</p>
            
            <div id="requisitionSelectors">
                <?php if (empty($selectedReqIds)): ?>
                <!-- First requisition selector (default) -->
                <div class="req-selector-container" data-index="1">
                    <span class="req-badge">Requisition 1</span>
                    <div class="form-group" style="margin-bottom: 0; margin-top: 10px;">
                        <select class="req-dropdown" onchange="loadRequisitionItems(this)">
                            <option value="">-- Select Requisition --</option>
                            <?php foreach ($requisitions as $req): ?>
                                <option value="<?php echo $req['id']; ?>" 
                                        data-req-no="<?php echo htmlspecialchars($req['req_no']); ?>"
                                        data-dept="<?php echo htmlspecialchars($req['department']); ?>"
                                        data-buyer="<?php echo htmlspecialchars($req['buyer']); ?>">
                                    <?php echo htmlspecialchars($req['req_no'] . ' | ' . $req['department'] . ' | ' . $req['buyer'] . ' (' . $req['item_count'] . ' items)'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="req-info" style="display: none; margin-top: 10px; margin-bottom: 0;"></div>
                </div>
                <?php else: ?>
                <!-- Show selected requisitions -->
                <?php $idx = 0; foreach ($selectedReqIds as $reqId): $idx++; ?>
                <?php $reqData = $reqDetailsMap[$reqId] ?? null; ?>
                <div class="req-selector-container has-items" data-index="<?php echo $idx; ?>" data-req-id="<?php echo $reqId; ?>">
                    <span class="req-badge">Requisition <?php echo $idx; ?></span>
                    <?php if ($idx > 1): ?>
                    <button type="button" class="btn-remove-req" onclick="removeRequisitionSelector(this)">×</button>
                    <?php endif; ?>
                    <div class="form-group" style="margin-bottom: 0; margin-top: 10px;">
                        <select class="req-dropdown" onchange="loadRequisitionItems(this)">
                            <option value="">-- Select Requisition --</option>
                            <?php foreach ($requisitions as $req): ?>
                                <option value="<?php echo $req['id']; ?>" 
                                        data-req-no="<?php echo htmlspecialchars($req['req_no']); ?>"
                                        data-dept="<?php echo htmlspecialchars($req['department']); ?>"
                                        data-buyer="<?php echo htmlspecialchars($req['buyer']); ?>"
                                        <?php echo ($reqId == $req['id']) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($req['req_no'] . ' | ' . $req['department'] . ' | ' . $req['buyer'] . ' (' . $req['item_count'] . ' items)'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php if ($reqData): ?>
                    <div class="req-info" style="margin-top: 10px; margin-bottom: 0;">
                        <strong>Req No:</strong> <?php echo htmlspecialchars($reqData['req_no']); ?> | 
                        <strong>Department:</strong> <?php echo htmlspecialchars($reqData['department']); ?> | 
                        <strong>Buyer:</strong> <?php echo htmlspecialchars($reqData['buyer']); ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
                <?php endif; ?>
            </div>
            
            <button type="button" class="btn-add-requisition" onclick="addRequisitionSelector()">
                ➕ Add Another Requisition
            </button>
            
            <!-- Existing POs List -->
            <?php if (!empty($existingPOs)): ?>
            <div class="po-list" style="margin-top: 25px;">
                <h4>📋 Recent Purchase Orders</h4>
                <input type="text" id="poSearchBox" placeholder="Search by PO number, PI number, supplier..."
                       onkeyup="filterPOList()"
                       style="width: 100%; padding: 10px 12px; border: 2px solid #ddd; border-radius: 5px; font-size: 14px; margin-bottom: 10px; box-sizing: border-box;">
                <div id="poListContainer" style="max-height: 350px; overflow-y: auto; border: 1px solid #eee; border-radius: 5px; padding: 5px;">
                <?php foreach ($existingPOs as $po):
                    $poLocked = ($po['status'] !== 'in_progress');
                ?>
                <div class="po-item <?php echo ($selectedPoId == $po['id']) ? 'active' : ''; ?> <?php echo $poLocked ? 'po-item-locked' : ''; ?>"
                     onclick="selectPO(<?php echo $po['id']; ?>)"
                     data-search="<?php echo htmlspecialchars(strtolower($po['po_no'] . ' ' . ($po['pi_number'] ?? '') . ' ' . ($po['supplier_name'] ?? '') . ' ' . ($po['status'] ?? ''))); ?>">
                    <div class="po-item-info">
                        <strong>PO: <?php echo htmlspecialchars($po['po_no']); ?></strong>
                        <?php if ($po['pi_number']): ?> | PI: <?php echo htmlspecialchars($po['pi_number']); ?><?php endif; ?>
                        <?php if ($poLocked): ?> <span style="color: #dc3545; font-size: 14px;">🔒</span><?php endif; ?>
                        <small>
                            <?php echo $po['item_count']; ?> items |
                            ৳<?php echo number_format($po['total_amount'] ?? 0, 2); ?>
                            <?php if ($po['date_sent_to_bond']): ?> | Sent to Bond: <?php echo date('d-m-Y', strtotime($po['date_sent_to_bond'])); ?><?php endif; ?>
                        </small>
                    </div>
                    <span class="po-item-status status-<?php echo $po['status']; ?>">
                        <?php echo ucfirst(str_replace('_', ' ', $po['status'])); ?>
                    </span>
                </div>
                <?php endforeach; ?>
                </div>

                <button type="button" class="add-po-btn" onclick="addNewPO()">➕ Create New PO</button>
            </div>
            <?php endif; ?>
        </div>

        <?php if (!empty($allReqItems)): ?>
        <?php if ($isLocked): ?>
        <div class="locked-banner">
            <h4>🔒 This PO is Locked</h4>
            <p>This PO has already been processed (Status: <?php echo ucfirst(str_replace('_', ' ', $selectedPO['status'])); ?>). It cannot be edited.</p>
        </div>
        <?php endif; ?>
        <!-- PO Form -->
        <form method="POST" action="" id="poForm">
            <input type="hidden" name="po_id" id="po_id" value="<?php echo $selectedPoId; ?>">
            <?php if ($isLocked): ?><fieldset disabled><?php endif; ?>
            
            <!-- Summary Info -->
            <div class="summary-info">
                <strong>📊 Summary:</strong> 
                <span id="selectedCount">0</span> item(s) selected from 
                <span id="reqCount"><?php echo count($selectedReqIds); ?></span> requisition(s)
            </div>
            
            <!-- Items Selection -->
            <div class="items-section">
                <h3 id="form_title">2️⃣ <?php echo $selectedPoId > 0 ? 'Edit PO Items' : 'Select Items for New PO'; ?></h3>
                <p style="color: #7f8c8d; margin-bottom: 15px;">Check items to include in this PO and enter order quantity & unit price</p>
                
                <table class="items-table">
                    <thead>
                        <tr>
                            <th style="width: 50px;">Select</th>
                            <th>Item Code</th>
                            <th>Item Name</th>
                            <th style="width: 100px;">Required Qty</th>
                            <th style="width: 120px;">Order Qty</th>
                            <th style="width: 130px;">Unit Price (৳)</th>
                            <th style="width: 130px;">Total Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($allReqItems as $item): 
                            $itemKey = $item['_requisition_id'] . '_' . $item['id'];
                            $isSelected = isset($poItems[$itemKey]);
                            $poItem = $isSelected ? $poItems[$itemKey] : null;
                            $orderedQty = $poItem['ordered_qty'] ?? $item['required_qty'];
                            $unitPrice = $poItem['unit_price'] ?? 0;
                            $totalAmount = $orderedQty * $unitPrice;
                        ?>
                        <tr class="<?php echo $isSelected ? 'row-selected' : ''; ?>" id="row_<?php echo $itemKey; ?>">
                            <td style="text-align: center;">
                                <input type="checkbox" name="items[<?php echo $itemKey; ?>][selected]" value="1"
                                       <?php echo $isSelected ? 'checked' : ''; ?>
                                       onchange="toggleRow('<?php echo $itemKey; ?>')">
                            </td>
                            <td>
                                <code><?php echo htmlspecialchars($item['item_code']); ?></code>
                                <span class="req-tag">REQ: <?php echo htmlspecialchars($item['_req_no']); ?></span>
                            </td>
                            <td><?php echo htmlspecialchars($item['item_name']); ?></td>
                            <td style="text-align: right; font-weight: 600;"><?php echo number_format($item['required_qty'], 2); ?></td>
                            <td>
                                <input type="number" name="items[<?php echo $itemKey; ?>][ordered_qty]" 
                                       value="<?php echo $orderedQty; ?>" class="qty-input" step="0.01" min="0"
                                       <?php echo !$isSelected ? 'disabled' : ''; ?>
                                       onchange="calcAmount('<?php echo $itemKey; ?>')" onkeyup="calcAmount('<?php echo $itemKey; ?>')">
                            </td>
                            <td>
                                <input type="number" name="items[<?php echo $itemKey; ?>][unit_price]" 
                                       value="<?php echo $unitPrice; ?>" class="price-input" step="0.01" min="0"
                                       <?php echo !$isSelected ? 'disabled' : ''; ?>
                                       onchange="calcAmount('<?php echo $itemKey; ?>')" onkeyup="calcAmount('<?php echo $itemKey; ?>')">
                            </td>
                            <td style="text-align: right; font-weight: 600;" id="amount_<?php echo $itemKey; ?>">
                                ৳<?php echo number_format($totalAmount, 2); ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr class="total-row">
                            <td colspan="6" style="text-align: right;">Grand Total:</td>
                            <td style="text-align: right;" id="grandTotal">৳0.00</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            
            <!-- PO/PI Details -->
            <div class="form-section">
                <h3>3️⃣ PO / PI Details</h3>
                <div class="form-grid">
                    <?php if ($hasPoUnitId): ?>
                    <div class="form-group">
                        <label>Unit</label>
                        <select name="unit_id" id="unit_id">
                            <option value="">-- Select Unit --</option>
                            <?php foreach ($units as $unit): ?>
                                <option value="<?php echo $unit['id']; ?>"
                                    <?php echo (!empty($selectedPO['unit_id']) && intval($selectedPO['unit_id']) === intval($unit['id'])) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($unit['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endif; ?>
                    
                    <?php if ($hasPoLienBankId): ?>
                    <div class="form-group">
                        <label>Lien Bank</label>
                        <select name="lien_bank_id" id="lien_bank_id">
                            <option value="">-- Select Lien Bank --</option>
                            <?php foreach ($lienBanks as $bank): ?>
                                <option value="<?php echo $bank['id']; ?>"
                                    <?php echo (!empty($selectedPO['lien_bank_id']) && intval($selectedPO['lien_bank_id']) === intval($bank['id'])) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($bank['name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endif; ?>
                    
                    <?php if ($hasPoLcAmount): ?>
                    <div class="form-group">
                        <label>PO/LC Amount <small style="color:#7f8c8d;">(auto from total)</small></label>
                        <input type="number" name="po_lc_amount" id="po_lc_amount" step="0.01" min="0"
                               value="<?php echo htmlspecialchars($selectedPO['po_lc_amount'] ?? ''); ?>"
                               style="background:#e8f4fd;">
                    </div>
                    <?php endif; ?>
                    
                    <div class="form-group">
                        <label>PO Number *</label>
                        <input type="text" id="po_no" name="po_no" value="<?php echo htmlspecialchars($selectedPO['po_no'] ?? ''); ?>" required>
                    </div>
                    <div class="form-group">
                        <label>PO Date</label>
                        <input type="date" name="po_date" value="<?php echo $selectedPO['po_date'] ?? ''; ?>">
                    </div>
                    <div class="form-group">
                        <label>PO Approval Date</label>
                        <input type="date" name="po_approval_date" value="<?php echo $selectedPO['po_approval_date'] ?? ''; ?>">
                    </div>
                    <div class="form-group">
                        <label>PI Number</label>
                        <input type="text" name="pi_number" value="<?php echo htmlspecialchars($selectedPO['pi_number'] ?? ''); ?>" placeholder="Proforma Invoice Number">
                    </div>
                    <div class="form-group">
                        <label>PI Date</label>
                        <input type="date" name="pi_date" value="<?php echo $selectedPO['pi_date'] ?? ''; ?>">
                    </div>
                    <div class="form-group">
                        <label>Supplier Name</label>
                        <input type="text" name="supplier_name" value="<?php echo htmlspecialchars($selectedPO['supplier_name'] ?? ''); ?>">
                    </div>
                    <div class="form-group">
                        <label>Date Sent to Bond Dept</label>
                        <input type="date" name="date_sent_to_bond" value="<?php echo $selectedPO['date_sent_to_bond'] ?? ''; ?>">
                    </div>
                </div>
            </div>

            <div class="form-section">
                <div class="form-group">
                    <label>Comment / Remarks</label>
                    <textarea name="po_comment" rows="3" style="width:100%; padding:10px; border:1px solid #ddd; border-radius:5px; font-family:inherit; font-size:14px;" placeholder="Add any notes or comments about this PO..."><?php echo htmlspecialchars($selectedPO['po_comment'] ?? ''); ?></textarea>
                </div>
            </div>

            <?php if ($isLocked): ?></fieldset><?php endif; ?>

            <!-- Action Buttons -->
            <?php if (!$isLocked): ?>
            <div style="display: flex; gap: 15px; margin-top: 20px;">
                <button type="submit" name="save_po" class="btn btn-success" id="submit_btn">
                    💾 <?php echo $selectedPoId > 0 ? 'Update PO' : 'Create PO'; ?>
                </button>
                <?php if ($selectedPoId > 0): ?>
                <a href="2.5-bond-processing.php?po_id=<?php echo $selectedPoId; ?>" class="btn" style="text-decoration: none;">
                    Next: Bond Processing →
                </a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </form>
        <?php elseif (!empty($selectedReqIds)): ?>
        <div class="alert error">No items found for selected requisition(s). Please add items first.</div>
        <?php else: ?>
        <div class="alert" style="background: #e8f4fd; color: #2c3e50; border: 1px solid #3498db;">
            <strong>👆 Select a requisition above</strong> to view and select items for your Purchase Order.
        </div>
        <?php endif; ?>
    </div>
</main>

<?php include 'includes/footer.php'; ?>

<script>
// Store requisitions data for JS
const requisitionsData = <?php echo json_encode($requisitions); ?>;
const unitBankMap = <?php echo json_encode($unitBankMap); ?>;
const allLienBanks = <?php echo json_encode($lienBanks); ?>;
let selectorCount = <?php echo max(1, count($selectedReqIds)); ?>;

// Function to get ALL currently selected requisition IDs from dropdowns
function getAllSelectedReqIds() {
    const ids = [];
    document.querySelectorAll('.req-dropdown').forEach(select => {
        if (select.value && select.value !== '') {
            ids.push(select.value);
        }
    });
    // Remove duplicates
    return [...new Set(ids)];
}

function addRequisitionSelector() {
    selectorCount++;
    const container = document.getElementById('requisitionSelectors');
    
    // Get currently selected IDs to disable them in new dropdown
    const currentlySelected = getAllSelectedReqIds();
    
    let optionsHtml = '<option value="">-- Select Requisition --</option>';
    requisitionsData.forEach(req => {
        const isDisabled = currentlySelected.includes(String(req.id)) ? 'disabled' : '';
        optionsHtml += `<option value="${req.id}" 
            data-req-no="${req.req_no}"
            data-dept="${req.department}"
            data-buyer="${req.buyer}"
            ${isDisabled}>
            ${req.req_no} | ${req.department} | ${req.buyer} (${req.item_count} items)
        </option>`;
    });
    
    const div = document.createElement('div');
    div.className = 'req-selector-container';
    div.dataset.index = selectorCount;
    div.innerHTML = `
        <span class="req-badge">Requisition ${selectorCount}</span>
        <button type="button" class="btn-remove-req" onclick="removeRequisitionSelector(this)">×</button>
        <div class="form-group" style="margin-bottom: 0; margin-top: 10px;">
            <select class="req-dropdown" onchange="loadRequisitionItems(this)">
                ${optionsHtml}
            </select>
        </div>
        <div class="req-info" style="display: none; margin-top: 10px; margin-bottom: 0;"></div>
    `;
    
    container.appendChild(div);
}

function removeRequisitionSelector(btn) {
    const container = btn.closest('.req-selector-container');
    container.remove();
    
    // Redirect with remaining selections
    updatePageWithSelectedRequisitions();
}

function loadRequisitionItems(selectEl) {
    const container = selectEl.closest('.req-selector-container');
    const infoBox = container.querySelector('.req-info');
    const reqId = selectEl.value;
    
    if (!reqId) {
        infoBox.style.display = 'none';
        container.classList.remove('has-items');
        return;
    }
    
    // Check for duplicates across ALL dropdowns
    const allSelected = getAllSelectedReqIds();
    const duplicateCount = allSelected.filter(id => id === reqId).length;
    
    if (duplicateCount > 1) {
        alert('This requisition is already selected. Please choose a different one.');
        selectEl.value = '';
        infoBox.style.display = 'none';
        container.classList.remove('has-items');
        return;
    }
    
    // Show info
    const option = selectEl.options[selectEl.selectedIndex];
    infoBox.innerHTML = `
        <strong>Req No:</strong> ${option.dataset.reqNo} | 
        <strong>Department:</strong> ${option.dataset.dept} | 
        <strong>Buyer:</strong> ${option.dataset.buyer}
    `;
    infoBox.style.display = 'block';
    container.classList.add('has-items');
    
    // Redirect to load items from ALL selected requisitions
    updatePageWithSelectedRequisitions();
}

  function updatePageWithSelectedRequisitions() {
    // Get ALL selected IDs from ALL dropdowns on the page
    const reqIdsArray = getAllSelectedReqIds();
    
    if (reqIdsArray.length > 0) {
        window.location.href = '02-purchase-pi-po.php?req_ids=' + reqIdsArray.join(',');
    } else {
        window.location.href = '02-purchase-pi-po.php';
    }
}

function selectPO(poId) {
    window.location.href = '02-purchase-pi-po.php?po_id=' + poId;
}

function filterPOList() {
    const query = document.getElementById('poSearchBox').value.toLowerCase().trim();
    const items = document.querySelectorAll('#poListContainer .po-item');
    items.forEach(function(item) {
        const searchData = item.getAttribute('data-search') || '';
        item.style.display = searchData.includes(query) ? '' : 'none';
    });
}

function addNewPO() {
    document.getElementById('po_id').value = '0';
    document.getElementById('po_no').value = '';
    document.getElementById('form_title').innerHTML = '2️⃣ Select Items for New PO';
    document.getElementById('submit_btn').innerHTML = '💾 Create PO';
    
    // Uncheck all items
    document.querySelectorAll('.items-table input[type="checkbox"]').forEach(cb => {
        cb.checked = false;
        const key = cb.name.match(/items\[([^\]]+)\]/)[1];
        toggleRow(key);
    });
    
    // Clear form fields
    document.querySelectorAll('.form-section input[type="text"], .form-section input[type="date"]').forEach(inp => {
        if (!inp.name.startsWith('items')) inp.value = '';
    });
    
    document.querySelectorAll('.po-item').forEach(i => i.classList.remove('active'));
    document.getElementById('po_no').focus();
}

function toggleRow(key) {
    const row = document.getElementById('row_' + key);
    if (!row) return;
    
    const cb = row.querySelector('input[type="checkbox"]');
    const inputs = row.querySelectorAll('input[type="number"]');
    
    if (cb.checked) {
        row.classList.add('row-selected');
        row.classList.remove('row-disabled');
        inputs.forEach(i => i.disabled = false);
    } else {
        row.classList.remove('row-selected');
        row.classList.add('row-disabled');
        inputs.forEach(i => i.disabled = true);
    }
    calcTotal();
    updateSelectedCount();
}

function calcAmount(key) {
    const row = document.getElementById('row_' + key);
    if (!row) return;
    
    const qty = parseFloat(row.querySelector('.qty-input').value) || 0;
    const price = parseFloat(row.querySelector('.price-input').value) || 0;
    const amount = qty * price;
    document.getElementById('amount_' + key).textContent = '৳' + amount.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    calcTotal();
}

function calcTotal() {
    let total = 0;
    document.querySelectorAll('.items-table tbody tr').forEach(row => {
        const cb = row.querySelector('input[type="checkbox"]');
        if (cb && cb.checked) {
            const qty = parseFloat(row.querySelector('.qty-input').value) || 0;
            const price = parseFloat(row.querySelector('.price-input').value) || 0;
            total += qty * price;
        }
    });
    document.getElementById('grandTotal').textContent = '৳' + total.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    // Auto-fill PO/LC Amount from grand total
    const lcAmountField = document.getElementById('po_lc_amount');
    if (lcAmountField) {
        lcAmountField.value = total > 0 ? total.toFixed(2) : '';
    }
}

function updateSelectedCount() {
    const checked = document.querySelectorAll('.items-table tbody input[type="checkbox"]:checked');
    document.getElementById('selectedCount').textContent = checked.length;
    
    // Count unique requisitions from selected items
    const reqs = new Set();
    checked.forEach(cb => {
        const key = cb.name.match(/items\[([^\]]+)\]/)[1];
        const reqId = key.split('_')[0];
        reqs.add(reqId);
    });
    document.getElementById('reqCount').textContent = reqs.size;
}

// Initialize on page load
document.addEventListener('DOMContentLoaded', function() {
    calcTotal();
    updateSelectedCount();
    
    const unitSelect = document.getElementById('unit_id');
    if (unitSelect) {
        unitSelect.addEventListener('change', function() {
            updateLienBanksForUnit(this.value);
        });
        updateLienBanksForUnit(unitSelect.value);
    }
});

function updateLienBanksForUnit(unitId) {
    const bankSelect = document.getElementById('lien_bank_id');
    if (!bankSelect) return;
    
    const current = bankSelect.value;
    let banks = [];
    if (unitId && unitBankMap[unitId]) {
        banks = unitBankMap[unitId];
    } else {
        banks = allLienBanks;
    }
    
    bankSelect.innerHTML = '<option value="">-- Select Lien Bank --</option>';
    banks.forEach(b => {
        const opt = document.createElement('option');
        opt.value = b.id;
        opt.textContent = b.name;
        if (String(b.id) === String(current)) opt.selected = true;
        bankSelect.appendChild(opt);
    });
}
</script>
