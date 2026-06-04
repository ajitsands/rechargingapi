<?php
/**
 * Authentication and Security Helper Class
 */

class Auth {
    
    /**
     * Authenticate an Admin
     * 
     * @param string $username
     * @param string $password
     * @return bool True if authentication succeeded
     */
    public static function adminLogin($username, $password) {
        $db = getDBConnection();
        $stmt = $db->prepare("SELECT * FROM admins WHERE username = ?");
        $stmt->execute([$username]);
        $admin = $stmt->fetch();
        
        if ($admin && password_verify($password, $admin['password_hash'])) {
            $_SESSION['admin_logged_in'] = true;
            $_SESSION['admin_id'] = $admin['id'];
            $_SESSION['admin_username'] = $admin['username'];
            return true;
        }
        return false;
    }
    
    /**
     * Authenticate a Vendor
     * 
     * @param string $username
     * @param string $password
     * @return bool True if authentication succeeded
     */
    public static function vendorLogin($username, $password) {
        $db = getDBConnection();
        $stmt = $db->prepare("SELECT * FROM vendors WHERE username = ?");
        $stmt->execute([$username]);
        $vendor = $stmt->fetch();
        
        if ($vendor && $vendor['status'] === 'active' && password_verify($password, $vendor['password_hash'])) {
            $_SESSION['vendor_logged_in'] = true;
            $_SESSION['vendor_id'] = $vendor['id'];
            $_SESSION['vendor_username'] = $vendor['username'];
            $_SESSION['vendor_company'] = $vendor['company_name'];
            return true;
        }
        return false;
    }
    
    /**
     * Terminate Admin Session
     */
    public static function adminLogout() {
        unset($_SESSION['admin_logged_in']);
        unset($_SESSION['admin_id']);
        unset($_SESSION['admin_username']);
    }
    
    /**
     * Terminate Vendor Session
     */
    public static function vendorLogout() {
        unset($_SESSION['vendor_logged_in']);
        unset($_SESSION['vendor_id']);
        unset($_SESSION['vendor_username']);
        unset($_SESSION['vendor_company']);
    }
    
    /**
     * Verify if Admin is Logged In
     * 
     * @return bool
     */
    public static function isAdminLoggedIn() {
        return isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true;
    }
    
    /**
     * Verify if Vendor is Logged In
     * 
     * @return bool
     */
    public static function isVendorLoggedIn() {
        return isset($_SESSION['vendor_logged_in']) && $_SESSION['vendor_logged_in'] === true;
    }
    
    /**
     * Redirect if Admin is not logged in
     */
    public static function requireAdmin() {
        if (!self::isAdminLoggedIn()) {
            header("Location: ../admin/index.php?view=login");
            exit;
        }
    }
    
    /**
     * Redirect if Vendor is not logged in
     */
    public static function requireVendor() {
        if (!self::isVendorLoggedIn()) {
            header("Location: ../vendor/index.php?view=login");
            exit;
        }
    }
    
    /**
     * Generate a cryptographically secure random API token
     * 
     * @return string 64 character hex string
     */
    public static function generateAPIToken() {
        return bin2hex(random_bytes(32));
    }
    
    /**
     * Validate Vendor's API Token for HTTP API requests
     * 
     * @param string $token
     * @return array|false Vendor data array, or false if invalid/inactive
     */
    public static function validateAPIToken($token) {
        if (empty($token)) {
            return false;
        }
        
        $db = getDBConnection();
        $stmt = $db->prepare("SELECT * FROM vendors WHERE api_token = ? AND status = 'active'");
        $stmt->execute([$token]);
        return $stmt->fetch();
    }
}
