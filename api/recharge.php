<?php
/**
 * Vendor Recharge API Endpoint (JSON mediator)
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-Token');

// Handle preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/wallet.php';
require_once dirname(__DIR__) . '/includes/recharge_gateway.php';

// Define custom response sender that also logs everything to api_logs
function sendAPIResponse($responseCode, $responseData, $transactionId = null) {
    global $apiToken, $rechargeNumber, $amount, $productCode, $clientTxid;
    
    // Capture request parameters
    $requestPayload = [
        'api_token' => $apiToken,
        'recharge_number' => $rechargeNumber,
        'amount' => $amount,
        'product_code' => $productCode,
        'client_txid' => $clientTxid
    ];
    
    // Read request headers
    $headers = [];
    if (function_exists('getallheaders')) {
        $headers = getallheaders();
    } else {
        foreach ($_SERVER as $name => $value) {
            if (substr($name, 0, 5) == 'HTTP_') {
                $headers[str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($name, 5)))))] = $value;
            }
        }
    }
    
    // Log Downstream API Call
    writeAPILog($transactionId, 'downstream', 'api/recharge.php', $headers, $requestPayload, $responseData, $responseCode);
    
    http_response_code($responseCode);
    echo json_encode($responseData);
    exit;
}

/**
 * Retrieve the client's real IP address, accounting for Cloudflare and proxies.
 */
function getClientIP() {
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
        return $_SERVER['HTTP_CF_CONNECTING_IP'];
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ips = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        return trim($ips[0]);
    }
    return $_SERVER['REMOTE_ADDR'] ?? '';
}

/**
 * Extract the hostname from the request's HTTP Origin or Referer headers.
 */
function getClientDomain() {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '';
    if (empty($origin)) {
        return '';
    }
    $host = parse_url($origin, PHP_URL_HOST);
    return $host ? strtolower($host) : '';
}

$db = getDBConnection();

// 1. Gather Input parameters (Supports raw JSON body, POST, and GET)
$inputRaw = file_get_contents('php://input');
$inputData = json_decode($inputRaw, true) ?? [];

$apiToken = $_SERVER['HTTP_X_API_TOKEN'] ?? $_SERVER['HTTP_AUTHORIZATION'] ?? $_REQUEST['api_token'] ?? $inputData['api_token'] ?? '';
// Strip 'Bearer ' if present in Authorization header
if (strpos($apiToken, 'Bearer ') === 0) {
    $apiToken = substr($apiToken, 7);
}

$rechargeNumber = $_REQUEST['recharge_number'] ?? $_REQUEST['number'] ?? $inputData['recharge_number'] ?? $inputData['number'] ?? '';
$amount = $_REQUEST['amount'] ?? $inputData['amount'] ?? 0;
$productCode = $_REQUEST['product_code'] ?? $_REQUEST['operator'] ?? $inputData['product_code'] ?? $inputData['operator'] ?? '';
$clientTxid = $_REQUEST['client_txid'] ?? $_REQUEST['usertxid'] ?? $inputData['client_txid'] ?? $inputData['usertxid'] ?? '';

// 2. Initial Parameter Validation
if (empty($apiToken)) {
    sendAPIResponse(401, [
        'status' => 'failed',
        'message' => 'API Token is missing or empty. Provide X-API-Token header or api_token parameter.'
    ]);
}

if (empty($rechargeNumber)) {
    sendAPIResponse(400, [
        'status' => 'failed',
        'message' => 'Recharge number is required (parameter: recharge_number or number).'
    ]);
}

if (empty($productCode)) {
    sendAPIResponse(400, [
        'status' => 'failed',
        'message' => 'Product operator code is required (parameter: product_code or operator).'
    ]);
}

$amount = (float)$amount;
if ($amount <= 0) {
    sendAPIResponse(400, [
        'status' => 'failed',
        'message' => 'Recharge amount must be a positive number greater than 0.'
    ]);
}

// 3. API Token Authentication
$vendor = Auth::validateAPIToken($apiToken);
if (!$vendor) {
    sendAPIResponse(401, [
        'status' => 'failed',
        'message' => 'Invalid, expired, or inactive API Token.'
    ]);
}

// 3.2. IP Whitelist Validation
$ipMatched = false;
if (!empty($vendor['allowed_ips'])) {
    $clientIp = getClientIP();
    $allowedIps = array_map('trim', explode(',', $vendor['allowed_ips']));
    if (in_array($clientIp, $allowedIps)) {
        $ipMatched = true;
    } else {
        sendAPIResponse(403, [
            'status' => 'failed',
            'message' => "Unauthorized request IP address: {$clientIp}"
        ]);
    }
}

// 3.3. Domain Whitelist Validation (bypassed if IP is already verified)
if (!$ipMatched && !empty($vendor['allowed_domains'])) {
    $clientDomain = getClientDomain();
    $allowedDomains = array_map('trim', explode(',', strtolower($vendor['allowed_domains'])));
    
    $domainMatched = false;
    foreach ($allowedDomains as $domain) {
        if ($clientDomain === $domain || (strpos($domain, '*.') === 0 && str_ends_with($clientDomain, substr($domain, 1)))) {
            $domainMatched = true;
            break;
        }
    }
    
    if (!$domainMatched) {
        sendAPIResponse(403, [
            'status' => 'failed',
            'message' => "Unauthorized request domain: " . ($clientDomain ?: 'Direct (No Origin Header)')
        ]);
    }
}

// 3.5. License Billing Enforcement Check
require_once dirname(__DIR__) . '/includes/billing.php';
Billing::syncBilling($db);
if (Billing::isApiBlocked($db)) {
    sendAPIResponse(200, [
        'status' => 'failed',
        'message' => 'Contact your API Provider'
    ]);
}

// 4. Product Verification
$prodStmt = $db->prepare("SELECT * FROM products WHERE code = ? AND status = 'active'");
$prodStmt->execute([$productCode]);
$product = $prodStmt->fetch();

if (!$product) {
    sendAPIResponse(400, [
        'status' => 'failed',
        'message' => "Invalid or disabled product operator code: '{$productCode}'."
    ]);
}

// 5. Transaction setup and wallet deduction
// Calculate selling commission, getting commission, deducted amount, and admin earnings
$sellingCommPct = (float)$product['selling_commission']; // Default Fallback
$packageStatus = 'active'; // Default
if (!empty($vendor['package_id'])) {
    $pkgStmt = $db->prepare("SELECT selling_commission, status FROM package_commissions WHERE package_id = ? AND product_id = ?");
    $pkgStmt->execute([$vendor['package_id'], $product['id']]);
    $pkgComm = $pkgStmt->fetch();
    if ($pkgComm !== false) {
        $sellingCommPct = (float)$pkgComm['selling_commission'];
        $packageStatus = $pkgComm['status'] ?? 'active';
    }
}

if ($packageStatus === 'inactive') {
    sendAPIResponse(400, [
        'status' => 'failed',
        'message' => "This product operator code is disabled under your commission package template."
    ]);
}
$gettingCommPct = (float)$product['getting_commission'];

$commissionPaidToVendor = $amount * ($sellingCommPct / 100.0);
$deductedAmount = $amount - $commissionPaidToVendor;

$adminCommissionEarned = $amount * (($gettingCommPct - $sellingCommPct) / 100.0);

// Generate atomic Transaction ID
$systemTxid = 'TXN_' . strtoupper(bin2hex(random_bytes(8)));

$db->beginTransaction();
try {
    // Row Lock the Vendor Wallet Balance to verify and deduct
    $lockQuery = "SELECT wallet_balance FROM vendors WHERE id = ?";
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
        $lockQuery .= " FOR UPDATE";
    }
    $lockStmt = $db->prepare($lockQuery);
    $lockStmt->execute([$vendor['id']]);
    $vendorWallet = $lockStmt->fetch();
    
    $currentBalance = (float)$vendorWallet['wallet_balance'];
    if ($currentBalance < $deductedAmount) {
        throw new Exception("Insufficient Wallet Balance. Required: " . number_format($deductedAmount, 2) . ", Available: " . number_format($currentBalance, 2));
    }
    
    // Create the Main Transaction entry (Status starts as Pending)
    $insertTx = $db->prepare("
        INSERT INTO transactions (
            vendor_id, product_id, recharge_number, requested_amount, deducted_amount, 
            selling_commission_percentage, commission_paid_to_vendor, 
            getting_commission_percentage, admin_commission_earned, 
            client_txid, system_txid, status, api_provider
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending', ?)
    ");
    $insertTx->execute([
        $vendor['id'],
        $product['id'],
        $rechargeNumber,
        $amount,
        $deductedAmount,
        $sellingCommPct,
        $commissionPaidToVendor,
        $gettingCommPct,
        $adminCommissionEarned,
        !empty($clientTxid) ? $clientTxid : null,
        $systemTxid,
        $product['api_provider']
    ]);
    
    $transactionId = $db->lastInsertId();
    
    // Deduct from wallet
    $newBalance = $currentBalance - $deductedAmount;
    $updateWallet = $db->prepare("UPDATE vendors SET wallet_balance = ? WHERE id = ?");
    $updateWallet->execute([$newBalance, $vendor['id']]);
    
    // Write Debit entry to the wallet log ledger
    $logLedger = $db->prepare("
        INSERT INTO wallet_logs (vendor_id, amount, balance_before, balance_after, type, description, transaction_id)
        VALUES (?, ?, ?, ?, 'Debit', ?, ?)
    ");
    $logLedger->execute([
        $vendor['id'],
        -$deductedAmount,
        $currentBalance,
        $newBalance,
        "Debit for recharge {$systemTxid} ({$product['name']})",
        $transactionId
    ]);
    
    $db->commit();
} catch (Exception $e) {
    $db->rollBack();
    sendAPIResponse(400, [
        'status' => 'failed',
        'message' => $e->getMessage()
    ]);
}

// 6. Forward Recharge Request to the Upstream Gateway (MRobotics)
$upstreamResponse = RechargeGateway::sendRequest($rechargeNumber, $amount, $product['code'], $systemTxid, $vendor['id']);

$finalStatus = $upstreamResponse['status']; // 'Success', 'Pending', 'Failed'
$upstreamTxid = $upstreamResponse['upstream_txid'];
$rawResponse = $upstreamResponse['raw_response'];
$gatewayMessage = $upstreamResponse['message'];

// 7. Post-Process the Transaction Response
if ($finalStatus === 'Success') {
    // Complete the transaction
    $updateTx = $db->prepare("UPDATE transactions SET status = 'Success', upstream_txid = ?, response_json = ? WHERE id = ?");
    $updateTx->execute([$upstreamTxid, $rawResponse, $transactionId]);
    
    sendAPIResponse(200, [
        'status' => 'success',
        'message' => 'Recharge completed successfully.',
        'data' => [
            'system_txid' => $systemTxid,
            'client_txid' => $clientTxid,
            'recharge_number' => $rechargeNumber,
            'requested_amount' => $amount,
            'deducted_amount' => $deductedAmount,
            'commission_paid' => $commissionPaidToVendor,
            'status' => 'Success',
            'upstream_txid' => $upstreamTxid
        ]
    ], $transactionId);
    
} elseif ($finalStatus === 'Failed') {
    // Upstream failed - Execute instant, transaction-locked rollback refund!
    $db->beginTransaction();
    try {
        // Lock vendor wallet
        $lockQuery = "SELECT wallet_balance FROM vendors WHERE id = ?";
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            $lockQuery .= " FOR UPDATE";
        }
        $lockStmt = $db->prepare($lockQuery);
        $lockStmt->execute([$vendor['id']]);
        $vendorWallet = $lockStmt->fetch();
        $balanceBeforeRefund = (float)$vendorWallet['wallet_balance'];
        $balanceAfterRefund = $balanceBeforeRefund + $deductedAmount;
        
        // Update transaction status to Failed (or Refunded)
        $updateTx = $db->prepare("UPDATE transactions SET status = 'Refunded', response_json = ? WHERE id = ?");
        $updateTx->execute([$rawResponse, $transactionId]);
        
        // Refund vendor wallet
        $refundWallet = $db->prepare("UPDATE vendors SET wallet_balance = ? WHERE id = ?");
        $refundWallet->execute([$balanceAfterRefund, $vendor['id']]);
        
        // Write Refund entry to ledger
        $logLedger = $db->prepare("
            INSERT INTO wallet_logs (vendor_id, amount, balance_before, balance_after, type, description, transaction_id)
            VALUES (?, ?, ?, ?, 'Refund', ?, ?)
        ");
        $logLedger->execute([
            $vendor['id'],
            $deductedAmount,
            $balanceBeforeRefund,
            $balanceAfterRefund,
            "Refund for failed recharge {$systemTxid} ({$product['name']})",
            $transactionId
        ]);
        
        $db->commit();
    } catch (Exception $ex) {
        $db->rollBack();
        // Fallback logging - even if database rollback fails, we must keep trace of the refund
        error_log("CRITICAL REFUND FAILURE: Vendor: {$vendor['id']}, TxID: {$systemTxid}, Error: " . $ex->getMessage());
    }
    
    sendAPIResponse(400, [
        'status' => 'failed',
        'message' => 'Recharge failed. Funds have been refunded to your wallet.',
        'error_detail' => $gatewayMessage,
        'data' => [
            'system_txid' => $systemTxid,
            'client_txid' => $clientTxid,
            'status' => 'Refunded'
        ]
    ], $transactionId);
    
} else {
    // Transaction is Pending in queue
    $updateTx = $db->prepare("UPDATE transactions SET status = 'Pending', upstream_txid = ?, response_json = ? WHERE id = ?");
    $updateTx->execute([$upstreamTxid, $rawResponse, $transactionId]);
    
    sendAPIResponse(202, [
        'status' => 'pending',
        'message' => 'Recharge is currently pending in queue.',
        'data' => [
            'system_txid' => $systemTxid,
            'client_txid' => $clientTxid,
            'recharge_number' => $rechargeNumber,
            'requested_amount' => $amount,
            'deducted_amount' => $deductedAmount,
            'commission_paid' => $commissionPaidToVendor,
            'status' => 'Pending',
            'upstream_txid' => $upstreamTxid
        ]
    ], $transactionId);
}
