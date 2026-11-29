# Installation & Local Setup Guide

Follow this guide to set up the **Ungalin Nanban (உங்களின் நண்பன்)** platform on a local machine for testing and development.

---

## 🛠️ Prerequisites

1. **PHP 8.2 or 8.3** (CLI and Web server; XAMPP, Laragon, or standalone PHP).
   - Required extensions: `pdo_mysql`, `curl`, `mbstring`, `openssl`, `json`, `fileinfo`.
2. **MySQL 8.0+** or **MariaDB 10.4+**.
3. **Android Studio** (Koala / Ladybug or newer) with Android SDK 34 (API 34) and OpenJDK 17.
4. **Git** and standard shell utilities.

---

## 1. Database Configuration

1. Start your local MySQL service (e.g. via XAMPP Control Panel).
2. Open a MySQL terminal or phpMyAdmin and create the database:
   ```sql
   CREATE DATABASE ungalin_nanban CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```
3. Apply all database migrations in sequential order:
   ```powershell
   cd backend\database\migrations
   mysql -u root ungalin_nanban < 002_phase2_email_otp_auth.sql
   mysql -u root ungalin_nanban < 003_phase3_admin_and_modules.sql
   mysql -u root ungalin_nanban < 006_phase6_agriculture_livestock.sql
   mysql -u root ungalin_nanban < 007_phase7_ai_assistant_and_greetings.sql
   mysql -u root ungalin_nanban < 008_phase8_ramanathapuram_3d_map.sql
   ```
4. Create the initial Super Admin account:
   ```powershell
   php backend\scripts\setup-super-admin.php
   ```

---

## 2. Backend API Setup

1. Copy the example environment file:
   ```powershell
   cp backend\.env.example backend\.env
   ```
2. Open `backend\.env` and configure your local settings:
   ```ini
   APP_ENV=local
   APP_DEBUG=true
   APP_URL=http://localhost:8000
   
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_NAME=ungalin_nanban
   DB_USER=root
   DB_PASS=
   
   GEMINI_API_KEY=YOUR_GEMINI_API_KEY
   SMTP_HOST=smtp.gmail.com
   SMTP_PORT=587
   SMTP_USER=your-email@gmail.com
   SMTP_PASS=your-app-password
   ```
3. Start the PHP development server:
   ```powershell
   php -S 0.0.0.0:8000 -t backend\public
   ```
4. Verify server health:
   Navigate to `http://localhost:8000/api/health` in your browser. You should receive:
   ```json
   {"success": true, "message": "Ungalin Nanban API is running"}
   ```

---

## 3. Admin Panel Access

1. Ensure the backend server is running on port `8000`.
2. The administration web panel is located at `http://localhost:8000/admin` (or configured via your local Apache virtual host pointing to `admin/`).
3. Sign in using your Super Admin email and password.

---

## 4. Running Verification Test Suites

Verify all backend modules by running the integration test scripts:
```powershell
php backend\scripts\test-phase6-endpoints.php
php backend\scripts\test-phase7-endpoints.php
php backend\scripts\test-phase8-endpoints.php
```
All tests should output `[PASS]` status.
