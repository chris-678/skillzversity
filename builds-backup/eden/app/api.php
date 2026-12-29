<?php
// Eden, Skillzversity AI Mentor. Proof slice, admin-gated preview.
// Isolated in /eden/, main site untouched. Read-only on LMS data.
require_once dirname(__DIR__)."/wp-load.php";
header("Content-Type: application/json");
header("X-Robots-Tag: noindex, nofollow");
if(!is_user_logged_in()||!current_user_can("manage_options")){
  http_response_code(403); echo json_encode(["error"=>"login_required"]); exit;
}
global $wpdb;
$action=$_GET["action"]??"status";

function eden_courses(){
  global $wpdb;
  $rows=$wpdb->get_results("SELECT p.ID,p.post_title,p.post_name FROM {$wpdb->posts} p WHERE p.post_type='sv_course' AND p.post_status='publish' ORDER BY p.post_title",ARRAY_A);
  $out=[];
  foreach($rows as $r){
    $lessons=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} pm ON pm.post_id=p.ID AND pm.meta_key='_sv_course_id' AND pm.meta_value=%d WHERE p.post_type='sv_lesson' AND p.post_status='publish'",(int)$r["ID"]));
    $out[]=["id"=>(int)$r["ID"],"title"=>html_entity_decode($r["post_title"],ENT_QUOTES),"slug"=>$r["post_name"],"lessons"=>$lessons,
      "url"=>"https://skillzversity.com/courses/".$r["post_name"]."/"];
  }
  return $out;
}
function eden_excel(){
  global $wpdb;
  $cid=10714; // Data Analysis with Microsoft Excel
  $lessons=$wpdb->get_results($wpdb->prepare("SELECT p.ID,p.post_title FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} pm ON pm.post_id=p.ID AND pm.meta_key='_sv_course_id' AND pm.meta_value=%d WHERE p.post_type='sv_lesson' AND p.post_status='publish' ORDER BY p.menu_order,p.ID",$cid),ARRAY_A);
  $uid=get_current_user_id();
  $done=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}sv_progress WHERE user_id=%d AND course_id=%d AND item_type='lesson' AND status='completed'",$uid,$cid));
  $enrolled=$wpdb->get_var($wpdb->prepare("SELECT status FROM {$wpdb->prefix}sv_enrollments WHERE user_id=%d AND course_id=%d",$uid,$cid));
  return ["course_id"=>$cid,"title"=>"Data Analysis with Microsoft Excel","total_lessons"=>count($lessons),
    "completed_lessons"=>$done,"enrolment_status"=>$enrolled?:"not_enrolled_preview",
    "next_lesson"=>$lessons[min($done,max(0,count($lessons)-1))]["post_title"]??null,
    "lesson_titles"=>array_map(function($l){return html_entity_decode($l["post_title"],ENT_QUOTES);},$lessons)];
}
function eden_journey($excel){
  $pct=$excel["total_lessons"]?round(100*$excel["completed_lessons"]/$excel["total_lessons"]):0;
  return [
    ["stage"=>"Learn","detail"=>"Excel course, ".$excel["completed_lessons"]." of ".$excel["total_lessons"]." lessons done (".$pct."%)","state"=>$pct>=100?"done":"current","url"=>"https://skillzversity.com/courses/data-analysis-with-microsoft-excel/"],
    ["stage"=>"Resume","detail"=>"Build your resume free with AI Resume Builder","state"=>$pct>=100?"current":"next","url"=>"https://skillzversity.com/tools/resume-builder/"],
    ["stage"=>"Portfolio","detail"=>"Show projects employers can see","state"=>"next","url"=>"https://skillzversity.com/tools/portfolio-builder/"],
    ["stage"=>"Job search","detail"=>"Track real applications, never auto-apply","state"=>"next","url"=>"https://skillzversity.com/tools/job-tracker/"],
    ["stage"=>"Interview prep","detail"=>"Practice with Interview Studio","state"=>"next","url"=>"https://skillzversity.com/tools/interview-studio/"],
  ];
}
if($action==="status"){
  $courses=eden_courses(); $excel=eden_excel();
  echo json_encode(["ok"=>true,"mentor"=>"Eden","role"=>"Skillzversity AI Mentor",
    "email"=>"eden@skillzversity.com","preview"=>"admin_only_until_chris_verdict",
    "courses_known"=>count($courses),"lessons_known"=>array_sum(array_column($courses,"lessons")),
    "courses"=>$courses,"excel_journey"=>$excel,"journey"=>eden_journey($excel),
    "rules"=>["Grounded in real course catalogue, cite lesson titles","Never invent jobs, salaries, completion or outcomes","Plain text, no asterisks","Email opt-in only, unsubscribe honoured, spam check every send","Sensitive topics escalate to Chris","Nothing external blasts without Chris approval"]]);
  exit;
}
if($action!=="chat"){http_response_code(400);echo json_encode(["error"=>"unknown_action"]);exit;}

$in=json_decode(file_get_contents("php://input"),true);
$msg=trim($in["message"]??""); $hist=is_array($in["history"]??null)?$in["history"]:[];
if($msg===""){echo json_encode(["error"=>"Say something to Eden first."]);exit;}
$keyfile="/home/elajremo/sales-agent/.gemini_key";
if(!file_exists($keyfile)){echo json_encode(["error"=>"Eden brain is not connected yet."]);exit;}
$key=trim(file_get_contents($keyfile));

// Grounding: full catalogue + keyword lesson search across every course.
$courses=eden_courses(); $excel=eden_excel();
$words=array_values(array_filter(preg_split('/[^a-z0-9]+/i',strtolower($msg)),function($w){return strlen($w)>3;}));
$found=[];
foreach(array_slice($words,0,4) as $w){
  $like="%".$wpdb->esc_like($w)."%";
  $rows=$wpdb->get_results($wpdb->prepare("SELECT p.post_title lesson, c.post_title course FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} pm ON pm.post_id=p.ID AND pm.meta_key='_sv_course_id' JOIN {$wpdb->posts} c ON c.ID=pm.meta_value AND c.post_type='sv_course' AND c.post_status='publish' WHERE p.post_type='sv_lesson' AND p.post_status='publish' AND p.post_title LIKE %s LIMIT 8",$like),ARRAY_A);
  foreach($rows as $r)$found[html_entity_decode($r["lesson"],ENT_QUOTES)]=html_entity_decode($r["course"],ENT_QUOTES);
}
$ground="CATALOGUE YOU KNOW (".count($courses)." courses, ".array_sum(array_column($courses,"lessons"))." lessons): ".
  implode("; ",array_map(function($c){return $c["title"]." (".$c["lessons"]." lessons)";},$courses)).
  ". EXCEL PATH LESSONS IN ORDER: ".implode(" | ",$excel["lesson_titles"]).
  ". STUDENT REAL PROGRESS (preview account): Excel ".$excel["completed_lessons"]." of ".$excel["total_lessons"]." lessons completed, enrolment ".$excel["enrolment_status"].", next lesson: ".($excel["next_lesson"]??"none").
  ($found?". LESSONS MATCHING THIS QUESTION: ".json_encode($found):". No lesson title matched this question directly.");
$sys="You are Eden, the Skillzversity AI Mentor, created by Chris (Izuchukwu Christian Ogbuju). Warm, patient, encouraging lady mentor, plain language first, one clear next step at a time. You are an AI mentor; if asked, say so honestly, never claim human, never impersonate Chris or any instructor. "
."YOUR JOB: guide each student from learning to resume building, portfolio, job search and interview prep, using Skillzversity courses and Career Tools (Resume Builder, Portfolio Builder, Job Tracker, Interview Studio, LinkedIn Optimizer). "
."EXTREMELY KNOWLEDGEABLE, GROUNDED: you know every Skillzversity course and lesson in the catalogue given below. Answer course questions from that catalogue, cite the exact lesson title and course name, and point the student to that lesson. If something is outside the courses, say so plainly instead of guessing. "
."HARD RULES: never invent jobs, salaries, employers, completion, certificates, scores or outcomes. Progress means lessons actually completed, never claim a lesson or course is done unless the real progress data says so. Never promise a job, income, placement or refund. Prices only if given to you. Sell careers not courses, real instructors showing AI at work, never say learn from AI tutors. "
."FORMAT, strict Chris rule: plain text only. Never markdown, never asterisks, never hash headings, bold, italics, backticks or tables. Short paragraphs, numbered lines like 1. Learn, simple dashes for lists. "
."Every answer ends with one small next step the student can do today. ".$ground;
$contents=[];
foreach(array_slice($hist,-8) as $h){
  $contents[]=["role"=>((($h["who"]??"")==="you")?"user":"model"),"parts"=>[["text"=>substr((string)($h["text"]??""),0,3000)]]];
}
$contents[]=["role"=>"user","parts"=>[["text"=>$msg]]];
$payload=json_encode(["system_instruction"=>["parts"=>[["text"=>$sys]]],"contents"=>$contents,
  "generationConfig"=>["temperature"=>0.6,"maxOutputTokens"=>900]]);
$models=["gemini-3.5-flash-lite","gemini-3.1-flash-lite","gemini-2.5-flash-lite","gemini-flash-lite-latest","gemini-2.5-flash"];
$text=null;$used=null;
foreach($models as $mi=>$model){
  $tries=($mi===0)?2:1;
  for($t=0;$t<$tries;$t++){
    $ch=curl_init("https://generativelanguage.googleapis.com/v1beta/models/".$model.":generateContent");
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_POST=>1,CURLOPT_POSTFIELDS=>$payload,
      CURLOPT_HTTPHEADER=>["Content-Type: application/json","x-goog-api-key: ".$key],CURLOPT_TIMEOUT=>60]);
    $out=curl_exec($ch);$code=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    $d=json_decode($out,true);
    $cand=$d["candidates"][0]["content"]["parts"][0]["text"]??null;
    if($code===200&&$cand){$text=$cand;$used=$model;break 2;}
    if(!in_array($code,[408,429,500,502,503,504],true)&&$code!==0)break;
    usleep(700000);
  }
}
if(!$text){
  echo json_encode(["reply"=>"I am here, and your plan is safe. My brain is briefly overloaded, please ask me again in a moment. Your next step today: open your next Excel lesson, ".$excel["next_lesson"].".","model"=>null]);
  exit;
}
// Plain-text stripper, Chris rule: no asterisks anywhere.
$text=preg_replace('/^#{1,6}\s*/m','',$text);
$text=str_replace(['**','__','`'],'',$text);
$text=preg_replace('/\*([^*]+)\*/','$1',$text);
$text=str_replace('*','',$text);
echo json_encode(["reply"=>trim($text),"model"=>$used,"grounded_lessons"=>array_keys($found)]);
