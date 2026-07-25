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
        
        $inTxn = $db->inTransaction();
        if (!$inTxn) {
            $db->beginTransaction();
        }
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
            
            if (!$inTxn) {
                $db->commit();
            }
            return $balanceAfter;
        } catch (Exception $e) {
            if (!$inTxn && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Get the current Admin Main Wallet balance
     * 
     * @param int $adminId Optional admin id, defaults to 1
     * @return float
     */
    public static function getAdminBalance($adminId = 1) {
        $db = getDBConnection();
        $stmt = $db->prepare("SELECT wallet_balance FROM admins WHERE id = ?");
        $stmt->execute([$adminId]);
        $admin = $stmt->fetch();
        if (!$admin) {
            $stmt = $db->query("SELECT wallet_balance FROM admins ORDER BY id ASC LIMIT 1");
            $admin = $stmt ? $stmt->fetch() : null;
        }
        return $admin ? (float)$admin['wallet_balance'] : 0.0;
    }

    /**
     * Adjust Admin Main Wallet balance (Credit / Debit / Transfer_Out / Transfer_In)
     * 
     * @param float $amount Amount to adjust (positive for Credit, negative for Debit)
     * @param string $description Reason for transaction
     * @param string $type Credit, Debit, Transfer_Out, or Transfer_In
     * @param int|null $vendorId Target vendor ID if applicable
     * @param int $adminId Admin ID, defaults to 1
     * @return float New balance
     * @throws Exception if insufficient balance
     */
    public static function adjustAdminBalance($amount, $description, $type = 'Credit', $vendorId = null, $adminId = 1) {
        $db = getDBConnection();
        
        $inTxn = $db->inTransaction();
        if (!$inTxn) {
            $db->beginTransaction();
        }
        
        try {
            // Lock the admin row for update
            $lockQuery = "SELECT id, wallet_balance FROM admins WHERE id = ?";
            if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
                $lockQuery .= " FOR UPDATE";
            }
            $stmt = $db->prepare($lockQuery);
            $stmt->execute([$adminId]);
            $admin = $stmt->fetch();
            
            if (!$admin) {
                $firstStmt = $db->query("SELECT id, wallet_balance FROM admins ORDER BY id ASC LIMIT 1");
                $admin = $firstStmt ? $firstStmt->fetch() : null;
                if (!$admin) {
                    throw new Exception("Admin account not found.");
                }
                $adminId = $admin['id'];
            }
            
            $balanceBefore = (float)$admin['wallet_balance'];
            $balanceAfter = $balanceBefore + (float)$amount;
            
            if ($balanceAfter < 0) {
                throw new Exception("Insufficient Admin Main Wallet balance. Current: ₹" . number_format($balanceBefore, 2) . ", Required: ₹" . number_format(abs($amount), 2));
            }
            
            // Update admin wallet balance
            $updateStmt = $db->prepare("UPDATE admins SET wallet_balance = ? WHERE id = ?");
            $updateStmt->execute([$balanceAfter, $adminId]);
            
            // Insert admin wallet log
            $logStmt = $db->prepare("
                INSERT INTO admin_wallet_logs (admin_id, amount, balance_before, balance_after, type, description, vendor_id)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            $logStmt->execute([
                $adminId,
                $amount,
                $balanceBefore,
                $balanceAfter,
                $type,
                $description,
                $vendorId
            ]);
            
            if (!$inTxn) {
                $db->commit();
            }
            return $balanceAfter;
        } catch (Exception $e) {
            if (!$inTxn && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Atomically transfer funds between Admin Main Wallet and Vendor Wallet
     * 
     * @param int $vendorId Target vendor ID
     * @param float $amount Amount (must be positive)
     * @param string $type 'Credit' (Admin -> Vendor) or 'Debit' (Vendor -> Admin)
     * @param string $remarks Optional notes
     * @param int $adminId Admin ID
     * @return array Array with vendor new balance and admin new balance
     * @throws Exception
     */
    public static function transferAdminToVendor($vendorId, $amount, $type = 'Credit', $remarks = '', $adminId = 1) {
        if ($amount <= 0) {
            throw new Exception("Please enter a valid positive amount.");
        }
        
        $db = getDBConnection();
        $db->beginTransaction();
        
        try {
            // Get vendor details
            $vStmt = $db->prepare("SELECT id, company_name, username FROM vendors WHERE id = ?");
            $vStmt->execute([$vendorId]);
            $vendor = $vStmt->fetch();
            if (!$vendor) {
                throw new Exception("Vendor with ID {$vendorId} not found.");
            }
            $vendorName = !empty($vendor['company_name']) ? $vendor['company_name'] : $vendor['username'];
            
            if ($type === 'Credit') {
                // Admin -> Vendor: Deduct from Admin Wallet, Credit to Vendor Wallet
                $adminDesc = "Fund transfer to Vendor {$vendorName} (ID: {$vendorId})" . ($remarks ? " - {$remarks}" : "");
                $adminBalAfter = self::adjustAdminBalance(-$amount, $adminDesc, 'Transfer_Out', $vendorId, $adminId);
                
                $vendorDesc = !empty($remarks) ? $remarks : "Balance funded from Admin Main Wallet";
                $vendorBalAfter = self::adjustBalance($vendorId, $amount, $vendorDesc, 'Credit');
            } else {
                // Vendor -> Admin: Deduct from Vendor Wallet, Credit to Admin Wallet
                $vendorDesc = !empty($remarks) ? $remarks : "Balance returned to Admin Main Wallet";
                $vendorBalAfter = self::adjustBalance($vendorId, -$amount, $vendorDesc, 'Debit');
                
                $adminDesc = "Fund return from Vendor {$vendorName} (ID: {$vendorId})" . ($remarks ? " - {$remarks}" : "");
                $adminBalAfter = self::adjustAdminBalance($amount, $adminDesc, 'Transfer_In', $vendorId, $adminId);
            }
            
            $db->commit();
            return [
                'vendor_balance' => $vendorBalAfter,
                'admin_balance' => $adminBalAfter,
                'vendor_name' => $vendorName
            ];
        } catch (Exception $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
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
