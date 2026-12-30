package com.skillzversity.security

import android.app.Activity
import android.app.AlarmManager
import android.app.AlertDialog
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.*
import android.database.Cursor
import android.graphics.*
import android.graphics.drawable.GradientDrawable
import android.net.Uri
import android.os.*
import android.provider.Settings
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.util.Base64
import android.view.Gravity
import android.view.View
import android.view.ViewGroup
import android.widget.*
import org.json.JSONArray
import org.json.JSONObject
import java.io.File
import java.net.HttpURLConnection
import java.net.URL
import java.net.URLEncoder
import java.security.KeyStore
import java.security.MessageDigest
import java.security.SecureRandom
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec
import kotlin.concurrent.thread

// Aegis, Skillzversity Security Agent, native Android v1.0.0.
// Google sign-in ONLY (owner allowlist server-side). No password fields.
// Session cookie encrypted with an Android Keystore AES-GCM key.
// Plain text everywhere: no asterisks, no markdown rendering.
class ApkProvider : ContentProvider() {
    override fun onCreate() = true
    override fun query(u: Uri, p: Array<out String>?, s: String?, a: Array<out String>?, o: String?): Cursor? = null
    override fun getType(u: Uri) = "application/vnd.android.package-archive"
    override fun insert(u: Uri, v: ContentValues?) = null
    override fun delete(u: Uri, s: String?, a: Array<out String>?) = 0
    override fun update(u: Uri, v: ContentValues?, s: String?, a: Array<out String>?) = 0
    override fun openFile(uri: Uri, mode: String): ParcelFileDescriptor {
        val name = File(uri.lastPathSegment ?: "").name
        val f = File(context!!.cacheDir, "apks/$name")
        return ParcelFileDescriptor.open(f, ParcelFileDescriptor.MODE_READ_ONLY)
    }
}

private fun loadCookieFrom(context: Context): String? = try {
    val s = context.getSharedPreferences("security", Context.MODE_PRIVATE)
        .getString("cookie", null) ?: throw Exception("none")
    val parts = s.split(":")
    val ks = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }
    val key = (ks.getEntry("security_cookie_key", null) as KeyStore.SecretKeyEntry).secretKey
    val cipher = Cipher.getInstance("AES/GCM/NoPadding")
    cipher.init(Cipher.DECRYPT_MODE, key,
        GCMParameterSpec(128, Base64.decode(parts[0], Base64.NO_WRAP)))
    String(cipher.doFinal(Base64.decode(parts[1], Base64.NO_WRAP)))
} catch (e: Exception) { null }

// Background auto-update check (every ~6h via inexact alarm, plus on launch).
// Downloads and SHA256-verifies the new APK automatically; Android still
// requires Chris one-tap install confirmation for sideloaded apps.
class UpdateReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val pending = goAsync()
        thread {
            try {
                val prefs = context.getSharedPreferences("security", Context.MODE_PRIVATE)
                if (!prefs.getBoolean("auto_update", true)) return@thread
                val cookie = loadCookieFrom(context) ?: return@thread
                val conn = URL("https://skillzversity.com/store/api.php?action=latest&app=security&sv_internal=1")
                    .openConnection() as HttpURLConnection
                conn.instanceFollowRedirects = false; conn.connectTimeout = 20000; conn.readTimeout = 60000
                conn.setRequestProperty("Cookie", cookie); conn.setRequestProperty("X-SV-Internal-Check", "1")
                if (conn.responseCode != 200) return@thread
                val info = JSONObject(String(conn.inputStream.readBytes()))
                val pi = context.packageManager.getPackageInfo(context.packageName, 0)
                val myCode = if (Build.VERSION.SDK_INT >= 28) pi.longVersionCode else pi.versionCode.toLong()
                if (info.optLong("version_code", -1) <= myCode) return@thread
                val version = info.optString("latest_version")
                val dir = File(context.cacheDir, "apks").apply { mkdirs() }
                val out = File(dir, "security-v$version.apk")
                if (!out.exists() || out.length() != info.optLong("size", -1)) {
                    val dl = URL("https://skillzversity.com/store/download.php?app=security&version=$version")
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
                val open = PendingIntent.getActivity(context, 43,
                    Intent(context, MainActivity::class.java)
                        .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP),
                    PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
                nm.notify(43, Notification.Builder(context, "sv_updates")
                    .setSmallIcon(android.R.drawable.stat_sys_download_done)
                    .setContentTitle("Aegis update ready v$version")
                    .setContentText("Downloaded and verified. Tap, then one tap to install.")
                    .setContentIntent(open).setAutoCancel(true).build())
            } catch (e: Exception) { } finally { pending.finish() }
        }
    }
}

fun scheduleUpdateChecks(context: Context) {
    try {
        val am = context.getSystemService(AlarmManager::class.java)
        val pi = PendingIntent.getBroadcast(context, 43,
            Intent(context, UpdateReceiver::class.java),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
        am.setInexactRepeating(AlarmManager.ELAPSED_REALTIME_WAKEUP,
            SystemClock.elapsedRealtime() + 6 * 3600 * 1000L, 6 * 3600 * 1000L, pi)
    } catch (e: Exception) { }
}

class MainActivity : Activity() {
    companion object {
        const val BASE = "https://skillzversity.com"
        const val VERSION_NAME = "1.0.0"
        const val VERSION_CODE = 1L
        val NAVY = Color.parseColor("#050F1E"); val CARD = Color.parseColor("#0D1F38")
        val CARD2 = Color.parseColor("#12294A"); val BLUE = Color.parseColor("#2E7CF6")
        val ORANGE = Color.parseColor("#F97316"); val GREEN = Color.parseColor("#22C55E")
        val RED = Color.parseColor("#EF4444"); val AMBER = Color.parseColor("#F59E0B")
        val TEXT = Color.parseColor("#F2F6FC"); val MUTED = Color.parseColor("#9FB3CC")
    }
    private val ui = Handler(Looper.getMainLooper())
    private lateinit var root: FrameLayout
    private var cookie: String? = null
    private var nonce: String? = null
    private var tab = "Overview"
    private var generation = 0
    private var incidentFilter = "All"
    private val chatLog = mutableListOf<Pair<String, String>>() // role to text
    private var chatDraft = ""
    private var statusCache: JSONObject? = null

    // ---------- Keystore-encrypted session ----------
    private fun secretKey(): SecretKey {
        val ks = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }
        (ks.getEntry("security_cookie_key", null) as? KeyStore.SecretKeyEntry)?.let { return it.secretKey }
        val gen = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, "AndroidKeyStore")
        gen.init(KeyGenParameterSpec.Builder("security_cookie_key",
            KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT)
            .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
            .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE).build())
        return gen.generateKey()
    }
    private fun saveCookie(c: String?) {
        val p = getSharedPreferences("security", Context.MODE_PRIVATE).edit()
        if (c == null) { p.remove("cookie").apply(); return }
        val cipher = Cipher.getInstance("AES/GCM/NoPadding"); cipher.init(Cipher.ENCRYPT_MODE, secretKey())
        p.putString("cookie", Base64.encodeToString(cipher.iv, Base64.NO_WRAP) + ":" +
            Base64.encodeToString(cipher.doFinal(c.toByteArray()), Base64.NO_WRAP)).apply()
    }

    // ---------- HTTP ----------
    private data class Resp(val code: Int, val body: String, val cookies: List<String>)
    private fun http(method: String, path: String, json: JSONObject? = null): Resp {
        val conn = URL(BASE + path).openConnection() as HttpURLConnection
        conn.requestMethod = method; conn.instanceFollowRedirects = false
        conn.connectTimeout = 20000; conn.readTimeout = 120000
        conn.setRequestProperty("User-Agent", "AegisSecurity/1.0 Android")
        cookie?.let { conn.setRequestProperty("Cookie", it) }
        if (json != null) { conn.doOutput = true; conn.setRequestProperty("Content-Type", "application/json")
            conn.outputStream.use { it.write(json.toString().toByteArray()) } }
        val code = conn.responseCode
        val bytes = (if (code in 200..399) conn.inputStream else conn.errorStream)?.readBytes()
        val sc = conn.headerFields["Set-Cookie"] ?: emptyList(); conn.disconnect()
        return Resp(code, String(bytes ?: ByteArray(0)), sc)
    }
    private fun apiGet(action: String): JSONObject {
        val r = http("GET", "/security/api.php?action=$action")
        if (r.code == 403) throw Exception("login_required")
        if (r.code != 200) throw Exception("HTTP ${r.code}")
        return JSONObject(r.body)
    }
    private fun fetchNonce(): String {
        nonce?.let { return it }
        val n = apiGet("nonce").optString("nonce")
        if (n.isEmpty()) throw Exception("no_nonce")
        nonce = n; return n
    }
    private fun apiPost(action: String, body: JSONObject): JSONObject {
        body.put("nonce", fetchNonce())
        var r = http("POST", "/security/api.php?action=$action", body)
        if (r.code == 403 && r.body.contains("bad_nonce")) {
            nonce = null; body.put("nonce", fetchNonce())
            r = http("POST", "/security/api.php?action=$action", body)
        }
        if (r.code == 403) throw Exception("login_required")
        val j = try { JSONObject(r.body) } catch (e: Exception) { JSONObject() }
        if (r.code !in 200..299 && !j.has("result")) throw Exception(
            j.optString("error").ifEmpty { "HTTP ${r.code}" })
        return j
    }

    // ---------- UI helpers ----------
    private fun dp(v: Int) = (v * resources.displayMetrics.density).toInt()
    private fun bg(c: Int, r: Int = 18) = GradientDrawable().apply { setColor(c); cornerRadius = dp(r).toFloat() }
    private fun plain(s: String) = s.replace("*", "").replace("#", "").replace("`", "").trim()
    private fun tv(t: String, s: Float = 15f, c: Int = TEXT, b: Boolean = false) = TextView(this).apply {
        text = plain(t); textSize = s; setTextColor(c); if (b) typeface = Typeface.DEFAULT_BOLD
        setLineSpacing(0f, 1.18f) }
    private fun btn(t: String, c: Int, click: () -> Unit) = Button(this).apply {
        text = t; setTextColor(Color.WHITE); textSize = 15f; typeface = Typeface.DEFAULT_BOLD
        background = bg(c, 14); isAllCaps = false; setPadding(dp(14), dp(10), dp(14), dp(10))
        setOnClickListener { click() } }
    private fun card() = LinearLayout(this).apply {
        orientation = LinearLayout.VERTICAL; background = bg(CARD); setPadding(dp(16), dp(14), dp(16), dp(14))
        layoutParams = LinearLayout.LayoutParams(-1, -2).apply { setMargins(0, dp(6), 0, dp(6)) } }
    private fun column(pad: Int = 18) = LinearLayout(this).apply {
        orientation = LinearLayout.VERTICAL; setPadding(dp(pad), dp(12), dp(pad), dp(28))
        layoutParams = ViewGroup.LayoutParams(-1, -2) }
    private fun scroll(c: LinearLayout) = ScrollView(this).apply {
        setBackgroundColor(NAVY); isFillViewport = true; addView(c) }
    private fun toast(m: String) = Toast.makeText(this, plain(m), Toast.LENGTH_LONG).show()
    private fun show(v: View) { root.removeAllViews(); root.addView(v) }
    private fun rowOf(vararg views: View): LinearLayout {
        val r = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        views.forEach { r.addView(it) }; return r
    }
    private fun confirm(title: String, message: String, okLabel: String, action: () -> Unit) {
        AlertDialog.Builder(this).setTitle(plain(title)).setMessage(plain(message))
            .setPositiveButton(okLabel) { _, _ -> action() }
            .setNegativeButton("Cancel", null).show()
    }
    private fun sevColor(sev: String) = when (sev.lowercase()) {
        "critical", "high" -> RED; "medium" -> AMBER; "low" -> BLUE; else -> MUTED }
    private fun prettyJson(o: Any?, indent: String = ""): String {
        if (o == null || o == JSONObject.NULL) return "none"
        if (o is JSONObject) {
            val lines = mutableListOf<String>()
            val keys = o.keys()
            while (keys.hasNext()) {
                val k = keys.next(); val v = o.opt(k)
                if (v is JSONObject || v is JSONArray) lines.add("$indent$k:\n" + prettyJson(v, "$indent  "))
                else lines.add("$indent$k: ${plain(v.toString())}")
            }
            return if (lines.isEmpty()) "none" else lines.joinToString("\n")
        }
        if (o is JSONArray) {
            if (o.length() == 0) return indent + "none"
            return (0 until o.length()).joinToString("\n") { prettyJson(o.opt(it), indent) }
        }
        return indent + plain(o.toString())
    }

    override fun onCreate(s: Bundle?) {
        super.onCreate(s); root = FrameLayout(this).apply { setBackgroundColor(NAVY) }; setContentView(root)
        cookie = loadCookieFrom(this)
        scheduleUpdateChecks(this)
        if (!handleAuth(intent)) { if (cookie != null) showTab("Overview") else showLogin() }
    }
    override fun onNewIntent(i: Intent) { super.onNewIntent(i); setIntent(i); handleAuth(i) }
    private fun b64url(b: ByteArray) =
        Base64.encodeToString(b, Base64.URL_SAFE or Base64.NO_WRAP or Base64.NO_PADDING)

    // ---------- Google sign-in only ----------
    private fun handleAuth(intent: Intent?): Boolean {
        val d = intent?.data ?: return false
        if (d.scheme != "security" || d.host != "auth") return false
        val code = d.getQueryParameter("code") ?: return false
        val state = d.getQueryParameter("state") ?: ""
        val prefs = getSharedPreferences("security", Context.MODE_PRIVATE)
        val saved = prefs.getString("google_state", null); val verifier = prefs.getString("google_verifier", null)
        prefs.edit().remove("google_state").remove("google_verifier").apply(); showLogin()
        if (verifier == null || saved != state) {
            toast("Google sign-in expired. Tap Continue with Google again."); return true }
        toast("Finishing Google sign-in...")
        thread { try {
            val r = http("POST", "/security/google-app-login.php?action=exchange",
                JSONObject().put("code", code).put("verifier", verifier))
            val pairs = r.cookies.map { it.substringBefore(";") }
                .filter { it.contains("wordpress_logged_in") || it.contains("wordpress_sec") }
            if (r.code != 200 || pairs.isEmpty()) {
                ui.post { toast("Google sign-in failed. Only the owner admin email can enter.") }; return@thread }
            cookie = pairs.joinToString("; "); nonce = null
            if (http("GET", "/security/api.php?action=nonce").code == 200) {
                saveCookie(cookie)
                ui.post { toast("Signed in with Google. Welcome, Chris."); showTab("Overview") }
            } else { cookie = null; ui.post { toast("That Google account is not the admin account.") } }
        } catch (e: Exception) { ui.post { toast("Network error finishing Google sign-in.") } } }
        return true
    }
    private fun startGoogle(status: TextView) {
        val rnd = SecureRandom()
        val verifier = b64url(ByteArray(48).also { rnd.nextBytes(it) })
        val state = b64url(ByteArray(32).also { rnd.nextBytes(it) })
        val challenge = b64url(MessageDigest.getInstance("SHA-256").digest(verifier.toByteArray()))
        getSharedPreferences("security", Context.MODE_PRIVATE).edit()
            .putString("google_state", state).putString("google_verifier", verifier).apply()
        status.text = "Opening Google sign-in..."
        startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(
            "$BASE/security/google-app-login.php?action=start&state=" + URLEncoder.encode(state, "UTF-8") +
            "&challenge=" + URLEncoder.encode(challenge, "UTF-8"))))
    }
    private fun showLogin() {
        val col = column(24).apply { gravity = Gravity.CENTER_HORIZONTAL }
        val logo = ImageView(this).apply {
            setImageResource(R.mipmap.ic_launcher)
            layoutParams = LinearLayout.LayoutParams(dp(132), dp(132))
                .apply { gravity = Gravity.CENTER_HORIZONTAL; setMargins(0, dp(48), 0, dp(18)) } }
        col.addView(logo)
        col.addView(tv("Aegis", 32f, TEXT, true).apply { gravity = Gravity.CENTER })
        col.addView(tv("Skillzversity Security Agent", 15f, MUTED).apply {
            gravity = Gravity.CENTER; setPadding(0, dp(6), 0, dp(8)) })
        col.addView(tv("Active protection for Skillzversity. Logins, spam, uploads, " +
            "file changes, updates and threats, with your approval before anything destructive.",
            14f, MUTED).apply { gravity = Gravity.CENTER; setPadding(dp(8), 0, dp(8), dp(28)) })
        val status = tv("", 13f, MUTED).apply { gravity = Gravity.CENTER }
        val g = btn("Continue with Google", Color.WHITE) { startGoogle(status) }
        g.setTextColor(Color.parseColor("#1F2937"))
        g.layoutParams = LinearLayout.LayoutParams(-1, dp(56))
        col.addView(g); col.addView(status)
        col.addView(tv("Google sign-in only. Only your owner admin email can enter.\nNo password, ever.",
            13f, MUTED).apply { gravity = Gravity.CENTER; setPadding(0, dp(18), 0, 0) })
        show(scroll(col))
    }
    private fun signOut() {
        cookie = null; nonce = null; statusCache = null; saveCookie(null); showLogin()
    }
    private fun handleError(e: Exception, retry: () -> Unit) {
        if (e.message == "login_required") {
            toast("Session expired. Sign in with Google again."); signOut()
        } else { toast("Could not load: ${e.message}"); retry() }
    }

    // ---------- Shell with bottom navigation ----------
    private fun showTab(name: String) {
        tab = name; generation++
        when (name) {
            "Overview" -> showOverview()
            "Incidents" -> showIncidents()
            "Approvals" -> showApprovals()
            "Chat" -> showChat()
            "Audit" -> showAudit()
            else -> showMore()
        }
    }
    private fun shell(content: View): LinearLayout {
        val outer = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL; setBackgroundColor(NAVY) }
        val head = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL
            setPadding(dp(18), dp(14), dp(18), dp(6)) }
        head.addView(ImageView(this).apply {
            setImageResource(R.mipmap.ic_launcher)
            layoutParams = LinearLayout.LayoutParams(dp(38), dp(38)) })
        val titles = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL
            layoutParams = LinearLayout.LayoutParams(0, -2, 1f).apply { setMargins(dp(12), 0, 0, 0) } }
        titles.addView(tv("Aegis", 20f, TEXT, true))
        titles.addView(tv("Security Agent  •  $tab", 12f, MUTED))
        head.addView(titles)
        head.addView(btn("Refresh", CARD2) { showTab(tab) }.apply { textSize = 13f })
        outer.addView(head)
        outer.addView(FrameLayout(this).apply {
            layoutParams = LinearLayout.LayoutParams(-1, 0, 1f); addView(content) })
        val nav = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL; setBackgroundColor(Color.parseColor("#081426"))
            setPadding(dp(4), dp(6), dp(4), dp(8)) }
        listOf("Overview", "Incidents", "Approvals", "Chat", "Audit", "More").forEach { name ->
            val b = Button(this).apply {
                text = name; isAllCaps = false; textSize = 11.5f
                typeface = if (name == tab) Typeface.DEFAULT_BOLD else Typeface.DEFAULT
                setTextColor(if (name == tab) Color.WHITE else MUTED)
                background = bg(if (name == tab) ORANGE else Color.TRANSPARENT, 12)
                setPadding(dp(2), dp(8), dp(2), dp(8))
                layoutParams = LinearLayout.LayoutParams(0, -2, 1f)
                setOnClickListener { if (name != tab) showTab(name) } }
            nav.addView(b)
        }
        outer.addView(nav)
        return outer
    }
    private fun loading(title: String): LinearLayout {
        val col = column()
        col.addView(tv(title, 24f, TEXT, true))
        col.addView(tv("Loading from Aegis...", 15f, MUTED).apply { setPadding(0, dp(8), 0, 0) })
        show(shell(scroll(col)))
        return col
    }
    private fun statBox(value: String, label: String, color: Int): LinearLayout {
        val b = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL; background = bg(CARD2, 16)
            setPadding(dp(10), dp(12), dp(10), dp(12)); gravity = Gravity.CENTER_HORIZONTAL
            layoutParams = LinearLayout.LayoutParams(0, -2, 1f).apply { setMargins(dp(4), 0, dp(4), 0) } }
        b.addView(tv(value, 26f, color, true).apply { gravity = Gravity.CENTER })
        b.addView(tv(label, 11.5f, MUTED, true).apply { gravity = Gravity.CENTER })
        return b
    }

    // ---------- Overview ----------
    private fun showOverview() {
        val gen = generation; loading("Protection status")
        thread { try {
            val status = apiGet("status").optJSONObject("status") ?: JSONObject()
            statusCache = status
            ui.post { if (gen == generation && tab == "Overview") renderOverview(status) }
        } catch (e: Exception) { ui.post { if (gen == generation) handleError(e) { } } } }
    }
    private fun renderOverview(st: JSONObject) {
        val col = column()
        val mode = st.optString("mode", "unknown")
        val (modeLabel, modeColor, modeText) = when (mode) {
            "active" -> Triple("PROTECTED", GREEN,
                "Aegis is active and blocking. Login lockout, spam scoring, WAF, upload guard, drift watch and collector are on guard.")
            "paused" -> Triple("PAUSED - LOG ONLY", AMBER,
                "Aegis is watching and logging, but not blocking. Turn Active back on in More when you are ready.")
            "off" -> Triple("OFF", RED,
                "Aegis protection is off. Wordfence and the site guard still run. Turn Active on in More.")
            else -> Triple(mode.uppercase(), MUTED, "Mode reported by the server: $mode")
        }
        val hero = card().apply { background = GradientDrawable(GradientDrawable.Orientation.TL_BR,
            intArrayOf(Color.parseColor("#0B2A52"), Color.parseColor("#071426"), Color.parseColor("#3A1D05")))
            .apply { cornerRadius = dp(22).toFloat() } }
        hero.addView(tv("SKILLZVERSITY PROTECTION", 12f, ORANGE, true))
        hero.addView(tv(modeLabel, 30f, modeColor, true))
        hero.addView(tv(modeText, 14f, MUTED))
        col.addView(hero)
        addUpdateBanner(col)
        val stats = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL
            layoutParams = LinearLayout.LayoutParams(-1, -2).apply { setMargins(0, dp(8), 0, dp(2)) } }
        val openInc = st.optInt("open_incidents"); val pending = st.optInt("pending_approvals")
        stats.addView(statBox(openInc.toString(), "Open incidents", if (openInc > 0) AMBER else GREEN))
        stats.addView(statBox(pending.toString(), "Approvals waiting", if (pending > 0) ORANGE else GREEN))
        stats.addView(statBox(st.optInt("active_locks").toString(), "Login locks", BLUE))
        stats.addView(statBox(st.optInt("active_ip_blocks").toString(), "IP blocks", BLUE))
        col.addView(stats)
        if (pending > 0) col.addView(btn("Review $pending approval${if (pending == 1) "" else "s"} waiting", ORANGE) {
            showTab("Approvals") }.apply {
            layoutParams = LinearLayout.LayoutParams(-1, dp(52)).apply { setMargins(0, dp(10), 0, dp(4)) } })
        val bySev = st.optJSONObject("incidents_by_sev")
        col.addView(card().apply {
            addView(tv("Incidents by severity", 17f, TEXT, true))
            if (bySev == null || bySev.length() == 0) addView(tv("No open incidents. Clean.", 14f, GREEN))
            else {
                val keys = bySev.keys()
                while (keys.hasNext()) { val k = keys.next()
                    addView(tv("${k.uppercase()}: ${bySev.optInt(k)}", 15f, sevColor(k), true)) }
            }
            addView(btn("See incidents", BLUE) { showTab("Incidents") }.apply {
                layoutParams = LinearLayout.LayoutParams(-1, -2).apply { setMargins(0, dp(10), 0, 0) } })
        })
        val rules = st.optJSONObject("rules")
        col.addView(card().apply {
            addView(tv("Protection rules", 17f, TEXT, true))
            if (rules != null) {
                val keys = rules.keys()
                while (keys.hasNext()) { val k = keys.next(); val v = rules.optString(k)
                    addView(tv("${ruleLabel(k)}: ${v.uppercase()}", 14f,
                        when (v) { "block" -> GREEN; "log" -> AMBER; else -> RED }, true)) }
            }
            addView(tv("Change rule modes in More, under Breaker.", 12.5f, MUTED)
                .apply { setPadding(0, dp(8), 0, 0) })
        })
        val posture = st.optJSONObject("posture")
        col.addView(card().apply {
            addView(tv("Server posture", 17f, TEXT, true))
            addView(tv(if (posture == null) "Posture not collected yet. The hourly collector fills this in."
                else prettyJson(posture), 13.5f, MUTED))
        })
        val audit = st.optJSONObject("audit")
        col.addView(card().apply {
            addView(tv("Audit chain", 17f, TEXT, true))
            if (audit != null) addView(tv(
                if (audit.optBoolean("ok")) "Intact. ${audit.optInt("entries")} entries, hash-chained."
                else "BROKEN at entry ${audit.opt("broken_at_seq")}. Investigate now.",
                14f, if (audit.optBoolean("ok")) GREEN else RED, true))
            val last = st.optJSONObject("last_run")
            if (last != null) addView(tv("Last collector run:\n" + prettyJson(last), 13f, MUTED)
                .apply { setPadding(0, dp(8), 0, 0) })
            addView(btn("See audit log", CARD2) { showTab("Audit") }.apply {
                layoutParams = LinearLayout.LayoutParams(-1, -2).apply { setMargins(0, dp(10), 0, 0) } })
        })
        col.addView(card().apply {
            addView(tv("Wordfence", 17f, TEXT, true))
            addView(tv(plain(st.optString("wordfence",
                "Still installed. Deletion only after the replacement matrix is fully proven.")), 14f, MUTED))
        })
        show(shell(scroll(col)))
        checkForUpdate(col)
    }
    private fun ruleLabel(rule: String) = when (rule) {
        "sqli" -> "SQL injection"; "xss" -> "Cross-site scripting"
        "traversal" -> "Path traversal"; "rce" -> "Remote code execution"
        "upload_script" -> "Script uploads"; "spam_registration" -> "Spam registration"
        "login_lockout" -> "Login lockout"; "rate_limit" -> "Rate limiting"
        else -> rule.replace("_", " ").replaceFirstChar { it.uppercase() }
    }

    // ---------- Incidents ----------
    private fun showIncidents() {
        val gen = generation; loading("Incidents")
        thread { try {
            val arr = apiGet("incidents").optJSONArray("incidents") ?: JSONArray()
            ui.post { if (gen == generation && tab == "Incidents") renderIncidents(arr) }
        } catch (e: Exception) { ui.post { if (gen == generation) handleError(e) { } } } }
    }
    private fun renderIncidents(arr: JSONArray) {
        val col = column()
        col.addView(tv("Incidents", 24f, TEXT, true))
        col.addView(tv("What Aegis saw and stopped. Newest first.", 14f, MUTED))
        val chips = HorizontalScrollView(this)
        val chipRow = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        listOf("All", "Open", "High and critical").forEach { f ->
            val chip = btn(f, if (incidentFilter == f) ORANGE else CARD2) {
                incidentFilter = f; renderIncidents(arr) }
            chip.textSize = 13f
            chip.layoutParams = LinearLayout.LayoutParams(-2, -2).apply { setMargins(0, dp(10), dp(8), dp(6)) }
            chipRow.addView(chip)
        }
        chips.addView(chipRow); col.addView(chips)
        var shown = 0
        for (i in 0 until arr.length()) {
            val inc = arr.optJSONObject(i) ?: continue
            val sev = inc.optString("sev"); val status = inc.optString("status", "open")
            val ok = when (incidentFilter) {
                "Open" -> status == "open"
                "High and critical" -> sev == "high" || sev == "critical"
                else -> true }
            if (!ok) continue
            shown++
            col.addView(card().apply {
                addView(tv("${sev.uppercase()}  •  ${inc.optString("kind")}  •  $status",
                    12.5f, sevColor(sev), true))
                addView(tv(inc.optString("title"), 16.5f, TEXT, true).apply { setPadding(0, dp(4), 0, 0) })
                val detail = inc.optString("detail")
                if (detail.isNotEmpty()) addView(tv(detail, 14f, MUTED).apply { setPadding(0, dp(4), 0, 0) })
                addView(tv("Seen ${inc.optInt("count", 1)} time${if (inc.optInt("count", 1) == 1) "" else "s"}  •  " +
                    "Last ${inc.optString("last_seen")}  •  First ${inc.optString("first_seen")}",
                    12f, MUTED).apply { setPadding(0, dp(8), 0, 0) })
            })
        }
        if (shown == 0) col.addView(card().apply {
            addView(tv("Nothing here.", 16f, GREEN, true))
            addView(tv("No incidents match this filter. Aegis stays silent when clean.", 14f, MUTED)) })
        show(shell(scroll(col)))
    }

    // ---------- Approvals ----------
    private fun showApprovals() {
        val gen = generation; loading("Approvals")
        thread { try {
            val arr = apiGet("approvals").optJSONArray("approvals") ?: JSONArray()
            ui.post { if (gen == generation && tab == "Approvals") renderApprovals(arr) }
        } catch (e: Exception) { ui.post { if (gen == generation) handleError(e) { } } } }
    }
    private fun approvalEffect(a: JSONObject): String {
        val p = a.optJSONObject("payload") ?: JSONObject()
        return when (a.optString("type")) {
            "block_ip_temp" -> "Block IP ${p.optString("ip")} for ${p.optInt("minutes", 60)} minutes. " +
                "Reason: ${p.optString("reason", "approved block")}."
            "unblock" -> "Remove login locks and IP blocks for: ${p.optString("what", "all")}."
            "quarantine_file" -> "Move this file out of the webroot into quarantine: ${p.optString("path")}. " +
                "The site can no longer run it."
            "restore_file" -> "Restore the quarantined file back to ${p.optString("original")}. " +
                "It becomes reachable by the site again."
            "disable_user" -> "Disable user ID ${p.optInt("user_id")}: remove roles and destroy sessions. " +
                "The owner account can never be disabled this way."
            "restore_user" -> "Restore roles for user ID ${p.optInt("user_id")}."
            "delete_quarantined_user" -> "Permanently delete quarantined spam user ID ${p.optInt("user_id")}. " +
                "This cannot be undone."
            "update_plugin" -> "Update plugin ${p.optString("slug")} on ${p.optString("path")} " +
                "from ${p.optString("from", "current")} to ${p.optString("to", "latest")}. " +
                "A snapshot is taken first and restored automatically if the update fails. " +
                "WooCommerce is refused by Aegis and handled separately."
            "update_core" -> "WordPress core update. Aegis refuses to execute this until an " +
                "off-server backup is proven, so approving records your intent only."
            "toggle_rule" -> "Set the ${ruleLabel(p.optString("rule"))} rule to ${p.optString("mode").uppercase()}."
            "kill_switch" -> "Set Aegis mode to ${p.optString("mode").uppercase()}."
            "accept_baseline" -> "Accept the current custom-code files as the new trusted baseline. " +
                "Future changes will be measured against them."
            "move_backups_outside_webroot" -> "Move the backup folder ${p.optString("dir")} outside the " +
                "public webroot. Nothing is deleted; the original path is recreated empty."
            else -> "Run action ${a.optString("type")} with the exact details below."
        }
    }
    private fun approvalRollback(a: JSONObject): String {
        val stored = a.optString("rollback")
        if (stored.isNotEmpty() && stored != "null") return stored
        return when (a.optString("type")) {
            "block_ip_temp" -> "Unblock in Aegis More, or wait for the block to expire."
            "unblock" -> "Locks rebuild automatically if attacks continue."
            "quarantine_file" -> "Restore via a restore_file approval."
            "restore_file" -> "Quarantine again via a quarantine_file approval."
            "disable_user" -> "Restore via a restore_user approval."
            "restore_user" -> "Disable again via a disable_user approval."
            "delete_quarantined_user" -> "None. Deletion is final; that is why it needed your approval."
            "update_plugin" -> "Plugin snapshot is kept before update and restored automatically on failure."
            "update_core" -> "Not executed by Aegis. Manual core update needs a proven off-server backup first."
            "toggle_rule" -> "Toggle the rule back in More, under Breaker."
            "kill_switch" -> "Set the mode back in More, under Breaker."
            "accept_baseline" -> "Previous baseline stays in audit history; re-run the collector after reverting files."
            "move_backups_outside_webroot" -> "Move the folder back; the original path was recreated empty."
            else -> "See the audit log for before and after values."
        }
    }
    private fun renderApprovals(arr: JSONArray) {
        val col = column()
        col.addView(tv("Approvals", 24f, TEXT, true))
        col.addView(tv("Nothing destructive runs without your tap. Every card shows the exact " +
            "effect and how to roll it back before you decide.", 14f, MUTED))
        val pending = mutableListOf<JSONObject>(); val done = mutableListOf<JSONObject>()
        for (i in 0 until arr.length()) {
            val a = arr.optJSONObject(i) ?: continue
            if (a.optString("status") == "pending") pending.add(a) else done.add(a)
        }
        col.addView(tv("Waiting for you (${pending.size})", 18f, ORANGE, true)
            .apply { setPadding(0, dp(14), 0, dp(2)) })
        if (pending.isEmpty()) col.addView(card().apply {
            addView(tv("All clear.", 16f, GREEN, true))
            addView(tv("No approvals waiting. Aegis handles reversible protection itself and " +
                "queues only destructive or risky work here.", 14f, MUTED)) })
        pending.forEach { a -> col.addView(approvalCard(a, true)) }
        if (done.isNotEmpty()) {
            col.addView(tv("Recent decisions (${done.size})", 18f, TEXT, true)
                .apply { setPadding(0, dp(16), 0, dp(2)) })
            done.take(20).forEach { a -> col.addView(approvalCard(a, false)) }
        }
        show(shell(scroll(col)))
    }
    private fun approvalCard(a: JSONObject, isPending: Boolean): LinearLayout {
        val risk = a.optString("risk", "medium")
        val c = card()
        c.addView(tv("${a.optString("type").replace("_", " ").uppercase()}  •  RISK ${risk.uppercase()}  •  " +
            a.optString("status").uppercase(), 12.5f,
            when (risk) { "high", "critical" -> RED; "medium" -> AMBER; else -> BLUE }, true))
        c.addView(tv("Exact effect", 14f, TEXT, true).apply { setPadding(0, dp(8), 0, 0) })
        c.addView(tv(approvalEffect(a), 14.5f, TEXT))
        val reason = a.optString("reason")
        if (reason.isNotEmpty()) {
            c.addView(tv("Why Aegis asks", 14f, TEXT, true).apply { setPadding(0, dp(8), 0, 0) })
            c.addView(tv(reason, 14f, MUTED))
        }
        c.addView(tv("Rollback", 14f, TEXT, true).apply { setPadding(0, dp(8), 0, 0) })
        c.addView(tv(approvalRollback(a), 14f, MUTED))
        val payload = a.optJSONObject("payload")
        if (payload != null && payload.length() > 0) {
            c.addView(tv("Exact details", 14f, TEXT, true).apply { setPadding(0, dp(8), 0, 0) })
            c.addView(tv(prettyJson(payload), 12.5f, MUTED))
        }
        c.addView(tv("Created ${a.optString("created")}  •  Expires ${a.optString("expires")}",
            12f, MUTED).apply { setPadding(0, dp(8), 0, 0) })
        val result = a.optString("result")
        if (!isPending && result.isNotEmpty() && result != "null")
            c.addView(tv("Result: $result", 13.5f, GREEN).apply { setPadding(0, dp(6), 0, 0) })
        if (isPending) {
            val id = a.optString("id")
            val row = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL
                layoutParams = LinearLayout.LayoutParams(-1, -2).apply { setMargins(0, dp(12), 0, 0) } }
            row.addView(btn("Approve", GREEN) {
                confirm("Approve this exact action?",
                    approvalEffect(a) + "\n\nRollback: " + approvalRollback(a), "Approve and run") {
                    decideApproval(id, true) }
            }.apply { layoutParams = LinearLayout.LayoutParams(0, dp(50), 1f)
                .apply { setMargins(0, 0, dp(6), 0) } })
            row.addView(btn("Reject", RED) {
                confirm("Reject this approval?",
                    "Nothing will run. Aegis keeps protecting as it is now.", "Reject") {
                    decideApproval(id, false) }
            }.apply { layoutParams = LinearLayout.LayoutParams(0, dp(50), 1f)
                .apply { setMargins(dp(6), 0, 0, 0) } })
            c.addView(row)
        }
        return c
    }
    private fun decideApproval(id: String, approve: Boolean) {
        toast(if (approve) "Running approved action..." else "Rejecting...")
        thread { try {
            val r = apiPost(if (approve) "execute_approval" else "reject_approval",
                JSONObject().put("id", id))
            val msg = if (approve) {
                val res = r.optJSONObject("result")
                plain(res?.optString("message") ?: if (r.optBoolean("ok")) "Done." else "Action failed.")
            } else "Rejected. Nothing ran."
            ui.post { toast(msg); showTab("Approvals") }
        } catch (e: Exception) { ui.post { handleError(e) { showTab("Approvals") } } } }
    }

    // ---------- Chat with Aegis ----------
    private fun showChat() {
        val outer = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }
        val col = column()
        col.addView(tv("Chat with Aegis", 24f, TEXT, true))
        col.addView(tv("Grounded in live incidents, approvals and posture. Aegis never invents " +
            "threats and never runs destructive work from chat; that stays in Approvals.", 13.5f, MUTED))
        if (chatLog.isEmpty()) col.addView(card().apply {
            addView(tv("Aegis", 13f, ORANGE, true))
            addView(tv("Ask me what needs your attention, what I blocked, or what an approval " +
                "would do. I answer from the real evidence on the server.", 14.5f, TEXT)) })
        chatLog.forEach { (role, text) ->
            val mine = role == "user"
            val wrap = LinearLayout(this).apply {
                orientation = LinearLayout.HORIZONTAL
                gravity = if (mine) Gravity.END else Gravity.START
                layoutParams = LinearLayout.LayoutParams(-1, -2).apply { setMargins(0, dp(4), 0, dp(4)) } }
            val bubble = LinearLayout(this).apply {
                orientation = LinearLayout.VERTICAL
                background = bg(if (mine) BLUE else CARD, 16)
                setPadding(dp(14), dp(10), dp(14), dp(10))
                layoutParams = LinearLayout.LayoutParams(
                    (resources.displayMetrics.widthPixels * 0.8).toInt(), -2) }
            if (!mine) bubble.addView(tv("Aegis", 12f, ORANGE, true))
            bubble.addView(tv(text, 14.5f, TEXT))
            wrap.addView(bubble); col.addView(wrap)
        }
        val scroller = scroll(col)
        outer.addView(FrameLayout(this).apply {
            layoutParams = LinearLayout.LayoutParams(-1, 0, 1f); addView(scroller) })
        val chips = HorizontalScrollView(this).apply { setBackgroundColor(NAVY) }
        val chipRow = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL
            setPadding(dp(14), dp(4), dp(14), dp(4)) }
        listOf("What needs my attention?", "What did you block recently?",
            "Which approvals are most urgent?", "Is Wordfence still needed?").forEach { q ->
            val chip = btn(q, CARD2) { sendChat(q) }
            chip.textSize = 12.5f
            chip.layoutParams = LinearLayout.LayoutParams(-2, -2).apply { setMargins(0, dp(4), dp(8), dp(4)) }
            chipRow.addView(chip)
        }
        chips.addView(chipRow); outer.addView(chips)
        val composer = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL
            setBackgroundColor(NAVY); setPadding(dp(14), dp(6), dp(14), dp(10)) }
        val input = EditText(this).apply {
            hint = "Ask Aegis..."; setHintTextColor(MUTED); setTextColor(TEXT); textSize = 15.5f
            background = bg(CARD2, 22); setPadding(dp(16), dp(12), dp(16), dp(12))
            setText(chatDraft); setSelection(text.length)
            layoutParams = LinearLayout.LayoutParams(0, -2, 1f) }
        composer.addView(input)
        composer.addView(btn("Send", ORANGE) {
            val msg = input.text.toString().trim()
            if (msg.isNotEmpty()) { chatDraft = ""; sendChat(msg) }
        }.apply { layoutParams = LinearLayout.LayoutParams(-2, dp(50)).apply { setMargins(dp(8), 0, 0, 0) } })
        outer.addView(composer)
        show(shell(outer))
        ui.post { scroller.fullScroll(View.FOCUS_DOWN) }
    }
    private fun sendChat(message: String) {
        chatLog.add("user" to message)
        chatLog.add("model" to "Checking the evidence...")
        showChat()
        thread { try {
            val history = JSONArray()
            chatLog.dropLast(2).takeLast(6).forEach { (role, text) ->
                history.put(JSONObject().put("role", role).put("text", text)) }
            val r = apiPost("chat", JSONObject().put("message", message).put("history", history))
            var reply = plain(r.optString("reply"))
            if (reply.isEmpty()) reply = "Aegis could not answer that just now. Try again in a moment."
            if (r.optBoolean("degraded")) reply += "\n\nNote: brain degraded mode, answer built from deterministic evidence."
            ui.post {
                chatLog[chatLog.lastIndex] = "model" to reply
                if (tab == "Chat") showChat()
            }
        } catch (e: Exception) { ui.post {
            chatLog[chatLog.lastIndex] = "model" to
                "I could not reach the server (${e.message}). Your protection keeps running; try again."
            if (tab == "Chat") showChat()
            if (e.message == "login_required") handleError(e) { }
        } } }
    }

    // ---------- Audit ----------
    private fun showAudit() {
        val gen = generation; loading("Audit")
        thread { try {
            val r = apiGet("audit")
            ui.post { if (gen == generation && tab == "Audit") renderAudit(r) }
        } catch (e: Exception) { ui.post { if (gen == generation) handleError(e) { } } } }
    }
    private fun renderAudit(r: JSONObject) {
        val col = column()
        col.addView(tv("Audit log", 24f, TEXT, true))
        val verify = r.optJSONObject("verify")
        col.addView(card().apply {
            if (verify != null && verify.optBoolean("ok")) {
                addView(tv("Hash chain intact", 16f, GREEN, true))
                addView(tv("${verify.optInt("entries")} entries. Every entry hashes the one before " +
                    "it, so silent edits would break the chain.", 14f, MUTED))
            } else {
                addView(tv("Hash chain BROKEN", 16f, RED, true))
                addView(tv("Broken at entry ${verify?.opt("broken_at_seq")}. Treat this as an incident.",
                    14f, MUTED))
            }
        })
        val entries = r.optJSONArray("entries") ?: JSONArray()
        if (entries.length() == 0) col.addView(card().apply {
            addView(tv("No audit entries yet.", 15f, MUTED)) })
        for (i in 0 until entries.length()) {
            val e = entries.optJSONObject(i) ?: continue
            col.addView(card().apply {
                addView(tv("#${e.optInt("seq")}  •  ${e.optString("event")}", 14.5f, TEXT, true))
                addView(tv(e.optString("ts"), 12f, MUTED))
                val data = e.optJSONObject("data")
                if (data != null && data.length() > 0)
                    addView(tv(prettyJson(data), 12.5f, MUTED).apply { setPadding(0, dp(6), 0, 0) })
            })
        }
        show(shell(scroll(col)))
    }

    // ---------- More: breaker, kill switch, updates, sign out ----------
    private fun autoUpdateOn() = getSharedPreferences("security", Context.MODE_PRIVATE)
        .getBoolean("auto_update", true)
    private fun showMore() {
        val gen = generation; loading("More")
        thread { try {
            val status = apiGet("status").optJSONObject("status") ?: JSONObject()
            statusCache = status
            ui.post { if (gen == generation && tab == "More") renderMore(status) }
        } catch (e: Exception) { ui.post { if (gen == generation) handleError(e) { } } } }
    }
    private fun renderMore(st: JSONObject) {
        val col = column()
        col.addView(tv("More", 24f, TEXT, true))
        addUpdateBanner(col)
        val mode = st.optString("mode", "unknown")
        col.addView(card().apply {
            addView(tv("Kill switch", 18f, TEXT, true))
            addView(tv("Current mode: ${mode.uppercase()}. Active blocks threats. Paused logs only. " +
                "Off makes Aegis inert; Wordfence and the site guard keep running either way.",
                14f, MUTED))
            val row = LinearLayout(this@MainActivity).apply { orientation = LinearLayout.HORIZONTAL
                layoutParams = LinearLayout.LayoutParams(-1, -2).apply { setMargins(0, dp(12), 0, 0) } }
            listOf("active" to GREEN, "paused" to AMBER, "off" to RED).forEach { (m, color) ->
                row.addView(btn(m.replaceFirstChar { it.uppercase() },
                    if (m == mode) color else CARD2) {
                    if (m == mode) toast("Aegis is already ${m}.")
                    else confirm("Set Aegis to ${m.uppercase()}?",
                        when (m) {
                            "active" -> "Aegis will block threats again, using the rule modes below."
                            "paused" -> "Aegis will log only and stop blocking until you turn Active back on."
                            else -> "Aegis will stop protecting. Wordfence and the site guard still run. " +
                                "You can turn Active back on here any time."
                        }, "Set ${m}") { setKillSwitch(m) }
                }.apply { textSize = 13.5f
                    layoutParams = LinearLayout.LayoutParams(0, dp(48), 1f)
                        .apply { setMargins(dp(3), 0, dp(3), 0) } })
            }
            addView(row)
        })
        val rules = st.optJSONObject("rules")
        col.addView(card().apply {
            addView(tv("Breaker: protection rules", 18f, TEXT, true))
            addView(tv("Tap a rule to change it: BLOCK stops the attack, LOG records only, " +
                "OFF disables that rule. Changes apply immediately and are audited.", 14f, MUTED))
            if (rules != null) {
                val keys = rules.keys()
                while (keys.hasNext()) {
                    val rule = keys.next(); val current = rules.optString(rule)
                    val next = when (current) { "block" -> "log"; "log" -> "off"; else -> "block" }
                    addView(btn("${ruleLabel(rule)}: ${current.uppercase()}",
                        when (current) { "block" -> GREEN; "log" -> AMBER; else -> RED }) {
                        confirm("Set ${ruleLabel(rule)} to ${next.uppercase()}?",
                            "Exact effect: the ${ruleLabel(rule)} rule changes from " +
                            "${current.uppercase()} to ${next.uppercase()} immediately. " +
                            "Rollback: tap it again here to cycle back.", "Set ${next}") {
                            toggleRule(rule, next) }
                    }.apply { textSize = 14f
                        layoutParams = LinearLayout.LayoutParams(-1, -2)
                            .apply { setMargins(0, dp(8), 0, 0) } })
                }
            }
        })
        col.addView(card().apply {
            addView(tv("Login locks and blocks", 18f, TEXT, true))
            addView(tv("Active login locks: ${st.optInt("active_locks")}. " +
                "Active IP blocks: ${st.optInt("active_ip_blocks")}. " +
                "Admin accounts are capped per IP, so you are never locked out globally.", 14f, MUTED))
            addView(btn("Unblock everyone", BLUE) {
                confirm("Unblock everyone?",
                    "Exact effect: all Aegis login locks and temporary IP blocks are removed now. " +
                    "Attackers can try again, and locks rebuild automatically if they do.",
                    "Unblock all") { unblockAll() }
            }.apply { layoutParams = LinearLayout.LayoutParams(-1, -2).apply { setMargins(0, dp(12), 0, 0) } })
        })
        col.addView(card().apply {
            addView(tv("App updates", 18f, TEXT, true))
            addView(tv("Aegis v$VERSION_NAME. Automatic updates check your private Store on launch " +
                "and about every 6 hours, download and SHA256-verify new versions, then ask your " +
                "one tap to install. Android does not allow silent installs outside Play.", 14f, MUTED))
            addView(btn(if (autoUpdateOn()) "Automatic updates: ON" else "Automatic updates: OFF",
                if (autoUpdateOn()) GREEN else CARD2) {
                getSharedPreferences("security", Context.MODE_PRIVATE).edit()
                    .putBoolean("auto_update", !autoUpdateOn()).apply()
                renderMore(st)
            }.apply { layoutParams = LinearLayout.LayoutParams(-1, -2).apply { setMargins(0, dp(12), 0, 0) } })
            addView(btn("Check for updates now", BLUE) { toast("Checking your Store..."); showTab("More") }
                .apply { layoutParams = LinearLayout.LayoutParams(-1, -2).apply { setMargins(0, dp(8), 0, 0) } })
        })
        col.addView(card().apply {
            addView(tv("About Aegis", 18f, TEXT, true))
            addView(tv("Active protection for skillzversity.com and the other sites on the account: " +
                "login lockout, spam registration scoring, WAF, upload quarantine, file integrity, " +
                "drift watch, update approvals with snapshot rollback, backup exposure watch and a " +
                "hash-chained audit log. Wordfence stays installed until you approve deletion after " +
                "the replacement proof is complete.", 14f, MUTED))
        })
        col.addView(btn("Sign out", CARD2) {
            confirm("Sign out?", "Your Google session is removed from this phone. " +
                "Aegis protection on the server keeps running.", "Sign out") { signOut() }
        }.apply { layoutParams = LinearLayout.LayoutParams(-1, dp(52)).apply { setMargins(0, dp(12), 0, 0) } })
        show(shell(scroll(col)))
        checkForUpdate(col)
    }
    private fun setKillSwitch(mode: String) {
        thread { try {
            apiPost("kill_switch", JSONObject().put("mode", mode))
            ui.post { toast("Aegis mode set to ${mode.uppercase()}."); showTab("More") }
        } catch (e: Exception) { ui.post { handleError(e) { showTab("More") } } } }
    }
    private fun toggleRule(rule: String, mode: String) {
        thread { try {
            apiPost("toggle_rule", JSONObject().put("rule", rule).put("mode", mode))
            ui.post { toast("${ruleLabel(rule)} set to ${mode.uppercase()}."); showTab("More") }
        } catch (e: Exception) { ui.post { handleError(e) { showTab("More") } } } }
    }
    private fun unblockAll() {
        thread { try {
            val r = apiPost("unblock", JSONObject().put("what", "all"))
            ui.post { toast("Removed ${r.optInt("removed")} lock and block entries."); showTab("More") }
        } catch (e: Exception) { ui.post { handleError(e) { showTab("More") } } } }
    }

    // ---------- Automatic updates via private Store ----------
    private var updateBanner: LinearLayout? = null
    private fun addUpdateBanner(col: LinearLayout) {
        val ready = getSharedPreferences("security", Context.MODE_PRIVATE)
            .getString("update_ready_version", null)
        val banner = card().apply { visibility = View.GONE }
        if (ready != null) {
            banner.visibility = View.VISIBLE
            banner.addView(tv("Update ready v$ready", 16f, ORANGE, true))
            banner.addView(tv("Downloaded and SHA256-verified. One tap installs it.", 14f, MUTED))
            banner.addView(btn("Install update now", ORANGE) { installDownloaded(ready) }
                .apply { layoutParams = LinearLayout.LayoutParams(-1, -2).apply { setMargins(0, dp(10), 0, 0) } })
        }
        updateBanner = banner
        col.addView(banner)
    }
    private fun checkForUpdate(col: LinearLayout) {
        val gen = generation
        thread { try {
            val conn = URL("$BASE/store/api.php?action=latest&app=security&sv_internal=1")
                .openConnection() as HttpURLConnection
            conn.instanceFollowRedirects = false; conn.connectTimeout = 20000; conn.readTimeout = 60000
            conn.setRequestProperty("X-SV-Internal-Check", "1")
            cookie?.let { conn.setRequestProperty("Cookie", it) }
            if (conn.responseCode != 200) return@thread
            val info = JSONObject(String(conn.inputStream.readBytes()))
            if (info.optLong("version_code", -1) <= VERSION_CODE) return@thread
            val version = info.optString("latest_version")
            val notes = plain(info.optString("release_notes"))
            ui.post {
                if (gen != generation) return@post
                val banner = updateBanner ?: return@post
                banner.removeAllViews(); banner.visibility = View.VISIBLE
                banner.addView(tv("Update available v$version", 16f, ORANGE, true))
                if (notes.isNotEmpty()) banner.addView(tv(notes, 13.5f, MUTED))
                banner.addView(tv(if (autoUpdateOn())
                    "Automatic updates ON: downloading and verifying now. Android will ask one tap to install."
                    else "Automatic updates OFF. Tap to download, verify and install.", 13.5f, MUTED))
                banner.addView(btn("Install update now", ORANGE) {
                    downloadAndInstall(version, info.optString("sha256")) }
                    .apply { layoutParams = LinearLayout.LayoutParams(-1, -2)
                        .apply { setMargins(0, dp(10), 0, 0) } })
                if (autoUpdateOn()) downloadUpdateSilently(version, info.optString("sha256"))
            }
        } catch (e: Exception) { } }
    }
    private fun downloadUpdateFile(version: String, expectedSha: String): File? {
        val dir = File(cacheDir, "apks").apply { mkdirs() }
        val out = File(dir, "security-v$version.apk")
        if (!out.exists()) {
            val conn = URL("$BASE/store/download.php?app=security&version=$version")
                .openConnection() as HttpURLConnection
            conn.instanceFollowRedirects = false; conn.connectTimeout = 20000; conn.readTimeout = 120000
            conn.setRequestProperty("X-SV-Internal-Check", "1")
            cookie?.let { conn.setRequestProperty("Cookie", it) }
            if (conn.responseCode != 200) return null
            conn.inputStream.use { i -> out.outputStream().use { i.copyTo(it) } }
        }
        val sha = MessageDigest.getInstance("SHA-256").digest(out.readBytes())
            .joinToString("") { "%02x".format(it) }
        if (expectedSha.isNotEmpty() && sha != expectedSha) { out.delete(); return null }
        return out
    }
    private fun downloadUpdateSilently(version: String, sha: String) {
        thread { try {
            val f = downloadUpdateFile(version, sha)
            if (f != null) {
                getSharedPreferences("security", Context.MODE_PRIVATE).edit()
                    .putString("update_ready_version", version).apply()
                ui.post { toast("Aegis v$version downloaded and verified. Tap Install update.") }
            }
        } catch (e: Exception) { } }
    }
    private fun installDownloaded(version: String) {
        val f = File(cacheDir, "apks/security-v$version.apk")
        if (!f.exists()) { toast("Update file not found. Checking again..."); showTab(tab); return }
        launchInstaller(f)
    }
    private fun downloadAndInstall(version: String, sha: String) {
        if (Build.VERSION.SDK_INT >= 26 && !packageManager.canRequestPackageInstalls()) {
            toast("Allow installs from Aegis once, then tap Install update again.")
            startActivity(Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES,
                Uri.parse("package:$packageName"))); return
        }
        toast("Downloading Aegis v$version...")
        thread { try {
            val f = downloadUpdateFile(version, sha)
            ui.post {
                if (f == null) toast("Download or checksum failed. Nothing installed.")
                else launchInstaller(f)
            }
        } catch (e: Exception) { ui.post { toast("Download error: ${e.message}") } } }
    }
    private fun launchInstaller(f: File) {
        if (Build.VERSION.SDK_INT >= 26 && !packageManager.canRequestPackageInstalls()) {
            toast("Allow installs from Aegis once, then tap Install again.")
            startActivity(Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES,
                Uri.parse("package:$packageName"))); return
        }
        val uri = Uri.parse("content://com.skillzversity.security.apkprovider/${f.name}")
        startActivity(Intent(Intent.ACTION_VIEW).apply {
            setDataAndType(uri, "application/vnd.android.package-archive")
            addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION or Intent.FLAG_ACTIVITY_NEW_TASK) })
    }
}
