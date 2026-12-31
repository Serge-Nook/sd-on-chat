package ru.sdon.chat

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.webkit.CookieManager
import com.google.firebase.messaging.FirebaseMessaging
import java.net.HttpURLConnection
import java.net.URL
import java.net.URLEncoder

/** Registers and unregisters FCM tokens with WordPress and displays push notifications. */
object Push {

    private const val PREFS = "push"
    private const val KEY_TOKEN = "token"
    private const val KEY_SENT_TOKEN = "sent_token"
    private const val KEY_SENT_COOKIE = "sent_cookie"

    fun onNewToken(ctx: Context, token: String) {
        val prefs = ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE)
        prefs.edit().putString(KEY_TOKEN, token).remove(KEY_SENT_TOKEN).apply()
        sync(ctx)
    }

    fun sync(ctx: Context) {
        val app = ctx.applicationContext
        val prefs = app.getSharedPreferences(PREFS, Context.MODE_PRIVATE)
        val cached = prefs.getString(KEY_TOKEN, null)
        if (!cached.isNullOrEmpty()) {
            sendRegister(app, cached)
        }
        try {
            FirebaseMessaging.getInstance().token.addOnSuccessListener { token ->
                if (!token.isNullOrEmpty()) {
                    prefs.edit().putString(KEY_TOKEN, token).apply()
                    sendRegister(app, token)
                }
            }
        } catch (_: Exception) {
        }
    }

    fun unregister(ctx: Context, cookieSnapshot: String?) {
        val app = ctx.applicationContext
        val prefs = app.getSharedPreferences(PREFS, Context.MODE_PRIVATE)
        val token = prefs.getString(KEY_TOKEN, null)
        prefs.edit().remove(KEY_SENT_TOKEN).remove(KEY_SENT_COOKIE).apply()
        if (token.isNullOrEmpty() || cookieSnapshot.isNullOrEmpty()) return
        Thread {
            try {
                post(cookieSnapshot, "action=unregister&token=${enc(token)}")
            } catch (_: Exception) {
            }
        }.start()
    }

    fun clearRegistered(ctx: Context) {
        ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE)
            .edit().remove(KEY_SENT_TOKEN).remove(KEY_SENT_COOKIE).apply()
    }

    private fun sendRegister(ctx: Context, token: String) {
        val base = BuildConfig.SITE_URL.trimEnd('/')
        val cookie = CookieManager.getInstance().getCookie(base)
        if (cookie.isNullOrEmpty() || !cookie.contains("wordpress_logged_in")) return
        val hash = cookie.hashCode().toString()
        val prefs = ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE)
        if (prefs.getString(KEY_SENT_TOKEN, null) == token && prefs.getString(KEY_SENT_COOKIE, null) == hash) {
            return
        }
        Thread {
            try {
                val body = "action=register&token=${enc(token)}&version=${enc(BuildConfig.VERSION_NAME)}"
                if (post(cookie, body) == 200) {
                    prefs.edit().putString(KEY_SENT_TOKEN, token).putString(KEY_SENT_COOKIE, hash).apply()
                }
            } catch (_: Exception) {
            }
        }.start()
    }

    private fun post(cookie: String, formBody: String): Int {
        val base = BuildConfig.SITE_URL.trimEnd('/')
        val conn = URL("$base/?sdon_app=push").openConnection() as HttpURLConnection
        conn.requestMethod = "POST"
        conn.doOutput = true
        conn.connectTimeout = 15000
        conn.readTimeout = 15000
        conn.setRequestProperty("Cookie", cookie)
        conn.setRequestProperty("X-SDON-App", "1")
        conn.setRequestProperty("User-Agent", "SDONChatApp/${BuildConfig.VERSION_NAME} (Android)")
        conn.setRequestProperty("Content-Type", "application/x-www-form-urlencoded; charset=UTF-8")
        conn.setRequestProperty("Accept", "application/json")
        return try {
            conn.outputStream.use { it.write(formBody.toByteArray(Charsets.UTF_8)) }
            conn.responseCode
        } finally {
            conn.disconnect()
        }
    }

    private fun enc(s: String): String = URLEncoder.encode(s, "UTF-8")

    fun ensureChannel(ctx: Context): NotificationManager {
        val nm = ctx.getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            nm.createNotificationChannel(
                NotificationChannel(
                    CheckJob.CHANNEL,
                    ctx.getString(R.string.channel_messages),
                    NotificationManager.IMPORTANCE_HIGH
                )
            )
        }
        return nm
    }

    fun showNotification(ctx: Context, cid: Int, title: String, sender: String, text: String, mid: Long) {
        if (mid > 0) CheckJob.advanceAfter(ctx, mid)
        val nm = ensureChannel(ctx)
        val target = if (cid > 0) {
            BuildConfig.SITE_URL.trimEnd('/') + "/?sdon_app=1&c=$cid"
        } else {
            BuildConfig.SITE_URL.trimEnd('/') + "/?sdon_app=1"
        }
        val open = Intent(ctx, MainActivity::class.java)
            .setAction(Intent.ACTION_VIEW)
            .setData(Uri.parse(target))
            .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
        val notifId = if (cid > 0) cid else (System.currentTimeMillis() and 0x7fffffff).toInt()
        val pi = PendingIntent.getActivity(ctx, notifId, open, PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
        val line = if (sender.isNotEmpty() && sender != title) "$sender: $text" else text
        val b = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            Notification.Builder(ctx, CheckJob.CHANNEL)
        } else {
            @Suppress("DEPRECATION")
            Notification.Builder(ctx)
        }
        b.setSmallIcon(R.drawable.ic_notify)
            .setContentTitle(title.ifEmpty { ctx.getString(R.string.app_name) })
            .setContentText(line)
            .setStyle(Notification.BigTextStyle().bigText(line))
            .setAutoCancel(true)
            .setContentIntent(pi)
        try {
            nm.notify(notifId, b.build())
        } catch (_: SecurityException) {
        }
    }
}
