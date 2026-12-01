package com.rayansgrocery.app

import com.rayansgrocery.app.data.AppPage
import com.rayansgrocery.app.data.BarcodeUtils
import com.rayansgrocery.app.data.Permissions
import com.rayansgrocery.app.data.Role
import com.rayansgrocery.app.security.BCrypt
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class CoreLogicTest {
    @Test
    fun bcryptRoundTripAndPhpPrefix() {
        val hash = BCrypt.hashpw("ChangeMe123!")
        assertTrue(hash.startsWith("\$2y\$10\$"))
        assertTrue(BCrypt.checkpw("ChangeMe123!", hash))
        assertFalse(BCrypt.checkpw("WrongPass!", hash))
    }

    @Test
    fun barcodeCheckDigitsAndInstore() {
        val ean = BarcodeUtils.instoreEan13(42L)
        assertEquals(13, ean.length)
        assertTrue(ean.startsWith("20"))
        assertEquals("", BarcodeUtils.barcodeProblem(ean))
        assertEquals("EAN-13", BarcodeUtils.barcodeSymbology(ean))

        // Corrupt last digit
        val bad = ean.dropLast(1) + (((ean.last() - '0') + 1) % 10).toString()
        assertTrue(BarcodeUtils.barcodeProblem(bad).isNotEmpty())

        // Code 128 SKU
        assertEquals("", BarcodeUtils.barcodeProblem("RICE-001"))
        assertEquals("Code 128", BarcodeUtils.barcodeSymbology("RICE-001"))
        assertTrue(BarcodeUtils.encodeBars("RICE-001").isNotEmpty())
        assertTrue(BarcodeUtils.encodeBars(ean).isNotEmpty())
    }

    @Test
    fun bangladeshWhatsAppPhoneNormalization() {
        assertEquals("8801712345678", BarcodeUtils.formatBangladeshWhatsAppPhone("01712345678"))
        assertEquals("8801712345678", BarcodeUtils.formatBangladeshWhatsAppPhone("+880 1712-345678"))
        assertEquals("", BarcodeUtils.formatBangladeshWhatsAppPhone("12345"))
    }

    @Test
    fun rolePermissionsEnforced() {
        assertTrue(Permissions.canPage(Role.ADMIN, AppPage.STAFF))
        assertFalse(Permissions.canPage(Role.CASHIER, AppPage.REPORTS))
        assertFalse(Permissions.canPage(Role.CASHIER, AppPage.STAFF))
        assertFalse(Permissions.canPage(Role.CASHIER, AppPage.BACKUPS))
        assertTrue(Permissions.canPage(Role.CASHIER, AppPage.SALES))
        assertTrue(Permissions.canPage(Role.INVENTORY, AppPage.PURCHASES))
        assertFalse(Permissions.canPage(Role.INVENTORY, AppPage.SALES))
        assertFalse(Permissions.canAction(Role.INVENTORY, "save_pricing"))
        assertFalse(Permissions.canAction(Role.CASHIER, "delete_expense"))
        assertFalse(Permissions.canAction(Role.CASHIER, "generate_barcodes"))
        assertTrue(Permissions.canAction(Role.INVENTORY, "generate_barcodes"))
    }

    @Test
    fun cashMovementKeysMatchPhpSchema() {
        assertEquals("owner_investment", com.rayansgrocery.app.data.CashMovementType.OWNER_INVESTMENT.dbValue)
        assertEquals("bank_withdrawal", com.rayansgrocery.app.data.CashMovementType.BANK_WITHDRAWAL.dbValue)
        assertEquals("other_in", com.rayansgrocery.app.data.CashMovementType.OTHER_IN.dbValue)
        assertEquals("other_out", com.rayansgrocery.app.data.CashMovementType.OTHER_OUT.dbValue)
        assertTrue(BarcodeUtils.encodeBars("123456").isNotEmpty())
    }
}
