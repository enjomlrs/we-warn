<?php
/**
 * WE-WARN Atomic Telemetry Processor & AI Prediction Writer
 * Validates simulated/sensor readings, classifies current flood tier, runs
 * FloodPredictor::predict30Min(), and writes across 4 tables inside an InnoDB transaction.
 */

declare(strict_types=1);

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/ai/FloodPredictor.php';

ensureSession();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: simulator.php');
    exit;
}

function failSimulator(string $message): void
{
    $_SESSION['sim_error'] = $message;
    header('Location: simulator.php');
    exit;
}

$nodeId = filter_input(INPUT_POST, 'node_id', FILTER_VALIDATE_INT);
if ($nodeId === false || $nodeId === null || $nodeId <= 0) {
    failSimulator('Please select a valid sensor node.');
}

// Verify sensor node exists before inserting telemetry
$nodeCheck = $pdo->prepare('SELECT node_id FROM sensor_nodes WHERE node_id = ? LIMIT 1');
$nodeCheck->execute([$nodeId]);
if ($nodeCheck->fetch() === false) {
    failSimulator('Selected sensor node does not exist.');
}

$numericFields = [
    'submerged_depth'       => 'Submerged depth',
    'ultrasonic_depth'      => 'Ultrasonic depth',
    'catchbasin_rainfall'   => 'Catch-basin rainfall',
    'api_forecast_rainfall' => 'API forecast rainfall',
];

$parsed = [];
foreach ($numericFields as $field => $label) {
    $raw = $_POST[$field] ?? null;
    if ($raw === null || $raw === '' || !is_numeric($raw)) {
        failSimulator($label . ' must be a valid numeric value.');
    }
    $val = (float)$raw;
    if (!is_finite($val) || $val < 0.0 || $val > 999.99) {
        failSimulator($label . ' must be between 0.00 and 999.99.');
    }
    $parsed[$field] = round($val, 2);
}

$floatLowGreen  = !empty($_POST['float_low_green']) ? 1 : 0;
$floatMedYellow = !empty($_POST['float_med_yellow']) ? 1 : 0;
$floatHighRed   = !empty($_POST['float_high_red']) ? 1 : 0;

// Determine current warning tier (>= 45 cm or high float = Red; >= 25 cm or med float = Yellow; else Green)
$currentWarning = FloodPredictor::classifyCurrentReading(
    $parsed['submerged_depth'],
    $parsed['ultrasonic_depth'],
    $floatMedYellow,
    $floatHighRed
);

// Run 30-minute Multiple Linear Regression AI flood prediction
$prediction = FloodPredictor::predict30Min([
    'submerged_depth'       => $parsed['submerged_depth'],
    'ultrasonic_depth'      => $parsed['ultrasonic_depth'],
    'float_low_green'       => $floatLowGreen,
    'float_med_yellow'      => $floatMedYellow,
    'float_high_red'        => $floatHighRed,
    'catchbasin_rainfall'   => $parsed['catchbasin_rainfall'],
    'api_forecast_rainfall' => $parsed['api_forecast_rainfall'],
], $pdo);

try {
    $pdo->beginTransaction();

    $insertTelemetry = $pdo->prepare(
        'INSERT INTO telemetry_readings (
            node_id,
            submerged_depth,
            ultrasonic_depth,
            float_low_green,
            float_med_yellow,
            float_high_red,
            catchbasin_rainfall,
            api_forecast_rainfall
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $insertTelemetry->execute([
        $nodeId,
        $parsed['submerged_depth'],
        $parsed['ultrasonic_depth'],
        $floatLowGreen,
        $floatMedYellow,
        $floatHighRed,
        $parsed['catchbasin_rainfall'],
        $parsed['api_forecast_rainfall'],
    ]);

    $telemetryId = (int)$pdo->lastInsertId();

    $insertWarning = $pdo->prepare(
        'INSERT INTO current_warnings (telemetry_id, current_color, current_passability)
         VALUES (?, ?, ?)'
    );
    $insertWarning->execute([
        $telemetryId,
        $currentWarning['color'],
        $currentWarning['passability'],
    ]);

    $insertPrediction = $pdo->prepare(
        'INSERT INTO ai_predictions (
            telemetry_id,
            predicted_30m_color,
            predicted_30m_passability,
            forecast_target_time
        ) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 30 MINUTE))'
    );
    $insertPrediction->execute([
        $telemetryId,
        $prediction['predicted_30m_color'],
        $prediction['predicted_30m_passability'],
    ]);

    $updateNode = $pdo->prepare(
        'UPDATE sensor_nodes SET last_active = NOW() WHERE node_id = ?'
    );
    $updateNode->execute([$nodeId]);

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    failSimulator('Unable to save reading atomically. Please try again.');
}

header('Location: index.php');
exit;
