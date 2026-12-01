package com.rayansgrocery.app.data

object BarcodeUtils {
    fun barcodeProblem(raw: String): String {
        val code = raw.trim()
        if (code.isEmpty()) return ""
        if (code.all { it.isDigit() }) {
            when (code.length) {
                8 -> if (!validGtinCheckDigit(code)) return "EAN-8 check digit is wrong. Re-scan the packaging barcode."
                12 -> if (!validGtinCheckDigit(code)) return "UPC-A check digit is wrong. Re-scan the packaging barcode."
                13 -> if (!validGtinCheckDigit(code)) return "EAN-13 check digit is wrong. Re-scan the packaging barcode."
            }
        }
        if (code.length > 40) return "Barcode is too long (maximum 40 characters)."
        if (code.any { it.code < 32 || it.code > 126 }) {
            return "Barcode may only contain English letters, digits and standard symbols."
        }
        return ""
    }

    fun validGtinCheckDigit(digits: String): Boolean {
        if (digits.length < 2 || !digits.all { it.isDigit() }) return false
        val body = digits.dropLast(1)
        val expected = computeGtinCheckDigit(body)
        return (digits.last() - '0') == expected
    }

    fun computeGtinCheckDigit(body: String): Int {
        var sum = 0
        // From right to left on body, odd positions (1st from right) have weight 3, even have weight 1
        for (i in body.indices) {
            val d = body[body.length - 1 - i] - '0'
            sum += if (i % 2 == 0) d * 3 else d
        }
        return (10 - (sum % 10)) % 10
    }

    fun instoreEan13(productId: Long): String {
        val body = "20" + productId.toString().padStart(10, '0').takeLast(10)
        return body + computeGtinCheckDigit(body).toString()
    }

    fun barcodeSymbology(code: String): String {
        val c = code.trim()
        return when {
            c.length == 13 && c.all { it.isDigit() } && validGtinCheckDigit(c) -> "EAN-13"
            c.length == 12 && c.all { it.isDigit() } && validGtinCheckDigit(c) -> "UPC-A"
            c.length == 8 && c.all { it.isDigit() } && validGtinCheckDigit(c) -> "EAN-8"
            else -> "Code 128"
        }
    }

    fun isPrintable(code: String): Boolean {
        val c = code.trim()
        return c.isNotEmpty() && c.length <= 40 && c.all { it.code in 32..126 }
    }

    fun formatBangladeshWhatsAppPhone(raw: String): String {
        val digits = raw.filter { it.isDigit() }
        return when {
            digits.startsWith("880") && digits.length >= 13 -> digits
            digits.startsWith("01") && digits.length == 11 -> "88$digits"
            digits.startsWith("1") && digits.length == 10 -> "880$digits"
            else -> ""
        }
    }

    // ---- Pure-Kotlin Barcode Bar Encoders (returns BooleanArray: true=bar, false=space) ----

    private val EAN_L = arrayOf(
        "0001101", "0011001", "0010011", "0111101", "0100011",
        "0110001", "0101111", "0111011", "0110111", "0001011"
    )
    private val EAN_G = arrayOf(
        "0100111", "0110011", "0011011", "0100001", "0011101",
        "0111001", "0000101", "0010001", "0001001", "0010111"
    )
    private val EAN_R = arrayOf(
        "1110010", "1100110", "1101100", "1000010", "1011100",
        "1001110", "1010000", "1000100", "1001000", "1110100"
    )
    private val EAN13_PARITY = arrayOf(
        "LLLLLL", "LLGLGG", "LLGGLG", "LLGGGL", "LGLLGG",
        "LGGLLG", "LGGGLL", "LGLGLG", "LGLGGL", "LGGLGL"
    )

    // Code 128 patterns (indices 0..106)
    private val CODE128_PATTERNS = arrayOf(
        "11011001100", "11001101100", "11001100110", "10010011000", "10010001100",
        "10001001100", "10011001000", "10011000100", "10001100100", "11001001000",
        "11001000100", "11000100100", "10110011100", "10011011100", "10011001110",
        "10111001100", "10011101100", "10011100110", "11001110010", "11001011100",
        "11001001110", "11011100100", "11001110100", "11101101110", "11101001100",
        "11100101100", "11100100110", "11101100100", "11100110100", "11100110010",
        "11011011000", "11011000110", "11000110110", "10100011000", "10001011000",
        "10001000110", "10110001000", "10001101000", "10001100010", "11010001000",
        "11000101000", "11000100010", "10110111000", "10110001110", "10001101110",
        "10111011000", "10111000110", "10001110110", "11101110110", "11010001110",
        "11000101110", "11011101000", "11011100010", "11011101110", "11101011000",
        "11101000110", "11100010110", "11101101000", "11101100010", "11100011010",
        "11101111010", "11001000010", "11110001010", "10100110000", "10100001100",
        "10010110000", "10010000110", "10000101100", "10000100110", "10110010000",
        "10110000100", "10011010000", "10011000010", "10000110100", "10000110010",
        "11000010010", "11001010000", "11110111010", "11000010100", "10001111010",
        "10100111100", "10010111100", "10010011110", "10111100100", "10011110100",
        "10011110010", "11110100100", "11110010100", "11110010010", "11011011110",
        "11011110110", "11110110110", "10101111000", "10100011110", "10001011110",
        "10111101000", "10111100010", "11110101000", "11110100010", "10111011110",
        "10111101110", "11101011110", "11110101110", "11010000100", "11010010000",
        "11010011100", "1100011101011"
    )

    fun encodeBars(rawCode: String): BooleanArray {
        val code = rawCode.trim()
        val (pattern, qLeft, qRight) = when (barcodeSymbology(code)) {
            "EAN-13" -> Triple(encodeEan13(code), 11, 7)
            "UPC-A" -> Triple(encodeEan13("0$code"), 11, 7)
            "EAN-8" -> Triple(encodeEan8(code), 7, 7)
            else -> Triple(encodeCode128(code), 10, 10)
        }
        val full = "0".repeat(qLeft) + pattern + "0".repeat(qRight)
        return BooleanArray(full.length) { full[it] == '1' }
    }

    private fun encodeEan13(digits: String): String {
        val first = digits[0] - '0'
        val parity = EAN13_PARITY[first]
        val sb = StringBuilder("101")
        for (i in 1..6) {
            val d = digits[i] - '0'
            sb.append(if (parity[i - 1] == 'L') EAN_L[d] else EAN_G[d])
        }
        sb.append("01010")
        for (i in 7..12) {
            sb.append(EAN_R[digits[i] - '0'])
        }
        sb.append("101")
        return sb.toString()
    }

    private fun encodeEan8(digits: String): String {
        val sb = StringBuilder("101")
        for (i in 0..3) sb.append(EAN_L[digits[i] - '0'])
        sb.append("01010")
        for (i in 4..7) sb.append(EAN_R[digits[i] - '0'])
        sb.append("101")
        return sb.toString()
    }

    private fun encodeCode128(text: String): String {
        val values = mutableListOf<Int>()
        if (text.length >= 4 && text.length % 2 == 0 && text.all { it.isDigit() }) {
            values.add(105) // Start Code C
            for (i in text.indices step 2) {
                values.add(text.substring(i, i + 2).toInt())
            }
        } else {
            values.add(104) // Start Code B
            for (ch in text) {
                values.add((ch.code - 32).coerceIn(0, 95))
            }
        }
        var checksum = values[0]
        for (i in 1 until values.size) {
            checksum += values[i] * i
        }
        values.add(checksum % 103)
        values.add(106) // Stop
        return values.joinToString("") { CODE128_PATTERNS[it] }
    }
}
