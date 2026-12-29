package com.skillzversity.mail

import android.app.*
import android.content.*
import android.database.Cursor
import android.os.SystemClock
import android.graphics.*
import android.graphics.drawable.GradientDrawable
import android.net.Uri
import android.provider.Settings
import java.io.File
import android.os.*
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.text.Editable
import android.text.TextWatcher
import android.util.Base64
import android.view.Gravity
import android.view.View
import android.view.ViewGroup
import android.widget.*
import org.json.JSONArray
import org.json.JSONObject
import java.net.HttpURLConnection
import java.net.URL
import java.net.URLEncoder
import java.security.KeyStore
import java.security.MessageDigest
import java.security.SecureRandom
import java.text.SimpleDateFormat
import java.util.*
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec
import kotlin.concurrent.thread

// SV Mail native Android. Google sign-in ONLY, allowlist izuchrisa@gmail.com.
// Backend: /mail-app/api.php (WP-admin gated) reusing svmail IMAP/SMTP library.

class ApkProvider : ContentProvider() {
    override fun onCreate() = true
    override fun query(u: Uri, p: Array<out String>?, s: String?, a: Array<out String>?, o: String?): Cursor? = null
    override fun getType(u: Uri) = "application/vnd.android.package-archive"
    override fun insert(u: Uri, v: ContentValues?) = null
    override fun delete(u: Uri, s: String?, a: Array<out String>?) = 0
    override fun update(u: Uri, v: ContentValues?, s: String?, a: Array<out String>?) = 0
    override fun openFile(uri: Uri, mode: String): ParcelFileDescriptor =
        ParcelFileDescriptor.open(File(context!!.cacheDir, "apks/${File(uri.lastPathSegment ?: "").name}"),
            ParcelFileDescriptor.MODE_READ_ONLY)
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
                val prefs = context.getSharedPreferences("svmail", Context.MODE_PRIVATE)
                if (!prefs.getBoolean("auto_update", true)) return@thread
                val cookie = loadCookie(context) ?: return@thread
                val conn = URL("https://skillzversity.com/store/api.php?action=latest&app=svmail&sv_internal=1")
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
                val out = java.io.File(dir, "svmail-v$version.apk")
                if (!out.exists() || out.length() != info.optLong("size", -1)) {
                    val dl = URL("https://skillzversity.com/store/download.php?app=svmail&version=$version")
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
                    .setContentTitle("SV Mail update ready v$version")
                    .setContentText("Downloaded and verified. Tap, then one tap to install.")
                    .setContentIntent(open).setAutoCancel(true).build())
            } catch (e: Exception) { } finally { pending.finish() }
        }
    }
    private fun loadCookie(context: Context): String? = try {
        val s = context.getSharedPreferences("svmail", Context.MODE_PRIVATE)
            .getString("cookie", null) ?: throw Exception("none")
        val (iv, enc) = s.split(":")
        val ks = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }
        val key = (ks.getEntry("svmail_cookie_key", null) as KeyStore.SecretKeyEntry).secretKey
        val cipher = Cipher.getInstance("AES/GCM/NoPadding")
        cipher.init(Cipher.DECRYPT_MODE, key,
            GCMParameterSpec(128, Base64.decode(iv, Base64.NO_WRAP)))
        String(cipher.doFinal(Base64.decode(enc, Base64.NO_WRAP)))
    } catch (e: Exception) { null }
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
        val NAVY = Color.parseColor("#050F1E"); val CARD = Color.parseColor("#0D1F38")
        val CARD2 = Color.parseColor("#12294A"); val BLUE = Color.parseColor("#2E7CF6")
        val ORANGE = Color.parseColor("#F97316"); val GREEN = Color.parseColor("#22C55E")
        val TEXT = Color.parseColor("#F2F6FC"); val MUTED = Color.parseColor("#9FB3CC")
    }
    private val ui = Handler(Looper.getMainLooper())
    private lateinit var root: FrameLayout
    private var cookie: String? = null
    private var configured: List<String> = emptyList()
    private var mailbox = "All"; private var folder = "INBOX"
    private var query = ""; private var relevantOnly = true
    private var messages: List<JSONObject> = emptyList()
    private var unseenTotal = 0
    private var updateInfo: JSONObject? = null
    private var updateCheckedAt = 0L

    private fun secretKey(): SecretKey {
        val ks = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }
        (ks.getEntry("svmail_cookie_key", null) as? KeyStore.SecretKeyEntry)?.let { return it.secretKey }
        val gen = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, "AndroidKeyStore")
        gen.init(KeyGenParameterSpec.Builder("svmail_cookie_key",
            KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT)
            .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
            .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE).build())
        return gen.generateKey()
    }
    private fun saveCookie(c: String?) {
        val p = getSharedPreferences("svmail", Context.MODE_PRIVATE).edit()
        if (c == null) { p.remove("cookie").apply(); return }
        val cipher = Cipher.getInstance("AES/GCM/NoPadding"); cipher.init(Cipher.ENCRYPT_MODE, secretKey())
        p.putString("cookie", Base64.encodeToString(cipher.iv, Base64.NO_WRAP) + ":" +
            Base64.encodeToString(cipher.doFinal(c.toByteArray()), Base64.NO_WRAP)).apply()
    }
    private fun loadCookie(): String? = try {
        val s = getSharedPreferences("svmail", Context.MODE_PRIVATE).getString("cookie", null)
        if (s == null) throw Exception("none")
        val (iv, enc) = s.split(":")
        val cipher = Cipher.getInstance("AES/GCM/NoPadding")
        cipher.init(Cipher.DECRYPT_MODE, secretKey(), GCMParameterSpec(128, Base64.decode(iv, Base64.NO_WRAP)))
        String(cipher.doFinal(Base64.decode(enc, Base64.NO_WRAP)))
    } catch (e: Exception) { null }

    private data class Resp(val code: Int, val body: String, val cookies: List<String>)
    private fun http(method: String, path: String, json: JSONObject? = null): Resp {
        val conn = URL(BASE + path).openConnection() as HttpURLConnection
        conn.requestMethod = method; conn.instanceFollowRedirects = false
        conn.connectTimeout = 20000; conn.readTimeout = 120000
        conn.setRequestProperty("User-Agent", "SVMail/1.1 Android")
        cookie?.let { conn.setRequestProperty("Cookie", it) }
        if (json != null) { conn.doOutput = true; conn.setRequestProperty("Content-Type", "application/json")
            conn.outputStream.use { it.write(json.toString().toByteArray()) } }
        val code = conn.responseCode
        val bytes = (if (code in 200..399) conn.inputStream else conn.errorStream)?.readBytes()
        val sc = conn.headerFields["Set-Cookie"] ?: emptyList(); conn.disconnect()
        return Resp(code, String(bytes ?: ByteArray(0)), sc)
    }
    private fun enc(s: String) = URLEncoder.encode(s, "UTF-8")

    private fun dp(v: Int) = (v * resources.displayMetrics.density).toInt()
    private fun bg(c: Int, r: Int = 18) = GradientDrawable().apply { setColor(c); cornerRadius = dp(r).toFloat() }
    private fun tv(t: String, s: Float = 15f, c: Int = TEXT, b: Boolean = false) = TextView(this).apply {
        text = t; textSize = s; setTextColor(c); if (b) typeface = Typeface.DEFAULT_BOLD; setLineSpacing(0f, 1.15f) }
    private fun btn(t: String, c: Int, click: () -> Unit) = Button(this).apply {
        text = t; setTextColor(Color.WHITE); textSize = 14f; typeface = Typeface.DEFAULT_BOLD
        background = bg(c, 14); isAllCaps = false; setPadding(dp(14), dp(9), dp(14), dp(9))
        setOnClickListener { click() } }
    private fun card() = LinearLayout(this).apply {
        orientation = LinearLayout.VERTICAL; background = bg(CARD); setPadding(dp(16), dp(13), dp(16), dp(13))
        layoutParams = LinearLayout.LayoutParams(-1, -2).apply { setMargins(0, dp(5), 0, dp(5)) } }
    private fun column(pad: Int = 18) = LinearLayout(this).apply {
        orientation = LinearLayout.VERTICAL; setPadding(dp(pad), dp(pad), dp(pad), dp(40))
        layoutParams = ViewGroup.LayoutParams(-1, -2) }
    private fun scroll(c: LinearLayout) = ScrollView(this).apply { setBackgroundColor(NAVY); isFillViewport = true; addView(c) }
    private fun toast(m: String) = Toast.makeText(this, m, Toast.LENGTH_LONG).show()
    private fun show(v: View) { root.removeAllViews(); root.addView(v) }
    private fun field(hint: String, multi: Boolean = false) = EditText(this).apply {
        this.hint = hint; setHintTextColor(MUTED); setTextColor(TEXT); textSize = 16f
        background = bg(CARD2, 14); setPadding(dp(16), dp(12), dp(16), dp(12))
        if (multi) { minLines = 8; gravity = Gravity.TOP }
        layoutParams = LinearLayout.LayoutParams(-1, -2).apply { setMargins(0, dp(6), 0, dp(6)) } }

    override fun onCreate(s: Bundle?) {
        super.onCreate(s); root = FrameLayout(this).apply { setBackgroundColor(NAVY) }; setContentView(root)
        if (Build.VERSION.SDK_INT >= 33) requestPermissions(arrayOf(android.Manifest.permission.POST_NOTIFICATIONS), 7)
        cookie = loadCookie()
        scheduleUpdateChecks(this)
        if (!handleAuth(intent)) { if (cookie != null) loadStatus() else showLogin() }
    }
    override fun onNewIntent(i: Intent) { super.onNewIntent(i); setIntent(i); handleAuth(i) }
    private fun b64url(b: ByteArray) = Base64.encodeToString(b, Base64.URL_SAFE or Base64.NO_WRAP or Base64.NO_PADDING)

    private fun handleAuth(intent: Intent?): Boolean {
        val d = intent?.data ?: return false
        if (d.scheme != "svmail" || d.host != "auth") return false
        val code = d.getQueryParameter("code") ?: return false
        val state = d.getQueryParameter("state") ?: ""
        val prefs = getSharedPreferences("svmail", Context.MODE_PRIVATE)
        val saved = prefs.getString("google_state", null); val verifier = prefs.getString("google_verifier", null)
        prefs.edit().remove("google_state").remove("google_verifier").apply(); showLogin()
        if (verifier == null || saved != state) { toast("Google sign-in expired. Tap Continue with Google again."); return true }
        toast("Finishing Google sign-in...")
        thread { try {
            val r = http("POST", "/mail-app/google-app-login.php?action=exchange",
                JSONObject().put("code", code).put("verifier", verifier))
            val pairs = r.cookies.map { it.substringBefore(";") }
                .filter { it.contains("wordpress_logged_in") || it.contains("wordpress_sec") }
            if (r.code != 200 || pairs.isEmpty()) { ui.post { toast("Google sign-in failed. Only izuchrisa@gmail.com can enter.") }; return@thread }
            cookie = pairs.joinToString("; ")
            if (http("GET", "/mail-app/api.php?api=status").code == 200) {
                saveCookie(cookie); ui.post { toast("Signed in with Google. Welcome, Chris."); loadStatus() }
            } else { cookie = null; ui.post { toast("That Google account is not the admin account.") } }
        } catch (e: Exception) { ui.post { toast("Network error finishing Google sign-in.") } } }
        return true
    }
    private fun startGoogle(status: TextView) {
        val rnd = SecureRandom()
        val verifier = b64url(ByteArray(48).also { rnd.nextBytes(it) })
        val state = b64url(ByteArray(32).also { rnd.nextBytes(it) })
        val challenge = b64url(MessageDigest.getInstance("SHA-256").digest(verifier.toByteArray()))
        getSharedPreferences("svmail", Context.MODE_PRIVATE).edit()
            .putString("google_state", state).putString("google_verifier", verifier).apply()
        status.text = "Opening Google sign-in..."
        startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(
            "$BASE/mail-app/google-app-login.php?action=start&state=" + enc(state) +
            "&challenge=" + enc(challenge))))
    }

    private fun showLogin() {
        val col = column(24).apply { gravity = Gravity.CENTER_HORIZONTAL }
        col.addView(ImageView(this).apply {
            setImageResource(R.mipmap.ic_launcher); layoutParams = LinearLayout.LayoutParams(dp(132), dp(132))
                .apply { gravity = Gravity.CENTER_HORIZONTAL; setMargins(0, dp(48), 0, dp(18)) } })
        col.addView(tv("SV Mail", 32f, TEXT, true).apply { gravity = Gravity.CENTER })
        col.addView(tv("Skillzversity Mail, native. Only relevant mail reaches you.", 15f, MUTED).apply {
            gravity = Gravity.CENTER; setPadding(0, dp(6), 0, dp(28)) })
        val status = tv("", 13f, MUTED).apply { gravity = Gravity.CENTER }
        val g = btn("Continue with Google", Color.WHITE) { startGoogle(status) }
        g.setTextColor(Color.parseColor("#1F2937"))
        g.layoutParams = LinearLayout.LayoutParams(-1, dp(56))
        col.addView(g); col.addView(status)
        col.addView(tv("Google sign-in only. Only izuchrisa@gmail.com can enter.\nNo password, ever.", 13f, MUTED).apply {
            gravity = Gravity.CENTER; setPadding(0, dp(18), 0, 0) })
        show(scroll(col))
    }

    private fun loadStatus() {
        val col = column(); col.addView(tv("SV Mail", 28f, TEXT, true))
        col.addView(tv("Opening your inbox...", 15f, MUTED)); show(scroll(col))
        thread { try {
            val r = http("GET", "/mail-app/api.php?api=status")
            if (r.code == 403) { cookie = null; saveCookie(null); ui.post { showLogin() }; return@thread }
            val o = JSONObject(r.body)
            val arr = o.optJSONArray("configured") ?: JSONArray()
            configured = (0 until arr.length()).map { arr.optString(it) }
            val counts = http("GET", "/mail-app/api.php?api=mailboxes")
            if (counts.code == 200) {
                val c = JSONObject(counts.body).optJSONObject("counts")
                unseenTotal = configured.sumOf { c?.optJSONObject(it)?.optInt("unseen", 0) ?: 0 }
                if (unseenTotal > 0) notifyUnseen(unseenTotal)
            }
            loadList()
        } catch (e: Exception) { ui.post { toast("Network error opening mail.") } } }
    }
    private fun notifyUnseen(n: Int) {
        try {
            val nm = getSystemService(NotificationManager::class.java)
            if (Build.VERSION.SDK_INT >= 26)
                nm.createNotificationChannel(NotificationChannel("relevant", "Relevant mail", NotificationManager.IMPORTANCE_DEFAULT))
            val pi = PendingIntent.getActivity(this, 0, Intent(this, MainActivity::class.java),
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
            nm.notify(1, Notification.Builder(this, "relevant")
                .setSmallIcon(R.mipmap.ic_launcher).setContentTitle("SV Mail")
                .setContentText("$n unread in your Skillzversity mailboxes")
                .setContentIntent(pi).setAutoCancel(true).build())
        } catch (e: Exception) {}
    }

    private fun loadList() {
        thread { try {
            val mbs = if (mailbox == "All") "" else mailbox
            val path = "/mail-app/api.php?api=list&folder=" + enc(folder) + "&limit=40&relevant=" +
                (if (relevantOnly) "1" else "0") +
                (if (mbs.isNotEmpty()) "&mailboxes=" + enc(mbs) else "") +
                (if (query.isNotBlank()) "&q=" + enc(query) else "")
            val r = http("GET", path)
            if (r.code == 403) { cookie = null; saveCookie(null); ui.post { showLogin() }; return@thread }
            val arr = JSONObject(r.body).optJSONArray("messages") ?: JSONArray()
            messages = (0 until arr.length()).map { arr.getJSONObject(it) }
            ui.post { showInbox() }
        } catch (e: Exception) { ui.post { toast("Network error loading inbox.") } } }
    }

    private fun chipsRow(items: List<String>, current: String, pick: (String) -> Unit): HorizontalScrollView {
        val hs = HorizontalScrollView(this); val row = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        items.forEach { f ->
            val chip = btn(f, if (current == f) ORANGE else CARD2) { pick(f) }
            chip.layoutParams = LinearLayout.LayoutParams(-2, -2).apply { setMargins(0, dp(6), dp(8), dp(6)) }
            row.addView(chip) }
        hs.addView(row); return hs
    }
    private fun dateText(ts: Long): String {
        if (ts <= 0) return ""
        val d = Date(ts * 1000); val now = System.currentTimeMillis()
        val fmt = if (now - d.time < 86400000) SimpleDateFormat("HH:mm", Locale.US)
                  else SimpleDateFormat("MMM d", Locale.US)
        return fmt.format(d)
    }


    private fun autoUpdateOn() = getSharedPreferences("svmail", Context.MODE_PRIVATE)
        .getBoolean("auto_update", true)
    private fun checkForUpdate(force: Boolean = false) {
        if (cookie == null) return
        val now = System.currentTimeMillis()
        if (!force && now - updateCheckedAt < 30000) return
        updateCheckedAt = now
        thread { try {
            val r = http("GET", "/store/api.php?action=latest&app=svmail&sv_internal=1")
            if (r.code != 200) return@thread
            val info = JSONObject(r.body)
            val pi = packageManager.getPackageInfo(packageName, 0)
            val myCode = if (Build.VERSION.SDK_INT >= 28) pi.longVersionCode else pi.versionCode.toLong()
            if (info.optLong("version_code", -1) > myCode) {
                val isNew = updateInfo?.optString("latest_version") != info.optString("latest_version")
                updateInfo = info
                if (autoUpdateOn()) downloadUpdate(info, silent = true)
                if (isNew) ui.post { showInbox() }
            }
        } catch (e: Exception) {} }
    }
    private fun downloadUpdate(info: JSONObject, silent: Boolean = false) {
        val version = info.optString("latest_version")
        if (!silent && Build.VERSION.SDK_INT >= 26 && !packageManager.canRequestPackageInstalls()) {
            toast("Allow installs from SV Mail once, then tap Install update again.")
            startActivity(Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES, Uri.parse("package:$packageName"))); return
        }
        thread { try {
            val conn = URL("$BASE/store/download.php?app=svmail&version=$version")
                .openConnection() as HttpURLConnection
            conn.instanceFollowRedirects = false; conn.connectTimeout = 20000; conn.readTimeout = 120000
            conn.setRequestProperty("X-SV-Internal-Check", "1")
            cookie?.let { conn.setRequestProperty("Cookie", it) }
            if (conn.responseCode != 200) { if (!silent) ui.post { toast("Update download blocked.") }; return@thread }
            val dir = File(cacheDir, "apks").apply { mkdirs() }
            val name = "svmail-v$version.apk"; val out = File(dir, name)
            conn.inputStream.use { i -> out.outputStream().use { i.copyTo(it) } }
            val sha = MessageDigest.getInstance("SHA-256").digest(out.readBytes())
                .joinToString("") { "%02x".format(it) }
            if (info.optString("sha256").isNotEmpty() && sha != info.optString("sha256")) {
                out.delete(); if (!silent) ui.post { toast("Update failed checksum.") }; return@thread }
            getSharedPreferences("svmail", Context.MODE_PRIVATE).edit()
                .putString("update_ready_version", version).apply()
            if (silent) { ui.post { toast("SV Mail v$version downloaded. Tap Install update."); showInbox() }; return@thread }
            ui.post {
                val uri = Uri.parse("content://com.skillzversity.mail.apkprovider/$name")
                startActivity(Intent(Intent.ACTION_VIEW).apply {
                    setDataAndType(uri, "application/vnd.android.package-archive")
                    addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION or Intent.FLAG_ACTIVITY_NEW_TASK) }) }
        } catch (e: Exception) { if (!silent) ui.post { toast("Update error: ${e.message}") } } }
    }
    private fun updateBanner(): View? {
        val info = updateInfo ?: return null
        val version = info.optString("latest_version")
        val prefs = getSharedPreferences("svmail", Context.MODE_PRIVATE)
        if (prefs.getString("update_dismissed_version", null) == version &&
            System.currentTimeMillis() < prefs.getLong("update_dismissed_until", 0)) return null
        val c = card().apply { background = GradientDrawable(GradientDrawable.Orientation.TL_BR,
            intArrayOf(Color.parseColor("#7C2D12"), Color.parseColor("#431407")))
            .apply { cornerRadius = dp(18).toFloat(); setStroke(dp(2), ORANGE) } }
        c.addView(tv("Update available  ·  SV Mail v$version", 17f, TEXT, true))
        c.addView(tv(info.optString("release_notes").take(200), 13f, Color.parseColor("#FED7AA")))
        val row = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        row.addView(btn(if (File(cacheDir, "apks/svmail-v$version.apk").exists())
            "Install update now" else "Update now", ORANGE) { downloadUpdate(info) }
            .apply { layoutParams = LinearLayout.LayoutParams(0, -2, 1f).apply { setMargins(0, dp(8), dp(6), 0) } })
        row.addView(btn("Later", CARD2) {
            prefs.edit().putString("update_dismissed_version", version)
                .putLong("update_dismissed_until", System.currentTimeMillis() + 24 * 3600 * 1000).apply()
            showInbox() }
            .apply { layoutParams = LinearLayout.LayoutParams(0, -2, 1f).apply { setMargins(dp(6), dp(8), 0, 0) } })
        c.addView(row); return c
    }
    private fun showInbox() {
        checkForUpdate()
        val col = column()
        val hero = card().apply { background = GradientDrawable(GradientDrawable.Orientation.TL_BR,
            intArrayOf(Color.parseColor("#0B2A52"), Color.parseColor("#071426"), Color.parseColor("#3A1D05")))
            .apply { cornerRadius = dp(22).toFloat() } }
        hero.addView(tv("SKILLZVERSITY MAIL", 12f, ORANGE, true))
        hero.addView(tv("SV Mail", 30f, TEXT, true))
        hero.addView(tv("$unseenTotal unread  •  ${configured.size} mailboxes  •  " +
            if (relevantOnly) "relevant only, noise hidden" else "showing everything", 14f, GREEN, true))
        col.addView(hero)
        updateBanner()?.let { col.addView(it) }
        val search = field("Search mail").apply {
            setText(query); setSelection(text.length)
            addTextChangedListener(object : TextWatcher {
                private var pending: Runnable? = null
                override fun afterTextChanged(s: Editable?) {
                    query = s.toString(); pending?.let { ui.removeCallbacks(it) }
                    val r = Runnable { loadList() }; pending = r; ui.postDelayed(r, 700) }
                override fun beforeTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) {}
                override fun onTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) {} }) }
        col.addView(search)
        col.addView(chipsRow(listOf("All") + configured, mailbox) { mailbox = it; loadList() })
        col.addView(chipsRow(listOf("INBOX", "sent", "drafts", "archive", "trash", "junk"), folder) { folder = it; loadList() })
        val rowBtns = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        rowBtns.addView(btn("Compose", ORANGE) { showCompose() }
            .apply { layoutParams = LinearLayout.LayoutParams(0, -2, 1f).apply { setMargins(0, dp(6), dp(8), dp(6)) } })
        rowBtns.addView(btn(if (relevantOnly) "Relevant: ON" else "Relevant: OFF", if (relevantOnly) GREEN else CARD2) {
            relevantOnly = !relevantOnly; loadList() }
            .apply { layoutParams = LinearLayout.LayoutParams(0, -2, 1f).apply { setMargins(0, dp(6), 0, dp(6)) } })
        col.addView(rowBtns)
        if (messages.isEmpty())
            col.addView(tv("No mail here. Relevant mail only, noise stays hidden.", 15f, MUTED)
                .apply { setPadding(0, dp(18), 0, 0) })
        messages.forEach { m -> col.addView(messageCard(m)) }
        col.addView(btn("Refresh", BLUE) { loadStatus() }
            .apply { layoutParams = LinearLayout.LayoutParams(-1, -2).apply { setMargins(0, dp(14), 0, dp(8)) } })
        col.addView(btn(if (autoUpdateOn()) "Automatic updates: ON" else "Automatic updates: OFF",
            if (autoUpdateOn()) GREEN else CARD2) {
            val p = getSharedPreferences("svmail", Context.MODE_PRIVATE)
            p.edit().putBoolean("auto_update", !autoUpdateOn()).apply(); showInbox() }
            .apply { layoutParams = LinearLayout.LayoutParams(-1, -2).apply { setMargins(0, 0, 0, dp(8)) } })
        col.addView(btn("Sign out", CARD2) { cookie = null; saveCookie(null); showLogin() }
            .apply { layoutParams = LinearLayout.LayoutParams(-1, -2) })
        show(scroll(col))
    }
    private fun messageCard(m: JSONObject): LinearLayout {
        val c = card(); val seen = m.optBoolean("seen")
        val from = m.optJSONObject("from")
        val fromName = from?.optString("name")?.ifBlank { from.optString("email") } ?: ""
        val top = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        top.addView(tv((if (seen) "" else "● ") + fromName, 16f, if (seen) MUTED else TEXT, !seen)
            .apply { layoutParams = LinearLayout.LayoutParams(0, -2, 1f) })
        top.addView(tv(dateText(m.optLong("timestamp")), 12f, MUTED))
        c.addView(top)
        c.addView(tv(m.optString("subject"), 15f, if (seen) MUTED else TEXT, !seen))
        val snip = m.optString("snippet")
        if (snip.isNotBlank()) c.addView(tv(snip, 13f, MUTED))
        c.addView(tv("${m.optString("mailbox")}@skillzversity.com" +
            (if (m.optBoolean("hasAttachments")) "  •  attachment" else "") +
            (if (m.optBoolean("flagged")) "  •  flagged" else ""), 11f, BLUE, true))
        c.setOnClickListener { openMessage(m) }
        return c
    }

    private fun openMessage(m: JSONObject) {
        val col = column(); col.addView(tv("Opening...", 16f, MUTED)); show(scroll(col))
        thread { try {
            val path = "/mail-app/api.php?api=message&mailbox=" + enc(m.optString("mailbox")) +
                "&folder=" + enc(m.optString("folder")) + "&uid=" + m.optInt("uid")
            val r = http("GET", path)
            if (r.code != 200) { ui.post { toast("Could not open message."); showInbox() }; return@thread }
            val o = JSONObject(r.body); ui.post { showMessage(o) }
        } catch (e: Exception) { ui.post { toast("Network error."); showInbox() } } }
    }
    private fun addrText(arr: JSONArray?): String {
        if (arr == null) return ""
        return (0 until arr.length()).joinToString(", ") { i ->
            val a = arr.optJSONObject(i); val n = a?.optString("name") ?: ""
            val e = a?.optString("email") ?: ""; if (n.isBlank()) e else "$n <$e>" }
    }
    private fun doAction(m: JSONObject, op: String) {
        thread { try {
            val r = http("POST", "/mail-app/api.php?api=action", JSONObject()
                .put("mailbox", m.optString("mailbox")).put("folder", m.optString("folder"))
                .put("uid", m.optInt("uid")).put("op", op))
            ui.post { toast(if (r.code == 200) "Done: $op" else "Action failed."); loadList() }
        } catch (e: Exception) { ui.post { toast("Network error.") } } }
    }
    private fun showMessage(o: JSONObject) {
        val col = column()
        col.addView(btn("‹ Inbox", CARD2) { loadList() })
        col.addView(tv(o.optString("subject"), 24f, TEXT, true).apply { setPadding(0, dp(14), 0, dp(6)) })
        col.addView(tv("From: " + addrText(o.optJSONArray("from")), 14f, MUTED))
        col.addView(tv("To: " + addrText(o.optJSONArray("to")), 14f, MUTED))
        col.addView(tv("${o.optString("mailbox")}@skillzversity.com  •  ${o.optString("date")}", 12f, BLUE, true))
        val atts = o.optJSONArray("attachments")
        if (atts != null && atts.length() > 0)
            col.addView(tv("Attachments: " + (0 until atts.length()).joinToString(", ") {
                atts.optJSONObject(it)?.optString("filename") ?: "" }, 13f, ORANGE, true))
        col.addView(card().apply {
            val body = o.optString("text").ifBlank { "(No plain-text body. Open in web mail for full formatting.)" }
            addView(tv(body.take(20000), 15f, TEXT)) })
        val row1 = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        row1.addView(btn("Reply", ORANGE) {
            val from = o.optJSONArray("from")?.optJSONObject(0)?.optString("email") ?: ""
            showCompose(o.optString("mailbox"), from, "Re: " + o.optString("subject"),
                "\n\n--- On ${o.optString("date")}, ${addrText(o.optJSONArray("from"))} wrote ---\n" +
                o.optString("text").take(2000), o.optString("messageId"), o.optString("references"))
        }.apply { layoutParams = LinearLayout.LayoutParams(0, -2, 1f).apply { setMargins(0, dp(6), dp(8), dp(6)) } })
        row1.addView(btn("Archive", BLUE) { doAction(o, "archive") }
            .apply { layoutParams = LinearLayout.LayoutParams(0, -2, 1f).apply { setMargins(0, dp(6), 0, dp(6)) } })
        col.addView(row1)
        val row2 = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        row2.addView(btn("Flag", CARD2) { doAction(o, "flag") }
            .apply { layoutParams = LinearLayout.LayoutParams(0, -2, 1f).apply { setMargins(0, 0, dp(8), 0) } })
        row2.addView(btn("Unread", CARD2) { doAction(o, "unread") }
            .apply { layoutParams = LinearLayout.LayoutParams(0, -2, 1f).apply { setMargins(0, 0, dp(8), 0) } })
        row2.addView(btn("Delete", Color.parseColor("#B91C1C")) { doAction(o, "delete") }
            .apply { layoutParams = LinearLayout.LayoutParams(0, -2, 1f) })
        col.addView(row2)
        show(scroll(col))
    }

    private fun showCompose(fromMb: String = configured.firstOrNull() ?: "info",
                            to: String = "", subject: String = "", body: String = "",
                            inReplyTo: String? = null, references: String? = null) {
        var from = fromMb
        val col = column()
        col.addView(btn("‹ Back", CARD2) { showInbox() })
        col.addView(tv("Compose", 26f, TEXT, true).apply { setPadding(0, dp(12), 0, dp(4)) })
        col.addView(tv("From mailbox", 13f, MUTED, true))
        col.addView(chipsRow(configured.ifEmpty { listOf("info") }, from) { from = it; showCompose(from, to, subject, body, inReplyTo, references) })
        val toF = field("To").apply { setText(to) }
        val ccF = field("Cc (optional)")
        val subjF = field("Subject").apply { setText(subject) }
        val bodyF = field("Write your message", true).apply { setText(body) }
        col.addView(toF); col.addView(ccF); col.addView(subjF); col.addView(bodyF)
        col.addView(tv("Sends from $from@skillzversity.com through your own server, signature added, copy saved to Sent.", 12f, MUTED))
        col.addView(btn("Send", ORANGE) {
            if (toF.text.toString().isBlank() || subjF.text.toString().isBlank()) {
                toast("Add a recipient and a subject."); return@btn }
            toast("Sending...")
            thread { try {
                val payload = JSONObject().put("from", from).put("to", toF.text.toString())
                    .put("cc", ccF.text.toString()).put("subject", subjF.text.toString())
                    .put("body", bodyF.text.toString())
                if (!inReplyTo.isNullOrBlank()) payload.put("inReplyTo", inReplyTo)
                if (!references.isNullOrBlank()) payload.put("references", references)
                val r = http("POST", "/mail-app/api.php?api=send", payload)
                ui.post {
                    if (r.code == 200) { toast("Sent. Copy saved to Sent."); folder = "sent"; loadList() }
                    else toast("Send failed: " + JSONObject(r.body).optString("error", "unknown")) }
            } catch (e: Exception) { ui.post { toast("Network error sending.") } } }
        }.apply { layoutParams = LinearLayout.LayoutParams(-1, dp(54)).apply { setMargins(0, dp(12), 0, 0) } })
        show(scroll(col))
    }
}
