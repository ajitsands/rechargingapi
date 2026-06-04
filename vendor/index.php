<?php
/**
 * Vendor Dashboard Panel
 */

require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/wallet.php';
require_once dirname(__DIR__) . '/includes/recharge_gateway.php';

$db = getDBConnection();
$errorMsg = '';
$successMsg = '';

// Fetch branding settings
$brandingName = 'CyberRecharge Mediator';
$brandingLogo = '';
try {
    $brandStmt = $db->query("SELECT * FROM global_settings");
    if ($brandStmt) {
        $settings = $brandStmt->fetchAll(PDO::FETCH_KEY_PAIR);
        if (isset($settings['branding_name']) && $settings['branding_name'] !== '') {
            $brandingName = $settings['branding_name'];
        }
        if (isset($settings['branding_logo'])) {
            $brandingLogo = $settings['branding_logo'];
        }
    }
} catch (Exception $e) {
    // ignore
}

// Handle actions
$action = $_REQUEST['action'] ?? '';

// --- CONTROLLER ACTIONS ---
if ($action === 'login') {
    $username = trim($_POST['username'] ?? '');
    $password = trim($_POST['password'] ?? '');
    
    if (empty($username) || empty($password)) {
        $errorMsg = 'Please enter both username and password.';
    } else {
        if (Auth::vendorLogin($username, $password)) {
            header("Location: index.php?view=dashboard");
            exit;
        } else {
            $errorMsg = 'Invalid username, password, or your account is deactivated.';
        }
    }
}

if ($action === 'logout') {
    Auth::vendorLogout();
    header("Location: index.php?view=login");
    exit;
}

// Check auth unless viewing login
$view = $_GET['view'] ?? 'dashboard';
if ($view !== 'login') {
    Auth::requireVendor();
} else {
    // If already logged in, skip login page
    if (Auth::isVendorLoggedIn()) {
        header("Location: index.php?view=dashboard");
        exit;
    }
}

$vendorId = $_SESSION['vendor_id'] ?? 0;

// ACTION: Vendor self password change
if ($action === 'change_vendor_password' && Auth::isVendorLoggedIn()) {
    $currentPass = $_POST['current_password'] ?? '';
    $newPass = $_POST['new_password'] ?? '';
    $confirmPass = $_POST['confirm_password'] ?? '';

    if (empty($currentPass) || empty($newPass) || empty($confirmPass)) {
        $errorMsg = 'All fields are required.';
    } elseif ($newPass !== $confirmPass) {
        $errorMsg = 'New password and confirmation do not match.';
    } else {
        try {
            $stmt = $db->prepare("SELECT password_hash FROM vendors WHERE id = ?");
            $stmt->execute([$vendorId]);
            $hash = $stmt->fetchColumn();

            if ($hash && password_verify($currentPass, $hash)) {
                $newHash = password_hash($newPass, PASSWORD_DEFAULT);
                $upd = $db->prepare("UPDATE vendors SET password_hash = ? WHERE id = ?");
                $upd->execute([$newHash, $vendorId]);
                $successMsg = 'Your password has been changed successfully!';
            } else {
                $errorMsg = 'Current password verification failed.';
            }
        } catch (Exception $e) {
            $errorMsg = 'Error changing password: ' . $e->getMessage();
        }
    }
}

if ($action === 'manual_recharge' && Auth::isVendorLoggedIn()) {
    $number = trim($_POST['number'] ?? '');
    $amount = (float)($_POST['amount'] ?? 0);
    $productCode = trim($_POST['product_code'] ?? '');
    
    // Check if system is suspended by Owner
    require_once dirname(__DIR__) . '/includes/billing.php';
    Billing::syncBilling($db);
    
    if (empty($number) || $amount <= 0 || empty($productCode)) {
        $errorMsg = 'All fields are required. Amount must be greater than 0.';
    } elseif (Billing::isApiBlocked($db)) {
        $errorMsg = 'Service suspended. Please contact your API Provider.';
    } else {
        require_once dirname(__DIR__) . '/includes/recharge_gateway.php';
        
        // 1. Fetch vendor fresh details
        $vendorStmt = $db->prepare("SELECT * FROM vendors WHERE id = ?");
        $vendorStmt->execute([$vendorId]);
        $vendorFresh = $vendorStmt->fetch();
        
        if (!$vendorFresh) {
            $errorMsg = 'Invalid session vendor profile.';
        } else {
            // 2. Product Verification
            $prodStmt = $db->prepare("SELECT * FROM products WHERE code = ? AND status = 'active'");
            $prodStmt->execute([$productCode]);
            $product = $prodStmt->fetch();
            
            if (!$product) {
                $errorMsg = "Invalid or disabled product operator code: '{$productCode}'.";
            } else {
                // 3. Calculate Math
                $sellingCommPct = (float)$product['selling_commission']; // Default Fallback
                $packageStatus = 'active';
                if (!empty($vendorFresh['package_id'])) {
                    $pkgStmt = $db->prepare("SELECT selling_commission, status FROM package_commissions WHERE package_id = ? AND product_id = ?");
                    $pkgStmt->execute([$vendorFresh['package_id'], $product['id']]);
                    $pkgComm = $pkgStmt->fetch();
                    if ($pkgComm !== false) {
                        $sellingCommPct = (float)$pkgComm['selling_commission'];
                        $packageStatus = $pkgComm['status'] ?? 'active';
                    }
                }
                
                if ($packageStatus === 'inactive') {
                    $errorMsg = "This product operator code is disabled under your commission package template.";
                } else {
                    $gettingCommPct = (float)$product['getting_commission'];
                
                $commissionPaidToVendor = $amount * ($sellingCommPct / 100.0);
                $deductedAmount = $amount - $commissionPaidToVendor;
                
                $adminCommissionEarned = $amount * (($gettingCommPct - $sellingCommPct) / 100.0);
                
                // Generate atomic Transaction ID
                $systemTxid = 'TXN_' . strtoupper(bin2hex(random_bytes(8)));
                $clientTxid = 'UI_' . strtoupper(bin2hex(random_bytes(4)));
                
                $db->beginTransaction();
                try {
                    // Row Lock the Vendor Wallet Balance to verify and deduct
                    $lockQuery = "SELECT wallet_balance FROM vendors WHERE id = ?";
                    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
                        $lockQuery .= " FOR UPDATE";
                    }
                    $lockStmt = $db->prepare($lockQuery);
                    $lockStmt->execute([$vendorFresh['id']]);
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
                            client_txid, system_txid, status
                        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending')
                    ");
                    $insertTx->execute([
                        $vendorFresh['id'],
                        $product['id'],
                        $number,
                        $amount,
                        $deductedAmount,
                        $sellingCommPct,
                        $commissionPaidToVendor,
                        $gettingCommPct,
                        $adminCommissionEarned,
                        $clientTxid,
                        $systemTxid
                    ]);
                    
                    $transactionId = $db->lastInsertId();
                    
                    // Deduct from wallet
                    $newBalance = $currentBalance - $deductedAmount;
                    $updateWallet = $db->prepare("UPDATE vendors SET wallet_balance = ? WHERE id = ?");
                    $updateWallet->execute([$newBalance, $vendorFresh['id']]);
                    
                    // Write Debit entry to the wallet log ledger
                    $logLedger = $db->prepare("
                        INSERT INTO wallet_logs (vendor_id, amount, balance_before, balance_after, type, description, transaction_id)
                        VALUES (?, ?, ?, ?, 'Debit', ?, ?)
                    ");
                    $logLedger->execute([
                        $vendorFresh['id'],
                        -$deductedAmount,
                        $currentBalance,
                        $newBalance,
                        "Debit for recharge {$systemTxid} ({$product['name']})",
                        $transactionId
                    ]);
                    
                    $db->commit();
                    
                    // 4. Forward Recharge Request to the Upstream Gateway (MRobotics)
                    $upstreamResponse = RechargeGateway::sendRequest($number, $amount, $product['code'], $systemTxid, $vendorFresh['id']);
                    
                    $finalStatus = $upstreamResponse['status']; // 'Success', 'Pending', 'Failed'
                    $upstreamTxid = $upstreamResponse['upstream_txid'];
                    $rawResponse = $upstreamResponse['raw_response'];
                    $gatewayMessage = $upstreamResponse['message'];
                    
                    if ($finalStatus === 'Success') {
                        // Complete the transaction
                        $updateTx = $db->prepare("UPDATE transactions SET status = 'Success', upstream_txid = ?, response_json = ? WHERE id = ?");
                        $updateTx->execute([$upstreamTxid, $rawResponse, $transactionId]);
                        
                        $successMsg = "Recharge successful! Ref ID: " . $systemTxid;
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
                            $lockStmt->execute([$vendorFresh['id']]);
                            $vendorWallet = $lockStmt->fetch();
                            $balanceBeforeRefund = (float)$vendorWallet['wallet_balance'];
                            $balanceAfterRefund = $balanceBeforeRefund + $deductedAmount;
                            
                            // Update transaction status to Failed (or Refunded)
                            $updateTx = $db->prepare("UPDATE transactions SET status = 'Refunded', response_json = ? WHERE id = ?");
                            $updateTx->execute([$rawResponse, $transactionId]);
                            
                            // Refund vendor wallet
                            $refundWallet = $db->prepare("UPDATE vendors SET wallet_balance = ? WHERE id = ?");
                            $refundWallet->execute([$balanceAfterRefund, $vendorFresh['id']]);
                            
                            // Write Refund entry to ledger
                            $logLedger = $db->prepare("
                                INSERT INTO wallet_logs (vendor_id, amount, balance_before, balance_after, type, description, transaction_id)
                                VALUES (?, ?, ?, ?, 'Refund', ?, ?)
                            ");
                            $logLedger->execute([
                                $vendorFresh['id'],
                                $deductedAmount,
                                $balanceBeforeRefund,
                                $balanceAfterRefund,
                                "Refund for failed recharge {$systemTxid} ({$product['name']})",
                                $transactionId
                            ]);
                            
                            $db->commit();
                        } catch (Exception $ex) {
                            $db->rollBack();
                            error_log("CRITICAL REFUND FAILURE: Vendor: {$vendorFresh['id']}, TxID: {$systemTxid}, Error: " . $ex->getMessage());
                        }
                        
                        $errorMsg = "Recharge failed: " . htmlspecialchars($gatewayMessage) . ". Funds have been refunded to your wallet.";
                    } else {
                        // Transaction is Pending in queue
                        $updateTx = $db->prepare("UPDATE transactions SET status = 'Pending', upstream_txid = ?, response_json = ? WHERE id = ?");
                        $updateTx->execute([$upstreamTxid, $rawResponse, $transactionId]);
                        
                        $successMsg = "Recharge is pending in queue. Ref ID: " . $systemTxid;
                    }
                    
                } catch (Exception $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    $errorMsg = "Recharge transaction error: " . $e->getMessage();
                }
            }
            }
        }
    }
}

if ($action === 'manual_update_tx_status' && Auth::isVendorLoggedIn()) {
    header('Content-Type: application/json; charset=utf-8');
    $txId = (int)($_POST['tx_id'] ?? 0);
    $newStatus = trim($_POST['new_status'] ?? '');
    
    if ($txId <= 0 || !in_array($newStatus, ['Success', 'Failed'])) {
        echo json_encode(['success' => false, 'message' => 'Invalid parameters.']);
        exit;
    }
    
    // 1. Fetch the transaction and verify ownership
    $txStmt = $db->prepare("
        SELECT t.*, p.name as product_name 
        FROM transactions t
        JOIN products p ON t.product_id = p.id
        WHERE t.id = ? AND t.vendor_id = ?
    ");
    $txStmt->execute([$txId, $vendorId]);
    $txn = $txStmt->fetch();
    
    if (!$txn) {
        echo json_encode(['success' => false, 'message' => 'Transaction not found.']);
        exit;
    }
    
    if ($txn['status'] !== 'Pending') {
        echo json_encode(['success' => false, 'message' => 'Only Pending transactions can be manually updated.']);
        exit;
    }
    
    $deductedAmount = (float)$txn['deducted_amount'];
    
    if ($newStatus === 'Success') {
        $db->beginTransaction();
        try {
            $updateTx = $db->prepare("UPDATE transactions SET status = 'Success' WHERE id = ?");
            $updateTx->execute([$txId]);
            
            // Try to update description in wallet logs if it exists
            $updateLog = $db->prepare("
                UPDATE wallet_logs 
                SET description = CONCAT(description, ' - Manual Action - Marked Success by vendor') 
                WHERE transaction_id = ? AND type = 'Debit'
            ");
            $updateLog->execute([$txId]);
            
            $db->commit();
            echo json_encode(['success' => true, 'message' => 'Transaction successfully marked as Success.']);
            exit;
        } catch (Exception $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
            exit;
        }
        
    } elseif ($newStatus === 'Failed') {
        $db->beginTransaction();
        try {
            $lockQuery = "SELECT wallet_balance FROM vendors WHERE id = ?";
            if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
                $lockQuery .= " FOR UPDATE";
            }
            $lockStmt = $db->prepare($lockQuery);
            $lockStmt->execute([$vendorId]);
            $vendorWallet = $lockStmt->fetch();
            
            $balanceBeforeRefund = (float)$vendorWallet['wallet_balance'];
            $balanceAfterRefund = $balanceBeforeRefund + $deductedAmount;
            
            $updateTx = $db->prepare("UPDATE transactions SET status = 'Refunded' WHERE id = ?");
            $updateTx->execute([$txId]);
            
            $refundWallet = $db->prepare("UPDATE vendors SET wallet_balance = ? WHERE id = ?");
            $refundWallet->execute([$balanceAfterRefund, $vendorId]);
            
            $logLedger = $db->prepare("
                INSERT INTO wallet_logs (vendor_id, amount, balance_before, balance_after, type, description, transaction_id)
                VALUES (?, ?, ?, ?, 'Refund', ?, ?)
            ");
            $logLedger->execute([
                $vendorId,
                $deductedAmount,
                $balanceBeforeRefund,
                $balanceAfterRefund,
                "Manual Action - Marked Failed & Refunded by vendor (recharge {$txn['system_txid']} {$txn['product_name']})",
                $txId
            ]);
            
            $db->commit();
            echo json_encode(['success' => true, 'message' => 'Transaction marked as Failed and auto-refunded successfully.']);
            exit;
        } catch (Exception $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            echo json_encode(['success' => false, 'message' => 'Database error during refund: ' . $e->getMessage()]);
            exit;
        }
    }
}

// Fetch active vendor profile fresh details
$vendor = [];
$isSandbox = false;
if ($vendorId > 0) {
    $vendorStmt = $db->prepare("SELECT * FROM vendors WHERE id = ?");
    $vendorStmt->execute([$vendorId]);
    $vendor = $vendorStmt->fetch();
    
    // Fetch active products globally for selection in manual recharge
    $prodStmt = $db->prepare("SELECT * FROM products WHERE status = 'active' ORDER BY name ASC");
    $prodStmt->execute();
    $activeProducts = $prodStmt->fetchAll();
    
    // Resolve custom package commissions for each active product
    if (!empty($vendor['package_id'])) {
        $filteredActiveProducts = [];
        foreach ($activeProducts as $p) {
            $pkgStmt = $db->prepare("SELECT selling_commission, status FROM package_commissions WHERE package_id = ? AND product_id = ?");
            $pkgStmt->execute([$vendor['package_id'], $p['id']]);
            $pkgComm = $pkgStmt->fetch();
            
            $status = $pkgComm ? ($pkgComm['status'] ?? 'active') : 'active';
            if ($status === 'active') {
                if ($pkgComm !== false) {
                    $p['selling_commission'] = $pkgComm['selling_commission'];
                }
                $filteredActiveProducts[] = $p;
            }
        }
        $activeProducts = $filteredActiveProducts;
    }
    
    // Check if sandbox mode is active
    $gatewaySettings = RechargeGateway::getSettings($vendorFresh['id'] ?? $vendorId);
    $isSandbox = ($gatewaySettings['api_token'] === 'GLOBAL_MOCK_TOKEN_12345' || stripos($gatewaySettings['api_token'], 'MOCK') !== false);
}

// --- VIEW PRE-PROCESSING ---
if ($view === 'dashboard') {
    // 1. Calculate Stats
    $balance = (float)($vendor['wallet_balance'] ?? 0.0);
    
    // Total Successful Recharges
    $totalSuccStmt = $db->prepare("SELECT COUNT(*) FROM transactions WHERE vendor_id = ? AND status = 'Success'");
    $totalSuccStmt->execute([$vendorId]);
    $totalSuccessCount = (int)$totalSuccStmt->fetchColumn();
    
    // Total Spent (Deducted Amount for successful ones)
    $totalSpentStmt = $db->prepare("SELECT SUM(deducted_amount) FROM transactions WHERE vendor_id = ? AND status = 'Success'");
    $totalSpentStmt->execute([$vendorId]);
    $totalSpentVal = (float)$totalSpentStmt->fetchColumn();
    
    // Success Rate Calculation
    $totalAttemptsStmt = $db->prepare("SELECT COUNT(*) FROM transactions WHERE vendor_id = ?");
    $totalAttemptsStmt->execute([$vendorId]);
    $totalAttempts = (int)$totalAttemptsStmt->fetchColumn();
    $successRate = ($totalAttempts > 0) ? round(($totalSuccessCount / $totalAttempts) * 100, 1) : 100.0;
    
    // 2. Fetch recent transactions (extended for interactive dashboard filtering)
    $txnStmt = $db->prepare("
        SELECT t.*, p.name as product_name 
        FROM transactions t
        JOIN products p ON t.product_id = p.id
        WHERE t.vendor_id = ?
        ORDER BY t.id DESC LIMIT 500
    ");
    $txnStmt->execute([$vendorId]);
    $recentTransactions = $txnStmt->fetchAll();
}

if ($view === 'api') {
    // Fetch products lists and rates
    $prodRatesStmt = $db->prepare("
        SELECT p.*, c.name as cat_name 
        FROM products p
        JOIN categories c ON p.category_id = c.id
        WHERE p.status = 'active'
        ORDER BY c.name ASC, p.name ASC
    ");
    $prodRatesStmt->execute();
    $productRates = $prodRatesStmt->fetchAll();
    
    // Resolve custom package commissions for each product in productRates list
    if (!empty($vendor['package_id'])) {
        $filteredProductRates = [];
        foreach ($productRates as $pr) {
            $pkgStmt = $db->prepare("SELECT selling_commission, status FROM package_commissions WHERE package_id = ? AND product_id = ?");
            $pkgStmt->execute([$vendor['package_id'], $pr['id']]);
            $pkgComm = $pkgStmt->fetch();
            
            $status = $pkgComm ? ($pkgComm['status'] ?? 'active') : 'active';
            if ($status === 'active') {
                if ($pkgComm !== false) {
                    $pr['selling_commission'] = $pkgComm['selling_commission'];
                }
                $filteredProductRates[] = $pr;
            }
        }
        $productRates = $filteredProductRates;
    }
    
    // Build local base API URL
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? "https://" : "http://";
    $host = $_SERVER['HTTP_HOST'];
    $scriptDir = dirname(dirname($_SERVER['SCRIPT_NAME']));
    $apiRechargeUrl = $protocol . $host . ($scriptDir === '/' ? '' : $scriptDir) . '/api/recharge.php';
}

if ($view === 'logs') {
    // Wallet log entries with transaction and product details
    $logStmt = $db->prepare("
        SELECT wl.*, t.requested_amount, t.recharge_number, t.commission_paid_to_vendor, t.status as tx_status, p.name as product_name
        FROM wallet_logs wl
        LEFT JOIN transactions t ON wl.transaction_id = t.id
        LEFT JOIN products p ON t.product_id = p.id
        WHERE wl.vendor_id = ? 
        ORDER BY wl.id DESC LIMIT 500
    ");
    $logStmt->execute([$vendorId]);
    $walletLogs = $logStmt->fetchAll();
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <script>
        (function() {
            const theme = localStorage.getItem('theme') || 'dark';
            if (theme === 'light') {
                document.documentElement.classList.add('light-theme');
            }
        })();
    </script>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($view === 'login' ? $brandingName : ($vendor['company_name'] ?? 'Vendor Dashboard')); ?></title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
</head>
<body>

<?php if ($view === 'login'): ?>
    <!-- LOGIN VIEW -->
    <div class="login-wrap">
        <div class="login-card">
            <div class="login-logo" style="<?php echo !empty($brandingLogo) ? 'background: none; box-shadow: none; width: auto; height: auto;' : ''; ?>">
                <?php if (!empty($brandingLogo)): ?>
                    <img src="../<?php echo htmlspecialchars($brandingLogo); ?>" style="max-height: 100px; max-width: 100%; border-radius: 8px;" alt="Logo">
                <?php else: ?>
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 11c0 3.517-1.009 6.799-2.753 9.571m-3.44-2.04l.054-.09A13.916 13.916 0 009 11V7a4 4 0 00-8 0v4c0 2.22-.764 4.293-2.04 6.079M10.486 6.285A9.005 9.005 0 0119 12c0 1.258-.258 2.455-.722 3.543m-1.282-1.906c.075-.544.114-1.099.114-1.637v-4a8.002 8.002 0 00-4.077-6.977" />
                    </svg>
                <?php endif; ?>
            </div>
            <h2 class="login-title"><?php echo htmlspecialchars($brandingName); ?> Vendor Portal</h2>
            <p class="login-subtitle">Sign in to manage your recharge API & wallet</p>
            
            <?php if (!empty($errorMsg)): ?>
                <div class="alert alert-danger"><?php echo htmlspecialchars($errorMsg); ?></div>
            <?php endif; ?>
            
            <form action="index.php?view=login" method="POST">
                <input type="hidden" name="action" value="login">
                <div class="form-group">
                    <label class="form-label">Username</label>
                    <input type="text" name="username" class="form-control" placeholder="e.g. jio_distributor" required autocomplete="username">
                </div>
                <div class="form-group">
                    <label class="form-label">Password</label>
                    <input type="password" name="password" class="form-control" placeholder="••••••••" required autocomplete="current-password">
                </div>
                <button type="submit" class="btn btn-primary" style="width: 100%; margin-top: 1rem;">Authenticate</button>
            </form>
        </div>
    </div>
<?php else: ?>
    <!-- LOGGED IN BASE STRUCTURE -->
    <div class="app-container">
        
        <!-- SIDEBAR -->
        <aside class="sidebar">
            <div class="brand-section">
                <div class="brand-logo" style="<?php echo !empty($vendor['logo']) ? 'background: none;' : ''; ?>">
                    <?php if (!empty($vendor['logo'])): ?>
                        <img src="../<?php echo htmlspecialchars($vendor['logo']); ?>" style="max-height: 38px; max-width: 100%; border-radius: 6px;" alt="Logo">
                    <?php else: ?>
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z" />
                        </svg>
                    <?php endif; ?>
                </div>
                <div class="brand-name"><?php echo htmlspecialchars($vendor['company_name'] ?? $brandingName); ?></div>
            </div>
            
            <nav class="nav-menu">
                <a href="index.php?view=dashboard" class="nav-item <?php echo $view === 'dashboard' ? 'active' : ''; ?>">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6a2 2 0 012-2h2a2 2 0 012 2v4a2 2 0 01-2 2H6a2 2 0 01-2-2V6zM14 6a2 2 0 012-2h2a2 2 0 012 2v4a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v4a2 2 0 01-2 2H6a2 2 0 01-2-2v-4zM14 16a2 2 0 012-2h2a2 2 0 012 2v4a2 2 0 01-2 2h-2a2 2 0 01-2-2v-4z" />
                    </svg>
                    Dashboard
                </a>
                <a href="#" class="nav-item" onclick="openRechargeModal(); return false;" style="background: rgba(6, 182, 212, 0.08); color: var(--accent-cyan); border: 1px dashed rgba(6, 182, 212, 0.3);">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 18h.01M8 21h8a2 2 0 002-2V5a2 2 0 00-2-2H8a2 2 0 00-2 2v14a2 2 0 002 2z" />
                    </svg>
                    Quick Recharge
                </a>
                <a href="index.php?view=api" class="nav-item <?php echo $view === 'api' ? 'active' : ''; ?>">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4" />
                    </svg>
                    API Documentation
                </a>
                <a href="index.php?view=logs" class="nav-item <?php echo $view === 'logs' ? 'active' : ''; ?>">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                    </svg>
                    Wallet Ledger
                </a>
                <a href="#" class="nav-item" onclick="openPasswordModal(); return false;">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m-2-2a2 2 0 00-2 2m2-2V9m0 8a2 2 0 012-2m-2 2a2 2 0 00-2-2m2 2v-2m-6-10V7a4 4 0 00-8 0v4h8z" />
                    </svg>
                    Profile Security
                </a>
                <a href="index.php?action=logout" class="nav-item" style="margin-top: auto; color: var(--color-failed);">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
                    </svg>
                    Disconnect
                </a>
            </nav>
            
            <div class="sidebar-footer">
                <button type="button" class="btn btn-icon" id="theme-toggle-btn" onclick="toggleTheme()" style="border-radius: 50%; width: 34px; height: 34px; border: 1px solid var(--border-color); background: rgba(255, 255, 255, 0.02); color: var(--text-primary); cursor: pointer; display: flex; align-items: center; justify-content: center; margin-right: 0.75rem;" title="Switch Theme">
                    ☀️
                </button>
                <div class="user-profile-badge">
                    <div class="profile-avatar">
                        <?php echo strtoupper(substr($vendor['username'] ?? 'V', 0, 1)); ?>
                    </div>
                    <div class="profile-info">
                        <span class="profile-name"><?php echo htmlspecialchars($vendor['company_name'] ?? 'Vendor'); ?></span>
                        <span class="profile-role">Retail Partner</span>
                    </div>
                </div>
            </div>
        </aside>
        
        <!-- MAIN CONTENT -->
        <main class="main-content">
            
            <!-- HEADER -->
            <header class="top-header">
                <div>
                    <h1 class="page-title">
                        <?php 
                            if ($view === 'dashboard') echo 'Overview Console';
                            if ($view === 'api') echo 'Developer Hub';
                            if ($view === 'logs') echo 'Balance Ledger Logs';
                        ?>
                    </h1>
                </div>
                <div class="header-actions">
                    <?php if ($isSandbox): ?>
                        <div class="wallet-badge-card" style="background: rgba(245, 158, 11, 0.08); border: 1px dashed rgba(245, 158, 11, 0.3); margin-right: 0.75rem; box-shadow: 0 0 12px rgba(245, 158, 11, 0.03);">
                            <span class="wallet-badge-label" style="color: #f59e0b; font-weight: 600;">Environment</span>
                            <span class="wallet-badge-value" style="color: #f59e0b;">SANDBOX MOCK</span>
                        </div>
                    <?php endif; ?>
                    <div class="wallet-badge-card">
                        <span class="wallet-badge-label">Wallet Balance</span>
                        <span class="wallet-badge-value">₹<?php echo number_format((float)($vendor['wallet_balance'] ?? 0.0), 2); ?></span>
                    </div>
                </div>
            </header>
            
            <?php if (!empty($errorMsg)): ?>
                <script>
                window.addEventListener('DOMContentLoaded', () => {
                    Swal.fire({
                        icon: 'error',
                        title: 'Notice',
                        text: <?php echo json_encode($errorMsg); ?>,
                        background: '#0a0c16',
                        color: '#f8fafc',
                        confirmButtonColor: '#f43f5e'
                    });
                });
                </script>
            <?php endif; ?>
            <?php if (!empty($successMsg)): ?>
                <script>
                window.addEventListener('DOMContentLoaded', () => {
                    Swal.fire({
                        icon: 'success',
                        title: 'Success!',
                        text: <?php echo json_encode($successMsg); ?>,
                        background: '#0a0c16',
                        color: '#f8fafc',
                        confirmButtonColor: '#06b6d4'
                    });
                });
                </script>
            <?php endif; ?>
            
            <!-- VIEW SPECIFIC CONTENT -->
            <?php if ($view === 'dashboard'): ?>
                <!-- STATS CARD ROW -->
                <div class="stats-grid">
                    <div class="stat-card">
                        <div class="stat-icon">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z" />
                            </svg>
                        </div>
                        <div class="stat-label">Active Capital</div>
                        <div class="stat-val">₹<?php echo number_format($balance, 2); ?></div>
                        <div class="stat-trend trend-up">Double-locked secure</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                            </svg>
                        </div>
                        <div class="stat-label">Total Volume Spent</div>
                        <div class="stat-val" id="dashboard-total-spent">₹<?php echo number_format($totalSpentVal, 2); ?></div>
                        <div class="stat-trend trend-up" id="spent-trend-label">Lifetime successful recharges</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4" />
                            </svg>
                        </div>
                        <div class="stat-label">Successful Count</div>
                        <div class="stat-val" id="dashboard-success-count"><?php echo $totalSuccessCount; ?></div>
                        <div class="stat-trend trend-up" id="count-trend-label">Recharges completed</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6" />
                            </svg>
                        </div>
                        <div class="stat-label">Gateway Success Rate</div>
                        <div class="stat-val" id="dashboard-success-rate"><?php echo $successRate; ?>%</div>
                        <div class="stat-trend trend-up" id="rate-trend-label">Real-time health</div>
                    </div>
                </div>
                
                <!-- WORKING AREAS -->
                <div class="dashboard-layout" style="grid-template-columns: 1fr;">
                    
                    <!-- RECENT TRANSACTIONS TABLE -->
                    <div class="glass-panel" style="margin-bottom: 0;">
                        <div class="panel-header" style="margin-bottom: 1.25rem;">
                            <h3 class="panel-title">
                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width: 20px;">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2" />
                                </svg>
                                Recent Operations Log
                            </h3>
                            
                            <!-- Default Today's Data Filter Checkbox Toggle -->
                            <label style="display: flex; align-items: center; gap: 0.5rem; font-size: 0.8rem; font-weight: 600; cursor: pointer; background: rgba(6, 182, 212, 0.05); border: 1px solid var(--border-color); padding: 0.4rem 0.8rem; border-radius: 8px; margin: 0; transition: var(--transition-smooth);" id="today-filter-label">
                                <input type="checkbox" id="today-only-checkbox" checked onchange="triggerDashboardFilter()" style="cursor: pointer; accent-color: var(--accent-cyan); width: 14px; height: 14px; margin: 0;">
                                <span style="color: var(--text-primary);">Today's Data Only</span>
                            </label>
                        </div>

                        <!-- Dashboard Interactive Date Range Filter Bar -->
                        <div style="background: rgba(255, 255, 255, 0.02); border: 1px solid var(--border-color); padding: 1rem; border-radius: 12px; margin-bottom: 1.5rem; display: flex; gap: 1rem; flex-wrap: wrap; align-items: flex-end;">
                            <div class="form-group" style="margin-bottom: 0; flex: 1; min-width: 140px;">
                                <label class="form-label" style="font-size: 0.75rem; margin-bottom: 0.35rem;">Start Date</label>
                                <input type="date" id="dashboard-start-date" class="form-control" style="padding: 0.45rem 0.75rem; font-size: 0.8rem;" onchange="triggerDashboardDateFilter()">
                            </div>
                            <div class="form-group" style="margin-bottom: 0; flex: 1; min-width: 140px;">
                                <label class="form-label" style="font-size: 0.75rem; margin-bottom: 0.35rem;">End Date</label>
                                <input type="date" id="dashboard-end-date" class="form-control" style="padding: 0.45rem 0.75rem; font-size: 0.8rem;" onchange="triggerDashboardDateFilter()">
                            </div>
                            <button type="button" class="btn btn-cyan" onclick="resetDashboardFilters()" style="padding: 0.5rem 1rem; font-size: 0.8rem; height: 38px; display: flex; align-items: center; justify-content: center; gap: 0.35rem;">
                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width: 14px; height: 14px;">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 1121.21 8H18.25" />
                                </svg>
                                Reset
                            </button>
                        </div>

                        <div class="table-responsive">
                            <table class="custom-table" id="dashboard-tx-table">
                                <thead>
                                    <tr>
                                        <th>Date</th>
                                        <th>Ref ID</th>
                                        <th>Product</th>
                                        <th>Number</th>
                                        <th style="text-align: right;">Amount</th>
                                        <th style="text-align: right;">Deducted</th>
                                        <th style="text-align: right;">Commission</th>
                                        <th>Status</th>
                                        <th style="text-align: center;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($recentTransactions as $txn): ?>
                                        <tr>
                                            <td style="font-size: 0.8rem; white-space: nowrap;" data-date="<?php echo date('Y-m-d', strtotime($txn['created_at'])); ?>"><?php echo date('d M H:i', strtotime($txn['created_at'])); ?></td>
                                            <td style="font-family: monospace; font-size: 0.75rem; color: var(--accent-cyan);"><?php echo $txn['system_txid']; ?></td>
                                            <td><?php echo htmlspecialchars($txn['product_name']); ?></td>
                                            <td style="font-weight: 600;"><?php echo htmlspecialchars($txn['recharge_number']); ?></td>
                                            <td style="text-align: right; font-weight: 600;">₹<?php echo number_format($txn['requested_amount'], 2); ?></td>
                                            <td style="text-align: right; font-weight: 600;">₹<?php echo number_format($txn['deducted_amount'], 2); ?></td>
                                            <td class="txt-success" style="font-size: 0.8rem; text-align: right;">-₹<?php echo number_format($txn['commission_paid_to_vendor'], 2); ?> (<?php echo $txn['selling_commission_percentage']; ?>%)</td>
                                            <td>
                                                <?php if ($txn['status'] === 'Success'): ?>
                                                    <span class="badge badge-success">Success</span>
                                                <?php elseif ($txn['status'] === 'Refunded'): ?>
                                                    <span class="badge badge-failed">Refunded</span>
                                                <?php elseif ($txn['status'] === 'Failed'): ?>
                                                    <span class="badge badge-failed">Failed</span>
                                                <?php else: ?>
                                                    <span class="badge badge-pending">Pending</span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="text-align: center; white-space: nowrap;">
                                                <?php if ($txn['status'] === 'Pending'): ?>
                                                    <div style="display: flex; gap: 0.5rem; justify-content: center; align-items: center;">
                                                        <button type="button" class="btn btn-success-sm" onclick="manualUpdateStatus(<?php echo $txn['id']; ?>, 'Success', '<?php echo $txn['system_txid']; ?>')" style="padding: 0.3rem 0.6rem; font-size: 0.75rem; border-radius: 6px; font-weight: 600; cursor: pointer; background: rgba(16, 185, 129, 0.15); color: #10b981; border: 1px solid rgba(16, 185, 129, 0.3); transition: all 0.2s;" onmouseover="this.style.background='rgba(16, 185, 129, 0.25)';" onmouseout="this.style.background='rgba(16, 185, 129, 0.15)';">
                                                            ✓ Success
                                                        </button>
                                                        <button type="button" class="btn btn-failed-sm" onclick="manualUpdateStatus(<?php echo $txn['id']; ?>, 'Failed', '<?php echo $txn['system_txid']; ?>')" style="padding: 0.3rem 0.6rem; font-size: 0.75rem; border-radius: 6px; font-weight: 600; cursor: pointer; background: rgba(244, 63, 94, 0.15); color: var(--color-failed); border: 1px solid rgba(244, 63, 94, 0.3); transition: all 0.2s;" onmouseover="this.style.background='rgba(244, 63, 94, 0.25)';" onmouseout="this.style.background='rgba(244, 63, 94, 0.15)';">
                                                            ✗ Fail
                                                        </button>
                                                    </div>
                                                <?php else: ?>
                                                    <span style="color: var(--text-muted); font-size: 0.85rem;">-</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                
            <?php elseif ($view === 'api'): ?>
                <!-- DEVELOPER DOCUMENTATION -->
                <div class="dashboard-layout" style="grid-template-columns: 3fr 2fr;">
                    
                    <div class="flex-column">
                        <!-- CREDENTIALS BOX -->
                        <div class="glass-panel" style="margin-bottom: 0;">
                            <div class="panel-header">
                                <h3 class="panel-title">Your Developer Credentials</h3>
                            </div>
                            
                            <div class="form-group">
                                <label class="form-label">Recharge API URL</label>
                                <div class="doc-url"><?php echo htmlspecialchars($apiRechargeUrl); ?></div>
                            </div>
                            
                            <div class="form-group">
                                <label class="form-label">Secret API Access Token</label>
                                <div class="token-copy-group">
                                    <input type="password" id="api-token-field" class="form-control" value="<?php echo htmlspecialchars($vendor['api_token']); ?>" readonly style="font-family: monospace;">
                                    <button class="btn btn-icon" onclick="toggleTokenReveal()" title="Toggle View">
                                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width: 18px;">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                                        </svg>
                                    </button>
                                    <button class="btn btn-primary" onclick="copyTokenToClipboard()">Copy Token</button>
                                </div>
                                <span style="font-size: 0.75rem; color: var(--text-muted); margin-top: 0.5rem; display: block;">WARNING: Keep this token completely private. Sharing it allows others to use your wallet funds.</span>
                            </div>
                        </div>
                        
                        <!-- CODE SNIPPET INTEGRATION -->
                        <div class="glass-panel" style="margin-bottom: 0;">
                            <div class="panel-header">
                                <h3 class="panel-title">Integration Code Snippets</h3>
                            </div>
                            <div class="tab-nav">
                                <button class="tab-btn active" onclick="switchSnippetTab('curl')">cURL (Terminal)</button>
                                <button class="tab-btn" onclick="switchSnippetTab('php')">PHP</button>
                                <button class="tab-btn" onclick="switchSnippetTab('node')">NodeJS Fetch</button>
                            </div>
                            
                            <div id="snippet-curl" class="snippet-content">
                                <code>curl -X POST "<?php echo htmlspecialchars($apiRechargeUrl); ?>" \
  -H "Content-Type: application/json" \
  -H "X-API-Token: <?php echo htmlspecialchars(substr($vendor['api_token'], 0, 10)); ?>..." \
  -d '{
    "number": "9876543210",
    "amount": 150.00,
    "product_code": "JIO_PRE",
    "client_txid": "YOUR_UNIQUE_TX_ID_101"
  }'</code>
                            </div>
                            
                            <div id="snippet-php" class="snippet-content" style="display: none;">
                                <code>&lt;?php
$url = "<?php echo htmlspecialchars($apiRechargeUrl); ?>";
$token = "<?php echo htmlspecialchars($vendor['api_token']); ?>";

$payload = json_encode([
    "number" => "9876543210",
    "amount" => 150.00,
    "product_code" => "JIO_PRE",
    "client_txid" => "YOUR_UNIQUE_TX_ID_101"
]);

$ch = curl_init($url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    "Content-Type: application/json",
    "X-API-Token: " . $token
]);

$response = curl_exec($ch);
curl_close($ch);

$result = json_decode($response, true);
print_r($result);
?&gt;</code>
                            </div>
                            
                            <div id="snippet-node" class="snippet-content" style="display: none;">
                                <code>const apiToken = '<?php echo htmlspecialchars($vendor['api_token']); ?>';
const apiUrl = '<?php echo htmlspecialchars($apiRechargeUrl); ?>';

fetch(apiUrl, {
  method: 'POST',
  headers: {
    'Content-Type': 'application/json',
    'X-API-Token': apiToken
  },
  body: JSON.stringify({
    number: '9876543210',
    amount: 150.00,
    product_code: 'JIO_PRE',
    client_txid: 'YOUR_UNIQUE_TX_ID_101'
  })
})
.then(res => res.json())
.then(data => console.log(data))
.catch(err => console.error(err));</code>
                            </div>
                        </div>
                    </div>
                    
                    <!-- PRODUCTS & RATE LIST -->
                    <div class="glass-panel" style="margin-bottom: 0;">
                        <div class="panel-header">
                            <h3 class="panel-title">Available Products & Your Commissions</h3>
                        </div>
                        <div class="table-responsive">
                            <table class="custom-table" style="font-size: 0.8rem;">
                                <thead>
                                    <tr>
                                        <th>Product</th>
                                        <th>API Code</th>
                                        <th>Category</th>
                                        <th style="text-align: right;">Commission %</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($productRates as $pr): ?>
                                        <tr>
                                            <td style="font-weight: 600;"><?php echo htmlspecialchars($pr['name']); ?></td>
                                            <td style="font-family: monospace; color: var(--accent-cyan); font-weight: 700;"><?php echo $pr['code']; ?></td>
                                            <td><span class="badge badge-outline"><?php echo $pr['cat_name']; ?></span></td>
                                            <td class="txt-success" style="font-weight: 700; text-align: right;"><?php echo $pr['selling_commission']; ?>%</td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                
                <script>
                function toggleTokenReveal() {
                    const tokenField = document.getElementById('api-token-field');
                    if (tokenField.type === 'password') {
                        tokenField.type = 'text';
                    } else {
                        tokenField.type = 'password';
                    }
                }
                
                function copyTokenToClipboard() {
                    const tokenField = document.getElementById('api-token-field');
                    tokenField.select();
                    document.execCommand('copy');
                    Swal.fire({
                        icon: 'success',
                        title: 'Token Copied!',
                        text: 'Your Secret API Access Token has been copied to your clipboard.',
                        background: '#0a0c16',
                        color: '#f8fafc',
                        confirmButtonColor: '#8b5cf6'
                    });
                }
                
                function switchSnippetTab(tabId) {
                    document.querySelectorAll('.snippet-content').forEach(el => el.style.display = 'none');
                    document.querySelectorAll('.tab-btn').forEach(el => el.classList.remove('active'));
                    
                    document.getElementById('snippet-' + tabId).style.display = 'block';
                    event.target.classList.add('active');
                }
                </script>
                
            <?php elseif ($view === 'logs'): ?>
                <!-- WALLET LOGS LEDGER -->
                <div class="glass-panel">
                    <div class="panel-header" style="margin-bottom: 1.25rem;">
                        <h3 class="panel-title">Wallet Balance Transaction Ledger</h3>
                        
                        <!-- Default Today's Data Filter Checkbox Toggle -->
                        <label style="display: flex; align-items: center; gap: 0.5rem; font-size: 0.8rem; font-weight: 600; cursor: pointer; background: rgba(6, 182, 212, 0.05); border: 1px solid var(--border-color); padding: 0.4rem 0.8rem; border-radius: 8px; margin: 0; transition: var(--transition-smooth);" id="ledger-today-filter-label">
                            <input type="checkbox" id="ledger-today-only-checkbox" checked onchange="triggerLedgerTodayFilter()" style="cursor: pointer; accent-color: var(--accent-cyan); width: 14px; height: 14px; margin: 0;">
                            <span style="color: var(--text-primary);">Today's Data Only</span>
                        </label>
                    </div>
                    
                    <!-- Ledger Interactive Search & Filter Bar -->
                    <div style="background: rgba(255, 255, 255, 0.02); border: 1px solid var(--border-color); padding: 1rem; border-radius: 12px; margin-bottom: 1.5rem; display: flex; gap: 1rem; flex-wrap: wrap; align-items: flex-end;">
                        <div class="form-group" style="margin-bottom: 0; flex: 1; min-width: 140px;">
                            <label class="form-label" style="font-size: 0.75rem; margin-bottom: 0.35rem;">Start Date</label>
                            <input type="date" id="filter-start-date" class="form-control" style="padding: 0.45rem 0.75rem; font-size: 0.8rem;" onchange="triggerFilter()">
                        </div>
                        <div class="form-group" style="margin-bottom: 0; flex: 1; min-width: 140px;">
                            <label class="form-label" style="font-size: 0.75rem; margin-bottom: 0.35rem;">End Date</label>
                            <input type="date" id="filter-end-date" class="form-control" style="padding: 0.45rem 0.75rem; font-size: 0.8rem;" onchange="triggerFilter()">
                        </div>
                        <div class="form-group" style="margin-bottom: 0; flex: 1.5; min-width: 180px;">
                            <label class="form-label" style="font-size: 0.75rem; margin-bottom: 0.35rem;">Filter by Product</label>
                            <select id="filter-product" class="form-control" style="padding: 0.45rem 0.75rem; font-size: 0.8rem; height: auto;" onchange="triggerFilter()">
                                <option value="">All Products</option>
                                <?php 
                                $addedProds = [];
                                foreach ($walletLogs as $wl) {
                                    if (!empty($wl['product_name']) && !in_array($wl['product_name'], $addedProds)) {
                                        $addedProds[] = $wl['product_name'];
                                        echo '<option value="' . htmlspecialchars($wl['product_name']) . '">' . htmlspecialchars($wl['product_name']) . '</option>';
                                    }
                                }
                                ?>
                            </select>
                        </div>
                        <button type="button" class="btn btn-cyan" onclick="resetFilters()" style="padding: 0.5rem 1rem; font-size: 0.8rem; height: 38px; display: flex; align-items: center; justify-content: center; gap: 0.35rem;">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width: 14px; height: 14px;">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 1121.21 8H18.25" />
                            </svg>
                            Reset
                        </button>
                    </div>
                    
                    <div class="table-responsive">
                        <table class="custom-table" id="ledger-table">
                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Type</th>
                                    <th>Product</th>
                                    <th>Mobile / DTH</th>
                                    <th style="text-align: right;">Recharge Actual Value</th>
                                    <th style="text-align: right;">Wallet Impact</th>
                                    <th style="text-align: right;">Balance Before</th>
                                    <th style="text-align: right;">Balance After</th>
                                    <th>Description / Context</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($walletLogs)): ?>
                                    <tr>
                                        <td colspan="9" style="text-align: center; color: var(--text-muted); padding: 2rem;">No wallet transactions logs available yet.</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($walletLogs as $wl): ?>
                                        <tr>
                                            <td style="font-size: 0.8rem;"><?php echo date('d M Y H:i:s', strtotime($wl['created_at'])); ?></td>
                                            <td>
                                                <?php if ($wl['type'] === 'Credit'): ?>
                                                    <span class="badge badge-success">CREDIT ADD</span>
                                                <?php elseif ($wl['type'] === 'Refund'): ?>
                                                    <span class="badge badge-success" style="background: rgba(6, 182, 212, 0.15); color: var(--accent-cyan); border-color: rgba(6, 182, 212, 0.2);">REFUND CREDIT</span>
                                                <?php else: ?>
                                                    <span class="badge badge-failed">DEBIT DELETION</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php echo !empty($wl['product_name']) ? htmlspecialchars($wl['product_name']) : '<span style="color: var(--text-muted); font-size: 0.8rem;">-</span>'; ?>
                                            </td>
                                            <td style="font-family: monospace; font-weight: 600;">
                                                <?php echo !empty($wl['recharge_number']) ? htmlspecialchars($wl['recharge_number']) : '<span style="color: var(--text-muted); font-size: 0.8rem;">-</span>'; ?>
                                            </td>
                                            <td style="text-align: right;" data-commission="<?php echo (float)($wl['commission_paid_to_vendor'] ?? 0.0); ?>" data-status="<?php echo htmlspecialchars($wl['tx_status'] ?? ''); ?>">
                                                <?php if (!empty($wl['requested_amount'])): ?>
                                                    <span style="font-weight: 600; color: var(--text-primary);">₹<?php echo number_format($wl['requested_amount'], 2); ?></span>
                                                <?php else: ?>
                                                    <span style="color: var(--text-muted); font-size: 0.8rem;">-</span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="text-align: right; font-weight: 700; <?php echo $wl['amount'] >= 0 ? 'color: var(--color-success);' : 'color: var(--color-failed);'; ?>">
                                                <?php echo $wl['amount'] >= 0 ? '+' : ''; ?>₹<?php echo number_format($wl['amount'], 2); ?>
                                            </td>
                                            <td style="text-align: right;">₹<?php echo number_format($wl['balance_before'], 2); ?></td>
                                            <td style="text-align: right; font-weight: 600;">₹<?php echo number_format($wl['balance_after'], 2); ?></td>
                                             <td style="color: var(--text-secondary);">
                                                 <?php 
                                                 $desc = $wl['description'];
                                                 $limit = 26;
                                                 if (strlen($desc) > $limit): 
                                                     $firstPart = substr($desc, 0, $limit);
                                                 ?>
                                                     <span class="desc-clickable" onclick="showDescriptionPopover(<?php echo htmlspecialchars(json_encode($desc), ENT_QUOTES); ?>)" style="cursor:pointer; border-bottom:1px dotted var(--accent-cyan); color:var(--text-primary); transition:var(--transition-smooth);" onmouseover="this.style.color='var(--accent-cyan)'" onmouseout="this.style.color='var(--text-primary)'" title="Click to view details">
                                                         <?php echo htmlspecialchars($firstPart); ?>...
                                                     </span>
                                                 <?php else: ?>
                                                     <?php echo htmlspecialchars($desc); ?>
                                                 <?php endif; ?>
                                             </td>
                                         </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                     
                     <!-- Ledger Summary Totals Bar -->
                     <div style="background: rgba(6, 182, 212, 0.04); border: 1px dashed var(--border-color-glow); padding: 1.25rem; border-radius: 14px; margin-top: 1.5rem; display: flex; justify-content: flex-end; gap: 2rem; align-items: center; flex-wrap: wrap;" id="ledger-summary-bar">
                         <div style="display: flex; flex-direction: column; align-items: flex-end;">
                             <span style="font-size: 0.75rem; color: var(--text-secondary); text-transform: uppercase; font-weight: 600; letter-spacing: 0.5px;">Total Recharge Volume</span>
                             <span style="font-family: var(--font-heading); font-size: 1.4rem; font-weight: 800; color: var(--text-primary);" id="total-recharge-val">₹0.00</span>
                         </div>
                         <div style="width: 1px; height: 35px; background: var(--border-color); align-self: center;"></div>
                         <div style="display: flex; flex-direction: column; align-items: flex-end;">
                             <span style="font-size: 0.75rem; color: var(--color-success); text-transform: uppercase; font-weight: 600; letter-spacing: 0.5px;">Total Commission Earned</span>
                             <span style="font-family: var(--font-heading); font-size: 1.4rem; font-weight: 800; color: var(--color-success);" id="total-commission-val">₹0.00</span>
                         </div>
                     </div>
                 </div>
            <?php endif; ?>

            <footer style="margin-top: auto; padding: 20px 0; border-top: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center; font-size: 0.8rem; color: var(--text-secondary); flex-wrap: wrap; gap: 1rem;">
                <div>
                    &copy; <?php echo date('Y'); ?> <strong><?php echo htmlspecialchars($vendor['company_name'] ?? $brandingName); ?></strong>. All Rights Reserved.
                </div>
                <div>
                    Powered by <a href="https://www.sandslab.com" target="_blank" rel="noopener noreferrer" style="color: var(--accent-cyan); text-decoration: none; font-weight: 600; transition: var(--transition-smooth);" onmouseover="this.style.color='var(--accent-pink)'" onmouseout="this.style.color='var(--accent-cyan)'">SaNDS Lab</a>
                </div>
            </footer>
            
        </main>
        
    </div>

    <!-- QUICK RECHARGE MODAL -->
    <div class="modal-overlay" id="recharge-modal">
        <div class="modal-content" style="max-width: 500px;">
            <div class="panel-header" style="margin-bottom: 1.25rem;">
                <h3 class="panel-title" style="margin: 0; display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width: 20px;">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 18h.01M8 21h8a2 2 0 002-2V5a2 2 0 00-2-2H8a2 2 0 00-2 2v14a2 2 0 002 2z" />
                    </svg>
                    <span>Quick Retail Portal</span>
                    <?php if ($isSandbox): ?>
                        <span class="badge badge-pending" style="background: rgba(245, 158, 11, 0.15); color: #f59e0b; border-color: rgba(245, 158, 11, 0.3); font-size: 0.65rem; padding: 0.2rem 0.5rem; border-radius: 6px; font-weight: 700; letter-spacing: 0.5px;">SANDBOX ACTIVE</span>
                    <?php endif; ?>
                </h3>
                <button type="button" onclick="closeRechargeModal()" style="background: none; border: none; color: var(--text-secondary); cursor: pointer; font-size: 1.5rem; font-weight: bold; line-height: 1;" title="Close Modal">&times;</button>
            </div>
            
            <form action="index.php?view=dashboard" method="POST">
                <input type="hidden" name="action" value="manual_recharge">
                
                <div class="form-group">
                    <label class="form-label">Operator Product</label>
                    <select name="product_code" class="form-control" required id="manual-prod-select" onchange="updateEstimatedCost()">
                        <option value="" disabled selected>Choose Operator/DTH</option>
                        <?php foreach ($activeProducts as $p): ?>
                            <option value="<?php echo $p['code']; ?>" data-comm="<?php echo $p['selling_commission']; ?>">
                                <?php echo htmlspecialchars($p['name']); ?> (<?php echo $p['selling_commission']; ?>% Comm.)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                
                <div class="form-group">
                    <label class="form-label">Account/Mobile Number</label>
                    <input type="text" name="number" class="form-control" placeholder="10-digit mobile or DTH subscriber ID" required>
                </div>
                
                <div class="form-group">
                    <label class="form-label">Recharge Value (Amount)</label>
                    <input type="number" step="0.01" name="amount" class="form-control" id="manual-amount-input" placeholder="₹ Value" required oninput="updateEstimatedCost()">
                </div>
                
                <div class="glass-panel" style="background: rgba(0,0,0,0.2); padding: 1rem; border-radius: 12px; border: 1px dashed var(--border-color); margin-bottom: 1.5rem;">
                    <div class="row-align" style="font-size: 0.85rem; margin-bottom: 0.5rem; color: var(--text-secondary);">
                        <span>Product Commission Earned:</span>
                        <span class="txt-success" id="est-discount">₹0.00</span>
                    </div>
                    <div class="row-align" style="font-weight: 700; font-size: 0.95rem;">
                        <span>Wallet Deducted:</span>
                        <span class="txt-success" style="color: var(--accent-cyan);" id="est-total">₹0.00</span>
                    </div>
                </div>
                
                <div class="modal-footer" style="margin-top: 1rem;">
                    <button type="button" class="btn" onclick="closeRechargeModal()">Cancel</button>
                    <button type="submit" class="btn btn-cyan"><?php echo $isSandbox ? 'Execute Sandbox Recharge' : 'Execute Instantly'; ?></button>
                </div>
            </form>
        </div>
    </div>

    <script>
    function openRechargeModal() {
        document.getElementById('recharge-modal').classList.add('active');
    }
    function closeRechargeModal() {
        document.getElementById('recharge-modal').classList.remove('active');
    }
    
    function updateEstimatedCost() {
        const select = document.getElementById('manual-prod-select');
        const amountInput = document.getElementById('manual-amount-input');
        const estDiscount = document.getElementById('est-discount');
        const estTotal = document.getElementById('est-total');
        
        const amount = parseFloat(amountInput.value) || 0;
        const selectedOption = select.options[select.selectedIndex];
        
        if (selectedOption && !selectedOption.disabled && amount > 0) {
            const commPct = parseFloat(selectedOption.getAttribute('data-comm')) || 0;
            const discount = amount * (commPct / 100);
            const finalDeducted = amount - discount;
            
            estDiscount.innerText = "₹" + discount.toFixed(2) + " (" + commPct + "%)";
            estTotal.innerText = "₹" + finalDeducted.toFixed(2);
        } else {
            estDiscount.innerText = "₹0.00";
            estTotal.innerText = "₹0.00";
        }
    }

    function toggleTheme() {
        const html = document.documentElement;
        const btn = document.getElementById('theme-toggle-btn');
        if (html.classList.contains('light-theme')) {
            html.classList.remove('light-theme');
            localStorage.setItem('theme', 'dark');
            if (btn) btn.innerText = '☀️';
        } else {
            html.classList.add('light-theme');
            localStorage.setItem('theme', 'light');
            if (btn) btn.innerText = '🌙';
        }
    }
    
    window.addEventListener('DOMContentLoaded', () => {
        const btn = document.getElementById('theme-toggle-btn');
        if (btn) {
            if (document.documentElement.classList.contains('light-theme')) {
                btn.innerText = '🌙';
            } else {
                btn.innerText = '☀️';
            }
        }
    });

    // --- DATATABLES INTEGRATION ---
    let ledgerTable = null;
    let dashboardTable = null;
    $(document).ready(function() {
        if ($('#ledger-table').length > 0) {
            ledgerTable = $('#ledger-table').DataTable({
                "order": [[0, "desc"]], // Default sort by Date descending
                "pageLength": 10,       // Default page length
                "dom": '<"row"<"col-md-6"l><"col-md-6"f>>rt<"row"<"col-md-6"i><"col-md-6"p>>',
                "language": {
                    "search": "Global Search:",
                    "lengthMenu": "Display _MENU_ logs per page",
                    "info": "Showing _START_ to _END_ of _TOTAL_ entries",
                    "paginate": {
                        "first": "«",
                        "previous": "‹",
                        "next": "›",
                        "last": "»"
                    }
                },
                "drawCallback": function(settings) {
                    const api = this.api();
                    calculateLedgerTotals(api);
                }
            });
        }

        if ($('#dashboard-tx-table').length > 0) {
            dashboardTable = $('#dashboard-tx-table').DataTable({
                "order": [[0, "desc"]], // Default sort by Date descending
                "pageLength": 10,       // Default page length
                "dom": '<"row"<"col-md-6"l><"col-md-6"f>>rt<"row"<"col-md-6"i><"col-md-6"p>>',
                "language": {
                    "search": "Global Search:",
                    "lengthMenu": "Display _MENU_ logs per page",
                    "info": "Showing _START_ to _END_ of _TOTAL_ entries",
                    "emptyTable": "No transactions yet. Call the API or perform a manual recharge to get started.",
                    "zeroRecords": "No transactions match your filter criteria.",
                    "paginate": {
                        "first": "«",
                        "previous": "‹",
                        "next": "›",
                        "last": "»"
                    }
                },
                "drawCallback": function(settings) {
                    const api = this.api();
                    calculateDashboardTotals(api);
                }
            });
        }
    });

    // Custom filtering function for Date range and Product matching
    if (typeof $.fn.dataTable !== 'undefined') {
        // Filter for Dashboard: Date range and Today's data
        $.fn.dataTable.ext.search.push(
            function(settings, data, dataIndex) {
                if (settings.nTable.id !== 'dashboard-tx-table') {
                    return true;
                }
                
                // Get cell date YYYY-MM-DD from cell's data-date attribute
                const cellNode = settings.aoData[dataIndex].anCells[0];
                const cellDate = $(cellNode).attr('data-date') || '';
                
                // 1. Today's Data Only filter
                const todayOnlyCheckbox = document.getElementById('today-only-checkbox');
                if (todayOnlyCheckbox && todayOnlyCheckbox.checked) {
                    const serverTodayStr = "<?php echo date('Y-m-d'); ?>";
                    if (cellDate !== serverTodayStr) {
                        return false;
                    }
                }
                
                // 2. Date Range Filter
                const startVal = $('#dashboard-start-date').val(); // YYYY-MM-DD
                const endVal = $('#dashboard-end-date').val();     // YYYY-MM-DD
                
                if (startVal && cellDate < startVal) {
                    return false;
                }
                
                if (endVal && cellDate > endVal) {
                    return false;
                }
                
                return true;
            }
        );

        function triggerDashboardDateFilter() {
            const startVal = $('#dashboard-start-date').val();
            const endVal = $('#dashboard-end-date').val();
            if (startVal || endVal) {
                $('#today-only-checkbox').prop('checked', false);
            }
            if (dashboardTable) {
                dashboardTable.draw();
            }
        }
        
        window.triggerDashboardDateFilter = triggerDashboardDateFilter;

        function resetDashboardFilters() {
            $('#dashboard-start-date').val('');
            $('#dashboard-end-date').val('');
            $('#today-only-checkbox').prop('checked', true);
            if (dashboardTable) {
                dashboardTable.draw();
            }
        }
        
        window.resetDashboardFilters = resetDashboardFilters;

        function manualUpdateStatus(txId, newStatus, refId) {
            const titleText = newStatus === 'Success' ? 'Mark as Success?' : 'Mark as Failed?';
            const confirmColor = newStatus === 'Success' ? '#10b981' : '#f43f5e';
            const textMsg = newStatus === 'Success' 
                ? `Are you sure you want to mark transaction ${refId} as Success? The wallet balance remains deducted.` 
                : `Are you sure you want to mark transaction ${refId} as Failed? The deducted amount will be auto-refunded to your wallet.`;

            Swal.fire({
                title: titleText,
                text: textMsg,
                icon: 'warning',
                showCancelButton: true,
                background: '#0a0c16',
                color: '#f8fafc',
                confirmButtonColor: confirmColor,
                cancelButtonColor: '#4b5563',
                confirmButtonText: newStatus === 'Success' ? 'Yes, Mark Success' : 'Yes, Mark Failed & Refund'
            }).then((result) => {
                if (result.isConfirmed) {
                    // Show loading state
                    Swal.fire({
                        title: 'Processing Request...',
                        allowOutsideClick: false,
                        didOpen: () => {
                            Swal.showLoading();
                        },
                        background: '#0a0c16',
                        color: '#f8fafc'
                    });

                    $.post('index.php', {
                        action: 'manual_update_tx_status',
                        tx_id: txId,
                        new_status: newStatus
                    }, function(response) {
                        if (response && response.success) {
                            Swal.fire({
                                icon: 'success',
                                title: 'Success!',
                                text: response.message,
                                background: '#0a0c16',
                                color: '#f8fafc',
                                confirmButtonColor: '#06b6d4'
                            }).then(() => {
                                location.reload();
                            });
                        } else {
                            Swal.fire({
                                icon: 'error',
                                title: 'Error!',
                                text: response ? response.message : 'Unknown response from server.',
                                background: '#0a0c16',
                                color: '#f8fafc',
                                confirmButtonColor: '#f43f5e'
                            });
                        }
                    }, 'json').fail(function(xhr, status, error) {
                        Swal.fire({
                            icon: 'error',
                            title: 'Server Error',
                            text: 'Failed to communicate with server: ' + error,
                            background: '#0a0c16',
                            color: '#f8fafc',
                            confirmButtonColor: '#f43f5e'
                        });
                    });
                }
            });
        }
        
        window.manualUpdateStatus = manualUpdateStatus;

        // Filter for Ledger: Date range and Product matching
        $.fn.dataTable.ext.search.push(
            function(settings, data, dataIndex) {
                if (settings.nTable.id !== 'ledger-table') {
                    return true;
                }
                
                // 1. Today's Data Only filter (Checked by default)
                const todayOnlyCheckbox = document.getElementById('ledger-today-only-checkbox');
                if (todayOnlyCheckbox && todayOnlyCheckbox.checked) {
                    const serverTodayStr = "<?php echo date('d M Y'); ?>";
                    const cellDate = data[0] || ''; // Date column (e.g. "01 Jun 2026 13:08:15")
                    if (!cellDate.startsWith(serverTodayStr)) {
                        return false;
                    }
                }
                
                const startVal = $('#filter-start-date').val();
                const endVal = $('#filter-end-date').val();
                const prodVal = $('#filter-product').val();
                
                // 2. Product Filter (matches Product name in column 2 or Description in column 8)
                const prodText = data[2] || '';
                const descText = data[8] || '';
                if (prodVal && !prodText.toLowerCase().includes(prodVal.toLowerCase()) && !descText.toLowerCase().includes(prodVal.toLowerCase())) {
                    return false;
                }
                
                // 3. Date Range Filter
                const dateStr = data[0];
                if (!dateStr) return true;
                
                // Standardize dates to compare full days (midnight)
                const checkDate = new Date(dateStr);
                if (isNaN(checkDate.getTime())) return true;
                
                const cleanCheck = new Date(checkDate.getFullYear(), checkDate.getMonth(), checkDate.getDate());
                
                if (startVal) {
                    const start = new Date(startVal);
                    const cleanStart = new Date(start.getFullYear(), start.getMonth(), start.getDate());
                    if (cleanCheck < cleanStart) {
                        return false;
                    }
                }
                
                if (endVal) {
                    const end = new Date(endVal);
                    const cleanEnd = new Date(end.getFullYear(), end.getMonth(), end.getDate());
                    if (cleanCheck > cleanEnd) {
                        return false;
                    }
                }
                
                return true;
            }
        );
    }

    function triggerDashboardFilter() {
        if (dashboardTable) {
            dashboardTable.draw();
        }
    }

    function triggerLedgerTodayFilter() {
        const todayOnlyCheckbox = document.getElementById('ledger-today-only-checkbox');
        if (todayOnlyCheckbox && todayOnlyCheckbox.checked) {
            $('#filter-start-date').val('');
            $('#filter-end-date').val('');
        }
        if (ledgerTable) {
            ledgerTable.draw();
        }
    }

    function triggerFilter() {
        const startVal = $('#filter-start-date').val();
        const endVal = $('#filter-end-date').val();
        if (startVal || endVal) {
            $('#ledger-today-only-checkbox').prop('checked', false);
        }
        if (ledgerTable) {
            ledgerTable.draw();
        }
    }

    function resetFilters() {
        $('#filter-start-date').val('');
        $('#filter-end-date').val('');
        $('#filter-product').val('');
        $('#ledger-today-only-checkbox').prop('checked', true);
        if (ledgerTable) {
            ledgerTable.draw();
        }
    }

    function calculateLedgerTotals(api) {
        if (!api) return;
        
        let totalRecharge = 0;
        let totalCommission = 0;
        
        api.rows({ filter: 'applied' }).every(function(rowIdx, tableLoop, rowLoop) {
            const typeNode = api.cell(rowIdx, 1).node();
            const rechargeNode = api.cell(rowIdx, 4).node();
            
            const typeStr = $(typeNode).text().trim();
            const txStatus = $(rechargeNode).attr('data-status') || '';
            const commissionVal = parseFloat($(rechargeNode).attr('data-commission')) || 0;
            
            // Only aggregate actual successful recharge debits
            if (typeStr.includes('DEBIT') && txStatus === 'Success') {
                const rechargeStr = $(rechargeNode).text().trim(); // e.g. "₹150.00" or "-"
                const rechargeVal = parseFloat(rechargeStr.replace(/[^\d.]/g, '')) || 0;
                
                totalRecharge += rechargeVal;
                totalCommission += commissionVal;
            }
        });
        
        $('#total-recharge-val').text('₹' + totalRecharge.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
        $('#total-commission-val').text('₹' + totalCommission.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
    }

    function calculateDashboardTotals(api) {
        if (!api) return;
        
        let totalSpent = 0;
        let successCount = 0;
        let totalAttempts = 0;
        
        api.rows({ filter: 'applied' }).every(function(rowIdx, tableLoop, rowLoop) {
            totalAttempts++;
            
            const statusNode = api.cell(rowIdx, 7).node();
            const statusText = $(statusNode).text().trim();
            
            if (statusText === 'Success') {
                successCount++;
                
                const deductedNode = api.cell(rowIdx, 5).node();
                const deductedStr = $(deductedNode).text().trim();
                const deductedVal = parseFloat(deductedStr.replace(/[^\d.]/g, '')) || 0;
                totalSpent += deductedVal;
            }
        });
        
        const successRate = totalAttempts > 0 ? ((successCount / totalAttempts) * 100).toFixed(1) : "100.0";
        
        $('#dashboard-total-spent').text('₹' + totalSpent.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
        $('#dashboard-success-count').text(successCount);
        $('#dashboard-success-rate').text(successRate + '%');
        
        const todayChecked = $('#today-only-checkbox').prop('checked');
        if (todayChecked) {
            $('#spent-trend-label').text("Today's successful volume");
            $('#count-trend-label').text("Today's recharges completed");
            $('#rate-trend-label').text("Today's success rate");
        } else {
            $('#spent-trend-label').text("Filtered successful volume");
            $('#count-trend-label').text("Filtered recharges completed");
            $('#rate-trend-label').text("Filtered success rate");
        }
    }

    function showDescriptionPopover(fullDesc) {
        Swal.fire({
            title: 'Transaction Context',
            html: '<div style="font-size:0.95rem; color:#ebd1ff; background:#0f111a; padding:1.25rem; border-radius:10px; border:1px solid var(--border-color); text-align:center; word-break:break-word; font-weight:500; font-family:var(--font-heading); line-height:1.5;">' + fullDesc + '</div>',
            background: '#0a0c16',
            color: '#f8fafc',
            confirmButtonColor: '#06b6d4',
            width: '450px'
        });
    }
    
    // Profile Security password modal controllers
    function openPasswordModal() {
        document.getElementById('password-modal').classList.add('active');
    }
    function closePasswordModal() {
        document.getElementById('password-modal').classList.remove('active');
    }
    </script>

    <!-- PROFILE SECURITY PASSWORD MODAL -->
    <div class="modal-overlay" id="password-modal">
        <div class="modal-content" style="max-width: 400px;">
            <h3 class="modal-title">Change Account Password</h3>
            <form action="index.php?view=<?php echo $view; ?>" method="POST">
                <input type="hidden" name="action" value="change_vendor_password">
                
                <div class="form-group">
                    <label class="form-label">Current Password</label>
                    <input type="password" name="current_password" class="form-control" placeholder="Enter current password" required autocomplete="current-password">
                </div>

                <div class="form-group">
                    <label class="form-label">New Password</label>
                    <input type="password" name="new_password" class="form-control" placeholder="Enter new password" required autocomplete="new-password">
                </div>

                <div class="form-group">
                    <label class="form-label">Confirm New Password</label>
                    <input type="password" name="confirm_password" class="form-control" placeholder="Verify new password" required autocomplete="new-password">
                </div>
                
                <div class="modal-footer" style="margin-top: 1.5rem;">
                    <button type="button" class="btn" onclick="closePasswordModal()">Cancel</button>
                    <button type="submit" class="btn btn-cyan">Update Password</button>
                </div>
            </form>
        </div>
    </div>
<?php endif; ?>

</body>
</html>
