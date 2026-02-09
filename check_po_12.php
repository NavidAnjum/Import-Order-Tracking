<?php
require_once 'auth/config.php';

$conn = getDBConnection();
$po_id = 12; // Navid New test PO

echo "Checking PO #12 (Navid New test):\n";
echo "===================================\n\n";

$result = $conn->query("SELECT
    id,
    po_no,
    shipment_mode,
    bl_number,
    truck_receipt_number,
    airway_bill_number,
    ship_on_board_date,
    status
FROM purchase_orders WHERE id = $po_id");

if ($result && $row = $result->fetch_assoc()) {
    echo "PO Number: " . $row['po_no'] . "\n";
    echo "Status: " . $row['status'] . "\n";
    echo "Shipment Mode: " . ($row['shipment_mode'] ?? 'NULL') . "\n";
    echo "Truck Receipt: " . ($row['truck_receipt_number'] ?? 'NULL') . "\n";
    echo "BL Number: " . ($row['bl_number'] ?? 'NULL') . "\n";
    echo "Airway Bill: " . ($row['airway_bill_number'] ?? 'NULL') . "\n\n";

    // Check if Next button should appear
    $hasDoc = !empty($row['bl_number']) || !empty($row['truck_receipt_number']) || !empty($row['airway_bill_number']);

    echo "Should 'Next' button appear? " . ($hasDoc ? "YES ✓" : "NO ✗") . "\n\n";

    if ($hasDoc) {
        // Check routing
        if (in_array($row['shipment_mode'] ?? '', ['by_road', 'by_air', 'from_epz', 'from_local_warehouse'])) {
            echo "✓ Should route to: 10-commercial-endorsed-docs.php (Endorsed Copy Documents)\n";
        } else {
            echo "✗ Will route to: 10-commercial-docs.php (Original Documents)\n";
        }
    } else {
        echo "⚠️  No document numbers saved - cannot proceed to next step\n";
    }
} else {
    echo "PO not found\n";
}

$conn->close();
?>
