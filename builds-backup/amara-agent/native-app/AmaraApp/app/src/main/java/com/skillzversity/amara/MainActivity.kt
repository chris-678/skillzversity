package com.skillzversity.amara

import android.Manifest
import android.app.Activity
import android.app.NotificationChannel
import android.app.AlarmManager
import android.app.Notification
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.BroadcastReceiver
import android.os.SystemClock
import android.content.ContentProvider
import android.content.ContentValues
import android.content.Context
import android.content.Intent
import android.database.Cursor
import android.os.ParcelFileDescriptor
import android.provider.MediaStore
import android.provider.Settings
import android.net.Uri
import android.content.pm.PackageManager
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.graphics.Color
import android.graphics.Typeface
import android.graphics.drawable.GradientDrawable
import android.media.MediaPlayer
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.speech.RecognizerIntent
import android.speech.SpeechRecognizer
import android.speech.RecognitionListener
import android.speech.tts.TextToSpeech
import android.text.InputType
import android.text.Editable
import android.text.TextWatcher
import java.text.SimpleDateFormat
import android.util.Base64
import android.view.Gravity
import android.view.View
import android.view.ViewGroup
import android.widget.*
import org.json.JSONArray
import org.json.JSONObject
import java.io.*
import java.net.HttpURLConnection
import java.net.URL
import java.net.URLEncoder
import java.security.KeyStore
import java.security.MessageDigest
import java.security.SecureRandom
import java.util.*
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec
import kotlin.concurrent.thread

// Amara Elite native Android app v1.2.2 Google sign-in primary; (Chris order 2026-12-28, not a PWA).
// Talks HTTPS only to skillzversity.com/agents/ APIs + MCP panel. WordPress
// admin login; password is never stored, session cookie is Keystore-encrypted.
// Nothing external sends/posts/spends: approvals queue server-side, Chris taps.

class ApkProvider : ContentProvider() {
    override fun onCreate() = true
    override fun query(u: Uri, p: Array<out String>?, s: String?, a: Array<out String>?, o: String?): Cursor? = null
    override fun getType(u: Uri) = "application/vnd.android.package-archive"
    override fun insert(u: Uri, v: ContentValues?) = null
    override fun delete(u: Uri, s: String?, a: Array<out String>?) = 0
    override fun update(u: Uri, v: ContentValues?, s: String?, a: Array<out String>?) = 0
    override fun openFile(uri: Uri, mode: String): ParcelFileDescriptor {
        val name = File(uri.lastPathSegment ?: "").name
        return ParcelFileDescriptor.open(File(context!!.cacheDir, "apks/$name"),
            ParcelFileDescriptor.MODE_READ_ONLY)
    }
}


// Background auto-update check (every ~6h via inexact alarm, plus on launch).
// Downloads + verifies new APK automatically; Android still requires Chris's
// one-tap install confirmation for sideloaded apps (no silent install possible
// without Play/device-owner). Notification opens the app to the update banner.
class UpdateReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val pending = goAsync()
        thread {
            try {
                val prefs = context.getSharedPreferences("amara", Context.MODE_PRIVATE)
                if (!prefs.getBoolean("auto_update", true)) return@thread
                val cookie = loadCookie(context) ?: return@thread
                val conn = URL("https://skillzversity.com/store/api.php?action=latest&app=amara&sv_internal=1")
                    .openConnection() as HttpURLConnection
                conn.instanceFollowRedirects = false; conn.connectTimeout = 20000; conn.readTimeout = 60000
                conn.setRequestProperty("Cookie", cookie); conn.setRequestProperty("X-SV-Internal-Check", "1")
                if (conn.responseCode != 200) return@thread
                val info = JSONObject(String(conn.inputStream.readBytes()))
                val pi = context.packageManager.getPackageInfo(context.packageName, 0)
                val myCode = if (Build.VERSION.SDK_INT >= 28) pi.longVersionCode else pi.versionCode.toLong()
                if (info.optLong("version_code", -1) <= myCode) return@thread
                val version = info.optString("latest_version")
                val dir = java.io.File(context.cacheDir, "apks").apply { mkdirs() }
                val out = java.io.File(dir, "amara-v$version.apk")
                if (!out.exists() || out.length() != info.optLong("size", -1)) {
                    val dl = URL("https://skillzversity.com/store/download.php?app=amara&version=$version")
                        .openConnection() as HttpURLConnection
                    dl.instanceFollowRedirects = false; dl.connectTimeout = 20000; dl.readTimeout = 120000
                    dl.setRequestProperty("Cookie", cookie); dl.setRequestProperty("X-SV-Internal-Check", "1")
                    if (dl.responseCode != 200) return@thread
                    dl.inputStream.use { i -> out.outputStream().use { i.copyTo(it) } }
                }
                val sha = MessageDigest.getInstance("SHA-256").digest(out.readBytes())
                    .joinToString("") { "%02x".format(it) }
                if (info.optString("sha256").isNotEmpty() && sha != info.optString("sha256")) {
                    out.delete(); return@thread
                }
                prefs.edit().putString("update_ready_version", version).apply()
                val nm = context.getSystemService(NotificationManager::class.java)
                nm.createNotificationChannel(NotificationChannel(
                    "sv_updates", "App updates", NotificationManager.IMPORTANCE_DEFAULT))
                val open = PendingIntent.getActivity(context, 42,
                    Intent(context, MainActivity::class.java)
                        .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP),
                    PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
                nm.notify(42, Notification.Builder(context, "sv_updates")
                    .setSmallIcon(android.R.drawable.stat_sys_download_done)
                    .setContentTitle("Amara update ready v$version")
                    .setContentText("Downloaded and verified. Tap, then one tap to install.")
                    .setContentIntent(open).setAutoCancel(true).build())
            } catch (e: Exception) { } finally { pending.finish() }
        }
    }
    private fun loadCookie(context: Context): String? = try {
        val s = context.getSharedPreferences("amara", Context.MODE_PRIVATE)
            .getString("cookie", null) ?: throw Exception("none")
        val (iv, enc) = s.split(":")
        val ks = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }
        val key = (ks.getEntry("amara_cookie_key", null) as KeyStore.SecretKeyEntry).secretKey
        val cipher = Cipher.getInstance("AES/GCM/NoPadding")
        cipher.init(Cipher.DECRYPT_MODE, key,
            GCMParameterSpec(128, Base64.decode(iv, Base64.NO_WRAP)))
        String(cipher.doFinal(Base64.decode(enc, Base64.NO_WRAP)))
    } catch (e: Exception) { null }
}

class ImageProvider : ContentProvider() {
    override fun onCreate() = true
    override fun query(u: Uri, p: Array<out String>?, s: String?, a: Array<out String>?, o: String?): Cursor? = null
    override fun getType(u: Uri) = if ((u.lastPathSegment ?: "").endsWith(".jpg")) "image/jpeg" else "image/png"
    override fun insert(u: Uri, v: ContentValues?) = null
    override fun delete(u: Uri, s: String?, a: Array<out String>?) = 0
    override fun update(u: Uri, v: ContentValues?, s: String?, a: Array<out String>?) = 0
    override fun openFile(uri: Uri, mode: String): ParcelFileDescriptor {
        val name = File(uri.lastPathSegment ?: "").name
        return ParcelFileDescriptor.open(File(context!!.cacheDir, "images/$name"),
            ParcelFileDescriptor.MODE_READ_ONLY)
    }
}

fun scheduleUpdateChecks(context: Context) {
    try {
        val am = context.getSystemService(AlarmManager::class.java)
        val pi = PendingIntent.getBroadcast(context, 42,
            Intent(context, UpdateReceiver::class.java),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
        am.setInexactRepeating(AlarmManager.ELAPSED_REALTIME_WAKEUP,
            SystemClock.elapsedRealtime() + 6 * 3600 * 1000L, 6 * 3600 * 1000L, pi)
    } catch (e: Exception) { }
}

class MainActivity : Activity() {
    companion object {
        const val BASE = "https://skillzversity.com"
        // Public web OAuth client id (not a secret), same client the website
        // Google sign-in uses; server verifies ID token audience against it.
        const val GOOGLE_WEB_CLIENT_ID = "11515971571-pdqdvbjj3ajl0nq1bd1a5kmjj4ql6hvn.apps.googleusercontent.com"
        val NAVY = Color.parseColor("#050F1E")
        val CARD = Color.parseColor("#0D1F38")
        val CARD2 = Color.parseColor("#12294A")
        val BLUE = Color.parseColor("#2E7CF6")
        val ORANGE = Color.parseColor("#F97316")
        val GREEN = Color.parseColor("#22C55E")
        val RED = Color.parseColor("#DC2626")
        val TEXT = Color.parseColor("#F2F6FC")
        val MUTED = Color.parseColor("#9FB3CC")
    }

    private val ui = Handler(Looper.getMainLooper())
    private lateinit var root: FrameLayout
    private var cookie: String? = null
    private var screen = "login"
    private var analytics: JSONObject? = null
    private var feed: JSONObject? = null
    private var panel: JSONObject? = null
    private data class ChatMsg(val who: String, val text: String, val at: Long = System.currentTimeMillis(), val imageB64: String? = null, val imageName: String? = null)
    private val chatLog = mutableListOf<ChatMsg>()
    private var chatTyping = false
    private var chatDraft = ""
    private var typingView: TextView? = null
    private var typingStep = 0
    private var tts: TextToSpeech? = null
    private var player: MediaPlayer? = null
    private var recognizer: SpeechRecognizer? = null
    private var callActive = false
    private var callMuted = false
    private var captionsOn = false
    private var callStarted = 0L
    private var callStatusView: TextView? = null
    private var callTimerView: TextView? = null
    private var callCaptionView: TextView? = null
    private var callFaceView: ImageView? = null
    private var callSpeaking = false
    private var listenRetries = 0
    private var speechSeq = 0
    private var approvalBadge = 0
    private var updateInfo: JSONObject? = null
    private var updateCheckedAt = 0L
    private var updateBannerKey = ""

    // ---------- secure cookie storage (Android Keystore AES-GCM) ----------
    private fun secretKey(): SecretKey {
        val ks = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }
        (ks.getEntry("amara_cookie_key", null) as? KeyStore.SecretKeyEntry)?.let { return it.secretKey }
        val gen = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, "AndroidKeyStore")
        gen.init(KeyGenParameterSpec.Builder("amara_cookie_key",
            KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT)
            .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
            .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE).build())
        return gen.generateKey()
    }
    private fun saveCookie(c: String?) {
        val p = getSharedPreferences("amara", Context.MODE_PRIVATE).edit()
        if (c == null) { p.remove("cookie").apply(); return }
        val cipher = Cipher.getInstance("AES/GCM/NoPadding")
        cipher.init(Cipher.ENCRYPT_MODE, secretKey())
        val enc = cipher.doFinal(c.toByteArray(Charsets.UTF_8))
        p.putString("cookie", Base64.encodeToString(cipher.iv, Base64.NO_WRAP) + ":" +
            Base64.encodeToString(enc, Base64.NO_WRAP)).apply()
    }
    private fun loadCookie(): String? {
        return try {
        val s = getSharedPreferences("amara", Context.MODE_PRIVATE).getString("cookie", null)
            ?: return null
        val (iv, enc) = s.split(":")
        val cipher = Cipher.getInstance("AES/GCM/NoPadding")
        cipher.init(Cipher.DECRYPT_MODE, secretKey(),
            GCMParameterSpec(128, Base64.decode(iv, Base64.NO_WRAP)))
        String(cipher.doFinal(Base64.decode(enc, Base64.NO_WRAP)), Charsets.UTF_8)
        } catch (e: Exception) { null }
    }

    // ---------- HTTP ----------
    private data class Resp(val code: Int, val body: String, val cookies: List<String>, val bytes: ByteArray?)
    private fun http(method: String, path: String, json: JSONObject? = null,
                     form: Map<String, String>? = null, wantBytes: Boolean = false): Resp {
        val conn = URL(BASE + path).openConnection() as HttpURLConnection
        conn.requestMethod = method
        conn.instanceFollowRedirects = false
        conn.connectTimeout = 20000; conn.readTimeout = 240000
        conn.setRequestProperty("User-Agent", "AmaraNative/1.3.0 Android")
        cookie?.let { conn.setRequestProperty("Cookie", it) }
        if (json != null) {
            conn.doOutput = true
            conn.setRequestProperty("Content-Type", "application/json")
            conn.outputStream.use { it.write(json.toString().toByteArray()) }
        } else if (form != null) {
            conn.doOutput = true
            conn.setRequestProperty("Content-Type", "application/x-www-form-urlencoded")
            val body = form.entries.joinToString("&") {
                URLEncoder.encode(it.key, "UTF-8") + "=" + URLEncoder.encode(it.value, "UTF-8") }
            conn.outputStream.use { it.write(body.toByteArray()) }
        }
        val code = conn.responseCode
        val stream = if (code in 200..399) conn.inputStream else conn.errorStream
        val bytes = stream?.readBytes()
        val setCookies = conn.headerFields["Set-Cookie"] ?: emptyList()
        conn.disconnect()
        return Resp(code, if (wantBytes) "" else String(bytes ?: ByteArray(0), Charsets.UTF_8),
            setCookies, bytes)
    }
    private fun api(path: String, json: JSONObject? = null, cb: (Int, JSONObject?) -> Unit) {
        thread {
            try {
                val r = http(if (json == null) "GET" else "POST", path, json)
                val obj = try { JSONObject(r.body) } catch (e: Exception) { null }
                ui.post { cb(r.code, obj) }
            } catch (e: Exception) { ui.post { cb(-1, null) } }
        }
    }

    // ---------- UI helpers ----------
    private fun dp(v: Int) = (v * resources.displayMetrics.density).toInt()
    private fun bg(color: Int, radius: Int = 18): GradientDrawable =
        GradientDrawable().apply { setColor(color); cornerRadius = dp(radius).toFloat() }
    private fun tv(text: String, size: Float = 15f, color: Int = TEXT, bold: Boolean = false): TextView =
        TextView(this).apply {
            this.text = text; textSize = size; setTextColor(color)
            if (bold) typeface = Typeface.DEFAULT_BOLD
            setLineSpacing(0f, 1.15f)
        }
    private fun card(): LinearLayout = LinearLayout(this).apply {
        orientation = LinearLayout.VERTICAL; background = bg(CARD)
        setPadding(dp(16), dp(14), dp(16), dp(14))
        layoutParams = LinearLayout.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT)
            .apply { setMargins(0, dp(6), 0, dp(6)) }
    }
    private fun btn(text: String, color: Int, onClick: () -> Unit): Button =
        Button(this).apply {
            this.text = text; setTextColor(Color.WHITE); textSize = 15f
            typeface = Typeface.DEFAULT_BOLD; background = bg(color, 14)
            setPadding(dp(18), dp(12), dp(18), dp(12)); isAllCaps = false
            setOnClickListener { onClick() }
        }
    private fun face(sizeDp: Int, round: Boolean = true): ImageView {
        val iv = ImageView(this)
        val bmp = BitmapFactory.decodeResource(resources, R.drawable.amara)
        iv.setImageBitmap(bmp); iv.scaleType = ImageView.ScaleType.CENTER_CROP
        iv.layoutParams = LinearLayout.LayoutParams(dp(sizeDp), dp(sizeDp))
        if (round) iv.clipToOutline = true
        iv.background = bg(CARD2, sizeDp / 2)
        iv.outlineProvider = object : android.view.ViewOutlineProvider() {
            override fun getOutline(v: View, o: android.graphics.Outline) {
                o.setOval(0, 0, v.width, v.height) }
        }
        return iv
    }
    private fun scroll(content: LinearLayout): ScrollView = ScrollView(this).apply {
        setBackgroundColor(NAVY); isFillViewport = true; addView(content)
    }
    private fun column(pad: Int = 18): LinearLayout = LinearLayout(this).apply {
        orientation = LinearLayout.VERTICAL
        setPadding(dp(pad), dp(pad), dp(pad), dp(96))
        layoutParams = ViewGroup.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT)
    }
    private fun toast(msg: String) = Toast.makeText(this, msg, Toast.LENGTH_LONG).show()

    private fun shell(content: View, active: String) {
        root.removeAllViews()
        val frame = FrameLayout(this).apply { setBackgroundColor(NAVY) }
        frame.addView(content, FrameLayout.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT))
        val nav = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL; setBackgroundColor(Color.parseColor("#081831"))
            setPadding(dp(8), dp(6), dp(8), dp(10))
            layoutParams = FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT, Gravity.BOTTOM)
        }
        fun navBtn(label: String, key: String, action: () -> Unit) {
            val b = TextView(this).apply {
                text = label; gravity = Gravity.CENTER; textSize = 13f
                setTextColor(if (active == key) ORANGE else MUTED)
                if (active == key) typeface = Typeface.DEFAULT_BOLD
                setPadding(0, dp(8), 0, dp(8))
                layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f)
                setOnClickListener { action() }
            }
            nav.addView(b)
        }
        navBtn("Home", "home") { showHome() }
        navBtn("Chat", "chat") { showChat() }
        navBtn(if (approvalBadge > 0) "Approvals ($approvalBadge)" else "Approvals", "approvals") { showApprovals() }
        navBtn("Call", "call") { showCall() }
        navBtn("More", "more") { showMore() }
        frame.addView(nav)
        root.addView(frame)
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        root = FrameLayout(this).apply { setBackgroundColor(NAVY) }
        setContentView(root)
        cookie = loadCookie()
        scheduleUpdateChecks(this)
        tts = TextToSpeech(this) { }
        if (Build.VERSION.SDK_INT >= 33 &&
            checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED)
            requestPermissions(arrayOf(Manifest.permission.POST_NOTIFICATIONS), 7)
        if (!handleAuthIntent(intent)) {
            if (cookie != null) { showHome(); refreshAll(); checkForUpdate(true) } else showLogin()
        }
    }
    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        setIntent(intent)
        handleAuthIntent(intent)
    }
    private fun b64url(bytes: ByteArray): String =
        Base64.encodeToString(bytes, Base64.URL_SAFE or Base64.NO_WRAP or Base64.NO_PADDING)
    private fun handleAuthIntent(intent: Intent?): Boolean {
        val data = intent?.data ?: return false
        if (data.scheme != "amara" || data.host != "auth") return false
        val code = data.getQueryParameter("code") ?: return false
        val state = data.getQueryParameter("state") ?: ""
        val prefs = getSharedPreferences("amara", Context.MODE_PRIVATE)
        val savedState = prefs.getString("google_state", null)
        val verifier = prefs.getString("google_verifier", null)
        prefs.edit().remove("google_state").remove("google_verifier").apply()
        showLogin()
        if (verifier == null || savedState == null || savedState != state) {
            toast("Google sign-in expired. Tap Continue with Google again.")
            return true
        }
        toast("Finishing Google sign-in...")
        thread {
            try {
                val r = http("POST", "/agents/google-app-login.php?action=exchange",
                    JSONObject().put("code", code).put("verifier", verifier))
                finishGoogleSession(r, "Google sign-in failed. Try again or use password below.")
            } catch (e: Exception) {
                ui.post { toast("Network error finishing Google sign-in.") }
            }
        }
        return true
    }
    private fun finishGoogleSession(r: Resp, failMsg: String) {
        val pairs = r.cookies.map { it.substringBefore(";") }
            .filter { it.contains("wordpress_logged_in") || it.contains("wordpress_sec") }
        if (r.code != 200 || pairs.isEmpty()) {
            ui.post { toast(failMsg) }
            return
        }
        cookie = pairs.joinToString("; ")
        val check = http("GET", "/agents/analytics.php?sv_internal=1")
        if (check.code == 200) {
            saveCookie(cookie)
            ui.post { showHome(); refreshAll(); checkForUpdate(true); toast("Signed in with Google. Welcome, Chris.") }
        } else {
            cookie = null
            ui.post { toast("Google account is not the admin account. Amara needs izuchrisa@gmail.com.") }
        }
    }
    private fun startGoogleBrowser(status: TextView) {
        // Works with the existing website Google client today; server runs
        // the verified Google web flow and hands back a one-time code bound
        // to this challenge. Only izuchrisa@gmail.com admin is allowlisted.
        val rnd = SecureRandom()
        val verifier = b64url(ByteArray(48).also { rnd.nextBytes(it) })
        val state = b64url(ByteArray(32).also { rnd.nextBytes(it) })
        val challenge = b64url(MessageDigest.getInstance("SHA-256")
            .digest(verifier.toByteArray(Charsets.UTF_8)))
        getSharedPreferences("amara", Context.MODE_PRIVATE).edit()
            .putString("google_state", state).putString("google_verifier", verifier).apply()
        status.text = "Opening Google sign-in..."
        val url = "$BASE/agents/google-app-login.php?action=start&state=" +
            URLEncoder.encode(state, "UTF-8") + "&challenge=" + URLEncoder.encode(challenge, "UTF-8")
        startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(url)))
    }
    private fun startGoogle(status: TextView) {
        // Google sign-in via the existing verified Skillzversity Google
        // client. Server verifies the Google ID token (audience, issuer,
        // signature, email_verified) and allowlists izuchrisa@gmail.com
        // admin only, then hands back a one-time code bound to this app.
        // Native Credential Manager can use action=token on the same
        // endpoint once an Android OAuth client exists in the project.
        startGoogleBrowser(status)
    }
    override fun onDestroy() {
        callActive = false; player?.release(); recognizer?.destroy(); tts?.shutdown()
        super.onDestroy()
    }

    // ---------- Login ----------
    private fun showLogin() {
        screen = "login"
        val col = column(24).apply { gravity = Gravity.CENTER_HORIZONTAL }
        col.addView(face(140).apply {
            (layoutParams as LinearLayout.LayoutParams).gravity = Gravity.CENTER_HORIZONTAL
            (layoutParams as LinearLayout.LayoutParams).setMargins(0, dp(36), 0, dp(16)) })
        col.addView(tv("Amara", 34f, TEXT, true).apply { gravity = Gravity.CENTER })
        col.addView(tv("Elite Sales and Market Research Agent", 15f, MUTED).apply {
            gravity = Gravity.CENTER; setPadding(0, dp(4), 0, dp(24)) })
        val user = EditText(this).apply {
            hint = "WordPress username or email"; setTextColor(TEXT); setHintTextColor(MUTED)
            background = bg(CARD, 14); setPadding(dp(16), dp(14), dp(16), dp(14))
            inputType = InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_VARIATION_EMAIL_ADDRESS
        }
        val pass = EditText(this).apply {
            hint = "Password (never stored)"; setTextColor(TEXT); setHintTextColor(MUTED)
            background = bg(CARD, 14); setPadding(dp(16), dp(14), dp(16), dp(14))
            inputType = InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_VARIATION_PASSWORD
            layoutParams = LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT)
                .apply { setMargins(0, dp(12), 0, dp(16)) }
        }
        val status = tv("", 14f, ORANGE).apply { gravity = Gravity.CENTER }
        val loginBtn = btn("Sign in to Amara", ORANGE) {
            val u = user.text.toString().trim(); val p = pass.text.toString()
            if (u.isEmpty() || p.isEmpty()) { status.text = "Enter your username and password."; return@btn }
            status.text = "Signing in securely..."
            thread {
                try {
                    // 1) WordPress login, capture session cookies (no password stored).
                    val r = http("POST", "/wp-login.php", form = mapOf(
                        "log" to u, "pwd" to p, "rememberme" to "forever",
                        "redirect_to" to "$BASE/agents/", "testcookie" to "1"))
                    val pairs = r.cookies.map { it.substringBefore(";") }
                        .filter { it.contains("wordpress_logged_in") || it.contains("wordpress_sec") }
                    if (pairs.isEmpty()) {
                        ui.post { status.text = "Sign-in failed. Check username and password." }
                        return@thread
                    }
                    cookie = pairs.joinToString("; ")
                    // 2) Prove admin access to the agents API before entering.
                    val check = http("GET", "/agents/analytics.php?sv_internal=1")
                    if (check.code == 200) {
                        saveCookie(cookie)
                        ui.post { pass.setText(""); showHome(); refreshAll(); checkForUpdate(true) }
                    } else {
                        cookie = null
                        ui.post { status.text = "Signed in, but this account is not an admin. Amara needs the admin account." }
                    }
                } catch (e: Exception) {
                    ui.post { status.text = "Network error. Check connection and try again." }
                }
            }
        }
        loginBtn.layoutParams = LinearLayout.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT)
        val googleBtn = btn("Continue with Google", Color.WHITE) { startGoogle(status) }
        googleBtn.setTextColor(Color.parseColor("#1F2937"))
        googleBtn.layoutParams = LinearLayout.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT)
            .apply { setMargins(0, 0, 0, dp(10)) }
        col.addView(googleBtn)
        col.addView(tv("Only izuchrisa@gmail.com, the admin account, can enter.", 13f, MUTED).apply {
            gravity = Gravity.CENTER; setPadding(0, 0, 0, dp(18)) })
        col.addView(tv("or use WordPress password", 13f, MUTED).apply {
            gravity = Gravity.CENTER; setPadding(0, 0, 0, dp(12)) })
        col.addView(user); col.addView(pass); col.addView(loginBtn); col.addView(status)
        col.addView(tv("Your house, your plug, your rules. Nothing sends or spends without your approval.",
            13f, MUTED).apply { gravity = Gravity.CENTER; setPadding(0, dp(20), 0, 0) })
        root.removeAllViews(); root.addView(scroll(col))
    }

    // ---------- Data ----------
    private fun refreshAll(after: (() -> Unit)? = null) {
        var pending = 3
        fun done() { if (--pending == 0) { updateBadge(); after?.invoke()
            if (screen == "home") showHome() } }
        api("/agents/analytics.php?sv_internal=1") { code, obj ->
            if (code == 200) analytics = obj
            if (code == 403) { cookie = null; saveCookie(null); showLogin() }
            done()
        }
        api("/agents/proactive.php?sv_internal=1") { code, obj ->
            if (code == 200) feed = obj; done() }
        api("/agents/mcp-panel.php?sv_internal=1") { code, obj ->
            if (code == 200) panel = obj; done() }
    }
    private fun pendingApprovals(): List<JSONObject> {
        val arr = panel?.optJSONArray("approvals") ?: return emptyList()
        return (0 until arr.length()).map { arr.getJSONObject(it) }
            .filter { it.optString("status") == "pending" }
    }
    private fun draftItems(): List<JSONObject> {
        val arr = feed?.optJSONArray("items") ?: return emptyList()
        return (0 until arr.length()).map { arr.getJSONObject(it) }
            .filter { it.has("draft") && !it.optBoolean("approved") }
    }
    private fun updateBadge() {
        approvalBadge = pendingApprovals().size + draftItems().size
        if (approvalBadge > 0) notifyApprovals(approvalBadge)
    }
    private fun notifyApprovals(n: Int) {
        // Notifications design: only approvals waiting, morning brief, critical.
        val nm = getSystemService(NotificationManager::class.java)
        nm.createNotificationChannel(NotificationChannel(
            "amara_approvals", "Amara approvals", NotificationManager.IMPORTANCE_DEFAULT))
        val notif = android.app.Notification.Builder(this, "amara_approvals")
            .setSmallIcon(android.R.drawable.ic_dialog_info)
            .setContentTitle("Amara needs your tap")
            .setContentText("$n approval${if (n == 1) "" else "s"} waiting. Nothing executes without you.")
            .setAutoCancel(true).build()
        try { nm.notify(1, notif) } catch (e: Exception) { }
    }

    private fun greeting(): String {
        val h = Calendar.getInstance().get(Calendar.HOUR_OF_DAY)
        return when { h < 12 -> "Morning"; h < 18 -> "Afternoon"; else -> "Evening" }
    }


    // ---------- In-app update check (private Store latest API) ----------
    private fun installedVersionCode(): Long = try {
        val pi = packageManager.getPackageInfo(packageName, 0)
        if (Build.VERSION.SDK_INT >= 28) pi.longVersionCode else pi.versionCode.toLong()
    } catch (e: Exception) { -1 }
    private fun installedVersionName(): String = try {
        packageManager.getPackageInfo(packageName, 0).versionName ?: "0"
    } catch (e: Exception) { "0" }
    // Semantic compare: returns >0 if a newer than b. Handles 1.2.20 > 1.2.9.
    private fun compareVersions(a: String, b: String): Int {
        val pa = a.split(".").map { it.filter { c -> c.isDigit() }.toIntOrNull() ?: 0 }
        val pb = b.split(".").map { it.filter { c -> c.isDigit() }.toIntOrNull() ?: 0 }
        for (i in 0 until maxOf(pa.size, pb.size)) {
            val d = (pa.getOrElse(i) { 0 }) - (pb.getOrElse(i) { 0 })
            if (d != 0) return d
        }
        return 0
    }
    private fun isUpdateAvailable(latest: JSONObject): Boolean {
        val latestCode = latest.optLong("version_code", -1)
        val myCode = installedVersionCode()
        if (latestCode > 0 && myCode > 0) return latestCode > myCode
        return compareVersions(latest.optString("latest_version"), installedVersionName()) > 0
    }
    private fun checkForUpdate(force: Boolean = false) {
        if (cookie == null) return
        val now = System.currentTimeMillis()
        if (!force && now - updateCheckedAt < 30000) return
        updateCheckedAt = now
        api("/store/api.php?action=latest&app=amara&sv_internal=1") { code, obj ->
            if (code == 200 && obj != null && isUpdateAvailable(obj)) {
                val key = obj.optString("latest_version")
                val isNew = updateInfo?.optString("latest_version") != key
                updateInfo = obj
                if (getSharedPreferences("amara", Context.MODE_PRIVATE)
                        .getBoolean("auto_update", true)) downloadUpdate(obj, silent = true)
                // Re-render current screen once so banner appears; chat draft preserved.
                if (isNew && (screen == "home" || screen == "chat")) {
                    if (screen == "home") showHome() else showChat()
                }
            } else if (code == 200) {
                updateInfo = null
            }
        }
    }
    private fun updateDismissed(version: String): Boolean {
        val p = getSharedPreferences("amara", Context.MODE_PRIVATE)
        return p.getString("update_dismissed_version", null) == version &&
            System.currentTimeMillis() < p.getLong("update_dismissed_until", 0)
    }
    private fun updateBanner(): View? {
        val info = updateInfo ?: return null
        val version = info.optString("latest_version")
        if (version.isEmpty() || updateDismissed(version)) return null
        val c = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            background = GradientDrawable(GradientDrawable.Orientation.TL_BR,
                intArrayOf(Color.parseColor("#7C2D12"), Color.parseColor("#431407")))
                .apply { cornerRadius = dp(18).toFloat(); setStroke(dp(2), ORANGE) }
            setPadding(dp(16), dp(14), dp(16), dp(14))
            layoutParams = LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT)
                .apply { setMargins(dp(12), dp(10), dp(12), dp(10)) }
        }
        c.addView(tv("Update available  ·  Amara v$version", 18f, TEXT, true))
        c.addView(tv("You are on v${installedVersionName()}. " +
            info.optString("release_notes").take(220), 14f, Color.parseColor("#FED7AA"))
            .apply { setPadding(0, dp(4), 0, dp(10)) })
        val row = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        row.addView(btn(if (java.io.File(cacheDir, "apks/amara-v$version.apk").exists()) "Install update now" else "Update now", ORANGE) { startUpdate(info) }.apply {
            layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f)
                .apply { setMargins(0, 0, dp(6), 0) } })
        row.addView(btn("Later", CARD2) {
            getSharedPreferences("amara", Context.MODE_PRIVATE).edit()
                .putString("update_dismissed_version", version)
                .putLong("update_dismissed_until", System.currentTimeMillis() + 24 * 3600 * 1000)
                .apply()
            if (screen == "home") showHome() else if (screen == "chat") showChat()
        }.apply {
            layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f)
                .apply { setMargins(dp(6), 0, 0, 0) } })
        c.addView(row)
        return c
    }
    private fun startUpdate(info: JSONObject) {
        val cached = java.io.File(cacheDir, "apks/amara-v${info.optString("latest_version")}.apk")
        if (cached.exists()) { downloadUpdate(info) ; return }
        // Prefer Chris's Store app; fall back to authenticated download + installer.
        val storeLaunch = packageManager.getLaunchIntentForPackage("com.skillzversity.store")
        if (storeLaunch != null) {
            toast("Opening your Store. Tap Update on Amara Elite.")
            startActivity(storeLaunch); return
        }
        downloadUpdate(info)
    }
    private fun downloadUpdate(info: JSONObject, silent: Boolean = false) {
        if (!silent && Build.VERSION.SDK_INT >= 26 && !packageManager.canRequestPackageInstalls()) {
            toast("Allow installs from Amara once, then tap Update now again.")
            startActivity(Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES,
                Uri.parse("package:$packageName"))); return
        }
        val version = info.optString("latest_version")
        if (!silent) toast("Downloading Amara v$version...")
        thread { try {
            val conn = URL("$BASE/store/download.php?app=amara&version=$version")
                .openConnection() as HttpURLConnection
            conn.instanceFollowRedirects = false
            conn.connectTimeout = 20000; conn.readTimeout = 120000
            conn.setRequestProperty("X-SV-Internal-Check", "1")
            cookie?.let { conn.setRequestProperty("Cookie", it) }
            if (conn.responseCode != 200) {
                if (!silent) ui.post { toast("Update download blocked (${conn.responseCode}). Sign in again.") }
                return@thread
            }
            val dir = File(cacheDir, "apks").apply { mkdirs() }
            val name = "amara-v$version.apk"; val out = File(dir, name)
            conn.inputStream.use { input -> out.outputStream().use { input.copyTo(it) } }
            val sha = MessageDigest.getInstance("SHA-256").digest(out.readBytes())
                .joinToString("") { "%02x".format(it) }
            val expected = info.optString("sha256")
            if (expected.isNotEmpty() && sha != expected) {
                out.delete()
                if (!silent) ui.post { toast("Update failed checksum. Nothing installed.") }; return@thread
            }
            getSharedPreferences("amara", Context.MODE_PRIVATE).edit()
                .putString("update_ready_version", version).apply()
            if (silent) { ui.post {
                toast("Amara v$version update downloaded. Tap Install update when ready.")
                if (screen == "home") showHome() else if (screen == "chat") showChat() }
                return@thread }
            ui.post {
                toast("Verified. Opening Android installer...")
                val uri = Uri.parse("content://com.skillzversity.amara.apkprovider/$name")
                startActivity(Intent(Intent.ACTION_VIEW).apply {
                    setDataAndType(uri, "application/vnd.android.package-archive")
                    addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION or Intent.FLAG_ACTIVITY_NEW_TASK) })
            }
        } catch (e: Exception) { if (!silent) ui.post { toast("Update error: ${e.message}") } } }
    }

    // ---------- Home: person first, one home, numbers story ----------
    private fun showHome() {
        screen = "home"
        checkForUpdate()
        val col = column()
        updateBanner()?.let { col.addView(it) }
        val head = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        head.addView(face(84))
        val headText = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL; setPadding(dp(16), dp(6), 0, 0) }
        headText.addView(tv("${greeting()} Chris, I am Amara.", 21f, TEXT, true))
        val today = analytics?.optJSONObject("today")
        val visits = today?.optInt("human_pageviews", -1) ?: -1
        val briefItem = feed?.optJSONArray("items")?.let { arr ->
            (0 until arr.length()).map { arr.getJSONObject(it) }
                .firstOrNull { it.optString("type") == "brief" } }
        val briefLine = when {
            briefItem != null -> briefItem.optString("title")
            visits >= 0 -> "$visits visits today. $approvalBadge approval${if (approvalBadge == 1) "" else "s"} waiting on your word."
            else -> "Pulling your live numbers through my MCP plug..."
        }
        headText.addView(tv(briefLine, 15f, MUTED).apply { setPadding(0, dp(6), 0, 0) })
        head.addView(headText)
        col.addView(head)

        // Three big numbers, story not rows.
        val nums = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL
            layoutParams = LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT)
                .apply { setMargins(0, dp(18), 0, 0) } }
        fun bigNum(value: String, label: String, meaning: String) {
            val c = LinearLayout(this).apply {
                orientation = LinearLayout.VERTICAL; background = bg(CARD)
                setPadding(dp(12), dp(14), dp(12), dp(14))
                layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f)
                    .apply { setMargins(dp(3), 0, dp(3), 0) } }
            c.addView(tv(value, 26f, TEXT, true))
            c.addView(tv(label, 12f, BLUE, true))
            c.addView(tv(meaning, 12f, MUTED).apply { setPadding(0, dp(4), 0, 0) })
            nums.addView(c)
        }
        val visitors = today?.optInt("est_uniques", -1) ?: -1
        val week = analytics?.optJSONObject("last7d")?.optInt("human_pageviews", -1) ?: -1
        bigNum(if (visits >= 0) "$visits" else "...", "VISITS TODAY",
            if (visitors >= 0) "about $visitors people, your views excluded" else "loading live traffic")
        bigNum(if (week >= 0) "$week" else "...", "VISITS 7 DAYS", "reach is arriving")
        bigNum("$approvalBadge", "YOUR TAPS", if (approvalBadge == 0) "nothing waiting, all clear" else "approvals waiting on you")
        col.addView(nums)

        val actions = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL
            layoutParams = LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT)
                .apply { setMargins(0, dp(16), 0, 0) } }
        val callBtn = btn("Call Amara", ORANGE) { showCall() }.apply {
            layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f)
                .apply { setMargins(0, 0, dp(6), 0) } }
        val chatBtn = btn("Chat", BLUE) { showChat() }.apply {
            layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f)
                .apply { setMargins(dp(6), 0, 0, 0) } }
        actions.addView(callBtn); actions.addView(chatBtn)
        col.addView(actions)

        // Latest noticed / brief card
        val items = feed?.optJSONArray("items")
        if (items != null && items.length() > 0) {
            col.addView(tv("Latest from Amara", 17f, TEXT, true).apply { setPadding(0, dp(20), 0, dp(2)) })
            for (i in 0 until minOf(3, items.length())) {
                val it = items.getJSONObject(i)
                val c = card()
                c.addView(tv(it.optString("type").uppercase(Locale.US) + "  ·  " +
                    it.optString("created").take(16).replace("T", " "), 11f, BLUE, true))
                c.addView(tv(it.optString("title"), 16f, TEXT, true).apply { setPadding(0, dp(4), 0, 0) })
                c.addView(tv(it.optString("body").take(280), 14f, MUTED).apply { setPadding(0, dp(4), 0, 0) })
                col.addView(c)
            }
        }
        val refresh = btn("Refresh live numbers", CARD2) { toast("Refreshing..."); refreshAll() }
        refresh.layoutParams = LinearLayout.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT)
            .apply { setMargins(0, dp(14), 0, 0) }
        col.addView(refresh)
        shell(scroll(col), "home")
    }

    // ---------- Chat: normal professional messaging ----------
    private fun bubbleBg(mine: Boolean): GradientDrawable {
        val r = dp(18).toFloat(); val tail = dp(4).toFloat()
        return GradientDrawable(
            GradientDrawable.Orientation.TL_BR,
            if (mine) intArrayOf(Color.parseColor("#2563EB"), Color.parseColor("#1D4ED8"))
            else intArrayOf(Color.parseColor("#182F4F"), Color.parseColor("#13263F"))
        ).apply {
            // Tail corner: bottom-right for mine, bottom-left for Amara.
            cornerRadii = if (mine) floatArrayOf(r, r, r, r, tail, tail, r, r)
                          else floatArrayOf(r, r, r, r, r, r, tail, tail)
            if (!mine) setStroke(dp(1), Color.parseColor("#223E63"))
        }
    }
    private fun timeLabel(at: Long): String =
        SimpleDateFormat("h:mm a", Locale.US).format(Date(at))

    private fun showChat(prefill: String? = null) {
        screen = "chat"
        if (prefill != null) chatDraft = prefill
        val maxBubble = (resources.displayMetrics.widthPixels * 0.78).toInt()

        val page = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL; setBackgroundColor(Color.parseColor("#071426"))
            setPadding(0, 0, 0, dp(64)) // clear bottom nav
        }

        // Header: back, avatar, name + online Elite subtitle, call, more
        val header = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL
            setBackgroundColor(Color.parseColor("#0A1B33"))
            setPadding(dp(6), dp(10), dp(10), dp(10))
        }
        header.addView(tv("‹", 30f, TEXT).apply {
            gravity = Gravity.CENTER; setPadding(dp(8), 0, dp(4), 0)
            setOnClickListener { showHome() } })
        header.addView(face(44))
        val ht = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL; setPadding(dp(11), 0, 0, 0)
            layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f) }
        ht.addView(tv("Amara", 17f, TEXT, true))
        ht.addView(tv(if (chatTyping) "typing…" else "● online · Elite Sales & Market Research",
            12f, if (chatTyping) BLUE else GREEN).apply { maxLines = 1 })
        header.addView(ht)
        header.addView(tv("☎", 19f, Color.WHITE).apply {
            gravity = Gravity.CENTER; background = bg(ORANGE, 22)
            layoutParams = LinearLayout.LayoutParams(dp(42), dp(42))
            setOnClickListener { showCall() } })
        header.addView(tv("⋮", 24f, MUTED).apply {
            gravity = Gravity.CENTER; setPadding(dp(10), 0, dp(2), 0)
            setOnClickListener { showMore() } })
        page.addView(header)
        checkForUpdate()
        updateBanner()?.let { page.addView(it) }
        page.addView(View(this).apply { setBackgroundColor(Color.parseColor("#1B3355"))
            layoutParams = LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(1)) })

        // Messages
        val logView = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL; setPadding(dp(12), dp(12), dp(12), dp(8)) }
        // Date separator
        logView.addView(tv("Today", 11f, MUTED, true).apply {
            gravity = Gravity.CENTER; background = bg(Color.parseColor("#12294A"), 12)
            setPadding(dp(12), dp(4), dp(12), dp(4))
            layoutParams = LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.WRAP_CONTENT, ViewGroup.LayoutParams.WRAP_CONTENT)
                .apply { gravity = Gravity.CENTER_HORIZONTAL; setMargins(0, dp(2), 0, dp(12)) } })

        val msgs = if (chatLog.isEmpty())
            listOf(ChatMsg("agent",
                "Hi Chris, I am Amara. Ask me for today's report, market research, or a draft. " +
                "I pull real numbers through my MCP plug. Nothing external sends without your approval."))
            else chatLog.toList()

        for (m in msgs) {
            val mine = m.who == "you"
            val row = LinearLayout(this).apply {
                orientation = LinearLayout.HORIZONTAL
                gravity = if (mine) Gravity.END else Gravity.START
                layoutParams = LinearLayout.LayoutParams(
                    ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT)
                    .apply { setMargins(0, dp(3), 0, dp(3)) } }
            if (!mine) {
                row.addView(face(28).apply {
                    (layoutParams as LinearLayout.LayoutParams).setMargins(0, dp(2), dp(7), 0) })
            }
            val bubble = LinearLayout(this).apply {
                orientation = LinearLayout.VERTICAL; background = bubbleBg(mine)
                setPadding(dp(13), dp(9), dp(13), dp(6))
                layoutParams = LinearLayout.LayoutParams(
                    ViewGroup.LayoutParams.WRAP_CONTENT, ViewGroup.LayoutParams.WRAP_CONTENT) }
            if (m.imageB64 != null) {
                try {
                    val bytes = Base64.decode(m.imageB64, Base64.DEFAULT)
                    val bmp = BitmapFactory.decodeByteArray(bytes, 0, bytes.size)
                    if (bmp != null) {
                        val w = maxBubble - dp(26)
                        val h = (w.toFloat() * bmp.height / bmp.width).toInt()
                            .coerceIn(dp(120), dp(420))
                        bubble.addView(ImageView(this).apply {
                            setImageBitmap(bmp); scaleType = ImageView.ScaleType.CENTER_CROP
                            layoutParams = LinearLayout.LayoutParams(w, h)
                                .apply { setMargins(0, 0, 0, dp(8)) }
                            setOnClickListener { showImageViewer(m) }
                        })
                    }
                } catch (e: Exception) { }
            }
            if (m.text.isNotBlank()) bubble.addView(tv(m.text, 15f, TEXT).apply {
                maxWidth = maxBubble; setLineSpacing(0f, 1.22f) })
            bubble.addView(tv(timeLabel(m.at) + if (mine) "  ✓✓" else "", 10f,
                if (mine) Color.parseColor("#BFDBFE") else MUTED).apply {
                gravity = Gravity.END; setPadding(dp(24), dp(3), 0, 0) })
            row.addView(bubble)
            logView.addView(row)
        }

        // Typing indicator
        if (chatTyping) {
            val row = LinearLayout(this).apply {
                orientation = LinearLayout.HORIZONTAL; gravity = Gravity.START
                layoutParams = LinearLayout.LayoutParams(
                    ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT)
                    .apply { setMargins(0, dp(3), 0, dp(3)) } }
            row.addView(face(28).apply {
                (layoutParams as LinearLayout.LayoutParams).setMargins(0, dp(2), dp(7), 0) })
            typingView = tv("● ● ●", 13f, MUTED).apply {
                background = bubbleBg(false); setPadding(dp(14), dp(10), dp(14), dp(10)) }
            row.addView(typingView)
            logView.addView(row)
            animateTyping()
        } else typingView = null

        val scroller = ScrollView(this).apply {
            isFillViewport = false; setBackgroundColor(Color.parseColor("#071426"))
            layoutParams = LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, 0, 1f)
            addView(logView) }
        page.addView(scroller)
        scroller.post { scroller.fullScroll(View.FOCUS_DOWN) }

        // Quick chips above composer
        val chips = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL; setPadding(dp(12), dp(6), dp(12), dp(2)) }
        listOf("Today's report" to "Give me today's report",
               "Market research" to "Do elite market research: compare our Excel and Power BI pricing and positioning, use live pipeline numbers, cite sources, and propose one experiment",
               "Hot leads" to "Show me hot leads",
               "Excel flyer" to "Make me a flyer for the Excel course",
               "Traffic chart" to "Send me a chart of our traffic").forEach { (label, q) ->
            chips.addView(tv(label, 13f, Color.parseColor("#BFDBFE"), true).apply {
                background = bg(Color.parseColor("#12294A"), 16)
                setPadding(dp(14), dp(8), dp(14), dp(8))
                layoutParams = LinearLayout.LayoutParams(
                    ViewGroup.LayoutParams.WRAP_CONTENT, ViewGroup.LayoutParams.WRAP_CONTENT)
                    .apply { setMargins(0, 0, dp(8), 0) }
                setOnClickListener { if (!chatTyping) sendChat(q) } })
        }
        page.addView(HorizontalScrollView(this).apply {
            addView(chips); isHorizontalScrollBarEnabled = false })

        // Sticky composer: attach, pill input, mic, send
        val composer = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL
            setBackgroundColor(Color.parseColor("#0A1B33"))
            setPadding(dp(10), dp(8), dp(10), dp(10)) }
        composer.addView(tv("+", 24f, MUTED).apply {
            gravity = Gravity.CENTER; background = bg(Color.parseColor("#12294A"), 22)
            layoutParams = LinearLayout.LayoutParams(dp(42), dp(42))
            setOnClickListener {
                try {
                    val pick = Intent(Intent.ACTION_GET_CONTENT).apply {
                        type = "image/*"; addCategory(Intent.CATEGORY_OPENABLE) }
                    @Suppress("DEPRECATION") startActivityForResult(
                        Intent.createChooser(pick, "Send image to Amara"), 43)
                } catch (e: Exception) { toast("No image picker available on this phone.") }
            } })
        val input = EditText(this).apply {
            hint = "Message Amara"; setTextColor(TEXT); setHintTextColor(MUTED)
            textSize = 15f; background = bg(Color.parseColor("#12294A"), 24)
            setPadding(dp(16), dp(11), dp(16), dp(11))
            maxLines = 4; isSingleLine = false
            inputType = InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_MULTI_LINE or
                InputType.TYPE_TEXT_FLAG_CAP_SENTENCES
            layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f)
                .apply { setMargins(dp(8), 0, dp(8), 0) }
            setText(chatDraft); setSelection(text.length)
            addTextChangedListener(object : TextWatcher {
                override fun afterTextChanged(e: Editable?) { chatDraft = e?.toString() ?: "" }
                override fun beforeTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) {}
                override fun onTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) {}
            })
        }
        composer.addView(input)
        composer.addView(tv("🎤", 17f, MUTED).apply {
            gravity = Gravity.CENTER; background = bg(Color.parseColor("#12294A"), 22)
            layoutParams = LinearLayout.LayoutParams(dp(42), dp(42))
                .apply { setMargins(0, 0, dp(8), 0) }
            setOnClickListener { dictateToComposer() } })
        composer.addView(tv("➤", 18f, Color.WHITE).apply {
            gravity = Gravity.CENTER; background = bg(ORANGE, 22)
            layoutParams = LinearLayout.LayoutParams(dp(42), dp(42))
            setOnClickListener {
                val t = input.text.toString().trim()
                if (t.isNotEmpty() && !chatTyping) { chatDraft = ""; input.setText(""); sendChat(t) }
            } })
        page.addView(composer)
        shell(page, "chat")
    }

    private fun animateTyping() {
        val frames = listOf("● ○ ○", "○ ● ○", "○ ○ ●", "● ● ●")
        ui.postDelayed(object : Runnable {
            override fun run() {
                val v = typingView ?: return
                if (!chatTyping || screen != "chat") return
                typingStep = (typingStep + 1) % frames.size
                v.text = frames[typingStep]
                ui.postDelayed(this, 350)
            }
        }, 350)
    }

    private fun dictateToComposer() {
        try {
            val intent = Intent(RecognizerIntent.ACTION_RECOGNIZE_SPEECH).apply {
                putExtra(RecognizerIntent.EXTRA_LANGUAGE_MODEL,
                    RecognizerIntent.LANGUAGE_MODEL_FREE_FORM)
                putExtra(RecognizerIntent.EXTRA_PROMPT, "Speak to Amara")
            }
            @Suppress("DEPRECATION") startActivityForResult(intent, 42)
        } catch (e: Exception) { toast("Voice input is not available on this phone.") }
    }

    @Deprecated("Deprecated in Java")
    override fun onActivityResult(requestCode: Int, resultCode: Int, data: Intent?) {
        @Suppress("DEPRECATION") super.onActivityResult(requestCode, resultCode, data)
        if (requestCode == 43 && resultCode == RESULT_OK) {
            val uri = data?.data
            if (uri != null && !chatTyping) {
                thread {
                    try {
                        val bmp = contentResolver.openInputStream(uri)?.use {
                            BitmapFactory.decodeStream(it) } ?: throw Exception("unreadable")
                        val scale = minOf(1f, 1280f / maxOf(bmp.width, bmp.height))
                        val scaled = if (scale < 1f) Bitmap.createScaledBitmap(bmp,
                            (bmp.width * scale).toInt(), (bmp.height * scale).toInt(), true) else bmp
                        val baos = ByteArrayOutputStream()
                        scaled.compress(Bitmap.CompressFormat.JPEG, 85, baos)
                        val b64 = Base64.encodeToString(baos.toByteArray(), Base64.NO_WRAP)
                        ui.post {
                            val t = chatDraft.trim().ifBlank {
                                "Review this image for Skillzversity sales: headline, price clarity, proof, call to action, errors, fix." }
                            chatDraft = ""
                            sendChat(t, imageB64 = b64, imageMime = "image/jpeg",
                                imageName = "chris-image.jpg")
                        }
                    } catch (e: Exception) {
                        ui.post { toast("That image could not be read. Try a JPG or PNG.") }
                    }
                }
            }
        }
        if (requestCode == 42 && resultCode == RESULT_OK) {
            val said = data?.getStringArrayListExtra(RecognizerIntent.EXTRA_RESULTS)
                ?.firstOrNull()?.trim().orEmpty()
            if (said.isNotEmpty()) {
                chatDraft = if (chatDraft.isBlank()) said else chatDraft.trim() + " " + said
                if (screen == "chat") showChat()
            }
        }
    }

    private fun sendChat(text: String, mode: String = "chat", imageB64: String? = null, imageMime: String = "image/jpeg", imageName: String? = null, cb: ((String) -> Unit)? = null) {
        chatLog.add(ChatMsg("you", text, imageB64 = imageB64, imageName = imageName))
        if (mode == "chat") { chatTyping = true; showChat() }
        val hist = JSONArray()
        chatLog.dropLast(1).takeLast(8).forEach {
            hist.put(JSONObject().put("who", it.who).put("text", it.text)) }
        val payload = JSONObject().put("message", text).put("history", hist).put("mode", mode)
        if (imageB64 != null) payload.put("image",
            JSONObject().put("mime", imageMime).put("data", imageB64))
        api("/agents/chat.php?sv_internal=1", payload) { code, obj ->
            val reply = obj?.optString("reply")?.takeIf { it.isNotBlank() }
                ?: obj?.optString("error")?.takeIf { it.isNotBlank() }
                ?: "I could not reach my brain just now (code $code). Try again in a moment."
            val img = obj?.optJSONObject("image")
            chatLog.add(ChatMsg("agent", reply,
                imageB64 = img?.optString("data")?.takeIf { it.isNotBlank() },
                imageName = img?.optString("filename")?.takeIf { it.isNotBlank() }))
            if (mode == "chat") {
                chatTyping = false
                if (screen == "chat") showChat()
            }
            cb?.invoke(reply)
        }
    }

    // ---------- Image viewer: tap image, save, share ----------
    private fun showImageViewer(m: ChatMsg) {
        val b64 = m.imageB64 ?: return
        val bytes = try { Base64.decode(b64, Base64.DEFAULT) } catch (e: Exception) { return }
        val bmp = BitmapFactory.decodeByteArray(bytes, 0, bytes.size) ?: return
        val name = m.imageName ?: "amara-image.png"
        val page = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL; setBackgroundColor(Color.BLACK)
            setPadding(dp(14), dp(14), dp(14), dp(80)) }
        page.addView(tv("‹ Back to chat", 16f, TEXT, true).apply {
            setPadding(0, dp(6), 0, dp(10)); setOnClickListener { showChat() } })
        page.addView(ImageView(this).apply {
            setImageBitmap(bmp); scaleType = ImageView.ScaleType.FIT_CENTER
            layoutParams = LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, 0, 1f) })
        if (m.text.isNotBlank()) page.addView(tv(m.text.take(220), 13f, MUTED).apply {
            setPadding(0, dp(10), 0, dp(10)) })
        val row = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        row.addView(btn("Save image", ORANGE) {
            try {
                val mime = if (name.endsWith(".jpg")) "image/jpeg" else "image/png"
                val values = ContentValues().apply {
                    put(MediaStore.Images.Media.DISPLAY_NAME, name)
                    put(MediaStore.Images.Media.MIME_TYPE, mime)
                    if (Build.VERSION.SDK_INT >= 29)
                        put(MediaStore.Images.Media.RELATIVE_PATH, "Pictures/Skillzversity")
                }
                val uri = contentResolver.insert(
                    MediaStore.Images.Media.EXTERNAL_CONTENT_URI, values)
                    ?: throw Exception("no uri")
                contentResolver.openOutputStream(uri)?.use { it.write(bytes) }
                toast("Saved to Pictures/Skillzversity")
            } catch (e: Exception) { toast("Save failed. Use Share instead.") }
        }.apply { layoutParams = LinearLayout.LayoutParams(0,
            ViewGroup.LayoutParams.WRAP_CONTENT, 1f).apply { setMargins(0, 0, dp(8), 0) } })
        row.addView(btn("Share", BLUE) {
            try {
                val dir = File(cacheDir, "images").apply { mkdirs() }
                val f = File(dir, name); f.writeBytes(bytes)
                val uri = Uri.parse("content://com.skillzversity.amara.imageprovider/$name")
                val send = Intent(Intent.ACTION_SEND).apply {
                    type = if (name.endsWith(".jpg")) "image/jpeg" else "image/png"
                    putExtra(Intent.EXTRA_STREAM, uri)
                    putExtra(Intent.EXTRA_TEXT, m.text.take(300))
                    addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION) }
                startActivity(Intent.createChooser(send, "Share image"))
            } catch (e: Exception) { toast("Share failed on this phone.") }
        }.apply { layoutParams = LinearLayout.LayoutParams(0,
            ViewGroup.LayoutParams.WRAP_CONTENT, 1f) })
        page.addView(row)
        shell(page, "chat")
    }

    // ---------- Approvals: swipe-free one-thumb cards ----------
    private fun showApprovals() {
        screen = "approvals"
        val col = column()
        col.addView(tv("Approvals waiting", 24f, TEXT, true))
        col.addView(tv("One thumb, two seconds. Approve executes the exact action only. " +
            "An approved email draft still does not send without your exact-text approval.",
            14f, MUTED).apply { setPadding(0, dp(6), 0, dp(10)) })

        val pend = pendingApprovals()
        val drafts = draftItems()
        if (pend.isEmpty() && drafts.isEmpty()) {
            val c = card()
            c.addView(tv("All clear, Chris.", 18f, GREEN, true))
            c.addView(tv("No approvals waiting. Amara's write tools queue here and never execute on their own.",
                15f, MUTED).apply { setPadding(0, dp(6), 0, 0) })
            col.addView(c)
        }
        for (a in pend) {
            val c = card()
            c.addView(tv("MCP ACTION · " + a.optString("tool").uppercase(Locale.US), 11f, ORANGE, true))
            c.addView(tv(a.optString("summary"), 17f, TEXT, true).apply { setPadding(0, dp(6), 0, 0) })
            c.addView(tv("Queued by ${a.optString("agent")} · " +
                a.optString("created").take(16).replace("T", " ") + " UTC. Nothing executed yet.",
                13f, MUTED).apply { setPadding(0, dp(4), 0, dp(12)) })
            val row = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
            val approve = btn("Approve exact action", GREEN) {
                api("/agents/mcp-panel.php?sv_internal=1",
                    JSONObject().put("action", "approve").put("id", a.optString("id"))) { _, obj ->
                    toast(obj?.optJSONObject("item")?.optString("result") ?: "Approved.")
                    refreshAll { showApprovals() }
                }
            }
            approve.layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1.4f)
                .apply { setMargins(0, 0, dp(6), 0) }
            val reject = btn("Reject", RED) {
                api("/agents/mcp-panel.php?sv_internal=1",
                    JSONObject().put("action", "reject").put("id", a.optString("id"))) { _, _ ->
                    toast("Rejected. Nothing executed."); refreshAll { showApprovals() }
                }
            }
            reject.layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f)
                .apply { setMargins(dp(6), 0, 0, 0) }
            row.addView(approve); row.addView(reject); c.addView(row)
            col.addView(c)
        }
        for (d in drafts) {
            val draft = d.optJSONObject("draft") ?: continue
            val c = card()
            c.addView(tv("DRAFT · " + d.optString("type").uppercase(Locale.US), 11f, BLUE, true))
            c.addView(tv(draft.optString("title"), 17f, TEXT, true).apply { setPadding(0, dp(6), 0, 0) })
            c.addView(tv(draft.optString("segment"), 13f, MUTED))
            c.addView(tv(draft.optString("body"), 15f, TEXT).apply { setPadding(0, dp(8), 0, dp(12)) })
            val row = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
            val approve = btn("Approve draft (does not send)", GREEN) {
                api("/agents/proactive.php?sv_internal=1",
                    JSONObject().put("action", "approve").put("id", d.optString("id"))) { _, _ ->
                    toast("Approved only. Nothing sent."); refreshAll { showApprovals() }
                }
            }
            approve.layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1.4f)
                .apply { setMargins(0, 0, dp(6), 0) }
            val dismiss = btn("Dismiss", CARD2) {
                api("/agents/proactive.php?sv_internal=1",
                    JSONObject().put("action", "dismiss").put("id", d.optString("id"))) { _, _ ->
                    refreshAll { showApprovals() }
                }
            }
            dismiss.layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f)
                .apply { setMargins(dp(6), 0, 0, 0) }
            row.addView(approve); row.addView(dismiss); c.addView(row)
            col.addView(c)
        }
        shell(scroll(col), "approvals")
    }

    // ---------- Pipeline: numbers as story ----------
    private fun showPipeline() {
        screen = "pipeline"
        val col = column()
        col.addView(tv("Pipeline", 24f, TEXT, true))
        col.addView(tv("Live aggregate traffic, cookies or no cookies, your views excluded. Bots separate. No invented leads.",
            14f, MUTED).apply { setPadding(0, dp(6), 0, dp(10)) })
        val today = analytics?.optJSONObject("today")
        val last24 = analytics?.optJSONObject("last24h")
        val week = analytics?.optJSONObject("last7d")
        fun statCard(label: String, value: Int, note: String) {
            val c = card()
            c.addView(tv(if (value >= 0) value.toString() else "...", 30f, TEXT, true))
            c.addView(tv(label, 12f, BLUE, true))
            c.addView(tv(note, 13f, MUTED).apply { setPadding(0, dp(4), 0, 0) })
            col.addView(c)
        }
        statCard("PAGEVIEWS TODAY", today?.optInt("human_pageviews", -1) ?: -1,
            "about ${today?.optInt("est_uniques", 0)} visitors · ${today?.optInt("bot_pageviews", 0)} bot pageviews separate")
        statCard("PAGEVIEWS LAST 24H", last24?.optInt("human_pageviews", -1) ?: -1, "hour-bucket window, Toronto time")
        statCard("PAGEVIEWS 7 DAYS", week?.optInt("human_pageviews", -1) ?: -1,
            "about ${week?.optInt("est_uniques", 0)} visitors this week")
        fun listCard(title: String, key: String) {
            val arr = analytics?.optJSONArray(key) ?: return
            if (arr.length() == 0) return
            val c = card(); c.addView(tv(title, 16f, TEXT, true))
            for (i in 0 until minOf(8, arr.length())) {
                val r = arr.getJSONObject(i)
                val row = LinearLayout(this).apply {
                    orientation = LinearLayout.HORIZONTAL; setPadding(0, dp(6), 0, 0) }
                row.addView(tv(r.optString("key").ifBlank { "(direct / none)" }, 14f, MUTED)
                    .apply { layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f) })
                row.addView(tv(r.optInt("human").toString(), 14f, TEXT, true))
                c.addView(row)
            }
            col.addView(c)
        }
        listCard("Top pages (7 days)", "top_pages")
        listCard("Career Tools usage (7 days)", "tools")
        listCard("Referrers (7 days)", "referrers")
        listCard("Countries (7 days)", "countries")
        val back = btn("Back home", CARD2) { showHome() }
        back.layoutParams = LinearLayout.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT)
            .apply { setMargins(0, dp(12), 0, 0) }
        col.addView(back)
        shell(scroll(col), "more")
    }

    // ---------- Breaker panel ----------
    private fun showBreaker() {
        screen = "breaker"
        val col = column()
        col.addView(tv("Skillzversity MCP", 24f, TEXT, true))
        val on = panel?.optBoolean("on", false) ?: false
        col.addView(tv("Breaker panel. Your server, your plug, your rules.",
            14f, MUTED).apply { setPadding(0, dp(6), 0, dp(10)) })
        val c = card()
        val row = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        row.addView(tv(if (on) "MCP ON" else "MCP OFF", 20f, if (on) GREEN else RED, true)
            .apply { layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f) })
        row.addView(btn(if (on) "Cut switch OFF" else "Turn ON", if (on) RED else GREEN) {
            api("/agents/mcp-panel.php?sv_internal=1", JSONObject().put("action", "toggle")) { _, _ ->
                refreshAll { showBreaker() } }
        })
        c.addView(row)
        c.addView(tv(panel?.optString("endpoint") ?: "$BASE/agents/mcp.php", 13f, MUTED)
            .apply { setPadding(0, dp(8), 0, 0) })
        col.addView(c)

        val agents = panel?.optJSONObject("agents")
        val ac = card(); ac.addView(tv("Agents plugged in", 17f, TEXT, true))
        agents?.keys()?.forEach { name ->
            val a = agents.getJSONObject(name)
            ac.addView(tv("$name — ${a.optString("role")}", 15f, TEXT, true)
                .apply { setPadding(0, dp(10), 0, 0) })
            ac.addView(tv(if (a.optBoolean("connected"))
                "Connected · last call ${a.optString("last").take(16).replace("T", " ")}"
                else "No recent call in log", 13f, MUTED))
        }
        col.addView(ac)

        val tools = panel?.optJSONArray("tools")
        val tc = card(); tc.addView(tv("Tool menu (${tools?.length() ?: 0})", 17f, TEXT, true))
        if (tools != null) for (i in 0 until tools.length()) {
            val t = tools.getJSONObject(i)
            tc.addView(tv(t.optString("name") + if (t.optBoolean("write")) "  · approval-first" else "  · read-only",
                14f, if (t.optBoolean("write")) ORANGE else TEXT, true).apply { setPadding(0, dp(10), 0, 0) })
            tc.addView(tv(t.optString("description"), 13f, MUTED))
        }
        col.addView(tc)

        val priv = panel?.optJSONObject("amara_privileges")
        if (priv != null) {
            val pc = card(); pc.addView(tv("Amara Elite privileges", 17f, TEXT, true))
            pc.addView(tv(priv.optString("level"), 13f, MUTED).apply { setPadding(0, dp(4), 0, 0) })
            val has = priv.optJSONArray("has")
            if (has != null) for (i in 0 until has.length())
                pc.addView(tv("• " + has.optString(i), 14f, TEXT).apply { setPadding(0, dp(6), 0, 0) })
            pc.addView(tv("Hard limits", 16f, ORANGE, true).apply { setPadding(0, dp(14), 0, 0) })
            val limits = priv.optJSONArray("limits")
            if (limits != null) for (i in 0 until limits.length())
                pc.addView(tv("• " + limits.optString(i), 14f, MUTED).apply { setPadding(0, dp(6), 0, 0) })
            col.addView(pc)
        }

        val calls = panel?.optJSONArray("recent_calls")
        val lc = card(); lc.addView(tv("Recent calls", 17f, TEXT, true))
        if (calls != null && calls.length() > 0) {
            for (i in 0 until minOf(15, calls.length())) {
                val l = calls.getJSONObject(i)
                lc.addView(tv("${l.optString("at").take(16).replace("T", " ")} · " +
                    "${l.optString("agent")} · ${l.optString("tool")}", 13f, MUTED)
                    .apply { setPadding(0, dp(6), 0, 0) })
            }
        } else lc.addView(tv("No calls logged yet.", 14f, MUTED).apply { setPadding(0, dp(6), 0, 0) })
        col.addView(lc)
        val back = btn("Back home", CARD2) { showHome() }
        back.layoutParams = LinearLayout.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT)
            .apply { setMargins(0, dp(12), 0, 0) }
        col.addView(back)
        shell(scroll(col), "more")
    }

    // ---------- More drawer ----------
    private fun showMore() {
        screen = "more"
        val col = column()
        col.addView(tv("More", 24f, TEXT, true))
        fun menu(label: String, sub: String, action: () -> Unit) {
            val c = card(); c.isClickable = true; c.setOnClickListener { action() }
            c.addView(tv(label, 17f, TEXT, true))
            c.addView(tv(sub, 13f, MUTED).apply { setPadding(0, dp(4), 0, 0) })
            col.addView(c)
        }
        menu("Pipeline", "Live traffic story, top pages, Career Tools usage") { showPipeline() }
        menu("MCP breaker panel", "On/off switch, agents, tool menu, privileges, call log") { showBreaker() }
        menu("Approvals", "$approvalBadge waiting. Nothing executes without your tap") { showApprovals() }
        menu("Call Amara", "Full-screen voice call, captions optional, no text bubbles") { showCall() }
        menu(if (getSharedPreferences("amara", Context.MODE_PRIVATE).getBoolean("auto_update", true))
                "Automatic updates: ON" else "Automatic updates: OFF",
                "Checks your Store every 6 hours and on launch, downloads and verifies updates. Android asks one tap to install.") {
                val p = getSharedPreferences("amara", Context.MODE_PRIVATE)
                p.edit().putBoolean("auto_update", !p.getBoolean("auto_update", true)).apply(); showMore() }
        menu("Check for updates now", "Ask your private Store if a newer Amara is ready.") {
            updateCheckedAt = 0; checkForUpdate(true); toast("Checking your Store...") }

        val nc = card()
        nc.addView(tv("Notifications", 17f, TEXT, true))
        nc.addView(tv("Only three kinds earn a place: approval waiting, morning brief, critical issue. " +
            "Everything else stays silent. Approval alerts fire when Amara queues work for your tap.",
            14f, MUTED).apply { setPadding(0, dp(6), 0, 0) })
        col.addView(nc)

        val rc = card()
        rc.addView(tv("Rules in plain language", 17f, TEXT, true))
        rc.addView(tv("Never invent results or prices. Never promise jobs or income. " +
            "Ask Chris before any message sends. Prices in USD. No asterisks in outbound copy. " +
            "No posting until Chris says resume. Respect the trust gate.",
            14f, MUTED).apply { setPadding(0, dp(6), 0, 0) })
        col.addView(rc)

        val logout = btn("Sign out", RED) {
            cookie = null; saveCookie(null); chatLog.clear(); showLogin()
        }
        logout.layoutParams = LinearLayout.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT)
            .apply { setMargins(0, dp(16), 0, 0) }
        col.addView(logout)
        col.addView(tv("Amara Native v1.2.2 · Skillzversity · spend US$0",
            12f, MUTED).apply { gravity = Gravity.CENTER; setPadding(0, dp(14), 0, 0) })
        shell(scroll(col), "more")
    }

    // ---------- Call: full-screen presence, captions toggle, no bubbles ----------
    private fun showCall() {
        screen = "call"
        if (checkSelfPermission(Manifest.permission.RECORD_AUDIO) != PackageManager.PERMISSION_GRANTED)
            requestPermissions(arrayOf(Manifest.permission.RECORD_AUDIO), 8)
        val frame = FrameLayout(this).apply { setBackgroundColor(NAVY) }
        val bgImg = ImageView(this).apply {
            setImageBitmap(BitmapFactory.decodeResource(resources, R.drawable.amara))
            scaleType = ImageView.ScaleType.CENTER_CROP; alpha = 0.35f }
        frame.addView(bgImg, FrameLayout.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT))
        val col = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL; gravity = Gravity.CENTER_HORIZONTAL
            setPadding(dp(24), dp(48), dp(24), dp(110)) }
        col.addView(tv("Amara", 32f, TEXT, true).apply { gravity = Gravity.CENTER })
        col.addView(tv("Elite Sales and Market Research", 15f, MUTED).apply { gravity = Gravity.CENTER })
        callStatusView = tv("Connecting... just speak, Chris.", 16f, GREEN).apply {
            gravity = Gravity.CENTER; setPadding(0, dp(14), 0, 0) }
        col.addView(callStatusView)
        callTimerView = tv("00:00", 15f, MUTED).apply { gravity = Gravity.CENTER }
        col.addView(callTimerView)
        callFaceView = face(220).apply {
            (layoutParams as LinearLayout.LayoutParams).gravity = Gravity.CENTER_HORIZONTAL
            (layoutParams as LinearLayout.LayoutParams).setMargins(0, dp(28), 0, dp(20)) }
        col.addView(callFaceView)
        callCaptionView = tv("", 16f, TEXT).apply {
            gravity = Gravity.CENTER; visibility = if (captionsOn) View.VISIBLE else View.GONE
            background = bg(Color.parseColor("#CC0D1F38"), 14)
            setPadding(dp(16), dp(12), dp(16), dp(12)) }
        col.addView(callCaptionView)
        val capBtn = btn(if (captionsOn) "Captions: on" else "Captions: off", CARD2) { }
        capBtn.setOnClickListener {
            captionsOn = !captionsOn
            callCaptionView?.visibility = if (captionsOn) View.VISIBLE else View.GONE
            capBtn.text = if (captionsOn) "Captions: on" else "Captions: off"
        }
        col.addView(capBtn)
        val controls = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER
            layoutParams = LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT)
                .apply { setMargins(0, dp(24), 0, 0) } }
        val muteBtn = btn("Mute", CARD2) { }
        muteBtn.setOnClickListener {
            callMuted = !callMuted
            muteBtn.text = if (callMuted) "Unmute" else "Mute"
            muteBtn.background = bg(if (callMuted) RED else CARD2, 14)
            if (callMuted) recognizer?.stopListening() else if (!callSpeaking) listenOnce()
            setCallStatus(if (callMuted) "Muted" else "Listening... just speak")
        }
        val talkBtn = btn("Talk / Interrupt", BLUE) { listenOnce() }
        val endBtn = btn("End call", RED) { endCall() }
        listOf(muteBtn, talkBtn, endBtn).forEach {
            it.layoutParams = LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f)
                .apply { setMargins(dp(4), 0, dp(4), 0) }
            controls.addView(it)
        }
        col.addView(controls)
        col.addView(tv("In-app voice call. Not a phone-network call. Natural voice via your server.",
            12f, MUTED).apply { gravity = Gravity.CENTER; setPadding(0, dp(16), 0, 0) })
        frame.addView(col)
        callActive = true; callStarted = System.currentTimeMillis()
        val tick = object : Runnable {
            override fun run() {
                if (!callActive || screen != "call") return
                val s = ((System.currentTimeMillis() - callStarted) / 1000).toInt()
                callTimerView?.text = String.format(Locale.US, "%02d:%02d", s / 60, s % 60)
                ui.postDelayed(this, 1000)
            }
        }
        ui.post(tick)
        shell(frame, "call")
        // Hands-free: she greets briefly, then listening starts by itself.
        ui.postDelayed({ if (callActive && screen == "call" && !callMuted)
            speakNatural("Hi Chris, I am here. What are we moving today?") }, 350)
    }
    private fun setCallStatus(s: String) { callStatusView?.text = s }
    private fun caption(who: String, text: String) {
        callCaptionView?.text = "$who: $text"
    }
    private fun endCall() {
        callActive = false; callSpeaking = false; speechSeq++
        recognizer?.stopListening(); player?.stop()
        tts?.stop(); showHome()
    }
    private fun listenOnce() {
        if (callMuted) { setCallStatus("Muted. Tap Unmute first."); return }
        if (!SpeechRecognizer.isRecognitionAvailable(this)) {
            setCallStatus("Voice recognition not available on this phone. Use Chat instead.")
            return
        }
        speechSeq++; callSpeaking = false
        try { player?.stop() } catch (e: Exception) { }
        tts?.stop()
        recognizer?.destroy()
        recognizer = SpeechRecognizer.createSpeechRecognizer(this)
        recognizer?.setRecognitionListener(object : RecognitionListener {
            override fun onReadyForSpeech(p: Bundle?) { setCallStatus("Listening... speak now") }
            override fun onBeginningOfSpeech() { setCallStatus("Hearing you...") }
            override fun onRmsChanged(v: Float) {}
            override fun onBufferReceived(b: ByteArray?) {}
            override fun onEndOfSpeech() { setCallStatus("Thinking...") }
            override fun onError(e: Int) {
                if (!callActive || callMuted || callSpeaking) return
                // Silence/no-match is normal in a call: keep listening, do not
                // make Chris tap Talk again. Only surface hard mic errors.
                if (e == SpeechRecognizer.ERROR_INSUFFICIENT_PERMISSIONS ||
                    e == SpeechRecognizer.ERROR_AUDIO) {
                    setCallStatus("Microphone unavailable. Allow microphone permission.")
                } else if (listenRetries < 40) {
                    listenRetries++
                    setCallStatus("Listening... just speak")
                    ui.postDelayed({ if (callActive && !callMuted && !callSpeaking) listenOnce() }, 350)
                } else setCallStatus("Still listening... speak when ready")
            }
            override fun onResults(results: Bundle?) {
                val texts = results?.getStringArrayList(SpeechRecognizer.RESULTS_RECOGNITION)
                val said = texts?.firstOrNull()?.trim().orEmpty()
                if (said.isEmpty()) {
                    ui.postDelayed({ if (callActive && !callMuted) listenOnce() }, 300); return }
                listenRetries = 0
                caption("You", said)
                setCallStatus("Amara is thinking...")
                sendChat(said, mode = "call") { reply ->
                    if (!callActive) return@sendChat
                    caption("Amara", reply)
                    speakNatural(reply)
                }
            }
            override fun onPartialResults(p: Bundle?) {
                val t = p?.getStringArrayList(SpeechRecognizer.RESULTS_RECOGNITION)?.firstOrNull()
                if (!t.isNullOrBlank()) caption("You", t)
            }
            override fun onEvent(t: Int, p: Bundle?) {}
        })
        val intent = Intent(RecognizerIntent.ACTION_RECOGNIZE_SPEECH).apply {
            putExtra(RecognizerIntent.EXTRA_LANGUAGE_MODEL, RecognizerIntent.LANGUAGE_MODEL_FREE_FORM)
            putExtra(RecognizerIntent.EXTRA_LANGUAGE, Locale.getDefault())
            putExtra(RecognizerIntent.EXTRA_PARTIAL_RESULTS, true)
            putExtra(RecognizerIntent.EXTRA_MAX_RESULTS, 3)
            // Give Chris room to think mid-sentence instead of cutting him off.
            putExtra(RecognizerIntent.EXTRA_SPEECH_INPUT_COMPLETE_SILENCE_LENGTH_MILLIS, 2200L)
            putExtra(RecognizerIntent.EXTRA_SPEECH_INPUT_POSSIBLY_COMPLETE_SILENCE_LENGTH_MILLIS, 1600L)
            putExtra(RecognizerIntent.EXTRA_SPEECH_INPUT_MINIMUM_LENGTH_MILLIS, 6000L)
        }
        try { recognizer?.startListening(intent) }
        catch (e: Exception) { setCallStatus("Microphone unavailable. Allow microphone permission.") }
    }
    // Chunked voice: split into sentences, fetch/play first chunk fast while
    // the next chunk downloads, playback at 1.10x for a normal brisk pace.
    private fun speakNatural(text: String) {
        val seq = ++speechSeq
        callSpeaking = true
        setCallStatus("Amara is speaking... tap Talk to interrupt")
        callFaceView?.animate()?.scaleX(1.04f)?.scaleY(1.04f)?.setDuration(600)?.withEndAction {
            callFaceView?.animate()?.scaleX(1f)?.scaleY(1f)?.setDuration(600)?.start()
        }?.start()
        val chunks = text.replace("\n", " ")
            .split(Regex("(?<=[.!?])\\s+")).map { it.trim() }.filter { it.isNotEmpty() }
            .ifEmpty { listOf(text) }
        thread {
            var nextBytes: ByteArray? = fetchTts(chunks[0])
            for (i in chunks.indices) {
                if (seq != speechSeq || !callActive) return@thread
                val bytes = nextBytes
                // Prefetch the following sentence while this one plays.
                val prefetch = if (i + 1 < chunks.size) {
                    var b: ByteArray? = null
                    val t = thread { b = fetchTts(chunks[i + 1]) }
                    Pair(t, { b })
                } else null
                if (bytes == null || bytes.size <= 1000) {
                    ui.post { if (seq == speechSeq) fallbackSpeak(chunks[i], seq, last = i == chunks.lastIndex) }
                    // fallback is fire-and-forget; wait roughly by length
                    Thread.sleep((chunks[i].length * 55L).coerceIn(1200, 6000))
                } else {
                    val f = File(cacheDir, "amara_voice_$i.wav"); f.writeBytes(bytes)
                    val done = java.util.concurrent.CountDownLatch(1)
                    ui.post {
                        if (seq != speechSeq) { done.countDown(); return@post }
                        try {
                            player?.release()
                            player = MediaPlayer().apply {
                                setDataSource(f.absolutePath); prepare()
                                try { playbackParams = playbackParams.setSpeed(1.10f) }
                                catch (e: Exception) { }
                                setOnCompletionListener { done.countDown() }
                                setOnErrorListener { _, _, _ -> done.countDown(); true }
                                start()
                            }
                        } catch (e: Exception) { done.countDown() }
                    }
                    done.await(30, java.util.concurrent.TimeUnit.SECONDS)
                }
                if (prefetch != null) { prefetch.first.join(20000); nextBytes = prefetch.second() }
            }
            ui.post {
                if (seq == speechSeq && callActive && !callMuted) {
                    callSpeaking = false
                    setCallStatus("Listening... just speak"); listenOnce()
                }
            }
        }
    }
    private fun fetchTts(chunk: String): ByteArray? {
        return try {
            val r = http("POST", "/agents/tts.php?sv_internal=1",
                JSONObject().put("text", chunk.take(600)), wantBytes = true)
            if (r.code == 200) r.bytes else null
        } catch (e: Exception) { null }
    }
    private fun fallbackSpeak(text: String, seq: Int = speechSeq, last: Boolean = true) {
        if (seq != speechSeq) return
        tts?.setSpeechRate(1.15f); tts?.setPitch(1.0f)
        tts?.speak(text, TextToSpeech.QUEUE_FLUSH, null, "amara")
        if (last) ui.postDelayed({
            if (seq == speechSeq && callActive && !callMuted) {
                callSpeaking = false
                setCallStatus("Listening... just speak"); listenOnce() }
        }, (text.length * 55L).coerceIn(1500, 7000))
    }

}
