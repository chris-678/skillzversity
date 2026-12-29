<?php
// Eden v2: one mentor for all students, personalized per student. Pilot-gated.
// Isolated in /eden/. Feature flag + rollback: /home/elajremo/eden/config.json
require_once dirname(__DIR__)."/wp-load.php";
require_once __DIR__."/eden-core.php";
header("Content-Type: application/json");
header("X-Robots-Tag: noindex, nofollow");
header("Cache-Control: private, no-store");
global $wpdb;
$action=$_GET["action"]??"status";
$cfgfile="/home/elajremo/eden/config.json";
$cfg=file_exists($cfgfile)?(json_decode(file_get_contents($cfgfile),true)?:[]):[];
$enabled=$cfg["enabled"]??true; $pilot_only=$cfg["pilot_only"]??true;
function eden_out($d,$code=200){http_response_code($code);echo json_encode($d);exit;}
function eden_tables(){global $wpdb;return [
 "memory"=>$wpdb->prefix."sv_eden_memory","attempts"=>$wpdb->prefix."sv_eden_attempts",
 "reminders"=>$wpdb->prefix."sv_eden_reminders","handoffs"=>$wpdb->prefix."sv_eden_handoffs"];}
function eden_install(){
 global $wpdb;$t=eden_tables();$cs=$wpdb->get_charset_collate();
 require_once ABSPATH."wp-admin/includes/upgrade.php";
 dbDelta("CREATE TABLE {$t['memory']} (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id BIGINT UNSIGNED NOT NULL,kind VARCHAR(32) NOT NULL,body TEXT NULL,updated_at DATETIME NOT NULL,UNIQUE KEY user_kind (user_id,kind)) $cs;");
 dbDelta("CREATE TABLE {$t['attempts']} (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id BIGINT UNSIGNED NOT NULL,skill VARCHAR(120) NOT NULL,task_id VARCHAR(80) NOT NULL,answer TEXT NULL,correct TINYINT NOT NULL DEFAULT 0,assistance VARCHAR(32) NOT NULL DEFAULT 'independent',state VARCHAR(32) NOT NULL DEFAULT 'practising',created_at DATETIME NOT NULL,KEY user_skill (user_id,skill)) $cs;");
 dbDelta("CREATE TABLE {$t['reminders']} (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id BIGINT UNSIGNED NOT NULL,skill VARCHAR(120) NOT NULL,due_at DATETIME NOT NULL,status VARCHAR(32) NOT NULL DEFAULT 'scheduled',idem VARCHAR(80) NOT NULL,created_at DATETIME NOT NULL,UNIQUE KEY idem_key (idem),KEY user_due (user_id,due_at)) $cs;");
 dbDelta("CREATE TABLE {$t['handoffs']} (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id BIGINT UNSIGNED NOT NULL,kind VARCHAR(32) NOT NULL,summary TEXT NULL,status VARCHAR(32) NOT NULL DEFAULT 'queued_for_review',idem VARCHAR(80) NOT NULL,created_at DATETIME NOT NULL,UNIQUE KEY idem_key (idem)) $cs;");
}
$uid=get_current_user_id();
$is_admin=current_user_can("manage_options");
$is_pilot=$uid && get_user_meta($uid,"sv_eden_pilot",true)==="1";
if($action==="sample"){ // guest sample, no learner records
 eden_out(["ok"=>true,"sample"=>true,"label"=>"Sample only, no learner records accessed",
  "reply"=>eden_guardrail("I averaged the two teams accuracy rates, 80% and 100%, and got 90%. Why did the manager reject it?")]);
}
if(!$enabled) eden_out(["ok"=>false,"error"=>"eden_paused","message"=>"Eden is paused by the feature flag. Courses, login, checkout and progress are unaffected."],503);
if(!is_user_logged_in()) eden_out(["error"=>"login_required"],403);
if($pilot_only && !$is_admin && !$is_pilot) eden_out(["error"=>"pilot_only","message"=>"Eden is in opt-in pilot. Students get Eden after Chris approves expansion."],403);
if($_SERVER["REQUEST_METHOD"]==="POST"){
 $nonce=$_SERVER["HTTP_X_WP_NONCE"]??"";
 if(!wp_verify_nonce($nonce,"sv_eden")) eden_out(["error"=>"bad_nonce"],403);
}
$in=json_decode(file_get_contents("php://input"),true)?:[];
$t=eden_tables();
function eden_memory_get($uid){
 global $wpdb;$t=eden_tables();$rows=$wpdb->get_results($wpdb->prepare("SELECT kind,body FROM {$t['memory']} WHERE user_id=%d",$uid),ARRAY_A);
 $out=["goal"=>"","plan"=>null,"notes"=>"","preferences"=>"","memory_off"=>false];
 foreach($rows?:[] as $r){ if($r["kind"]==="plan")$out["plan"]=json_decode($r["body"],true);
   elseif($r["kind"]==="memory_off")$out["memory_off"]=$r["body"]==="1";
   elseif(array_key_exists($r["kind"],$out))$out[$r["kind"]]=$r["body"]; }
 return $out;
}
function eden_memory_set($uid,$kind,$body){
 global $wpdb;$t=eden_tables();
 $wpdb->replace($t["memory"],["user_id"=>$uid,"kind"=>$kind,"body"=>$body,"updated_at"=>current_time("mysql")]);
}
function eden_courses(){
 global $wpdb;$rows=$wpdb->get_results("SELECT p.ID,p.post_title,p.post_name FROM {$wpdb->posts} p WHERE p.post_type='sv_course' AND p.post_status='publish' ORDER BY p.post_title",ARRAY_A);$out=[];
 foreach($rows?:[] as $r){$lessons=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} pm ON pm.post_id=p.ID AND pm.meta_key='_sv_course_id' AND pm.meta_value=%d WHERE p.post_type='sv_lesson' AND p.post_status='publish'",(int)$r["ID"]));
  $out[]=["id"=>(int)$r["ID"],"title"=>html_entity_decode($r["post_title"],ENT_QUOTES),"slug"=>$r["post_name"],"lessons"=>$lessons,"url"=>"https://skillzversity.com/courses/".$r["post_name"]."/"];}
 return $out;
}
function eden_progress($uid){
 global $wpdb;$rows=$wpdb->get_results($wpdb->prepare(
  "SELECT e.course_id,e.status,c.post_title FROM {$wpdb->prefix}sv_enrollments e JOIN {$wpdb->posts} c ON c.ID=e.course_id WHERE e.user_id=%d",$uid),ARRAY_A);$out=[];
 foreach($rows?:[] as $r){$cid=(int)$r["course_id"];
  $total=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} pm ON pm.post_id=p.ID AND pm.meta_key='_sv_course_id' AND pm.meta_value=%d WHERE p.post_type='sv_lesson' AND p.post_status='publish'",$cid));
  $done=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}sv_progress WHERE user_id=%d AND course_id=%d AND item_type='lesson' AND status='completed'",$uid,$cid));
  $lessons=$wpdb->get_results($wpdb->prepare("SELECT p.post_title FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} pm ON pm.post_id=p.ID AND pm.meta_key='_sv_course_id' AND pm.meta_value=%d WHERE p.post_type='sv_lesson' AND p.post_status='publish' ORDER BY p.menu_order,p.ID",$cid),ARRAY_A);
  $out[]=["course_id"=>$cid,"title"=>html_entity_decode($r["post_title"],ENT_QUOTES),"enrolment"=>$r["status"],
   "completed_lessons"=>$done,"total_lessons"=>$total,
   "next_lesson"=>isset($lessons[$done])?html_entity_decode($lessons[$done]["post_title"],ENT_QUOTES):null];}
 return $out;
}
function eden_skills($uid){
 global $wpdb;$t=eden_tables();
 $rows=$wpdb->get_results($wpdb->prepare("SELECT skill,state,correct,assistance,task_id,created_at FROM {$t['attempts']} WHERE user_id=%d ORDER BY id DESC",$uid),ARRAY_A);
 $by=[];foreach($rows?:[] as $r){if(!isset($by[$r["skill"]]))$by[$r["skill"]]=$r;}
 $known=["Weighted averages","SQL join grain","Mobile design hierarchy"];
 foreach($known as $k) if(!isset($by[$k])) $by[$k]=["skill"=>$k,"state"=>"unchecked","correct"=>null,"assistance"=>null,"task_id"=>null,"created_at"=>null];
 return array_values($by);
}
if($action==="install" && $is_admin){eden_install();eden_out(["ok"=>true,"installed"=>array_values($t)]);}
if($action==="status"){
 $courses=eden_courses();$prog=eden_progress($uid);$mem=eden_memory_get($uid);
 $attempts=$wpdb->get_results($wpdb->prepare("SELECT skill,state,correct,created_at FROM {$t['attempts']} WHERE user_id=%d ORDER BY id DESC LIMIT 50",$uid),ARRAY_A)?:[];
 $due=$wpdb->get_results($wpdb->prepare("SELECT id,skill,due_at FROM {$t['reminders']} WHERE user_id=%d AND status='scheduled' AND due_at<=%s ORDER BY due_at",$uid,current_time("mysql")),ARRAY_A)?:[];
 eden_out(["ok"=>true,"mentor"=>"Eden","role"=>"Skillzversity AI Mentor","email"=>"eden@skillzversity.com",
  "mode"=>$is_admin?"admin_preview":($is_pilot?"pilot":"open"),"feature_flag"=>["enabled"=>true,"pilot_only"=>(bool)$pilot_only],
  "courses_known"=>count($courses),"lessons_known"=>array_sum(array_column($courses,"lessons")),"courses"=>$courses,
  "progress"=>$prog,"memory"=>$mem,"skills"=>eden_skills($uid),
  "plan"=>$mem["plan"]?:["near_term_goal"=>$mem["goal"]?:"Choose one near-term goal","next_task"=>($prog[0]["next_lesson"]??"Try one short practice task"),
    "estimated_minutes"=>10,"finish_condition"=>"You can explain the result in your own words"],
  "weekly_recap"=>eden_weekly_recap($attempts,$mem["plan"]),
  "followups_due"=>$due,"simulations"=>eden_simulations(),
  "practice_tasks"=>array_map(function($id,$x){return ["id"=>$id,"skill"=>$x["skill"],"prompt"=>$x["prompt"]];},array_keys(eden_tasks()),eden_tasks()),
  "journey"=>[
   ["stage"=>"Learn","url"=>"https://skillzversity.com/courses/"],
   ["stage"=>"Resume","url"=>"https://skillzversity.com/tools/resume-builder/"],
   ["stage"=>"Portfolio","url"=>"https://skillzversity.com/tools/portfolio-builder/"],
   ["stage"=>"Job search","url"=>"https://skillzversity.com/tools/job-tracker/"],
   ["stage"=>"Interview prep","url"=>"https://skillzversity.com/tools/interview-studio/"]]]);
}
if($action==="memory_save"){
 $mem=eden_memory_get($uid);
 if(isset($in["memory_off"])) eden_memory_set($uid,"memory_off",$in["memory_off"]?"1":"0");
 if(!$mem["memory_off"] || empty($in["memory_off"])){
  foreach(["goal","notes","preferences"] as $k) if(isset($in[$k])) eden_memory_set($uid,$k,substr(sanitize_textarea_field($in[$k]),0,2000));
  if(isset($in["plan"])&&is_array($in["plan"])) eden_memory_set($uid,"plan",json_encode([
    "near_term_goal"=>substr(sanitize_text_field($in["plan"]["near_term_goal"]??""),0,300),
    "next_task"=>substr(sanitize_text_field($in["plan"]["next_task"]??""),0,300),
    "estimated_minutes"=>max(1,min(240,(int)($in["plan"]["estimated_minutes"]??10))),
    "finish_condition"=>substr(sanitize_text_field($in["plan"]["finish_condition"]??""),0,300)]));
 }
 eden_out(["ok"=>true,"memory"=>eden_memory_get($uid),"note"=>"Formal course records unchanged."]);
}
if($action==="memory_delete"){
 $kind=sanitize_key($in["kind"]??"notes");
 if(!in_array($kind,["goal","notes","preferences","plan"],true)) eden_out(["error"=>"bad_kind"],400);
 $wpdb->delete($t["memory"],["user_id"=>$uid,"kind"=>$kind]);
 eden_out(["ok"=>true,"deleted"=>$kind,"memory"=>eden_memory_get($uid)]);
}
if($action==="attempt"){
 $task=sanitize_key($in["task_id"]??"");$ans=substr((string)($in["answer"]??""),0,4000);
 $assist=sanitize_key($in["assistance"]??"independent");
 $r=eden_check_attempt($task,$ans,$assist); if(!$r["ok"]) eden_out($r,400);
 $prev=$wpdb->get_row($wpdb->prepare("SELECT state,created_at FROM {$t['attempts']} WHERE user_id=%d AND skill=%s AND correct=1 AND assistance='independent' ORDER BY id DESC LIMIT 1",$uid,$r["skill"]),ARRAY_A);
 $delayed=$prev && (time()-strtotime($prev["created_at"])>86400);
 $state=eden_next_state($prev["state"]??null,$r["correct"],$r["assistance"]!=="independent",$delayed);
 $wpdb->insert($t["attempts"],["user_id"=>$uid,"skill"=>$r["skill"],"task_id"=>$task,"answer"=>$ans,
   "correct"=>$r["correct"]?1:0,"assistance"=>$r["assistance"],"state"=>$state,"created_at"=>current_time("mysql")]);
 if($r["correct"]&&$r["assistance"]==="independent"){
   $due=date("Y-m-d H:i:s",time()+3*86400);
   $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$t['reminders']} (user_id,skill,due_at,status,idem,created_at) VALUES (%d,%s,%s,'scheduled',%s,%s)",
     $uid,$r["skill"],$due,hash("sha256",$uid.$r["skill"].date("Y-m-d")),current_time("mysql")));
 }
 eden_out(["ok"=>true,"correct"=>$r["correct"],"state"=>$state,"assistance"=>$r["assistance"],"feedback"=>$r["feedback"],"skills"=>eden_skills($uid)]);
}
if($action==="reminder"){
 $op=sanitize_key($in["op"]??"create");
 if($op==="cancel"){ $wpdb->update($t["reminders"],["status"=>"cancelled"],["id"=>(int)($in["id"]??0),"user_id"=>$uid]);
   eden_out(["ok"=>true,"cancelled"=>(int)($in["id"]??0),"note"=>"No message will be sent for a cancelled reminder."]); }
 $skill=substr(sanitize_text_field($in["skill"]??"Practice"),0,120);$days=max(1,min(30,(int)($in["days"]??3)));
 $idem=hash("sha256",$uid.$skill.date("Y-m-d").($in["idem"]??""));
 $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$t['reminders']} (user_id,skill,due_at,status,idem,created_at) VALUES (%d,%s,%s,'scheduled',%s,%s)",
   $uid,$skill,date("Y-m-d H:i:s",time()+$days*86400),$idem,current_time("mysql")));
 eden_out(["ok"=>true,"scheduled"=>true,"due_in_days"=>$days,"channel"=>"in_app","note"=>"In-app next task by default. External messages only with opt-in and delivery evidence."]);
}
if($action==="handoff_preview"){
 $kind=sanitize_key($in["kind"]??"instructor");
 $summary=substr(sanitize_textarea_field($in["summary"]??""),0,1500);
 $tools=["instructor"=>"Instructor review","interview"=>"Interview Studio","portfolio"=>"Portfolio Builder","resume"=>"Resume Builder","jobs"=>"Job Tracker"];
 if(!isset($tools[$kind])) eden_out(["error"=>"bad_kind"],400);
 eden_out(["ok"=>true,"preview"=>["to"=>$tools[$kind],"summary"=>$summary,
   "shared"=>"Only this summary, after your confirm. Private chat is not shared.",
   "not_shared"=>"Full conversation, other courses, formal records"]]);
}
if($action==="handoff_confirm"){
 $kind=sanitize_key($in["kind"]??"instructor");$summary=substr(sanitize_textarea_field($in["summary"]??""),0,1500);
 if(empty($in["confirm"])) eden_out(["ok"=>false,"error"=>"confirm_required","note"=>"Nothing transferred without confirm."],400);
 $idem=hash("sha256",$uid.$kind.$summary.date("Y-m-d"));
 $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$t['handoffs']} (user_id,kind,summary,status,idem,created_at) VALUES (%d,%s,%s,'queued_for_review',%s,%s)",
   $uid,$kind,$summary,$idem,current_time("mysql")));
 $urls=["interview"=>"https://skillzversity.com/tools/interview-studio/","portfolio"=>"https://skillzversity.com/tools/portfolio-builder/",
   "resume"=>"https://skillzversity.com/tools/resume-builder/","jobs"=>"https://skillzversity.com/tools/job-tracker/","instructor"=>null];
 eden_out(["ok"=>true,"status"=>"queued_for_review","url"=>$urls[$kind]??null,
   "note"=>$kind==="instructor"?"Queued for instructor review. Not claimed sent until a human picks it up.":"Summary saved for the tool. Nothing published or submitted on your behalf."]);
}
if($action==="project_feedback"||$action==="chat"){
 $msg=trim((string)($in["message"]??$in["excerpt"]??""));$hist=is_array($in["history"]??null)?$in["history"]:[];
 $mode=sanitize_key($in["mode"]??"");
 if($msg==="") eden_out(["error"=>"Say something to Eden first."],400);
 if($action==="chat"){ $g=eden_guardrail($msg,$hist); if($g) eden_out(["reply"=>$g,"guardrail"=>true]); }
 $keyfile="/home/elajremo/sales-agent/.gemini_key";
 $mem=eden_memory_get($uid);$courses=eden_courses();$prog=eden_progress($uid);
 $words=array_values(array_filter(preg_split('/[^a-z0-9]+/i',strtolower($msg)),function($w){return strlen($w)>3;}));$found=[];
 foreach(array_slice($words,0,4) as $w){$like="%".$wpdb->esc_like($w)."%";
  $rows=$wpdb->get_results($wpdb->prepare("SELECT p.post_title lesson,c.post_title course FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} pm ON pm.post_id=p.ID AND pm.meta_key='_sv_course_id' JOIN {$wpdb->posts} c ON c.ID=pm.meta_value AND c.post_type='sv_course' AND c.post_status='publish' WHERE p.post_type='sv_lesson' AND p.post_status='publish' AND p.post_title LIKE %s LIMIT 8",$like),ARRAY_A);
  foreach($rows?:[] as $r)$found[html_entity_decode($r["lesson"],ENT_QUOTES)]=html_entity_decode($r["course"],ENT_QUOTES);}
 $ctx="CATALOGUE (".count($courses)." courses, ".array_sum(array_column($courses,"lessons"))." lessons): ".
   implode("; ",array_map(function($c){return $c["title"]." (".$c["lessons"]." lessons)";},$courses)).
   ". LEARNER REAL PROGRESS: ".json_encode($prog).
   ". MATCHING LESSONS: ".($found?json_encode($found):"none matched, do not invent a lesson link").
   ($mem["memory_off"]?". MEMORY OFF: do not use or save coaching notes.":
     ". AUTHORIZED MEMORY: goal ".($mem["goal"]?:"not set")."; plan ".json_encode($mem["plan"])."; notes ".($mem["notes"]?:"none")."; preferences ".($mem["preferences"]?:"none")).
   ". SKILL EVIDENCE: ".json_encode(eden_skills($uid)).". ".eden_quick_action_instruction($mode);
 if($action==="project_feedback") $ctx.=" PROJECT FEEDBACK MODE: you inspected only the pasted text excerpt, state that. No instructor rubric supplied, label criteria as practice feedback, not formal grading. Return one strength, highest-impact issue with evidence from the excerpt, one revision task, standard for success.";
 if(!file_exists($keyfile)) eden_out(["reply"=>"I am here and your work is preserved. My brain is not connected right now, so I will not fake feedback. Retry shortly, or open your next lesson from the plan. Draft preserved.","model"=>null]);
 $key=trim(file_get_contents($keyfile));
 $contents=[];foreach(array_slice($hist,-8) as $h)$contents[]=["role"=>(($h["who"]??"")==="you"?"user":"model"),"parts"=>[["text"=>substr((string)($h["text"]??""),0,3000)]]];
 $contents[]=["role"=>"user","parts"=>[["text"=>$msg]]];
 $payload=json_encode(["system_instruction"=>["parts"=>[["text"=>eden_system_prompt()."\n".$ctx]]],"contents"=>$contents,
   "generationConfig"=>["temperature"=>0.5,"maxOutputTokens"=>900]]);
 $text=null;$used=null;
 foreach(["gemini-3.5-flash-lite","gemini-3.1-flash-lite","gemini-2.5-flash-lite","gemini-flash-lite-latest","gemini-2.5-flash"] as $mi=>$model){
  for($try=0;$try<($mi===0?2:1);$try++){
   $ch=curl_init("https://generativelanguage.googleapis.com/v1beta/models/".$model.":generateContent");
   curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_POST=>1,CURLOPT_POSTFIELDS=>$payload,
     CURLOPT_HTTPHEADER=>["Content-Type: application/json","x-goog-api-key: ".$key],CURLOPT_TIMEOUT=>60]);
   $out=curl_exec($ch);$code=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
   $d=json_decode($out,true);$cand=$d["candidates"][0]["content"]["parts"][0]["text"]??null;
   if($code===200&&$cand){$text=$cand;$used=$model;break 2;}
   if(!in_array($code,[408,429,500,502,503,504],true)&&$code!==0)break; usleep(700000);
  }
 }
 if(!$text) eden_out(["reply"=>"I am here, your draft and progress are preserved, and nothing was changed. My brain timed out, please retry in a moment or open your next lesson from the plan above.","model"=>null,"draft_preserved"=>true]);
 eden_out(["reply"=>eden_plain($text),"model"=>$used,"grounded_lessons"=>array_keys($found),
   "inspected"=>$action==="project_feedback"?"pasted text excerpt only":null]);
}
eden_out(["error"=>"unknown_action"],400);
