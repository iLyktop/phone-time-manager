package top.ilyk.phone.management.ui

import android.graphics.RenderEffect
import android.graphics.Shader
import android.os.Build
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.Stable
import androidx.compose.runtime.compositionLocalOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.draw.drawWithContent
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Shape
import androidx.compose.ui.graphics.asComposeRenderEffect
import androidx.compose.ui.graphics.drawscope.clipRect
import androidx.compose.ui.graphics.drawscope.translate
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.graphics.layer.GraphicsLayer
import androidx.compose.ui.graphics.layer.drawLayer
import androidx.compose.ui.graphics.rememberGraphicsLayer
import androidx.compose.ui.layout.LayoutCoordinates
import androidx.compose.ui.layout.onGloballyPositioned
import androidx.compose.ui.layout.positionInRoot
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp

/**
 * 轻量毛玻璃背景状态：用于将底层页面内容录制到硬件 GraphicsLayer，供上层悬浮毛玻璃容器实时模糊采样。
 */
@Stable
data class FrostedBackdropState(
    val layer: GraphicsLayer,
    val originInRoot: () -> Offset,
    val invalidateTick: () -> Int = { 0 },
    val hostCoords: () -> LayoutCoordinates? = { null }
)

val LocalFrostedBackdropState = compositionLocalOf<FrostedBackdropState?> { null }

private class BackdropCoordsHolder(
    var coords: LayoutCoordinates? = null
)

private fun safeLocalPositionOf(
    host: LayoutCoordinates?,
    target: LayoutCoordinates?
): Offset? {
    if (host == null || target == null || !host.isAttached || !target.isAttached) return null
    return runCatching { host.localPositionOf(target, Offset.Zero) }.getOrNull()
}

/**
 * 毛玻璃背景录制宿主容器：
 * - Android 12+ (API 31+)：将 [backdropContent] 录制进硬件 [GraphicsLayer]，并通过 CompositionLocal
 *   提供给 [overlayContent] 中的 [FrostedGlassBackdropBox] / [FrostedBottomNavBar] 做单趟硬件高斯模糊。
 * - Android 7~11：零额外开销透传，悬浮组件自动平滑降级为半透明磨砂渐变。
 */
@Composable
fun FrostedBackdropHost(
    modifier: Modifier = Modifier,
    enabled: Boolean = true,
    opaqueBg: Color = Color(0xFFF3F6FC),
    backdropContent: @Composable BoxScope.() -> Unit,
    overlayContent: @Composable BoxScope.() -> Unit
) {
    val active = enabled && Build.VERSION.SDK_INT >= Build.VERSION_CODES.S

    if (!active) {
        Box(modifier = modifier) {
            backdropContent()
            overlayContent()
        }
        return
    }

    val backdropLayer = rememberGraphicsLayer()
    val coordsHolder = remember { BackdropCoordsHolder() }
    val originState = remember { mutableStateOf(Offset.Zero) }
    val redrawTick = remember { mutableIntStateOf(0) }
    val backdropState = remember(backdropLayer) {
        FrostedBackdropState(
            layer = backdropLayer,
            originInRoot = { originState.value },
            invalidateTick = { redrawTick.intValue },
            hostCoords = { coordsHolder.coords }
        )
    }

    Box(modifier = modifier) {
        Box(
            modifier = Modifier
                .matchParentSize()
                .onGloballyPositioned { coords ->
                    if (!coords.isAttached) return@onGloballyPositioned
                    coordsHolder.coords = coords
                    val next = runCatching { coords.positionInRoot() }.getOrNull() ?: return@onGloballyPositioned
                    if (originState.value != next) {
                        originState.value = next
                    }
                }
                .drawWithContent {
                    if (size.width >= 1f && size.height >= 1f && !backdropLayer.isReleased) {
                        @Suppress("UNUSED_VARIABLE")
                        val tick = redrawTick.intValue
                        runCatching {
                            backdropLayer.record {
                                drawRect(opaqueBg)
                                this@drawWithContent.drawContent()
                            }
                        }
                        if (backdropLayer.size.width > 0 && backdropLayer.size.height > 0) {
                            runCatching { drawLayer(backdropLayer) }.onFailure { drawContent() }
                        } else {
                            drawContent()
                        }
                    } else {
                        drawContent()
                    }
                },
            content = backdropContent
        )
        CompositionLocalProvider(LocalFrostedBackdropState provides backdropState) {
            overlayContent()
        }
    }
}

/**
 * 轻量毛玻璃背景层（支持浅色/深色主题）：
 * - Android 12+ (API 31+)：单趟系统硬件高斯模糊实时模糊下方内容 + 柔和半透明遮罩 + 晶透高光边；
 * - Android 7~11：自动平滑退化为高质感半透明磨砂渐变。
 */
@Composable
fun FrostedGlassBackdropBox(
    shape: Shape,
    modifier: Modifier = Modifier,
    blurRadiusDp: Dp = 16.dp,
    tintAlpha: Float = 0.62f,
    backdropColor: Color = Color(0xFFF3F6FC),
    isDark: Boolean = false,
    content: @Composable BoxScope.() -> Unit = {}
) {
    val backdrop = LocalFrostedBackdropState.current
    val density = LocalDensity.current
    val surfaceCoordsHolder = remember { BackdropCoordsHolder() }
    val posInRootState = remember { mutableStateOf(Offset.Zero) }

    val borderBrush = remember(isDark) {
        if (isDark) {
            Brush.linearGradient(
                colors = listOf(
                    Color.White.copy(alpha = 0.28f),
                    Color(0xFF475569).copy(alpha = 0.35f),
                    Color.White.copy(alpha = 0.16f)
                )
            )
        } else {
            Brush.linearGradient(
                colors = listOf(
                    Color.White.copy(alpha = 0.95f),
                    Color(0xFFDDE6F5).copy(alpha = 0.65f),
                    Color.White.copy(alpha = 0.82f)
                )
            )
        }
    }
    val overlayTintBrush = remember(tintAlpha, isDark) {
        if (isDark) {
            Brush.linearGradient(
                colors = listOf(
                    Color(0xFF1E293B).copy(alpha = tintAlpha.coerceIn(0.45f, 0.85f)),
                    Color(0xFF0F172A).copy(alpha = (tintAlpha - 0.06f).coerceIn(0.40f, 0.80f))
                )
            )
        } else {
            Brush.linearGradient(
                colors = listOf(
                    Color.White.copy(alpha = tintAlpha),
                    Color(0xFFF4F7FD).copy(alpha = (tintAlpha - 0.08f).coerceAtLeast(0.42f))
                )
            )
        }
    }
    val fallbackBrush = remember(tintAlpha, isDark) {
        if (isDark) {
            Brush.linearGradient(
                colors = listOf(
                    Color(0xFF1E293B).copy(alpha = (tintAlpha + 0.24f).coerceAtMost(0.94f)),
                    Color(0xFF0F172A).copy(alpha = (tintAlpha + 0.18f).coerceAtMost(0.90f))
                )
            )
        } else {
            Brush.linearGradient(
                colors = listOf(
                    Color.White.copy(alpha = (tintAlpha + 0.24f).coerceAtMost(0.95f)),
                    Color(0xFFF1F5FD).copy(alpha = (tintAlpha + 0.16f).coerceAtMost(0.90f))
                )
            )
        }
    }

    Box(
        modifier = modifier
            .clip(shape)
            .onGloballyPositioned { coords ->
                if (!coords.isAttached) return@onGloballyPositioned
                surfaceCoordsHolder.coords = coords
                val next = runCatching { coords.positionInRoot() }.getOrNull() ?: return@onGloballyPositioned
                if (posInRootState.value != next) {
                    posInRootState.value = next
                }
            }
            .border(0.95.dp, borderBrush, shape)
    ) {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S && backdrop != null) {
            val blurPx = with(density) { blurRadiusDp.toPx() }.coerceAtLeast(1f)
            val blurEffect = remember(blurPx) {
                RenderEffect.createBlurEffect(blurPx, blurPx, Shader.TileMode.CLAMP).asComposeRenderEffect()
            }
            Box(
                modifier = Modifier
                    .matchParentSize()
                    .graphicsLayer {
                        renderEffect = blurEffect
                        clip = true
                    }
                    .drawBehind {
                        if (size.width < 1f || size.height < 1f) return@drawBehind
                        drawRect(backdropColor)
                        @Suppress("UNUSED_VARIABLE")
                        val refreshTick = backdrop.invalidateTick()
                        @Suppress("UNUSED_VARIABLE")
                        val trackedPos = posInRootState.value
                        val bLayer = backdrop.layer
                        if (!bLayer.isReleased && bLayer.size.width > 0 && bLayer.size.height > 0) {
                            val rel = safeLocalPositionOf(backdrop.hostCoords(), surfaceCoordsHolder.coords)
                            if (rel != null) {
                                clipRect {
                                    translate(left = -rel.x, top = -rel.y) {
                                        runCatching { drawLayer(bLayer) }
                                    }
                                }
                            }
                        }
                    }
            )
            Box(
                modifier = Modifier
                    .matchParentSize()
                    .background(overlayTintBrush)
            )
        } else {
            Box(
                modifier = Modifier
                    .matchParentSize()
                    .background(fallbackBrush)
            )
        }
        content()
    }
}
