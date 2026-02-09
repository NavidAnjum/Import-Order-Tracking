<?php
/**
 * Master Data - Units & Lien Banks
 */
require_once '../auth/session.php';
requireLogin();

// Allow access via explicit page entry in roleAccess
$allowedPages = getUserAccessiblePages();
if (!in_array('master_data/index.php', $allowedPages, true)) {
    $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https" : "http";
    $host = $_SERVER['HTTP_HOST'];
    $baseUrl = $protocol . "://" . $host . dirname($_SERVER['PHP_SELF']);
    $baseUrl = str_replace('/master_data', '', $baseUrl);
    header('Location: ' . $baseUrl . '/auth/access-denied.php');
    exit();
}

$conn = getDBConnection();
$message = '';
$messageType = '';

// Helper: table checks
function tableExists($conn, $table) {
    $safe = $conn->real_escape_string($table);
    $res = $conn->query("SHOW TABLES LIKE '$safe'");
    return $res && $res->num_rows > 0;
}

$units = [];
$lienBanks = [];
$unitBankMap = [];
$hasUnits = tableExists($conn, 'units');
$hasLienBanks = tableExists($conn, 'lien_banks');
$hasUnitLienBanks = tableExists($conn, 'unit_lien_banks');
$dbName = '';
$dbRes = $conn->query("SELECT DATABASE() as db_name");
if ($dbRes && $row = $dbRes->fetch_assoc()) {
    $dbName = $row['db_name'] ?? '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['add_unit'])) {
        $name = trim($_POST['unit_name'] ?? '');
        if ($name !== '') {
            $stmt = $conn->prepare("INSERT INTO units (name) VALUES (?)");
            if ($stmt) {
                $stmt->bind_param("s", $name);
                if ($stmt->execute()) {
                    $message = 'Unit added.';
                    $messageType = 'success';
                } else {
                    $message = 'Failed to add unit: ' . $stmt->error;
                    $messageType = 'error';
                }
                $stmt->close();
            } else {
                $message = 'Failed to add unit: ' . $conn->error;
                $messageType = 'error';
            }
        }
    } elseif (isset($_POST['add_lien_bank'])) {
        $name = trim($_POST['bank_name'] ?? '');
        if ($name !== '') {
            $stmt = $conn->prepare("INSERT INTO lien_banks (name) VALUES (?)");
            if ($stmt) {
                $stmt->bind_param("s", $name);
                if ($stmt->execute()) {
                    $message = 'Lien bank added.';
                    $messageType = 'success';
                } else {
                    $message = 'Failed to add lien bank: ' . $stmt->error;
                    $messageType = 'error';
                }
                $stmt->close();
            } else {
                $message = 'Failed to add lien bank: ' . $conn->error;
                $messageType = 'error';
            }
        }
    } elseif (isset($_POST['add_unit_bank'])) {
        $unitId = intval($_POST['map_unit_id'] ?? 0);
        $bankId = intval($_POST['map_bank_id'] ?? 0);
        if ($unitId > 0 && $bankId > 0) {
            $stmt = $conn->prepare("INSERT IGNORE INTO unit_lien_banks (unit_id, lien_bank_id) VALUES (?, ?)");
            if ($stmt) {
                $stmt->bind_param("ii", $unitId, $bankId);
                if ($stmt->execute()) {
                    $message = 'Unit to bank mapping added.';
                    $messageType = 'success';
                } else {
                    $message = 'Failed to map unit to bank: ' . $stmt->error;
                    $messageType = 'error';
                }
                $stmt->close();
            } else {
                $message = 'Failed to map unit to bank: ' . $conn->error;
                $messageType = 'error';
            }
        }
    }
}

if ($hasUnits) {
    $uRes = $conn->query("SELECT id, name FROM units ORDER BY name ASC");
    if ($uRes) {
        while ($row = $uRes->fetch_assoc()) {
            $units[] = $row;
        }
    }
}
if ($hasLienBanks) {
    $bRes = $conn->query("SELECT id, name FROM lien_banks ORDER BY name ASC");
    if ($bRes) {
        while ($row = $bRes->fetch_assoc()) {
            $lienBanks[] = $row;
        }
    }
}
if ($hasUnitLienBanks && $hasLienBanks) {
    $ubRes = $conn->query("SELECT ub.unit_id, b.name as bank_name 
                           FROM unit_lien_banks ub 
                           JOIN lien_banks b ON b.id = ub.lien_bank_id
                           ORDER BY b.name ASC");
    if ($ubRes) {
        while ($row = $ubRes->fetch_assoc()) {
            $unit_id = intval($row['unit_id']);
            if (!isset($unitBankMap[$unit_id])) {
                $unitBankMap[$unit_id] = [];
            }
            $unitBankMap[$unit_id][] = $row['bank_name'];
        }
    }
}

$conn->close();
?>

<?php include '../includes/head.php'; ?>
<?php include __DIR__ . '/sidebar.php'; ?>
<?php include '../includes/header.php'; ?>

<style>
    .master-section {
        background: #fff;
        border: 2px solid #e1e8f0;
        border-radius: 12px;
        padding: 20px;
        margin-bottom: 20px;
    }
    .master-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
        gap: 15px;
    }
    .master-card {
        border: 1px solid #e9ecef;
        border-radius: 10px;
        padding: 15px;
    }
    .master-card h4 { margin: 0 0 10px 0; }
    .master-card form { display: flex; gap: 8px; }
    .master-card input, .master-card select {
        width: 100%;
        padding: 8px 10px;
        border: 1px solid #ddd;
        border-radius: 6px;
    }
    .master-card button {
        padding: 8px 12px;
        background: #2ecc71;
        color: white;
        border: none;
        border-radius: 6px;
        cursor: pointer;
        white-space: nowrap;
    }
    .master-card button:hover { background: #27ae60; }
    .master-list { margin-top: 10px; font-size: 13px; color: #444; }
    .master-note { font-size: 12px; color: #7f8c8d; margin-top: 6px; }
    .master-alert.success { color: #155724; background: #d4edda; padding: 8px 10px; border-radius: 6px; margin-bottom: 10px; }
    .master-alert.error { color: #721c24; background: #f8d7da; padding: 8px 10px; border-radius: 6px; margin-bottom: 10px; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>Master Data</h1>
        <p style="color:#7f8c8d;">Manage Units, Lien Banks, and mappings.</p>
        <?php if ($dbName): ?>
            <p style="color:#7f8c8d; font-size:12px;">DB: <?php echo htmlspecialchars($dbName); ?></p>
        <?php endif; ?>
        
        <div class="master-section">
            <?php if ($message): ?>
                <div class="master-alert <?php echo $messageType; ?>"><?php echo htmlspecialchars($message); ?></div>
            <?php endif; ?>
            <?php if (!$hasUnits || !$hasLienBanks || !$hasUnitLienBanks): ?>
                <div class="master-note">
                    Warning: one or more tables are missing in this DB. Forms will show, but inserts will fail until `units`, `lien_banks`, and `unit_lien_banks` exist.
                </div>
            <?php endif; ?>
            <?php if (!$hasUnits || !$hasLienBanks || !$hasUnitLienBanks): ?>
                <div class="master-note">
                    Warning: one or more tables are missing in this DB. Forms will show, but inserts will fail until `units`, `lien_banks`, and `unit_lien_banks` exist.
                </div>
            <?php endif; ?>
            <div class="master-grid">
                <div class="master-card">
                    <h4>Add Unit</h4>
                    <form method="POST">
                        <input type="text" name="unit_name" placeholder="Unit name" required>
                        <button type="submit" name="add_unit">Add</button>
                    </form>
                    <div class="master-list">
                        <?php if (!empty($units)): ?>
                            <?php echo implode(', ', array_map(fn($u) => htmlspecialchars($u['name']), $units)); ?>
                        <?php else: ?>
                            No units yet.
                        <?php endif; ?>
                    </div>
                </div>
                <div class="master-card">
                    <h4>Add Lien Bank</h4>
                    <form method="POST">
                        <input type="text" name="bank_name" placeholder="Bank name" required>
                        <button type="submit" name="add_lien_bank">Add</button>
                    </form>
                    <div class="master-list">
                        <?php if (!empty($lienBanks)): ?>
                            <?php echo implode(', ', array_map(fn($b) => htmlspecialchars($b['name']), $lienBanks)); ?>
                        <?php else: ?>
                            No lien banks yet.
                        <?php endif; ?>
                    </div>
                </div>
                <div class="master-card">
                    <h4>Map Unit → Bank</h4>
                    <form method="POST">
                        <select name="map_unit_id" required>
                            <option value="">Select Unit</option>
                            <?php foreach ($units as $u): ?>
                                <option value="<?php echo $u['id']; ?>"><?php echo htmlspecialchars($u['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <select name="map_bank_id" required>
                            <option value="">Select Bank</option>
                            <?php foreach ($lienBanks as $b): ?>
                                <option value="<?php echo $b['id']; ?>"><?php echo htmlspecialchars($b['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" name="add_unit_bank">Map</button>
                    </form>
                    <div class="master-list">
                        <?php if (!empty($unitBankMap)): ?>
                            <?php foreach ($units as $u): ?>
                                <?php if (!empty($unitBankMap[$u['id']])): ?>
                                    <div><strong><?php echo htmlspecialchars($u['name']); ?>:</strong> <?php echo htmlspecialchars(implode(', ', $unitBankMap[$u['id']])); ?></div>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        <?php else: ?>
                            No mappings yet.
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</main>

<?php include '../includes/footer.php'; ?>
