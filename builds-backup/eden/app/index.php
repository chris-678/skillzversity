<?php
require_once dirname(__DIR__)."/wp-load.php";
header("X-Robots-Tag: noindex, nofollow");
if(!is_user_logged_in()){wp_redirect(wp_login_url("https://skillzversity.com/eden/"));exit;}
if(!current_user_can("manage_options")){http_response_code(403);echo "Eden is in private preview. Students get Eden after Chris approves the proof.";exit;}
?>
<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Eden, your Skillzversity mentor</title>
<style>
*{box-sizing:border-box}body{margin:0;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#071633;color:#fff}
.wrap{max-width:860px;margin:0 auto;padding:18px 16px 40px}
.hero{background:linear-gradient(135deg,#0A1F44,#0B3DFF 70%,#FF7A00 140%);border-radius:22px;padding:26px 22px;box-shadow:0 18px 40px rgba(0,0,0,.35)}
.badge{display:inline-block;background:rgba(255,255,255,.16);padding:5px 12px;border-radius:999px;font-size:12px;letter-spacing:.06em;text-transform:uppercase}
h1{margin:12px 0 6px;font-size:34px}.sub{opacity:.92;line-height:1.55;margin:0}
.stats{display:flex;gap:10px;flex-wrap:wrap;margin-top:16px}
.stat{background:rgba(255,255,255,.13);border-radius:14px;padding:10px 14px;font-size:14px}
.journey{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px;margin:18px 0}
.step{background:#0d2450;border:1px solid rgba(255,255,255,.14);border-radius:16px;padding:14px}
.step b{display:block;font-size:16px;margin-bottom:5px}.step span{font-size:13px;opacity:.85;line-height:1.45;display:block}
.step.current{border-color:#FF7A00;box-shadow:0 0 0 1px #FF7A00 inset}
.step a{color:#ffb26b;font-size:13px;text-decoration:none}
.card{background:#fff;color:#10204a;border-radius:20px;padding:18px;box-shadow:0 18px 40px rgba(0,0,0,.3)}
#chat{display:flex;flex-direction:column;gap:10px;max-height:52vh;overflow:auto;padding:4px 2px}
.msg{max-width:84%;padding:11px 14px;border-radius:17px;line-height:1.55;white-space:pre-wrap;font-size:15px}
.eden{background:#eef3ff;align-self:flex-start;border-bottom-left-radius:5px}
.you{background:linear-gradient(135deg,#0B3DFF,#0730b8);color:#fff;align-self:flex-end;border-bottom-right-radius:5px}
.chips{display:flex;gap:8px;flex-wrap:wrap;margin:12px 0}
.chip{border:1px solid #c9d6ff;background:#f4f7ff;color:#0B3DFF;border-radius:999px;padding:8px 13px;cursor:pointer;font-size:13px}
.row{display:flex;gap:8px}input{flex:1;padding:13px 15px;border:1px solid #c9d6ff;border-radius:999px;font-size:15px;outline:none}
button.send{background:#FF7A00;color:#fff;border:0;border-radius:999px;padding:0 20px;font-weight:700;cursor:pointer}
button.voice{background:#0A1F44;color:#fff;border:0;border-radius:999px;padding:0 16px;cursor:pointer}
.note{font-size:13px;opacity:.75;margin-top:14px;line-height:1.55}
</style></head><body><div class="wrap">
<div class="hero"><span class="badge">Private preview for Chris</span>
<h1>Eden 🌱</h1>
<p class="sub">Your Skillzversity mentor. Eden knows every course, knows your real progress, and walks with you from learning to resume, portfolio, job search and interview prep. Email: eden@skillzversity.com</p>
<div class="stats" id="stats"><span class="stat">Loading Eden knowledge…</span></div></div>
<div class="journey" id="journey"></div>
<div class="card">
<div id="chat"><div class="msg eden">Hello Chris, I am Eden. In this preview I am guiding you as a student on the Excel path, using real Skillzversity progress data. Ask me anything about any course, or tap a suggestion below. My one next step for you today: judge whether I feel like a mentor, not a chatbot.</div></div>
<div class="chips">
<button class="chip">What is my plan?</button>
<button class="chip">Teach me pivot tables, which lesson?</button>
<button class="chip">What courses do you know?</button>
<button class="chip">I finished Excel, what next?</button>
<button class="chip">Help me prepare for interviews</button>
</div>
<div class="row"><input id="in" placeholder="Ask Eden…" autocomplete="off">
<button class="voice" id="voice" title="Talk to Eden">🎙 Talk</button>
<button class="send" id="send">Send</button></div>
<p class="note">Proof slice rules: grounded in the real catalogue, cites lesson titles, never invents jobs, salaries or completion, plain text with no asterisks. Students see Eden only after your verdict. Email is opt-in, unsubscribe honoured, spam check on every send, sensitive topics escalate to you.</p>
</div></div>
<script>
const chat=document.getElementById('chat'),inp=document.getElementById('in');let hist=[];
function add(who,text){const d=document.createElement('div');d.className='msg '+(who==='you'?'you':'eden');d.textContent=text;chat.appendChild(d);chat.scrollTop=chat.scrollHeight;return d;}
fetch('api.php?action=status').then(r=>r.json()).then(d=>{
 document.getElementById('stats').innerHTML=
  '<span class="stat">'+d.courses_known+' courses known</span><span class="stat">'+d.lessons_known+' lessons known</span>'+
  '<span class="stat">Excel: '+d.excel_journey.completed_lessons+' of '+d.excel_journey.total_lessons+' lessons done</span>'+
  '<span class="stat">Next: '+(d.excel_journey.next_lesson||'—')+'</span>';
 document.getElementById('journey').innerHTML=d.journey.map(s=>
  '<div class="step '+s.state+'"><b>'+s.stage+'</b><span>'+s.detail+'</span><a href="'+s.url+'">Open →</a></div>').join('');
}).catch(()=>{document.getElementById('stats').innerHTML='<span class="stat">Could not load status</span>';});
async function ask(text){
 if(!text.trim())return;add('you',text);hist.push({who:'you',text});inp.value='';
 const wait=add('eden','Eden is thinking…');
 try{const r=await fetch('api.php?action=chat',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({message:text,history:hist})});
 const d=await r.json();wait.textContent=d.reply||d.error||'Please try again.';hist.push({who:'eden',text:wait.textContent});}
 catch(e){wait.textContent='Connection hiccup. Please ask again.';}
 chat.scrollTop=chat.scrollHeight;
}
document.getElementById('send').onclick=()=>ask(inp.value);
inp.addEventListener('keydown',e=>{if(e.key==='Enter')ask(inp.value);});
document.querySelectorAll('.chip').forEach(c=>c.onclick=()=>ask(c.textContent));
document.getElementById('voice').onclick=()=>{
 const SR=window.SpeechRecognition||window.webkitSpeechRecognition;
 if(!SR){add('eden','Voice listening is not available in this browser. Type to me, or open Eden in Chrome on your phone.');return;}
 const rec=new SR();rec.lang='en-US';rec.interimResults=false;
 add('eden','Listening… speak now.');
 rec.onresult=e=>ask(e.results[0][0].transcript);
 rec.onerror=()=>add('eden','I did not catch that. Tap Talk and try again.');
 rec.start();
};
</script></body></html>
