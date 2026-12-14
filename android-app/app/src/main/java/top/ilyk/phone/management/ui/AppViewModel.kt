package top.ilyk.phone.management.ui

import android.app.Application
import androidx.lifecycle.AndroidViewModel
import androidx.lifecycle.viewModelScope
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.update
import kotlinx.coroutines.launch
import top.ilyk.phone.management.data.ApiClient
import top.ilyk.phone.management.data.ApiException
import top.ilyk.phone.management.data.SessionStore
import top.ilyk.phone.management.data.TimeLog
import top.ilyk.phone.management.data.UserProfile
import java.text.SimpleDateFormat
import java.util.Calendar
import java.util.Date
import java.util.Locale

enum class AppScreen { Splash, Auth, Home }

data class AppUiState(
    val screen: AppScreen = AppScreen.Splash,
    val profile: UserProfile = UserProfile(),
    val logs: List<TimeLog> = emptyList(),
    val totalLogs: Int = 0,
    val page: Int = 1,
    val hasMore: Boolean = false,
    val searchQuery: String = "",
    val isRefreshing: Boolean = false,
    val isLoadingLogs: Boolean = false,
    val isLoadingMore: Boolean = false,
    val isAuthBusy: Boolean = false,
    val isSubmitting: Boolean = false,
    val authError: String? = null,
    val snackbarMessage: String? = null,
    val serverUrl: String = SessionStore.DEFAULT_SERVER_URL,
    val lastUsername: String = "",
)

fun formatDurationShort(minutes: Int): String {
    val safe = minutes.coerceAtLeast(0)
    val h = safe / 60
    val m = safe % 60
    return when {
        h > 0 && m > 0 -> "${h}小时${m}分"
        h > 0 -> "${h}小时"
        else -> "${m}分钟"
    }
}

fun formatDurationCompact(minutes: Int): String {
    val safe = minutes.coerceAtLeast(0)
    val h = safe / 60
    val m = safe % 60
    return when {
        h > 0 && m > 0 -> "${h}时${m}分"
        h > 0 -> "${h}时"
        else -> "${m}分"
    }
}

fun formatSmartTime(epochMs: Long): String {
    if (epochMs <= 0L) return ""
    val now = Calendar.getInstance()
    val target = Calendar.getInstance().apply { timeInMillis = epochMs }

    val sameYear = now.get(Calendar.YEAR) == target.get(Calendar.YEAR)
    val sameDay = sameYear && now.get(Calendar.DAY_OF_YEAR) == target.get(Calendar.DAY_OF_YEAR)

    val yesterday = Calendar.getInstance().apply { add(Calendar.DAY_OF_YEAR, -1) }
    val isYesterday = yesterday.get(Calendar.YEAR) == target.get(Calendar.YEAR) &&
        yesterday.get(Calendar.DAY_OF_YEAR) == target.get(Calendar.DAY_OF_YEAR)

    val hm = SimpleDateFormat("HH:mm", Locale.getDefault()).format(Date(epochMs))
    return when {
        sameDay -> "今天 $hm"
        isYesterday -> "昨天 $hm"
        sameYear -> SimpleDateFormat("MM-dd HH:mm", Locale.getDefault()).format(Date(epochMs))
        else -> SimpleDateFormat("yyyy-MM-dd HH:mm", Locale.getDefault()).format(Date(epochMs))
    }
}

class AppViewModel(application: Application) : AndroidViewModel(application) {
    private val store = SessionStore(application)
    private val api = ApiClient(store)

    private val _state = MutableStateFlow(
        AppUiState(
            serverUrl = store.serverUrl,
            lastUsername = store.lastUsername,
        )
    )
    val state: StateFlow<AppUiState> = _state.asStateFlow()

    private val pageSize = 20

    init {
        bootstrap()
    }

    fun consumeSnackbar() {
        _state.update { it.copy(snackbarMessage = null) }
    }

    fun clearAuthError() {
        _state.update { it.copy(authError = null) }
    }

    private fun handleError(e: Exception, fallbackToAuthMessage: Boolean = false) {
        if (e is ApiException && e.unauthorized) {
            store.clearSession()
            _state.update {
                it.copy(
                    screen = AppScreen.Auth,
                    isRefreshing = false,
                    isLoadingLogs = false,
                    isLoadingMore = false,
                    isSubmitting = false,
                    isAuthBusy = false,
                    snackbarMessage = e.message.ifBlank { "登录已过期，请重新登录" },
                )
            }
            return
        }
        val msg = e.message?.takeIf { it.isNotBlank() } ?: "操作失败，请稍后重试"
        _state.update {
            it.copy(
                isRefreshing = false,
                isLoadingLogs = false,
                isLoadingMore = false,
                isSubmitting = false,
                isAuthBusy = false,
                authError = if (fallbackToAuthMessage) msg else it.authError,
                snackbarMessage = if (!fallbackToAuthMessage) msg else it.snackbarMessage,
            )
        }
    }

    private fun bootstrap() {
        if (store.token == null) {
            _state.update { it.copy(screen = AppScreen.Auth) }
            return
        }
        viewModelScope.launch {
            try {
                val profile = api.fetchProfile()
                val page = api.fetchLogs(page = 1, size = pageSize, search = "")
                _state.update {
                    it.copy(
                        screen = AppScreen.Home,
                        profile = profile,
                        logs = page.logs,
                        totalLogs = page.total,
                        page = 1,
                        hasMore = page.logs.size < page.total,
                    )
                }
            } catch (e: Exception) {
                if (e is ApiException && e.unauthorized) {
                    store.clearSession()
                    _state.update { it.copy(screen = AppScreen.Auth) }
                } else {
                    _state.update {
                        it.copy(
                            screen = AppScreen.Auth,
                            authError = e.message ?: "无法连接服务器，请稍后重试",
                        )
                    }
                }
            }
        }
    }

    fun authenticate(isLogin: Boolean, username: String, password: String) {
        val u = username.trim()
        if (u.isEmpty() || password.isEmpty()) {
            _state.update { it.copy(authError = "请填写完整账号和密码") }
            return
        }
        if (!isLogin && u.length < 2) {
            _state.update { it.copy(authError = "用户名至少需要 2 个字符") }
            return
        }
        if (!isLogin && password.length < 6) {
            _state.update { it.copy(authError = "密码至少需要 6 位") }
            return
        }
        if (_state.value.isAuthBusy) return

        viewModelScope.launch {
            _state.update { it.copy(isAuthBusy = true, authError = null) }
            try {
                if (isLogin) api.login(u, password) else api.register(u, password)
                val profile = api.fetchProfile()
                val page = api.fetchLogs(page = 1, size = pageSize, search = "")
                _state.update {
                    it.copy(
                        screen = AppScreen.Home,
                        isAuthBusy = false,
                        authError = null,
                        profile = profile,
                        logs = page.logs,
                        totalLogs = page.total,
                        page = 1,
                        searchQuery = "",
                        hasMore = page.logs.size < page.total,
                        lastUsername = store.lastUsername,
                        snackbarMessage = if (isLogin) "欢迎回来，${profile.username}" else "注册成功，欢迎使用",
                    )
                }
            } catch (e: Exception) {
                handleError(e, fallbackToAuthMessage = true)
            }
        }
    }

    fun refreshAll() {
        if (_state.value.isRefreshing) return
        val search = _state.value.searchQuery
        viewModelScope.launch {
            _state.update { it.copy(isRefreshing = true) }
            try {
                val profile = api.fetchProfile()
                val page = api.fetchLogs(page = 1, size = pageSize, search = search)
                _state.update {
                    it.copy(
                        isRefreshing = false,
                        profile = profile,
                        logs = page.logs,
                        totalLogs = page.total,
                        page = 1,
                        hasMore = page.logs.size < page.total,
                    )
                }
            } catch (e: Exception) {
                handleError(e)
            }
        }
    }

    fun searchLogs(query: String) {
        viewModelScope.launch {
            _state.update { it.copy(searchQuery = query, isLoadingLogs = true) }
            try {
                val page = api.fetchLogs(page = 1, size = pageSize, search = query)
                _state.update {
                    it.copy(
                        isLoadingLogs = false,
                        logs = page.logs,
                        totalLogs = page.total,
                        page = 1,
                        hasMore = page.logs.size < page.total,
                    )
                }
            } catch (e: Exception) {
                handleError(e)
            }
        }
    }

    fun loadMoreLogs() {
        val cur = _state.value
        if (cur.isLoadingMore || cur.isLoadingLogs || !cur.hasMore) return
        val nextPage = cur.page + 1
        viewModelScope.launch {
            _state.update { it.copy(isLoadingMore = true) }
            try {
                val res = api.fetchLogs(page = nextPage, size = pageSize, search = cur.searchQuery)
                val merged = (cur.logs + res.logs).distinctBy { it.id }
                _state.update {
                    it.copy(
                        isLoadingMore = false,
                        logs = merged,
                        totalLogs = res.total,
                        page = nextPage,
                        hasMore = merged.size < res.total && res.logs.isNotEmpty(),
                    )
                }
            } catch (e: Exception) {
                handleError(e)
            }
        }
    }

    fun modifyTime(operation: String, durationMinutes: Int, note: String, onSuccess: () -> Unit) {
        if (_state.value.isSubmitting) return
        viewModelScope.launch {
            _state.update { it.copy(isSubmitting = true) }
            try {
                api.modifyTime(operation, durationMinutes, note)
                val profile = api.fetchProfile()
                val page = api.fetchLogs(page = 1, size = pageSize, search = _state.value.searchQuery)
                val verb = if (operation == "add") "已增加" else "已减少"
                _state.update {
                    it.copy(
                        isSubmitting = false,
                        profile = profile,
                        logs = page.logs,
                        totalLogs = page.total,
                        page = 1,
                        hasMore = page.logs.size < page.total,
                        snackbarMessage = "$verb ${formatDurationShort(durationMinutes)}",
                    )
                }
                onSuccess()
            } catch (e: Exception) {
                handleError(e)
            }
        }
    }

    fun saveLogNote(logId: Long, note: String, onSuccess: () -> Unit) {
        if (_state.value.isSubmitting) return
        viewModelScope.launch {
            _state.update { it.copy(isSubmitting = true) }
            try {
                val savedNote = api.updateLogNote(logId, note)
                _state.update { cur ->
                    cur.copy(
                        isSubmitting = false,
                        logs = cur.logs.map { if (it.id == logId) it.copy(note = savedNote) else it },
                        snackbarMessage = if (savedNote.isEmpty()) "备注已清除" else "备注已保存",
                    )
                }
                onSuccess()
            } catch (e: Exception) {
                handleError(e)
            }
        }
    }

    fun updateSettings(
        currentPassword: String,
        newUsername: String,
        newPassword: String,
        onSuccess: () -> Unit,
    ) {
        if (_state.value.isSubmitting) return
        viewModelScope.launch {
            _state.update { it.copy(isSubmitting = true) }
            try {
                api.updateSettings(currentPassword, newUsername, newPassword)
                _state.update {
                    it.copy(
                        isSubmitting = false,
                        screen = AppScreen.Auth,
                        logs = emptyList(),
                        lastUsername = store.lastUsername,
                        snackbarMessage = "账号信息已更新，请重新登录",
                    )
                }
                onSuccess()
            } catch (e: Exception) {
                handleError(e)
            }
        }
    }

    fun updateServerUrl(rawUrl: String) {
        store.serverUrl = rawUrl
        _state.update {
            it.copy(
                serverUrl = store.serverUrl,
                snackbarMessage = "服务器地址已更新",
            )
        }
    }

    fun logout() {
        viewModelScope.launch {
            api.logout()
            _state.update {
                it.copy(
                    screen = AppScreen.Auth,
                    logs = emptyList(),
                    profile = UserProfile(),
                    searchQuery = "",
                    snackbarMessage = "已退出登录",
                )
            }
        }
    }
}
