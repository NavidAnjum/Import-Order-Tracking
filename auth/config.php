<?php
// Database configuration
// define('DB_HOST', 'localhost');
// define('DB_USER', 'talhagr1_sim');
// define('DB_PASS', 'DDiiUU@@10ng');
// define('DB_NAME', 'talhagr1_bond');
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_NAME', 'talhagr1_bond');

// Create database connection
function getDBConnection() {
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    if ($conn->connect_error) {
        die("Connection failed: " . $conn->connect_error);
    }
    return $conn;
}

/**
 * Log activity
 */
function logActivity($action, $details = '', $userId = null) {
    $conn = getDBConnection();
    
    if ($userId === null && isset($_SESSION['user_id'])) {
        $userId = $_SESSION['user_id'];
    }
    
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'Unknown';
    $action = $conn->real_escape_string($action);
    $details = $conn->real_escape_string($details);
    
    $sql = "INSERT INTO activity_log (user_id, action, details, ip_address, created_at) 
            VALUES (" . intval($userId) . ", '$action', '$details', '$ip', NOW())";
    $conn->query($sql);
    $conn->close();
}

// Role-based page access configuration
$roleAccess = [
    1 => [ // Admin - Full access
        '01-requisition.php',
        '02-purchase-pi-po.php',
        '2.5-bond-processing.php',
        '03-commercial-bank-submission.php',
        '03-commercial-lc-draft.php',
        '04-finance-clearing.php',
        '04-purchase-buyer-feedback.php',
        '05-commercial-feedback-submission.php',
        '05-commercial-lc-final.php',
        '06-finance-clearing.php',
        '06-shipment.php',
        '07-commercial-docs.php',
        '07-commercial-transmitted-lc.php',
        '08-logistics-cnf.php',
        '08-purchase-lc-to-supplier.php',
        '09-logistics-bond-finance.php',
        '09-shipment.php',
        '09-5-finance-amount.php',
        '10-commercial-docs.php',
        '10-commercial-endorsed-docs.php',
        '10-store-receiving.php',
        '11-logistics-cnf.php',
        '12-logistics-coordination.php',
        '13-logistics-truck-loading.php',
        '14-bond-department.php',
        '15-finance-btma.php',
        '16-store-receiving.php',
        'bond_master.php',
        'bond_master.php',
        'dashboard.php',
        'master_data/index.php',
        'admin-user-access.php',
        'upload.php',
        'local-purchase-chalan.php',
        'local-purchase-bond.php',
        'master_data/items.php',
        'hs-codes.php'
    ],
    2 => [ // Purchase Department
        '02-purchase-pi-po.php',
        '04-purchase-buyer-feedback.php',
        '08-purchase-lc-to-supplier.php',
        'local-purchase-chalan.php',
        'dashboard.php',
        'master_data/index.php',
        'master_data/items.php',
        'hs-codes.php'
    ],
    3 => [ // Commercial Department
        '03-commercial-bank-submission.php',
        '03-commercial-lc-draft.php',
        '05-commercial-feedback-submission.php',
        '05-commercial-lc-final.php',
        '07-commercial-docs.php',
        '07-commercial-transmitted-lc.php',
        '10-commercial-docs.php',
        '10-commercial-endorsed-docs.php',
        'dashboard.php',
        'master_data/index.php',
        'hs-codes.php'
    ],
    4 => [ // Finance Department
        '04-finance-clearing.php',
        '06-finance-clearing.php',
        '09-5-finance-amount.php',
        '09-logistics-bond-finance.php',
        '15-finance-btma.php',
        'dashboard.php',
        'master_data/index.php',
        'hs-codes.php'
    ],
    5 => [ // Logistics Department
        '08-logistics-cnf.php',
        '09-logistics-bond-finance.php',
        '11-logistics-cnf.php',
        '12-logistics-coordination.php',
        '13-logistics-truck-loading.php',
        'dashboard.php',
        'master_data/index.php',
        'hs-codes.php'
    ],
    6 => [ // Store/Warehouse
        '01-requisition.php',
        '10-store-receiving.php',
        '16-store-receiving.php',
        'dashboard.php',
        'master_data/index.php',
        'hs-codes.php'
    ],
    7 => [ // Bond Department
        '14-bond-department.php',
        '2.5-bond-processing.php',
        'local-purchase-bond.php',
        'bond_master.php',
        'upload.php',
        'dashboard.php',
        'master_data/index.php',
        'master_data/items.php',
        'hs-codes.php'
    ]
];

// Get role access configuration
function getRoleAccess() {
    global $roleAccess;
    return $roleAccess;
}
?>
