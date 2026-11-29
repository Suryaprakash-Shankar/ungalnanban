package com.ungalinnanban.app.safety

import org.json.JSONArray
import org.json.JSONObject
import java.time.ZoneId
import java.time.ZonedDateTime

/**
 * Unit test suite for [RuralNotificationScheduler] verifying:
 * - Daily 6:30 AM local device time scheduling calculation.
 * - Tamil and English spoken market price script generation with market name and price date.
 * - Stale date identification when reading older verified market prices.
 * - Unupdated empty state speech when no verified market prices are available.
 */
class RuralNotificationSchedulerTest {

    private val istZone = ZoneId.of("Asia/Kolkata")

    fun runAllAssertions() {
        testComputeNextDaily630AmBefore630()
        testComputeNextDaily630AmAfter630()
        testSpokenScriptWhenEmpty()
        testSpokenScriptWithVerifiedAndStalePrices()
        testComputeNextBirthday7AmSameYearAndNextYear()
        testPersonalizedBirthdayGreeting40sTemplates()
    }

    private fun testComputeNextDaily630AmBefore630() {
        val at0515 = ZonedDateTime.of(2026, 11, 29, 5, 15, 0, 0, istZone)
        val next = RuralNotificationScheduler.computeNextDaily630Am(at0515)
        check(next.dayOfMonth == 29 && next.hour == 6 && next.minute == 30) {
            "Expected same-day 06:30 AM, got $next"
        }
    }

    private fun testComputeNextDaily630AmAfter630() {
        val at0631 = ZonedDateTime.of(2026, 11, 29, 6, 31, 0, 0, istZone)
        val next = RuralNotificationScheduler.computeNextDaily630Am(at0631)
        check(next.dayOfMonth == 30 && next.hour == 6 && next.minute == 30) {
            "Expected next-day 06:30 AM, got $next"
        }
    }

    private fun testSpokenScriptWhenEmpty() {
        val taEmpty = RuralNotificationScheduler.buildSpokenMarketPriceScript(JSONArray(), "ta", "2026-11-29")
        check(taEmpty.contains("காலை வணக்கம்") && taEmpty.contains("இன்னும் புதுப்பிக்கப்படவில்லை")) {
            "Expected Tamil empty announcement, got: $taEmpty"
        }

        val enEmpty = RuralNotificationScheduler.buildSpokenMarketPriceScript(JSONArray(), "en", "2026-11-29")
        check(enEmpty.contains("Good morning") && enEmpty.contains("not yet been updated")) {
            "Expected English empty announcement, got: $enEmpty"
        }
    }

    private fun testSpokenScriptWithVerifiedAndStalePrices() {
        val arr = JSONArray().apply {
            put(JSONObject().apply {
                put("product_name", "paddy")
                put("market_name", "Thanjavur Regulated Market")
                put("district_name_ta", "தஞ்சாவூர்")
                put("district_name_en", "Thanjavur")
                put("price", 2450.0)
                put("unit", "per_quintal")
                put("price_date", "2026-11-28") // Stale date compared to 2026-11-29
            })
        }

        val taSpeech = RuralNotificationScheduler.buildSpokenMarketPriceScript(arr, "ta", "2026-11-29")
        check(taSpeech.contains("காலை வணக்கம். இன்றைய சந்தை விலைகள்."))
        check(taSpeech.contains("Thanjavur Regulated Market"))
        check(taSpeech.contains("2026-11-28 தேதி நிலவரம்")) {
            "Expected stale date identification in Tamil announcement, got: $taSpeech"
        }

        val enSpeech = RuralNotificationScheduler.buildSpokenMarketPriceScript(arr, "en", "2026-11-29")
        check(enSpeech.contains("Thanjavur Regulated Market"))
        check(enSpeech.contains("recorded on 2026-11-28")) {
            "Expected stale date identification in English announcement, got: $enSpeech"
        }
    }

    private fun testComputeNextBirthday7AmSameYearAndNextYear() {
        val nowNov29 = ZonedDateTime.of(2026, 11, 29, 8, 0, 0, 0, istZone)

        // Birthday on Dec 15 -> should schedule Dec 15, 2026 at 07:00 AM
        val decBday = RuralNotificationScheduler.computeNextBirthday7Am(nowNov29, 12, 15)
        check(decBday != null && decBday.year == 2026 && decBday.monthValue == 12 && decBday.dayOfMonth == 15 && decBday.hour == 7 && decBday.minute == 0) {
            "Expected 2026-12-15 07:00 AM, got $decBday"
        }

        // Birthday on Nov 29 after 07:00 AM -> should roll to Nov 29, 2027 at 07:00 AM
        val nextYearBday = RuralNotificationScheduler.computeNextBirthday7Am(nowNov29, 11, 29)
        check(nextYearBday != null && nextYearBday.year == 2027 && nextYearBday.monthValue == 11 && nextYearBday.dayOfMonth == 29 && nextYearBday.hour == 7) {
            "Expected 2027-11-29 07:00 AM, got $nextYearBday"
        }
    }

    private fun testPersonalizedBirthdayGreeting40sTemplates() {
        val taShort = RuralNotificationScheduler.buildPersonalizedBirthdayGreeting("சூர்யா", "ta", long40sVersion = false)
        check(taShort.contains("சூர்யா") && taShort.contains("இனிய பிறந்தநாள் வாழ்த்துகள்! உங்கள் வாழ்க்கையில் மகிழ்ச்சி, ஆரோக்கியம் மற்றும் வெற்றி நிறைந்திருக்கட்டும்."))

        val ta40s = RuralNotificationScheduler.buildPersonalizedBirthdayGreeting("சூர்யா", "ta", long40sVersion = true)
        check(ta40s.length > 250 && ta40s.contains("சூர்யா") && ta40s.contains("உங்களின் நண்பன்"))
    }
}
