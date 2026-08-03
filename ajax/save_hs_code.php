<?php
require_once '../auth/session.php';
header('Content-Type: application/json');

$code = trim($_POST['hs_code'] ?? '');
$desc = trim($_POST['description'] ?? '');
$duty = floatval($_POST['duty_rate'] ?? 0);
$vat  = floatval($_POST['vat_rate'] ?? 0);

if (!$code) {
    echo json_encode(['success' => false, 'error' => 'HS Code is required.']);
    exit;
}

$conn = getDBConnection();
$stmt = $conn->prepare(
    "INSERT INTO hs_codes (code, description, duty_rate, vat_rate)
     VALUES (?, ?, ?, ?)
     ON DUPLICATE KEY UPDATE description = VALUES(description), duty_rate = VALUES(duty_rate), vat_rate = VALUES(vat_rate)"
);
$stmt->bind_param("ssdd", $code, $desc, $duty, $vat);
if ($stmt->execute()) {
    echo json_encode(['success' => true, 'code' => $code]);
} else {
    echo json_encode(['success' => false, 'error' => $conn->error]);
}
$stmt->close();
$conn->close();
