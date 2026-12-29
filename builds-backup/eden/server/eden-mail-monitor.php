<?php
// Eden mail monitor: checks eden@skillzversity.com, approval-first.
// - Unsubscribe: adds sender to opt-out list, queues confirmation draft.
// - Sensitive (refund/payment/password/complaint/legal/safety): escalates to Chris via postmaster, no auto reply.
// - Everything else: queues a reply draft for Chris approval. Nothing sends automatically.
// Spam check helper included for any future Eden send: score >= 50 blocks.
$dir="/home/elajremo/eden";
@mkdir($dir,0700,true);
$optoutFile="$dir/optouts.json"; $queueFile="$dir/reply-queue.json"; $logFile="$dir/mail-monitor.log";
$optouts=file_exists($optoutFile)?(json_decode(file_get_contents($optoutFile),true)?:[]):[];
$queue=file_exists($queueFile)?(json_decode(file_get_contents($queueFile),true)?:[]):[];
function eden_log($f,$m){file_put_contents($f,gmdate('c')." $m\n",FILE_APPEND);}
function eden_spam_score($subject,$body){
  $s=0;$reasons=[];$all=$subject." ".$body;
  if($subject===strtoupper($subject)&&strlen($subject)>8){$s+=25;$reasons[]="all caps subject";}
  if(substr_count($all,"!")>=3){$s+=15;$reasons[]="many exclamation marks";}
  foreach(["free money","guaranteed income","act now","limited time","click here","winner","crypto investment"] as $p)
    if(stripos($all,$p)!==false){$s+=20;$reasons[]="spam phrase: $p";}
  if(preg_match_all('#https?://#',$all)>3){$s+=15;$reasons[]="many links";}
  if(preg_match('#bit\.ly|tinyurl|t\.co/#i',$all)){$s+=25;$reasons[]="shortened link";}
  return ["score"=>min(100,$s),"reasons"=>$reasons,"blocked"=>$s>=50];
}
$passFile="$dir/.mailpass";
if(!file_exists($passFile)){eden_log($logFile,"no mailpass, skipping");exit;}
$pass=trim(file_get_contents($passFile));
require_once "/home/elajremo/svmail/lib/ImapClient.php";
require_once "/home/elajremo/svmail/lib/MimeParser.php";
try{
  $imap=new ImapClient(); $imap->connect(); $imap->login("eden@skillzversity.com",$pass);
  $imap->select("INBOX");
  $unseen=$imap->uidSearch("UNSEEN");
  $summaries=$unseen?$imap->uidFetchSummaries($unseen):[];
  $snippets=$unseen?$imap->uidFetchSnippets($unseen):[];
} catch(Throwable $e){ eden_log($logFile,"imap failed: ".$e->getMessage()); exit; }
$sensitive='/refund|payment|charged|password|complaint|legal|lawyer|police|unsafe|harass|suicid|self.harm/i';
foreach($unseen as $uid){
  $env=$summaries[$uid]["ENVELOPE"]??[];
  $fromAddr=$env[2][0]??null;
  $from=is_array($fromAddr)?strtolower(($fromAddr[2]??"")."@".($fromAddr[3]??"")):"unknown";
  $subject=MimeParser::decodeHeader((string)($env[1]??""));
  $body=substr((string)($snippets[$uid]??""),0,2000);
  if(preg_match('/unsubscribe|stop emailing|remove me/i',$subject." ".$body)){
    if(!in_array($from,$optouts,true))$optouts[]=$from;
    $queue[]=["type"=>"unsubscribe_confirmation","to"=>$from,"status"=>"pending_chris_approval","at"=>gmdate('c')];
    eden_log($logFile,"optout $from");
  } elseif(preg_match($sensitive,$subject." ".$body)){
    $queue[]=["type"=>"ESCALATE_TO_CHRIS","from"=>$from,"subject"=>$subject,"status"=>"pending_chris","at"=>gmdate('c')];
    @mail("postmaster@skillzversity.com","Eden escalation: sensitive student email",
      "Eden received a sensitive email and did not reply.\nFrom: $from\nSubject: $subject\nReview in Eden reply queue.",
      "From: Eden <eden@skillzversity.com>\r\n");
    eden_log($logFile,"escalated $from");
  } else {
    $queue[]=["type"=>"reply_draft_needed","from"=>$from,"subject"=>$subject,"status"=>"pending_chris_approval","at"=>gmdate('c')];
    eden_log($logFile,"draft queued $from");
  }
  try{$imap->uidStore($uid,"+FLAGS",["\\Seen"]);}catch(Throwable $e){}
}
try{$imap->logout();}catch(Throwable $e){}
file_put_contents($optoutFile,json_encode($optouts,JSON_PRETTY_PRINT));
file_put_contents($queueFile,json_encode($queue,JSON_PRETTY_PRINT));
eden_log($logFile,"checked, unseen=".count($unseen)." queue=".count($queue)." optouts=".count($optouts));
echo "Eden mail monitor ok, unseen=".count($unseen)."\n";
