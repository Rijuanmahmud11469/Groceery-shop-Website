package com.rayansgrocery.app.data

import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale
import java.util.TimeZone

object DateUtils {
    val DHAKA_TZ: TimeZone = TimeZone.getTimeZone("Asia/Dhaka")
    private val UTC_TZ: TimeZone = TimeZone.getTimeZone("UTC")

    fun todayYmd(): String {
        val fmt = SimpleDateFormat("yyyy-MM-dd", Locale.US)
        fmt.timeZone = DHAKA_TZ
        return fmt.format(Date())
    }

    fun todayCompact(): String {
        val fmt = SimpleDateFormat("yyyyMMdd", Locale.US)
        fmt.timeZone = DHAKA_TZ
        return fmt.format(Date())
    }

    fun nowUtcSql(): String {
        val fmt = SimpleDateFormat("yyyy-MM-dd HH:mm:ss", Locale.US)
        fmt.timeZone = UTC_TZ
        return fmt.format(Date())
    }

    fun currentMonthYm(): String = todayYmd().substring(0, 7)

    fun firstOfMonthYmd(): String = todayYmd().substring(0, 7) + "-01"

    fun dayNameUpper(): String {
        val fmt = SimpleDateFormat("EEEE, dd MMM yyyy", Locale.US)
        fmt.timeZone = DHAKA_TZ
        return fmt.format(Date()).uppercase(Locale.US)
    }

    fun isValidYmd(s: String): Boolean {
        if (!Regex("""^\d{4}-\d{2}-\d{2}$""").matches(s)) return false
        return try {
            val fmt = SimpleDateFormat("yyyy-MM-dd", Locale.US)
            fmt.isLenient = false
            fmt.parse(s) != null
        } catch (_: Exception) {
            false
        }
    }

    fun parseUtcSqlMillis(raw: String?): Long {
        if (raw.isNullOrBlank()) return 0L
        return try {
            val fmt = SimpleDateFormat("yyyy-MM-dd HH:mm:ss", Locale.US)
            fmt.timeZone = UTC_TZ
            fmt.parse(raw.trim())?.time ?: 0L
        } catch (_: Exception) {
            try {
                val fmt = SimpleDateFormat("yyyy-MM-dd", Locale.US)
                fmt.timeZone = DHAKA_TZ
                fmt.parse(raw.trim())?.time ?: 0L
            } catch (_: Exception) {
                0L
            }
        }
    }

    fun formatUtcToDhaka(raw: String?, pattern: String = "dd MMM yyyy, hh:mm a"): String {
        val ms = parseUtcSqlMillis(raw)
        if (ms <= 0L) return raw ?: "—"
        val fmt = SimpleDateFormat(pattern, Locale.US)
        fmt.timeZone = DHAKA_TZ
        return fmt.format(Date(ms))
    }

    fun formatYmdFriendly(ymd: String): String {
        return try {
            val inFmt = SimpleDateFormat("yyyy-MM-dd", Locale.US)
            inFmt.timeZone = DHAKA_TZ
            val d = inFmt.parse(ymd) ?: return ymd
            val outFmt = SimpleDateFormat("EEEE, dd MMM yyyy", Locale.US)
            outFmt.timeZone = DHAKA_TZ
            outFmt.format(d)
        } catch (_: Exception) {
            ymd
        }
    }

    fun money(amount: Double, symbol: String = "৳"): String {
        return "$symbol${String.format(Locale.US, "%,.2f", amount)}"
    }

    fun qtyFmt(qty: Double): String {
        val formatted = String.format(Locale.US, "%.3f", qty).trimEnd('0').trimEnd('.')
        return if (formatted.isEmpty() || formatted == "-0") "0" else formatted
    }
}
