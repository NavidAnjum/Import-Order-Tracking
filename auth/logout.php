<?php
session_start();

// Store user info before destroying session (optional for logging)
$user_id = $_SESSION['user_id'] ?? null;

// Destroy session
session_unset();
session_destroy();

// Redirect to login page
header('Location: ../index.php');
exit();
?>