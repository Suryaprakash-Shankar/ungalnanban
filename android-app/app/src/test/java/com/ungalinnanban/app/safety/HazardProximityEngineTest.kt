package com.ungalinnanban.app.safety

import com.ungalinnanban.app.data.HighwayHazardEntity
import java.lang.IllegalStateException

/**
 * Unit test suite for [HazardProximityEngine] verifying Haversine distance,
 * directional bearing filtering (ahead vs behind), single-trigger per approach,
 * and hysteresis re-arming.
 *
 * All coordinates below are labeled DEVELOPMENT TEST DATA along NH-87 (Ramanathapuram).
 */
class HazardProximityEngineTest {

    private val testHazard = HighwayHazardEntity(
        hazardId = 101L,
        title = "[DEV-TEST] NH-87 Dangerous Curve",
        hazardType = "dangerous_curve",
        description = "Test curve",
        latitude = 9.3638900,
        longitude = 78.8400000,
        severity = "high",
        roadName = "NH-87",
        roadDirection = "Eastbound",
        alertDistanceMeters = 1000,
        status = "active",
        updatedAt = "2026-11-29 00:50:00"
    )

    fun runAllAssertions() {
        testHaversineDistance()
        testApproachingHazardTriggersOnce()
        testHazardBehindVehicleDoesNotTrigger()
        testHysteresisRearming()
    }

    private fun testHaversineDistance() {
        // ~750 meters West of testHazard along latitude 9.36389
        val dist = HazardProximityEngine.calculateDistanceMeters(
            9.3638900,
            78.8331500,
            testHazard.latitude,
            testHazard.longitude
        )
        check(dist in 700.0..800.0) { "Expected distance ~750m, got $dist" }
    }

    private fun testApproachingHazardTriggersOnce() {
        val engine = HazardProximityEngine()
        val t0 = 1_700_000_000_000L

        // Vehicle moving East (bearing 90 deg) at 15 m/s (~54 km/h), ~750m West of hazard
        val firstUpdate = engine.evaluateLocation(
            currentLat = 9.3638900,
            currentLon = 78.8331500,
            speedMps = 15f,
            gpsBearingDegrees = 90f,
            accuracyMeters = 8f,
            hazards = listOf(testHazard),
            nowMillis = t0
        )
        check(firstUpdate.size == 1) { "Expected 1 alert on initial entry into 1km zone" }
        check(firstUpdate[0].approachDirection == HazardProximityEngine.ApproachDirection.AHEAD)

        // Second GPS update 3 seconds later at ~700m (still inside same approach) -> must NOT repeat
        val secondUpdate = engine.evaluateLocation(
            currentLat = 9.3638900,
            currentLon = 78.8336000,
            speedMps = 15f,
            gpsBearingDegrees = 90f,
            accuracyMeters = 8f,
            hazards = listOf(testHazard),
            nowMillis = t0 + 3000L
        )
        check(secondUpdate.isEmpty()) { "Alert must not repeat continuously during the same approach" }
    }

    private fun testHazardBehindVehicleDoesNotTrigger() {
        val engine = HazardProximityEngine()

        // Vehicle is West of the hazard (hazard is East at ~90 deg), but vehicle is driving West (270 deg, away from hazard)
        val alerts = engine.evaluateLocation(
            currentLat = 9.3638900,
            currentLon = 78.8331500,
            speedMps = 16f,
            gpsBearingDegrees = 270f,
            accuracyMeters = 10f,
            hazards = listOf(testHazard),
            nowMillis = 1_700_000_000_000L
        )
        check(alerts.isEmpty()) { "Hazard behind the moving vehicle must not trigger an ahead warning" }
    }

    private fun testHysteresisRearming() {
        val engine = HazardProximityEngine()
        val t0 = 1_700_000_000_000L

        // 1. Trigger inside 1km zone
        val trigger1 = engine.evaluateLocation(
            currentLat = 9.3638900,
            currentLon = 78.8331500,
            speedMps = 15f,
            gpsBearingDegrees = 90f,
            accuracyMeters = 8f,
            hazards = listOf(testHazard),
            nowMillis = t0
        )
        check(trigger1.size == 1)

        // 2. Move 1600m away (> 1000m + 350m hysteresis) after 4 minutes -> re-arms
        engine.evaluateLocation(
            currentLat = 9.3638900,
            currentLon = 78.8240000,
            speedMps = 15f,
            gpsBearingDegrees = 90f,
            accuracyMeters = 8f,
            hazards = listOf(testHazard),
            nowMillis = t0 + 240_000L
        )

        // 3. Re-enter 1km zone -> triggers again
        val trigger2 = engine.evaluateLocation(
            currentLat = 9.3638900,
            currentLon = 78.8331500,
            speedMps = 15f,
            gpsBearingDegrees = 90f,
            accuracyMeters = 8f,
            hazards = listOf(testHazard),
            nowMillis = t0 + 300_000L
        )
        check(trigger2.size == 1) { "Expected hazard to re-arm after moving outside hysteresis buffer" }
    }
}
