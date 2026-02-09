<?php
require_once 'auth/config.php';

$conn = getDBConnection();
$sql = file_get_contents('auth/update_shipment_mode.sql');

// Split SQL by semicolons and execute each statement
$statements = array_filter(array_map('trim', explode(';', $sql)));

$success = true;
$errors = [];

foreach ($statements as $statement) {
    if (!empty($statement) && !preg_match('/^--/', $statement)) {
        if (!$conn->query($statement)) {
            $success = false;
            $errors[] = $conn->error;
        }
    }
}

if ($success) {
    echo "✅ Database updated successfully!\n";
    echo "Added fields:\n";
    echo "- shipment_mode\n";
    echo "- truck_receipt_number\n";
    echo "- airway_bill_number\n";
    echo "- fcr_details\n";
    echo "- endorsed_copy_receiving_date\n";
    echo "- endorsed_copy_sharing_date\n";
} else {
    echo "❌ Error updating database:\n";
    foreach ($errors as $error) {
        echo "- $error\n";
    }
}

$conn->close();
?>
