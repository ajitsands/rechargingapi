# Multi-API Recharge Routing System - Installation & Deployment Guide

This guide provides step-by-step instructions for deploying the Multi-API Recharge Routing System to a new production or staging server.

---

## 1. System Requirements

Ensure the target server meets the following prerequisites:

*   **Operating System**: Linux (Ubuntu 20.04/22.04 LTS or CentOS recommended) or Windows Server.
*   **Web Server**: Apache (with `mod_rewrite` enabled) or Nginx.
*   **PHP Version**: PHP 7.4 or higher (PHP 8.1+ recommended).
*   **Required PHP Extensions**:
    *   `pdo_mysql` (for database connectivity)
    *   `curl` (for API upstream communication)
    *   `json` (for request/response parsing)
    *   `session` (for admin/owner authentication)
    *   `openssl` (for secure connection handling)
*   **Database**: MySQL 5.7+ or MariaDB 10.3+.
*   **Git**: Required if setting up Git-based auto-deployment.

---

## 2. Directory Permissions

The web server process (e.g., `www-data` on Apache/Ubuntu, `nginx` on Nginx, or `IUSR` on IIS) needs write permissions to the following locations to function correctly:

| Directory/File | Purpose | Recommended Permissions |
| :--- | :--- | :--- |
| `/config/` | To auto-create and write `db_credentials.php` if missing | `775` or `755` (Write access to owner/group) |
| `/uploads/` | To store tenant logos, assets, and branding uploads | `775` or `755` |
| `/backups/` | To store local database/system backups | `775` or `755` |
| `/callback_log.txt` | Logs callback receiver payload data | Write permissions (`664` or `644`) |
| `/deploy.log` | Webhook git deployment logging | Write permissions (`664` or `644`) |

---

## 3. Database Setup & Installation

The application includes a **self-healing database engine** that automatically sets up the schema and runs database migrations on first access. You can set it up in one of two ways:

### Option A: Automatic Setup (Recommended)
1. Copy the code files to your server's web root.
2. In the folder `config/`, create a file named `db_credentials.php` manually (or wait for the system to auto-create it with defaults on first run).
3. Open `config/db_credentials.php` and configure your database parameters:
   ```php
   <?php
   // Database Configuration Credentials
   define('DB_HOST', 'localhost');      // Database host (usually localhost)
   define('DB_USER', 'your_db_user');   // Database username
   define('DB_PASS', 'your_db_password'); // Database password
   define('DB_NAME', 'recharging_db');    // Database name
   ```
4. Access the homepage or database checker page (`db_check.php`) via your browser. The application will:
   * Connect to MySQL.
   * Auto-create the database `recharging_db` if it doesn't exist (requires `CREATE DATABASE` privilege).
   * Import the database structure from `schema.sql`.
   * Seed default categories, products, and default logins.
   * Execute self-healing column additions and tables.

### Option B: Manual Schema Import
If your database user does not have creation privileges, or you prefer manual setup:
1. Create the database via your hosting control panel (e.g., cPanel, Plesk) or CLI:
   ```sql
   CREATE DATABASE recharging_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```
2. Import the default schema file `schema.sql` (located in the root directory) or the backup SQL script if restoring:
   ```bash
   mysql -u your_db_user -p recharging_db < schema.sql
   ```
3. Update `config/db_credentials.php` with the correct credentials.
4. Run the database checker by visiting `https://yourdomain.com/db_check.php` to verify that all column migrations are successfully applied.

---

## 4. Default Credentials

Immediately after installation, secure the default accounts by logging in and changing the passwords:

*   **System Owner Panel** (`/owner/`):
    *   **Username**: `owner`
    *   **Password**: `owner123`
*   **System Admin Panel** (`/admin/`):
    *   **Username**: `admin`
    *   **Password**: `admin123`

---

## 5. Webhook-Based Auto-Deployment (Optional)

The application includes a secure GitHub webhook auto-deployment script in `deploy.php`. To enable automatic updates whenever you push to your `main` branch:

1. Open `deploy.php` and set your custom security token:
   ```php
   define('GITHUB_WEBHOOK_SECRET', 'YOUR_STRONG_SECRET_TOKEN');
   ```
2. Configure a Webhook in your GitHub Repository settings:
   *   **Payload URL**: `https://yourdomain.com/deploy.php`
   *   **Content type**: `application/json`
   *   **Secret**: `YOUR_STRONG_SECRET_TOKEN` (must match the constant in `deploy.php`)
   *   **Events**: Select **Just the push event**.
3. Ensure the web server user has an SSH key registered with GitHub to run `git pull` seamlessly without password prompts.
4. Trigger a push to `main` and check `/deploy.log` to verify deployment logs.

---

## 6. Verification and Troubleshooting

*   **Database Check Tool**: Visit `https://yourdomain.com/db_check.php` in your browser. This tool outputs a log confirming database tables, self-healing columns, and custom mappings.
*   **Upstream Connection Testing**:
    *   The application features a Sandbox/Mock mode to test integrations without using real funds.
    *   Go to **Settings** in the Admin panel.
    *   Add the word `MOCK` anywhere in the API token (e.g., `MOCK_TEST_123`).
    *   Initiate a test recharge transaction. A recharge amount of `777.00` will test the `Pending` state/callback routing, while `999.00` or `99.00` will test `Failed` routing. All other amounts return `Success`.
*   **API Logs**: Visit the **API Logs** section in the Admin Dashboard to inspect JSON/XML request and response payloads in real-time.
