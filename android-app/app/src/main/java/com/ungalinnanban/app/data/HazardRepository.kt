package com.ungalinnanban.app.data

import android.content.Context
import com.ungalinnanban.app.config.AppConfig
import org.json.JSONArray
import org.json.JSONObject
import java.io.BufferedReader
import java.io.InputStreamReader
import java.net.HttpURLConnection
import java.net.URL
import java.nio.charset.StandardCharsets

/**
 * Repository managing local offline Room hazard storage and synchronization with `GET /api/hazards/active`.
 *
 * Resilience Guarantee:
 * - If the network is offline or the backend request fails, existing local hazard data is preserved intact.
 */
class HazardRepository(context: Context) {

    private val appContext = context.applicationContext
    private val dao = UngalinNanbanDatabase.getInstance(appContext).highwayHazardDao()
    private val prefs = appContext.getSharedPreferences(AppConfig.PREFS_NAME, Context.MODE_PRIVATE)

    data class SyncResult(
        val success: Boolean,
        val message: String,
        val downloadedCount: Int,
        val totalLocalCount: Int,
        val lastSyncedAt: String
    )

    fun getLocalActiveHazards(): List<HighwayHazardEntity> {
        return try {
            dao.getAllActiveHazards()
        } catch (e: Exception) {
            emptyList()
        }
    }

    fun getLocalHazardCount(): Int {
        return try {
            dao.getActiveHazardCount()
        } catch (e: Exception) {
            0
        }
    }

    fun getLastSyncTime(): String {
        return prefs.getString(AppConfig.KEY_LAST_HAZARD_SYNC, "") ?: ""
    }

    fun recordAlertHistory(entry: HazardAlertHistoryEntity) {
        try {
            dao.insertAlertHistory(entry)
        } catch (_: Exception) {
        }
    }

    fun getLastAlertTimestamp(hazardId: Long): Long? {
        return try {
            dao.getLastAlertTimestampForHazard(hazardId)
        } catch (_: Exception) {
            null
        }
    }

    fun getRecentAlertHistoryJson(limit: Int = 20): JSONArray {
        val arr = JSONArray()
        try {
            val list = dao.getRecentAlertHistory(limit)
            for (item in list) {
                arr.put(JSONObject().apply {
                    put("id", item.id)
                    put("hazardId", item.hazardId)
                    put("hazardType", item.hazardType)
                    put("distanceMeters", item.distanceWhenTriggered)
                    put("timestamp", item.alertTimestamp)
                    put("language", item.alertLanguage)
                    put("status", item.alertStatus)
                })
            }
        } catch (_: Exception) {
        }
        return arr
    }

    /**
     * Synchronize active hazards from the PHP backend (`GET /api/hazards/active`).
     * Preserves all existing local hazards if the server request fails.
     */
    fun synchronizeActiveHazards(districtId: Int? = null): SyncResult {
        val baseUrl = (prefs.getString(AppConfig.KEY_API_BASE_URL, AppConfig.DEFAULT_API_BASE_URL)
            ?: AppConfig.DEFAULT_API_BASE_URL).trimEnd('/')

        val urlBuilder = StringBuilder("$baseUrl/hazards/active?limit=500")
        if (districtId != null && districtId > 0) {
            urlBuilder.append("&district_id=").append(districtId)
        }

        var connection: HttpURLConnection? = null
        return try {
            val url = URL(urlBuilder.toString())
            connection = (url.openConnection() as HttpURLConnection).apply {
                requestMethod = "GET"
                connectTimeout = 10000
                readTimeout = 15000
                setRequestProperty("Accept", "application/json")
                useCaches = false
            }

            val statusCode = connection.responseCode
            if (statusCode !in 200..299) {
                val existingCount = getLocalHazardCount()
                return SyncResult(
                    success = false,
                    message = "Server returned HTTP $statusCode. Preserving $existingCount local offline hazards.",
                    downloadedCount = 0,
                    totalLocalCount = existingCount,
                    lastSyncedAt = getLastSyncTime()
                )
            }

            val body = BufferedReader(
                InputStreamReader(connection.inputStream, StandardCharsets.UTF_8)
            ).use { it.readText() }

            val root = JSONObject(body)
            if (!root.optBoolean("success", false)) {
                val existingCount = getLocalHazardCount()
                return SyncResult(
                    success = false,
                    message = root.optString("message", "Sync failed. Preserving local hazards."),
                    downloadedCount = 0,
                    totalLocalCount = existingCount,
                    lastSyncedAt = getLastSyncTime()
                )
            }

            val dataObj = root.optJSONObject("data") ?: JSONObject()
            val itemsArr = dataObj.optJSONArray("items") ?: JSONArray()
            val serverTimestamp = dataObj.optString("server_timestamp", "")

            val parsedEntities = mutableListOf<HighwayHazardEntity>()
            for (i in 0 until itemsArr.length()) {
                val item = itemsArr.optJSONObject(i) ?: continue
                val status = item.optString("status", "active").lowercase()
                if (status != "active") continue

                val lat = item.optDouble("latitude", Double.NaN)
                val lng = item.optDouble("longitude", Double.NaN)
                if (lat.isNaN() || lng.isNaN() || lat < -90.0 || lat > 90.0 || lng < -180.0 || lng > 180.0) {
                    continue
                }

                val hazardId = item.optLong("hazard_id", 0L)
                if (hazardId <= 0L) continue

                parsedEntities.add(
                    HighwayHazardEntity(
                        hazardId = hazardId,
                        title = item.optString("title", "Highway Hazard"),
                        hazardType = item.optString("hazard_type", "other"),
                        description = item.optString("description", ""),
                        latitude = lat,
                        longitude = lng,
                        severity = item.optString("severity", "medium"),
                        roadName = item.optString("road_name", ""),
                        roadDirection = item.optString("road_direction", "Both Directions"),
                        alertDistanceMeters = item.optInt(
                            "alert_distance_meters",
                            AppConfig.DEFAULT_ALERT_DISTANCE_METERS
                        ).coerceIn(100, 10000),
                        status = "active",
                        updatedAt = item.optString("updated_at", serverTimestamp)
                    )
                )
            }

            if (districtId == null) {
                dao.replaceAllActiveHazards(parsedEntities)
            } else {
                dao.upsertHazards(parsedEntities)
            }

            val syncTime = if (serverTimestamp.isNotBlank()) serverTimestamp else java.text.SimpleDateFormat(
                "yyyy-MM-dd HH:mm:ss",
                java.util.Locale.US
            ).format(java.util.Date())

            prefs.edit().putString(AppConfig.KEY_LAST_HAZARD_SYNC, syncTime).apply()

            val totalLocal = getLocalHazardCount()
            SyncResult(
                success = true,
                message = "Synchronized ${parsedEntities.size} active highway hazards for offline use.",
                downloadedCount = parsedEntities.size,
                totalLocalCount = totalLocal,
                lastSyncedAt = syncTime
            )
        } catch (e: Exception) {
            val existingCount = getLocalHazardCount()
            SyncResult(
                success = false,
                message = "Offline or network unreachable. Preserving $existingCount cached hazards.",
                downloadedCount = 0,
                totalLocalCount = existingCount,
                lastSyncedAt = getLastSyncTime()
            )
        } finally {
            connection?.disconnect()
        }
    }
}
