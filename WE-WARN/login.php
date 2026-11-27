<?php
/**
 * WE-WARN Staff Login
 * Authenticates staff against users table using password_verify().
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';

ensureSession();

if (!empty($_SESSION['user_id'])) {
    header('Location: dashboard.php');
    exit;
}

$errorMessage = null;
$usernameInput = '';
$loggedOutNotice = isset($_GET['logged_out']) && $_GET['logged_out'] === '1';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $usernameInput = trim((string)($_POST['username'] ?? ''));
    $passwordInput = (string)($_POST['password'] ?? '');

    if ($usernameInput === '' || $passwordInput === '') {
        $errorMessage = 'Please enter both username and password.';
    } else {
        $stmt = $pdo->prepare(
            'SELECT user_id, username, password_hash, full_name, role
             FROM users
             WHERE username = ?
             LIMIT 1'
        );
        $stmt->execute([$usernameInput]);
        $user = $stmt->fetch();

        if ($user !== false && password_verify($passwordInput, $user['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['user_id']   = (int)$user['user_id'];
            $_SESSION['username']  = $user['username'];
            $_SESSION['full_name'] = $user['full_name'];
            $_SESSION['role']      = $user['role'];
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

            header('Location: dashboard.php');
            exit;
        }

        $errorMessage = 'Invalid username or password.';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>WE-WARN — Staff Login</title>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>
    <header class="site-header">
        <div class="container header-inner">
            <div class="brand-block">
                <div class="brand-title-row">
                    <span class="brand-badge">WE-WARN</span>
                    <span class="brand-subtitle">Staff Operations &amp; DRRMO Portal</span>
                </div>
                <h1 class="station-title">Authorized Staff Sign-In</h1>
                <p class="station-location">Para&ntilde;aque City &middot; Barangay San Dionisio &middot; Olivarez College Corridor</p>
            </div>
            <nav class="main-nav" aria-label="Primary navigation">
                <a href="index.php" class="nav-link">Public Dashboard</a>
                <a href="simulator.php" class="nav-link">Sensor Simulator</a>
            </nav>
        </div>
    </header>

    <main class="container main-content auth-wrapper">
        <section class="card auth-card">
            <h2>Sign In to Staff Dashboard</h2>
            <p class="section-subtext">Access role-based flood telemetry, sensor node controls, and field deployment views.</p>

            <?php if ($loggedOutNotice): ?>
                <div class="status-banner status-banner-info" role="status">
                    <div class="status-banner-pill">SIGNED OUT</div>
                    <div>Your session has ended safely.</div>
                </div>
            <?php endif; ?>

            <?php if ($errorMessage !== null): ?>
                <div class="status-banner status-banner-danger" role="alert">
                    <div class="status-banner-pill">LOGIN FAILED</div>
                    <div><?= h($errorMessage) ?></div>
                </div>
            <?php endif; ?>

            <form action="login.php" method="POST" class="auth-form" id="loginForm">
                <div class="form-group">
                    <label for="username">Username</label>
                    <input type="text" name="username" id="username" value="<?= h($usernameInput) ?>" autocomplete="username" required>
                </div>

                <div class="form-group">
                    <label for="password">Password</label>
                    <input type="password" name="password" id="password" autocomplete="current-password" required>
                </div>

                <button type="submit" class="btn btn-primary btn-block">Sign In</button>
            </form>

            <div class="demo-accounts-box">
                <div class="demo-accounts-title">One-Click Demo Staff Autofill (Password: <code>password</code>)</div>
                <div class="demo-btn-grid">
                    <button type="button" class="demo-fill-btn" onclick="fillDemo('sys_admin')">
                        <strong>sys_admin</strong>
                        <span>System Administrator</span>
                    </button>
                    <button type="button" class="demo-fill-btn" onclick="fillDemo('brgy_admin')">
                        <strong>brgy_admin</strong>
                        <span>Barangay Official (DRRMO)</span>
                    </button>
                    <button type="button" class="demo-fill-btn" onclick="fillDemo('enforcer_01')">
                        <strong>enforcer_01</strong>
                        <span>Traffic Enforcer</span>
                    </button>
                </div>
            </div>
        </section>
    </main>

    <script>
        function fillDemo(username) {
            document.getElementById('username').value = username;
            document.getElementById('password').value = 'password';
            document.getElementById('password').focus();
        }
    </script>
</body>
</html>
