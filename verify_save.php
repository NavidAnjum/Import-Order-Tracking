<?php
require_once 'auth/config.php';

$conn = getDBConnection();
$po_id = 18;

echo "Checking PO #18 current status:\n";
echo "================================\n\n";

$result = $conn->query("SELECT
    po_no,
    shipment_mode,
    bl_number,
    truck_receipt_number,
    airway_bill_number,
    ship_on_board_date
FROM purchase_orders WHERE id = $po_id");

if ($result && $row = $result->fetch_assoc()) {
    echo "PO Number: " . $row['po_no'] . "\n";
    echo "Shipment Mode: " . ($row['shipment_mode'] ?? 'NULL/EMPTY') . "\n";
    echo "Truck Receipt: " . ($row['truck_receipt_number'] ?? 'NULL/EMPTY') . "\n";
    echo "BL Number: " . ($row['bl_number'] ?? 'NULL/EMPTY') . "\n";
    echo "Airway Bill: " . ($row['airway_bill_number'] ?? 'NULL/EMPTY') . "\n";
    echo "Shipment Date: " . ($row['ship_on_board_date'] ?? 'NULL/EMPTY') . "\n\n";

    // Check what route it should take
    echo "Expected Route:\n";
    if (in_array($row['shipment_mode'] ?? '', ['by_road', 'by_air', 'from_epz', 'from_local_warehouse'])) {
        echo "✓ Should go to: 10-commercial-endorsed-docs.php (Endorsed Copy Documents)\n";
    } else {
        echo "✗ Will go to: 10-commercial-docs.php (Original Documents)\n";
        echo "Reason: shipment_mode is '" . ($row['shipment_mode'] ?? 'NULL') . "'\n";
    }
}

$conn->close();
?>
