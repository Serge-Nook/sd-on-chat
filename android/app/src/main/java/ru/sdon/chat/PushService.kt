package ru.sdon.chat

import android.webkit.CookieManager
import com.google.firebase.messaging.FirebaseMessagingService
import com.google.firebase.messaging.RemoteMessage

/** Receives Firebase Cloud Messaging pushes and displays chat notifications. */
class PushService : FirebaseMessagingService() {

    override fun onNewToken(token: String) {
        super.onNewToken(token)
        Push.onNewToken(applicationContext, token)
    }

    override fun onMessageReceived(message: RemoteMessage) {
        super.onMessageReceived(message)
        val data = message.data
        val mid = data["mid"]?.toLongOrNull() ?: 0L
        if (mid > 0) CheckJob.advanceAfter(applicationContext, mid)
        if (MainActivity.foreground) return
        val base = BuildConfig.SITE_URL.trimEnd('/')
        val cookie = CookieManager.getInstance().getCookie(base)
        if (cookie.isNullOrEmpty() || !cookie.contains("wordpress_logged_in")) return

        val cid = data["cid"]?.toIntOrNull() ?: 0
        val title = data["title"] ?: message.notification?.title ?: getString(R.string.app_name)
        val sender = data["sender"] ?: ""
        val text = data["text"] ?: message.notification?.body ?: ""
        if (text.isEmpty() && title.isEmpty()) return
        Push.showNotification(applicationContext, cid, title, sender, text, mid)
    }
}
