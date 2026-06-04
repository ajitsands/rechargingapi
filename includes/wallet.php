<?php
/**
 * Transaction-Safe Wallet Engine
 */

class Wallet {
    
    /**
     * Get the current wallet balance of a vendor
     * 
     * @param int $vendorId
     * @return float
     */
    public static function getBalance($vendorId) {
        $db = getDBConnection();
        $stmt = $db->prepare("SELECT wallet_balance FROM vendors WHERE id = ?");
        $stmt->execute([$vendorId]);
        $vendor = $stmt->fetch();
        return $vendor ? (float)$vendor['wallet_balance'] : 0.0;
    }
    
    /**
     * Add balance (Credit) or manually deduct balance (Debit) with absolute ledger security
     * 
     * @param int $vendorId
     * @param float $amount The amount to add (positive) or deduct (negative)
     * @param string $description Ledger entry reason description
     * @param string $type Credit, Debit, or Refund
     * @param int|null $txnId Optional transaction reference
     * @return float New wallet balance
     * @throws Exception if vendor not found or insufficient balance
     */
    public static function adjustBalance($vendorId, $amount, $description, $type = 'Credit', $txnId = null) {
        $db = getDBConnection();
        
        $db->beginTransaction();
        try {
            // Lock the vendor row for update to prevent concurrent race conditions
            $lockQuery = "SELECT wallet_balance FROM vendors WHERE id = ?";
            if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
                $lockQuery .= " FOR UPDATE";
            }
            $stmt = $db->prepare($lockQuery);
            $stmt->execute([$vendorId]);
            $vendor = $stmt->fetch();
            
            if (!$vendor) {
                throw new Exception("Vendor with ID {$vendorId} not found.");
            }
            
            $balanceBefore = (float)$vendor['wallet_balance'];
            $balanceAfter = $balanceBefore + (float)$amount;
            
            // Check if transaction results in illegal negative balance
            if ($balanceAfter < 0) {
                throw new Exception("Insufficient wallet balance. Current: " . number_format($balanceBefore, 2) . ", Required: " . number_format(abs($amount), 2));
            }
            
            // Update vendor wallet balance
            $updateStmt = $db->prepare("UPDATE vendors SET wallet_balance = ? WHERE id = ?");
            $updateStmt->execute([$balanceAfter, $vendorId]);
            
            // Insert double-entry ledger record
            $logStmt = $db->prepare("
                INSERT INTO wallet_logs (vendor_id, amount, balance_before, balance_after, type, description, transaction_id)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            $logStmt->execute([
                $vendorId,
                $amount,
                $balanceBefore,
                $balanceAfter,
                $type,
                $description,
                $txnId
            ]);
            
            $db->commit();
            return $balanceAfter;
        } catch (Exception $e) {
            $db->rollBack();
            throw $e;
        }
    }
    
    /**
     * Specialized, transaction-safe debit function for a new recharge request.
     * Calculates the commission discount upfront, performs locking checks, and updates the wallet.
     * 
     * @param int $vendorId
     * @param float $requestedAmount Face value of the recharge request
     * @param float $sellingCommissionPercentage The selling commission configured for this vendor's product
     * @return array Deducted amount, commission paid, and new wallet balance
     * @throws Exception if insufficient balance
     */
    public static function deductForRecharge($vendorId, $requestedAmount, $sellingCommissionPercentage) {
        // Math Calculations:
        // Selling Commission % = e.g., 3.5%
        // Commission Paid to Vendor = requestedAmount * (3.5 / 100)
        // Deducted Amount = requestedAmount - Commission Paid to Vendor
        
        $commissionPaid = (float)$requestedAmount * ((float)$sellingCommissionPercentage / 100.0);
        $deductedAmount = (float)$requestedAmount - $commissionPaid;
        
        $db = getDBConnection();
        $db->beginTransaction();
        
        try {
            // Lock the vendor row for update
            $lockQuery = "SELECT wallet_balance FROM vendors WHERE id = ?";
            if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
                $lockQuery .= " FOR UPDATE";
            }
            $stmt = $db->prepare($lockQuery);
            $stmt->execute([$vendorId]);
            $vendor = $stmt->fetch();
            
            if (!$vendor) {
                throw new Exception("Vendor not found.");
            }
            
            $balanceBefore = (float)$vendor['wallet_balance'];
            
            if ($balanceBefore < $deductedAmount) {
                throw new Exception("Insufficient Wallet Balance. Required: " . number_format($deductedAmount, 2) . ", Current: " . number_format($balanceBefore, 2));
            }
            
            $balanceAfter = $balanceBefore - $deductedAmount;
            
            // Deduct balance
            $updateStmt = $db->prepare("UPDATE vendors SET wallet_balance = ? WHERE id = ?");
            $updateStmt->execute([$balanceAfter, $vendorId]);
            
            // Note: We will insert the ledger log once the transaction record itself is created 
            // so we can reference its transaction_id. Thus we return the numbers and let the api controller 
            // write the ledger transaction after logging the main recharge transaction.
            
            $db->commit();
            
            return [
                'success' => true,
                'deducted_amount' => $deductedAmount,
                'commission_paid' => $commissionPaid,
                'balance_before' => $balanceBefore,
                'balance_after' => $balanceAfter
            ];
        } catch (Exception $e) {
            $db->rollBack();
            throw $e;
        }
    }
}
