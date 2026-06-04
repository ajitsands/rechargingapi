<?php
/**
 * Upstream Recharge API Gateway Client (MRobotics Mediator)
 */

class RechargeGateway {
    
    /**
     * Retrieve the API settings (Vendor custom override or Global default fallback)
     * 
     * @param int|null $vendorId
     * @return array Configured settings row
     */
    public static function getSettings($vendorId = null) {
        $db = getDBConnection();
        
        // Try to fetch vendor-specific settings first
        if ($vendorId !== null) {
            $stmt = $db->prepare("SELECT * FROM api_settings WHERE vendor_id = ? AND status = 'active'");
            $stmt->execute([$vendorId]);
            $settings = $stmt->fetch();
            if ($settings) {
                return $settings;
            }
        }
        
        // Fallback to global settings (where vendor_id IS NULL)
        $stmt = $db->prepare("SELECT * FROM api_settings WHERE vendor_id IS NULL AND status = 'active'");
        $stmt->execute();
        $settings = $stmt->fetch();
        
        if (!$settings) {
            // Ultimate fallback in case seeder failed
            return [
                'api_url' => 'https://mrobotics.in/api/v1/recharge',
                'api_token' => 'GLOBAL_MOCK_TOKEN_12345',
                'api_username' => 'global_admin'
            ];
        }
        
        return $settings;
    }
    
    /**
     * Send recharge request to the upstream MRobotics API
     * 
     * @param string $number Mobile or DTH account number
     * @param float $amount Recharge value
     * @param string $operatorCode Code representing the service operator (e.g. JIO_PRE)
     * @param string $systemTxid Our unique transaction identifier
     * @param int|null $vendorId The vendor who initiated the request
     * @return array Standardized response array containing status, upstream_txid, and raw_response
     */
    public static function sendRequest($number, $amount, $operatorCode, $systemTxid, $vendorId = null) {
        $settings = self::getSettings($vendorId);
        
        $apiUrl = $settings['api_url'];
        $apiToken = $settings['api_token'];
        $apiUsername = $settings['api_username'];
        
        // Resolve transaction ID from systemTxid
        $db = getDBConnection();
        $txStmt = $db->prepare("SELECT id FROM transactions WHERE system_txid = ?");
        $txStmt->execute([$systemTxid]);
        $transactionId = $txStmt->fetchColumn() ?: null;
        
        // Fetch company_id from products table
        $prodStmt = $db->prepare("SELECT company_id FROM products WHERE code = ?");
        $prodStmt->execute([$operatorCode]);
        $companyId = (int)($prodStmt->fetchColumn() ?: 1);
        
        // Build MRobotics standard integration parameters (POST Spec)
        $params = [
            'api_token' => $apiToken,
            'mobile_no' => $number,
            'amount' => $amount,
            'company_id' => $companyId,
            'order_id' => $systemTxid,
            'is_stv' => 'false'
        ];
        
        // CHECK IF SANDBOX / MOCK MODE IS ACTIVE
        if ($apiToken === 'GLOBAL_MOCK_TOKEN_12345' || stripos($apiToken, 'MOCK') !== false) {
            // Simulate network latency (400ms)
            usleep(400000);
            
            $amountVal = (float)$amount;
            
            // Special test amounts to trigger specific states
            if ($amountVal === 999.00 || $amountVal === 888.00 || $amountVal === 99.00) {
                // Return Failed State
                $mockRaw = json_encode([
                    'balance' => 605.52,
                    'roffer' => 0,
                    'status' => 'failure',
                    'recharge_date' => date('c'),
                    'id' => rand(50000, 60000),
                    'response' => 'Insufficient provider balance or server down',
                    'lapu_id' => 1,
                    'mobile_no' => $number,
                    'amount' => $amount,
                    'tnx_id' => null
                ]);
                writeAPILog($transactionId, 'upstream', $apiUrl, ['Environment' => 'Sandbox Mock'], $params, $mockRaw, 200);
                return [
                    'status' => 'Failed',
                    'upstream_txid' => null,
                    'raw_response' => $mockRaw,
                    'message' => 'Insufficient provider balance or server down'
                ];
            } elseif ($amountVal === 777.00) {
                // Return Pending State
                $mockTxid = 'GJR' . rand(1000000000000, 9999999999999);
                $mockRaw = json_encode([
                    'balance' => 605.52,
                    'roffer' => 0,
                    'status' => 'pending',
                    'recharge_date' => date('c'),
                    'id' => rand(50000, 60000),
                    'response' => 'Transaction Pending',
                    'lapu_id' => 1,
                    'mobile_no' => $number,
                    'amount' => $amount,
                    'tnx_id' => $mockTxid
                ]);
                writeAPILog($transactionId, 'upstream', $apiUrl, ['Environment' => 'Sandbox Mock'], $params, $mockRaw, 200);
                return [
                    'status' => 'Pending',
                    'upstream_txid' => $mockTxid,
                    'raw_response' => $mockRaw,
                    'message' => 'Transaction Pending'
                ];
            } else {
                // Return Success State
                $mockTxid = 'GJR' . rand(1000000000000, 9999999999999);
                $mockRaw = json_encode([
                    'balance' => 605.52,
                    'roffer' => 0,
                    'status' => 'success',
                    'recharge_date' => date('c'),
                    'id' => rand(50000, 60000),
                    'response' => 'Transaction Successful',
                    'lapu_id' => 1,
                    'mobile_no' => $number,
                    'amount' => $amount,
                    'tnx_id' => $mockTxid
                ]);
                writeAPILog($transactionId, 'upstream', $apiUrl, ['Environment' => 'Sandbox Mock'], $params, $mockRaw, 200);
                return [
                    'status' => 'Success',
                    'upstream_txid' => $mockTxid,
                    'raw_response' => $mockRaw,
                    'message' => 'Transaction Successful'
                ];
            }
        }
        
        // PRODUCTION MODE: Perform actual cURL POST request
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $apiUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30); // 30 seconds limit
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false); // For localhost certificate issues
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);
        
        if ($response === false) {
            // Connection failed
            $errorMsg = "cURL connection failed: " . $curlError;
            $errPayload = json_encode(['error' => $errorMsg]);
            writeAPILog($transactionId, 'upstream', $apiUrl, ['HTTP_CODE' => 0, 'Error' => $curlError], $params, $errPayload, 500);
            return [
                'status' => 'Pending', // Treat timeouts/disconnects as Pending to avoid double-charging
                'upstream_txid' => null,
                'raw_response' => $errPayload,
                'message' => $errorMsg
            ];
        }
        
        // Log upstream roundtrip
        writeAPILog($transactionId, 'upstream', $apiUrl, ['HTTP_CODE' => $httpCode], $params, $response, $httpCode);
        
        // Parse upstream response
        $parsed = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            // Non-JSON response (e.g. HTML error page) — treat as Failed to trigger refund
            return [
                'status' => 'Failed',
                'upstream_txid' => null,
                'raw_response' => $response,
                'message' => 'Upstream returned invalid/non-JSON response. Funds will be refunded.'
            ];
        }
        
        // Detect API-level hard rejections
        $hasError    = isset($parsed['error']) && ($parsed['error'] === true || $parsed['error'] === 1 || $parsed['error'] === '1');
        $errorMsg    = $parsed['errorMessage'] ?? $parsed['error_message'] ?? $parsed['remark'] ?? $parsed['response'] ?? '';
        
        if ($hasError && !isset($parsed['status'])) {
            // Hard API rejection — refund the vendor immediately
            $rejectMsg = $errorMsg ?: 'API rejected the request (authentication/IP/limit error).';
            return [
                'status'       => 'Failed',
                'upstream_txid'=> null,
                'raw_response' => $response,
                'message'      => $rejectMsg
            ];
        }
        
        // Standardize the response state from the 'status' field
        $upstreamStatus = strtolower($parsed['status'] ?? 'pending');
        $upstreamTxid   = $parsed['tnx_id'] ?? $parsed['id'] ?? $parsed['txid'] ?? $parsed['tx_id'] ?? $parsed['operator_ref'] ?? null;
        $message        = $parsed['response'] ?? $parsed['message'] ?? $parsed['msg'] ?? $errorMsg ?? '';
        
        $finalStatus = 'Pending';
        if ($upstreamStatus === 'success' || $upstreamStatus === 'completed' || $upstreamStatus === 'successfull' || $upstreamStatus === 'success/failure/pending') {
            $finalStatus = 'Success';
        } elseif ($upstreamStatus === 'failed' || $upstreamStatus === 'failure' || $upstreamStatus === 'fail'
                  || $upstreamStatus === 'error' || ($hasError)) {
            $finalStatus = 'Failed';
        }
        
        return [
            'status'       => $finalStatus,
            'upstream_txid'=> $upstreamTxid,
            'raw_response' => $response,
            'message'      => $message
        ];
    }
}
