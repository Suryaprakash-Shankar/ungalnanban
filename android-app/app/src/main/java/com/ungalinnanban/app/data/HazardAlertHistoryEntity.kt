package com.ungalinnanban.app.data

import androidx.room.ColumnInfo
import androidx.room.Entity
import androidx.room.Index
import androidx.room.PrimaryKey

/**
 * Local alert history entity for preventing repeated alerts during the same approach.
 * Privacy rule: Never stores precise driver GPS coordinates.
 */
@Entity(
    tableName = "hazard_alert_history",
    indices = [
        Index(value = ["hazard_id", "alert_timestamp"])
    ]
)
data class HazardAlertHistoryEntity(
    @PrimaryKey(autoGenerate = true)
    @ColumnInfo(name = "id")
    val id: Long = 0,

    @ColumnInfo(name = "hazard_id")
    val hazardId: Long,

    @ColumnInfo(name = "hazard_type")
    val hazardType: String,

    @ColumnInfo(name = "distance_when_triggered")
    val distanceWhenTriggered: Int,

    @ColumnInfo(name = "alert_timestamp")
    val alertTimestamp: Long,

    @ColumnInfo(name = "alert_language")
    val alertLanguage: String,

    @ColumnInfo(name = "alert_status")
    val alertStatus: String
)
