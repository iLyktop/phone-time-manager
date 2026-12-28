package top.ilyk.phone.management.ui

import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.navigationBarsPadding
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.pager.HorizontalPager
import androidx.compose.foundation.pager.rememberPagerState
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.rounded.Home
import androidx.compose.material.icons.rounded.Settings
import androidx.compose.material3.MaterialTheme
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.LocalFocusManager
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.launch
import kotlin.math.floor

@Composable
fun MainShellScreen(
    state: AppUiState,
    onRefresh: () -> Unit,
    onSearch: (String) -> Unit,
    onLoadMore: () -> Unit,
    onModifyTime: (operation: String, durationMinutes: Int, note: String, onSuccess: () -> Unit) -> Unit,
    onSaveNote: (logId: Long, note: String, onSuccess: () -> Unit) -> Unit,
    onUpdateSettings: (currentPassword: String, newUsername: String, newPassword: String, onSuccess: () -> Unit) -> Unit,
    onUpdateServerUrl: (String) -> Unit,
    onLogout: () -> Unit,
) {
    val dark = isSystemInDarkTheme()
    val focusManager = LocalFocusManager.current
    val scope = rememberCoroutineScope()

    val tabs = remember {
        listOf(
            FrostedNavTab(label = "主页", icon = Icons.Rounded.Home),
            FrostedNavTab(label = "设置", icon = Icons.Rounded.Settings),
        )
    }

    val pagerState = rememberPagerState(initialPage = 0, pageCount = { tabs.size })
    var isScrubbingBar by remember { mutableStateOf(false) }

    val pageProgress = (pagerState.currentPage + pagerState.currentPageOffsetFraction)
        .coerceIn(0f, tabs.lastIndex.toFloat())
    val bgColor = MaterialTheme.colorScheme.background

    FrostedBackdropHost(
        modifier = Modifier.fillMaxSize(),
        opaqueBg = bgColor,
        backdropContent = {
            HorizontalPager(
                state = pagerState,
                beyondViewportPageCount = 1,
                modifier = Modifier.fillMaxSize(),
            ) { page ->
                when (page) {
                    0 -> HomeScreen(
                        state = state,
                        onRefresh = onRefresh,
                        onSearch = onSearch,
                        onLoadMore = onLoadMore,
                        onModifyTime = onModifyTime,
                        onSaveNote = onSaveNote,
                    )
                    else -> SettingsScreen(
                        state = state,
                        onUpdateSettings = onUpdateSettings,
                        onUpdateServerUrl = onUpdateServerUrl,
                        onLogout = onLogout,
                    )
                }
            }
        },
        overlayContent = {
            Box(
                modifier = Modifier
                    .align(Alignment.BottomCenter)
                    .navigationBarsPadding()
                    .padding(vertical = 12.dp),
            ) {
                FrostedBottomNavBar(
                    tabs = tabs,
                    selectedIndex = pagerState.currentPage,
                    pageProgress = if (isScrubbingBar) null else pageProgress,
                    modifier = Modifier.width(180.dp),
                    onSelectIndex = { targetIdx ->
                        focusManager.clearFocus(force = true)
                        scope.launch {
                            pagerState.animateScrollToPage(targetIdx)
                        }
                    },
                    onDragStateChange = { dragging ->
                        isScrubbingBar = dragging
                        if (dragging) {
                            focusManager.clearFocus(force = true)
                        }
                    },
                    onDragProgress = { continuousPage ->
                        val clamped = continuousPage.coerceIn(0f, tabs.lastIndex.toFloat())
                        val basePage = floor(clamped).toInt().coerceIn(0, tabs.lastIndex)
                        val frac = (clamped - basePage).coerceIn(-0.5f, 0.5f)
                        scope.launch {
                            if (basePage < tabs.lastIndex && (clamped - basePage) > 0.5f) {
                                pagerState.scrollToPage(basePage + 1, (clamped - (basePage + 1)))
                            } else {
                                pagerState.scrollToPage(basePage, frac)
                            }
                        }
                    },
                    onDragEnd = { settledIdx ->
                        scope.launch {
                            pagerState.animateScrollToPage(settledIdx)
                        }
                    },
                    activeColor = if (dark) Color(0xFF60A5FA) else AppColors.BrandBlue,
                    inactiveColor = if (dark) Color(0xFF94A3B8) else Color(0xFF475569),
                    blurRadiusDp = 18.dp,
                    tintAlpha = if (dark) 0.64f else 0.62f,
                    pillHeightDp = 58f,
                    backdropColor = bgColor,
                    isDark = dark,
                )
            }
        },
    )
}
