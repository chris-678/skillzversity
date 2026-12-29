package com.skillzversity.store

import android.app.Activity
import android.app.AlarmManager
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.*
import android.os.SystemClock
import android.database.Cursor
import android.graphics.*
import android.graphics.drawable.GradientDrawable
import android.net.Uri
import android.os.*
import android.provider.Settings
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

// Skillzversity private App Store, native Android, Google sign-in ONLY.
// No password fields anywhere. Server allowlists izuchrisa@gmail.com admin.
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


// Background auto-update check (every ~6h via inexact alarm, plus on launch).
// Downloads + verifies new APK automatically; Android still requires Chris's
// one-tap install confirmation for sideloaded apps (no silent install possible
// without Play/device-owner). Notification opens the app to the update banner.
class UpdateReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val pending = goAsync()
        thread {
            try {
                val prefs = context.getSharedPreferences("store", Context.MODE_PRIVATE)
                if (!prefs.getBoolean("auto_update", true)) return@thread
                val cookie = loadCookie(context) ?: return@thread
                val conn = URL("https://skillzversity.com/store/api.php?action=latest&app=store&sv_internal=1")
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
                val out = java.io.File(dir, "store-v$version.apk")
                if (!out.exists() || out.length() != info.optLong("size", -1)) {
                    val dl = URL("https://skillzversity.com/store/download.php?app=store&version=$version")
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
                    .setContentTitle("Skillzversity Store update ready v$version")
                    .setContentText("Downloaded and verified. Tap, then one tap to install.")
                    .setContentIntent(open).setAutoCancel(true).build())
            } catch (e: Exception) { } finally { pending.finish() }
        }
    }
    private fun loadCookie(context: Context): String? = try {
        val s = context.getSharedPreferences("store", Context.MODE_PRIVATE)
            .getString("cookie", null) ?: throw Exception("none")
        val (iv, enc) = s.split(":")
        val ks = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }
        val key = (ks.getEntry("store_cookie_key", null) as KeyStore.SecretKeyEntry).secretKey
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
    private var catalog: JSONObject? = null
    private var filter = "All"; private var query = ""
    private val bitmaps = mutableMapOf<String, Bitmap?>()

    private fun secretKey(): SecretKey {
        val ks = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }
        (ks.getEntry("store_cookie_key", null) as? KeyStore.SecretKeyEntry)?.let { return it.secretKey }
        val gen = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, "AndroidKeyStore")
        gen.init(KeyGenParameterSpec.Builder("store_cookie_key",
            KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT)
            .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
            .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE).build())
        return gen.generateKey()
    }
    private fun saveCookie(c: String?) {
        val p = getSharedPreferences("store", Context.MODE_PRIVATE).edit()
        if (c == null) { p.remove("cookie").apply(); return }
        val cipher = Cipher.getInstance("AES/GCM/NoPadding"); cipher.init(Cipher.ENCRYPT_MODE, secretKey())
        p.putString("cookie", Base64.encodeToString(cipher.iv, Base64.NO_WRAP) + ":" +
            Base64.encodeToString(cipher.doFinal(c.toByteArray()), Base64.NO_WRAP)).apply()
    }
    private fun loadCookie(): String? {
        return try {
            val s = getSharedPreferences("store", Context.MODE_PRIVATE).getString("cookie", null) ?: return null
            val (iv, enc) = s.split(":")
            val cipher = Cipher.getInstance("AES/GCM/NoPadding")
            cipher.init(Cipher.DECRYPT_MODE, secretKey(), GCMParameterSpec(128, Base64.decode(iv, Base64.NO_WRAP)))
            String(cipher.doFinal(Base64.decode(enc, Base64.NO_WRAP)))
        } catch (e: Exception) { null }
    }

    private data class Resp(val code: Int, val body: String, val cookies: List<String>, val bytes: ByteArray?)
    private fun http(method: String, path: String, json: JSONObject? = null): Resp {
        val conn = URL(BASE + path).openConnection() as HttpURLConnection
        conn.requestMethod = method; conn.instanceFollowRedirects = false
        conn.connectTimeout = 20000; conn.readTimeout = 120000
        conn.setRequestProperty("User-Agent", "SkillzversityStore/1.0 Android")
        cookie?.let { conn.setRequestProperty("Cookie", it) }
        if (json != null) { conn.doOutput = true; conn.setRequestProperty("Content-Type", "application/json")
            conn.outputStream.use { it.write(json.toString().toByteArray()) } }
        val code = conn.responseCode
        val bytes = (if (code in 200..399) conn.inputStream else conn.errorStream)?.readBytes()
        val sc = conn.headerFields["Set-Cookie"] ?: emptyList(); conn.disconnect()
        return Resp(code, String(bytes ?: ByteArray(0)), sc, bytes)
    }

    private fun dp(v: Int) = (v * resources.displayMetrics.density).toInt()
    private fun bg(c: Int, r: Int = 18) = GradientDrawable().apply { setColor(c); cornerRadius = dp(r).toFloat() }
    private fun tv(t: String, s: Float = 15f, c: Int = TEXT, b: Boolean = false) = TextView(this).apply {
        text = t; textSize = s; setTextColor(c); if (b) typeface = Typeface.DEFAULT_BOLD; setLineSpacing(0f, 1.15f) }
    private fun btn(t: String, c: Int, click: () -> Unit) = Button(this).apply {
        text = t; setTextColor(Color.WHITE); textSize = 15f; typeface = Typeface.DEFAULT_BOLD
        background = bg(c, 14); isAllCaps = false; setPadding(dp(16), dp(10), dp(16), dp(10))
        setOnClickListener { click() } }
    private fun card() = LinearLayout(this).apply {
        orientation = LinearLayout.VERTICAL; background = bg(CARD); setPadding(dp(16), dp(14), dp(16), dp(14))
        layoutParams = LinearLayout.LayoutParams(-1, -2).apply { setMargins(0, dp(6), 0, dp(6)) } }
    private fun column(pad: Int = 18) = LinearLayout(this).apply {
        orientation = LinearLayout.VERTICAL; setPadding(dp(pad), dp(pad), dp(pad), dp(40))
        layoutParams = ViewGroup.LayoutParams(-1, -2) }
    private fun scroll(c: LinearLayout) = ScrollView(this).apply { setBackgroundColor(NAVY); isFillViewport = true; addView(c) }
    private fun toast(m: String) = Toast.makeText(this, m, Toast.LENGTH_LONG).show()
    private fun show(v: View) { root.removeAllViews(); root.addView(v) }

    override fun onCreate(s: Bundle?) {
        super.onCreate(s); root = FrameLayout(this).apply { setBackgroundColor(NAVY) }; setContentView(root)
        cookie = loadCookie()
        scheduleUpdateChecks(this)
        if (!handleAuth(intent)) { if (cookie != null) loadCatalog() else showLogin() }
    }
    override fun onNewIntent(i: Intent) { super.onNewIntent(i); setIntent(i); handleAuth(i) }
    private fun b64url(b: ByteArray) = Base64.encodeToString(b, Base64.URL_SAFE or Base64.NO_WRAP or Base64.NO_PADDING)

    private fun handleAuth(intent: Intent?): Boolean {
        val d = intent?.data ?: return false
        if (d.scheme != "store" || d.host != "auth") return false
        val code = d.getQueryParameter("code") ?: return false
        val state = d.getQueryParameter("state") ?: ""
        val prefs = getSharedPreferences("store", Context.MODE_PRIVATE)
        val saved = prefs.getString("google_state", null); val verifier = prefs.getString("google_verifier", null)
        prefs.edit().remove("google_state").remove("google_verifier").apply(); showLogin()
        if (verifier == null || saved != state) { toast("Google sign-in expired. Tap Continue with Google again."); return true }
        toast("Finishing Google sign-in...")
        thread { try {
            val r = http("POST", "/store/google-app-login.php?action=exchange",
                JSONObject().put("code", code).put("verifier", verifier))
            val pairs = r.cookies.map { it.substringBefore(";") }
                .filter { it.contains("wordpress_logged_in") || it.contains("wordpress_sec") }
            if (r.code != 200 || pairs.isEmpty()) { ui.post { toast("Google sign-in failed. Only izuchrisa@gmail.com can enter.") }; return@thread }
            cookie = pairs.joinToString("; ")
            if (http("GET", "/store/api.php?action=catalog").code == 200) {
                saveCookie(cookie); ui.post { toast("Signed in with Google. Welcome, Chris."); loadCatalog() }
            } else { cookie = null; ui.post { toast("That Google account is not the admin account.") } }
        } catch (e: Exception) { ui.post { toast("Network error finishing Google sign-in.") } } }
        return true
    }
    private fun startGoogle(status: TextView) {
        val rnd = SecureRandom()
        val verifier = b64url(ByteArray(48).also { rnd.nextBytes(it) })
        val state = b64url(ByteArray(32).also { rnd.nextBytes(it) })
        val challenge = b64url(MessageDigest.getInstance("SHA-256").digest(verifier.toByteArray()))
        getSharedPreferences("store", Context.MODE_PRIVATE).edit()
            .putString("google_state", state).putString("google_verifier", verifier).apply()
        status.text = "Opening Google sign-in..."
        startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(
            "$BASE/store/google-app-login.php?action=start&state=" + URLEncoder.encode(state, "UTF-8") +
            "&challenge=" + URLEncoder.encode(challenge, "UTF-8"))))
    }

    private fun showLogin() {
        val col = column(24).apply { gravity = Gravity.CENTER_HORIZONTAL }
        val logo = ImageView(this).apply {
            setImageResource(R.mipmap.ic_launcher); layoutParams = LinearLayout.LayoutParams(dp(132), dp(132))
                .apply { gravity = Gravity.CENTER_HORIZONTAL; setMargins(0, dp(48), 0, dp(18)) } }
        col.addView(logo)
        col.addView(tv("Skillzversity Store", 30f, TEXT, true).apply { gravity = Gravity.CENTER })
        col.addView(tv("Your house. Your apps. Your rules.", 15f, MUTED).apply {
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

    private fun loadCatalog() {
        val col = column(); col.addView(tv("Skillzversity Store", 26f, TEXT, true))
        col.addView(tv("Loading your apps...", 15f, MUTED)); show(scroll(col))
        thread { try {
            val r = http("GET", "/store/api.php?action=catalog")
            if (r.code == 403) { cookie = null; saveCookie(null); ui.post { showLogin() }; return@thread }
            catalog = JSONObject(r.body); ui.post { showHome(); autoDownloadUpdates() }
        } catch (e: Exception) { ui.post { toast("Network error loading store.") } } }
    }
    private fun apps(): List<JSONObject> {
        val arr = catalog?.optJSONArray("apps") ?: JSONArray()
        return (0 until arr.length()).map { arr.getJSONObject(it) }
    }
    private fun latest(app: JSONObject): JSONObject? =
        app.optJSONArray("versions")?.takeIf { it.length() > 0 }?.getJSONObject(0)
    private fun installedCode(pkg: String): Long = try {
        val pi = packageManager.getPackageInfo(pkg, 0)
        if (Build.VERSION.SDK_INT >= 28) pi.longVersionCode else pi.versionCode.toLong()
    } catch (e: Exception) { -1 }
    private fun sizeText(bytes: Long) = if (bytes <= 0) "" else String.format("%.2f MB", bytes / 1048576.0)

    private fun iconView(app: JSONObject, sizeDp: Int): ImageView {
        val iv = ImageView(this).apply { layoutParams = LinearLayout.LayoutParams(dp(sizeDp), dp(sizeDp))
            background = bg(CARD2, 16); scaleType = ImageView.ScaleType.CENTER_CROP; clipToOutline = true }
        val path = app.optString("icon")
        if (path.isEmpty()) { iv.setImageResource(R.mipmap.ic_launcher); return iv }
        bitmaps[path]?.let { iv.setImageBitmap(it); return iv }
        thread { try {
            val r = http("GET", "/store/" + path)
            val bmp = r.bytes?.let { BitmapFactory.decodeByteArray(it, 0, it.size) }
            bitmaps[path] = bmp; ui.post { if (bmp != null) iv.setImageBitmap(bmp) }
        } catch (e: Exception) {} }
        return iv
    }


    private fun autoUpdateOn() = getSharedPreferences("store", Context.MODE_PRIVATE)
        .getBoolean("auto_update", true)
    private fun autoDownloadUpdates() {
        if (!autoUpdateOn()) return
        apps().forEach { app ->
            val l = latest(app) ?: return@forEach
            val inst = installedCode(app.optString("package"))
            if (inst in 0 until l.optLong("code", 0)) {
                val f = java.io.File(cacheDir, "apks/${app.optString("id")}-v${l.optString("version")}.apk")
                if (!f.exists()) thread { try {
                    val conn = URL("$BASE/store/download.php?app=${app.optString("id")}&version=${l.optString("version")}")
                        .openConnection() as HttpURLConnection
                    conn.instanceFollowRedirects = false; conn.connectTimeout = 20000; conn.readTimeout = 120000
                    conn.setRequestProperty("X-SV-Internal-Check", "1")
                    cookie?.let { conn.setRequestProperty("Cookie", it) }
                    if (conn.responseCode == 200) {
                        f.parentFile?.mkdirs()
                        conn.inputStream.use { i -> f.outputStream().use { i.copyTo(it) } }
                        val sha = MessageDigest.getInstance("SHA-256").digest(f.readBytes())
                            .joinToString("") { "%02x".format(it) }
                        if (l.optString("sha256").isNotEmpty() && sha != l.optString("sha256")) f.delete()
                        else ui.post { toast("${app.optString("name")} v${l.optString("version")} downloaded. Tap Update to install.") }
                    }
                } catch (e: Exception) {} }
            }
        }
    }
    private fun showHome() {
        val col = column()
        // Hero
        val hero = card().apply { background = GradientDrawable(GradientDrawable.Orientation.TL_BR,
            intArrayOf(Color.parseColor("#0B2A52"), Color.parseColor("#071426"), Color.parseColor("#3A1D05")))
            .apply { cornerRadius = dp(22).toFloat() } }
        hero.addView(tv("SKILLZVERSITY", 12f, ORANGE, true))
        hero.addView(tv("Your private App Store", 28f, TEXT, true))
        hero.addView(tv("Your house. Your apps. Your rules.", 15f, MUTED))
        val live = apps().count { it.optString("status") == "live" }
        val updates = apps().count { a -> val l = latest(a); l != null &&
            installedCode(a.optString("package")) in 0 until l.optLong("code", 0) }
        hero.addView(tv("$live live apps  •  ${apps().size} listings  •  $updates update${if (updates == 1) "" else "s"} waiting",
            14f, GREEN, true).apply { setPadding(0, dp(10), 0, 0) })
        col.addView(hero)
        if (updates > 0) col.addView(card().apply {
            addView(tv("Update available", 16f, ORANGE, true))
            addView(tv("A newer version is ready below. Tap Update and Android will install it.", 14f, MUTED)) })
        val search = EditText(this).apply {
            hint = "Search your apps"; setHintTextColor(MUTED); setTextColor(TEXT); textSize = 16f
            background = bg(CARD2, 14); setPadding(dp(16), dp(12), dp(16), dp(12)); setText(query)
            layoutParams = LinearLayout.LayoutParams(-1, -2).apply { setMargins(0, dp(10), 0, dp(4)) }
            addTextChangedListener(object : TextWatcher {
                override fun afterTextChanged(s: Editable?) { query = s.toString(); renderList(col) }
                override fun beforeTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) {}
                override fun onTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) {} }) }
        col.addView(search)
        val chips = HorizontalScrollView(this); val chipRow = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        listOf("All", "Live", "Coming soon", "Agents", "Education").forEach { f ->
            val chip = btn(f, if (filter == f) ORANGE else CARD2) { filter = f; showHome() }
            chip.layoutParams = LinearLayout.LayoutParams(-2, -2).apply { setMargins(0, dp(6), dp(8), dp(6)) }
            chipRow.addView(chip) }
        chips.addView(chipRow); col.addView(chips)
        renderList(col)
        col.addView(btn(if (autoUpdateOn()) "Automatic updates: ON" else "Automatic updates: OFF",
            if (autoUpdateOn()) GREEN else CARD2) {
            val p = getSharedPreferences("store", Context.MODE_PRIVATE)
            p.edit().putBoolean("auto_update", !autoUpdateOn()).apply(); showHome() }
            .apply { layoutParams = LinearLayout.LayoutParams(-1, -2).apply { setMargins(0, dp(14), 0, dp(8)) } })
        col.addView(tv("Automatic: checks your Store, downloads and verifies new versions. Android asks one tap to install each update.", 12f, MUTED))
        col.addView(btn("Check for updates", BLUE) { toast("Checking..."); loadCatalog() }
            .apply { layoutParams = LinearLayout.LayoutParams(-1, -2).apply { setMargins(0, dp(14), 0, dp(8)) } })
        col.addView(btn("Sign out", CARD2) { cookie = null; saveCookie(null); catalog = null; showLogin() }
            .apply { layoutParams = LinearLayout.LayoutParams(-1, -2) })
        show(scroll(col))
    }
    private var listStart = -1
    private fun renderList(col: LinearLayout) {
        if (listStart >= 0 && listStart < col.childCount) col.removeViews(listStart, col.childCount - listStart)
        listStart = col.childCount
        val shown = apps().filter { a ->
            val fOk = when (filter) { "All" -> true; "Live" -> a.optString("status") == "live"
                "Coming soon" -> a.optString("status") != "live"; else -> a.optString("category") == filter }
            val qOk = query.isBlank() || (a.optString("name") + a.optString("subtitle"))
                .contains(query, ignoreCase = true)
            fOk && qOk }
        if (shown.isEmpty()) col.addView(tv("No apps match.", 15f, MUTED).apply { setPadding(0, dp(16), 0, 0) })
        shown.forEach { app -> col.addView(appCard(app)) }
    }
    private fun actionLabel(app: JSONObject): Pair<String, Int> {
        val l = latest(app) ?: return "Coming soon" to CARD2
        val inst = installedCode(app.optString("package"))
        return when { inst < 0 -> "Install" to ORANGE
            inst < l.optLong("code", 0) -> "Update" to ORANGE
            else -> "Open" to GREEN }
    }
    private fun appCard(app: JSONObject): LinearLayout {
        val c = card(); val row = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
        row.addView(iconView(app, 64))
        val mid = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL
            layoutParams = LinearLayout.LayoutParams(0, -2, 1f).apply { setMargins(dp(14), 0, dp(10), 0) } }
        mid.addView(tv(app.optString("name"), 18f, TEXT, true))
        mid.addView(tv(app.optString("subtitle"), 13f, MUTED))
        val l = latest(app)
        mid.addView(tv(if (l != null) "v${l.optString("version")}  •  ${sizeText(l.optLong("size"))}  •  ${l.optString("date")}"
            else "Coming soon, not installable yet", 12f, if (l != null) GREEN else ORANGE, true))
        row.addView(mid)
        val (label, color) = actionLabel(app)
        row.addView(btn(label, color) { primaryAction(app) })
        c.addView(row); c.setOnClickListener { showDetail(app) }
        return c
    }
    private fun primaryAction(app: JSONObject) {
        val l = latest(app) ?: run { toast("${app.optString("name")} is coming soon."); return }
        val inst = installedCode(app.optString("package"))
        if (inst >= l.optLong("code", 0) && inst >= 0) {
            val launch = packageManager.getLaunchIntentForPackage(app.optString("package"))
            if (launch != null) startActivity(launch) else toast("Already up to date.")
        } else downloadAndInstall(app, l)
    }
    private fun downloadAndInstall(app: JSONObject, version: JSONObject) {
        if (Build.VERSION.SDK_INT >= 26 && !packageManager.canRequestPackageInstalls()) {
            toast("Allow installs from Skillzversity Store once, then tap Install again.")
            startActivity(Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES,
                Uri.parse("package:$packageName"))); return
        }
        val col = column(); col.addView(tv("Downloading ${app.optString("name")}", 24f, TEXT, true))
        val status = tv("v${version.optString("version")}  •  ${sizeText(version.optLong("size"))}", 15f, MUTED)
        val bar = ProgressBar(this, null, android.R.attr.progressBarStyleHorizontal).apply {
            max = 100; layoutParams = LinearLayout.LayoutParams(-1, dp(18)).apply { setMargins(0, dp(18), 0, dp(10)) } }
        col.addView(status); col.addView(bar); show(scroll(col))
        thread { try {
            val conn = URL("$BASE/store/download.php?app=${app.optString("id")}&version=${version.optString("version")}")
                .openConnection() as HttpURLConnection
            conn.instanceFollowRedirects = false; conn.connectTimeout = 20000; conn.readTimeout = 120000
            cookie?.let { conn.setRequestProperty("Cookie", it) }
            if (conn.responseCode != 200) { ui.post { toast("Download blocked (${conn.responseCode}). Sign in again."); showHome() }; return@thread }
            val dir = File(cacheDir, "apks").apply { mkdirs() }
            val name = "${app.optString("id")}-v${version.optString("version")}.apk"
            val out = File(dir, name); val total = conn.contentLengthLong.coerceAtLeast(1)
            conn.inputStream.use { input -> out.outputStream().use { o ->
                val buf = ByteArray(16384); var done = 0L; var n: Int
                while (input.read(buf).also { n = it } > 0) { o.write(buf, 0, n); done += n
                    val pct = (done * 100 / total).toInt(); ui.post { bar.progress = pct; status.text = "Downloading... $pct%" } }
            } }
            val sha = MessageDigest.getInstance("SHA-256").digest(out.readBytes())
                .joinToString("") { "%02x".format(it) }
            val expected = version.optString("sha256")
            if (expected.isNotEmpty() && sha != expected) {
                ui.post { toast("Download failed checksum. Nothing installed."); showHome() }; return@thread }
            ui.post {
                status.text = "Verified. Opening Android installer..."
                val uri = Uri.parse("content://com.skillzversity.store.apkprovider/$name")
                val intent = Intent(Intent.ACTION_VIEW).apply {
                    setDataAndType(uri, "application/vnd.android.package-archive")
                    addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION or Intent.FLAG_ACTIVITY_NEW_TASK) }
                startActivity(intent)
                col.addView(btn("Back to Store", BLUE) { loadCatalog() })
            }
        } catch (e: Exception) { ui.post { toast("Download error: ${e.message}"); showHome() } } }
    }

    private fun showDetail(app: JSONObject) {
        val col = column()
        col.addView(btn("‹ Back", CARD2) { showHome() })
        val head = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; setPadding(0, dp(14), 0, dp(6)) }
        head.addView(iconView(app, 84))
        val mid = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL
            layoutParams = LinearLayout.LayoutParams(0, -2, 1f).apply { setMargins(dp(16), 0, 0, 0) } }
        mid.addView(tv(app.optString("name"), 26f, TEXT, true))
        mid.addView(tv(app.optString("subtitle"), 14f, MUTED))
        mid.addView(tv("${app.optString("developer")}  •  ${app.optString("category")}", 12f, MUTED))
        head.addView(mid); col.addView(head)
        val (label, color) = actionLabel(app)
        col.addView(btn(label, color) { primaryAction(app) }
            .apply { layoutParams = LinearLayout.LayoutParams(-1, dp(54)).apply { setMargins(0, dp(10), 0, dp(10)) } })
        val shots = app.optJSONArray("screenshots")
        if (shots != null && shots.length() > 0) {
            val hs = HorizontalScrollView(this); val row = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL }
            for (i in 0 until shots.length()) {
                val fake = JSONObject().put("icon", shots.optString(i))
                row.addView(iconView(fake, 150).apply {
                    (layoutParams as LinearLayout.LayoutParams).apply { width = dp(110); height = dp(200); setMargins(0, 0, dp(10), 0) } }) }
            hs.addView(row); col.addView(hs)
        }
        col.addView(card().apply { addView(tv("About", 17f, TEXT, true)); addView(tv(app.optString("description"), 14f, MUTED)) })
        val feats = app.optJSONArray("features")
        if (feats != null && feats.length() > 0) col.addView(card().apply {
            addView(tv("Features", 17f, TEXT, true))
            for (i in 0 until feats.length()) addView(tv("•  " + feats.optString(i), 14f, MUTED)) })
        col.addView(tv("Version history", 19f, TEXT, true).apply { setPadding(0, dp(14), 0, dp(4)) })
        val versions = app.optJSONArray("versions")
        if (versions == null || versions.length() == 0) col.addView(tv("No versions yet. Coming soon.", 14f, MUTED))
        else for (i in 0 until versions.length()) {
            val v = versions.getJSONObject(i)
            col.addView(card().apply {
                addView(tv("v${v.optString("version")}  •  ${v.optString("date")}  •  ${sizeText(v.optLong("size"))}", 15f, TEXT, true))
                addView(tv(v.optString("notes"), 13f, MUTED))
                addView(btn(if (i == 0) "Install / Update" else "Install this version", if (i == 0) ORANGE else CARD2) {
                    downloadAndInstall(app, v) }
                    .apply { layoutParams = LinearLayout.LayoutParams(-1, -2).apply { setMargins(0, dp(8), 0, 0) } }) })
        }
        show(scroll(col))
    }
}
