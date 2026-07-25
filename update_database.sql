-- SQL Migration Script to Update Existing Database for Multi-API Integration
-- Run this script in phpMyAdmin, cPanel, or your MySQL command line client.

-- 1. Update the 'api_settings' table
ALTER TABLE api_settings 
ADD COLUMN IF NOT EXISTS api_provider VARCHAR(50) NOT NULL DEFAULT 'mrobotics' AFTER vendor_id,
ADD COLUMN IF NOT EXISTS api_display_name VARCHAR(100) NULL AFTER api_provider,
ADD COLUMN IF NOT EXISTS extra_params TEXT NULL COMMENT 'JSON: request/response field mapping config' AFTER api_username;

-- 2. Ensure composite unique index exists in 'api_settings' and old index is dropped
-- Note: If these commands fail because the keys are already present or already dropped, you can safely ignore the errors.
ALTER TABLE api_settings ADD UNIQUE KEY IF NOT EXISTS uq_vendor_provider (vendor_id, api_provider);

-- 3. Update the 'products' table
ALTER TABLE products 
ADD COLUMN IF NOT EXISTS api_provider VARCHAR(50) NOT NULL DEFAULT 'mrobotics' AFTER company_id,
ADD COLUMN IF NOT EXISTS extra_params TEXT NULL COMMENT 'JSON: product-specific extra request parameters' AFTER api_provider,
ADD COLUMN IF NOT EXISTS provider_codes TEXT NULL COMMENT 'JSON mapping of api_provider => operator code' AFTER extra_params;


-- 4. Fill in display names and extra_params config for the default seeded providers if they are blank
UPDATE api_settings 
SET api_display_name = 'MRobotics', 
    extra_params = '{"request_method":"POST","request_format":"form","field_token":"api_token","field_mobile":"mobile_no","field_operator":"company_id","operator_value_type":"numeric","field_amount":"amount","field_refid":"order_id","field_extra":"{\\"is_stv\\":\\"false\\"}","response_format":"json","response_status_field":"status","response_success_values":"success,completed,successfull","response_failed_values":"failed,failure,fail,error","response_txid_field":"tnx_id,id,txid,tx_id,operator_ref"}' 
WHERE api_provider = 'mrobotics' AND (extra_params IS NULL OR extra_params = '');

UPDATE api_settings 
SET api_display_name = 'MY SKY WALLET', 
    extra_params = '{"request_method":"POST","request_format":"form","field_token":"apiToken","field_mobile":"mn","field_operator":"op","operator_value_type":"numeric","field_amount":"amt","field_refid":"reqid","field_extra":"{\\"field1\\":\\"\\",\\"field2\\":\\"\\"}","response_format":"xml","response_status_field":"status","response_success_values":"SUCCESS","response_failed_values":"FAILED,FREQUENT","response_txid_field":"field1"}' 
WHERE api_provider = 'myskywallet' AND (extra_params IS NULL OR extra_params = '');

UPDATE api_settings 
SET api_display_name = 'Ambika API3', 
    extra_params = '{"request_method":"GET","request_format":"form","field_token":"token","field_mobile":"mobile","field_operator":"operator","operator_value_type":"string","field_amount":"amount","field_refid":"refid","field_extra":"","response_format":"json","response_status_field":"status","response_success_values":"SUCCESS,SUCCESSFUL,SUCCESSFULL,SUCCESS1,1,TRUE,OK","response_failed_values":"FAILED,FAIL,FAILURE,ERROR,2,FALSE,0","response_txid_field":"operatorid,lapuid,txnid,txid"}' 
WHERE api_provider = 'api3' AND (extra_params IS NULL OR extra_params = '');

-- 5. Admin Main Wallet & Ledger Updates
ALTER TABLE admins ADD COLUMN IF NOT EXISTS wallet_balance DECIMAL(15, 2) NOT NULL DEFAULT 0.00;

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

