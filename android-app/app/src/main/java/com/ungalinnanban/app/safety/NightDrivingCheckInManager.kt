package com.ungalinnanban.app.safety

import android.Manifest
import android.app.AlarmManager
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.content.pm.PackageManager
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.os.SystemClock
import android.speech.RecognitionListener
import android.speech.RecognizerIntent
import android.speech.SpeechRecognizer
import androidx.core.app.NotificationCompat
import androidx.core.content.ContextCompat
import com.ungalinnanban.app.MainActivity
import com.ungalinnanban.app.R
import com.ungalinnanban.app.config.AppConfig
import com.ungalinnanban.app.data.NightCheckInHistoryEntity
import com.ungalinnanban.app.data.UngalinNanbanDatabase
import com.ungalinnanban.app.service.DrivingLocationService
import org.json.JSONArray
import org.json.JSONObject
import java.time.Duration
import java.time.ZoneId
import java.time.ZonedDateTime
import java.time.format.DateTimeFormatter
import java.util.concurrent.Executors

/**
 * Phase 5 Night Driving Check-in, Drowsiness Reminder & Escalation Alarm Manager.
 *
 * Schedule & Policy Rules:
 * - Active Night Window: 11:00 PM (23:00) to 4:00 AM (04:00) in the device's local time zone.
 * - Configurable Interval: 15 minutes or 20 minutes (default 20 minutes).
 * - Runs ONLY when Driving Mode is active, the foreground location service is running,
 *   Night Driving Check-in is enabled, and local time is between 11:00 PM and 4:00 AM.
 * - 10-second response countdown with short hands-free SpeechRecognizer session (if permitted)
 *   plus large fallback response button when stopped.
 * - Escalates to native alarm audio + voice reminder if no response within 10 seconds,
 *   never overlapping TTS and alarm audio.
 */
class NightDrivingCheckInManager(
    context: Context,
    private val voiceWarningManager: VoiceWarningManager
) {

    enum class CheckInState {
        IDLE,
        SCHEDULED,
        COUNTDOWN_ACTIVE,
        ALARM_ESCALATED
    }

    companion object {
        const val ACTION_SCHEDULED_CHECKIN_TRIGGER =
            "com.ungalinnanban.app.action.NIGHT_CHECKIN_TRIGGER"
        const val ACTION_DRIVER_RESPONDED =
            "com.ungalinnanban.app.action.NIGHT_DRIVER_RESPONDED"
        const val ACTION_ACKNOWLEDGE_ALARM =
            "com.ungalinnanban.app.action.NIGHT_ACKNOWLEDGE_ALARM"

        private const val ALARM_REQUEST_CODE = 5001

        /**
         * Determine whether [dateTime] falls within the 11:00 PM (23:00) to 4:00 AM (04:00) night window.
         * - 23:00:00 to 23:59:59 -> true
         * - 00:00:00 to 03:59:59 -> true
         * - 04:00:00 to 22:59:59 -> false
         */
        fun isWithinNightWindow(dateTime: ZonedDateTime): Boolean {
            val hour = dateTime.hour
            return (hour >= AppConfig.NIGHT_WINDOW_START_HOUR || hour < AppConfig.NIGHT_WINDOW_END_HOUR)
        }

        /**
         * Calculate the next scheduled check-in timestamp from [now] for a given [intervalMinutes] (15 or 20).
         * - If currently inside the night window (11:00 PM - 4:00 AM):
         *   schedules `now + intervalMinutes` if that timestamp is still before 4:00 AM.
         *   If `now + intervalMinutes` reaches or crosses 4:00 AM, returns null for the current night window
         *   (or schedules for the next 11:00 PM window if Driving Mode stays active).
         * - If currently before 11:00 PM (e.g. 10:30 PM):
         *   schedules for 11:00 PM + intervalMinutes so night monitoring starts when crossing 11:00 PM.
         */
        fun computeNextCheckInTime(now: ZonedDateTime, intervalMinutes: Int): ZonedDateTime {
            val safeInterval = if (intervalMinutes == 15) 15 else 20

            if (isWithinNightWindow(now)) {
                val candidate = now.plusMinutes(safeInterval.toLong())
                if (isWithinNightWindow(candidate)) {
                    return candidate
                }
            }

            // Compute next 11:00 PM (23:00:00) in local device time zone
            var nextElevenPm = now.withHour(AppConfig.NIGHT_WINDOW_START_HOUR)
                .withMinute(0)
                .withSecond(0)
                .withNano(0)

            if (!nextElevenPm.isAfter(now)) {
                nextElevenPm = nextElevenPm.plusDays(1)
            }

            return nextElevenPm.plusMinutes(safeInterval.toLong())
        }
    }

    private val appContext = context.applicationContext
    private val prefs = appContext.getSharedPreferences(AppConfig.PREFS_NAME, Context.MODE_PRIVATE)
    private val dao = UngalinNanbanDatabase.getInstance(appContext).highwayHazardDao()
    private val alarmManager = appContext.getSystemService(Context.ALARM_SERVICE) as? AlarmManager
    private val notificationManager = appContext.getSystemService(NotificationManager::class.java)
    private val mainHandler = Handler(Looper.getMainLooper())
    private val dbExecutor = Executors.newSingleThreadExecutor()
    private val alarmPlayer = SafetyAlarmPlayer(appContext)

    private var speechRecognizer: SpeechRecognizer? = null
    private var timeChangeReceiverRegistered: Boolean = false

    @Volatile
    var currentState: CheckInState = CheckInState.IDLE
        private set

    @Volatile
    var countdownSecondsRemaining: Int = 0
        private set

    @Volatile
    var nextScheduledCheckInFormatted: String = ""
        private set

    @Volatile
    var activeCheckInHistoryId: Long = 0L
        private set

    @Volatile
    private var promptStartedElapsedMillis: Long = 0L

    @Volatile
    var lastCheckInStatusMessage: String = ""
        private set

    private val scheduledTriggerRunnable = Runnable {
        onScheduledCheckInFired(isManualTest = false)
    }

    private val countdownTickRunnable = object : Runnable {
        override fun run() {
            if (currentState != CheckInState.COUNTDOWN_ACTIVE) return

            if (countdownSecondsRemaining > 0) {
                countdownSecondsRemaining -= 1
                updateCheckInNotification()
                if (countdownSecondsRemaining > 0) {
                    mainHandler.postDelayed(this, 1000L)
                } else {
                    onResponseWindowExpired()
                }
            } else {
                onResponseWindowExpired()
            }
        }
    }

    private val timeChangeReceiver = object : BroadcastReceiver() {
        override fun onReceive(context: Context?, intent: Intent?) {
            val action = intent?.action ?: return
            if (action == Intent.ACTION_TIME_CHANGED ||
                action == Intent.ACTION_TIMEZONE_CHANGED
            ) {
                // Recalculate schedule when device clock or time zone changes
                if (DrivingLocationService.isRunning && currentState == CheckInState.SCHEDULED) {
                    scheduleNextCheckIn()
                }
            }
        }
    }

    init {
        createNightSafetyNotificationChannel()
    }

    fun isNightCheckInEnabled(): Boolean {
        return prefs.getBoolean(AppConfig.KEY_DROWSINESS_ALERTS, true)
    }

    fun setNightCheckInEnabled(enabled: Boolean) {
        prefs.edit().putBoolean(AppConfig.KEY_DROWSINESS_ALERTS, enabled).apply()
        if (!enabled) {
            cancelAllAndReset(recordCancelledIfActive = true)
        } else if (DrivingLocationService.isRunning) {
            scheduleNextCheckIn()
        }
    }

    fun getCheckInIntervalMinutes(): Int {
        val raw = prefs.getInt(
            AppConfig.KEY_NIGHT_CHECKIN_INTERVAL_MIN,
            AppConfig.DEFAULT_NIGHT_CHECKIN_INTERVAL_MINUTES
        )
        return if (raw == 15) 15 else 20
    }

    fun setCheckInIntervalMinutes(minutes: Int) {
        val valid = if (minutes == 15) 15 else 20
        prefs.edit().putInt(AppConfig.KEY_NIGHT_CHECKIN_INTERVAL_MIN, valid).apply()
        if (DrivingLocationService.isRunning && isNightCheckInEnabled() &&
            (currentState == CheckInState.IDLE || currentState == CheckInState.SCHEDULED)
        ) {
            scheduleNextCheckIn()
        }
    }

    /**
     * Called when Driving Mode starts in [DrivingLocationService].
     */
    @Synchronized
    fun onDrivingModeStarted() {
        registerTimeChangeReceiver()
        if (isNightCheckInEnabled()) {
            scheduleNextCheckIn()
        } else {
            currentState = CheckInState.IDLE
            nextScheduledCheckInFormatted = ""
        }
    }

    /**
     * Called when Driving Mode stops in [DrivingLocationService].
     * Cancels all pending check-ins, countdowns, alarms, and speech recognition.
     */
    @Synchronized
    fun onDrivingModeStopped() {
        unregisterTimeChangeReceiver()
        cancelAllAndReset(recordCancelledIfActive = true)
    }

    /**
     * Schedule the next check-in according to the local device time and configured interval (15 or 20 min).
     */
    @Synchronized
    fun scheduleNextCheckIn() {
        cancelScheduledTimersOnly()

        if (!DrivingLocationService.isRunning || !isNightCheckInEnabled()) {
            currentState = CheckInState.IDLE
            nextScheduledCheckInFormatted = ""
            return
        }

        val now = ZonedDateTime.now(ZoneId.systemDefault())
        val intervalMinutes = getCheckInIntervalMinutes()
        val nextTime = computeNextCheckInTime(now, intervalMinutes)
        val delayMillis = Duration.between(now, nextTime).toMillis().coerceAtLeast(1000L)

        val formatter = DateTimeFormatter.ofPattern("hh:mm a")
        nextScheduledCheckInFormatted = nextTime.format(formatter)
        currentState = CheckInState.SCHEDULED

        // Schedule both in-process handler and idle-aware AlarmManager wakeup
        mainHandler.postDelayed(scheduledTriggerRunnable, delayMillis)

        try {
            val triggerIntent = Intent(appContext, DrivingLocationService::class.java).apply {
                action = ACTION_SCHEDULED_CHECKIN_TRIGGER
            }
            val pendingIntent = PendingIntent.getService(
                appContext,
                ALARM_REQUEST_CODE,
                triggerIntent,
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
            )
            val triggerAtElapsed = SystemClock.elapsedRealtime() + delayMillis
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
                alarmManager?.setAndAllowWhileIdle(
                    AlarmManager.ELAPSED_REALTIME_WAKEUP,
                    triggerAtElapsed,
                    pendingIntent
                )
            } else {
                alarmManager?.set(
                    AlarmManager.ELAPSED_REALTIME_WAKEUP,
                    triggerAtElapsed,
                    pendingIntent
                )
            }
        } catch (_: Exception) {
        }
    }

    /**
     * Triggered when a scheduled check-in timer fires (or via a manual test trigger).
     */
    @Synchronized
    fun onScheduledCheckInFired(isManualTest: Boolean = false) {
        cancelScheduledTimersOnly()

        if (!isManualTest) {
            if (!DrivingLocationService.isRunning || !isNightCheckInEnabled()) {
                currentState = CheckInState.IDLE
                return
            }

            val now = ZonedDateTime.now(ZoneId.systemDefault())
            if (!isWithinNightWindow(now)) {
                // Outside 11:00 PM - 4:00 AM window (e.g., crossed 4:00 AM); schedule for next night window
                scheduleNextCheckIn()
                return
            }
        }

        if (currentState == CheckInState.COUNTDOWN_ACTIVE || currentState == CheckInState.ALARM_ESCALATED) {
            return
        }

        val requestedLang = prefs.getString(
            AppConfig.KEY_WARNING_LANGUAGE,
            prefs.getString(AppConfig.KEY_LANGUAGE, AppConfig.DEFAULT_LANGUAGE)
        ) ?: AppConfig.DEFAULT_LANGUAGE
        val effectiveLang = voiceWarningManager.resolveEffectiveLanguage(requestedLang)

        currentState = CheckInState.COUNTDOWN_ACTIVE
        countdownSecondsRemaining = AppConfig.NIGHT_CHECKIN_COUNTDOWN_SECONDS
        promptStartedElapsedMillis = SystemClock.elapsedRealtime()
        lastCheckInStatusMessage = if (effectiveLang == "ta") {
            "விழிப்புடன் இருக்கிறீர்களா? (10 விநாடிகள்)"
        } else {
            "Are you alert? (10 seconds to respond)"
        }

        // Insert initial check-in record in local Room database
        val startEpoch = System.currentTimeMillis()
        dbExecutor.execute {
            try {
                activeCheckInHistoryId = dao.insertNightCheckInHistory(
                    NightCheckInHistoryEntity(
                        timestampMillis = startEpoch,
                        responseStatus = "cancelled",
                        responseDurationMs = 0,
                        alarmTriggered = false,
                        alarmAcknowledged = false,
                        languageUsed = effectiveLang
                    )
                )
            } catch (_: Exception) {
            }
        }

        updateCheckInNotification()

        // Play the voice prompt first, then start the 10-second countdown & hands-free voice listener
        voiceWarningManager.speakNightCheckInPrompt(requestedLang) {
            if (currentState == CheckInState.COUNTDOWN_ACTIVE) {
                startShortVoiceRecognition(effectiveLang)
                mainHandler.removeCallbacks(countdownTickRunnable)
                mainHandler.postDelayed(countdownTickRunnable, 1000L)
            }
        }
    }

    /**
     * Called when the driver responds within the 10-second window (via voice or button).
     */
    @Synchronized
    fun onDriverResponded(source: String = "button") {
        if (currentState != CheckInState.COUNTDOWN_ACTIVE) {
            if (currentState == CheckInState.ALARM_ESCALATED) {
                onAlarmAcknowledged()
            }
            return
        }

        mainHandler.removeCallbacks(countdownTickRunnable)
        stopVoiceRecognition()
        voiceWarningManager.stopSpeech()
        dismissCheckInNotification()

        val durationMs = (SystemClock.elapsedRealtime() - promptStartedElapsedMillis)
            .coerceIn(100L, 15_000L)
            .toInt()
        val historyId = activeCheckInHistoryId

        dbExecutor.execute {
            try {
                if (historyId > 0L) {
                    dao.updateNightCheckInHistory(
                        checkInId = historyId,
                        responseStatus = "responded",
                        durationMs = durationMs,
                        alarmTriggered = false,
                        alarmAcknowledged = false
                    )
                }
            } catch (_: Exception) {
            }
        }

        lastCheckInStatusMessage = "Driver responded ($source)"
        activeCheckInHistoryId = 0L

        if (DrivingLocationService.isRunning && isNightCheckInEnabled()) {
            scheduleNextCheckIn()
        } else {
            currentState = CheckInState.IDLE
        }
    }

    /**
     * Called when the 10-second countdown expires without a driver response.
     */
    @Synchronized
    private fun onResponseWindowExpired() {
        if (currentState != CheckInState.COUNTDOWN_ACTIVE) return

        mainHandler.removeCallbacks(countdownTickRunnable)
        stopVoiceRecognition()

        currentState = CheckInState.ALARM_ESCALATED
        countdownSecondsRemaining = 0

        val requestedLang = prefs.getString(
            AppConfig.KEY_WARNING_LANGUAGE,
            prefs.getString(AppConfig.KEY_LANGUAGE, AppConfig.DEFAULT_LANGUAGE)
        ) ?: AppConfig.DEFAULT_LANGUAGE

        val historyId = activeCheckInHistoryId
        dbExecutor.execute {
            try {
                if (historyId > 0L) {
                    dao.updateNightCheckInHistory(
                        checkInId = historyId,
                        responseStatus = "missed",
                        durationMs = AppConfig.NIGHT_CHECKIN_COUNTDOWN_SECONDS * 1000,
                        alarmTriggered = true,
                        alarmAcknowledged = false
                    )
                }
            } catch (_: Exception) {
            }
        }

        lastCheckInStatusMessage = if (requestedLang == "ta") {
            "பதில் இல்லை! பாதுகாப்பான இடத்தில் வாகனத்தை நிறுத்தி ஓய்வெடுக்கவும்."
        } else {
            "No response! Please stop at a safe location and rest."
        }

        updateCheckInNotification()

        // Speak the escalation voice prompt first, then start the native alarm audio so they never overlap
        voiceWarningManager.speakNightEscalationPrompt(requestedLang) {
            if (currentState == CheckInState.ALARM_ESCALATED) {
                val alarmRes = alarmPlayer.startAlarm(durationLimitMs = 0L)
                if (alarmRes.audioRestrictedOrMuted) {
                    lastCheckInStatusMessage += " (${alarmRes.statusDetail})"
                    updateCheckInNotification()
                }
            }
        }
    }

    /**
     * Called when the driver acknowledges and stops the escalation alarm.
     */
    @Synchronized
    fun onAlarmAcknowledged() {
        alarmPlayer.stopAlarm()
        voiceWarningManager.stopSpeech()
        stopVoiceRecognition()
        dismissCheckInNotification()

        val historyId = activeCheckInHistoryId
        if (historyId > 0L) {
            dbExecutor.execute {
                try {
                    dao.updateNightCheckInHistory(
                        checkInId = historyId,
                        responseStatus = "alarm_acknowledged",
                        durationMs = AppConfig.NIGHT_CHECKIN_COUNTDOWN_SECONDS * 1000,
                        alarmTriggered = true,
                        alarmAcknowledged = true
                    )
                } catch (_: Exception) {
                }
            }
        }

        activeCheckInHistoryId = 0L
        lastCheckInStatusMessage = "Alarm acknowledged"

        if (DrivingLocationService.isRunning && isNightCheckInEnabled()) {
            scheduleNextCheckIn()
        } else {
            currentState = CheckInState.IDLE
        }
    }

    /**
     * Play a 3.5-second test of the native alarm sound from the Settings UI.
     */
    fun testAlarmSound(): JSONObject {
        val result = alarmPlayer.startAlarm(durationLimitMs = 3500L)
        return JSONObject().apply {
            put("started", result.started)
            put("audioRestrictedOrMuted", result.audioRestrictedOrMuted)
            put("statusDetail", result.statusDetail)
        }
    }

    fun stopTestAlarmSound() {
        alarmPlayer.stopAlarm()
    }

    /**
     * Return a JSON snapshot of Phase 5 Night Driving Check-in state and recent history.
     */
    fun getStatusJson(): JSONObject {
        val now = ZonedDateTime.now(ZoneId.systemDefault())
        val inNightWindow = isWithinNightWindow(now)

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

        return JSONObject().apply {
            put("enabled", isNightCheckInEnabled())
            put("intervalMinutes", getCheckInIntervalMinutes())
            put("withinNightWindowNow", inNightWindow)
            put("localTimeFormatted", now.format(DateTimeFormatter.ofPattern("hh:mm a")))
            put("state", currentState.name)
            put("countdownSeconds", countdownSecondsRemaining)
            put("nextScheduledCheckIn", nextScheduledCheckInFormatted)
            put("alarmPlaying", alarmPlayer.isAlarmPlaying)
            put("lastStatusMessage", lastCheckInStatusMessage)
            put("micPermissionGranted", hasRecordAudioPermission())
            put("history", historyArr)
        }
    }

    /**
     * Start a short hands-free speech recognition session during the 10-second response window.
     * Never records or retains audio files.
     */
    private fun startShortVoiceRecognition(languageCode: String) {
        if (!hasRecordAudioPermission()) return

        mainHandler.post {
            try {
                stopVoiceRecognition()
                if (!SpeechRecognizer.isRecognitionAvailable(appContext)) {
                    return@post
                }

                val recognizer = SpeechRecognizer.createSpeechRecognizer(appContext)
                speechRecognizer = recognizer

                recognizer.setRecognitionListener(object : RecognitionListener {
                    override fun onReadyForSpeech(params: Bundle?) {}
                    override fun onBeginningOfSpeech() {}
                    override fun onRmsChanged(rmsdB: Float) {}
                    override fun onBufferReceived(buffer: ByteArray?) {}
                    override fun onEndOfSpeech() {}
                    override fun onError(error: Int) {
                        stopVoiceRecognition()
                    }

                    override fun onResults(results: Bundle?) {
                        handleSpeechResults(results)
                    }

                    override fun onPartialResults(partialResults: Bundle?) {
                        handleSpeechResults(partialResults)
                    }

                    override fun onEvent(eventType: Int, params: Bundle?) {}
                })

                val recognizerIntent = Intent(RecognizerIntent.ACTION_RECOGNIZE_SPEECH).apply {
                    putExtra(
                        RecognizerIntent.EXTRA_LANGUAGE_MODEL,
                        RecognizerIntent.LANGUAGE_MODEL_FREE_FORM
                    )
                    putExtra(
                        RecognizerIntent.EXTRA_LANGUAGE,
                        if (languageCode == "ta") "ta-IN" else "en-IN"
                    )
                    putExtra(RecognizerIntent.EXTRA_PARTIAL_RESULTS, true)
                    putExtra(RecognizerIntent.EXTRA_MAX_RESULTS, 3)
                }

                recognizer.startListening(recognizerIntent)
            } catch (_: Exception) {
                stopVoiceRecognition()
            }
        }
    }

    private fun handleSpeechResults(bundle: Bundle?) {
        if (currentState != CheckInState.COUNTDOWN_ACTIVE || bundle == null) return
        val matches = bundle.getStringArrayList(SpeechRecognizer.RESULTS_RECOGNITION) ?: return
        if (matches.any { it.trim().isNotEmpty() }) {
            onDriverResponded(source = "voice")
        }
    }

    private fun stopVoiceRecognition() {
        mainHandler.post {
            try {
                speechRecognizer?.stopListening()
                speechRecognizer?.cancel()
                speechRecognizer?.destroy()
            } catch (_: Exception) {
            } finally {
                speechRecognizer = null
            }
        }
    }

    @Synchronized
    private fun cancelScheduledTimersOnly() {
        mainHandler.removeCallbacks(scheduledTriggerRunnable)
        try {
            val triggerIntent = Intent(appContext, DrivingLocationService::class.java).apply {
                action = ACTION_SCHEDULED_CHECKIN_TRIGGER
            }
            val pendingIntent = PendingIntent.getService(
                appContext,
                ALARM_REQUEST_CODE,
                triggerIntent,
                PendingIntent.FLAG_NO_CREATE or PendingIntent.FLAG_IMMUTABLE
            )
            if (pendingIntent != null) {
                alarmManager?.cancel(pendingIntent)
                pendingIntent.cancel()
            }
        } catch (_: Exception) {
        }
    }

    @Synchronized
    fun cancelAllAndReset(recordCancelledIfActive: Boolean) {
        cancelScheduledTimersOnly()
        mainHandler.removeCallbacks(countdownTickRunnable)
        stopVoiceRecognition()
        alarmPlayer.stopAlarm()
        dismissCheckInNotification()

        val historyId = activeCheckInHistoryId
        if (recordCancelledIfActive && historyId > 0L && currentState == CheckInState.COUNTDOWN_ACTIVE) {
            dbExecutor.execute {
                try {
                    dao.updateNightCheckInHistory(
                        checkInId = historyId,
                        responseStatus = "cancelled",
                        durationMs = 0,
                        alarmTriggered = false,
                        alarmAcknowledged = false
                    )
                } catch (_: Exception) {
                }
            }
        }

        activeCheckInHistoryId = 0L
        countdownSecondsRemaining = 0
        nextScheduledCheckInFormatted = ""
        currentState = CheckInState.IDLE
    }

    fun release() {
        unregisterTimeChangeReceiver()
        cancelAllAndReset(recordCancelledIfActive = false)
        dbExecutor.shutdownNow()
    }

    private fun hasRecordAudioPermission(): Boolean {
        return ContextCompat.checkSelfPermission(
            appContext,
            Manifest.permission.RECORD_AUDIO
        ) == PackageManager.PERMISSION_GRANTED
    }

    private fun registerTimeChangeReceiver() {
        if (timeChangeReceiverRegistered) return
        try {
            val filter = IntentFilter().apply {
                addAction(Intent.ACTION_TIME_CHANGED)
                addAction(Intent.ACTION_TIMEZONE_CHANGED)
            }
            appContext.registerReceiver(timeChangeReceiver, filter)
            timeChangeReceiverRegistered = true
        } catch (_: Exception) {
        }
    }

    private fun unregisterTimeChangeReceiver() {
        if (!timeChangeReceiverRegistered) return
        try {
            appContext.unregisterReceiver(timeChangeReceiver)
        } catch (_: Exception) {
        } finally {
            timeChangeReceiverRegistered = false
        }
    }

    private fun createNightSafetyNotificationChannel() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            val channel = NotificationChannel(
                AppConfig.NIGHT_SAFETY_NOTIFICATION_CHANNEL_ID,
                "Ungalin Nanban Night Driving Check-in",
                NotificationManager.IMPORTANCE_HIGH
            ).apply {
                description = "High-priority night driving check-in prompts and escalation safety alerts."
                setShowBadge(true)
            }
            notificationManager?.createNotificationChannel(channel)
        }
    }

    private fun updateCheckInNotification() {
        if (currentState != CheckInState.COUNTDOWN_ACTIVE && currentState != CheckInState.ALARM_ESCALATED) {
            return
        }

        try {
            val openAppIntent = Intent(appContext, MainActivity::class.java).apply {
                flags = Intent.FLAG_ACTIVITY_SINGLE_TOP or Intent.FLAG_ACTIVITY_CLEAR_TOP
            }
            val contentPendingIntent = PendingIntent.getActivity(
                appContext,
                20,
                openAppIntent,
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
            )

            val isEscalated = (currentState == CheckInState.ALARM_ESCALATED)
            val actionIntent = Intent(appContext, DrivingLocationService::class.java).apply {
                action = if (isEscalated) ACTION_ACKNOWLEDGE_ALARM else ACTION_DRIVER_RESPONDED
            }
            val actionPendingIntent = PendingIntent.getService(
                appContext,
                21,
                actionIntent,
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
            )

            val title = if (isEscalated) {
                "Ungalin Nanban — Safety Alarm (வாகனத்தை நிறுத்தி ஓய்வெடுக்கவும்)"
            } else {
                "Ungalin Nanban — Night Driving Check-in (${countdownSecondsRemaining}s)"
            }

            val body = if (isEscalated) {
                "You did not respond. Please stop at a safe location and rest."
            } else {
                "Are you alert? Respond by voice or tap 'I'm Awake' when safe. (${countdownSecondsRemaining}s)"
            }

            val actionLabel = if (isEscalated) {
                "Acknowledge & Stop Alarm"
            } else {
                "I'm Awake / விழிப்புடன் உள்ளேன்"
            }

            val notification = NotificationCompat.Builder(appContext, AppConfig.NIGHT_SAFETY_NOTIFICATION_CHANNEL_ID)
                .setSmallIcon(R.mipmap.ic_launcher)
                .setContentTitle(title)
                .setContentText(body)
                .setOngoing(true)
                .setOnlyAlertOnce(true)
                .setCategory(NotificationCompat.CATEGORY_ALARM)
                .setPriority(NotificationCompat.PRIORITY_HIGH)
                .setContentIntent(contentPendingIntent)
                .addAction(
                    android.R.drawable.ic_lock_idle_alarm,
                    actionLabel,
                    actionPendingIntent
                )
                .build()

            notificationManager?.notify(AppConfig.NIGHT_SAFETY_NOTIFICATION_ID, notification)
        } catch (_: Exception) {
        }
    }

    private fun dismissCheckInNotification() {
        try {
            notificationManager?.cancel(AppConfig.NIGHT_SAFETY_NOTIFICATION_ID)
        } catch (_: Exception) {
        }
    }
}
