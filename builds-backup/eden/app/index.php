<?php
require_once dirname(__DIR__)."/wp-load.php";
header("X-Robots-Tag: noindex, nofollow");
header("Cache-Control: private, no-store");
$cfgfile="/home/elajremo/eden/config.json";
$cfg=file_exists($cfgfile)?(json_decode(file_get_contents($cfgfile),true)?:[]):[];
if(!($cfg["enabled"]??true)){echo "Eden is paused. Your courses, login and progress are unaffected.";exit;}
if(!is_user_logged_in()){wp_redirect(wp_login_url("https://skillzversity.com/eden/"));exit;}
$uid=get_current_user_id();
$pilot=get_user_meta($uid,"sv_eden_pilot",true)==="1";
if(($cfg["pilot_only"]??true)&&!current_user_can("manage_options")&&!$pilot){
 http_response_code(403);echo "Eden is in opt-in pilot. Students get Eden after Chris approves expansion.";exit;}
$nonce=wp_create_nonce("sv_eden");
require_once __DIR__."/eden-career.php";
$career_tools=eden_career_tools();
$tool=sanitize_key($_GET["tool"]??"resume");
if(!isset($career_tools[$tool]))$tool="resume";
eden_career_enqueue($tool);
?>
<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Eden, your Skillzversity mentor</title>
<?php wp_print_styles(); ?>
<style>
:root{--bg:#071633;--card:#ffffff;--ink:#10204a;--muted:#52638c;--line:#d7e1ff;--soft:#eef3ff;--blue:#0B3DFF;--orange:#FF7A00;--top-bg:#ffffff;--top-ink:#10204a;--top-line:#b9c9f5}
body.dark{--bg:#050b1d;--card:#0d1d42;--ink:#f2f6ff;--muted:#b9c7ea;--line:#2a3f74;--soft:#13295c;--top-bg:#13295c;--top-ink:#f2f6ff;--top-line:#7f9be0}
*{box-sizing:border-box}body{margin:0;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:var(--bg);color:var(--ink)}
.wrap{max-width:900px;margin:0 auto;padding:16px 14px 44px}
.hero{background:linear-gradient(135deg,#0A1F44,#0B3DFF 70%,#FF7A00 145%);color:#fff;border-radius:22px;padding:24px 20px}
.badge{display:inline-block;background:rgba(255,255,255,.16);padding:5px 12px;border-radius:999px;font-size:12px;text-transform:uppercase;letter-spacing:.06em}
h1{margin:10px 0 6px;font-size:34px}.sub{opacity:.94;line-height:1.55;margin:0}
.stats{display:flex;gap:8px;flex-wrap:wrap;margin-top:14px}.stat{background:rgba(255,255,255,.14);border-radius:12px;padding:8px 12px;font-size:13px}
.card{background:var(--card);color:var(--ink);border:1px solid var(--line);border-radius:20px;padding:18px;margin-top:14px}
.card h2{margin:0 0 10px;font-size:19px}.muted{color:var(--muted);font-size:14px;line-height:1.55}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px}
.tile{background:var(--soft);border:1px solid var(--line);border-radius:14px;padding:12px;font-size:14px;line-height:1.5}
.tile b{display:block;margin-bottom:4px}.tile a{color:var(--blue)}
#chat{display:flex;flex-direction:column;gap:10px;max-height:52vh;overflow:auto;padding:4px 2px}
.msg{max-width:86%;padding:11px 14px;border-radius:17px;line-height:1.55;white-space:pre-wrap;font-size:15px}
.eden{background:var(--soft);align-self:flex-start;border-bottom-left-radius:5px}
.you{background:linear-gradient(135deg,#0B3DFF,#0730b8);color:#fff;align-self:flex-end;border-bottom-right-radius:5px}
.chips{display:flex;gap:8px;flex-wrap:wrap;margin:12px 0}
button{font:inherit;cursor:pointer;border-radius:999px}
.chip{border:1px solid var(--line);background:var(--soft);color:var(--ink);padding:9px 13px;font-size:13px;min-height:40px}
.row{display:flex;gap:8px;flex-wrap:wrap}
input,textarea,select{font:inherit;color:var(--ink);background:var(--card);border:1px solid var(--line);border-radius:12px;padding:12px;width:100%}
.row input{flex:1;min-width:180px;border-radius:999px}
.primary{background:var(--orange);color:#fff;border:0;padding:0 20px;font-weight:700;min-height:46px}
.secondary{background:#0A1F44;color:#fff;border:0;padding:10px 16px;min-height:44px}
.ghost{background:transparent;color:var(--ink);border:1px solid var(--line);padding:9px 14px;min-height:42px}
label{font-size:13px;color:var(--muted);display:block;margin:10px 0 5px}
:focus-visible{outline:3px solid var(--orange);outline-offset:2px}
.top{display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:10px}
.top .ghost{background:var(--top-bg);color:var(--top-ink);border:1px solid var(--top-line);font-weight:600}
.top a{text-decoration:none}
.state{font-weight:700;text-transform:capitalize}
.career-tabs{display:flex;gap:8px;flex-wrap:wrap;margin:12px 0}
.career-tabs a{text-decoration:none}
.career-tab{border:1px solid var(--line);background:var(--soft);color:var(--ink);padding:10px 15px;font-size:14px;min-height:44px;font-weight:600}
.career-tab.active{background:linear-gradient(135deg,#0B3DFF,#0730b8);color:#fff;border-color:#0730b8}
.workspace{background:#fff;color:#10204a;border:1px solid var(--line);border-radius:16px;padding:10px;margin-top:12px;overflow-x:auto}
body.dark .workspace{background:#f7f9ff}
.result{white-space:pre-wrap;background:var(--soft);border:1px solid var(--line);border-radius:14px;padding:14px;line-height:1.6;font-size:14px;max-height:60vh;overflow:auto}
@media(max-width:480px){h1{font-size:28px}.msg{max-width:94%}.primary{flex:1}.workspace{padding:4px}}
</style></head><body><div class="wrap">
<div class="top"><button class="ghost" id="theme" aria-label="Toggle light and dark theme">Light / dark</button>
<span><button class="ghost" id="resume">Resume</button> <a href="https://skillzversity.com/my-learning/"><button class="ghost" aria-label="Close Eden and return to learning">Close</button></a></span></div>
<div class="hero"><span class="badge">Opt-in pilot preview</span><h1>Eden 🌱</h1>
<p class="sub">Your Skillzversity AI mentor. One Eden for every student, personalized from your own progress. Eden knows every course and walks with you from learning to resume, portfolio, job search and interview prep. Email: eden@skillzversity.com</p>
<div class="stats" id="stats"><span class="stat">Loading Eden knowledge…</span></div></div>

<section class="card" aria-labelledby="planH"><h2 id="planH">Your plan</h2>
<div id="planView" class="muted">Loading your plan…</div>
<label for="goal">Near-term goal</label><input id="goal" placeholder="Example: finish Excel Module 2">
<label for="nextTask">Next task</label><input id="nextTask">
<label for="minutes">Estimated minutes</label><input id="minutes" type="number" min="1" max="240" value="10">
<label for="finish">Finish condition</label><input id="finish" placeholder="I can explain it in my own words">
<p><button class="secondary" id="savePlan">Save plan</button></p><p class="muted" id="planMsg" role="status"></p></section>

<section class="card" aria-labelledby="chatH"><h2 id="chatH">Talk with Eden</h2>
<div id="chat" aria-live="polite"><div class="msg eden">Hello, I am Eden, your AI mentor. Ask me anything about any Skillzversity course, paste work for feedback, or tap a quick action. I answer from real course and progress data, and I will say plainly when evidence is missing.</div></div>
<div class="chips" role="group" aria-label="Quick actions">
<button class="chip" data-mode="explain_differently">Explain differently</button>
<button class="chip" data-mode="hint">Give me a hint</button>
<button class="chip" data-mode="check_work">Check my work</button>
<button class="chip" data-mode="challenge">Challenge me</button>
<button class="chip" data-mode="ten_minutes">I only have 10 minutes</button>
<button class="chip" data-ask="What is my plan?">What is my plan?</button>
<button class="chip" data-ask="Teach me pivot tables, which lesson?">Pivot tables</button>
</div>
<div class="chips" role="group" aria-label="Career tasks with Eden">
<button class="chip" data-career="resume">Build my resume with Eden</button>
<button class="chip" data-career="portfolio">Build my portfolio with Eden</button>
<button class="chip" data-career="jobs">Job search with Eden</button>
<button class="chip" data-career="interview">Interview prep with Eden</button>
<button class="chip" data-career="linkedin">Improve my LinkedIn with Eden</button>
</div>
<div class="row"><input id="in" placeholder="Ask Eden…" autocomplete="off" aria-label="Message Eden">
<button class="secondary" id="voice">Talk</button><button class="primary" id="send">Send</button></div>
<p class="muted">Plain text, no asterisks. Eden never invents jobs, salaries, completion or outcomes. Practice feedback is not formal grading.</p></section>

<section class="card" id="career" aria-labelledby="careerH"><h2 id="careerH">Career Studio, with Eden</h2>
<p class="muted">I take up every career task myself, right here with you. Tap a task and I will lead: I ask the questions, we build it together, and your result stays here for your review. Nothing is published, sent or submitted without your explicit tap. You never apply through me, you review and submit every application yourself.</p>
<p class="muted" id="careerSummary">Loading your career progress with me…</p>
<div class="chips" role="group" aria-label="Start a career task with Eden">
<button class="chip" data-career="resume">Resume with Eden</button>
<button class="chip" data-career="portfolio">Portfolio with Eden</button>
<button class="chip" data-career="jobs">Job search with Eden</button>
<button class="chip" data-career="interview">Interview with Eden</button>
<button class="chip" data-career="linkedin">LinkedIn with Eden</button>
</div>
<div id="careerResult"></div>
<h2 style="margin-top:20px">My workspace with you: <?php echo esc_html($career_tools[$tool]["label"]); ?></h2>
<p class="muted"><?php echo esc_html($career_tools[$tool]["eden_line"]); ?> This is the full working tool, inside Eden, using your same saved data.</p>
<nav class="career-tabs" aria-label="Career workspace">
<?php foreach($career_tools as $k=>$ct): ?>
<a href="?tool=<?php echo esc_attr($k); ?>#career"><button type="button" class="career-tab<?php echo $k===$tool?" active":""; ?>"<?php echo $k===$tool?" aria-current=\"page\"":""; ?>><?php echo esc_html($ct["label"]); ?></button></a>
<?php endforeach; ?>
</nav>
<div class="workspace"><?php echo do_shortcode($career_tools[$tool]["shortcode"]); ?></div>
</section>

<section class="card" aria-labelledby="practiceH"><h2 id="practiceH">Practice and skill evidence</h2>
<p class="muted">Course completion and demonstrated competence are separate. Watching lessons keeps skill evidence unchecked until you attempt a task.</p>
<label for="task">Practice task</label><select id="task"></select>
<p class="muted" id="taskPrompt"></p>
<label for="answer">Your answer and reasoning</label><textarea id="answer" rows="3"></textarea>
<label><input type="checkbox" id="usedHint" style="width:auto"> I used a hint (recorded as supported)</label>
<p><button class="secondary" id="submitAttempt">Submit attempt</button>
<button class="ghost" id="scheduleFollow">Schedule 3-day follow-up</button></p>
<p class="muted" id="attemptMsg" role="status"></p><div class="grid" id="skills"></div>
<p class="muted" id="recap"></p><div id="followups"></div></section>

<section class="card" aria-labelledby="projectH"><h2 id="projectH">Project feedback</h2>
<p class="muted">Paste text, a formula, a query or a project excerpt. Eden reviews only what you paste and labels it practice feedback unless an instructor rubric is supplied.</p>
<textarea id="excerpt" rows="5" placeholder="Paste your work excerpt here"></textarea>
<p><button class="secondary" id="feedback">Get practice feedback</button></p>
<div class="msg eden" id="feedbackOut" style="max-width:100%">Your feedback will appear here.</div>
<h2 style="margin-top:18px">Workplace simulations</h2><div class="grid" id="sims"></div></section>

<section class="card" aria-labelledby="memoryH"><h2 id="memoryH">What my mentor remembers</h2>
<p class="muted">Optional coaching memory only. Formal course records are separate and unchanged by these controls.</p>
<label for="notes">Coaching notes</label><textarea id="notes" rows="3"></textarea>
<label for="prefs">Preferences</label><input id="prefs" placeholder="Example: short answers, plain language">
<label><input type="checkbox" id="memoryOff" style="width:auto"> Memory off mode</label>
<p><button class="secondary" id="saveMemory">Save memory</button>
<button class="ghost" id="deleteNotes">Delete coaching note</button></p>
<p class="muted" id="memoryMsg" role="status"></p></section>

<section class="card" aria-labelledby="handoffH"><h2 id="handoffH">Handoffs, preview first</h2>
<label for="hkind">Send summary to</label><select id="hkind">
<option value="instructor">Instructor review</option><option value="interview">Interview Studio</option>
<option value="portfolio">Portfolio Builder</option><option value="resume">Resume Builder</option>
<option value="jobs">Job Tracker</option></select>
<label for="hsummary">Smallest useful summary</label><textarea id="hsummary" rows="3"></textarea>
<p><button class="secondary" id="previewHandoff">Preview handoff</button>
<button class="primary" id="confirmHandoff" disabled>Confirm handoff</button></p>
<p class="muted" id="handoffMsg" role="status">Nothing is shared until you preview and confirm. Declining means no transfer.</p>
<div class="grid" id="journey"></div></section>
</div>
<script>
const NONCE=<?php echo json_encode($nonce);?>, UID=<?php echo (int)$uid;?>;
const $=id=>document.getElementById(id);let hist=[],tasks=[],careerTool=null,careerReady=false;
if(localStorage.getItem('eden-theme')==='dark')document.body.classList.add('dark');
$('theme').onclick=()=>{document.body.classList.toggle('dark');localStorage.setItem('eden-theme',document.body.classList.contains('dark')?'dark':'light');};
async function api(action,body){const r=await fetch('api.php?action='+action,{method:body?'POST':'GET',
 headers:{'Content-Type':'application/json','X-WP-Nonce':NONCE},body:body?JSON.stringify(body):undefined});
 return r.json();}
function add(who,text){const d=document.createElement('div');d.className='msg '+(who==='you'?'you':'eden');d.textContent=text;$('chat').appendChild(d);$('chat').scrollTop=$('chat').scrollHeight;return d;}
function esc(s){const d=document.createElement('div');d.textContent=s??'';return d.innerHTML;}
async function load(){const d=await api('status');if(!d.ok){$('stats').innerHTML='<span class="stat">'+esc(d.message||d.error)+'</span>';return;}
 $('stats').innerHTML='<span class="stat">'+d.courses_known+' courses</span><span class="stat">'+d.lessons_known+' lessons</span>'+(d.mode?'<span class="stat">'+esc(d.mode)+'</span>':'')+
  d.progress.map(p=>'<span class="stat">'+esc(p.title)+': '+p.completed_lessons+' of '+p.total_lessons+'</span>').join('');
 const p=d.plan;$('goal').value=p.near_term_goal||'';$('nextTask').value=p.next_task||'';$('minutes').value=p.estimated_minutes||10;$('finish').value=p.finish_condition||'';
 $('planView').textContent='Next: '+p.next_task+' ('+(p.estimated_minutes||10)+' minutes). Done when: '+p.finish_condition;
 $('notes').value=d.memory.notes||'';$('prefs').value=d.memory.preferences||'';$('memoryOff').checked=!!d.memory.memory_off;
 tasks=d.practice_tasks;$('task').innerHTML=tasks.map(t=>'<option value="'+t.id+'">'+esc(t.skill)+'</option>').join('');showTask();
 $('skills').innerHTML=d.skills.map(s=>'<div class="tile"><b>'+esc(s.skill)+'</b><span class="state">'+esc(s.state)+'</span>'+(s.created_at?'<br>Last evidence: '+esc(s.created_at):'<br>No suitable attempt yet')+'</div>').join('');
 $('recap').textContent=d.weekly_recap;
 $('followups').innerHTML=d.followups_due.length?'<p class="muted">Follow-up due: '+d.followups_due.map(f=>esc(f.skill)).join(', ')+'. Try a fresh task above, answer not shown in advance.</p>':'';
 $('sims').innerHTML=d.simulations.map(s=>'<div class="tile"><b>'+esc(s.subject)+'</b>'+esc(s.brief)+'<br><span class="muted">'+esc(s.follow_up)+'</span></div>').join('');
 $('journey').innerHTML=d.journey.map(j=>'<div class="tile"><b>'+esc(j.stage)+'</b><a href="'+j.url+'">Do it with Eden</a></div>').join('');
 const c=d.career||{};const bits=[];
 if(c.resume_saved)bits.push(c.resume_saved+' saved resume version(s)');
 if(c.portfolio)bits.push('portfolio '+c.portfolio.status+(c.portfolio.url?' at '+c.portfolio.url:''));
 if(c.jobs_tracked)bits.push(c.jobs_tracked+' job(s) tracked');
 if(c.interview_sessions)bits.push(c.interview_sessions+' interview practice session(s)');
 if(c.linkedin_reports)bits.push(c.linkedin_reports+' LinkedIn report(s)');
 if(c.eden_artifacts)bits.push(c.eden_artifacts+' result(s) built with Eden');
 $('careerSummary').textContent=bits.length?('Where we stand together: '+bits.join(', ')+'. We build on this, we do not start from zero.'):'Where we stand together: nothing built yet, and that is a fine place to start. Tap a task above and I will lead, one question at a time.';
}
function showTask(){const t=tasks.find(x=>x.id===$('task').value);$('taskPrompt').textContent=t?t.prompt:'';}
$('task').onchange=showTask;
async function startCareer(tool){careerTool=tool;careerReady=false;
 document.getElementById('chatH').scrollIntoView({behavior:'smooth'});
 const wait=add('eden','I have got this, let me take it up with you…');
 try{const d=await api('career_start',{tool});wait.textContent=d.reply||d.error||'Please try again.';
  hist.push({who:'eden',text:wait.textContent});$('in').focus();}
 catch(e){wait.textContent='Connection hiccup, nothing is lost. Tap the task again and I will lead.';}}
async function careerAnswer(text){add('you',text);hist.push({who:'you',text});$('in').value='';
 const wait=add('eden','Thank you, noting that properly…');
 try{const d=await api('career_answer',{tool:careerTool,answer:text});
  wait.textContent=d.reply||d.error||'Please try again.';hist.push({who:'eden',text:wait.textContent});
  if(d.paused){careerTool=null;}
  if(d.ready){careerReady=true;
   const b=document.createElement('button');b.className='primary';b.textContent='Build it with Eden';
   b.style.marginTop='10px';b.onclick=()=>generateCareer(b);
   $('careerResult').innerHTML='';$('careerResult').appendChild(b);
   document.getElementById('career').scrollIntoView({behavior:'smooth'});}
 }catch(e){wait.textContent='Connection hiccup. Your answers are saved with me, send that again and we continue.';}
 $('chat').scrollTop=$('chat').scrollHeight;}
async function generateCareer(btn){btn.disabled=true;btn.textContent='Eden is building it with your answers…';
 try{const d=await api('career_generate',{tool:careerTool,confirm:true});
  if(d.ok){add('eden',d.reply);hist.push({who:'eden',text:d.reply});
   $('careerResult').innerHTML='<h3>'+esc(d.title)+'</h3><div class="result">'+esc(d.result)+'</div>'+
    '<p><a href="'+esc(d.download)+'"><button type="button" class="secondary">Download your result</button></a></p>'+
    '<p class="muted">Saved with Eden. Nothing published, sent or submitted. Tell me what to improve and I will revise it with you.</p>';
   careerTool=null;careerReady=false;load();}
  else{btn.disabled=false;btn.textContent='Build it with Eden';add('eden',d.reply||d.error||'Please try again.');}
 }catch(e){btn.disabled=false;btn.textContent='Build it with Eden';
  add('eden','Connection hiccup, your answers are saved. Tap Build it with Eden again and I will finish.');}}
document.querySelectorAll('[data-career]').forEach(b=>b.onclick=()=>startCareer(b.dataset.career));
async function ask(text,mode){if(!text.trim())return;
 if(careerTool&&!mode){return careerAnswer(text);}
 const low=text.toLowerCase();
 if(!mode&&/(build|make|write|improve|fix|help).*(resume|cv)/.test(low))return startCareer('resume');
 if(!mode&&/(build|make|create).*(portfolio|website)/.test(low))return startCareer('portfolio');
 if(!mode&&/(find|search|get).*(job|work)|job search/.test(low))return startCareer('jobs');
 if(!mode&&/interview/.test(low)&&/(prep|pract|help|ready)/.test(low))return startCareer('interview');
 if(!mode&&/linkedin/.test(low))return startCareer('linkedin');
 add('you',text);hist.push({who:'you',text});$('in').value='';
 localStorage.setItem('eden-draft-'+UID,'');
 const wait=add('eden','Eden is thinking…');
 try{const d=await api('chat',{message:text,history:hist,mode:mode||''});wait.textContent=d.reply||d.error||'Please try again.';hist.push({who:'eden',text:wait.textContent});}
 catch(e){wait.textContent='Connection hiccup. Your draft and progress are preserved. Please ask again.';}
 $('chat').scrollTop=$('chat').scrollHeight;}
$('send').onclick=()=>ask($('in').value);
$('in').addEventListener('keydown',e=>{if(e.key==='Enter')ask($('in').value);});
$('in').addEventListener('input',e=>localStorage.setItem('eden-draft-'+UID,e.target.value));
$('resume').onclick=()=>{$('in').value=localStorage.getItem('eden-draft-'+UID)||'';$('in').focus();
 add('eden','Welcome back. Recap: your plan and skill evidence are below. Unresolved point and next agreed action are in Your plan.');};
document.querySelectorAll('[data-mode]').forEach(b=>b.onclick=()=>ask(($('in').value||b.textContent),b.dataset.mode));
document.querySelectorAll('[data-ask]').forEach(b=>b.onclick=()=>ask(b.dataset.ask));
$('voice').onclick=()=>{const SR=window.SpeechRecognition||window.webkitSpeechRecognition;
 if(!SR){add('eden','Voice listening is not available in this browser. Type to me, or open Eden in Chrome.');return;}
 const rec=new SR();rec.lang='en-US';add('eden','Listening… speak now.');
 rec.onresult=e=>ask(e.results[0][0].transcript);rec.onerror=()=>add('eden','I did not catch that. Tap Talk and try again.');rec.start();};
$('savePlan').onclick=async()=>{const d=await api('memory_save',{goal:$('goal').value,plan:{near_term_goal:$('goal').value,next_task:$('nextTask').value,estimated_minutes:+$('minutes').value,finish_condition:$('finish').value}});
 $('planMsg').textContent=d.ok?'Plan saved. Completed evidence is kept when goals change.':(d.error||'Could not save.');load();};
$('submitAttempt').onclick=async()=>{const d=await api('attempt',{task_id:$('task').value,answer:$('answer').value,assistance:$('usedHint').checked?'hint':'independent'});
 $('attemptMsg').textContent=d.feedback?d.feedback+' State: '+d.state:(d.error||'Could not record.');load();};
$('scheduleFollow').onclick=async()=>{const t=tasks.find(x=>x.id===$('task').value);
 const d=await api('reminder',{op:'create',skill:t?t.skill:'Practice',days:3});
 $('attemptMsg').textContent=d.ok?'Follow-up scheduled in app in 3 days. No external message without opt-in.':(d.error||'Could not schedule.');};
$('feedback').onclick=async()=>{$('feedbackOut').textContent='Eden is reviewing only your pasted excerpt…';
 const d=await api('project_feedback',{excerpt:$('excerpt').value});$('feedbackOut').textContent=d.reply||d.error||'Please try again.';};
$('saveMemory').onclick=async()=>{const d=await api('memory_save',{notes:$('notes').value,preferences:$('prefs').value,memory_off:$('memoryOff').checked});
 $('memoryMsg').textContent=d.ok?'Memory saved. Formal course records unchanged.':(d.error||'Could not save.');};
$('deleteNotes').onclick=async()=>{const d=await api('memory_delete',{kind:'notes'});$('notes').value='';
 $('memoryMsg').textContent=d.ok?'Coaching note deleted. It will not appear in future coaching. Formal records unchanged.':(d.error||'Could not delete.');};
$('previewHandoff').onclick=async()=>{const d=await api('handoff_preview',{kind:$('hkind').value,summary:$('hsummary').value});
 if(d.ok){$('handoffMsg').textContent='Preview to '+d.preview.to+': '+d.preview.summary+' | Shared: '+d.preview.shared+' | Not shared: '+d.preview.not_shared;
 $('confirmHandoff').disabled=false;}else $('handoffMsg').textContent=d.error||'Could not preview.';};
$('confirmHandoff').onclick=async()=>{const d=await api('handoff_confirm',{kind:$('hkind').value,summary:$('hsummary').value,confirm:true});
 $('handoffMsg').textContent=d.ok?d.note+(d.url?' Open: '+d.url:''):(d.error||'Could not confirm.');$('confirmHandoff').disabled=true;};
load();
const START=<?php echo json_encode(sanitize_key($_GET["start"]??""));?>;
if(['resume','portfolio','jobs','interview','linkedin'].includes(START)){setTimeout(()=>startCareer(START),600);}
</script>
<?php wp_print_scripts(); ?>
</body></html>
