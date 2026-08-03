<?php
// Session management and authentication check
if (session_status() == PHP_SESSION_NONE) {
    session_start();
}

// Get the directory of this file to properly include config
$authDir = __DIR__;
require_once $authDir . '/config.php';
require_once dirname($authDir) . '/includes/currency.php';

// Check if user is logged in
function isLoggedIn() {
    return isset($_SESSION['user_id']) && isset($_SESSION['role_id']);
}

// Check session timeout (30 minutes)
function checkSessionTimeout() {
    $timeout = 1800; // 30 minutes in seconds
    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > $timeout)) {
        session_unset();
        session_destroy();
        return false;
    }
    $_SESSION['last_activity'] = time();
    return true;
}

// Require login - redirect to index.php if not logged in
function requireLogin() {
    if (!isLoggedIn() || !checkSessionTimeout()) {
        // Get the root URL
        $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http";
        $host = $_SERVER['HTTP_HOST'];
        $baseUrl = $protocol . "://" . $host . dirname($_SERVER['PHP_SELF']);
        
        // Remove subdirectories to get project root URL
        $baseUrl = str_replace(['/auth', '/master_data'], '', $baseUrl);
        
        // Redirect to index.php
        header('Location: ' . $baseUrl . '/index.php');
        exit();
    }
}

// Check if user has access to a specific page
function hasPageAccess($page) {
    if (!isLoggedIn()) {
        return false;
    }

    $filename = basename($page);

    // Super admin (user_id = 1) can access admin page
    if (intval($_SESSION['user_id']) === 1 && $filename === 'admin-user-access.php') {
        return true;
    }

    $roleAccess = getRoleAccess();
    $userRoleId = $_SESSION['role_id'];

    // If user-specific access exists, use it
    $conn = getDBConnection();
    $hasTable = false;
    $tableCheck = $conn->query("SHOW TABLES LIKE 'user_page_access'");
    if ($tableCheck && $tableCheck->num_rows > 0) {
        $hasTable = true;
    }

    if ($hasTable) {
        $stmt = $conn->prepare("SELECT COUNT(*) as cnt FROM user_page_access WHERE user_id = ?");
        if ($stmt) {
            $stmt->bind_param("i", $_SESSION['user_id']);
            $stmt->execute();
            $res = $stmt->get_result();
            $row = $res->fetch_assoc();
            $stmt->close();
            if (!empty($row['cnt'])) {
                $stmt2 = $conn->prepare("SELECT COUNT(*) as cnt FROM user_page_access WHERE user_id = ? AND page = ?");
                if ($stmt2) {
                    $stmt2->bind_param("is", $_SESSION['user_id'], $filename);
                    $stmt2->execute();
                    $res2 = $stmt2->get_result();
                    $row2 = $res2->fetch_assoc();
                    $stmt2->close();
                    $conn->close();
                    return !empty($row2['cnt']);
                }
            }
        }
    }
    $conn->close();

    if (isset($roleAccess[$userRoleId]) && in_array($filename, $roleAccess[$userRoleId])) {
        return true;
    }

    return false;
}

// Require page access - redirect if user doesn't have access
function requirePageAccess($page) {
    requireLogin();
    
    if (!hasPageAccess($page)) {
        // Get the root URL
        $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http";
        $host = $_SERVER['HTTP_HOST'];
        $baseUrl = $protocol . "://" . $host . dirname($_SERVER['PHP_SELF']);
        $baseUrl = str_replace(['/auth', '/master_data'], '', $baseUrl);

        // Redirect to access denied
        header('Location: ' . $baseUrl . '/auth/access-denied.php');
        exit();
    }
}

// Get user information
function getCurrentUser() {
    if (!isLoggedIn()) {
        return null;
    }
    
    return [
        'id' => $_SESSION['user_id'],
        'username' => $_SESSION['username'],
        'email' => $_SESSION['email'],
        'full_name' => $_SESSION['full_name'],
        'department_id' => $_SESSION['department_id'],
        'role_id' => $_SESSION['role_id']
    ];
}

// Get accessible pages for current user
function getUserAccessiblePages() {
    if (!isLoggedIn()) {
        return [];
    }
    
    $roleAccess = getRoleAccess();
    $userRoleId = $_SESSION['role_id'];
    
    return $roleAccess[$userRoleId] ?? [];
}

// Get role name
function getRoleName($roleId) {
    $roles = [
        1 => 'Administrator',
        2 => 'Purchase Department',
        3 => 'Commercial Department',
        4 => 'Finance Department',
        5 => 'Logistics Department',
        6 => 'Store/Warehouse',
        7 => 'Bond Department'
    ];
    return $roles[$roleId] ?? 'Unknown Role';
}
?>
