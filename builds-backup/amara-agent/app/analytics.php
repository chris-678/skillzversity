<?php
require_once dirname(__DIR__)."/wp-load.php";
if(!is_user_logged_in() || !current_user_can("manage_options")){http_response_code(403);header("Content-Type: application/json");echo json_encode(["error"=>"login_required"]);exit;}
header("Content-Type: application/json"); header("Cache-Control: no-store"); header("X-Robots-Tag: noindex, nofollow");
if(!class_exists("SV_Full_Traffic")){http_response_code(500);echo json_encode(["error"=>"full_traffic_unavailable"]);exit;}
// Live: parse new server-log lines incrementally, throttled to once per 30s.
if(!get_transient("sv_agents_ft_parse")){set_transient("sv_agents_ft_parse",1,30); SV_Full_Traffic::parse_logs();}
$tz=new DateTimeZone("America/Toronto"); $now=new DateTimeImmutable("now",$tz);
$today=$now->format("Y-m-d"); $yest=$now->modify("-1 day")->format("Y-m-d"); $d7=$now->modify("-6 days")->format("Y-m-d");
$clean=function($rows){return array_map(fn($r)=>["key"=>$r["dim_key"],"human"=>(int)$r["hpv"],"bots"=>(int)$r["bpv"]],$rows);};
// Last 24h from hour buckets: yesterday hours after current hour + all of today.
global $wpdb; $dim=SV_Full_Traffic::dim_table(); $hour=(int)$now->format("H");
$h24=$wpdb->get_row($wpdb->prepare("SELECT COALESCE(SUM(human_pageviews),0) hpv, COALESCE(SUM(bot_pageviews),0) bpv FROM $dim WHERE dim_type='hour' AND ((day=%s AND CAST(dim_key AS UNSIGNED)>%d) OR day=%s)",$yest,$hour,$today),ARRAY_A);
echo json_encode([
 "label"=>"Live traffic, all visitors counted in aggregate, cookies or no cookies, your views excluded",
 "updated"=>$now->format("Y-m-d H:i:s"),"timezone"=>"America/Toronto",
 "today"=>SV_Full_Traffic::totals($today,$today),
 "last24h"=>["human_pageviews"=>(int)$h24["hpv"],"bot_pageviews"=>(int)$h24["bpv"],"note"=>"hour-bucket window"],
 "last7d"=>SV_Full_Traffic::totals($d7,$today),
 "windows"=>["today"=>$today,"last7d"=>"$d7 to $today"],
 "top_pages"=>$clean(SV_Full_Traffic::top_dim("page",$d7,$today,8)),
 "referrers"=>$clean(SV_Full_Traffic::top_dim("referrer",$d7,$today,8)),
 "countries"=>$clean(SV_Full_Traffic::top_dim("country",$d7,$today,8)),
 "devices"=>$clean(SV_Full_Traffic::top_dim("device",$d7,$today,6)),
 "tools"=>$clean(SV_Full_Traffic::top_dim("tool",$d7,$today,10)),
]);
