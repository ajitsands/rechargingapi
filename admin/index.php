<?php
/**
 * Superadmin Control Panel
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
        if (Auth::adminLogin($username, $password)) {
            header("Location: index.php?view=dashboard");
            exit;
        } else {
            $errorMsg = 'Invalid Superadmin username or password.';
        }
    }
}

if ($action === 'logout') {
    Auth::adminLogout();
    header("Location: index.php?view=login");
    exit;
}

// Check auth unless viewing login
$view = $_GET['view'] ?? 'dashboard';
if ($view !== 'login') {
    Auth::requireAdmin();
} else {
    // If already logged in, skip login page
    if (Auth::isAdminLoggedIn()) {
        header("Location: index.php?view=dashboard");
        exit;
    }
}

// Ensure database updates are secure
if (Auth::isAdminLoggedIn()) {
    
    // Check license billing suspension and warnings
    require_once dirname(__DIR__) . '/includes/billing.php';
    Billing::syncBilling($db);
    $isApiSuspended = Billing::isApiBlocked($db);
    
    // Calculate total outstanding software rent due
    $totalSoftwareRentDue = 0.00;
    try {
        $rentDueQuery = $db->query("SELECT SUM(calculated_charge) FROM software_billing WHERE status = 'Unpaid'");
        if ($rentDueQuery) {
            $totalSoftwareRentDue = (float)$rentDueQuery->fetchColumn();
        }
    } catch (Exception $e) { }
    
    $suspensionReason = null;
    $upcomingBill = null;
    
    if ($isApiSuspended) {
        $causeStmt = $db->query("
            SELECT * FROM software_billing 
            WHERE status = 'Unpaid' 
              AND ( (extended_date IS NULL AND CURRENT_DATE >= due_date) OR (extended_date IS NOT NULL AND CURRENT_DATE >= extended_date) )
            ORDER BY billing_month ASC LIMIT 1
        ");
        $suspensionReason = $causeStmt ? $causeStmt->fetch() : null;
    } else {
        $upcomingStmt = $db->query("
            SELECT * FROM software_billing 
            WHERE status = 'Unpaid' 
              AND (
                (extended_date IS NULL AND due_date >= CURRENT_DATE AND due_date <= DATE_ADD(CURRENT_DATE, INTERVAL 3 DAY))
                OR
                (extended_date IS NOT NULL AND extended_date >= CURRENT_DATE AND extended_date <= DATE_ADD(CURRENT_DATE, INTERVAL 3 DAY))
              )
            ORDER BY billing_month ASC LIMIT 1
        ");
        $upcomingBill = $upcomingStmt ? $upcomingStmt->fetch() : null;
    }
    
    // Fetch global configuration values
    $minCharge = 500;
    $chargePerLakh = 150;
    $dueDay = 10;
    
    try {
        $stmtGS = $db->query("SELECT setting_key, setting_value FROM global_settings");
        if ($stmtGS) {
            $settingsGS = $stmtGS->fetchAll(PDO::FETCH_KEY_PAIR);
            if (isset($settingsGS['owner_min_monthly_charge'])) $minCharge = (float)$settingsGS['owner_min_monthly_charge'];
            if (isset($settingsGS['owner_charge_per_lakh'])) $chargePerLakh = (float)$settingsGS['owner_charge_per_lakh'];
            if (isset($settingsGS['owner_due_day_of_month'])) $dueDay = (int)$settingsGS['owner_due_day_of_month'];
        }
    } catch (Exception $e) { }
    
    // ACTION: Create Vendor
    if ($action === 'create_vendor') {
        $username = trim($_POST['username'] ?? '');
        $password = trim($_POST['password'] ?? '');
        $companyName = trim($_POST['company_name'] ?? '');
        $initialBalance = (float)($_POST['initial_balance'] ?? 0);
        $packageId = (!isset($_POST['package_id']) || $_POST['package_id'] === '') ? null : (int)$_POST['package_id'];
        
        if (empty($username) || empty($password) || empty($companyName)) {
            $errorMsg = 'Username, Password, and Company Name are required.';
        } else {
            try {
                // Handle Logo Upload
                $logoRelativePath = null;
                if (isset($_FILES['vendor_logo']) && $_FILES['vendor_logo']['error'] === UPLOAD_ERR_OK) {
                    $fileTmpPath = $_FILES['vendor_logo']['tmp_name'];
                    $fileName = $_FILES['vendor_logo']['name'];
                    $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
                    
                    $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'svg', 'webp'];
                    if (in_array($fileExtension, $allowedExtensions)) {
                        $uploadDir = dirname(__DIR__) . '/uploads/';
                        if (!is_dir($uploadDir)) {
                            mkdir($uploadDir, 0777, true);
                        }
                        
                        $newFileName = 'vendor_logo_' . time() . '_' . rand(1000, 9999) . '.' . $fileExtension;
                        $destPath = $uploadDir . $newFileName;
                        
                        if (move_uploaded_file($fileTmpPath, $destPath)) {
                            $logoRelativePath = 'uploads/' . $newFileName;
                        } else {
                            throw new Exception("Failed to move uploaded vendor logo.");
                        }
                    } else {
                        throw new Exception("Invalid logo file format. Allowed formats: " . implode(', ', $allowedExtensions));
                    }
                }

                $hash = password_hash($password, PASSWORD_DEFAULT);
                $apiToken = Auth::generateAPIToken();
                
                $db->beginTransaction();
                
                // Verify username uniqueness
                $checkStmt = $db->prepare("SELECT id FROM vendors WHERE username = ?");
                $checkStmt->execute([$username]);
                if ($checkStmt->fetch()) {
                    throw new Exception("Vendor username '{$username}' is already taken.");
                }
                
                $stmt = $db->prepare("
                    INSERT INTO vendors (username, password_hash, company_name, wallet_balance, api_token, status, package_id, logo)
                    VALUES (?, ?, ?, ?, ?, 'active', ?, ?)
                ");
                $stmt->execute([$username, $hash, $companyName, $initialBalance, $apiToken, $packageId, $logoRelativePath]);
                $newVendorId = $db->lastInsertId();
                
                // If initial balance provided, write credit logs
                if ($initialBalance > 0) {
                    $logStmt = $db->prepare("
                        INSERT INTO wallet_logs (vendor_id, amount, balance_before, balance_after, type, description)
                        VALUES (?, ?, 0, ?, 'Credit', 'Initial balance credited by Superadmin')
                    ");
                    $logStmt->execute([$newVendorId, $initialBalance, $initialBalance]);
                }
                
                $db->commit();
                $successMsg = "Vendor '{$companyName}' created successfully! API Token generated.";
            } catch (Exception $e) {
                if ($db->inTransaction()) $db->rollBack();
                $errorMsg = $e->getMessage();
            }
        }
    }
    
    // ACTION: Fund Wallet (Credit/Debit)
    if ($action === 'fund_wallet') {
        $vendorId = (int)($_POST['vendor_id'] ?? 0);
        $amount = (float)($_POST['amount'] ?? 0);
        $type = $_POST['type'] ?? 'Credit'; // Credit or Debit
        $remarks = trim($_POST['remarks'] ?? '');
        
        if ($vendorId <= 0 || $amount <= 0) {
            $errorMsg = 'Please select a valid Vendor and enter a positive amount.';
        } else {
            try {
                $finalAmount = ($type === 'Credit') ? $amount : -$amount;
                $desc = !empty($remarks) ? $remarks : ($type === 'Credit' ? "Balance manual credit by admin" : "Balance manual debit by admin");
                
                $newBal = Wallet::adjustBalance($vendorId, $finalAmount, $desc, $type);
                $successMsg = "Wallet balance adjusted successfully! New balance: ₹" . number_format($newBal, 2);
            } catch (Exception $e) {
                $errorMsg = $e->getMessage();
            }
        }
    }
    
    // ACTION: Toggle Vendor Status
    if ($action === 'toggle_vendor') {
        $vendorId = (int)($_GET['vendor_id'] ?? 0);
        $currentStatus = $_GET['current'] ?? 'active';
        $newStatus = ($currentStatus === 'active') ? 'inactive' : 'active';
        
        if ($vendorId > 0) {
            $stmt = $db->prepare("UPDATE vendors SET status = ? WHERE id = ?");
            $stmt->execute([$newStatus, $vendorId]);
            $successMsg = "Vendor status updated to " . strtoupper($newStatus);
        }
    }
    
    // ACTION: Update Product Commissions
    if ($action === 'update_commission') {
        $productId = (int)($_POST['product_id'] ?? 0);
        $gettingComm = (float)($_POST['getting_commission'] ?? 0);
        $sellingComm = (float)($_POST['selling_commission'] ?? 0);
        $companyId = (int)($_POST['company_id'] ?? 1);
        
        if ($productId > 0) {
            if ($gettingComm < 0 || $sellingComm < 0) {
                $errorMsg = 'Commission percentages cannot be negative values.';
            } else {
                $stmt = $db->prepare("
                    UPDATE products 
                    SET getting_commission = ?, selling_commission = ?, company_id = ? 
                    WHERE id = ?
                ");
                $stmt->execute([$gettingComm, $sellingComm, $companyId, $productId]);
                $successMsg = "Rates and Upstream Company ID mappings updated successfully!";
            }
        }
    }

    // ACTION: Create Operator Product
    if ($action === 'create_product') {
        $name = trim($_POST['name'] ?? '');
        $code = strtoupper(trim($_POST['code'] ?? ''));
        $categoryId = (int)($_POST['category_id'] ?? 0);
        $gettingComm = (float)($_POST['getting_commission'] ?? 0);
        $sellingComm = (float)($_POST['selling_commission'] ?? 0);
        $companyId = (int)($_POST['company_id'] ?? 1);
        
        if (empty($name) || empty($code) || $categoryId <= 0) {
            $errorMsg = 'Product Name, Unique Code, and Category are required.';
        } else {
            try {
                // Check uniqueness of product code
                $checkStmt = $db->prepare("SELECT id FROM products WHERE code = ?");
                $checkStmt->execute([$code]);
                if ($checkStmt->fetch()) {
                    throw new Exception("Product operator code '{$code}' is already registered.");
                }
                
                $stmt = $db->prepare("
                    INSERT INTO products (category_id, name, code, getting_commission, selling_commission, company_id, status)
                    VALUES (?, ?, ?, ?, ?, ?, 'active')
                ");
                $stmt->execute([$categoryId, $name, $code, $gettingComm, $sellingComm, $companyId]);
                $successMsg = "New operator '{$name}' onboarded successfully!";
            } catch (Exception $e) {
                $errorMsg = $e->getMessage();
            }
        }
    }

    // ACTION: Toggle Operator Product Status
    if ($action === 'toggle_product') {
        $productId = (int)($_GET['product_id'] ?? 0);
        $currentStatus = $_GET['current'] ?? 'active';
        $newStatus = ($currentStatus === 'active') ? 'inactive' : 'active';
        
        if ($productId > 0) {
            $stmt = $db->prepare("UPDATE products SET status = ? WHERE id = ?");
            $stmt->execute([$newStatus, $productId]);
            $successMsg = "Product operator status updated to " . strtoupper($newStatus);
        }
    }
    
    // ACTION: Update Global / Vendor specific API settings
    if ($action === 'update_api_settings') {
        $settingId = (int)($_POST['setting_id'] ?? 0);
        $vendorId = $_POST['vendor_id'] === 'NULL' ? null : (int)$_POST['vendor_id'];
        $apiUrl = trim($_POST['api_url'] ?? '');
        $apiToken = trim($_POST['api_token'] ?? '');
        $apiUsername = trim($_POST['api_username'] ?? '');
        
        if (empty($apiUrl) || empty($apiToken)) {
            $errorMsg = 'API Endpoint URL and Auth Token are required.';
        } else {
            try {
                if ($settingId > 0) {
                    $stmt = $db->prepare("
                        UPDATE api_settings 
                        SET api_url = ?, api_token = ?, api_username = ? 
                        WHERE id = ?
                    ");
                    $stmt->execute([$apiUrl, $apiToken, $apiUsername, $settingId]);
                } else {
                    $stmt = $db->prepare("
                        INSERT INTO api_settings (vendor_id, api_url, api_token, api_username) 
                        VALUES (?, ?, ?, ?)
                        ON DUPLICATE KEY UPDATE api_url = VALUES(api_url), api_token = VALUES(api_token), api_username = VALUES(api_username)
                    ");
                    $stmt->execute([$vendorId, $apiUrl, $apiToken, $apiUsername]);
                }
                $successMsg = "Integration API credentials saved successfully!";
            } catch (Exception $e) {
                $errorMsg = $e->getMessage();
            }
        }
    }

    // ACTION: Delete Vendor specific API settings
    if ($action === 'delete_api_settings') {
        $settingId = (int)($_GET['setting_id'] ?? 0);
        if ($settingId > 0) {
            try {
                $stmt = $db->prepare("DELETE FROM api_settings WHERE id = ?");
                $stmt->execute([$settingId]);
                $successMsg = "Custom routing rule deleted successfully!";
            } catch (Exception $e) {
                $errorMsg = "Failed to delete routing rule: " . $e->getMessage();
            }
        }
    }

    // ACTION: Create Commission Package
    if ($action === 'create_package') {
        $packageName = trim($_POST['package_name'] ?? '');
        if (empty($packageName)) {
            $errorMsg = 'Package Name is required.';
        } else {
            try {
                $stmt = $db->prepare("INSERT INTO commission_packages (name) VALUES (?)");
                $stmt->execute([$packageName]);
                $successMsg = "Commission Package '{$packageName}' created successfully!";
            } catch (Exception $e) {
                $errorMsg = "Failed to create package: " . $e->getMessage();
            }
        }
    }

    // ACTION: Rename Commission Package
    if ($action === 'rename_package') {
        $packageId = (int)($_POST['package_id'] ?? 0);
        $packageName = trim($_POST['package_name'] ?? '');
        if ($packageId > 0 && !empty($packageName)) {
            try {
                $stmt = $db->prepare("UPDATE commission_packages SET name = ? WHERE id = ?");
                $stmt->execute([$packageName, $packageId]);
                $successMsg = "Commission Package renamed successfully!";
            } catch (Exception $e) {
                $errorMsg = "Failed to rename package: " . $e->getMessage();
            }
        }
    }

    // ACTION: Delete Commission Package
    if ($action === 'delete_package') {
        $packageId = (int)($_GET['package_id'] ?? 0);
        if ($packageId > 0) {
            try {
                $stmt = $db->prepare("DELETE FROM commission_packages WHERE id = ?");
                $stmt->execute([$packageId]);
                $successMsg = "Commission Package deleted successfully!";
            } catch (Exception $e) {
                $errorMsg = "Failed to delete package: " . $e->getMessage();
            }
        }
    }

    // ACTION: Update Package Commissions Rates
    if ($action === 'update_package_rates') {
        $packageId = (int)($_POST['package_id'] ?? 0);
        $commissions = $_POST['commissions'] ?? []; // Array mapping product_id => rate
        if ($packageId > 0 && is_array($commissions)) {
            try {
                $db->beginTransaction();
                // Clear any existing custom rates for this package
                $clearStmt = $db->prepare("DELETE FROM package_commissions WHERE package_id = ?");
                $clearStmt->execute([$packageId]);
                
                // Re-insert customized rates
                $insStmt = $db->prepare("
                    INSERT INTO package_commissions (package_id, product_id, selling_commission)
                    VALUES (?, ?, ?)
                ");
                foreach ($commissions as $prodId => $rate) {
                    if ($rate !== '') { // Empty rate field will fall back to product defaults, don't insert
                        $insStmt->execute([$packageId, (int)$prodId, (float)$rate]);
                    }
                }
                $db->commit();
                $successMsg = "Tailored rates for the package saved successfully!";
            } catch (Exception $e) {
                if ($db->inTransaction()) $db->rollBack();
                $errorMsg = "Failed to update package rates: " . $e->getMessage();
            }
        }
    }

    // ACTION: Update Single Package Rate
    if ($action === 'update_single_package_rate') {
        $packageId = (int)($_POST['package_id'] ?? 0);
        $productId = (int)($_POST['product_id'] ?? 0);
        $sellingComm = $_POST['selling_commission'] !== '' ? (float)$_POST['selling_commission'] : null;
        
        if ($packageId > 0 && $productId > 0) {
            try {
                if ($sellingComm === null) {
                    // Check if there is an inactive status we need to preserve
                    $check = $db->prepare("SELECT status FROM package_commissions WHERE package_id = ? AND product_id = ?");
                    $check->execute([$packageId, $productId]);
                    $row = $check->fetch();
                    
                    if ($row && $row['status'] === 'inactive') {
                        // Set commission back to default product selling commission but keep inactive status
                        $prodStmt = $db->prepare("SELECT selling_commission FROM products WHERE id = ?");
                        $prodStmt->execute([$productId]);
                        $defaultSell = (float)$prodStmt->fetchColumn();
                        
                        $upd = $db->prepare("UPDATE package_commissions SET selling_commission = ? WHERE package_id = ? AND product_id = ?");
                        $upd->execute([$defaultSell, $packageId, $productId]);
                    } else {
                        // Delete mapping entirely to revert to global product rate
                        $del = $db->prepare("DELETE FROM package_commissions WHERE package_id = ? AND product_id = ?");
                        $del->execute([$packageId, $productId]);
                    }
                } else {
                    if ($sellingComm < 0) {
                        throw new Exception("Commission percentage cannot be negative values.");
                    }
                    // Insert or update customized rate, default status to 'active' if creating new record
                    $stmt = $db->prepare("
                        INSERT INTO package_commissions (package_id, product_id, selling_commission, status)
                        VALUES (?, ?, ?, 'active')
                        ON DUPLICATE KEY UPDATE selling_commission = VALUES(selling_commission)
                    ");
                    $stmt->execute([$packageId, $productId, $sellingComm]);
                }
                $successMsg = "Package tailored rate updated successfully!";
            } catch (Exception $e) {
                $errorMsg = "Failed to update package rate: " . $e->getMessage();
            }
        }
    }

    // ACTION: Toggle Package Product Status
    if ($action === 'toggle_package_product') {
        $packageId = (int)($_GET['package_id'] ?? 0);
        $productId = (int)($_GET['product_id'] ?? 0);
        $currentStatus = $_GET['current'] ?? 'active';
        $newStatus = ($currentStatus === 'active') ? 'inactive' : 'active';
        
        if ($packageId > 0 && $productId > 0) {
            try {
                // If record doesn't exist, we select the default product rate
                $check = $db->prepare("SELECT id, selling_commission FROM package_commissions WHERE package_id = ? AND product_id = ?");
                $check->execute([$packageId, $productId]);
                $row = $check->fetch();
                
                if ($row) {
                    $upd = $db->prepare("UPDATE package_commissions SET status = ? WHERE id = ?");
                    $upd->execute([$newStatus, $row['id']]);
                } else {
                    $prodStmt = $db->prepare("SELECT selling_commission FROM products WHERE id = ?");
                    $prodStmt->execute([$productId]);
                    $defaultSell = (float)$prodStmt->fetchColumn();
                    
                    $ins = $db->prepare("
                        INSERT INTO package_commissions (package_id, product_id, selling_commission, status)
                        VALUES (?, ?, ?, ?)
                    ");
                    $ins->execute([$packageId, $productId, $defaultSell, $newStatus]);
                }
                $successMsg = "Product status inside package updated to " . strtoupper($newStatus) . "!";
            } catch (Exception $e) {
                $errorMsg = "Failed to toggle package product status: " . $e->getMessage();
            }
        }
    }

    // ACTION: Update Vendor's Assigned Package
    if ($action === 'update_vendor_package') {
        $vendorId = (int)($_POST['vendor_id'] ?? 0);
        $packageId = (!isset($_POST['package_id']) || $_POST['package_id'] === 'NULL' || $_POST['package_id'] === '') ? null : (int)$_POST['package_id'];
        
        if ($vendorId > 0) {
            try {
                $stmt = $db->prepare("UPDATE vendors SET package_id = ? WHERE id = ?");
                $stmt->execute([$packageId, $vendorId]);
                $successMsg = "Vendor's commission package assignment updated successfully!";
            } catch (Exception $e) {
                $errorMsg = "Failed to assign package: " . $e->getMessage();
            }
        }
    }

    // ACTION: Update Vendor Profile
    if ($action === 'update_vendor_profile') {
        $vendorId = (int)($_POST['vendor_id'] ?? 0);
        $companyName = trim($_POST['company_name'] ?? '');
        $username = trim($_POST['username'] ?? '');
        $password = trim($_POST['password'] ?? '');
        
        if ($vendorId <= 0 || empty($companyName) || empty($username)) {
            $errorMsg = 'Vendor ID, Company Name, and Username are required.';
        } else {
            try {
                $db->beginTransaction();
                
                // Verify username uniqueness
                $checkStmt = $db->prepare("SELECT id FROM vendors WHERE username = ? AND id != ?");
                $checkStmt->execute([$username, $vendorId]);
                if ($checkStmt->fetch()) {
                    throw new Exception("Username '{$username}' is already taken by another vendor.");
                }
                
                // Check if logo is being uploaded
                if (isset($_FILES['vendor_logo']) && $_FILES['vendor_logo']['error'] === UPLOAD_ERR_OK) {
                    $fileTmpPath = $_FILES['vendor_logo']['tmp_name'];
                    $fileName = $_FILES['vendor_logo']['name'];
                    $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
                    
                    $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'svg', 'webp'];
                    if (in_array($fileExtension, $allowedExtensions)) {
                        $uploadDir = dirname(__DIR__) . '/uploads/';
                        if (!is_dir($uploadDir)) {
                            mkdir($uploadDir, 0777, true);
                        }
                        
                        $newFileName = 'vendor_logo_' . time() . '_' . rand(1000, 9999) . '.' . $fileExtension;
                        $destPath = $uploadDir . $newFileName;
                        
                        if (move_uploaded_file($fileTmpPath, $destPath)) {
                            $logoRelativePath = 'uploads/' . $newFileName;
                            
                            if (!empty($password)) {
                                $passHash = password_hash($password, PASSWORD_DEFAULT);
                                $stmt = $db->prepare("UPDATE vendors SET company_name = ?, username = ?, logo = ?, password_hash = ? WHERE id = ?");
                                $stmt->execute([$companyName, $username, $logoRelativePath, $passHash, $vendorId]);
                            } else {
                                $stmt = $db->prepare("UPDATE vendors SET company_name = ?, username = ?, logo = ? WHERE id = ?");
                                $stmt->execute([$companyName, $username, $logoRelativePath, $vendorId]);
                            }
                        } else {
                            throw new Exception("Failed to move uploaded vendor logo.");
                        }
                    } else {
                        throw new Exception("Invalid logo file format. Allowed formats: " . implode(', ', $allowedExtensions));
                    }
                } else {
                    if (!empty($password)) {
                        $passHash = password_hash($password, PASSWORD_DEFAULT);
                        $stmt = $db->prepare("UPDATE vendors SET company_name = ?, username = ?, password_hash = ? WHERE id = ?");
                        $stmt->execute([$companyName, $username, $passHash, $vendorId]);
                    } else {
                        $stmt = $db->prepare("UPDATE vendors SET company_name = ?, username = ? WHERE id = ?");
                        $stmt->execute([$companyName, $username, $vendorId]);
                    }
                }
                
                $db->commit();
                $successMsg = "Vendor profile updated successfully!";
            } catch (Exception $e) {
                if ($db->inTransaction()) $db->rollBack();
                $errorMsg = $e->getMessage();
            }
        }
    }

    // ACTION: Update Branding Configuration
    if ($action === 'update_branding') {
        $brandName = trim($_POST['branding_name'] ?? '');
        
        if (empty($brandName)) {
            $errorMsg = 'System / Company Name is required.';
        } else {
            try {
                $db->beginTransaction();
                
                // Update Name
                $stmt = $db->prepare("INSERT INTO global_settings (setting_key, setting_value) VALUES ('branding_name', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
                $stmt->execute([$brandName]);
                
                // Handle Logo Upload
                if (isset($_FILES['branding_logo']) && $_FILES['branding_logo']['error'] === UPLOAD_ERR_OK) {
                    $fileTmpPath = $_FILES['branding_logo']['tmp_name'];
                    $fileName = $_FILES['branding_logo']['name'];
                    $fileExtension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
                    
                    $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'svg', 'webp'];
                    if (in_array($fileExtension, $allowedExtensions)) {
                        $uploadDir = dirname(__DIR__) . '/uploads/';
                        if (!is_dir($uploadDir)) {
                            mkdir($uploadDir, 0777, true);
                        }
                        
                        $newFileName = 'branding_logo_' . time() . '.' . $fileExtension;
                        $destPath = $uploadDir . $newFileName;
                        
                        if (move_uploaded_file($fileTmpPath, $destPath)) {
                            $logoRelativePath = 'uploads/' . $newFileName;
                            $stmtLogo = $db->prepare("INSERT INTO global_settings (setting_key, setting_value) VALUES ('branding_logo', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
                            $stmtLogo->execute([$logoRelativePath]);
                        } else {
                            throw new Exception("Failed to move uploaded logo file.");
                        }
                    } else {
                        throw new Exception("Invalid file extension. Allowed formats: " . implode(', ', $allowedExtensions));
                    }
                }
                
                $db->commit();
                $successMsg = "System branding settings updated successfully!";
                // Refresh local variables
                $brandingName = $brandName;
                if (isset($logoRelativePath)) {
                    $brandingLogo = $logoRelativePath;
                }
            } catch (Exception $e) {
                if ($db->inTransaction()) $db->rollBack();
                $errorMsg = "Failed to update branding settings: " . $e->getMessage();
            }
        }
    }

    // ACTION: Admin Self Password Change
    if ($action === 'change_admin_password') {
        $currentPass = $_POST['current_password'] ?? '';
        $newPass = $_POST['new_password'] ?? '';
        $confirmPass = $_POST['confirm_password'] ?? '';

        if (empty($currentPass) || empty($newPass) || empty($confirmPass)) {
            $errorMsg = 'All password fields are required.';
        } elseif ($newPass !== $confirmPass) {
            $errorMsg = 'New password and confirmation password do not match.';
        } else {
            try {
                $stmt = $db->prepare("SELECT password_hash FROM admins WHERE id = ?");
                $stmt->execute([$_SESSION['admin_id']]);
                $hash = $stmt->fetchColumn();

                if ($hash && password_verify($currentPass, $hash)) {
                    $newHash = password_hash($newPass, PASSWORD_DEFAULT);
                    $upd = $db->prepare("UPDATE admins SET password_hash = ? WHERE id = ?");
                    $upd->execute([$newHash, $_SESSION['admin_id']]);
                    $successMsg = 'Your password has been changed successfully!';
                } else {
                    $errorMsg = 'Current password verification failed.';
                }
            } catch (Exception $e) {
                $errorMsg = 'Error updating password: ' . $e->getMessage();
            }
        }
    }
}

// --- DATA PROCESSING FOR VIEWS ---
if (Auth::isAdminLoggedIn()) {
    
    if ($view === 'dashboard') {
        // Stats
        // 1. Total System Capital
        $capStmt = $db->query("SELECT SUM(wallet_balance) FROM vendors");
        $totalCapital = (float)$capStmt->fetchColumn();
        
        // 2. Net Profits Earned by Admin
        $profStmt = $db->query("SELECT SUM(admin_commission_earned) FROM transactions WHERE status = 'Success'");
        $totalProfit = (float)$profStmt->fetchColumn();
        
        // 3. Successful transaction count
        $succCountStmt = $db->query("SELECT COUNT(*) FROM transactions WHERE status = 'Success'");
        $successTxCount = (int)$succCountStmt->fetchColumn();
        
        // 4. Count of Vendors
        $vendorCountStmt = $db->query("SELECT COUNT(*) FROM vendors");
        $vendorCount = (int)$vendorCountStmt->fetchColumn();
        
        // Fetch all vendors list with package details
        $vendorsStmt = $db->query("
            SELECT v.*, cp.name as package_name 
            FROM vendors v
            LEFT JOIN commission_packages cp ON v.package_id = cp.id
            ORDER BY v.id DESC
        ");
        $vendorsList = $vendorsStmt->fetchAll();

        // Fetch all registered commission packages
        $packagesStmt = $db->query("SELECT * FROM commission_packages ORDER BY name ASC");
        $allPackages = $packagesStmt->fetchAll();
    }
    
    if ($view === 'commissions') {
        // Fetch active products grouped by category
        $prodListStmt = $db->query("
            SELECT p.*, c.name as cat_name 
            FROM products p
            JOIN categories c ON p.category_id = c.id
            ORDER BY c.name ASC, p.name ASC
        ");
        $allProducts = $prodListStmt->fetchAll();

        // Fetch all categories for onboarding
        $allCategories = $db->query("SELECT * FROM categories ORDER BY name ASC")->fetchAll();
    }
    
    if ($view === 'transactions') {
        // Fetch all vendors for the filter dropdown
        $auditVendorStmt = $db->query("SELECT id, company_name FROM vendors ORDER BY company_name ASC");
        $auditVendors = $auditVendorStmt->fetchAll();

        // Get date filters, defaulting to today's date
        $startDate = $_GET['start_date'] ?? date('Y-m-d');
        $endDate = $_GET['end_date'] ?? date('Y-m-d');

        // Fetch all transactions with vendor names (expanded for DataTable, filtered by date range)
        $txListStmt = $db->prepare("
            SELECT t.*, v.company_name, v.id as vendor_id_fk, p.name as product_name
            FROM transactions t
            JOIN vendors v ON t.vendor_id = v.id
            JOIN products p ON t.product_id = p.id
            WHERE DATE(t.created_at) BETWEEN ? AND ?
            ORDER BY t.id DESC
        ");
        $txListStmt->execute([$startDate, $endDate]);
        $allTransactions = $txListStmt->fetchAll();
    }
    
    if ($view === 'settings') {
        // Fetch Global configurations
        $globStmt = $db->query("SELECT * FROM api_settings WHERE vendor_id IS NULL");
        $globalSettings = $globStmt->fetch() ?: [
            'id' => 0,
            'api_url' => 'https://mrobotics.in/api/v1/recharge',
            'api_token' => 'GLOBAL_MOCK_TOKEN_12345',
            'api_username' => 'global_admin'
        ];
        
        // Fetch all active vendors for settings assignment
        $vList = $db->query("SELECT id, company_name FROM vendors WHERE status = 'active' ORDER BY company_name ASC");
        $activeVendorsList = $vList->fetchAll();
        
        // Fetch custom api credentials overrides
        $overridesStmt = $db->query("
            SELECT a.*, v.company_name 
            FROM api_settings a
            JOIN vendors v ON a.vendor_id = v.id
            ORDER BY v.company_name ASC
        ");
        $customOverrides = $overridesStmt->fetchAll();
    }

    if ($view === 'apilogs') {
        // Get date filters, defaulting to today's date
        $startDate = $_GET['start_date'] ?? date('Y-m-d');
        $endDate = $_GET['end_date'] ?? date('Y-m-d');

        // Fetch all API logs, joining with transactions & vendors for robust filtering (filtered by date range)
        $logsStmt = $db->prepare("
            SELECT al.*, t.system_txid, t.recharge_number, v.company_name, p.name as product_name
            FROM api_logs al
            LEFT JOIN transactions t ON al.transaction_id = t.id
            LEFT JOIN vendors v ON t.vendor_id = v.id
            LEFT JOIN products p ON t.product_id = p.id
            WHERE DATE(al.created_at) BETWEEN ? AND ?
            ORDER BY al.id DESC
        ");
        $logsStmt->execute([$startDate, $endDate]);
        $apiLogs = $logsStmt->fetchAll();
    }

    if ($view === 'packages') {
        // Fetch all packages with dynamic vendor partner counts
        $packagesStmt = $db->query("
            SELECT cp.*, COUNT(v.id) as partner_count 
            FROM commission_packages cp
            LEFT JOIN vendors v ON cp.id = v.package_id
            GROUP BY cp.id
            ORDER BY cp.name ASC
        ");
        $allPackages = $packagesStmt->fetchAll();
        
        $selectedPackageId = (int)($_GET['package_id'] ?? ($allPackages[0]['id'] ?? 0));
        
        $selectedPackage = null;
        if ($selectedPackageId > 0) {
            $pkgStmt = $db->prepare("SELECT * FROM commission_packages WHERE id = ?");
            $pkgStmt->execute([$selectedPackageId]);
            $selectedPackage = $pkgStmt->fetch();
        }
        
        // Fetch all products mapped with custom commissions for the selected package (or default fallback)
        $mappedCommissions = [];
        if ($selectedPackageId > 0) {
            $commStmt = $db->prepare("
                SELECT p.id as product_id, p.name as product_name, p.code as product_code, 
                       p.getting_commission, p.selling_commission as default_selling_commission, 
                       pc.selling_commission as custom_selling_commission,
                       pc.status as package_product_status,
                       c.name as cat_name
                FROM products p
                JOIN categories c ON p.category_id = c.id
                LEFT JOIN package_commissions pc ON p.id = pc.product_id AND pc.package_id = ?
                WHERE p.status = 'active'
                ORDER BY c.name ASC, p.name ASC
            ");
            $commStmt->execute([$selectedPackageId]);
            $mappedCommissions = $commStmt->fetchAll();
        }
    }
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
    <title>Superadmin | <?php echo htmlspecialchars($brandingName); ?></title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/jquery.dataTables.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
</head>
<body>

<?php if ($view === 'login'): ?>
    <!-- ADMIN LOGIN -->
    <div class="login-wrap">
        <div class="login-card" style="border-color: var(--accent-pink-glow);">
            <div class="login-logo" style="<?php echo !empty($brandingLogo) ? 'background: none; box-shadow: none; width: auto; height: auto;' : 'background: linear-gradient(135deg, var(--accent-pink), var(--accent-purple)); box-shadow: 0 0 20px var(--accent-pink-glow);'; ?>">
                <?php if (!empty($brandingLogo)): ?>
                    <img src="../<?php echo htmlspecialchars($brandingLogo); ?>" style="max-height: 100px; max-width: 100%; border-radius: 8px;" alt="Logo">
                <?php else: ?>
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                    </svg>
                <?php endif; ?>
            </div>
            <h2 class="login-title" style="font-family: var(--font-heading);"><?php echo htmlspecialchars($brandingName); ?> Admin</h2>
            <p class="login-subtitle">Mediator Core System Administrator Access</p>
            
            <?php if (!empty($errorMsg)): ?>
                <div class="alert alert-danger"><?php echo htmlspecialchars($errorMsg); ?></div>
            <?php endif; ?>
            
            <form action="index.php?view=login" method="POST">
                <input type="hidden" name="action" value="login">
                <div class="form-group">
                    <label class="form-label">Admin Username</label>
                    <input type="text" name="username" class="form-control" placeholder="e.g. admin" required autocomplete="username">
                </div>
                <div class="form-group">
                    <label class="form-label">Password</label>
                    <input type="password" name="password" class="form-control" placeholder="••••••••" required autocomplete="current-password">
                </div>
                <button type="submit" class="btn btn-primary" style="width: 100%; margin-top: 1rem; background: linear-gradient(135deg, var(--accent-pink), var(--accent-purple)); box-shadow: 0 4px 15px var(--accent-pink-glow);">Initialize Access</button>
            </form>
        </div>
    </div>
<?php else: ?>
    <!-- LOGGED IN VIEW -->
    <div class="app-container">
        
        <!-- SIDEBAR -->
        <aside class="sidebar" style="border-right-color: var(--border-color);">
            <div class="brand-section">
                <div class="brand-logo" style="<?php echo !empty($brandingLogo) ? 'background: none;' : 'background: linear-gradient(135deg, var(--accent-pink), var(--accent-purple));'; ?>">
                    <?php if (!empty($brandingLogo)): ?>
                        <img src="../<?php echo htmlspecialchars($brandingLogo); ?>" style="max-height: 38px; max-width: 100%; border-radius: 6px;" alt="Logo">
                    <?php else: ?>
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4" />
                        </svg>
                    <?php endif; ?>
                </div>
                <div class="brand-name"><?php echo htmlspecialchars($brandingName); ?></div>
            </div>
            
            <nav class="nav-menu">
                <a href="index.php?view=dashboard" class="nav-item <?php echo $view === 'dashboard' ? 'active' : ''; ?>">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10" />
                    </svg>
                    Dashboard / Vendors
                </a>
                <a href="index.php?view=commissions" class="nav-item <?php echo $view === 'commissions' ? 'active' : ''; ?>">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z" />
                    </svg>
                    Comm Setup
                </a>
                <a href="index.php?view=packages" class="nav-item <?php echo $view === 'packages' ? 'active' : ''; ?>">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
                    </svg>
                    Packages
                </a>
                <a href="index.php?view=transactions" class="nav-item <?php echo $view === 'transactions' ? 'active' : ''; ?>">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01" />
                    </svg>
                    Global Audit
                </a>
                <a href="index.php?view=apilogs" class="nav-item <?php echo $view === 'apilogs' ? 'active' : ''; ?>">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 9l3 3-3 3m5 0h3M5 20h14a2 2 0 002-2V6a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                    </svg>
                    API Hub
                </a>
                <a href="index.php?view=settings" class="nav-item <?php echo $view === 'settings' ? 'active' : ''; ?>">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z" />
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                    </svg>
                    Upstream API Integration
                </a>
            </nav>
            
            <div class="sidebar-footer">
                <button type="button" class="btn btn-icon" id="theme-toggle-btn" onclick="toggleTheme()" style="border-radius: 50%; width: 34px; height: 34px; border: 1px solid var(--border-color); background: rgba(255, 255, 255, 0.02); color: var(--text-primary); cursor: pointer; display: flex; align-items: center; justify-content: center; margin-right: 0.75rem;" title="Switch Theme">
                    ☀️
                </button>
                <div class="profile-dropdown-wrapper" style="position: relative;">
                    <style>
                    .profile-dropdown-menu {
                        display: none;
                        position: absolute;
                        right: 0;
                        top: 125%;
                        width: 220px;
                        background: rgba(10, 12, 22, 0.96);
                        border: 1px solid var(--border-color);
                        border-radius: 12px;
                        backdrop-filter: var(--glass-blur);
                        box-shadow: 0 10px 30px rgba(0,0,0,0.5);
                        padding: 0.5rem;
                        z-index: 1000;
                        animation: slideDownDropdown 0.2s ease-out;
                    }
                    .profile-dropdown-item {
                        display: flex;
                        align-items: center;
                        gap: 0.5rem;
                        padding: 0.6rem 0.8rem;
                        color: rgba(255, 255, 255, 0.85) !important;
                        text-decoration: none !important;
                        border-radius: 8px;
                        font-size: 0.825rem;
                        font-weight: 500;
                        transition: var(--transition-smooth);
                        border: 1px solid transparent;
                        cursor: pointer;
                    }
                    .profile-dropdown-item:hover {
                        color: #ffffff !important;
                        background: var(--bg-card-hover) !important;
                        border-color: var(--border-color) !important;
                    }
                    @keyframes slideDownDropdown {
                        from { opacity: 0; transform: translateY(-8px); }
                        to { opacity: 1; transform: translateY(0); }
                    }
                    </style>
                    <div class="user-profile-badge" id="profile-badge-btn" onclick="toggleProfileDropdown(event)" style="border: 1px solid rgba(236, 72, 153, 0.15); background: rgba(236, 72, 153, 0.03); cursor: pointer; user-select: none;">
                        <div class="profile-avatar" style="background: linear-gradient(135deg, var(--accent-pink), var(--accent-purple));">A</div>
                        <div class="profile-info">
                            <span class="profile-name" style="display: flex; align-items: center; gap: 0.25rem;">Root Admin <span style="font-size: 0.55rem; opacity: 0.8; vertical-align: middle;">▼</span></span>
                            <span class="profile-role">Supreme Access</span>
                        </div>
                    </div>
                    <!-- Dropdown Menu -->
                    <div class="profile-dropdown-menu" id="profile-dropdown-menu">
                        <a href="index.php?view=billing" class="profile-dropdown-item">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width: 15px; height: 15px; color: var(--accent-cyan);">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z" />
                            </svg>
                            Software Licensing
                        </a>
                        <a href="index.php?view=settings" class="profile-dropdown-item">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width: 15px; height: 15px; color: var(--accent-purple);">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m-2-2a2 2 0 00-2 2m2-2V9m0 8a2 2 0 012-2m-2 2a2 2 0 00-2-2m2 2v-2m-6-10V7a4 4 0 00-8 0v4h8z" />
                            </svg>
                            Change Password
                        </a>
                        <div style="border-top: 1px solid var(--border-color); margin: 0.4rem 0;"></div>
                        <a href="index.php?action=logout" class="profile-dropdown-item" style="color: var(--color-failed) !important;">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width: 15px; height: 15px; color: var(--color-failed);">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1" />
                            </svg>
                            Disconnect
                        </a>
                    </div>
                </div>
            </div>
        </aside>
        
        <!-- MAIN -->
        <main class="main-content">
            
            <!-- HEADER -->
            <header class="top-header">
                <div>
                    <h1 class="page-title">
                        <?php 
                            if ($view === 'dashboard') echo 'System Console & Retail Partners';
                            if ($view === 'commissions') echo 'Global Margin Commissions Setup';
                            if ($view === 'packages') echo 'Vendor Custom Commissions Templates';
                            if ($view === 'transactions') echo 'Universal Audit Log Ledger';
                            if ($view === 'apilogs') echo 'API Communications Hub';
                            if ($view === 'settings') echo 'Upstream Provider Mappings (MRobotics)';
                            if ($view === 'billing') echo 'Software Licensing Ledger';
                        ?>
                    </h1>
                </div>
                <div class="header-actions">
                    <div class="wallet-badge-card" style="<?php echo $totalSoftwareRentDue > 0 ? 'background: rgba(244, 63, 94, 0.1); border-color: rgba(244, 63, 94, 0.25); box-shadow: 0 0 15px rgba(244, 63, 94, 0.05);' : 'background: rgba(16, 185, 129, 0.1); border-color: rgba(16, 185, 129, 0.25); box-shadow: 0 0 15px rgba(16, 185, 129, 0.05);'; ?>">
                        <span class="wallet-badge-label" style="<?php echo $totalSoftwareRentDue > 0 ? 'color: var(--color-failed);' : 'color: var(--color-success);'; ?>">Software Rent Due</span>
                        <span class="wallet-badge-value" style="<?php echo $totalSoftwareRentDue > 0 ? 'color: var(--color-failed);' : 'color: var(--color-success);'; ?>">₹<?php echo number_format($totalSoftwareRentDue, 2); ?></span>
                    </div>
                </div>
            </header>
            
            <!-- SOFTWARE LICENSING ALERTS -->
            <?php if ($isApiSuspended && $suspensionReason): ?>
                <div class="alert alert-danger" style="background: rgba(244, 63, 94, 0.15); color: #f43f5e; border: 1px solid rgba(244, 63, 94, 0.35); padding: 1rem; border-radius: 12px; margin-bottom: 1.5rem; display: flex; align-items: center; gap: 0.75rem; font-weight: 600;">
                    <span style="font-size: 1.5rem; line-height: 1;">❌</span>
                    <div>
                        <div style="font-size: 0.95rem; margin-bottom: 0.15rem; color: #f43f5e;">API SUSPENDED BY PROVIDER</div>
                        <div style="font-size: 0.85rem; font-weight: 500; opacity: 0.9; color: var(--text-primary);">
                            Licensing fee of ₹<?php echo number_format($suspensionReason['calculated_charge'], 2); ?> for the month of <?php echo date('F Y', strtotime($suspensionReason['billing_month'] . '-01')); ?> is unpaid. Settle outstanding fees to restore API services.
                        </div>
                    </div>
                </div>
            <?php elseif ($upcomingBill): ?>
                <div class="alert alert-warning" style="background: rgba(245, 158, 11, 0.15); color: #f59e0b; border: 1px solid rgba(245, 158, 11, 0.35); padding: 1rem; border-radius: 12px; margin-bottom: 1.5rem; display: flex; align-items: center; gap: 0.75rem; font-weight: 600;">
                    <span style="font-size: 1.5rem; line-height: 1;">⚠️</span>
                    <div>
                        <div style="font-size: 0.95rem; margin-bottom: 0.15rem; color: #f59e0b;">SOFTWARE LICENSE CHARGE DUE SOON</div>
                        <div style="font-size: 0.85rem; font-weight: 500; opacity: 0.9; color: var(--text-primary);">
                            Licensing fee of ₹<?php echo number_format($upcomingBill['calculated_charge'], 2); ?> for the month of <?php echo date('F Y', strtotime($upcomingBill['billing_month'] . '-01')); ?> is due by <?php echo date('d-M-Y', strtotime($upcomingBill['extended_date'] ?? $upcomingBill['due_date'])); ?>. Settle to avoid API suspension.
                        </div>
                    </div>
                </div>
            <?php endif; ?>
            
            <!-- NOTIFICATIONS -->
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
            
            <!-- VIEWS -->
            <?php if ($view === 'dashboard'): ?>
                <!-- STATS CARD ROW -->
                <div class="stats-grid">
                    <div class="stat-card" style="border-color: var(--border-color);">
                        <div class="stat-icon" style="color: var(--accent-cyan);">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z" />
                            </svg>
                        </div>
                        <div class="stat-label">Total Outstandings (Capital)</div>
                        <div class="stat-val">₹<?php echo number_format($totalCapital, 2); ?></div>
                        <div class="stat-trend trend-up">Held inside vendor wallets</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon" style="color: var(--accent-pink);">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                            </svg>
                        </div>
                        <div class="stat-label">Admin Net Revenue (Profit)</div>
                        <div class="stat-val" style="color: var(--color-success);">₹<?php echo number_format($totalProfit, 2); ?></div>
                        <div class="stat-trend trend-up">Earned via commission splits</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon" style="color: var(--color-success);">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                            </svg>
                        </div>
                        <div class="stat-label">System Succ. Recharges</div>
                        <div class="stat-val"><?php echo $successTxCount; ?></div>
                        <div class="stat-trend trend-up">Double-locked verified</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon" style="color: var(--accent-purple);">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z" />
                            </svg>
                        </div>
                        <div class="stat-label">Registered Vendors</div>
                        <div class="stat-val"><?php echo $vendorCount; ?></div>
                        <div class="stat-trend trend-up">Online distributors active</div>
                    </div>
                </div>
                
                <!-- WORKING PANEL -->
                <div class="dashboard-layout" style="grid-template-columns: 1fr;">
                    
                    <!-- VENDORS GRID LIST -->
                    <div class="glass-panel" style="margin-bottom: 0;">
                        <div class="panel-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
                            <h3 class="panel-title" style="margin: 0; display: flex; align-items: center; gap: 0.5rem;">
                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width: 20px;">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z" />
                                </svg>
                                Active Vendor Partnerships
                            </h3>
                            <button onclick="openOnboardModal()" class="btn btn-cyan" style="padding: 0.45rem 1rem; font-size: 0.8rem; display: flex; align-items: center; gap: 0.35rem; height: 38px;">
                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width: 14px; height: 14px;">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v3m0 0v3m0-3h3m-3 0H9m12 0a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                Onboard New Vendor
                            </button>
                        </div>
                        <div class="table-responsive">
                            <table class="custom-table" id="vendors-table">
                                <thead>
                                    <tr>
                                        <th>Company Name</th>
                                        <th>Username</th>
                                        <th>Wallet Balance</th>
                                        <th>Commission Package</th>
                                        <th>API Secret Key</th>
                                        <th>Status</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($vendorsList as $v): ?>
                                            <tr>
                                                <td style="font-weight: 700; display: flex; align-items: center; gap: 0.5rem;">
                                                    <?php if (!empty($v['logo'])): ?>
                                                        <img src="../<?php echo htmlspecialchars($v['logo']); ?>" style="max-height: 24px; max-width: 24px; border-radius: 4px; border: 1px solid var(--border-color);" alt="Logo">
                                                    <?php endif; ?>
                                                    <?php echo htmlspecialchars($v['company_name']); ?>
                                                </td>
                                                <td><code><?php echo htmlspecialchars($v['username']); ?></code></td>
                                                <td style="font-size: 1.05rem; font-weight: 800; color: var(--accent-cyan);">₹<?php echo number_format($v['wallet_balance'], 2); ?></td>
                                                <td style="font-weight: 600; color: var(--accent-pink);">
                                                    <?php echo $v['package_name'] ? htmlspecialchars($v['package_name']) : '<span style="color:var(--text-muted); font-weight:500;">Default (Product Rates)</span>'; ?>
                                                </td>
                                                <td style="font-family: monospace; font-size: 0.75rem; color: var(--text-muted);">
                                                    <?php echo substr($v['api_token'], 0, 10); ?>... 
                                                    <button class="btn btn-icon" style="width: 24px; height: 24px; border:none; background:none; vertical-align: middle; cursor: pointer; color: var(--accent-purple);" onclick="openTokenModal('<?php echo addslashes(htmlspecialchars($v['company_name'])); ?>', '<?php echo $v['api_token']; ?>')" title="Show token & endpoint">👁️</button>
                                                </td>
                                                <td>
                                                    <?php if ($v['status'] === 'active'): ?>
                                                        <span class="badge badge-success">Active</span>
                                                    <?php else: ?>
                                                        <span class="badge badge-failed">Deactivated</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <div style="display: flex; gap: 0.5rem; flex-wrap: wrap;">
                                                        <button class="btn btn-cyan" style="padding: 0.35rem 0.75rem; font-size: 0.75rem;" onclick="openFundModal(<?php echo $v['id']; ?>, '<?php echo htmlspecialchars($v['company_name']); ?>')">Fund Wallet</button>
                                                        <button class="btn btn-primary" style="padding: 0.35rem 0.75rem; font-size: 0.75rem; background: linear-gradient(135deg, var(--accent-pink), var(--accent-purple)); border:none;" onclick="openPackageModal(<?php echo $v['id']; ?>, '<?php echo htmlspecialchars($v['company_name']); ?>', '<?php echo $v['package_id'] ?? ''; ?>')">Set Package</button>
                                                        <button class="btn btn-cyan" style="padding: 0.35rem 0.75rem; font-size: 0.75rem; background: #8b5cf6; border: none;" onclick="openEditVendorModal(<?php echo $v['id']; ?>, '<?php echo htmlspecialchars(addslashes($v['company_name'])); ?>', '<?php echo htmlspecialchars(addslashes($v['username'])); ?>')">Edit Profile</button>
                                                        <a href="index.php?action=toggle_vendor&vendor_id=<?php echo $v['id']; ?>&current=<?php echo $v['status']; ?>" class="btn <?php echo $v['status'] === 'active' ? 'btn-danger' : 'btn-primary'; ?>" style="padding: 0.35rem 0.75rem; font-size: 0.75rem;">
                                                            <?php echo $v['status'] === 'active' ? 'Disable' : 'Enable'; ?>
                                                        </a>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    
                </div>
                
                <!-- FUND WALLET MODAL -->
                <div class="modal-overlay" id="fund-modal">
                    <div class="modal-content">
                        <h3 class="modal-title">Adjust Wallet Balance</h3>
                        <form action="index.php?view=dashboard" method="POST">
                            <input type="hidden" name="action" value="fund_wallet">
                            <input type="hidden" name="vendor_id" id="fund-vendor-id">
                            
                            <div class="form-group">
                                <label class="form-label">Partner Vendor Account</label>
                                <input type="text" id="fund-vendor-name" class="form-control" readonly style="background: rgba(0,0,0,0.1);">
                            </div>
                            
                            <div class="grid-cols-2">
                                <div class="form-group">
                                    <label class="form-label">Operation Type</label>
                                    <select name="type" class="form-control">
                                        <option value="Credit">Credit (Add Funds)</option>
                                        <option value="Debit">Debit (Deduct Funds)</option>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label class="form-label">Amount (₹)</label>
                                    <input type="number" step="0.01" min="0.01" name="amount" class="form-control" placeholder="1000.00" required>
                                </div>
                            </div>
                            
                            <div class="form-group">
                                <label class="form-label">Transaction Remarks (Ledger Context)</label>
                                <input type="text" name="remarks" class="form-control" placeholder="e.g. Received via Bank Transfer / Cash Settlement">
                            </div>
                            
                            <div class="modal-footer">
                                <button type="button" class="btn" onclick="closeFundModal()">Cancel</button>
                                <button type="submit" class="btn btn-cyan">Execute Wallet Change</button>
                            </div>
                        </form>
                    </div>
                </div>
                
                <!-- API TOKEN & ENDPOINT MODAL -->
                <div class="modal-overlay" id="token-modal">
                    <div class="modal-content" style="max-width: 550px;">
                        <h3 class="modal-title">Vendor Integration Credentials</h3>
                        
                        <div class="form-group">
                            <label class="form-label">Vendor Partner</label>
                            <input type="text" id="token-vendor-name" class="form-control" readonly style="background: rgba(0,0,0,0.15); font-weight: 700;">
                        </div>
                        
                        <div class="form-group">
                            <label class="form-label">Secret API Access Token</label>
                            <div class="token-copy-group">
                                <input type="password" id="token-api-token" class="form-control" readonly style="font-family: monospace;">
                                <button type="button" class="btn btn-icon" id="token-reveal-btn" onclick="toggleTokenModalReveal()" title="Toggle View" style="width:38px; height:38px;">👁️</button>
                                <button type="button" class="btn btn-primary" onclick="copyTokenModalValue('token-api-token')">Copy Token</button>
                            </div>
                        </div>
                        
                        <div class="form-group">
                            <label class="form-label">Vendor API Gateway Endpoint URL</label>
                            <div class="token-copy-group">
                                <input type="text" id="token-api-url" class="form-control" readonly style="font-family: monospace; font-size: 0.8rem; color: var(--accent-cyan);">
                                <button type="button" class="btn btn-cyan" onclick="copyTokenModalValue('token-api-url')">Copy URL</button>
                            </div>
                        </div>
                        
                        <div class="modal-footer">
                            <button type="button" class="btn btn-cyan" onclick="closeTokenModal()" style="width: 100%;">Close Credentials Viewer</button>
                        </div>
                    </div>
                </div>
                
                <!-- SET COMMISSION PACKAGE MODAL -->
                <div class="modal-overlay" id="package-modal">
                    <div class="modal-content" style="max-width: 450px;">
                        <h3 class="modal-title">Map Commission Template</h3>
                        <form action="index.php?view=dashboard" method="POST">
                            <input type="hidden" name="action" value="update_vendor_package">
                            <input type="hidden" name="vendor_id" id="package-vendor-id">
                            
                            <div class="form-group">
                                <label class="form-label">Partner Vendor Account</label>
                                <input type="text" id="package-vendor-name" class="form-control" readonly style="background: rgba(0,0,0,0.15); font-weight: 700;">
                            </div>
                            
                            <div class="form-group">
                                <label class="form-label">Commission Package Template</label>
                                <select name="package_id" id="package-select-field" class="form-control" required>
                                    <option value="NULL">Default Commission (Product Rates)</option>
                                    <?php foreach ($allPackages as $pkg): ?>
                                        <option value="<?php echo $pkg['id']; ?>"><?php echo htmlspecialchars($pkg['name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <span style="font-size: 0.75rem; color: var(--text-muted); margin-top: 0.5rem; display: block;">Assigning a package template applies tailored rates instantly. De-assigning falls back to global product commissions.</span>
                            </div>
                            
                            <div class="modal-footer" style="margin-top: 1.5rem;">
                                <button type="button" class="btn" onclick="closePackageModal()">Cancel</button>
                                <button type="submit" class="btn btn-cyan">Update Package Assignment</button>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- EDIT VENDOR MODAL -->
                <div class="modal-overlay" id="edit-vendor-modal">
                    <div class="modal-content" style="max-width: 450px;">
                        <h3 class="modal-title">Edit Vendor Profile</h3>
                        <form action="index.php?view=dashboard" method="POST" enctype="multipart/form-data">
                            <input type="hidden" name="action" value="update_vendor_profile">
                            <input type="hidden" name="vendor_id" id="edit-vendor-id">
                            
                            <div class="form-group">
                                <label class="form-label">Company Name</label>
                                <input type="text" name="company_name" id="edit-vendor-company-name" class="form-control" required>
                            </div>

                            <div class="form-group">
                                <label class="form-label">Username (API Username)</label>
                                <input type="text" name="username" id="edit-vendor-username" class="form-control" required autocomplete="username">
                            </div>

                            <div class="form-group">
                                <label class="form-label">Reset Password</label>
                                <input type="password" name="password" class="form-control" placeholder="Enter new password to reset (leave blank to keep current)" autocomplete="new-password">
                            </div>

                            <div class="form-group">
                                <label class="form-label">Update Logo (Image)</label>
                                <input type="file" name="vendor_logo" class="form-control" accept="image/*">
                                <span style="font-size: 0.75rem; color: var(--text-muted); margin-top: 0.25rem; display: block;">Upload a new logo to overwrite the current vendor logo.</span>
                            </div>
                            
                            <div class="modal-footer" style="margin-top: 1.5rem;">
                                <button type="button" class="btn" onclick="closeEditVendorModal()">Cancel</button>
                                <button type="submit" class="btn btn-cyan">Save Profile Changes</button>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- PARTNERSHIP ONBOARDING MODAL -->
                <div class="modal-overlay" id="onboard-modal">
                    <div class="modal-content" style="max-width: 500px;">
                        <div class="panel-header" style="margin-bottom: 1.25rem; border-bottom: none; padding-bottom: 0;">
                            <h3 class="modal-title" style="margin: 0; display: flex; align-items: center; gap: 0.5rem;">
                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width: 20px;">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z" />
                                </svg>
                                Onboard New Vendor Partner
                            </h3>
                            <button type="button" onclick="closeOnboardModal()" style="background: none; border: none; color: var(--text-secondary); cursor: pointer; font-size: 1.5rem; font-weight: bold; line-height: 1;" title="Close Modal">&times;</button>
                        </div>
                        
                        <form action="index.php?view=dashboard" method="POST" enctype="multipart/form-data">
                            <input type="hidden" name="action" value="create_vendor">
                            
                            <div class="form-group">
                                <label class="form-label">Company Name</label>
                                <input type="text" name="company_name" class="form-control" placeholder="e.g. Jio Recharge Hub Ltd" required>
                            </div>
                            
                            <div class="form-group">
                                <label class="form-label">Username (API Username)</label>
                                <input type="text" name="username" class="form-control" placeholder="e.g. jiohub101" required autocomplete="username">
                            </div>
                            
                            <div class="form-group">
                                <label class="form-label">Security Access Password</label>
                                <input type="password" name="password" class="form-control" placeholder="Create secure access key" required autocomplete="new-password">
                            </div>
                            
                            <div class="grid-cols-2">
                                <div class="form-group">
                                    <label class="form-label">Initial Wallet Deposit (₹)</label>
                                    <input type="number" step="0.01" name="initial_balance" class="form-control" placeholder="0.00" value="0.00">
                                </div>
                                
                                <div class="form-group">
                                    <label class="form-label">Commission Package Template</label>
                                    <select name="package_id" class="form-control">
                                        <option value="">Default Commission (Product Rates)</option>
                                        <?php foreach ($allPackages as $pkg): ?>
                                            <option value="<?php echo $pkg['id']; ?>"><?php echo htmlspecialchars($pkg['name']); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>

                            <div class="form-group">
                                <label class="form-label">Vendor Logo (Image)</label>
                                <input type="file" name="vendor_logo" class="form-control" accept="image/*">
                                <span style="font-size: 0.75rem; color: var(--text-muted); margin-top: 0.25rem; display: block;">Upload the logo for this vendor.</span>
                            </div>
                            
                            <div class="modal-footer" style="margin-top: 1.5rem;">
                                <button type="button" class="btn" onclick="closeOnboardModal()">Cancel</button>
                                <button type="submit" class="btn btn-cyan">Deploy Partnership Account</button>
                            </div>
                        </form>
                    </div>
                </div>
                
                <script>
                function openPackageModal(vendorId, vendorName, currentPackageId) {
                    document.getElementById('package-vendor-id').value = vendorId;
                    document.getElementById('package-vendor-name').value = vendorName;
                    
                    const select = document.getElementById('package-select-field');
                    if (currentPackageId === '') {
                        select.value = 'NULL';
                    } else {
                        select.value = currentPackageId;
                    }
                    
                    document.getElementById('package-modal').classList.add('active');
                }
                function closePackageModal() {
                    document.getElementById('package-modal').classList.remove('active');
                }

                function openEditVendorModal(id, companyName, username) {
                    document.getElementById('edit-vendor-id').value = id;
                    document.getElementById('edit-vendor-company-name').value = companyName;
                    document.getElementById('edit-vendor-username').value = username;
                    document.getElementById('edit-vendor-modal').classList.add('active');
                }
                function closeEditVendorModal() {
                    document.getElementById('edit-vendor-modal').classList.remove('active');
                }

                function openOnboardModal() {
                    document.getElementById('onboard-modal').classList.add('active');
                }
                function closeOnboardModal() {
                    document.getElementById('onboard-modal').classList.remove('active');
                }
                
                function openFundModal(vendorId, vendorName) {
                    document.getElementById('fund-vendor-id').value = vendorId;
                    document.getElementById('fund-vendor-name').value = vendorName;
                    document.getElementById('fund-modal').classList.add('active');
                }
                function closeFundModal() {
                    document.getElementById('fund-modal').classList.remove('active');
                }
                
                // Global theme toggle controls have been moved to the bottom global unconditional script block so they are accessible on all menu views.
                
                function openTokenModal(vendorName, apiToken) {
                    document.getElementById('token-vendor-name').value = vendorName;
                    document.getElementById('token-api-token').value = apiToken;
                    document.getElementById('token-api-token').type = 'password';
                    document.getElementById('token-reveal-btn').innerText = '👁️';
                    
                    // Dynamically build the vendor's API endpoint URL based on current domain/host
                    const currentPath = window.location.pathname;
                    const endpoint = window.location.origin + currentPath.substring(0, currentPath.lastIndexOf('/admin')) + '/api/recharge.php';
                    document.getElementById('token-api-url').value = endpoint;
                    
                    document.getElementById('token-modal').classList.add('active');
                }
                
                function closeTokenModal() {
                    document.getElementById('token-modal').classList.remove('active');
                }
                
                function toggleTokenModalReveal() {
                    const tokenField = document.getElementById('token-api-token');
                    const revealBtn = document.getElementById('token-reveal-btn');
                    if (tokenField.type === 'password') {
                        tokenField.type = 'text';
                        revealBtn.innerText = '🙈';
                    } else {
                        tokenField.type = 'password';
                        revealBtn.innerText = '👁️';
                    }
                }
                
                function copyTokenModalValue(fieldId) {
                    const inputField = document.getElementById(fieldId);
                    const originalType = inputField.type;
                    
                    // Temporarily change type to text if it's password to copy successfully
                    if (originalType === 'password') {
                        inputField.type = 'text';
                    }
                    
                    inputField.select();
                    document.execCommand('copy');
                    
                    // Restore type
                    inputField.type = originalType;
                    
                    Swal.fire({
                        icon: 'success',
                        title: 'Copied!',
                        text: 'Credential has been copied to your clipboard successfully.',
                        background: '#0a0c16',
                        color: '#f8fafc',
                        confirmButtonColor: '#06b6d4'
                    });
                }

                $(document).ready(function() {
                    if ($('#vendors-table').length > 0) {
                        $('#vendors-table').DataTable({
                            "order": [], // Preserves original DB order (v.id DESC)
                            "pageLength": 10,
                            "lengthMenu": [5, 10, 25, 50, 100],
                            "dom": '<"row"<"col-md-6"l><"col-md-6"f>>rt<"row"<"col-md-6"i><"col-md-6"p>>',
                            "language": {
                                "search": "Search Vendors:",
                                "lengthMenu": "Show _MENU_ vendors",
                                "info": "Showing _START_ to _END_ of _TOTAL_ partners",
                                "emptyTable": "No vendors registered in database yet. Create one to begin!",
                                "paginate": { "first": "«", "previous": "‹", "next": "›", "last": "»" }
                            },
                            "columnDefs": [
                                { "orderable": false, "targets": [4, 6] },
                                { "searchable": false, "targets": [6] }
                            ]
                        });
                    }
                });
                </script>
                
            <?php elseif ($view === 'commissions'): ?>
                <!-- PRODUCT COMMISSIONS LIST -->
                <div class="glass-panel">
                    <div class="panel-header" style="margin-bottom: 1.25rem; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
                        <h3 class="panel-title">Product Commissions Matrix & Upstream Mappings</h3>
                        <button onclick="openProductModal()" class="btn btn-cyan" style="padding: 0.45rem 1rem; font-size: 0.8rem; display: flex; align-items: center; gap: 0.35rem; height: 38px;">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width: 14px; height: 14px;">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                            </svg>
                            Add New Operator Product
                        </button>
                    </div>
                    <div class="table-responsive">
                        <table class="custom-table">
                            <thead>
                                <tr>
                                    <th>Category</th>
                                    <th>Product Name</th>
                                    <th>API Route Code</th>
                                    <th style="text-align: center;">Mrobotics Company ID</th>
                                    <th style="text-align: center;">Getting Commission (%)</th>
                                    <th style="text-align: center;">Selling Commission (%)</th>
                                    <th style="text-align: center;">Admin Margin (%)</th>
                                    <th style="text-align: center;">Status</th>
                                    <th>Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($allProducts as $p): ?>
                                    <?php 
                                        $getting = (float)$p['getting_commission'];
                                        $selling = (float)$p['selling_commission'];
                                        $margin = $getting - $selling;
                                    ?>
                                    <tr>
                                        <td><span class="badge badge-outline"><?php echo htmlspecialchars($p['cat_name']); ?></span></td>
                                        <td style="font-weight: 700;"><?php echo htmlspecialchars($p['name']); ?></td>
                                        <td><code style="color: var(--accent-cyan); font-weight: 700; background:none; border:none; padding:0;"><?php echo $p['code']; ?></code></td>
                                        
                                        <!-- Form context edit -->
                                        <form action="index.php?view=commissions" method="POST">
                                            <input type="hidden" name="action" value="update_commission">
                                            <input type="hidden" name="product_id" value="<?php echo $p['id']; ?>">
                                            <td>
                                                <input type="number" name="company_id" class="form-control" value="<?php echo (int)($p['company_id'] ?? 1); ?>" style="width: 80px; text-align: center; padding: 0.4rem; margin: 0 auto;" required>
                                            </td>
                                            <td>
                                                <input type="number" step="0.01" min="0" max="100" name="getting_commission" class="form-control" value="<?php echo $getting; ?>" style="width: 80px; text-align: center; padding: 0.4rem; margin: 0 auto;">
                                            </td>
                                            <td>
                                                <input type="number" step="0.01" min="0" max="100" name="selling_commission" class="form-control" value="<?php echo $selling; ?>" style="width: 80px; text-align: center; padding: 0.4rem; margin: 0 auto;">
                                            </td>
                                            <td style="font-size: 1.05rem; font-weight: 800; text-align: center; <?php echo $margin >= 0 ? 'color: var(--color-success);' : 'color: var(--color-failed);'; ?>">
                                                <?php echo number_format($margin, 2); ?>%
                                            </td>
                                            <td style="text-align: center;">
                                                <?php if (($p['status'] ?? 'active') === 'active'): ?>
                                                    <span class="badge badge-success">Active</span>
                                                <?php else: ?>
                                                    <span class="badge badge-failed">Disabled</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <div style="display: flex; gap: 0.35rem; align-items: center;">
                                                    <button type="submit" class="btn btn-cyan" style="padding: 0.4rem 0.65rem; font-size: 0.75rem; white-space: nowrap;">Save</button>
                                                    <a href="index.php?view=commissions&action=toggle_product&product_id=<?php echo $p['id']; ?>&current=<?php echo $p['status'] ?? 'active'; ?>" class="btn <?php echo ($p['status'] ?? 'active') === 'active' ? 'btn-danger' : 'btn-primary'; ?>" style="padding: 0.4rem 0.65rem; font-size: 0.75rem; white-space: nowrap;">
                                                        <?php echo ($p['status'] ?? 'active') === 'active' ? 'Disable' : 'Enable'; ?>
                                                    </a>
                                                </div>
                                            </td>
                                        </form>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- ONBOARD OPERATOR PRODUCT MODAL -->
                <div class="modal-overlay" id="product-modal">
                    <div class="modal-content" style="max-width: 500px;">
                        <div class="panel-header" style="margin-bottom: 1.25rem;">
                            <h3 class="panel-title" style="margin: 0; display: flex; align-items: center; gap: 0.5rem;">
                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width: 20px;">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v3m0 0v3m0-3h3m-3 0H9m12 0a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                Onboard New Operator Product
                            </h3>
                            <button type="button" onclick="closeProductModal()" style="background: none; border: none; color: var(--text-secondary); cursor: pointer; font-size: 1.5rem; font-weight: bold; line-height: 1;" title="Close Modal">&times;</button>
                        </div>
                        <form action="index.php?view=commissions" method="POST">
                            <input type="hidden" name="action" value="create_product">
                            
                            <div class="form-group">
                                <label class="form-label">Product/Operator Name</label>
                                <input type="text" name="name" class="form-control" placeholder="e.g. Jio Special STV" required>
                            </div>
                            
                            <div class="form-group">
                                <label class="form-label">Unique Route Code</label>
                                <input type="text" name="code" class="form-control" placeholder="e.g. JIO_STV" required style="text-transform: uppercase;">
                            </div>
                            
                            <div class="form-group">
                                <label class="form-label">Category</label>
                                <select name="category_id" class="form-control" required>
                                    <option value="" disabled selected>Select Category</option>
                                    <?php foreach ($allCategories as $cat): ?>
                                        <option value="<?php echo $cat['id']; ?>"><?php echo htmlspecialchars($cat['name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <div class="form-group">
                                <label class="form-label">Mrobotics Company ID</label>
                                <input type="number" name="company_id" class="form-control" placeholder="e.g. 5" value="1" required>
                            </div>
                            
                            <div class="grid-cols-2">
                                <div class="form-group">
                                    <label class="form-label">Getting Comm (%)</label>
                                    <input type="number" step="0.01" min="0" max="100" name="getting_commission" class="form-control" placeholder="0.00" value="0.00">
                                </div>
                                <div class="form-group">
                                    <label class="form-label">Selling Comm (%)</label>
                                    <input type="number" step="0.01" min="0" max="100" name="selling_commission" class="form-control" placeholder="0.00" value="0.00">
                                </div>
                            </div>
                            
                            <div class="modal-footer" style="margin-top: 1.5rem;">
                                <button type="button" class="btn" onclick="closeProductModal()">Cancel</button>
                                <button type="submit" class="btn btn-cyan">Onboard Operator Product</button>
                            </div>
                        </form>
                    </div>
                </div>

                <script>
                function openProductModal() {
                    document.getElementById('product-modal').classList.add('active');
                }
                function closeProductModal() {
                    document.getElementById('product-modal').classList.remove('active');
                }
                </script>
                
            <?php elseif ($view === 'transactions'): ?>
                <!-- SYSTEM OPERATIONS AUDIT -->
                <div class="glass-panel">
                    <div class="panel-header" style="margin-bottom: 1.25rem; flex-wrap: wrap; gap: 1rem; display: flex; justify-content: space-between; align-items: center;">
                        <h3 class="panel-title" style="margin: 0;">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width:20px;">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2" />
                            </svg>
                            Universal Transaction Audit Logs
                        </h3>
                        
                        <!-- Date Range and Vendor Filters -->
                        <div style="display: flex; align-items: center; gap: 1rem; flex-wrap: nowrap;">
                            <form method="GET" action="index.php" style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: nowrap; margin: 0;">
                                <input type="hidden" name="view" value="transactions">
                                
                                <label style="font-size:0.78rem; font-weight:600; color:var(--text-secondary); white-space:nowrap;">From:</label>
                                <input type="date" name="start_date" class="form-control" value="<?php echo htmlspecialchars($startDate); ?>" style="width:135px; padding:0.4rem 0.8rem; font-size:0.8rem; height:auto; background: var(--bg-dark); border: 1px solid var(--border-color); color: var(--text-primary); border-radius: 6px;">
                                
                                <label style="font-size:0.78rem; font-weight:600; color:var(--text-secondary); white-space:nowrap;">To:</label>
                                <input type="date" name="end_date" class="form-control" value="<?php echo htmlspecialchars($endDate); ?>" style="width:135px; padding:0.4rem 0.8rem; font-size:0.8rem; height:auto; background: var(--bg-dark); border: 1px solid var(--border-color); color: var(--text-primary); border-radius: 6px;">
                                
                                <button type="submit" class="btn btn-primary" style="padding:0.4rem 1rem; font-size:0.78rem; height:36px; background: linear-gradient(135deg, var(--accent-pink), var(--accent-purple)); border:none; display:flex; align-items:center; gap:0.3rem;">
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width:14px; height:14px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                                    Filter
                                </button>
                            </form>
                            
                            <div style="width:1px; height:24px; background:var(--border-color);"></div>

                            <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: nowrap;">
                                <label style="font-size:0.78rem; font-weight:600; color:var(--text-secondary); white-space:nowrap;">Vendor:</label>
                                <select id="audit-vendor-filter" onchange="applyAuditVendorFilter()" class="form-control" style="min-width:180px; max-width:250px; padding:0.4rem 0.8rem; font-size:0.8rem; height:auto; background: var(--bg-dark); border: 1px solid var(--border-color); color: var(--text-primary); border-radius: 6px;">
                                    <option value="">— All Vendors —</option>
                                    <?php foreach ($auditVendors as $av): ?>
                                        <option value="<?php echo htmlspecialchars($av['company_name']); ?>"><?php echo htmlspecialchars($av['company_name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button onclick="resetAuditFilter()" class="btn btn-cyan" style="padding:0.4rem 0.9rem; font-size:0.78rem; display:flex; align-items:center; gap:0.3rem; height:36px; white-space: nowrap;">
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width:13px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 1121.21 8H18.25"/></svg>
                                    Reset
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Summary Totals Bar -->
                    <div style="background: rgba(139,92,246,0.04); border: 1px dashed rgba(139,92,246,0.25); padding: 1rem 1.5rem; border-radius: 12px; margin-bottom: 1.25rem; display: flex; justify-content: flex-end; gap: 2rem; align-items: center; flex-wrap: wrap;" id="audit-summary-bar">
                        <!-- Net Recharge -->
                        <div style="display:flex; flex-direction:column; align-items:flex-end;">
                            <span style="font-size:0.72rem; color:var(--text-secondary); text-transform:uppercase; font-weight:600; letter-spacing:0.5px;">Net Recharge Volume</span>
                            <span id="audit-total-recharge" style="font-family:var(--font-heading); font-size:1.3rem; font-weight:800; color:var(--text-primary);">&#8377;0.00</span>
                        </div>
                        <div style="width:1px; height:30px; background:var(--border-color);"></div>
                        <!-- Refunded Amount (separate) -->
                        <div style="display:flex; flex-direction:column; align-items:flex-end;">
                            <span style="font-size:0.72rem; color:var(--color-failed); text-transform:uppercase; font-weight:600; letter-spacing:0.5px;">&#9194; Refunded Amount</span>
                            <span id="audit-total-refunded" style="font-family:var(--font-heading); font-size:1.3rem; font-weight:800; color:var(--color-failed);">&#8377;0.00</span>
                        </div>
                        <div style="width:1px; height:30px; background:var(--border-color);"></div>
                        <!-- Admin Net Profit -->
                        <div style="display:flex; flex-direction:column; align-items:flex-end;">
                            <span style="font-size:0.72rem; color:var(--color-success); text-transform:uppercase; font-weight:600; letter-spacing:0.5px;">Admin Net Profit</span>
                            <span id="audit-total-profit" style="font-family:var(--font-heading); font-size:1.3rem; font-weight:800; color:var(--color-success);">&#8377;0.00</span>
                        </div>
                        <div style="width:1px; height:30px; background:var(--border-color);"></div>
                        <!-- Vendor Commission -->
                        <div style="display:flex; flex-direction:column; align-items:flex-end;">
                            <span style="font-size:0.72rem; color:var(--accent-cyan); text-transform:uppercase; font-weight:600; letter-spacing:0.5px;">Vendor Commission</span>
                            <span id="audit-total-comm" style="font-family:var(--font-heading); font-size:1.3rem; font-weight:800; color:var(--accent-cyan);">&#8377;0.00</span>
                        </div>
                    </div>

                    <div class="table-responsive">
                        <table class="custom-table" id="audit-tx-table" style="font-size: 0.8rem;">
                            <thead>
                                <tr>
                                    <th>Timestamp</th>
                                    <th>Ref ID</th>
                                    <th>Vendor</th>
                                    <th>Operator Product</th>
                                    <th>Subscriber</th>
                                    <th style="text-align:right;">Face Val</th>
                                    <th style="text-align:right;">Deducted</th>
                                    <th style="text-align:right;">Vendor Comm</th>
                                    <th style="text-align:right;">Admin Profit</th>
                                    <th>Status</th>
                                    <th>Upstream ID</th>
                                    <th>Logs</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($allTransactions as $t): ?>
                                        <tr data-vendor="<?php echo htmlspecialchars($t['company_name']); ?>" data-status="<?php echo htmlspecialchars($t['status']); ?>">
                                            <td style="white-space: nowrap; font-size:0.77rem;"><?php echo date('d M Y H:i', strtotime($t['created_at'])); ?></td>
                                            <td style="font-family: monospace; font-weight: 700; color: var(--accent-cyan); font-size:0.73rem;"><?php echo $t['system_txid']; ?></td>
                                            <td style="font-weight: 600;"><?php echo htmlspecialchars($t['company_name']); ?></td>
                                            <td><?php echo htmlspecialchars($t['product_name']); ?></td>
                                            <td style="font-weight: 700; font-family:monospace;"><?php echo htmlspecialchars($t['recharge_number']); ?></td>
                                            <td style="text-align:right; font-weight:700;" data-face="<?php echo (float)$t['requested_amount']; ?>">₹<?php echo number_format($t['requested_amount'], 2); ?></td>
                                            <td style="text-align:right;">₹<?php echo number_format($t['deducted_amount'], 2); ?></td>
                                            <td style="text-align:right;" class="txt-success" data-vcomm="<?php echo (float)$t['commission_paid_to_vendor']; ?>">₹<?php echo number_format($t['commission_paid_to_vendor'], 2); ?></td>
                                            <td style="text-align:right; font-weight:700; color:var(--color-success);" data-profit="<?php echo (float)$t['admin_commission_earned']; ?>">₹<?php echo number_format($t['admin_commission_earned'], 2); ?></td>
                                            <td>
                                                <?php if ($t['status'] === 'Success'): ?>
                                                    <span class="badge badge-success">Success</span>
                                                <?php elseif ($t['status'] === 'Refunded'): ?>
                                                    <span class="badge badge-failed">Refunded</span>
                                                <?php elseif ($t['status'] === 'Failed'): ?>
                                                    <span class="badge badge-failed">Failed</span>
                                                <?php else: ?>
                                                    <span class="badge badge-pending">Pending</span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="font-family: monospace; font-size: 0.72rem;"><?php echo $t['upstream_txid'] ?: 'N/A'; ?></td>
                                            <td>
                                                <button class="btn btn-icon" style="width:28px;height:28px;padding:0;font-size:0.7rem;border:1px solid var(--border-color);" title="View Raw Response" onclick="showAuditJson(<?php echo htmlspecialchars(json_encode($t['response_json'] ?? ''), ENT_QUOTES); ?>)">JSON</button>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <script>
                var auditTable = null;

                $(document).ready(function() {
                    if ($('#audit-tx-table').length > 0) {
                        auditTable = $('#audit-tx-table').DataTable({
                            "order": [[0, "desc"]],
                            "pageLength": 25,
                            "lengthMenu": [10, 25, 50, 100, 250],
                            "dom": '<"row"<"col-md-6"l><"col-md-6"f>>rt<"row"<"col-md-6"i><"col-md-6"p>>',
                            "language": {
                                "search": "Quick Search:",
                                "lengthMenu": "Show _MENU_ entries",
                                "info": "_START_ to _END_ of _TOTAL_ transactions",
                                "emptyTable": "No system transactions processed yet.",
                                "zeroRecords": "No matching transactions found",
                                "paginate": { "first": "«", "previous": "‹", "next": "›", "last": "»" }
                            },
                            "drawCallback": function(settings) {
                                recalcAuditTotals(this.api());
                            }
                        });
                    }

                    // Vendor column filter via DataTables column search
                    if (typeof $.fn.dataTable !== 'undefined') {
                        $.fn.dataTable.ext.search.push(function(settings, data, dataIndex) {
                            if (settings.nTable.id !== 'audit-tx-table') return true;
                            var selected = $('#audit-vendor-filter').val();
                            if (!selected) return true;
                            return data[2] === selected;
                        });
                    }
                });

                function applyAuditVendorFilter() {
                    if (auditTable) auditTable.draw();
                }

                function resetAuditFilter() {
                    window.location.href = 'index.php?view=transactions';
                }

                function recalcAuditTotals(api) {
                    if (!api) return;
                    var totalFace = 0, refundedFace = 0, totalProfit = 0, totalComm = 0;
                    api.rows({ filter: 'applied' }).every(function(rowIdx) {
                        var row        = api.row(rowIdx).node();
                        var status     = $(row).attr('data-status') || '';
                        var faceNode   = api.cell(rowIdx, 5).node();
                        var commNode   = api.cell(rowIdx, 7).node();
                        var profitNode = api.cell(rowIdx, 8).node();
                        var face       = parseFloat($(faceNode).attr('data-face')) || 0;

                        totalFace += face;

                        if (status === 'Refunded') {
                            // Track refunded volume separately
                            refundedFace += face;
                        } else {
                            // Only non-refunded rows contribute to profit & commission
                            totalComm   += parseFloat($(commNode).attr('data-vcomm'))   || 0;
                            totalProfit += parseFloat($(profitNode).attr('data-profit')) || 0;
                        }
                    });
                    var netRecharge = totalFace - refundedFace;
                    var fmt = function(v) { return '₹' + v.toLocaleString('en-IN', {minimumFractionDigits:2, maximumFractionDigits:2}); };
                    $('#audit-total-recharge').text(fmt(netRecharge));
                    $('#audit-total-refunded').text(fmt(refundedFace));
                    $('#audit-total-profit').text(fmt(totalProfit));
                    $('#audit-total-comm').text(fmt(totalComm));
                }

                function showAuditJson(raw) {
                    Swal.fire({
                        title: 'Upstream API Response',
                        html: '<pre style="text-align:left; font-size:0.78rem; color:#a6accd; background:#0f111a; padding:1rem; border-radius:8px; max-height:350px; overflow:auto;">' + (raw || 'N/A') + '</pre>',
                        background: '#0a0c16',
                        color: '#f8fafc',
                        confirmButtonColor: '#06b6d4',
                        width: '600px'
                    });
                }
                </script>
                
            <?php elseif ($view === 'billing'): ?>
                <!-- SOFTWARE LICENSING LEDGER FOR ADMIN -->
                <?php
                    // Fetch billing history list
                    $adminBills = $db->query("SELECT * FROM software_billing ORDER BY billing_month DESC")->fetchAll();
                ?>
                <div class="glass-panel" style="max-width: 900px; margin: 0 auto;">
                    <div class="panel-header" style="margin-bottom: 1.5rem; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
                        <div>
                            <h3 class="panel-title" style="margin: 0;">Software Licensing & Rent Charges</h3>
                            <p style="font-size: 0.8rem; color: var(--text-secondary); margin-top: 0.25rem;">View monthly charge logs, status, and payment suspensions.</p>
                        </div>
                        <div style="background: rgba(6, 182, 212, 0.08); border: 1px solid var(--border-color); padding: 0.5rem 1rem; border-radius: 10px; font-size: 0.8rem; font-weight: 600;">
                            Rules: Min Fee <span style="color: var(--accent-cyan);">₹<?php echo number_format($minCharge, 2); ?></span> | Rate <span style="color: var(--accent-pink);">₹<?php echo number_format($chargePerLakh, 2); ?></span>/1L Rs
                        </div>
                    </div>

                    <div style="background: rgba(255,255,255,0.02); border: 1px solid var(--border-color); padding: 1.25rem; border-radius: 12px; margin-bottom: 2rem;">
                        <h4 style="font-size: 0.9rem; margin-bottom: 0.5rem; color: var(--text-primary);">Settlement Instructions</h4>
                        <p style="font-size: 0.8rem; color: var(--text-secondary); line-height: 1.5; margin: 0;">
                            Please pay outstanding software rent amounts to the Software Provider via Cash or Bank Transfer. Once paid, notify the provider to update the billing status to <strong>Paid</strong> in the Owner Panel. The API suspends automatically on the <strong><?php echo $dueDay; ?>th of each month</strong> for unpaid past bills unless a custom extension is granted by the provider.
                        </p>
                    </div>

                    <div class="table-responsive">
                        <table class="custom-table" id="admin-billing-table">
                            <thead>
                                <tr>
                                    <th>Billing Month</th>
                                    <th>Sales Volume (₹)</th>
                                    <th>Rental Charge (₹)</th>
                                    <th>Suspension Date</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($adminBills as $ab): ?>
                                    <tr>
                                        <td style="font-weight: 700; color: var(--accent-cyan);"><?php echo date('F Y', strtotime($ab['billing_month'] . '-01')); ?> (<?php echo $ab['billing_month']; ?>)</td>
                                        <td style="font-weight: 600;">₹<?php echo number_format($ab['total_recharge_amount'], 2); ?></td>
                                        <td style="font-size: 1.05rem; font-weight: 800; color: var(--text-primary);">₹<?php echo number_format($ab['calculated_charge'], 2); ?></td>
                                        <td>
                                            <?php if ($ab['extended_date']): ?>
                                                <span class="badge badge-warning" style="font-size: 0.75rem; padding: 0.25rem 0.5rem; background: rgba(245, 158, 11, 0.15); border: 1px solid rgba(245, 158, 11, 0.3); color: #f59e0b;">
                                                    Extended: <?php echo date('d-M-Y', strtotime($ab['extended_date'])); ?>
                                                </span>
                                            <?php else: ?>
                                                <?php echo date('d-M-Y', strtotime($ab['due_date'])); ?>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($ab['status'] === 'Paid'): ?>
                                                <span class="badge badge-success">Paid</span>
                                            <?php else: ?>
                                                <?php 
                                                    $isOverdue = (date('Y-m-d') >= ($ab['extended_date'] ?? $ab['due_date']));
                                                ?>
                                                <span class="badge <?php echo $isOverdue ? 'badge-failed' : 'badge-warning'; ?>">
                                                    <?php echo $isOverdue ? 'API Suspended' : 'Unpaid'; ?>
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                <script>
                $(document).ready(function() {
                    $('#admin-billing-table').DataTable({
                        "order": [],
                        "pageLength": 10,
                        "language": {
                            "search": "Search Ledger:",
                            "lengthMenu": "Show _MENU_ billing months",
                            "info": "Showing _START_ to _END_ of _TOTAL_ billing periods"
                        }
                    });
                });
                </script>

            <?php elseif ($view === 'settings'): ?>
                <!-- UPSTREAM INTEGRATION SETTINGS -->
                <div class="dashboard-layout" style="grid-template-columns: 1fr 1fr;">
                    
                    <div class="flex-column" style="gap: 1.5rem;">
                        <!-- SYSTEM BRANDING SETTINGS -->
                        <div class="glass-panel" style="margin-bottom: 0;">
                            <div class="panel-header">
                                <h3 class="panel-title">System Branding Configuration</h3>
                            </div>
                            <form action="index.php?view=settings" method="POST" enctype="multipart/form-data">
                                <input type="hidden" name="action" value="update_branding">
                                
                                <div class="form-group">
                                    <label class="form-label">System / Company Name</label>
                                    <input type="text" name="branding_name" class="form-control" value="<?php echo htmlspecialchars($brandingName); ?>" required>
                                </div>
                                
                                <div class="form-group">
                                    <label class="form-label">System Branding Logo</label>
                                    <?php if (!empty($brandingLogo)): ?>
                                        <div style="margin-bottom: 0.75rem; display: flex; align-items: center; gap: 1rem;">
                                            <img src="../<?php echo htmlspecialchars($brandingLogo); ?>" style="max-height: 48px; border-radius: 8px; border: 1px solid var(--border-color);" alt="Current Logo">
                                            <span style="font-size: 0.75rem; color: var(--text-muted);">Current Logo</span>
                                        </div>
                                    <?php endif; ?>
                                    <input type="file" name="branding_logo" class="form-control" accept="image/*">
                                    <span style="font-size: 0.75rem; color: var(--text-muted); margin-top: 0.25rem; display: block;">Upload a custom image to overwrite the default system branding logo.</span>
                                </div>
                                
                                <button type="submit" class="btn btn-primary" style="width: 100%; margin-top: 1rem; background: linear-gradient(135deg, var(--accent-pink), var(--accent-purple)); border: none;">Save Branding Configuration</button>
                            </form>
                        </div>

                        <!-- GLOBAL CONFIGURATION -->
                        <div class="glass-panel" style="margin-bottom: 0;">
                            <div class="panel-header">
                                <h3 class="panel-title">Default Global Upstream Mappings</h3>
                            </div>
                            <form action="index.php?view=settings" method="POST">
                                <input type="hidden" name="action" value="update_api_settings">
                                <input type="hidden" name="setting_id" value="<?php echo $globalSettings['id']; ?>">
                                <input type="hidden" name="vendor_id" value="NULL">
                                
                                <div class="form-group">
                                    <label class="form-label">Upstream Gateway URL Endpoint</label>
                                    <input type="text" name="api_url" class="form-control" value="<?php echo htmlspecialchars($globalSettings['api_url']); ?>" placeholder="https://mrobotics.in/api/v1/recharge" required>
                                    <span style="font-size: 0.75rem; color: var(--text-muted); margin-top: 0.25rem; display: block;">This is the endpoint we forward requests to in production.</span>
                                </div>
                                
                                <div class="form-group">
                                    <label class="form-label">API Authorization Token (Secret Key)</label>
                                    <input type="text" name="api_token" class="form-control" value="<?php echo htmlspecialchars($globalSettings['api_token']); ?>" placeholder="Enter upstream secret key" required>
                                    <span style="font-size: 0.75rem; color: var(--text-muted); margin-top: 0.25rem; display: block;">Use <code>GLOBAL_MOCK_TOKEN_12345</code> to enable the Sandbox simulator.</span>
                                </div>
                                
                                <div class="form-group">
                                    <label class="form-label">API Gateway Username (Optional)</label>
                                    <input type="text" name="api_username" class="form-control" value="<?php echo htmlspecialchars($globalSettings['api_username'] ?? ''); ?>" placeholder="Enter integration username if required">
                                </div>
                                
                                <button type="submit" class="btn btn-primary" style="width: 100%; margin-top: 1rem;">Save Global Credentials</button>
                            </form>
                        </div>

                        <!-- CHANGE ADMIN PASSWORD -->
                        <div class="glass-panel" style="margin-bottom: 0;">
                            <div class="panel-header">
                                <h3 class="panel-title">Change Admin Security Password</h3>
                            </div>
                            <form action="index.php?view=settings" method="POST">
                                <input type="hidden" name="action" value="change_admin_password">
                                
                                <div class="form-group">
                                    <label class="form-label">Current Password</label>
                                    <input type="password" name="current_password" class="form-control" placeholder="Enter current admin password" required autocomplete="current-password">
                                </div>

                                <div class="form-group">
                                    <label class="form-label">New Password</label>
                                    <input type="password" name="new_password" class="form-control" placeholder="Enter new admin password" required autocomplete="new-password">
                                </div>

                                <div class="form-group">
                                    <label class="form-label">Confirm New Password</label>
                                    <input type="password" name="confirm_password" class="form-control" placeholder="Confirm new admin password" required autocomplete="new-password">
                                </div>

                                <button type="submit" class="btn btn-primary" style="width: 100%; margin-top: 1rem; background: linear-gradient(135deg, var(--accent-pink), var(--accent-purple)); border: none;">Update Password</button>
                            </form>
                        </div>
                    </div>
                    
                    <!-- VENDOR CUSTOM OVERRIDES -->
                    <div class="flex-column" style="gap: 1.5rem;">
                        
                        <!-- ADD OVERRIDE FORM -->
                        <div class="glass-panel" style="margin-bottom: 0;">
                            <div class="panel-header">
                                <h3 class="panel-title" id="custom-route-title">Add Vendor Custom Route Override</h3>
                            </div>
                            <form action="index.php?view=settings" method="POST" id="custom-route-form">
                                <input type="hidden" name="action" value="update_api_settings">
                                <input type="hidden" name="setting_id" value="0" id="custom-route-setting-id">
                                
                                <div class="form-group">
                                    <label class="form-label">Select Partner Vendor</label>
                                    <select name="vendor_id" class="form-control" required id="custom-route-vendor-id">
                                        <option value="" disabled selected>Choose Partner</option>
                                        <?php foreach ($activeVendorsList as $av): ?>
                                            <option value="<?php echo $av['id']; ?>"><?php echo htmlspecialchars($av['company_name']); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <span style="font-size: 0.75rem; color: var(--text-muted); margin-top: 0.25rem; display: block;">Enables custom isolated route for this vendor.</span>
                                </div>
                                
                                <div class="form-group">
                                    <label class="form-label">Custom Upstream URL Endpoint</label>
                                    <input type="text" name="api_url" class="form-control" value="https://mrobotics.in/api/v1/recharge" required id="custom-route-api-url">
                                </div>
                                
                                <div class="grid-cols-2">
                                    <div class="form-group">
                                        <label class="form-label">Custom Secret Token</label>
                                        <input type="text" name="api_token" class="form-control" placeholder="Secret Key" required id="custom-route-api-token">
                                    </div>
                                    <div class="form-group">
                                        <label class="form-label">Custom Username</label>
                                        <input type="text" name="api_username" class="form-control" placeholder="Username (Optional)" id="custom-route-api-username">
                                    </div>
                                </div>
                                
                                <button type="submit" class="btn btn-cyan" style="width: 100%;" id="custom-route-submit-btn">Create Custom Routing Rule</button>
                                <button type="button" id="custom-route-cancel-btn" class="btn btn-danger" style="display: none; margin-top: 0.5rem; width: 100%; background: var(--color-failed); border: none;" onclick="cancelCustomRuleEdit()">Cancel Edit</button>
                            </form>
                        </div>
                        
                        <!-- OVERRIDES MATRIX LIST -->
                        <div class="glass-panel" style="margin-bottom: 0;">
                            <div class="panel-header">
                                <h3 class="panel-title">Custom Rules List</h3>
                            </div>
                            <div class="table-responsive">
                                <table class="custom-table" style="font-size: 0.8rem;">
                                    <thead>
                                        <tr>
                                            <th>Partner</th>
                                            <th>Auth Token (Masked)</th>
                                            <th>Custom URL Target</th>
                                            <th style="text-align: center;">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($customOverrides as $co): ?>
                                                <tr>
                                                    <td style="font-weight: 700;"><?php echo htmlspecialchars($co['company_name']); ?></td>
                                                    <td style="font-family: monospace;"><?php echo substr($co['api_token'], 0, 5); ?>***</td>
                                                    <td style="font-size: 0.75rem; color: var(--text-muted); word-break: break-all;"><?php echo htmlspecialchars($co['api_url']); ?></td>
                                                    <td style="text-align: center;">
                                                        <div style="display: flex; gap: 0.35rem; justify-content: center;">
                                                            <a href="javascript:void(0)" onclick="editCustomRule(<?php echo $co['id']; ?>, <?php echo $co['vendor_id']; ?>, '<?php echo addslashes(htmlspecialchars($co['api_url'])); ?>', '<?php echo addslashes(htmlspecialchars($co['api_token'])); ?>', '<?php echo addslashes(htmlspecialchars($co['api_username'] ?? '')); ?>')" class="btn btn-cyan" style="padding: 0.25rem 0.5rem; font-size: 0.7rem; height: auto; text-decoration: none !important;">Edit</a>
                                                            <a href="javascript:void(0)" onclick="confirmDeleteCustomRule(<?php echo $co['id']; ?>)" class="btn btn-danger" style="padding: 0.25rem 0.5rem; font-size: 0.7rem; height: auto; background: var(--color-failed); border: none; text-decoration: none !important;">Delete</a>
                                                        </div>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            <?php elseif ($view === 'packages'): ?>
                <!-- COMMISSION PACKAGES VIEW Layout -->
                <div class="glass-panel" style="margin-bottom: 0;">
                    
                    <div class="panel-header" style="margin-bottom: 1.25rem; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
                        <h3 class="panel-title" style="margin: 0; display: flex; align-items: center; gap: 0.5rem;">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width: 20px;">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
                            </svg>
                            <?php if ($selectedPackage): ?>
                                Custom Margins: <span style="color: var(--accent-pink);"><?php echo htmlspecialchars($selectedPackage['name']); ?></span>
                                <a href="javascript:void(0)" onclick="renamePackage(<?php echo $selectedPackage['id']; ?>, '<?php echo addslashes(htmlspecialchars($selectedPackage['name'])); ?>')" style="margin-left: 0.5rem; font-size: 0.75rem; color: var(--accent-cyan); text-decoration: none !important;" title="Rename Package">
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width:13px; display:inline; vertical-align:middle; margin-right:2px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"/></svg>Rename
                                </a>
                            <?php else: ?>
                                Commission Packages Setup Matrix
                            <?php endif; ?>
                        </h3>
                        <button onclick="openPackagesRegistryModal()" class="btn btn-cyan" style="padding: 0.45rem 1rem; font-size: 0.8rem; display: flex; align-items: center; gap: 0.35rem; height: 38px;">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width: 14px; height: 14px;">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10" />
                            </svg>
                            Packages Registry / Manage
                        </button>
                    </div>

                    <?php if ($selectedPackage): ?>
                        <div class="table-responsive" style="max-height: 600px; overflow-y: auto;">
                            <table class="custom-table" style="font-size: 0.8rem;">
                                <thead>
                                    <tr>
                                        <th>Category</th>
                                        <th>Product Name</th>
                                        <th>API Route Code</th>
                                        <th style="text-align: center;">Getting Commission (%)</th>
                                        <th style="text-align: center;">Custom Selling Commission (%)</th>
                                        <th style="text-align: center;">Admin Margin (%)</th>
                                        <th style="text-align: center;">Status</th>
                                        <th>Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($mappedCommissions as $mc): ?>
                                        <?php 
                                            $getting = (float)$mc['getting_commission'];
                                            $selling = $mc['custom_selling_commission'] !== null ? (float)$mc['custom_selling_commission'] : (float)$mc['default_selling_commission'];
                                            $margin = $getting - $selling;
                                            $pkgStatus = $mc['package_product_status'] ?? 'active';
                                        ?>
                                        <tr>
                                            <td><span class="badge badge-outline"><?php echo htmlspecialchars($mc['cat_name']); ?></span></td>
                                            <td style="font-weight: 700;"><?php echo htmlspecialchars($mc['product_name']); ?></td>
                                            <td><code style="color: var(--accent-cyan); font-weight: 700; background:none; border:none; padding:0;"><?php echo $mc['product_code']; ?></code></td>
                                            
                                            <!-- Form context edit -->
                                            <form action="index.php?view=packages&package_id=<?php echo $selectedPackageId; ?>" method="POST">
                                                <input type="hidden" name="action" value="update_single_package_rate">
                                                <input type="hidden" name="package_id" value="<?php echo $selectedPackageId; ?>">
                                                <input type="hidden" name="product_id" value="<?php echo $mc['product_id']; ?>">
                                                
                                                <td style="text-align: center; color: var(--text-muted); font-weight: 600; font-size: 0.95rem;">
                                                    <?php echo number_format($getting, 2); ?>%
                                                </td>
                                                <td>
                                                    <input type="number" step="0.01" min="0" max="100" name="selling_commission" class="form-control" value="<?php echo $mc['custom_selling_commission'] !== null ? $mc['custom_selling_commission'] : ''; ?>" placeholder="Default (<?php echo $mc['default_selling_commission']; ?>%)" style="width: 140px; text-align: center; padding: 0.4rem; margin: 0 auto; font-weight: 700; border-color: <?php echo $mc['custom_selling_commission'] !== null ? 'var(--accent-pink)' : 'var(--border-color)'; ?>;">
                                                </td>
                                                <td style="font-size: 1.05rem; font-weight: 800; text-align: center; <?php echo $margin >= 0 ? 'color: var(--color-success);' : 'color: var(--color-failed);'; ?>">
                                                    <?php echo number_format($margin, 2); ?>%
                                                </td>
                                                <td style="text-align: center;">
                                                    <?php if ($pkgStatus === 'active'): ?>
                                                        <span class="badge badge-success">Active</span>
                                                    <?php else: ?>
                                                        <span class="badge badge-failed">Disabled</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td>
                                                    <div style="display: flex; gap: 0.35rem; align-items: center;">
                                                        <button type="submit" class="btn btn-cyan" style="padding: 0.25rem 0.5rem; font-size: 0.7rem; white-space: nowrap; text-decoration: none !important;">Save</button>
                                                        <a href="index.php?view=packages&package_id=<?php echo $selectedPackageId; ?>&action=toggle_package_product&product_id=<?php echo $mc['product_id']; ?>&current=<?php echo $pkgStatus; ?>" class="btn <?php echo $pkgStatus === 'active' ? 'btn-danger' : 'btn-primary'; ?>" style="padding: 0.25rem 0.5rem; font-size: 0.7rem; white-space: nowrap; text-decoration: none !important;">
                                                            <?php echo $pkgStatus === 'active' ? 'Disable' : 'Enable'; ?>
                                                        </a>
                                                    </div>
                                                </td>
                                            </form>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div style="text-align: center; padding: 5rem 2rem; color: var(--text-muted);">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width: 48px; margin: 0 auto 1rem; color: var(--border-color);">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
                            </svg>
                            <p style="font-size: 0.95rem; font-weight: 600;">No Package Selected</p>
                            <p style="font-size: 0.8rem; max-width: 350px; margin: 0.5rem auto 1.25rem;">Choose an existing commission package template or deploy a new one to configure tailored rates.</p>
                            <button onclick="openPackagesRegistryModal()" class="btn btn-cyan" style="margin: 0 auto; display: inline-flex; align-items: center; gap: 0.35rem; padding: 0.45rem 1rem;">
                                Open Packages Registry
                            </button>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- PACKAGES REGISTRY MODAL POPUP -->
                <div class="modal-overlay" id="packages-registry-modal">
                    <div class="modal-content" style="max-width: 650px;">
                        <div class="panel-header" style="margin-bottom: 1.25rem;">
                            <h3 class="panel-title" style="margin: 0; display: flex; align-items: center; gap: 0.5rem;">
                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width: 20px;">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10" />
                                </svg>
                                Packages Registry & Management
                            </h3>
                            <button type="button" onclick="closePackagesRegistryModal()" style="background: none; border: none; color: var(--text-secondary); cursor: pointer; font-size: 1.5rem; font-weight: bold; line-height: 1;" title="Close Modal">&times;</button>
                        </div>
                        
                        <div style="background: rgba(0,0,0,0.15); padding: 1.25rem; border-radius: 12px; border: 1px dashed var(--border-color); margin-bottom: 1.5rem;">
                            <!-- CREATE NEW PACKAGE FORM -->
                            <form action="index.php?view=packages" method="POST" style="margin: 0;">
                                <input type="hidden" name="action" value="create_package">
                                <div class="form-group" style="margin-bottom: 0.75rem;">
                                    <label class="form-label" style="font-size: 0.75rem;">Create New Package</label>
                                    <input type="text" name="package_name" class="form-control" placeholder="e.g. Gold Partners" required style="padding: 0.45rem 0.75rem; font-size: 0.8rem;">
                                </div>
                                <button type="submit" class="btn btn-primary" style="width: 100%; font-size: 0.8rem; padding: 0.45rem; background: linear-gradient(135deg, var(--accent-pink), var(--accent-purple)); border: none;">Deploy Package Template</button>
                            </form>
                        </div>
                        
                        <!-- PACKAGES TABLE LIST -->
                        <div class="table-responsive" style="max-height: 300px; overflow-y: auto;">
                            <table class="custom-table" style="font-size: 0.8rem;">
                                <thead>
                                    <tr>
                                        <th>Package Name</th>
                                        <th style="text-align: center;">Partners</th>
                                        <th style="text-align: center;">Actions</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($allPackages as $pkg): ?>
                                            <tr class="<?php echo $selectedPackageId === (int)$pkg['id'] ? 'row-highlight' : ''; ?>" style="<?php echo $selectedPackageId === (int)$pkg['id'] ? 'background: rgba(6, 182, 212, 0.05);' : ''; ?>">
                                                <td>
                                                    <a href="index.php?view=packages&package_id=<?php echo $pkg['id']; ?>" style="font-weight: 700; color: var(--text-primary); text-decoration: none; display: block;" onmouseover="this.style.color='var(--accent-cyan)'" onmouseout="this.style.color='var(--text-primary)'">
                                                        <?php echo htmlspecialchars($pkg['name']); ?>
                                                    </a>
                                                </td>
                                                <td style="text-align: center; font-weight: 600;">
                                                    <span class="badge badge-outline" style="border-color: rgba(6,182,212,0.3); color: var(--accent-cyan);"><?php echo $pkg['partner_count']; ?> Vendors</span>
                                                </td>
                                                <td style="text-align: center;">
                                                    <div style="display: flex; gap: 0.35rem; justify-content: center;">
                                                        <a href="index.php?view=packages&package_id=<?php echo $pkg['id']; ?>" class="btn btn-cyan" style="padding: 0.25rem 0.5rem; font-size: 0.7rem; height: auto; text-decoration: none !important;">Edit Rates</a>
                                                        <a href="javascript:void(0)" onclick="renamePackage(<?php echo $pkg['id']; ?>, '<?php echo addslashes(htmlspecialchars($pkg['name'])); ?>')" class="btn btn-primary" style="padding: 0.25rem 0.5rem; font-size: 0.7rem; height: auto; background: linear-gradient(135deg, var(--accent-pink), var(--accent-purple)); border: none; text-decoration: none !important;">Rename</a>
                                                        <a href="javascript:void(0)" onclick="confirmDeletePackage(<?php echo $pkg['id']; ?>)" class="btn btn-danger" style="padding: 0.25rem 0.5rem; font-size: 0.7rem; height: auto; background: var(--color-failed); border: none; text-decoration: none !important;">Delete</a>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        
                        <div class="modal-footer" style="margin-top: 1.5rem; padding-bottom: 0;">
                            <button type="button" class="btn" style="width: 100%;" onclick="closePackagesRegistryModal()">Close Registry</button>
                        </div>
                    </div>
                </div>

                <script>
                function openPackagesRegistryModal() {
                    document.getElementById('packages-registry-modal').classList.add('active');
                }
                function closePackagesRegistryModal() {
                    document.getElementById('packages-registry-modal').classList.remove('active');
                }
                function renamePackage(id, currentName) {
                    Swal.fire({
                        title: 'Rename Package',
                        input: 'text',
                        inputValue: currentName,
                        inputPlaceholder: 'Enter new package name...',
                        showCancelButton: true,
                        confirmButtonText: 'Update Name',
                        confirmButtonColor: 'var(--accent-cyan)',
                        cancelButtonColor: 'var(--color-failed)',
                        background: 'var(--bg-card)',
                        color: 'var(--text-primary)',
                        preConfirm: (newName) => {
                            if (!newName || newName.trim() === '') {
                                Swal.showValidationMessage('Package name cannot be empty');
                            }
                            return newName.trim();
                        }
                    }).then((result) => {
                        if (result.isConfirmed) {
                            const form = document.createElement('form');
                            form.method = 'POST';
                            form.action = 'index.php?view=packages&package_id=' + id;
                            
                            const actionInput = document.createElement('input');
                            actionInput.type = 'hidden';
                            actionInput.name = 'action';
                            actionInput.value = 'rename_package';
                            form.appendChild(actionInput);
                            
                            const idInput = document.createElement('input');
                            idInput.type = 'hidden';
                            idInput.name = 'package_id';
                            idInput.value = id;
                            form.appendChild(idInput);
                            
                            const nameInput = document.createElement('input');
                            nameInput.type = 'hidden';
                            nameInput.name = 'package_name';
                            nameInput.value = result.value;
                            form.appendChild(nameInput);
                            
                            document.body.appendChild(form);
                            form.submit();
                        }
                    });
                }
                </script>
            <?php elseif ($view === 'apilogs'): ?>
                <!-- API COMMUNICATIONS LOGS HUB -->
                <div class="glass-panel">
                    <div class="panel-header" style="margin-bottom: 1.25rem; flex-wrap: wrap; gap: 1rem; display: flex; justify-content: space-between; align-items: center;">
                        <h3 class="panel-title" style="margin: 0;">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width:20px;">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 9l3 3-3 3m5 0h3M5 20h14a2 2 0 002-2V6a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                            </svg>
                            API Communications logs (Roundtrip Payloads)
                        </h3>
                        
                        <!-- Date Range and Log Type Filters -->
                        <div style="display: flex; align-items: center; gap: 1rem; flex-wrap: nowrap;">
                            <form method="GET" action="index.php" style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: nowrap; margin: 0;">
                                <input type="hidden" name="view" value="apilogs">
                                
                                <label style="font-size:0.78rem; font-weight:600; color:var(--text-secondary); white-space:nowrap;">From:</label>
                                <input type="date" name="start_date" class="form-control" value="<?php echo htmlspecialchars($startDate); ?>" style="width:135px; padding:0.4rem 0.8rem; font-size:0.8rem; height:auto; background: var(--bg-dark); border: 1px solid var(--border-color); color: var(--text-primary); border-radius: 6px;">
                                
                                <label style="font-size:0.78rem; font-weight:600; color:var(--text-secondary); white-space:nowrap;">To:</label>
                                <input type="date" name="end_date" class="form-control" value="<?php echo htmlspecialchars($endDate); ?>" style="width:135px; padding:0.4rem 0.8rem; font-size:0.8rem; height:auto; background: var(--bg-dark); border: 1px solid var(--border-color); color: var(--text-primary); border-radius: 6px;">
                                
                                <button type="submit" class="btn btn-primary" style="padding:0.4rem 1rem; font-size:0.78rem; height:36px; background: linear-gradient(135deg, var(--accent-pink), var(--accent-purple)); border:none; display:flex; align-items:center; gap:0.3rem;">
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width:14px; height:14px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                                    Filter
                                </button>
                            </form>
                            
                            <div style="width:1px; height:24px; background:var(--border-color);"></div>

                            <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: nowrap;">
                                <label style="font-size:0.78rem; font-weight:600; color:var(--text-secondary); white-space:nowrap;">Filter Type:</label>
                                <select id="log-type-filter" onchange="applyLogTypeFilter()" class="form-control" style="min-width:160px; padding:0.4rem 0.8rem; font-size:0.8rem; height:auto; background: var(--bg-dark); border: 1px solid var(--border-color); color: var(--text-primary); border-radius: 6px;">
                                    <option value="">— All Types —</option>
                                    <option value="downstream">Downstream (Vendor ⇄ Us)</option>
                                    <option value="upstream">Upstream (Us ⇄ MRobotics)</option>
                                </select>
                                <button onclick="resetLogsFilter()" class="btn btn-cyan" style="padding:0.4rem 0.9rem; font-size:0.78rem; display:flex; align-items:center; gap:0.3rem; height:36px; white-space: nowrap;">
                                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width:13px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 1121.21 8H18.25"/></svg>
                                    Reset
                                </button>
                            </div>
                        </div>
                    </div>

                    <div class="table-responsive">
                        <table class="custom-table" id="apilogs-table" style="font-size: 0.8rem;">
                            <thead>
                                <tr>
                                    <th>Timestamp</th>
                                    <th>Ref ID</th>
                                    <th>Vendor</th>
                                    <th>Product</th>
                                    <th>Mobile Number</th>
                                    <th>Type</th>
                                    <th>API Endpoint</th>
                                    <th style="text-align: center;">HTTP Status</th>
                                    <th style="text-align: center;">Request Payload</th>
                                    <th style="text-align: center;">Response Payload</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($apiLogs as $log): ?>
                                        <tr data-type="<?php echo htmlspecialchars($log['log_type']); ?>">
                                            <td style="white-space: nowrap; font-size:0.77rem;"><?php echo date('d M Y H:i:s', strtotime($log['created_at'])); ?></td>
                                            <td style="font-family: monospace; font-weight: 700; color: var(--accent-cyan); font-size:0.73rem;">
                                                <?php echo $log['system_txid'] ? htmlspecialchars($log['system_txid']) : '<span style="color:var(--text-muted);">-</span>'; ?>
                                            </td>
                                            <td style="font-weight: 600;">
                                                <?php echo $log['company_name'] ? htmlspecialchars($log['company_name']) : '<span style="color:var(--text-muted);">System / Global</span>'; ?>
                                            </td>
                                            <td style="font-weight: 600; color: var(--accent-cyan);">
                                                <?php echo $log['product_name'] ? htmlspecialchars($log['product_name']) : '<span style="color:var(--text-muted);">System Route</span>'; ?>
                                            </td>
                                            <td style="font-family: monospace; font-weight: 700; color: var(--text-primary);">
                                                <?php echo !empty($log['recharge_number']) ? htmlspecialchars($log['recharge_number']) : '<span style="color:var(--text-muted);">-</span>'; ?>
                                            </td>
                                            <td>
                                                <?php if ($log['log_type'] === 'downstream'): ?>
                                                    <span class="badge badge-outline" style="border-color: rgba(6,182,212,0.4); color: var(--accent-cyan); background: rgba(6,182,212,0.03); padding: 0.2rem 0.5rem; border-radius: 6px; font-weight: 700; letter-spacing: 0.5px;">Downstream</span>
                                                <?php else: ?>
                                                    <span class="badge badge-outline" style="border-color: rgba(236,72,153,0.4); color: var(--accent-pink); background: rgba(236,72,153,0.03); padding: 0.2rem 0.5rem; border-radius: 6px; font-weight: 700; letter-spacing: 0.5px;">Upstream</span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="font-family: monospace; font-size: 0.75rem; word-break: break-all; max-width: 250px;">
                                                <?php echo htmlspecialchars($log['api_endpoint']); ?>
                                            </td>
                                            <td style="text-align: center;">
                                                <?php if ($log['response_code'] >= 200 && $log['response_code'] < 300): ?>
                                                    <span class="badge badge-success" style="font-family: monospace; font-size: 0.75rem;"><?php echo $log['response_code']; ?></span>
                                                <?php else: ?>
                                                    <span class="badge badge-failed" style="font-family: monospace; font-size: 0.75rem;"><?php echo $log['response_code']; ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="text-align: center;">
                                                <button class="btn btn-cyan" style="padding: 0.3rem 0.6rem; font-size: 0.7rem; height: 26px;" onclick="showPayloadModal('Request Payload', <?php echo htmlspecialchars(json_encode($log['request_payload'] ?? ''), ENT_QUOTES); ?>, <?php echo htmlspecialchars(json_encode($log['request_headers'] ?? ''), ENT_QUOTES); ?>)">View Request</button>
                                            </td>
                                            <td style="text-align: center;">
                                                <button class="btn btn-primary" style="padding: 0.3rem 0.6rem; font-size: 0.7rem; height: 26px; background: linear-gradient(135deg, var(--accent-pink), var(--accent-purple));" onclick="showPayloadModal('Response Payload', <?php echo htmlspecialchars(json_encode($log['response_payload'] ?? ''), ENT_QUOTES); ?>)">View Response</button>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <script>
                var logsTable = null;

                $(document).ready(function() {
                    if ($('#apilogs-table').length > 0) {
                        logsTable = $('#apilogs-table').DataTable({
                            "order": [[0, "desc"]],
                            "pageLength": 25,
                            "lengthMenu": [10, 25, 50, 100, 250],
                            "dom": '<"row"<"col-md-6"l><"col-md-6"f>>rt<"row"<"col-md-6"i><"col-md-6"p>>',
                            "language": {
                                "search": "Quick Search:",
                                "lengthMenu": "Show _MENU_ logs",
                                "info": "_START_ to _END_ of _TOTAL_ API roundtrips",
                                "emptyTable": "No API logs captured in database yet. Trigger a transaction to begin logging.",
                                "zeroRecords": "No matching API logs found",
                                "paginate": { "first": "«", "previous": "‹", "next": "›", "last": "»" }
                            }
                        });
                    }

                    // Log type column filter
                    if (typeof $.fn.dataTable !== 'undefined') {
                        $.fn.dataTable.ext.search.push(function(settings, data, dataIndex) {
                            if (settings.nTable.id !== 'apilogs-table') return true;
                            var selected = $('#log-type-filter').val();
                            if (!selected) return true;
                            
                            var rowType = $(settings.aoData[dataIndex].nTr).attr('data-type') || '';
                            return rowType === selected;
                        });
                    }
                });

                function applyLogTypeFilter() {
                    if (logsTable) logsTable.draw();
                }

                function resetLogsFilter() {
                    window.location.href = 'index.php?view=apilogs';
                }

                function showPayloadModal(title, bodyText, headersText) {
                    let bodyJson = bodyText;
                    let headersJson = headersText;
                    
                    // Format JSON beautifully if possible
                    try {
                        let parsed = JSON.parse(bodyText);
                        bodyJson = JSON.stringify(parsed, null, 2);
                    } catch(e) {}
                    
                    try {
                        let parsedHeaders = JSON.parse(headersText);
                        headersJson = JSON.stringify(parsedHeaders, null, 2);
                    } catch(e) {}

                    let htmlContent = '';
                    if (headersJson && headersJson !== '""' && headersJson !== 'null' && headersJson !== '{}') {
                        htmlContent += '<div style="margin-bottom:0.75rem;"><strong style="color:var(--accent-cyan); font-size:0.8rem; display:block; text-align:left; margin-bottom:0.35rem;">Request Headers:</strong>' +
                                       '<pre style="text-align:left; font-size:0.75rem; color:#a6accd; background:#0f111a; padding:0.75rem; border-radius:6px; max-height:150px; overflow:auto; margin:0;">' + headersJson + '</pre></div>';
                    }
                    
                    htmlContent += '<div><strong style="color:var(--accent-pink); font-size:0.8rem; display:block; text-align:left; margin-bottom:0.35rem;">JSON Payload:</strong>' +
                                   '<pre style="text-align:left; font-size:0.78rem; color:#ebd1ff; background:#0f111a; padding:1rem; border-radius:8px; max-height:280px; overflow:auto; margin:0; white-space:pre-wrap; word-break:break-all;">' + (bodyJson || 'N/A') + '</pre></div>';

                    Swal.fire({
                        title: title,
                        html: htmlContent,
                        background: '#0a0c16',
                        color: '#f8fafc',
                        confirmButtonColor: '#06b6d4',
                        width: '600px'
                    });
                }

                $(document).ready(function() {
                    // Log type column filter
                    if (typeof $.fn.dataTable !== 'undefined') {
                        $.fn.dataTable.ext.search.push(function(settings, data, dataIndex) {
                            if (settings.nTable.id !== 'apilogs-table') return true;
                            var selected = $('#log-type-filter').val();
                            if (!selected) return true;
                            
                            var rowType = $(settings.aoData[dataIndex].nTr).attr('data-type') || '';
                            return rowType === selected;
                        });
                    }
                });

                function applyLogTypeFilter() {
                    if (logsTable) logsTable.draw();
                }

                function resetLogsFilter() {
                    document.getElementById('log-type-filter').value = '';
                    if (logsTable) logsTable.draw();
                }

                function showPayloadModal(title, bodyText, headersText) {
                    let bodyJson = bodyText;
                    let headersJson = headersText;
                    
                    // Format JSON beautifully if possible
                    try {
                        let parsed = JSON.parse(bodyText);
                        bodyJson = JSON.stringify(parsed, null, 2);
                    } catch(e) {}
                    
                    try {
                        let parsedHeaders = JSON.parse(headersText);
                        headersJson = JSON.stringify(parsedHeaders, null, 2);
                    } catch(e) {}

                    let htmlContent = '';
                    if (headersJson && headersJson !== '""' && headersJson !== 'null' && headersJson !== '{}') {
                        htmlContent += '<div style="margin-bottom:0.75rem;"><strong style="color:var(--accent-cyan); font-size:0.8rem; display:block; text-align:left; margin-bottom:0.35rem;">Request Headers:</strong>' +
                                       '<pre style="text-align:left; font-size:0.75rem; color:#a6accd; background:#0f111a; padding:0.75rem; border-radius:6px; max-height:150px; overflow:auto; margin:0;">' + headersJson + '</pre></div>';
                    }
                    
                    htmlContent += '<div><strong style="color:var(--accent-pink); font-size:0.8rem; display:block; text-align:left; margin-bottom:0.35rem;">JSON Payload:</strong>' +
                                   '<pre style="text-align:left; font-size:0.78rem; color:#ebd1ff; background:#0f111a; padding:1rem; border-radius:8px; max-height:280px; overflow:auto; margin:0; white-space:pre-wrap; word-break:break-all;">' + (bodyJson || 'N/A') + '</pre></div>';

                    Swal.fire({
                        title: title,
                        html: htmlContent,
                        background: '#0a0c16',
                        color: '#f8fafc',
                        confirmButtonColor: '#06b6d4',
                        width: '600px'
                    });
                }
                </script>
            <?php endif; ?>

            <!-- Global Admin Javascript Rules Helpers (Loaded unconditionally on all dashboard panels) -->
            <script>
            // Global Theme Toggle Controls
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
            
            // Sync toggle button icon immediately on page load
            const syncThemeIcon = () => {
                const btn = document.getElementById('theme-toggle-btn');
                if (btn) {
                    if (document.documentElement.classList.contains('light-theme')) {
                        btn.innerText = '🌙';
                    } else {
                        btn.innerText = '☀️';
                    }
                }
            };
            window.addEventListener('DOMContentLoaded', syncThemeIcon);
            // Run immediately in case DOM is already loaded
            if (document.readyState === 'complete' || document.readyState === 'interactive') {
                syncThemeIcon();
            }

            // Custom routing rules editor helper
            function editCustomRule(id, vendorId, apiUrl, apiToken, apiUsername) {
                document.getElementById('custom-route-title').innerText = 'Edit Vendor Custom Route Override';
                document.getElementById('custom-route-setting-id').value = id;
                document.getElementById('custom-route-vendor-id').value = vendorId;
                document.getElementById('custom-route-vendor-id').disabled = true;
                document.getElementById('custom-route-api-url').value = apiUrl;
                document.getElementById('custom-route-api-token').value = apiToken;
                document.getElementById('custom-route-api-username').value = apiUsername;
                document.getElementById('custom-route-submit-btn').innerText = 'Update Custom Routing Rule';
                document.getElementById('custom-route-cancel-btn').style.display = 'block';
                
                // Smooth scroll to form
                document.getElementById('custom-route-form').scrollIntoView({ behavior: 'smooth' });
            }

            function cancelCustomRuleEdit() {
                document.getElementById('custom-route-title').innerText = 'Add Vendor Custom Route Override';
                document.getElementById('custom-route-setting-id').value = '0';
                document.getElementById('custom-route-vendor-id').value = '';
                document.getElementById('custom-route-vendor-id').disabled = false;
                document.getElementById('custom-route-api-url').value = 'https://mrobotics.in/api/v1/recharge';
                document.getElementById('custom-route-api-token').value = '';
                document.getElementById('custom-route-api-username').value = '';
                document.getElementById('custom-route-submit-btn').innerText = 'Create Custom Routing Rule';
                document.getElementById('custom-route-cancel-btn').style.display = 'none';
            }

            $(document).ready(function() {
                if ($('#custom-route-form').length > 0) {
                    $('#custom-route-form').on('submit', function() {
                        // Re-enable vendor selection select dropdown so value submits successfully
                        $('#custom-route-vendor-id').prop('disabled', false);
                    });
                }
            });

            function confirmDeletePackage(id) {
                Swal.fire({
                    title: 'Are you sure?',
                    text: "Are you sure you want to delete this package template? Assigned vendors will automatically fall back to default product rates.",
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonText: 'Yes, delete it!',
                    cancelButtonText: 'No, keep it',
                    confirmButtonColor: 'var(--color-failed)',
                    cancelButtonColor: 'var(--text-secondary)',
                    background: 'var(--bg-card)',
                    color: 'var(--text-primary)'
                }).then((result) => {
                    if (result.isConfirmed) {
                        window.location.href = 'index.php?view=packages&action=delete_package&package_id=' + id;
                    }
                });
            }

            function confirmDeleteCustomRule(id) {
                Swal.fire({
                    title: 'Are you sure?',
                    text: "Are you sure you want to delete this custom routing override? The vendor will automatically fall back to global settings.",
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonText: 'Yes, delete it!',
                    cancelButtonText: 'No, keep it',
                    confirmButtonColor: 'var(--color-failed)',
                    cancelButtonColor: 'var(--text-secondary)',
                    background: 'var(--bg-card)',
                    color: 'var(--text-primary)'
                }).then((result) => {
                    if (result.isConfirmed) {
                        window.location.href = 'index.php?view=settings&action=delete_api_settings&setting_id=' + id;
                    }
                });
            }

            // Profile Dropdown Controllers
            function toggleProfileDropdown(event) {
                event.stopPropagation();
                const menu = document.getElementById('profile-dropdown-menu');
                if (menu.style.display === 'none' || menu.style.display === '') {
                    menu.style.display = 'block';
                } else {
                    menu.style.display = 'none';
                }
            }

            window.addEventListener('click', function(event) {
                const menu = document.getElementById('profile-dropdown-menu');
                if (menu && menu.style.display === 'block') {
                    const btn = document.getElementById('profile-badge-btn');
                    if (!btn.contains(event.target)) {
                        menu.style.display = 'none';
                    }
                }
            });
            </script>

            <footer style="margin-top: auto; padding: 20px 0; border-top: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center; font-size: 0.8rem; color: var(--text-secondary); flex-wrap: wrap; gap: 1rem;">
                <div>
                    &copy; <?php echo date('Y'); ?> <strong><?php echo htmlspecialchars($brandingName); ?></strong>. All Rights Reserved.
                </div>
                <div>
                    Powered by <a href="https://www.sandslab.com" target="_blank" rel="noopener noreferrer" style="color: var(--accent-cyan); text-decoration: none; font-weight: 600; transition: var(--transition-smooth);" onmouseover="this.style.color='var(--accent-pink)'" onmouseout="this.style.color='var(--accent-cyan)'">SaNDS Lab</a>
                </div>
            </footer>
            
        </main>
        
    </div>
<?php endif; ?>

</body>
</html>
