<?php
/**
 * Software Owner Control Portal
 */

require_once dirname(__DIR__) . '/config/db.php';
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/billing.php';

$db = getDBConnection();
$errorMsg = '';
$successMsg = '';
$brandingName = 'Owner Control';
$brandingLogo = 'uploads/ecpayments_logo.png';

try {
    $brandStmt = $db->query("SELECT * FROM global_settings");
    if ($brandStmt) {
        $settings = $brandStmt->fetchAll(PDO::FETCH_KEY_PAIR);
        if (!empty($settings['branding_name'])) {
            $brandingName = $settings['branding_name'];
        }
        if (!empty($settings['branding_logo'])) {
            $brandingLogo = $settings['branding_logo'];
        }
    }
} catch (Exception $e) {
    // Ignore branding settings if unavailable.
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
        $stmt = $db->prepare("SELECT * FROM owners WHERE username = ?");
        $stmt->execute([$username]);
        $owner = $stmt->fetch();

        if ($owner && password_verify($password, $owner['password_hash'])) {
            $_SESSION['owner_logged_in'] = true;
            $_SESSION['owner_id'] = $owner['id'];
            $_SESSION['owner_username'] = $owner['username'];
            header("Location: index.php?view=dashboard");
            exit;
        } else {
            $errorMsg = 'Invalid Owner username or password.';
        }
    }
}

if ($action === 'logout') {
    unset($_SESSION['owner_logged_in']);
    unset($_SESSION['owner_id']);
    unset($_SESSION['owner_username']);
    header("Location: index.php?view=login");
    exit;
}

// Session authentication check
$view = $_GET['view'] ?? 'dashboard';
if ($view !== 'login') {
    if (!isset($_SESSION['owner_logged_in']) || $_SESSION['owner_logged_in'] !== true) {
        header("Location: index.php?view=login");
        exit;
    }
} else {
    if (isset($_SESSION['owner_logged_in']) && $_SESSION['owner_logged_in'] === true) {
        header("Location: index.php?view=dashboard");
        exit;
    }
}

// Actions restricted to authenticated owners
if (isset($_SESSION['owner_logged_in']) && $_SESSION['owner_logged_in'] === true) {

    // Trigger dynamic billing recalculation on dashboard load
    Billing::syncBilling($db);

    // ACTION: Update Licensing Configuration Rules
    if ($action === 'update_settings') {
        $minCharge = (float)($_POST['min_charge'] ?? 500);
        $chargePerLakh = (float)($_POST['charge_per_lakh'] ?? 150);
        $dueDay = (int)($_POST['due_day'] ?? 10);

        if ($minCharge < 0 || $chargePerLakh < 0 || $dueDay < 1 || $dueDay > 28) {
            $errorMsg = 'Invalid settings. Charges must be positive and due day between 1 and 28.';
        } else {
            try {
                $db->beginTransaction();
                $stmt1 = $db->prepare("INSERT INTO global_settings (setting_key, setting_value) VALUES ('owner_min_monthly_charge', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
                $stmt1->execute([$minCharge]);

                $stmt2 = $db->prepare("INSERT INTO global_settings (setting_key, setting_value) VALUES ('owner_charge_per_lakh', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
                $stmt2->execute([$chargePerLakh]);

                $stmt3 = $db->prepare("INSERT INTO global_settings (setting_key, setting_value) VALUES ('owner_due_day_of_month', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
                $stmt3->execute([$dueDay]);

                $db->commit();
                $successMsg = 'Licensing rules updated successfully!';
                
                // Re-run sync to recalculate using new rules
                Billing::syncBilling($db);
            } catch (Exception $e) {
                if ($db->inTransaction()) $db->rollBack();
                $errorMsg = 'Failed to save settings: ' . $e->getMessage();
            }
        }
    }

    // ACTION: Toggle Rent Payment Status
    if ($action === 'toggle_billing_status') {
        $billingId = (int)($_GET['id'] ?? 0);
        $currentStatus = $_GET['current'] ?? 'Unpaid';
        $newStatus = ($currentStatus === 'Paid') ? 'Unpaid' : 'Paid';

        if ($billingId > 0) {
            try {
                $stmt = $db->prepare("UPDATE software_billing SET status = ? WHERE id = ?");
                $stmt->execute([$newStatus, $billingId]);
                $successMsg = "Licensing fee status for the month marked as " . strtoupper($newStatus);
            } catch (Exception $e) {
                $errorMsg = 'Failed to update billing status: ' . $e->getMessage();
            }
        }
    }

    // ACTION: Extend Suspense Due Date
    if ($action === 'extend_due_date') {
        $billingId = (int)($_POST['billing_id'] ?? 0);
        $extendedDate = trim($_POST['extended_date'] ?? '');

        if ($billingId > 0) {
            try {
                $stmt = $db->prepare("UPDATE software_billing SET extended_date = ? WHERE id = ?");
                $stmt->execute([!empty($extendedDate) ? $extendedDate : null, $billingId]);
                $successMsg = empty($extendedDate) ? 'Extension date removed.' : 'Due date extended successfully!';
            } catch (Exception $e) {
                $errorMsg = 'Failed to update extension date: ' . $e->getMessage();
            }
        }
    }

    // ACTION: Owner Self Password Change
    if ($action === 'change_owner_password') {
        $currentPass = $_POST['current_password'] ?? '';
        $newPass = $_POST['new_password'] ?? '';
        $confirmPass = $_POST['confirm_password'] ?? '';

        if (empty($currentPass) || empty($newPass) || empty($confirmPass)) {
            $errorMsg = 'All password fields are required.';
        } elseif ($newPass !== $confirmPass) {
            $errorMsg = 'New password and confirmation password do not match.';
        } else {
            try {
                $stmt = $db->prepare("SELECT password_hash FROM owners WHERE id = ?");
                $stmt->execute([$_SESSION['owner_id']]);
                $hash = $stmt->fetchColumn();

                if ($hash && password_verify($currentPass, $hash)) {
                    $newHash = password_hash($newPass, PASSWORD_DEFAULT);
                    $upd = $db->prepare("UPDATE owners SET password_hash = ? WHERE id = ?");
                    $upd->execute([$newHash, $_SESSION['owner_id']]);
                    $successMsg = 'Your password has been changed successfully!';
                } else {
                    $errorMsg = 'Current password verification failed.';
                }
            } catch (Exception $e) {
                $errorMsg = 'Error updating password: ' . $e->getMessage();
            }
        }
    }

    // ACTION: Owner Resets Super Admin Password
    if ($action === 'reset_admin_password') {
        $adminId = (int)($_POST['admin_id'] ?? 0);
        $newPass = $_POST['new_password'] ?? '';
        $confirmPass = $_POST['confirm_password'] ?? '';

        if ($adminId <= 0 || empty($newPass) || empty($confirmPass)) {
            $errorMsg = 'All fields are required.';
        } elseif ($newPass !== $confirmPass) {
            $errorMsg = 'Passwords do not match.';
        } else {
            try {
                $newHash = password_hash($newPass, PASSWORD_DEFAULT);
                $stmt = $db->prepare("UPDATE admins SET password_hash = ? WHERE id = ?");
                $stmt->execute([$newHash, $adminId]);
                $successMsg = 'Administrator password has been reset successfully!';
            } catch (Exception $e) {
                $errorMsg = 'Error resetting administrator password: ' . $e->getMessage();
            }
        }
    }
}

// --- DATA PROCESSING FOR VIEWS ---
if (isset($_SESSION['owner_logged_in']) && $_SESSION['owner_logged_in'] === true) {
    
    // Fetch global configuration settings
    $minCharge = 500;
    $chargePerLakh = 150;
    $dueDay = 10;
    
    try {
        $stmt = $db->query("SELECT setting_key, setting_value FROM global_settings");
        if ($stmt) {
            $settings = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
            if (isset($settings['owner_min_monthly_charge'])) $minCharge = $settings['owner_min_monthly_charge'];
            if (isset($settings['owner_charge_per_lakh'])) $chargePerLakh = $settings['owner_charge_per_lakh'];
            if (isset($settings['owner_due_day_of_month'])) $dueDay = $settings['owner_due_day_of_month'];
        }
    } catch (Exception $e) { }

    if ($view === 'dashboard') {
        // Stats
        // 1. Total Recharge Volume (Sales)
        $salesStmt = $db->query("SELECT SUM(requested_amount) FROM transactions WHERE status = 'Success'");
        $totalSales = (float)$salesStmt->fetchColumn();
        
        // 2. Net Profits Earned by Admin
        $profStmt = $db->query("SELECT SUM(admin_commission_earned) FROM transactions WHERE status = 'Success'");
        $totalProfit = (float)$profStmt->fetchColumn();

        // 3. Paid Charges collected
        $paidStmt = $db->query("SELECT SUM(calculated_charge) FROM software_billing WHERE status = 'Paid'");
        $totalCollected = (float)$paidStmt->fetchColumn();

        // 4. Outstanding Rent
        $unpaidStmt = $db->query("SELECT SUM(calculated_charge) FROM software_billing WHERE status = 'Unpaid'");
        $totalOutstanding = (float)$unpaidStmt->fetchColumn();

        // 5. Billing logs
        $billingList = $db->query("SELECT * FROM software_billing ORDER BY billing_month DESC")->fetchAll();
    }

    if ($view === 'admins') {
        // Fetch list of Superadmins
        $adminsList = $db->query("SELECT id, username, created_at FROM admins ORDER BY id ASC")->fetchAll();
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
    <title>Owner Console | Recharge API Mediator</title>
    <link rel="stylesheet" href="../assets/css/dashboard.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
</head>
<body>

<?php if ($view === 'login'): ?>
    <!-- LOGIN VIEW -->
    <div style="background-color: var(--bg-main); min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 2rem; background-image: radial-gradient(circle at 10% 20%, rgba(236, 72, 153, 0.08) 0%, transparent 40%), radial-gradient(circle at 80% 70%, rgba(139, 92, 246, 0.08) 0%, transparent 45%);">
        <div class="glass-panel" style="width: 100%; max-width: 420px; padding: 2.5rem; border-radius: 20px; box-shadow: 0 20px 40px rgba(0,0,0,0.4);">
            <div style="text-align: center; margin-bottom: 2rem;">
                <div style="width: 72px; height: 72px; margin: 0 auto 1rem; <?php echo !empty($brandingLogo) ? 'background: none;' : 'background: linear-gradient(135deg, var(--accent-pink), var(--accent-purple)); border-radius: 18px;'; ?> display: flex; align-items: center; justify-content: center; box-shadow: 0 0 20px rgba(236,72,153,0.3);">
                    <?php if (!empty($brandingLogo)): ?>
                        <img src="../<?php echo htmlspecialchars($brandingLogo); ?>" style="max-height: 72px; max-width: 100%; border-radius: 8px;" alt="Logo">
                    <?php else: ?>
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="color: white; width: 38px; height: 38px;">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                        </svg>
                    <?php endif; ?>
                </div>
                <h1 style="font-family: 'Plus Jakarta Sans', sans-serif; font-size: 1.5rem; font-weight: 800; color: var(--text-primary); margin-bottom: 0.25rem;">Owner Console</h1>
                <p style="font-size: 0.85rem; color: var(--text-secondary);">Licensing & Fee Management Portal</p>
            </div>

            <?php if (!empty($errorMsg)): ?>
                <div style="background: rgba(244, 63, 94, 0.1); color: var(--accent-pink); border: 1px solid rgba(244, 63, 94, 0.2); padding: 0.75rem 1rem; border-radius: 10px; font-size: 0.85rem; margin-bottom: 1.5rem;">
                    <?php echo htmlspecialchars($errorMsg); ?>
                </div>
            <?php endif; ?>

            <form action="index.php?view=login" method="POST">
                <input type="hidden" name="action" value="login">
                
                <div class="form-group">
                    <label class="form-label">Username</label>
                    <input type="text" name="username" class="form-control" placeholder="Enter owner username" required autocomplete="username">
                </div>
                
                <div class="form-group" style="margin-bottom: 1.75rem;">
                    <label class="form-label">Password</label>
                    <input type="password" name="password" class="form-control" placeholder="Enter security key" required autocomplete="current-password">
                </div>
                
                <button type="submit" class="btn" style="width: 100%; background: linear-gradient(135deg, var(--accent-pink), var(--accent-purple)); border: none; box-shadow: 0 4px 15px rgba(236,72,153,0.3); font-weight: 700;">
                    Authenticate Session
                </button>
            </form>
            <div style="margin-top: 1.5rem; font-size: 0.8rem; text-align: center; color: var(--text-secondary);">
                Go to <a href="../admin/index.php" style="color: var(--accent-cyan); text-decoration: none; font-weight: 600; transition: var(--transition-smooth);" onmouseover="this.style.color='var(--accent-pink)'" onmouseout="this.style.color='var(--accent-cyan)'">Admin Portal</a>
            </div>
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
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                        </svg>
                    <?php endif; ?>
                </div>
                <div class="brand-name">Owner Control</div>
            </div>
            
            <nav class="nav-menu">
                <a href="index.php?view=dashboard" class="nav-item <?php echo $view === 'dashboard' ? 'active' : ''; ?>">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z" />
                    </svg>
                    Billing Ledger
                </a>
                <a href="index.php?view=rules" class="nav-item <?php echo $view === 'rules' ? 'active' : ''; ?>">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4" />
                    </svg>
                    Licensing Rules
                </a>
                <a href="index.php?view=admins" class="nav-item <?php echo $view === 'admins' ? 'active' : ''; ?>">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z" />
                    </svg>
                    Administrators
                </a>
                <a href="index.php?view=security" class="nav-item <?php echo $view === 'security' ? 'active' : ''; ?>">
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
                <div class="user-profile-badge" style="border: 1px solid rgba(236, 72, 153, 0.15); background: rgba(236, 72, 153, 0.03);">
                    <div class="profile-avatar" style="background: linear-gradient(135deg, var(--accent-pink), var(--accent-purple));">O</div>
                    <div class="profile-info">
                        <span class="profile-name">System Owner</span>
                        <span class="profile-role">Root Privileges</span>
                    </div>
                </div>
            </div>
        </aside>
        
        <!-- MAIN -->
        <main class="main-content" style="padding-bottom: 20px;">
            
            <!-- HEADER -->
            <header class="top-header">
                <div>
                    <h1 class="page-title">
                        <?php 
                            if ($view === 'dashboard') echo 'Licensing Billing Logs';
                            if ($view === 'rules') echo 'Licensing Charge Rules Setup';
                            if ($view === 'admins') echo 'System Administrators Management';
                            if ($view === 'security') echo 'Security Profile Settings';
                        ?>
                    </h1>
                </div>
            </header>
            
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
                    <div class="stat-card">
                        <div class="stat-icon" style="color: var(--accent-cyan);">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6" />
                            </svg>
                        </div>
                        <div class="stat-label">Total Recharge Volume</div>
                        <div class="stat-val">₹<?php echo number_format($totalSales, 2); ?></div>
                        <div class="stat-trend trend-up">All-time success amount</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon" style="color: var(--accent-pink);">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                            </svg>
                        </div>
                        <div class="stat-label">Actual Admin Profits</div>
                        <div class="stat-val">₹<?php echo number_format($totalProfit, 2); ?></div>
                        <div class="stat-trend trend-up">Earned via commission margins</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon" style="color: var(--color-success);">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                            </svg>
                        </div>
                        <div class="stat-label">Collected Rent Charges</div>
                        <div class="stat-val" style="color: var(--color-success);">₹<?php echo number_format($totalCollected, 2); ?></div>
                        <div class="stat-trend trend-up">Total fees paid by Admin</div>
                    </div>
                    <div class="stat-card">
                        <div class="stat-icon" style="color: var(--accent-purple);">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                            </svg>
                        </div>
                        <div class="stat-label">Outstanding Unpaid Rent</div>
                        <div class="stat-val" style="color: var(--accent-pink);">₹<?php echo number_format($totalOutstanding, 2); ?></div>
                        <div class="stat-trend trend-up">Fees waiting for settlement</div>
                    </div>
                </div>
                
                <!-- LEDGER TABLE -->
                <div class="glass-panel" style="margin-top: 1.5rem;">
                    <div class="panel-header">
                        <h3 class="panel-title">Monthly Software Charges Ledger</h3>
                    </div>
                    <div class="table-responsive">
                        <table class="custom-table" id="billing-table">
                            <thead>
                                <tr>
                                    <th>Billing Month</th>
                                    <th>Sales Volume (₹)</th>
                                    <th>Rental Charge (₹)</th>
                                    <th>Due Date</th>
                                    <th>Extension Date</th>
                                    <th>Status</th>
                                    <th>Suspense Action</th>
                                    <th>Extensions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($billingList as $b): ?>
                                    <tr>
                                        <td style="font-weight: 700; color: var(--accent-cyan);"><?php echo date('F Y', strtotime($b['billing_month'] . '-01')); ?> (<?php echo $b['billing_month']; ?>)</td>
                                        <td style="font-weight: 600;">₹<?php echo number_format($b['total_recharge_amount'], 2); ?></td>
                                        <td style="font-size: 1.05rem; font-weight: 800; color: var(--text-primary);">₹<?php echo number_format($b['calculated_charge'], 2); ?></td>
                                        <td><?php echo date('d-M-Y', strtotime($b['due_date'])); ?></td>
                                        <td>
                                            <?php if ($b['extended_date']): ?>
                                                <span class="badge badge-warning" style="font-size: 0.8rem; padding: 0.25rem 0.5rem; background: rgba(245, 158, 11, 0.15); border: 1px solid rgba(245, 158, 11, 0.3); color: #f59e0b;">
                                                    <?php echo date('d-M-Y', strtotime($b['extended_date'])); ?>
                                                </span>
                                            <?php else: ?>
                                                <span style="color: var(--text-muted); font-size: 0.85rem;">None</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($b['status'] === 'Paid'): ?>
                                                <span class="badge badge-success">Paid</span>
                                            <?php else: ?>
                                                <?php 
                                                    $isOverdue = (date('Y-m-d') >= ($b['extended_date'] ?? $b['due_date']));
                                                ?>
                                                <span class="badge <?php echo $isOverdue ? 'badge-failed' : 'badge-warning'; ?>">
                                                    <?php echo $isOverdue ? 'Suspended (Overdue)' : 'Unpaid'; ?>
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <a href="index.php?action=toggle_billing_status&id=<?php echo $b['id']; ?>&current=<?php echo $b['status']; ?>" class="btn <?php echo $b['status'] === 'Paid' ? 'btn-danger' : 'btn-cyan'; ?>" style="padding: 0.35rem 0.75rem; font-size: 0.75rem; <?php echo $b['status'] === 'Paid' ? 'background: #f43f5e; border:none;' : ''; ?>">
                                                Mark as <?php echo $b['status'] === 'Paid' ? 'Unpaid' : 'Paid'; ?>
                                            </a>
                                        </td>
                                        <td>
                                            <div style="display: flex; gap: 0.35rem;">
                                                <button class="btn btn-primary" style="padding: 0.35rem 0.75rem; font-size: 0.75rem; background: linear-gradient(135deg, var(--accent-pink), var(--accent-purple)); border:none;" onclick="openExtendModal(<?php echo $b['id']; ?>, '<?php echo $b['billing_month']; ?>', '<?php echo $b['extended_date'] ?? ''; ?>')">
                                                    Extend Date
                                                </button>
                                                <?php if ($b['extended_date']): ?>
                                                    <form action="index.php?view=dashboard" method="POST" style="display: inline;">
                                                        <input type="hidden" name="action" value="extend_due_date">
                                                        <input type="hidden" name="billing_id" value="<?php echo $b['id']; ?>">
                                                        <input type="hidden" name="extended_date" value="">
                                                        <button type="submit" class="btn" style="padding: 0.35rem 0.75rem; font-size: 0.75rem; background: rgba(255,255,255,0.05); border: 1px solid var(--border-color);">
                                                            Clear
                                                        </button>
                                                    </form>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- EXTENSION MODAL -->
                <div class="modal-overlay" id="extend-modal">
                    <div class="modal-content" style="max-width: 400px;">
                        <h3 class="modal-title">Extend API Suspension Date</h3>
                        <form action="index.php?view=dashboard" method="POST">
                            <input type="hidden" name="action" value="extend_due_date">
                            <input type="hidden" name="billing_id" id="extend-billing-id">
                            
                            <div class="form-group">
                                <label class="form-label">Billing Month</label>
                                <input type="text" id="extend-month-label" class="form-control" readonly style="background: rgba(0,0,0,0.15); font-weight: 700;">
                            </div>
                            
                            <div class="form-group">
                                <label class="form-label">New Temporary Extension Date</label>
                                <input type="date" name="extended_date" id="extend-date-input" class="form-control" required min="<?php echo date('Y-m-d'); ?>">
                                <span style="font-size: 0.75rem; color: var(--text-muted); margin-top: 0.5rem; display: block;">The API will remain functional until this date, after which it will suspend automatically if status is still Unpaid.</span>
                            </div>
                            
                            <div class="modal-footer" style="margin-top: 1.5rem;">
                                <button type="button" class="btn" onclick="closeExtendModal()">Cancel</button>
                                <button type="submit" class="btn btn-cyan">Save Extension</button>
                            </div>
                        </form>
                    </div>
                </div>

                <script>
                function openExtendModal(id, month, currentDate) {
                    document.getElementById('extend-billing-id').value = id;
                    document.getElementById('extend-month-label').value = month;
                    document.getElementById('extend-date-input').value = currentDate;
                    document.getElementById('extend-modal').classList.add('active');
                }
                function closeExtendModal() {
                    document.getElementById('extend-modal').classList.remove('active');
                }
                $(document).ready(function() {
                    $('#billing-table').DataTable({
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

            <?php elseif ($view === 'rules'): ?>
                <!-- RULES VIEW -->
                <div class="glass-panel" style="max-width: 600px; margin: 0 auto;">
                    <div class="panel-header" style="margin-bottom: 1.5rem;">
                        <h3 class="panel-title">Licensing Rent Charge Configuration</h3>
                    </div>
                    
                    <form action="index.php?view=rules" method="POST">
                        <input type="hidden" name="action" value="update_settings">
                        
                        <div class="form-group">
                            <label class="form-label">Minimum Monthly Charge (₹)</label>
                            <input type="number" step="0.01" name="min_charge" class="form-control" value="<?php echo htmlspecialchars($minCharge); ?>" required>
                            <span style="font-size: 0.75rem; color: var(--text-muted); margin-top: 0.25rem; display: block;">The baseline charge billed to the Superadmin each month, even if transaction volume is zero.</span>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Volume Charge Rate (₹ per 1 Lakh Volume)</label>
                            <input type="number" step="0.01" name="charge_per_lakh" class="form-control" value="<?php echo htmlspecialchars($chargePerLakh); ?>" required>
                            <span style="font-size: 0.75rem; color: var(--text-muted); margin-top: 0.25rem; display: block;">Charge added per 100,000 INR of successful recharge volume. Formula: MinMonthlyCharge + ((TotalRechargeAmount / 100,000) * ChargeRate).</span>
                        </div>

                        <div class="form-group">
                            <label class="form-label">Standard Suspend Due Day of Month</label>
                            <input type="number" name="due_day" class="form-control" value="<?php echo htmlspecialchars($dueDay); ?>" min="1" max="28" required>
                            <span style="font-size: 0.75rem; color: var(--text-muted); margin-top: 0.25rem; display: block;">The day of the following month on which the API shuts down automatically if the bill is unpaid (e.g. 10th of next month).</span>
                        </div>

                        <button type="submit" class="btn btn-cyan" style="margin-top: 1.5rem; width: 100%;">Save Licensing Charge Configuration</button>
                    </form>
                </div>

            <?php elseif ($view === 'admins'): ?>
                <!-- ADMINS VIEW -->
                <div class="glass-panel">
                    <div class="panel-header">
                        <h3 class="panel-title">System Administrators</h3>
                    </div>
                    <div class="table-responsive">
                        <table class="custom-table">
                            <thead>
                                <tr>
                                    <th>Admin ID</th>
                                    <th>Username</th>
                                    <th>Registered Date</th>
                                    <th>Security Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($adminsList as $a): ?>
                                    <tr>
                                        <td style="font-weight: 700;"><?php echo $a['id']; ?></td>
                                        <td><code><?php echo htmlspecialchars($a['username']); ?></code></td>
                                        <td><?php echo date('d-M-Y H:i:s', strtotime($a['created_at'])); ?></td>
                                        <td>
                                            <button class="btn btn-cyan" style="padding: 0.35rem 0.75rem; font-size: 0.75rem; background: linear-gradient(135deg, var(--accent-pink), var(--accent-purple)); border:none;" onclick="openResetModal(<?php echo $a['id']; ?>, '<?php echo htmlspecialchars(addslashes($a['username'])); ?>')">
                                                Reset Password
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- ADMIN RESET PASSWORD MODAL -->
                <div class="modal-overlay" id="reset-modal">
                    <div class="modal-content" style="max-width: 400px;">
                        <h3 class="modal-title">Reset Administrator Password</h3>
                        <form action="index.php?view=admins" method="POST">
                            <input type="hidden" name="action" value="reset_admin_password">
                            <input type="hidden" name="admin_id" id="reset-admin-id">
                            
                            <div class="form-group">
                                <label class="form-label">Administrator Account</label>
                                <input type="text" id="reset-admin-username" class="form-control" readonly style="background: rgba(0,0,0,0.15); font-weight: 700;">
                            </div>
                            
                            <div class="form-group">
                                <label class="form-label">New Password</label>
                                <input type="password" name="new_password" class="form-control" required placeholder="Enter new access key" autocomplete="new-password">
                            </div>

                            <div class="form-group">
                                <label class="form-label">Confirm New Password</label>
                                <input type="password" name="confirm_password" class="form-control" required placeholder="Verify new access key" autocomplete="new-password">
                            </div>
                            
                            <div class="modal-footer" style="margin-top: 1.5rem;">
                                <button type="button" class="btn" onclick="closeResetModal()">Cancel</button>
                                <button type="submit" class="btn btn-cyan">Reset Password</button>
                            </div>
                        </form>
                    </div>
                </div>

                <script>
                function openResetModal(id, username) {
                    document.getElementById('reset-admin-id').value = id;
                    document.getElementById('reset-admin-username').value = username;
                    document.getElementById('reset-modal').classList.add('active');
                }
                function closeResetModal() {
                    document.getElementById('reset-modal').classList.remove('active');
                }
                </script>

            <?php elseif ($view === 'security'): ?>
                <!-- OWNER PASSWORD CHANGE -->
                <div class="glass-panel" style="max-width: 500px; margin: 0 auto;">
                    <div class="panel-header" style="margin-bottom: 1.5rem;">
                        <h3 class="panel-title">Change Owner Login Password</h3>
                    </div>
                    
                    <form action="index.php?view=security" method="POST">
                        <input type="hidden" name="action" value="change_owner_password">
                        
                        <div class="form-group">
                            <label class="form-label">Current Password</label>
                            <input type="password" name="current_password" class="form-control" placeholder="Enter current owner password" required autocomplete="current-password">
                        </div>

                        <div class="form-group">
                            <label class="form-label">New Password</label>
                            <input type="password" name="new_password" class="form-control" placeholder="Enter new security key" required autocomplete="new-password">
                        </div>

                        <div class="form-group">
                            <label class="form-label">Confirm New Password</label>
                            <input type="password" name="confirm_password" class="form-control" placeholder="Confirm new security key" required autocomplete="new-password">
                        </div>

                        <button type="submit" class="btn btn-cyan" style="margin-top: 1.5rem; width: 100%;">Update Owner Password</button>
                    </form>
                </div>
            <?php endif; ?>

            <!-- FOOTER -->
            <footer style="margin-top: 40px; padding: 20px; border-top: 1px solid var(--border-color); text-align: center; font-size: 0.8rem; color: var(--text-muted);">
                Powered By <a href="https://www.sandslab.com" target="_blank" style="color: var(--accent-cyan); text-decoration: none; font-weight: 600;">SaNDS Lab</a>. All Rights Reserved.
            </footer>

        </main>
    </div>
<?php endif; ?>

<script>
// Global Theme Toggle Mechanism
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
// Init Toggle Btn icon on load
window.addEventListener('DOMContentLoaded', () => {
    const btn = document.getElementById('theme-toggle-btn');
    if (btn) {
        btn.innerText = document.documentElement.classList.contains('light-theme') ? '🌙' : '☀️';
    }
});
</script>
</body>
</html>
