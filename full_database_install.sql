-- =====================================================================
-- Full Database Installation Script for Recharge API Mediator
-- Suitable for setting up a brand new server from scratch.
-- =====================================================================

-- 1. Create Admins Table
CREATE TABLE IF NOT EXISTS admins (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) UNIQUE NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    wallet_balance DECIMAL(15, 2) NOT NULL DEFAULT 0.00,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 2. Create Commission Packages Table
CREATE TABLE IF NOT EXISTS commission_packages (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) UNIQUE NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 3. Create Vendors Table
CREATE TABLE IF NOT EXISTS vendors (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) UNIQUE NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    company_name VARCHAR(100),
    wallet_balance DECIMAL(15, 4) DEFAULT 0.0000,
    api_token VARCHAR(64) UNIQUE NOT NULL,
    status ENUM('active', 'inactive') DEFAULT 'active',
    package_id INT NULL,
    logo VARCHAR(255) DEFAULT NULL,
    callback_url VARCHAR(255) NULL,
    rent_due DECIMAL(15, 2) DEFAULT 0.00,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (package_id) REFERENCES commission_packages(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- 4. Create Categories Table
CREATE TABLE IF NOT EXISTS categories (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(50) UNIQUE NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 5. Create Products Table
CREATE TABLE IF NOT EXISTS products (
    id INT AUTO_INCREMENT PRIMARY KEY,
    category_id INT NOT NULL,
    name VARCHAR(100) NOT NULL,
    code VARCHAR(50) UNIQUE NOT NULL,
    getting_commission DECIMAL(5, 2) DEFAULT 0.00,
    selling_commission DECIMAL(5, 2) DEFAULT 0.00,
    company_id INT DEFAULT 1,
    api_provider VARCHAR(50) NOT NULL DEFAULT 'mrobotics',
    extra_params TEXT NULL COMMENT 'JSON: product-specific extra request parameters',
    provider_codes TEXT NULL COMMENT 'JSON mapping of api_provider => operator code',
    status ENUM('active', 'inactive') DEFAULT 'active',
    FOREIGN KEY (category_id) REFERENCES categories(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 6. Create API Settings Table
CREATE TABLE IF NOT EXISTS api_settings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    vendor_id INT NULL,
    api_provider VARCHAR(50) NOT NULL DEFAULT 'mrobotics',
    api_display_name VARCHAR(100) NULL,
    api_url VARCHAR(255) NOT NULL DEFAULT 'https://mrobotics.in/api/v1/recharge',
    api_token VARCHAR(255) NOT NULL,
    api_username VARCHAR(100) NULL,
    extra_params TEXT NULL COMMENT 'JSON: request/response field mapping config',
    status ENUM('active', 'inactive') DEFAULT 'active',
    FOREIGN KEY (vendor_id) REFERENCES vendors(id) ON DELETE CASCADE,
    UNIQUE KEY (vendor_id, api_provider)
) ENGINE=InnoDB;

-- 7. Create Transactions Table
CREATE TABLE IF NOT EXISTS transactions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    vendor_id INT NOT NULL,
    product_id INT NOT NULL,
    recharge_number VARCHAR(20) NOT NULL,
    requested_amount DECIMAL(10, 2) NOT NULL,
    deducted_amount DECIMAL(10, 4) NOT NULL,
    selling_commission_percentage DECIMAL(5, 2) NOT NULL,
    commission_paid_to_vendor DECIMAL(10, 4) NOT NULL,
    getting_commission_percentage DECIMAL(5, 2) NOT NULL,
    admin_commission_earned DECIMAL(10, 4) NOT NULL,
    client_txid VARCHAR(100) NULL,
    system_txid VARCHAR(64) UNIQUE NOT NULL,
    upstream_txid VARCHAR(100) NULL,
    status ENUM('Success', 'Pending', 'Failed', 'Refunded') DEFAULT 'Pending',
    response_json TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (vendor_id) REFERENCES vendors(id),
    FOREIGN KEY (product_id) REFERENCES products(id)
) ENGINE=InnoDB;

-- 8. Create Wallet Logs Table
CREATE TABLE IF NOT EXISTS wallet_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    vendor_id INT NOT NULL,
    amount DECIMAL(15, 4) NOT NULL,
    balance_before DECIMAL(15, 4) NOT NULL,
    balance_after DECIMAL(15, 4) NOT NULL,
    type ENUM('Credit', 'Debit', 'Refund') NOT NULL,
    description VARCHAR(255) NOT NULL,
    transaction_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (vendor_id) REFERENCES vendors(id) ON DELETE CASCADE,
    FOREIGN KEY (transaction_id) REFERENCES transactions(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- 9. Create API Logs Table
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

-- 10. Create Package Commissions Table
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

-- 11. Create Global Settings Table
CREATE TABLE IF NOT EXISTS global_settings (
    setting_key VARCHAR(100) PRIMARY KEY,
    setting_value TEXT
) ENGINE=InnoDB;

-- 12. Create Owners Table
CREATE TABLE IF NOT EXISTS owners (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) UNIQUE NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 13. Create Software Billing Table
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


-- =====================================================================
-- SEED DATA SECTION
-- =====================================================================

-- Seed default Categories
INSERT IGNORE INTO categories (id, name) VALUES 
(1, 'Mobile'), 
(2, 'DTH');

-- Seed default Products with operator codes & standard margins
INSERT IGNORE INTO products (id, category_id, name, code, getting_commission, selling_commission, company_id, api_provider) VALUES 
(1, 1, 'Jio Prepaid', 'JIO_PRE', 4.00, 3.50, 5, 'mrobotics'),
(2, 1, 'Jio Postpaid', 'JIO_POST', 3.00, 2.50, 5, 'mrobotics'),
(3, 1, 'Airtel Prepaid', 'AIRTEL_PRE', 3.50, 3.00, 2, 'mrobotics'),
(4, 1, 'Airtel Postpaid', 'AIRTEL_POST', 2.50, 2.00, 2, 'mrobotics'),
(5, 1, 'VI Prepaid', 'VI_PRE', 3.80, 3.30, 1, 'mrobotics'),
(6, 1, 'VI Postpaid', 'VI_POST', 2.80, 2.30, 1, 'mrobotics'),
(7, 1, 'BSNL Recharge', 'BSNL_RC', 4.50, 4.00, 4, 'mrobotics'),
(8, 1, 'BSNL Special (Popup)', 'BSNL_POP', 4.50, 4.00, 4, 'mrobotics'),
(9, 2, 'Airtel DTH', 'AIRTEL_DTH', 4.00, 3.50, 24, 'mrobotics'),
(10, 2, 'Dish TV', 'DISH_DTH', 4.00, 3.50, 6, 'mrobotics'),
(11, 2, 'Sun Direct DTH', 'SUN_DTH', 4.20, 3.70, 12, 'mrobotics'),
(12, 2, 'Videocon d2h', 'VIDEOCON_DTH', 4.00, 3.50, 28, 'mrobotics');

-- Seed default Admin user (username: admin, password: admin123)
INSERT INTO admins (id, username, password_hash) VALUES 
(1, 'admin', '$2y$10$tMh3cUpd/c3q.eM2q8g9ReK7f5fJ3f.w1zP35bO.wIu86EaQ9g9i6')
ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash);

-- Seed default Owner user (username: owner, password: owner123)
INSERT INTO owners (id, username, password_hash) VALUES 
(1, 'owner', '$2y$10$zQuDxlNRpuAHm8nuBr6CKunPk1ebCrDqg9Jwde6ftyOSc03gvqNuC')
ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash);

-- Seed default Global settings
INSERT IGNORE INTO global_settings (setting_key, setting_value) VALUES 
('branding_name', 'CyberRecharge Mediator'),
('branding_logo', ''),
('owner_min_monthly_charge', '500'),
('owner_charge_per_lakh', '150'),
('owner_due_day_of_month', '10');

-- Seed default Global Upstream API configurations (MRobotics, MY SKY WALLET, Ambika)
INSERT INTO api_settings (vendor_id, api_provider, api_display_name, api_url, api_token, api_username, extra_params, status) VALUES 
(NULL, 'mrobotics', 'MRobotics', 'https://mrobotics.in/api/v1/recharge', 'GLOBAL_MOCK_TOKEN_12345', 'global_admin', '{"request_method":"POST","request_format":"form","field_token":"api_token","field_mobile":"mobile_no","field_operator":"company_id","operator_value_type":"numeric","field_amount":"amount","field_refid":"order_id","field_extra":"{\\"is_stv\\":\\"false\\"}","response_format":"json","response_status_field":"status","response_success_values":"success,completed,successfull","response_failed_values":"failed,failure,fail,error","response_txid_field":"tnx_id,id,txid,tx_id,operator_ref"}', 'active'),
(NULL, 'myskywallet', 'MY SKY WALLET', 'https://www.myskywallet.com/apiservice.asmx/Recharge', 'MOCK_SKY_WALLET_TOKEN_12345', 'global_sky_admin', '{"request_method":"POST","request_format":"form","field_token":"apiToken","field_mobile":"mn","field_operator":"op","operator_value_type":"numeric","field_amount":"amt","field_refid":"reqid","field_extra":"{\\"field1\\":\\"\\",\\"field2\\":\\"\\"}","response_format":"xml","response_status_field":"status","response_success_values":"SUCCESS","response_failed_values":"FAILED,FREQUENT","response_txid_field":"field1"}', 'active'),
(NULL, 'ambika', 'Ambika', 'https://ambikamultiservices.com/api/Recharge/DoRecharge', 'MOCK_API3_TOKEN_12345', 'global_api3_admin', '{"request_method":"GET","request_format":"form","field_token":"token","field_mobile":"mobile","field_operator":"operator","operator_value_type":"string","field_amount":"amount","field_refid":"refid","field_extra":"","response_format":"json","response_status_field":"status","response_success_values":"SUCCESS,SUCCESSFUL,SUCCESSFULL,SUCCESS1,1,TRUE,OK","response_failed_values":"FAILED,FAIL,FAILURE,ERROR,2,FALSE,0","response_txid_field":"operatorid,lapuid,txnid,txid"}', 'active')
ON DUPLICATE KEY UPDATE api_display_name=VALUES(api_display_name), api_url=VALUES(api_url), api_token=VALUES(api_token), api_username=VALUES(api_username), extra_params=VALUES(extra_params);

-- Create transaction_status_events table
CREATE TABLE IF NOT EXISTS transaction_status_events (
    id INT AUTO_INCREMENT PRIMARY KEY,
    transaction_id INT NOT NULL,
    old_status VARCHAR(20) NOT NULL,
    new_status VARCHAR(20) NOT NULL,
    changed_by VARCHAR(50) NOT NULL DEFAULT 'Admin',
    remark VARCHAR(255) NULL,
    callback_status VARCHAR(50) DEFAULT 'Not Sent',
    callback_response TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (transaction_id) REFERENCES transactions(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Create admin_wallet_logs table
CREATE TABLE IF NOT EXISTS admin_wallet_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    admin_id INT NULL,
    amount DECIMAL(15, 4) NOT NULL,
    balance_before DECIMAL(15, 4) NOT NULL,
    balance_after DECIMAL(15, 4) NOT NULL,
    type ENUM('Credit', 'Debit', 'Transfer_Out', 'Transfer_In') NOT NULL,
    description VARCHAR(255) NOT NULL,
    vendor_id INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (vendor_id) REFERENCES vendors(id) ON DELETE SET NULL
) ENGINE=InnoDB;
