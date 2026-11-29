package com.ungalinnanban.app.safety

import java.time.ZoneId
import java.time.ZonedDateTime

/**
 * Unit test suite for [NightDrivingCheckInManager] verifying the 11:00 PM - 4:00 AM
 * local device time window, 15-minute and 20-minute intervals, crossing 11:00 PM,
 * and stopping check-ins after 4:00 AM.
 */
class NightDrivingCheckInManagerTest {

    private val istZone = ZoneId.of("Asia/Kolkata")

    fun runAllAssertions() {
        testNightWindowBoundaries()
        testIntervalSchedulingInsideNightWindow()
        testCrossingElevenPmStartsNightSchedule()
        testCrossingFourAmStopsCurrentNightSchedule()
        testTamilAndEnglishPromptsPresent()
    }

    private fun testNightWindowBoundaries() {
        val at2259 = ZonedDateTime.of(2026, 11, 29, 22, 59, 59, 0, istZone)
        val at2300 = ZonedDateTime.of(2026, 11, 29, 23, 0, 0, 0, istZone)
        val at0130 = ZonedDateTime.of(2026, 11, 30, 1, 30, 0, 0, istZone)
        val at0359 = ZonedDateTime.of(2026, 11, 30, 3, 59, 59, 0, istZone)
        val at0400 = ZonedDateTime.of(2026, 11, 30, 4, 0, 0, 0, istZone)
        val at1400 = ZonedDateTime.of(2026, 11, 30, 14, 0, 0, 0, istZone)

        check(!NightDrivingCheckInManager.isWithinNightWindow(at2259)) { "10:59:59 PM must be outside night window" }
        check(NightDrivingCheckInManager.isWithinNightWindow(at2300)) { "11:00:00 PM must be inside night window" }
        check(NightDrivingCheckInManager.isWithinNightWindow(at0130)) { "1:30:00 AM must be inside night window" }
        check(NightDrivingCheckInManager.isWithinNightWindow(at0359)) { "3:59:59 AM must be inside night window" }
        check(!NightDrivingCheckInManager.isWithinNightWindow(at0400)) { "4:00:00 AM must be outside night window" }
        check(!NightDrivingCheckInManager.isWithinNightWindow(at1400)) { "2:00:00 PM must be outside night window" }
    }

    private fun testIntervalSchedulingInsideNightWindow() {
        val now2310 = ZonedDateTime.of(2026, 11, 29, 23, 10, 0, 0, istZone)

        val next20 = NightDrivingCheckInManager.computeNextCheckInTime(now2310, 20)
        check(next20.hour == 23 && next20.minute == 30) { "Expected 23:30 for 20-min interval, got $next20" }

        val next15 = NightDrivingCheckInManager.computeNextCheckInTime(now2310, 15)
        check(next15.hour == 23 && next15.minute == 25) { "Expected 23:25 for 15-min interval, got $next15" }
    }

    private fun testCrossingElevenPmStartsNightSchedule() {
        // Driving session starts at 10:45 PM -> next check-in scheduled for 11:20 PM (20-min interval after 11:00 PM)
        val now2245 = ZonedDateTime.of(2026, 11, 29, 22, 45, 0, 0, istZone)
        val next = NightDrivingCheckInManager.computeNextCheckInTime(now2245, 20)
        check(next.hour == 23 && next.minute == 20 && next.dayOfMonth == 29) {
            "Expected check-in at 23:20 when crossing 11 PM, got $next"
        }
    }

    private fun testCrossingFourAmStopsCurrentNightSchedule() {
        // At 03:50 AM with a 20-min interval, 03:50 + 20m = 04:10 AM (outside night window)
        // Must stop scheduling for this night and roll over to next night 23:20
        val now0350 = ZonedDateTime.of(2026, 11, 30, 3, 50, 0, 0, istZone)
        val next = NightDrivingCheckInManager.computeNextCheckInTime(now0350, 20)
        check(next.hour == 23 && next.minute == 20 && next.dayOfMonth == 30) {
            "Expected schedule to stop after 4 AM and roll to next night 23:20, got $next"
        }
    }

    private fun testTamilAndEnglishPromptsPresent() {
        check(VoiceWarningManager.NIGHT_CHECKIN_PROMPT_TA.contains("அண்ணா, விழிப்புடன் இருக்கிறீர்களா"))
        check(VoiceWarningManager.NIGHT_CHECKIN_PROMPT_EN.contains("Driver, are you alert?"))
        check(VoiceWarningManager.NIGHT_ESCALATION_PROMPT_TA.contains("பாதுகாப்பான இடத்தில் வாகனத்தை நிறுத்தி ஓய்வெடுக்கவும்"))
        check(VoiceWarningManager.NIGHT_ESCALATION_PROMPT_EN.contains("Please stop at a safe location and rest."))
    }
}
