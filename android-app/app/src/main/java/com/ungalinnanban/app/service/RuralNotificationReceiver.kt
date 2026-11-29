package com.ungalinnanban.app.service

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.os.Handler
import android.os.Looper
import com.ungalinnanban.app.config.AppConfig
import com.ungalinnanban.app.safety.RuralNotificationScheduler
import com.ungalinnanban.app.safety.VoiceWarningManager
import java.util.concurrent.Executors

/**
 * Native Android BroadcastReceiver that handles:
 * 1. Daily 6:30 AM Spoken Market Prices announcement (fetches verified prices from `/api/market-prices`,
 *    posts a notification, speaks them using Android TextToSpeech in Tamil or English, and reschedules
 *    for the next day's 6:30 AM).
 * 2. Personal Livestock Vaccination Reminder alarms.
 * 3. Government Vaccination Camp reminders.
 */
class RuralNotificationReceiver : BroadcastReceiver() {

    override fun onReceive(context: Context, intent: Intent?) {
        val action = intent?.action ?: return
        val appContext = context.applicationContext
        val prefs = appContext.getSharedPreferences(AppConfig.PREFS_NAME, Context.MODE_PRIVATE)
        val lang = prefs.getString(AppConfig.KEY_LANGUAGE, AppConfig.DEFAULT_LANGUAGE) ?: AppConfig.DEFAULT_LANGUAGE
        val scheduler = RuralNotificationScheduler(appContext)

        when (action) {
            RuralNotificationScheduler.ACTION_DAILY_SPOKEN_MARKET_PRICES -> {
                if (!scheduler.isDailySpokenPricesEnabled()) return

                // Reschedule for tomorrow 6:30 AM
                scheduler.scheduleDaily630AmMarketPrices()

                val pendingResult = goAsync()
                val executor = Executors.newSingleThreadExecutor()
                val mainHandler = Handler(Looper.getMainLooper())

                executor.execute {
                    try {
                        val (speechScript, count) = scheduler.fetchAndBuildMarketPriceSpeech(lang)
                        val title = if (lang == "en") {
                            "Ungalin Nanban — Daily Market Prices ($count items)"
                        } else {
                            "உங்களின் நண்பன் — இன்றைய சந்தை விலைகள் ($count)"
                        }

                        scheduler.dispatchNotificationIfPermitted(
                            channelId = AppConfig.MARKET_PRICE_CHANNEL_ID,
                            notificationId = AppConfig.DAILY_SPOKEN_PRICES_NOTIFICATION_ID,
                            title = title,
                            message = speechScript
                        )

                        mainHandler.post {
                            val ttsManager = VoiceWarningManager(appContext)
                            mainHandler.postDelayed({
                                val effLang = ttsManager.resolveEffectiveLanguage(lang)
                                ttsManager.enqueueWarning(speechScript, effLang, priorityRank = 4) {
                                    ttsManager.shutdown()
                                    pendingResult.finish()
                                }
                            }, 900L)
                        }
                    } catch (_: Exception) {
                        pendingResult.finish()
                    }
                }
            }

            RuralNotificationScheduler.ACTION_LIVESTOCK_REMINDER_ALARM -> {
                if (!prefs.getBoolean(AppConfig.KEY_LIVESTOCK_REMINDER_ALERTS_ENABLED, true)) return

                val reminderId = intent.getIntExtra("reminder_id", 0)
                val animalName = intent.getStringExtra("animal_name") ?: "கால்நடை (Livestock)"
                val reminderName = intent.getStringExtra("reminder_name") ?: "தடுப்பூசி நினைவூட்டல்"
                val dueDate = intent.getStringExtra("due_date") ?: ""

                val title = if (lang == "en") {
                    "Livestock Reminder: $animalName"
                } else {
                    "கால்நடை தடுப்பூசி நினைவூட்டல்: $animalName"
                }

                val message = if (lang == "en") {
                    "$reminderName is due for $animalName ($dueDate). Please consult your veterinarian."
                } else {
                    "$animalName கால்நடைக்கு '$reminderName' ($dueDate) செய்ய வேண்டிய நேரம். கால்நடை மருத்துவர் ஆலோசனைப்படி செயல்படவும்."
                }

                scheduler.dispatchNotificationIfPermitted(
                    channelId = AppConfig.LIVESTOCK_REMINDER_CHANNEL_ID,
                    notificationId = 7000 + (reminderId % 1000),
                    title = title,
                    message = message
                )
            }

            RuralNotificationScheduler.ACTION_VACCINATION_CAMP_REMINDER -> {
                if (!prefs.getBoolean(AppConfig.KEY_CAMP_ALERTS_ENABLED, true)) return

                val campId = intent.getIntExtra("camp_id", 0)
                val campTitle = intent.getStringExtra("camp_title") ?: "தடுப்பூசி முகாம்"
                val vaccineName = intent.getStringExtra("vaccine_name") ?: ""
                val venue = intent.getStringExtra("venue") ?: ""
                val campDate = intent.getStringExtra("camp_date") ?: ""

                val title = if (lang == "en") {
                    "Vaccination Camp Reminder: $campTitle"
                } else {
                    "கால்நடை தடுப்பூசி முகாம் நினைவூட்டல்: $campTitle"
                }

                val message = if (lang == "en") {
                    "$vaccineName camp on $campDate at $venue."
                } else {
                    "$campDate அன்று $venue இடத்தில் '$vaccineName' தடுப்பூசி முகாம் நடைபெறுகிறது."
                }

                scheduler.dispatchNotificationIfPermitted(
                    channelId = AppConfig.LIVESTOCK_REMINDER_CHANNEL_ID,
                    notificationId = 8000 + (campId % 1000),
                    title = title,
                    message = message
                )
            }

            RuralNotificationScheduler.ACTION_BIRTHDAY_GREETING_ALARM -> {
                val bdayEnabled = prefs.getBoolean(AppConfig.KEY_BIRTHDAY_GREETING_ENABLED, true)
                val consentGiven = prefs.getBoolean(AppConfig.KEY_BIRTHDAY_CONSENT_GIVEN, false)
                if (!bdayEnabled || !consentGiven) return

                // Schedule next year's 7:00 AM birthday greeting
                scheduler.scheduleNextBirthday7AmFromPrefs()

                val firstName = intent.getStringExtra("first_name")
                    ?: prefs.getString(AppConfig.KEY_USER_FIRST_NAME, "")
                    ?: ""

                val title = if (lang == "en") {
                    "🎂 Happy Birthday from Ungalin Nanban!"
                } else {
                    "🎂 இனிய பிறந்தநாள் வாழ்த்துகள் — உங்களின் நண்பன்!"
                }

                val shortGreeting = RuralNotificationScheduler.buildPersonalizedBirthdayGreeting(
                    firstName = firstName,
                    languageCode = lang,
                    long40sVersion = false
                )

                scheduler.dispatchNotificationIfPermitted(
                    channelId = AppConfig.GREETINGS_CHANNEL_ID,
                    notificationId = AppConfig.BIRTHDAY_NOTIFICATION_ID,
                    title = title,
                    message = shortGreeting
                )
            }

            Intent.ACTION_BOOT_COMPLETED,
            Intent.ACTION_TIME_CHANGED,
            Intent.ACTION_TIMEZONE_CHANGED -> {
                // Re-schedule 6:30 AM Daily Market Prices and 7:00 AM Birthday Greeting after reboot or timezone change
                if (scheduler.isDailySpokenPricesEnabled()) {
                    scheduler.scheduleDaily630AmMarketPrices()
                }
                scheduler.scheduleNextBirthday7AmFromPrefs()
            }
        }
    }
}
