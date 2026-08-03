<header class="app-header">
    <div class="user-info">
        <span>Welcome, <?php echo $_SESSION['user_name'] ?? 'User'; ?>!</span>
        <a href="auth/change-password.php" style="margin-right: 10px;">Change Password</a>
        <a href="auth/logout.php">Logout</a>
    </div>
</header>
