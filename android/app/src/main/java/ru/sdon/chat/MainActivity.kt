package ru.sdon.chat

import android.app.Activity
import android.app.DownloadManager
import android.content.ActivityNotFoundException
import android.content.Intent
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.Environment
import android.view.View
import android.webkit.CookieManager
import android.webkit.URLUtil
import android.webkit.ValueCallback
import android.webkit.WebChromeClient
import android.webkit.WebResourceError
import android.webkit.WebResourceRequest
import android.webkit.WebView
import android.webkit.WebViewClient
import android.widget.Toast
import org.json.JSONObject
import java.io.File

class MainActivity : Activity() {

    private lateinit var web: WebView
    private lateinit var splash: View
    private lateinit var error: View
    private var fileCallback: ValueCallback<Array<Uri>>? = null
    private var shareFile: Uri? = null
    private var shareText: String? = null
    private var shareOffered = false
    private var shareGen = 0

    private val site: Uri = Uri.parse(BuildConfig.SITE_URL)
    private val appUrl: String = BuildConfig.SITE_URL.trimEnd('/') + "/?sdon_app=1"

    override fun onCreate(state: Bundle?) {
        super.onCreate(state)
        setContentView(R.layout.activity_main)
        web = findViewById(R.id.web)
        splash = findViewById(R.id.splash)
        error = findViewById(R.id.error)
        findViewById<View>(R.id.retry).setOnClickListener {
            error.visibility = View.GONE
            splash.visibility = View.VISIBLE
            if (web.url.isNullOrEmpty() || web.url == "about:blank") web.loadUrl(appUrl) else web.reload()
        }

        CookieManager.getInstance().apply {
            setAcceptCookie(true)
            setAcceptThirdPartyCookies(web, false)
        }
        web.settings.apply {
            javaScriptEnabled = true
            domStorageEnabled = true
            mediaPlaybackRequiresUserGesture = false
            allowFileAccess = false
            allowContentAccess = false
            setSupportMultipleWindows(false)
            userAgentString = "$userAgentString SDONChatApp/${BuildConfig.VERSION_NAME}"
        }
        web.webViewClient = Client()
        web.webChromeClient = Chrome()
        web.setDownloadListener { url, ua, disposition, mime, _ -> download(url, ua, disposition, mime) }

        takeShare(intent)
        if (state != null && web.restoreState(state) != null) {
            splash.visibility = View.GONE
        } else {
            web.loadUrl(targetUrl(intent) ?: appUrl)
            UpdateChecker.check(this)
        }
        Push.ensureChannel(this)
        CheckJob.schedule(this)
        if (Build.VERSION.SDK_INT >= 33 && checkSelfPermission(android.Manifest.permission.POST_NOTIFICATIONS) != android.content.pm.PackageManager.PERMISSION_GRANTED) {
            requestPermissions(arrayOf(android.Manifest.permission.POST_NOTIFICATIONS), REQ_NOTIFY)
        }
    }

    private fun takeShare(i: Intent?) {
        if (i?.action != Intent.ACTION_SEND) return
        @Suppress("DEPRECATION")
        val stream = i.getParcelableExtra<Uri>(Intent.EXTRA_STREAM)
        shareFile = null
        shareOffered = false
        val gen = ++shareGen
        shareText = i.getStringExtra(Intent.EXTRA_TEXT)?.takeIf { stream == null }
        if (stream == null || i.type?.startsWith("image/") != true) return
        val type = i.type
        Thread {
            val copy = ShareProvider.copy(this, stream, type)
            runOnUiThread {
                if (gen != shareGen) return@runOnUiThread
                if (copy == null) {
                    Toast.makeText(this, R.string.share_failed, Toast.LENGTH_SHORT).show()
                } else {
                    shareFile = copy
                    offerShare()
                }
            }
        }.start()
    }

    private fun offerShare() {
        if (shareOffered || (shareFile == null && shareText == null)) return
        val kind = if (shareFile != null) "file" else "text"
        val text = JSONObject.quote(shareText ?: "")
        web.evaluateJavascript("(window.WPSiteChatShare&&window.WPSiteChatShare('$kind',$text))?1:0") { r ->
            if (r == "1") {
                shareOffered = true
                shareText = null
            }
        }
    }

    private fun isSite(u: Uri): Boolean =
        u.host.equals(site.host, ignoreCase = true) && (u.scheme == "https" || u.scheme == site.scheme)

    private fun targetUrl(i: Intent?): String? {
        i?.data?.takeIf { isSite(it) }?.let { return it.toString() }
        val cid = i?.extras?.getString("cid")?.toIntOrNull()
        if (cid != null && cid > 0) return "$appUrl&c=$cid"
        return null
    }

    private inner class Client : WebViewClient() {
        override fun shouldOverrideUrlLoading(view: WebView, request: WebResourceRequest): Boolean {
            val u = request.url
            if (u.scheme != "https" && u.scheme != "http") {
                openExternal(u)
                return true
            }
            if (isSite(u) && u.getQueryParameter("action") == "logout") {
                Push.unregister(this@MainActivity, CookieManager.getInstance().getCookie(BuildConfig.SITE_URL.trimEnd('/')))
                return false
            }
            if (isSite(u) && (u.getQueryParameter("sdon_app") != null || u.getQueryParameter("wpsitechat_file") != null)) {
                return false
            }
            // Links tapped in the chat open in the browser; redirects and login pages (any login URL or provider) stay inside.
            val fromChat = view.url?.let { Uri.parse(it).getQueryParameter("sdon_app") != null } == true
            if (fromChat && request.hasGesture()) {
                openExternal(u)
                return true
            }
            return false
        }

        override fun onPageFinished(view: WebView, url: String) {
            if (url.contains("wp-login.php")) {
                (getSystemService(NOTIFICATION_SERVICE) as android.app.NotificationManager).cancelAll()
                Push.clearRegistered(this@MainActivity)
                view.evaluateJavascript(
                    "(function(){var r=document.getElementById('rememberme');if(r){r.checked=true;}})()",
                    null
                )
            }
            if (error.visibility != View.VISIBLE) splash.visibility = View.GONE
            CookieManager.getInstance().flush()
            if (Uri.parse(url).getQueryParameter("sdon_app") != null) {
                offerShare()
                Push.sync(this@MainActivity)
            }
        }

        override fun onReceivedError(view: WebView, request: WebResourceRequest, err: WebResourceError) {
            if (request.isForMainFrame) {
                splash.visibility = View.GONE
                error.visibility = View.VISIBLE
            }
        }
    }

    private inner class Chrome : WebChromeClient() {
        override fun onShowFileChooser(
            view: WebView,
            callback: ValueCallback<Array<Uri>>,
            params: FileChooserParams
        ): Boolean {
            fileCallback?.onReceiveValue(null)
            val fromShare = params.acceptTypes.any { it == SHARE_TOKEN }
            val shared = shareFile
            shareFile = null
            if (fromShare && shared != null) {
                callback.onReceiveValue(arrayOf(shared))
                return true
            }
            fileCallback = callback
            return try {
                @Suppress("DEPRECATION")
                startActivityForResult(params.createIntent(), REQ_FILE)
                true
            } catch (e: ActivityNotFoundException) {
                fileCallback = null
                false
            }
        }
    }

    @Deprecated("Activity result API is not used to keep the app dependency free")
    override fun onActivityResult(requestCode: Int, resultCode: Int, data: Intent?) {
        if (requestCode == REQ_FILE) {
            fileCallback?.onReceiveValue(WebChromeClient.FileChooserParams.parseResult(resultCode, data))
            fileCallback = null
            return
        }
        @Suppress("DEPRECATION")
        super.onActivityResult(requestCode, resultCode, data)
    }

    private fun openExternal(u: Uri) {
        try {
            startActivity(Intent(Intent.ACTION_VIEW, u))
        } catch (e: ActivityNotFoundException) {
            Toast.makeText(this, R.string.no_app, Toast.LENGTH_SHORT).show()
        }
    }

    private fun download(url: String, ua: String, disposition: String?, mime: String?) {
        val uri = Uri.parse(url)
        if (!isSite(uri)) {
            openExternal(uri)
            return
        }
        @Suppress("DEPRECATION")
        val dir = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            Environment.getExternalStoragePublicDirectory(Environment.DIRECTORY_DOWNLOADS)
        } else {
            getExternalFilesDir(Environment.DIRECTORY_DOWNLOADS)
        }
        val name = uniqueName(dir, URLUtil.guessFileName(url, disposition, mime))
        val req = DownloadManager.Request(uri)
            .setMimeType(mime)
            .addRequestHeader("User-Agent", ua)
            .setTitle(name)
            .setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED)
        CookieManager.getInstance().getCookie(url)?.let { req.addRequestHeader("Cookie", it) }
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            req.setDestinationInExternalPublicDir(Environment.DIRECTORY_DOWNLOADS, name)
        } else {
            req.setDestinationInExternalFilesDir(this, Environment.DIRECTORY_DOWNLOADS, name)
        }
        (getSystemService(DOWNLOAD_SERVICE) as DownloadManager).enqueue(req)
        Toast.makeText(this, R.string.downloading, Toast.LENGTH_SHORT).show()
    }

    private fun uniqueName(dir: File?, name: String): String {
        if (dir == null || !File(dir, name).exists()) return name
        val dot = name.lastIndexOf('.').takeIf { it > 0 } ?: name.length
        var i = 1
        while (File(dir, "${name.substring(0, dot)} ($i)${name.substring(dot)}").exists()) i++
        return "${name.substring(0, dot)} ($i)${name.substring(dot)}"
    }

    @Deprecated("Kept for API levels without OnBackInvokedCallback")
    override fun onBackPressed() {
        web.evaluateJavascript("(window.WPSiteChatBack&&window.WPSiteChatBack())?1:0") { handled ->
            if (handled == "1") return@evaluateJavascript
            if (web.canGoBack()) {
                web.goBack()
            } else {
                @Suppress("DEPRECATION")
                super.onBackPressed()
            }
        }
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        takeShare(intent)
        val target = targetUrl(intent)
        if (target != null) web.loadUrl(target) else offerShare()
    }

    override fun onResume() {
        super.onResume()
        foreground = true
        web.onResume()
    }

    override fun onPause() {
        foreground = false
        web.onPause()
        CookieManager.getInstance().flush()
        super.onPause()
    }

    override fun onSaveInstanceState(outState: Bundle) {
        super.onSaveInstanceState(outState)
        web.saveState(outState)
    }

    override fun onDestroy() {
        web.destroy()
        super.onDestroy()
    }

    companion object {
        @Volatile
        var foreground = false
        private const val REQ_FILE = 1001
        private const val REQ_NOTIFY = 1002
        private const val SHARE_TOKEN = ".sdonshare"
    }
}
