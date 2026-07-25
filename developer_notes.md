# Developer Documentation - Multi-API Recharge Routing System

This document serves as a guide for developers who will maintain, configure, or extend the Multi-API Recharge system.

---

## 1. What was Implemented
- **Multiple API Routing Support**: Added support for up to 3 API providers (`mrobotics`, `myskywallet`, and `api3`).
- **Database Self-Healing Migrations**: Automatically runs updates on `config/db.php` initialization to add `api_provider` columns to `products` and `api_settings`, drops single-column keys, and seeds default credentials.
- **Admin Panel Controls**: 
  - Admin can map each product operator to a specific provider via the dropdowns on the **Commissions** page.
  - Admin can set distinct credential configs (URL, Token, Username) for all 3 providers on the **Settings** page.
  - Admin can override settings on a per-vendor basis specifically for any provider.

---

## 2. File Structure Changes
The following files contain the multi-API functionality:
1. **`config/db.php`**: Database connections, migrations, and global provider settings seeder.
2. **`includes/recharge_gateway.php`**: The routing manager. It reads the product's provider configuration, loads credentials, executes HTTP requests, parses responses, and logs transaction payloads.
3. **`admin/index.php`**: Control panel forms, commission selectors, vendor overrides routing interfaces, and credentials managers.
4. **`schema.sql`**: Updated core SQL template representing a fresh database installation schema.

---

## 3. How to Setup a New Provider using "API 3 / Custom"
If you want to replace **API 3 / Custom** with a real provider (e.g. Roundpay, J9, etc.) in the future, follow these steps:

### Step 1: Set credentials in Admin Panel
Log in to the Admin Dashboard, go to **Settings**, scroll down to **API 3 / Custom Settings**, and configure:
- **Upstream URL Endpoint**: Set the new provider's gateway URL.
- **Secret Token**: Set the API authentication key.
- **Username**: Set username if required (otherwise leave blank).

### Step 2: Implement request & response mapping
**Already implemented** — the `api3` block in `includes/recharge_gateway.php` is configured for Ambika Multi Services.

**API Details:**
- **Method:** `GET`
- **Endpoint:** `{api_url}?token=&mobile=&operator=&amount=&refid=`
- **Live URL:** `https://ambikamultiservices.com/api/Recharge/DoRecharge`
- **Docs:** https://ambikamultiservices.com/APIDocument#rechargerequest

**Request Parameters:**
| Param | Source | Description |
|-------|--------|-------------|
| `token` | `api_token` from settings | Your Ambika API authentication token |
| `mobile` | `recharge_number` | Customer mobile / DTH account number |
| `operator` | `product.code` | Ambika operator code string (e.g. `AT`, `JIO`) |
| `amount` | `amount` | Recharge amount |
| `refid` | `system_txid` | Your unique transaction reference ID |
| `username` | `api_username` | (Optional) Only sent when configured |

**Response JSON:**z
```json
{
  "status": "SUCCESS",
  "message": "Recharge successful",
  "operatorid": "AMB123456789",
  "lapuid": "AMB123456789",
  "refid": "TXN_XXXXXXXXXXXXXXXX",
  "amount": "100",
  "mobile": "9876543210"
}
```

**Status Mapping:**
| Ambika `status` | Internal Status |
|-----------------|-----------------|
| `SUCCESS`, `SUCCESSFUL`, `OK`, `1`, `TRUE` | `Success` |
| `FAILED`, `FAIL`, `FAILURE`, `ERROR`, `0`, `2` | `Failed` |
| `PENDING`, `PROCESSING`, `INPROCESS` | `Pending` |

**Upstream TxID:** Extracted from `operatorid` → `lapuid` → `txnid` → `txid` (in priority order).
1. **Prepare URL and parameters**:
   ```php
   $params = [
       'token' => $apiToken,
       'mobile' => $mobileNumber,
       'amount' => $amount,
       'operator' => $operatorCode,
       'refid' => $txid,
   ];
   $requestUrl = $apiUrl . '?' . http_build_query($params);
   ```
2. **Execute cURL Request**:
   Use the existing cURL wrapper in `recharge_gateway.php` or send a GET/POST request.
3. **Parse Response**:
   - If JSON response:
     ```php
     $responseObj = json_decode($rawResponse, true);
     // Map status (Success, Pending, Failed)
     ```
   - If XML response:
     ```php
     $cleanXml = str_ireplace('xmlns=', 'ns=', $rawResponse); // clean namespaces
     $xmlObj = simplexml_load_string($cleanXml);
     // Map status (Success, Pending, Failed)
     ```
4. **Return Results**:
   Ensure you return an array containing standard keys:
   ```php
   return [
       'status' => 'Success', // 'Success', 'Pending', or 'Failed'
       'upstream_txid' => $upstreamTxid, // Unique transaction ID from upstream
       'raw_response' => $rawResponse,
       'message' => $remarkMessage
   ];
   ```

---

## 4. How Sandbox / Mock Mode works
To test recharges without using real funds, the system triggers sandbox mode when the configured **API Token** contains the word `MOCK` (e.g., `MOCK_SKY_WALLET_TOKEN_12345`).

Inside sandbox mode, the transaction result is determined by the **recharge amount**:
- **Any amount (except below)**: Returns `SUCCESS` (Transaction ID is generated dynamically).
- **`777.00`**: Returns `PENDING` (Useful to test pending checks or callbacks).
- **`999.00` or `99.00`**: Returns `FAILED` (e.g., Insufficient balance / connection rejected).

This allows end-to-end sandbox testing of the system without hitting live upstream APIs.
