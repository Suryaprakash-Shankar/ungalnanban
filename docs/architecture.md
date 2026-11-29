# Ungalin Nanban (உங்களின் நண்பன்) — System Architecture

## 1. Overview

**Ungalin Nanban** is a Tamil-first assistance ecosystem designed for highway drivers, farmers, livestock owners, and rural citizens across all 38 districts of Tamil Nadu.

The system is architected into three decoupled tiers:
1. **Android Application (`android-app/`)**: Native Kotlin container + hardened Android `WebView` + `UngalinNanbanBridge` (`@JavascriptInterface`).
2. **REST API Backend (`backend/`)**: PHP 8+ modular MVC/service architecture using PDO prepared statements and MySQL (`utf8mb4`).
3. **Admin Portal (`admin/`)**: Responsive PHP administration console for managing statewide districts, highway hazards, market prices, hospitals, mechanics, schemes, vaccination camps, marketplace listings, and user reports.

```text
+-------------------------------------------------------------------+
|                   Android Application (API 26+)                   |
|  +---------------------------+   +-----------------------------+  |
|  | WebView UI (HTML/CSS/JS)  |<->| UngalinNanbanBridge (Kotlin)|  |
|  | - Tamil / English i18n    |   | - SharedPreferences         |  |
|  | - Night Driving Dark Mode |   | - GPS / Location Service*   |  |
|  | - 10 Feature Modules      |   | - Voice / TTS / Dialer      |  |
|  +-------------+-------------+   +-----------------------------+  |
+----------------|--------------------------------------------------+
                 | HTTPS / JSON REST API
                 v
+-------------------------------------------------------------------+
|                      PHP 8+ Backend REST API                      |
|  - Router & CORS Middleware        - Centralized ErrorHandler     |
|  - Validator & Response Helpers    - PDO Prepared Statements      |
|  - Server-Side External API Proxies (Gemini AI*, Weather*, SMTP*) |
+----------------|--------------------------------------------------+
                 | PDO (utf8mb4_unicode_ci)
                 v
+-------------------------------------------------------------------+
|                         MySQL 8+ Database                         |
|  - districts (38 TN Districts)     - users & user_settings        |
|  - admin_users (password_hash)     - audit_logs                   |
+-------------------------------------------------------------------+
                 ^
                 | PDO + Session Guard + CSRF Protection
+----------------|--------------------------------------------------+
|                       Admin Website (PHP)                         |
|  - 6 Summary Metrics Cards         - 12 Management Modules        |
+-------------------------------------------------------------------+
```

## 2. Security Design

- **Zero Client-Side Secrets**: Neither the Android WebView JS nor Kotlin classes store database credentials, Gemini API keys, or third-party tokens. All external API keys live exclusively in `backend/.env`.
- **SQL Injection Prevention**: `Database.php` disables emulated prepares (`PDO::ATTR_EMULATE_PREPARES => false`) and all queries use parameterized prepared statements.
- **Password Storage**: Passwords in `users` and `admin_users` are stored exclusively as hashes generated via PHP's `password_hash($password, PASSWORD_DEFAULT)` and verified via `password_verify()`.
- **XSS Prevention**: The Admin website escapes all dynamic values through `e()` (`htmlspecialchars(..., ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`), and the mobile app uses `textContent` rather than `innerHTML` for user inputs.
- **Session Hardening**: Admin sessions use `HttpOnly`, `SameSite=Strict`, session ID regeneration upon authentication, and cryptographic CSRF tokens on all POST forms.
