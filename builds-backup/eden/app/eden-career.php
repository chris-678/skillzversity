<?php
// Eden Career Studio: Eden herself takes up every career task conversationally,
// gathers what she needs one focused question at a time, and produces the
// result inside Eden. The full Career Tools are also embedded in Eden as her
// workspace (same plugins, same data, same entitlements), never as a referral.
// Chris voice clarification 2026-12-29: no referral language as primary path.

function eden_career_flows(){
 return [
  'resume'=>['label'=>'Resume','verb'=>'build your resume with you',
   'opening'=>'Good, let us build your resume together, right here. I will ask a few focused questions, one at a time, then I will draft it from only what you tell me and your real course progress. Nothing invented, ever. If you already have a resume file, you can also paste or upload it in my workspace below and I will work from that.',
   'questions'=>[
    ['key'=>'target_role','q'=>'First, what role are you aiming for? Give me the exact job title you want employers to see you for.'],
    ['key'=>'experience','q'=>'Tell me about your most relevant experience: where you worked or what you did, and for how long. Plain words are fine, I will shape them.'],
    ['key'=>'achievements','q'=>'Now the part employers love: one or two results you are proud of, with numbers if you have them. If there are no numbers yet, tell me what improved because of your work.'],
    ['key'=>'skills','q'=>'Which skills do you honestly have today that fit this role? List them plainly, and I will match them against your Skillzversity progress too.'],
    ['key'=>'education','q'=>'What education or certificates should appear? Include anything in progress, and I will label it honestly as in progress.'],
    ['key'=>'job_description','q'=>'Last one: if you have a specific job advert in mind, paste its key requirements. If not, just say general and I will build a strong general version you can tailor later.'],
   ],
   'generate'=>'a complete, honest, ATS-friendly resume draft in plain text with sections: headline, professional summary, skills, experience with strong bullets, education. Use ONLY the student answers and real course progress supplied. Never invent employers, dates, numbers, skills or certificates. Where a number is missing, write a bracketed prompt like [add number] instead of inventing. End with: honest gaps to close, each linked to a named Skillzversity course from the catalogue when one truly fits, and one next action.'],
  'portfolio'=>['label'=>'Portfolio','verb'=>'build your portfolio with you',
   'opening'=>'Let us build your portfolio together, right here. I will gather your story one question at a time, then draft your portfolio content. When you are ready to publish, my workspace below holds your live portfolio site, and nothing goes public until you tap Publish yourself.',
   'questions'=>[
    ['key'=>'target_role','q'=>'What role or kind of work should your portfolio win for you?'],
    ['key'=>'headline','q'=>'In one line, how would you introduce yourself to an employer? Do not polish it, give me your raw version and I will sharpen it.'],
    ['key'=>'projects','q'=>'Tell me about one project or piece of work you can show: what it was, what you did, and what came out of it. Practice projects count, labelled honestly as practice.'],
    ['key'=>'skills','q'=>'Which skills should your portfolio prove? List the ones you can genuinely demonstrate.'],
    ['key'=>'links','q'=>'Any links I should feature, like GitHub, a Power BI report, or certificates? Paste them, or say none yet and we will plan what to add first.'],
   ],
   'generate'=>'complete portfolio content in plain text: headline, short bio, longer about section, skills list, one project entry written honestly (label practice work as practice), and a contact call to action. Use ONLY student answers and real course progress. Never invent projects, employers, results or links. End with: what to add next to make it stronger, and one next action.'],
  'jobs'=>['label'=>'Job search','verb'=>'run your job search with you',
   'opening'=>'Let us run your job search together, right here. I will learn exactly what you want, then build your search plan and set up tracking with you. I never apply on your behalf: you review and submit every application yourself, and I keep you honest and moving.',
   'questions'=>[
    ['key'=>'target_role','q'=>'What exact role are we hunting for? Title and level, for example junior data analyst.'],
    ['key'=>'location','q'=>'Where can you work: city, remote, hybrid, and are you open to relocating?'],
    ['key'=>'experience','q'=>'What is your strongest proof for this role so far: experience, projects, or course progress I should lean on?'],
    ['key'=>'constraints','q'=>'Any constraints I must respect: salary floor, work authorization, start date, or companies to avoid?'],
    ['key'=>'pace','q'=>'How many quality applications a week can you honestly sustain? We will build a pace you can keep, not a fantasy number.'],
   ],
   'generate'=>'a concrete job search plan in plain text: target role summary, where to search, search keywords, weekly pace with daily actions, tailoring checklist per application, tracking habits, and honest gaps to close with named Skillzversity courses when they truly fit. Use ONLY student answers and real progress. Never invent job listings, employers, salaries or deadlines. State clearly the student submits every application themselves. End with one next action for today.'],
  'interview'=>['label'=>'Interview prep','verb'=>'prepare you for interviews',
   'opening'=>'Let us prepare together, right here. I will ask about the role, then I will interview you one question at a time and coach every answer: what worked, one correction, and how to say it stronger.',
   'questions'=>[
    ['key'=>'target_role','q'=>'What role is the interview for, and at what kind of company if you know it?'],
    ['key'=>'experience','q'=>'What is the strongest experience you want them to remember? Give me the raw story.'],
    ['key'=>'worry','q'=>'Which question worries you most? We will practise that one first, together.'],
    ['key'=>'when','q'=>'When is the interview, or are we preparing ahead? Either is fine, it just sets our pace.'],
   ],
   'generate'=>'an interview preparation pack in plain text: likely questions for the stated role, a strong answer structure for the worried-about question using ONLY the student story supplied, questions the student can ask the employer, and a practice schedule. Never invent experience or company facts. End by inviting the student to answer the first practice question now, in chat.'],
  'linkedin'=>['label'=>'LinkedIn','verb'=>'improve your LinkedIn with you',
   'opening'=>'Let us improve your LinkedIn together, right here. You supply your own content, I never ask for your LinkedIn login and I never touch your account. I will draft copy-ready improvements you paste in yourself.',
   'questions'=>[
    ['key'=>'target_role','q'=>'What role do you want recruiters to find you for?'],
    ['key'=>'current_headline','q'=>'What does your headline say today? Paste it, or say blank if you have none.'],
    ['key'=>'experience','q'=>'Tell me your experience in plain words: roles, what you did, any results with numbers.'],
    ['key'=>'skills','q'=>'Which skills do you honestly want to be found for? List them, and I will choose keywords carefully, no stuffing.'],
   ],
   'generate'=>'copy-ready LinkedIn improvements in plain text: three headline options, an About section, experience bullets, a skills and keywords list, and a profile checklist. Use ONLY student answers and real course progress. Never invent employers, dates, numbers or skills. The student applies changes themselves; never claim anything was posted. End with one next action.'],
 ];
}

// Real, authorized career summary for this student only. Counts and status,
// never another learner's data. Missing tables report as not started.
function eden_career_summary($uid){
 global $wpdb; $p=$wpdb->prefix; $out=[];
 $count=function($table,$where='') use($wpdb,$p,$uid){
   $t=$p.$table;
   if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$t))!==$t) return null;
   return (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE user_id=%d {$where}",$uid));
 };
 $out['resume_saved']=$count('sv_resume_translations');
 $out['interview_sessions']=$count('svip_sessions');
 $out['jobs_tracked']=$count('svjt_jobs');
 $out['linkedin_reports']=$count('svlo_reports');
 $out['portfolio']=null;
 $t=$p.'svpb_portfolios';
 if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$t))===$t){
   $row=$wpdb->get_row($wpdb->prepare("SELECT slug,status,views FROM {$t} WHERE user_id=%d ORDER BY id DESC LIMIT 1",$uid),ARRAY_A);
   if($row) $out['portfolio']=['status'=>$row['status'],'slug'=>$row['slug'],
     'url'=>$row['status']==='published'?home_url('/portfolio/'.$row['slug'].'/'):null,'views'=>(int)$row['views']];
 }
 $out['eden_artifacts']=$count('sv_eden_career');
 return $out;
}

function eden_career_ack($tool,$key,$answer){
 $a=trim($answer);
 $short=mb_strlen($a)>90?mb_substr($a,0,90).'...':$a;
 $acks=[
  'target_role'=>'Good, that gives us a clear target: '.$short.'. A clear target is half the battle, and we will aim everything at it.',
  'experience'=>'Thank you, that is real material I can work with. Specific experience like that is exactly what employers trust.',
  'achievements'=>'Strong. Results like that are what separate a list of duties from proof of value, and I will put them where employers see them first.',
  'skills'=>'Honest skills, noted. I would rather build on what you truly have than decorate what you do not, employers can tell the difference.',
  'education'=>'Noted, and we will present it exactly as it stands. Honesty here protects you in every interview.',
  'job_description'=>'Perfect, now I know what we are aiming at. Tailoring to real requirements is how good candidates get shortlisted.',
  'headline'=>'Good raw material. Your voice is in there, my job is to sharpen it without making it sound like someone else.',
  'projects'=>'That is showable work, and showing beats telling every time. We will present it honestly and clearly.',
  'links'=>'Noted. Real links build trust fast, and we will feature the strongest ones first.',
  'location'=>'Clear boundaries help us search smart instead of wide. Noted.',
  'constraints'=>'Thank you for saying that plainly. Respecting your constraints keeps this search sustainable and honest.',
  'pace'=>'A pace you can keep beats a burst you cannot. We will build around that number.',
  'worry'=>'Good that you named it. The question you fear is usually the one worth practising first, and we will take it apart together.',
  'when'=>'That sets our pace nicely. We will use the time well, one answer at a time.',
  'current_headline'=>'Thank you, now I can see our starting point. Small headline changes make a real difference to being found.',
 ];
 return $acks[$key]??'Thank you, I have that noted, and it genuinely helps me do this properly for you.';
}

// Embedded workspace: the real Career Tool, inside Eden, same plugin backend.
function eden_career_tools(){
 return [
  'resume'=>['label'=>'Resume','shortcode'=>'[sv_resume_builder]','eden_line'=>'I build your resume with you here. Upload, paste, or answer my questions above.'],
  'portfolio'=>['label'=>'Portfolio','shortcode'=>'[sv_portfolio_builder]','eden_line'=>'I build your portfolio with you here. Nothing is public until you tap Publish.'],
  'jobs'=>['label'=>'Jobs','shortcode'=>'[sv_job_tracker]','eden_line'=>'We track and match jobs together here. You submit every application yourself.'],
  'agent'=>['label'=>'Career Agent','shortcode'=>'[sv_career_agent]','eden_line'=>'My agent watches job boards and queues matches for your approval. Never auto-apply.'],
  'interview'=>['label'=>'Interview','shortcode'=>'[sv_interview_practice]','eden_line'=>'We practise here by voice or typing, with honest grading on every answer.'],
  'linkedin'=>['label'=>'LinkedIn','shortcode'=>'[sv_linkedin_optimizer]','eden_line'=>'We improve your profile here with copy you paste in yourself. No login asked, ever.'],
 ];
}

// Replicate each plugin's own enqueue (they gate on their standalone page),
// so the embedded tool inside Eden loads its real assets and config.
function eden_career_enqueue($tool){
 $ajax=admin_url('admin-ajax.php'); $post=admin_url('admin-post.php');
 $guest=!is_user_logged_in();
 if($tool==='resume'){
   $base=plugins_url('sv-resume-builder/');
   wp_enqueue_style('svrb',$base.'assets/svrb.css',[],'1.5.0');
   wp_enqueue_script('svrb-pdfjs',$base.'assets/lib/pdf.min.js',[],'3.11.174',true);
   wp_enqueue_script('svrb-jszip',$base.'assets/lib/jszip.min.js',[],'3.10.1',true);
   wp_enqueue_script('svrb',$base.'assets/svrb.js',['svrb-pdfjs','svrb-jszip'],'1.5.0',true);
   wp_enqueue_style('svrb-noresume',$base.'assets/svrb-noresume.css',['svrb'],'1.5.0');
   wp_enqueue_script('svrb-noresume',$base.'assets/svrb-noresume.js',['svrb'],'1.5.0',true);
   wp_localize_script('svrb','SVRB',['ajaxUrl'=>$ajax,'exportUrl'=>$post,'nonce'=>wp_create_nonce('svrb_nonce'),
     'pdfWorker'=>$base.'assets/lib/pdf.worker.min.js','catalogueUrl'=>'https://skillzversity.com/courses/',
     'isGuest'=>$guest,'loginUrl'=>wp_login_url(home_url('/eden/?tool=resume')),
     'registerUrl'=>add_query_arg('redirect_to',home_url('/eden/?tool=resume'),wp_registration_url()),
     'guestDailyLimit'=>3,'partner'=>'','partnerToken'=>'']);
 }
 if($tool==='interview'){
   $base=plugins_url('sv-interview-practice/');
   wp_enqueue_style('svip',$base.'assets/svip.css',[],'1.3.1');
   wp_enqueue_script('svip',$base.'assets/svip.js',[],'1.3.1',true);
   wp_localize_script('svip','SVIP',['ajaxUrl'=>$ajax,'downloadUrl'=>$post,'nonce'=>wp_create_nonce('svip_nonce'),
     'isGuest'=>$guest,'loginUrl'=>wp_login_url(home_url('/eden/?tool=interview')),
     'registerUrl'=>add_query_arg('redirect_to',home_url('/eden/?tool=interview'),wp_registration_url()),
     'guestDailySessions'=>1,'partner'=>'',
     'tracks'=>class_exists('SVIP_Bank')?SVIP_Bank::tracks():[],
     'trackGroups'=>class_exists('SVIP_Bank')?SVIP_Bank::groups():[],
     'levels'=>class_exists('SVIP_Bank')?SVIP_Bank::levels():[],
     'rubric'=>class_exists('SVIP_AI')?SVIP_AI::RUBRIC:[]]);
 }
 if($tool==='jobs'||$tool==='agent'){
   $base=plugins_url('sv-job-tracker/');
   wp_enqueue_style('svjt',$base.'assets/svjt.css',[],'1.2.0');
   if($tool==='jobs'){
     wp_enqueue_script('svjt',$base.'assets/svjt.js',[],'1.2.0',true);
     $rb=plugins_url('sv-resume-builder/assets/lib/');
     wp_enqueue_script('svjt-pdfjs',$rb.'pdf.min.js',[],'1.2.0',true);
     wp_enqueue_script('svjt-jszip',$rb.'jszip.min.js',[],'1.2.0',true);
     wp_localize_script('svjt','SVJT_PDF_WORKER',$rb.'pdf.worker.min.js');
     wp_localize_script('svjt','SVJT',['ajaxUrl'=>$ajax,'exportUrl'=>$post,'nonce'=>wp_create_nonce('svjt_nonce'),
       'isGuest'=>$guest,'loginUrl'=>wp_login_url(home_url('/eden/?tool=jobs')),
       'registerUrl'=>add_query_arg('redirect_to',home_url('/eden/?tool=jobs'),wp_registration_url()),
       'resumeBuilderUrl'=>home_url('/eden/?tool=resume'),'interviewUrl'=>home_url('/eden/?tool=interview'),
       'guestDailyMatches'=>3,'partner'=>'']);
   } else {
     wp_enqueue_style('svca',$base.'assets/svca.css',['svjt'],'1.2.0');
     wp_enqueue_script('svca',$base.'assets/svca.js',[],'1.2.0',true);
     wp_localize_script('svca','SVCA',['ajaxUrl'=>$ajax,'exportUrl'=>$post,'nonce'=>wp_create_nonce('svjt_nonce'),
       'isGuest'=>$guest,'onTrackerPage'=>false,'loginUrl'=>wp_login_url(home_url('/eden/?tool=agent')),
       'registerUrl'=>add_query_arg('redirect_to',home_url('/eden/?tool=agent'),wp_registration_url()),
       'trackerUrl'=>home_url('/eden/?tool=jobs'),'resumeBuilderUrl'=>home_url('/eden/?tool=resume'),
       'interviewUrl'=>home_url('/eden/?tool=interview'),
       'trackGroups'=>class_exists('SVIP_Bank')?SVIP_Bank::groups():[],'partner'=>'']);
   }
 }
 if($tool==='portfolio'){
   $base=plugins_url('sv-portfolio-builder/');
   wp_enqueue_style('svpb',$base.'assets/svpb.css',[],'2.1.0');
   wp_enqueue_script('svpb',$base.'assets/svpb.js',[],'2.1.0',true);
   global $wpdb; $public='';
   $t=$wpdb->prefix.'svpb_portfolios';
   if(is_user_logged_in()&&$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$t))===$t){
     $slug=$wpdb->get_var($wpdb->prepare("SELECT slug FROM {$t} WHERE user_id=%d AND status='published' ORDER BY id DESC LIMIT 1",get_current_user_id()));
     if($slug)$public=home_url('/portfolio/'.$slug.'/');
   }
   wp_localize_script('svpb','SVPB',['ajax'=>$ajax,'nonce'=>wp_create_nonce('svpb_nonce'),
     'loggedIn'=>is_user_logged_in(),'loginUrl'=>wp_login_url(home_url('/eden/?tool=portfolio')),
     'registerUrl'=>home_url('/register/?redirect_to='.rawurlencode(home_url('/eden/?tool=portfolio'))),
     'partner'=>'','sampleUrl'=>home_url('/portfolio/sample-portfolio/'),
     'resumeUrl'=>home_url('/eden/?tool=resume'),'trackerUrl'=>home_url('/eden/?tool=jobs'),
     'publicUrl'=>$public,'isResumePage'=>false]);
 }
 if($tool==='linkedin'){
   $base=plugins_url('sv-linkedin-optimizer/');
   wp_enqueue_style('svlo',$base.'assets/svlo.css',[],'1.1.0');
   wp_enqueue_script('svlo',$base.'assets/svlo.js',[],'1.1.0',true);
   global $wpdb; $portfolio='';
   $t=$wpdb->prefix.'svpb_portfolios';
   if(is_user_logged_in()&&$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$t))===$t){
     $slug=$wpdb->get_var($wpdb->prepare("SELECT slug FROM {$t} WHERE user_id=%d AND status='published' ORDER BY id DESC LIMIT 1",get_current_user_id()));
     if($slug)$portfolio=home_url('/portfolio/'.$slug.'/');
   }
   wp_localize_script('svlo','SVLO_CFG',['ajax'=>$ajax,'nonce'=>wp_create_nonce('svlo_nonce'),
     'loggedIn'=>is_user_logged_in(),'loginUrl'=>wp_login_url(home_url('/eden/?tool=linkedin')),
     'partner'=>'','trackGroups'=>class_exists('SVLO')?SVLO::track_groups():[],
     'rubric'=>class_exists('SVLO')?SVLO::RUBRIC:[],'portfolioUrl'=>$portfolio,
     'downloadBase'=>admin_url('admin-post.php?action=svlo_download')]);
 }
}
