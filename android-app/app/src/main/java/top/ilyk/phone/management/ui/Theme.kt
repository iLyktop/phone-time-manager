package top.ilyk.phone.management.ui

import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Typography
import androidx.compose.material3.darkColorScheme
import androidx.compose.material3.lightColorScheme
import androidx.compose.runtime.Composable
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.sp

object AppColors {
    val BrandBlue = Color(0xFF2563EB)
    val BrandIndigo = Color(0xFF4F46E5)
    val BrandViolet = Color(0xFF6366F1)

    val AddGreen = Color(0xFF059669)
    val AddGreenLightBg = Color(0xFFECFDF5)
    val AddGreenDark = Color(0xFF34D399)
    val AddGreenDarkBg = Color(0xFF064E3B)

    val SubRed = Color(0xFFE11D48)
    val SubRedLightBg = Color(0xFFFFF1F2)
    val SubRedDark = Color(0xFFFB7185)
    val SubRedDarkBg = Color(0xFF4C0519)

    val LightBg = Color(0xFFF3F6FC)
    val LightSurface = Color(0xFFFFFFFF)
    val LightSurfaceAlt = Color(0xFFEBF0FA)
    val LightOutline = Color(0xFFE2E8F0)
    val LightTextPrimary = Color(0xFF0F172A)
    val LightTextSecondary = Color(0xFF64748B)

    val DarkBg = Color(0xFF0B1120)
    val DarkSurface = Color(0xFF151F32)
    val DarkSurfaceAlt = Color(0xFF1E293B)
    val DarkOutline = Color(0xFF273549)
    val DarkTextPrimary = Color(0xFFF8FAFC)
    val DarkTextSecondary = Color(0xFF94A3B8)
}

private val LightColorScheme = lightColorScheme(
    primary = AppColors.BrandBlue,
    onPrimary = Color.White,
    primaryContainer = Color(0xFFDBEAFE),
    onPrimaryContainer = Color(0xFF1E3A8A),
    secondary = AppColors.BrandIndigo,
    onSecondary = Color.White,
    background = AppColors.LightBg,
    onBackground = AppColors.LightTextPrimary,
    surface = AppColors.LightSurface,
    onSurface = AppColors.LightTextPrimary,
    surfaceVariant = AppColors.LightSurfaceAlt,
    onSurfaceVariant = AppColors.LightTextSecondary,
    outline = AppColors.LightOutline,
    outlineVariant = AppColors.LightOutline,
    error = AppColors.SubRed,
    onError = Color.White,
    errorContainer = AppColors.SubRedLightBg,
    onErrorContainer = Color(0xFF9F1239),
)

private val DarkColorScheme = darkColorScheme(
    primary = Color(0xFF60A5FA),
    onPrimary = Color(0xFF0B1120),
    primaryContainer = Color(0xFF1E3A8A),
    onPrimaryContainer = Color(0xFFDBEAFE),
    secondary = Color(0xFF818CF8),
    onSecondary = Color(0xFF0B1120),
    background = AppColors.DarkBg,
    onBackground = AppColors.DarkTextPrimary,
    surface = AppColors.DarkSurface,
    onSurface = AppColors.DarkTextPrimary,
    surfaceVariant = AppColors.DarkSurfaceAlt,
    onSurfaceVariant = AppColors.DarkTextSecondary,
    outline = AppColors.DarkOutline,
    outlineVariant = AppColors.DarkOutline,
    error = AppColors.SubRedDark,
    onError = Color(0xFF4C0519),
    errorContainer = AppColors.SubRedDarkBg,
    onErrorContainer = Color(0xFFFECDD3),
)

private val AppTypography = Typography(
    headlineLarge = TextStyle(fontSize = 32.sp, fontWeight = FontWeight.Bold, letterSpacing = (-0.5).sp),
    headlineMedium = TextStyle(fontSize = 24.sp, fontWeight = FontWeight.Bold, letterSpacing = (-0.3).sp),
    titleLarge = TextStyle(fontSize = 20.sp, fontWeight = FontWeight.SemiBold),
    titleMedium = TextStyle(fontSize = 16.sp, fontWeight = FontWeight.SemiBold),
    bodyLarge = TextStyle(fontSize = 15.sp, lineHeight = 22.sp),
    bodyMedium = TextStyle(fontSize = 14.sp, lineHeight = 20.sp),
    labelLarge = TextStyle(fontSize = 14.sp, fontWeight = FontWeight.SemiBold),
    labelMedium = TextStyle(fontSize = 12.sp, fontWeight = FontWeight.Medium),
)

@Composable
fun PhoneManagerTheme(
    darkTheme: Boolean = isSystemInDarkTheme(),
    content: @Composable () -> Unit,
) {
    MaterialTheme(
        colorScheme = if (darkTheme) DarkColorScheme else LightColorScheme,
        typography = AppTypography,
        content = content,
    )
}
