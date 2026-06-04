<?php
/**
 * Database Connection & Auto-Installation Configuration
 */

// Database configuration settings
define('DB_HOST', 'localhost');
define('DB_USER', 'root');
define('DB_PASS', 'S@nds1@b');
define('DB_NAME', 'recharging_db');

// Secure Session Start if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * Returns a secure PDO database instance.
 * Automatically runs the database and table installer on the first invocation.
 * 
 * @return PDO
 */
function getDBConnection()
{
    static $pdo = null;

    if ($pdo !== null) {
        return $pdo;
    }

    try {
        // First, connect to MySQL server without database to check/create database
        $dsn = "mysql:host=" . DB_HOST . ";charset=utf8mb4";
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        $tempPdo = new PDO($dsn, DB_USER, DB_PASS, $options);

        // Create database if it does not exist
        $tempPdo->exec("CREATE DATABASE IF NOT EXISTS `" . DB_NAME . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $tempPdo = null; // Close temporary connection

        // Re-connect to the actual database
        $actualDsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4";
        $pdo = new PDO($actualDsn, DB_USER, DB_PASS, $options);

        // Auto-run schema installer if tables do not exist
        checkAndInstallSchema($pdo);

        // Self-healing database migration: Auto-create api_logs table if it does not exist
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS api_logs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                transaction_id INT NULL,
                log_type ENUM('downstream', 'upstream') NOT NULL,
                api_endpoint VARCHAR(255) NOT NULL,
                request_headers TEXT NULL,
                request_payload TEXT NULL,
                response_payload TEXT NULL,
                response_code INT DEFAULT 200,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (transaction_id) REFERENCES transactions(id) ON DELETE SET NULL
            ) ENGINE=InnoDB;
        ");

        // Self-healing database migration: Alter products to add company_id if not exists
        try {
            $pdo->exec("ALTER TABLE products ADD COLUMN company_id INT DEFAULT 1");
        } catch (Exception $e) {
            // Column already exists, ignore
        }

        // Self-healing database migration: Alter products to add status if not exists
        try {
            $pdo->exec("ALTER TABLE products ADD COLUMN status ENUM('active', 'inactive') DEFAULT 'active'");
        } catch (Exception $e) {
            // Column already exists, ignore
        }

        // Self-healing database migration: Create commission_packages table
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS commission_packages (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(100) UNIQUE NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB;
        ");

        // Self-healing database migration: Create package_commissions table
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS package_commissions (
                id INT AUTO_INCREMENT PRIMARY KEY,
                package_id INT NOT NULL,
                product_id INT NOT NULL,
                selling_commission DECIMAL(5, 2) NOT NULL DEFAULT 0.00,
                status ENUM('active', 'inactive') DEFAULT 'active',
                FOREIGN KEY (package_id) REFERENCES commission_packages(id) ON DELETE CASCADE,
                FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
                UNIQUE KEY (package_id, product_id)
            ) ENGINE=InnoDB;
        ");

        // Self-healing database migration: Add status column to package_commissions if not exists
        try {
            $pdo->exec("ALTER TABLE package_commissions ADD COLUMN status ENUM('active', 'inactive') DEFAULT 'active'");
        } catch (Exception $e) {
            // Column already exists, ignore
        }

        // Self-healing database migration: Alter vendors table to add package_id column
        try {
            $pdo->exec("ALTER TABLE vendors ADD COLUMN package_id INT NULL");
        } catch (Exception $e) {
            // Column already exists, ignore
        }

        // Self-healing database migration: Add foreign key constraint to vendors table
        try {
            $pdo->exec("ALTER TABLE vendors ADD CONSTRAINT fk_vendor_package FOREIGN KEY (package_id) REFERENCES commission_packages(id) ON DELETE SET NULL");
        } catch (Exception $e) {
            // Constraint or foreign key already exists, ignore
        }

        // Self-healing database migration: Alter vendors table to add logo column if not exists
        try {
            $pdo->exec("ALTER TABLE vendors ADD COLUMN logo VARCHAR(255) DEFAULT NULL");
        } catch (Exception $e) {
            // Column already exists, ignore
        }

        // Self-healing database migration: Alter vendors table to add rent_due column if not exists
        try {
            $pdo->exec("ALTER TABLE vendors ADD COLUMN rent_due DECIMAL(15, 2) DEFAULT 0.00");
        } catch (Exception $e) {
            // Column already exists, ignore
        }

        // Self-healing database migration: Create global_settings table
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS global_settings (
                setting_key VARCHAR(100) PRIMARY KEY,
                setting_value TEXT
            ) ENGINE=InnoDB;
        ");

        // Seed default global settings
        $pdo->exec("INSERT IGNORE INTO global_settings (setting_key, setting_value) VALUES 
            ('branding_name', 'CyberRecharge Mediator'),
            ('branding_logo', '')
        ");

        // Self-healing database migration: Create owners table
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS owners (
                id INT AUTO_INCREMENT PRIMARY KEY,
                username VARCHAR(50) UNIQUE NOT NULL,
                password_hash VARCHAR(255) NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB;
        ");

        // Seed default Owner user (owner / owner123)
        $pdo->exec("
            INSERT INTO owners (id, username, password_hash) VALUES 
            (1, 'owner', '\$2y\$10\$zQuDxlNRpuAHm8nuBr6CKunPk1ebCrDqg9Jwde6ftyOSc03gvqNuC')
            ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash)
        ");

        // Self-healing database migration: Create software_billing table
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS software_billing (
                id INT AUTO_INCREMENT PRIMARY KEY,
                billing_month VARCHAR(7) UNIQUE NOT NULL,
                total_recharge_amount DECIMAL(15, 4) DEFAULT 0.0000,
                calculated_charge DECIMAL(15, 4) DEFAULT 0.0000,
                status ENUM('Paid', 'Unpaid') DEFAULT 'Unpaid',
                due_date DATE NOT NULL,
                extended_date DATE DEFAULT NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB;
        ");

        // Seed default billing settings
        $pdo->exec("
            INSERT IGNORE INTO global_settings (setting_key, setting_value) VALUES 
            ('owner_min_monthly_charge', '500'),
            ('owner_charge_per_lakh', '150'),
            ('owner_due_day_of_month', '10')
        ");

        return $pdo;
    } catch (PDOException $e) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(500);
        echo json_encode([
            'status' => 'error',
            'message' => 'Database connection failed: ' . $e->getMessage()
        ]);
        exit;
    }
}

/**
 * Checks if the system tables exist. If not, installs them from schema.sql and seeds initial data.
 * 
 * @param PDO $pdo
 */
function checkAndInstallSchema($pdo)
{
    // Check if the 'admins' table exists as a proxy for the entire schema
    try {
        $result = $pdo->query("SHOW TABLES LIKE 'admins'");
        if ($result->rowCount() > 0) {
            return; // Tables exist already
        }
    } catch (Exception $e) {
        // Table check failed, will try to run installer
    }

    // Read schema.sql from the parent directory
    $schemaPath = dirname(__DIR__) . '/schema.sql';
    if (!file_exists($schemaPath)) {
        throw new Exception("Schema file not found at: " . $schemaPath);
    }

    $sql = file_get_contents($schemaPath);

    // Execute schema creation
    $pdo->exec($sql);

    // Seed default categories
    $stmt = $pdo->prepare("INSERT INTO categories (id, name) VALUES (1, 'Mobile'), (2, 'DTH') ON DUPLICATE KEY UPDATE name=name");
    $stmt->execute();

    // Seed default products
    $products = [
        // Mobile Category (id = 1)
        [1, 'JIO Prepaid', 'JIO_PRE', 4.00, 3.50, 5],
        [1, 'JIO Postpaid', 'JIO_POST', 3.00, 2.50, 5],
        [1, 'Airtel Prepaid', 'AIRTEL_PRE', 3.50, 3.00, 2],
        [1, 'Airtel Postpaid', 'AIRTEL_POST', 2.50, 2.00, 2],
        [1, 'VI Prepaid', 'VI_PRE', 3.80, 3.30, 1],
        [1, 'VI Postpaid', 'VI_POST', 2.80, 2.30, 1],
        [1, 'BSNL Recharge', 'BSNL_RC', 4.50, 4.00, 4],
        [1, 'BSNL Special (Popup)', 'BSNL_POP', 4.50, 4.00, 4],

        // DTH Category (id = 2)
        [2, 'Airtel DTH', 'AIRTEL_DTH', 4.00, 3.50, 24],
        [2, 'Dish TV', 'DISH_DTH', 4.00, 3.50, 6],
        [2, 'Sun Direct DTH', 'SUN_DTH', 4.20, 3.70, 12],
        [2, 'Videocon d2h', 'VIDEOCON_DTH', 4.00, 3.50, 28],
    ];

    $prodStmt = $pdo->prepare("INSERT INTO products (category_id, name, code, getting_commission, selling_commission, company_id) VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE name=name");
    foreach ($products as $p) {
        $prodStmt->execute($p);
    }

    // Seed default admin user (admin / admin123)
    $adminUser = 'admin';
    $adminPassHash = password_hash('admin123', PASSWORD_DEFAULT);

    $adminStmt = $pdo->prepare("INSERT INTO admins (username, password_hash) VALUES (?, ?) ON DUPLICATE KEY UPDATE username=username");
    $adminStmt->execute([$adminUser, $adminPassHash]);

    // Seed default global API settings (default settings for MRobotics)
    $apiStmt = $pdo->prepare("INSERT INTO api_settings (vendor_id, api_url, api_token, api_username) VALUES (NULL, 'https://mrobotics.in/api/recharge', 'GLOBAL_MOCK_TOKEN_12345', 'global_admin') ON DUPLICATE KEY UPDATE api_url=api_url");
    $apiStmt->execute();
}

/**
 * Write a request-response round-trip log to api_logs table
 */
function writeAPILog($transactionId, $logType, $apiEndpoint, $requestHeaders, $requestPayload, $responsePayload, $responseCode) {
    try {
        $db = getDBConnection();
        $stmt = $db->prepare("
            INSERT INTO api_logs (transaction_id, log_type, api_endpoint, request_headers, request_payload, response_payload, response_code)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $transactionId,
            $logType,
            $apiEndpoint,
            is_array($requestHeaders) ? json_encode($requestHeaders) : $requestHeaders,
            is_array($requestPayload) ? json_encode($requestPayload) : $requestPayload,
            is_array($responsePayload) ? json_encode($responsePayload) : $responsePayload,
            $responseCode
        ]);
    } catch (Exception $e) {
        error_log("Failed to write API log: " . $e->getMessage());
    }
}

