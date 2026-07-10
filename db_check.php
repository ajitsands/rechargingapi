<?php
header('Content-Type: text/plain; charset=utf-8');
require_once __DIR__ . '/config/db.php';

try {
    $db = getDBConnection();
    echo "Connected to the database successfully!\n\n";

    // 1. Check & Add api_display_name to api_settings
    echo "Checking 'api_display_name' in 'api_settings'...\n";
    try {
        $db->exec("ALTER TABLE api_settings ADD COLUMN api_display_name VARCHAR(100) NULL AFTER api_provider");
        echo "✓ Successfully added column 'api_display_name' to 'api_settings'.\n\n";
    } catch (PDOException $e) {
        if ($e->getCode() == '42S21') { // Column already exists
            echo "✓ Column 'api_display_name' already exists.\n\n";
        } else {
            echo "✗ Failed to add column: " . $e->getMessage() . "\n\n";
        }
    }

    // 2. Check & Add extra_params to api_settings
    echo "Checking 'extra_params' in 'api_settings'...\n";
    try {
        $db->exec("ALTER TABLE api_settings ADD COLUMN extra_params TEXT NULL AFTER api_username");
        echo "✓ Successfully added column 'extra_params' to 'api_settings'.\n\n";
    } catch (PDOException $e) {
        if ($e->getCode() == '42S21') {
            echo "✓ Column 'extra_params' already exists.\n\n";
        } else {
            echo "✗ Failed to add column: " . $e->getMessage() . "\n\n";
        }
    }

    // 3. Check & Add extra_params to products
    echo "Checking 'extra_params' in 'products'...\n";
    try {
        $db->exec("ALTER TABLE products ADD COLUMN extra_params TEXT NULL COMMENT 'JSON: product-specific extra request parameters'");
        echo "✓ Successfully added column 'extra_params' to 'products'.\n\n";
    } catch (PDOException $e) {
        if ($e->getCode() == '42S21') {
            echo "✓ Column 'extra_params' already exists in 'products'.\n\n";
        } else {
            echo "✗ Failed to add column: " . $e->getMessage() . "\n\n";
        }
    }

    // 4. Check & Add provider_codes to products
    echo "Checking 'provider_codes' in 'products'...\n";
    try {
        $db->exec("ALTER TABLE products ADD COLUMN provider_codes TEXT NULL COMMENT 'JSON mapping of api_provider => operator code'");
        echo "✓ Successfully added column 'provider_codes' to 'products'.\n\n";
    } catch (PDOException $e) {
        if ($e->getCode() == '42S21') {
            echo "✓ Column 'provider_codes' already exists in 'products'.\n\n";
        } else {
            echo "✗ Failed to add column: " . $e->getMessage() . "\n\n";
        }
    }

    // 5. Update default provider settings with dynamic mapping configurations
    echo "Seeding default API settings dynamic configs...\n";
    try {
        $db->exec(<<<'SQL'
            INSERT INTO api_settings (vendor_id, api_provider, api_display_name, api_url, api_token, api_username, extra_params, status) VALUES 
            (NULL, 'mrobotics', 'MRobotics', 'https://mrobotics.in/api/v1/recharge', 'GLOBAL_MOCK_TOKEN_12345', 'global_admin', '{"request_method":"POST","request_format":"form","field_token":"api_token","field_mobile":"mobile_no","field_operator":"company_id","operator_value_type":"numeric","field_amount":"amount","field_refid":"order_id","field_extra":"{\\"is_stv\\":\\"false\\"}","response_format":"json","response_status_field":"status","response_success_values":"success,completed,successfull","response_failed_values":"failed,failure,fail,error","response_txid_field":"tnx_id,id,txid,tx_id,operator_ref"}', 'active'),
            (NULL, 'myskywallet', 'MY SKY WALLET', 'https://www.myskywallet.com/apiservice.asmx/Recharge', 'MOCK_SKY_WALLET_TOKEN_12345', 'global_sky_admin', '{"request_method":"POST","request_format":"form","field_token":"apiToken","field_mobile":"mn","field_operator":"op","operator_value_type":"numeric","field_amount":"amt","field_refid":"reqid","field_extra":"{\\"field1\\":\\"\\",\\"field2\\":\\"\\"}","response_format":"xml","response_status_field":"status","response_success_values":"SUCCESS","response_failed_values":"FAILED,FREQUENT","response_txid_field":"field1"}', 'active'),
            (NULL, 'ambika', 'Ambika', 'https://ambikamultiservices.com/api/Recharge/DoRecharge', 'MOCK_API3_TOKEN_12345', 'global_api3_admin', '{"request_method":"GET","request_format":"form","field_token":"token","field_mobile":"mobile","field_operator":"operator","operator_value_type":"string","field_amount":"amount","field_refid":"refid","field_extra":"","response_format":"json","response_status_field":"status","response_success_values":"SUCCESS,SUCCESSFUL,SUCCESSFULL,SUCCESS1,1,TRUE,OK","response_failed_values":"FAILED,FAIL,FAILURE,ERROR,2,FALSE,0","response_txid_field":"operatorid,lapuid,txnid,txid"}', 'active')
            ON DUPLICATE KEY UPDATE 
                api_display_name=VALUES(api_display_name), 
                api_url=VALUES(api_url), 
                extra_params=VALUES(extra_params);
SQL
        );
        echo "✓ Successfully seeded default provider parameter configurations.\n\n";
    } catch (PDOException $e) {
        echo "✗ Failed to seed configurations: " . $e->getMessage() . "\n\n";
    }

    // Check & Add callback_url to vendors
    echo "Checking 'callback_url' in 'vendors'...\n";
    try {
        $db->exec("ALTER TABLE vendors ADD COLUMN callback_url VARCHAR(255) NULL AFTER logo");
        echo "✓ Successfully added column 'callback_url' to 'vendors'.\n\n";
    } catch (PDOException $e) {
        if ($e->getCode() == '42S21') {
            echo "✓ Column 'callback_url' already exists in 'vendors'.\n\n";
        } else {
            echo "✗ Failed to add column 'callback_url': " . $e->getMessage() . "\n\n";
        }
    }

    // Check & Create transaction_status_events table
    echo "Checking 'transaction_status_events' table...\n";
    try {
        $db->exec("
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
        ");
        echo "✓ Table 'transaction_status_events' exists or successfully created.\n\n";
    } catch (PDOException $e) {
        echo "✗ Failed to check/create 'transaction_status_events': " . $e->getMessage() . "\n\n";
    }

    echo "Database check complete!";

} catch (Exception $e) {
    echo "Database Error: " . $e->getMessage();
}
