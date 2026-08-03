<?php
/**
 * Read-only HS Code reference list.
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

function hsTableExists($conn) {
    $res = $conn->query("SHOW TABLES LIKE 'hs_codes'");
    return $res && $res->num_rows > 0;
}

$hasTable = hsTableExists($conn);
$totalRecords = 0;
$totalPages = 1;
$hsCodes = [];

if ($hasTable) {
    $where = '';
    if ($search !== '') {
        $searchEscaped = $conn->real_escape_string($search);
        $where = "WHERE code LIKE '%$searchEscaped%' OR description LIKE '%$searchEscaped%' OR remarks LIKE '%$searchEscaped%'";
    }

    $countResult = $conn->query("SELECT COUNT(*) AS total FROM hs_codes $where");
    if ($countResult) {
        $totalRecords = intval($countResult->fetch_assoc()['total'] ?? 0);
    }
    $totalPages = max(1, intval(ceil($totalRecords / $perPage)));

    $result = $conn->query("SELECT sl_no, description, code, remarks FROM hs_codes $where ORDER BY id ASC LIMIT $perPage OFFSET $offset");
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $hsCodes[] = $row;
        }
    }
} else {
    $message = 'HS code table has not been created yet. Run import_hs_codes.php once.';
}

$conn->close();
?>
<?php include 'includes/head.php'; ?>
<?php include 'includes/sidebar.php'; ?>
<?php include 'includes/header.php'; ?>

<style>
    .hs-toolbar {
        display: flex;
        gap: 12px;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        margin: 18px 0;
    }
    .hs-search {
        display: flex;
        gap: 10px;
        min-width: min(520px, 100%);
    }
    .hs-search input {
        width: 100%;
        padding: 11px 12px;
        border: 1px solid #d8dee6;
        border-radius: 6px;
        font-size: 14px;
    }
    .hs-search button,
    .hs-search a {
        border: 0;
        border-radius: 6px;
        padding: 11px 16px;
        font-weight: 600;
        text-decoration: none;
        white-space: nowrap;
    }
    .hs-search button {
        background: #1abc9c;
        color: #fff;
        cursor: pointer;
    }
    .hs-search a {
        background: #eef2f6;
        color: #2c3e50;
    }
    .hs-count {
        color: #6c757d;
        font-size: 13px;
        font-weight: 600;
    }
    .hs-table-wrap {
        overflow-x: auto;
        border: 1px solid #e5eaf0;
        border-radius: 8px;
    }
    .hs-table {
        width: 100%;
        border-collapse: collapse;
        background: #fff;
        min-width: 760px;
    }
    .hs-table th {
        background: #2c3e50;
        color: #fff;
        padding: 12px 14px;
        text-align: left;
        font-size: 13px;
        text-transform: uppercase;
    }
    .hs-table td {
        border-bottom: 1px solid #edf0f3;
        padding: 12px 14px;
        vertical-align: top;
    }
    .hs-table tr:nth-child(even) td {
        background: #f8fafb;
    }
    .hs-code-pill {
        display: inline-block;
        background: #e9f7f4;
        color: #117864;
        border: 1px solid #cceee6;
        border-radius: 4px;
        padding: 4px 8px;
        font-family: Consolas, Monaco, monospace;
        font-weight: 700;
        white-space: nowrap;
    }
    .hs-alert {
        padding: 12px 14px;
        border-radius: 6px;
        background: #fff3cd;
        color: #856404;
        margin: 14px 0;
    }
    .hs-pagination {
        display: flex;
        justify-content: flex-end;
        align-items: center;
        gap: 8px;
        margin-top: 16px;
    }
    .hs-pagination a,
    .hs-pagination span {
        padding: 8px 12px;
        border-radius: 6px;
        text-decoration: none;
        font-size: 13px;
    }
    .hs-pagination a {
        background: #eef2f6;
        color: #2c3e50;
    }
    .hs-pagination span {
        background: #1abc9c;
        color: #fff;
        font-weight: 700;
    }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>HS Code Reference</h1>
        <p style="color:#6c757d; margin-top:0;">Read-only list of HS codes and item descriptions imported from the uploaded file.</p>

        <?php if ($message): ?>
            <div class="hs-alert"><?php echo htmlspecialchars($message); ?></div>
        <?php endif; ?>

        <div class="hs-toolbar">
            <form class="hs-search" method="GET">
                <input type="text" name="search" value="<?php echo htmlspecialchars($search); ?>" placeholder="Search HS code, description, or remarks">
                <button type="submit">Search</button>
                <?php if ($search !== ''): ?>
                    <a href="hs-codes.php">Clear</a>
                <?php endif; ?>
            </form>
            <div class="hs-count"><?php echo number_format($totalRecords); ?> records</div>
        </div>

        <div class="hs-table-wrap">
            <table class="hs-table">
                <thead>
                    <tr>
                        <th style="width:80px;">SL</th>
                        <th>Description of Goods</th>
                        <th style="width:180px;">HS Code</th>
                        <th>Remarks</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($hsCodes)): ?>
                        <?php foreach ($hsCodes as $row): ?>
                            <tr>
                                <td><?php echo $row['sl_no'] !== null && $row['sl_no'] !== '' ? intval($row['sl_no']) : '-'; ?></td>
                                <td><?php echo htmlspecialchars($row['description']); ?></td>
                                <td><span class="hs-code-pill"><?php echo htmlspecialchars($row['code']); ?></span></td>
                                <td><?php echo htmlspecialchars($row['remarks'] ?: '-'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="4" style="text-align:center; color:#7f8c8d; padding:24px;">No HS code records found.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPages > 1): ?>
            <div class="hs-pagination">
                <?php if ($page > 1): ?>
                    <a href="hs-codes.php?<?php echo http_build_query(['search' => $search, 'page' => $page - 1]); ?>">Previous</a>
                <?php endif; ?>
                <span>Page <?php echo $page; ?> of <?php echo $totalPages; ?></span>
                <?php if ($page < $totalPages): ?>
                    <a href="hs-codes.php?<?php echo http_build_query(['search' => $search, 'page' => $page + 1]); ?>">Next</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</main>

<?php include 'includes/footer.php'; ?>
