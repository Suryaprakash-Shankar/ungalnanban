# Ungalin Nanban (உங்களின் நண்பன்) — 10-Phase Development Roadmap

## Phase 1: Foundation & Core Architecture (Completed)
- Android Studio Kotlin + WebView project (`minSdk 26`) with `UngalinNanbanBridge`.
- Bilingual Tamil (`ta` default) and English (`en`) UI across all primary screens.
- Night-Driving Dark Theme and Outdoor Light Theme support.
- PHP 8+ REST API foundation with `GET /api/health` and `GET /api/districts`.
- MySQL `utf8mb4` schema (`users`, `districts`, `user_settings`, `admin_users`, `audit_logs`) seeded with all 38 districts of Tamil Nadu.
- Responsive PHP Admin Login & 12-module Dashboard foundation.

## Phase 2: Email-Based Numeric OTP Authentication
- User registration and login flows via email numeric OTP.
- Secure OTP generation, hashing, expiration window, rate limiting, and verification endpoints (`POST /api/auth/request-otp`, `POST /api/auth/verify-otp`).
- Session token management and Profile screen binding.

## Phase 3: Admin Authentication & CRUD Operations
- Full database-backed Admin user management and role permissions (`super_admin`, `district_officer`, `content_editor`, `moderator`).
- Admin CRUD modules for:
  - Highway hazard management
  - Market price management (Goat, Cow, Chicken, Paddy, Red Chilli)
  - Veterinary and emergency hospital management
  - Highway mechanic directory management
  - Government schemes, vaccination camps, and user reports moderation

## Phase 4: Native GPS Integration & Offline Hazard Database
- Native Kotlin Foreground Service for Driving Mode GPS tracking.
- Local SQLite / Room offline hazard database synced from the PHP backend.
- Proximity calculation and real-time highway safety alerts.

## Phase 5: Drowsiness Alert System, Voice Warnings & Emergency Calling
- Continuous driving duration tracking and fatigue/drowsiness rest alerts.
- Tamil Text-to-Speech (TTS) voice warnings for upcoming road hazards.
- One-tap emergency SOS dispatch (`108` Ambulance, `1033` Highway Helpline, emergency contact notification).

## Phase 6: Agriculture, Livestock, Weather Alerts & Marketplace
- Live district weather forecasts and rain/lightning alerts via backend weather service proxy.
- Live market prices table fed by Admin CRUD endpoints (`GET /api/market-prices`).
- Farmer-to-farmer Goat & Cow marketplace listings and nearby veterinary hospital search.

## Phase 7: Gemini AI Tamil Assistant & Voice I/O
- Server-side PHP endpoint (`POST /api/ai/chat`) connecting to Google Gemini (`GEMINI_API_KEY` stored only in `backend/.env`).
- Tamil voice input (Speech-to-Text) and spoken Tamil responses.
- Context-aware greetings and farming/livestock/highway advisory prompts.

## Phase 8: 3D Ramanathapuram District Map
- Interactive 3D terrain and administrative boundary visualization for Ramanathapuram district.
- Overlay of national/state highways, veterinary centers, hospitals, and market hubs.

## Phase 9: Push Notifications, Scheduled Reminders & Sponsored Advisories
- Firebase Cloud Messaging (FCM) push notifications for severe weather and vaccination camps.
- Scheduled livestock vaccination reminders.
- Non-intrusive rural service announcements (disabled during active Driving Mode).

## Phase 10: Testing, Security Audit, Performance Optimization & Deployment
- End-to-end automated API and Android instrumentation test suites.
- Comprehensive OWASP security review and query indexing audit.
- Production deployment configuration (HTTPS/TLS, PHP-FPM, MySQL tuning, signed Play Store AAB).
