<?php
/**
 * ============================================================
 *  SAMPLE CALLBACK RECEIVER - Webhook Test Endpoint
 * ============================================================
 *  Set this file's URL as the "Callback URL" in Vendor Settings.
 *  Every time Admin marks a transaction Success or Failed,
 *  this file will receive a POST JSON push and log it to:
 *  -> callback_log.txt  (in the same directory as this file)
 *
 *  URL to use as Callback URL:
 *  http://yourdomain.com/callback_receiver.php
 * ============================================================
 */

// ---- Configuration ----
define('LOG_FILE', __DIR__ . '/callback_log.txt');
define('SECRET_KEY', '');  // Optional: Set a secret key to validate requests (leave empty to accept all)

// ---- Capture incoming request ----
$timestamp   = date('Y-m-d H:i:s');
$method      = $_SERVER['REQUEST_METHOD'] ?? 'UNKNOWN';
$remoteIp    = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$contentType = $_SERVER['CONTENT_TYPE'] ?? '';

// Read raw body
$rawBody = file_get_contents('php://input');

// Try to decode JSON
$payload = null;
$parseError = null;
if (!empty($rawBody)) {
    $payload = json_decode($rawBody, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        $parseError = json_last_error_msg();
    }
}

// Also capture POST form fields (if sent as form-data)
$postFields = !empty($_POST) ? $_POST : [];

// ---- Build log entry ----
$logEntry  = str_repeat('=', 72) . PHP_EOL;
$logEntry .= "  CALLBACK RECEIVED" . PHP_EOL;
$logEntry .= str_repeat('=', 72) . PHP_EOL;
$logEntry .= "  Timestamp  : {$timestamp}" . PHP_EOL;
$logEntry .= "  Method     : {$method}" . PHP_EOL;
$logEntry .= "  Remote IP  : {$remoteIp}" . PHP_EOL;
$logEntry .= "  Content-Type: {$contentType}" . PHP_EOL;
$logEntry .= str_repeat('-', 72) . PHP_EOL;

if ($payload !== null) {
    $logEntry .= "  PARSED JSON PAYLOAD:" . PHP_EOL;
    $logEntry .= PHP_EOL;

    // Pretty-print known fields
    $fields = [
        'system_txid'    => 'System TX ID',
        'client_txid'    => 'Client TX ID',
        'operator'       => 'Operator',
        'number'         => 'Subscriber Number',
        'face_value'     => 'Face Value (Rs.)',
        'deducted_value' => 'Deducted Value (Rs.)',
        'status'         => 'Status',
        'timestamp'      => 'Transaction Timestamp',
    ];

    foreach ($fields as $key => $label) {
        if (isset($payload[$key])) {
            $value = $payload[$key];
            $logEntry .= sprintf("  %-22s: %s", $label, $value) . PHP_EOL;
        }
    }

    // Dump full raw JSON
    $logEntry .= PHP_EOL;
    $logEntry .= "  FULL RAW JSON:" . PHP_EOL;
    $logEntry .= json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;

} elseif (!empty($postFields)) {
    $logEntry .= "  FORM POST DATA:" . PHP_EOL;
    foreach ($postFields as $k => $v) {
        $logEntry .= "  {$k} = {$v}" . PHP_EOL;
    }
} else {
    $logEntry .= "  RAW BODY:" . PHP_EOL;
    $logEntry .= ($rawBody ?: '(empty)') . PHP_EOL;
    if ($parseError) {
        $logEntry .= "  JSON Parse Error: {$parseError}" . PHP_EOL;
    }
}

$logEntry .= str_repeat('=', 72) . PHP_EOL;
$logEntry .= PHP_EOL;

// ---- Write to log file ----
file_put_contents(LOG_FILE, $logEntry, FILE_APPEND | LOCK_EX);

// ---- Send acknowledgement response ----
http_response_code(200);
header('Content-Type: application/json');

echo json_encode([
    'received'  => true,
    'timestamp' => $timestamp,
    'status'    => 'logged',
    'message'   => 'Callback received and logged successfully.'
]);
exit;
