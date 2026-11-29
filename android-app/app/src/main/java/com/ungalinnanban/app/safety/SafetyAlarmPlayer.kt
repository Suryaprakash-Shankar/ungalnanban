package com.ungalinnanban.app.safety

import android.content.Context
import android.media.AudioAttributes
import android.media.AudioManager
import android.media.MediaPlayer
import android.media.RingtoneManager
import android.media.ToneGenerator
import android.os.Handler
import android.os.Looper

/**
 * Native Android Escalation Alarm Audio Player for Phase 5 Night Driving Safety.
 *
 * Security & Policy Compliance:
 * - Uses [AudioAttributes.USAGE_ALARM] without forcing device volume to maximum.
 * - Never attempts to bypass Do Not Disturb (DND) or system silent mode restrictions.
 * - Detects when the alarm stream is muted or restricted so the caller can show a visible notification
 *   and log the audio restriction.
 */
class SafetyAlarmPlayer(context: Context) {

    data class AlarmStartResult(
        val started: Boolean,
        val audioRestrictedOrMuted: Boolean,
        val statusDetail: String
    )

    private val appContext = context.applicationContext
    private val audioManager = appContext.getSystemService(Context.AUDIO_SERVICE) as? AudioManager
    private val mainHandler = Handler(Looper.getMainLooper())

    private var mediaPlayer: MediaPlayer? = null
    private var toneGenerator: ToneGenerator? = null

    @Volatile
    var isAlarmPlaying: Boolean = false
        private set

    private val tonePulseRunnable = object : Runnable {
        override fun run() {
            if (!isAlarmPlaying) return
            try {
                toneGenerator?.startTone(ToneGenerator.TONE_CDMA_ALERT_CALL_GUARD, 800)
            } catch (_: Exception) {
            }
            mainHandler.postDelayed(this, 1400L)
        }
    }

    /**
     * Start the escalation alarm sound.
     *
     * @param durationLimitMs Optional auto-stop timeout (e.g., 3500ms for a Settings test alarm, or 0 for continuous until acknowledged).
     */
    @Synchronized
    fun startAlarm(durationLimitMs: Long = 0L): AlarmStartResult {
        stopAlarm()

        val alarmVolume = try {
            audioManager?.getStreamVolume(AudioManager.STREAM_ALARM) ?: 0
        } catch (_: Exception) {
            0
        }

        val isMuted = (alarmVolume <= 0)

        try {
            val alarmUri = RingtoneManager.getDefaultUri(RingtoneManager.TYPE_ALARM)
                ?: RingtoneManager.getDefaultUri(RingtoneManager.TYPE_NOTIFICATION)

            if (alarmUri != null) {
                val mp = MediaPlayer()
                mp.setAudioAttributes(
                    AudioAttributes.Builder()
                        .setUsage(AudioAttributes.USAGE_ALARM)
                        .setContentType(AudioAttributes.CONTENT_TYPE_SONIFICATION)
                        .build()
                )
                mp.setDataSource(appContext, alarmUri)
                mp.isLooping = true
                mp.prepare()
                mp.start()
                mediaPlayer = mp
                isAlarmPlaying = true

                if (durationLimitMs > 0L) {
                    mainHandler.postDelayed({ stopAlarm() }, durationLimitMs)
                }

                return AlarmStartResult(
                    started = true,
                    audioRestrictedOrMuted = isMuted,
                    statusDetail = if (isMuted) "Alarm started, but device alarm volume is muted" else "Alarm playing"
                )
            }
        } catch (_: Exception) {
            // Fall back to ToneGenerator below
        }

        return try {
            toneGenerator = ToneGenerator(AudioManager.STREAM_ALARM, 85)
            isAlarmPlaying = true
            mainHandler.post(tonePulseRunnable)

            if (durationLimitMs > 0L) {
                mainHandler.postDelayed({ stopAlarm() }, durationLimitMs)
            }

            AlarmStartResult(
                started = true,
                audioRestrictedOrMuted = isMuted,
                statusDetail = if (isMuted) "Tone alarm started, but device alarm volume is muted" else "Tone alarm playing"
            )
        } catch (e: Exception) {
            isAlarmPlaying = false
            AlarmStartResult(
                started = false,
                audioRestrictedOrMuted = true,
                statusDetail = "Alarm blocked by device audio restrictions"
            )
        }
    }

    @Synchronized
    fun stopAlarm() {
        isAlarmPlaying = false
        mainHandler.removeCallbacks(tonePulseRunnable)

        try {
            mediaPlayer?.let {
                if (it.isPlaying) {
                    it.stop()
                }
                it.release()
            }
        } catch (_: Exception) {
        } finally {
            mediaPlayer = null
        }

        try {
            toneGenerator?.release()
        } catch (_: Exception) {
        } finally {
            toneGenerator = null
        }
    }
}
