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
        val NAVY = Color.parseColor("#FFFFFF"); val CARD = Color.parseColor("#FFFFFF")
        val CARD2 = Color.parseColor("#EEF2F9"); val BLUE = Color.parseColor("#0B3DFF")
        val ORANGE = Color.parseColor("#FF7A00"); val GREEN = Color.parseColor("#188038")
        val TEXT = Color.parseColor("#1F1F1F"); val MUTED = Color.parseColor("#5F6368")
    }
    private val ui = Handler(Looper.getMainLooper())
    private lateinit var root: FrameLayout
    private var cookie: String? = null
    private var configured: List<String> = emptyList()
    private var signatures: Map<String, String> = emptyMap()
    // Exact server signature per mailbox (fetched from api=status "signatures";
    // fallback mirrors Store::signoff until the fetch lands).
    private fun signatureFor(mb: String): String =
        signatures[mb] ?: ("Warm regards,\n" +
            if (mb == "christian") "Izuchukwu Christian Ogbuju" else "Team Skillzversity")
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
        conn.setRequestProperty("User-Agent", "SVMail/1.2 Android")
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
            o.optJSONObject("signatures")?.let { s ->
                signatures = s.keys().asSequence().associateWith { s.optString(it) }
                    .filterValues { it.isNotBlank() } }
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
            intArrayOf(Color.parseColor("#FFF1E0"), Color.parseColor("#FFE3C2")))
            .apply { cornerRadius = dp(18).toFloat(); setStroke(dp(2), ORANGE) } }
        c.addView(tv("Update available  ·  SV Mail v$version", 17f, TEXT, true))
        c.addView(tv(info.optString("release_notes").take(200), 13f, Color.parseColor("#8A4B00")))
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

    // ---- Gmail-style UI (replica of mail.skillzversity.com/app web version) ----
    private val GNAVY = Color.parseColor("#0A1F44")
    private val PILBG = Color.parseColor("#EEF2F9")
    private val ACTIVE = Color.parseColor("#D3E3FD")
    private val READBG = Color.parseColor("#F2F6FC")
    private val BORDERC = Color.parseColor("#E8EAED")
    private var drawerOpen = false
    private var bottomTab = "Mail"
    private val avatarColors = listOf("#0B3DFF","#FF7A00","#188038","#9334E6","#D93025","#0A1F44","#E37400","#137333")
    private fun avatarFor(name: String, size: Int = 42): TextView {
        val letter = name.trim().firstOrNull()?.uppercase() ?: "?"
        val c = Color.parseColor(avatarColors[Math.abs(name.hashCode()) % avatarColors.size])
        return TextView(this).apply { text = letter; textSize = 17f; setTextColor(Color.WHITE)
            typeface = Typeface.DEFAULT_BOLD; gravity = Gravity.CENTER
            background = GradientDrawable().apply { shape = GradientDrawable.OVAL; setColor(c) }
            layoutParams = LinearLayout.LayoutParams(dp(size), dp(size)).apply { setMargins(0, dp(2), dp(14), 0) } }
    }
    private fun iconBtn(sym: String, click: () -> Unit) = TextView(this).apply {
        text = sym; textSize = 20f; setTextColor(MUTED); gravity = Gravity.CENTER
        layoutParams = LinearLayout.LayoutParams(dp(44), dp(44)); setOnClickListener { click() } }
    private fun folderLabel(f: String) = when(f) { "INBOX" -> "Inbox"; "sent" -> "Sent"
        "drafts" -> "Drafts"; "archive" -> "Archive"; "trash" -> "Trash"; "junk" -> "Spam"; else -> f }
    private fun folderIcon(f: String) = when(f) { "INBOX" -> "▦"; "sent" -> "➤"
        "drafts" -> "▤"; "archive" -> "▣"; "trash" -> "🗑"; "junk" -> "⊘"; else -> "▢" }

    private fun drawerView(): View {
        val wrap = FrameLayout(this)
        val scrim = View(this).apply { setBackgroundColor(Color.argb(89,0,0,0))
            setOnClickListener { drawerOpen = false; showInbox() } }
        wrap.addView(scrim, FrameLayout.LayoutParams(-1,-1))
        val d = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL
            setBackgroundColor(Color.WHITE); setPadding(dp(10), dp(14), dp(10), dp(20)) }
        val head = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL
            setPadding(dp(10), dp(6), dp(10), dp(16)) }
        head.addView(TextView(this).apply { text = "✉"; textSize = 21f; setTextColor(Color.WHITE)
            typeface = Typeface.DEFAULT_BOLD; gravity = Gravity.CENTER; background = bg(GNAVY, 12)
            layoutParams = LinearLayout.LayoutParams(dp(42), dp(42)).apply { setMargins(0,0,dp(12),0) } })
        val ht = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        ht.addView(tv("Skillzversity Mail", 16f, GNAVY, true))
        ht.addView(tv("izuchrisa@gmail.com", 12f, MUTED)); head.addView(ht); d.addView(head)
        fun item(icon: String, label: String, active: Boolean, badge: String = "", click: () -> Unit) {
            val row = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL
                gravity = Gravity.CENTER_VERTICAL; setPadding(dp(12), dp(11), dp(12), dp(11))
                if (active) background = GradientDrawable().apply { setColor(ACTIVE); cornerRadius = dp(999).toFloat() }
                setOnClickListener { click() } }
            row.addView(tv(icon, 16f, if (active) GNAVY else MUTED).apply {
                layoutParams = LinearLayout.LayoutParams(dp(34), -2) })
            row.addView(tv(label, 15f, if (active) GNAVY else TEXT, active).apply {
                layoutParams = LinearLayout.LayoutParams(0, -2, 1f) })
            if (badge.isNotEmpty()) row.addView(tv(badge, 12f, Color.parseColor("#444746"), true).apply {
                background = GradientDrawable().apply { setColor(BORDERC); cornerRadius = dp(999).toFloat() }
                setPadding(dp(8), dp(2), dp(8), dp(2)) })
            d.addView(row)
        }
        fun section(t: String) = d.addView(tv(t.uppercase(), 12f, MUTED, true).apply {
            setPadding(dp(12), dp(12), dp(12), dp(4)) })
        listOf("INBOX","sent","drafts","archive","trash","junk").forEach { f ->
            item(folderIcon(f), folderLabel(f), folder == f && bottomTab == "Mail",
                if (f == "INBOX" && unseenTotal > 0) "$unseenTotal" else "") {
                folder = f; bottomTab = "Mail"; drawerOpen = false; loadList() } }
        section("Mailboxes")
        item("◎", "All mailboxes", mailbox == "All") { mailbox = "All"; drawerOpen = false; loadList() }
        configured.forEach { mb -> item("✉", "$mb@skillzversity.com", mailbox == mb) {
            mailbox = mb; drawerOpen = false; loadList() } }
        section("Settings")
        item("✓", if (relevantOnly) "Relevant only: ON" else "Relevant only: OFF", relevantOnly) {
            relevantOnly = !relevantOnly; loadList() }
        item("↻", if (autoUpdateOn()) "Automatic updates: ON" else "Automatic updates: OFF", autoUpdateOn()) {
            val p = getSharedPreferences("svmail", Context.MODE_PRIVATE)
            p.edit().putBoolean("auto_update", !autoUpdateOn()).apply(); showInbox() }
        item("⟳", "Refresh", false) { drawerOpen = false; loadStatus() }
        item("⎋", "Sign out", false) { cookie = null; saveCookie(null); drawerOpen = false; showLogin() }
        val sv = ScrollView(this).apply { setBackgroundColor(Color.WHITE); addView(d) }
        wrap.addView(sv, FrameLayout.LayoutParams(dp(300), -1, Gravity.START))
        return wrap
    }

    private fun bottomNav(): View {
        val nav = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL
            setBackgroundColor(Color.WHITE); setPadding(0, dp(6), 0, dp(10)) }
        listOf("✉" to "Mail", "➤" to "Sent").forEach { (ico, label) ->
            val active = bottomTab == label
            val tab = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL
                gravity = Gravity.CENTER; layoutParams = LinearLayout.LayoutParams(0, -2, 1f)
                setOnClickListener { bottomTab = label
                    folder = if (label == "Sent") "sent" else "INBOX"; loadList() } }
            val pill = TextView(this).apply { text = ico + if (label == "Mail" && unseenTotal > 0) "  $unseenTotal" else ""
                textSize = 15f; gravity = Gravity.CENTER; setTextColor(if (active) GNAVY else MUTED)
                if (active) background = GradientDrawable().apply { setColor(ACTIVE); cornerRadius = dp(999).toFloat() }
                setPadding(dp(18), dp(4), dp(18), dp(4)) }
            tab.addView(pill); tab.addView(tv(label, 12f, if (active) GNAVY else MUTED, active))
            nav.addView(tab)
        }
        return nav
    }

    private fun showInbox() {
        checkForUpdate()
        val frame = FrameLayout(this).apply { setBackgroundColor(Color.WHITE) }
        val main = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; setBackgroundColor(Color.WHITE) }
        // Gmail search pill top bar
        val top = LinearLayout(this).apply { setPadding(dp(12), dp(8), dp(12), dp(8)); setBackgroundColor(Color.WHITE) }
        val pill = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL
            background = GradientDrawable().apply { setColor(PILBG); cornerRadius = dp(999).toFloat() }
            setPadding(dp(4), 0, dp(6), 0); layoutParams = LinearLayout.LayoutParams(-1, dp(50)) }
        pill.addView(iconBtn("☰") { drawerOpen = true; showInbox() })
        val search = EditText(this).apply { hint = "Search in mail"; setHintTextColor(MUTED)
            setTextColor(TEXT); textSize = 16f; background = null; setSingleLine(true)
            setText(query); setSelection(text.length)
            layoutParams = LinearLayout.LayoutParams(0, -1, 1f)
            addTextChangedListener(object : TextWatcher {
                private var pending: Runnable? = null
                override fun afterTextChanged(s: Editable?) { query = s.toString()
                    pending?.let { ui.removeCallbacks(it) }
                    val r = Runnable { loadList() }; pending = r; ui.postDelayed(r, 700) }
                override fun beforeTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) {}
                override fun onTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) {} }) }
        pill.addView(search)
        pill.addView(TextView(this).apply { text = "C"; textSize = 16f; setTextColor(Color.WHITE)
            typeface = Typeface.DEFAULT_BOLD; gravity = Gravity.CENTER
            background = GradientDrawable().apply { shape = GradientDrawable.OVAL; setColor(GNAVY) }
            layoutParams = LinearLayout.LayoutParams(dp(36), dp(36)).apply { setMargins(0,0,dp(4),0) }
            setOnClickListener { drawerOpen = true; showInbox() } })
        top.addView(pill); main.addView(top)
        updateBanner()?.let { val w = LinearLayout(this).apply { setPadding(dp(12),0,dp(12),0)
            orientation = LinearLayout.VERTICAL }; w.addView(it); main.addView(w) }
        val listCol = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL
            setPadding(0, 0, 0, dp(170)) }
        listCol.addView(tv(if (mailbox == "All") folderLabel(folder) else "${folderLabel(folder)}  ·  $mailbox@skillzversity.com",
            13f, MUTED, true).apply { setPadding(dp(16), dp(10), dp(16), dp(4)) })
        if (messages.isEmpty()) listCol.addView(tv("No mail here.", 15f, MUTED).apply {
            gravity = Gravity.CENTER; setPadding(0, dp(40), 0, 0) })
        messages.forEach { m -> listCol.addView(messageRow(m)) }
        val sv = ScrollView(this).apply { setBackgroundColor(Color.WHITE); addView(listCol)
            layoutParams = LinearLayout.LayoutParams(-1, 0, 1f) }
        main.addView(sv); main.addView(bottomNav())
        frame.addView(main, FrameLayout.LayoutParams(-1, -1))
        // Compose FAB
        val fab = TextView(this).apply { text = "✎  Compose"; textSize = 16f; setTextColor(BLUE)
            typeface = Typeface.DEFAULT_BOLD; gravity = Gravity.CENTER
            background = GradientDrawable().apply { setColor(Color.WHITE); cornerRadius = dp(16).toFloat()
                setStroke(dp(1), BORDERC) }
            setPadding(dp(20), dp(15), dp(20), dp(15)); elevation = dp(6).toFloat()
            setOnClickListener { showCompose() } }
        frame.addView(fab, FrameLayout.LayoutParams(-2, -2, Gravity.BOTTOM or Gravity.END).apply {
            setMargins(0, 0, dp(16), dp(84)) })
        if (drawerOpen) frame.addView(drawerView(), FrameLayout.LayoutParams(-1, -1))
        show(frame)
    }

    private fun messageRow(m: JSONObject): View {
        val seen = m.optBoolean("seen"); val flagged = m.optBoolean("flagged")
        val from = m.optJSONObject("from")
        val fromName = from?.optString("name")?.ifBlank { from.optString("email") } ?: ""
        val row = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL
            setPadding(dp(16), dp(12), dp(8), dp(12)); minimumHeight = dp(76)
            setBackgroundColor(if (seen) READBG else Color.WHITE) }
        row.addView(avatarFor(fromName))
        val mid = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL
            layoutParams = LinearLayout.LayoutParams(0, -2, 1f) }
        val topRow = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        topRow.addView(tv(fromName, 16f, Color.parseColor("#202124"), !seen).apply {
            maxLines = 1; ellipsize = android.text.TextUtils.TruncateAt.END
            layoutParams = LinearLayout.LayoutParams(0, -2, 1f) })
        topRow.addView(tv(dateText(m.optLong("timestamp")), 12f, if (seen) MUTED else BLUE, !seen))
        mid.addView(topRow)
        mid.addView(tv(m.optString("subject"), 14f, Color.parseColor("#202124"), !seen).apply {
            maxLines = 1; ellipsize = android.text.TextUtils.TruncateAt.END })
        val snip = m.optString("snippet")
        mid.addView(tv((if (mailbox == "All") "[${m.optString("mailbox")}] " else "") + snip, 14f, MUTED).apply {
            maxLines = 1; ellipsize = android.text.TextUtils.TruncateAt.END })
        row.addView(mid)
        val side = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER_HORIZONTAL or Gravity.BOTTOM
            layoutParams = LinearLayout.LayoutParams(dp(36), -1) }
        if (m.optBoolean("hasAttachments")) side.addView(tv("📎", 13f, MUTED))
        side.addView(TextView(this).apply { text = if (flagged) "★" else "☆"; textSize = 21f
            gravity = Gravity.CENTER
            setTextColor(if (flagged) Color.parseColor("#F9AB00") else Color.parseColor("#9AA0A6"))
            layoutParams = LinearLayout.LayoutParams(dp(36), dp(36))
            setOnClickListener { doAction(m, if (flagged) "unflag" else "flag") } })
        row.addView(side)
        row.setOnClickListener { openMessage(m) }
        // Swipe right = archive, swipe left = delete (Gmail-style), tap still opens
        var downX = 0f; var swiped = false
        row.setOnTouchListener { v, e ->
            when (e.action) {
                android.view.MotionEvent.ACTION_DOWN -> { downX = e.x; swiped = false; false }
                android.view.MotionEvent.ACTION_MOVE -> {
                    val dx = e.x - downX
                    if (Math.abs(dx) > dp(24)) { v.translationX = dx; swiped = true; true } else false }
                android.view.MotionEvent.ACTION_UP, android.view.MotionEvent.ACTION_CANCEL -> {
                    val dx = e.x - downX; v.translationX = 0f
                    if (swiped && dx > dp(110)) { toast("Archiving..."); doAction(m, "archive"); true }
                    else if (swiped && dx < -dp(110)) { toast("Deleting..."); doAction(m, "delete"); true }
                    else if (swiped) true else false }
                else -> false } }
        val wrap = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        wrap.addView(row)
        wrap.addView(View(this).apply { setBackgroundColor(Color.parseColor("#EEF0F3"))
            layoutParams = LinearLayout.LayoutParams(-1, dp(1)) })
        return wrap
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
        val frame = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; setBackgroundColor(Color.WHITE) }
        val bar = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL
            setPadding(dp(4), dp(6), dp(4), dp(6)) }
        bar.addView(iconBtn("←") { loadList() })
        bar.addView(View(this).apply { layoutParams = LinearLayout.LayoutParams(0, 1, 1f) })
        bar.addView(iconBtn("▣") { doAction(o, "archive") })
        bar.addView(iconBtn("🗑") { doAction(o, "delete") })
        bar.addView(iconBtn("✉") { doAction(o, "unread") })
        bar.addView(iconBtn("⋮") { toast("Flag / Reply below") })
        frame.addView(bar)
        val col = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL
            setPadding(dp(16), dp(4), dp(16), dp(40)) }
        val subjRow = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL }
        subjRow.addView(tv(o.optString("subject"), 22f, TEXT).apply {
            layoutParams = LinearLayout.LayoutParams(0, -2, 1f) })
        subjRow.addView(TextView(this).apply { text = if (o.optBoolean("flagged")) "★" else "☆"
            textSize = 24f; gravity = Gravity.CENTER
            setTextColor(if (o.optBoolean("flagged")) Color.parseColor("#F9AB00") else Color.parseColor("#9AA0A6"))
            layoutParams = LinearLayout.LayoutParams(dp(44), dp(44))
            setOnClickListener { doAction(o, if (o.optBoolean("flagged")) "unflag" else "flag") } })
        col.addView(subjRow)
        col.addView(tv(folderLabel(o.optString("folder")) + "  ·  " + o.optString("mailbox") + "@skillzversity.com",
            11f, GNAVY, true).apply { background = GradientDrawable().apply {
                setColor(Color.parseColor("#E8EEF9")); cornerRadius = dp(4).toFloat() }
                setPadding(dp(6), dp(2), dp(6), dp(2))
                layoutParams = LinearLayout.LayoutParams(-2, -2).apply { setMargins(0, dp(6), 0, dp(14)) } })
        val senderRow = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL }
        val fromName = o.optJSONArray("from")?.optJSONObject(0)?.let {
            it.optString("name").ifBlank { it.optString("email") } } ?: ""
        senderRow.addView(avatarFor(fromName, 40))
        val st = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL
            layoutParams = LinearLayout.LayoutParams(0, -2, 1f) }
        st.addView(tv(fromName + "   " + o.optString("date"), 15f, TEXT, true).apply { maxLines = 1
            ellipsize = android.text.TextUtils.TruncateAt.END })
        st.addView(tv("to " + addrText(o.optJSONArray("to")), 13f, MUTED).apply { maxLines = 1
            ellipsize = android.text.TextUtils.TruncateAt.END })
        senderRow.addView(st)
        senderRow.addView(iconBtn("↩") { replyTo(o) })
        col.addView(senderRow)
        val atts = o.optJSONArray("attachments")
        if (atts != null && atts.length() > 0)
            col.addView(tv("📎 " + (0 until atts.length()).joinToString(", ") {
                atts.optJSONObject(it)?.optString("filename") ?: "" }, 13f, ORANGE, true).apply {
                setPadding(0, dp(12), 0, 0) })
        col.addView(tv(o.optString("text").ifBlank { "(No plain-text body.)" }.take(20000), 15f, TEXT)
            .apply { setPadding(0, dp(16), 0, dp(20)); setLineSpacing(0f, 1.35f) })
        val actions = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        fun pillBtn(t: String, click: () -> Unit) = TextView(this).apply { text = t; textSize = 14f
            setTextColor(TEXT); gravity = Gravity.CENTER
            background = GradientDrawable().apply { setColor(Color.WHITE); cornerRadius = dp(999).toFloat()
                setStroke(dp(1), Color.parseColor("#D5DCE8")) }
            setPadding(dp(16), dp(10), dp(16), dp(10))
            layoutParams = LinearLayout.LayoutParams(0, -2, 1f).apply { setMargins(dp(4), 0, dp(4), 0) }
            setOnClickListener { click() } }
        actions.addView(pillBtn("↩  Reply") { replyTo(o) })
        actions.addView(pillBtn("➤  Forward") {
            showCompose(o.optString("mailbox"), "", "Fwd: " + o.optString("subject"),
                "\n\n--- Forwarded message ---\nFrom: " + addrText(o.optJSONArray("from")) +
                "\nDate: " + o.optString("date") + "\nSubject: " + o.optString("subject") +
                "\n\n" + o.optString("text").take(4000)) })
        col.addView(actions)
        frame.addView(ScrollView(this).apply { setBackgroundColor(Color.WHITE); addView(col)
            layoutParams = LinearLayout.LayoutParams(-1, 0, 1f) })
        show(frame)
    }
    private fun replyTo(o: JSONObject) {
        val from = o.optJSONArray("from")?.optJSONObject(0)?.optString("email") ?: ""
        showCompose(o.optString("mailbox"), from, "Re: " + o.optString("subject"),
            "\n\n--- On ${o.optString("date")}, ${addrText(o.optJSONArray("from"))} wrote ---\n" +
            o.optString("text").take(2000), o.optString("messageId"), o.optString("references"))
    }

    // Insert the mailbox signature above quoted text, cursor space above it.
    private fun bodyWithSignature(body: String, mb: String): String {
        val sig = signatureFor(mb)
        if (body.contains(sig)) return body
        val quote = body.indexOf("\n--- ")
        return if (quote >= 0) {
            val head = body.substring(0, quote).trimEnd()
            val tail = body.substring(quote)
            (if (head.isBlank()) "\n\n" else head + "\n\n") + sig + "\n" + tail
        } else if (body.isBlank()) "\n\n" + sig
        else body.trimEnd() + "\n\n" + sig
    }
    private fun swapSignature(body: String, oldMb: String, newMb: String): String {
        val oldSig = signatureFor(oldMb); val newSig = signatureFor(newMb)
        if (oldSig == newSig) return bodyWithSignature(body, newMb)
        if (body.contains(oldSig)) return body.replace(oldSig, newSig)
        // Edited signature: replace the Warm regards block up to quote/end.
        val i = body.indexOf("Warm regards,")
        if (i >= 0) {
            val q = body.indexOf("\n--- ", i)
            return if (q >= 0) body.substring(0, i) + newSig + "\n" + body.substring(q)
                   else body.substring(0, i) + newSig
        }
        return bodyWithSignature(body, newMb)
    }

    private fun showCompose(fromMb: String = configured.firstOrNull() ?: "info",
                            to: String = "", subject: String = "", body: String = "",
                            inReplyTo: String? = null, references: String? = null) {
        var from = fromMb
        val initialBody = bodyWithSignature(body, from)
        val frame = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; setBackgroundColor(Color.WHITE) }
        val bar = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL
            setPadding(dp(4), dp(6), dp(4), dp(6)) }
        bar.addView(iconBtn("←") { showInbox() })
        bar.addView(tv("Compose", 18f, TEXT).apply { layoutParams = LinearLayout.LayoutParams(0, -2, 1f) })
        bar.addView(iconBtn("📎") { toast("Attachments: coming with web mail for now.") })
        val toF = EditText(this); val ccF = EditText(this); val subjF = EditText(this); val bodyF = EditText(this)
        // Live spam indicator (server rules, debounced as Chris types).
        val spamView = tv("Spam check: start typing…", 13f, MUTED).apply {
            setPadding(dp(12), dp(10), dp(12), dp(10))
            background = GradientDrawable().apply { setColor(Color.parseColor("#F1F5F9"))
                cornerRadius = dp(10).toFloat() }
            layoutParams = LinearLayout.LayoutParams(-1, -2).apply { setMargins(0, dp(10), 0, dp(2)) } }
        var spamScore = -1; var spamVerdict = ""; var spamReasons = ""
        var spamSeq = 0
        fun runSpamCheck(onDone: ((Int) -> Unit)? = null) {
            val seq = ++spamSeq
            val payload = JSONObject().put("from", from).put("to", toF.text.toString())
                .put("subject", subjF.text.toString()).put("body", bodyF.text.toString())
            thread { try {
                val r = http("POST", "/mail-app/api.php?api=spamcheck", payload)
                if (r.code != 200) { onDone?.invoke(-1); return@thread }
                val o = JSONObject(r.body)
                val score = o.optInt("score", 0); val verdict = o.optString("verdict")
                val reasons = o.optJSONArray("reasons")?.let { a ->
                    (0 until a.length()).joinToString(" · ") { a.optString(it) } } ?: ""
                ui.post {
                    if (seq == spamSeq) {
                        spamScore = score; spamVerdict = verdict; spamReasons = reasons
                        val (label, bg, fg) = when {
                            score >= 50 -> Triple("⚠ Spam risk", "#FEE2E2", "#991B1B")
                            score >= 25 -> Triple("Caution", "#FEF3C7", "#92400E")
                            else -> Triple("✓ Inbox likely", "#DCFCE7", "#166534") }
                        spamView.text = "$label · spam score $score/100" +
                            if (reasons.isNotBlank()) "\n$reasons" else "\nNo spam signals found."
                        spamView.setTextColor(Color.parseColor(fg))
                        (spamView.background as GradientDrawable).setColor(Color.parseColor(bg))
                    }
                    onDone?.invoke(score)
                }
            } catch (e: Exception) { ui.post { onDone?.invoke(-1) } } }
        }
        val spamWatcher = object : TextWatcher {
            override fun afterTextChanged(e: Editable?) {
                val seq = ++spamSeq
                ui.postDelayed({ if (seq == spamSeq) runSpamCheck() }, 600)
            }
            override fun beforeTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) {}
            override fun onTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) {}
        }
        fun doSend() {
            toast("Sending...")
            thread { try {
                val payload = JSONObject().put("from", from).put("to", toF.text.toString())
                    .put("cc", ccF.text.toString()).put("subject", subjF.text.toString())
                    .put("body", bodyF.text.toString())
                    .put("signoffIncludedInBody", true)
                if (!inReplyTo.isNullOrBlank()) payload.put("inReplyTo", inReplyTo)
                if (!references.isNullOrBlank()) payload.put("references", references)
                val r = http("POST", "/mail-app/api.php?api=send", payload)
                ui.post { if (r.code == 200) { toast("Sent. Copy saved to Sent."); folder = "sent"; bottomTab = "Sent"; loadList() }
                    else toast("Send failed: " + JSONObject(r.body).optString("error", "unknown")) }
            } catch (e: Exception) { ui.post { toast("Network error sending.") } } }
        }
        bar.addView(TextView(this).apply { text = "➤"; textSize = 20f; setTextColor(BLUE)
            gravity = Gravity.CENTER; layoutParams = LinearLayout.LayoutParams(dp(48), dp(48))
            setOnClickListener {
                if (toF.text.toString().isBlank() || subjF.text.toString().isBlank()) {
                    toast("Add a recipient and a subject."); return@setOnClickListener }
                toast("Checking spam risk…")
                runSpamCheck { score ->
                    if (score >= 50) {
                        AlertDialog.Builder(this@MainActivity)
                            .setTitle("⚠ Likely spam ($score/100)")
                            .setMessage((if (spamReasons.isNotBlank()) spamReasons + "\n\n" else "") +
                                "This may land in Spam. Edit it, or send anyway?")
                            .setNegativeButton("Edit") { d, _ -> d.dismiss() }
                            .setPositiveButton("Send anyway") { _, _ -> doSend() }
                            .show()
                    } else doSend()
                }
            } })
        frame.addView(bar)
        val col = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; setPadding(dp(16), 0, dp(16), dp(40)) }
        fun crow(label: String, f: EditText, hint: String, value: String) {
            val row = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL
                gravity = Gravity.CENTER_VERTICAL }
            row.addView(tv(label, 15f, MUTED).apply { layoutParams = LinearLayout.LayoutParams(dp(64), -2) })
            f.apply { this.hint = hint; setHintTextColor(MUTED); setTextColor(TEXT); textSize = 16f
                background = null; setText(value); setPadding(0, dp(14), 0, dp(14))
                layoutParams = LinearLayout.LayoutParams(0, -2, 1f) }
            row.addView(f); col.addView(row)
            col.addView(View(this).apply { setBackgroundColor(BORDERC)
                layoutParams = LinearLayout.LayoutParams(-1, dp(1)) })
        }
        // From row: tap cycles mailboxes; signature swaps to that mailbox.
        val fromRow = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL
            setOnClickListener { val list = configured.ifEmpty { listOf("info") }
                val old = from
                from = list[(list.indexOf(from) + 1) % list.size]
                showCompose(from, toF.text.toString(), subjF.text.toString(),
                    swapSignature(bodyF.text.toString(), old, from), inReplyTo, references) } }
        fromRow.addView(tv("From", 15f, MUTED).apply { layoutParams = LinearLayout.LayoutParams(dp(64), -2) })
        fromRow.addView(tv("$from@skillzversity.com  ▾", 16f, TEXT).apply {
            setPadding(0, dp(14), 0, dp(14)); layoutParams = LinearLayout.LayoutParams(0, -2, 1f) })
        col.addView(fromRow)
        col.addView(View(this).apply { setBackgroundColor(BORDERC); layoutParams = LinearLayout.LayoutParams(-1, dp(1)) })
        crow("To", toF, "", to); crow("Cc", ccF, "", ""); crow("Subject", subjF, "", subject)
        col.addView(spamView)
        bodyF.apply { hint = "Compose email"; setHintTextColor(MUTED); setTextColor(TEXT); textSize = 16f
            background = null; setText(initialBody); gravity = Gravity.TOP; minLines = 12
            setPadding(0, dp(16), 0, dp(16)); layoutParams = LinearLayout.LayoutParams(-1, -2)
            setSelection(0) }
        col.addView(bodyF)
        col.addView(tv("Signature shown above, edit or delete it freely. Sends through your own server, copy saved to Sent.", 12f, MUTED))
        frame.addView(ScrollView(this).apply { setBackgroundColor(Color.WHITE); addView(col)
            layoutParams = LinearLayout.LayoutParams(-1, 0, 1f) })
        show(frame)
        subjF.addTextChangedListener(spamWatcher); bodyF.addTextChangedListener(spamWatcher)
        toF.addTextChangedListener(spamWatcher)
        runSpamCheck()
        if (to.isNotBlank()) { bodyF.requestFocus(); bodyF.setSelection(0) }
    }

}
