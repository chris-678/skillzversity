<?php
// Create Social Ads Foundations draft course + lessons. Idempotent by slug.
$slug = 'social-ads-foundations-digital-marketing-associate';
$existing = get_page_by_path($slug, OBJECT, 'sv_course');
if ($existing) { echo "EXISTS {$existing->ID} {$existing->post_status}\n"; $course_id = $existing->ID; }
else {
  $course_id = wp_insert_post([
    'post_type'=>'sv_course','post_status'=>'draft','post_author'=>1,
    'post_title'=>'Social Ads Foundations: Digital Marketing Associate',
    'post_name'=>$slug,
    'post_excerpt'=>'Go from confused by Ads Manager to able to plan, build in draft, read, and report a paid social campaign like a junior digital marketing associate, with portfolio proof an employer or client can inspect.',
    'post_content'=>"<p>Social Ads Foundations trains you for the work of a junior digital marketing associate: plan a paid social campaign from a business goal, build it safely in draft, read the dashboard, and report results with evidence.</p>\n<p>Every module ends with a portfolio artifact: a funnel map, an asset audit, an audience brief, a creative teardown, a draft campaign pack, and a one-page client report. The capstone is a Launch-and-Learn Portfolio Campaign an employer or client can inspect.</p>\n<p>No guaranteed job or sales are promised. Draft building only in this course: no live spend is required to complete it.</p>",
  ], true);
  if (is_wp_error($course_id)) { echo "ERROR ".$course_id->get_error_message()."\n"; exit(1); }
  echo "COURSE $course_id draft\n";
}
update_post_meta($course_id,'_sv_instructor_id',1);
update_post_meta($course_id,'_sv_short_desc','Plan, build in draft, read, and report paid social campaigns with portfolio proof.');
update_post_meta($course_id,'_sv_level','beginner');
// No price / no product: draft only until Chris verdict.
delete_post_meta($course_id,'_sv_product_id');
update_post_meta($course_id,'_sv_price_type','paid');

// Import media (idempotent by filename search)
function saf_import($file,$title){
  global $wpdb;
  $base = basename($file);
  $id = $wpdb->get_var($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key='_wp_attached_file' AND meta_value LIKE %s LIMIT 1", '%'.$wpdb->esc_like($base)));
  if ($id) { echo "MEDIA EXISTS $id $base ".wp_get_attachment_url($id)."\n"; return (int)$id; }
  require_once ABSPATH.'wp-admin/includes/media.php';
  require_once ABSPATH.'wp-admin/includes/file.php';
  require_once ABSPATH.'wp-admin/includes/image.php';
  $id = media_handle_sideload(['name'=>$base,'tmp_name'=>$file], 0, $title);
  if (is_wp_error($id)) { echo "MEDIA ERROR $base ".$id->get_error_message()."\n"; return 0; }
  echo "MEDIA $id $base ".wp_get_attachment_url($id)."\n"; return (int)$id;
}
// copy because sideload moves file
@mkdir('/tmp/saf-import'); foreach (glob('/tmp/saf-import/*') as $f) { if (is_file($f) && substr($f,-4)!=='.php') copy($f, '/tmp/saf-import/'.basename($f)); }
$v11 = saf_import('/tmp/saf-import/lesson-1-1-attention-economy.mp4','Lesson 1.1 The Attention Economy');
$t11 = saf_import('/tmp/saf-import/thumbnail-lesson-1-1.png','Lesson 1.1 thumbnail');
$v12 = saf_import('/tmp/saf-import/lesson-1-2-campaigns-ad-sets-ads.mp4','Lesson 1.2 Campaigns Ad Sets Ads');
$t12 = saf_import('/tmp/saf-import/thumbnail-lesson-1-2.png','Lesson 1.2 thumbnail');
$c11 = saf_import('/tmp/saf-import/captions-lesson-1-1.srt','Lesson 1.1 captions');
$c12 = saf_import('/tmp/saf-import/captions-lesson-1-2.srt','Lesson 1.2 captions');
$s11 = saf_import('/tmp/saf-import/script-lesson-1-1.md','Lesson 1.1 script');
$s12 = saf_import('/tmp/saf-import/script-lesson-1-2.md','Lesson 1.2 script');
if ($t11) set_post_thumbnail($course_id,$t11);

$modules = [
 ['Module 1: How paid social really works','Explain the auction, hierarchy, objective, and metrics in interview language.',[
   ['1.1 The Attention Economy','video',$v11,$t11,344,'Explain what advertisers buy. Practice: map one feed ad to auction inputs. Proof: one-paragraph teardown.'],
   ['1.2 Campaign Hierarchy Demystified','video',$v12,$t12,306,'Build campaign, ad set, and ad in draft and state the decision each level owns. Practice: Toronto bakery draft. Proof: hierarchy, targeting, preview, and discard screenshots.'],
   ['1.3 Objectives and the Funnel','text',0,0,0,'Choose an objective from a business goal. Practice: decision tree, five scenarios. Proof: funnel map draft. Coming soon.'],
   ['1.4 The Metrics That Matter','text',0,0,0,'Calculate CPM, CTR, CPC, CPA, ROAS, and frequency; reject vanity metrics. Proof: metrics table with verdict. Coming soon.'],
   ['1.5 Project: Funnel Map','text',0,0,0,'Project: one-page funnel map for one real business — objective, audience, metric. Coming soon.'],
 ]],
 ['Module 2: Setting up for success','Audit assets safely before any spend.',[
   ['2.1 Business Assets Without the Headache','text',0,0,0,'Separate personal and client assets; least-privilege permissions. Proof: asset audit sheet. Coming soon.'],
   ['2.2 Tracking Foundations','text',0,0,0,'Explain pixel events and test before spend. Proof: tracking checklist. Coming soon.'],
   ['2.3 Policy, Quality, and Staying Out of Trouble','text',0,0,0,'Pre-launch compliance check. Proof: policy checklist. Coming soon.'],
   ['2.4 Budgets, Billing, and Safety Rails','text',0,0,0,'Draft budget guardrails; no live spend in this course. Proof: safety plan. Coming soon.'],
   ['2.5 Project: Asset Setup Audit','text',0,0,0,'Project: completed asset audit with risks named. Coming soon.'],
 ]],
 ['Module 3: Audiences that find buyers','Write an audience brief with exclusions and consent.',[
   ['3.1 Who Are You Actually Talking To?','text',0,0,0,'Translate a persona into targeting. Proof: audience brief section. Coming soon.'],
   ['3.2 Custom Audiences From Your Own Data','text',0,0,0,'Consent and hygiene for custom audiences. Proof: audience source table. Coming soon.'],
   ['3.3 Lookalikes and Expansion','text',0,0,0,'Seed quality, broad versus narrow. Proof: seed rationale. Coming soon.'],
   ['3.4 Exclusions and Audience Overlap','text',0,0,0,'Funnel exclusions and overlap plan. Coming soon.'],
   ['3.5 Project: Audience Brief','text',0,0,0,'Project: three audiences with rationale and exclusions. Coming soon.'],
 ]],
 ['Module 4: Creative that earns the click','Teardown ads and write variants.',[
   ['4.1 Anatomy of a Stopping Ad','text',0,0,0,'Hook, visual, promise, proof, call to action. Proof: labelled teardown. Coming soon.'],
   ['4.2 Formats and Placements','text',0,0,0,'Safe zones, mobile first. Proof: placement matrix. Coming soon.'],
   ['4.3 Copywriting for Social Ads','text',0,0,0,'Primary text, headline, call to action — five variants. Proof: copy sheet. Coming soon.'],
   ['4.4 UGC and Creator-Style Ads','text',0,0,0,'Creator briefing and rights. Proof: creator brief. Coming soon.'],
   ['4.5 Project: Creative Teardown','text',0,0,0,'Project: teardown three live ads and rewrite one. Coming soon.'],
 ]],
 ['Module 5: Launching your first campaign','Build a draft launch, test plan, read the dashboard, decide pause or scale.',[
   ['5.1 The Launch Blueprint','text',0,0,0,'Naming, objective, audience, placements, budget, schedule. Proof: blueprint. Coming soon.'],
   ['5.2 Testing Without Burning Money','text',0,0,0,'One variable at a time. Proof: test card. Coming soon.'],
   ['5.3 Reading the Dashboard Like a Pro','text',0,0,0,'Custom columns, breakdowns, delivery problems. Proof: diagnosis. Coming soon.'],
   ['5.4 Optimise, Pause, or Scale?','text',0,0,0,'Decision rules with scenarios. Proof: decision log. Coming soon.'],
   ['5.5 Project: Mock Launch in Draft','text',0,0,0,'Project: draft-only mock launch screenshots. Proof: draft pack. Coming soon.'],
 ]],
 ['Module 6: Reporting and your next step','Report to a client or boss and package your portfolio.',[
   ['6.1 The One-Page Client Report','text',0,0,0,'Goal, spend, result, insight, next action. Proof: one-page report. Coming soon.'],
   ['6.2 Common Beginner Traps','text',0,0,0,'Learning resets, tiny audiences, over-editing, early judging. Proof: trap audit. Coming soon.'],
   ['6.3 Your Portfolio and Job Toolkit','text',0,0,0,'Interview talking points. Proof: portfolio page and skills checklist. Coming soon.'],
   ['6.4 Where to Go Next','text',0,0,0,'Media buying, planning, creative, measurement. Proof: 30-day plan. Coming soon.'],
   ['6.5 Project: One-Page Report','text',0,0,0,'Project: report from a provided dataset, plus capstone Launch-and-Learn Portfolio Campaign. Coming soon.'],
 ]],
];

$curriculum = [];
foreach ($modules as $mod) {
  $items = [];
  foreach ($mod[2] as $l) {
    $lslug = sanitize_title($l[0]);
    $found = get_page_by_path($lslug, OBJECT, 'sv_lesson');
    if ($found && (int)get_post_meta($found->ID,'_sv_course_id',true) === (int)$course_id) {
      $lid = $found->ID; echo "LESSON EXISTS $lid {$l[0]}\n";
    } else {
      $lid = wp_insert_post(['post_type'=>'sv_lesson','post_status'=>'publish','post_author'=>1,
        'post_title'=>$l[0],'post_name'=>$lslug,'post_content'=>'<p>'.esc_html($l[5]).'</p>'], true);
      if (is_wp_error($lid)) { echo "LESSON ERROR {$l[0]} ".$lid->get_error_message()."\n"; continue; }
      echo "LESSON $lid {$l[0]}\n";
    }
    update_post_meta($lid,'_sv_course_id',$course_id);
    update_post_meta($lid,'_sv_lesson_type',$l[1]);
    update_post_meta($lid,'_sv_duration',(int)$l[4]);
    if ($l[2]) update_post_meta($lid,'_sv_video_url',wp_get_attachment_url($l[2]));
    if ($l[3]) set_post_thumbnail($lid,$l[3]);
    $items[] = ['type'=>'lesson','id'=>(int)$lid];
    if (strpos($l[0],'1.1 ')===0) { update_post_meta($lid,'_sv_captions_url',wp_get_attachment_url($c11)); update_post_meta($lid,'_sv_script_url',wp_get_attachment_url($s11)); }
    if (strpos($l[0],'1.2 ')===0) { update_post_meta($lid,'_sv_captions_url',wp_get_attachment_url($c12)); update_post_meta($lid,'_sv_script_url',wp_get_attachment_url($s12)); }
  }
  $curriculum[] = ['id'=>wp_generate_uuid4(),'title'=>$mod[0],'summary'=>$mod[1],'items'=>$items];
}
if (class_exists('SV_CPT')) { SV_CPT::save_curriculum($course_id,$curriculum); }
else { update_post_meta($course_id,'_sv_curriculum',wp_json_encode($curriculum)); }
echo "DONE course=$course_id status=".get_post_status($course_id)." modules=".count($curriculum)." lessons=".array_sum(array_map(fn($m)=>count($m['items']),$curriculum))."\n";
echo "ADMIN https://skillzversity.com/wp-admin/post.php?post=$course_id&action=edit\n";
echo "PREVIEW ".admin_url("post.php?post=$course_id&action=edit")."\n";
