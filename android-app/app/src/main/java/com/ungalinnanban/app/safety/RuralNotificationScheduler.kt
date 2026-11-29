package com.ungalinnanban.app.safety

import android.Manifest
import android.app.AlarmManager
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import androidx.core.app.NotificationCompat
import androidx.core.content.ContextCompat
import com.ungalinnanban.app.MainActivity
import com.ungalinnanban.app.R
import com.ungalinnanban.app.config.AppConfig
import com.ungalinnanban.app.service.RuralNotificationReceiver
import org.json.JSONArray
import org.json.JSONObject
import java.io.BufferedReader
import java.io.InputStreamReader
import java.net.HttpURLConnection
import java.net.URL
import java.nio.charset.StandardCharsets
import java.time.LocalDate
import java.time.LocalDateTime
import java.time.LocalTime
import java.time.ZoneId
import java.time.ZonedDateTime
import java.time.format.DateTimeFormatter

/**
 * Phase 6 Native Notification, Daily Spoken Market Prices (6:30 AM) & Livestock Reminder Scheduler.
 *
 * Requirements & Constraints:
 * - Uses Android native [AlarmManager] and [NotificationChannel]s; never uses JavaScript timers.
 * - Schedules daily 6:30 AM local device time market price announcement when enabled.
 * - Speaks ONLY verified market price records fetched from the backend API (`/api/market-prices`),
 *   including the market name and price date.
 * - Clearly identifies the date if reading older verified records, and notifies the user if no
 *   verified market prices have been entered yet (never invents prices).
 * - Schedules native personal livestock vaccination reminders and camp reminders.
 * - Respects user notification preferences and Android 13+ `POST_NOTIFICATIONS` permission.
 * - Avoids duplicate notifications via deterministic deduplication keys.
 */
class RuralNotificationScheduler(context: Context) {

    companion object {
        const val ACTION_DAILY_SPOKEN_MARKET_PRICES =
            "com.ungalinnanban.app.action.DAILY_SPOKEN_MARKET_PRICES"
        const val ACTION_LIVESTOCK_REMINDER_ALARM =
            "com.ungalinnanban.app.action.LIVESTOCK_REMINDER_ALARM"
        const val ACTION_VACCINATION_CAMP_REMINDER =
            "com.ungalinnanban.app.action.VACCINATION_CAMP_REMINDER"
        const val ACTION_BIRTHDAY_GREETING_ALARM =
            "com.ungalinnanban.app.action.BIRTHDAY_GREETING_ALARM"

        private const val REQUEST_CODE_DAILY_PRICES = 6100
        private const val REQUEST_CODE_BIRTHDAY_GREETING = 7100

        /**
         * Compute the next 7:00 AM local device time on the user's birthday (month 1-12, day 1-31).
         * Handles leap-year birthdays (Feb 29 -> Feb 28 in non-leap years) and timezone-aware ZonedDateTime.
         */
        fun computeNextBirthday7Am(now: ZonedDateTime, birthMonth: Int, birthDay: Int): ZonedDateTime? {
            if (birthMonth !in 1..12 || birthDay !in 1..31) {
                return null
            }

            fun buildCandidateForYear(year: Int): ZonedDateTime {
                val maxDayInMonth = java.time.YearMonth.of(year, birthMonth).lengthOfMonth()
                val safeDay = minOf(birthDay, maxDayInMonth)
                return ZonedDateTime.of(
                    year,
                    birthMonth,
                    safeDay,
                    AppConfig.BIRTHDAY_GREETING_HOUR,
                    AppConfig.BIRTHDAY_GREETING_MINUTE,
                    0,
                    0,
                    now.zone
                )
            }

            var candidate = buildCandidateForYear(now.year)
            if (!candidate.isAfter(now)) {
                candidate = buildCandidateForYear(now.year + 1)
            }
            return candidate
        }

        /**
         * Build a friendly personalized Tamil or English birthday greeting (short + ~40-second spoken script).
         */
        fun buildPersonalizedBirthdayGreeting(firstName: String, languageCode: String, long40sVersion: Boolean = false): String {
            val safeName = firstName.trim().ifBlank { if (languageCode == "en") "Friend" else "நண்பரே" }
            val isTa = (languageCode != "en")

            if (!long40sVersion) {
                return if (isTa) {
                    "$safeName அவர்களுக்கு இனிய பிறந்தநாள் வாழ்த்துகள்! உங்கள் வாழ்க்கையில் மகிழ்ச்சி, ஆரோக்கியம் மற்றும் வெற்றி நிறைந்திருக்கட்டும்."
                } else {
                    "Happy Birthday, $safeName! May your life be filled with happiness, good health, and success."
                }
            }

            return if (isTa) {
                "வணக்கம் $safeName! உங்களின் நண்பன் செயலியின் சார்பாக உங்களுக்கு இனிய பிறந்தநாள் நல்வாழ்த்துகள்! இனிய பிறந்தநாள் வாழ்த்துகள்! உங்கள் வாழ்க்கையில் மகிழ்ச்சி, ஆரோக்கியம் மற்றும் வெற்றி நிறைந்திருக்கட்டும். இந்தப் புதிய ஆண்டில் உங்கள் குடும்பத்தில் அமைதியும், விவசாயம் மற்றும் கால்நடை வளர்ப்பில் அமோக வளர்ச்சியும், நீங்கள் மேற்கொள்ளும் ஒவ்வொரு நெடுஞ்சாலைப் பயணத்திலும் முழுப் பாதுகாப்பும் கிடைக்க உங்களின் நண்பன் மனதார வாழ்த்துகிறது. நீண்ட ஆயுளுடனும் நிறைந்த செல்வத்துடனும் வாழ வாழ்த்துகிறோம். இனிய பிறந்தநாள் வாழ்த்துகள் $safeName!"
            } else {
                "Hello $safeName! On behalf of the Ungalin Nanban family, we wish you a very Happy Birthday! May your life be filled with happiness, good health, and lasting success. In this wonderful new year of your life, may your farming fields yield abundant harvests, may your livestock thrive in good health, and may every highway journey you undertake across Tamil Nadu be safe and peaceful. Wishing you and your loved ones joy and prosperity always. Happy Birthday, $safeName!"
            }
        }

        /**
         * Compute the next 6:30 AM local device time from [now].
         */
        fun computeNextDaily630Am(now: ZonedDateTime): ZonedDateTime {
            var target = now.withHour(AppConfig.DAILY_SPOKEN_PRICES_HOUR)
                .withMinute(AppConfig.DAILY_SPOKEN_PRICES_MINUTE)
                .withSecond(0)
                .withNano(0)
            if (!target.isAfter(now)) {
                target = target.plusDays(1)
            }
            return target
        }

        /**
         * Build the spoken Tamil or English market price announcement from verified records.
         * Never invents prices; clearly announces the price date and market name.
         */
        fun buildSpokenMarketPriceScript(
            itemsJson: JSONArray?,
            languageCode: String,
            todayDateStr: String = LocalDate.now().toString()
        ): String {
            val isTa = (languageCode != "en")

            if (itemsJson == null || itemsJson.length() == 0) {
                return if (isTa) {
                    "காலை வணக்கம். இன்றைய சரிபார்க்கப்பட்ட சந்தை விலைகள் இன்னும் புதுப்பிக்கப்படவில்லை."
                } else {
                    "Good morning. Verified market prices have not yet been updated today."
                }
            }

            val sb = StringBuilder()
            if (isTa) {
                sb.append("காலை வணக்கம். இன்றைய சந்தை விலைகள். ")
            } else {
                sb.append("Good morning. Here are the verified market prices. ")
            }

            val seenProducts = mutableSetOf<String>()
            val orderedProducts = listOf("goat", "cow", "chicken", "paddy", "red_chilli")

            // Group latest verified record per product (up to 5 products)
            val selectedItems = mutableListOf<JSONObject>()
            for (prod in orderedProducts) {
                for (i in 0 until itemsJson.length()) {
                    val obj = itemsJson.optJSONObject(i) ?: continue
                    val pName = obj.optString("product_name", "").lowercase()
                    if (pName == prod && !seenProducts.contains(pName)) {
                        seenProducts.add(pName)
                        selectedItems.add(obj)
                        break
                    }
                }
            }

            if (selectedItems.isEmpty()) {
                for (i in 0 until minOf(5, itemsJson.length())) {
                    itemsJson.optJSONObject(i)?.let { selectedItems.add(it) }
                }
            }

            for (item in selectedItems) {
                val rawProd = item.optString("product_name", "")
                val marketName = item.optString("market_name", "")
                val districtTa = item.optString("district_name_ta", item.optString("district_name_en", ""))
                val districtEn = item.optString("district_name_en", "")
                val priceVal = item.optDouble("price", 0.0)
                val priceFormatted = if (priceVal % 1.0 == 0.0) priceVal.toLong().toString() else String.format("%.2f", priceVal)
                val unitCode = item.optString("unit", "")
                val priceDate = item.optString("price_date", "")

                val isStale = (priceDate.isNotBlank() && priceDate != todayDateStr)

                if (isTa) {
                    val prodTa = when (rawProd.lowercase()) {
                        "goat" -> "ஆடு"
                        "cow" -> "மாடு"
                        "chicken" -> "கோழி"
                        "paddy" -> "நெல்"
                        "red_chilli" -> "வரமிளகாய்"
                        else -> rawProd
                    }
                    val unitTa = when (unitCode) {
                        "per_kg" -> "ஒரு கிலோ"
                        "per_quintal" -> "ஒரு குவிண்டால்"
                        "per_animal" -> "ஒரு கால்நடை"
                        else -> ""
                    }
                    val dateNote = if (isStale) " ($priceDate தேதி நிலவரம்)" else " (இன்றைய தேதி $priceDate)"
                    sb.append("$districtTa $marketName சந்தையில், $prodTa $unitTa ரூபாய் $priceFormatted$dateNote. ")
                } else {
                    val prodEn = when (rawProd.lowercase()) {
                        "goat" -> "Goat"
                        "cow" -> "Cow"
                        "chicken" -> "Chicken"
                        "paddy" -> "Paddy"
                        "red_chilli" -> "Red Chilli"
                        else -> rawProd
                    }
                    val unitEn = when (unitCode) {
                        "per_kg" -> "per kilogram"
                        "per_quintal" -> "per quintal"
                        "per_animal" -> "per animal"
                        else -> ""
                    }
                    val dateNote = if (isStale) " (recorded on $priceDate)" else " (dated $priceDate)"
                    sb.append("At $marketName in $districtEn, $prodEn is $priceFormatted rupees $unitEn$dateNote. ")
                }
            }

            return sb.toString().trim()
        }
    }

    private val appContext = context.applicationContext
    private val prefs = appContext.getSharedPreferences(AppConfig.PREFS_NAME, Context.MODE_PRIVATE)
    private val alarmManager = appContext.getSystemService(Context.ALARM_SERVICE) as? AlarmManager
    private val notificationManager = appContext.getSystemService(NotificationManager::class.java)

    init {
        createNotificationChannels()
    }

    fun createNotificationChannels() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            val channels = listOf(
                NotificationChannel(
                    AppConfig.WEATHER_ALERT_CHANNEL_ID,
                    "Ungalin Nanban Weather & Rain Alerts",
                    NotificationManager.IMPORTANCE_HIGH
                ).apply {
                    description = "Rain and thunderstorm/lightning forecast notifications for farmers."
                },
                NotificationChannel(
                    AppConfig.MARKET_PRICE_CHANNEL_ID,
                    "Ungalin Nanban Daily Market Prices (6:30 AM)",
                    NotificationManager.IMPORTANCE_DEFAULT
                ).apply {
                    description = "Daily 6:30 AM spoken market price updates and new verified price alerts."
                },
                NotificationChannel(
                    AppConfig.LIVESTOCK_REMINDER_CHANNEL_ID,
                    "Ungalin Nanban Livestock & Vaccination Reminders",
                    NotificationManager.IMPORTANCE_HIGH
                ).apply {
                    description = "Personal livestock vaccination reminders and upcoming vaccination camps."
                },
                NotificationChannel(
                    AppConfig.RURAL_SERVICES_CHANNEL_ID,
                    "Ungalin Nanban Schemes & Marketplace Status",
                    NotificationManager.IMPORTANCE_DEFAULT
                ).apply {
                    description = "Government scheme deadlines and livestock marketplace moderation updates."
                },
                NotificationChannel(
                    AppConfig.GREETINGS_CHANNEL_ID,
                    "Ungalin Nanban Birthday & Festival Greetings",
                    NotificationManager.IMPORTANCE_HIGH
                ).apply {
                    description = "Personalized 7:00 AM birthday greetings and Tamil Nadu festival wishes."
                }
            )
            channels.forEach { notificationManager?.createNotificationChannel(it) }
        }
    }

    fun isDailySpokenPricesEnabled(): Boolean {
        return prefs.getBoolean(AppConfig.KEY_DAILY_SPOKEN_PRICES_ENABLED, true)
    }

    fun setDailySpokenPricesEnabled(enabled: Boolean): String {
        prefs.edit().putBoolean(AppConfig.KEY_DAILY_SPOKEN_PRICES_ENABLED, enabled).apply()
        return if (enabled) {
            scheduleDaily630AmMarketPrices()
        } else {
            cancelDaily630AmMarketPrices()
            ""
        }
    }

    /**
     * Schedule the next 6:30 AM local device time alarm using native [AlarmManager].
     * Returns the formatted next schedule time.
     */
    fun scheduleDaily630AmMarketPrices(): String {
        if (!isDailySpokenPricesEnabled()) {
            cancelDaily630AmMarketPrices()
            return ""
        }

        val now = ZonedDateTime.now(ZoneId.systemDefault())
        val nextRun = computeNextDaily630Am(now)
        val triggerEpochMillis = nextRun.toInstant().toEpochMilli()

        try {
            val intent = Intent(appContext, RuralNotificationReceiver::class.java).apply {
                action = ACTION_DAILY_SPOKEN_MARKET_PRICES
            }
            val pendingIntent = PendingIntent.getBroadcast(
                appContext,
                REQUEST_CODE_DAILY_PRICES,
                intent,
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
            )
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
                alarmManager?.setAndAllowWhileIdle(
                    AlarmManager.RTC_WAKEUP,
                    triggerEpochMillis,
                    pendingIntent
                )
            } else {
                alarmManager?.set(
                    AlarmManager.RTC_WAKEUP,
                    triggerEpochMillis,
                    pendingIntent
                )
            }
        } catch (_: Exception) {
        }

        return nextRun.format(DateTimeFormatter.ofPattern("yyyy-MM-dd hh:mm a"))
    }

    fun cancelDaily630AmMarketPrices() {
        try {
            val intent = Intent(appContext, RuralNotificationReceiver::class.java).apply {
                action = ACTION_DAILY_SPOKEN_MARKET_PRICES
            }
            val pendingIntent = PendingIntent.getBroadcast(
                appContext,
                REQUEST_CODE_DAILY_PRICES,
                intent,
                PendingIntent.FLAG_NO_CREATE or PendingIntent.FLAG_IMMUTABLE
            )
            if (pendingIntent != null) {
                alarmManager?.cancel(pendingIntent)
                pendingIntent.cancel()
            }
        } catch (_: Exception) {
        }
    }

    /**
     * Phase 7: Configure and schedule (or cancel) the user's 7:00 AM local time Birthday Greeting.
     * Schedules ONLY when:
     * 1. User has provided a valid birthMonth (1-12) and birthDay (1-31)
     * 2. User has consented (`consentGiven == true`)
     * 3. User has enabled birthday greetings (`enabled == true`)
     */
    fun configureBirthdayGreetingSchedule(
        enabled: Boolean,
        consentGiven: Boolean,
        birthMonth: Int,
        birthDay: Int,
        firstName: String
    ): String {
        prefs.edit().apply {
            putBoolean(AppConfig.KEY_BIRTHDAY_GREETING_ENABLED, enabled)
            putBoolean(AppConfig.KEY_BIRTHDAY_CONSENT_GIVEN, consentGiven)
            if (consentGiven && birthMonth in 1..12 && birthDay in 1..31) {
                putInt(AppConfig.KEY_BIRTHDAY_MONTH, birthMonth)
                putInt(AppConfig.KEY_BIRTHDAY_DAY, birthDay)
            } else {
                remove(AppConfig.KEY_BIRTHDAY_MONTH)
                remove(AppConfig.KEY_BIRTHDAY_DAY)
            }
            if (firstName.isNotBlank()) {
                putString(AppConfig.KEY_USER_FIRST_NAME, firstName.trim())
            }
        }.apply()

        if (!enabled || !consentGiven || birthMonth !in 1..12 || birthDay !in 1..31) {
            cancelBirthdayGreetingAlarm()
            return ""
        }

        return scheduleNextBirthday7AmFromPrefs()
    }

    /**
     * Re-schedule the next 7:00 AM birthday notification from stored preferences
     * (used on preference save, device boot, and timezone change).
     */
    fun scheduleNextBirthday7AmFromPrefs(): String {
        val enabled = prefs.getBoolean(AppConfig.KEY_BIRTHDAY_GREETING_ENABLED, true)
        val consent = prefs.getBoolean(AppConfig.KEY_BIRTHDAY_CONSENT_GIVEN, false)
        val month = prefs.getInt(AppConfig.KEY_BIRTHDAY_MONTH, 0)
        val day = prefs.getInt(AppConfig.KEY_BIRTHDAY_DAY, 0)
        val firstName = prefs.getString(AppConfig.KEY_USER_FIRST_NAME, "") ?: ""

        if (!enabled || !consent || month !in 1..12 || day !in 1..31) {
            cancelBirthdayGreetingAlarm()
            return ""
        }

        val now = ZonedDateTime.now(ZoneId.systemDefault())
        val nextBirthday7Am = computeNextBirthday7Am(now, month, day) ?: return ""
        val triggerEpochMillis = nextBirthday7Am.toInstant().toEpochMilli()

        try {
            val intent = Intent(appContext, RuralNotificationReceiver::class.java).apply {
                action = ACTION_BIRTHDAY_GREETING_ALARM
                putExtra("first_name", firstName)
            }
            val pendingIntent = PendingIntent.getBroadcast(
                appContext,
                REQUEST_CODE_BIRTHDAY_GREETING,
                intent,
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
            )
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
                alarmManager?.setAndAllowWhileIdle(
                    AlarmManager.RTC_WAKEUP,
                    triggerEpochMillis,
                    pendingIntent
                )
            } else {
                alarmManager?.set(
                    AlarmManager.RTC_WAKEUP,
                    triggerEpochMillis,
                    pendingIntent
                )
            }
        } catch (_: Exception) {
        }

        return nextBirthday7Am.format(DateTimeFormatter.ofPattern("yyyy-MM-dd hh:mm a"))
    }

    fun cancelBirthdayGreetingAlarm() {
        try {
            val intent = Intent(appContext, RuralNotificationReceiver::class.java).apply {
                action = ACTION_BIRTHDAY_GREETING_ALARM
            }
            val pendingIntent = PendingIntent.getBroadcast(
                appContext,
                REQUEST_CODE_BIRTHDAY_GREETING,
                intent,
                PendingIntent.FLAG_NO_CREATE or PendingIntent.FLAG_IMMUTABLE
            )
            if (pendingIntent != null) {
                alarmManager?.cancel(pendingIntent)
                pendingIntent.cancel()
            }
        } catch (_: Exception) {
        }
    }

    /**
     * Schedule a native Android alarm for a user's personal livestock vaccination reminder.
     */
    fun scheduleLivestockReminderAlarm(
        reminderId: Int,
        animalName: String,
        reminderName: String,
        dueDateStr: String,
        reminderTimeStr: String
    ): Boolean {
        if (!prefs.getBoolean(AppConfig.KEY_LIVESTOCK_REMINDER_ALERTS_ENABLED, true)) {
            return false
        }

        return try {
            val date = LocalDate.parse(dueDateStr.trim())
            val timeParts = reminderTimeStr.trim().split(":")
            val hour = timeParts.getOrNull(0)?.toIntOrNull() ?: 8
            val minute = timeParts.getOrNull(1)?.toIntOrNull() ?: 0
            val localDateTime = LocalDateTime.of(date, LocalTime.of(hour, minute))
            val zoned = localDateTime.atZone(ZoneId.systemDefault())
            val triggerMillis = zoned.toInstant().toEpochMilli()

            val nowMillis = System.currentTimeMillis()
            val effectiveTrigger = if (triggerMillis <= nowMillis) nowMillis + 5000L else triggerMillis

            val intent = Intent(appContext, RuralNotificationReceiver::class.java).apply {
                action = ACTION_LIVESTOCK_REMINDER_ALARM
                putExtra("reminder_id", reminderId)
                putExtra("animal_name", animalName)
                putExtra("reminder_name", reminderName)
                putExtra("due_date", dueDateStr)
            }
            val requestCode = 70000 + (reminderId % 20000)
            val pendingIntent = PendingIntent.getBroadcast(
                appContext,
                requestCode,
                intent,
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
            )

            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
                alarmManager?.setAndAllowWhileIdle(
                    AlarmManager.RTC_WAKEUP,
                    effectiveTrigger,
                    pendingIntent
                )
            } else {
                alarmManager?.set(
                    AlarmManager.RTC_WAKEUP,
                    effectiveTrigger,
                    pendingIntent
                )
            }
            true
        } catch (_: Exception) {
            false
        }
    }

    fun cancelLivestockReminderAlarm(reminderId: Int) {
        try {
            val intent = Intent(appContext, RuralNotificationReceiver::class.java).apply {
                action = ACTION_LIVESTOCK_REMINDER_ALARM
            }
            val requestCode = 70000 + (reminderId % 20000)
            val pendingIntent = PendingIntent.getBroadcast(
                appContext,
                requestCode,
                intent,
                PendingIntent.FLAG_NO_CREATE or PendingIntent.FLAG_IMMUTABLE
            )
            if (pendingIntent != null) {
                alarmManager?.cancel(pendingIntent)
                pendingIntent.cancel()
            }
        } catch (_: Exception) {
        }
    }

    /**
     * Schedule a reminder for an upcoming Government Vaccination Camp.
     */
    fun scheduleVaccinationCampReminder(
        campId: Int,
        campTitle: String,
        vaccineName: String,
        venue: String,
        campDateStr: String,
        startTimeStr: String
    ): Boolean {
        if (!prefs.getBoolean(AppConfig.KEY_CAMP_ALERTS_ENABLED, true)) {
            return false
        }

        return try {
            val date = LocalDate.parse(campDateStr.trim())
            val timeParts = startTimeStr.trim().split(":")
            val hour = (timeParts.getOrNull(0)?.toIntOrNull() ?: 9).coerceIn(0, 23)
            val minute = (timeParts.getOrNull(1)?.toIntOrNull() ?: 0).coerceIn(0, 59)
            val campStart = LocalDateTime.of(date, LocalTime.of(hour, minute))
                .atZone(ZoneId.systemDefault())

            // Remind 1 hour before camp start (or in 3 seconds if camp is already starting/today for immediate confirmation)
            val nowMillis = System.currentTimeMillis()
            val candidateMillis = campStart.minusHours(1).toInstant().toEpochMilli()
            val triggerMillis = if (candidateMillis > nowMillis) candidateMillis else nowMillis + 2500L

            val intent = Intent(appContext, RuralNotificationReceiver::class.java).apply {
                action = ACTION_VACCINATION_CAMP_REMINDER
                putExtra("camp_id", campId)
                putExtra("camp_title", campTitle)
                putExtra("vaccine_name", vaccineName)
                putExtra("venue", venue)
                putExtra("camp_date", campDateStr)
            }
            val requestCode = 90000 + (campId % 9000)
            val pendingIntent = PendingIntent.getBroadcast(
                appContext,
                requestCode,
                intent,
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
            )

            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
                alarmManager?.setAndAllowWhileIdle(
                    AlarmManager.RTC_WAKEUP,
                    triggerMillis,
                    pendingIntent
                )
            } else {
                alarmManager?.set(
                    AlarmManager.RTC_WAKEUP,
                    triggerMillis,
                    pendingIntent
                )
            }
            true
        } catch (_: Exception) {
            false
        }
    }

    /**
     * Fetch verified market prices from `/api/market-prices` and return the spoken announcement text.
     */
    fun fetchAndBuildMarketPriceSpeech(languageCode: String, districtId: Int? = null): Pair<String, Int> {
        val baseUrl = (prefs.getString(AppConfig.KEY_API_BASE_URL, AppConfig.DEFAULT_API_BASE_URL)
            ?: AppConfig.DEFAULT_API_BASE_URL).trimEnd('/')

        val query = if (districtId != null && districtId > 0) "?district_id=$districtId&limit=25" else "?limit=25"
        val urlStr = "$baseUrl/market-prices$query"
        var connection: HttpURLConnection? = null

        val itemsArray: JSONArray? = try {
            val url = URL(urlStr)
            connection = (url.openConnection() as HttpURLConnection).apply {
                requestMethod = "GET"
                connectTimeout = 8000
                readTimeout = 10000
                setRequestProperty("Accept", "application/json")
            }
            if (connection.responseCode in 200..299) {
                val body = BufferedReader(InputStreamReader(connection.inputStream, StandardCharsets.UTF_8)).use {
                    it.readText()
                }
                val json = JSONObject(body)
                json.optJSONObject("data")?.optJSONArray("items")
            } else {
                null
            }
        } catch (_: Exception) {
            null
        } finally {
            connection?.disconnect()
        }

        val count = itemsArray?.length() ?: 0
        val speech = buildSpokenMarketPriceScript(itemsArray, languageCode)
        return Pair(speech, count)
    }

    /**
     * Post a native notification to the user if permission is granted, preference is enabled,
     * and the deduplication key has not already been shown today.
     */
    fun dispatchNotificationIfPermitted(
        channelId: String,
        notificationId: Int,
        title: String,
        message: String,
        dedupKey: String? = null
    ): Boolean {
        if (!hasNotificationPermission()) {
            return false
        }

        if (dedupKey != null && dedupKey.isNotBlank()) {
            val lastShownDate = prefs.getString("dedup_$dedupKey", "")
            val today = LocalDate.now().toString()
            if (lastShownDate == today) {
                return false
            }
            prefs.edit().putString("dedup_$dedupKey", today).apply()
        }

        return try {
            val openIntent = Intent(appContext, MainActivity::class.java).apply {
                flags = Intent.FLAG_ACTIVITY_SINGLE_TOP or Intent.FLAG_ACTIVITY_CLEAR_TOP
            }
            val pendingIntent = PendingIntent.getActivity(
                appContext,
                notificationId,
                openIntent,
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
            )

            val notification = NotificationCompat.Builder(appContext, channelId)
                .setSmallIcon(R.mipmap.ic_launcher)
                .setContentTitle(title)
                .setContentText(message)
                .setStyle(NotificationCompat.BigTextStyle().bigText(message))
                .setAutoCancel(true)
                .setPriority(NotificationCompat.PRIORITY_HIGH)
                .setContentIntent(pendingIntent)
                .build()

            notificationManager?.notify(notificationId, notification)
            true
        } catch (_: Exception) {
            false
        }
    }

    fun saveNotificationPreferencesLocally(prefsJson: JSONObject) {
        prefs.edit().apply {
            if (prefsJson.has("rain_alerts")) {
                putBoolean(AppConfig.KEY_RAIN_ALERTS_ENABLED, prefsJson.optBoolean("rain_alerts", true))
            }
            if (prefsJson.has("lightning_alerts")) {
                putBoolean(AppConfig.KEY_LIGHTNING_ALERTS_ENABLED, prefsJson.optBoolean("lightning_alerts", true))
            }
            if (prefsJson.has("market_price_alerts")) {
                putBoolean(AppConfig.KEY_MARKET_ALERTS_ENABLED, prefsJson.optBoolean("market_price_alerts", true))
            }
            if (prefsJson.has("daily_spoken_market_prices")) {
                val dailyEnabled = prefsJson.optBoolean("daily_spoken_market_prices", true)
                putBoolean(AppConfig.KEY_DAILY_SPOKEN_PRICES_ENABLED, dailyEnabled)
            }
            if (prefsJson.has("scheme_deadline_alerts")) {
                putBoolean(AppConfig.KEY_SCHEME_ALERTS_ENABLED, prefsJson.optBoolean("scheme_deadline_alerts", true))
            }
            if (prefsJson.has("vaccination_camp_alerts")) {
                putBoolean(AppConfig.KEY_CAMP_ALERTS_ENABLED, prefsJson.optBoolean("vaccination_camp_alerts", true))
            }
            if (prefsJson.has("livestock_reminder_alerts")) {
                putBoolean(AppConfig.KEY_LIVESTOCK_REMINDER_ALERTS_ENABLED, prefsJson.optBoolean("livestock_reminder_alerts", true))
            }
            if (prefsJson.has("marketplace_status_alerts")) {
                putBoolean(AppConfig.KEY_MARKETPLACE_ALERTS_ENABLED, prefsJson.optBoolean("marketplace_status_alerts", true))
            }
        }.apply()

        if (isDailySpokenPricesEnabled()) {
            scheduleDaily630AmMarketPrices()
        } else {
            cancelDaily630AmMarketPrices()
        }
    }

    fun getLocalNotificationPreferencesJson(): JSONObject {
        return JSONObject().apply {
            put("rain_alerts", prefs.getBoolean(AppConfig.KEY_RAIN_ALERTS_ENABLED, true))
            put("lightning_alerts", prefs.getBoolean(AppConfig.KEY_LIGHTNING_ALERTS_ENABLED, true))
            put("market_price_alerts", prefs.getBoolean(AppConfig.KEY_MARKET_ALERTS_ENABLED, true))
            put("daily_spoken_market_prices", isDailySpokenPricesEnabled())
            put("scheme_deadline_alerts", prefs.getBoolean(AppConfig.KEY_SCHEME_ALERTS_ENABLED, true))
            put("vaccination_camp_alerts", prefs.getBoolean(AppConfig.KEY_CAMP_ALERTS_ENABLED, true))
            put("livestock_reminder_alerts", prefs.getBoolean(AppConfig.KEY_LIVESTOCK_REMINDER_ALERTS_ENABLED, true))
            put("marketplace_status_alerts", prefs.getBoolean(AppConfig.KEY_MARKETPLACE_ALERTS_ENABLED, true))
            put("next_daily_spoken_schedule", if (isDailySpokenPricesEnabled()) scheduleDaily630AmMarketPrices() else "")
        }
    }

    private fun hasNotificationPermission(): Boolean {
        return if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            ContextCompat.checkSelfPermission(
                appContext,
                Manifest.permission.POST_NOTIFICATIONS
            ) == PackageManager.PERMISSION_GRANTED
        } else {
            true
        }
    }
}
