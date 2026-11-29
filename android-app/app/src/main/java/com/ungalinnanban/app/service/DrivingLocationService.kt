package com.ungalinnanban.app.service

import android.Manifest
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.content.pm.ServiceInfo
import android.location.Location
import android.location.LocationListener
import android.location.LocationManager
import android.os.Build
import android.os.Bundle
import android.os.IBinder
import android.os.Looper
import androidx.core.app.NotificationCompat
import androidx.core.content.ContextCompat
import com.ungalinnanban.app.MainActivity
import com.ungalinnanban.app.R
import com.ungalinnanban.app.config.AppConfig
import com.ungalinnanban.app.data.HazardAlertHistoryEntity
import com.ungalinnanban.app.data.HazardRepository
import com.ungalinnanban.app.data.HighwayHazardEntity
import com.ungalinnanban.app.safety.HazardProximityEngine
import com.ungalinnanban.app.safety.NightDrivingCheckInManager
import com.ungalinnanban.app.safety.VoiceWarningManager
import org.json.JSONObject
import java.lang.ref.WeakReference
import java.util.concurrent.Executors
import kotlin.math.roundToInt

/**
 * Native Kotlin Foreground Location Service for Highway Driving Mode (Phase 4 & Phase 5).
 *
 * Responsibilities:
 * - Runs with a persistent foreground notification (including a "Stop Driving Mode" action).
 * - Monitors real hardware GPS location updates even when the screen is off.
 * - Adapts location request displacement when the vehicle is stationary to conserve battery.
 * - Evaluates offline Room highway hazards via [HazardProximityEngine].
 * - Speaks Tamil or English voice alerts via [VoiceWarningManager] and logs history in Room.
 * - Integrates [NightDrivingCheckInManager] for 11:00 PM - 4:00 AM Night Driving Check-ins,
 *   10-second response countdown, hands-free voice response, and escalation alarm.
 * - Immediately stops tracking, cancels check-ins, and removes notifications when Driving Mode stops.
 */
class DrivingLocationService : Service(), LocationListener {

    companion object {
        const val ACTION_START_DRIVING_MODE = "com.ungalinnanban.app.action.START_DRIVING_MODE"
        const val ACTION_STOP_DRIVING_MODE = "com.ungalinnanban.app.action.STOP_DRIVING_MODE"
        const val ACTION_RELOAD_HAZARDS = "com.ungalinnanban.app.action.RELOAD_HAZARDS"
        const val ACTION_REFRESH_NIGHT_SETTINGS = "com.ungalinnanban.app.action.REFRESH_NIGHT_SETTINGS"
        const val ACTION_MANUAL_TEST_CHECKIN = "com.ungalinnanban.app.action.MANUAL_TEST_CHECKIN"

        private const val MOVING_INTERVAL_MS = 3000L
        private const val MOVING_MIN_DISTANCE_M = 5f
        private const val STATIONARY_INTERVAL_MS = 8000L
        private const val STATIONARY_MIN_DISTANCE_M = 15f
        private const val STATIONARY_THRESHOLD_MS = 60_000L

        @Volatile
        var isRunning: Boolean = false
            private set

        @Volatile
        var gpsStatus: String = "Idle"
            private set

        @Volatile
        var currentSpeedKmh: Float = 0f
            private set

        @Volatile
        var currentAccuracyMeters: Float = 0f
            private set

        @Volatile
        var lastTriggeredHazardTitle: String = ""
            private set

        @Volatile
        var lastTriggeredDistanceMeters: Int = 0
            private set

        @Volatile
        var lastTriggeredMessage: String = ""
            private set

        @Volatile
        var lastLocationTimestampMillis: Long = 0L
            private set

        @Volatile
        private var activeServiceRef: WeakReference<DrivingLocationService>? = null

        fun getActiveNightCheckInStatus(): JSONObject? {
            return activeServiceRef?.get()?.nightCheckInManager?.getStatusJson()
        }
    }

    private lateinit var locationManager: LocationManager
    private lateinit var hazardRepository: HazardRepository
    private lateinit var proximityEngine: HazardProximityEngine
    private lateinit var voiceWarningManager: VoiceWarningManager
    private lateinit var nightCheckInManager: NightDrivingCheckInManager

    private val backgroundExecutor = Executors.newSingleThreadExecutor()

    @Volatile
    private var cachedHazards: List<HighwayHazardEntity> = emptyList()

    private var isStationaryMode: Boolean = false
    private var stationarySinceMillis: Long = 0L

    override fun onCreate() {
        super.onCreate()
        activeServiceRef = WeakReference(this)
        locationManager = getSystemService(Context.LOCATION_SERVICE) as LocationManager
        hazardRepository = HazardRepository(applicationContext)
        proximityEngine = HazardProximityEngine()
        voiceWarningManager = VoiceWarningManager(applicationContext)
        nightCheckInManager = NightDrivingCheckInManager(applicationContext, voiceWarningManager)
        createNotificationChannel()
    }

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        val action = intent?.action ?: ACTION_START_DRIVING_MODE

        when (action) {
            ACTION_STOP_DRIVING_MODE -> {
                stopDrivingModeInternal()
                return START_NOT_STICKY
            }
            ACTION_RELOAD_HAZARDS -> {
                loadLocalHazardsAsync()
                return START_STICKY
            }
            ACTION_REFRESH_NIGHT_SETTINGS -> {
                if (isRunning) {
                    if (nightCheckInManager.isNightCheckInEnabled()) {
                        nightCheckInManager.scheduleNextCheckIn()
                    } else {
                        nightCheckInManager.cancelAllAndReset(recordCancelledIfActive = true)
                    }
                }
                return START_STICKY
            }
            NightDrivingCheckInManager.ACTION_SCHEDULED_CHECKIN_TRIGGER -> {
                if (isRunning) {
                    nightCheckInManager.onScheduledCheckInFired(isManualTest = false)
                }
                return START_STICKY
            }
            ACTION_MANUAL_TEST_CHECKIN -> {
                if (isRunning) {
                    nightCheckInManager.onScheduledCheckInFired(isManualTest = true)
                }
                return START_STICKY
            }
            NightDrivingCheckInManager.ACTION_DRIVER_RESPONDED -> {
                nightCheckInManager.onDriverResponded(source = "button")
                return START_STICKY
            }
            NightDrivingCheckInManager.ACTION_ACKNOWLEDGE_ALARM -> {
                nightCheckInManager.onAlarmAcknowledged()
                return START_STICKY
            }
            ACTION_START_DRIVING_MODE -> {
                startDrivingModeInternal()
                return START_STICKY
            }
        }

        return START_NOT_STICKY
    }

    private fun startDrivingModeInternal() {
        if (!hasLocationPermission()) {
            gpsStatus = "Permission Denied"
            isRunning = false
            stopSelf()
            return
        }

        isRunning = true
        gpsStatus = if (isGpsProviderEnabled()) "GPS Active — Waiting for fix" else "GPS Disabled"
        proximityEngine.resetSession()

        val notification = buildDrivingNotification(
            statusText = "$gpsStatus • Speed: ${currentSpeedKmh.roundToInt()} km/h"
        )

        try {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                startForeground(
                    AppConfig.DRIVING_NOTIFICATION_ID,
                    notification,
                    ServiceInfo.FOREGROUND_SERVICE_TYPE_LOCATION
                )
            } else {
                startForeground(AppConfig.DRIVING_NOTIFICATION_ID, notification)
            }
        } catch (e: Exception) {
            gpsStatus = "Foreground Service Restricted"
            isRunning = false
            stopSelf()
            return
        }

        loadLocalHazardsAsync()
        registerLocationUpdates(stationary = false)
        nightCheckInManager.onDrivingModeStarted()
    }

    private fun loadLocalHazardsAsync() {
        backgroundExecutor.execute {
            cachedHazards = hazardRepository.getLocalActiveHazards()
            if (cachedHazards.isEmpty()) {
                hazardRepository.synchronizeActiveHazards(null)
                cachedHazards = hazardRepository.getLocalActiveHazards()
            }
        }
    }

    private fun registerLocationUpdates(stationary: Boolean) {
        if (!hasLocationPermission()) {
            stopDrivingModeInternal()
            return
        }

        try {
            locationManager.removeUpdates(this)

            val interval = if (stationary) STATIONARY_INTERVAL_MS else MOVING_INTERVAL_MS
            val minDistance = if (stationary) STATIONARY_MIN_DISTANCE_M else MOVING_MIN_DISTANCE_M
            isStationaryMode = stationary

            var providerRegistered = false
            if (locationManager.isProviderEnabled(LocationManager.GPS_PROVIDER)) {
                locationManager.requestLocationUpdates(
                    LocationManager.GPS_PROVIDER,
                    interval,
                    minDistance,
                    this,
                    Looper.getMainLooper()
                )
                providerRegistered = true
            }

            if (locationManager.isProviderEnabled(LocationManager.NETWORK_PROVIDER)) {
                locationManager.requestLocationUpdates(
                    LocationManager.NETWORK_PROVIDER,
                    interval * 2,
                    minDistance * 2,
                    this,
                    Looper.getMainLooper()
                )
                providerRegistered = true
            }

            gpsStatus = if (providerRegistered) {
                "GPS Tracking Active"
            } else {
                "GPS Disabled — Driving cannot be monitored until GPS is enabled"
            }
            updateNotification()
        } catch (se: SecurityException) {
            gpsStatus = "Location Permission Revoked"
            stopDrivingModeInternal()
        } catch (e: Exception) {
            gpsStatus = "Location Service Unavailable"
            updateNotification()
        }
    }

    override fun onLocationChanged(location: Location) {
        if (!isRunning) return

        val now = System.currentTimeMillis()
        lastLocationTimestampMillis = now

        val speedMps = if (location.hasSpeed()) location.speed else 0f
        currentSpeedKmh = (speedMps * 3.6f).coerceAtLeast(0f)
        currentAccuracyMeters = if (location.hasAccuracy()) location.accuracy else 0f
        gpsStatus = "GPS Locked (±${currentAccuracyMeters.roundToInt()}m)"

        if (speedMps < 0.8f) {
            if (stationarySinceMillis == 0L) {
                stationarySinceMillis = now
            } else if (!isStationaryMode && (now - stationarySinceMillis) >= STATIONARY_THRESHOLD_MS) {
                registerLocationUpdates(stationary = true)
            }
        } else {
            stationarySinceMillis = 0L
            if (isStationaryMode) {
                registerLocationUpdates(stationary = false)
            }
        }

        updateNotification()

        val lat = location.latitude
        val lon = location.longitude
        val bearing = if (location.hasBearing()) location.bearing else null
        val accuracy = currentAccuracyMeters

        backgroundExecutor.execute {
            val hazards = cachedHazards
            if (hazards.isEmpty()) return@execute

            val triggeredList = proximityEngine.evaluateLocation(
                currentLat = lat,
                currentLon = lon,
                speedMps = speedMps,
                gpsBearingDegrees = bearing,
                accuracyMeters = accuracy,
                hazards = hazards,
                nowMillis = now
            )

            if (triggeredList.isEmpty()) return@execute

            val prefs = getSharedPreferences(AppConfig.PREFS_NAME, Context.MODE_PRIVATE)
            val voiceEnabled = prefs.getBoolean(AppConfig.KEY_VOICE_ALERTS, true)
            val warningLang = prefs.getString(
                AppConfig.KEY_WARNING_LANGUAGE,
                prefs.getString(AppConfig.KEY_LANGUAGE, AppConfig.DEFAULT_LANGUAGE)
            ) ?: AppConfig.DEFAULT_LANGUAGE

            for (alert in triggeredList) {
                val (effectiveLang, messageText) = voiceWarningManager.buildWarningMessage(
                    hazardType = alert.hazard.hazardType,
                    approachDirection = alert.approachDirection,
                    requestedLanguage = warningLang
                )

                lastTriggeredHazardTitle = alert.hazard.title
                lastTriggeredDistanceMeters = alert.distanceMeters
                lastTriggeredMessage = messageText

                if (voiceEnabled) {
                    voiceWarningManager.enqueueWarning(
                        text = messageText,
                        languageCode = effectiveLang,
                        priorityRank = alert.priorityRank
                    )
                }

                hazardRepository.recordAlertHistory(
                    HazardAlertHistoryEntity(
                        hazardId = alert.hazard.hazardId,
                        hazardType = alert.hazard.hazardType,
                        distanceWhenTriggered = alert.distanceMeters,
                        alertTimestamp = now,
                        alertLanguage = effectiveLang,
                        alertStatus = if (voiceEnabled) "spoken" else "silent_visual"
                    )
                )
            }
        }
    }

    override fun onProviderEnabled(provider: String) {
        if (provider == LocationManager.GPS_PROVIDER) {
            gpsStatus = "GPS Enabled"
            if (isRunning) {
                registerLocationUpdates(stationary = isStationaryMode)
            }
        }
    }

    override fun onProviderDisabled(provider: String) {
        if (provider == LocationManager.GPS_PROVIDER) {
            gpsStatus = "GPS Disabled — Driving cannot be monitored until GPS is enabled"
            currentSpeedKmh = 0f
            updateNotification()
        }
    }

    @Deprecated("Deprecated in Android API")
    override fun onStatusChanged(provider: String?, status: Int, extras: Bundle?) {
    }

    private fun stopDrivingModeInternal() {
        isRunning = false
        gpsStatus = "Stopped"
        currentSpeedKmh = 0f
        currentAccuracyMeters = 0f

        try {
            nightCheckInManager.onDrivingModeStopped()
        } catch (_: Exception) {
        }

        try {
            locationManager.removeUpdates(this)
        } catch (_: Exception) {
        }

        try {
            voiceWarningManager.stopSpeech()
        } catch (_: Exception) {
        }

        try {
            stopForeground(STOP_FOREGROUND_REMOVE)
        } catch (_: Exception) {
        }

        stopSelf()
    }

    override fun onDestroy() {
        isRunning = false
        activeServiceRef = null
        try {
            nightCheckInManager.release()
        } catch (_: Exception) {
        }
        try {
            locationManager.removeUpdates(this)
        } catch (_: Exception) {
        }
        try {
            voiceWarningManager.shutdown()
        } catch (_: Exception) {
        }
        backgroundExecutor.shutdownNow()
        super.onDestroy()
    }

    override fun onBind(intent: Intent?): IBinder? = null

    private fun hasLocationPermission(): Boolean {
        val fine = ContextCompat.checkSelfPermission(
            this,
            Manifest.permission.ACCESS_FINE_LOCATION
        ) == PackageManager.PERMISSION_GRANTED
        val coarse = ContextCompat.checkSelfPermission(
            this,
            Manifest.permission.ACCESS_COARSE_LOCATION
        ) == PackageManager.PERMISSION_GRANTED
        return fine || coarse
    }

    private fun isGpsProviderEnabled(): Boolean {
        return try {
            locationManager.isProviderEnabled(LocationManager.GPS_PROVIDER)
        } catch (_: Exception) {
            false
        }
    }

    private fun createNotificationChannel() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            val channel = NotificationChannel(
                AppConfig.DRIVING_NOTIFICATION_CHANNEL_ID,
                "Ungalin Nanban Driving Mode",
                NotificationManager.IMPORTANCE_LOW
            ).apply {
                description = "Persistent GPS status and highway hazard alert service while Driving Mode is active."
                setShowBadge(false)
            }
            val manager = getSystemService(NotificationManager::class.java)
            manager?.createNotificationChannel(channel)
        }
    }

    private fun buildDrivingNotification(statusText: String): Notification {
        val openAppIntent = Intent(this, MainActivity::class.java).apply {
            flags = Intent.FLAG_ACTIVITY_SINGLE_TOP or Intent.FLAG_ACTIVITY_CLEAR_TOP
        }
        val contentPendingIntent = PendingIntent.getActivity(
            this,
            0,
            openAppIntent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )

        val stopServiceIntent = Intent(this, DrivingLocationService::class.java).apply {
            action = ACTION_STOP_DRIVING_MODE
        }
        val stopPendingIntent = PendingIntent.getService(
            this,
            1,
            stopServiceIntent,
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )

        return NotificationCompat.Builder(this, AppConfig.DRIVING_NOTIFICATION_CHANNEL_ID)
            .setSmallIcon(R.mipmap.ic_launcher)
            .setContentTitle("Ungalin Nanban — Driving Mode Active")
            .setContentText(statusText)
            .setOngoing(true)
            .setOnlyAlertOnce(true)
            .setCategory(NotificationCompat.CATEGORY_SERVICE)
            .setPriority(NotificationCompat.PRIORITY_LOW)
            .setContentIntent(contentPendingIntent)
            .addAction(
                android.R.drawable.ic_media_pause,
                "Stop Driving Mode",
                stopPendingIntent
            )
            .build()
    }

    private fun updateNotification() {
        if (!isRunning) return
        try {
            val manager = getSystemService(NotificationManager::class.java)
            val statusText = "$gpsStatus • ${currentSpeedKmh.roundToInt()} km/h • Hazards: ${cachedHazards.size}"
            manager?.notify(AppConfig.DRIVING_NOTIFICATION_ID, buildDrivingNotification(statusText))
        } catch (_: Exception) {
        }
    }
}
