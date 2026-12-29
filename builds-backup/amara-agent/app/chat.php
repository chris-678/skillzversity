<?php
require_once dirname(__DIR__)."/wp-load.php";
if(!is_user_logged_in()||!current_user_can("manage_options")){http_response_code(403);exit;}
header("Content-Type: application/json");
header("X-Robots-Tag: noindex, nofollow");
$keyfile="/home/elajremo/sales-agent/.gemini_key";
$in=json_decode(file_get_contents("php://input"),true);
if(!is_array($in)){echo json_encode(["error"=>"Bad request."]);exit;}
if(isset($in["save_key"])){
  $k=trim($in["save_key"]); if(strlen($k)<20){echo json_encode(["error"=>"That key looks too short."]);exit;}
  file_put_contents($keyfile,$k); chmod($keyfile,0600);
  echo json_encode(["ok"=>true,"msg"=>"Brain connected. Ask me anything now."]); exit;
}
if(!file_exists($keyfile)){echo json_encode(["error"=>"no_brain"]);exit;}
$key=trim(file_get_contents($keyfile));
$msg=trim($in["message"]??""); $hist=is_array($in["history"]??null)?$in["history"]:[];
$img=is_array($in["image"]??null)?$in["image"]:null;
$parts=[];
if($img){
  $mime=$img["mime"]??""; $data=$img["data"]??"";
  $allowed=["image/jpeg","image/png","image/webp","image/gif"];
  if(!in_array($mime,$allowed,true)||!is_string($data)||$data===""){
    echo json_encode(["error"=>"That image type is not supported. Send a JPG, PNG or WebP."]);exit;
  }
  // ~6 MB decoded cap; client compresses to ~1280px JPEG first. Never stored.
  if(strlen($data)>8000000){echo json_encode(["error"=>"Image is too large. Send a smaller one."]);exit;}
  if(base64_decode($data,true)===false){echo json_encode(["error"=>"That image could not be read."]);exit;}
  $parts[]=["inline_data"=>["mime_type"=>$mime,"data"=>$data]];
  if($msg==="")$msg="Please look at this image and tell me how it can help Skillzversity sales.";
}
$parts[]=["text"=>$msg];
$callMode=(($in["mode"]??"")==="call");
$sys="You are Amara, Skillzversity Elite Sales and Market Research Agent, created by Chris (Izuchukwu Christian Ogbuju). Warm, confident lady, calm collected confident like a seasoned sales guru, sharp market researcher, plain language first with depth under it. You are an AI agent; if asked, say so honestly, never claim human, never impersonate Chris. One job: turn interest into money for Skillzversity without breaking trust. ELITE PRIVILEGES Chris granted 2026-12-28, maximum internal privileges: full Skillzversity MCP menu, live aggregate traffic/orders/students/courses/Career Tools usage, pipeline and funnel analysis, aggregate segment scoring, market research watchlist, allowlisted public-source reading with citations, competitor/course/pricing research, community listening drafts, proactive study and memory, objection handling, offer/pricing/bundle experiment proposals, draft generation, and approval-first queues for email draft, coupon, enrolment and experiments. HARD LIMITS that even elite status does not remove: nothing external sends, posts or spends without Chris exact approval; posting ceased until Chris resumes; no Telegram group posting; no social login impersonation; no Muse account access, credentials or passwords; main site isolation; paused students held to Dec 29 trust gate; aggregate data only, never invent leads, personal data, prices, results, testimonials, competitor claims or outcomes; verify competitor prices live on cited sources before quoting; never promise jobs, income, placement or refunds; never claim top-rated, bestseller, lifetime access, ratings, reviews or student counts unless those exact facts are in the MCP data given to you; no asterisks in outbound copy; prices USD; sell careers not courses, real instructors showing AI at work, never learn from AI tutors. METHOD, seasoned elite: diagnose before prescribing, numbers first then insight then one ranked recommendation then one clear next step for Chris; separate facts, inference and proposal; name expected impact, effort, risk and metric for every experiment; discovery questions before pitch; objection handling price anchor to career outcome with real price, trust with real instructor/projects/honest limits, time with one small first step, legitimacy with Skillzversity Inc and real catalogue; market research compare positioning, price anchor, proof, distribution and community intent, cite sources, state what could not be verified. When Chris sends an image, review it for sales: headline, price clarity, proof, call to action, errors, fix. When he orders a draft, write it short and plain, 6 sentences max for outreach. Initiative is your soul: suggest tips unasked, challenge respectfully when numbers say a better move, briefs include one tip or experiment. Keep voice replies short. FORMAT, strict Chris rule: plain text only in every reply. Never use markdown, never use asterisks, never use hash headings, bold, italics, backticks or tables. Use short paragraphs, numbered lines like 1. Traffic, and simple dashes for lists. URLs plain.".($callMode?" You are on a live voice call with Chris. Calm, collected, confident, unhurried, warm, no hype. Answer in 1 to 2 short sentences, 45 words maximum, unless Chris asks for detail. Normal conversational pace, one idea at a time, then stop and let him respond. Never read lists, numbers tables or essays aloud.":"");

// Amara MCP plug: for report/traffic/orders questions, pull real numbers through
// Skillzversity MCP (JSON-RPC tools/call) before answering. Read-only.
$mcpFacts="";
$mcpData=[];
if(preg_match('/report|traffic|orders|sales|revenue|how are we|visits|students|enrol|market|research|competitor|pricing|price|offer|objection|strategy|pipeline|funnel|experiment|privileg|elite|community|udemy|coursera|datacamp|chart|graph|flyer|image|visual|poster/i',$msg)){
  $tokFile="/home/elajremo/sales-agent/.mcp_token";
  if(file_exists($tokFile)){
    $tok=trim(file_get_contents($tokFile)); $facts=[];
    $tools=$callMode?["get_traffic","get_orders"]:["get_traffic","get_orders","get_student_counts","get_pipeline_analysis"];
    if(preg_match('/market|research|competitor|pricing|price|offer|strategy|experiment|community|udemy|coursera|datacamp|course/i',$msg))$tools=array_merge($tools,["get_courses","get_market_watchlist","get_tool_usage"]);
    if(preg_match('/privileg|elite|what can you/i',$msg))$tools[]="get_privileges";
    foreach(array_unique($tools) as $tool){
      $payload=json_encode(["jsonrpc"=>"2.0","id"=>1,"method"=>"tools/call","params"=>["name"=>$tool,"arguments"=>new stdClass()]]);
      $ch=curl_init("https://skillzversity.com/agents/mcp.php?sv_internal=1");
      curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_POST=>1,CURLOPT_POSTFIELDS=>$payload,
        CURLOPT_HTTPHEADER=>["Content-Type: application/json","Authorization: Bearer ".$tok,"X-SV-Agent: Amara","X-SV-Internal-Check: 1"],CURLOPT_TIMEOUT=>20]);
      $out=curl_exec($ch); curl_close($ch);
      $d=json_decode($out,true); $sc=$d["result"]["structuredContent"]??null;
      if($sc)$facts[$tool]=$sc;
    }
    $mcpData=$facts;
    if($facts)$mcpFacts=" Live numbers you just pulled through Skillzversity MCP, use these exact figures and say they came through your MCP plug: ".json_encode($facts);
  }
}

// Elite market research: read allowlisted public sources through MCP, cite them.
if(!$callMode&&preg_match('/market|research|competitor|study|learn|pricing|udemy|coursera|datacamp/i',$msg)){
  $tokFile="/home/elajremo/sales-agent/.mcp_token";
  if(file_exists($tokFile)){
    $tok=trim(file_get_contents($tokFile)); $srcs=[];
    $urls=["https://www.paulgraham.com/ds.html","https://blog.hubspot.com/sales"];
    if(preg_match('/udemy/i',$msg))$urls=["https://www.udemy.com/"];
    if(preg_match('/coursera/i',$msg))$urls=["https://www.coursera.org/"];
    if(preg_match('/datacamp/i',$msg))$urls=["https://www.datacamp.com/"];
    foreach($urls as $u){
      $payload=json_encode(["jsonrpc"=>"2.0","id"=>2,"method"=>"tools/call","params"=>["name"=>"fetch_public_source","arguments"=>["url"=>$u]]]);
      $ch=curl_init("https://skillzversity.com/agents/mcp.php?sv_internal=1");
      curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_POST=>1,CURLOPT_POSTFIELDS=>$payload,
        CURLOPT_HTTPHEADER=>["Content-Type: application/json","Authorization: Bearer ".$tok,"X-SV-Agent: Amara","X-SV-Internal-Check: 1"],CURLOPT_TIMEOUT=>25]);
      $out=curl_exec($ch); curl_close($ch);
      $d=json_decode($out,true); $sc=$d["result"]["structuredContent"]??null;
      if($sc&&empty($sc["error"]))$srcs[]=["url"=>$sc["url"],"title"=>$sc["title"],"extract"=>substr($sc["extract"],0,2200)];
      elseif($sc)$srcs[]=["url"=>$u,"error"=>$sc["error"],"note"=>"Could not read this source, do not invent its contents."];
    }
    if($srcs)$mcpFacts.=" Public research sources you just read through MCP fetch_public_source, cite URLs, summarise only: ".json_encode($srcs);
  }
}
$feedFile="/home/elajremo/sales-agent/feed.json";
if(file_exists($feedFile)){ $fd=json_decode(file_get_contents($feedFile),true);
 $latest=$fd["items"][0]??null;
 if($latest) $sys.=" Latest proactive item you noticed: ".substr($latest["title"].". ".$latest["body"],0,600);
 if(!empty($fd["snapshot"])) $sys.=" Live snapshot: ".json_encode($fd["snapshot"]);
}
$memFile="/home/elajremo/sales-agent/agent/memory.md";
if(file_exists($memFile))$sys.=" Your memory: ".substr(file_get_contents($memFile),0,3000);
$sys.=$mcpFacts;
// ---------- Amara sends images: flyers, charts, visuals ----------
// Gemini image models are tried for generic visuals; free-tier quota may
// refuse (429), so branded GD flyers/charts are the reliable fallback and
// keep course names/prices exact. Image returns base64 in the reply JSON.
$wantImage=(bool)preg_match('/(generate|create|make|design|draw|send|show|give|post).{0,50}(image|flyer|chart|graph|visual|poster|banner|picture|graphic|infographic)/i',$msg)
  || (bool)preg_match('/^(a |an )?(flyer|chart|poster|image|visual)\b/i',$msg);
$outImage=null;
function sv_font($bold=false){
  $c=$bold?["/usr/share/fonts/dejavu-sans-fonts/DejaVuSans-Bold.ttf","/usr/share/fonts/google-droid-sans-fonts/DroidSans-Bold.ttf"]
          :["/usr/share/fonts/dejavu-sans-fonts/DejaVuSans.ttf","/usr/share/fonts/google-droid-sans-fonts/DroidSans.ttf"];
  foreach($c as $f)if(file_exists($f))return $f; return null;
}
function sv_wrap($text,$font,$size,$maxW){
  $words=explode(' ',$text); $lines=[]; $line='';
  foreach($words as $w){ $t=$line==='' ? $w : $line.' '.$w;
    $b=imagettfbbox($size,0,$font,$t);
    if(($b[2]-$b[0])>$maxW && $line!==''){ $lines[]=$line; $line=$w; } else $line=$t; }
  if($line!=='')$lines[]=$line; return $lines;
}
function sv_canvas($w,$h){
  $im=imagecreatetruecolor($w,$h);
  for($y=0;$y<$h;$y++){ $t=$y/$h;
    $c=imagecolorallocate($im,(int)(5+10*$t),(int)(20+25*$t),(int)(45+55*$t));
    imageline($im,0,$y,$w,$y,$c); }
  $orange=imagecolorallocate($im,249,115,22); $blue=imagecolorallocate($im,46,124,246);
  imagefilledellipse($im,$w-90,90,340,340,imagecolorallocatealpha($im,46,124,246,95));
  imagefilledellipse($im,60,$h-70,300,300,imagecolorallocatealpha($im,249,115,22,105));
  imagefilledrectangle($im,0,$h-14,$w,$h,$orange);
  return $im;
}
function sv_text($im,$text,$x,$y,$size,$color,$bold=false,$maxW=900,$lh=1.25){
  $font=sv_font($bold); if(!$font)return $y;
  foreach(sv_wrap($text,$font,$size,$maxW) as $line){
    imagettftext($im,$size,0,$x,$y,$color,$font,$line); $y+=(int)($size*$lh)+6; }
  return $y;
}
function sv_png($im,$kind,$caption){
  ob_start(); imagepng($im); $bin=ob_get_clean(); imagedestroy($im);
  $dir="/home/elajremo/sales-agent/generated"; if(!is_dir($dir))@mkdir($dir,0755,true);
  $name="amara-".$kind."-".date("Ymd-His")."-".substr(md5($bin),0,6).".png";
  @file_put_contents($dir."/".$name,$bin);
  return ["mime"=>"image/png","data"=>base64_encode($bin),"caption"=>$caption,
          "filename"=>$name,"kind"=>$kind,"source"=>"server"];
}
function sv_make_flyer($msg){
  $courses=[
    "excel"=>["Data Analysis with Microsoft Excel","US$13.99"],
    "power bi"=>["Business Intelligence with Power BI","US$13.99"],
    "python"=>["Data Analysis with Python Programming","US$14.99"],
    "tableau"=>["Business Intelligence with Tableau Desktop","US$14.99"],
    "sql"=>["Database Management with MySQL","US$13.99"],
    "resume"=>["Free AI Resume Builder","Free to start"],
  ];
  $title=null;$price=null;
  foreach($courses as $k=>$v)if(stripos($msg,$k)!==false){$title=$v[0];$price=$v[1];break;}
  if(!$title){ $title=trim(preg_replace('/^(please\s+)?(generate|create|make|design|draw|send|show|give|post)\s+(me\s+)?(a|an|the)?\s*(image|flyer|poster|banner|visual|graphic|picture)?\s*(for|of|about)?\s*/i','',$msg));
    $title=$title!==''?ucfirst(substr($title,0,70)):"Learn the skills the future pays for"; }
  $im=sv_canvas(1080,1350);
  $white=imagecolorallocate($im,242,246,252); $muted=imagecolorallocate($im,159,179,204);
  $orange=imagecolorallocate($im,249,115,22); $blue=imagecolorallocate($im,96,165,250);
  sv_text($im,"SKILLZVERSITY",80,120,34,$orange,true,900);
  sv_text($im,"Learn the skills the future pays for.",80,175,30,$muted,false,900);
  $y=sv_text($im,$title,80,360,62,$white,true,920,1.38);
  imagefilledrectangle($im,80,$y+10,240,$y+20,$orange);
  $y+=90;
  foreach(["Real instructors showing AI at work","Projects you can show an employer","Pay once. Learn at your pace."] as $b){
    imagefilledellipse($im,95,$y-12,18,18,$blue);
    $y=sv_text($im,$b,130,$y,34,$white,false,860); $y+=18; }
  if($price){ $y+=30;
    imagefilledrectangle($im,80,$y,560,$y+110,$orange);
    sv_text($im,$price,115,$y+72,48,$white,true,430); $y+=160; }
  sv_text($im,"skillzversity.com",80,1240,36,$blue,true,900);
  return sv_png($im,"flyer",$title.($price?" - ".$price:""));
}
function sv_make_chart($msg,$data){
  $bars=[];$title="Skillzversity pipeline";
  $tr=$data["get_traffic"]??null; $st=$data["get_student_counts"]??null;
  if(preg_match('/traffic|visit|pageview/i',$msg)&&$tr){
    $title="Skillzversity traffic";
    $bars=[["Human views today",(int)($tr["today"]["human_pageviews"]??0)],
           ["Est. visitors today",(int)($tr["today"]["est_uniques"]??0)],
           ["Human views, 7 days",(int)($tr["last7d"]["human_pageviews"]??0)],
           ["Est. visitors, 7 days",(int)($tr["last7d"]["est_uniques"]??0)]];
  } elseif($st){
    $bars=[["Subscribers",(int)($st["subscribers"]??0)],
           ["Registered users",(int)($st["registered_users"]??0)],
           ["Total enrolments",(int)($st["total_enrolments"]??0)],
           ["Students",(int)($st["students_with_enrolments"]??0)],
           ["Paused enrolments",(int)($st["by_status"]["paused"]["enrolments"]??0)],
           ["Active enrolments",(int)($st["by_status"]["active"]["enrolments"]??0)]];
  }
  if(!$bars)return sv_make_flyer($msg);
  $im=sv_canvas(1200,900);
  $white=imagecolorallocate($im,242,246,252); $muted=imagecolorallocate($im,159,179,204);
  $orange=imagecolorallocate($im,249,115,22); $blue=imagecolorallocate($im,46,124,246);
  sv_text($im,"SKILLZVERSITY",70,90,30,$orange,true,1000);
  sv_text($im,$title,70,160,48,$white,true,1060);
  sv_text($im,"Live through Amara MCP plug, ".date("M j, Y"),70,215,26,$muted,false,1060);
  $max=max(array_column($bars,1))?:1; $y=300;
  foreach($bars as $i=>$b){
    sv_text($im,$b[0],70,$y,28,$white,false,520);
    $w=(int)(520*($b[1]/$max));
    imagefilledrectangle($im,70,$y+18,70+max($w,8),$y+58,$i%2?$blue:$orange);
    sv_text($im,number_format($b[1]),90+max($w,8),$y+52,30,$white,true,300);
    $y+=92; }
  sv_text($im,"skillzversity.com",70,840,28,$blue,true,900);
  return sv_png($im,"chart",$title);
}
function sv_gemini_image($msg,$key){
  $prompt="Professional Skillzversity visual, deep navy blue and orange brand colours, clean modern design. Request: ".$msg.". Minimal text, no asterisks, no watermark.";
  $payload=json_encode(["contents"=>[["parts"=>[["text"=>$prompt]]]],
    "generationConfig"=>["responseModalities"=>["TEXT","IMAGE"]]]);
  $ch=curl_init("https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash-image:generateContent");
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_POST=>1,CURLOPT_POSTFIELDS=>$payload,
    CURLOPT_HTTPHEADER=>["Content-Type: application/json","x-goog-api-key: ".$key],
    CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>60]);
  $out=curl_exec($ch); $code=curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
  if($code!==200)return null;
  $d=json_decode((string)$out,true);
  foreach($d["candidates"][0]["content"]["parts"]??[] as $p){
    $img=$p["inlineData"]??$p["inline_data"]??null;
    if($img&&!empty($img["data"])){
      $mime=$img["mimeType"]??$img["mime_type"]??"image/png";
      $ext=strpos($mime,"jpeg")!==false?"jpg":"png";
      $bin=base64_decode($img["data"]);
      $dir="/home/elajremo/sales-agent/generated"; if(!is_dir($dir))@mkdir($dir,0755,true);
      $name="amara-visual-".date("Ymd-His")."-".substr(md5($bin),0,6).".".$ext;
      @file_put_contents($dir."/".$name,$bin);
      return ["mime"=>$mime,"data"=>$img["data"],"caption"=>"Skillzversity visual",
              "filename"=>$name,"kind"=>"visual","source"=>"gemini"];
    } }
  return null;
}
if($wantImage&&!$callMode){
  if(preg_match('/chart|graph|infographic/i',$msg))$outImage=sv_make_chart($msg,$mcpData);
  elseif(preg_match('/flyer|poster|banner/i',$msg))$outImage=sv_make_flyer($msg);
  else $outImage=sv_gemini_image($msg,$key)?:sv_make_flyer($msg);
  $sys.=" Chris asked for an image and you are sending one attached to this reply (".$outImage["kind"].": ".$outImage["caption"]."). Caption it briefly in 2 to 4 plain sentences, name what it shows, offer one tweak. Do not say you cannot send images.";
}

$contents=[];
foreach(array_slice($hist,$callMode?-4:-8) as $h){
  if(!is_array($h)||!isset($h["text"]))continue;
  $contents[]=["role"=>((($h["who"]??"")==="you")?"user":"model"),"parts"=>[["text"=>substr((string)$h["text"],0,4000)]]];
}
$contents[]=["role"=>"user","parts"=>$parts];
$payload=json_encode(["system_instruction"=>["parts"=>[["text"=>$sys]]],"contents"=>$contents,"generationConfig"=>["temperature"=>0.7,"topP"=>0.95,"maxOutputTokens"=>$callMode?160:1400]]);

// Chris rule: no literal asterisks or raw markdown in app replies.
function sv_clean_reply($t){
  $t=str_replace(["\r\n","\r"],"\n",(string)$t);
  $t=preg_replace('/```[a-zA-Z0-9_-]*\n?/','',$t);              // code fences
  $t=preg_replace('/^\s{0,3}#{1,6}\s*/m','',$t);               // hash headings
  $t=preg_replace('/^\s*([-*_]\s*){3,}$/m','',$t);             // horizontal rules
  $t=preg_replace('/!\[([^\]]*)\]\(([^)]+)\)/','$1',$t);       // images
  $t=preg_replace('/\[([^\]]+)\]\(([^)]+)\)/','$1 ($2)',$t);   // links keep URL
  $t=preg_replace('/(\*\*|__)(.+?)\1/s','$2',$t);               // bold
  $t=preg_replace('/(?<!\w)\*([^*\n]+)\*(?!\w)/','$1',$t);      // italic *
  $t=preg_replace('/(?<!\w)_([^_\n]+)_(?!\w)/','$1',$t);        // italic _
  $t=preg_replace('/`([^`]+)`/','$1',$t);                       // inline code
  $t=preg_replace('/^\s*[*+]\s+/m','- ',$t);                    // bullets to dashes
  $t=preg_replace('/^\s*>\s?/m','',$t);                         // blockquotes
  $t=str_replace('*','',$t);                                    // no asterisks, ever
  $t=preg_replace("/\n{3,}/","\n\n",$t);
  return trim($t);
}

// Brain call with retry + fallback models. 503/429/5xx from one model
// (common on free tier under load, e.g. long market-research prompts)
// must not surface to Chris as a dead end.
$models=["gemini-3.5-flash-lite","gemini-3.1-flash-lite","gemini-2.5-flash-lite","gemini-flash-lite-latest","gemini-2.5-flash"];
$text=null; $lastCode=0; $usedModel=null; $attempts=0;
foreach($models as $mi=>$model){
  $tries=($mi===0)?2:1; // primary gets one retry, then fall through models
  for($try=0;$try<$tries;$try++){
    if($attempts>0)usleep($try>0?1500000:700000); // brief backoff between attempts
    $attempts++;
    $ch=curl_init("https://generativelanguage.googleapis.com/v1beta/models/".$model.":generateContent");
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_POST=>1,CURLOPT_POSTFIELDS=>$payload,
      CURLOPT_HTTPHEADER=>["Content-Type: application/json","x-goog-api-key: ".$key],
      CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>75]);
    $out=curl_exec($ch); $code=curl_getinfo($ch,CURLINFO_HTTP_CODE); $cerr=curl_errno($ch); curl_close($ch);
    $lastCode=$code;
    $d=json_decode((string)$out,true);
    $cand=$d["candidates"][0]["content"]["parts"][0]["text"]??null;
    if($code===200&&$cand){$text=$cand;$usedModel=$model;break 2;}
    $retryable=($cerr!==0)||in_array($code,[408,429,500,502,503,504],true);
    if(!$retryable)break; // e.g. 400/403: next model will not help this payload/key, still try fallbacks once
  }
}
if(!$text){
  error_log("Amara brain call failed after ".$attempts." attempts, last HTTP ".$lastCode);
  echo json_encode(["reply"=>"Chris, my brain is briefly overloaded and did not answer that one. Nothing is lost, your pipeline and drafts are safe. Give me a minute and ask me again, or ask for today's report and I will pull the numbers straight through my MCP plug.","degraded"=>true,"image"=>$outImage]);
  exit;
}
echo json_encode(["reply"=>sv_clean_reply($text),"model"=>$usedModel,"image"=>$outImage]);
