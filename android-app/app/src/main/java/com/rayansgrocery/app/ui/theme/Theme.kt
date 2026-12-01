package com.rayansgrocery.app.ui.theme

import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.lightColorScheme
import androidx.compose.runtime.Composable
import androidx.compose.ui.graphics.Color

// Exact palette from Rayan's Grocery style.css & phase8.css
val BrandGreen = Color(0xFF2F8750)
val BrandGreenDark = Color(0xFF21683C)
val BrandGreenLight = Color(0xFFE9F5E8)
val BrandMint = Color(0xFF32844C)
val BrandPeach = Color(0xFFC17A43)
val BrandSky = Color(0xFF4D8BB3)
val BrandLavender = Color(0xFF8064B7)
val BrandDanger = Color(0xFFB64D3D)
val BrandSurface = Color(0xFFF7F9F6)
val BrandCard = Color(0xFFFFFFFF)
val BrandBorder = Color(0xFFE8EEE8)
val TextPrimary = Color(0xFF1D2A22)
val TextMuted = Color(0xFF78847B)

private val LightColors = lightColorScheme(
    primary = BrandGreen,
    onPrimary = Color.White,
    primaryContainer = BrandGreenLight,
    onPrimaryContainer = BrandGreenDark,
    secondary = BrandMint,
    onSecondary = Color.White,
    background = BrandSurface,
    onBackground = TextPrimary,
    surface = BrandCard,
    onSurface = TextPrimary,
    surfaceVariant = Color(0xFFF2F7F1),
    onSurfaceVariant = TextMuted,
    outline = BrandBorder,
    error = BrandDanger,
    onError = Color.White
)

@Composable
fun RayansGroceryTheme(content: @Composable () -> Unit) {
    MaterialTheme(
        colorScheme = LightColors,
        content = content
    )
}
