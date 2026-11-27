<?php
/**
 * WE-WARN Public Motorist Dashboard (Zero Login Required)
 * Full-color dynamic flood warning & 30-minute passability outlook for commuters.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';

ensureSession();
$isLoggedIn = !empty($_SESSION['user_id']);

// 4-table INNER JOIN fetching the latest active station status, warning, and 30-min outlook
$latestStmt = $pdo->query(
    'SELECT
        tr.telemetry_id,
        s.node_id,
        s.node_name,
        s.location_address,
        s.node_status,
        w.current_color,
        w.current_passability,
        w.updated_at,
        a.predicted_30m_color,
        a.predicted_30m_passability,
        a.forecast_target_time
     FROM telemetry_readings tr
     INNER JOIN sensor_nodes s ON tr.node_id = s.node_id
     INNER JOIN current_warnings w ON tr.telemetry_id = w.telemetry_id
     INNER JOIN ai_predictions a ON tr.telemetry_id = a.telemetry_id
     ORDER BY tr.telemetry_id DESC
     LIMIT 1'
);
$latest = $latestStmt->fetch();

// Fallback node lookup if no telemetry logs exist
$fallbackNode = null;
if ($latest === false) {
    $nodeStmt = $pdo->query(
        'SELECT node_id, node_name, location_address, node_status
         FROM sensor_nodes
         ORDER BY node_id ASC
         LIMIT 1'
    );
    $fallbackNode = $nodeStmt->fetch() ?: null;
}

$stationName = $latest['node_name']
    ?? $fallbackNode['node_name']
    ?? 'Olivarez College Node 01';
$stationLocation = $latest['location_address']
    ?? $fallbackNode['location_address']
    ?? 'Front of Olivarez College, Dr. A. Santos Ave., Brgy. San Dionisio, Parañaque City';
$nodeStatus = $latest['node_status']
    ?? $fallbackNode['node_status']
    ?? 'Offline';

$isMaintenanceOrOffline = in_array($nodeStatus, ['Maintenance', 'Offline'], true);

/**
 * Formats timestamps as clean motorist-friendly clock time (e.g., "2:02 PM").
 */
function formatPublicTime(?string $timestamp): string
{
    if ($timestamp === null || trim($timestamp) === '') {
        return 'N/A';
    }
    try {
        return (new DateTimeImmutable($timestamp))->format('g:i A');
    } catch (Exception $e) {
        return $timestamp;
    }
}

$currentMeta = $latest ? getWarningMeta($latest['current_color']) : null;
$predMeta    = $latest ? getWarningMeta($latest['predicted_30m_color']) : null;

$trendNotice = '';
$commuterTip = '';
if ($latest !== false) {
    $rank = ['Green' => 1, 'Yellow' => 2, 'Red' => 3];
    $currRank = $rank[$latest['current_color']] ?? 1;
    $predRank = $rank[$latest['predicted_30m_color']] ?? 1;

    if ($predRank > $currRank) {
        $trendNotice = 'Conditions are expected to worsen within the next 30 minutes.';
    } elseif ($predRank < $currRank) {
        $trendNotice = 'Floodwaters are expected to gradually recede over the next 30 minutes.';
    } else {
        $trendNotice = 'Roadway conditions are expected to remain at ' . $latest['predicted_30m_color'] . ' level in 30 minutes.';
    }

    $tipsByTier = [
        'Green'  => 'Safe to proceed normally along Dr. A. Santos Ave. Watch for minor roadside puddles near drainage inlets.',
        'Yellow' => 'Light vehicles advised to take an alternate route before water rises further near Olivarez College.',
        'Red'    => 'Avoid Dr. A. Santos Ave. — seek higher ground immediately and follow barangay traffic rerouting.',
    ];
    $commuterTip = $tipsByTier[$latest['predicted_30m_color']] ?? $tipsByTier['Green'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>WE-WARN</title>
    <link rel="stylesheet" href="assets/style.css">
</head>
<body class="page-public">
    <header class="site-header">
        <div class="container header-inner">
            <div class="brand-block">
                <div class="brand-title-row">
                    <span class="brand-badge">WE-WARN</span>
                    <span class="brand-subtitle">Water Elevation Web Alert for Road Notices</span>
                </div>
                <h1 class="station-title"><?= h($stationName) ?></h1>
                <p class="station-location"><?= h($stationLocation) ?></p>
            </div>
            <nav class="main-nav" aria-label="Primary navigation">
                <a href="simulator.php" class="nav-link">Sensor Simulator</a>
                <?php if ($isLoggedIn): ?>
                    <a href="dashboard.php" class="nav-link nav-link-primary">Staff Dashboard</a>
                <?php else: ?>
                    <a href="login.php" class="nav-link nav-link-primary">Staff Login</a>
                <?php endif; ?>
            </nav>
        </div>
    </header>

    <main class="public-main">
        <div class="public-shell">
            <?php if ($isMaintenanceOrOffline): ?>
                <section class="status-banner status-banner-warning" role="alert">
                    <div class="status-banner-pill"><?= h(strtoupper($nodeStatus)) ?></div>
                    <div>
                        <?php if ($nodeStatus === 'Maintenance'): ?>
                            <strong>Sensor Maintenance &amp; Calibration in Progress:</strong>
                            This monitoring station is currently undergoing sensor cleaning or calibration. Live warning updates may be temporarily paused.
                        <?php else: ?>
                            <strong>Sensor Station Offline:</strong>
                            This monitoring station is currently offline. Displayed advisories reflect the last recorded status prior to disconnection.
                        <?php endif; ?>
                    </div>
                </section>
            <?php endif; ?>

            <?php if ($latest === false): ?>
                <section class="card empty-state-card">
                    <h2>No Active Flood Advisory Yet</h2>
                    <p>No road status updates are currently logged for <?= h($stationName) ?>. Use the <a href="simulator.php">Sensor Simulator</a> to publish a reading.</p>
                </section>
            <?php else: ?>
                <!-- Interactive Vehicle Passability Quick Selector -->
                <section class="vehicle-bar" aria-label="Can my vehicle pass check">
                    <div class="vehicle-bar-label">
                        <span class="vehicle-bar-title">Can My Vehicle Pass?</span>
                        <span class="vehicle-bar-sub">Choose your vehicle type for an instant road check</span>
                    </div>
                    <div class="vehicle-pill-group" role="group" aria-label="Vehicle type selector">
                        <button type="button" class="vehicle-pill-btn" data-vehicle="motorcycle" aria-pressed="false" onclick="checkVehicle('motorcycle')">
                            Motorcycle / E-Bike
                        </button>
                        <button type="button" class="vehicle-pill-btn" data-vehicle="sedan" aria-pressed="false" onclick="checkVehicle('sedan')">
                            Sedan / Hatchback
                        </button>
                        <button type="button" class="vehicle-pill-btn" data-vehicle="suv" aria-pressed="false" onclick="checkVehicle('suv')">
                            SUV / Pickup / Jeepney
                        </button>
                        <button type="button" class="vehicle-pill-btn" data-vehicle="truck" aria-pressed="false" onclick="checkVehicle('truck')">
                            Truck
                        </button>
                    </div>
                </section>

                <section class="public-grid" aria-label="Live Flood Warning and 30-Minute Outlook">
                    <!-- Card 1: Current Flood Warning Level -->
                    <article class="card alert-card <?= h($currentMeta['class']) ?>">
                        <div class="card-top-row">
                            <span class="card-eyebrow">Current Flood Warning Level</span>
                            <span class="tier-pill live-pill">
                                <span class="radar-pulse" aria-hidden="true"></span>
                                LIVE &middot; <?= h($latest['current_color']) ?>
                            </span>
                        </div>

                        <div class="alert-status-heading">
                            <span class="tier-indicator-dot" aria-hidden="true"></span>
                            <h2><?= h($latest['current_color']) ?> Warning</h2>
                        </div>

                        <p class="passability-headline"><?= h($latest['current_passability']) ?></p>
                        <p class="tier-advisory-text"><?= h($currentMeta['advisory']) ?></p>

                        <div class="vehicle-verdict-pill verdict-idle" id="currentVehicleVerdict" aria-live="polite">
                            Tap a vehicle above to check current passability
                        </div>

                        <div class="depth-guide-box">
                            <div class="depth-guide-title">Water Depth &amp; Passability Guide</div>
                            <ul class="depth-guide-list">
                                <li class="<?= $latest['current_color'] === 'Green' ? 'guide-active' : '' ?>">
                                    <span class="guide-dot dot-green"></span>
                                    <strong>Green:</strong> Ankle / Knee Level &mdash; Passable to All Vehicles
                                </li>
                                <li class="<?= $latest['current_color'] === 'Yellow' ? 'guide-active' : '' ?>">
                                    <span class="guide-dot dot-yellow"></span>
                                    <strong>Yellow:</strong> Waist Level &mdash; Not Passable to Light Vehicles
                                </li>
                                <li class="<?= $latest['current_color'] === 'Red' ? 'guide-active' : '' ?>">
                                    <span class="guide-dot dot-red"></span>
                                    <strong>Red:</strong> Chest Level or Higher &mdash; Not Passable to All Vehicles
                                </li>
                            </ul>
                        </div>

                        <footer class="card-meta-footer">
                            <span>Last Updated</span>
                            <time datetime="<?= h($latest['updated_at']) ?>"><?= h(formatPublicTime($latest['updated_at'])) ?></time>
                        </footer>
                    </article>

                    <!-- Card 2: AI 30-Minute Flood Prediction -->
                    <article class="card alert-card <?= h($predMeta['class']) ?>">
                        <div class="card-top-row">
                            <span class="card-eyebrow">AI 30-Minute Flood Prediction</span>
                            <span class="tier-pill">
                                +30 MIN &middot; <?= h($latest['predicted_30m_color']) ?>
                            </span>
                        </div>

                        <div class="alert-status-heading">
                            <span class="tier-indicator-dot" aria-hidden="true"></span>
                            <h2>Predicted: <?= h($latest['predicted_30m_color']) ?></h2>
                        </div>

                        <p class="passability-headline"><?= h($latest['predicted_30m_passability']) ?></p>
                        <p class="tier-advisory-text"><?= h($trendNotice) ?></p>

                        <div class="vehicle-verdict-pill verdict-idle" id="predictedVehicleVerdict" aria-live="polite">
                            Tap a vehicle above to check 30-minute outlook
                        </div>

                        <div class="forecast-outlook-box">
                            <div class="forecast-badge">30-MIN OUTLOOK</div>
                            <div class="forecast-details">
                                <span class="forecast-label">Expected Road Condition At</span>
                                <time class="forecast-time" datetime="<?= h($latest['forecast_target_time']) ?>">
                                    <?= h(formatPublicTime($latest['forecast_target_time'])) ?>
                                </time>
                            </div>
                        </div>

                        <div class="commuter-tip-wrap">
                            <button type="button" class="commuter-tip-toggle" id="commuterTipToggle" aria-expanded="false" aria-controls="commuterTipContent" onclick="toggleCommuterTip()">
                                <span>Commuter Safety Tip</span>
                                <span class="tip-chevron" aria-hidden="true">&#9662;</span>
                            </button>
                            <div class="commuter-tip-body" id="commuterTipContent" hidden>
                                <?= h($commuterTip) ?>
                            </div>
                        </div>

                        <footer class="card-meta-footer">
                            <span>Olivarez College &bull; Dr. A. Santos Ave.</span>
                            <span>Station: <?= h($nodeStatus) ?></span>
                        </footer>
                    </article>
                </section>

                <script>
                    const CURRENT_TIER = <?= json_encode($latest['current_color']) ?>;
                    const PREDICTED_TIER = <?= json_encode($latest['predicted_30m_color']) ?>;

                    const VEHICLE_LABELS = {
                        motorcycle: 'Motorcycle / E-Bike',
                        sedan: 'Sedan / Hatchback',
                        suv: 'SUV / Pickup / Jeepney',
                        truck: 'Truck'
                    };

                    function isVehicleSafe(tierColor, vehicleKey) {
                        if (tierColor === 'Green') return true;
                        if (tierColor === 'Yellow') return vehicleKey === 'suv' || vehicleKey === 'truck';
                        return false;
                    }

                    function updateVerdictPill(el, tierColor, vehicleKey) {
                        const safe = isVehicleSafe(tierColor, vehicleKey);
                        const label = VEHICLE_LABELS[vehicleKey] || '';
                        el.classList.remove('verdict-idle', 'verdict-safe', 'verdict-unsafe');
                        if (safe) {
                            el.classList.add('verdict-safe');
                            el.innerHTML = '&#10003; SAFE FOR YOUR VEHICLE (' + label + ')';
                        } else {
                            el.classList.add('verdict-unsafe');
                            el.innerHTML = '&#10005; UNSAFE &mdash; DO NOT PASS (' + label + ')';
                        }
                    }

                    function checkVehicle(vehicleKey) {
                        document.querySelectorAll('.vehicle-pill-btn').forEach(btn => {
                            const active = btn.dataset.vehicle === vehicleKey;
                            btn.classList.toggle('is-active', active);
                            btn.setAttribute('aria-pressed', active ? 'true' : 'false');
                        });

                        updateVerdictPill(document.getElementById('currentVehicleVerdict'), CURRENT_TIER, vehicleKey);
                        updateVerdictPill(document.getElementById('predictedVehicleVerdict'), PREDICTED_TIER, vehicleKey);
                    }

                    function toggleCommuterTip() {
                        const btn = document.getElementById('commuterTipToggle');
                        const body = document.getElementById('commuterTipContent');
                        const isOpen = !body.hidden;
                        body.hidden = isOpen;
                        btn.setAttribute('aria-expanded', isOpen ? 'false' : 'true');
                        btn.classList.toggle('is-open', !isOpen);
                    }
                </script>
            <?php endif; ?>
        </div>
    </main>
</body>
</html>
