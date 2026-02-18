<header class="app-header">
    <div class="user-info">
        <span>Welcome, <?php echo $_SESSION['user_name'] ?? 'User'; ?>!</span>
        <a href="auth/logout.php">Logout</a>
    </div>
</header>
