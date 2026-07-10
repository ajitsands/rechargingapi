<?php
/**
 * Dynamic JSON Callback Sender for Vendor APIs
 */

class CallbackSender {
    
    public static function send($db, $transactionId, $status) {
        // Fetch transaction details, vendor's callback URL, and product details
        $stmt = $db->prepare("
            SELECT t.*, v.callback_url, p.code as product_code
            FROM transactions t
            JOIN vendors v ON t.vendor_id = v.id
            JOIN products p ON t.product_id = p.id
            WHERE t.id = ?
        ");
        $stmt->execute([$transactionId]);
        $tx = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$tx) {
            return ['status' => 'Error', 'response' => 'Transaction not found'];
        }
        
        $callbackUrl = trim($tx['callback_url'] ?? '');
        if (empty($callbackUrl)) {
            return ['status' => 'Not Sent', 'response' => 'No callback URL configured for this vendor'];
        }
        
        // Prepare JSON payload
        $payload = [
            'system_txid'    => $tx['system_txid'],
            'client_txid'    => $tx['client_txid'] ?: '',
            'operator'       => $tx['product_code'],
            'number'         => $tx['recharge_number'],
            'face_value'     => (float)$tx['requested_amount'],
            'deducted_value' => (float)$tx['deducted_amount'],
            'status'         => strtoupper($status), // "SUCCESS" or "FAILED"
            'timestamp'      => date('Y-m-d H:i:s'),  // Server time of callback push
        ];
        
        $jsonPayload = json_encode($payload);
        
        // Dispatch callback via HTTP POST using cURL
        $ch = curl_init($callbackUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonPayload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Content-Length: ' . strlen($jsonPayload)
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, 8); // 8 seconds timeout
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);
        
        if ($response === false) {
            $statusStr = 'Failed';
            $responseStr = 'cURL error: ' . $curlError;
        } else {
            $statusStr = ($httpCode >= 200 && $httpCode < 300) ? 'Success' : 'Failed';
            $responseStr = "HTTP {$httpCode}: " . $response;
        }
        
        return [
            'status' => $statusStr,
            'response' => $responseStr
        ];
    }
}
