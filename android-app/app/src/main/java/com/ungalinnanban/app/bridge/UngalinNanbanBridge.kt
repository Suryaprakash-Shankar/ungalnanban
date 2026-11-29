package com.ungalinnanban.app.bridge

import android.Manifest
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.location.LocationManager
import android.net.Uri
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.provider.Settings
import android.speech.RecognitionListener
import android.speech.RecognizerIntent
import android.speech.SpeechRecognizer
import android.webkit.JavascriptInterface
import android.widget.Toast
import androidx.core.content.ContextCompat
import com.ungalinnanban.app.MainActivity
import com.ungalinnanban.app.config.AppConfig
import com.ungalinnanban.app.data.HazardRepository
import com.ungalinnanban.app.data.UngalinNanbanDatabase
import com.ungalinnanban.app.safety.NightDrivingCheckInManager
import com.ungalinnanban.app.safety.RuralNotificationScheduler
import com.ungalinnanban.app.safety.SafetyAlarmPlayer
import com.ungalinnanban.app.safety.VoiceWarningManager
import com.ungalinnanban.app.security.SecureAuthTokenStore
import com.ungalinnanban.app.service.DrivingLocationService
import org.json.JSONArray
import org.json.JSONObject
import java.io.BufferedReader
import java.io.InputStreamReader
import java.io.OutputStreamWriter
import java.lang.ref.WeakReference
import java.net.HttpURLConnection
import java.net.URL
import java.nio.charset.StandardCharsets
import java.time.ZoneId
import java.time.ZonedDateTime
import java.time.format.DateTimeFormatter
import kotlin.math.roundToInt

/**
 * Native Kotlin JavascriptInterface bridge exposed to the WebView UI as `window.UngalinNanbanNative`.
 *
 * Security & Privacy Architecture:
 * - Authentication tokens are encrypted in Android Keystore via [SecureAuthTokenStore] and never exposed to JS.
 * - Location tracking and Night Driving Check-ins run ONLY inside [DrivingLocationService] while Driving Mode is active.
 * - Continuous GPS locations and microphone audio recordings are never stored or uploaded.
 */
class UngalinNanbanBridge(
    private val context: Context,
    activity: MainActivity? = null
) {

    private val activityRef = WeakReference(activity)
    private val prefs = context.getSharedPreferences(AppConfig.PREFS_NAME, Context.MODE_PRIVATE)
    private val secureTokenStore = SecureAuthTokenStore(context)
    private val hazardRepository = HazardRepository(context)
    private val dao = UngalinNanbanDatabase.getInstance(context).highwayHazardDao()
    private val previewVoiceManager = VoiceWarningManager(context)
    private val previewAlarmPlayer = SafetyAlarmPlayer(context)
    private val ruralScheduler = RuralNotificationScheduler(context)
    private val mainHandler = Handler(Looper.getMainLooper())
    private var aiSpeechRecognizer: SpeechRecognizer? = null

    init {
        if (ruralScheduler.isDailySpokenPricesEnabled()) {
            ruralScheduler.scheduleDaily630AmMarketPrices()
        }
    }

    @JavascriptInterface
    fun getAppInfo(): String {
        val json = JSONObject()
        json.put("appName", AppConfig.APP_NAME)
        json.put("version", AppConfig.APP_VERSION)
        json.put("apiBaseUrl", getApiBaseUrl())
        json.put("language", getLanguage())
        json.put("theme", getTheme())
        json.put("hasSession", hasAuthenticatedSession())
        return json.toString()
    }

    @JavascriptInterface
    fun getLanguage(): String {
        return prefs.getString(AppConfig.KEY_LANGUAGE, AppConfig.DEFAULT_LANGUAGE)
            ?: AppConfig.DEFAULT_LANGUAGE
    }

    @JavascriptInterface
    fun setLanguage(langCode: String) {
        val normalized = if (langCode == "en") "en" else "ta"
        prefs.edit().putString(AppConfig.KEY_LANGUAGE, normalized).apply()
    }

    @JavascriptInterface
    fun getWarningLanguage(): String {
        return prefs.getString(
            AppConfig.KEY_WARNING_LANGUAGE,
            getLanguage()
        ) ?: AppConfig.DEFAULT_LANGUAGE
    }

    @JavascriptInterface
    fun setWarningLanguage(langCode: String) {
        val normalized = if (langCode == "en") "en" else "ta"
        prefs.edit().putString(AppConfig.KEY_WARNING_LANGUAGE, normalized).apply()
    }

    @JavascriptInterface
    fun isVoiceWarningsEnabled(): Boolean {
        return prefs.getBoolean(AppConfig.KEY_VOICE_ALERTS, true)
    }

    @JavascriptInterface
    fun setVoiceWarningsEnabled(enabled: Boolean) {
        prefs.edit().putBoolean(AppConfig.KEY_VOICE_ALERTS, enabled).apply()
        if (!enabled) {
            previewVoiceManager.stopSpeech()
        }
    }

    /**
     * Phase 5: Night Driving Check-in settings and live state.
     */
    @JavascriptInterface
    fun isNightCheckInEnabled(): Boolean {
        return prefs.getBoolean(AppConfig.KEY_DROWSINESS_ALERTS, true)
    }

    @JavascriptInterface
    fun setNightCheckInEnabled(enabled: Boolean) {
        prefs.edit().putBoolean(AppConfig.KEY_DROWSINESS_ALERTS, enabled).apply()
        if (DrivingLocationService.isRunning) {
            mainHandler.post {
                try {
                    val intent = Intent(context, DrivingLocationService::class.java).apply {
                        action = DrivingLocationService.ACTION_REFRESH_NIGHT_SETTINGS
                    }
                    context.startService(intent)
                } catch (_: Exception) {
                }
            }
        }
    }

    @JavascriptInterface
    fun getNightCheckInIntervalMinutes(): Int {
        val raw = prefs.getInt(
            AppConfig.KEY_NIGHT_CHECKIN_INTERVAL_MIN,
            AppConfig.DEFAULT_NIGHT_CHECKIN_INTERVAL_MINUTES
        )
        return if (raw == 15) 15 else 20
    }

    @JavascriptInterface
    fun setNightCheckInIntervalMinutes(minutes: Int) {
        val valid = if (minutes == 15) 15 else 20
        prefs.edit().putInt(AppConfig.KEY_NIGHT_CHECKIN_INTERVAL_MIN, valid).apply()
        if (DrivingLocationService.isRunning) {
            mainHandler.post {
                try {
                    val intent = Intent(context, DrivingLocationService::class.java).apply {
                        action = DrivingLocationService.ACTION_REFRESH_NIGHT_SETTINGS
                    }
                    context.startService(intent)
                } catch (_: Exception) {
                }
            }
        }
    }

    /**
     * Phase 5: Test the Night Driving Check-in voice prompt ("அண்ணா, விழிப்புடன் இருக்கிறீர்களா?..." / "Driver, are you alert?...").
     */
    @JavascriptInterface
    fun testNightCheckInVoicePrompt(langCode: String): String {
        val chosen = if (langCode == "en") "en" else "ta"
        val (effectiveLang, promptText) = previewVoiceManager.speakNightCheckInPrompt(chosen)
        return JSONObject().apply {
            put("success", true)
            put("language", effectiveLang)
            put("spokenText", promptText)
        }.toString()
    }

    /**
     * Phase 5: Play a 3.5-second test of the native alarm sound.
     */
    @JavascriptInterface
    fun testNightAlarmSound(): String {
        return previewAlarmPlayer.testAlarmSoundInternal().toString()
    }

    private fun SafetyAlarmPlayer.testAlarmSoundInternal(): JSONObject {
        val res = startAlarm(durationLimitMs = 3500L)
        return JSONObject().apply {
            put("started", res.started)
            put("audioRestrictedOrMuted", res.audioRestrictedOrMuted)
            put("statusDetail", res.statusDetail)
        }
    }

    /**
     * Phase 5: Respond to an active 10-second Night Driving Check-in countdown.
     */
    @JavascriptInterface
    fun respondToNightCheckIn(): String {
        mainHandler.post {
            try {
                val intent = Intent(context, DrivingLocationService::class.java).apply {
                    action = NightDrivingCheckInManager.ACTION_DRIVER_RESPONDED
                }
                context.startService(intent)
            } catch (_: Exception) {
            }
        }
        return JSONObject().apply {
            put("success", true)
            put("message", "Check-in response recorded.")
        }.toString()
    }

    /**
     * Phase 5: Acknowledge and stop the escalated Night Driving safety alarm.
     */
    @JavascriptInterface
    fun acknowledgeNightAlarm(): String {
        previewAlarmPlayer.stopAlarm()
        previewVoiceManager.stopSpeech()
        mainHandler.post {
            try {
                val intent = Intent(context, DrivingLocationService::class.java).apply {
                    action = NightDrivingCheckInManager.ACTION_ACKNOWLEDGE_ALARM
                }
                context.startService(intent)
            } catch (_: Exception) {
            }
        }
        return JSONObject().apply {
            put("success", true)
            put("message", "Alarm stopped and acknowledged.")
        }.toString()
    }

    /**
     * Phase 5 Development/Test Helper: Trigger a Night Check-in countdown immediately while Driving Mode is active
     * so developers and users can verify the 10-second countdown and alarm escalation without waiting 15-20 minutes.
     */
    @JavascriptInterface
    fun triggerTestNightCheckInNow(): String {
        if (!DrivingLocationService.isRunning) {
            return JSONObject().apply {
                put("success", false)
                put("message", "Start Driving Mode first to test the live Night Check-in countdown.")
            }.toString()
        }

        mainHandler.post {
            try {
                val intent = Intent(context, DrivingLocationService::class.java).apply {
                    action = DrivingLocationService.ACTION_MANUAL_TEST_CHECKIN
                }
                context.startService(intent)
            } catch (_: Exception) {
            }
        }

        return JSONObject().apply {
            put("success", true)
            put("message", "Night Driving Check-in test started (10-second response window).")
        }.toString()
    }

    /**
     * Request optional RECORD_AUDIO permission for hands-free voice responses during Night Check-ins.
     */
    @JavascriptInterface
    fun requestMicrophonePermission() {
        mainHandler.post {
            activityRef.get()?.requestMicrophonePermissionForVoiceCheckIn()
        }
    }

    @JavascriptInterface
    fun getTheme(): String {
        return prefs.getString(AppConfig.KEY_THEME, AppConfig.DEFAULT_THEME)
            ?: AppConfig.DEFAULT_THEME
    }

    @JavascriptInterface
    fun setTheme(themeName: String) {
        val normalized = if (themeName == "light") "light" else "dark"
        prefs.edit().putString(AppConfig.KEY_THEME, normalized).apply()
    }

    @JavascriptInterface
    fun getApiBaseUrl(): String {
        return prefs.getString(AppConfig.KEY_API_BASE_URL, AppConfig.DEFAULT_API_BASE_URL)
            ?: AppConfig.DEFAULT_API_BASE_URL
    }

    @JavascriptInterface
    fun hasAuthenticatedSession(): Boolean {
        return secureTokenStore.hasToken()
    }

    @JavascriptInterface
    fun clearAuthenticatedSession() {
        secureTokenStore.clearToken()
    }

    @JavascriptInterface
    fun verifyOtpNative(email: String, otp: String): String {
        val payload = JSONObject().apply {
            put("email", email.trim())
            put("otp", otp.trim())
        }
        val responseStr = executeHttpRequest("/auth/verify-otp", "POST", payload.toString(), null)
        return interceptAndStoreToken(responseStr)
    }

    @JavascriptInterface
    fun completeRegistrationNative(registrationJson: String): String {
        val responseStr = executeHttpRequest("/auth/register", "POST", registrationJson, null)
        return interceptAndStoreToken(responseStr)
    }

    @JavascriptInterface
    fun fetchCurrentUserNative(): String {
        val token = secureTokenStore.getToken()
        if (token.isNullOrBlank()) {
            return JSONObject().apply {
                put("success", false)
                put("httpStatus", 401)
                put("message", "No active authentication session.")
            }.toString()
        }

        val responseStr = executeHttpRequest("/auth/me", "GET", null, token)
        try {
            val parsed = JSONObject(responseStr)
            if (parsed.optInt("httpStatus", 200) == 401) {
                secureTokenStore.clearToken()
            }
        } catch (_: Exception) {
        }
        return responseStr
    }

    /**
     * Phase 6: Authenticated API proxy so the WebView can call user-owned endpoints
     * (`/marketplace/listings`, `/marketplace/my-listings`, `/livestock`, `/livestock/reminders`, `/notifications/preferences`)
     * while the raw Bearer token remains securely inside Android Keystore.
     */
    @JavascriptInterface
    fun apiRequestNative(endpointPath: String, method: String, bodyJson: String?): String {
        val token = secureTokenStore.getToken()
        val safeBody = if (bodyJson.isNullOrBlank()) null else bodyJson
        val responseStr = executeHttpRequest(endpointPath, method.uppercase(), safeBody, token)
        try {
            val parsed = JSONObject(responseStr)
            if (parsed.optInt("httpStatus", 200) == 401) {
                secureTokenStore.clearToken()
            }
        } catch (_: Exception) {
        }
        return responseStr
    }

    /**
     * Phase 6: Get single non-continuous current location fix ONLY if location permission is already granted
     * (used to calculate distance to nearby veterinary hospitals or load local district weather).
     */
    @JavascriptInterface
    fun getLastKnownLocationOnce(): String {
        if (!hasLocationPermission()) {
            return JSONObject().apply {
                put("available", false)
                put("reason", "permission_not_granted")
            }.toString()
        }

        return try {
            val lm = context.getSystemService(Context.LOCATION_SERVICE) as? LocationManager
            val gpsLoc = try {
                lm?.getLastKnownLocation(LocationManager.GPS_PROVIDER)
            } catch (_: SecurityException) {
                null
            }
            val netLoc = try {
                lm?.getLastKnownLocation(LocationManager.NETWORK_PROVIDER)
            } catch (_: SecurityException) {
                null
            }
            val best = gpsLoc ?: netLoc
            if (best != null) {
                JSONObject().apply {
                    put("available", true)
                    put("permissionGranted", true)
                    put("latitude", best.latitude)
                    put("longitude", best.longitude)
                    put("accuracyMeters", best.accuracy.toDouble())
                }.toString()
            } else {
                JSONObject().apply {
                    put("available", false)
                    put("permissionGranted", true)
                    put("gpsEnabled", isGpsEnabled())
                    put("reason", "no_cached_location")
                }.toString()
            }
        } catch (_: Exception) {
            JSONObject().apply {
                put("available", false)
            }.toString()
        }
    }

    /**
     * Phase 8: Request one-shot current user location for the Ramanathapuram 3D District Map.
     * - Requests location permission ONLY when the user activates "My Location / எனது இருப்பிடம்".
     * - Never starts continuous GPS tracking or DrivingLocationService.
     * - Never uploads precise user location to the backend.
     */
    @JavascriptInterface
    fun requestMapLocationNative(): String {
        if (!hasLocationPermission()) {
            mainHandler.post {
                activityRef.get()?.requestMapLocationPermissionOnly()
            }
            return JSONObject().apply {
                put("available", false)
                put("permissionGranted", false)
                put("permissionRequested", true)
                put("reason", "permission_requested")
            }.toString()
        }

        return getLastKnownLocationOnce()
    }

    /**
     * Phase 6: Open a verified http/https external URL (e.g. Official Government Scheme application portal).
     */
    @JavascriptInterface
    fun openExternalUrl(url: String): String {
        val trimmed = url.trim()
        if (!trimmed.startsWith("https://") && !trimmed.startsWith("http://")) {
            return JSONObject().apply {
                put("success", false)
                put("message", "Invalid or unsafe URL protocol.")
            }.toString()
        }

        mainHandler.post {
            try {
                val uri = Uri.parse(trimmed)
                val intent = Intent(Intent.ACTION_VIEW, uri).apply {
                    addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
                }
                context.startActivity(intent)
            } catch (_: Exception) {
                Toast.makeText(context, "Unable to open browser link.", Toast.LENGTH_SHORT).show()
            }
        }

        return JSONObject().apply {
            put("success", true)
        }.toString()
    }

    /**
     * Phase 6: Open directions / map location for a Veterinary Hospital or Vaccination Camp.
     */
    @JavascriptInterface
    fun openMapsLocation(latitude: Double, longitude: Double, label: String) {
        mainHandler.post {
            try {
                val encodedLabel = Uri.encode(label.ifBlank { "Location" })
                val geoUri = if (latitude != 0.0 || longitude != 0.0) {
                    Uri.parse("geo:$latitude,$longitude?q=$latitude,$longitude($encodedLabel)")
                } else {
                    Uri.parse("geo:0,0?q=$encodedLabel")
                }
                val mapIntent = Intent(Intent.ACTION_VIEW, geoUri).apply {
                    addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
                }
                context.startActivity(mapIntent)
            } catch (_: Exception) {
                try {
                    val webMapsUrl = if (latitude != 0.0 || longitude != 0.0) {
                        "https://www.google.com/maps/search/?api=1&query=$latitude,$longitude"
                    } else {
                        "https://www.google.com/maps/search/?api=1&query=${Uri.encode(label)}"
                    }
                    val browserIntent = Intent(Intent.ACTION_VIEW, Uri.parse(webMapsUrl)).apply {
                        addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
                    }
                    context.startActivity(browserIntent)
                } catch (_: Exception) {
                    Toast.makeText(context, "Unable to open maps application.", Toast.LENGTH_SHORT).show()
                }
            }
        }
    }

    /**
     * Phase 6: Enable or disable Daily 6:30 AM Spoken Market Prices.
     */
    @JavascriptInterface
    fun isDailySpokenPricesEnabled(): Boolean {
        return ruralScheduler.isDailySpokenPricesEnabled()
    }

    @JavascriptInterface
    fun setDailySpokenPricesEnabled(enabled: Boolean): String {
        mainHandler.post {
            activityRef.get()?.requestNotificationPermissionIfNeeded()
        }
        val nextSchedule = ruralScheduler.setDailySpokenPricesEnabled(enabled)
        return JSONObject().apply {
            put("enabled", enabled)
            put("nextSchedule", nextSchedule)
        }.toString()
    }

    /**
     * Phase 6: Speak verified market prices immediately using Android TextToSpeech.
     */
    @JavascriptInterface
    fun speakMarketPricesNow(marketPricesJsonStr: String, langCode: String): String {
        val chosen = if (langCode == "en") "en" else "ta"
        return try {
            val itemsArray = if (marketPricesJsonStr.isNotBlank()) {
                JSONArray(marketPricesJsonStr)
            } else {
                null
            }
            val script = RuralNotificationScheduler.buildSpokenMarketPriceScript(itemsArray, chosen)
            val effLang = previewVoiceManager.resolveEffectiveLanguage(chosen)
            previewVoiceManager.stopSpeech()
            previewVoiceManager.enqueueWarning(script, effLang, priorityRank = 5)
            JSONObject().apply {
                put("success", true)
                put("language", effLang)
                put("spokenText", script)
            }.toString()
        } catch (e: Exception) {
            JSONObject().apply {
                put("success", false)
                put("message", e.message ?: "Unable to speak market prices.")
            }.toString()
        }
    }

    @JavascriptInterface
    fun stopSpeakingNative() {
        previewVoiceManager.stopSpeech()
    }

    /**
     * Phase 6: Schedule a native Android alarm notification for a personal livestock vaccination reminder.
     */
    @JavascriptInterface
    fun scheduleLivestockReminderNative(
        reminderId: Int,
        animalName: String,
        reminderName: String,
        dueDate: String,
        reminderTime: String
    ): String {
        mainHandler.post {
            activityRef.get()?.requestNotificationPermissionIfNeeded()
        }
        val scheduled = ruralScheduler.scheduleLivestockReminderAlarm(
            reminderId = reminderId,
            animalName = animalName,
            reminderName = reminderName,
            dueDateStr = dueDate,
            reminderTimeStr = reminderTime
        )
        return JSONObject().apply {
            put("scheduled", scheduled)
        }.toString()
    }

    @JavascriptInterface
    fun cancelLivestockReminderNative(reminderId: Int) {
        ruralScheduler.cancelLivestockReminderAlarm(reminderId)
    }

    /**
     * Phase 6: Schedule a native Android reminder for an upcoming Vaccination Camp.
     */
    @JavascriptInterface
    fun scheduleVaccinationCampReminderNative(
        campId: Int,
        campTitle: String,
        vaccineName: String,
        venue: String,
        campDate: String,
        startTime: String
    ): String {
        mainHandler.post {
            activityRef.get()?.requestNotificationPermissionIfNeeded()
        }
        val scheduled = ruralScheduler.scheduleVaccinationCampReminder(
            campId = campId,
            campTitle = campTitle,
            vaccineName = vaccineName,
            venue = venue,
            campDateStr = campDate,
            startTimeStr = startTime
        )
        return JSONObject().apply {
            put("scheduled", scheduled)
        }.toString()
    }

    /**
     * Phase 6: Sync user notification preferences with native Android SharedPreferences & AlarmManager.
     */
    @JavascriptInterface
    fun syncNotificationPreferencesNative(prefsJsonStr: String): String {
        mainHandler.post {
            activityRef.get()?.requestNotificationPermissionIfNeeded()
        }
        return try {
            val obj = JSONObject(prefsJsonStr)
            ruralScheduler.saveNotificationPreferencesLocally(obj)
            ruralScheduler.getLocalNotificationPreferencesJson().toString()
        } catch (_: Exception) {
            ruralScheduler.getLocalNotificationPreferencesJson().toString()
        }
    }

    @JavascriptInterface
    fun getNotificationPreferencesNative(): String {
        return ruralScheduler.getLocalNotificationPreferencesJson().toString()
    }

    /**
     * Phase 6: Dispatch a native Android notification for verified weather alerts, market prices,
     * scheme deadlines, or marketplace status changes, respecting user notification preferences and deduplication.
     */
    @JavascriptInterface
    fun postVerifiedAlertNotificationNative(
        category: String,
        title: String,
        message: String,
        dedupKey: String
    ): String {
        val prefsJson = ruralScheduler.getLocalNotificationPreferencesJson()
        val allowed = when (category) {
            "rain" -> prefsJson.optBoolean("rain_alerts", true)
            "lightning" -> prefsJson.optBoolean("lightning_alerts", true)
            "market" -> prefsJson.optBoolean("market_price_alerts", true)
            "scheme" -> prefsJson.optBoolean("scheme_deadline_alerts", true)
            "camp" -> prefsJson.optBoolean("vaccination_camp_alerts", true)
            "livestock" -> prefsJson.optBoolean("livestock_reminder_alerts", true)
            "marketplace" -> prefsJson.optBoolean("marketplace_status_alerts", true)
            else -> true
        }

        if (!allowed) {
            return JSONObject().apply {
                put("dispatched", false)
                put("reason", "preference_disabled")
            }.toString()
        }

        val channelId = when (category) {
            "rain", "lightning" -> AppConfig.WEATHER_ALERT_CHANNEL_ID
            "market" -> AppConfig.MARKET_PRICE_CHANNEL_ID
            "camp", "livestock" -> AppConfig.LIVESTOCK_REMINDER_CHANNEL_ID
            else -> AppConfig.RURAL_SERVICES_CHANNEL_ID
        }

        val notifId = 6200 + (dedupKey.hashCode() and 0x7FF)
        val sent = ruralScheduler.dispatchNotificationIfPermitted(
            channelId = channelId,
            notificationId = notifId,
            title = title,
            message = message,
            dedupKey = dedupKey
        )

        return JSONObject().apply {
            put("dispatched", sent)
        }.toString()
    }

    @JavascriptInterface
    fun logoutNative(): String {
        if (DrivingLocationService.isRunning) {
            stopDrivingMode()
        }
        val token = secureTokenStore.getToken()
        val responseStr = if (!token.isNullOrBlank()) {
            executeHttpRequest("/auth/logout", "POST", "{}", token)
        } else {
            JSONObject().apply {
                put("success", true)
                put("message", "Logged out.")
            }.toString()
        }
        secureTokenStore.clearToken()
        return responseStr
    }

    @JavascriptInterface
    fun startDrivingMode(): String {
        val hasPermission = hasLocationPermission()
        val gpsEnabled = isGpsEnabled()

        if (!hasPermission) {
            mainHandler.post {
                activityRef.get()?.requestDrivingPermissionsAndStart()
            }
            return JSONObject().apply {
                put("started", false)
                put("permissionRequired", true)
                put("gpsEnabled", gpsEnabled)
                put("message", "Requesting location permission for highway hazard warnings...")
            }.toString()
        }

        mainHandler.post {
            activityRef.get()?.startDrivingServiceNow()
        }

        return JSONObject().apply {
            put("started", true)
            put("permissionRequired", false)
            put("gpsEnabled", gpsEnabled)
            put("message", if (gpsEnabled) "Driving Mode started." else "Driving Mode started, but GPS is currently disabled.")
        }.toString()
    }

    @JavascriptInterface
    fun stopDrivingMode(): String {
        previewAlarmPlayer.stopAlarm()
        previewVoiceManager.stopSpeech()
        mainHandler.post {
            try {
                val stopIntent = Intent(context, DrivingLocationService::class.java).apply {
                    action = DrivingLocationService.ACTION_STOP_DRIVING_MODE
                }
                context.startService(stopIntent)
            } catch (_: Exception) {
            }
        }

        return JSONObject().apply {
            put("drivingModeActive", false)
            put("message", "Driving Mode stopped.")
        }.toString()
    }

    @JavascriptInterface
    fun setDrivingModeState(active: Boolean): String {
        return if (active) startDrivingMode() else stopDrivingMode()
    }

    @JavascriptInterface
    fun syncHazardsNow(): String {
        val result = hazardRepository.synchronizeActiveHazards(null)
        if (result.success && DrivingLocationService.isRunning) {
            mainHandler.post {
                try {
                    val reloadIntent = Intent(context, DrivingLocationService::class.java).apply {
                        action = DrivingLocationService.ACTION_RELOAD_HAZARDS
                    }
                    context.startService(reloadIntent)
                } catch (_: Exception) {
                }
            }
        }

        return JSONObject().apply {
            put("success", result.success)
            put("message", result.message)
            put("downloadedCount", result.downloadedCount)
            put("totalLocalCount", result.totalLocalCount)
            put("lastSyncedAt", result.lastSyncedAt)
        }.toString()
    }

    @JavascriptInterface
    fun getDrivingTelemetryStatus(): String {
        val gpsEnabled = isGpsEnabled()
        val permGranted = hasLocationPermission()
        val localCount = hazardRepository.getLocalHazardCount()
        val lastSync = hazardRepository.getLastSyncTime()

        val activeNightStatus = DrivingLocationService.getActiveNightCheckInStatus()
            ?: buildIdleNightCheckInStatus()

        return JSONObject().apply {
            put("drivingModeActive", DrivingLocationService.isRunning)
            put("locationPermissionGranted", permGranted)
            put("gpsProviderEnabled", gpsEnabled)
            put(
                "gpsStatus",
                when {
                    !permGranted -> "Location Permission Required"
                    DrivingLocationService.isRunning -> DrivingLocationService.gpsStatus
                    gpsEnabled -> "GPS Ready (Idle)"
                    else -> "GPS Disabled"
                }
            )
            put("speedKmh", DrivingLocationService.currentSpeedKmh.roundToInt())
            put("accuracyMeters", DrivingLocationService.currentAccuracyMeters.roundToInt())
            put("offlineHazardCount", localCount)
            put("lastSyncedAt", lastSync)
            put("voiceAlertsEnabled", isVoiceWarningsEnabled())
            put("warningLanguage", getWarningLanguage())
            put("ttsInitialized", previewVoiceManager.isInitialized)
            put("tamilTtsAvailable", previewVoiceManager.isTamilVoiceAvailable)
            put("englishTtsAvailable", previewVoiceManager.isEnglishVoiceAvailable)
            put("lastTriggeredHazardTitle", DrivingLocationService.lastTriggeredHazardTitle)
            put("lastTriggeredDistanceMeters", DrivingLocationService.lastTriggeredDistanceMeters)
            put("lastTriggeredMessage", DrivingLocationService.lastTriggeredMessage)
            put("recentAlerts", hazardRepository.getRecentAlertHistoryJson(5))
            put("nightCheckIn", activeNightStatus)
        }.toString()
    }

    private fun buildIdleNightCheckInStatus(): JSONObject {
        val now = ZonedDateTime.now(ZoneId.systemDefault())
        val inNightWindow = NightDrivingCheckInManager.isWithinNightWindow(now)
        val historyArr = JSONArray()
        try {
            val list = dao.getRecentNightCheckInHistory(10)
            for (item in list) {
                historyArr.put(JSONObject().apply {
                    put("checkInId", item.checkInId)
                    put("timestampMillis", item.timestampMillis)
                    put("responseStatus", item.responseStatus)
                    put("responseDurationMs", item.responseDurationMs)
                    put("alarmTriggered", item.alarmTriggered)
                    put("alarmAcknowledged", item.alarmAcknowledged)
                    put("languageUsed", item.languageUsed)
                })
            }
        } catch (_: Exception) {
        }

        val micGranted = ContextCompat.checkSelfPermission(
            context,
            Manifest.permission.RECORD_AUDIO
        ) == PackageManager.PERMISSION_GRANTED

        return JSONObject().apply {
            put("enabled", isNightCheckInEnabled())
            put("intervalMinutes", getNightCheckInIntervalMinutes())
            put("withinNightWindowNow", inNightWindow)
            put("localTimeFormatted", now.format(DateTimeFormatter.ofPattern("hh:mm a")))
            put("state", "IDLE")
            put("countdownSeconds", 0)
            put("nextScheduledCheckIn", "")
            put("alarmPlaying", previewAlarmPlayer.isAlarmPlaying)
            put("lastStatusMessage", "")
            put("micPermissionGranted", micGranted)
            put("history", historyArr)
        }
    }

    @JavascriptInterface
    fun getGpsHardwareStatus(): String {
        return getDrivingTelemetryStatus()
    }

    @JavascriptInterface
    fun testVoiceWarning(langCode: String): String {
        val chosen = if (langCode == "en") "en" else "ta"
        val spokenText = previewVoiceManager.speakTestWarning(chosen)
        return JSONObject().apply {
            put("success", true)
            put("language", chosen)
            put("tamilTtsAvailable", previewVoiceManager.isTamilVoiceAvailable)
            put("spokenText", spokenText)
        }.toString()
    }

    @JavascriptInterface
    fun openAppLocationSettings(openGpsSettings: Boolean) {
        mainHandler.post {
            try {
                val intent = if (openGpsSettings) {
                    Intent(Settings.ACTION_LOCATION_SOURCE_SETTINGS)
                } else {
                    Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS).apply {
                        data = Uri.fromParts("package", context.packageName, null)
                    }
                }
                intent.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
                context.startActivity(intent)
            } catch (_: Exception) {
                Toast.makeText(context, "Unable to open device settings.", Toast.LENGTH_SHORT).show()
            }
        }
    }

    @JavascriptInterface
    fun openEmergencyDialer(phoneNumber: String) {
        val sanitized = phoneNumber.replace(Regex("[^0-9+]"), "")
        if (sanitized.isEmpty()) return

        mainHandler.post {
            try {
                val dialIntent = Intent(Intent.ACTION_DIAL).apply {
                    data = Uri.parse("tel:$sanitized")
                    addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
                }
                context.startActivity(dialIntent)
            } catch (e: Exception) {
                Toast.makeText(
                    context,
                    "Unable to open phone dialer on this device.",
                    Toast.LENGTH_SHORT
                ).show()
            }
        }
    }

    @JavascriptInterface
    fun showToast(message: String) {
        if (message.isBlank()) return
        mainHandler.post {
            Toast.makeText(context, message.trim(), Toast.LENGTH_SHORT).show()
        }
    }

    // =========================================================================
    // PHASE 7: AI VOICE INPUT (SpeechRecognizer), VOICE OUTPUT (TTS),
    //          7:00 AM BIRTHDAY GREETING SCHEDULER & SHAREABLE FESTIVAL CARDS
    // =========================================================================

    /**
     * Phase 7: Start one-shot voice input for the AI Assistant using Android native SpeechRecognizer.
     * - Requests RECORD_AUDIO permission only when the user taps the microphone button.
     * - Converts spoken Tamil (`ta-IN`) or English (`en-IN`) into text and inserts it into the chat input box
     *   for user review/editing before sending.
     * - Never continuously records audio in the background.
     */
    @JavascriptInterface
    fun startAiVoiceInputNative(langCode: String): String {
        val micGranted = ContextCompat.checkSelfPermission(
            context,
            Manifest.permission.RECORD_AUDIO
        ) == PackageManager.PERMISSION_GRANTED

        if (!micGranted) {
            mainHandler.post {
                activityRef.get()?.requestMicrophonePermissionForVoiceCheckIn()
            }
            return JSONObject().apply {
                put("started", false)
                put("permissionRequired", true)
                put("message", if (langCode == "en") {
                    "Microphone permission is required for voice input. Please grant permission or type your question."
                } else {
                    "குரல் உள்ளீட்டிற்கு ஒலிவாங்கி அனுமதி (Microphone Permission) தேவை. அனுமதி வழங்கவும் அல்லது தட்டச்சு செய்யவும்."
                })
            }.toString()
        }

        if (!SpeechRecognizer.isRecognitionAvailable(context)) {
            return JSONObject().apply {
                put("started", false)
                put("unsupported", true)
                put("message", if (langCode == "en") {
                    "Voice recognition is not supported on this device. Please use text input."
                } else {
                    "இந்தச் சாதனத்தில் குரல் அறிதல் வசதி இல்லை. தயவுசெய்து உங்கள் கேள்வியைத் தட்டச்சு செய்யவும்."
                })
            }.toString()
        }

        val targetLocale = if (langCode == "en") "en-IN" else "ta-IN"

        mainHandler.post {
            try {
                stopAiVoiceInputInternal()
                val recognizer = SpeechRecognizer.createSpeechRecognizer(context)
                aiSpeechRecognizer = recognizer

                recognizer.setRecognitionListener(object : RecognitionListener {
                    override fun onReadyForSpeech(params: Bundle?) {
                        notifyAiVoiceEvent("listening", "", "")
                    }

                    override fun onBeginningOfSpeech() {}
                    override fun onRmsChanged(rmsdB: Float) {}
                    override fun onBufferReceived(buffer: ByteArray?) {}
                    override fun onEndOfSpeech() {
                        notifyAiVoiceEvent("processing", "", "")
                    }

                    override fun onError(error: Int) {
                        val errMsg = if (langCode == "en") {
                            "Could not recognize speech clearly (code $error). Please try again or type your question."
                        } else {
                            "குரலைத் தெளிவாகப் புரிந்துகொள்ள முடியவில்லை. மீண்டும் பேசவும் அல்லது கேள்வியைத் தட்டச்சு செய்யவும்."
                        }
                        notifyAiVoiceEvent("error", "", errMsg)
                        stopAiVoiceInputInternal()
                    }

                    override fun onResults(results: Bundle?) {
                        val matches = results?.getStringArrayList(SpeechRecognizer.RESULTS_RECOGNITION)
                        val transcript = matches?.firstOrNull()?.trim() ?: ""
                        if (transcript.isNotEmpty()) {
                            notifyAiVoiceEvent("result", transcript, "")
                        } else {
                            notifyAiVoiceEvent("error", "", if (langCode == "en") "No speech detected." else "குரல் எதுவும் கண்டறியப்படவில்லை.")
                        }
                        stopAiVoiceInputInternal()
                    }

                    override fun onPartialResults(partialResults: Bundle?) {
                        val matches = partialResults?.getStringArrayList(SpeechRecognizer.RESULTS_RECOGNITION)
                        val partial = matches?.firstOrNull()?.trim() ?: ""
                        if (partial.isNotEmpty()) {
                            notifyAiVoiceEvent("partial", partial, "")
                        }
                    }

                    override fun onEvent(eventType: Int, params: Bundle?) {}
                })

                val recognizerIntent = Intent(RecognizerIntent.ACTION_RECOGNIZE_SPEECH).apply {
                    putExtra(RecognizerIntent.EXTRA_LANGUAGE_MODEL, RecognizerIntent.LANGUAGE_MODEL_FREE_FORM)
                    putExtra(RecognizerIntent.EXTRA_LANGUAGE, targetLocale)
                    putExtra(RecognizerIntent.EXTRA_LANGUAGE_PREFERENCE, targetLocale)
                    putExtra(RecognizerIntent.EXTRA_PARTIAL_RESULTS, true)
                    putExtra(RecognizerIntent.EXTRA_MAX_RESULTS, 2)
                }

                recognizer.startListening(recognizerIntent)
            } catch (e: Exception) {
                notifyAiVoiceEvent("error", "", e.message ?: "Voice input error")
                stopAiVoiceInputInternal()
            }
        }

        return JSONObject().apply {
            put("started", true)
            put("locale", targetLocale)
        }.toString()
    }

    @JavascriptInterface
    fun stopAiVoiceInputNative() {
        mainHandler.post {
            stopAiVoiceInputInternal()
        }
    }

    private fun stopAiVoiceInputInternal() {
        try {
            aiSpeechRecognizer?.stopListening()
            aiSpeechRecognizer?.cancel()
            aiSpeechRecognizer?.destroy()
        } catch (_: Exception) {
        } finally {
            aiSpeechRecognizer = null
        }
    }

    private fun notifyAiVoiceEvent(status: String, transcript: String, errorMessage: String) {
        val payload = JSONObject().apply {
            put("status", status)
            put("transcript", transcript)
            put("errorMessage", errorMessage)
        }.toString()

        val js = "if (window.UngalinNanbanApp && typeof window.UngalinNanbanApp.onAiVoiceInputEvent === 'function') { window.UngalinNanbanApp.onAiVoiceInputEvent($payload); }"
        activityRef.get()?.evaluateJavaScriptOnWebView(js)
    }

    /**
     * Phase 7: Speak an AI response or ~40-second personalized greeting aloud using Android native TextToSpeech.
     * - Automatically detects Tamil Unicode (`ta`) vs English (`en`) if `langCode` is `"auto"`.
     * - If Tamil TTS voice pack is unavailable on the device, returns `tamilVoiceUnavailable = true` with a clear
     *   notice so the UI continues displaying the text response and informs the user.
     */
    @JavascriptInterface
    fun speakAiOrGreetingTextNative(text: String, langCode: String): String {
        val cleaned = text.trim()
        if (cleaned.isEmpty()) {
            return JSONObject().apply {
                put("success", false)
                put("message", "Empty text.")
            }.toString()
        }

        val containsTamil = Regex("[\\u0B80-\\u0BFF]").containsMatchIn(cleaned)
        val requestedLang = when {
            langCode == "ta" || (langCode == "auto" && containsTamil) -> "ta"
            else -> "en"
        }

        val tamilUnavailable = (requestedLang == "ta" && previewVoiceManager.isInitialized && !previewVoiceManager.isTamilVoiceAvailable)
        val effectiveLang = previewVoiceManager.resolveEffectiveLanguage(requestedLang)

        previewVoiceManager.stopSpeech()
        previewVoiceManager.enqueueWarning(cleaned, effectiveLang, priorityRank = 5)

        return JSONObject().apply {
            put("success", true)
            put("requestedLanguage", requestedLang)
            put("effectiveLanguage", effectiveLang)
            put("tamilVoiceUnavailable", tamilUnavailable)
            put("notice", if (tamilUnavailable) {
                "தமிழ் குரல் தொகுப்பு (Tamil TTS Voice) இந்தச் சாதனத்தில் நிறுவப்படவில்லை. உரை பதிலைத் தொடர்ந்து படிக்கலாம்."
            } else {
                ""
            })
        }.toString()
    }

    /**
     * Phase 7: Configure or cancel the user's 7:00 AM local time Birthday Greeting notification.
     */
    @JavascriptInterface
    fun configureBirthdayGreetingNative(
        enabled: Boolean,
        consentGiven: Boolean,
        birthMonth: Int,
        birthDay: Int,
        firstName: String
    ): String {
        mainHandler.post {
            activityRef.get()?.requestNotificationPermissionIfNeeded()
        }
        val nextSchedule = ruralScheduler.configureBirthdayGreetingSchedule(
            enabled = enabled,
            consentGiven = consentGiven,
            birthMonth = birthMonth,
            birthDay = birthDay,
            firstName = firstName
        )
        return JSONObject().apply {
            put("scheduled", nextSchedule.isNotEmpty())
            put("nextBirthday7AmSchedule", nextSchedule)
        }.toString()
    }

    /**
     * Phase 7: Share a Festival or Birthday Greeting Card through Android's native Share Sheet
     * (`Intent.ACTION_SEND`), supporting WhatsApp when installed without requiring WhatsApp login credentials.
     */
    @JavascriptInterface
    fun shareGreetingCardNative(title: String, shareMessage: String, preferWhatsApp: Boolean): String {
        val textToShare = shareMessage.trim()
        if (textToShare.isEmpty()) {
            return JSONObject().apply {
                put("shared", false)
            }.toString()
        }

        mainHandler.post {
            try {
                val sendIntent = Intent(Intent.ACTION_SEND).apply {
                    type = "text/plain"
                    putExtra(Intent.EXTRA_SUBJECT, title.ifBlank { "Ungalin Nanban Greeting" })
                    putExtra(Intent.EXTRA_TEXT, textToShare)
                    addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
                }

                if (preferWhatsApp) {
                    sendIntent.setPackage("com.whatsapp")
                    try {
                        context.startActivity(sendIntent)
                        return@post
                    } catch (_: Exception) {
                        // WhatsApp not installed; fall back cleanly to standard Android share sheet
                        sendIntent.setPackage(null)
                    }
                }

                val chooser = Intent.createChooser(sendIntent, title.ifBlank { "Share Greeting / வாழ்த்தைப் பகிர்" }).apply {
                    addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
                }
                context.startActivity(chooser)
            } catch (_: Exception) {
                Toast.makeText(context, "Unable to open Android share sheet.", Toast.LENGTH_SHORT).show()
            }
        }

        return JSONObject().apply {
            put("shared", true)
        }.toString()
    }

    fun releaseResources() {
        stopAiVoiceInputInternal()
        previewAlarmPlayer.stopAlarm()
        previewVoiceManager.shutdown()
    }

    private fun hasLocationPermission(): Boolean {
        val fine = ContextCompat.checkSelfPermission(
            context,
            Manifest.permission.ACCESS_FINE_LOCATION
        ) == PackageManager.PERMISSION_GRANTED
        val coarse = ContextCompat.checkSelfPermission(
            context,
            Manifest.permission.ACCESS_COARSE_LOCATION
        ) == PackageManager.PERMISSION_GRANTED
        return fine || coarse
    }

    private fun isGpsEnabled(): Boolean {
        return try {
            val lm = context.getSystemService(Context.LOCATION_SERVICE) as? LocationManager
            lm?.isProviderEnabled(LocationManager.GPS_PROVIDER) ?: false
        } catch (_: Exception) {
            false
        }
    }

    private fun interceptAndStoreToken(responseJsonStr: String): String {
        return try {
            val json = JSONObject(responseJsonStr)
            if (json.optBoolean("success", false) && json.has("token")) {
                val rawToken = json.optString("token", "")
                if (rawToken.isNotBlank()) {
                    secureTokenStore.saveToken(rawToken)
                    json.remove("token")
                    json.put("authenticated", true)
                }
            }
            json.toString()
        } catch (e: Exception) {
            responseJsonStr
        }
    }

    private fun executeHttpRequest(
        endpointPath: String,
        method: String,
        bodyJson: String?,
        bearerToken: String?
    ): String {
        val baseUrl = getApiBaseUrl().trimEnd('/')
        val fullUrl = baseUrl + "/" + endpointPath.trimStart('/')
        var connection: HttpURLConnection? = null

        return try {
            val url = URL(fullUrl)
            connection = (url.openConnection() as HttpURLConnection).apply {
                requestMethod = method
                connectTimeout = 12000
                readTimeout = 15000
                setRequestProperty("Accept", "application/json")
                setRequestProperty("Content-Type", "application/json; charset=utf-8")
                setRequestProperty("Accept-Language", getLanguage())
                if (!bearerToken.isNullOrBlank()) {
                    setRequestProperty("Authorization", "Bearer $bearerToken")
                }
                useCaches = false
            }

            if (bodyJson != null && (method == "POST" || method == "PUT" || method == "PATCH")) {
                connection.doOutput = true
                OutputStreamWriter(connection.outputStream, StandardCharsets.UTF_8).use { writer ->
                    writer.write(bodyJson)
                    writer.flush()
                }
            }

            val statusCode = connection.responseCode
            val stream = if (statusCode in 200..299) {
                connection.inputStream
            } else {
                connection.errorStream ?: connection.inputStream
            }

            val responseBody = BufferedReader(InputStreamReader(stream, StandardCharsets.UTF_8)).use {
                it.readText()
            }

            val parsed = JSONObject(responseBody)
            parsed.put("httpStatus", statusCode)
            parsed.toString()
        } catch (e: Exception) {
            JSONObject().apply {
                put("success", false)
                put("httpStatus", 0)
                put("networkError", true)
                put("message", "Unable to reach Ungalin Nanban server. Please verify your network connection.")
            }.toString()
        } finally {
            connection?.disconnect()
        }
    }
}
