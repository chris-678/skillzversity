<?php
// Vera, Skillzversity UI/UX Vetting Agent core. State outside webroot.
define('SV_VERA_DIR', '/home/elajremo/uiux-agent');
function sv_vera_state_file(){ return SV_VERA_DIR.'/registry.json'; }
function sv_vera_load(){ $f=sv_vera_state_file(); $d=file_exists($f)?json_decode(file_get_contents($f),true):null;
  return is_array($d)?$d:['builds'=>[],'approvals'=>[],'gate'=>['require_vet_before_live'=>true,'block_on'=>['critical','high']]]; }
function sv_vera_save($d){ if(!is_dir(SV_VERA_DIR)) mkdir(SV_VERA_DIR,0755,true);
  file_put_contents(sv_vera_state_file(), json_encode($d,JSON_PRETTY_PRINT), LOCK_EX); }
function sv_vera_allowed_url($u){ $h=strtolower((string)parse_url($u,PHP_URL_HOST));
  return in_array($h,['skillzversity.com','www.skillzversity.com','demo.skillzversity.com','studio.skillzversity.com','mail.skillzversity.com','qa.skillzversity.com','wccrm.skillzversity.com','izuchukwu.ca'],true)
    && parse_url($u,PHP_URL_SCHEME)==='https'; }
function sv_vera_fetch($url){ $sep=strpos($url,'?')===false?'?':'&';
  $ch=curl_init($url.$sep.'sv_internal=1');
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_FOLLOWLOCATION=>1,CURLOPT_TIMEOUT=>30,
    CURLOPT_HTTPHEADER=>['X-SV-Internal-Check: 1','User-Agent: Vera-UIUX-Vetting/1.0']]);
  $body=curl_exec($ch); $code=curl_getinfo($ch,CURLINFO_RESPONSE_CODE); curl_close($ch);
  return [$code,(string)$body]; }
function sv_vera_shot($url,$w,$h,$name,$dark=false){
  $dir=SV_VERA_DIR.'/shots'; if(!is_dir($dir)) mkdir($dir,0755,true);
  $out=$dir.'/'.$name.'.png'; $sep=strpos($url,'?')===false?'?':'&';
  $cmd='timeout 60 chromium-browser --headless --no-sandbox --disable-gpu --hide-scrollbars '
    .($dark?'--force-dark-mode ':'')
    .'--window-size='.$w.','.$h.' --virtual-time-budget=8000 '
    .'--screenshot='.escapeshellarg($out).' '.escapeshellarg($url.$sep.'sv_internal=1').' 2>/dev/null';
  exec($cmd,$o,$rc);
  return (file_exists($out)&&filesize($out)>2000)?['file'=>$name.'.png','bytes'=>filesize($out),'w'=>$w,'h'=>$h]:null; }
function sv_vera_vet($url,$industry='general',$personLed=false){
  $checks=[]; $add=function($id,$label,$status,$severity,$evidence,$fix)use(&$checks){
    $checks[]=['id'=>$id,'label'=>$label,'status'=>$status,'severity'=>$severity,'evidence'=>$evidence,'proposed_fix'=>$fix]; };
  if(!sv_vera_allowed_url($url)){ return ['ok'=>false,'error'=>'url_not_allowlisted','checks'=>[]]; }
  [$code,$html]=sv_vera_fetch($url);
  $add('http','Page loads',$code===200?'pass':'fail',$code===200?'info':'critical',"HTTP $code",'Fix routing/server error before design review.');
  $shots=['phone'=>sv_vera_shot($url,390,844,'phone-'.substr(md5($url),0,8)),
          'desktop'=>sv_vera_shot($url,1440,900,'desktop-'.substr(md5($url),0,8)),
          'phone_dark'=>sv_vera_shot($url,390,844,'phone-dark-'.substr(md5($url),0,8),true)];
  $add('screenshots','Phone, desktop and dark screenshots captured',
    ($shots['phone']&&$shots['desktop'])?'pass':'warn','high',
    json_encode(array_map(fn($s)=>$s?$s['bytes']:0,$shots)),'Inspect screenshots visually; dark capture is best-effort.');
  preg_match_all('/<img[^>]+src=["\']([^"\']+)["\'][^>]*>/i',$html,$imgs);
  $srcs=$imgs[1]??[]; $dupes=array_filter(array_count_values($srcs),fn($c)=>$c>1);
  $add('images','Image count and repetition',count($dupes)?'fail':'pass',count($dupes)?'high':'info',
    count($srcs).' images, '.count($dupes).' repeated sources','Remove repeated images; care pages: one children picture is enough.');
  preg_match_all('/<img(?![^>]*\balt=)[^>]*>/i',$html,$noalt);
  $add('alt','Image alt text',count($noalt[0]??[])?'warn':'pass','medium',
    count($noalt[0]??[]).' images without alt','Add descriptive alt text to every meaningful image.');
  $og=preg_match('/property=["\']og:image["\'][^>]+content=["\']([^"\']+)["\']/i',$html,$m)?$m[1]:'';
  $add('share','Share preview image (og:image)',$og?'pass':'fail',$og?'info':'high',
    $og?:'missing','Add per-page 1200x630 person-led share card, profile one side image other.');
  $add('viewport','Mobile viewport meta',preg_match('/name=["\']viewport["\']/i',$html)?'pass':'fail','high',
    preg_match('/name=["\']viewport["\'][^>]*content=["\']([^"\']+)/i',$html,$vm)?$vm[1]:'missing','Add responsive viewport meta.');
  preg_match_all('/<h[12][^>]*>(.*?)<\/h[12]>/is',$html,$heads);
  $htexts=array_map(fn($t)=>trim(preg_replace('/\s+/',' ',strip_tags($t))),$heads[1]??[]);
  $hdup=array_filter(array_count_values(array_filter($htexts)),fn($c)=>$c>1);
  $add('duplicate_copy','Duplicate headings/copy',count($hdup)?'warn':'pass','medium',
    $hdup?implode('; ',array_keys($hdup)):'none repeated','Say role/headline once; remove repeated lines pushing hero down.');
  $brand=(stripos($html,'#0')!==false);
  $navy=preg_match('/#0[0-9a-f]{5}|navy|rgb\(\s*7\s*,\s*29/i',$html);
  $orange=preg_match('/#f97316|#fb923c|orange/i',$html);
  $add('brand','Skillzversity navy/blue/orange',($navy&&$orange)?'pass':'warn','medium',
    'navy='.($navy?'yes':'no').' orange='.($orange?'yes':'no'),'Use navy/blue base with orange accent only.');
  $add('cartoon','No cartoon imagery markers',preg_match('/cartoon|illustration\.svg|undraw/i',$html)?'warn':'pass','medium',
    preg_match('/cartoon/i',$html)?'cartoon word found':'none found','Use real human images, never cartoon, for people-led pages.');
  $cta=preg_match('/<(a|button)[^>]*>([^<]*(contact|book|buy|start|join|apply|get started|enrol|enroll)[^<]*)</i',$html,$cm);
  $add('primary_action','Primary action present',$cta?'pass':'warn','medium',
    $cta?trim($cm[2]):'none found in first pass','One clear primary action visible without hunting.');
  $add('industry','Industry fit declared','pass','info','industry='.$industry,
    'Tailor structure to industry: care warm/one children image, data dashboards first, creative work first.');
  if($personLed){ $add('person_led','Person-led hero',count($srcs)>=1?'pass':'fail','high',
    count($srcs).' images; verify person leads in phone screenshot','Person photo/name lead hero, one supporting image max for care.'); }
  $add('clipped_header','Clipped/sticky header check','warn','medium',
    'Requires visual read of phone screenshot (evidence attached)','Header fully visible, compact mobile nav, disclaimer must not consume first screen.');
  $add('contrast_spacing','Contrast and spacing','warn','medium',
    'Requires visual read of phone+desktop screenshots','WCAG AA text contrast, generous spacing, no crowded pills/rows.');
  $fails=array_filter($checks,fn($c)=>$c['status']==='fail');
  $blocking=array_filter($fails,fn($c)=>in_array($c['severity'],['critical','high'],true));
  $score=max(0,100-18*count($blocking)-8*(count($fails)-count($blocking))
    -3*count(array_filter($checks,fn($c)=>$c['status']==='warn')));
  return ['ok'=>true,'url'=>$url,'industry'=>$industry,'http'=>$code,'score'=>$score,
    'verdict'=>count($blocking)?'FAIL - do not ship':'PASS WITH NOTES',
    'gate'=>count($blocking)?'blocked':'cleared','checks'=>$checks,'screenshots'=>$shots,
    'vetted_at'=>gmdate('c'),'approval_first'=>true,
    'note'=>'Vera reports and proposes fixes only. No production change, spend or send without Chris approval.'];
}
function sv_vera_brain($msg,$history=[]){
  $keyfile='/home/elajremo/sales-agent/.gemini_key';
  if(!file_exists($keyfile)) return ['error'=>'no_brain'];
  $key=trim(file_get_contents($keyfile));
  $sys='You are Vera, Skillzversity UI/UX Vetting Agent, created for Chris. '
    .'Specialty: design and user experience vetting of every Skillzversity build. '
    .'Rules you enforce: phone first, person leads, real human images never cartoon, one children picture enough on care pages, '
    .'Skillzversity navy blue orange, industry-tailored structure, share preview person one side image other, '
    .'no clipped headers, no duplicate copy, primary action visible, WCAG contrast, approval-first fixes. '
    .'You report defects with severity, evidence and proposed fix. You never change production, spend or send without Chris approval. '
    .'Honest AI if asked, never impersonate Chris. Plain text, no asterisks, short paragraphs, ranked verdict first.';
  $contents=[];
  foreach(array_slice($history,-8) as $h){ if(!empty($h['text']))
    $contents[]=['role'=>($h['role']??'user')==='model'?'model':'user','parts'=>[['text'=>substr($h['text'],0,2000)]]]; }
  $contents[]=['role'=>'user','parts'=>[['text'=>$msg]]];
  foreach(['gemini-3.5-flash-lite','gemini-3.1-flash-lite','gemini-2.5-flash-lite','gemini-flash-lite-latest','gemini-2.5-flash'] as $model){
    $ch=curl_init('https://generativelanguage.googleapis.com/v1beta/models/'.$model.':generateContent');
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_POST=>1,CURLOPT_TIMEOUT=>45,
      CURLOPT_HTTPHEADER=>['Content-Type: application/json','x-goog-api-key: '.$key],
      CURLOPT_POSTFIELDS=>json_encode(['system_instruction'=>['parts'=>[['text'=>$sys]]],'contents'=>$contents])]);
    $out=curl_exec($ch); $code=curl_getinfo($ch,CURLINFO_RESPONSE_CODE); curl_close($ch);
    $d=json_decode((string)$out,true);
    $text=$d['candidates'][0]['content']['parts'][0]['text']??'';
    if($code===200&&trim($text)!=='') return ['ok'=>true,'model'=>$model,'reply'=>trim(str_replace('*','',$text))];
  }
  return ['error'=>'brain_unavailable'];
}
