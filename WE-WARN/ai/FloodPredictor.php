<?php
/**
 * WE-WARN AI Flood Predictive Engine
 *
 * Implements Ridge-Regularized Multiple Linear Regression (MLR) solved via
 * the Normal Equation (X^T X + lambda * I)^-1 X^T y using Gaussian elimination
 * with partial pivoting in pure PHP.
 */

declare(strict_types=1);

class FloodPredictor
{
    private const RIDGE_LAMBDA = 0.25;

    /**
     * Calibrated Dr. A. Santos Ave. (front of Olivarez College) 30-minute flood
     * progression training dataset:
     * [submerged_depth, ultrasonic_depth, float_low_green, float_med_yellow,
     *  float_high_red, catchbasin_rainfall, api_forecast_rainfall, target_depth_30m]
     */
    private const CALIBRATED_SAMPLES = [
        // Dry and baseline roadway readings
        [0.00,  0.00,  0, 0, 0, 0.00,  0.00,  0.00],
        [2.50,  2.70,  0, 0, 0, 1.00,  1.50,  3.50],
        [6.00,  6.20,  0, 0, 0, 2.50,  3.00,  8.30],
        [8.50,  8.20,  1, 0, 0, 3.00,  4.00,  11.40],

        // Green tier: ankle/knee level (< 25 cm), independent catchbasin vs API mixes + sensor spread
        [10.50, 10.80, 1, 0, 0, 5.20,  8.00,  16.60],
        [11.50, 11.80, 1, 0, 0, 4.50,  6.00,  16.20],
        [12.80, 11.20, 1, 0, 0, 14.00, 3.00,  19.20],
        [11.20, 12.80, 1, 0, 0, 3.00,  18.00, 22.50],
        [14.00, 14.40, 1, 0, 0, 7.00,  9.50,  21.40],
        [19.00, 19.30, 1, 0, 0, 2.00,  1.50,  19.80],
        [20.00, 20.40, 1, 0, 0, 16.00, 20.00, 35.80],
        [23.00, 21.00, 1, 0, 0, 18.00, 5.00,  31.20],
        [21.00, 23.00, 1, 0, 0, 5.00,  22.00, 35.20],

        // Yellow tier: waist level (25.00 - 44.99 cm)
        [26.00, 26.30, 1, 1, 0, 2.00,  1.50,  26.50],
        [28.00, 28.40, 1, 1, 0, 18.50, 24.00, 46.80],
        [29.50, 29.10, 1, 1, 0, 10.00, 11.00, 38.20],
        [31.50, 29.50, 1, 1, 0, 28.00, 6.00,  44.50],
        [29.50, 31.50, 1, 1, 0, 6.00,  30.00, 48.50],
        [31.00, 30.80, 1, 1, 0, 21.40, 26.00, 52.00],
        [34.50, 34.90, 1, 1, 0, 23.00, 28.00, 56.80],
        [41.00, 41.30, 1, 1, 0, 4.00,  3.50,  42.60],

        // Red tier: chest level or higher (>= 45.00 cm)
        [46.00, 45.70, 1, 1, 1, 28.00, 34.00, 68.50],
        [49.50, 49.80, 1, 1, 1, 8.00,  6.00,  51.20],
        [51.50, 49.50, 1, 1, 1, 32.00, 8.00,  62.00],
        [49.50, 51.50, 1, 1, 1, 8.00,  35.00, 67.20],
        [52.00, 51.60, 1, 1, 1, 36.00, 42.50, 76.20],
        [54.00, 53.60, 1, 1, 1, 38.00, 44.50, 79.40],
        [58.00, 58.30, 1, 1, 1, 41.00, 48.00, 84.50],
    ];

    /**
     * Classifies a water depth (cm) into color, passability enum, and threshold label.
     */
    public static function classifyDepth(float $depthCm): array
    {
        if ($depthCm >= 45.00) {
            return [
                'color'           => 'Red',
                'passability'     => 'Not Passable to All Vehicles',
                'threshold_label' => '≥ 45 cm → Red',
            ];
        }

        if ($depthCm >= 25.00) {
            return [
                'color'           => 'Yellow',
                'passability'     => 'Not Passable to Light Vehicles',
                'threshold_label' => '25–44 cm → Yellow',
            ];
        }

        return [
            'color'           => 'Green',
            'passability'     => 'Passable to All Vehicles',
            'threshold_label' => '< 25 cm → Green',
        ];
    }

    /**
     * Classifies a live sensor reading into current warning color & passability
     * using both depth thresholds and physical float switch states.
     */
    public static function classifyCurrentReading(
        float $submergedDepth,
        float $ultrasonicDepth,
        int $floatMedYellow,
        int $floatHighRed
    ): array {
        $effectiveDepth = max($submergedDepth, $ultrasonicDepth);

        if ($effectiveDepth >= 45.00 || $floatHighRed === 1) {
            return [
                'color'       => 'Red',
                'passability' => 'Not Passable to All Vehicles',
            ];
        }

        if ($effectiveDepth >= 25.00 || $floatMedYellow === 1) {
            return [
                'color'       => 'Yellow',
                'passability' => 'Not Passable to Light Vehicles',
            ];
        }

        return [
            'color'       => 'Green',
            'passability' => 'Passable to All Vehicles',
        ];
    }

    /**
     * Trains the Ridge-regularized MLR model on calibrated Dr. A. Santos Ave.
     * samples plus eligible historical pairs from telemetry_readings, then
     * predicts water depth and road passability 30 minutes ahead.
     */
    public static function predict30Min(array $reading, ?PDO $pdo = null): array
    {
        $submerged     = (float)($reading['submerged_depth'] ?? 0.0);
        $ultrasonic    = (float)($reading['ultrasonic_depth'] ?? 0.0);
        $floatLow      = !empty($reading['float_low_green']) ? 1.0 : 0.0;
        $floatMed      = !empty($reading['float_med_yellow']) ? 1.0 : 0.0;
        $floatHigh     = !empty($reading['float_high_red']) ? 1.0 : 0.0;
        $catchbasin    = (float)($reading['catchbasin_rainfall'] ?? 0.0);
        $apiForecast   = (float)($reading['api_forecast_rainfall'] ?? 0.0);

        $samples = self::CALIBRATED_SAMPLES;
        $historicalCount = 0;

        if ($pdo instanceof PDO) {
            $historicalSamples = self::extractHistoricalPairs($pdo);
            $historicalCount = count($historicalSamples);
            if ($historicalCount > 0) {
                $samples = array_merge($samples, $historicalSamples);
            }
        }

        [$designMatrix, $targets] = self::buildMatrices($samples);
        $weights = self::fitRidgeRegression($designMatrix, $targets, self::RIDGE_LAMBDA);

        $xInput = [
            1.0,
            $submerged,
            $ultrasonic,
            $floatLow,
            $floatMed,
            $floatHigh,
            $catchbasin,
            $apiForecast,
        ];

        $rawPredicted = 0.0;
        foreach ($weights as $idx => $beta) {
            $rawPredicted += $beta * $xInput[$idx];
        }
        $predictedDepth = max(0.0, round($rawPredicted, 2));

        // Build computation breakdown directly from effective depth and learned rainfall weights
        $baseDepthCm = round(max($submerged, $ultrasonic), 2);
        if ($baseDepthCm === 0.0 && $catchbasin === 0.0 && $apiForecast === 0.0) {
            $cbImpactCm  = 0.00;
            $apiImpactCm = 0.00;
        } else {
            $netRiseCm = round($predictedDepth - $baseDepthCm, 2);
            $cbWeighted = max(0.0, $weights[6]) * $catchbasin;
            $apiWeighted = max(0.0, $weights[7]) * $apiForecast;
            $weightedSum = $cbWeighted + $apiWeighted;

            if ($weightedSum > 1e-9) {
                $cbImpactCm  = round($netRiseCm * ($cbWeighted / $weightedSum), 2);
                $apiImpactCm = round($netRiseCm - $cbImpactCm, 2);
            } elseif ($netRiseCm !== 0.0) {
                $cbImpactCm  = round($netRiseCm / 2.0, 2);
                $apiImpactCm = round($netRiseCm - $cbImpactCm, 2);
            } else {
                $cbImpactCm  = 0.00;
                $apiImpactCm = 0.00;
            }
        }

        $finalDepthCm = max(0.0, round($baseDepthCm + $cbImpactCm + $apiImpactCm, 2));
        $classification = self::classifyDepth($finalDepthCm);
        $rSquared = self::computeRSquared($designMatrix, $targets, $weights);

        return [
            'predicted_depth_cm'        => $finalDepthCm,
            'predicted_30m_color'       => $classification['color'],
            'predicted_30m_passability' => $classification['passability'],
            'breakdown' => [
                'base_depth_cm'        => number_format($baseDepthCm, 2, '.', ''),
                'catchbasin_impact_cm' => number_format($cbImpactCm, 2, '.', ''),
                'api_impact_cm'        => number_format($apiImpactCm, 2, '.', ''),
                'predicted_depth_cm'   => number_format($finalDepthCm, 2, '.', ''),
                'threshold_label'      => $classification['threshold_label'],
            ],
            'weights'                   => array_map(static fn (float $w): float => round($w, 6), $weights),
            'training_samples'          => count($samples),
            'historical_samples_used'   => $historicalCount,
            'r_squared'                 => round($rSquared, 4),
        ];
    }

    /**
     * Extracts genuine time-separated (~30 min) historical progression pairs
     * from telemetry_readings so the MLR adapts to real station history.
     */
    private static function extractHistoricalPairs(PDO $pdo): array
    {
        $stmt = $pdo->query(
            'SELECT node_id, submerged_depth, ultrasonic_depth,
                    float_low_green, float_med_yellow, float_high_red,
                    catchbasin_rainfall, api_forecast_rainfall,
                    UNIX_TIMESTAMP(recorded_at) AS recorded_ts
             FROM telemetry_readings
             ORDER BY recorded_at ASC, telemetry_id ASC
             LIMIT 200'
        );
        $rows = $stmt->fetchAll();
        $count = count($rows);
        if ($count < 2) {
            return [];
        }

        $pairs = [];
        for ($i = 0; $i < $count; $i++) {
            $base = $rows[$i];
            $baseTs = (int)$base['recorded_ts'];
            $bestMatch = null;
            $bestDiffFrom30 = PHP_INT_MAX;

            for ($j = $i + 1; $j < $count; $j++) {
                $cand = $rows[$j];
                if ((int)$cand['node_id'] !== (int)$base['node_id']) {
                    continue;
                }

                $deltaMinutes = ((int)$cand['recorded_ts'] - $baseTs) / 60.0;
                if ($deltaMinutes < 15.0) {
                    continue;
                }
                if ($deltaMinutes > 45.0) {
                    break;
                }

                $distFrom30 = abs($deltaMinutes - 30.0);
                if ($distFrom30 < $bestDiffFrom30) {
                    $bestDiffFrom30 = $distFrom30;
                    $bestMatch = [$cand, $deltaMinutes];
                }
            }

            if ($bestMatch !== null) {
                [$targetRow, $deltaMinutes] = $bestMatch;
                $baseAvgDepth = ((float)$base['submerged_depth'] + (float)$base['ultrasonic_depth']) / 2.0;
                $targetAvgDepth = ((float)$targetRow['submerged_depth'] + (float)$targetRow['ultrasonic_depth']) / 2.0;
                $rawDelta = $targetAvgDepth - $baseAvgDepth;
                $scaledDelta = $rawDelta * (30.0 / $deltaMinutes);

                // Ignore non-physical jumps caused by switching manual simulator presets
                $heavyRain = ((float)$base['catchbasin_rainfall'] >= 15.0 || (float)$base['api_forecast_rainfall'] >= 15.0);
                if (abs($scaledDelta) > 25.0 || ($heavyRain && $rawDelta < -5.0)) {
                    continue;
                }

                $scaled30mDepth = max(0.0, $baseAvgDepth + $scaledDelta);

                $pairs[] = [
                    (float)$base['submerged_depth'],
                    (float)$base['ultrasonic_depth'],
                    (int)$base['float_low_green'],
                    (int)$base['float_med_yellow'],
                    (int)$base['float_high_red'],
                    (float)$base['catchbasin_rainfall'],
                    (float)$base['api_forecast_rainfall'],
                    round($scaled30mDepth, 2),
                ];
            }
        }

        return $pairs;
    }

    /**
     * Converts raw training tuples into design matrix X (with bias 1.0) and vector y.
     */
    private static function buildMatrices(array $samples): array
    {
        $X = [];
        $y = [];

        foreach ($samples as $row) {
            $X[] = [
                1.0,
                (float)$row[0],
                (float)$row[1],
                (float)$row[2],
                (float)$row[3],
                (float)$row[4],
                (float)$row[5],
                (float)$row[6],
            ];
            $y[] = (float)$row[7];
        }

        return [$X, $y];
    }

    /**
     * Solves (X^T X + lambda * diag(0, 1, ..., 1)) * beta = X^T y
     * via Gaussian elimination with partial pivoting.
     */
    private static function fitRidgeRegression(array $X, array $y, float $lambda): array
    {
        $n = count($X);
        $p = count($X[0]);

        $XtX = array_fill(0, $p, array_fill(0, $p, 0.0));
        $Xty = array_fill(0, $p, 0.0);

        for ($i = 0; $i < $n; $i++) {
            $xi = $X[$i];
            $yi = $y[$i];
            for ($j = 0; $j < $p; $j++) {
                $Xty[$j] += $xi[$j] * $yi;
                for ($k = 0; $k < $p; $k++) {
                    $XtX[$j][$k] += $xi[$j] * $xi[$k];
                }
            }
        }

        // Apply Ridge penalty to feature weights only (do not penalize intercept j = 0)
        for ($j = 1; $j < $p; $j++) {
            $XtX[$j][$j] += $lambda;
        }

        return self::solveLinearSystem($XtX, $Xty);
    }

    /**
     * Solves A * x = b in-place using Gaussian elimination with partial pivoting.
     */
    private static function solveLinearSystem(array $A, array $b): array
    {
        $n = count($b);

        for ($col = 0; $col < $n; $col++) {
            // Partial pivoting
            $pivotRow = $col;
            $maxVal = abs($A[$col][$col]);
            for ($row = $col + 1; $row < $n; $row++) {
                $val = abs($A[$row][$col]);
                if ($val > $maxVal) {
                    $maxVal = $val;
                    $pivotRow = $row;
                }
            }

            if ($pivotRow !== $col) {
                [$A[$col], $A[$pivotRow]] = [$A[$pivotRow], $A[$col]];
                [$b[$col], $b[$pivotRow]] = [$b[$pivotRow], $b[$col]];
            }

            $pivot = $A[$col][$col];
            if (abs($pivot) < 1e-12) {
                throw new RuntimeException('Singular normal matrix encountered during MLR fitting.');
            }

            // Normalize pivot row
            for ($j = $col; $j < $n; $j++) {
                $A[$col][$j] /= $pivot;
            }
            $b[$col] /= $pivot;

            // Eliminate column from all other rows (Gauss-Jordan)
            for ($row = 0; $row < $n; $row++) {
                if ($row === $col) {
                    continue;
                }
                $factor = $A[$row][$col];
                if ($factor === 0.0) {
                    continue;
                }
                for ($j = $col; $j < $n; $j++) {
                    $A[$row][$j] -= $factor * $A[$col][$j];
                }
                $b[$row] -= $factor * $b[$col];
            }
        }

        return $b;
    }

    /**
     * Computes coefficient of determination (R^2) over the training matrix.
     */
    private static function computeRSquared(array $X, array $y, array $weights): float
    {
        $n = count($y);
        if ($n === 0) {
            return 0.0;
        }

        $meanY = array_sum($y) / $n;
        $ssTot = 0.0;
        $ssRes = 0.0;

        for ($i = 0; $i < $n; $i++) {
            $yHat = 0.0;
            foreach ($weights as $k => $beta) {
                $yHat += $beta * $X[$i][$k];
            }
            $diffTot = $y[$i] - $meanY;
            $diffRes = $y[$i] - $yHat;
            $ssTot += $diffTot * $diffTot;
            $ssRes += $diffRes * $diffRes;
        }

        if ($ssTot < 1e-12) {
            return 1.0;
        }

        return max(0.0, 1.0 - ($ssRes / $ssTot));
    }
}
