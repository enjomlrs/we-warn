<?php
/**
 * WE-WARN Manual Sensor & AI Simulator
 * Allows testing flood scenarios without physical Arduino hardware connected.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';

ensureSession();
$isLoggedIn = !empty($_SESSION['user_id']);

$errorMessage = $_SESSION['sim_error'] ?? null;
unset($_SESSION['sim_error']);

$nodesStmt = $pdo->query(
    'SELECT node_id, node_name, location_address, node_status
     FROM sensor_nodes
     ORDER BY node_id ASC'
);
$nodes = $nodesStmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>WE-WARN — Sensor &amp; AI Simulator</title>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body>
    <header class="site-header">
        <div class="container header-inner">
            <div class="brand-block">
                <div class="brand-title-row">
                    <span class="brand-badge">WE-WARN</span>
                    <span class="brand-subtitle">Hardware-Free 15% Prototype Simulator</span>
                </div>
                <h1 class="station-title">Manual Sensor &amp; AI Simulator</h1>
                <p class="station-location">Simulate Arduino water-depth, float-switch, and rainfall inputs to run the 30-minute MLR AI predictor</p>
            </div>
            <nav class="main-nav" aria-label="Primary navigation">
                <a href="index.php" class="nav-link">Public Dashboard</a>
                <?php if ($isLoggedIn): ?>
                    <a href="dashboard.php" class="nav-link nav-link-primary">Staff Dashboard</a>
                <?php else: ?>
                    <a href="login.php" class="nav-link nav-link-primary">Staff Login</a>
                <?php endif; ?>
            </nav>
        </div>
    </header>

    <main class="container main-content">
        <?php if ($errorMessage !== null): ?>
            <div class="status-banner status-banner-danger" role="alert">
                <div class="status-banner-pill">INPUT ERROR</div>
                <div><?= h($errorMessage) ?></div>
            </div>
        <?php endif; ?>

        <section class="card simulator-card">
            <div class="section-header">
                <div>
                    <h2>One-Click Demo Presets</h2>
                    <p class="section-subtext">Autofill realistic Dr. A. Santos Ave. sensor conditions, then submit to save atomically and view the updated public warning.</p>
                </div>
            </div>

            <div class="preset-grid" role="group" aria-label="Flood scenario presets">
                <button type="button" class="preset-btn preset-green" data-preset="green" onclick="applyPreset('green')">
                    <span class="preset-title">1. Normal / Passable (Green)</span>
                    <span class="preset-meta">11.50 cm &middot; Low Float ON &middot; 4.50 / 6.00 mm rain</span>
                </button>
                <button type="button" class="preset-btn preset-yellow" data-preset="yellow" onclick="applyPreset('yellow')">
                    <span class="preset-title">2. Rising Flood (Yellow &rarr; Red in 30m)</span>
                    <span class="preset-meta">31.00 cm &middot; Low + Med Floats ON &middot; 21.40 / 26.00 mm rain</span>
                </button>
                <button type="button" class="preset-btn preset-red" data-preset="red" onclick="applyPreset('red')">
                    <span class="preset-title">3. Severe Flood (Red &rarr; Red in 30m)</span>
                    <span class="preset-meta">54.00 cm &middot; All 3 Floats ON &middot; 38.00 / 44.50 mm rain</span>
                </button>
            </div>

            <form action="process_reading.php" method="POST" class="sim-form" id="simulatorForm">
                <div class="form-grid">
                    <div class="form-group form-group-full">
                        <label for="node_id">Sensor Station (<code>node_id</code>)</label>
                        <select name="node_id" id="node_id" required>
                            <?php if (empty($nodes)): ?>
                                <option value="">No sensor nodes available</option>
                            <?php else: ?>
                                <?php foreach ($nodes as $node): ?>
                                    <option value="<?= (int)$node['node_id'] ?>">
                                        <?= h($node['node_name']) ?> (<?= h($node['node_status']) ?>) &mdash; <?= h($node['location_address']) ?>
                                    </option>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="submerged_depth">Submerged Pressure Depth (cm)</label>
                        <input type="number" name="submerged_depth" id="submerged_depth" step="0.01" min="0" max="999.99" value="11.50" required>
                        <span class="field-hint">Hydrostatic road-bed pressure sensor (&ge; 0 cm)</span>
                    </div>

                    <div class="form-group">
                        <label for="ultrasonic_depth">Ultrasonic Water Depth (cm)</label>
                        <input type="number" name="ultrasonic_depth" id="ultrasonic_depth" step="0.01" min="0" max="999.99" value="11.80" required>
                        <span class="field-hint">Overhead ultrasonic clearance probe (&ge; 0 cm)</span>
                    </div>

                    <div class="form-group">
                        <label for="catchbasin_rainfall">Catch-Basin Rainfall (mm)</label>
                        <input type="number" name="catchbasin_rainfall" id="catchbasin_rainfall" step="0.01" min="0" max="999.99" value="4.50" required>
                        <span class="field-hint">Local tipping-bucket gauge at Olivarez drainage (&ge; 0 mm)</span>
                    </div>

                    <div class="form-group">
                        <label for="api_forecast_rainfall">API Forecast Rainfall (mm)</label>
                        <input type="number" name="api_forecast_rainfall" id="api_forecast_rainfall" step="0.01" min="0" max="999.99" value="6.00" required>
                        <span class="field-hint">External 30-min Para&ntilde;aque precipitation feed (&ge; 0 mm)</span>
                    </div>
                </div>

                <fieldset class="float-fieldset">
                    <legend>Digital Float Switch States (<code>0</code> = OFF, <code>1</code> = ON)</legend>
                    <div class="float-grid">
                        <label class="checkbox-card float-green">
                            <input type="checkbox" name="float_low_green" id="float_low_green" value="1" checked>
                            <span>
                                <strong>Low Float (Green)</strong>
                                <small>Ankle / curb trigger</small>
                            </span>
                        </label>
                        <label class="checkbox-card float-yellow">
                            <input type="checkbox" name="float_med_yellow" id="float_med_yellow" value="1">
                            <span>
                                <strong>Medium Float (Yellow)</strong>
                                <small>Waist trigger (&ge; 25 cm)</small>
                            </span>
                        </label>
                        <label class="checkbox-card float-red">
                            <input type="checkbox" name="float_high_red" id="float_high_red" value="1">
                            <span>
                                <strong>High Float (Red)</strong>
                                <small>Chest trigger (&ge; 45 cm)</small>
                            </span>
                        </label>
                    </div>
                </fieldset>

                <div class="form-actions">
                    <button type="submit" class="btn btn-primary" <?= empty($nodes) ? 'disabled' : '' ?>>
                        Submit Reading &amp; Run AI 30-Min Prediction
                    </button>
                    <a href="index.php" class="btn btn-secondary">Cancel / View Public Monitor</a>
                </div>
            </form>
        </section>
    </main>

    <script>
        const PRESETS = {
            green: {
                submerged_depth: '11.50',
                ultrasonic_depth: '11.80',
                float_low_green: true,
                float_med_yellow: false,
                float_high_red: false,
                catchbasin_rainfall: '4.50',
                api_forecast_rainfall: '6.00'
            },
            yellow: {
                submerged_depth: '31.00',
                ultrasonic_depth: '30.80',
                float_low_green: true,
                float_med_yellow: true,
                float_high_red: false,
                catchbasin_rainfall: '21.40',
                api_forecast_rainfall: '26.00'
            },
            red: {
                submerged_depth: '54.00',
                ultrasonic_depth: '53.60',
                float_low_green: true,
                float_med_yellow: true,
                float_high_red: true,
                catchbasin_rainfall: '38.00',
                api_forecast_rainfall: '44.50'
            }
        };

        function applyPreset(key) {
            const p = PRESETS[key];
            if (!p) return;

            document.getElementById('submerged_depth').value = p.submerged_depth;
            document.getElementById('ultrasonic_depth').value = p.ultrasonic_depth;
            document.getElementById('float_low_green').checked = p.float_low_green;
            document.getElementById('float_med_yellow').checked = p.float_med_yellow;
            document.getElementById('float_high_red').checked = p.float_high_red;
            document.getElementById('catchbasin_rainfall').value = p.catchbasin_rainfall;
            document.getElementById('api_forecast_rainfall').value = p.api_forecast_rainfall;

            document.querySelectorAll('.preset-btn').forEach(btn => {
                btn.classList.toggle('preset-active', btn.dataset.preset === key);
            });
        }
    </script>
</body>
</html>
