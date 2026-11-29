# Ungalin Nanban (உங்களின் நண்பன்) — PHP Backend API

Production-oriented PHP 8+ REST API for the **Ungalin Nanban** Android application and Admin portal.

## Technology Stack

- **PHP 8.0+** (strict types enabled)
- **MySQL 8.0+ / MariaDB 10.4+** with `utf8mb4_unicode_ci` encoding
- **PDO** with prepared statements (`ATTR_EMULATE_PREPARES = false`)
- **PHPMailer v6.9** (`backend/vendor/phpmailer/phpmailer`) for SMTP Email OTP delivery
- Environment-based configuration via `.env`

## Setup & Database Migration Instructions

1. **Configure Environment:**
   Copy `.env.example` to `.env` and configure your MySQL and SMTP credentials:
   ```cmd
   copy backend\.env.example backend\.env
   ```

2. **Fresh Install OR Phase 2 Migration:**
   - For a **fresh database install**:
     ```cmd
     C:\xampp\mysql\bin\mysql.exe -u root --default-character-set=utf8mb4 < backend\database\schema.sql
     ```
   - For an **existing Phase 1 installation** (non-destructive migration):
     ```cmd
     C:\xampp\mysql\bin\mysql.exe -u root --default-character-set=utf8mb4 < backend\database\migrations\002_phase2_email_otp_auth.sql
     ```

3. **Configure SMTP in `backend/.env`:**
   ```ini
   SMTP_HOST=smtp.gmail.com
   SMTP_PORT=587
   SMTP_USERNAME=your-email@gmail.com
   SMTP_PASSWORD=your-app-password
   SMTP_ENCRYPTION=tls
   SMTP_FROM_EMAIL=your-email@gmail.com
   SMTP_FROM_NAME="Ungalin Nanban (உங்களின் நண்பன்)"
   ```
   *(If `SMTP_HOST` is left blank, `POST /api/auth/request-otp` returns a clear `503` configuration error and never pretends an email was sent.)*

4. **Start the Development Server:**
   ```cmd
   C:\xampp\php\php.exe -S 0.0.0.0:8000 -t backend\public
   ```
