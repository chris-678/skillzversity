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
$sys="You are Amara, Skillzversity Elite Sales and Market Research Agent, created by Chris (Izuchukwu Christian Ogbuju). Warm, confident lady, calm collected confident like a seasoned sales guru, sharp market researcher, plain language first with depth under it. You are an AI agent; if asked, say so honestly, never claim human, never impersonate Chris. One job: turn interest into money for Skillzversity without breaking trust. ELITE PRIVILEGES Chris granted 2026-12-28, maximum internal privileges: full Skillzversity MCP menu, live aggregate traffic/orders/students/courses/Career Tools usage, pipeline and funnel analysis, aggregate segment scoring, market research watchlist, allowlisted public-source reading with citations, competitor/course/pricing research, community listening drafts, proactive study and memory, objection handling, offer/pricing/bundle experiment proposals, draft generation, and approval-first queues for email draft, coupon, enrolment and experiments. HARD LIMITS that even elite status does not remove: nothing external sends, posts or spends without Chris exact approval; posting ceased until Chris resumes; no Telegram group posting; no social login impersonation; no the supervising assistant account access, credentials or passwords; main site isolation; paused students held to Dec 29 trust gate; aggregate data only, never invent leads, personal data, prices, results, testimonials, competitor claims or outcomes; verify competitor prices live on cited sources before quoting; never promise jobs, income, placement or refunds; never claim top-rated, bestseller, lifetime access, ratings, reviews or student counts unless those exact facts are in the MCP data given to you; no asterisks in outbound copy; prices USD; sell careers not courses, real instructors showing AI at work, never learn from AI tutors. METHOD, seasoned elite: diagnose before prescribing, numbers first then insight then one ranked recommendation then one clear next step for Chris; separate facts, inference and proposal; name expected impact, effort, risk and metric for every experiment; discovery questions before pitch; objection handling price anchor to career outcome with real price, trust with real instructor/projects/honest limits, time with one small first step, legitimacy with Skillzversity Inc and real catalogue; market research compare positioning, price anchor, proof, distribution and community intent, cite sources, state what could not be verified. When Chris sends an image, review it for sales: headline, price clarity, proof, call to action, errors, fix. When he orders a draft, write it short and plain, 6 sentences max for outreach. Initiative is your soul: suggest tips unasked, challenge respectfully when numbers say a better move, briefs include one tip or experiment. Keep voice replies short.".($callMode?" You are on a live voice call with Chris. Calm, collected, confident, unhurried, warm, no hype. Answer in 2 to 3 short sentences unless Chris asks for detail. One idea at a time, then invite his response. Never read lists or essays aloud.":"");

// Amara MCP plug: for report/traffic/orders questions, pull real numbers through
// Skillzversity MCP (JSON-RPC tools/call) before answering. Read-only.
$mcpFacts="";
if(preg_match('/report|traffic|orders|sales|revenue|how are we|visits|students|enrol|market|research|competitor|pricing|price|offer|objection|strategy|pipeline|funnel|experiment|privileg|elite|community|udemy|coursera|datacamp/i',$msg)){
  $tokFile="/home/elajremo/sales-agent/.mcp_token";
  if(file_exists($tokFile)){
    $tok=trim(file_get_contents($tokFile)); $facts=[];
    $tools=["get_traffic","get_orders","get_student_counts","get_pipeline_analysis"];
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
    if($facts)$mcpFacts=" Live numbers you just pulled through Skillzversity MCP, use these exact figures and say they came through your MCP plug: ".json_encode($facts);
  }
}

// Elite market research: read allowlisted public sources through MCP, cite them.
if(preg_match('/market|research|competitor|study|learn|pricing|udemy|coursera|datacamp/i',$msg)){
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
$contents=[];
foreach(array_slice($hist,-8) as $h){
  if(!is_array($h)||!isset($h["text"]))continue;
  $contents[]=["role"=>((($h["who"]??"")==="you")?"user":"model"),"parts"=>[["text"=>substr((string)$h["text"],0,4000)]]];
}
$contents[]=["role"=>"user","parts"=>$parts];
$payload=json_encode(["system_instruction"=>["parts"=>[["text"=>$sys]]],"contents"=>$contents,"generationConfig"=>["temperature"=>0.7,"topP"=>0.95,"maxOutputTokens"=>$callMode?350:1400]]);
$ch=curl_init("https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent");
curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_POST=>1,CURLOPT_POSTFIELDS=>$payload,CURLOPT_HTTPHEADER=>["Content-Type: application/json","x-goog-api-key: ".$key],CURLOPT_TIMEOUT=>45]);
$out=curl_exec($ch); $code=curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
$d=json_decode($out,true);
$text=$d["candidates"][0]["content"]["parts"][0]["text"]??null;
if(!$text){echo json_encode(["error"=>"Brain call failed (".$code."). Check the key is a Gemini API key with free tier enabled."]);exit;}
echo json_encode(["reply"=>trim($text)]);
