package com.ungalinnanban.app.config

/**
 * Central configuration constants for the Ungalin Nanban Android application.
 *
 * Note: Never store API keys (such as Gemini, SMTP, or Weather keys) in the Android client.
 * All external service integrations are proxied through the PHP backend API.
 */
object AppConfig {
    const val APP_NAME = "Ungalin Nanban"
    const val APP_VERSION = "1.3.0"

    /**
     * Configurable PHP Backend API base URL.
     * Production domain on Render: https://ungalnanban.onrender.com/api
     */
    const val DEFAULT_API_BASE_URL = "https://ungalnanban.onrender.com/api"

    const val PREFS_NAME = "ungalin_nanban_prefs"
    const val AUTH_PREFS_NAME = "ungalin_nanban_secure_auth_prefs"

    const val KEY_LANGUAGE = "preferred_language"
    const val KEY_THEME = "preferred_theme"
    const val KEY_VOICE_ALERTS = "voice_alerts_enabled"
    const val KEY_WARNING_LANGUAGE = "warning_language"
    const val KEY_DROWSINESS_ALERTS = "drowsiness_alerts_enabled"
    const val KEY_NIGHT_CHECKIN_INTERVAL_MIN = "night_checkin_interval_minutes"
    const val KEY_ALERT_DISTANCE_METERS = "alert_distance_meters"
    const val KEY_LAST_HAZARD_SYNC = "last_hazard_sync_time"
    const val KEY_API_BASE_URL = "api_base_url"

    const val DEFAULT_LANGUAGE = "ta"
    const val DEFAULT_THEME = "dark"
    const val DEFAULT_ALERT_DISTANCE_METERS = 1000
    const val DEFAULT_NIGHT_CHECKIN_INTERVAL_MINUTES = 20

    // Phase 5: Night Driving Window (11:00 PM to 4:00 AM local device time)
    const val NIGHT_WINDOW_START_HOUR = 23 // 11:00 PM
    const val NIGHT_WINDOW_END_HOUR = 4    // 4:00 AM
    const val NIGHT_CHECKIN_COUNTDOWN_SECONDS = 10

    const val DRIVING_NOTIFICATION_CHANNEL_ID = "ungalin_nanban_driving_mode"
    const val DRIVING_NOTIFICATION_ID = 4001

    const val NIGHT_SAFETY_NOTIFICATION_CHANNEL_ID = "ungalin_nanban_night_safety"
    const val NIGHT_SAFETY_NOTIFICATION_ID = 4002

    // Phase 6: Agriculture, Weather, Daily Spoken Market Prices & Livestock Reminder Channels
    const val WEATHER_ALERT_CHANNEL_ID = "ungalin_nanban_weather_alerts"
    const val MARKET_PRICE_CHANNEL_ID = "ungalin_nanban_market_prices"
    const val LIVESTOCK_REMINDER_CHANNEL_ID = "ungalin_nanban_livestock_reminders"
    const val RURAL_SERVICES_CHANNEL_ID = "ungalin_nanban_rural_services"

    const val DAILY_SPOKEN_PRICES_NOTIFICATION_ID = 6001
    const val WEATHER_ALERT_NOTIFICATION_ID = 6002

    const val KEY_DAILY_SPOKEN_PRICES_ENABLED = "daily_spoken_market_prices_enabled"
    const val KEY_RAIN_ALERTS_ENABLED = "notif_rain_alerts_enabled"
    const val KEY_LIGHTNING_ALERTS_ENABLED = "notif_lightning_alerts_enabled"
    const val KEY_MARKET_ALERTS_ENABLED = "notif_market_alerts_enabled"
    const val KEY_SCHEME_ALERTS_ENABLED = "notif_scheme_alerts_enabled"
    const val KEY_CAMP_ALERTS_ENABLED = "notif_camp_alerts_enabled"
    const val KEY_LIVESTOCK_REMINDER_ALERTS_ENABLED = "notif_livestock_reminder_alerts_enabled"
    const val KEY_MARKETPLACE_ALERTS_ENABLED = "notif_marketplace_alerts_enabled"

    const val DAILY_SPOKEN_PRICES_HOUR = 6
    const val DAILY_SPOKEN_PRICES_MINUTE = 30

    // Phase 7: Personalized Birthday (7:00 AM Local Time), Festival Greetings & AI Voice Settings
    const val GREETINGS_CHANNEL_ID = "ungalin_nanban_greetings"
    const val BIRTHDAY_NOTIFICATION_ID = 7001
    const val FESTIVAL_NOTIFICATION_ID = 7002

    const val BIRTHDAY_GREETING_HOUR = 7
    const val BIRTHDAY_GREETING_MINUTE = 0

    const val KEY_AI_ASSISTANT_ENABLED = "ai_assistant_enabled"
    const val KEY_AI_VOICE_INPUT_ENABLED = "ai_voice_input_enabled"
    const val KEY_AI_VOICE_OUTPUT_ENABLED = "ai_voice_output_enabled"
    const val KEY_BIRTHDAY_GREETING_ENABLED = "birthday_greeting_enabled"
    const val KEY_BIRTHDAY_CONSENT_GIVEN = "birthday_dob_consent_given"
    const val KEY_BIRTHDAY_MONTH = "birthday_month"
    const val KEY_BIRTHDAY_DAY = "birthday_day"
    const val KEY_USER_FIRST_NAME = "user_first_name"
    const val KEY_FESTIVAL_NOTIF_ENABLED = "festival_notifications_enabled"
    const val KEY_GREETING_SOUND_ENABLED = "greeting_sound_enabled"

    const val WEBVIEW_BRIDGE_NAME = "UngalinNanbanNative"
    const val LOCAL_ASSET_ENTRY_URL = "file:///android_asset/www/index.html"
}
