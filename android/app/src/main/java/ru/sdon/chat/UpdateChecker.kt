package ru.sdon.chat

import android.app.Activity
import android.app.AlertDialog
import org.json.JSONObject
import java.net.HttpURLConnection
import java.net.URL

/** Checks the site for a newer Android app version and shows a warning dialog without any download link. */
object UpdateChecker {

    fun check(activity: Activity) {
        Thread {
            try {
                val base = BuildConfig.SITE_URL.trimEnd('/')
                val conn = URL("$base/?sdon_app=version").openConnection() as HttpURLConnection
                conn.connectTimeout = 10000
                conn.readTimeout = 10000
                conn.setRequestProperty("User-Agent", "SDONChatApp/${BuildConfig.VERSION_NAME} (Android)")
                conn.setRequestProperty("Accept", "application/json")
                val body = try {
                    if (conn.responseCode != 200) return@Thread
                    conn.inputStream.bufferedReader().use { it.readText() }
                } finally {
                    conn.disconnect()
                }
                val json = JSONObject(body)
                val latest = json.optString("latest_version", "").trim()
                val customMessage = json.optString("message", "").trim()
                if (latest.isEmpty() || !isNewer(latest, BuildConfig.VERSION_NAME)) return@Thread
                activity.runOnUiThread {
                    if (activity.isFinishing || activity.isDestroyed) return@runOnUiThread
                    val text = customMessage.ifEmpty {
                        activity.getString(R.string.update_message, latest)
                    }
                    AlertDialog.Builder(activity)
                        .setTitle(R.string.update_title)
                        .setMessage(text)
                        .setPositiveButton(R.string.update_ok, null)
                        .show()
                }
            } catch (_: Exception) {
            }
        }.start()
    }

    internal fun isNewer(latest: String, current: String): Boolean {
        val a = parseParts(latest)
        val b = parseParts(current)
        if (a.isEmpty()) return false
        val len = maxOf(a.size, b.size)
        for (i in 0 until len) {
            val av = a.getOrElse(i) { 0 }
            val bv = b.getOrElse(i) { 0 }
            if (av != bv) return av > bv
        }
        return false
    }

    private fun parseParts(version: String): List<Int> {
        val clean = version.trim().removePrefix("v").removePrefix("V").substringBefore('-').substringBefore('+')
        if (clean.isEmpty()) return emptyList()
        return clean.split('.').mapNotNull { it.trim().toIntOrNull() }
    }
}
