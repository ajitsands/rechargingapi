<?php
/**
 * Software Billing and Licensing Suspension Engine
 */

class Billing {

    /**
     * Synchronizes billing records from the first transaction month to the current month.
     * Calculates monthly recharge volumes and updates the software billing log.
     * 
     * @param PDO $db
     */
    public static function syncBilling($db) {
        // 1. Fetch global billing settings
        $minCharge = 500.00;
        $chargeRate = 150.00;
        $dueDay = 10;

        try {
            $settingsStmt = $db->query("SELECT setting_key, setting_value FROM global_settings");
            if ($settingsStmt) {
                $settings = $settingsStmt->fetchAll(PDO::FETCH_KEY_PAIR);
                if (isset($settings['owner_min_monthly_charge'])) {
                    $minCharge = (float)$settings['owner_min_monthly_charge'];
                }
                if (isset($settings['owner_charge_per_lakh'])) {
                    $chargeRate = (float)$settings['owner_charge_per_lakh'];
                }
                if (isset($settings['owner_due_day_of_month'])) {
                    $dueDay = (int)$settings['owner_due_day_of_month'];
                }
            }
        } catch (Exception $e) {
            // Use defaults if query fails
        }

        // 2. Determine the starting month
        $startMonthStr = date('Y-m'); // Default to current month
        try {
            $firstTxStmt = $db->query("SELECT MIN(created_at) FROM transactions");
            $firstTxTime = $firstTxStmt->fetchColumn();
            if ($firstTxTime) {
                $startMonthStr = date('Y-m', strtotime($firstTxTime));
            }
        } catch (Exception $e) {
            // Ignore, default to current
        }

        // Create Date objects to iterate month-by-month
        $start = new DateTime($startMonthStr . '-01 00:00:00');
        $end = new DateTime('first day of this month 00:00:00');
        $end->modify('+1 month'); // Include current month in iteration

        $interval = new DateInterval('P1M');
        $period = new DatePeriod($start, $interval, $end);

        // 3. Loop through each month and process billing
        foreach ($period as $dt) {
            $monthStr = $dt->format('Y-m');
            
            // Start and end parameters for transaction query
            $monthStart = $dt->format('Y-m-01 00:00:00');
            $nextMonthDt = clone $dt;
            $nextMonthDt->modify('+1 month');
            $monthEnd = $nextMonthDt->format('Y-m-01 00:00:00');

            // Calculate total successful recharge amount for this month
            $volStmt = $db->prepare("
                SELECT SUM(requested_amount) 
                FROM transactions 
                WHERE status = 'Success' 
                  AND created_at >= ? 
                  AND created_at < ?
            ");
            $volStmt->execute([$monthStart, $monthEnd]);
            $volume = (float)$volStmt->fetchColumn();

            // Calculate the software charge: MinCharge + ((Volume / 100,000) * ChargeRate)
            $calculatedCharge = $minCharge + (($volume / 100000.0) * $chargeRate);

            // Calculate standard due date: the Xth day of the next month
            // If next month has fewer days than dueDay (unlikely for day 10, but good practice), PHP DateTime handles it
            $dueMonthStr = $nextMonthDt->format('Y-m');
            $dueDateStr = sprintf('%s-%02d', $dueMonthStr, $dueDay);

            // Check if record exists
            $checkStmt = $db->prepare("SELECT id, status FROM software_billing WHERE billing_month = ?");
            $checkStmt->execute([$monthStr]);
            $existing = $checkStmt->fetch();

            if (!$existing) {
                // Insert new unpaid record
                $ins = $db->prepare("
                    INSERT INTO software_billing (billing_month, total_recharge_amount, calculated_charge, status, due_date)
                    VALUES (?, ?, ?, 'Unpaid', ?)
                ");
                $ins->execute([$monthStr, $volume, $calculatedCharge, $dueDateStr]);
            } else {
                // If it exists and is unpaid, update current volume and charge
                if ($existing['status'] === 'Unpaid') {
                    $upd = $db->prepare("
                        UPDATE software_billing 
                        SET total_recharge_amount = ?, calculated_charge = ? 
                        WHERE billing_month = ? AND status = 'Unpaid'
                    ");
                    $upd->execute([$volume, $calculatedCharge, $monthStr]);
                }
            }
        }
    }

    /**
     * Checks whether the API should be blocked because of overdue unpaid software licensing charges.
     * 
     * @param PDO $db
     * @return bool True if the API is blocked, false otherwise.
     */
    public static function isApiBlocked($db) {
        $today = date('Y-m-d');
        
        try {
            $stmt = $db->prepare("
                SELECT COUNT(*) 
                FROM software_billing 
                WHERE status = 'Unpaid' 
                  AND (
                      (extended_date IS NULL AND ? >= due_date)
                      OR 
                      (extended_date IS NOT NULL AND ? >= extended_date)
                  )
            ");
            $stmt->execute([$today, $today]);
            $overdueCount = (int)$stmt->fetchColumn();
            
            return $overdueCount > 0;
        } catch (Exception $e) {
            // In case of error, default to unblocked to prevent site-wide crashes
            return false;
        }
    }
}
