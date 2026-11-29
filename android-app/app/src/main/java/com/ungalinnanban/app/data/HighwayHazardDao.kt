package com.ungalinnanban.app.data

import androidx.room.Dao
import androidx.room.Insert
import androidx.room.OnConflictStrategy
import androidx.room.Query
import androidx.room.Transaction

/**
 * Room DAO for offline highway hazards, hazard alert history, and Phase 5 night check-in history.
 */
@Dao
interface HighwayHazardDao {

    @Query("SELECT * FROM highway_hazards WHERE status = 'active' ORDER BY hazard_id ASC")
    fun getAllActiveHazards(): List<HighwayHazardEntity>

    @Query("SELECT COUNT(*) FROM highway_hazards WHERE status = 'active'")
    fun getActiveHazardCount(): Int

    @Insert(onConflict = OnConflictStrategy.REPLACE)
    fun upsertHazards(hazards: List<HighwayHazardEntity>)

    @Query("DELETE FROM highway_hazards WHERE hazard_id NOT IN (:activeIds)")
    fun deleteHazardsNotIn(activeIds: List<Long>)

    @Query("DELETE FROM highway_hazards")
    fun clearAllHazards()

    @Transaction
    fun replaceAllActiveHazards(activeHazards: List<HighwayHazardEntity>) {
        if (activeHazards.isEmpty()) {
            clearAllHazards()
            return
        }
        upsertHazards(activeHazards)
        val ids = activeHazards.map { it.hazardId }
        deleteHazardsNotIn(ids)
    }

    @Insert(onConflict = OnConflictStrategy.REPLACE)
    fun insertAlertHistory(entry: HazardAlertHistoryEntity)

    @Query("SELECT * FROM hazard_alert_history ORDER BY alert_timestamp DESC LIMIT :limit")
    fun getRecentAlertHistory(limit: Int = 25): List<HazardAlertHistoryEntity>

    @Query("SELECT MAX(alert_timestamp) FROM hazard_alert_history WHERE hazard_id = :hazardId")
    fun getLastAlertTimestampForHazard(hazardId: Long): Long?

    // Phase 5: Night Driving Check-in History
    @Insert(onConflict = OnConflictStrategy.REPLACE)
    fun insertNightCheckInHistory(entry: NightCheckInHistoryEntity): Long

    @Query(
        "UPDATE night_checkin_history " +
            "SET response_status = :responseStatus, " +
            "response_duration_ms = :durationMs, " +
            "alarm_triggered = :alarmTriggered, " +
            "alarm_acknowledged = :alarmAcknowledged " +
            "WHERE check_in_id = :checkInId"
    )
    fun updateNightCheckInHistory(
        checkInId: Long,
        responseStatus: String,
        durationMs: Int,
        alarmTriggered: Boolean,
        alarmAcknowledged: Boolean
    )

    @Query("SELECT * FROM night_checkin_history ORDER BY timestamp_millis DESC LIMIT :limit")
    fun getRecentNightCheckInHistory(limit: Int = 25): List<NightCheckInHistoryEntity>
}
