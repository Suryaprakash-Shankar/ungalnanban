# Render.com Free Production Deployment Guide

This guide describes how to deploy the **Ungalin Nanban** PHP REST API backend on [Render.com](https://render.com) (100% free, full HTTPS, and natively compatible with Android REST requests).

---

## 🚀 Overview
- **Service Type**: Web Service (Docker)
- **Runtime**: PHP 8.3 + Apache (`mod_rewrite` enabled)
- **SSL**: Automatic free Let's Encrypt TLS certificate
- **Android Compatibility**: Permissive direct REST API JSON responses (zero bot/JavaScript gates)

---

## Step 1: Database Setup (Free Cloud MySQL)

Since Render's free managed database is PostgreSQL, you can use a free MySQL database on **Aiven**, **Railway**, or **Clever Cloud**:

### Recommended: Aiven.io (Free MySQL 8.0)
1. Go to [https://aiven.io/](https://aiven.io/) and create a free account.
2. Click **Create Service** > select **MySQL**.
3. Choose the **Free Plan** (Free forever, 5 GB storage, Singapore or Mumbai region).
4. After creation, copy your connection parameters:
   - **Host**: e.g., `mysql-1234.aivencloud.com`
   - **Port**: e.g., `12345`
   - **User**: `avnadmin`
   - **Password**: `your-aiven-password`
   - **Database**: `defaultdb` (or create `ungalin_nanban`)
5. Open your database via phpMyAdmin / DBeaver / MySQL Workbench and import:
   `backend/database/infinityfree_full_import.sql`

---

## Step 2: Push Your Project to GitHub

1. If you haven't already, initialize git and push your repository to your GitHub account:
   ```powershell
   git add .
   git commit -m "Configure Render Docker deployment and production API"
   git push origin main
   ```

---

## Step 3: Deploy on Render.com

1. Sign in to [https://dashboard.render.com/](https://dashboard.render.com/) with GitHub.
2. Click **New +** at the top right and select **Web Service**.
3. Connect your **`ungalnanban`** GitHub repository.
4. Fill in the service details:
   - **Name**: `ungalin-nanban-api`
   - **Region**: `Singapore` (closest to Tamil Nadu for low latency)
   - **Branch**: `main`
   - **Root Directory**: Leave blank (or `backend` if deploying only backend)
   - **Runtime**: `Docker`
   - **Dockerfile Path**: `./backend/Dockerfile`
   - **Docker Build Context Directory**: `./backend`
   - **Instance Type**: `Free`
5. Scroll down to **Environment Variables** and add:
   | Key | Value |
   |---|---|
   | `APP_ENV` | `production` |
   | `APP_DEBUG` | `false` |
   | `APP_TIMEZONE` | `Asia/Kolkata` |
   | `DB_HOST` | *(Your MySQL Host from Step 1)* |
   | `DB_PORT` | *(Your MySQL Port)* |
   | `DB_DATABASE` | *(Your Database Name)* |
   | `DB_USERNAME` | *(Your MySQL User)* |
   | `DB_PASSWORD` | *(Your MySQL Password)* |
   | `GEMINI_API_KEY` | *(Your Gemini API Key)* |
   | `SMTP_HOST` | `smtp.gmail.com` |
   | `SMTP_PORT` | `587` |
   | `SMTP_USERNAME` | *(Your Gmail address)* |
   | `SMTP_PASSWORD` | *(Your 16-character Google App Password)* |
6. Click **Create Web Service**.

Render will automatically build the container and provide your live URL (e.g. `https://ungalin-nanban-api.onrender.com`).

---

## Step 4: Link Android App to Your Render URL

Once Render displays **"Your service is live"**:
1. Test your live endpoint in your browser:
   `https://ungalin-nanban-api.onrender.com/api/health`
   *(Should return `{"success":true,"message":"Ungalin Nanban API is running"}`)*
2. In `android-app/.../AppConfig.kt`, update `DEFAULT_API_BASE_URL`:
   ```kotlin
   const val DEFAULT_API_BASE_URL = "https://ungalin-nanban-api.onrender.com/api"
   ```
3. Run or rebuild your Android app. All modules will connect immediately with no blocking!
