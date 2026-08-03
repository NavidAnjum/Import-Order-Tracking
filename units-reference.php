<?php
/**
 * Unit/division reference manager.
 */
error_reporting(0);
ini_set('display_errors', '0');
if (function_exists('mysqli_report')) {
    mysqli_report(MYSQLI_REPORT_OFF);
}

require_once 'auth/session.php';
requireLogin();

$conn = getDBConnection();
$conn->set_charset('utf8mb4');

$search = trim($_GET['search'] ?? '');
$page = max(1, intval($_GET['page'] ?? 1));
$perPage = 25;
$offset = ($page - 1) * $perPage;
$message = '';
$messageType = '';

function unitsTableExists($conn) {
    $res = $conn->query("SHOW TABLES LIKE 'division_info'");
    return $res && $res->num_rows > 0;
}

$hasTable = unitsTableExists($conn);
$totalRecords = 0;
$totalPages = 1;
$units = [];
$editUnit = null;

if ($hasTable && isset($_GET['edit'])) {
    $editId = intval($_GET['edit']);
    $stmt = $conn->prepare("SELECT id, division_name, division_full_name, division_address, division_location FROM division_info WHERE id = ? LIMIT 1");
    if ($stmt) {
        $stmt->bind_param("i", $editId);
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result) {
            $editUnit = $result->fetch_assoc();
        }
        $stmt->close();
    }
}

if ($hasTable && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $divisionName = trim($_POST['division_name'] ?? '');
    $fullName = trim($_POST['division_full_name'] ?? '');
    $address = trim($_POST['division_address'] ?? '');
    $location = trim($_POST['division_location'] ?? '');

    if ($divisionName === '') {
        $message = 'Unit is required.';
        $messageType = 'error';
    } elseif (isset($_POST['create_unit'])) {
        $stmt = $conn->prepare("INSERT INTO division_info (division_name, division_full_name, division_address, division_location, recording_time) VALUES (?, ?, ?, ?, NOW())");
        if ($stmt) {
            $stmt->bind_param("ssss", $divisionName, $fullName, $address, $location);
            if ($stmt->execute()) {
                $message = 'Unit created successfully.';
                $messageType = 'success';
            } else {
                $message = 'Failed to create unit: ' . $stmt->error;
                $messageType = 'error';
            }
            $stmt->close();
        }
    } elseif (isset($_POST['update_unit'])) {
        $id = intval($_POST['id'] ?? 0);
        if ($id > 0) {
            $stmt = $conn->prepare("UPDATE division_info SET division_name = ?, division_full_name = ?, division_address = ?, division_location = ?, recording_time = NOW() WHERE id = ?");
            if ($stmt) {
                $stmt->bind_param("ssssi", $divisionName, $fullName, $address, $location, $id);
                if ($stmt->execute()) {
                    $message = 'Unit updated successfully.';
                    $messageType = 'success';
                    $editUnit = null;
                } else {
                    $message = 'Failed to update unit: ' . $stmt->error;
                    $messageType = 'error';
                }
                $stmt->close();
            }
        }
    }
}

if ($hasTable) {
    $where = '';
    if ($search !== '') {
        $searchEscaped = $conn->real_escape_string($search);
        $where = "WHERE division_name LIKE '%$searchEscaped%'
            OR division_full_name LIKE '%$searchEscaped%'
            OR division_address LIKE '%$searchEscaped%'
            OR division_location LIKE '%$searchEscaped%'";
    }

    $countResult = $conn->query("SELECT COUNT(*) AS total FROM division_info $where");
    if ($countResult) {
        $totalRecords = intval($countResult->fetch_assoc()['total'] ?? 0);
    }
    $totalPages = max(1, intval(ceil($totalRecords / $perPage)));

    $result = $conn->query("SELECT id, division_name, division_full_name, division_address, division_location FROM division_info $where ORDER BY id ASC LIMIT $perPage OFFSET $offset");
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $units[] = $row;
        }
    }
} else {
    $message = 'Unit table has not been created yet. Run import_units.php once.';
}

$conn->close();
?>
<?php include 'includes/head.php'; ?>
<?php include 'includes/sidebar.php'; ?>
<?php include 'includes/header.php'; ?>

<style>
    .unit-toolbar {
        display: flex;
        gap: 12px;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        margin: 18px 0;
    }
    .unit-search {
        display: flex;
        gap: 10px;
        min-width: min(520px, 100%);
    }
    .unit-search input {
        width: 100%;
        padding: 11px 12px;
        border: 1px solid #d8dee6;
        border-radius: 6px;
        font-size: 14px;
    }
    .unit-search button,
    .unit-search a {
        border: 0;
        border-radius: 6px;
        padding: 11px 16px;
        font-weight: 600;
        text-decoration: none;
        white-space: nowrap;
    }
    .unit-search button {
        background: #1abc9c;
        color: #fff;
        cursor: pointer;
    }
    .unit-search a {
        background: #eef2f6;
        color: #2c3e50;
    }
    .unit-count {
        color: #6c757d;
        font-size: 13px;
        font-weight: 600;
    }
    .unit-table-wrap {
        overflow-x: auto;
        border: 1px solid #e5eaf0;
        border-radius: 8px;
    }
    .unit-table {
        width: 100%;
        border-collapse: collapse;
        background: #fff;
        min-width: 860px;
    }
    .unit-table th {
        background: #2c3e50;
        color: #fff;
        padding: 12px 14px;
        text-align: left;
        font-size: 13px;
        text-transform: uppercase;
    }
    .unit-table td {
        border-bottom: 1px solid #edf0f3;
        padding: 12px 14px;
        vertical-align: top;
    }
    .unit-table tr:nth-child(even) td {
        background: #f8fafb;
    }
    .unit-code-pill {
        display: inline-block;
        background: #e9f7f4;
        color: #117864;
        border: 1px solid #cceee6;
        border-radius: 4px;
        padding: 4px 8px;
        font-weight: 700;
        white-space: nowrap;
    }
    .unit-alert {
        padding: 12px 14px;
        border-radius: 6px;
        margin: 14px 0;
    }
    .unit-alert.info { background: #fff3cd; color: #856404; }
    .unit-alert.success { background: #d4edda; color: #155724; }
    .unit-alert.error { background: #f8d7da; color: #721c24; }
    .unit-form {
        background: #f8f9fa;
        border: 1px solid #e1e8f0;
        border-radius: 8px;
        padding: 18px;
        margin: 18px 0;
    }
    .unit-form h3 {
        margin: 0 0 14px;
        color: #2c3e50;
    }
    .unit-form-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
        gap: 14px;
    }
    .unit-form label {
        display: block;
        font-weight: 600;
        color: #34495e;
        font-size: 13px;
        margin-bottom: 6px;
    }
    .unit-form input {
        width: 100%;
        padding: 10px 12px;
        border: 1px solid #d8dee6;
        border-radius: 6px;
        box-sizing: border-box;
    }
    .unit-form-actions {
        display: flex;
        gap: 10px;
        margin-top: 14px;
        flex-wrap: wrap;
    }
    .unit-form-actions button,
    .unit-form-actions a,
    .unit-edit-link {
        border: 0;
        border-radius: 6px;
        padding: 9px 14px;
        font-weight: 600;
        text-decoration: none;
        cursor: pointer;
    }
    .unit-form-actions button {
        background: #1abc9c;
        color: #fff;
    }
    .unit-form-actions a {
        background: #eef2f6;
        color: #2c3e50;
    }
    .unit-edit-link {
        background: #ffc107;
        color: #2c3e50;
        display: inline-block;
    }
    .unit-pagination {
        display: flex;
        justify-content: flex-end;
        align-items: center;
        gap: 8px;
        margin-top: 16px;
    }
    .unit-pagination a,
    .unit-pagination span {
        padding: 8px 12px;
        border-radius: 6px;
        text-decoration: none;
        font-size: 13px;
    }
    .unit-pagination a {
        background: #eef2f6;
        color: #2c3e50;
    }
    .unit-pagination span {
        background: #1abc9c;
        color: #fff;
        font-weight: 700;
    }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>Units Reference</h1>
        <p style="color:#6c757d; margin-top:0;">Manage units/divisions imported from unit.sql.</p>

        <?php if ($message): ?>
            <div class="unit-alert <?php echo htmlspecialchars($messageType ?: 'info'); ?>"><?php echo htmlspecialchars($message); ?></div>
        <?php endif; ?>

        <form class="unit-form" method="POST">
            <h3><?php echo $editUnit ? 'Edit Unit' : 'Create Unit'; ?></h3>
            <?php if ($editUnit): ?>
                <input type="hidden" name="id" value="<?php echo intval($editUnit['id']); ?>">
            <?php endif; ?>
            <div class="unit-form-grid">
                <div>
                    <label>Unit *</label>
                    <input type="text" name="division_name" required value="<?php echo htmlspecialchars($editUnit['division_name'] ?? ''); ?>" placeholder="Example: ZUAL">
                </div>
                <div>
                    <label>Full Name</label>
                    <input type="text" name="division_full_name" value="<?php echo htmlspecialchars($editUnit['division_full_name'] ?? ''); ?>" placeholder="Example: Zaber & Zubair Accessories Limited">
                </div>
                <div>
                    <label>Location</label>
                    <input type="text" name="division_location" value="<?php echo htmlspecialchars($editUnit['division_location'] ?? ''); ?>" placeholder="Factory / Head Office">
                </div>
                <div>
                    <label>Address</label>
                    <input type="text" name="division_address" value="<?php echo htmlspecialchars($editUnit['division_address'] ?? ''); ?>" placeholder="Address">
                </div>
            </div>
            <div class="unit-form-actions">
                <button type="submit" name="<?php echo $editUnit ? 'update_unit' : 'create_unit'; ?>">
                    <?php echo $editUnit ? 'Update Unit' : 'Create Unit'; ?>
                </button>
                <?php if ($editUnit): ?>
                    <a href="units-reference.php">Cancel</a>
                <?php endif; ?>
            </div>
        </form>

        <div class="unit-toolbar">
            <form class="unit-search" method="GET">
                <input type="text" name="search" value="<?php echo htmlspecialchars($search); ?>" placeholder="Search unit, full name, address, or location">
                <button type="submit">Search</button>
                <?php if ($search !== ''): ?>
                    <a href="units-reference.php">Clear</a>
                <?php endif; ?>
            </form>
            <div class="unit-count"><?php echo number_format($totalRecords); ?> records</div>
        </div>

        <div class="unit-table-wrap">
            <table class="unit-table">
                <thead>
                    <tr>
                        <th style="width:80px;">ID</th>
                        <th style="width:160px;">Unit</th>
                        <th>Full Name</th>
                        <th>Address</th>
                        <th style="width:150px;">Location</th>
                        <th style="width:110px;">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($units)): ?>
                        <?php foreach ($units as $row): ?>
                            <tr>
                                <td><?php echo intval($row['id']); ?></td>
                                <td><span class="unit-code-pill"><?php echo htmlspecialchars($row['division_name'] ?: '-'); ?></span></td>
                                <td><?php echo htmlspecialchars($row['division_full_name'] ?: '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['division_address'] ?: '-'); ?></td>
                                <td><?php echo htmlspecialchars($row['division_location'] ?: '-'); ?></td>
                                <td><a class="unit-edit-link" href="units-reference.php?<?php echo http_build_query(['edit' => $row['id'], 'search' => $search, 'page' => $page]); ?>">Edit</a></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="6" style="text-align:center; color:#7f8c8d; padding:24px;">No unit records found.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPages > 1): ?>
            <div class="unit-pagination">
                <?php if ($page > 1): ?>
                    <a href="units-reference.php?<?php echo http_build_query(['search' => $search, 'page' => $page - 1]); ?>">Previous</a>
                <?php endif; ?>
                <span>Page <?php echo $page; ?> of <?php echo $totalPages; ?></span>
                <?php if ($page < $totalPages): ?>
                    <a href="units-reference.php?<?php echo http_build_query(['search' => $search, 'page' => $page + 1]); ?>">Next</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</main>

<?php include 'includes/footer.php'; ?>
