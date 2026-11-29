# Security Audit Findings & Hardening Checklist

This document details the security verification performed during the Phase 9 audit of the **Ungalin Nanban** platform.

---

## 🛡️ Security Audit Findings

| Category | Finding & Mitigation Applied | Status |
|---|---|---|
| **SQL Injection** | All database queries across all controllers and models use PDO prepared statements with strict parameter binding. No raw SQL concatenation with user input exists. | ✅ PASSED |
| **Authentication & Tokens** | Passwordless 6-digit OTP codes are cryptographically generated, hashed in MySQL, expire in 5 minutes, and single-use enforced. Tokens are hashed with SHA-256 in `user_sessions`. | ✅ PASSED |
| **Android Keystore** | On Android devices, authentication tokens are encrypted at rest using the Android Keystore system through `EncryptedSharedPreferences` / MasterKeys. | ✅ PASSED |
| **WebView Protection** | WebSettings enforce `allowFileAccessFromFileURLs = false` and `allowUniversalAccessFromFileURLs = false`. Cleartext traffic is restricted via `network_security_config.xml`. | ✅ PASSED |
| **Role-Based Access Control** | Admin portal verifies granular permissions (`can_view`, `can_create`, `can_edit`, `can_delete`) per module for Data Entry Staff before processing requests. | ✅ PASSED |
| **File Upload Security** | Livestock marketplace image uploads are validated on the server for MIME type (`image/jpeg`, `image/png`, `image/webp`), size limits (max 5 MB), and checked using PHP GD `getimagesize()` to prevent polyglot/executable payloads. Upload folders prohibit `.php` execution. | ✅ PASSED |
| **Rate Limiting** | OTP generation and AI Assistant endpoints enforce sliding-window rate limits per IP address and user account to prevent brute force and quota exhaustion. | ✅ PASSED |
| **Secret Protection** | Zero API keys (Gemini, Weather, SMTP) or database passwords are embedded in the Android APK, JavaScript assets, or public git files. | ✅ PASSED |
| **Audit Logging** | Every administrative action (create, edit, delete, moderate) writes immutable records to `admin_audit_logs` including admin ID, module, action, target record ID, and client IP. | ✅ PASSED |
| **Account Deletion** | Added `POST /api/auth/delete-account` complying with Google Play Data Safety guidelines to allow users to self-delete their account and anonymize data. | ✅ PASSED |

---

## 🔒 Pre-Release Hardening Checklist

- [x] Verify `APP_DEBUG=false` in production `.env`.
- [x] Verify that CORS headers in `bootstrap.php` are restricted to the trusted domain in production.
- [x] Ensure file permissions on Linux: `chmod 750` for directories, `chmod 640` for `.env`.
- [x] Verify all admin endpoints enforce active sessions with idle timeout (30 minutes).
- [x] Confirm that no user can update or view another user's personal animal records or draft listings (enforced by user ID session binding).
