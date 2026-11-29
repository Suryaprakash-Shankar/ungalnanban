# Ungalin Nanban (உங்களின் நண்பன்) — Admin Website (Phase 3)

Production-oriented responsive PHP & JavaScript administration dashboard connected to the PHP 8+ REST API and MySQL (`utf8mb4`) database.

- **Production Domain**: `https://admin.ungalinanban.in`
- **Local Development URL**: `http://localhost:8080`

## 1. Initial One-Time Super Admin Setup

No admin password is hardcoded in source code. You can create the initial **Super Admin** account using either the **CLI one-time setup script** or the **web one-time setup page**:

### Option A: CLI Setup Command (Recommended)

```cmd
cd /d "c:\Users\suryamithra\OneDrive\Desktop\ungalnanban"
C:\xampp\php\php.exe backend\scripts\setup-super-admin.php --email="admin@ungalinanban.in" --name="Super Admin" --password="YourStrongPassword123"
```

### Option B: Web One-Time Setup Page

1. Start the Admin server:
   ```cmd
   cd /d "c:\Users\suryamithra\OneDrive\Desktop\ungalnanban"
   C:\xampp\php\php.exe -S localhost:8080 -t admin
   ```
2. Open `http://localhost:8080/setup.php` in your browser and submit your Super Admin details.
3. Once the first Super Admin is created, both `setup-super-admin.php` and `setup.php` are **permanently locked and disabled**.

## 2. Roles & Permissions

- **Super Admin (`super_admin`)**: Full access to all modules, Staff Management, permissions matrix, Marketplace approvals, User directory, Audit Logs, and System Settings.
- **Data Entry Staff (`data_entry_staff`)**: Restricted to only the modules and actions (`can_view`, `can_create`, `can_edit`, `can_delete`) explicitly assigned by a Super Admin, enforced by `AdminAuthMiddleware` on the backend.

## 3. Modules Implemented in Phase 3

1. **Dashboard**: 12 live MySQL statistics + recent Audit Logs.
2. **Highway Hazards**: Full CRUD + 38 TN districts + coordinate validation + OpenStreetMap preview + 1 km alert distance preparation.
3. **Market Prices**: Full CRUD for Goat, Cow, Chicken, Paddy, and Red Chilli with units (`per_kg`, `per_quintal`, `per_animal`), price date, and official source.
4. **Veterinary Hospitals**: Full CRUD + phone & coordinate validation + map preview.
5. **Mechanics & Puncture Shops**: Full CRUD for mechanics, puncture shops, towing, fuel stations, and roadside services.
6. **Government Schemes**: Full CRUD enforcing official verification `source_url` and `last_verified_date`.
7. **Vaccination Camps**: Full CRUD with automatic `Expired` status display for past dates.
8. **Marketplace Moderation**: Review pending livestock listings, approve, reject (with mandatory stored reason), request corrections, or mark inactive.
9. **User Reports & Feedback**: Filter and update report statuses (`pending`, `under_review`, `resolved`, `rejected`), public admin responses, and internal staff notes.
10. **Staff Management** (Super Admin only): Create staff, assign roles & module permissions matrix, activate/deactivate accounts, and reset passwords.
11. **Audit Logs**: Read-only immutable log of logins, logouts, CRUD operations, approvals, rejections, and permission changes (scrubbed of passwords, OTPs, and tokens).
