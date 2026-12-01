package com.rayansgrocery.app.print

import android.content.Context
import android.content.Intent
import android.print.PrintAttributes
import android.print.PrintManager
import android.webkit.WebView
import android.webkit.WebViewClient
import androidx.core.content.FileProvider
import com.rayansgrocery.app.data.BarcodeUtils
import com.rayansgrocery.app.data.DateUtils
import com.rayansgrocery.app.data.LabelStock
import com.rayansgrocery.app.data.Product
import com.rayansgrocery.app.data.ReportSummary
import com.rayansgrocery.app.data.Sale
import com.rayansgrocery.app.data.SaleItem
import com.rayansgrocery.app.data.SaleReturnRef
import com.rayansgrocery.app.data.ShopSettings
import java.io.File
import java.util.Locale

object PrintHelper {
    private var activeWebView: WebView? = null

    fun shareFile(context: Context, file: File, mimeType: String, title: String) {
        val uri = FileProvider.getUriForFile(context, "${context.packageName}.fileprovider", file)
        val intent = Intent(Intent.ACTION_SEND).apply {
            type = mimeType
            putExtra(Intent.EXTRA_STREAM, uri)
            addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
        }
        context.startActivity(Intent.createChooser(intent, title))
    }

    fun printHtml(context: Context, jobName: String, html: String, isThermalReceipt: Boolean = false) {
        val webView = WebView(context)
        activeWebView = webView
        webView.webViewClient = object : WebViewClient() {
            override fun onPageFinished(view: WebView?, url: String?) {
                val pm = context.getSystemService(Context.PRINT_SERVICE) as PrintManager
                val adapter = webView.createPrintDocumentAdapter(jobName)
                val attrs = PrintAttributes.Builder()
                    .setColorMode(PrintAttributes.COLOR_MODE_MONOCHROME)
                    .setMediaSize(
                        if (isThermalReceipt) PrintAttributes.MediaSize.ISO_A6
                        else PrintAttributes.MediaSize.ISO_A4
                    )
                    .build()
                pm.print(jobName, adapter, attrs)
            }
        }
        webView.loadDataWithBaseURL(null, html, "text/html", "UTF-8", null)
    }

    private fun esc(s: String): String = s
        .replace("&", "&amp;")
        .replace("<", "&lt;")
        .replace(">", "&gt;")
        .replace("\"", "&quot;")

    fun buildReceiptHtml(
        settings: ShopSettings,
        sale: Sale,
        items: List<SaleItem>,
        returns: List<SaleReturnRef>
    ): String {
        val sym = settings.currencySymbol
        val rw = settings.receiptWidth
        val widthCss = if (rw == "a4") "100%" else "${rw}mm"
        val marginMm = settings.receiptMarginMm
        val fontPt = settings.receiptFontPt
        val returnsVal = (sale.subtotal - sale.discount - sale.total).coerceAtLeast(0.0)

        val rowsHtml = items.joinToString("") { it ->
            "<tr><td><b>${esc(it.productName)}</b><br><small>${DateUtils.qtyFmt(it.quantity)} ${esc(it.unit)} × $sym${String.format(Locale.US, "%.2f", it.unitPrice)}</small></td>" +
                "<td class='r'>$sym${String.format(Locale.US, "%.2f", it.lineTotal)}</td></tr>"
        }

        return """
            <!doctype html><html><head><meta charset="utf-8">
            <style>
              @page { margin: ${marginMm}mm; }
              body { font-family: Arial, sans-serif; font-size: ${fontPt}pt; width: $widthCss; margin: 0 auto; color: #111; }
              h2 { margin: 0 0 2px; font-size: ${fontPt + 3}pt; text-align: center; }
              .center { text-align: center; }
              .muted { color: #555; font-size: ${fontPt - 1}pt; }
              hr { border: 0; border-top: 1px dashed #999; margin: 6px 0; }
              table { width: 100%; border-collapse: collapse; }
              td { padding: 3px 0; vertical-align: top; }
              .r { text-align: right; white-space: nowrap; }
              .tot { font-size: ${fontPt + 2}pt; font-weight: bold; }
            </style></head><body>
              <h2>${esc(settings.shopName)}</h2>
              ${if (settings.tagline.isNotBlank()) "<div class='center muted'>${esc(settings.tagline)}</div>" else ""}
              ${if (settings.address.isNotBlank()) "<div class='center muted'>${esc(settings.address)}</div>" else ""}
              ${if (settings.phone.isNotBlank()) "<div class='center muted'>Phone: ${esc(settings.phone)}</div>" else ""}
              <hr>
              <div><b>Invoice:</b> ${esc(sale.invoiceNo)}</div>
              <div><b>Date:</b> ${esc(DateUtils.formatUtcToDhaka(sale.createdAt))}</div>
              <div><b>Served by:</b> ${esc(sale.username)}</div>
              <div><b>Customer:</b> ${esc(sale.customerName)} ${if (sale.customerPhone.isNotBlank()) "(${esc(sale.customerPhone)})" else ""}</div>
              <hr>
              <table>$rowsHtml</table>
              <hr>
              <table>
                <tr><td>Subtotal</td><td class="r">$sym${String.format(Locale.US, "%.2f", sale.subtotal)}</td></tr>
                <tr><td>Discount</td><td class="r">− $sym${String.format(Locale.US, "%.2f", sale.discount)}</td></tr>
                ${if (returnsVal > 0.005) "<tr><td>Returned</td><td class='r'>− $sym${String.format(Locale.US, "%.2f", returnsVal)}</td></tr>" else ""}
                <tr class="tot"><td>Total</td><td class="r">$sym${String.format(Locale.US, "%.2f", sale.total)}</td></tr>
                <tr><td>Paid (${esc(sale.paymentMethod.uppercase(Locale.US))})</td><td class="r">$sym${String.format(Locale.US, "%.2f", sale.paid)}</td></tr>
                <tr><td><b>Due</b></td><td class="r"><b>$sym${String.format(Locale.US, "%.2f", sale.due)}</b></td></tr>
              </table>
              ${if (sale.note.isNotBlank()) "<p class='muted'>Note: ${esc(sale.note)}</p>" else ""}
              ${if (returns.isNotEmpty()) "<p class='muted'>Returns: ${esc(returns.joinToString { it.returnNo })}</p>" else ""}
              <hr>
              <div class="center">Thank you for shopping with us!<br><span class="muted">সাধ্যের মাঝেই সেরা বাজার</span></div>
            </body></html>
        """.trimIndent()
    }

    fun buildLabelsHtml(
        settings: ShopSettings,
        stock: LabelStock,
        entries: List<Pair<Product, Int>>
    ): String {
        val sym = settings.currencySymbol
        val allLabels = mutableListOf<String>()
        for ((product, copies) in entries) {
            val code = product.barcode.ifBlank { product.sku }
            if (!BarcodeUtils.isPrintable(code)) continue
            val svg = barcodeSvg(code, stock.heightMm * 0.38f)
            val card = """
                <div class="shelf-label">
                  <div class="sl-name">${esc(product.name)}</div>
                  <div class="sl-code">$svg<span>${esc(code)}</span></div>
                  <div class="sl-price">$sym${String.format(Locale.US, "%.2f", product.sellingPrice)} <small>/ ${esc(product.unit)}</small></div>
                </div>
            """.trimIndent()
            repeat(copies.coerceIn(1, 200)) { allLabels.add(card) }
        }

        val perPage = if (stock.isSheet) stock.cols * stock.rows else 1
        val pagesHtml = StringBuilder()
        allLabels.chunked(perPage).forEach { chunk ->
            pagesHtml.append("<div class='label-page'>")
            chunk.forEach { pagesHtml.append(it) }
            pagesHtml.append("</div>")
        }

        val (gapMm, topMm, sideMm) = when (stock) {
            LabelStock.A4_3X8 -> Triple(2.5f, 12.9f, 7.25f)
            LabelStock.A4_4X10 -> Triple(0f, 21.5f, 8.0f)
            else -> Triple(0f, 0f, 0f)
        }
        val pageRule = if (stock.isSheet) "size:A4;margin:0" else "size:${stock.widthMm}mm ${stock.heightMm}mm;margin:0"
        val pageClass = if (stock.isSheet) "sheet" else "roll"

        return """
            <!doctype html><html><head><meta charset="utf-8">
            <style>
              @page { $pageRule }
              body { font-family: Arial, 'Noto Sans Bengali', sans-serif; margin: 0; background: #fff; color: #000; }
              .shelf-label { width: ${stock.widthMm}mm; height: ${stock.heightMm}mm; box-sizing: border-box; padding: 1.4mm 2mm;
                overflow: hidden; display: flex; flex-direction: column; justify-content: space-between; break-inside: avoid; }
              .sl-name { font-size: 7.5pt; font-weight: 700; line-height: 1.12; max-height: 2.3em; overflow: hidden; }
              .sl-code svg { display: block; width: 100%; }
              .sl-code span { display: block; text-align: center; font: 6.5pt/1.1 monospace; letter-spacing: .4px; margin-top: .3mm; }
              .sl-price { font-size: 11pt; font-weight: 800; line-height: 1; }
              .sl-price small { font-size: 6.5pt; font-weight: 400; }
              .label-page { display: grid; grid-template-columns: repeat(${stock.cols}, ${stock.widthMm}mm);
                grid-auto-rows: ${stock.heightMm}mm; column-gap: ${gapMm}mm; row-gap: 0;
                padding: ${topMm}mm ${sideMm}mm 0; width: 210mm; height: 297mm; box-sizing: border-box;
                page-break-after: always; overflow: hidden; }
              .roll .label-page { padding: 0; width: ${stock.widthMm}mm; height: ${stock.heightMm}mm;
                grid-template-columns: ${stock.widthMm}mm; }
              .label-page:last-child { page-break-after: auto; }
            </style></head><body class="$pageClass">$pagesHtml</body></html>
        """.trimIndent()
    }

    private fun barcodeSvg(code: String, heightMm: Float): String {
        val bars = BarcodeUtils.encodeBars(code)
        val rects = StringBuilder()
        var i = 0
        while (i < bars.size) {
            if (bars[i]) {
                var j = i
                while (j < bars.size && bars[j]) j++
                rects.append("<rect x='$i' y='0' width='${j - i}' height='100'/>")
                i = j
            } else {
                i++
            }
        }
        return "<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 ${bars.size} 100' preserveAspectRatio='none' style='height:${heightMm}mm' shape-rendering='crispEdges'><rect width='${bars.size}' height='100' fill='#fff'/><g fill='#000'>$rects</g></svg>"
    }

    fun buildReportHtml(settings: ShopSettings, r: ReportSummary): String {
        val sym = settings.currencySymbol
        fun row(label: String, v: Double, bold: Boolean = false): String {
            val valStr = "$sym${String.format(Locale.US, "%,.2f", v)}"
            return "<tr><td>${if (bold) "<b>$label</b>" else label}</td><td style='text-align:right'>${if (bold) "<b>$valStr</b>" else valStr}</td></tr>"
        }
        return """
            <!doctype html><html><head><meta charset="utf-8">
            <style>
              body { font-family: Arial, sans-serif; padding: 16px; color: #111; }
              h1 { margin: 0 0 4px; font-size: 18pt; }
              table { width: 100%; border-collapse: collapse; margin: 12px 0; }
              td, th { padding: 6px 4px; border-bottom: 1px solid #ddd; }
            </style></head><body>
              <h1>${esc(settings.shopName)} — Financial Report</h1>
              <p>Period: ${esc(r.from)} to ${esc(r.to)}</p>
              <h3>Profit &amp; Loss Statement</h3>
              <table>
                ${row("Net sales revenue", r.revenue)}
                ${row("Less: Cost of goods sold", -r.cogs)}
                ${row("Gross profit", r.grossProfit, true)}
                ${row("Less: Operating expenses", -r.expenses)}
                ${row("Net operating profit", r.netProfit, true)}
              </table>
              <h3>Cashbook Summary</h3>
              <table>
                ${row("Sales payments received", r.salesCollected)}
                ${row("Customer due collections", r.dueCollections)}
                ${row("Supplier refunds received", r.supplierRefunds)}
                ${row("Owner / bank / float cash in", r.ownerIn)}
                ${row("Supplier payments", -r.supplierPaid)}
                ${row("Operating expenses (shop paid)", -r.shopPaidExpenses)}
                ${row("Customer refunds", -r.salesRefunds)}
                ${row("Owner drawings / bank out", -r.ownerOut)}
              </table>
              <p><small>Customer receivables: $sym${String.format(Locale.US, "%,.2f", r.totalReceivables)} · Supplier payables: $sym${String.format(Locale.US, "%,.2f", r.totalPayables)}</small></p>
            </body></html>
        """.trimIndent()
    }
}
