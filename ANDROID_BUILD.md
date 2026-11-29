# Android Build & Release Guide

This document describes how to configure, build, test, and package the **Ungalin Nanban** Android application for development and production Google Play Store release.

---

## 📱 Project Specifications

- **Application ID**: `com.ungalinnanban.app`
- **Min SDK**: 26 (Android 8.0 Oreo)
- **Target SDK**: 34 (Android 14)
- **Compile SDK**: 34
- **Language**: Kotlin 1.9+ & Java 17
- **Architecture**: Hybrid Native (Kotlin Foreground Service, AlarmManager, Room SQLite, Keystore) + Responsive WebView (`assets/www/`).

---

## 1. Opening the Project in Android Studio

1. Launch **Android Studio** (Koala / Ladybug or newer).
2. Select **Open** and choose the `android-app` folder inside the project directory:
   `C:\Users\suryamithra\OneDrive\Desktop\ungalnanban\android-app`
3. Wait for the initial Gradle Sync to complete.
   *Note: In Android Studio Settings > Build, Execution, Deployment > Build Tools > Gradle, verify that the **Gradle JDK** is set to **Embedded JDK 17**.*

---

## 2. API Base URL Configuration

The application communicates with the PHP REST backend via `AppConfig.kt`:
- **For Android Emulator testing**:
  `DEFAULT_API_BASE_URL = "http://10.0.2.2:8000/api"`
  *(10.0.2.2 routes directly to your host development machine's localhost).*
- **For Physical Device USB debugging**:
  Use your computer's local Wi-Fi IP address (e.g. `http://192.168.1.15:8000/api`).
- **For Production release**:
  Update to your live HTTPS production API domain:
  `DEFAULT_API_BASE_URL = "https://api.ungalinnanban.in/api"`

---

## 3. Building the Debug APK

To run on an emulator or connected device directly from Android Studio:
1. Select the `app` run configuration in the top toolbar.
2. Select your connected device or emulator (e.g. Medium Phone API 34).
3. Click **Run (Shift + F10)**.

To assemble the debug APK via terminal:
```powershell
cd android-app
.\gradlew assembleDebug
```
The resulting debug APK will be generated at:
`android-app/app/build/outputs/apk/debug/app-debug.apk`

---

## 4. Building the Production Release (AAB)

Google Play Store requires an **Android App Bundle (.aab)** signed with a production release keystore.

### Step 1: Generate a Release Keystore
If you do not have an existing release key, generate one with Java `keytool`:
```powershell
keytool -genkey -v -keystore ungalin-nanban-release.jks -alias ungalinnanban -keyalg RSA -keysize 2048 -validity 10000
```
> [!IMPORTANT]
> Store the generated `ungalin-nanban-release.jks` and passwords in a secure password manager. Never commit the keystore file to version control.

### Step 2: Configure Signing in `build.gradle.kts`
Create a `keystore.properties` file in `android-app/` (git-ignored):
```properties
storeFile=../ungalin-nanban-release.jks
storePassword=YOUR_KEYSTORE_PASSWORD
keyAlias=ungalinnanban
keyPassword=YOUR_KEY_PASSWORD
```

### Step 3: Generate Signed Bundle
In Android Studio:
1. Go to **Build** > **Generate Signed Bundle / APK...**
2. Select **Android App Bundle** and click **Next**.
3. Point to your release keystore and alias.
4. Select destination directory and build variant `release`.
5. Click **Finish**.

The signed AAB will be output to:
`android-app/app/release/app-release.aab`
