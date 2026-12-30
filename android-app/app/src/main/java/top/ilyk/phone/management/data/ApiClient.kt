package top.ilyk.phone.management.data

import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody.Companion.toRequestBody
import org.json.JSONObject
import java.io.IOException
import java.net.SocketTimeoutException
import java.net.URLEncoder
import java.net.UnknownHostException
import java.util.Calendar
import java.util.concurrent.TimeUnit

class ApiClient(private val store: SessionStore) {

    private val client = OkHttpClient.Builder()
        .connectTimeout(15, TimeUnit.SECONDS)
        .readTimeout(20, TimeUnit.SECONDS)
        .writeTimeout(20, TimeUnit.SECONDS)
        .followRedirects(true)
        .followSslRedirects(true)
        .build()

    private val jsonMediaType = "application/json; charset=utf-8".toMediaType()

    private fun buildUrl(route: String, query: Map<String, String> = emptyMap()): String {
        val base = SessionStore.normalizeUrl(store.serverUrl)
        val entry = if (base.endsWith(".php", ignoreCase = true)) base else "$base/"
        val sb = StringBuilder(entry)
        sb.append("?_r=").append(URLEncoder.encode(route, "UTF-8"))
        for ((k, v) in query) {
            sb.append('&')
                .append(URLEncoder.encode(k, "UTF-8"))
                .append('=')
                .append(URLEncoder.encode(v, "UTF-8"))
        }
        return sb.toString()
    }

    private fun extractCookieToken(setCookies: List<String>): String? {
        for (raw in setCookies) {
            val first = raw.substringBefore(';').trim()
            if (first.startsWith("sid=")) {
                val v = first.substring(4).trim()
                if (v.length == 64) return v
            }
        }
        return null
    }

    private suspend fun execute(
        route: String,
        body: JSONObject? = null,
        query: Map<String, String> = emptyMap(),
        captureToken: Boolean = false,
    ): JSONObject = withContext(Dispatchers.IO) {
        val url = buildUrl(route, query)
        val builder = Request.Builder()
            .url(url)
            .header("Accept", "application/json")

        store.token?.let { tok ->
            builder.header("X-Auth-Token", tok)
            builder.header("Authorization", "Bearer $tok")
        }

        if (body != null) {
            builder.post(body.toString().toRequestBody(jsonMediaType))
        } else {
            builder.get()
        }

        val response = try {
            client.newCall(builder.build()).execute()
        } catch (e: SocketTimeoutException) {
            throw ApiException(0, "连接服务器超时，请检查网络后重试")
        } catch (e: UnknownHostException) {
            throw ApiException(0, "无法解析服务器地址，请检查网络或服务器配置")
        } catch (e: IOException) {
            throw ApiException(0, "网络异常，请稍后重试")
        }

        response.use { res ->
            val rawBody = res.body?.string().orEmpty()
            val json = try {
                if (rawBody.isNotBlank()) JSONObject(rawBody) else JSONObject()
            } catch (_: Exception) {
                null
            }

            if (!res.isSuccessful) {
                val msg = json?.optString("error")?.takeIf { it.isNotBlank() }
                    ?: "请求失败 (HTTP ${res.code})"
                throw ApiException(res.code, msg)
            }

            val parsed = json ?: throw ApiException(res.code, "服务器返回格式异常，请确认地址正确")

            if (captureToken) {
                val tok = parsed.optString("token").takeIf { it.length == 64 }
                    ?: extractCookieToken(res.headers("Set-Cookie"))
                if (tok != null) {
                    store.token = tok
                }
            }

            parsed
        }
    }

    private fun localTodayStartMs(): Long {
        return Calendar.getInstance().apply {
            set(Calendar.HOUR_OF_DAY, 0)
            set(Calendar.MINUTE, 0)
            set(Calendar.SECOND, 0)
            set(Calendar.MILLISECOND, 0)
        }.timeInMillis
    }

    suspend fun login(username: String, password: String) {
        val payload = JSONObject()
            .put("username", username.trim())
            .put("password", password)
        execute("/api/login", body = payload, captureToken = true)
        store.lastUsername = username.trim()
    }

    suspend fun register(username: String, password: String) {
        val payload = JSONObject()
            .put("username", username.trim())
            .put("password", password)
        execute("/api/register", body = payload, captureToken = true)
        store.lastUsername = username.trim()
    }

    suspend fun logout() {
        try {
            execute("/api/logout", body = JSONObject())
        } catch (_: Exception) {
            // Clear local session regardless
        } finally {
            store.clearSession()
        }
    }

    suspend fun fetchProfile(): UserProfile {
        val obj = execute(
            route = "/api/profile",
            query = mapOf("today_start" to localTodayStartMs().toString()),
        )
        return UserProfile(
            username = obj.optString("username"),
            balanceMinutes = obj.optInt("balance_minutes", 0),
            totalLogs = obj.optInt("total_logs", 0),
            todayAdd = obj.optInt("today_add", 0),
            todaySub = obj.optInt("today_sub", 0),
            totalAdd = obj.optInt("total_add", 0),
            totalSub = obj.optInt("total_sub", 0),
        )
    }

    suspend fun modifyTime(operation: String, durationMinutes: Int, note: String): Int {
        val payload = JSONObject()
            .put("operation", operation)
            .put("duration", durationMinutes)
            .put("note", note.trim())
        val obj = execute("/api/modify", body = payload)
        return obj.optInt("newBalance", 0)
    }

    suspend fun fetchLogs(page: Int, size: Int, search: String): LogsPage {
        val obj = execute(
            route = "/api/logs",
            query = mapOf(
                "page" to page.toString(),
                "size" to size.toString(),
                "search" to search.trim(),
            ),
        )
        val arr = obj.optJSONArray("logs")
        val list = ArrayList<TimeLog>(arr?.length() ?: 0)
        if (arr != null) {
            for (i in 0 until arr.length()) {
                val item = arr.optJSONObject(i) ?: continue
                list.add(
                    TimeLog(
                        id = item.optLong("id"),
                        createdAt = item.optLong("created_at"),
                        operation = item.optString("operation", "add"),
                        duration = item.optInt("duration", 0),
                        note = item.optString("note", ""),
                    )
                )
            }
        }
        return LogsPage(logs = list, total = obj.optInt("total", list.size))
    }

    suspend fun updateLogNote(logId: Long, note: String): String {
        val payload = JSONObject()
            .put("id", logId)
            .put("note", note.trim())
        val obj = execute("/api/logs/note", body = payload)
        return obj.optString("note", note.trim())
    }

    suspend fun updateSettings(currentPassword: String, newUsername: String, newPassword: String) {
        val payload = JSONObject()
            .put("currentPassword", currentPassword)
            .put("newUsername", newUsername.trim())
            .put("newPassword", newPassword)
        execute("/api/settings", body = payload)
        if (newUsername.trim().isNotEmpty()) {
            store.lastUsername = newUsername.trim()
        }
        store.clearSession()
    }
}
