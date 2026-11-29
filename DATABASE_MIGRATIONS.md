# Database Migrations & Schema Management

This document details the MySQL database migrations, table schemas, and safe migration procedures for the **Ungalin Nanban** platform.

---

## 🗄️ Database Details

- **Database Name**: `ungalin_nanban`
- **Default Character Set**: `utf8mb4`
- **Default Collation**: `utf8mb4_unicode_ci`
- **Engine**: InnoDB (Transactions and Foreign Key Support)

---

## 📋 Migration Inventory

All migrations are located in `backend/database/migrations/`:

| Migration File | Phase | Description |
|---|---|---|
| `002_phase2_email_otp_auth.sql` | Phase 2 | User accounts, 38 Tamil Nadu districts seed, email OTP records, and cryptographically hashed user sessions. |
| `003_phase3_admin_and_modules.sql` | Phase 3 | Admin accounts, granular staff permissions matrix, audit logs, highway hazards, emergency contacts, mechanics, and user reports. |
| `006_phase6_agriculture_livestock.sql` | Phase 6 | Regulated market prices, government schemes, vaccination camps, veterinary hospitals, livestock marketplace listings, personal animal records, and reminder schedules. |
| `007_phase7_ai_assistant_and_greetings.sql` | Phase 7 | AI conversation logs, rate limits, user birthday consent settings, and customizable festival greeting card templates. |
| `008_phase8_ramanathapuram_3d_map.sql` | Phase 8 | Ramanathapuram 3D map landmarks (hospitals, fuel, bridges, towns), configurable map layers, and citizen hazard reporting extensions. |

---

## 🔄 Applying Migrations

### Local & Staging Environment
Run the SQL scripts sequentially using the MySQL client:
```powershell
cd backend\database\migrations
mysql -u root -p ungalin_nanban < 002_phase2_email_otp_auth.sql
mysql -u root -p ungalin_nanban < 003_phase3_admin_and_modules.sql
mysql -u root -p ungalin_nanban < 006_phase6_agriculture_livestock.sql
mysql -u root -p ungalin_nanban < 007_phase7_ai_assistant_and_greetings.sql
mysql -u root -p ungalin_nanban < 008_phase8_ramanathapuram_3d_map.sql
```

### Production Rules
1. **Never use `DROP TABLE`** on live production data. All migrations in this repository use `CREATE TABLE IF NOT EXISTS` or safe `ALTER TABLE` clauses.
2. Always execute a database backup immediately before applying new migrations (see [`BACKUP_AND_RESTORE.md`](BACKUP_AND_RESTORE.md)).
3. Verify table indexes on foreign keys (`user_id`, `district_id`) after migration execution to ensure optimal query performance.
