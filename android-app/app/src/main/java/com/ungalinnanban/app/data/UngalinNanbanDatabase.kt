package com.ungalinnanban.app.data

import android.content.Context
import androidx.room.Database
import androidx.room.Room
import androidx.room.RoomDatabase

/**
 * Room SQLite database for offline highway hazard caching, alert history, and night check-in history.
 */
@Database(
    entities = [
        HighwayHazardEntity::class,
        HazardAlertHistoryEntity::class,
        NightCheckInHistoryEntity::class
    ],
    version = 2,
    exportSchema = false
)
abstract class UngalinNanbanDatabase : RoomDatabase() {

    abstract fun highwayHazardDao(): HighwayHazardDao

    companion object {
        private const val DATABASE_NAME = "ungalin_nanban_offline.db"

        @Volatile
        private var instance: UngalinNanbanDatabase? = null

        fun getInstance(context: Context): UngalinNanbanDatabase {
            return instance ?: synchronized(this) {
                instance ?: Room.databaseBuilder(
                    context.applicationContext,
                    UngalinNanbanDatabase::class.java,
                    DATABASE_NAME
                )
                    .fallbackToDestructiveMigration()
                    .build()
                    .also { instance = it }
            }
        }
    }
}
