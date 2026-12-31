<?php
require_once dirname(__DIR__)."/wp-load.php";
require_once "/home/elajremo/uiux-agent/lib/uiux-lib.php";
header("Content-Type: application/json"); header("X-Robots-Tag: noindex, nofollow"); header("Cache-Control: no-store");
if(!is_user_logged_in()||!current_user_can("manage_options")){http_response_code(403);echo json_encode(['error'=>'login_required']);exit;}
$action=sanitize_key($_REQUEST['action']??'status');
$in=json_decode(file_get_contents('php://input'),true); if(!is_array($in))$in=[];
if($_SERVER['REQUEST_METHOD']==='POST'){
  if(!wp_verify_nonce($in['nonce']??'','sv_vera')){http_response_code(403);echo json_encode(['error'=>'bad_nonce']);exit;}
}
switch($action){
 case 'nonce': echo json_encode(['ok'=>true,'nonce'=>wp_create_nonce('sv_vera')]); break;
 case 'status': $s=sv_vera_load();
   echo json_encode(['ok'=>true,'agent'=>'Iris','role'=>'UI/UX Vetting Agent','renameable'=>false,
     'gate'=>$s['gate'],'builds'=>array_values($s['builds']),'approvals'=>$s['approvals'],
     'checklist'=>['phone+desktop screenshots','dark where relevant','share preview','image count/repetition',
       'industry fit','navy/blue/orange','spacing','contrast','clipped headers','duplicate copy',
       'person-led hero','accessibility','primary action visibility']]); break;
 case 'register': $s=sv_vera_load(); $id=sanitize_key($in['id']??'');
   if(!$id||empty($in['url'])){http_response_code(400);echo json_encode(['error'=>'id_url_required']);break;}
   $s['builds'][$id]=['id'=>$id,'name'=>sanitize_text_field($in['name']??$id),'url'=>esc_url_raw($in['url']),
     'industry'=>sanitize_key($in['industry']??'general'),'person_led'=>!empty($in['person_led']),
     'gate_status'=>'pending_vet','registered_at'=>gmdate('c')];
   sv_vera_save($s); echo json_encode(['ok'=>true,'build'=>$s['builds'][$id],
     'gate'=>'Build registered. It must pass Iris vetting before live.']); break;
 case 'vet': $s=sv_vera_load(); $id=sanitize_key($in['id']??'');
   $url=$in['url']??($s['builds'][$id]['url']??'');
   $r=sv_vera_vet($url,sanitize_key($in['industry']??($s['builds'][$id]['industry']??'general')),
     !empty($in['person_led'])||!empty($s['builds'][$id]['person_led']));
   if($id&&isset($s['builds'][$id])){ $s['builds'][$id]['last_vet']=$r;
     $s['builds'][$id]['gate_status']=$r['gate']??'blocked'; sv_vera_save($s); }
   echo json_encode($r); break;
 case 'chat': echo json_encode(sv_vera_brain(trim($in['message']??''),is_array($in['history']??null)?$in['history']:[])); break;
 case 'propose_fix': $s=sv_vera_load();
   $item=['id'=>'fix-'.substr(md5(microtime(true)),0,8),'build'=>sanitize_key($in['build']??''),
     'title'=>sanitize_text_field($in['title']??''),'detail'=>sanitize_textarea_field($in['detail']??''),
     'status'=>'awaiting_chris_approval','created_at'=>gmdate('c')];
   $s['approvals'][]=$item; sv_vera_save($s);
   echo json_encode(['ok'=>true,'approval'=>$item,'note'=>'Queued only. Nothing changed.']); break;
 case 'shot': $f=basename($_GET['f']??''); $p=SV_VERA_DIR.'/shots/'.$f;
   if(!preg_match('/^[a-z0-9-]+\.png$/',$f)||!file_exists($p)){http_response_code(404);echo json_encode(['error'=>'not_found']);break;}
   header('Content-Type: image/png'); readfile($p); break;
 default: http_response_code(400); echo json_encode(['error'=>'unknown_action']);
}
