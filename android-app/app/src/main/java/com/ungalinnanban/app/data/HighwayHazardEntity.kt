package com.ungalinnanban.app.data

import androidx.room.ColumnInfo
import androidx.room.Entity
import androidx.room.Index
import androidx.room.PrimaryKey

/**
 * Room SQLite Entity storing active highway hazards for offline detection in Driving Mode.
 */
@Entity(
    tableName = "highway_hazards",
    indices = [
        Index(value = ["status"]),
        Index(value = ["hazard_type", "severity"])
    ]
)
data class HighwayHazardEntity(
    @PrimaryKey
    @ColumnInfo(name = "hazard_id")
    val hazardId: Long,

    @ColumnInfo(name = "title")
    val title: String,

    @ColumnInfo(name = "hazard_type")
    val hazardType: String,

    @ColumnInfo(name = "description")
    val description: String,

    @ColumnInfo(name = "latitude")
    val latitude: Double,

    @ColumnInfo(name = "longitude")
    val longitude: Double,

    @ColumnInfo(name = "severity")
    val severity: String,

    @ColumnInfo(name = "road_name")
    val roadName: String,

    @ColumnInfo(name = "road_direction")
    val roadDirection: String,

    @ColumnInfo(name = "alert_distance_meters")
    val alertDistanceMeters: Int,

    @ColumnInfo(name = "status")
    val status: String,

    @ColumnInfo(name = "updated_at")
    val updatedAt: String
)
