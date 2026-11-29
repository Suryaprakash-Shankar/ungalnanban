package com.ungalinnanban.app.safety

import android.content.Context
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.speech.tts.TextToSpeech
import android.speech.tts.UtteranceProgressListener
import java.util.Locale
import java.util.PriorityQueue
import java.util.UUID
import java.util.concurrent.ConcurrentHashMap

/**
 * Native Android TextToSpeech manager for Tamil and English Highway Safety Warnings
 * and Phase 5 Night Driving Check-in / Escalation Prompts.
 *
 * Features:
 * - Checks Tamil (`ta-IN`) and English (`en-IN` / `en-US`) TTS availability.
 * - Falls back to English TTS if a device does not have a Tamil voice pack installed.
 * - Uses a priority speech queue so critical alerts are spoken first and messages never overlap.
 * - Supports utterance completion callbacks so alarm audio or voice recognition never overlaps TTS.
 * - Immediately stops speaking when Driving Mode stops.
 */
class VoiceWarningManager(context: Context) : TextToSpeech.OnInitListener {

    data class SpeechQueueItem(
        val id: String,
        val text: String,
        val languageCode: String,
        val priorityRank: Int,
        val onComplete: (() -> Unit)? = null,
        val createdAtMillis: Long = System.currentTimeMillis()
    ) : Comparable<SpeechQueueItem> {
        override fun compareTo(other: SpeechQueueItem): Int {
            val priorityCmp = other.priorityRank.compareTo(this.priorityRank)
            return if (priorityCmp != 0) priorityCmp else this.createdAtMillis.compareTo(other.createdAtMillis)
        }
    }

    companion object {
        const val NIGHT_CHECKIN_PROMPT_TA =
            "அண்ணா, விழிப்புடன் இருக்கிறீர்களா? தயவுசெய்து கவனமாக வாகனம் ஓட்டுங்கள்."
        const val NIGHT_CHECKIN_PROMPT_EN =
            "Driver, are you alert? Please stay focused and drive safely."

        const val NIGHT_ESCALATION_PROMPT_TA =
            "அண்ணா, நீங்கள் பதிலளிக்கவில்லை. தயவுசெய்து பாதுகாப்பான இடத்தில் வாகனத்தை நிறுத்தி ஓய்வெடுக்கவும்."
        const val NIGHT_ESCALATION_PROMPT_EN =
            "You did not respond. Please stop at a safe location and rest."
    }

    private val appContext = context.applicationContext
    private val mainHandler = Handler(Looper.getMainLooper())
    private var tts: TextToSpeech? = null

    @Volatile
    var isInitialized: Boolean = false
        private set

    @Volatile
    var isTamilVoiceAvailable: Boolean = false
        private set

    @Volatile
    var isEnglishVoiceAvailable: Boolean = false
        private set

    @Volatile
    private var isSpeakingNow: Boolean = false

    private val tamilLocale = Locale("ta", "IN")
    private val englishIndiaLocale = Locale("en", "IN")

    private val speechQueue = PriorityQueue<SpeechQueueItem>()
    private val completionCallbacks = ConcurrentHashMap<String, () -> Unit>()

    init {
        try {
            tts = TextToSpeech(appContext, this)
        } catch (_: Exception) {
            isInitialized = false
        }
    }

    override fun onInit(status: Int) {
        if (status != TextToSpeech.SUCCESS) {
            isInitialized = false
            return
        }

        val engine = tts ?: return
        isInitialized = true

        val taResult = engine.isLanguageAvailable(tamilLocale)
        isTamilVoiceAvailable = (taResult >= TextToSpeech.LANG_AVAILABLE)

        val enResult = engine.isLanguageAvailable(englishIndiaLocale)
        isEnglishVoiceAvailable = (enResult >= TextToSpeech.LANG_AVAILABLE ||
            engine.isLanguageAvailable(Locale.US) >= TextToSpeech.LANG_AVAILABLE)

        engine.setSpeechRate(0.96f)

        engine.setOnUtteranceProgressListener(object : UtteranceProgressListener() {
            override fun onStart(utteranceId: String?) {
                isSpeakingNow = true
            }

            override fun onDone(utteranceId: String?) {
                isSpeakingNow = false
                if (utteranceId != null) {
                    val cb = completionCallbacks.remove(utteranceId)
                    if (cb != null) {
                        mainHandler.post { cb.invoke() }
                    }
                }
                playNextInQueue()
            }

            @Deprecated("Deprecated in Java")
            override fun onError(utteranceId: String?) {
                isSpeakingNow = false
                if (utteranceId != null) {
                    val cb = completionCallbacks.remove(utteranceId)
                    if (cb != null) {
                        mainHandler.post { cb.invoke() }
                    }
                }
                playNextInQueue()
            }
        })

        playNextInQueue()
    }

    fun resolveEffectiveLanguage(requestedLanguage: String): String {
        return if (requestedLanguage == "ta" && (!isInitialized || isTamilVoiceAvailable)) {
            "ta"
        } else {
            "en"
        }
    }

    /**
     * Build the appropriate Tamil or English spoken warning for a triggered hazard.
     */
    fun buildWarningMessage(
        hazardType: String,
        approachDirection: HazardProximityEngine.ApproachDirection,
        requestedLanguage: String
    ): Pair<String, String> {
        val effectiveLang = resolveEffectiveLanguage(requestedLanguage)
        val isAheadConfirmed = (approachDirection == HazardProximityEngine.ApproachDirection.AHEAD)

        val text = if (effectiveLang == "ta") {
            val prefix = if (isAheadConfirmed) "முன்னால்" else "அருகில்"
            when (hazardType.lowercase()) {
                "dangerous_curve" -> "$prefix ஒரு ஆபத்தான வளைவு உள்ளது. கவனமாக செல்லுங்கள்."
                "tollgate" -> "$prefix சுங்கச்சாவடி உள்ளது."
                "accident_blackspot" -> "$prefix விபத்து அதிகம் நடைபெறும் பகுதி உள்ளது. கவனமாக செல்லுங்கள்."
                "road_construction" -> "$prefix சாலைப் பணி நடைபெறுகிறது."
                "pothole" -> "$prefix சாலையில் பள்ளம் உள்ளது. கவனமாக செல்லுங்கள்."
                "flooded_road" -> "$prefix வெள்ளம் சூழ்ந்த சாலை உள்ளது. கவனமாக செல்லுங்கள்."
                "speed_breaker" -> "$prefix வேகத்தடை உள்ளது. வேகத்தைக் குறைக்கவும்."
                else -> "$prefix சாலை அபாயம் உள்ளது. கவனமாக செல்லுங்கள்."
            }
        } else {
            val posWord = if (isAheadConfirmed) "ahead" else "nearby"
            when (hazardType.lowercase()) {
                "dangerous_curve" -> "Warning. Dangerous curve $posWord. Please drive carefully."
                "tollgate" -> "Tollgate $posWord. Please slow down."
                "accident_blackspot" -> "Warning. Accident blackspot $posWord. Please drive carefully."
                "road_construction" -> "Road construction $posWord. Please drive carefully."
                "pothole" -> "Warning. Road pothole $posWord. Please drive carefully."
                "flooded_road" -> "Warning. Flooded road $posWord. Please drive carefully."
                "speed_breaker" -> "Speed breaker $posWord. Please reduce speed."
                else -> "Warning. Road hazard $posWord. Please drive carefully."
            }
        }

        return Pair(effectiveLang, text)
    }

    /**
     * Phase 5: Speak the Night Driving Check-in voice prompt and invoke [onComplete] when finished.
     */
    fun speakNightCheckInPrompt(requestedLanguage: String, onComplete: (() -> Unit)? = null): Pair<String, String> {
        val effectiveLang = resolveEffectiveLanguage(requestedLanguage)
        val prompt = if (effectiveLang == "ta") NIGHT_CHECKIN_PROMPT_TA else NIGHT_CHECKIN_PROMPT_EN
        enqueueWarning(prompt, effectiveLang, priorityRank = 5, onComplete = onComplete)
        return Pair(effectiveLang, prompt)
    }

    /**
     * Phase 5: Speak the Night Driving Escalation voice message and invoke [onComplete] when finished.
     */
    fun speakNightEscalationPrompt(requestedLanguage: String, onComplete: (() -> Unit)? = null): Pair<String, String> {
        val effectiveLang = resolveEffectiveLanguage(requestedLanguage)
        val prompt = if (effectiveLang == "ta") NIGHT_ESCALATION_PROMPT_TA else NIGHT_ESCALATION_PROMPT_EN
        enqueueWarning(prompt, effectiveLang, priorityRank = 6, onComplete = onComplete)
        return Pair(effectiveLang, prompt)
    }

    /**
     * Enqueue a voice warning with severity priority.
     */
    @Synchronized
    fun enqueueWarning(
        text: String,
        languageCode: String,
        priorityRank: Int = 2,
        onComplete: (() -> Unit)? = null
    ) {
        if (text.isBlank()) {
            onComplete?.let { mainHandler.post(it) }
            return
        }

        if (!isInitialized || tts == null) {
            // If TTS is not available on this device, invoke completion callback so countdown/alarm can proceed
            onComplete?.let { mainHandler.post(it) }
            return
        }

        if (speechQueue.size >= 4 && priorityRank < 3) {
            return
        }

        val itemId = UUID.randomUUID().toString()
        if (onComplete != null) {
            completionCallbacks[itemId] = onComplete
        }

        speechQueue.offer(
            SpeechQueueItem(
                id = itemId,
                text = text,
                languageCode = languageCode,
                priorityRank = priorityRank,
                onComplete = onComplete
            )
        )

        if (!isSpeakingNow) {
            playNextInQueue()
        }
    }

    /**
     * Test Tamil or English hazard voice synthesis on user request.
     */
    fun speakTestWarning(requestedLanguage: String): String {
        val (effectiveLang, message) = buildWarningMessage(
            hazardType = "dangerous_curve",
            approachDirection = HazardProximityEngine.ApproachDirection.AHEAD,
            requestedLanguage = requestedLanguage
        )
        enqueueWarning(message, effectiveLang, priorityRank = 4)
        return message
    }

    @Synchronized
    private fun playNextInQueue() {
        val engine = tts ?: return
        if (!isInitialized || isSpeakingNow) return

        val next = speechQueue.poll() ?: return

        val targetLocale = if (next.languageCode == "ta" && isTamilVoiceAvailable) {
            tamilLocale
        } else if (engine.isLanguageAvailable(englishIndiaLocale) >= TextToSpeech.LANG_AVAILABLE) {
            englishIndiaLocale
        } else {
            Locale.US
        }

        engine.language = targetLocale
        val params = Bundle()
        isSpeakingNow = true
        val res = engine.speak(next.text, TextToSpeech.QUEUE_ADD, params, next.id)
        if (res == TextToSpeech.ERROR) {
            isSpeakingNow = false
            val cb = completionCallbacks.remove(next.id)
            cb?.let { mainHandler.post(it) }
        }
    }

    @Synchronized
    fun stopSpeech() {
        speechQueue.clear()
        completionCallbacks.clear()
        isSpeakingNow = false
        try {
            tts?.stop()
        } catch (_: Exception) {
        }
    }

    @Synchronized
    fun shutdown() {
        stopSpeech()
        try {
            tts?.shutdown()
            tts = null
            isInitialized = false
        } catch (_: Exception) {
        }
    }
}
