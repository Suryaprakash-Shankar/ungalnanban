# Database Backup & Disaster Recovery Procedures

This guide provides automated and manual procedures to create, test, and restore MySQL backups for the **Ungalin Nanban** application.

---

## 💾 1. Creating a Full Database Backup

### Using `mysqldump` (Linux / Production)
Run the following command to generate a timestamped, gzip-compressed SQL dump:
```bash
BACKUP_DIR="/var/backups/ungalin_nanban"
TIMESTAMP=$(date +"%Y%m%d_%H%M%S")
mkdir -p "$BACKUP_DIR"

mysqldump -u ungalin_app_user -p \
  --single-transaction \
  --quick \
  --lock-tables=false \
  --routines \
  --triggers \
  ungalin_nanban_prod | gzip > "$BACKUP_DIR/ungalin_nanban_$TIMESTAMP.sql.gz"

echo "Backup completed: $BACKUP_DIR/ungalin_nanban_$TIMESTAMP.sql.gz"
```

### Using PowerShell (Windows / Local XAMPP)
```powershell
$timestamp = Get-Date -Format "yyyyMMdd_HHmmss"
$backupFile = "C:\xampp\htdocs\backups\ungalin_nanban_$timestamp.sql"
mysqldump.exe -u root ungalin_nanban > $backupFile
Write-Host "Database backup saved to: $backupFile"
```

---

## ⏰ 2. Automated Daily Backups via Cron

Add the following entry to your Linux server's crontab (`crontab -e`) to take daily backups at 02:00 AM local time and retain backups for 30 days:
```cron
0 2 * * * /usr/bin/mysqldump -u ungalin_app_user -p'PASSWORD' --single-transaction ungalin_nanban_prod | gzip > /var/backups/ungalin_nanban/db_$(date +\%Y\%m\%d).sql.gz && find /var/backups/ungalin_nanban/ -name "db_*.sql.gz" -mtime +30 -delete
```

---

## 🔄 3. Database Restoration Procedure

In the event of hardware failure, data corruption, or staging refresh:

1. Stop the application backend temporarily to prevent write operations during restore:
   ```bash
   sudo systemctl stop php8.3-fpm
   ```
2. Decompress and restore the target SQL dump:
   ```bash
   gunzip < /var/backups/ungalin_nanban/target_backup.sql.gz | mysql -u ungalin_app_user -p ungalin_nanban_prod
   ```
3. Restart PHP-FPM:
   ```bash
   sudo systemctl start php8.3-fpm
   ```
4. Run verification queries to ensure table integrity:
   ```sql
   SELECT COUNT(*) FROM users;
   SELECT COUNT(*) FROM highway_hazards;
   SELECT COUNT(*) FROM map_landmarks;
   ```
