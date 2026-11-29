# Ungalin Nanban (உங்களின் நண்பன்) — Android Application (Phase 5)

Production-oriented Android application built with **Kotlin**, **Android WebView**, **Room SQLite (`HighwayHazardEntity`, `HazardAlertHistoryEntity`, `NightCheckInHistoryEntity`)**, **Native Foreground Location Service (`DrivingLocationService.kt`)**, **Geospatial Proximity Engine (`HazardProximityEngine.kt`)**, **Tamil/English TextToSpeech (`VoiceWarningManager.kt`)**, **Night Driving Check-in Manager (`NightDrivingCheckInManager.kt`)**, and **Escalation Safety Alarm Player (`SafetyAlarmPlayer.kt`)**.

---

## 1. Phase 5 Night Driving Check-in & Escalation Architecture

- **Night Window (`11:00 PM to 4:00 AM` Local Device Time)**:
  - Managed natively in Kotlin by [NightDrivingCheckInManager.kt](file:///c:/Users/suryamithra/OneDrive/Desktop/ungalnanban/android-app/app/src/main/java/com/ungalinnanban/app/safety/NightDrivingCheckInManager.kt) using `ZonedDateTime.now(ZoneId.systemDefault())`.
  - Runs **only** when Driving Mode is active, `DrivingLocationService` is running, Night Driving Check-in is enabled, and the local device time is between `11:00 PM` (`23:00`) and `4:00 AM` (`04:00`).
  - Supports user-configurable intervals of **15 minutes** or **20 minutes** (default **20 minutes**).
  - Automatically starts night monitoring when a driving session crosses `11:00 PM` and stops scheduling check-ins when a session reaches or crosses `4:00 AM`.
  - Listens for `ACTION_TIME_CHANGED` and `ACTION_TIMEZONE_CHANGED` broadcasts so device clock or time-zone changes recalculate the schedule immediately.
- **Check-in Voice Prompt & 10-Second Response Window**:
  - Speaks the prompt via native Android `TextToSpeech`:
    - Tamil: `"அண்ணா, விழிப்புடன் இருக்கிறீர்களா? தயவுசெய்து கவனமாக வாகனம் ஓட்டுங்கள்."`
    - English: `"Driver, are you alert? Please stay focused and drive safely."`
  - After the voice prompt completes, runs a **10-second countdown (`10 -> 0`)** and starts a short hands-free `SpeechRecognizer` session (when `RECORD_AUDIO` permission is granted) so the driver can respond by voice without looking at or touching the screen.
  - Provides a large on-screen fallback button (`"✓ விழிப்புடன் இருக்கிறேன் / I'm Awake"`) and a high-priority notification action for use only when the vehicle is safely stopped.
- **Escalation Alarm (`SafetyAlarmPlayer.kt`)**:
  - If no response is received within 10 seconds, speaks the escalation safety message (`"அண்ணா, நீங்கள் பதிலளிக்கவில்லை. தயவுசெய்து பாதுகாப்பான இடத்தில் வாகனத்தை நிறுத்தி ஓய்வெடுக்கவும்."` / `"You did not respond. Please stop at a safe location and rest."`) and then plays a continuous native alarm (`AudioAttributes.USAGE_ALARM`) without overlapping TTS and alarm audio.
  - Stops immediately when the user taps **"Acknowledge & Stop Alarm"** (`"அலாரத்தை நிறுத்து"`) in the app or notification shade, or stops Driving Mode.
- **Local Check-in History (`NightCheckInHistoryEntity.kt`)**:
  - Records `checkInId`, `timestampMillis`, `responseStatus` (`responded`, `missed`, `alarm_acknowledged`, `cancelled`), `responseDurationMs`, `alarmTriggered`, `alarmAcknowledged`, and `languageUsed` in local Room SQLite (`ungalin_nanban_offline.db`).
  - Never records or retains microphone audio and never stores or uploads driver GPS coordinates.

---

## 2. Android Permissions Used

- `ACCESS_FINE_LOCATION` & `ACCESS_COARSE_LOCATION`: Requested when starting Driving Mode.
- `ACCESS_BACKGROUND_LOCATION`: Declared for background location compliance where required.
- `FOREGROUND_SERVICE` & `FOREGROUND_SERVICE_LOCATION`: Required for visible foreground service operation with the screen off.
- `POST_NOTIFICATIONS`: Requested on Android 13 (API 33+) for Driving Mode and Night Check-in notifications.
- `RECORD_AUDIO`: Optional permission requested **only** when the user enables hands-free voice responses (`"Enable Mic for Voice Response"`). If denied, the system falls back gracefully to the notification and large on-screen response button.

---

## 3. Real-Device Testing Instructions

1. **Test Voice Prompt & Alarm Sound**:
   - Open **Highway Safety (`நெடுஞ்சாலை பாதுகாப்பு`)**.
   - Scroll to **Night Driving Check-in (`11 PM – 4 AM`)**.
   - Tap **"Test Voice Prompt"** (`இரவு நேர குரல் வினாவைச் சோதி`) to verify the Tamil/English check-in prompt.
   - Tap **"Test Alarm Sound"** (`பாதுகாப்பு அலாரத்தைச் சோதி`) to verify the 3.5-second native alarm preview.
2. **Test the 10-Second Countdown & Escalation Without Waiting 15–20 Minutes**:
   - Start **Driving Mode** (`ஓட்டுநர் பயன்முறையைத் தொடங்கு`).
   - Tap **"Test 10s Check-in Now"** (`10-விநாடி விழிப்புணர்வு சோதனையைத் தொடங்கு`).
   - **Scenario A (Driver Responds)**: During the 10-second countdown, speak `"I'm awake"` / `"விழிப்புடன் இருக்கிறேன்"` (if Mic permission is enabled) or tap the large green `"✓ விழிப்புடன் இருக்கிறேன் / I'm Awake"` button. Confirm the countdown stops and `"RESPONDED"` appears in **Local Check-in History**.
   - **Scenario B (Missed Response -> Escalation Alarm)**: Trigger the test again and wait 10 seconds without responding. Confirm the escalation voice message plays, followed by the native safety alarm, and tap the red `"அலாரத்தை நிறுத்து / Acknowledge & Stop Alarm"` button to stop the alarm and record `"ALARM_ACKNOWLEDGED"` in local history.

---

## 4. Safety & Technical Limitations

- **Not a Medical Drowsiness Detector**: A smartphone cannot medically or reliably determine whether a driver is asleep or fatigued using a periodic check-in. Responding to a check-in does not guarantee a driver is safe to continue driving. If a driver feels tired, they must stop at a safe location and rest.
- **Audio, DND & Volume Restrictions**: Alarm audibility depends on the device's alarm stream volume, audio routing (Bluetooth/headset/speaker), Do Not Disturb (DND), and silent mode settings. The app does not force volume to maximum or bypass system DND settings.
- **Android Background Execution**: Background scheduling uses `AlarmManager.setAndAllowWhileIdle` integrated with the active `DrivingLocationService` foreground service (no `SCHEDULE_EXACT_ALARM` permission required). Aggressive OEM battery savers can still affect background timers.

---

## 5. Phase 6 Agriculture, Livestock, Weather, Market Prices & Rural Services

- **Agriculture & Livestock Dashboard (`screen-agriculture`)**:
  - 8 bilingual Tamil/English feature cards: Weather & Rain Alerts, Market Prices, Government Schemes, Vaccination Camps, Veterinary Hospitals, Veterinary Ambulance (1962), Livestock Marketplace, and My Livestock Reminders.
- **Weather Provider Integration (`WeatherService.php` & `GET /api/weather`)**:
  - **Default Provider**: **Open-Meteo Meteorological Forecast API** (`https://api.open-meteo.com/v1/forecast`), with optional **OpenWeatherMap** support (`WEATHER_PROVIDER=openweathermap` + `WEATHER_API_KEY` in `backend/.env`).
  - **API Key Security**: Kept strictly on the PHP backend via `.env`; never exposed in Android, WebView, or JavaScript.
  - **Limits & Update Frequency**: Open-Meteo provides up to 10,000 non-commercial requests/day without requiring a paid key; model observations update every 15–60 minutes. Rain and thunderstorm/lightning advisories are derived strictly from WMO weather codes (`95/96/99` for thunderstorm with lightning; `51–82` for rain) and hourly precipitation probability.
- **Daily 6:30 AM Spoken Market Prices (`RuralNotificationScheduler.kt` & `RuralNotificationReceiver.kt`)**:
  - Uses native Android `AlarmManager` (`RTC_WAKEUP`) to schedule daily announcements at **6:30 AM local device time**.
  - Fetches verified records from `GET /api/market-prices`, announces market name and price date via native `TextToSpeech` in Tamil or English, clearly identifies the date if reading older prices, and notifies the user if prices have not yet been updated.
- **Livestock Marketplace (`MarketplaceController.php`)**:
  - Public feed (`GET /api/marketplace/listings`) displays `approved` listings only.
  - User submissions (`POST /api/marketplace/listings`) validate images server-side via `finfo` binary MIME inspection and `getimagesizefromstring()` (max 4 photos, JPEG/PNG/WEBP $\le$ 2 MB, non-executable storage) and save as `pending` awaiting admin moderation.
- **My Livestock & Vaccination Reminders (`LivestockController.php`)**:
  - Users register their own animals (`user_livestock`) and schedule veterinarian-guided reminders (`livestock_reminders`) backed by native Android `AlarmManager` notifications.

---

## 6. Phase 7 Gemini AI Assistant, Voice Features & Personalized Greetings

- **Ungalin Nanban AI – உங்களின் நண்பன் AI (`GeminiService.php` & `AssistantController.php`)**:
  - Server-side Google Gemini integration (`POST /api/assistant/chat`, `GET /api/assistant/history`, `DELETE /api/assistant/history`).
  - `GEMINI_API_KEY` is stored exclusively in `backend/.env` and never exposed to Android, WebView, HTML, or JavaScript.
  - Supports Tamil and English conversations, 6 domain suggested question categories (Agriculture, Livestock care, Weather, Government schemes, Road safety, General knowledge), per-user rate limiting, and mandatory safety notices (official links for schemes; veterinary/agriculture officer referral for serious animal/crop issues; never prescribes dangerous dosages).
- **Native Voice Input & Voice Output (`UngalinNanbanBridge.kt`)**:
  - **Voice Input**: One-shot `SpeechRecognizer` (`startAiVoiceInputNative`) requests `RECORD_AUDIO` permission only when the microphone button is tapped, transcribes spoken Tamil (`ta-IN`) or English (`en-IN`), and inserts the text into the chat input box for user review before sending.
  - **Voice Output**: Play, Stop, and Speak Again controls (`speakAiOrGreetingTextNative`, `stopSpeakingNative`) with automatic language detection and clear fallback notice if a Tamil TTS voice pack is not installed on the device. Does not auto-play unless enabled by the user.
- **Personalized 7:00 AM Birthday Greetings & ~40-Second Spoken Greetings (`GreetingController.php` & `RuralNotificationScheduler.kt`)**:
  - Uses the user's date of birth **only** when provided with explicit consent (`dob_consent_given = 1`) and enabled (`birthday_greeting_enabled = 1`).
  - Schedules a native 7:00 AM local time notification (`ACTION_BIRTHDAY_GREETING_ALARM`) and reschedules automatically across `BOOT_COMPLETED`, `TIME_SET`, and `TIMEZONE_CHANGED`.
- **Festival Greeting Cards & WhatsApp / Android Share Sheet (`festival_greetings`)**:
  - Admin-configurable festival cards and ~40-second personalized voice templates for **Pongal**, **Tamil New Year**, **Deepavali**, **Ramadan / Eid**, **Christmas**, and custom festivals via the Admin Panel (`index.php?section=festival-greetings`).
  - Users can preview cards, listen to the ~40-second personalized greeting read aloud via Android `TextToSpeech`, and share via Android's native Share Sheet or directly to WhatsApp (`Intent.ACTION_SEND`) without requiring WhatsApp login credentials.
