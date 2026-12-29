<?php
// Breaker panel API for Agents app More tab. Admin session only.
require_once dirname(__DIR__)."/wp-load.php";
require_once "/home/elajremo/sales-agent/mcp-core.php";
header("Content-Type: application/json"); header("Cache-Control: no-store"); header("X-Robots-Tag: noindex, nofollow");
if(!is_user_logged_in()||!current_user_can("manage_options")){http_response_code(403);echo json_encode(["error"=>"login_required"]);exit;}
if($_SERVER["REQUEST_METHOD"]==="POST"){
  $in=json_decode(file_get_contents("php://input"),true); $act=$in["action"]??"";
  if($act==="toggle"){ $on=!sv_mcp_state()["on"]; sv_mcp_set_on($on); sv_mcp_log("Chris (panel)","mcp_toggle",true,$on?"on":"off"); }
  elseif($act==="approve"||$act==="reject"){
    $all=sv_mcp_approvals(); $done=null;
    foreach($all as &$it){
      if($it["id"]===($in["id"]??"") && $it["status"]==="pending"){
        if($act==="reject"){ $it["status"]="rejected"; $it["result"]="Rejected by Chris. Nothing executed."; }
        else{ $it["result"]=sv_mcp_execute_approved($it); $it["status"]="approved"; }
        $it["decided"]=gmdate("c"); $done=$it;
        sv_mcp_log("Chris (panel)","approval_".$act,true,$it["tool"]." ".$it["id"]);
      }
    }
    unset($it); sv_mcp_save_approvals($all);
    echo json_encode(["ok"=>(bool)$done,"item"=>$done]); exit;
  }
}
$log=sv_mcp_recent(30);
$agents=["Amara"=>["role"=>"Elite Sales and Market Research Agent","connected"=>false,"last"=>null],"Atlas"=>["role"=>"Community Admin","connected"=>false,"last"=>null]];
foreach($log as $l){ $a=$l["agent"]??""; if(isset($agents[$a])&&!$agents[$a]["last"]){$agents[$a]["connected"]=true;$agents[$a]["last"]=$l["at"];} }
echo json_encode([
  "on"=>sv_mcp_state()["on"],
  "endpoint"=>"https://skillzversity.com/agents/mcp.php",
  "agents"=>$agents,
  "tools"=>array_map(fn($t)=>["name"=>$t["name"],"description"=>$t["description"],"write"=>in_array($t["name"],["draft_email","create_coupon","enrol_student","propose_experiment"],true)],sv_mcp_tools()),
  "approvals"=>array_slice(sv_mcp_approvals(),0,20),
  "recent_calls"=>array_slice($log,0,15),
  "amara_privileges"=>["level"=>"Elite Sales and Market Research, maximum internal privileges (Chris, 2026-12-28)",
    "has"=>["Full MCP tool menu","Live aggregate traffic, orders, students, courses, Career Tools usage","Pipeline/funnel analysis and aggregate segment scoring","Market research watchlist and allowlisted public-source reading with citations","Competitor, course and pricing research","Community listening and value-first drafts","Objection handling, offer/pricing experiment proposals","Proactive study, memory, briefs and noticed feed","Approval-first queues: email draft, coupon, enrolment, experiment"],
    "limits"=>["Nothing external sends, posts or spends without Chris exact approval","Posting ceased; no Telegram group posting; no social login impersonation","No the supervising assistant account access, credentials or passwords","Aggregate only, no invented leads or personal data","Paused students held to Dec 29 trust gate"]],
]);
