<?php
/**
 * Secure GitHub Webhook Auto-Deployment Script
 */

// Define your webhook secret key (set the same key in your GitHub Webhook settings)
define('GITHUB_WEBHOOK_SECRET', 'my_super_secret_webhook_key_123');
define('DEPLOY_LOG_FILE', __DIR__ . '/deploy.log');

function log_message($msg) {
    file_put_contents(DEPLOY_LOG_FILE, date('[Y-m-d H:i:s] ') . $msg . "\n", FILE_APPEND);
}

// 1. Get the signature header
$signature = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '';

if (empty($signature)) {
    log_message("Access Denied: Missing HTTP_X_HUB_SIGNATURE_256 header.");
    http_response_code(400);
    echo "Access Denied: Signature required.";
    exit;
}

// 2. Get the raw request payload body
$payload = file_get_contents('php://input');

// 3. Verify payload signature
$parts = explode('=', $signature, 2);
$algo = $parts[0] ?? '';
$hash = $parts[1] ?? '';

if ($algo !== 'sha256') {
    log_message("Access Denied: Invalid signature algorithm: $algo");
    http_response_code(400);
    echo "Access Denied: Invalid signature algorithm.";
    exit;
}

$calculatedHash = hash_hmac('sha256', $payload, GITHUB_WEBHOOK_SECRET);

if (!hash_equals($hash, $calculatedHash)) {
    log_message("Access Denied: Signature verification failed. Hash mismatch.");
    http_response_code(403);
    echo "Access Denied: Signature mismatch.";
    exit;
}

// 4. Decode payload and check push ref
$data = json_decode($payload, true);
$ref = $data['ref'] ?? '';

// Only pull if push event is on the 'main' branch
if ($ref !== 'refs/heads/main') {
    log_message("Ignored: Push event was on branch '$ref' instead of refs/heads/main.");
    echo "Deployment Ignored: Branch mismatch.";
    exit;
}

log_message("Initiating deployment for refs/heads/main...");

// 5. Run git pull command (logs error output)
$output = [];
$returnCode = 0;
exec("git pull origin main 2>&1", $output, $returnCode);

$logOutput = implode("\n", $output);
log_message("Git Pull Result (Code: $returnCode):\n$logOutput");

if ($returnCode === 0) {
    log_message("Deployment completed successfully.");
    echo "Deployment completed successfully.";
} else {
    log_message("Deployment failed: git pull command returned error code.");
    http_response_code(500);
    echo "Deployment failed! Check deploy.log for details.";
}
