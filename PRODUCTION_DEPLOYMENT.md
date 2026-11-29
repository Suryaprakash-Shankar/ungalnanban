# Production Deployment & Server Hardening Guide

This document outlines the recommended steps and best practices for deploying the **Ungalin Nanban** PHP REST API, MySQL database, and Administration Portal to a production Linux (Ubuntu/Debian) cloud server.

---

## 🖥️ Server Requirements

- **OS**: Ubuntu 22.04 LTS / 24.04 LTS or Debian 12
- **Web Server**: Nginx or Apache 2.4 with `mod_rewrite` enabled
- **PHP**: PHP 8.2 or 8.3-FPM
- **Database**: MySQL 8.0+ or MariaDB 10.11+
- **SSL Certificate**: Let's Encrypt (Certbot) TLS 1.2+

---

## 1. Directory Structure on Production

Point your web server root to the `public/` directory for the REST API:
```
/var/www/ungalin-nanban/
├── admin/                 # Administration web portal
├── backend/
│   ├── app/               # PHP source code (Outside web root)
│   ├── database/          # Migrations
│   ├── public/            # Web server DocumentRoot
│   │   ├── index.php      # Front controller router
│   │   ├── uploads/       # Writeable marketplace image directory
│   │   └── data/          # Verified GeoJSON files
│   └── .env               # Production environment secrets (Outside web root)
```

---

## 2. Nginx Production Configuration

```nginx
server {
    listen 80;
    server_name api.ungalinnanban.in;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl http2;
    server_name api.ungalinnanban.in;

    ssl_certificate /etc/letsencrypt/live/api.ungalinnanban.in/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/api.ungalinnanban.in/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_ciphers HIGH:!aNULL:!MD5;

    root /var/www/ungalin-nanban/backend/public;
    index index.php;

    # Security Headers
    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header X-XSS-Protection "1; mode=block" always;
    add_header Referrer-Policy "strict-origin-when-cross-origin" always;

    # Prevent direct access to .env and hidden files
    location ~ /\. {
        deny all;
    }

    # Uploads directory - strictly prevent PHP script execution
    location /uploads/ {
        location ~ \.php$ {
            deny all;
        }
    }

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/var/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }
}
```

---

## 3. Production `.env` Hardening

```ini
APP_ENV=production
APP_DEBUG=false
APP_URL=https://api.ungalinnanban.in

DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=ungalin_nanban_prod
DB_USER=ungalin_app_user
DB_PASS=A_STRONG_RANDOM_PASSWORD_HERE

# Production External Services
GEMINI_API_KEY=YOUR_PRODUCTION_GEMINI_KEY
SMTP_HOST=smtp.sendgrid.net
SMTP_PORT=587
SMTP_USER=apikey
SMTP_PASS=YOUR_SENDGRID_KEY
SMTP_FROM_EMAIL=no-reply@ungalinnanban.in
SMTP_FROM_NAME="Ungalin Nanban"

WEATHER_API_PROVIDER=open-meteo
RATE_LIMIT_REQUESTS_PER_MINUTE=60
```

> [!CAUTION]
> Always verify that `APP_DEBUG=false` in production. When debug mode is disabled, the API returns safe, sanitized error responses and suppresses stack traces and database credentials.
