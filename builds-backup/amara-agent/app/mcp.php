<?php
// Skillzversity MCP server endpoint (JSON-RPC 2.0, MCP tools/list + tools/call).
// Auth: WordPress admin session OR bearer token stored outside webroot.
// https://skillzversity.com/agents/mcp.php
require_once dirname(__DIR__)."/wp-load.php";
require_once "/home/elajremo/sales-agent/mcp-core.php";
header("Content-Type: application/json"); header("Cache-Control: no-store"); header("X-Robots-Tag: noindex, nofollow");
$agent="unknown"; $authed=false;
if(is_user_logged_in() && current_user_can("manage_options")){ $authed=true; $agent="Chris (admin session)"; }
else{
  $tokFile="/home/elajremo/sales-agent/.mcp_token";
  $hdr=$_SERVER["HTTP_AUTHORIZATION"]??"";
  if(file_exists($tokFile) && preg_match('/^Bearer\s+(.+)$/',$hdr,$m) && hash_equals(trim(file_get_contents($tokFile)),trim($m[1]))){
    $authed=true; $agent=substr(preg_replace('/[^A-Za-z0-9 _-]/','',$_SERVER["HTTP_X_SV_AGENT"]??"agent"),0,40)?:'agent';
  }
}
if(!$authed){ http_response_code(403); echo json_encode(["jsonrpc"=>"2.0","id"=>null,"error"=>["code"=>-32001,"message"=>"login_required"]]); exit; }
$in=json_decode(file_get_contents("php://input"),true);
if(!is_array($in)){ http_response_code(400); echo json_encode(["jsonrpc"=>"2.0","id"=>null,"error"=>["code"=>-32700,"message"=>"parse_error"]]); exit; }
$id=$in["id"]??null; $method=$in["method"]??""; $params=is_array($in["params"]??null)?$in["params"]:[];
function sv_mcp_reply($id,$result){ echo json_encode(["jsonrpc"=>"2.0","id"=>$id,"result"=>$result]); exit; }
if($method==="initialize"){
  sv_mcp_log($agent,"initialize",true);
  sv_mcp_reply($id,["protocolVersion"=>"2024-11-05","capabilities"=>["tools"=>new stdClass()],
    "serverInfo"=>["name"=>"skillzversity-mcp","version"=>"2.0.0"],
    "instructions"=>"Read-only v1 tools plus v2 approval-first write tools. Write tools only queue pending approvals for Chris; they never execute directly."]);
}
if($method==="notifications/initialized"){ http_response_code(202); exit; }
if($method==="ping"){ sv_mcp_reply($id,new stdClass()); }
if($method==="tools/list"){ sv_mcp_log($agent,"tools/list",true); sv_mcp_reply($id,["tools"=>sv_mcp_tools()]); }
if($method==="tools/call"){
  $name=(string)($params["name"]??""); $args=is_array($params["arguments"]??null)?$params["arguments"]:[];
  $res=sv_mcp_call($agent,$name,$args);
  $isErr=isset($res["error"]);
  sv_mcp_reply($id,["content"=>[["type"=>"text","text"=>json_encode($res,JSON_PRETTY_PRINT)]],"structuredContent"=>$res,"isError"=>$isErr]);
}
http_response_code(400);
echo json_encode(["jsonrpc"=>"2.0","id"=>$id,"error"=>["code"=>-32601,"message"=>"method_not_found","method"=>$method]]);
