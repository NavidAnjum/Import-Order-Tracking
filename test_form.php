<?php
// Simple test to verify form submission works
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $test = $_POST['test_field'] ?? 'NOT SET';
    file_put_contents(__DIR__ . '/test_debug.log', date('Y-m-d H:i:s') . " - Form submitted! Test field: $test\n", FILE_APPEND);
    echo "<div style='background: green; color: white; padding: 20px;'>✓ Form submission WORKS! Test field value: $test</div>";
}
?>
<!DOCTYPE html>
<html>
<head>
    <title>Form Test</title>
</head>
<body>
    <h1>Form Submission Test</h1>
    <form method="POST">
        <input type="text" name="test_field" value="Hello" required>
        <button type="submit" name="save_data" style="background: green; color: white; padding: 10px 20px;">Test Submit</button>
    </form>
</body>
</html>
