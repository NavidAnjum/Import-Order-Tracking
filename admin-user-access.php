<?php
/**
 * Admin - User & Page Access
 */
require_once 'auth/session.php';
requirePageAccess(__FILE__);

if (intval($_SESSION['user_id'] ?? 0) !== 1) {
    header('Location: /import_order_tracking/auth/access-denied.php');
    exit();
}

$conn = getDBConnection();
$message = '';
$messageType = '';

$conn->query("CREATE TABLE IF NOT EXISTS user_page_access (
    user_id INT NOT NULL,
    page VARCHAR(150) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, page)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Create user
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_user'])) {
    $username = trim($_POST['username'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $first_name = trim($_POST['first_name'] ?? '');
    $last_name = trim($_POST['last_name'] ?? '');
    $department_id = intval($_POST['department_id'] ?? 0);
    $role_id = intval($_POST['role_id'] ?? 0);

    if ($username && $email && $password && $role_id > 0) {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $conn->prepare("INSERT INTO users (username, email, password_hash, first_name, last_name, department_id, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)");
        if ($stmt) {
            $stmt->bind_param("sssssi", $username, $email, $hash, $first_name, $last_name, $department_id);
            if ($stmt->execute()) {
                $newUserId = $stmt->insert_id;
                $stmt->close();
                $stmt2 = $conn->prepare("INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)");
                if ($stmt2) {
                    $stmt2->bind_param("ii", $newUserId, $role_id);
                    $stmt2->execute();
                    $stmt2->close();
                }
                $message = 'User created.';
                $messageType = 'success';
            } else {
                $message = 'Failed to create user: ' . $stmt->error;
                $messageType = 'error';
            }
        }
    } else {
        $message = 'Username, email, password and role are required.';
        $messageType = 'error';
    }
}

// Save page access
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_access'])) {
    $user_id = intval($_POST['access_user_id'] ?? 0);
    $pages = $_POST['pages'] ?? [];

    if ($user_id > 0) {
        $conn->query("DELETE FROM user_page_access WHERE user_id = $user_id");
        if (!empty($pages)) {
            $stmt = $conn->prepare("INSERT INTO user_page_access (user_id, page) VALUES (?, ?)");
            if ($stmt) {
                foreach ($pages as $page) {
                    $page = trim($page);
                    if ($page !== '') {
                        $stmt->bind_param("is", $user_id, $page);
                        $stmt->execute();
                    }
                }
                $stmt->close();
            }
        }
        $message = 'Page access updated.';
        $messageType = 'success';
    }
}

// Data for UI
$departments = [];
$roles = [];
$users = [];

$res = $conn->query("SELECT id, name FROM departments ORDER BY name ASC");
if ($res) { while ($row = $res->fetch_assoc()) { $departments[] = $row; } }

$res = $conn->query("SELECT id, name FROM roles ORDER BY name ASC");
if ($res) { while ($row = $res->fetch_assoc()) { $roles[] = $row; } }

$res = $conn->query("SELECT u.id, u.username, u.email, u.first_name, u.last_name, u.is_active, r.name as role_name
                     FROM users u
                     LEFT JOIN user_roles ur ON ur.user_id = u.id
                     LEFT JOIN roles r ON r.id = ur.role_id
                     ORDER BY u.id ASC");
if ($res) { while ($row = $res->fetch_assoc()) { $users[] = $row; } }

$availablePages = [];
$roleAccess = getRoleAccess();
foreach ($roleAccess as $pages) {
    foreach ($pages as $p) {
        $availablePages[$p] = true;
    }
}
$availablePages['dashboard.php'] = true;
$availablePages['master_data/index.php'] = true;
$availablePages['admin-user-access.php'] = true;
$availablePages = array_keys($availablePages);
	sort($availablePages);

$selectedUserId = intval($_GET['user_id'] ?? 0);
$userPages = [];
if ($selectedUserId > 0) {
    $res = $conn->query("SELECT page FROM user_page_access WHERE user_id = $selectedUserId");
    if ($res) { while ($row = $res->fetch_assoc()) { $userPages[] = $row['page']; } }
}

$conn->close();
?>

<?php include 'includes/head.php'; ?>
<?php include 'includes/sidebar.php'; ?>
<?php include 'includes/header.php'; ?>

<style>
    .alert { padding: 12px; border-radius: 6px; margin-bottom: 15px; }
    .success { background: #d4edda; color: #155724; }
    .error { background: #f8d7da; color: #721c24; }
    .grid { display: grid; grid-template-columns: 420px 1fr; gap: 20px; }
    .card { background: #fff; border: 2px solid #e1e8f0; border-radius: 10px; padding: 20px; }
    .card h3 { margin-top: 0; }
    .form-group { margin-bottom: 12px; }
    .form-group label { display: block; font-weight: 600; margin-bottom: 5px; font-size: 13px; }
    .form-group input, .form-group select { width: 100%; padding: 8px 10px; border: 1px solid #ddd; border-radius: 6px; }
    .btn { padding: 10px 18px; border-radius: 6px; border: none; cursor: pointer; font-weight: 600; }
    .btn-success { background: #27ae60; color: #fff; }
    .btn-primary { background: #3498db; color: #fff; text-decoration: none; }
    .user-list { max-height: 400px; overflow: auto; border: 1px solid #eee; border-radius: 6px; }
    .user-item { padding: 10px; border-bottom: 1px solid #f0f0f0; cursor: pointer; }
    .user-item:hover { background: #f8f9fa; }
    .page-list { columns: 2; }
    .page-item { break-inside: avoid; margin-bottom: 6px; }
</style>

<main class="main-content">
    <div class="content-box">
        <h1>User Management</h1>
        <?php if ($message): ?><div class="alert <?php echo $messageType; ?>"><?php echo htmlspecialchars($message); ?></div><?php endif; ?>

        <div class="grid">
            <div class="card">
                <h3>Create User</h3>
                <form method="POST">
                    <div class="form-group">
                        <label>Username *</label>
                        <input type="text" name="username" required>
                    </div>
                    <div class="form-group">
                        <label>Email *</label>
                        <input type="email" name="email" required>
                    </div>
                    <div class="form-group">
                        <label>Password *</label>
                        <input type="password" name="password" required>
                    </div>
                    <div class="form-group">
                        <label>First Name</label>
                        <input type="text" name="first_name">
                    </div>
                    <div class="form-group">
                        <label>Last Name</label>
                        <input type="text" name="last_name">
                    </div>
                    <div class="form-group">
                        <label>Department</label>
                        <select name="department_id">
                            <option value="0">Select</option>
                            <?php foreach ($departments as $d): ?>
                                <option value="<?php echo $d['id']; ?>"><?php echo htmlspecialchars($d['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Role *</label>
                        <select name="role_id" required>
                            <option value="">Select</option>
                            <?php foreach ($roles as $r): ?>
                                <option value="<?php echo $r['id']; ?>"><?php echo htmlspecialchars($r['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button class="btn btn-success" type="submit" name="create_user">Create User</button>
                </form>
            </div>

            <div class="card">
                <h3>User Page Access</h3>
                <div class="user-list">
                    <?php foreach ($users as $u): ?>
                        <div class="user-item" onclick="location.href='admin-user-access.php?user_id=<?php echo $u['id']; ?>'">
                            <strong>#<?php echo $u['id']; ?> <?php echo htmlspecialchars($u['username']); ?></strong><br>
                            <small><?php echo htmlspecialchars($u['email']); ?> | <?php echo htmlspecialchars($u['role_name'] ?? ''); ?></small>
                        </div>
                    <?php endforeach; ?>
                </div>

                <?php if ($selectedUserId > 0): ?>
                <form method="POST" style="margin-top: 15px;">
                    <input type="hidden" name="access_user_id" value="<?php echo $selectedUserId; ?>">
                    <div class="page-list">
                        <?php foreach ($availablePages as $p): ?>
                            <div class="page-item">
                                <label>
                                    <input type="checkbox" name="pages[]" value="<?php echo htmlspecialchars($p); ?>" <?php echo in_array($p, $userPages) ? 'checked' : ''; ?>>
                                    <?php echo htmlspecialchars($p); ?>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div style="margin-top: 10px;">
                        <button class="btn btn-primary" type="submit" name="save_access">Save Access</button>
                    </div>
                </form>
                <?php else: ?>
                    <p style="color:#7f8c8d; margin-top:10px;">Select a user to edit page access.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>

<?php include 'includes/footer.php'; ?>
