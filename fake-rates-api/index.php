<?php
// Fake external exchange-rate API. It behaves like a flaky third-party service:
// ~10% of calls fail with 503 (HTML body), ~10% hang for 8 seconds, the rest are fine.
// Set FORCE=fail or FORCE=slow (env var) to make every call behave one way.

$mode = getenv('FORCE') ?: ['fail', 'slow', 'ok', 'ok', 'ok', 'ok', 'ok', 'ok', 'ok', 'ok'][random_int(0, 9)];

if ($mode === 'fail') {
    http_response_code(503);
    echo '<html><body><h1>503 Service Unavailable</h1></body></html>';
    exit;
}

if ($mode === 'slow') {
    sleep(8);
}

header('Content-Type: application/json');
echo json_encode(['base' => 'USD', 'target' => 'EUR', 'rate' => 0.92]);
