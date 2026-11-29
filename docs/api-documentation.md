# Ungalin Nanban (உங்களின் நண்பன்) — REST API Documentation

## Base URL

- **Local PHP Built-in Server**: `http://localhost:8000/api`
- **Android Emulator**: `http://10.0.2.2:8000/api`
- **XAMPP Apache**: `http://localhost/ungalnanban/backend/public/api`

All endpoints return UTF-8 encoded JSON (`Content-Type: application/json; charset=utf-8`).

---

## 1. Health Check (`GET /api/health`)

Verifies that the Ungalin Nanban PHP REST API is reachable and operational.

### Example Response (`200 OK`)

```json
{
  "success": true,
  "message": "Ungalin Nanban API is running"
}
```

---

## 2. List Tamil Nadu Districts (`GET /api/districts`)

Retrieves all 38 active districts of Tamil Nadu from the MySQL `districts` table in both English and Tamil (`utf8mb4`).

- **Query Parameters** (optional): `region` (`North`, `South`, `Central`, `West`)

---

## 3. Request Email OTP (`POST /api/auth/request-otp`)

Generates a cryptographically secure 6-digit OTP (`random_int(0, 999999)`), stores only its `password_hash()` in `email_otps` with a 5-minute expiry, invalidates prior unverified OTPs for the email, and sends the bilingual Tamil/English verification email via PHPMailer SMTP.

### Request Body

```json
{
  "email": "user@example.com"
}
```

### Success Response (`200 OK`)

```json
{
  "success": true,
  "message": "If the email can receive a code, an OTP has been sent.",
  "cooldown_seconds": 60,
  "expires_in_seconds": 300,
  "resent": false
}
```

### Cooldown / Rate Limit Response (`429 Too Many Requests`)

```json
{
  "success": false,
  "message": "Please wait 52 seconds before requesting another OTP.",
  "retry_after_seconds": 52
}
```

### Unconfigured SMTP Response (`503 Service Unavailable`)

```json
{
  "success": false,
  "message": "SMTP email service is not configured on the server. Please configure SMTP_HOST, SMTP_PORT, and SMTP_FROM_EMAIL in backend/.env."
}
```

---

## 4. Resend Email OTP (`POST /api/auth/resend-otp`)

Applies the 60-second resend cooldown and rate limits, invalidates the previous OTP, and delivers a new 6-digit OTP via SMTP.

### Request Body

```json
{
  "email": "user@example.com"
}
```

---

## 5. Verify Email OTP (`POST /api/auth/verify-otp`)

Verifies the 6-digit OTP against the latest active OTP hash for the email. Enforces 5-minute expiry, single-use invalidation, and a maximum of 5 verification attempts per OTP.

### Request Body

```json
{
  "email": "user@example.com",
  "otp": "123456"
}
```

### Response A — Existing Active User (`200 OK`)

```json
{
  "success": true,
  "requires_registration": false,
  "user": {
    "id": 1,
    "full_name": "Murugan K",
    "email": "user@example.com",
    "email_verified_at": "2026-11-28 23:45:00",
    "mobile_number": "9876543210",
    "district_id": 21,
    "district_name_en": "Ramanathapuram",
    "district_name_ta": "இராமநாதபுரம்",
    "preferred_language": "ta",
    "account_status": "active",
    "created_at": "2026-11-28 23:40:00"
  },
  "token": "64-hex-char-raw-bearer-token-returned-once"
}
```

### Response B — New User Requiring Registration (`200 OK`)

```json
{
  "success": true,
  "requires_registration": true,
  "verification_reference": "64-hex-char-single-use-short-lived-reference",
  "email": "user@example.com"
}
```

---

## 6. Complete New User Registration (`POST /api/auth/register`)

Validates the single-use `verification_reference`, confirms email verification, prevents duplicate email/mobile registration, consumes the reference atomically, creates the user + `user_settings` records, and issues an authenticated bearer session token.

### Request Body

```json
{
  "verification_reference": "64-hex-char-single-use-short-lived-reference",
  "full_name": "Murugan K",
  "mobile_number": "9876543210",
  "district_id": 21,
  "preferred_language": "ta",
  "accepted_terms": true
}
```

### Success Response (`201 Created`)

```json
{
  "success": true,
  "message": "Registration completed successfully.",
  "user": {
    "id": 1,
    "full_name": "Murugan K",
    "email": "user@example.com",
    "email_verified_at": "2026-11-28 23:45:10",
    "mobile_number": "9876543210",
    "district_id": 21,
    "district_name_en": "Ramanathapuram",
    "district_name_ta": "இராமநாதபுரம்",
    "preferred_language": "ta",
    "account_status": "active",
    "created_at": "2026-11-28 23:45:10"
  },
  "token": "64-hex-char-raw-bearer-token-returned-once"
}
```

---

## 7. Get Current Authenticated User (`GET /api/auth/me`)

Requires header: `Authorization: Bearer <token>`

### Success Response (`200 OK`)

```json
{
  "success": true,
  "user": {
    "id": 1,
    "full_name": "Murugan K",
    "email": "user@example.com",
    "email_verified_at": "2026-11-28 23:45:10",
    "mobile_number": "9876543210",
    "district_id": 21,
    "district_name_en": "Ramanathapuram",
    "district_name_ta": "இராமநாதபுரம்",
    "preferred_language": "ta",
    "account_status": "active",
    "created_at": "2026-11-28 23:45:10"
  }
}
```

---

## 8. Logout & Revoke Session (`POST /api/auth/logout`)

Requires header: `Authorization: Bearer <token>`

### Success Response (`200 OK`)

```json
{
  "success": true,
  "message": "Logged out successfully. Your session has been revoked."
}
```


---

# Phase 3: Protected Admin REST API Endpoints

All `/api/admin/*` endpoints (except `POST /api/admin/login`) require either:
- `Authorization: Bearer <admin_token>` header (issued by `POST /api/admin/login` and stored as a SHA-256 hash in `admin_sessions`), **OR**
- An active authenticated PHP Admin session cookie (`UNGALIN_NANBAN_ADMIN_SID`) together with `X-CSRF-Token: <csrf_token>` on `POST`, `PUT`, `PATCH`, and `DELETE` requests.

Module and action permissions are enforced on every request by `AdminAuthMiddleware`.

| Method | Endpoint | Permission Module / Role | Description |
| :--- | :--- | :--- | :--- |
| `POST` | `/api/admin/login` | Public (Rate-limited) | Authenticates admin via email + password (`password_verify()`), logs `login` in `audit_logs`, returns admin profile + permissions + one-time bearer token. |
| `POST` | `/api/admin/logout` | Authenticated Admin | Revokes active session token and records `logout` in `audit_logs`. |
| `GET` | `/api/admin/me` | Authenticated Admin | Returns logged-in admin profile and module permissions matrix. |
| `GET` | `/api/admin/dashboard` | `dashboard:view` | Returns all 12 real MySQL dashboard statistics and 10 most recent audit logs. |
| `GET` | `/api/admin/hazards` | `highway_hazards:view` | Paginated list of highway hazards (`search`, `district_id`, `hazard_type`, `severity`, `status`). |
| `POST` | `/api/admin/hazards` | `highway_hazards:create` | Creates a highway hazard (validates latitude `[-90, 90]`, longitude `[-180, 180]`, district, severity, 1 km alert distance). |
| `GET` | `/api/admin/hazards/{id}` | `highway_hazards:view` | Retrieves a single highway hazard by ID. |
| `PUT` | `/api/admin/hazards/{id}` | `highway_hazards:edit` | Updates hazard fields or status (`active`, `inactive`, `resolved`). |
| `DELETE` | `/api/admin/hazards/{id}` | `highway_hazards:delete` | Deletes a highway hazard record and logs `delete_record`. |
| `GET` | `/api/admin/market-prices` | `market_prices:view` | Paginated list of market prices (`product_name`, `district_id`, `market_name`, `price_date`), sorted by latest date. |
| `POST` | `/api/admin/market-prices` | `market_prices:create` | Adds a market price record (`goat`, `cow`, `chicken`, `paddy`, `red_chilli`; units `per_kg`, `per_quintal`, `per_animal`). |
| `PUT` | `/api/admin/market-prices/{id}` | `market_prices:edit` | Updates an existing market price record. |
| `DELETE` | `/api/admin/market-prices/{id}` | `market_prices:delete` | Archives a market price record (`is_archived = 1`). |
| `GET` | `/api/admin/hospitals` | `veterinary_hospitals:view` | Paginated list of veterinary hospitals (`search`, `district_id`, `status`). |
| `POST` | `/api/admin/hospitals` | `veterinary_hospitals:create` | Adds a veterinary hospital with validated phone number and coordinates. |
| `PUT` | `/api/admin/hospitals/{id}` | `veterinary_hospitals:edit` | Updates veterinary hospital details or active/inactive status. |
| `DELETE` | `/api/admin/hospitals/{id}` | `veterinary_hospitals:delete` | Deletes a veterinary hospital record. |
| `GET` | `/api/admin/mechanics` | `mechanics:view` | Paginated list of mechanics and roadside services (`search`, `district_id`, `service_type`, `status`). |
| `POST` | `/api/admin/mechanics` | `mechanics:create` | Creates a mechanic/puncture shop/towing/fuel station record. |
| `PUT` | `/api/admin/mechanics/{id}` | `mechanics:edit` | Updates mechanic/shop details or status. |
| `DELETE` | `/api/admin/mechanics/{id}` | `mechanics:delete` | Deletes a mechanic/shop record. |
| `GET` | `/api/admin/schemes` | `government_schemes:view` | Paginated list of government schemes (`search`, `department`, `district_id`, `status`). |
| `POST` | `/api/admin/schemes` | `government_schemes:create` | Creates a scheme (requires official `source_url` and `last_verified_date`). |
| `PUT` | `/api/admin/schemes/{id}` | `government_schemes:edit` | Updates or publishes/unpublishes a government scheme. |
| `DELETE` | `/api/admin/schemes/{id}` | `government_schemes:delete` | Deletes a government scheme record. |
| `GET` | `/api/admin/vaccination-camps` | `vaccination_camps:view` | Paginated list of vaccination camps (`district_id`, `camp_date`, `animal_type`, `status`), automatically flagging past dates as `expired`. |
| `POST` | `/api/admin/vaccination-camps` | `vaccination_camps:create` | Creates a vaccination camp schedule. |
| `PUT` | `/api/admin/vaccination-camps/{id}` | `vaccination_camps:edit` | Updates, publishes, or cancels a vaccination camp. |
| `DELETE` | `/api/admin/vaccination-camps/{id}` | `vaccination_camps:delete` | Deletes a vaccination camp record. |
| `GET` | `/api/admin/marketplace/listings` | `marketplace:view` | Paginated list of livestock marketplace listings (`search`, `district_id`, `approval_status`, `animal_type`). |
| `POST` | `/api/admin/marketplace/listings` | `marketplace:create` | Creates a marketplace listing in `pending` state awaiting moderation. |
| `POST` | `/api/admin/marketplace/listings/{id}/approve` | `marketplace:edit` | Approves a pending listing and records `approve_listing` in `audit_logs`. |
| `POST` | `/api/admin/marketplace/listings/{id}/reject` | `marketplace:edit` | Rejects a listing (or requests correction / marks inactive) with mandatory `reason`. |
| `GET` | `/api/admin/reports` | `user_reports:view` | Paginated list of user reports (`report_type`, `status`, `district_id`). |
| `POST` | `/api/admin/reports` | `user_reports:create` | Logs a new user report. |
| `PUT` | `/api/admin/reports/{id}` | `user_reports:edit` | Updates report `status`, `admin_response`, and `internal_notes`. |
| `GET` | `/api/admin/staff` | `super_admin` only | Lists all Super Admin and Data Entry Staff accounts and their module permissions. |
| `POST` | `/api/admin/staff` | `super_admin` only | Creates a staff account with role and module permissions matrix. |
| `PUT` | `/api/admin/staff/{id}` | `super_admin` only | Updates staff details, active status, role, permissions, or resets password. |
| `GET` | `/api/admin/audit-logs` | `audit_logs:view` | Paginated read-only audit trail (`module`, `action`). |
| `GET` | `/api/admin/users` | `super_admin` only | Paginated list of OTP-verified registered app users. |


---

# Phase 4: Active Highway Hazards Synchronization Endpoint

## `GET /api/hazards/active`

Returns only currently **active** highway hazards (`status = 'active'` and within active `start_date` / `end_date` bounds) for the Android application's local offline Room SQLite cache (`HighwayHazardEntity`). Never exposes admin-only fields such as `created_by` or `updated_by`.

### Optional Query Parameters
- `district_id`: Filter by Tamil Nadu district ID (`1`–`38`)
- `updated_since`: Return only active hazards modified at or after the given timestamp (`YYYY-MM-DD HH:MM:SS` or ISO-8601)
- `page`: Page number (default `1`)
- `limit`: Records per page (default `200`, max `500`)

### Example Request

```bash
curl -X GET "http://localhost:8000/api/hazards/active?district_id=21"
```

### Example Response (`200 OK`)

```json
{
  "success": true,
  "message": "Active highway hazards retrieved successfully.",
  "data": {
    "server_timestamp": "2026-11-29 00:55:00",
    "last_updated_at": "2026-11-29 00:50:12",
    "count": 1,
    "items": [
      {
        "hazard_id": 1,
        "title": "இராமநாதபுரம் NH-87 ஆபத்தான வளைவு",
        "hazard_type": "dangerous_curve",
        "description": "இரவு நேரத்தில் மெதுவாகச் செல்லவும்",
        "district_id": 21,
        "district_name_en": "Ramanathapuram",
        "district_name_ta": "இராமநாதபுரம்",
        "latitude": 9.36389,
        "longitude": 78.83945,
        "severity": "high",
        "road_name": "NH-87 Madurai-Rameswaram",
        "road_direction": "Both Directions",
        "alert_distance_meters": 1000,
        "status": "active",
        "updated_at": "2026-11-29 00:50:12"
      }
    ],
    "pagination": {
      "page": 1,
      "limit": 200,
      "total": 1,
      "total_pages": 1
    }
  }
}
```
