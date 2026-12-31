<?php
// Skillzversity MCP core. Lives outside webroot: /home/elajremo/sales-agent/mcp-core.php
// v1 read-only + v2 approval-first write + Amara Elite v3 research/analysis tools (2026-12-28).
// Elite = maximum internal privileges within Chris guardrails: no external send/post/spend, no social login, approval-first writes.
define('SV_MCP_DIR','/home/elajremo/sales-agent');
function sv_mcp_state(){ $f=SV_MCP_DIR.'/mcp-state.json'; $s=file_exists($f)?json_decode(file_get_contents($f),true):null; return is_array($s)?$s:['on'=>true]; }
function sv_mcp_set_on($on){ file_put_contents(SV_MCP_DIR.'/mcp-state.json',json_encode(['on'=>(bool)$on,'updated'=>gmdate('c')])); }
function sv_mcp_log($agent,$tool,$ok,$note=''){
  $line=json_encode(['at'=>gmdate('c'),'agent'=>$agent,'tool'=>$tool,'ok'=>(bool)$ok,'note'=>substr((string)$note,0,200)])."\n";
  @file_put_contents(SV_MCP_DIR.'/mcp-log.jsonl',$line,FILE_APPEND|LOCK_EX);
}
function sv_mcp_recent($n=20){
  $f=SV_MCP_DIR.'/mcp-log.jsonl'; if(!file_exists($f))return[];
  $lines=array_slice(file($f,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES),-$n);
  return array_reverse(array_map(fn($l)=>json_decode($l,true),$lines));
}
function sv_mcp_approvals(){
  $f=SV_MCP_DIR.'/mcp-approvals.json'; $a=file_exists($f)?json_decode(file_get_contents($f),true):[];
  return is_array($a)?$a:[];
}
function sv_mcp_save_approvals($a){ file_put_contents(SV_MCP_DIR.'/mcp-approvals.json',json_encode(array_values($a),JSON_PRETTY_PRINT)); }
function sv_mcp_tools(){
  $ro=['type'=>'object','properties'=>new stdClass()];
  return [
    ['name'=>'get_courses','description'=>'List published Skillzversity courses with USD prices and URLs. Read-only.','inputSchema'=>$ro],
    ['name'=>'get_student_counts','description'=>'Registered users, students, enrolments by status (active/paused/completed), subscribers. Read-only, aggregate only.','inputSchema'=>$ro],
    ['name'=>'get_orders','description'=>'WooCommerce orders summary by status/currency, recent orders count and revenue. Read-only. Legacy completed total is labelled, not claimed as paid revenue.','inputSchema'=>['type'=>'object','properties'=>['days'=>['type'=>'integer','description'=>'Lookback days for recent orders, default 30']]]],
    ['name'=>'get_traffic','description'=>'Full Traffic aggregate pageviews/visitors today and last 7 days, Chris/Muse views excluded, bots separate. Read-only.','inputSchema'=>$ro],
    ['name'=>'get_tool_usage','description'=>'Career Tools usage from Full Traffic tool dimension, last 7 days and all recorded. Read-only.','inputSchema'=>$ro],
    ['name'=>'search_lessons','description'=>'Search published lesson titles. Read-only.','inputSchema'=>['type'=>'object','properties'=>['query'=>['type'=>'string']],'required'=>['query']]],
    // v2 approval-first: creates pending approval only, never executes.
    ['name'=>'draft_email','description'=>'V2 APPROVAL-FIRST: queue an email draft for Chris approval in Agents app. Does NOT send.','inputSchema'=>['type'=>'object','properties'=>['to'=>['type'=>'string'],'subject'=>['type'=>'string'],'body'=>['type'=>'string']],'required'=>['subject','body']]],
    ['name'=>'create_coupon','description'=>'V2 APPROVAL-FIRST: queue a coupon creation for Chris approval. Does NOT create coupon until Chris approves in Agents app.','inputSchema'=>['type'=>'object','properties'=>['code'=>['type'=>'string'],'percent_off'=>['type'=>'number']],'required'=>['code','percent_off']]],
    ['name'=>'enrol_student','description'=>'V2 APPROVAL-FIRST: queue a student enrolment for Chris approval. Does NOT enrol until Chris approves in Agents app.','inputSchema'=>['type'=>'object','properties'=>['user_id'=>['type'=>'integer'],'email'=>['type'=>'string'],'course_id'=>['type'=>'integer']],'required'=>['course_id']]],
    // Amara Elite research/analysis (read/internal only)
    ['name'=>'get_privileges','description'=>'Amara Elite privileges and hard limits. Read-only.','inputSchema'=>$ro],
    ['name'=>'get_pipeline_analysis','description'=>'Elite funnel/pipeline analysis from aggregate counts only: conversion ratios, segment scores, bottlenecks, next experiments. No personal data, no invented leads. Read-only.','inputSchema'=>$ro],
    ['name'=>'get_market_watchlist','description'=>'Market research watchlist: competitor categories, pricing topics, communities, public sources and research queries. Verify live before quoting any competitor price. Read-only.','inputSchema'=>$ro],
    ['name'=>'fetch_public_source','description'=>'Fetch and summarise-ready extract of ONE public source URL from an allowlist of reputable domains (sales/startup/competitor/community). HTTPS only, no login, no scraping behind auth, cite the URL. Read-only.','inputSchema'=>['type'=>'object','properties'=>['url'=>['type'=>'string']],'required'=>['url']]],
    ['name'=>'register_build_for_uiux_vetting','description'=>'BUILD GATE: register every build with Vera UI/UX agent before live. Creates pending_vet registry entry only, changes nothing live.','inputSchema'=>['type'=>'object','properties'=>['id'=>['type'=>'string'],'name'=>['type'=>'string'],'url'=>['type'=>'string'],'industry'=>['type'=>'string'],'person_led'=>['type'=>'boolean']],'required'=>['id','url']]],
    ['name'=>'vet_build_uiux','description'=>'BUILD GATE: Vera screenshots phone/desktop/dark and vets share preview, images, industry fit, brand, duplicate copy, accessibility, primary action. Returns verdict/score/defects. Approval-first fixes, never changes production.','inputSchema'=>['type'=>'object','properties'=>['id'=>['type'=>'string'],'url'=>['type'=>'string'],'industry'=>['type'=>'string'],'person_led'=>['type'=>'boolean']]]],
    ['name'=>'get_uiux_gate','description'=>'Read Vera build gate registry: every build, gate status, last verdict. Read-only.','inputSchema'=>$ro],
    ['name'=>'propose_experiment','description'=>'ELITE APPROVAL-FIRST: queue a sales/pricing/offer experiment proposal for Chris approval. Does NOT run, send, post or spend.','inputSchema'=>['type'=>'object','properties'=>['title'=>['type'=>'string'],'hypothesis'=>['type'=>'string'],'segment'=>['type'=>'string'],'offer'=>['type'=>'string'],'metric'=>['type'=>'string'],'effort'=>['type'=>'string']],'required'=>['title','hypothesis','metric']]],
  ];
}
function sv_mcp_call($agent,$name,$args){
  global $wpdb; $args=is_array($args)?$args:[];
  if(!sv_mcp_state()['on']){ sv_mcp_log($agent,$name,false,'mcp_off'); return ['error'=>'mcp_off','message'=>'Skillzversity MCP is switched OFF in the Agents breaker panel.']; }
  try{
  switch($name){
    case 'get_courses':{
      $rows=$wpdb->get_results("SELECT p.ID,p.post_title,p.post_name,pm.meta_value price FROM {$wpdb->posts} p LEFT JOIN {$wpdb->posts} prod ON prod.post_name=p.post_name AND prod.post_type='product' AND prod.post_status='publish' LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id=prod.ID AND pm.meta_key='_price' WHERE p.post_type='sv_course' AND p.post_status='publish' ORDER BY p.post_title",ARRAY_A);
      $out=array_map(fn($r)=>['id'=>(int)$r['ID'],'title'=>html_entity_decode($r['post_title'],ENT_QUOTES),'price_usd'=>$r['price']!==null?round((float)$r['price'],2):null,'url'=>'https://skillzversity.com/courses/'.$r['post_name'].'/'],$rows);
      $res=['count'=>count($out),'courses'=>$out]; break; }
    case 'get_student_counts':{
      $en=$wpdb->get_results("SELECT status,COUNT(*) c,COUNT(DISTINCT user_id) users FROM {$wpdb->prefix}sv_enrollments GROUP BY status",ARRAY_A);
      $by=[]; foreach($en as $r)$by[$r['status']]=['enrolments'=>(int)$r['c'],'students'=>(int)$r['users']];
      $res=['registered_users'=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}"),
        'students_with_enrolments'=>(int)$wpdb->get_var("SELECT COUNT(DISTINCT user_id) FROM {$wpdb->prefix}sv_enrollments"),
        'total_enrolments'=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}sv_enrollments"),
        'by_status'=>$by,
        'subscribers'=>(int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}sv_subscribers")]; break; }
    case 'get_orders':{
      $days=max(1,min(365,(int)($args['days']??30)));
      $by=$wpdb->get_results("SELECT status,currency,COUNT(*) c,COALESCE(SUM(total_amount),0) total,MAX(date_created_gmt) latest FROM {$wpdb->prefix}wc_orders WHERE type='shop_order' GROUP BY status,currency",ARRAY_A);
      $recent=$wpdb->get_row($wpdb->prepare("SELECT COUNT(*) c,COALESCE(SUM(total_amount),0) total FROM {$wpdb->prefix}wc_orders WHERE type='shop_order' AND date_created_gmt>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL %d DAY)",$days),ARRAY_A);
      $res=['by_status'=>array_map(fn($r)=>['status'=>$r['status'],'currency'=>$r['currency'],'orders'=>(int)$r['c'],'total'=>round((float)$r['total'],2),'latest'=>$r['latest']],$by),
        'recent'=>['days'=>$days,'orders'=>(int)$recent['c'],'total'=>round((float)$recent['total'],2)],
        'note'=>'Legacy completed order total includes old orders and is not claimed as paid revenue.']; break; }
    case 'get_traffic':{
      if(!class_exists('SV_Full_Traffic')){ $res=['error'=>'full_traffic_unavailable']; break; }
      // Pure read: no log parsing, no transient, no DB write in MCP.
      $tz=new DateTimeZone('America/Toronto'); $now=new DateTimeImmutable('now',$tz);
      $today=$now->format('Y-m-d'); $d7=$now->modify('-6 days')->format('Y-m-d');
      $res=['label'=>'Aggregate only, cookies or no cookies, Chris/Muse views excluded, bots separate','timezone'=>'America/Toronto','updated'=>$now->format('Y-m-d H:i:s'),
        'today'=>SV_Full_Traffic::totals($today,$today),'last7d'=>SV_Full_Traffic::totals($d7,$today),'windows'=>['today'=>$today,'last7d'=>"$d7 to $today"]]; break; }
    case 'get_tool_usage':{
      $tz=new DateTimeZone('America/Toronto'); $now=new DateTimeImmutable('now',$tz);
      $today=$now->format('Y-m-d'); $d7=$now->modify('-6 days')->format('Y-m-d');
      $clean=fn($rows)=>array_map(fn($r)=>['tool'=>$r['dim_key'],'human_pageviews'=>(int)$r['hpv'],'bot_pageviews'=>(int)$r['bpv']],$rows);
      $all=$wpdb->get_results("SELECT dim_key,SUM(human_pageviews) hpv,SUM(bot_pageviews) bpv FROM {$wpdb->prefix}sv_ft_dim WHERE dim_type='tool' GROUP BY dim_key ORDER BY hpv DESC",ARRAY_A);
      $res=['last7d'=>class_exists('SV_Full_Traffic')?$clean(SV_Full_Traffic::top_dim('tool',$d7,$today,15)):[],'all_recorded'=>$clean($all)]; break; }
    case 'search_lessons':{
      $q=trim((string)($args['query']??'')); if($q===''){$res=['error'=>'query_required'];break;}
      $like='%'.$wpdb->esc_like($q).'%';
      $rows=$wpdb->get_results($wpdb->prepare("SELECT p.ID,p.post_title,pm.meta_value course_id FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id=p.ID AND pm.meta_key='_sv_course_id' WHERE p.post_type='sv_lesson' AND p.post_status='publish' AND p.post_title LIKE %s ORDER BY p.post_title LIMIT 20",$like),ARRAY_A);
      $res=['query'=>$q,'count'=>count($rows),'lessons'=>array_map(fn($r)=>['id'=>(int)$r['ID'],'title'=>html_entity_decode($r['post_title'],ENT_QUOTES),'course_id'=>$r['course_id']?(int)$r['course_id']:null],$rows)]; break; }
    case 'get_privileges':{
      $res=['agent'=>'Amara','level'=>'Elite Sales and Market Research (maximum internal privileges within Chris guardrails, 2026-12-28)',
        'privileges'=>['Full Skillzversity MCP tool menu','Live aggregate traffic/orders/students/courses/tool usage','Pipeline and funnel analysis with aggregate segment scoring','Market research: competitor/course/pricing watchlist and allowlisted public-source reading with citations','Community listening watchlist and value-first draft generation','Elite sales brain: discovery, objection handling, offer and pricing experiment proposals','Proactive study curriculum, memory, morning brief and noticed feed','Draft email / coupon / enrolment / experiment proposals queued approval-first'],
        'hard_limits'=>['Nothing external sends, posts or spends without Chris exact approval','Posting ceased until Chris resumes; no Telegram group posting','No social login impersonation, no Muse account access, no credentials or passwords','No invented leads, prices, results, testimonials or personal data; aggregate only','Main Skillzversity site isolation: read-only analysis, writes only via approval queue','Paused students held to Dec 29 trust gate decision']]; break; }
    case 'get_pipeline_analysis':{
      $users=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->users}");
      $students=(int)$wpdb->get_var("SELECT COUNT(DISTINCT user_id) FROM {$wpdb->prefix}sv_enrollments");
      $enr=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}sv_enrollments");
      $subs=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}sv_subscribers");
      $by=[]; foreach($wpdb->get_results("SELECT status,COUNT(*) c,COUNT(DISTINCT user_id) u FROM {$wpdb->prefix}sv_enrollments GROUP BY status",ARRAY_A) as $r)$by[$r['status']]=['enrolments'=>(int)$r['c'],'students'=>(int)$r['u']];
      $recentOrders=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders WHERE type='shop_order' AND date_created_gmt>=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 30 DAY)");
      $traffic=null;$tools=[];
      if(class_exists('SV_Full_Traffic')){ $tz=new DateTimeZone('America/Toronto');$now=new DateTimeImmutable('now',$tz);$today=$now->format('Y-m-d');$d7=$now->modify('-6 days')->format('Y-m-d');
        $traffic=['today'=>SV_Full_Traffic::totals($today,$today),'last7d'=>SV_Full_Traffic::totals($d7,$today)];
        $tools=array_map(fn($r)=>['tool'=>$r['dim_key'],'human_pageviews_7d'=>(int)$r['hpv']],SV_Full_Traffic::top_dim('tool',$d7,$today,10)); }
      $pct=fn($a,$b)=>$b>0?round(100*$a/$b,2):null;
      $res=['label'=>'Aggregate only. No personal data. No invented leads. Chris/Muse traffic excluded, bots separate.',
        'funnel'=>['registered_users'=>$users,'students_with_enrolments'=>$students,'total_enrolments'=>$enr,'subscribers'=>$subs,'orders_last_30d'=>$recentOrders,
          'registered_to_student_pct'=>$pct($students,$users),'enrolments_per_student'=>$students?round($enr/$students,2):null,
          'paused_share_pct'=>$pct($by['paused']['enrolments']??0,$enr),'active_share_pct'=>$pct($by['active']['enrolments']??0,$enr)],
        'by_status'=>$by,'traffic'=>$traffic,'career_tools_7d'=>$tools,
        'segment_scores_aggregate'=>[
          ['segment'=>'Subscribers who have not bought','size'=>$subs,'intent_score'=>45,'note'=>'Warm audience, value-first follow-up draft approval-first'],
          ['segment'=>'Active enrolments','size'=>$by['active']['enrolments']??0,'intent_score'=>70,'note'=>'Retention and next-course path'],
          ['segment'=>'Paused enrolments','size'=>$by['paused']['enrolments']??0,'intent_score'=>30,'note'=>'HOLD to Dec 29 trust gate, honest close before any selling'],
          ['segment'=>'Career Tools visitors','size'=>array_sum(array_column($tools,'human_pageviews_7d')),'intent_score'=>60,'note'=>'Tool pageviews 7d, not people; bridge tool outcome to course path']],
        'bottlenecks'=>['Distribution and activation, not catalogue size: traffic and tool usage must convert to registrations, then first paid order','Zero recent orders means offer, trust proof and follow-up cadence are the test surface, not more courses'],
        'next_experiments_propose_only'=>['Resume Builder outcome to Excel/Power BI path with one clear next step','Subscriber value-first Excel tip plus US$13.99 course draft, exact-text approval','Community helpful answers 9 to 1, drafts only while posting ceased']]; break; }
    case 'get_market_watchlist':{
      $res=['label'=>'Research watchlist only. Verify live on the source before quoting any competitor price or claim. Cite sources.',
        'competitor_categories'=>[
          ['name'=>'Udemy','angle'=>'Course marketplace pricing and Excel/Power BI/SQL/Python bestseller positioning','url'=>'https://www.udemy.com/'],
          ['name'=>'Coursera','angle'=>'Certificates, university brand trust, subscription pricing','url'=>'https://www.coursera.org/'],
          ['name'=>'DataCamp','angle'=>'Data-career subscription, interactive practice, projects','url'=>'https://www.datacamp.com/'],
          ['name'=>'ALX / African tech training','angle'=>'Africa career outcomes, cohort and community model','url'=>'https://www.alxafrica.com/']],
        'pricing_topics'=>['Excel/Power BI/SQL/Python entry price anchors','Bundle vs single course vs subscription','Pay-once lifetime access vs cohort pricing','Nigeria/Canada willingness to pay and USD framing'],
        'communities_listening_only'=>['Reddit r/excel','Reddit r/dataanalysis','Reddit r/DataAnalysisCareers','Reddit r/PowerBI','Quora data career questions','Nairaland career/education','Facebook Groups (rules first)'],
        'research_queries'=>['best Excel course for data analyst job price','Power BI course Nigeria Canada price','data analyst portfolio projects employers want','SQL course beginner projects certificate'],
        'study_sources'=>[['name'=>'Paul Graham Do Things That Dont Scale','url'=>'https://www.paulgraham.com/ds.html'],['name'=>'Y Combinator Startup School','url'=>'https://www.startupschool.org/'],['name'=>'HubSpot Sales Blog','url'=>'https://blog.hubspot.com/sales'],['name'=>'Y Combinator Library pricing/growth','url'=>'https://www.ycombinator.com/library']]]; break; }
    case 'fetch_public_source':{
      $url=trim((string)($args['url']??''));
      $allow=['paulgraham.com','ycombinator.com','startupschool.org','blog.hubspot.com','hubspot.com','udemy.com','coursera.org','datacamp.com','alxafrica.com','reddit.com','quora.com','nairaland.com','skillzversity.com'];
      $parts=parse_url($url); $host=strtolower($parts['host']??'');
      $okHost=false; foreach($allow as $d){ if($host===$d||str_ends_with($host,'.'.$d))$okHost=true; }
      if(($parts['scheme']??'')!=='https'||!$okHost){ $res=['error'=>'source_not_allowlisted','message'=>'Only HTTPS public sources on the research allowlist. No login, no private or credentialed pages.','allowlist'=>$allow]; break; }
      $ch=curl_init($url); curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_FOLLOWLOCATION=>1,CURLOPT_MAXREDIRS=>3,CURLOPT_TIMEOUT=>12,CURLOPT_CONNECTTIMEOUT=>6,
        CURLOPT_USERAGENT=>'AmaraResearch/1.0 Skillzversity market research (public source reading)',
        CURLOPT_HTTPHEADER=>($host==='skillzversity.com'||str_ends_with($host,'.skillzversity.com'))?['X-SV-Internal-Check: 1']:[]]);
      $html=curl_exec($ch); $code=curl_getinfo($ch,CURLINFO_RESPONSE_CODE); $final=curl_getinfo($ch,CURLINFO_EFFECTIVE_URL); curl_close($ch);
      $fhost=strtolower(parse_url($final,PHP_URL_HOST)??''); $fok=false; foreach($allow as $d){ if($fhost===$d||str_ends_with($fhost,'.'.$d))$fok=true; }
      if(!$html||$code>=400||!$fok){ $res=['error'=>'fetch_failed','http_code'=>$code,'url'=>$url,'note'=>'Say the source could not be read. Do not invent its contents.']; break; }
      $title=''; if(preg_match('/<title[^>]*>(.*?)<\/title>/is',$html,$m))$title=trim(html_entity_decode(strip_tags($m[1]),ENT_QUOTES));
      $txt=preg_replace('/<(script|style|noscript|svg)[^>]*>.*?<\/\1>/is',' ',$html);
      $txt=trim(preg_replace('/\s+/',' ',html_entity_decode(strip_tags($txt),ENT_QUOTES)));
      $res=['url'=>$final,'http_code'=>$code,'title'=>$title,'extract'=>substr($txt,0,6000),'chars'=>strlen($txt),'citation_required'=>true,
        'note'=>'Public source extract, summaries only, cite this URL, never copy long copyrighted text into outbound copy.']; break; }
    case 'register_build_for_uiux_vetting': case 'vet_build_uiux': case 'get_uiux_gate':{
      require_once '/home/elajremo/uiux-agent/lib/uiux-lib.php'; $st=sv_vera_load();
      if($name==='get_uiux_gate'){ $res=['gate'=>$st['gate'],'builds'=>array_values($st['builds'])]; break; }
      $id=sanitize_key($args['id']??'');
      if($name==='register_build_for_uiux_vetting'){
        $st['builds'][$id]=['id'=>$id,'name'=>sanitize_text_field($args['name']??$id),'url'=>esc_url_raw($args['url']??''),
          'industry'=>sanitize_key($args['industry']??'general'),'person_led'=>!empty($args['person_led']),
          'gate_status'=>'pending_vet','registered_at'=>gmdate('c')];
        sv_vera_save($st); $res=['ok'=>true,'build'=>$st['builds'][$id],'gate'=>'Must pass Vera vetting before live.']; break; }
      $url=$args['url']??($st['builds'][$id]['url']??'');
      $res=sv_vera_vet($url,sanitize_key($args['industry']??($st['builds'][$id]['industry']??'general')),
        !empty($args['person_led'])||!empty($st['builds'][$id]['person_led']));
      if($id&&isset($st['builds'][$id])){ $st['builds'][$id]['last_vet']=$res;
        $st['builds'][$id]['gate_status']=$res['gate']??'blocked'; sv_vera_save($st); }
      break; }
    case 'propose_experiment': case 'draft_email': case 'create_coupon': case 'enrol_student':{
      // V2: pending approval only. NEVER execute here.
      $item=['id'=>bin2hex(random_bytes(6)),'tool'=>$name,'agent'=>$agent,'args'=>$args,'status'=>'pending','created'=>gmdate('c'),
        'summary'=>sv_mcp_approval_summary($name,$args)];
      $all=sv_mcp_approvals(); array_unshift($all,$item); sv_mcp_save_approvals(array_slice($all,0,100));
      sv_mcp_log($agent,$name,true,'pending_approval '.$item['id']);
      return ['status'=>'pending_approval','approval_id'=>$item['id'],'executed'=>false,
        'message'=>'Queued for Chris approval in Agents app breaker panel. Nothing sent, created, enrolled or spent.'];
    }
    default: sv_mcp_log($agent,$name,false,'unknown_tool'); return ['error'=>'unknown_tool','tool'=>$name];
  }
  }catch(Throwable $e){ sv_mcp_log($agent,$name,false,$e->getMessage()); return ['error'=>'tool_failed','message'=>$e->getMessage()]; }
  sv_mcp_log($agent,$name,true);
  return $res;
}
function sv_mcp_approval_summary($tool,$a){
  if($tool==='draft_email')return 'Draft email to '.($a['to']??'(no recipient)').': '.($a['subject']??'');
  if($tool==='create_coupon')return 'Create coupon '.($a['code']??'').' at '.($a['percent_off']??'').'% off';
  if($tool==='enrol_student')return 'Enrol '.($a['email']??('user '.($a['user_id']??'?'))).' in course '.($a['course_id']??'?');
  if($tool==='propose_experiment')return 'Experiment: '.($a['title']??'').' | metric: '.($a['metric']??'');
  return $tool;
}
// Execution ONLY from breaker panel after Chris approval tap. draft_email approval stores draft, still does not send.
function sv_mcp_execute_approved($item){
  global $wpdb; $a=$item['args'];
  if($item['tool']==='draft_email'){
    $f=SV_MCP_DIR.'/mcp-email-drafts.json'; $d=file_exists($f)?json_decode(file_get_contents($f),true):[];
    $d[]=['at'=>gmdate('c'),'to'=>$a['to']??'','subject'=>$a['subject']??'','body'=>$a['body']??'','status'=>'approved_draft_not_sent'];
    file_put_contents($f,json_encode($d,JSON_PRETTY_PRINT));
    return 'Approved draft saved. Not sent. Sending still needs Chris exact-text approval.';
  }
  if($item['tool']==='create_coupon'){
    if(!class_exists('WC_Coupon'))return 'WooCommerce coupon class unavailable; nothing created.';
    $c=new WC_Coupon(); $c->set_code(sanitize_text_field($a['code'])); $c->set_discount_type('percent');
    $c->set_amount((float)$a['percent_off']); $c->save();
    return 'Coupon created: '.$c->get_code().' '.$a['percent_off'].'% off.';
  }
  if($item['tool']==='enrol_student'){
    $uid=(int)($a['user_id']??0);
    if(!$uid && !empty($a['email'])){ $u=get_user_by('email',sanitize_email($a['email'])); $uid=$u?$u->ID:0; }
    if(!$uid)return 'Student user not found; nothing enrolled.';
    $exists=$wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}sv_enrollments WHERE user_id=%d AND course_id=%d",$uid,(int)$a['course_id']));
    if($exists)return 'Already enrolled; no duplicate created.';
    $wpdb->insert($wpdb->prefix.'sv_enrollments',['user_id'=>$uid,'course_id'=>(int)$a['course_id'],'status'=>'active','enrolled_at'=>current_time('mysql'),'source'=>'mcp_approved','payment_status'=>'','enrolled_by'=>get_current_user_id()]);
    return 'Student enrolled in course '.(int)$a['course_id'].'.';
  }
  if($item['tool']==='propose_experiment'){
    $f=SV_MCP_DIR.'/mcp-experiments.json'; $d=file_exists($f)?json_decode(file_get_contents($f),true):[];
    $d[]=['at'=>gmdate('c'),'args'=>$a,'status'=>'approved_experiment_not_launched'];
    file_put_contents($f,json_encode($d,JSON_PRETTY_PRINT));
    return 'Experiment approved and saved. Not launched, sent, posted or spent. Launch still needs Chris exact approval.';
  }
  return 'Unknown approval tool; nothing executed.';
}
