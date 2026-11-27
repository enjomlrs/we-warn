<?php
/**
 * WE-WARN Staff Dashboard (Role-Based Access Control)
 *
 * Roles:
 *  - system_admin      : Toggle node status, add nodes, create staff users,
 *                        view alert tier stats, delete faulty logs (ON DELETE CASCADE).
 *  - barangay_official : Toggle node status, view alert tier stats & telemetry logs.
 *  - traffic_enforcer  : Read-only Field Operations View (status, exact cm depths,
 *                        float-switch 0/1 states, live warning & 30-min AI forecast).
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';

ensureSession();

if (empty($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

// Re-verify authenticated user directly against DB
$authStmt = $pdo->prepare(
    'SELECT user_id, username, full_name, role
     FROM users
     WHERE user_id = ?
     LIMIT 1'
);
$authStmt->execute([(int)$_SESSION['user_id']]);
$currentUser = $authStmt->fetch();

if ($currentUser === false) {
    $_SESSION = [];
    session_destroy();
    header('Location: login.php');
    exit;
}

$role = $currentUser['role'];
$isAdmin = ($role === 'system_admin');
$isOfficial = ($role === 'barangay_official');
$isEnforcer = ($role === 'traffic_enforcer');
$canToggleNodeStatus = ($isAdmin || $isOfficial);

$csrfToken = getCsrfToken();

$flashSuccess = $_SESSION['dash_success'] ?? null;
$flashError   = $_SESSION['dash_error'] ?? null;
unset($_SESSION['dash_success'], $_SESSION['dash_error']);

// Handle POST actions with strict CSRF & server-side RBAC enforcement
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $renderForbidden = static function (string $message): void {
        http_response_code(403);
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>403 Forbidden — WE-WARN</title><link rel="stylesheet" href="assets/style.css"></head><body><main class="container main-content"><section class="card"><h2>Access Denied (403)</h2><p>' . h($message) . '</p><a href="dashboard.php" class="btn btn-primary">Return to Dashboard</a></section></main></body></html>';
        exit;
    };

    if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $renderForbidden('Security verification failed. Please reload the dashboard and try again.');
    }

    $action = (string)($_POST['action'] ?? '');

    if ($action === 'update_node_status') {
        if (!$canToggleNodeStatus) {
            $renderForbidden('Access denied: Traffic enforcers have read-only permissions.');
        }

        $nodeId = filter_input(INPUT_POST, 'node_id', FILTER_VALIDATE_INT);
        $newStatus = (string)($_POST['node_status'] ?? '');
        $validStatuses = ['Online', 'Offline', 'Maintenance'];

        if (!$nodeId || $nodeId <= 0 || !in_array($newStatus, $validStatuses, true)) {
            $_SESSION['dash_error'] = 'Invalid sensor node or status selected.';
        } else {
            $updStmt = $pdo->prepare('UPDATE sensor_nodes SET node_status = ? WHERE node_id = ?');
            $updStmt->execute([$newStatus, $nodeId]);
            $_SESSION['dash_success'] = 'Updated station #' . $nodeId . ' status to ' . $newStatus . '.';
        }
        header('Location: dashboard.php');
        exit;
    }

    if ($action === 'add_node') {
        if (!$isAdmin) {
            $renderForbidden('Access denied: Only system administrators can add sensor nodes.');
        }

        $nodeName = trim((string)($_POST['node_name'] ?? ''));
        $locationAddress = trim((string)($_POST['location_address'] ?? ''));
        $nodeStatus = (string)($_POST['node_status'] ?? 'Online');
        $managedBy = filter_input(INPUT_POST, 'managed_by', FILTER_VALIDATE_INT) ?: (int)$currentUser['user_id'];

        if ($nodeName === '' || $locationAddress === '' || !in_array($nodeStatus, ['Online', 'Offline', 'Maintenance'], true)) {
            $_SESSION['dash_error'] = 'Node name, location address, and valid status are required.';
        } else {
            $mgrCheck = $pdo->prepare('SELECT user_id FROM users WHERE user_id = ? LIMIT 1');
            $mgrCheck->execute([$managedBy]);
            if ($mgrCheck->fetch() === false) {
                $_SESSION['dash_error'] = 'Selected manager user does not exist.';
            } else {
                $addStmt = $pdo->prepare(
                    'INSERT INTO sensor_nodes (managed_by, node_name, location_address, node_status)
                     VALUES (?, ?, ?, ?)'
                );
                $addStmt->execute([$managedBy, $nodeName, $locationAddress, $nodeStatus]);
                $_SESSION['dash_success'] = 'Added sensor node "' . $nodeName . '".';
            }
        }
        header('Location: dashboard.php');
        exit;
    }

    if ($action === 'create_user') {
        if (!$isAdmin) {
            $renderForbidden('Access denied: Only system administrators can create staff accounts.');
        }

        $newUsername = trim((string)($_POST['username'] ?? ''));
        $newFullName = trim((string)($_POST['full_name'] ?? ''));
        $newRole     = (string)($_POST['role'] ?? '');
        $newPassword = (string)($_POST['password'] ?? '');

        $validRoles = ['system_admin', 'barangay_official', 'traffic_enforcer'];

        if (!preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $newUsername)) {
            $_SESSION['dash_error'] = 'Username must be 3–50 characters (letters, numbers, _, ., -).';
        } elseif ($newFullName === '' || mb_strlen($newFullName) > 100) {
            $_SESSION['dash_error'] = 'Full name is required (max 100 characters).';
        } elseif (!in_array($newRole, $validRoles, true)) {
            $_SESSION['dash_error'] = 'Invalid staff role selected.';
        } elseif (strlen($newPassword) < 6) {
            $_SESSION['dash_error'] = 'Password must be at least 6 characters.';
        } else {
            try {
                $hash = password_hash($newPassword, PASSWORD_BCRYPT);
                $userStmt = $pdo->prepare(
                    'INSERT INTO users (username, password_hash, full_name, role)
                     VALUES (?, ?, ?, ?)'
                );
                $userStmt->execute([$newUsername, $hash, $newFullName, $newRole]);
                $_SESSION['dash_success'] = 'Created staff account "' . $newUsername . '" (' . formatRoleLabel($newRole) . ').';
            } catch (PDOException $e) {
                if ((string)$e->getCode() === '23000') {
                    $_SESSION['dash_error'] = 'Username "' . $newUsername . '" is already taken.';
                } else {
                    $_SESSION['dash_error'] = 'Unable to create staff account.';
                }
            }
        }
        header('Location: dashboard.php');
        exit;
    }

    if ($action === 'delete_telemetry') {
        if (!$isAdmin) {
            $renderForbidden('Access denied: Only system administrators can delete telemetry records.');
        }

        $telemetryId = filter_input(INPUT_POST, 'telemetry_id', FILTER_VALIDATE_INT);
        if (!$telemetryId || $telemetryId <= 0) {
            $_SESSION['dash_error'] = 'Invalid telemetry log ID.';
        } else {
            $delStmt = $pdo->prepare('DELETE FROM telemetry_readings WHERE telemetry_id = ?');
            $delStmt->execute([$telemetryId]);
            if ($delStmt->rowCount() > 0) {
                $_SESSION['dash_success'] = 'Deleted telemetry log #' . $telemetryId . ' (linked current_warnings and ai_predictions removed automatically via ON DELETE CASCADE).';
            } else {
                $_SESSION['dash_error'] = 'Telemetry log #' . $telemetryId . ' was not found.';
            }
        }
        header('Location: dashboard.php');
        exit;
    }

    $_SESSION['dash_error'] = 'Unsupported action requested.';
    header('Location: dashboard.php');
    exit;
}

// Fetch sensor nodes
$nodes = $pdo->query(
    'SELECT s.node_id, s.managed_by, s.node_name, s.location_address, s.node_status, s.last_active,
            u.full_name AS manager_name
     FROM sensor_nodes s
     INNER JOIN users u ON s.managed_by = u.user_id
     ORDER BY s.node_id ASC'
)->fetchAll();

// Fetch latest complete 4-table reading for Field Ops / Top Summary
$latestReading = $pdo->query(
    'SELECT
        t.telemetry_id, t.node_id, t.submerged_depth, t.ultrasonic_depth,
        t.float_low_green, t.float_med_yellow, t.float_high_red,
        t.catchbasin_rainfall, t.api_forecast_rainfall, t.recorded_at,
        s.node_name, s.location_address, s.node_status, s.last_active,
        w.current_color, w.current_passability, w.updated_at,
        a.predicted_30m_color, a.predicted_30m_passability, a.forecast_target_time
     FROM telemetry_readings t
     INNER JOIN sensor_nodes s ON t.node_id = s.node_id
     INNER JOIN current_warnings w ON t.telemetry_id = w.telemetry_id
     INNER JOIN ai_predictions a ON t.telemetry_id = a.telemetry_id
     ORDER BY t.telemetry_id DESC
     LIMIT 1'
)->fetch();

// Fetch recent telemetry history (all 4 tables joined)
$telemetryLogs = $pdo->query(
    'SELECT
        t.telemetry_id, t.submerged_depth, t.ultrasonic_depth,
        t.float_low_green, t.float_med_yellow, t.float_high_red,
        t.catchbasin_rainfall, t.api_forecast_rainfall, t.recorded_at,
        s.node_name, s.node_status,
        w.current_color, w.current_passability,
        a.predicted_30m_color, a.predicted_30m_passability, a.forecast_target_time
     FROM telemetry_readings t
     INNER JOIN sensor_nodes s ON t.node_id = s.node_id
     INNER JOIN current_warnings w ON t.telemetry_id = w.telemetry_id
     INNER JOIN ai_predictions a ON t.telemetry_id = a.telemetry_id
     ORDER BY t.telemetry_id DESC
     LIMIT 25'
)->fetchAll();

// Alert Tier Summary Statistics (COUNT, AVG, MAX grouped by current_color)
$tierStats = [];
if ($canToggleNodeStatus) {
    $tierStats = $pdo->query(
        "SELECT
            w.current_color,
            COUNT(*) AS reading_count,
            ROUND(AVG(t.submerged_depth), 2) AS avg_submerged_cm,
            ROUND(AVG(t.ultrasonic_depth), 2) AS avg_ultrasonic_cm,
            MAX(GREATEST(t.submerged_depth, t.ultrasonic_depth)) AS max_depth_cm,
            ROUND(AVG(t.catchbasin_rainfall), 2) AS avg_catchbasin_mm
         FROM current_warnings w
         INNER JOIN telemetry_readings t ON w.telemetry_id = t.telemetry_id
         GROUP BY w.current_color
         ORDER BY FIELD(w.current_color, 'Red', 'Yellow', 'Green')"
    )->fetchAll();
}

// Staff user list (system_admin only)
$staffUsers = [];
if ($isAdmin) {
    $staffUsers = $pdo->query(
        'SELECT user_id, username, full_name, role, created_at
         FROM users
         ORDER BY user_id ASC'
    )->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>WE-WARN — <?= h(formatRoleLabel($role)) ?> Dashboard</title>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>
    <header class="site-header">
        <div class="container header-inner">
            <div class="brand-block">
                <div class="brand-title-row">
                    <span class="brand-badge">WE-WARN</span>
                    <span class="role-badge role-<?= h($role) ?>"><?= h(formatRoleLabel($role)) ?></span>
                </div>
                <h1 class="station-title">
                    <?= $isEnforcer ? 'Field Operations &amp; Barricade Console' : 'Station Operations &amp; Telemetry Dashboard' ?>
                </h1>
                <p class="station-location">
                    Signed in as <strong><?= h($currentUser['full_name']) ?></strong> (<code><?= h($currentUser['username']) ?></code>)
                </p>
            </div>
            <nav class="main-nav" aria-label="Staff navigation">
                <a href="index.php" class="nav-link">Public Dashboard</a>
                <a href="simulator.php" class="nav-link">Sensor Simulator</a>
                <a href="logout.php" class="nav-link nav-link-danger">Sign Out</a>
            </nav>
        </div>
    </header>

    <main class="container main-content dashboard-stack">
        <?php if ($flashSuccess !== null): ?>
            <div class="status-banner status-banner-success" role="status">
                <div class="status-banner-pill">SUCCESS</div>
                <div><?= h($flashSuccess) ?></div>
            </div>
        <?php endif; ?>

        <?php if ($flashError !== null): ?>
            <div class="status-banner status-banner-danger" role="alert">
                <div class="status-banner-pill">ERROR</div>
                <div><?= h($flashError) ?></div>
            </div>
        <?php endif; ?>

        <?php if ($isEnforcer): ?>
            <!-- TRAFFIC ENFORCER: Read-Only Field Operations View -->
            <section class="card">
                <div class="section-header">
                    <div>
                        <h2>Live Field Operations Status (Read-Only)</h2>
                        <p class="section-subtext">Real-time depths, float-switch indicators, and 30-minute AI forecast for barricade deployment at Olivarez College.</p>
                    </div>
                    <span class="readonly-pill">READ-ONLY FIELD VIEW</span>
                </div>

                <?php if ($latestReading === false): ?>
                    <p class="muted-note">No active telemetry readings logged yet.</p>
                <?php else: ?>
                    <?php
                    $currMeta = getWarningMeta($latestReading['current_color']);
                    $predMeta = getWarningMeta($latestReading['predicted_30m_color']);
                    ?>
                    <div class="field-ops-grid">
                        <div class="ops-box <?= h($currMeta['class']) ?>">
                            <span class="ops-label">Current Warning &amp; Passability</span>
                            <div class="ops-title-row">
                                <span class="tier-pill <?= h($currMeta['class']) ?>"><?= h($latestReading['current_color']) ?></span>
                                <strong><?= h($latestReading['current_passability']) ?></strong>
                            </div>
                            <p class="ops-sub"><?= h($currMeta['advisory']) ?></p>
                            <div class="ops-meta">Updated: <?= h(formatTimestamp($latestReading['updated_at'])) ?></div>
                        </div>

                        <div class="ops-box <?= h($predMeta['class']) ?>">
                            <span class="ops-label">AI 30-Minute Forecast</span>
                            <div class="ops-title-row">
                                <span class="tier-pill <?= h($predMeta['class']) ?>"><?= h($latestReading['predicted_30m_color']) ?></span>
                                <strong><?= h($latestReading['predicted_30m_passability']) ?></strong>
                            </div>
                            <p class="ops-sub">Target Window: <?= h(formatTimestamp($latestReading['forecast_target_time'])) ?></p>
                            <div class="ops-meta">Station: <?= h($latestReading['node_name']) ?> (<strong><?= h($latestReading['node_status']) ?></strong>)</div>
                        </div>
                    </div>

                    <div class="sensor-metrics-grid">
                        <div class="metric-tile">
                            <span class="metric-label">Submerged Depth</span>
                            <strong class="metric-value"><?= number_format((float)$latestReading['submerged_depth'], 2) ?> cm</strong>
                        </div>
                        <div class="metric-tile">
                            <span class="metric-label">Ultrasonic Depth</span>
                            <strong class="metric-value"><?= number_format((float)$latestReading['ultrasonic_depth'], 2) ?> cm</strong>
                        </div>
                        <div class="metric-tile">
                            <span class="metric-label">Catch-Basin Rain</span>
                            <strong class="metric-value"><?= number_format((float)$latestReading['catchbasin_rainfall'], 2) ?> mm</strong>
                        </div>
                        <div class="metric-tile">
                            <span class="metric-label">API Forecast Rain</span>
                            <strong class="metric-value"><?= number_format((float)$latestReading['api_forecast_rainfall'], 2) ?> mm</strong>
                        </div>
                    </div>

                    <div class="float-states-bar">
                        <span class="float-states-label">Float Switch States:</span>
                        <span class="float-chip <?= (int)$latestReading['float_low_green'] === 1 ? 'float-on-green' : 'float-off' ?>">
                            Low (Green): <code><?= (int)$latestReading['float_low_green'] ?></code>
                        </span>
                        <span class="float-chip <?= (int)$latestReading['float_med_yellow'] === 1 ? 'float-on-yellow' : 'float-off' ?>">
                            Med (Yellow): <code><?= (int)$latestReading['float_med_yellow'] ?></code>
                        </span>
                        <span class="float-chip <?= (int)$latestReading['float_high_red'] === 1 ? 'float-on-red' : 'float-off' ?>">
                            High (Red): <code><?= (int)$latestReading['float_high_red'] ?></code>
                        </span>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <!-- SENSOR STATIONS SECTION -->
        <section class="card">
            <div class="section-header">
                <div>
                    <h2>Sensor Stations</h2>
                    <p class="section-subtext">
                        <?= $canToggleNodeStatus
                            ? 'Toggle station mode to reflect active monitoring, offline outages, or sensor maintenance on the public dashboard.'
                            : 'Active roadside monitoring stations and operational status.' ?>
                    </p>
                </div>
            </div>

            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Station</th>
                            <th>Location</th>
                            <th>Status</th>
                            <th>Last Active</th>
                            <?php if ($canToggleNodeStatus): ?>
                                <th>Update Status</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($nodes as $node): ?>
                            <tr>
                                <td>#<?= (int)$node['node_id'] ?></td>
                                <td>
                                    <strong><?= h($node['node_name']) ?></strong><br>
                                    <small class="muted-note">Mgr: <?= h($node['manager_name']) ?></small>
                                </td>
                                <td><?= h($node['location_address']) ?></td>
                                <td>
                                    <span class="node-badge node-<?= h(strtolower($node['node_status'])) ?>">
                                        <?= h($node['node_status']) ?>
                                    </span>
                                </td>
                                <td class="nowrap"><?= h(formatTimestamp($node['last_active'])) ?></td>
                                <?php if ($canToggleNodeStatus): ?>
                                    <td>
                                        <form action="dashboard.php" method="POST" class="inline-form">
                                            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                            <input type="hidden" name="action" value="update_node_status">
                                            <input type="hidden" name="node_id" value="<?= (int)$node['node_id'] ?>">
                                            <select name="node_status" aria-label="Status for <?= h($node['node_name']) ?>">
                                                <?php foreach (['Online', 'Maintenance', 'Offline'] as $statusOpt): ?>
                                                    <option value="<?= h($statusOpt) ?>" <?= $node['node_status'] === $statusOpt ? 'selected' : '' ?>>
                                                        <?= h($statusOpt) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="btn btn-sm btn-primary">Save</button>
                                        </form>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($isAdmin): ?>
                <details class="admin-collapse">
                    <summary>+ Register New Sensor Node</summary>
                    <form action="dashboard.php" method="POST" class="admin-subform">
                        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                        <input type="hidden" name="action" value="add_node">
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="node_name">Node Name</label>
                                <input type="text" name="node_name" id="node_name" placeholder="e.g., Olivarez College Node 02" required>
                            </div>
                            <div class="form-group">
                                <label for="add_node_status">Initial Status</label>
                                <select name="node_status" id="add_node_status">
                                    <option value="Online">Online</option>
                                    <option value="Maintenance">Maintenance</option>
                                    <option value="Offline">Offline</option>
                                </select>
                            </div>
                            <div class="form-group form-group-full">
                                <label for="location_address">Location Address</label>
                                <input type="text" name="location_address" id="location_address" placeholder="Full street / barangay location" required>
                            </div>
                            <div class="form-group">
                                <label for="managed_by">Assigned Manager</label>
                                <select name="managed_by" id="managed_by">
                                    <?php foreach ($staffUsers as $su): ?>
                                        <option value="<?= (int)$su['user_id'] ?>" <?= (int)$su['user_id'] === (int)$currentUser['user_id'] ? 'selected' : '' ?>>
                                            <?= h($su['full_name']) ?> (<?= h($su['username']) ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm">Add Sensor Node</button>
                    </form>
                </details>
            <?php endif; ?>
        </section>

        <?php if ($canToggleNodeStatus): ?>
            <!-- ALERT TIER SUMMARY STATISTICS (system_admin & barangay_official) -->
            <section class="card">
                <div class="section-header">
                    <div>
                        <h2>Alert Tier Summary Statistics</h2>
                        <p class="section-subtext">Aggregated <code>COUNT</code>, <code>AVG</code>, and <code>MAX</code> depth metrics grouped by <code>current_color</code>.</p>
                    </div>
                </div>

                <?php if (empty($tierStats)): ?>
                    <p class="muted-note">No telemetry records available for summary statistics.</p>
                <?php else: ?>
                    <div class="table-wrap">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Warning Tier</th>
                                    <th>Readings (COUNT)</th>
                                    <th>Avg Submerged (cm)</th>
                                    <th>Avg Ultrasonic (cm)</th>
                                    <th>Max Recorded Depth (cm)</th>
                                    <th>Avg Catch-Basin Rain (mm)</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($tierStats as $stat): ?>
                                    <?php $meta = getWarningMeta($stat['current_color']); ?>
                                    <tr>
                                        <td><span class="tier-pill <?= h($meta['class']) ?>"><?= h($stat['current_color']) ?></span></td>
                                        <td><strong><?= (int)$stat['reading_count'] ?></strong></td>
                                        <td class="num-col"><?= number_format((float)$stat['avg_submerged_cm'], 2) ?></td>
                                        <td class="num-col"><?= number_format((float)$stat['avg_ultrasonic_cm'], 2) ?></td>
                                        <td class="num-col"><strong><?= number_format((float)$stat['max_depth_cm'], 2) ?></strong></td>
                                        <td class="num-col"><?= number_format((float)$stat['avg_catchbasin_mm'], 2) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <!-- TELEMETRY & AI FORECAST LOGS -->
        <section class="card">
            <div class="section-header">
                <div>
                    <h2>Telemetry &amp; AI Forecast Logs</h2>
                    <p class="section-subtext">
                        <?= $isAdmin
                            ? 'Inspect sensor depths, float states, and AI forecasts. Deleting a faulty log demonstrates InnoDB ON DELETE CASCADE.'
                            : 'Recent station telemetry, sensor float states, active warnings, and 30-minute AI outlooks.' ?>
                    </p>
                </div>
            </div>

            <?php if (empty($telemetryLogs)): ?>
                <p class="muted-note">No telemetry readings currently stored in <code>telemetry_readings</code>.</p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Recorded</th>
                                <th>Depths (Sub / US cm)</th>
                                <th>Floats (L/M/H)</th>
                                <th>Rain (CB / API mm)</th>
                                <th>Current Warning</th>
                                <th>AI +30m Forecast</th>
                                <?php if ($isAdmin): ?>
                                    <th>Action</th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($telemetryLogs as $log): ?>
                                <?php
                                $wMeta = getWarningMeta($log['current_color']);
                                $pMeta = getWarningMeta($log['predicted_30m_color']);
                                ?>
                                <tr>
                                    <td>#<?= (int)$log['telemetry_id'] ?></td>
                                    <td class="nowrap">
                                        <?= h(formatTimestamp($log['recorded_at'])) ?><br>
                                        <small class="muted-note"><?= h($log['node_name']) ?></small>
                                    </td>
                                    <td class="num-col nowrap">
                                        <?= number_format((float)$log['submerged_depth'], 2) ?> /
                                        <?= number_format((float)$log['ultrasonic_depth'], 2) ?>
                                    </td>
                                    <td class="nowrap">
                                        <code><?= (int)$log['float_low_green'] ?>/<?= (int)$log['float_med_yellow'] ?>/<?= (int)$log['float_high_red'] ?></code>
                                    </td>
                                    <td class="num-col nowrap">
                                        <?= number_format((float)$log['catchbasin_rainfall'], 2) ?> /
                                        <?= number_format((float)$log['api_forecast_rainfall'], 2) ?>
                                    </td>
                                    <td>
                                        <span class="tier-pill <?= h($wMeta['class']) ?>"><?= h($log['current_color']) ?></span><br>
                                        <small><?= h($log['current_passability']) ?></small>
                                    </td>
                                    <td>
                                        <span class="tier-pill <?= h($pMeta['class']) ?>"><?= h($log['predicted_30m_color']) ?></span><br>
                                        <small><?= h($log['predicted_30m_passability']) ?></small><br>
                                        <small class="muted-note">Target: <?= h(formatTimestamp($log['forecast_target_time'])) ?></small>
                                    </td>
                                    <?php if ($isAdmin): ?>
                                        <td>
                                            <form action="dashboard.php" method="POST" onsubmit="return confirm('Delete telemetry log #<?= (int)$log['telemetry_id'] ?>? Linked warning and AI prediction records will also cascade-delete.');">
                                                <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                                                <input type="hidden" name="action" value="delete_telemetry">
                                                <input type="hidden" name="telemetry_id" value="<?= (int)$log['telemetry_id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                                            </form>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <?php if ($isAdmin): ?>
            <!-- STAFF ACCOUNT MANAGEMENT (system_admin ONLY) -->
            <section class="card">
                <div class="section-header">
                    <div>
                        <h2>Staff Account Management</h2>
                        <p class="section-subtext">Manage authorized WE-WARN staff accounts and assign role-based access levels (passwords hashed with <code>PASSWORD_BCRYPT</code>).</p>
                    </div>
                </div>

                <div class="admin-split-grid">
                    <div class="table-wrap">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>Username</th>
                                    <th>Full Name</th>
                                    <th>Role</th>
                                    <th>Created</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($staffUsers as $su): ?>
                                    <tr>
                                        <td>#<?= (int)$su['user_id'] ?></td>
                                        <td><code><?= h($su['username']) ?></code></td>
                                        <td><?= h($su['full_name']) ?></td>
                                        <td><span class="role-badge role-<?= h($su['role']) ?>"><?= h(formatRoleLabel($su['role'])) ?></span></td>
                                        <td class="nowrap"><?= h(formatTimestamp($su['created_at'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <form action="dashboard.php" method="POST" class="admin-create-box">
                        <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">
                        <input type="hidden" name="action" value="create_user">
                        <h3>Create Staff Account</h3>

                        <div class="form-group">
                            <label for="new_username">Username</label>
                            <input type="text" name="username" id="new_username" pattern="[A-Za-z0-9_.-]{3,50}" placeholder="e.g., enforcer_02" required>
                        </div>
                        <div class="form-group">
                            <label for="new_full_name">Full Name</label>
                            <input type="text" name="full_name" id="new_full_name" placeholder="e.g., PO1 Elena Santos" required>
                        </div>
                        <div class="form-group">
                            <label for="new_role">Role</label>
                            <select name="role" id="new_role" required>
                                <option value="traffic_enforcer">Traffic Enforcer</option>
                                <option value="barangay_official">Barangay Official (DRRMO)</option>
                                <option value="system_admin">System Administrator</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="new_password">Initial Password</label>
                            <input type="password" name="password" id="new_password" minlength="6" placeholder="Min. 6 characters" required>
                        </div>
                        <button type="submit" class="btn btn-primary btn-block">Create Staff Account</button>
                    </form>
                </div>
            </section>
        <?php endif; ?>
    </main>
</body>
</html>
