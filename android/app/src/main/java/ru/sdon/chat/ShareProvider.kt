package ru.sdon.chat

import android.content.ContentProvider
import android.content.ContentValues
import android.content.Context
import android.database.Cursor
import android.database.MatrixCursor
import android.net.Uri
import android.os.ParcelFileDescriptor
import android.provider.OpenableColumns
import android.webkit.MimeTypeMap
import java.io.File

/** Serves the copy of a shared image to the WebView file chooser. */
class ShareProvider : ContentProvider() {

    override fun onCreate(): Boolean = true

    private fun file(uri: Uri): File? {
        val name = uri.lastPathSegment ?: return null
        val f = File(dir(context!!), name)
        return if (f.parentFile == dir(context!!) && f.isFile) f else null
    }

    override fun openFile(uri: Uri, mode: String): ParcelFileDescriptor? =
        file(uri)?.let { ParcelFileDescriptor.open(it, ParcelFileDescriptor.MODE_READ_ONLY) }

    override fun getType(uri: Uri): String? =
        MimeTypeMap.getSingleton().getMimeTypeFromExtension(uri.lastPathSegment?.substringAfterLast('.', "")?.lowercase())

    override fun query(uri: Uri, projection: Array<out String>?, selection: String?, args: Array<out String>?, sort: String?): Cursor? {
        val f = file(uri) ?: return null
        return MatrixCursor(arrayOf(OpenableColumns.DISPLAY_NAME, OpenableColumns.SIZE)).apply { addRow(arrayOf<Any>(f.name, f.length())) }
    }

    override fun insert(uri: Uri, values: ContentValues?): Uri? = null
    override fun delete(uri: Uri, selection: String?, args: Array<out String>?): Int = 0
    override fun update(uri: Uri, values: ContentValues?, selection: String?, args: Array<out String>?): Int = 0

    companion object {
        fun dir(ctx: Context): File = File(ctx.cacheDir, "share").apply { mkdirs() }

        /** Copies a shared image while the URI grant is valid. */
        fun copy(ctx: Context, src: Uri, mime: String?): Uri? = if (src.authority == "${ctx.packageName}.share") src else try {
            val ext = MimeTypeMap.getSingleton().getExtensionFromMimeType(mime ?: ctx.contentResolver.getType(src)) ?: "jpg"
            dir(ctx).listFiles()?.forEach { it.delete() }
            val out = File(dir(ctx), "shared-${System.currentTimeMillis()}.$ext")
            var total = 0L
            ctx.contentResolver.openInputStream(src)!!.use { i ->
                out.outputStream().use { o ->
                    val buf = ByteArray(64 * 1024)
                    while (true) {
                        val n = i.read(buf)
                        if (n < 0) break
                        total += n
                        if (total > MAX_BYTES) throw java.io.IOException("too large")
                        o.write(buf, 0, n)
                    }
                }
            }
            Uri.parse("content://${ctx.packageName}.share/${out.name}")
        } catch (e: Exception) {
            dir(ctx).listFiles()?.forEach { it.delete() }
            null
        }

        private const val MAX_BYTES = 30L * 1024 * 1024
    }
}
