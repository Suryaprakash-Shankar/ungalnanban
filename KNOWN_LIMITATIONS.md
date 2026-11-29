# Known Limitations & Third-Party Service Dependencies

This document provides transparent technical notes regarding hardware capabilities, external service quotas, and feature limitations in the **Ungalin Nanban** platform.

---

## 🛰️ 1. GPS & Location Telemetry

- **GPS Hardware Quality**: The accuracy of highway hazard voice alerts is subject to device GPS antenna quality. In urban canyons, deep underpasses, or adverse weather conditions, GPS accuracy may decrease. The app requires an accuracy of ≤ 35 meters before triggering hazard alerts.
- **Background Execution / Battery Savers**: While the app declares `FOREGROUND_SERVICE_LOCATION` and runs as an active foreground service during Driving Mode, aggressive OEM battery management (e.g. Xiaomi MIUI, Huawei, Samsung Deep Sleep) may terminate background services if the user does not disable battery optimization for the app. Instructions are provided in the app settings.

---

## 🤖 2. Gemini AI Assistant

- **Rate Limits & Free Tier Quotas**: The Gemini API free tier allows up to 15 Requests Per Minute (RPM). The backend enforces user-level throttling (max 10 questions per hour per user) to prevent single-user quota exhaustion.
- **Medical & Legal Advice Disclaimer**: The AI assistant provides general agricultural and livestock guidance based on standard farming practices. It does not prescribe exact medical dosages or provide guaranteed outcomes. The app explicitly instructs users to consult local veterinary polyclinics or agriculture extension officers for serious cases.

---

## 🗺️ 3. 3D Map & Terrain

- **3D Buildings & Photorealism**: The 3D view utilizes open-source DEM elevation tiles (Mapzen/AWS Terrarium) to render terrain contours and elevations. It does not promise photorealistic 3D building models across rural Tamil Nadu villages.
- **WebGL Fallback**: Devices lacking WebGL 2.0 support or devices operating offline automatically fall back to the bundled 2D vector Canvas map using the verified local Ramanathapuram GeoJSON boundary.

---

## ☁️ 4. Weather & External Feeds

- **Rain & Thunderstorm Warnings**: Weather forecasts are obtained from Open-Meteo. The app displays forecast probabilities and does not invent unverified lightning alerts if the provider does not supply them.
- **Straight-Line Distance vs Road Distance**: Displayed distances to nearby veterinary hospitals or mechanics represent straight-line (Haversine) distances. Actual driving road distances may vary based on terrain, water bodies, and highway bypasses. Users can tap "Open Navigation" for turn-by-turn road routes.
