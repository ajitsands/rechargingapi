<?php
/**
 * Database Setup & Installation Wizard for Recharge API Mediator
 */
$configFile = __DIR__ . '/config/db.php';
$step = isset($_POST['step']) ? (int)$_POST['step'] : 1;
$error = '';
$success = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $step === 2) {
    $db_host = trim($_POST['db_host']);
    $db_user = trim($_POST['db_user']);
    $db_pass = $_POST['db_pass'];
    $db_name = trim($_POST['db_name']);

    if (empty($db_host) || empty($db_user) || empty($db_name)) {
        $error = 'All fields except Database Password are required.';
    } else {
        // Attempt database connection
        try {
            // Test connection first
            $dsn = "mysql:host=$db_host;charset=utf8mb4";
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ];
            $tempPdo = new PDO($dsn, $db_user, $db_pass, $options);
            
            // Create database if not exists
            $tempPdo->exec("CREATE DATABASE IF NOT EXISTS `$db_name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $tempPdo = null; // Close connection
            
            // Rewrite config/db.php
            if (!file_exists($configFile)) {
                throw new Exception("Configuration file not found at: config/db.php");
            }
            
            $configContent = file_get_contents($configFile);
            
            // Use regex to replace define statements securely
            $configContent = preg_replace(
                "/define\(\s*'DB_HOST'\s*,\s*'.*?'\s*\);/", 
                "define('DB_HOST', " . var_export($db_host, true) . ");", 
                $configContent
            );
            $configContent = preg_replace(
                "/define\(\s*'DB_USER'\s*,\s*'.*?'\s*\);/", 
                "define('DB_USER', " . var_export($db_user, true) . ");", 
                $configContent
            );
            $configContent = preg_replace(
                "/define\(\s*'DB_PASS'\s*,\s*'.*?'\s*\);/", 
                "define('DB_PASS', " . var_export($db_pass, true) . ");", 
                $configContent
            );
            $configContent = preg_replace(
                "/define\(\s*'DB_NAME'\s*,\s*'.*?'\s*\);/", 
                "define('DB_NAME', " . var_export($db_name, true) . ");", 
                $configContent
            );
            
            if (file_put_contents($configFile, $configContent) === false) {
                throw new Exception("Unable to write changes to config/db.php. Check folder permissions.");
            }
            
            // Include db.php and invoke connection to run the auto-installer schema checks
            require_once $configFile;
            
            // Run system connection and schema check
            $db = getDBConnection();
            
            $success = true;
            
            // Attempt to self-delete the installer for security
            @unlink(__FILE__);
            
        } catch (Exception $e) {
            $error = 'Installation failed: ' . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Database Installation Wizard | mediator</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg-main: #06080f;
            --bg-card: rgba(17, 20, 36, 0.55);
            --border-color: rgba(255, 255, 255, 0.08);
            --border-color-glow: rgba(139, 92, 246, 0.35);
            --accent-purple: #8b5cf6;
            --accent-purple-glow: rgba(139, 92, 246, 0.4);
            --accent-cyan: #06b6d4;
            --accent-cyan-glow: rgba(6, 182, 212, 0.4);
            --accent-pink: #ec4899;
            --text-primary: #f8fafc;
            --text-secondary: #94a3b8;
            --font-heading: 'Plus Jakarta Sans', sans-serif;
            --font-body: 'Inter', sans-serif;
            --glass-blur: blur(14px) saturate(180%);
            --transition-smooth: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            background-color: var(--bg-main);
            color: var(--text-primary);
            font-family: var(--font-body);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 2rem;
            background-image: 
                radial-gradient(circle at 10% 20%, rgba(139, 92, 246, 0.12) 0%, transparent 40%),
                radial-gradient(circle at 80% 70%, rgba(6, 182, 212, 0.12) 0%, transparent 45%);
            background-attachment: fixed;
        }

        .installer-container {
            width: 100%;
            max-width: 520px;
            background: rgba(10, 12, 22, 0.85);
            border: 1px solid var(--border-color);
            border-radius: 24px;
            padding: 2.5rem;
            backdrop-filter: var(--glass-blur);
            box-shadow: 0 20px 50px rgba(0, 0, 0, 0.4), 0 0 30px rgba(139, 92, 246, 0.1);
            animation: slideUp 0.5s ease-out;
        }

        @keyframes slideUp {
            from { opacity: 0; transform: translateY(20px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .header {
            text-align: center;
            margin-bottom: 2rem;
        }

        .logo {
            width: 72px;
            height: 72px;
            margin: 0 auto 1.25rem;
            background: linear-gradient(135deg, var(--accent-purple), var(--accent-cyan));
            border-radius: 18px;
            display: flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 0 20px var(--accent-purple-glow);
        }

        .logo svg {
            color: white;
            width: 38px;
            height: 38px;
        }

        .title {
            font-family: var(--font-heading);
            font-size: 1.5rem;
            font-weight: 800;
            color: var(--text-primary);
            margin-bottom: 0.5rem;
        }

        .subtitle {
            font-size: 0.875rem;
            color: var(--text-secondary);
        }

        .form-group {
            margin-bottom: 1.25rem;
        }

        .form-label {
            display: block;
            font-size: 0.85rem;
            font-weight: 600;
            color: var(--text-secondary);
            margin-bottom: 0.5rem;
        }

        .form-control {
            width: 100%;
            background: rgba(0, 0, 0, 0.25);
            border: 1px solid var(--border-color);
            border-radius: 10px;
            padding: 0.75rem 1rem;
            color: var(--text-primary);
            font-family: var(--font-body);
            font-size: 0.9rem;
            outline: none;
            transition: var(--transition-smooth);
        }

        .form-control:focus {
            border-color: var(--accent-purple);
            box-shadow: 0 0 0 2px rgba(139, 92, 246, 0.15);
            background: rgba(0, 0, 0, 0.35);
        }

        .alert {
            padding: 0.75rem 1rem;
            border-radius: 10px;
            font-size: 0.85rem;
            margin-bottom: 1.5rem;
            border: 1px solid transparent;
        }

        .alert-danger {
            background: rgba(244, 63, 94, 0.1);
            color: var(--accent-pink);
            border-color: rgba(244, 63, 94, 0.2);
        }

        .alert-success {
            background: rgba(16, 185, 129, 0.1);
            color: #10b981;
            border-color: rgba(16, 185, 129, 0.2);
            text-align: center;
        }

        .btn {
            width: 100%;
            padding: 0.75rem;
            background: linear-gradient(135deg, var(--accent-purple), var(--accent-cyan));
            color: white;
            border: none;
            border-radius: 10px;
            font-size: 0.9rem;
            font-weight: 700;
            cursor: pointer;
            box-shadow: 0 4px 15px var(--accent-purple-glow);
            transition: var(--transition-smooth);
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
        }

        .btn:hover {
            transform: translateY(-1px);
            box-shadow: 0 6px 20px rgba(139, 92, 246, 0.55);
        }

        .card-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1rem;
            margin-top: 1.5rem;
        }

        .btn-outline {
            background: transparent;
            border: 1px solid var(--border-color);
            color: var(--text-primary);
            box-shadow: none;
        }

        .btn-outline:hover {
            background: rgba(255, 255, 255, 0.03);
            border-color: var(--text-secondary);
            box-shadow: none;
        }

        .loader {
            border: 3px solid rgba(255, 255, 255, 0.1);
            border-radius: 50%;
            border-top: 3px solid white;
            width: 20px;
            height: 20px;
            animation: spin 1s linear infinite;
            display: none;
        }

        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }
    </style>
</head>
<body>

    <div class="installer-container">
        <div class="header">
            <div class="logo">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 7v10c0 2.21 3.582 4 8 4s8-1.79 8-4V7M4 7c0 2.21 3.582 4 8 4s8-1.79 8-4M4 7c0-2.21 3.582-4 8-4s8 1.79 8 4m0 5c0 2.21-3.582 4-8 4s-8-1.79-8-4" />
                </svg>
            </div>
            <h1 class="title">Database Installation</h1>
            <p class="subtitle">Configure your production database settings</p>
        </div>

        <?php if ($error): ?>
            <div class="alert alert-danger"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <?php if ($success): ?>
            <div class="alert alert-success">
                <p style="font-weight: 700; margin-bottom: 0.5rem; font-size: 1rem;">Setup Completed Successfully!</p>
                <p style="font-size: 0.8rem; opacity: 0.9;">Database tables have been created and seeded. The <strong>install.php</strong> file has been deleted automatically for security reasons.</p>
            </div>
            
            <div class="card-row">
                <a href="vendor/index.php" style="text-decoration: none;">
                    <button class="btn btn-outline" style="width: 100%;">Vendor Portal</button>
                </a>
                <a href="admin/index.php" style="text-decoration: none;">
                    <button class="btn" style="width: 100%;">Admin Panel</button>
                </a>
            </div>
        <?php else: ?>
            <form action="install.php" method="POST" id="installForm">
                <input type="hidden" name="step" value="2">
                
                <div class="form-group">
                    <label class="form-label">Database Host</label>
                    <input type="text" name="db_host" class="form-control" value="localhost" placeholder="e.g. localhost or 127.0.0.1" required>
                </div>
                
                <div class="form-group">
                    <label class="form-label">Database Username</label>
                    <input type="text" name="db_user" class="form-control" placeholder="e.g. root" required>
                </div>
                
                <div class="form-group">
                    <label class="form-label">Database Password</label>
                    <input type="password" name="db_pass" class="form-control" placeholder="Database password (leave empty if none)">
                </div>
                
                <div class="form-group">
                    <label class="form-label">Database Name</label>
                    <input type="text" name="db_name" class="form-control" value="recharging_db" placeholder="e.g. recharging_db" required>
                </div>
                
                <button type="submit" class="btn" id="submitBtn" style="margin-top: 1.5rem;">
                    <div class="loader" id="btnLoader"></div>
                    <span id="btnText">Connect & Deploy Database</span>
                </button>
            </form>
            
            <script>
                document.getElementById('installForm').addEventListener('submit', function() {
                    document.getElementById('btnText').innerText = 'Deploying...';
                    document.getElementById('btnLoader').style.display = 'block';
                    document.getElementById('submitBtn').disabled = true;
                });
            </script>
        <?php endif; ?>
    </div>

</body>
</html>
