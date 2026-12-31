package com.skillzversity.vera
import android.app.*
import android.content.*
import android.database.Cursor
import android.graphics.*
import android.graphics.drawable.GradientDrawable
import android.net.Uri
import android.os.*
import android.provider.Settings
import android.util.Base64
import android.view.Gravity
import android.widget.*
import org.json.JSONObject
import java.io.File
import java.net.HttpURLConnection
import java.net.URL
import java.security.MessageDigest
import java.security.SecureRandom
import kotlin.concurrent.thread

class ApkProvider : ContentProvider() {
 override fun onCreate()=true
 override fun query(u:Uri,p:Array<out String>?,s:String?,a:Array<out String>?,o:String?):Cursor?=null
 override fun getType(u:Uri)="application/vnd.android.package-archive"
 override fun insert(u:Uri,v:ContentValues?)=null
 override fun delete(u:Uri,s:String?,a:Array<out String>?)=0
 override fun update(u:Uri,v:ContentValues?,s:String?,a:Array<out String>?)=0
 override fun openFile(uri:Uri,mode:String):ParcelFileDescriptor{
  val f=File(context!!.cacheDir,"apks/${File(uri.lastPathSegment?:"").name}")
  return ParcelFileDescriptor.open(f,ParcelFileDescriptor.MODE_READ_ONLY)}}

class UpdateReceiver : BroadcastReceiver(){
 override fun onReceive(context:Context,intent:Intent){val pending=goAsync();thread{try{
  val prefs=context.getSharedPreferences("vera",Context.MODE_PRIVATE)
  if(!prefs.getBoolean("auto_update",true))return@thread
  val cookie=prefs.getString("cookie","")?:""; if(cookie.isEmpty())return@thread
  val conn=URL("https://skillzversity.com/store/api.php?action=latest&app=vera&sv_internal=1").openConnection() as HttpURLConnection
  conn.instanceFollowRedirects=false;conn.setRequestProperty("Cookie",cookie);conn.setRequestProperty("X-SV-Internal-Check","1")
  if(conn.responseCode!=200)return@thread
  val info=JSONObject(String(conn.inputStream.readBytes()))
  if(info.optLong("version_code",-1)<=1L)return@thread
  val version=info.optString("latest_version")
  val dir=File(context.cacheDir,"apks").apply{mkdirs()};val out=File(dir,"vera-v$version.apk")
  val dl=URL("https://skillzversity.com/store/download.php?app=vera&version=$version").openConnection() as HttpURLConnection
  dl.instanceFollowRedirects=false;dl.setRequestProperty("Cookie",cookie);dl.setRequestProperty("X-SV-Internal-Check","1")
  if(dl.responseCode!=200)return@thread
  dl.inputStream.use{i->out.outputStream().use{i.copyTo(it)}}
  val sha=MessageDigest.getInstance("SHA-256").digest(out.readBytes()).joinToString(""){"%02x".format(it)}
  if(info.optString("sha256").isNotEmpty()&&sha!=info.optString("sha256")){out.delete();return@thread}
  prefs.edit().putString("update_ready_version",version).apply()
  val nm=context.getSystemService(NotificationManager::class.java)
  nm.createNotificationChannel(NotificationChannel("sv_updates","App updates",NotificationManager.IMPORTANCE_DEFAULT))
  val open=PendingIntent.getActivity(context,61,Intent(context,MainActivity::class.java)
   .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TOP),
   PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
  nm.notify(61,Notification.Builder(context,"sv_updates").setSmallIcon(android.R.drawable.stat_sys_download_done)
   .setContentTitle("Vera update ready v$version").setContentText("Downloaded and verified. Tap, then one tap to install.")
   .setContentIntent(open).setAutoCancel(true).build())
 }catch(e:Exception){}finally{pending.finish()}}}}

fun scheduleUpdateChecks(context:Context){try{
 val am=context.getSystemService(AlarmManager::class.java)
 val pi=PendingIntent.getBroadcast(context,61,Intent(context,UpdateReceiver::class.java),
  PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)
 am.setInexactRepeating(AlarmManager.ELAPSED_REALTIME_WAKEUP,
  SystemClock.elapsedRealtime()+6*3600*1000L,6*3600*1000L,pi)}catch(e:Exception){}}

class MainActivity:Activity(){
 companion object{const val BASE="https://skillzversity.com";const val VERSION_NAME="1.0.0";const val VERSION_CODE=1L
  val NAVY=Color.parseColor("#071D49");val CARD=Color.parseColor("#0D2A63");val BLUE=Color.parseColor("#2E7CF6")
  val ORANGE=Color.parseColor("#F97316");val TEXT=Color.parseColor("#F2F6FC");val MUTED=Color.parseColor("#B9CBE8")}
 private val ui=Handler(Looper.getMainLooper());private lateinit var body:LinearLayout
 private var tab="Gate";private var nonce="";private var statusText="Sign in with Google to load the gate."
 private var chatLog=mutableListOf<Pair<String,String>>()
 override fun onCreate(b:Bundle?){super.onCreate(b);scheduleUpdateChecks(this);build();handleAuth(intent);refresh()}
 override fun onNewIntent(i:Intent){super.onNewIntent(i);handleAuth(i)}
 private fun prefs()=getSharedPreferences("vera",Context.MODE_PRIVATE)
 private fun cookie()=prefs().getString("cookie","")?:""
 private fun dp(v:Int)=(v*resources.displayMetrics.density).toInt()
 private fun tv(t:String,s:Float=15f,c:Int=TEXT,b:Boolean=false)=TextView(this).apply{
  text=t;textSize=s;setTextColor(c);if(b)setTypeface(typeface,Typeface.BOLD);setPadding(0,dp(4),0,dp(4))}
 private fun btn(t:String,fn:()->Unit)=Button(this).apply{text=t;setTextColor(Color.WHITE)
  background=GradientDrawable().apply{setColor(ORANGE);cornerRadius=dp(12).toFloat()};setOnClickListener{fn()}}
 private fun card()=LinearLayout(this).apply{orientation=LinearLayout.VERTICAL;setPadding(dp(16),dp(14),dp(16),dp(14))
  background=GradientDrawable().apply{setColor(CARD);cornerRadius=dp(18).toFloat();setStroke(dp(1),BLUE)}
  layoutParams=LinearLayout.LayoutParams(-1,-2).apply{setMargins(0,dp(8),0,dp(8))}}
 private fun input(h:String)=EditText(this).apply{hint=h;setTextColor(TEXT);setHintTextColor(MUTED)}
 private fun build(){val root=LinearLayout(this).apply{orientation=LinearLayout.VERTICAL;setBackgroundColor(NAVY)}
  val head=LinearLayout(this).apply{orientation=LinearLayout.VERTICAL;setPadding(dp(20),dp(26),dp(20),dp(14))}
  head.addView(tv("Vera",30f,TEXT,true));head.addView(tv("UI/UX Vetting Agent. Every build vetted before live.",14f,MUTED))
  root.addView(head)
  val scroll=ScrollView(this);body=LinearLayout(this).apply{orientation=LinearLayout.VERTICAL;setPadding(dp(16),0,dp(16),dp(16))}
  scroll.addView(body);root.addView(scroll,LinearLayout.LayoutParams(-1,0,1f))
  val nav=LinearLayout(this).apply{orientation=LinearLayout.HORIZONTAL;gravity=Gravity.CENTER}
  for(t in listOf("Gate","Vet","Chat","More")){val b=btn(t){tab=t;show()};b.layoutParams=LinearLayout.LayoutParams(0,-2,1f);nav.addView(b)}
  root.addView(nav);setContentView(root);show()}
 private fun show(){body.removeAllViews();when(tab){
  "Gate"->{val c=card();c.addView(tv("Build gate",20f,TEXT,true));c.addView(tv(statusText,14f,MUTED))
   if(cookie().isEmpty())c.addView(btn("Sign in with Google"){signIn()})
   c.addView(btn("Refresh gate"){refresh()});body.addView(c)}
  "Vet"->{val c=card();c.addView(tv("Vet a build",20f,TEXT,true))
   val id=input("Build id");val url=input("https://skillzversity.com/...")
   val ind=input("Industry: care, data, creative, general");val out=tv("",13f,MUTED)
   c.addView(id);c.addView(url);c.addView(ind)
   c.addView(btn("Register and vet"){vet(id.text.toString(),url.text.toString(),ind.text.toString(),out)})
   c.addView(out);body.addView(c)}
  "Chat"->{val c=card();c.addView(tv("Talk to Vera",20f,TEXT,true))
   for((who,text) in chatLog)c.addView(tv("$who: $text",14f,if(who=="Vera")TEXT else MUTED))
   val msg=input("Ask about a design or defect");c.addView(msg)
   c.addView(btn("Ask Vera"){chat(msg.text.toString())});body.addView(c)}
  else->{val c=card();c.addView(tv("More",20f,TEXT,true))
   c.addView(tv("Vera v$VERSION_NAME. Google sign-in only. Automatic updates on by default, check on launch and about every 6 hours, SHA256 verified, one tap to install. Approval-first: Vera never changes production, spends or sends without Chris approval. Chris can rename her.",14f,MUTED))
   val ready=prefs().getString("update_ready_version","")?:""
   if(ready.isNotEmpty())c.addView(btn("Install update v$ready"){install(ready)})
   c.addView(btn("Check for update"){checkUpdate()})
   c.addView(btn("Open Skillzversity Store"){openStore()});body.addView(c)}}}
 private fun rand():String{val b=ByteArray(32);SecureRandom().nextBytes(b)
  return Base64.encodeToString(b,Base64.URL_SAFE or Base64.NO_WRAP or Base64.NO_PADDING)}
 private fun signIn(){val verifier=rand();val state=rand()
  prefs().edit().putString("verifier",verifier).putString("state",state).apply()
  val challenge=Base64.encodeToString(MessageDigest.getInstance("SHA-256").digest(verifier.toByteArray()),
   Base64.URL_SAFE or Base64.NO_WRAP or Base64.NO_PADDING)
  startActivity(Intent(Intent.ACTION_VIEW,Uri.parse(
   "$BASE/uiux/google-app-login.php?action=start&state=$state&challenge=$challenge")))}
 private fun handleAuth(i:Intent?){val d=i?.data?:return;if(d.scheme!="vera")return
  val code=d.getQueryParameter("code")?:"";val state=d.getQueryParameter("state")?:""
  if(state!=prefs().getString("state","")){toast("Sign-in state mismatch.");return}
  thread{try{val bodyJson=JSONObject().put("code",code).put("verifier",prefs().getString("verifier",""))
   val conn=URL("$BASE/uiux/google-app-login.php?action=exchange").openConnection() as HttpURLConnection
   conn.requestMethod="POST";conn.doOutput=true;conn.setRequestProperty("Content-Type","application/json")
   conn.outputStream.use{it.write(bodyJson.toString().toByteArray())}
   val cookies=conn.headerFields["Set-Cookie"]?.joinToString("; "){it.substringBefore(";")} ?: ""
   val text=String(conn.inputStream.readBytes())
   if(conn.responseCode==200&&cookies.isNotEmpty()){prefs().edit().putString("cookie",cookies).apply()
    ui.post{toast("Signed in with Google.");refresh()}}
   else ui.post{toast("Sign-in failed: $text")}
  }catch(e:Exception){ui.post{toast("Sign-in failed: ${e.message}")}}}}
 private fun api(action:String,payload:JSONObject?=null):JSONObject{
  if(nonce.isEmpty()&&payload!=null){val n=apiRaw("nonce",null);nonce=n.optString("nonce")}
  if(payload!=null)payload.put("nonce",nonce);return apiRaw(action,payload)}
 private fun apiRaw(action:String,payload:JSONObject?):JSONObject{
  val conn=URL("$BASE/uiux/api.php?action=$action&sv_internal=1").openConnection() as HttpURLConnection
  conn.instanceFollowRedirects=false;conn.connectTimeout=20000;conn.readTimeout=120000
  conn.setRequestProperty("Cookie",cookie());conn.setRequestProperty("X-SV-Internal-Check","1")
  if(payload!=null){conn.requestMethod="POST";conn.doOutput=true
   conn.setRequestProperty("Content-Type","application/json")
   conn.outputStream.use{it.write(payload.toString().toByteArray())}}
  val stream=if(conn.responseCode in 200..299)conn.inputStream else conn.errorStream
  return JSONObject(String(stream.readBytes()))}
 private fun refresh(){if(cookie().isEmpty()){show();return};thread{try{
   val r=api("status");val builds=r.optJSONArray("builds")
   val lines=mutableListOf<String>()
   if(builds!=null)for(i in 0 until builds.length()){val b=builds.getJSONObject(i)
    val vet=b.optJSONObject("last_vet")
    lines.add("${b.optString("id")} | ${b.optString("gate_status")} | "+
     (if(vet!=null)"${vet.optString("verdict")} score ${vet.optInt("score")}" else "not vetted"))}
   statusText=if(lines.isEmpty())"No builds registered yet." else lines.joinToString("\n")
   ui.post{show()};checkUpdate()
  }catch(e:Exception){statusText="Gate load failed: ${e.message}";ui.post{show()}}}}
 private fun vet(id:String,url:String,industry:String,out:TextView){
  out.text="Vera is screenshotting phone, desktop and dark...";thread{try{
   api("register",JSONObject().put("id",id).put("name",id).put("url",url)
    .put("industry",if(industry.isBlank())"general" else industry))
   val r=api("vet",JSONObject().put("id",id))
   val checks=r.optJSONArray("checks");val lines=mutableListOf<String>()
   lines.add("${r.optString("verdict")} score ${r.optInt("score")}")
   if(checks!=null)for(i in 0 until checks.length()){val c=checks.getJSONObject(i)
    lines.add("${c.optString("status").uppercase()} ${c.optString("severity")} ${c.optString("label")}: ${c.optString("evidence")} Fix: ${c.optString("proposed_fix")}") }
   ui.post{out.text=lines.joinToString("\n\n");refresh()}
  }catch(e:Exception){ui.post{out.text="Vet failed: ${e.message}"}}}}
 private fun chat(message:String){if(message.isBlank())return;chatLog.add("Chris" to message);show()
  thread{try{val r=api("chat",JSONObject().put("message",message))
   chatLog.add("Vera" to r.optString("reply",r.toString()));ui.post{show()}
  }catch(e:Exception){chatLog.add("Vera" to "Brain unavailable: ${e.message}");ui.post{show()}}}}
 private fun checkUpdate(){thread{try{
   val conn=URL("$BASE/store/api.php?action=latest&app=vera&sv_internal=1").openConnection() as HttpURLConnection
   conn.instanceFollowRedirects=false;conn.setRequestProperty("Cookie",cookie())
   conn.setRequestProperty("X-SV-Internal-Check","1")
   if(conn.responseCode!=200)return@thread
   val info=JSONObject(String(conn.inputStream.readBytes()))
   if(info.optLong("version_code",-1)<=VERSION_CODE)return@thread
   val version=info.optString("latest_version")
   val dir=File(cacheDir,"apks").apply{mkdirs()};val out=File(dir,"vera-v$version.apk")
   val dl=URL("$BASE/store/download.php?app=vera&version=$version").openConnection() as HttpURLConnection
   dl.instanceFollowRedirects=false;dl.setRequestProperty("Cookie",cookie());dl.setRequestProperty("X-SV-Internal-Check","1")
   if(dl.responseCode!=200)return@thread
   dl.inputStream.use{i->out.outputStream().use{i.copyTo(it)}}
   val sha=MessageDigest.getInstance("SHA-256").digest(out.readBytes()).joinToString(""){"%02x".format(it)}
   if(info.optString("sha256").isNotEmpty()&&sha!=info.optString("sha256")){out.delete();return@thread}
   prefs().edit().putString("update_ready_version",version).apply()
   ui.post{toast("Vera update v$version downloaded and verified. Install from More.")}
  }catch(e:Exception){}}}
 private fun install(version:String){val f=File(cacheDir,"apks/vera-v$version.apk")
  if(!f.exists()){toast("Update file not found. Open the Store.");return}
  if(Build.VERSION.SDK_INT>=26&&!packageManager.canRequestPackageInstalls()){
   toast("Allow installs from Vera once, then tap Install again.")
   startActivity(Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES,Uri.parse("package:$packageName")));return}
  val uri=Uri.parse("content://com.skillzversity.vera.apkprovider/${f.name}")
  startActivity(Intent(Intent.ACTION_VIEW).apply{setDataAndType(uri,"application/vnd.android.package-archive")
   addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION or Intent.FLAG_ACTIVITY_NEW_TASK)})}
 private fun openStore(){val launch=packageManager.getLaunchIntentForPackage("com.skillzversity.store")
  if(launch!=null)startActivity(launch) else startActivity(Intent(Intent.ACTION_VIEW,Uri.parse("$BASE/store/")))}
 private fun toast(t:String)=Toast.makeText(this,t,Toast.LENGTH_LONG).show()
}
