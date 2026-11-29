package com.ungalinnanban.app.safety

import com.ungalinnanban.app.config.AppConfig
import com.ungalinnanban.app.data.HighwayHazardEntity
import kotlin.math.abs
import kotlin.math.atan2
import kotlin.math.cos
import kotlin.math.roundToInt
import kotlin.math.sin
import kotlin.math.sqrt

/**
 * Geospatial Hazard Proximity and Direction Engine (Phase 4).
 *
 * Uses the Haversine distance formula and spherical initial bearing calculation to:
 * 1. Compute distance in meters between the vehicle and each active offline hazard.
 * 2. Determine whether the hazard is ahead of or behind the vehicle using movement bearing.
 * 3. Trigger a warning once per approach when entering the configured alert radius (default 1000m).
 * 4. Re-arm an alert only after the vehicle has moved outside the alert radius + hysteresis buffer (350m).
 */
class HazardProximityEngine {

    enum class ApproachDirection {
        AHEAD,
        BEHIND,
        DIRECTION_UNKNOWN
    }

    data class TriggeredHazardAlert(
        val hazard: HighwayHazardEntity,
        val distanceMeters: Int,
        val bearingToHazardDegrees: Double,
        val approachDirection: ApproachDirection,
        val priorityRank: Int
    )

    companion object {
        private const val EARTH_RADIUS_METERS = 6371000.0
        private const val REARM_HYSTERESIS_BUFFER_METERS = 350.0
        private const val MIN_RELIABLE_SPEED_MPS = 1.4f // ~5 km/h
        private const val MAX_AHEAD_ANGLE_DEGREES = 95.0
        private const val MIN_COOLDOWN_MS = 180_000L // 3 minutes minimum cooldown before re-triggering

        /**
         * Haversine distance in meters between two WGS-84 coordinates.
         */
        fun calculateDistanceMeters(
            lat1: Double,
            lon1: Double,
            lat2: Double,
            lon2: Double
        ): Double {
            val dLat = Math.toRadians(lat2 - lat1)
            val dLon = Math.toRadians(lon2 - lon1)
            val rLat1 = Math.toRadians(lat1)
            val rLat2 = Math.toRadians(lat2)

            val a = sin(dLat / 2.0) * sin(dLat / 2.0) +
                cos(rLat1) * cos(rLat2) * sin(dLon / 2.0) * sin(dLon / 2.0)
            val c = 2.0 * atan2(sqrt(a), sqrt(1.0 - a))
            return EARTH_RADIUS_METERS * c
        }

        /**
         * Initial forward azimuth (bearing) in degrees [0, 360) from point 1 to point 2.
         */
        fun calculateBearingDegrees(
            lat1: Double,
            lon1: Double,
            lat2: Double,
            lon2: Double
        ): Double {
            val rLat1 = Math.toRadians(lat1)
            val rLat2 = Math.toRadians(lat2)
            val dLon = Math.toRadians(lon2 - lon1)

            val y = sin(dLon) * cos(rLat2)
            val x = cos(rLat1) * sin(rLat2) - sin(rLat1) * cos(rLat2) * cos(dLon)
            val brng = Math.toDegrees(atan2(y, x))
            return (brng + 360.0) % 360.0
        }

        /**
         * Smallest angular difference [0, 180] between two headings in degrees.
         */
        fun angularDifferenceDegrees(heading1: Double, heading2: Double): Double {
            val diff = abs(heading1 - heading2) % 360.0
            return if (diff > 180.0) 360.0 - diff else diff
        }

        fun severityToPriorityRank(severity: String): Int {
            return when (severity.lowercase()) {
                "critical" -> 4
                "high" -> 3
                "medium" -> 2
                else -> 1
            }
        }
    }

    // Tracks currently disarmed/triggered hazards during the current approach (hazardId -> triggerEpochMs)
    private val activeApproachTriggers = mutableMapOf<Long, Long>()

    // Stores previous valid GPS fix to derive movement bearing when GPS hardware bearing is absent
    private var previousLat: Double? = null
    private var previousLon: Double? = null

    @Synchronized
    fun resetSession() {
        activeApproachTriggers.clear()
        previousLat = null
        previousLon = null
    }

    /**
     * Evaluate a new vehicle GPS location update against all active local hazards.
     *
     * @return List of newly triggered hazard alerts ordered by severity priority and proximity.
     */
    @Synchronized
    fun evaluateLocation(
        currentLat: Double,
        currentLon: Double,
        speedMps: Float,
        gpsBearingDegrees: Float?,
        accuracyMeters: Float,
        hazards: List<HighwayHazardEntity>,
        nowMillis: Long = System.currentTimeMillis()
    ): List<TriggeredHazardAlert> {
        // Ignore highly inaccurate location fixes (> 150m error radius)
        if (accuracyMeters > 150f) {
            return emptyList()
        }

        // Determine reliable vehicle movement heading if moving
        var effectiveHeading: Double? = null
        if (speedMps >= MIN_RELIABLE_SPEED_MPS && gpsBearingDegrees != null && gpsBearingDegrees >= 0f) {
            effectiveHeading = gpsBearingDegrees.toDouble()
        } else {
            val prevLat = previousLat
            val prevLon = previousLon
            if (prevLat != null && prevLon != null) {
                val movedDist = calculateDistanceMeters(prevLat, prevLon, currentLat, currentLon)
                if (movedDist >= 8.0 && speedMps >= MIN_RELIABLE_SPEED_MPS) {
                    effectiveHeading = calculateBearingDegrees(prevLat, prevLon, currentLat, currentLon)
                }
            }
        }

        // Update previous reference point if moved at least 8 meters
        val pLat = previousLat
        val pLon = previousLon
        if (pLat == null || pLon == null || calculateDistanceMeters(pLat, pLon, currentLat, currentLon) >= 8.0) {
            previousLat = currentLat
            previousLon = currentLon
        }

        val triggeredAlerts = mutableListOf<TriggeredHazardAlert>()

        for (hazard in hazards) {
            if (hazard.status.lowercase() != "active") continue

            val alertRadius = (if (hazard.alertDistanceMeters > 0) {
                hazard.alertDistanceMeters
            } else {
                AppConfig.DEFAULT_ALERT_DISTANCE_METERS
            }).toDouble()

            val distanceMeters = calculateDistanceMeters(
                currentLat,
                currentLon,
                hazard.latitude,
                hazard.longitude
            )

            // Check hysteresis re-arming condition if this hazard was already triggered
            val lastTriggeredAt = activeApproachTriggers[hazard.hazardId]
            if (lastTriggeredAt != null) {
                if (distanceMeters > (alertRadius + REARM_HYSTERESIS_BUFFER_METERS) &&
                    (nowMillis - lastTriggeredAt) >= MIN_COOLDOWN_MS
                ) {
                    // Vehicle has moved sufficiently far away; re-arm the hazard for future approaches
                    activeApproachTriggers.remove(hazard.hazardId)
                } else {
                    // Still inside the same approach zone; do not repeat alert
                    continue
                }
            }

            // Check if vehicle is within the hazard's alert radius (default 1000m)
            if (distanceMeters <= alertRadius) {
                val bearingToHazard = calculateBearingDegrees(
                    currentLat,
                    currentLon,
                    hazard.latitude,
                    hazard.longitude
                )

                val approachDir = if (effectiveHeading != null) {
                    val angleDiff = angularDifferenceDegrees(effectiveHeading, bearingToHazard)
                    if (angleDiff <= MAX_AHEAD_ANGLE_DEGREES) {
                        ApproachDirection.AHEAD
                    } else {
                        ApproachDirection.BEHIND
                    }
                } else {
                    ApproachDirection.DIRECTION_UNKNOWN
                }

                // Do NOT alert for a hazard that is clearly behind the moving vehicle
                if (approachDir == ApproachDirection.BEHIND) {
                    continue
                }

                // Mark hazard as triggered for this approach
                activeApproachTriggers[hazard.hazardId] = nowMillis

                triggeredAlerts.add(
                    TriggeredHazardAlert(
                        hazard = hazard,
                        distanceMeters = distanceMeters.roundToInt(),
                        bearingToHazardDegrees = bearingToHazard,
                        approachDirection = approachDir,
                        priorityRank = severityToPriorityRank(hazard.severity)
                    )
                )
            }
        }

        // Order by highest severity priority first, then closest distance
        return triggeredAlerts.sortedWith(
            compareByDescending<TriggeredHazardAlert> { it.priorityRank }
                .thenBy { it.distanceMeters }
        )
    }
}
