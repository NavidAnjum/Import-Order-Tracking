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
function resolveHsCodeSelection($conn, $itemData, $hasHsCodes) {
    $hsCode = trim($itemData['hs_code'] ?? '');
    $declaration = trim($itemData['declaration'] ?? '');
    $hsCodeRef = intval($itemData['hs_code_ref'] ?? 0);

    if ($hasHsCodes) {
        if ($hsCodeRef <= 0) {
            return ['', $declaration];
        }

        $stmt = $conn->prepare("SELECT code, description FROM hs_codes WHERE id = ? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param("i", $hsCodeRef);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result && $row = $result->fetch_assoc()) {
                $hsCode = trim($row['code'] ?? '');
            }
            $stmt->close();
        }
    }

    return [$hsCode, $declaration];
}

function ensureHsCodesTableForPurchase($conn) {
    $createSql = "
        CREATE TABLE IF NOT EXISTS hs_codes (
            id INT AUTO_INCREMENT PRIMARY KEY,
            sl_no INT NULL,
            code VARCHAR(100) NOT NULL,
            description VARCHAR(255) NOT NULL,
            remarks TEXT NULL,
            duty_rate DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            vat_rate DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            source_file VARCHAR(255) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_description_code (description, code),
            KEY idx_code (code),
            KEY idx_description (description)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    return $conn->query($createSql);
}

function hsCodeColumnExistsPurchase($conn, $column) {
    $safe = $conn->real_escape_string($column);
    $res = $conn->query("SHOW COLUMNS FROM hs_codes LIKE '$safe'");
    return $res && $res->num_rows > 0;
}

function normalizeDropdownText($value) {
    $value = html_entity_decode((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $value = str_replace("\xc2\xa0", ' ', $value);
    $value = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value);
    $normalized = preg_replace('/\s+/u', ' ', $value);
    if ($normalized === null) {
        $normalized = preg_replace('/\s+/', ' ', $value);
    }
    $value = $normalized;
    return trim($value);
}

function resolvePurchaseOrderUnitId($conn, $unitNameInput, $hasUnits, $hasDivisionInfo, $unitFullNameFallbacks) {
    $unitNameInput = trim((string)$unitNameInput);
    if ($unitNameInput === '' || !$hasUnits) {
        return 0;
    }

    $candidates = [$unitNameInput];

    if ($hasDivisionInfo) {
        $stmt = $conn->prepare("SELECT TRIM(division_name) AS division_name, TRIM(COALESCE(division_full_name, '')) AS division_full_name FROM division_info WHERE division_name = ? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param("s", $unitNameInput);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($res && $row = $res->fetch_assoc()) {
                $shortName = trim($row['division_name'] ?? '');
                $fullName = trim($row['division_full_name'] ?? '');
                $fallbackFullName = trim($unitFullNameFallbacks[$shortName] ?? '');

                if ($shortName !== '') {
                    $candidates[] = $shortName;
                }
                if ($fullName !== '') {
                    $candidates[] = $fullName;
                    if ($shortName !== '') {
                        $candidates[] = $fullName . ' (' . $shortName . ')';
                    }
                }
                if ($fallbackFullName !== '') {
                    $candidates[] = $fallbackFullName;
                    if ($shortName !== '') {
                        $candidates[] = $fallbackFullName . ' (' . $shortName . ')';
                    }
                }
            }
            $stmt->close();
        }
    }

    $candidates = array_values(array_unique(array_filter(array_map('trim', $candidates))));
    $stmtUnit = $conn->prepare("SELECT id FROM units WHERE TRIM(name) = ? LIMIT 1");
    if (!$stmtUnit) {
        return 0;
    }

    foreach ($candidates as $candidate) {
        $stmtUnit->bind_param("s", $candidate);
        $stmtUnit->execute();
        $unitRes = $stmtUnit->get_result();
        $unitRow = $unitRes ? $unitRes->fetch_assoc() : null;
        if ($unitRow && !empty($unitRow['id'])) {
            $stmtUnit->close();
            return intval($unitRow['id']);
        }
    }

    $stmtUnit->close();
    return 0;
}

function getSubmittedQtyByDetail($conn, $excludePoId = 0) {
    $excludePoId = intval($excludePoId);
    $where = $excludePoId > 0 ? "WHERE requisition_detail_id IS NOT NULL AND po_id != $excludePoId" : "WHERE requisition_detail_id IS NOT NULL";
    $submitted = [];

    $res = $conn->query("
        SELECT requisition_detail_id, SUM(COALESCE(ordered_qty, 0)) AS submitted_qty
        FROM po_items
        $where
        GROUP BY requisition_detail_id
    ");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $submitted[intval($row['requisition_detail_id'])] = floatval($row['submitted_qty'] ?? 0);
        }
    }

    return $submitted;
}

$unitFullNameFallbacks = [
    'AFL' => 'Artex Fabrics Limited.',
    'AKL' => 'Artex Knit Ltd.',
    'GCO' => 'Gulshan Corporate Office',
    'GHO' => 'Gulshan Head Office',
    'MTML' => 'Marium Textile Mills Ltd.',
    'NFL-1' => 'Noman Fabrics Limited. - 1',
    'NFL-2' => 'Noman Fabrics Limited. - 2',
    'NSL' => 'Nice Spinning Limited.',
    'NSYML' => 'Nice Synthetic Yarn Mills Ltd.',
    'NTTML' => 'Noman Terry Towel Mills Ltd.',
    'SFL-1' => 'Sufia Fabrics Limited. - 1',
    'SFL-2' => 'Sufia Fabrics Limited. - 2',
    'SFL-3' => 'Sufia Fabrics Limited. - 3',
    'TFL' => 'Talha Fabrics Limited.',
    'ZUAL' => 'Zaber & Zubair Accessories Limited.',
];

// AJAX: create a new HS code/declaration from the PO item grid.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_hs_code'])) {
    header('Content-Type: application/json');

    $code = trim($_POST['code'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $remarks = trim($_POST['remarks'] ?? '');

    if ($code === '' || $description === '') {
        echo json_encode(['success' => false, 'message' => 'HS Code and Declaration are required.']);
        exit;
    }

    if (!ensureHsCodesTableForPurchase($conn)) {
        echo json_encode(['success' => false, 'message' => 'Unable to create HS code table: ' . $conn->error]);
        exit;
    }

    $existing = null;
    $stmt = $conn->prepare("SELECT id, code, description FROM hs_codes WHERE code = ? AND description = ? LIMIT 1");
    if ($stmt) {
        $stmt->bind_param("ss", $code, $description);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res) {
            $existing = $res->fetch_assoc();
        }
        $stmt->close();
    }

    if ($existing) {
        echo json_encode([
            'success' => true,
            'id' => intval($existing['id']),
            'code' => $existing['code'],
            'description' => $existing['description'],
            'message' => 'HS code already exists and was selected.'
        ]);
        exit;
    }

    $hasRemarks = hsCodeColumnExistsPurchase($conn, 'remarks');
    $hasSourceFile = hsCodeColumnExistsPurchase($conn, 'source_file');

    $cols = "code, description";
    $vals = "?, ?";
    $types = "ss";
    $params = [$code, $description];

    if ($hasRemarks) {
        $cols .= ", remarks";
        $vals .= ", ?";
        $types .= "s";
        $params[] = $remarks;
    }
    if ($hasSourceFile) {
        $cols .= ", source_file";
        $vals .= ", ?";
        $types .= "s";
        $params[] = 'manual-entry';
    }

    $stmt = $conn->prepare("INSERT INTO hs_codes ($cols) VALUES ($vals)");
    if (!$stmt) {
        echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
        exit;
    }

    bindParams($stmt, $types, $params);
    if (!$stmt->execute()) {
        echo json_encode(['success' => false, 'message' => 'Unable to save HS code: ' . $stmt->error]);
        $stmt->close();
        exit;
    }

    $newId = $conn->insert_id;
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
$hasPoCurrency = columnExists($conn, 'purchase_orders', 'currency');
$hasPoDeclarationNo = columnExists($conn, 'purchase_orders', 'declaration_no');
$hasPoItemsHsCode = columnExists($conn, 'po_items', 'hs_code');
$hasPoItemsDeclaration = columnExists($conn, 'po_items', 'declaration');
$hasPoItemsBondUnitName = columnExists($conn, 'po_items', 'bond_unit_name');
$hasBondType = columnExists($conn, 'purchase_orders', 'bond_type');

// Optional master tables used by the form/save flow
$hasUnits = tableExists($conn, 'units');
$hasDivisionInfo = tableExists($conn, 'division_info');
$hasLienBanks = tableExists($conn, 'lien_banks');
$hasUnitLienBanks = tableExists($conn, 'unit_lien_banks');
$hasMasterItems = tableExists($conn, 'master_items');
$hasHsCodes = tableExists($conn, 'hs_codes');

// Get user ID safely
$userId = isset($user['id']) ? intval($user['id']) : (isset($user['user_id']) ? intval($user['user_id']) : 1);

// Allow PO Approval Date updates even after the PO has moved beyond Step 2.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_po_approval_date'])) {
    $po_id = intval($_POST['po_id'] ?? 0);
    $po_approval_date = !empty($_POST['po_approval_date']) ? $_POST['po_approval_date'] : null;

    if ($po_id <= 0) {
        $message = 'Invalid PO selected.';
        $messageType = 'error';
    } elseif ($po_approval_date === null) {
        $message = 'PO Approval Date is required.';
        $messageType = 'error';
    } else {
        $stmt = $conn->prepare("UPDATE purchase_orders SET po_approval_date = ?, updated_at = NOW() WHERE id = ?");
        if ($stmt) {
            $stmt->bind_param("si", $po_approval_date, $po_id);
            if ($stmt->execute()) {
                $message = 'PO Approval Date updated successfully!';
                $messageType = 'success';
                logActivity('po_approval_date_updated', "PO ID: $po_id, PO Approval Date: $po_approval_date", $userId);
            } else {
                $message = 'Unable to update PO Approval Date: ' . $stmt->error;
                $messageType = 'error';
            }
            $stmt->close();
        } else {
            $message = 'Database error: ' . $conn->error;
            $messageType = 'error';
        }
    }
}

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
    $unit_name_input = trim($_POST['unit_name'] ?? '');
    $unit_id = resolvePurchaseOrderUnitId($conn, $unit_name_input, $hasUnits, $hasDivisionInfo, $unitFullNameFallbacks);
    $hasPostedLienBank = array_key_exists('lien_bank_id', $_POST);
    $lien_bank_id = intval($_POST['lien_bank_id'] ?? 0);
    $po_lc_amount = trim($_POST['po_lc_amount'] ?? '');
    $po_lc_amount = $po_lc_amount === '' ? null : floatval($po_lc_amount);
    $po_comment = trim($_POST['po_comment'] ?? '');
    $purchase_type = trim($_POST['purchase_type'] ?? 'import');
    $import_type_val = ($purchase_type === 'local') ? 'local' : null;
    $currency = trim($_POST['currency'] ?? 'USD');
    $different_unit_mode = trim($_POST['different_unit_mode'] ?? 'no') === 'yes';
    $hasPostedDeclarationNo = array_key_exists('declaration_no', $_POST);
    $declaration_no = trim($_POST['declaration_no'] ?? '');
    $bond_type = in_array($_POST['bond_type'] ?? '', ['bond', 'no_bond']) ? $_POST['bond_type'] : 'bond';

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
    } elseif ($po_approval_date === null) {
        $message = 'PO Approval Date is required.';
        $messageType = 'error';
    } else {
        // Check if any items selected
        $hasItems = false;
        $requisitionIds = [];
        $qtyValidationErrors = [];
        foreach ($selected_items as $item_key => $item_data) {
            if (!empty($item_data['selected'])) {
                $hasItems = true;
                // Extract requisition ID from item key (format: reqId_detailId)
                $parts = explode('_', $item_key);
                if (count($parts) == 2) {
                    $requisitionIds[$parts[0]] = true;
                    $detail_id = intval($parts[1]);
                    $ordered_qty = floatval($item_data['ordered_qty'] ?? 0);
                    $alreadySubmitted = floatval($submittedQtyOtherPoMap[$detail_id] ?? 0);

                    $detailRes = $conn->query("SELECT item_code, item_name, required_qty FROM requisition_details WHERE id = $detail_id LIMIT 1");
                    if ($detailRes && $detailRow = $detailRes->fetch_assoc()) {
                        $requiredQty = floatval($detailRow['required_qty'] ?? 0);
                        $remainingQty = max(0, $requiredQty - $alreadySubmitted);
                        if ($ordered_qty <= 0) {
                            $qtyValidationErrors[] = ($detailRow['item_code'] ?: $detailRow['item_name']) . ': ordered qty must be greater than 0.';
                        }
                        if ($bond_type === 'bond') {
                            [$hsCodeForValidation] = resolveHsCodeSelection($conn, $item_data, $hasHsCodes);
                            if (trim($hsCodeForValidation) === '') {
                                $qtyValidationErrors[] = ($detailRow['item_code'] ?: $detailRow['item_name']) . ': HS Code is required for Bond items.';
                            }
                        }
                    }
                }
            }
        }
        
        if (!$hasItems) {
            $message = 'Please select at least one item.';
            $messageType = 'error';
        } elseif (!empty($qtyValidationErrors)) {
            $message = implode(' ', $qtyValidationErrors);
            $messageType = 'error';
        } else {
            // Use first requisition as primary (for backward compatibility)
            $primary_requisition_id = array_key_first($requisitionIds);
            
            if ($po_id > 0) {
                // Update existing PO
                $sql = "UPDATE purchase_orders SET
                    po_no = ?, po_date = ?, po_approval_date = ?, pi_number = ?, pi_date = ?,
                    date_sent_to_bond = ?, supplier_name = ?, po_comment = ?, import_type = ?";
                $types = "sssssssss";
                $params = [$po_no, $po_date, $po_approval_date, $pi_number, $pi_date, $date_sent_to_bond, $supplier_name, $po_comment, $import_type_val];
                if ($hasBondType) {
                    $sql .= ", bond_type = ?";
                    $types .= "s";
                    $params[] = $bond_type;
                }

                if ($hasPoUnitId) {
                    $sql .= ", unit_id = ?";
                    $types .= "i";
                    $params[] = $unit_id > 0 ? $unit_id : null;
                }
                if ($hasPoLienBankId && $hasPostedLienBank) {
                    $sql .= ", lien_bank_id = ?";
                    $types .= "i";
                    $params[] = $lien_bank_id > 0 ? $lien_bank_id : null;
                }
                if ($hasPoLcAmount) {
                    $sql .= ", po_lc_amount = ?";
                    $types .= "d";
                    $params[] = $po_lc_amount;
                }
                if ($hasPoCurrency) {
                    $sql .= ", currency = ?";
                    $types .= "s";
                    $params[] = $currency;
                }
                if ($hasPoDeclarationNo && $hasPostedDeclarationNo) {
                    $sql .= ", declaration_no = ?";
                    $types .= "s";
                    $params[] = $declaration_no;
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
                                [$hs_code_raw, $declaration_raw] = resolveHsCodeSelection($conn, $item_data, $hasHsCodes);
                                $hs_code_val = $conn->real_escape_string($hs_code_raw);
                                $declaration_val = $conn->real_escape_string($declaration_raw);

                                $itemResult = $conn->query("SELECT item_code, item_name, pr_uom, required_qty FROM requisition_details WHERE id = $detail_id");
                                if ($itemResult && $item = $itemResult->fetch_assoc()) {
                                    $item_code = $conn->real_escape_string($item['item_code']);
                                    $item_name = $conn->real_escape_string($item['item_name']);
                                    $uom = $conn->real_escape_string($item['pr_uom']);
                                    $bond_unit_name_raw = trim((string)($item_data['bond_unit_name'] ?? ''));
                                    if ($bond_unit_name_raw === '') {
                                        $bond_unit_name_raw = trim((string)($item_data['default_bond_unit_name'] ?? ''));
                                    }
                                    if ($bond_unit_name_raw === '') {
                                        $bond_unit_name_raw = trim((string)($reqDetailsMap[$req_id]['effective_unit'] ?? ($reqDetailsMap[$req_id]['division_name'] ?? 'NTTML')));
                                    }
                                    $bond_unit_name = $conn->real_escape_string($bond_unit_name_raw);
                                    $required_qty = floatval($item['required_qty']);

                                    // Keep the item-to-HS mapping, but HS choices come only from hs_codes.
                                    if (!empty($hs_code_val) && !empty($item_code)) {
                                        if ($hasMasterItems) {
                                            $conn->query("INSERT INTO master_items (item_code, item_name, hs_code) VALUES ('$item_code', '$item_name', '$hs_code_val') ON DUPLICATE KEY UPDATE hs_code = '$hs_code_val'");
                                        }
                                    }

                                    // Build dynamic item insert
                                    $iCols = $hasPoItemsReqId
                                        ? "po_id, requisition_id, requisition_detail_id, item_code, item_name, uom, required_qty, ordered_qty, unit_price, total_amount"
                                        : "po_id, requisition_detail_id, item_code, item_name, uom, required_qty, ordered_qty, unit_price, total_amount";
                                    $iVals = $hasPoItemsReqId
                                        ? "$po_id, $req_id, $detail_id, '$item_code', '$item_name', '$uom', $required_qty, $ordered_qty, $unit_price, $total_amount"
                                        : "$po_id, $detail_id, '$item_code', '$item_name', '$uom', $required_qty, $ordered_qty, $unit_price, $total_amount";
                                    if ($hasPoItemsHsCode) { $iCols .= ", hs_code"; $iVals .= ", '$hs_code_val'"; }
                                    if ($hasPoItemsDeclaration) { $iCols .= ", declaration"; $iVals .= ", '$declaration_val'"; }
                                    if ($hasPoItemsBondUnitName) {
                                        $iCols .= ", bond_unit_name";
                                        $iVals .= $bond_unit_name_raw !== '' ? ", '$bond_unit_name'" : ", NULL";
                                    }

                                    $insertOk = $conn->query("INSERT INTO po_items ($iCols) VALUES ($iVals)");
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
                    (requisition_id, po_no, po_date, po_approval_date, pi_number, pi_date, date_sent_to_bond, supplier_name, po_comment, import_type";
                $types = "isssssssss";
                $params = [$primary_requisition_id, $po_no, $po_date, $po_approval_date, $pi_number, $pi_date, $date_sent_to_bond, $supplier_name, $po_comment, $import_type_val];
                if ($hasBondType) {
                    $sql .= ", bond_type";
                    $types .= "s";
                    $params[] = $bond_type;
                }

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
                if ($hasPoCurrency) {
                    $sql .= ", currency";
                    $types .= "s";
                    $params[] = $currency;
                }
                if ($hasPoDeclarationNo) {
                    $sql .= ", declaration_no";
                    $types .= "s";
                    $params[] = $declaration_no;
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
                                [$hs_code_raw, $declaration_raw] = resolveHsCodeSelection($conn, $item_data, $hasHsCodes);
                                $hs_code_val = $conn->real_escape_string($hs_code_raw);
                                $declaration_val = $conn->real_escape_string($declaration_raw);

                                $itemResult = $conn->query("SELECT item_code, item_name, pr_uom, required_qty FROM requisition_details WHERE id = $detail_id");
                                if ($itemResult && $item = $itemResult->fetch_assoc()) {
                                    $item_code = $conn->real_escape_string($item['item_code']);
                                    $item_name = $conn->real_escape_string($item['item_name']);
                                    $uom = $conn->real_escape_string($item['pr_uom']);
                                    $bond_unit_name_raw = trim((string)($item_data['bond_unit_name'] ?? ''));
                                    if ($bond_unit_name_raw === '') {
                                        $bond_unit_name_raw = trim((string)($item_data['default_bond_unit_name'] ?? ''));
                                    }
                                    if ($bond_unit_name_raw === '') {
                                        $bond_unit_name_raw = trim((string)($reqDetailsMap[$req_id]['effective_unit'] ?? ($reqDetailsMap[$req_id]['division_name'] ?? 'NTTML')));
                                    }
                                    $bond_unit_name = $conn->real_escape_string($bond_unit_name_raw);
                                    $required_qty = floatval($item['required_qty']);

                                    // Keep the item-to-HS mapping, but HS choices come only from hs_codes.
                                    if (!empty($hs_code_val) && !empty($item_code)) {
                                        if ($hasMasterItems) {
                                            $conn->query("INSERT INTO master_items (item_code, item_name, hs_code) VALUES ('$item_code', '$item_name', '$hs_code_val') ON DUPLICATE KEY UPDATE hs_code = '$hs_code_val'");
                                        }
                                    }

                                    // Build dynamic item insert
                                    $iCols = $hasPoItemsReqId
                                        ? "po_id, requisition_id, requisition_detail_id, item_code, item_name, uom, required_qty, ordered_qty, unit_price, total_amount"
                                        : "po_id, requisition_detail_id, item_code, item_name, uom, required_qty, ordered_qty, unit_price, total_amount";
                                    $iVals = $hasPoItemsReqId
                                        ? "$new_po_id, $req_id, $detail_id, '$item_code', '$item_name', '$uom', $required_qty, $ordered_qty, $unit_price, $total_amount"
                                        : "$new_po_id, $detail_id, '$item_code', '$item_name', '$uom', $required_qty, $ordered_qty, $unit_price, $total_amount";
                                    if ($hasPoItemsHsCode) { $iCols .= ", hs_code"; $iVals .= ", '$hs_code_val'"; }
                                    if ($hasPoItemsDeclaration) { $iCols .= ", declaration"; $iVals .= ", '$declaration_val'"; }
                                    if ($hasPoItemsBondUnitName) {
                                        $iCols .= ", bond_unit_name";
                                        $iVals .= $bond_unit_name_raw !== '' ? ", '$bond_unit_name'" : ", NULL";
                                    }

                                    $insertItem = $conn->query("INSERT INTO po_items ($iCols) VALUES ($iVals)");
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
    SELECT r.*,
           COALESCE(
               NULLIF(GROUP_CONCAT(DISTINCT NULLIF(TRIM(rd.supplier_site), '') ORDER BY TRIM(rd.supplier_site) ASC SEPARATOR ', '), ''),
               NULLIF(TRIM(r.division_name), ''),
               'NTTML'
           ) as effective_unit,
           COUNT(rd.id) as item_count,
           SUM(COALESCE(rd.required_qty, 0)) as total_qty,
           SUM(COALESCE(ps.submitted_qty, 0)) as submitted_qty,
           SUM(GREATEST(COALESCE(rd.required_qty, 0) - COALESCE(ps.submitted_qty, 0), 0)) as remaining_qty,
           SUM(CASE WHEN GREATEST(COALESCE(rd.required_qty, 0) - COALESCE(ps.submitted_qty, 0), 0) > 0.00001 THEN 1 ELSE 0 END) as remaining_item_count
    FROM requisitions r
    LEFT JOIN requisition_details rd ON r.id = rd.requisition_id
    LEFT JOIN (
        SELECT requisition_detail_id, SUM(COALESCE(ordered_qty, 0)) AS submitted_qty
        FROM po_items
        WHERE requisition_detail_id IS NOT NULL
        GROUP BY requisition_detail_id
    ) ps ON ps.requisition_detail_id = rd.id
    GROUP BY r.id
    HAVING remaining_item_count > 0
    ORDER BY r.id DESC
");
if ($reqResult) {
    while ($row = $reqResult->fetch_assoc()) {
        $requisitions[] = $row;
    }
}

// Existing POs for update/approval-date access
$poSearch = trim($_GET['po_search'] ?? '');
$existingPOs = [];
$poWhere = "WHERE 1=1";
if ($poSearch !== '') {
    $poSearchEsc = $conn->real_escape_string($poSearch);
    $poWhere .= " AND (po.po_no LIKE '%$poSearchEsc%' OR po.supplier_name LIKE '%$poSearchEsc%' OR r.req_no LIKE '%$poSearchEsc%' OR po.pi_number LIKE '%$poSearchEsc%')";
}
$poListResult = $conn->query("
    SELECT po.id, po.po_no, po.pi_number, po.supplier_name, po.status, po.po_date, po.po_approval_date,
           r.req_no,
           (SELECT COUNT(*) FROM po_items WHERE po_id = po.id) as item_count
    FROM purchase_orders po
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    $poWhere
    ORDER BY po.updated_at DESC, po.id DESC
    LIMIT 50
");
if ($poListResult) {
    while ($poRow = $poListResult->fetch_assoc()) {
        $existingPOs[] = $poRow;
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
$submittedQtyAllMap = getSubmittedQtyByDetail($conn, 0);
$submittedQtyOtherPoMap = getSubmittedQtyByDetail($conn, $selectedPoId);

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
    $reqResult = $conn->query("
        SELECT r.*,
               COALESCE(
                   NULLIF((
                       SELECT GROUP_CONCAT(DISTINCT NULLIF(TRIM(rd.supplier_site), '') ORDER BY TRIM(rd.supplier_site) ASC SEPARATOR ', ')
                       FROM requisition_details rd
                       WHERE rd.requisition_id = r.id
                   ), ''),
                   NULLIF(TRIM(r.division_name), ''),
                   'NTTML'
               ) AS effective_unit
        FROM requisitions r
        WHERE r.id = $reqId
    ");
    if ($reqResult) {
        $reqDetailsMap[$reqId] = $reqResult->fetch_assoc();
    }
    
    $itemsResult = $conn->query("SELECT * FROM requisition_details WHERE requisition_id = $reqId ORDER BY sl_no");
    if ($itemsResult) {
        while ($item = $itemsResult->fetch_assoc()) {
            $detailId = intval($item['id']);
            $submittedQty = floatval($submittedQtyAllMap[$detailId] ?? 0);
            $submittedQtyOther = floatval($submittedQtyOtherPoMap[$detailId] ?? 0);
            $remainingQty = max(0, floatval($item['required_qty'] ?? 0) - $submittedQty);
            $availableQty = max(0, floatval($item['required_qty'] ?? 0) - $submittedQtyOther);
            $itemKey = $reqId . '_' . $detailId;
            $isCurrentPoItem = isset($poItems[$itemKey]);

            if ($availableQty <= 0.00001 && !$isCurrentPoItem) {
                continue;
            }

            $item['_requisition_id'] = $reqId;
            $item['_req_no'] = $reqDetailsMap[$reqId]['req_no'] ?? 'N/A';
            $item['_effective_unit'] = trim((string)($item['supplier_site'] ?? ''));
            if ($item['_effective_unit'] === '') {
                $item['_effective_unit'] = $reqDetailsMap[$reqId]['effective_unit'] ?? ($reqDetailsMap[$reqId]['division_name'] ?? 'NTTML');
            }
            $item['_submitted_qty'] = $submittedQty;
            $item['_remaining_qty'] = $remainingQty;
            $item['_available_qty'] = $availableQty;
            $allReqItems[] = $item;
        }
    }
}

$hasDifferentUnitSelection = false;
foreach ($allReqItems as $reqItem) {
    $itemKey = ($reqItem['_requisition_id'] ?? 0) . '_' . ($reqItem['id'] ?? 0);
    if (!isset($poItems[$itemKey])) {
        continue;
    }

    $savedBondUnit = trim((string)($poItems[$itemKey]['bond_unit_name'] ?? ''));
    $defaultBondUnit = trim((string)($reqItem['_effective_unit'] ?? ''));
    if ($savedBondUnit !== '' && strcasecmp($savedBondUnit, $defaultBondUnit) !== 0) {
        $hasDifferentUnitSelection = true;
        break;
    }
}

// Load master_items HS code map (item_code => hs_code) for auto-fill
$masterItemsHsMap = [];
if (tableExists($conn, 'master_items')) {
    $miRes = $conn->query("SELECT item_code, hs_code FROM master_items WHERE hs_code IS NOT NULL AND hs_code != ''");
    if ($miRes) { while ($r = $miRes->fetch_assoc()) { $masterItemsHsMap[$r['item_code']] = $r['hs_code']; } }
}

// Load imported HS codes. Users can only select from this table.
$hsCodes = [];
if (tableExists($conn, 'hs_codes')) {
    $hsRes = $conn->query("
        SELECT id, code, description
        FROM hs_codes
        WHERE TRIM(code) != ''
          AND UPPER(TRIM(description)) NOT IN ('TOTAL', 'TOTAL =')
          AND NOT (TRIM(code) = '-' AND UPPER(TRIM(description)) LIKE 'TOTAL%')
        ORDER BY id ASC
    ");
    if ($hsRes) { while ($r = $hsRes->fetch_assoc()) { $hsCodes[] = $r; } }
}

// Units and Lien Banks (optional master tables)
$units = [];
$divisionUnits = [];
$lienBanks = [];
$unitBankMap = [];

if ($hasDivisionInfo) {
    $duRes = $conn->query("
        SELECT id, TRIM(division_name) as division_name, TRIM(COALESCE(division_full_name, '')) as division_full_name
        FROM division_info
        WHERE division_name IS NOT NULL
          AND TRIM(division_name) != ''
        ORDER BY TRIM(division_name) ASC
    ");
    if ($duRes) {
        while ($row = $duRes->fetch_assoc()) {
            $row['division_name'] = normalizeDropdownText($row['division_name'] ?? '');
            $row['division_full_name'] = normalizeDropdownText($row['division_full_name'] ?? '');
            if ($row['division_name'] === '') {
                continue;
            }
            $divisionUnits[] = $row;
        }
    }
}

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
    .unit-form-group { grid-column: span 2; min-width: 360px; }
    .unit-form-group select { min-width: 360px; }
    
    .btn { background: #3498db; color: white; padding: 12px 30px; border: none; border-radius: 5px; cursor: pointer; font-size: 16px; }
    .btn:hover { background: #2980b9; }
    .btn-success { background: #27ae60; }
    .btn-success:hover { background: #219a52; }
    .btn-secondary { background: #95a5a6; }
    
    .req-info { background: #e8f4fd; padding: 15px; border-radius: 5px; margin-bottom: 15px; border-left: 4px solid #3498db; }
    .org-picker-box { background: #fff3cd; padding: 15px; border-radius: 5px; border-left: 4px solid #ffc107; }
    .org-picker-box strong { display: block; margin-bottom: 10px; color: #856404; font-size: 13px; }
    .org-picker-box select { width: 100%; padding: 9px 10px; border: 1px solid #ddd; border-radius: 5px; margin-bottom: 10px; font-size: 13px; }
    .org-picker-box .btn-org-picker-confirm { padding: 8px 16px; background: #28a745; color: #fff; border: none; border-radius: 5px; cursor: pointer; font-size: 13px; }
    .req-info p { margin: 5px 0; }
    .req-search-input {
        width: 100%;
        padding: 9px 10px;
        border: 1px solid #ddd;
        border-radius: 5px;
        font-size: 13px;
        box-sizing: border-box;
        margin-bottom: 8px;
        background: #fff;
    }
    .req-number-search {
        display: grid;
        grid-template-columns: minmax(180px, 1fr) auto;
        gap: 10px;
        align-items: center;
    }
    .req-number-search input {
        width: 100%;
        padding: 11px 12px;
        border: 1px solid #ddd;
        border-radius: 5px;
        font-size: 14px;
        box-sizing: border-box;
    }
    .req-number-search button {
        padding: 11px 18px;
        border: 0;
        border-radius: 5px;
        background: #3498db;
        color: #fff;
        cursor: pointer;
        font-weight: 600;
        white-space: nowrap;
    }
    .req-number-search button:hover { background: #2980b9; }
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
    .po-search-row { display: grid; grid-template-columns: minmax(220px, 1fr) auto auto; gap: 10px; margin-bottom: 12px; }
    .po-search-row input { padding: 10px 12px; border: 1px solid #ddd; border-radius: 5px; font-size: 14px; }
    .po-search-row a { display: inline-flex; align-items: center; color: #e74c3c; text-decoration: none; font-size: 13px; }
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
    .status-other { background: #d6eaf8; color: #1565c0; }
    
    .add-po-btn { display: inline-block; margin-top: 10px; padding: 10px 20px; background: #27ae60; color: white; border: none; border-radius: 5px; cursor: pointer; font-size: 14px; }
    .add-po-btn:hover { background: #219a52; }
    
    /* Items Table */
    .items-section { background: #fff; padding: 15px; border-radius: 8px; border: 2px solid #3498db; margin-bottom: 20px; overflow-x: auto; }
    .items-section h3 { margin-top: 0; color: #2c3e50; }
    .items-table { width: 100%; border-collapse: collapse; font-size: 12px; min-width: 1020px; }
    .items-table th { background: #2c3e50; color: white; padding: 9px 8px; text-align: left; white-space: nowrap; font-size: 11px; text-transform: uppercase; letter-spacing: 0.4px; }
    .items-table td { padding: 7px 8px; border: 1px solid #e0e0e0; vertical-align: middle; }
    .items-table tbody tr:nth-child(even) { background: #f8f9fa; }
    .items-table tbody tr:hover { background: #eef6ff; }
    .items-table input[type="checkbox"] { width: 16px; height: 16px; cursor: pointer; }
    .items-table input[type="number"],
    .items-table input[type="text"],
    .items-table select { width: 100%; padding: 5px 7px; border: 1px solid #ccc; border-radius: 4px; font-size: 12px; box-sizing: border-box; }
    .items-table input[type="number"]:focus,
    .items-table input[type="text"]:focus,
    .items-table select:focus { border-color: #3498db; outline: none; background: #fff; }
    .items-table .qty-input { width: 80px; text-align: right; }
    .items-table .price-input { width: 100px; text-align: right; }
    .items-table .hs-select { min-width: 210px; }
    .items-table .unit-input { min-width: 85px; }
    .items-table .decl-input { min-width: 170px; }
    .different-unit-toggle {
        display: flex;
        align-items: center;
        gap: 12px;
        margin: 0 0 14px 0;
        padding: 12px 14px;
        border: 1px solid #d6e4f0;
        border-radius: 8px;
        background: #f7fbff;
    }
    .different-unit-toggle label {
        font-weight: 600;
        color: #2c3e50;
    }
    .different-unit-toggle select {
        width: 90px;
        padding: 6px 8px;
        border: 1px solid #b8c7d6;
        border-radius: 5px;
        background: #fff;
    }
    .different-unit-note {
        color: #6b7b8c;
        font-size: 12px;
    }
    .hs-cell {
        display: grid;
        grid-template-columns: minmax(210px, 1fr) auto;
        gap: 6px;
        align-items: center;
    }
    .hs-create-btn {
        width: 32px;
        height: 30px;
        border: 0;
        border-radius: 5px;
        background: #1abc9c;
        color: #fff;
        cursor: pointer;
        font-weight: 700;
        line-height: 1;
    }
    .hs-create-btn:hover { background: #16a085; }
    .hs-create-btn:disabled {
        background: #bdc3c7;
        cursor: not-allowed;
    }
    /* Truncate long item codes */
    .item-code-cell { max-width: 130px; }
    .item-code-text { display: block; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 120px; font-family: monospace; font-size: 11px; color: #555; cursor: default; }
    .row-selected { background: #d4edda !important; }
    .row-selected:hover { background: #c3e6cb !important; }
    .row-disabled td { opacity: 0.55; }

    /* Requisition label in items table */
    .req-tag {
        display: inline-block;
        background: #6c757d;
        color: white;
        padding: 1px 6px;
        border-radius: 3px;
        font-size: 9px;
        margin-top: 3px;
        font-weight: 600;
        letter-spacing: 0.3px;
    }
    
    .total-row { background: #2c3e50 !important; color: white; font-weight: bold; }
    .total-row td { border-color: #2c3e50; }

    .locked-banner { background: #f8d7da; border: 2px solid #dc3545; border-radius: 8px; padding: 15px; margin-bottom: 20px; text-align: center; }
    .locked-banner h4 { margin: 0 0 5px 0; color: #721c24; }
    .locked-banner p { margin: 0; color: #721c24; font-size: 13px; }
    .approval-update-panel { background: #fff8e1; border: 2px solid #f39c12; border-radius: 8px; padding: 16px; margin-bottom: 20px; }
    .approval-update-panel h4 { margin: 0 0 10px 0; color: #7d4f00; }
    .approval-update-panel .approval-row { display: flex; gap: 12px; align-items: end; flex-wrap: wrap; }
    .approval-update-panel .form-group { margin-bottom: 0; min-width: 220px; }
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
    .hs-modal-overlay {
        position: fixed;
        inset: 0;
        background: rgba(0,0,0,0.55);
        z-index: 2000;
        display: none;
        align-items: center;
        justify-content: center;
        padding: 20px;
    }
    .hs-modal-overlay.show { display: flex; }
    .hs-modal {
        width: min(520px, 100%);
        background: #fff;
        border-radius: 8px;
        box-shadow: 0 18px 50px rgba(0,0,0,0.25);
        overflow: hidden;
    }
    .hs-modal-header {
        background: #2c3e50;
        color: #fff;
        padding: 16px 18px;
        display: flex;
        align-items: center;
        justify-content: space-between;
    }
    .hs-modal-header h3 { margin: 0; font-size: 18px; }
    .hs-modal-close {
        border: 0;
        background: rgba(255,255,255,0.18);
        color: #fff;
        width: 30px;
        height: 30px;
        border-radius: 50%;
        cursor: pointer;
        font-size: 18px;
    }
    .hs-modal-body { padding: 18px; }
    .hs-modal-field { margin-bottom: 13px; }
    .hs-modal-field label {
        display: block;
        margin-bottom: 5px;
        font-weight: 600;
        font-size: 13px;
        color: #34495e;
    }
    .hs-modal-field input,
    .hs-modal-field textarea {
        width: 100%;
        box-sizing: border-box;
        border: 1px solid #d8dee6;
        border-radius: 6px;
        padding: 10px 11px;
        font-size: 14px;
        font-family: inherit;
    }
    .hs-modal-actions {
        display: flex;
        gap: 10px;
        justify-content: flex-end;
        padding-top: 5px;
    }
    .hs-modal-message {
        display: none;
        margin-bottom: 12px;
        padding: 10px 12px;
        border-radius: 6px;
        font-size: 13px;
    }
    .hs-modal-message.error { display: block; background: #f8d7da; color: #721c24; }
    .hs-modal-message.success { display: block; background: #d4edda; color: #155724; }
    .po-import-panel {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 14px;
        padding: 14px;
        margin-bottom: 16px;
        border: 1px solid #d8dee6;
        border-radius: 6px;
        background: #f8fafc;
    }
    .po-import-panel strong {
        display: block;
        margin-bottom: 3px;
        color: #2c3e50;
    }
    .po-import-panel small {
        display: block;
        color: #7f8c8d;
        line-height: 1.35;
    }
    .po-import-actions {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
        justify-content: flex-end;
    }
    .po-import-status {
        display: block;
        min-width: 100%;
        font-size: 12px;
        color: #7f8c8d;
        text-align: right;
    }
    .po-import-status.success { color: #1e7e34; }
    .po-import-status.error { color: #c0392b; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>📦 Purchase Department - PI/PO</h1>
        <p style="color: #7f8c8d; margin-bottom: 20px;">Select items from <strong>multiple requisitions</strong> and create Purchase Order</p>
        
        <?php if ($message): ?>
            <div class="alert <?php echo $messageType; ?>"><?php echo htmlspecialchars($message); ?></div>
            <script>alert(<?php echo json_encode($message); ?>);</script>
        <?php endif; ?>

        <div class="form-section">
            <h3>Existing POs</h3>
            <form method="GET" class="po-search-row">
                <input type="text" name="po_search" value="<?php echo htmlspecialchars($poSearch); ?>" placeholder="Search existing PO, PI, supplier, or linked requisition...">
                <button type="submit" class="btn">Search</button>
                <?php if ($poSearch !== ''): ?><a href="02-purchase-pi-po.php">Clear</a><?php endif; ?>
            </form>
            <?php if ($poSearch !== ''): ?>
            <div class="po-list">
                <?php if (empty($existingPOs)): ?>
                    <p style="color:#7f8c8d; margin:0;">No existing POs found.</p>
                <?php else: ?>
                    <?php foreach ($existingPOs as $po):
                        $poStatus = trim($po['status'] ?? 'pending');
                        $statusClass = in_array($poStatus, ['in_progress', 'pending', 'completed'], true) ? $poStatus : 'other';
                        $isActivePo = intval($selectedPoId) === intval($po['id']);
                    ?>
                    <div class="po-item <?php echo $isActivePo ? 'active' : ''; ?> <?php echo $poStatus !== 'in_progress' ? 'po-item-locked' : ''; ?>" onclick="selectPO(<?php echo intval($po['id']); ?>)">
                        <div class="po-item-info">
                            <strong><?php echo htmlspecialchars($po['po_no'] ?: 'PO #' . $po['id']); ?></strong>
                            <small>
                                Req: <?php echo htmlspecialchars($po['req_no'] ?: '-'); ?> |
                                PI: <?php echo htmlspecialchars($po['pi_number'] ?: '-'); ?> |
                                Supplier: <?php echo htmlspecialchars($po['supplier_name'] ?: '-'); ?>
                            </small>
                            <small>
                                Items: <?php echo intval($po['item_count']); ?> |
                                PO Date: <?php echo !empty($po['po_date']) ? date('d M Y', strtotime($po['po_date'])) : '-'; ?> |
                                Approval: <?php echo !empty($po['po_approval_date']) ? date('d M Y', strtotime($po['po_approval_date'])) : '-'; ?>
                            </small>
                        </div>
                        <span class="po-item-status status-<?php echo $statusClass; ?>"><?php echo htmlspecialchars(ucfirst(str_replace('_', ' ', $poStatus ?: 'pending'))); ?></span>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
            <?php else: ?>
            <p style="color:#7f8c8d; margin:12px 0 0;">Existing POs are hidden by default. Use search to find a specific PO.</p>
            <?php endif; ?>
        </div>

        <!-- Requisition Selection - Multiple -->
        <?php if (!$isLocked): ?>
        <div class="form-section">
            <h3>1️⃣ Select Requisition(s)</h3>
            <p style="color: #7f8c8d; margin-bottom: 15px;">You can add multiple requisitions to create a single PO</p>
            
            <div id="requisitionSelectors">
                <?php if (empty($selectedReqIds)): ?>
                <!-- First requisition selector (default) -->
                <div class="req-selector-container" data-index="1">
                    <span class="req-badge">Requisition 1</span>
                    <div class="form-group" style="margin-bottom: 0; margin-top: 10px;">
                        <div class="req-number-search">
                            <input type="text" class="req-no-input" placeholder="Search requisition number to create PO" onkeydown="if(event.key === 'Enter'){ event.preventDefault(); searchRequisitionNumber(this); }">
                            <button type="button" onclick="searchRequisitionNumber(this)">Search</button>
                        </div>
                        <input type="hidden" class="req-dropdown" value="">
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
                        <div class="req-number-search">
                            <input type="text" class="req-no-input" value="<?php echo htmlspecialchars($reqData['req_no'] ?? ''); ?>" placeholder="Search requisition number to create PO" onkeydown="if(event.key === 'Enter'){ event.preventDefault(); searchRequisitionNumber(this); }">
                            <button type="button" onclick="searchRequisitionNumber(this)">Search</button>
                        </div>
                        <input type="hidden" class="req-dropdown" value="<?php echo $reqId; ?>">
                    </div>
                    <?php if ($reqData): ?>
                    <div class="req-info" style="margin-top: 10px; margin-bottom: 0;">
                        <strong>Req No:</strong> <?php echo htmlspecialchars($reqData['req_no']); ?> | 
                        <strong>Unit:</strong> <?php echo htmlspecialchars($reqData['effective_unit'] ?? ($reqData['division_name'] ?? '')); ?> |
                        <strong>Department:</strong> <?php echo htmlspecialchars($reqData['department']); ?> | 
                        <strong>Buyer:</strong> <?php echo htmlspecialchars($reqData['buyer']); ?>
                        <?php
                        $reqRemainingQty = 0;
                        foreach ($allReqItems as $reqItem) {
                            if (intval($reqItem['_requisition_id'] ?? 0) === intval($reqId)) {
                                $reqRemainingQty += floatval($reqItem['_available_qty'] ?? 0);
                            }
                        }
                        ?>
                        | <strong>Remaining Qty:</strong> <?php echo number_format($reqRemainingQty, 2); ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
                <?php endif; ?>
            </div>
            
            <button type="button" class="btn-add-requisition" onclick="addRequisitionSelector()">
                ➕ Add Another Requisition
            </button>
            
        </div>
        <?php endif; ?>

        <?php if (!empty($allReqItems)): ?>
        <?php if ($isLocked): ?>
        <div class="locked-banner">
            <h4>🔒 This PO is Locked</h4>
            <p>This PO has already been processed (Status: <?php echo ucfirst(str_replace('_', ' ', $selectedPO['status'])); ?>). Only PO Approval Date can be updated here.</p>
        </div>
        <form method="POST" class="approval-update-panel">
            <input type="hidden" name="po_id" value="<?php echo $selectedPoId; ?>">
            <h4>Update PO Approval Date</h4>
            <div class="approval-row">
                <div class="form-group">
                    <label>PO Approval Date *</label>
                    <input type="date" name="po_approval_date" value="<?php echo $selectedPO['po_approval_date'] ?? ''; ?>" required>
                </div>
                <button type="submit" name="update_po_approval_date" class="btn btn-success">Update</button>
            </div>
        </form>
        <?php else: ?>
        <!-- PO Form -->
        <form method="POST" action="" id="poForm">
            <input type="hidden" name="po_id" id="po_id" value="<?php echo $selectedPoId; ?>">
            <input type="hidden" name="save_po" value="1">
            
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
                <div class="po-import-panel">
                    <div>
                        <strong>Import PO CSV/TSV</strong>
                        <small>Matches by item code and fills Order Qty, Unit Price, PO Number, Supplier, and Currency when those columns exist.</small>
                    </div>
                    <div class="po-import-actions">
                        <input type="file" id="po_import_file" accept=".csv,.tsv,.txt,text/csv,text/tab-separated-values">
                        <button type="button" class="btn" onclick="importPoFile()">Import</button>
                        <span id="poImportStatus" class="po-import-status"></span>
                    </div>
                </div>
                <div class="different-unit-toggle">
                    <label for="different_unit_mode">Do you want to select HS code from different unit?</label>
                    <select name="different_unit_mode" id="different_unit_mode" onchange="toggleDifferentUnitMode()">
                        <option value="no" <?php echo !$hasDifferentUnitSelection ? 'selected' : ''; ?>>No</option>
                        <option value="yes" <?php echo $hasDifferentUnitSelection ? 'selected' : ''; ?>>Yes</option>
                    </select>
                    <span class="different-unit-note">If Yes, Bond matching will use org unit like NTTML, TFL, ZZAL for that PO item.</span>
                </div>
                
                <table class="items-table">
                    <thead>
                        <tr>
                            <th style="width:36px; text-align:center;">#</th>
                            <th style="width:130px;">Item Code</th>
                            <th>Item Name</th>
                            <th style="width:220px;">HS Code</th>
                            <th style="width:140px; <?php echo !$hasDifferentUnitSelection ? 'display:none;' : ''; ?>" class="different-unit-col">Org Unit</th>
                            <th style="width:180px;">Declaration</th>
                            <th style="width:85px; text-align:right;">Req. Qty</th>
                            <th style="width:90px; text-align:right;">Submitted Qty</th>
                            <th style="width:90px; text-align:right;">Remaining Qty</th>
                            <th style="width:85px; text-align:right;">Order Qty</th>
                            <th style="width:115px; text-align:right;">Unit Price (<span class="currency-label">USD</span>)</th>
                            <th style="width:120px; text-align:right;">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($allReqItems as $rowIdx => $item):
                            $itemKey = $item['_requisition_id'] . '_' . $item['id'];
                            $isSelected = isset($poItems[$itemKey]);
                            $poItem = $isSelected ? $poItems[$itemKey] : null;
                            $orderedQty = $poItem['ordered_qty'] ?? ($item['_available_qty'] ?? $item['required_qty']);
                            $unitPrice = $poItem['unit_price'] ?? 0;
                            $totalAmount = $orderedQty * $unitPrice;
                            $hsCodeVal = $poItem['hs_code'] ?? ($masterItemsHsMap[$item['item_code']] ?? '');
                            $itemBondUnitVal = $poItem['bond_unit_name'] ?? ($item['_effective_unit'] ?? '');
                            $declarationVal = $poItem['declaration'] ?? '';
                            $submittedQty = floatval($item['_submitted_qty'] ?? 0);
                            $remainingQty = floatval($item['_remaining_qty'] ?? 0);
                            $availableQty = floatval($item['_available_qty'] ?? 0);
                            $selectedHsRef = '';
                            foreach ($hsCodes as $hc) {
                                if ($hsCodeVal !== '' && $hc['code'] === $hsCodeVal) {
                                    if ($declarationVal === '' || trim($declarationVal) === trim($hc['description'] ?? '')) {
                                        $selectedHsRef = $hc['id'];
                                        if ($declarationVal === '') {
                                            $declarationVal = $hc['description'] ?? '';
                                        }
                                        break;
                                    }
                                    if ($selectedHsRef === '') {
                                        $selectedHsRef = $hc['id'];
                                    }
                                }
                            }
                        ?>
                        <tr class="<?php echo $isSelected ? 'row-selected' : ''; ?>" id="row_<?php echo $itemKey; ?>" data-item-code="<?php echo htmlspecialchars($item['item_code']); ?>">
                            <td style="text-align:center; color:#999; font-size:11px;">
                                <input type="checkbox" name="items[<?php echo $itemKey; ?>][selected]" value="1"
                                       <?php echo $isSelected ? 'checked' : ''; ?>
                                       onchange="toggleRow('<?php echo $itemKey; ?>')"
                                       style="display:block; margin:0 auto 3px auto;">
                                <span><?php echo $rowIdx + 1; ?></span>
                            </td>
                            <td class="item-code-cell">
                                <span class="item-code-text" title="<?php echo htmlspecialchars($item['item_code']); ?>">
                                    <?php echo htmlspecialchars($item['item_code']); ?>
                                </span>
                                <span class="req-tag">REQ: <?php echo htmlspecialchars($item['_req_no']); ?></span>
                            </td>
                            <td style="font-size:12px;"><?php echo htmlspecialchars($item['item_name']); ?></td>
                            <td>
                                <div class="hs-cell">
                                <input type="hidden" name="items[<?php echo $itemKey; ?>][hs_code]"
                                       value="<?php echo htmlspecialchars($hsCodeVal); ?>" class="hs-hidden">
                                <select name="items[<?php echo $itemKey; ?>][hs_code_ref]"
                                        class="hs-select"
                                        onchange="applyHsSelection(this)"
                                        <?php echo !$isSelected ? 'disabled' : ''; ?>>
                                    <option value="">Select HS Code</option>
                                    <?php foreach ($hsCodes as $hc): ?>
                                        <option value="<?php echo intval($hc['id']); ?>"
                                                data-code="<?php echo htmlspecialchars($hc['code']); ?>"
                                                data-description="<?php echo htmlspecialchars($hc['description'] ?? ''); ?>"
                                                <?php echo strval($selectedHsRef) === strval($hc['id']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($hc['code']); ?> - <?php echo htmlspecialchars($hc['description'] ?? ''); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <button type="button" class="hs-create-btn" onclick="openHsModal(this)" title="Create HS Code and Declaration" <?php echo !$isSelected ? 'disabled' : ''; ?>>+</button>
                                </div>
                            </td>
                            <td class="different-unit-col" style="<?php echo !$hasDifferentUnitSelection ? 'display:none;' : ''; ?>">
                                <input type="hidden" name="items[<?php echo $itemKey; ?>][default_bond_unit_name]"
                                       value="<?php echo htmlspecialchars($item['_effective_unit'] ?? ($item['division_name'] ?? 'NTTML')); ?>">
                                <?php
                                $hasCurrentOrgUnitOption = false;
                                foreach ($divisionUnits as $du) {
                                    $orgUnitCheck = trim($du['division_name'] ?? '');
                                    if ($orgUnitCheck !== '' && strcasecmp($itemBondUnitVal, $orgUnitCheck) === 0) {
                                        $hasCurrentOrgUnitOption = true;
                                        break;
                                    }
                                }
                                ?>
                                <select name="items[<?php echo $itemKey; ?>][bond_unit_name]"
                                       class="unit-input different-unit-input"
                                       data-default-unit="<?php echo htmlspecialchars($item['_effective_unit'] ?? ''); ?>"
                                       <?php echo (!$isSelected || !$hasDifferentUnitSelection) ? 'disabled' : ''; ?>>
                                    <option value="">Select Org Unit</option>
                                    <?php if (!$hasCurrentOrgUnitOption && trim($itemBondUnitVal) !== ''): ?>
                                        <option value="<?php echo htmlspecialchars($itemBondUnitVal); ?>" selected>
                                            <?php echo htmlspecialchars($itemBondUnitVal); ?>
                                        </option>
                                    <?php endif; ?>
                                    <?php foreach ($divisionUnits as $du): ?>
                                        <?php $orgUnit = trim($du['division_name'] ?? ''); if ($orgUnit === '') { continue; } ?>
                                        <option value="<?php echo htmlspecialchars($orgUnit); ?>"
                                                <?php echo strcasecmp($itemBondUnitVal, $orgUnit) === 0 ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($orgUnit); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td>
                                <input type="text" name="items[<?php echo $itemKey; ?>][declaration]"
                                       value="<?php echo htmlspecialchars($declarationVal); ?>"
                                       class="decl-input" placeholder="Declaration"
                                       <?php echo !$isSelected ? 'disabled' : ''; ?>>
                            </td>
                            <td style="text-align:right; font-weight:600; white-space:nowrap;">
                                <?php echo number_format($item['required_qty'], 2); ?>
                            </td>
                            <td style="text-align:right; font-weight:600; white-space:nowrap; color:#7f8c8d;">
                                <?php echo number_format($submittedQty, 2); ?>
                            </td>
                            <td style="text-align:right; font-weight:600; white-space:nowrap; color:<?php echo $remainingQty > 0.00001 ? '#27ae60' : '#e74c3c'; ?>;">
                                <?php echo number_format($remainingQty, 2); ?>
                            </td>
                            <td>
                                <input type="number" name="items[<?php echo $itemKey; ?>][ordered_qty]"
                                       value="<?php echo $orderedQty; ?>" class="qty-input" step="0.01" min="0"
                                       <?php echo !$isSelected ? 'disabled' : ''; ?>
                                       onchange="calcAmount('<?php echo $itemKey; ?>')" onkeyup="calcAmount('<?php echo $itemKey; ?>')">
                            </td>
                            <td>
                                <input type="number" name="items[<?php echo $itemKey; ?>][unit_price]"
                                       value="<?php echo $unitPrice; ?>" class="price-input" step="any" min="0"
                                       <?php echo !$isSelected ? 'disabled' : ''; ?>
                                       onchange="calcAmount('<?php echo $itemKey; ?>')" onkeyup="calcAmount('<?php echo $itemKey; ?>')">
                            </td>
                            <td style="text-align:right; font-weight:600; white-space:nowrap;" id="amount_<?php echo $itemKey; ?>">
                                <?php echo number_format($totalAmount, 5); ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr class="total-row">
                            <td colspan="11" style="text-align:right; padding:10px 8px;">Grand Total:</td>
                            <td style="text-align:right; padding:10px 8px; white-space:nowrap;" id="grandTotal">0.00000</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            
            <!-- PO/PI Details -->
            <div class="form-section">
                <h3>3️⃣ PO / PI Details</h3>

                <!-- Bond Type — full-width prominent selector -->
                <?php $savedBondType = $selectedPO['bond_type'] ?? 'bond'; ?>
                <div style="display:flex; gap:12px; margin-bottom:20px;">
                    <label style="flex:1; cursor:pointer;">
                        <input type="radio" name="bond_type" value="bond"
                               <?php echo $savedBondType === 'bond' ? 'checked' : ''; ?>
                               style="display:none;" onchange="updateBondType('bond')">
                        <div class="bond-type-card <?php echo $savedBondType === 'bond' ? 'active' : ''; ?>" id="card_bond"
                             style="border:2px solid <?php echo $savedBondType === 'bond' ? '#27ae60' : '#ddd'; ?>; border-radius:8px; padding:14px 18px; text-align:center; background:<?php echo $savedBondType === 'bond' ? '#f0fff4' : '#fff'; ?>; transition:all 0.2s;">
                            <div style="font-size:22px; margin-bottom:4px;">🔒</div>
                            <strong style="color:#27ae60;">Bond</strong>
                            <small style="display:block; color:#7f8c8d; margin-top:4px; font-size:11px;">Goes through bond dept (step 2.5), quota deduction, HS code matching</small>
                        </div>
                    </label>
                    <label style="flex:1; cursor:pointer;">
                        <input type="radio" name="bond_type" value="no_bond"
                               <?php echo $savedBondType === 'no_bond' ? 'checked' : ''; ?>
                               style="display:none;" onchange="updateBondType('no_bond')">
                        <div class="bond-type-card <?php echo $savedBondType === 'no_bond' ? 'active' : ''; ?>" id="card_no_bond"
                             style="border:2px solid <?php echo $savedBondType === 'no_bond' ? '#e74c3c' : '#ddd'; ?>; border-radius:8px; padding:14px 18px; text-align:center; background:<?php echo $savedBondType === 'no_bond' ? '#fff5f5' : '#fff'; ?>; transition:all 0.2s;">
                            <div style="font-size:22px; margin-bottom:4px;">🔓</div>
                            <strong style="color:#e74c3c;">No Bond</strong>
                            <small style="display:block; color:#7f8c8d; margin-top:4px; font-size:11px;">Skips bond dept entirely — no step 2.5, no quota match, no bond clearing</small>
                        </div>
                    </label>
                </div>

                <div class="form-grid">
                    <?php if ($hasPoUnitId): ?>
                    <?php
                    $currentUnitName = '';
                    if (!empty($selectedPO['unit_id'])) {
                        $selectedUnitDbName = '';
                        foreach ($units as $unitRow) {
                            if (intval($unitRow['id'] ?? 0) === intval($selectedPO['unit_id'])) {
                                $selectedUnitDbName = trim($unitRow['name'] ?? '');
                                break;
                            }
                        }
                        foreach ($divisionUnits as $du) {
                            $shortName = trim($du['division_name'] ?? '');
                            $fullName = trim($du['division_full_name'] ?? '');
                            $fallbackFullName = trim($unitFullNameFallbacks[$shortName] ?? '');
                            $possibleNames = array_filter([
                                $shortName,
                                $fullName,
                                $fallbackFullName,
                                $fullName !== '' && $shortName !== '' ? $fullName . ' (' . $shortName . ')' : '',
                                $fallbackFullName !== '' && $shortName !== '' ? $fallbackFullName . ' (' . $shortName . ')' : '',
                            ]);
                            if ($selectedUnitDbName !== '' && in_array($selectedUnitDbName, $possibleNames, true)) {
                                $currentUnitName = $shortName;
                                break;
                            }
                        }
                    }
                    ?>
                    <div class="form-group unit-form-group">
                        <label>Unit</label>
                        <select name="unit_name">
                            <option value="">Select Unit</option>
                            <?php foreach ($divisionUnits as $du): ?>
                                <?php
                                $unitShortName = trim($du['division_name'] ?? '');
                                if ($unitShortName === '') { continue; }
                                $unitFullName = trim($du['division_full_name'] ?? '');
                                $unitFullName = $unitFullNameFallbacks[$unitShortName] ?? $unitFullName;
                                $unitLabel = $unitFullName !== '' ? $unitFullName . ' (' . $unitShortName . ')' : $unitShortName;
                                ?>
                                <option value="<?php echo htmlspecialchars($du['division_name']); ?>"
                                        <?php echo $currentUnitName === $du['division_name'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($unitLabel); ?>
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
                        <label>Purchase Type</label>
                        <select name="purchase_type" id="purchase_type">
                            <option value="import" <?php echo (($selectedPO['import_type'] ?? '') !== 'local') ? 'selected' : ''; ?>>Import</option>
                            <option value="local" <?php echo (($selectedPO['import_type'] ?? '') === 'local') ? 'selected' : ''; ?>>Local</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Currency</label>
                        <select name="currency" id="currency" onchange="updateCurrencyDisplay(this.value)">
                            <?php
                            $currencies = [
                                'USD' => 'USD — US Dollar ($)',
                                'EUR' => 'EUR — Euro (€)',
                                'GBP' => 'GBP — British Pound (£)',
                                'CNY' => 'CNY — Chinese Yuan (¥)',
                                'JPY' => 'JPY — Japanese Yen (¥)',
                                'SGD' => 'SGD — Singapore Dollar (S$)',
                                'BDT' => 'BDT — Bangladeshi Taka (৳)',
                                'INR' => 'INR — Indian Rupee (₹)',
                            ];
                            $savedCurrency = $selectedPO['currency'] ?? 'USD';
                            foreach ($currencies as $code => $label):
                            ?>
                            <option value="<?php echo $code; ?>" <?php echo ($savedCurrency === $code) ? 'selected' : ''; ?>>
                                <?php echo $label; ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>PO Number *</label>
                        <input type="text" id="po_no" name="po_no" value="<?php echo htmlspecialchars($selectedPO['po_no'] ?? ''); ?>">
                    </div>
                    <div class="form-group">
                        <label>PO Date</label>
                        <input type="date" name="po_date" value="<?php echo $selectedPO['po_date'] ?? ''; ?>">
                    </div>
                    <div class="form-group">
                        <label>PO Approval Date *</label>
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

            <!-- Action Buttons -->
            <div style="display: flex; gap: 15px; margin-top: 20px;">
                <button type="submit" name="save_po" class="btn btn-success" id="submit_btn">
                    💾 <?php echo $selectedPoId > 0 ? 'Update PO' : 'Create PO'; ?>
                </button>
                <?php if ($selectedPoId > 0): ?>
                <a href="2.5-bond-processing.php?po_id=<?php echo $selectedPoId; ?>" id="bond_next_btn" class="btn" style="text-decoration: none; <?php echo (($selectedPO['bond_type'] ?? 'bond') === 'no_bond') ? 'display:none;' : ''; ?>">
                    Next: Bond Processing →
                </a>
                <?php endif; ?>
            </div>
        </form>
        <?php endif; ?>
        <?php elseif (!empty($selectedReqIds)): ?>
        <div class="alert error">No remaining items found for the selected requisition(s). Fully submitted requisitions are hidden from Step 2.</div>
        <?php else: ?>
        <div class="alert" style="background: #e8f4fd; color: #2c3e50; border: 1px solid #3498db;">
            <strong>👆 Select a requisition above</strong> to view and select items for your Purchase Order.
        </div>
        <?php endif; ?>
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
                <button type="button" class="btn btn-secondary" onclick="closeHsModal()">Cancel</button>
                <button type="button" class="btn btn-success" id="saveHsCodeBtn" onclick="saveNewHsCode()">Create</button>
            </div>
        </div>
    </div>
</div>

<?php include 'includes/footer.php'; ?>

<script>
// Store requisitions data for JS
const requisitionsData = <?php echo json_encode($requisitions); ?>;
const unitBankMap = <?php echo json_encode($unitBankMap); ?>;
const allLienBanks = <?php echo json_encode($lienBanks); ?>;
let selectorCount = <?php echo max(1, count($selectedReqIds)); ?>;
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

    const currentCode = hsModalRow.querySelector('.hs-hidden')?.value || '';
    const currentDeclaration = hsModalRow.querySelector('.decl-input')?.value || '';

    document.getElementById('newHsCode').value = currentCode;
    document.getElementById('newHsDeclaration').value = currentDeclaration;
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
    const id = String(hs.id);
    let option = Array.from(selectEl.options).find(opt => opt.value === id);

    if (!option) {
        option = document.createElement('option');
        option.value = id;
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
        const response = await fetch('02-purchase-pi-po.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: body.toString()
        });
        const result = await response.json();

        if (!result.success) {
            setHsModalMessage(result.message || 'Unable to create HS code.', 'error');
            return;
        }

        document.querySelectorAll('.hs-select').forEach(selectEl => upsertHsOption(selectEl, result));

        const rowSelect = hsModalRow.querySelector('.hs-select');
        const hiddenCode = hsModalRow.querySelector('.hs-hidden');
        const declaration = hsModalRow.querySelector('.decl-input');
        if (rowSelect) rowSelect.value = String(result.id);
        if (hiddenCode) hiddenCode.value = result.code;
        if (declaration) declaration.value = result.description;

        setHsModalMessage(result.message || 'HS code created.', 'success');
        setTimeout(closeHsModal, 450);
    } catch (error) {
        setHsModalMessage('Unable to create HS code. Please try again.', 'error');
    } finally {
        saveBtn.disabled = false;
        saveBtn.textContent = 'Create';
    }
}

function setPoImportStatus(message, type) {
    const status = document.getElementById('poImportStatus');
    if (!status) return;
    status.textContent = message || '';
    status.className = 'po-import-status' + (type ? ' ' + type : '');
}

function cleanPoImportValue(value) {
    return String(value ?? '').replace(/^\uFEFF/, '').trim();
}

function normalizePoImportHeader(value) {
    return cleanPoImportValue(value)
        .toLowerCase()
        .replace(/\[[^\]]*\]/g, '')
        .replace(/[^a-z0-9]+/g, '');
}

function normalizePoItemCode(value) {
    return cleanPoImportValue(value).toUpperCase();
}

function parsePoImportNumber(value) {
    const cleaned = cleanPoImportValue(value).replace(/,/g, '');
    const number = parseFloat(cleaned);
    return Number.isFinite(number) ? number : 0;
}

function detectPoImportDelimiter(text) {
    const firstLine = text.split(/\r?\n/).find(line => line.trim() !== '') || '';
    const tabCount = (firstLine.match(/\t/g) || []).length;
    const commaCount = (firstLine.match(/,/g) || []).length;
    return tabCount >= commaCount ? '\t' : ',';
}

function parsePoDelimitedRows(text, delimiter) {
    const rows = [];
    let row = [];
    let cell = '';
    let inQuotes = false;

    for (let i = 0; i < text.length; i++) {
        const char = text[i];
        const next = text[i + 1];

        if (char === '"') {
            if (inQuotes && next === '"') {
                cell += '"';
                i++;
            } else {
                inQuotes = !inQuotes;
            }
            continue;
        }

        if (char === delimiter && !inQuotes) {
            row.push(cell);
            cell = '';
            continue;
        }

        if ((char === '\n' || char === '\r') && !inQuotes) {
            if (char === '\r' && next === '\n') {
                i++;
            }
            row.push(cell);
            if (row.some(value => cleanPoImportValue(value) !== '')) {
                rows.push(row);
            }
            row = [];
            cell = '';
            continue;
        }

        cell += char;
    }

    row.push(cell);
    if (row.some(value => cleanPoImportValue(value) !== '')) {
        rows.push(row);
    }

    return rows;
}

function findPoImportColumn(headers, candidates) {
    const normalizedHeaders = headers.map(normalizePoImportHeader);
    const normalizedCandidates = candidates.map(normalizePoImportHeader);
    return normalizedHeaders.findIndex(header => normalizedCandidates.includes(header));
}

function firstPoImportValue(rows, columnIndex) {
    if (columnIndex < 0) return '';
    for (let i = 1; i < rows.length; i++) {
        const value = cleanPoImportValue(rows[i][columnIndex]);
        if (value !== '') {
            return value;
        }
    }
    return '';
}

function setPoFieldValue(selector, value) {
    const field = document.querySelector(selector);
    const cleaned = cleanPoImportValue(value);
    if (field && cleaned !== '') {
        field.value = cleaned;
    }
}

function applyPoImportRows(rows) {
    if (rows.length < 2) {
        setPoImportStatus('No data rows found in the selected file.', 'error');
        return;
    }

    const headers = rows[0];
    const itemCol = findPoImportColumn(headers, ['Item', 'Item Code', 'Item No', 'Item Number']);
    const qtyCol = findPoImportColumn(headers, ['Quantity', 'Qty', 'Order Qty', 'Ordered Qty']);
    const priceCol = findPoImportColumn(headers, ['Price', 'Unit Price', 'Rate', 'Unit Rate']);
    const amountCol = findPoImportColumn(headers, ['Amount', 'Total Amount', 'Total']);
    const poNoCol = findPoImportColumn(headers, ['Number', 'PO Number', 'PO No', 'PO Num', 'Order Number', 'Order Num']);
    const supplierCol = findPoImportColumn(headers, ['Supplier', 'Supplier Name']);
    const currencyCol = findPoImportColumn(headers, ['Currency']);

    if (itemCol < 0) {
        setPoImportStatus('Import failed: no Item or Item Code column found.', 'error');
        return;
    }

    const importedItems = new Map();
    for (let i = 1; i < rows.length; i++) {
        const row = rows[i];
        const code = normalizePoItemCode(row[itemCol]);
        if (!code) continue;

        const qty = qtyCol >= 0 ? parsePoImportNumber(row[qtyCol]) : 0;
        const amount = amountCol >= 0 ? parsePoImportNumber(row[amountCol]) : 0;
        let price = priceCol >= 0 ? parsePoImportNumber(row[priceCol]) : 0;
        if (price <= 0 && qty > 0 && amount > 0) {
            price = amount / qty;
        }

        const item = importedItems.get(code) || { qty: 0, price: 0, lines: 0 };
        item.qty += qty;
        if (price > 0) {
            item.price = price;
        }
        item.lines++;
        importedItems.set(code, item);
    }

    if (importedItems.size === 0) {
        setPoImportStatus('Import failed: no item codes found in the file.', 'error');
        return;
    }

    setPoFieldValue('#po_no', firstPoImportValue(rows, poNoCol));
    setPoFieldValue('input[name="supplier_name"]', firstPoImportValue(rows, supplierCol));

    const currencyValue = firstPoImportValue(rows, currencyCol).toUpperCase();
    const currencyField = document.getElementById('currency');
    if (currencyField && currencyValue) {
        const hasCurrency = Array.from(currencyField.options).some(option => option.value === currencyValue);
        if (hasCurrency) {
            currencyField.value = currencyValue;
            updateCurrencyDisplay(currencyValue);
        }
    }

    let matchedRows = 0;
    const matchedCodes = new Set();

    document.querySelectorAll('.items-table tbody tr[data-item-code]').forEach(row => {
        const code = normalizePoItemCode(row.dataset.itemCode);
        const imported = importedItems.get(code);
        if (!imported) return;

        const checkbox = row.querySelector('input[type="checkbox"]');
        const key = checkbox?.name?.match(/items\[([^\]]+)\]/)?.[1];
        if (checkbox && !checkbox.checked) {
            checkbox.checked = true;
            if (key) toggleRow(key);
        }

        const qtyInput = row.querySelector('.qty-input');
        const priceInput = row.querySelector('.price-input');
        if (qtyInput && imported.qty > 0) {
            qtyInput.value = imported.qty;
        }
        if (priceInput && imported.price > 0) {
            priceInput.value = imported.price;
        }

        if (key) {
            calcAmount(key);
        }
        matchedRows++;
        matchedCodes.add(code);
    });

    calcTotal();
    updateSelectedCount();

    const unmatchedCount = Array.from(importedItems.keys()).filter(code => !matchedCodes.has(code)).length;
    if (matchedRows === 0) {
        setPoImportStatus('No uploaded item codes matched the selected requisition item codes.', 'error');
        return;
    }

    let message = `Matched ${matchedRows} item row(s) from ${importedItems.size} imported item code(s). Review and save the PO.`;
    if (unmatchedCount > 0) {
        message += ` ${unmatchedCount} imported item code(s) did not match.`;
    }
    if (matchedRows > matchedCodes.size) {
        message += ' Some imported item codes matched multiple requisition rows; please review quantities.';
    }
    setPoImportStatus(message, 'success');
}

function importPoFile() {
    const input = document.getElementById('po_import_file');
    const file = input?.files?.[0];
    if (!file) {
        setPoImportStatus('Please choose a CSV or TSV file first.', 'error');
        return;
    }

    setPoImportStatus('Reading file...', '');
    const reader = new FileReader();
    reader.onload = event => {
        const text = String(event.target?.result || '');
        const delimiter = detectPoImportDelimiter(text);
        const rows = parsePoDelimitedRows(text, delimiter);
        applyPoImportRows(rows);
    };
    reader.onerror = () => {
        setPoImportStatus('Unable to read the selected file.', 'error');
    };
    reader.readAsText(file);
}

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
            data-unit="${req.effective_unit || req.division_name || ''}"
            data-dept="${req.department}"
            data-buyer="${req.buyer}"
            data-remaining-qty="${req.remaining_qty || 0}"
            ${isDisabled}>
            ${req.effective_unit || req.division_name || ''} | ${req.req_no} | ${req.department} | ${req.buyer} (${req.remaining_item_count || req.item_count} item(s), Remaining ${Number(req.remaining_qty || 0).toFixed(2)})
        </option>`;
    });
    
    const div = document.createElement('div');
    div.className = 'req-selector-container';
    div.dataset.index = selectorCount;
    div.innerHTML = `
        <span class="req-badge">Requisition ${selectorCount}</span>
        <button type="button" class="btn-remove-req" onclick="removeRequisitionSelector(this)">×</button>
        <div class="form-group" style="margin-bottom: 0; margin-top: 10px;">
            <input type="text" class="req-search-input" placeholder="Filter requisition list..." oninput="filterRequisitionOptions(this)">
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
        <strong>Unit:</strong> ${option.dataset.unit || ''} |
        <strong>Department:</strong> ${option.dataset.dept} | 
        <strong>Buyer:</strong> ${option.dataset.buyer} |
        <strong>Remaining Qty:</strong> ${Number(option.dataset.remainingQty || 0).toFixed(2)}
    `;
    infoBox.style.display = 'block';
    container.classList.add('has-items');
    
    // Redirect to load items from ALL selected requisitions
    updatePageWithSelectedRequisitions();
}

function filterRequisitionOptions(inputEl) {
    const term = inputEl.value.trim().toLowerCase();
    const selectEl = inputEl.parentElement.querySelector('.req-dropdown');
    if (!selectEl) return;

    Array.from(selectEl.options).forEach((option, index) => {
        if (index === 0) {
            option.hidden = false;
            return;
        }

        const text = option.textContent.toLowerCase();
        const matches = term === '' || text.includes(term);
        option.hidden = !matches;
    });
}

function searchRequisitionNumber(control) {
    const container = control.closest('.req-selector-container');
    const infoBox = container.querySelector('.req-info');
    const reqIdInput = container.querySelector('.req-dropdown');
    const numberInput = container.querySelector('.req-no-input');
    const term = (numberInput?.value || '').trim().toLowerCase();

    if (!term) {
        alert('Please enter a requisition number.');
        infoBox.style.display = 'none';
        container.classList.remove('has-items');
        return;
    }

    const matches = requisitionsData.filter(req => {
        const reqNo = String(req.req_no || '').trim().toLowerCase();
        const id = String(req.id || '').trim().toLowerCase();
        return reqNo === term || id === term;
    });

    if (matches.length === 0) {
        alert('No requisition found for: ' + numberInput.value.trim());
        if (reqIdInput) reqIdInput.value = '';
        infoBox.style.display = 'none';
        container.classList.remove('has-items');
        return;
    }

    if (matches.length > 1) {
        showOrgPickerForRequisition(container, matches);
        return;
    }

    applyRequisitionMatch(container, matches[0]);
}

function applyRequisitionMatch(container, match) {
    const infoBox = container.querySelector('.req-info');
    const reqIdInput = container.querySelector('.req-dropdown');

    const allSelected = getAllSelectedReqIds();
    const duplicateCount = allSelected.filter(id => String(id) === String(match.id)).length;
    if (duplicateCount > 1) {
        alert('This requisition is already selected. Please enter a different requisition number.');
        if (reqIdInput) reqIdInput.value = '';
        infoBox.style.display = 'none';
        container.classList.remove('has-items');
        return;
    }

    if (reqIdInput) reqIdInput.value = match.id;

    infoBox.innerHTML = `
        <strong>Req No:</strong> ${match.req_no || ''} |
        <strong>Unit:</strong> ${match.effective_unit || match.division_name || ''} |
        <strong>Department:</strong> ${match.department || ''} |
        <strong>Buyer:</strong> ${match.buyer || ''} |
        <strong>Remaining Qty:</strong> ${Number(match.remaining_qty || 0).toFixed(2)}
    `;
    infoBox.style.display = 'block';
    container.classList.add('has-items');
    updatePageWithSelectedRequisitions();
}

function showOrgPickerForRequisition(container, matches) {
    const infoBox = container.querySelector('.req-info');
    const optionsHtml = matches.map(m =>
        `<option value="${m.id}">${m.effective_unit || m.division_name || 'Unknown'} — ${m.department || ''} (Remaining ${Number(m.remaining_qty || 0).toFixed(2)})</option>`
    ).join('');

    infoBox.innerHTML = `
        <div class="org-picker-box">
            <strong>⚠️ Multiple requisitions found with this number across different units. Please choose one:</strong>
            <select class="org-picker-select">
                <option value="">-- Select Org/Unit --</option>
                ${optionsHtml}
            </select>
            <button type="button" class="btn-org-picker-confirm">Use Selected</button>
        </div>
    `;
    infoBox.style.display = 'block';
    container.classList.add('has-items');

    infoBox.querySelector('.btn-org-picker-confirm').addEventListener('click', () => {
        const selectedId = infoBox.querySelector('.org-picker-select').value;
        if (!selectedId) {
            alert('Please select a unit/org.');
            return;
        }
        const match = matches.find(m => String(m.id) === String(selectedId));
        if (match) applyRequisitionMatch(container, match);
    });
}

function addRequisitionSelector() {
    selectorCount++;
    const container = document.getElementById('requisitionSelectors');
    const div = document.createElement('div');
    div.className = 'req-selector-container';
    div.dataset.index = selectorCount;
    div.innerHTML = `
        <span class="req-badge">Requisition ${selectorCount}</span>
        <button type="button" class="btn-remove-req" onclick="removeRequisitionSelector(this)">x</button>
        <div class="form-group" style="margin-bottom: 0; margin-top: 10px;">
            <div class="req-number-search">
                <input type="text" class="req-no-input" placeholder="Search requisition number to create PO" onkeydown="if(event.key === 'Enter'){ event.preventDefault(); searchRequisitionNumber(this); }">
                <button type="button" onclick="searchRequisitionNumber(this)">Search</button>
            </div>
            <input type="hidden" class="req-dropdown" value="">
        </div>
        <div class="req-info" style="display: none; margin-top: 10px; margin-bottom: 0;"></div>
    `;
    container.appendChild(div);
    div.querySelector('.req-no-input')?.focus();
}

  function updatePageWithSelectedRequisitions() {
    // Get ALL selected IDs from ALL dropdowns on the page
    const reqIdsArray = getAllSelectedReqIds();
    const poId = document.getElementById('po_id')?.value || new URLSearchParams(window.location.search).get('po_id') || '';
    const params = new URLSearchParams();

    if (poId) {
        params.set('po_id', poId);
    }
    if (reqIdsArray.length > 0) {
        params.set('req_ids', reqIdsArray.join(','));
    }
    
    const query = params.toString();
    window.location.href = query ? '02-purchase-pi-po.php?' + query : '02-purchase-pi-po.php';
}

function selectPO(poId) {
    window.location.href = '02-purchase-pi-po.php?po_id=' + poId;
}

// Currency symbols map
const currencySymbols = {
    USD: '$', EUR: '€', GBP: '£', CNY: '¥', JPY: '¥',
    SGD: 'S$', BDT: '৳', INR: '₹'
};
let currentCurrencySymbol = currencySymbols[document.getElementById('currency')?.value] || '$';

function updateCurrencyDisplay(code) {
    currentCurrencySymbol = currencySymbols[code] || code;
    // Update header label
    document.querySelectorAll('.currency-label').forEach(el => el.textContent = code);
    // Refresh all row amounts
    document.querySelectorAll('.items-table tbody tr').forEach(row => {
        const cb = row.querySelector('input[type="checkbox"]');
        if (!cb) return;
        const key = cb.name.match(/items\[([^\]]+)\]/)?.[1];
        if (key) calcAmount(key);
    });
}

function applyHsSelection(selectEl) {
    const row = selectEl.closest('tr');
    if (!row) return;

    const option = selectEl.options[selectEl.selectedIndex];
    const hiddenCode = row.querySelector('.hs-hidden');
    const declaration = row.querySelector('.decl-input');
    const code = option?.dataset?.code || '';
    const description = option?.dataset?.description || '';

    if (hiddenCode) hiddenCode.value = code;
    if (declaration) declaration.value = description;
}

function toggleDifferentUnitMode() {
    const modeEl = document.getElementById('different_unit_mode');
    const enabled = modeEl && modeEl.value === 'yes';

    document.querySelectorAll('.different-unit-col').forEach(el => {
        el.style.display = enabled ? '' : 'none';
    });

    document.querySelectorAll('.different-unit-input').forEach(input => {
        const row = input.closest('tr');
        const isSelected = !!row?.querySelector('input[type="checkbox"]')?.checked;
        const defaultUnit = input.dataset.defaultUnit || '';

        if (!enabled) {
            input.disabled = true;
            input.value = defaultUnit;
        } else {
            input.disabled = !isSelected;
            if (!input.value) {
                input.value = defaultUnit;
            }
        }
    });
}

function toggleRow(key) {
    const row = document.getElementById('row_' + key);
    if (!row) return;

    const cb = row.querySelector('input[type="checkbox"]');
    const inputs = row.querySelectorAll('input[type="number"], input[type="text"], select');
    const differentUnitEnabled = document.getElementById('different_unit_mode')?.value === 'yes';

    const hsBtn = row.querySelector('.hs-create-btn');
    const unitInput = row.querySelector('.different-unit-input');
    if (cb.checked) {
        row.classList.add('row-selected');
        row.classList.remove('row-disabled');
        inputs.forEach(i => i.disabled = false);
        if (hsBtn) hsBtn.disabled = false;
        if (unitInput && !differentUnitEnabled) {
            unitInput.disabled = true;
        }
    } else {
        row.classList.remove('row-selected');
        row.classList.add('row-disabled');
        inputs.forEach(i => i.disabled = true);
        if (hsBtn) hsBtn.disabled = true;
        if (unitInput) {
            unitInput.disabled = true;
            unitInput.value = unitInput.dataset.defaultUnit || '';
        }
    }
    calcTotal();
    updateSelectedCount();
}

function calcAmount(key) {
    const row = document.getElementById('row_' + key);
    if (!row) return;

    const qtyInput = row.querySelector('.qty-input');
    const qty = parseFloat(qtyInput.value) || 0;
    const price = parseFloat(row.querySelector('.price-input').value) || 0;
    if (qtyInput) {
        qtyInput.setCustomValidity('');
    }
    const amount = qty * price;
    document.getElementById('amount_' + key).textContent = currentCurrencySymbol + amount.toFixed(5);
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
    document.getElementById('grandTotal').textContent = currentCurrencySymbol + total.toFixed(5);
    // Auto-fill PO/LC Amount from grand total
    const lcAmountField = document.getElementById('po_lc_amount');
    if (lcAmountField) {
        lcAmountField.value = total > 0 ? total.toFixed(5) : '';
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

function validateBondHsCodes() {
    const bondType = document.querySelector('input[name="bond_type"]:checked')?.value || 'bond';
    if (bondType !== 'bond') {
        return true;
    }

    const missingRows = [];
    document.querySelectorAll('.items-table tbody tr').forEach(row => {
        const checkbox = row.querySelector('input[type="checkbox"]');
        if (!checkbox || !checkbox.checked) {
            return;
        }

        const hsCode = (row.querySelector('.hs-hidden')?.value || '').trim();
        if (hsCode === '') {
            const itemCode = row.dataset.itemCode || row.querySelector('.item-code-text')?.textContent?.trim() || 'Selected item';
            missingRows.push(itemCode);
        }
    });

    if (missingRows.length === 0) {
        return true;
    }

    alert('HS Code is required for Bond items. Missing: ' + missingRows.slice(0, 5).join(', ') + (missingRows.length > 5 ? '...' : ''));
    const firstMissingRow = Array.from(document.querySelectorAll('.items-table tbody tr')).find(row => {
        const checkbox = row.querySelector('input[type="checkbox"]');
        const hsCode = (row.querySelector('.hs-hidden')?.value || '').trim();
        return checkbox && checkbox.checked && hsCode === '';
    });
    firstMissingRow?.querySelector('.hs-select')?.focus();
    return false;
}

// Initialize on page load
document.addEventListener('DOMContentLoaded', function() {
    const currencyEl = document.getElementById('currency');
    if (currencyEl) {
        currentCurrencySymbol = currencySymbols[currencyEl.value] || currencyEl.value;
        document.querySelectorAll('.currency-label').forEach(el => el.textContent = currencyEl.value);
    }
    toggleDifferentUnitMode();
    calcTotal();
    updateSelectedCount();

    const poForm = document.getElementById('poForm');
    if (poForm) {
        poForm.addEventListener('submit', function(event) {
            if (!validateBondHsCodes()) {
                event.preventDefault();
                return;
            }
            const submitBtn = document.getElementById('submit_btn');
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.textContent = 'Submitting...';
            }
        });
    }
});

function updateBondType(type) {
    const isBond = type === 'bond';
    const cardBond   = document.getElementById('card_bond');
    const cardNoBond = document.getElementById('card_no_bond');
    const bondNextBtn = document.getElementById('bond_next_btn');
    if (cardBond) {
        cardBond.style.border    = isBond ? '2px solid #27ae60' : '2px solid #ddd';
        cardBond.style.background = isBond ? '#f0fff4' : '#fff';
    }
    if (cardNoBond) {
        cardNoBond.style.border    = !isBond ? '2px solid #e74c3c' : '2px solid #ddd';
        cardNoBond.style.background = !isBond ? '#fff5f5' : '#fff';
    }
    if (bondNextBtn) {
        bondNextBtn.style.display = isBond ? '' : 'none';
    }
}
</script>
