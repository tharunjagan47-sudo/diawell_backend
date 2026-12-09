<?php
require_once __DIR__ . '/RandomForestPredictor.php';

/**
 * Evaluates the native PHP Random Forest Ensemble (100 Classifier + 100 Regressor trees)
 * directly inside PHP with zero HTTP/API/cURL overhead.
 */
function fetchReportMlInsights(array $features): array
{
    $rf = new RandomForestPredictor();
    return $rf->predict($features);
}

function computeStdDev(array $values): float
{
    $n = count($values);
    if ($n < 2) {
        return 0.0;
    }
    $mean = array_sum($values) / $n;
    $sumSq = 0.0;
    foreach ($values as $v) {
        $diff = ((float) $v) - $mean;
        $sumSq += $diff * $diff;
    }
    return round(sqrt($sumSq / $n), 1);
}

