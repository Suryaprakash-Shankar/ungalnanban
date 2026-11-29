package com.ungalinnanban.app.data

import androidx.room.ColumnInfo
import androidx.room.Entity
import androidx.room.Index
import androidx.room.PrimaryKey

/**
 * Room SQLite entity storing local Night Driving Check-in history (Phase 5).
 *
 * Privacy Guarantees:
 * - Never stores or uploads precise GPS coordinates.
 * - Never stores or retains microphone audio recordings.
 */
@Entity(
    tableName = "night_checkin_history",
    indices = [
        Index(value = ["timestamp_millis"]),
        Index(value = ["response_status"])
    ]
)
data class NightCheckInHistoryEntity(
    @PrimaryKey(autoGenerate = true)
    @ColumnInfo(name = "check_in_id")
    val checkInId: Long = 0,

    @ColumnInfo(name = "timestamp_millis")
    val timestampMillis: Long,

    /**
     * Allowed values: "responded", "missed", "alarm_acknowledged", "cancelled"
     */
    @ColumnInfo(name = "response_status")
    val responseStatus: String,

    @ColumnInfo(name = "response_duration_ms")
    val responseDurationMs: Int,

    @ColumnInfo(name = "alarm_triggered")
    val alarmTriggered: Boolean,

    @ColumnInfo(name = "alarm_acknowledged")
    val alarmAcknowledged: Boolean,

    @ColumnInfo(name = "language_used")
    val languageUsed: String
)
