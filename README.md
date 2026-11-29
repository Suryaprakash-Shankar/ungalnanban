# Ungalin Nanban (உங்களின் நண்பன்)

A comprehensive, production-ready, bilingual (Tamil & English) Android application and PHP/MySQL administrative management platform serving farmers, livestock owners, highway drivers, and rural citizens across all 38 districts of Tamil Nadu.

---

## 🌟 Modules & Core Capabilities

1. **Email OTP Authentication & Account Management (Phase 1–2)**:
   - Passwordless, cryptographic 6-digit OTP verification via SMTP/PHPMailer.
   - Single-use validation, 5-minute expiry, and IP-based rate limiting.
   - Encrypted token storage in Android Keystore with single-device session invalidation.
   - Self-service account deletion adhering to Google Play developer requirements.
2. **Highway Safety & Driving Mode (Phase 4–5)**:
   - Foreground GPS tracking (`DrivingLocationService`) with Android 14+ background execution support.
   - Proactive 1 km voice announcements (Tamil/English TextToSpeech) for verified road hazards and blackspots.
   - Offline hazard caching with Room SQLite.
   - Night Driving Check-in (11:00 PM – 4:00 AM) with voice responses and escalated audio alarms.
   - Quick-action emergency dialers for 1033 (NHAI) and 108 (Emergency Ambulance).
3. **Agriculture & Livestock Services (Phase 6)**:
   - Real-time weather forecasts, rain alerts, and lightning advisories.
   - Verified Regulated Market (Mandi) prices for Paddy, Red Chilli, Goat, Cow, and Country Chicken.
   - Daily 6:30 AM spoken market price announcements via `AlarmManager`.
   - Government welfare schemes directory with direct official links.
   - Village vaccination camps with native calendar/alarm reminders.
   - Verified veterinary hospitals with calculated Haversine driving distances.
   - Toll-free 1962 Veterinary Ambulance dialer support.
   - Livestock marketplace with admin moderation.
4. **Ungalin Nanban AI & Personalized Greetings (Phase 7)**:
   - Bilingual AI assistant powered securely by the Gemini API (server-side keys).
   - Voice input via Android `SpeechRecognizer` (`ta-IN` / `en-IN`).
   - 7:00 AM personalized spoken birthday greetings.
   - Shareable festival greeting cards for Pongal, Tamil New Year, Deepavali, etc.
5. **Ramanathapuram 3D District Map (Phase 8)**:
   - 3D terrain elevation view powered by MapLibre GL JS and AWS Terrarium elevation tiles.
   - 2D Canvas vector fallback for offline and low-resource devices.
   - Official OpenStreetMap district boundary (Relation #1819773).
   - Citizen reporting for road hazards and map corrections with admin moderation.
6. **Admin Panel & Moderation (Phase 3)**:
   - Role-Based Access Control (Super Admin and Data Entry Staff).
   - Full CRUD management of all modules, audit logging, and moderation.

---

## 📁 Project Structure

```
├── admin/                 # Administration web portal (PHP/JS)
├── android-app/           # Android Kotlin + WebView client
│   ├── app/src/main/assets/www/   # Bilingual frontend UI (HTML/CSS/JS)
│   └── app/src/main/java/         # Native Kotlin services, receivers, & bridges
├── backend/               # PHP 8.3 REST API backend
│   ├── app/controllers/   # REST Controllers (Auth, Map, AI, Weather, etc.)
│   ├── app/models/        # Database models & business logic
│   └── database/migrations/# Versioned MySQL migrations (001–008)
└── docs/                  # Architecture & API documentation
```

---

## 📖 Production Documentation Index

- [`INSTALLATION.md`](INSTALLATION.md) — Local development and server setup guide.
- [`ANDROID_BUILD.md`](ANDROID_BUILD.md) — Android Studio build, keystore configuration, and release guide.
- [`API_DOCUMENTATION.md`](API_DOCUMENTATION.md) — Complete REST API reference.
- [`DATABASE_MIGRATIONS.md`](DATABASE_MIGRATIONS.md) — Schema migrations and backup instructions.
- [`PRODUCTION_DEPLOYMENT.md`](PRODUCTION_DEPLOYMENT.md) — Production server configuration, SSL, and hardening.
- [`SECURITY_CHECKLIST.md`](SECURITY_CHECKLIST.md) — Security audit findings and best practices.
- [`BACKUP_AND_RESTORE.md`](BACKUP_AND_RESTORE.md) — Database backup and disaster recovery procedures.
- [`KNOWN_LIMITATIONS.md`](KNOWN_LIMITATIONS.md) — Known hardware constraints and third-party API tiers.
"# ungalnanban" 
