<?php
require_once 'auth/config.php';

$conn = getDBConnection();
$po_id = 18; // The PO from your screenshot

$result = $conn->query("SELECT id, po_no, shipment_mode, bl_number, truck_receipt_number, airway_bill_number FROM purchase_orders WHERE id = $po_id");

if ($result && $row = $result->fetch_assoc()) {
    echo "PO #" . $row['po_no'] . " (ID: " . $row['id'] . ")\n";
    echo "==================\n";
    echo "Shipment Mode: " . ($row['shipment_mode'] ?? 'NULL') . "\n";
    echo "BL Number: " . ($row['bl_number'] ?? 'NULL') . "\n";
    echo "Truck Receipt: " . ($row['truck_receipt_number'] ?? 'NULL') . "\n";
    echo "Airway Bill: " . ($row['airway_bill_number'] ?? 'NULL') . "\n";
    echo "\n";

    if (empty($row['shipment_mode'])) {
        echo "⚠️ ISSUE: shipment_mode is NULL!\n";
        echo "This PO needs to have its shipment_mode set.\n";
        echo "\n";
        echo "Go back to Step 9 (Shipment) and select the shipment mode again, then save.\n";
    } else {
        echo "✓ Shipment mode is set: " . $row['shipment_mode'] . "\n";
    }
} else {
    echo "PO not found.\n";
}

$conn->close();
?>
