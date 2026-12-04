<?php
/**
 * Root Portal & Redirect Manager
 */
$configExists = file_exists(__DIR__ . '/config/db.php');
$installExists = file_exists(__DIR__ . '/install.php');

// Try to load branding name from DB if config exists
$brandingName = 'Recharge Mediator';
$brandingLogo = 'uploads/ecpayments_logo.png';
if ($configExists) {
    try {
        require_once __DIR__ . '/config/db.php';
        
        // Connect to MySQL server manually to test connection status. 
        // This avoids calling getDBConnection() which exits with 500 JSON on connection failure.
        $testDsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4";
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 2, // fast timeout
        ];
        $testPdo = new PDO($testDsn, DB_USER, DB_PASS, $options);
        
        $stmt = $testPdo->query("SELECT setting_key, setting_value FROM global_settings");
        $settings = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        if (!empty($settings['branding_name'])) {
            $brandingName = $settings['branding_name'];
        }
        if (!empty($settings['branding_logo'])) {
            $brandingLogo = $settings['branding_logo'];
        }
        $testPdo = null;
    } catch (Exception $e) {
        // Fallback silently if DB is offline or not configured
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($brandingName); ?> | Entry Portal</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg-main: #0b0f19;
            --bg-card: rgba(17, 24, 39, 0.6);
            --border-color: rgba(255, 255, 255, 0.08);
            --text-primary: #f3f4f6;
            --text-secondary: #9ca3af;
            --accent-cyan: #06b6d4;
            --accent-purple: #8b5cf6;
            --accent-pink: #ec4899;
            --font-main: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            --transition-smooth: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            background-color: var(--bg-main);
            color: var(--text-primary);
            font-family: var(--font-main);
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
            overflow-x: hidden;
            position: relative;
            padding: 2rem 1rem;
        }

        /* Ambient Glow Backgrounds */
        body::before {
            content: '';
            position: absolute;
            width: 400px;
            height: 400px;
            background: radial-gradient(circle, rgba(6, 182, 212, 0.15) 0%, rgba(0, 0, 0, 0) 70%);
            top: -100px;
            left: -100px;
            z-index: 0;
            pointer-events: none;
        }

        body::after {
            content: '';
            position: absolute;
            width: 500px;
            height: 500px;
            background: radial-gradient(circle, rgba(139, 92, 246, 0.12) 0%, rgba(0, 0, 0, 0) 70%);
            bottom: -150px;
            right: -150px;
            z-index: 0;
            pointer-events: none;
        }

        .portal-container {
            width: 100%;
            max-width: 900px;
            z-index: 10;
            text-align: center;
        }

        .header {
            margin-bottom: 3rem;
            animation: fadeInDown 0.8s ease-out;
        }

        .header-logo {
            max-height: 96px;
            max-width: 240px;
            width: auto;
            height: auto;
            margin-bottom: 1rem;
            object-fit: contain;
        }

        .header h1 {
            font-size: 2.75rem;
            font-weight: 800;
            letter-spacing: -0.03em;
            background: linear-gradient(135deg, #ffffff 30%, #a78bfa 100%);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            margin-bottom: 0.75rem;
        }

        .header p {
            color: var(--text-secondary);
            font-size: 1.1rem;
            font-weight: 500;
        }

        .portal-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
            gap: 2rem;
            margin-bottom: 3rem;
            animation: fadeInUp 0.8s ease-out 0.2s both;
        }

        .portal-card {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 20px;
            padding: 2.25rem 2rem;
            text-decoration: none;
            color: inherit;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: space-between;
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
            transition: var(--transition-smooth);
            position: relative;
            overflow: hidden;
            box-shadow: 0 10px 30px -10px rgba(0, 0, 0, 0.5);
        }

        .portal-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: linear-gradient(180deg, rgba(255, 255, 255, 0.03) 0%, rgba(255, 255, 255, 0) 100%);
            pointer-events: none;
        }

        .portal-card:hover {
            transform: translateY(-8px);
            border-color: rgba(255, 255, 255, 0.2);
            box-shadow: 0 20px 40px -15px rgba(0, 0, 0, 0.7);
        }

        .card-cyan:hover {
            box-shadow: 0 0 30px -5px rgba(6, 182, 212, 0.25), 0 20px 40px -15px rgba(0, 0, 0, 0.7);
            border-color: rgba(6, 182, 212, 0.4);
        }

        .card-purple:hover {
            box-shadow: 0 0 30px -5px rgba(139, 92, 246, 0.25), 0 20px 40px -15px rgba(0, 0, 0, 0.7);
            border-color: rgba(139, 92, 246, 0.4);
        }

        .card-pink:hover {
            box-shadow: 0 0 30px -5px rgba(236, 72, 153, 0.25), 0 20px 40px -15px rgba(0, 0, 0, 0.7);
            border-color: rgba(236, 72, 153, 0.4);
        }

        .card-icon {
            width: 64px;
            height: 64px;
            border-radius: 16px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 1.5rem;
            transition: var(--transition-smooth);
        }

        .card-cyan .card-icon {
            background: rgba(6, 182, 212, 0.1);
            color: var(--accent-cyan);
            border: 1px solid rgba(6, 182, 212, 0.2);
        }

        .card-purple .card-icon {
            background: rgba(139, 92, 246, 0.1);
            color: var(--accent-purple);
            border: 1px solid rgba(139, 92, 246, 0.2);
        }

        .card-pink .card-icon {
            background: rgba(236, 72, 153, 0.1);
            color: var(--accent-pink);
            border: 1px solid rgba(236, 72, 153, 0.2);
        }

        .portal-card:hover .card-icon {
            transform: scale(1.1) rotate(2deg);
        }

        .card-cyan:hover .card-icon {
            background: var(--accent-cyan);
            color: #000;
        }

        .card-purple:hover .card-icon {
            background: var(--accent-purple);
            color: #fff;
        }

        .card-pink:hover .card-icon {
            background: var(--accent-pink);
            color: #fff;
        }

        .card-title {
            font-size: 1.35rem;
            font-weight: 700;
            margin-bottom: 0.5rem;
            color: #fff;
        }

        .card-description {
            font-size: 0.9rem;
            color: var(--text-secondary);
            line-height: 1.5;
            margin-bottom: 1.5rem;
        }

        .card-btn {
            font-size: 0.85rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            display: flex;
            align-items: center;
            gap: 0.5rem;
            transition: var(--transition-smooth);
        }

        .card-cyan .card-btn { color: var(--accent-cyan); }
        .card-purple .card-btn { color: var(--accent-purple); }
        .card-pink .card-btn { color: var(--accent-pink); }

        .card-btn svg {
            width: 16px;
            height: 16px;
            transition: var(--transition-smooth);
        }

        .portal-card:hover .card-btn svg {
            transform: translateX(4px);
        }

        /* Setup / Install Notice */
        .setup-notice {
            background: rgba(6, 182, 212, 0.06);
            border: 1px solid rgba(6, 182, 212, 0.18);
            border-radius: 16px;
            padding: 1.25rem 2rem;
            display: inline-flex;
            align-items: center;
            gap: 1rem;
            margin-bottom: 2rem;
            max-width: 100%;
            text-align: left;
            animation: fadeIn 0.8s ease-out;
        }

        .setup-notice-icon {
            background: rgba(6, 182, 212, 0.12);
            color: var(--accent-cyan);
            width: 42px;
            height: 42px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .setup-notice-content h4 {
            font-size: 0.95rem;
            font-weight: 700;
            color: #fff;
            margin-bottom: 0.15rem;
        }

        .setup-notice-content p {
            font-size: 0.82rem;
            color: var(--text-secondary);
        }

        .setup-notice-btn {
            background: var(--accent-cyan);
            color: #000;
            text-decoration: none;
            padding: 0.5rem 1rem;
            border-radius: 8px;
            font-size: 0.82rem;
            font-weight: 700;
            transition: var(--transition-smooth);
            white-space: nowrap;
        }

        .setup-notice-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(6, 182, 212, 0.35);
        }

        .footer {
            font-size: 0.8rem;
            color: var(--text-secondary);
            margin-top: auto;
            border-top: 1px solid var(--border-color);
            padding-top: 1.5rem;
            width: 100%;
            max-width: 900px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            animation: fadeIn 0.8s ease-out 0.4s both;
        }

        .footer a {
            color: var(--accent-cyan);
            text-decoration: none;
            font-weight: 600;
        }

        .footer a:hover {
            color: var(--accent-pink);
        }

        /* Animations */
        @keyframes fadeInDown {
            from {
                opacity: 0;
                transform: translateY(-20px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        @keyframes fadeInUp {
            from {
                opacity: 0;
                transform: translateY(20px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        @keyframes fadeIn {
            from { opacity: 0; }
            to { opacity: 1; }
        }

        @media (max-width: 600px) {
            .header h1 {
                font-size: 2.2rem;
            }
            .setup-notice {
                flex-direction: column;
                text-align: center;
                align-items: center;
            }
            .footer {
                flex-direction: column;
                gap: 0.75rem;
                text-align: center;
            }
        }
    </style>
</head>
<body>

    <div class="portal-container">
        
        <div class="header">
            <?php if (!empty($brandingLogo)): ?>
                <img src="<?php echo htmlspecialchars($brandingLogo); ?>" class="header-logo" alt="<?php echo htmlspecialchars($brandingName); ?> Logo">
            <?php endif; ?>
            <h1><?php echo htmlspecialchars($brandingName); ?></h1>
            <p>Select a portal dashboard below to enter the application</p>
        </div>

        <?php if ($installExists): ?>
            <!-- Installation Notice -->
            <div class="setup-notice">
                <div class="setup-notice-icon">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width: 22px; height: 22px;">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z" />
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                    </svg>
                </div>
                <div class="setup-notice-content">
                    <h4>Database Not Configured?</h4>
                    <p>The system auto-detected <code>install.php</code>. Run the installer to configure your database connection.</p>
                </div>
                <a href="install.php" class="setup-notice-btn">Run Setup Wizard</a>
            </div>
        <?php endif; ?>

        <div class="portal-grid">
            
            <!-- Vendor Portal -->
            <a href="vendor/index.php" class="portal-card card-cyan">
                <div style="display: flex; flex-direction: column; align-items: center;">
                    <div class="card-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width: 32px; height: 32px;">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 11V7a4 4 0 00-8 0v4M5 9h14l1 12H4L5 9z" />
                        </svg>
                    </div>
                    <h3 class="card-title">Vendor Portal</h3>
                    <p class="card-description">For retail partners and agent vendors to manage balances, request recharges, check statuses, and configure API integrations.</p>
                </div>
                <div class="card-btn">
                    Open Dashboard 
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                    </svg>
                </div>
            </a>

            <!-- Admin Portal -->
            <a href="admin/index.php" class="portal-card card-purple">
                <div style="display: flex; flex-direction: column; align-items: center;">
                    <div class="card-icon">
                        <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="width: 32px; height: 32px;">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4" />
                        </svg>
                    </div>
                    <h3 class="card-title">Admin Portal</h3>
                    <p class="card-description">Control panel to configure packages, manage operator margins, credit vendor wallets, monitor logs, and manage dynamic API integrations.</p>
                </div>
                <div class="card-btn">
                    Manage System
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                    </svg>
                </div>
            </a>
        </div>

        <div class="footer">
            <div>
                &copy; <?php echo date('Y'); ?> <strong><?php echo htmlspecialchars($brandingName); ?></strong>. All Rights Reserved.
            </div>
            <div>
                Powered by <a href="https://www.sandslab.com" target="_blank" rel="noopener noreferrer">SaNDS Lab</a>
            </div>
        </div>

    </div>

</body>
</html>
