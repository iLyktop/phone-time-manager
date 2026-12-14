package top.ilyk.phone.management.data

import android.content.Context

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

    fun clearSession() {
        token = null
    }

    companion object {
        const val DEFAULT_SERVER_URL = "https://www.ilyk.top/shouji"
        private const val KEY_TOKEN = "auth_token"
        private const val KEY_SERVER_URL = "server_url"
        private const val KEY_LAST_USER = "last_username"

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
