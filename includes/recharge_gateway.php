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
    public static function getSettings($vendorId = null, $apiProvider = 'mrobotics') {
        $db = getDBConnection();
        
        // Try to fetch vendor-specific settings first
        if ($vendorId !== null) {
            $stmt = $db->prepare("SELECT * FROM api_settings WHERE vendor_id = ? AND api_provider = ? AND status = 'active'");
            $stmt->execute([$vendorId, $apiProvider]);
            $settings = $stmt->fetch();
            if ($settings) {
                return $settings;
            }
        }
        
        // Fallback to global settings (where vendor_id IS NULL)
        $stmt = $db->prepare("SELECT * FROM api_settings WHERE vendor_id IS NULL AND api_provider = ? AND status = 'active'");
        $stmt->execute([$apiProvider]);
        $settings = $stmt->fetch();
        
        if (!$settings) {
            // Ultimate fallback in case seeder failed
            if ($apiProvider === 'myskywallet') {
                return [
                    'api_url' => 'https://www.myskywallet.com/apiservice.asmx/Recharge',
                    'api_token' => 'MOCK_SKY_WALLET_TOKEN_12345',
                    'api_username' => 'global_sky_admin'
                ];
            } elseif ($apiProvider === 'ambika' || $apiProvider === 'api3') {
                return [
                    'api_url'      => 'https://ambikamultiservices.com/api/Recharge/DoRecharge',
                    'api_token'    => 'MOCK_API3_TOKEN_12345',
                    'api_username' => '',
                ];
            } else {
                return [
                    'api_url' => 'https://mrobotics.in/api/v1/recharge',
                    'api_token' => 'GLOBAL_MOCK_TOKEN_12345',
                    'api_username' => 'global_admin'
                ];
            }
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
        $db = getDBConnection();
        
        // Resolve transaction ID from systemTxid
        $txStmt = $db->prepare("SELECT id FROM transactions WHERE system_txid = ?");
        $txStmt->execute([$systemTxid]);
        $transactionId = $txStmt->fetchColumn() ?: null;
        
        // Fetch company_id, api_provider, extra_params, and provider_codes from products table
        $prodStmt = $db->prepare("SELECT company_id, api_provider, extra_params, provider_codes FROM products WHERE code = ?");
        $prodStmt->execute([$operatorCode]);
        $productRow = $prodStmt->fetch();
        $companyId = (int)($productRow['company_id'] ?? 1);
        $apiProvider = $productRow['api_provider'] ?? 'mrobotics';
        $productExtraParamsJson = $productRow['extra_params'] ?? null;
        $productExtraParams = !empty($productExtraParamsJson) ? json_decode($productExtraParamsJson, true) : null;
        
        // Resolve provider-specific operator code/id from mapping if present
        $providerCodes = !empty($productRow['provider_codes']) ? json_decode($productRow['provider_codes'], true) : [];
        if (isset($providerCodes[$apiProvider]) && $providerCodes[$apiProvider] !== '') {
            $mappedCode = $providerCodes[$apiProvider];
            $companyId = is_numeric($mappedCode) ? (int)$mappedCode : $companyId;
            $operatorCode = $mappedCode; // use as string operator code
        }
        
        $settings = self::getSettings($vendorId, $apiProvider);
        
        $apiUrl = $settings['api_url'];
        $apiToken = $settings['api_token'];
        $apiUsername = $settings['api_username'];
        
        // Read the extra_params config (set via admin API management panel)
        $extraParams = !empty($settings['extra_params']) ? json_decode($settings['extra_params'], true) : null;
        
        // --- GENERIC HANDLER: For dynamically-configured APIs via admin panel ---
        // This runs when extra_params is configured for ANY provider.
        if ($extraParams) {
            $requestMethod  = $extraParams['request_method'] ?? 'POST';
            $requestFormat  = $extraParams['request_format'] ?? 'form';
            $fieldToken     = $extraParams['field_token'] ?? 'api_token';
            $fieldMobile    = $extraParams['field_mobile'] ?? 'mobile_no';
            $fieldOperator  = $extraParams['field_operator'] ?? 'company_id';
            $fieldAmount    = $extraParams['field_amount'] ?? 'amount';
            $fieldRefid     = $extraParams['field_refid'] ?? 'order_id';
            $operatorVal    = ($extraParams['operator_value_type'] ?? 'numeric') === 'string' ? $operatorCode : $companyId;
            $responseFormat = $extraParams['response_format'] ?? 'json';
            $statusField    = $extraParams['response_status_field'] ?? 'status';
            $successVals    = array_map('trim', explode(',', $extraParams['response_success_values'] ?? 'success,SUCCESS'));
            // Always include REFUND as a failed value (e.g. .NET ASMX APIs like cyberretailer)
            $configuredFailed = $extraParams['response_failed_values'] ?? 'failure,failed,FAILED';
            $failedVals     = array_map('trim', explode(',', $configuredFailed));
            if (!in_array('REFUND', array_map('strtoupper', $failedVals))) {
                $failedVals[] = 'REFUND';
            }
            $txidFields     = array_map('trim', explode(',', $extraParams['response_txid_field'] ?? 'tnx_id'));
            
            // Build the base request params
            $reqParams = [
                $fieldToken    => $apiToken,
                $fieldMobile   => $number,
                $fieldOperator => $operatorVal,
                $fieldAmount   => $amount,
                $fieldRefid    => $systemTxid,
            ];
            if (!empty($apiUsername)) {
                $reqParams['username'] = $apiUsername;
            }
            
            // Merge in any extra fixed fields from config
            $extraFixed = !empty($extraParams['field_extra']) ? json_decode($extraParams['field_extra'], true) : null;
            if (is_array($extraFixed)) {
                $reqParams = array_merge($reqParams, $extraFixed);
            }
            
            // Merge in any product-specific extra parameters (supports per-provider overrides via by_provider)
            if (is_array($productExtraParams)) {
                $providerOverrides = $productExtraParams['by_provider'][$apiProvider] ?? null;
                unset($productExtraParams['by_provider']);
                if (!empty($productExtraParams)) {
                    // Only apply legacy flat is_stv if the active API provider defines is_stv in field_extra
                    if (array_key_exists('is_stv', $productExtraParams) && (!is_array($extraFixed) || !array_key_exists('is_stv', $extraFixed))) {
                        unset($productExtraParams['is_stv']);
                    }
                    $reqParams = array_merge($reqParams, $productExtraParams);
                }
                if (is_array($providerOverrides)) {
                    $reqParams = array_merge($reqParams, $providerOverrides);
                }
            }
            
            // Sandbox mock: if token contains MOCK, return a simulated success
            if (stripos($apiToken, 'MOCK') !== false) {
                usleep(400000);
                $mockTxid = strtoupper(substr($apiProvider, 0, 3)) . rand(100000000, 999999999);
                $mockRaw = json_encode(['status' => 'success', 'tnx_id' => $mockTxid, 'message' => 'Mock: Recharge successful']);
                writeAPILog($transactionId, 'upstream', $apiUrl, ['Environment' => 'Sandbox Mock - ' . $apiProvider], $reqParams, $mockRaw, 200);
                return ['status' => 'Success', 'upstream_txid' => $mockTxid, 'raw_response' => $mockRaw, 'message' => 'Sandbox mock success'];
            }
            
            // Prepare POST body and headers
            $headers = [];
            if ($requestFormat === 'json') {
                $headers[] = 'Content-Type: application/json';
                $postData = json_encode($reqParams);
            } else {
                $postData = http_build_query($reqParams);
            }

            // Production: cURL request (GET or POST)
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 45);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_USERAGENT, 'RechargeGateway/2.0');
            
            if (strtoupper($requestMethod) === 'GET') {
                $requestUrl = rtrim($apiUrl, '?&') . '?' . http_build_query($reqParams);
                curl_setopt($ch, CURLOPT_URL, $requestUrl);
                curl_setopt($ch, CURLOPT_HTTPGET, true);
            } else {
                curl_setopt($ch, CURLOPT_URL, $apiUrl);
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
                if (!empty($headers)) {
                    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
                }
            }
            
            $response  = curl_exec($ch);
            $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);
            
            if ($response === false || $response === '') {
                $errMsg = 'cURL failed (' . $apiProvider . '): ' . $curlError;
                $errPayload = json_encode(['status' => 'FAILED', 'message' => $errMsg]);
                writeAPILog($transactionId, 'upstream', $apiUrl, ['HTTP_CODE' => 0, 'Error' => $curlError], $reqParams, $errPayload, 500);
                return ['status' => 'Pending', 'upstream_txid' => null, 'raw_response' => $errPayload, 'message' => $errMsg];
            }
            
            writeAPILog($transactionId, 'upstream', $apiUrl, ['HTTP_CODE' => $httpCode], $reqParams, $response, $httpCode);
            
            // Parse response
            $parsedStatus = null;
            $parsedTxid   = null;
            $parsedMsg    = '';
            
            if ($responseFormat === 'xml') {
                $cleanXml = str_ireplace('xmlns="http://tempuri.org/"', '', $response);
                $xml = simplexml_load_string($cleanXml) ?: simplexml_load_string($response);
                if ($xml) {
                    $parsedStatus = strtoupper(trim((string)($xml->{$statusField} ?? '')));
                    foreach ($txidFields as $tf) { $parsedTxid = (string)($xml->{$tf} ?? ''); if (!empty($parsedTxid)) break; }
                    $parsedMsg = (string)($xml->remark ?? $xml->message ?? $xml->msg ?? '');
                }
            } else {
                $parsed = json_decode($response, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    // Auto-unwrap .NET ASMX WebService responses: { "d": { "__type": "...", ... } }
                    if (isset($parsed['d']) && is_array($parsed['d'])) {
                        $parsed = $parsed['d'];
                    }
                    $parsedStatus = strtoupper(trim($parsed[$statusField] ?? ''));
                    foreach ($txidFields as $tf) { $parsedTxid = $parsed[$tf] ?? null; if (!empty($parsedTxid)) break; }
                    $parsedMsg = $parsed['message'] ?? $parsed['msg'] ?? $parsed['remark'] ?? $parsed['ec'] ?? '';
                }
            }
            
            // Map parsed status to internal status
            $finalStatus = 'Pending';
            if ($parsedStatus && in_array($parsedStatus, array_map('strtoupper', $successVals))) {
                $finalStatus = 'Success';
            } elseif ($parsedStatus && in_array($parsedStatus, array_map('strtoupper', $failedVals))) {
                $finalStatus = 'Failed';
            }
            
            return [
                'status'        => $finalStatus,
                'upstream_txid' => !empty($parsedTxid) ? $parsedTxid : null,
                'raw_response'  => $response,
                'message'       => $parsedMsg ?: 'Status: ' . $parsedStatus,
            ];
        }
        // Fallback: If extraParams is not set, return configuration error
        return [
            'status'        => 'Failed',
            'upstream_txid' => null,
            'raw_response'  => '[]',
            'message'       => 'Upstream API parameter mappings are not configured in settings for provider: ' . $apiProvider,
        ];
    }
}
