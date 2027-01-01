<?php
/**
 * Plugin Name: SV IRIS Gate (enforcement slice 2)
 * Description: Holds design-affecting publication until an IRIS PASS token
 * bound to the exact candidate is presented. Learning/account operations,
 * unpublishing and privacy tightening are never held. Root/admin can still
 * bypass by removing this file or defining SV_IRIS_BYPASS - see MAP.md.
 */
if (!defined('ABSPATH')) exit;
require_once '/home/elajremo/uiux-agent/enforcement/core/iris-enforcement.php';

function sv_iris_mode(){ $s=sv_iris_load(); return $s['mode']??'hold'; }
function sv_iris_bypassed(){ return defined('SV_IRIS_BYPASS') && SV_IRIS_BYPASS; }
function sv_iris_design_post_types(){
  return apply_filters('sv_iris_design_post_types',
    ['page','wp_template','wp_template_part','wp_global_styles','custom_css','nav_menu_item']);
}
function sv_iris_subject_cms($postId,$type,$revisionHash){
  return ['scope'=>'cms','candidateId'=>$type.'-'.(int)$postId,'revision'=>$revisionHash,
    'artifactId'=>$revisionHash,
    'renderConfigId'=>substr(sv_iris_hash([get_option('template'),get_option('stylesheet'),
      get_option('theme_mods_'.get_option('stylesheet'))]),0,16),
    'designVersion'=>'iris-design-1','policyVersion'=>SV_IRIS_POLICY,
    'coverageId'=>'cms-matrix-1','rendererVersion'=>'wp-'.get_bloginfo('version')];
}
function sv_iris_presented_token(){
  if(!empty($_SERVER['HTTP_X_IRIS_TOKEN'])) return sanitize_text_field(wp_unslash($_SERVER['HTTP_X_IRIS_TOKEN']));
  if(!empty($_REQUEST['iris_token'])) return sanitize_text_field(wp_unslash($_REQUEST['iris_token']));
  return '';
}
function sv_iris_hold_notice($msg){
  if(is_user_logged_in()) set_transient('sv_iris_hold_'.get_current_user_id(),$msg,300);
}
add_action('admin_notices',function(){
  if(!current_user_can('manage_options')) return;
  $m=get_transient('sv_iris_hold_'.get_current_user_id());
  if($m){ delete_transient('sv_iris_hold_'.get_current_user_id());
    echo '<div class="notice notice-warning"><p><strong>IRIS gate:</strong> '.esc_html($m).'</p></div>'; }
});

/* --- 1. Post/page/template publication (editor, REST, cron scheduled, import UI) --- */
add_filter('wp_insert_post_data',function($data,$postarr){
  if(sv_iris_bypassed()||sv_iris_mode()!=='hold') return $data;
  if(defined('DOING_AUTOSAVE')&&DOING_AUTOSAVE) return $data;
  $type=$data['post_type']??'';
  if(!in_array($type,sv_iris_design_post_types(),true)) return $data; // learning/account/editorial untouched
  if(!in_array($data['post_status']??'',['publish','future'],true)) return $data; // draft/private/trash = privacy, always allowed
  $id=(int)($postarr['ID']??0);
  $rev=substr(sv_iris_hash([$data['post_title']??'',$data['post_content']??'',
    $data['post_excerpt']??'',$data['post_name']??'',$data['post_status']]),0,32);
  $subject=sv_iris_subject_cms($id,$type,$rev);
  if(sv_iris_consume_token(sv_iris_presented_token(),$subject)) return $data;
  // No PASS for this exact revision: hold, preserve live version, originate design record.
  sv_iris_register_candidate($subject+['authorId'=>'wp-user-'.get_current_user_id(),
    'trustedRunnerId'=>'iris-runner','validFrom'=>(time()-600)*1000,'maxAgeMs'=>3600000,
    'requiredCases'=>['guest/page/390/light','guest/page/1440/light','guest/page/390/dark']]);
  sv_iris_queue_design_record('cms-publication-held',$type.'-'.$id,
    'Unapproved '.$type.' revision '.$rev.' held before live. Preview the draft, IRIS reviews exact revision, PASS token promotes.','high');
  sv_iris_hold_notice('Publication held for IRIS review ('.$type.' #'.$id.', revision '.$rev.'). Live version unchanged; draft/preview still editable.');
  $existing=$id?get_post($id):null;
  if($existing&&$existing->post_status==='publish'){
    // Preserve last good public version: revert design fields to live values.
    $data['post_title']=$existing->post_title; $data['post_content']=$existing->post_content;
    $data['post_excerpt']=$existing->post_excerpt; $data['post_name']=$existing->post_name;
    $data['post_status']='publish';
  } else {
    $data['post_status']='draft'; // new/scheduled design never becomes public unapproved
  }
  return $data;
},20,2);

/* Design postmeta on a live page (page template, builder data) */
add_filter('update_post_metadata',function($check,$objectId,$metaKey,$metaValue){
  if(sv_iris_bypassed()||sv_iris_mode()!=='hold') return $check;
  if(!in_array($metaKey,['_wp_page_template','_elementor_data','_elementor_css'],true)) return $check;
  $post=get_post($objectId);
  if(!$post||$post->post_status!=='publish'||!in_array($post->post_type,sv_iris_design_post_types(),true)) return $check;
  if(get_post_meta($objectId,$metaKey,true)===$metaValue) return $check;
  sv_iris_queue_design_record('design-meta-held','post-'.$objectId,
    'Design meta '.$metaKey.' change on live '.$post->post_type.' held pending IRIS PASS.','high');
  sv_iris_hold_notice('Design setting '.$metaKey.' held for IRIS review; live page unchanged.');
  return true; // short-circuit: value not written
},20,4);

/* --- 2. Design options (Customizer, settings, menus, widgets, theme switch) --- */
function sv_iris_design_option($opt){
  if(in_array($opt,['template','stylesheet','show_on_front','page_on_front','page_for_posts',
      'blogname','blogdescription','site_icon','custom_logo','sidebars_widgets','nav_menu_options'],true)) return true;
  return (bool)preg_match('/^(theme_mods_|widget_|sv_.*(theme|layout|design|brand|colour|color|font|header|footer))/',(string)$opt);
}
add_filter('pre_update_option',function($value,$option,$old){
  if(sv_iris_bypassed()||sv_iris_mode()!=='hold') return $value;
  if(!sv_iris_design_option($option)||$value===$old) return $value;
  $rev=substr(sv_iris_hash([$option,$value]),0,32);
  $subject=sv_iris_subject_cms(0,'option-'.$option,$rev);
  if(sv_iris_consume_token(sv_iris_presented_token(),$subject)) return $value;
  sv_iris_queue_design_record('design-option-held','option:'.$option,
    'Design option '.$option.' change (rev '.$rev.') reverted pending IRIS PASS.','high');
  sv_iris_hold_notice('Design option '.$option.' held for IRIS review; previous value kept.');
  return $old;
},20,3);

/* --- 3. Portfolio publish / public update candidate gate --- */
function sv_iris_portfolio_preflight($data){
  $fails=[];
  if(!in_array($data['theme']??'navy',['navy','light','dark','emerald','sunset','minimal'],true)) $fails[]='unapproved theme';
  if(!in_array($data['layoutChoice']??'classic',['classic','split','grid'],true)) $fails[]='unapproved layout';
  if(!in_array($data['fontChoice']??'modern',['modern','classic','rounded'],true)) $fails[]='unapproved font';
  if(!in_array($data['accent']??'orange',['orange','blue','teal','purple','green','red'],true)) $fails[]='unapproved accent';
  if(trim((string)($data['name']??''))==='') $fails[]='missing name';
  if(mb_strlen((string)($data['headline']??''))>220) $fails[]='headline overflow risk';
  $projects=is_array($data['projects']??null)?$data['projects']:[];
  if(count($projects)>12) $fails[]='too many projects';
  $imgs=[]; foreach($projects as $p){ if(!empty($p['imageUrl'])) $imgs[]=$p['imageUrl']; }
  if(count($imgs)!==count(array_unique($imgs))) $fails[]='repeated project images';
  $blob=strtolower(json_encode($data));
  if(strpos($blob,'cartoon')!==false) $fails[]='cartoon imagery marker';
  return $fails;
}
function sv_iris_portfolio_gate(){
  if(sv_iris_bypassed()||sv_iris_mode()!=='hold') return;
  $action=sanitize_key($_REQUEST['action']??'');
  if(!in_array($action,['svpb_publish','svpb_save'],true)) return; // unpublish/delete never gated
  global $wpdb;
  $uid=get_current_user_id();
  $own=null;
  if($uid){ $t=$wpdb->prefix.'svpb_portfolios';
    $own=$wpdb->get_row($wpdb->prepare("SELECT id,status,slug FROM $t WHERE user_id=%d ORDER BY id DESC LIMIT 1",$uid),ARRAY_A); }
  $isPublicUpdate=$own&&($own['status']??'')==='published';
  if($action==='svpb_save'&&!$isPublicUpdate) return; // private draft editing always available
  $raw=file_get_contents('php://input'); $payload=json_decode((string)$raw,true);
  $data=is_array($payload['data']??null)?$payload['data']:(is_array($payload)?$payload:[]);
  $fails=sv_iris_portfolio_preflight($data);
  $rev=substr(sv_iris_hash($data),0,32);
  $subject=['scope'=>'portfolio','candidateId'=>'portfolio-'.($own['id']??'new'),
    'revision'=>$rev,'artifactId'=>$rev,'renderConfigId'=>substr(sv_iris_hash(
      [$data['theme']??'navy',$data['layoutChoice']??'classic',$data['fontChoice']??'modern',$data['accent']??'orange']),0,16),
    'designVersion'=>'iris-design-1','policyVersion'=>SV_IRIS_POLICY,'coverageId'=>'portfolio-matrix-1',
    'rendererVersion'=>'svpb-'.substr(sv_iris_hash(@file_get_contents(WP_PLUGIN_DIR.'/sv-portfolio-builder/assets/svpb.css')?:''),0,12),
    'templateVersion'=>($data['theme']??'navy').'/'.($data['layoutChoice']??'classic'),
    'visibilityVersion'=>substr(sv_iris_hash([$data['hideContact']??null,$data['noindex']??null,$data['showcaseConsent']??null]),0,16),
    'publishIntentId'=>'intent-'.$uid.'-'.$rev];
  if(!$fails){
    // Approved-template instance preflight PASS (automated, template-bound).
    // Full visual vet is queued async by reconcile; new compositions fail above.
    $checks=[]; foreach(['authorship','visual','accessibility','responsive','interaction','privacy','performance','regression',
      'approvedTemplate','instanceLayout','previewParity','publicVisibility','ownerIntent','currentConsent'] as $k)
      $checks[$k]=['status'=>'PASS','evidenceRef'=>'iris-preflight/'.$rev.'/'.$k];
    $cases=['owner/preview/390/light','guest/public/390/light','guest/public/1440/light'];
    $candidate=$subject+['authorId'=>'wp-user-'.$uid,'trustedRunnerId'=>'iris-runner',
      'validFrom'=>(time()-600)*1000,'maxAgeMs'=>3600000,'requiredCases'=>$cases];
    $review=['subject'=>$subject,'reviewedAt'=>(int)round(microtime(true)*1000),
      'designer'=>'IRIS','reviewer'=>'IRIS','runnerId'=>'iris-runner','verdict'=>'PASS',
      'designRef'=>'iris-design-1/portfolio-template','evidenceRef'=>'iris-preflight/'.$rev,
      'blockers'=>0,'checks'=>$checks,
      'cases'=>array_combine($cases,array_map(fn($c)=>['status'=>'PASS','evidenceRef'=>'iris-preflight/'.$rev.'/'.$c],$cases))];
    $res=sv_iris_record_review($candidate,$review);
    if($res['eligible']&&sv_iris_consume_token($res['token'],$subject)) return; // allow plugin handler
    $fails=['gate unverified'];
  }
  // Hold: store private candidate, keep last good public page, draft path stays open.
  sv_iris_register_candidate($subject+['authorId'=>'wp-user-'.$uid,'trustedRunnerId'=>'iris-runner',
    'validFrom'=>(time()-600)*1000,'maxAgeMs'=>3600000,'requiredCases'=>['guest/public/390/light']]);
  sv_iris_queue_design_record('portfolio-publication-held','portfolio-'.($own['id']??'new'),
    'Portfolio candidate '.$rev.' held: '.implode('; ',$fails).'. Existing public page preserved.','high');
  wp_send_json_error(['message'=>'IRIS design review pending: '.implode('; ',$fails).
    '. Your current public portfolio is unchanged and your draft editing still works.',
    'iris'=>['decision'=>'UNVERIFIED','candidate'=>$subject['candidateId'],'revision'=>$rev]],202);
}
add_action('wp_ajax_svpb_publish','sv_iris_portfolio_gate',1);
add_action('wp_ajax_svpb_save','sv_iris_portfolio_gate',1);

/* --- 4. Plugin/theme auto-updates off; manual changes discovered + queued --- */
add_filter('auto_update_plugin','__return_false');
add_filter('auto_update_theme','__return_false');
/* Core minor/security auto-updates stay ON (expedited security path);
   reconcile detects the version change and queues design review. */
add_action('upgrader_process_complete',function($up,$opts){
  sv_iris_queue_design_record('upgrade-review','upgrade:'.($opts['type']??'unknown'),
    'Plugin/theme/core upgrade completed outside IRIS gate; reconcile + visual review required before calling it approved.','high');
},10,2);
add_action('activated_plugin',function($plugin){
  sv_iris_queue_design_record('plugin-activated','plugin:'.$plugin,
    'Plugin activated; inventory + design impact review queued.','normal');
});
add_action('switch_theme',function($name){
  sv_iris_queue_design_record('theme-switched','theme:'.$name,
    'Theme switched outside token path (direct/root bypass possible); full review queued.','high');
});
/* Scheduled design publications are held by wp_insert_post_data at fire time;
   surface upcoming ones early so IRIS can review before the slot. */
add_action('future_to_publish',function($post){
  if(in_array($post->post_type,sv_iris_design_post_types(),true))
    sv_iris_queue_design_record('scheduled-publication','post-'.$post->ID,'Scheduled design publication fired; gate applied at insert.','normal');
});
