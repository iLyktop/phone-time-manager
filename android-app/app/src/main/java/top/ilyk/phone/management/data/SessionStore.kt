package top.ilyk.phone.management.data

import android.content.Context
import org.json.JSONArray
import org.json.JSONObject

class SessionStore(context: Context) {
    private val prefs = context.getSharedPreferences("phone_manager_prefs", Context.MODE_PRIVATE)

    var token: String?
        get() = prefs.getString(KEY_TOKEN, null)?.takeIf { it.isNotBlank() }
        set(value) {
            prefs.edit().apply {
                if (value.isNullOrBlank()) remove(KEY_TOKEN) else putString(KEY_TOKEN, value)
            }.apply()
        }

    var serverUrl: String
        get() = prefs.getString(KEY_SERVER_URL, DEFAULT_SERVER_URL)
            ?.trim()
            ?.takeIf { it.isNotEmpty() }
            ?: DEFAULT_SERVER_URL
        set(value) {
            val cleaned = normalizeUrl(value)
            prefs.edit().putString(KEY_SERVER_URL, cleaned).apply()
        }

    var lastUsername: String
        get() = prefs.getString(KEY_LAST_USER, "") ?: ""
        set(value) {
            prefs.edit().putString(KEY_LAST_USER, value.trim()).apply()
        }

    var lastSyncAt: Long
        get() = prefs.getLong(KEY_LAST_SYNC_AT, 0L)
        set(value) {
            prefs.edit().putLong(KEY_LAST_SYNC_AT, value).apply()
        }

    fun saveProfileCache(profile: UserProfile) {
        val obj = JSONObject()
            .put("username", profile.username)
            .put("balance_minutes", profile.balanceMinutes)
            .put("total_logs", profile.totalLogs)
            .put("today_add", profile.todayAdd)
            .put("today_sub", profile.todaySub)
            .put("total_add", profile.totalAdd)
            .put("total_sub", profile.totalSub)
        prefs.edit().putString(KEY_CACHE_PROFILE, obj.toString()).apply()
    }

    fun loadProfileCache(): UserProfile? {
        val raw = prefs.getString(KEY_CACHE_PROFILE, null) ?: return null
        return runCatching {
            val obj = JSONObject(raw)
            UserProfile(
                username = obj.optString("username", ""),
                balanceMinutes = obj.optInt("balance_minutes", 0),
                totalLogs = obj.optInt("total_logs", 0),
                todayAdd = obj.optInt("today_add", 0),
                todaySub = obj.optInt("today_sub", 0),
                totalAdd = obj.optInt("total_add", 0),
                totalSub = obj.optInt("total_sub", 0),
            )
        }.getOrNull()
    }

    fun saveLogsCache(logs: List<TimeLog>, total: Int) {
        val arr = JSONArray()
        for (item in logs.take(40)) {
            arr.put(
                JSONObject()
                    .put("id", item.id)
                    .put("created_at", item.createdAt)
                    .put("operation", item.operation)
                    .put("duration", item.duration)
                    .put("note", item.note)
            )
        }
        prefs.edit()
            .putString(KEY_CACHE_LOGS, arr.toString())
            .putInt(KEY_CACHE_LOGS_TOTAL, total)
            .apply()
    }

    fun loadLogsCache(): LogsPage? {
        val raw = prefs.getString(KEY_CACHE_LOGS, null) ?: return null
        return runCatching {
            val arr = JSONArray(raw)
            val list = ArrayList<TimeLog>(arr.length())
            for (i in 0 until arr.length()) {
                val obj = arr.optJSONObject(i) ?: continue
                list.add(
                    TimeLog(
                        id = obj.optLong("id"),
                        createdAt = obj.optLong("created_at"),
                        operation = obj.optString("operation", "add"),
                        duration = obj.optInt("duration", 0),
                        note = obj.optString("note", ""),
                    )
                )
            }
            val total = prefs.getInt(KEY_CACHE_LOGS_TOTAL, list.size)
            LogsPage(logs = list, total = total)
        }.getOrNull()
    }

    fun clearCache() {
        prefs.edit()
            .remove(KEY_CACHE_PROFILE)
            .remove(KEY_CACHE_LOGS)
            .remove(KEY_CACHE_LOGS_TOTAL)
            .remove(KEY_LAST_SYNC_AT)
            .apply()
    }

    fun clearSession() {
        token = null
        clearCache()
    }

    companion object {
        const val DEFAULT_SERVER_URL = "https://www.ilyk.top/shouji"
        private const val KEY_TOKEN = "auth_token"
        private const val KEY_SERVER_URL = "server_url"
        private const val KEY_LAST_USER = "last_username"
        private const val KEY_LAST_SYNC_AT = "last_sync_at"
        private const val KEY_CACHE_PROFILE = "cache_profile_json"
        private const val KEY_CACHE_LOGS = "cache_logs_json"
        private const val KEY_CACHE_LOGS_TOTAL = "cache_logs_total"

        fun normalizeUrl(raw: String): String {
            var s = raw.trim()
            if (s.isEmpty()) return DEFAULT_SERVER_URL
            if (!s.startsWith("http://", ignoreCase = true) && !s.startsWith("https://", ignoreCase = true)) {
                s = "https://$s"
            }
            return s.trimEnd('/')
        }
    }
}
