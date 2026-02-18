<?php
/**
 * Step 9: Shipment (Purchase Department) - Multi-Shipment Support
 */
require_once 'auth/session.php';
requirePageAccess(__FILE__);

$conn = getDBConnection();
$message = '';
$messageType = '';
$postSavedShipmentId = 0;
$hasShipmentNumberColumn = false;

$colCheck = $conn->query("SHOW COLUMNS FROM shipments LIKE 'shipment_number'");
if ($colCheck && $colCheck->num_rows > 0) {
    $hasShipmentNumberColumn = true;
}

// Backward-compatible schema sync for older installations.
// This avoids prepare() failures when new shipment fields are not yet present.
$conn->query("ALTER TABLE shipments ADD COLUMN IF NOT EXISTS shipment_number INT NULL AFTER po_id");
$conn->query("ALTER TABLE shipments ADD COLUMN IF NOT EXISTS copy_doc_from_supplier_date DATE NULL");
$conn->query("ALTER TABLE shipments ADD COLUMN IF NOT EXISTS commercial_sharing_date DATE NULL");
$conn->query("ALTER TABLE shipments ADD COLUMN IF NOT EXISTS dhl_number VARCHAR(100) NULL");
$conn->query("ALTER TABLE shipments ADD COLUMN IF NOT EXISTS dhl_sharing_date DATE NULL");
$conn->query("ALTER TABLE shipments ADD COLUMN IF NOT EXISTS ship_on_board_date DATE NULL");
$conn->query("ALTER TABLE shipments ADD COLUMN IF NOT EXISTS shipment_mode VARCHAR(50) NULL");
$conn->query("ALTER TABLE shipments ADD COLUMN IF NOT EXISTS bl_number VARCHAR(100) NULL");
$conn->query("ALTER TABLE shipments ADD COLUMN IF NOT EXISTS truck_receipt_number VARCHAR(100) NULL");
$conn->query("ALTER TABLE shipments ADD COLUMN IF NOT EXISTS airway_bill_number VARCHAR(100) NULL");
$conn->query("ALTER TABLE shipments ADD COLUMN IF NOT EXISTS fcr_details TEXT NULL");
$conn->query("ALTER TABLE shipments ADD COLUMN IF NOT EXISTS container_type VARCHAR(20) NULL");
$conn->query("ALTER TABLE shipments ADD COLUMN IF NOT EXISTS coo_receiving_date DATE NULL");
$conn->query("ALTER TABLE shipments ADD COLUMN IF NOT EXISTS phytosanitary_receiving_date DATE NULL");
$conn->query("ALTER TABLE shipments ADD COLUMN IF NOT EXISTS invoice_amount DECIMAL(15,2) NULL");
$conn->query("ALTER TABLE shipments ADD COLUMN IF NOT EXISTS shipment_comment TEXT NULL");
$conn->query("ALTER TABLE shipments ADD COLUMN IF NOT EXISTS updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP");
$conn->query("ALTER TABLE shipment_items ADD COLUMN IF NOT EXISTS shipment_id INT NULL AFTER po_id");
$conn->query("ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS current_shipment_id INT NULL");
$conn->query("ALTER TABLE purchase_orders ADD COLUMN IF NOT EXISTS shipment_count INT DEFAULT 0");

// Re-check after schema sync
$colCheck = $conn->query("SHOW COLUMNS FROM shipments LIKE 'shipment_number'");
$hasShipmentNumberColumn = ($colCheck && $colCheck->num_rows > 0);

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_data'])) {
    $po_id = intval($_POST['po_id'] ?? 0);
    $edit_shipment_id = intval($_POST['shipment_id'] ?? 0);

    $copy_doc_from_supplier_date = !empty($_POST['copy_doc_from_supplier_date']) ? $_POST['copy_doc_from_supplier_date'] : null;
    $commercial_sharing_date = !empty($_POST['commercial_sharing_date']) ? $_POST['commercial_sharing_date'] : null;
    $dhl_number = trim($_POST['dhl_number'] ?? '');
    $dhl_sharing_date = !empty($_POST['dhl_sharing_date']) ? $_POST['dhl_sharing_date'] : null;
    $ship_on_board_date = !empty($_POST['ship_on_board_date']) ? $_POST['ship_on_board_date'] : null;
    $shipment_mode = trim($_POST['shipment_mode'] ?? '');
    $bl_number = trim($_POST['bl_number'] ?? '');
    $truck_receipt_number = trim($_POST['truck_receipt_number'] ?? '');
    $airway_bill_number = trim($_POST['airway_bill_number'] ?? '');
    $fcr_details = trim($_POST['fcr_details'] ?? '');
    $container_type = trim($_POST['container_type'] ?? '');
    $shipment_comment = trim($_POST['shipment_comment'] ?? '');
    $coo_receiving_date = !empty($_POST['coo_receiving_date']) ? $_POST['coo_receiving_date'] : null;
    $phytosanitary_receiving_date = !empty($_POST['phytosanitary_receiving_date']) ? $_POST['phytosanitary_receiving_date'] : null;
    $invoice_amount = trim($_POST['invoice_amount'] ?? '');
    $invoice_amount = $invoice_amount === '' ? null : floatval($invoice_amount);
    $shipped_items = $_POST['shipped_qty'] ?? [];

    // Validate required document based on shipment mode
    $docValid = false;
    if ($shipment_mode == 'by_sea' && !empty($bl_number)) $docValid = true;
    elseif (($shipment_mode == 'by_road' || $shipment_mode == 'from_epz') && !empty($truck_receipt_number)) $docValid = true;
    elseif ($shipment_mode == 'by_air' && !empty($airway_bill_number)) $docValid = true;
    elseif ($shipment_mode == 'from_local_warehouse') $docValid = true;

    if ($po_id > 0 && $docValid) {
        // Server-side lock check: prevent editing approved shipments
        if ($edit_shipment_id > 0) {
            $lockChk = $conn->query("SELECT id FROM finance_shipment_amounts WHERE shipment_id = $edit_shipment_id AND amount IS NOT NULL AND amount > 0");
            if ($lockChk && $lockChk->num_rows > 0) {
                $message = 'This shipment has been approved at Finance Amount and cannot be edited.';
                $messageType = 'error';
                goto skip_save;
            }
        }
        $savedShipmentId = $edit_shipment_id;

        if ($edit_shipment_id > 0) {
            // Update existing shipment
            $stmt = $conn->prepare("UPDATE shipments SET
                copy_doc_from_supplier_date = ?, commercial_sharing_date = ?, dhl_number = ?,
                dhl_sharing_date = ?, ship_on_board_date = ?, shipment_mode = ?,
                bl_number = ?, truck_receipt_number = ?, airway_bill_number = ?, fcr_details = ?, container_type = ?,
                coo_receiving_date = ?, phytosanitary_receiving_date = ?, invoice_amount = ?,
                shipment_comment = ?, current_step = 'shipment_saved', updated_at = NOW()
                WHERE id = ? AND po_id = ?");
            if (!$stmt) {
                $message = 'DB Error (update shipment): ' . $conn->error;
                $messageType = 'error';
                goto skip_save;
            }
            $stmt->bind_param("sssssssssssssdsii",
                $copy_doc_from_supplier_date, $commercial_sharing_date, $dhl_number,
                $dhl_sharing_date, $ship_on_board_date, $shipment_mode,
                $bl_number, $truck_receipt_number, $airway_bill_number, $fcr_details, $container_type,
                $coo_receiving_date, $phytosanitary_receiving_date, $invoice_amount,
                $shipment_comment, $edit_shipment_id, $po_id);
            if (!$stmt->execute()) {
                $message = 'DB Error updating shipment: ' . $stmt->error;
                $messageType = 'error';
                $stmt->close();
                goto skip_save;
            }
            $stmt->close();
        } else {
            if ($hasShipmentNumberColumn) {
                // Get next shipment number
                $numResult = $conn->query("SELECT COALESCE(MAX(shipment_number), 0) + 1 as next_num FROM shipments WHERE po_id = $po_id");
                if (!$numResult) {
                    $message = 'DB Error (shipments table): ' . $conn->error;
                    $messageType = 'error';
                    goto skip_save;
                }
                $nextNum = $numResult->fetch_assoc()['next_num'];

                $stmt = $conn->prepare("INSERT INTO shipments (po_id, shipment_number,
                    copy_doc_from_supplier_date, commercial_sharing_date, dhl_number,
                    dhl_sharing_date, ship_on_board_date, shipment_mode,
                    bl_number, truck_receipt_number, airway_bill_number, fcr_details, container_type,
                    coo_receiving_date, phytosanitary_receiving_date, invoice_amount,
                    shipment_comment, current_step) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'shipment_saved')");
                if (!$stmt) {
                    $message = 'DB Error (insert shipment with number): ' . $conn->error;
                    $messageType = 'error';
                    goto skip_save;
                }
                $stmt->bind_param("iisssssssssssssds",
                    $po_id, $nextNum, $copy_doc_from_supplier_date, $commercial_sharing_date, $dhl_number,
                    $dhl_sharing_date, $ship_on_board_date, $shipment_mode,
                    $bl_number, $truck_receipt_number, $airway_bill_number, $fcr_details, $container_type,
                    $coo_receiving_date, $phytosanitary_receiving_date, $invoice_amount,
                    $shipment_comment);
            } else {
                $stmt = $conn->prepare("INSERT INTO shipments (
                    po_id, copy_doc_from_supplier_date, commercial_sharing_date, dhl_number,
                    dhl_sharing_date, ship_on_board_date, shipment_mode,
                    bl_number, truck_receipt_number, airway_bill_number, fcr_details, container_type,
                    coo_receiving_date, phytosanitary_receiving_date, invoice_amount,
                    shipment_comment, current_step) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'shipment_saved')");
                if (!$stmt) {
                    $message = 'DB Error (insert shipment): ' . $conn->error;
                    $messageType = 'error';
                    goto skip_save;
                }
                $stmt->bind_param("isssssssssssssds",
                    $po_id, $copy_doc_from_supplier_date, $commercial_sharing_date, $dhl_number,
                    $dhl_sharing_date, $ship_on_board_date, $shipment_mode,
                    $bl_number, $truck_receipt_number, $airway_bill_number, $fcr_details, $container_type,
                    $coo_receiving_date, $phytosanitary_receiving_date, $invoice_amount,
                    $shipment_comment);
            }
            if (!$stmt->execute()) {
                $message = 'DB Error saving shipment: ' . $stmt->error;
                $messageType = 'error';
                $stmt->close();
                goto skip_save;
            }
            $savedShipmentId = $conn->insert_id;
            $stmt->close();
        }

        // Save shipped quantities for this shipment
        $conn->query("DELETE FROM shipment_items WHERE shipment_id = $savedShipmentId");

        $bondWarnings = [];
        $rawMats = [];
        $rmResult = $conn->query("SELECT id, description, remaining_balance, unit_name FROM raw_materials");
        if ($rmResult) { while ($rm = $rmResult->fetch_assoc()) { $rawMats[] = $rm; } }

        $poCheck = $conn->query("SELECT import_type FROM purchase_orders WHERE id = $po_id");
        $poData = $poCheck ? $poCheck->fetch_assoc() : null;
        $isIM7 = ($poData && $poData['import_type'] == 'im7');

        foreach ($shipped_items as $item_id => $qty) {
            $qty = floatval($qty);
            if ($qty > 0) {
                $item_id = intval($item_id);
                $siStmt = $conn->prepare("INSERT INTO shipment_items (po_id, shipment_id, po_item_id, shipped_qty) VALUES (?, ?, ?, ?)");
                $siStmt->bind_param("iiid", $po_id, $savedShipmentId, $item_id, $qty);
                $siStmt->execute();
                $siStmt->close();

                // Bond balance check for IM7
                if ($isIM7) {
                    $itemResult = $conn->query("SELECT item_name FROM po_items WHERE id = $item_id");
                    if ($itemResult && $item = $itemResult->fetch_assoc()) {
                        $itemNameLower = strtolower(trim($item['item_name']));
                        foreach ($rawMats as $rm) {
                            $rmNameLower = strtolower(trim($rm['description']));
                            if (strpos($itemNameLower, $rmNameLower) !== false || strpos($rmNameLower, $itemNameLower) !== false) {
                                if ($qty > $rm['remaining_balance']) {
                                    $bondWarnings[] = [
                                        'item' => $item['item_name'],
                                        'shipped' => $qty,
                                        'available' => $rm['remaining_balance'],
                                        'shortage' => $qty - $rm['remaining_balance']
                                    ];
                                }
                                break;
                            }
                        }
                    }
                }
            }
        }

        // Sync latest shipment back to purchase_orders
        $latestOrderBy = $hasShipmentNumberColumn ? "shipment_number DESC" : "id DESC";
        $latestResult = $conn->query("SELECT * FROM shipments WHERE po_id = $po_id ORDER BY $latestOrderBy LIMIT 1");
        $latest = $latestResult ? $latestResult->fetch_assoc() : null;

        if ($latest) {
            $shipCount = 0;
            $countResult = $conn->query("SELECT COUNT(*) as cnt FROM shipments WHERE po_id = $po_id");
            if ($countResult) $shipCount = $countResult->fetch_assoc()['cnt'];

            $latestId = $latest['id'];

            // Build sync-back SQL: always sync shipment data + reset downstream fields for new shipments
            $syncSql = "UPDATE purchase_orders SET
                copy_doc_from_supplier_date = ?, commercial_sharing_date = ?, dhl_number = ?,
                dhl_sharing_date = ?, ship_on_board_date = ?, shipment_mode = ?,
                bl_number = ?, truck_receipt_number = ?, airway_bill_number = ?, fcr_details = ?, container_type = ?,
                coo_receiving_date = ?, phytosanitary_receiving_date = ?, invoice_amount = ?,
                shipment_comment = ?, current_shipment_id = ?, shipment_count = ?,
                status = 'shipment_processed', updated_at = NOW()";

            // For NEW shipments (not edits), reset all downstream workflow fields (steps 10-16)
            if ($edit_shipment_id == 0 && $shipCount > 1) {
                $syncSql .= ",
                    original_doc_receiving_date = NULL, original_doc_collection_date = NULL,
                    doc_shared_to_logistics_date = NULL, commercial_docs_comment = NULL,
                    endorsed_copy_receiving_date = NULL, endorsed_copy_sharing_date = NULL, endorsed_docs_comment = NULL,
                    doc_sent_to_cnf_date = NULL, cnf_agent_name = NULL, cnf_advance_amount = NULL, cnf_comment = NULL,
                    container_landing_date = NULL, detention_charge_date = NULL, port_demurrage_start_date = NULL,
                    destuffing_date = NULL, port_demurrage_amount = NULL, container_demurrage_amount = NULL,
                    depot_charge_amount = NULL, logistics_remarks = NULL,
                    bond_clearance_date = NULL, bond_clearance_remarks = NULL,
                    btma_money_status = NULL, btma_finance_date = NULL, btma_finance_remarks = NULL,
                    truck_load_date = NULL, transport_agency = NULL, assessment_date = NULL,
                    delivery_date = NULL, no_of_trucks = NULL, truck_loading_comment = NULL,
                    product_receiving_date = NULL, store_name = NULL, store_remarks = NULL, receiving_status = NULL";
            }

            $syncSql .= " WHERE id = ?";
            $syncStmt = $conn->prepare($syncSql);
            if (!$syncStmt) {
                $message = 'Shipment saved but sync-back failed: ' . $conn->error;
                $messageType = 'warning';
                $postSavedShipmentId = $savedShipmentId;
                goto skip_save;
            }
            $syncStmt->bind_param("sssssssssssssdsiii",
                $latest['copy_doc_from_supplier_date'], $latest['commercial_sharing_date'], $latest['dhl_number'],
                $latest['dhl_sharing_date'], $latest['ship_on_board_date'], $latest['shipment_mode'],
                $latest['bl_number'], $latest['truck_receipt_number'], $latest['airway_bill_number'],
                $latest['fcr_details'], $latest['container_type'],
                $latest['coo_receiving_date'], $latest['phytosanitary_receiving_date'], $latest['invoice_amount'],
                $latest['shipment_comment'], $latestId, $shipCount, $po_id);
            $syncStmt->execute();
            $syncStmt->close();

            // Also clear received_items for this PO so step 16 shows it as pending again
            if ($edit_shipment_id == 0 && $shipCount > 1) {
                $conn->query("DELETE FROM received_items WHERE po_id = $po_id");
            }
        }

        $postSavedShipmentId = $savedShipmentId;

        if (!empty($bondWarnings)) {
            $_SESSION['bond_warnings'] = $bondWarnings;
            $message = 'Shipment saved! Bond quota exceeded - notification sent to Bond Dept.';
            $messageType = 'warning';
        } else {
            $message = 'Shipment details saved!';
            $messageType = 'success';
        }
    } else {
        if (empty($shipment_mode)) {
            $message = 'Shipment Mode is required!';
        } elseif ($shipment_mode == 'by_sea' && empty($bl_number)) {
            $message = 'BL Number is required for sea shipments!';
        } elseif (($shipment_mode == 'by_road' || $shipment_mode == 'from_epz') && empty($truck_receipt_number)) {
            $message = 'Truck Receipt Number is required for road/EPZ shipments!';
        } elseif ($shipment_mode == 'by_air' && empty($airway_bill_number)) {
            $message = 'Airway Bill Number is required for air shipments!';
        } else {
            $message = 'Required document number is missing!';
        }
        $messageType = 'error';
    }
    skip_save:
}

$bondWarnings = $_SESSION['bond_warnings'] ?? [];
unset($_SESSION['bond_warnings']);

// ============== DATA LOADING ==============
$selectedPoId = intval($_GET['po_id'] ?? 0);
$selectedPO = null;
$poItems = [];
$shipments = [];
$selectedShipment = null;
$selectedShipmentId = 0;
$isNewShipment = false;
$currentShippedItems = [];
$hasRemainingQty = false;

if ($selectedPoId > 0) {
    $poResult = $conn->query("SELECT po.*, r.req_no, r.department, r.buyer FROM purchase_orders po LEFT JOIN requisitions r ON po.requisition_id = r.id WHERE po.id = $selectedPoId");
    if ($poResult) $selectedPO = $poResult->fetch_assoc();

    // Fetch PO items
    $itemsResult = $conn->query("SELECT * FROM po_items WHERE po_id = $selectedPoId");
    if ($itemsResult) { while ($item = $itemsResult->fetch_assoc()) { $poItems[] = $item; } }

    // Fetch all shipments for this PO
    $listOrderBy = $hasShipmentNumberColumn ? "shipment_number ASC" : "id ASC";
    $shipmentsResult = $conn->query("SELECT * FROM shipments WHERE po_id = $selectedPoId ORDER BY $listOrderBy");
    if ($shipmentsResult) { while ($s = $shipmentsResult->fetch_assoc()) { $shipments[] = $s; } }

    // Determine which shipment to show
    if ($postSavedShipmentId > 0) {
        $selectedShipmentId = $postSavedShipmentId;
    } elseif (isset($_GET['new_shipment'])) {
        $isNewShipment = true;
    } elseif (isset($_GET['shipment_id'])) {
        $selectedShipmentId = intval($_GET['shipment_id']);
    } elseif (!empty($shipments)) {
        $last = end($shipments);
        $selectedShipmentId = $last['id'];
        reset($shipments);
    } else {
        $isNewShipment = true;
    }

    // Find selected shipment data
    if ($selectedShipmentId > 0) {
        foreach ($shipments as $s) {
            if ($s['id'] == $selectedShipmentId) {
                $selectedShipment = $s;
                break;
            }
        }
        if (!$selectedShipment) {
            $selectedShipmentId = 0;
            $isNewShipment = true;
        }
    }

    // Calculate shipped qty per item from OTHER shipments (for remaining qty)
    $otherShippedByItem = [];
    $otherQuery = "SELECT po_item_id, SUM(shipped_qty) as total_shipped FROM shipment_items WHERE po_id = $selectedPoId";
    if ($selectedShipmentId > 0 && !$isNewShipment) {
        $otherQuery .= " AND shipment_id != $selectedShipmentId";
    }
    $otherQuery .= " GROUP BY po_item_id";
    $otherResult = $conn->query($otherQuery);
    if ($otherResult) {
        while ($row = $otherResult->fetch_assoc()) {
            $otherShippedByItem[$row['po_item_id']] = floatval($row['total_shipped']);
        }
    }

    // Get shipped items for current shipment (for pre-filling)
    if ($selectedShipmentId > 0 && !$isNewShipment) {
        $csResult = $conn->query("SELECT po_item_id, shipped_qty FROM shipment_items WHERE shipment_id = $selectedShipmentId");
        if ($csResult) {
            while ($row = $csResult->fetch_assoc()) {
                $currentShippedItems[$row['po_item_id']] = $row['shipped_qty'];
            }
        }
    }

    // Check if any items have remaining qty (for "+ New Shipment" button)
    $allShippedByItem = [];
    $allShippedResult = $conn->query("SELECT po_item_id, SUM(shipped_qty) as total_shipped FROM shipment_items WHERE po_id = $selectedPoId GROUP BY po_item_id");
    if ($allShippedResult) {
        while ($row = $allShippedResult->fetch_assoc()) {
            $allShippedByItem[$row['po_item_id']] = floatval($row['total_shipped']);
        }
    }
    foreach ($poItems as $item) {
        $totalShipped = $allShippedByItem[$item['id']] ?? 0;
        if ($totalShipped < floatval($item['ordered_qty'])) {
            $hasRemainingQty = true;
            break;
        }
    }
}

// Check if selected shipment is locked (approved at step 9.5)
$shipmentLocked = false;
if ($selectedShipmentId > 0 && !$isNewShipment) {
    $lockCheck = $conn->query("SELECT id FROM finance_shipment_amounts WHERE shipment_id = $selectedShipmentId AND amount IS NOT NULL AND amount > 0");
    if ($lockCheck && $lockCheck->num_rows > 0) {
        $shipmentLocked = true;
    }
}

// Form data source (selected shipment or empty for new)
$formData = $selectedShipment ?? [];

// ============== LEFT PANEL DATA ==============
$pendingPOs = [];
$pendingResult = $conn->query("
    SELECT po.*, r.req_no, r.department,
        COUNT(DISTINCT pi.id) as item_count,
        SUM(pi.total_amount) as total_amount,
        COUNT(DISTINCT sh.id) as ship_count,
        SUM(pi.ordered_qty) as total_ordered,
        COALESCE((SELECT SUM(si.shipped_qty) FROM shipment_items si WHERE si.po_id = po.id), 0) as total_shipped_qty
    FROM purchase_orders po
    LEFT JOIN requisitions r ON po.requisition_id = r.id
    LEFT JOIN po_items pi ON po.id = pi.po_id
    LEFT JOIN shipments sh ON sh.po_id = po.id
    WHERE po.lc_sharing_to_supplier_date IS NOT NULL
    GROUP BY po.id
    ORDER BY CASE WHEN COUNT(DISTINCT sh.id) = 0 THEN 0 ELSE 1 END ASC,
             po.lc_sharing_to_supplier_date DESC
");
if ($pendingResult) { while ($row = $pendingResult->fetch_assoc()) { $pendingPOs[] = $row; } }
$conn->close();
?>
<?php include 'includes/head.php'; ?>
<?php include 'includes/sidebar.php'; ?>
<?php include 'includes/header.php'; ?>

<style>
    .alert { padding: 15px; margin-bottom: 20px; border-radius: 5px; }
    .success { background-color: #d4edda; color: #155724; }
    .error { background-color: #f8d7da; color: #721c24; }
    .warning { background-color: #fff3cd; color: #856404; }
    .po-card { background: white; border: 2px solid #ddd; border-radius: 8px; padding: 15px; margin-bottom: 15px; cursor: pointer; }
    .po-card:hover { border-color: #3498db; }
    .po-card.active { border-color: #27ae60; background: #f0fff4; }
    .po-card h4 { margin: 0 0 10px 0; }
    .po-card p { margin: 5px 0; font-size: 13px; color: #7f8c8d; }
    .badge-done { background: #27ae60; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-pending { background: #ffc107; color: #000; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .badge-partial { background: #fd7e14; color: white; padding: 3px 10px; border-radius: 10px; font-size: 11px; }
    .po-details { background: white; border: 2px solid #3498db; border-radius: 8px; padding: 20px; }
    .detail-row { display: flex; gap: 20px; flex-wrap: wrap; margin-bottom: 15px; }
    .detail-item { flex: 1; min-width: 150px; }
    .detail-item label { font-size: 11px; color: #7f8c8d; display: block; }
    .detail-item span { font-weight: 600; }
    .form-box { background: #e8f4fd; border: 2px solid #3498db; border-radius: 8px; padding: 20px; margin-top: 20px; }
    .form-group { margin-bottom: 15px; }
    .form-group label { display: block; margin-bottom: 5px; font-weight: 600; font-size: 13px; }
    .form-group input, .form-group select { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 5px; }
    .form-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 15px; }
    .form-grid-2 { display: grid; grid-template-columns: repeat(2, 1fr); gap: 15px; }
    .btn { padding: 12px 25px; border: none; border-radius: 5px; cursor: pointer; font-weight: 600; }
    .btn-success { background: #27ae60; color: white; }
    .btn-primary { background: #3498db; color: white; text-decoration: none; }
    .items-table { width: 100%; border-collapse: collapse; font-size: 13px; margin: 15px 0; }
    .items-table th { background: #2c3e50; color: white; padding: 10px; text-align: left; }
    .items-table td { padding: 10px; border: 1px solid #ddd; }
    .items-table input { width: 100px; padding: 8px; border: 1px solid #ddd; border-radius: 4px; }
    .container-types { display: flex; gap: 15px; margin: 15px 0; }
    .container-type { flex: 1; padding: 15px; border: 2px solid #ddd; border-radius: 8px; cursor: pointer; text-align: center; }
    .container-type:hover { border-color: #3498db; }
    .container-type.selected { border-color: #27ae60; background: #d4edda; }
    .container-type input { display: none; }
    .container-type h4 { margin: 0 0 5px 0; }
    .container-type p { margin: 0; font-size: 11px; color: #7f8c8d; }
    .bond-warning { background: #f8d7da; border: 2px solid #dc3545; border-radius: 8px; padding: 15px; margin-bottom: 15px; }
    .bond-warning h4 { color: #721c24; margin: 0 0 10px 0; }
    .shipment-tabs { display: flex; gap: 0; margin-bottom: 0; border-bottom: 2px solid #3498db; flex-wrap: wrap; }
    .shipment-tab { padding: 10px 20px; cursor: pointer; border: 2px solid #ddd; border-bottom: none; border-radius: 8px 8px 0 0;
        background: #f8f9fa; color: #7f8c8d; font-weight: 600; text-decoration: none; font-size: 13px; margin-right: 3px; }
    .shipment-tab:hover { background: #e9ecef; color: #2c3e50; }
    .shipment-tab.active { background: #e8f4fd; color: #2c3e50; border-color: #3498db; margin-bottom: -2px; border-bottom: 2px solid #e8f4fd; }
    .shipment-tab.new-tab { color: #27ae60; }
    .shipment-tab.new-tab:hover { background: #f0fff4; }
    .shipment-tab.new-tab.active { background: #f0fff4; border-color: #27ae60; border-bottom-color: #f0fff4; }
    .remaining-info { font-size: 11px; color: #7f8c8d; }
    .remaining-info .shortage { color: #e74c3c; font-weight: 600; }
    .remaining-info .fulfilled { color: #27ae60; font-weight: 600; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>Shipment (Purchase Department)</h1>
        <p style="color: #7f8c8d;">Step 9: Record shipment details and shipped quantities</p>

        <?php if ($message): ?><div class="alert <?php echo $messageType; ?>"><?php echo $message; ?></div><?php endif; ?>

        <?php if (!empty($bondWarnings)): ?>
        <div class="bond-warning">
            <h4>Bond Quota Exceeded - Email sent to Bond Department</h4>
            <table class="items-table">
                <thead><tr><th>Item</th><th>Shipped Qty</th><th>Available</th><th>Shortage</th></tr></thead>
                <tbody>
                <?php foreach ($bondWarnings as $w): ?>
                <tr>
                    <td><?php echo htmlspecialchars($w['item']); ?></td>
                    <td><?php echo number_format($w['shipped'], 2); ?></td>
                    <td><?php echo number_format($w['available'], 2); ?></td>
                    <td style="color: red; font-weight: bold;">-<?php echo number_format($w['shortage'], 2); ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <div style="display: grid; grid-template-columns: 350px 1fr; gap: 20px;">
            <!-- LEFT PANEL: PO List -->
            <div>
                <h3>POs for Shipment</h3>
                <?php foreach ($pendingPOs as $po):
                    $shipCount = intval($po['ship_count']);
                    $totalOrdered = floatval($po['total_ordered']);
                    $totalShippedQty = floatval($po['total_shipped_qty']);
                ?>
                <div class="po-card <?php echo ($selectedPoId == $po['id']) ? 'active' : ''; ?>" onclick="location.href='09-shipment.php?po_id=<?php echo $po['id']; ?>'">
                    <h4><?php echo htmlspecialchars($po['po_no']); ?>
                        <?php if ($shipCount == 0): ?>
                            <span class="badge-pending">Pending</span>
                        <?php elseif ($totalShippedQty < $totalOrdered): ?>
                            <span class="badge-partial">Partial (<?php echo $shipCount; ?>)</span>
                        <?php else: ?>
                            <span class="badge-done">Shipped (<?php echo $shipCount; ?>)</span>
                        <?php endif; ?>
                    </h4>
                    <p><strong>LC:</strong> <?php echo htmlspecialchars($po['lc_number'] ?? 'N/A'); ?></p>
                    <p><strong>Supplier:</strong> <?php echo htmlspecialchars($po['supplier_name'] ?? 'N/A'); ?></p>
                    <p><strong>Items:</strong> <?php echo $po['item_count']; ?></p>
                    <?php if ($shipCount > 0): ?>
                    <p><strong>Shipments:</strong> <?php echo $shipCount; ?>
                        <?php if ($totalOrdered > 0): ?>
                        (<?php echo round(($totalShippedQty / $totalOrdered) * 100); ?>% shipped)
                        <?php endif; ?>
                    </p>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
                <?php if (empty($pendingPOs)): ?><p style="color: #7f8c8d;">No POs ready.</p><?php endif; ?>
            </div>

            <!-- RIGHT PANEL: Shipment Details -->
            <div>
                <?php if ($selectedPO): ?>
                <div class="po-details">
                    <h3>PO: <?php echo htmlspecialchars($selectedPO['po_no']); ?></h3>
                    <div class="detail-row">
                        <div class="detail-item"><label>LC Number</label><span style="color: #9b59b6;"><?php echo htmlspecialchars($selectedPO['lc_number'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Supplier</label><span><?php echo htmlspecialchars($selectedPO['supplier_name'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>Import Type</label><span><?php echo strtoupper($selectedPO['import_type'] ?? 'N/A'); ?></span></div>
                        <div class="detail-item"><label>LC Shared to Supplier</label><span><?php echo $selectedPO['lc_sharing_to_supplier_date'] ? date('d-m-Y', strtotime($selectedPO['lc_sharing_to_supplier_date'])) : 'N/A'; ?></span></div>
                        <div class="detail-item"><label>Payment Type</label><span style="color: #9b59b6;"><?php
                            $pt = strtoupper($selectedPO['payment_type'] ?? 'N/A');
                            $lt = $selectedPO['lc_type'] ?? '';
                            echo $pt;
                            if ($lt) echo ' (' . ucfirst($lt) . ')';
                            if ($lt == 'deferred' && !empty($selectedPO['lc_deferred_days'])) echo ' - ' . $selectedPO['lc_deferred_days'] . ' days';
                        ?></span></div>
                    </div>

                    <!-- Shipment Tabs -->
                    <?php if (!empty($shipments) || $isNewShipment): ?>
                    <div class="shipment-tabs">
                        <?php $shipmentSeq = 1; foreach ($shipments as $s): ?>
                        <a href="09-shipment.php?po_id=<?php echo $selectedPoId; ?>&shipment_id=<?php echo $s['id']; ?>"
                           class="shipment-tab <?php echo ($selectedShipmentId == $s['id'] && !$isNewShipment) ? 'active' : ''; ?>">
                            Shipment <?php echo $hasShipmentNumberColumn ? $s['shipment_number'] : $shipmentSeq; ?>
                        </a>
                        <?php $shipmentSeq++; ?>
                        <?php endforeach; ?>
                        <?php if ($hasRemainingQty || empty($shipments)): ?>
                        <a href="09-shipment.php?po_id=<?php echo $selectedPoId; ?>&new_shipment=1"
                           class="shipment-tab new-tab <?php echo $isNewShipment ? 'active' : ''; ?>">
                            + New Shipment
                        </a>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <form method="POST">
                        <input type="hidden" name="po_id" value="<?php echo $selectedPoId; ?>">
                        <input type="hidden" name="shipment_id" value="<?php echo $selectedShipmentId; ?>">

                        <?php $dis = $shipmentLocked ? 'disabled' : ''; ?>
                        <div class="form-box" style="border-radius: 0 8px 8px 8px;">
                            <h4><?php echo $isNewShipment ? 'New Shipment' : 'Shipment ' . ($hasShipmentNumberColumn ? ($selectedShipment['shipment_number'] ?? '') : $selectedShipmentId); ?></h4>
                            <?php if ($shipmentLocked): ?>
                            <div style="background: #fff3cd; border: 1px solid #ffc107; border-radius: 5px; padding: 10px 15px; margin-bottom: 15px;">
                                <strong>Locked:</strong> This shipment has been approved at Finance Amount (Step 9.5) and cannot be edited. You can create a new shipment if needed.
                            </div>
                            <?php endif; ?>
                            <div class="form-grid">
                                <div class="form-group">
                                    <label>Date of Receiving Copy Doc from Supplier</label>
                                    <input type="date" name="copy_doc_from_supplier_date" value="<?php echo $formData['copy_doc_from_supplier_date'] ?? ''; ?>" <?php echo $dis; ?>>
                                </div>
                                <div class="form-group">
                                    <label>Commercial Sharing Date</label>
                                    <input type="date" name="commercial_sharing_date" value="<?php echo $formData['commercial_sharing_date'] ?? ''; ?>" <?php echo $dis; ?>>
                                </div>
                                <div class="form-group">
                                    <label>Ship on Board Date</label>
                                    <input type="date" name="ship_on_board_date" value="<?php echo $formData['ship_on_board_date'] ?? ''; ?>" <?php echo $dis; ?>>
                                </div>
                            </div>
                            <div class="form-grid">
                                <div class="form-group">
                                    <label>DHL Number</label>
                                    <input type="text" name="dhl_number" value="<?php echo htmlspecialchars($formData['dhl_number'] ?? ''); ?>" placeholder="DHL tracking number" <?php echo $dis; ?>>
                                </div>
                                <div class="form-group">
                                    <label>DHL Number Sharing Date</label>
                                    <input type="date" name="dhl_sharing_date" value="<?php echo $formData['dhl_sharing_date'] ?? ''; ?>" <?php echo $dis; ?>>
                                </div>
                            </div>

                            <div class="form-grid" style="margin-top: 15px;">
                                <div class="form-group">
                                    <label>COO (Certificate of Origin) Receiving Date</label>
                                    <input type="date" name="coo_receiving_date" value="<?php echo $formData['coo_receiving_date'] ?? ''; ?>" <?php echo $dis; ?>>
                                </div>
                                <div class="form-group">
                                    <label>Phytosanitary Certificate Receiving Date</label>
                                    <input type="date" name="phytosanitary_receiving_date" value="<?php echo $formData['phytosanitary_receiving_date'] ?? ''; ?>" <?php echo $dis; ?>>
                                </div>
                                <div class="form-group">
                                    <label>Invoice Amount</label>
                                    <input type="number" name="invoice_amount" step="0.01" min="0" value="<?php echo htmlspecialchars($formData['invoice_amount'] ?? ''); ?>" placeholder="Invoice amount" <?php echo $dis; ?>>
                                </div>
                            </div>

                            <h4 style="margin-top: 20px;">Shipment Mode *</h4>
                            <div class="form-group">
                                <select name="shipment_mode" id="shipment_mode" required onchange="toggleShipmentFields()" <?php echo $dis; ?>>
                                    <option value="">Select Shipment Mode</option>
                                    <option value="by_sea" <?php echo ($formData['shipment_mode'] ?? '') == 'by_sea' ? 'selected' : ''; ?>>By Sea</option>
                                    <option value="by_road" <?php echo ($formData['shipment_mode'] ?? '') == 'by_road' ? 'selected' : ''; ?>>By Road</option>
                                    <option value="by_air" <?php echo ($formData['shipment_mode'] ?? '') == 'by_air' ? 'selected' : ''; ?>>By Air</option>
                                    <option value="from_epz" <?php echo ($formData['shipment_mode'] ?? '') == 'from_epz' ? 'selected' : ''; ?>>From EPZ</option>
                                    <option value="from_local_warehouse" <?php echo ($formData['shipment_mode'] ?? '') == 'from_local_warehouse' ? 'selected' : ''; ?>>From Local Supplier's Warehouse</option>
                                </select>
                            </div>

                            <div class="form-grid" id="shipment-docs">
                                <div class="form-group" id="bl-field" style="display: none;">
                                    <label>BL Number (Bill of Lading) *</label>
                                    <input type="text" name="bl_number" value="<?php echo htmlspecialchars($formData['bl_number'] ?? ''); ?>" placeholder="For sea shipments" <?php echo $dis; ?>>
                                </div>
                                <div class="form-group" id="fcr-field" style="display: none;">
                                    <label>FCR Details/Number</label>
                                    <textarea name="fcr_details" rows="2" placeholder="FCR details" <?php echo $dis; ?>><?php echo htmlspecialchars($formData['fcr_details'] ?? ''); ?></textarea>
                                </div>
                                <div class="form-group" id="truck-field" style="display: none;">
                                    <label>Truck Receipt Number *</label>
                                    <input type="text" name="truck_receipt_number" value="<?php echo htmlspecialchars($formData['truck_receipt_number'] ?? ''); ?>" placeholder="For road/EPZ shipments" <?php echo $dis; ?>>
                                </div>
                                <div class="form-group" id="airway-field" style="display: none;">
                                    <label>Airway Bill Number *</label>
                                    <input type="text" name="airway_bill_number" value="<?php echo htmlspecialchars($formData['airway_bill_number'] ?? ''); ?>" placeholder="For air shipments" <?php echo $dis; ?>>
                                </div>
                            </div>

                            <div id="container-section" style="display: none;">
                            <h4 style="margin-top: 20px;">Container Type (For Sea Only)</h4>
                            <div class="container-types">
                                <label class="container-type <?php echo ($formData['container_type'] ?? '') == 'fcl' ? 'selected' : ''; ?>">
                                    <input type="radio" name="container_type" value="fcl" <?php echo ($formData['container_type'] ?? '') == 'fcl' ? 'checked' : ''; ?> onchange="this.closest('.container-type').classList.add('selected')" <?php echo $dis; ?>>
                                    <h4>FCL</h4>
                                    <p>Full Container Load<br>4 days + 14 days rule</p>
                                </label>
                                <label class="container-type <?php echo ($formData['container_type'] ?? '') == 'lcl' ? 'selected' : ''; ?>">
                                    <input type="radio" name="container_type" value="lcl" <?php echo ($formData['container_type'] ?? '') == 'lcl' ? 'checked' : ''; ?> onchange="this.closest('.container-type').classList.add('selected')" <?php echo $dis; ?>>
                                    <h4>LCL</h4>
                                    <p>Loose Container Load<br>Goes to shed first</p>
                                </label>
                                <label class="container-type <?php echo ($formData['container_type'] ?? '') == 'bulk' ? 'selected' : ''; ?>">
                                    <input type="radio" name="container_type" value="bulk" <?php echo ($formData['container_type'] ?? '') == 'bulk' ? 'checked' : ''; ?> onchange="this.closest('.container-type').classList.add('selected')" <?php echo $dis; ?>>
                                    <h4>Bulk</h4>
                                    <p>Bulk shipment</p>
                                </label>
                            </div>
                            </div>

                            <h4 style="margin-top: 20px;">Shipped Items</h4>
                            <table class="items-table">
                                <thead>
                                    <tr>
                                        <th>Item Code</th>
                                        <th>Item Name</th>
                                        <th>Ordered Qty</th>
                                        <th>Previously Shipped</th>
                                        <th>Remaining</th>
                                        <th>Ship This Time *</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($poItems as $item):
                                    $orderedQty = floatval($item['ordered_qty']);
                                    $prevShipped = $otherShippedByItem[$item['id']] ?? 0;
                                    $remainingQty = $orderedQty - $prevShipped;
                                    if ($remainingQty < 0) $remainingQty = 0;
                                    $currentQty = $currentShippedItems[$item['id']] ?? '';
                                ?>
                                <tr>
                                    <td><code><?php echo htmlspecialchars($item['item_code']); ?></code></td>
                                    <td><?php echo htmlspecialchars($item['item_name']); ?></td>
                                    <td style="text-align: right;"><?php echo number_format($orderedQty, 2); ?></td>
                                    <td style="text-align: right;">
                                        <?php if ($prevShipped > 0): ?>
                                            <span class="remaining-info"><?php echo number_format($prevShipped, 2); ?></span>
                                        <?php else: ?>
                                            <span style="color: #bdc3c7;">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="text-align: right;">
                                        <span class="remaining-info <?php echo $remainingQty > 0 ? 'shortage' : 'fulfilled'; ?>">
                                            <?php echo number_format($remainingQty, 2); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <input type="number" name="shipped_qty[<?php echo $item['id']; ?>]"
                                               value="<?php echo $currentQty; ?>"
                                               step="0.01" min="0" max="<?php echo $remainingQty; ?>" <?php echo $dis; ?>>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                            <?php if (($selectedPO['import_type'] ?? '') == 'im7'): ?>
                            <p style="color: #9b59b6; font-size: 12px;">IM7 Bond: If shipped qty exceeds bond quota, notification will be sent to Bond Dept.</p>
                            <?php endif; ?>

                            <div class="form-group" style="margin-top: 15px;">
                                <label>Comment / Remarks</label>
                                <textarea name="shipment_comment" rows="3" style="width:100%; padding:10px; border:1px solid #ddd; border-radius:5px; font-family:inherit; font-size:14px;" placeholder="Add any notes or comments about the shipment..." <?php echo $dis; ?>><?php echo htmlspecialchars($formData['shipment_comment'] ?? ''); ?></textarea>
                            </div>
                        </div>

                        <div style="display: flex; gap: 15px; margin-top: 20px;">
                            <?php if (!$shipmentLocked): ?>
                            <button type="submit" name="save_data" class="btn btn-success">Save Shipment</button>
                            <?php endif; ?>
                            <?php
                            $hasDoc = $selectedShipment && (
                                !empty($selectedShipment['bl_number']) ||
                                !empty($selectedShipment['truck_receipt_number']) ||
                                !empty($selectedShipment['airway_bill_number']) ||
                                ($selectedShipment['shipment_mode'] ?? '') == 'from_local_warehouse'
                            );
                            if ($hasDoc && !$shipmentLocked):
                            ?>
                            <a href="09-5-finance-amount.php?po_id=<?php echo $selectedPoId; ?>&shipment_id=<?php echo $selectedShipmentId; ?>" class="btn btn-primary">Next: Finance Amount (9.5) &rarr;</a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
                <?php else: ?>
                <div style="text-align: center; padding: 50px; color: #7f8c8d;"><h3>Select a PO</h3></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>
<?php include 'includes/footer.php'; ?>
<script>
document.querySelectorAll('.container-type').forEach(ct => {
    ct.addEventListener('click', function() {
        document.querySelectorAll('.container-type').forEach(c => c.classList.remove('selected'));
        this.classList.add('selected');
    });
});

function toggleShipmentFields() {
    const mode = document.getElementById('shipment_mode').value;
    const blField = document.getElementById('bl-field');
    const fcrField = document.getElementById('fcr-field');
    const truckField = document.getElementById('truck-field');
    const airwayField = document.getElementById('airway-field');
    const containerSection = document.getElementById('container-section');

    blField.style.display = 'none';
    fcrField.style.display = 'none';
    truckField.style.display = 'none';
    airwayField.style.display = 'none';
    containerSection.style.display = 'none';

    if (mode === 'by_sea') {
        blField.style.display = 'block';
        fcrField.style.display = 'block';
        containerSection.style.display = 'block';
    } else if (mode === 'by_road' || mode === 'from_epz') {
        truckField.style.display = 'block';
    } else if (mode === 'by_air') {
        airwayField.style.display = 'block';
    }
}

document.addEventListener('DOMContentLoaded', function() {
    toggleShipmentFields();
});
</script>
