package ru.sdon.chat

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.job.JobInfo
import android.app.job.JobParameters
import android.app.job.JobScheduler
import android.app.job.JobService
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.webkit.CookieManager
import org.json.JSONObject
import java.net.HttpURLConnection
import java.net.URL

/** Checks the site for new messages about every 15 minutes and shows notifications. */
class CheckJob : JobService() {

    @Volatile
    private var thread: Thread? = null

    override fun onStartJob(params: JobParameters): Boolean {
        if (MainActivity.foreground) return false
        thread = Thread {
            try {
                check(this)
            } catch (_: Exception) {
            }
            jobFinished(params, false)
        }.also { it.start() }
        return true
    }

    override fun onStopJob(params: JobParameters): Boolean {
        thread?.interrupt()
        return true
    }

    companion object {
        private const val JOB_ID = 7001
        const val CHANNEL = "messages"
        private const val PREFS = "check"
        private const val KEY_PUSHED = "pushed_mids"

        /** Records a message ID already handled by FCM without moving the shared polling cursor. */
        fun markPushed(ctx: Context, mid: Long) {
            if (mid <= 0) return
            val prefs = ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE)
            val after = prefs.getLong("after", 0)
            if (mid <= after) return
            val set = (prefs.getStringSet(KEY_PUSHED, emptySet()) ?: emptySet())
                .mapNotNull { it.toLongOrNull() }
                .filter { it > after }
                .toMutableSet()
            set.add(mid)
            val trimmed = set.sortedDescending().take(50).map { it.toString() }.toSet()
            prefs.edit().putStringSet(KEY_PUSHED, trimmed).apply()
        }

        fun schedule(ctx: Context) {
            val js = ctx.getSystemService(Context.JOB_SCHEDULER_SERVICE) as JobScheduler
            if (js.getPendingJob(JOB_ID) != null) return
            js.schedule(
                JobInfo.Builder(JOB_ID, ComponentName(ctx, CheckJob::class.java))
                    .setRequiredNetworkType(JobInfo.NETWORK_TYPE_ANY)
                    .setPeriodic(15 * 60 * 1000L)
                    .setPersisted(true)
                    .build()
            )
        }

        /** Remembers the newest message so only later ones are notified. */
        fun check(ctx: Context) {
            val prefs = ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE)
            val base = BuildConfig.SITE_URL.trimEnd('/')
            val cookie = CookieManager.getInstance().getCookie(base) ?: return
            val after = prefs.getLong("after", 0)
            val conn = URL("$base/?sdon_app=check&after=$after").openConnection() as HttpURLConnection
            conn.connectTimeout = 15000
            conn.readTimeout = 15000
            conn.setRequestProperty("Cookie", cookie)
            conn.setRequestProperty("User-Agent", "SDONChatApp/${BuildConfig.VERSION_NAME} (Android)")
            conn.setRequestProperty("Accept", "application/json")
            val body = try {
                if (conn.responseCode == 401) {
                    (ctx.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager).cancelAll()
                    return
                }
                if (conn.responseCode != 200) return
                conn.inputStream.bufferedReader().use { it.readText() }
            } finally {
                conn.disconnect()
            }
            val json = JSONObject(body)
            val max = json.optLong("max_id", after)
            val items = json.optJSONArray("items")
            val pushed = (prefs.getStringSet(KEY_PUSHED, emptySet()) ?: emptySet())
                .mapNotNull { it.toLongOrNull() }
                .toSet()
            if (items != null && items.length() > 0) notify(ctx, items, pushed)
            if (max > after) {
                val remaining = pushed.filter { it > max }.map { it.toString() }.toSet()
                prefs.edit().putLong("after", max).putStringSet(KEY_PUSHED, remaining).apply()
            }
        }

        private fun notify(ctx: Context, items: org.json.JSONArray, pushed: Set<Long>) {
            val nm = Push.ensureChannel(ctx)
            val byChat = LinkedHashMap<Int, MutableList<JSONObject>>()
            for (i in items.length() - 1 downTo 0) {
                val it = items.getJSONObject(i)
                val id = it.optLong("id", 0L)
                if (id > 0 && pushed.contains(id)) continue
                byChat.getOrPut(it.getInt("cid")) { mutableListOf() }.add(it)
            }
            for ((cid, list) in byChat) {
                val last = list.last()
                val open = Intent(ctx, MainActivity::class.java)
                    .setAction(Intent.ACTION_VIEW)
                    .setData(Uri.parse(BuildConfig.SITE_URL.trimEnd('/') + "/?sdon_app=1&c=$cid"))
                    .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
                val pi = PendingIntent.getActivity(ctx, cid, open, PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
                val style = Notification.InboxStyle()
                list.takeLast(5).forEach { style.addLine(it.optString("sender") + ": " + it.optString("text")) }
                val b = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) Notification.Builder(ctx, CHANNEL) else @Suppress("DEPRECATION") Notification.Builder(ctx)
                b.setSmallIcon(R.drawable.ic_notify)
                    .setContentTitle(last.optString("title"))
                    .setContentText(last.optString("sender") + ": " + last.optString("text"))
                    .setStyle(style)
                    .setNumber(list.sumOf { it.optInt("count", 1) })
                    .setAutoCancel(true)
                    .setContentIntent(pi)
                try {
                    nm.notify(cid, b.build())
                } catch (_: SecurityException) {
                }
            }
        }
    }
}
