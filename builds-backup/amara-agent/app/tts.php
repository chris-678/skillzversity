<?php
require_once dirname(__DIR__)."/wp-load.php";
if(!is_user_logged_in()||!current_user_can("manage_options")){http_response_code(403);exit;}
header("X-Robots-Tag: noindex, nofollow");
$keyfile="/home/elajremo/sales-agent/.gemini_key";
if(!file_exists($keyfile)){http_response_code(503);echo "no_brain";exit;}
$in=json_decode(file_get_contents("php://input"),true);
$text=trim((string)($in["text"]??""));
$text=preg_replace('/[*#_`>]/','',$text);
if($text===""){http_response_code(400);exit;}
if(strlen($text)>600)$text=substr($text,0,600);
$key=trim(file_get_contents($keyfile));
$prompt="Say this at a normal brisk conversational pace, about 165 words per minute, like a confident sales professional on a live phone call. Calm, warm and assured, brief pauses only, no drawling, no slow dramatic delivery, never robotic: ".$text;
$payload=json_encode(["contents"=>[["parts"=>[["text"=>$prompt]]]],"generationConfig"=>["responseModalities"=>["AUDIO"],"speechConfig"=>["voiceConfig"=>["prebuiltVoiceConfig"=>["voiceName"=>"Aoede"]]]]]);
$models=["gemini-3.1-flash-tts-preview","gemini-2.5-flash-preview-tts"];
$pcm=null;$rate=24000;$last=0;
foreach($models as $model){
 $ch=curl_init("https://generativelanguage.googleapis.com/v1beta/models/".$model.":generateContent");
 curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_POST=>1,CURLOPT_POSTFIELDS=>$payload,CURLOPT_HTTPHEADER=>["Content-Type: application/json","x-goog-api-key: ".$key],CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>25]);
 $out=curl_exec($ch);$last=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
 $d=json_decode($out,true);
 $part=$d["candidates"][0]["content"]["parts"][0]??null;
 $data=$part["inlineData"]["data"]??($part["inline_data"]["data"]??null);
 $mime=$part["inlineData"]["mimeType"]??($part["inline_data"]["mime_type"]??"");
 if($data){$pcm=base64_decode($data);if(preg_match('/rate=(\d+)/',$mime,$m))$rate=(int)$m[1];break;}
}
if(!$pcm){http_response_code(502);header("Content-Type: application/json");echo json_encode(["error"=>"tts_failed","code"=>$last]);exit;}
// Wrap raw PCM s16le mono in WAV so browsers play it directly.
$channels=1;$bits=16;$byteRate=$rate*$channels*$bits/8;$block=$channels*$bits/8;$len=strlen($pcm);
$wav="RIFF".pack("V",36+$len)."WAVEfmt ".pack("VvvVVvv",16,1,$channels,$rate,$byteRate,$block,$bits)."data".pack("V",$len).$pcm;
header("Content-Type: audio/wav");
header("Content-Length: ".strlen($wav));
header("Cache-Control: no-store");
echo $wav;
