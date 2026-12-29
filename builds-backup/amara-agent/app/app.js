const D=window.SALES_DATA;const $=s=>document.querySelector(s);
let state=JSON.parse(localStorage.getItem('sv-sales-agent')||'{"on":true,"drafts":{},"rules":""}');
function save(){localStorage.setItem('sv-sales-agent',JSON.stringify(state));render()}
function render(){
 $('#onoff').textContent=state.on?'ON — draft-only':'OFF';
 $('#onoff').className='pill '+(state.on?'on':'off');
 $('#toggle').textContent=state.on?'Pause agent':'Turn agent on';
 $('#pipeline').innerHTML=D.pipeline.map(p=>`<div class="stat"><b>${p.value.toLocaleString()}</b><span>${p.label}</span></div>`).join('');
 $('#drafts').innerHTML=D.drafts.map(d=>{const s=state.drafts[d.id]||{};return `<article class="card">
  <div class="seg">${d.segment} · ${d.count}</div><h3>${d.title}</h3>
  <textarea id="t-${d.id}" rows="5">${s.body||d.body}</textarea>
  <div class="status">${s.status?('Status: '+s.status+(s.status==='approved'?' — not sent in v1':'')):'Awaiting your decision'}</div>
  <div class="row"><button class="approve" onclick="act('${d.id}','approved')">Approve</button>
  <button onclick="act('${d.id}','edited')">Save edit</button>
  <button class="reject" onclick="act('${d.id}','rejected')">Reject</button></div></article>`}).join('');
 $('#courses').innerHTML=D.courses.map(c=>`<div class="course"><span>${c.title}</span><b>US$${c.price}</b></div>`).join('');
 $('#activity').innerHTML=D.activity.map(a=>`<div class="act"><span>${a.when}</span>${a.what}</div>`).join('');
 if(state.rules)$('#rules').value=state.rules;
}
window.act=(id,status)=>{state.drafts[id]={status,body:document.getElementById('t-'+id).value,at:new Date().toISOString()};save()};
$('#toggle').onclick=()=>{state.on=!state.on;save()};
$('#saverules').onclick=()=>{state.rules=$('#rules').value;save();$('#rulesaved').textContent='Saved on this phone. Server job description updates after Chris confirms.'};
if('serviceWorker' in navigator)navigator.serviceWorker.register('sw.js');
render();

let chat=JSON.parse(localStorage.getItem('sv-sales-chat')||'[]');
function drawChat(){const el=document.getElementById('chat');if(!el)return;el.innerHTML=chat.map(m=>`<div style="align-self:${m.who==='you'?'flex-end':'flex-start'};background:${m.who==='you'?'#0b3d91':'#eef3fb'};color:${m.who==='you'?'#fff':'#07182e'};padding:10px 12px;border-radius:14px;max-width:88%">${m.text}</div>`).join('')||'<div class="status">I am Amara, your sales agent, Chris. Ask me for a report, or order a draft. Nothing sends without your approval.</div>';el.scrollTop=el.scrollHeight}
function reply(q){q=q.toLowerCase();
 if(['cool','ok','okay','nice','great','thanks','thank you'].includes(q.trim()))return 'Good. Give me a job, Chris: report, hot leads, or draft a promo for a course.';
 if(['hi','hello','hey'].includes(q.trim()))return 'Hello Chris. I am Amara, your sales agent. Ask me for a report, hot leads, or order a draft. Nothing sends without your approval.';
 if(q.includes('pause')||q.includes('stop')){state.on=false;save();return 'Paused. I will not draft or send anything until you turn me back on.'}
 if(q.includes('resume')||q.includes('turn on')||q.includes('start')){state.on=true;save();return 'I am on, draft-only. Nothing sends without your approval.'}
 if(q.includes('hot')||q.includes('lead'))return 'Honest count: 0 hot leads individually identified yet. Pipeline is 1,041 registered users, 1,117 subscribers, 702 paused enrolments. I need a real send channel approved by you to turn these into named hot leads.';
 if(q.includes('report')||q.includes('today')||q.includes('sales'))return 'Report: 843 enrolments, 74 active, 702 paused, 7 Resume Builder translations, spend US$0. Three drafts await your decision below. No payment or send recorded in v1.';
 if(q.includes('draft')||q.includes('promo')||q.includes('excel'))return 'Draft ready for your approval: Start with Excel, the career skill employers ask for. Skillzversity Data Analysis with Microsoft Excel is US$13.99, taught by a real instructor showing AI at work. Want the course link and full outline? I have not sent it.';
 if(q.includes('price')||q.includes('course'))return 'I sell from the real catalogue below: Excel US$13.99, Power BI US$13.99, Python US$14.99, and 11 more courses with real USD prices. I never invent prices.';
 if(q.includes('what can you'))return 'I can report pipeline, draft follow-ups and promos, prepare payment-link messages, and queue leads for your approval. I cannot send, post, or spend without you.';
 return 'I hear you, Chris. My v1 brain is still rule-based, so I understand sales commands best: report, hot leads, draft a promo, prices, pause, resume. Connect my AI brain and I will converse freely like the supervising assistant.'}
let pendingImage=null; // {mime,data,url} data=base64, url=dataURL for preview/history thumb
async function sendChat(textOverride){
 const i=document.getElementById('chatin');
 const v=(typeof textOverride==='string'?textOverride:i.value).trim();
 if(!v&&!pendingImage)return;
 const img=pendingImage; pendingImage=null; clearPreview();
 const msg={who:'you',text:v||'Please look at this image.'};
 if(img)msg.img=img.url;
 chat.push(msg); i.value=''; drawChat('smooth');
 const hist=chat.slice(0,-1).map(m=>({who:m.who,text:m.text}));
 try{
  const body={message:msg.text,history:hist};
  if(img)body.image={mime:img.mime,data:img.data};
  const r=await fetch('chat.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)});
  const d=await r.json();
  const ans=d.reply||(d.error==='no_brain'?reply(msg.text):d.error);
  chat.push({who:'agent',text:ans}); speak(ans);
 }catch(e){const ans=reply(msg.text);chat.push({who:'agent',text:ans});speak(ans)}
 try{localStorage.setItem('sv-sales-chat',JSON.stringify(chat))}catch(e){
  // Image thumbs can exceed storage; keep text history only.
  try{localStorage.setItem('sv-sales-chat',JSON.stringify(chat.map(m=>({who:m.who,text:m.text}))))}catch(_){}
 }
 drawChat('smooth');
}
function clearPreview(){const p=document.getElementById('imgpreview');if(p)p.hidden=true;const f=document.getElementById('imgfile');if(f)f.value=''}
function compressImage(file){
 return new Promise((resolve,reject)=>{
  const url=URL.createObjectURL(file);const im=new Image();
  im.onload=()=>{URL.revokeObjectURL(url);
   const max=1280;const scale=Math.min(1,max/Math.max(im.width,im.height));
   const c=document.createElement('canvas');
   c.width=Math.round(im.width*scale);c.height=Math.round(im.height*scale);
   c.getContext('2d').drawImage(im,0,0,c.width,c.height);
   const dataUrl=c.toDataURL('image/jpeg',0.82);
   resolve({mime:'image/jpeg',data:dataUrl.split(',')[1],url:dataUrl});
  };
  im.onerror=reject;im.src=url;
 });
}
document.getElementById('attach').onclick=()=>document.getElementById('imgfile').click();
document.getElementById('imgclear').onclick=()=>{pendingImage=null;clearPreview()};
document.getElementById('imgfile').addEventListener('change',async e=>{
 const f=e.target.files&&e.target.files[0];if(!f)return;
 if(!f.type.startsWith('image/')){setVoiceStatus('That file is not an image. Pick a photo or screenshot.');return}
 if(f.size>12*1024*1024){setVoiceStatus('Image is too large. Pick one under 12 MB.');return}
 try{pendingImage=await compressImage(f);
  document.getElementById('imgthumb').src=pendingImage.url;
  document.getElementById('imgpreview').hidden=false;
  document.getElementById('chatin').placeholder='Ask Amara about this image';
  document.getElementById('chatin').focus();
 }catch(_){setVoiceStatus('Could not read that image. Try another one.')}
});
/* Voice conversation: Web Speech API */
let voiceOn=localStorage.getItem('sv-amara-voice')==='1';
let recog=null,listening=false;
function setVoiceStatus(s){const el=document.getElementById('voicestatus');if(el)el.textContent=s||''}
function femaleVoice(){
 const vs=speechSynthesis.getVoices().filter(v=>/^en/i.test(v.lang));
 return vs.find(v=>/female|zira|samantha|aria|jenny|google uk english female|microsoft aria/i.test(v.name))
     || vs.find(v=>/google us english/i.test(v.name)) || vs[0] || null;
}

/* Natural voice: Gemini TTS via tts.php, browser voice only as fallback */
let amaraAudio=null, amaraAudioUrl=null, amaraSpeakGen=0;
function stopAmaraVoice(){
 amaraSpeakGen++;
 if(amaraAudio){try{amaraAudio.pause();amaraAudio.removeAttribute('src');amaraAudio.load()}catch(e){}amaraAudio=null}
 if(amaraAudioUrl){URL.revokeObjectURL(amaraAudioUrl);amaraAudioUrl=null}
 if('speechSynthesis' in window)speechSynthesis.cancel();
}
async function speakNatural(text,onDone,onFallback){
 const myGen=++amaraSpeakGen;
 const clean=String(text||'').replace(/[*#_`>]/g,'').trim();
 if(!clean){if(onDone)onDone();return}
 try{
  const r=await fetch('tts.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({text:clean})});
  if(!r.ok||!(r.headers.get('content-type')||'').includes('audio'))throw new Error('tts '+r.status);
  const blob=await r.blob();
  if(myGen!==amaraSpeakGen)return;
  if(amaraAudioUrl)URL.revokeObjectURL(amaraAudioUrl);
  amaraAudioUrl=URL.createObjectURL(blob);
  amaraAudio=new Audio(amaraAudioUrl);
  amaraAudio.onended=()=>{if(myGen===amaraSpeakGen&&onDone)onDone()};
  amaraAudio.onerror=()=>{if(myGen===amaraSpeakGen){if(onFallback)onFallback();speakBrowser(clean,onDone)}};
  await amaraAudio.play();
 }catch(e){
  if(myGen!==amaraSpeakGen)return;
  if(onFallback)onFallback();
  speakBrowser(clean,onDone);
 }
}
function speakBrowser(text,onDone){
 if(!('speechSynthesis' in window)){if(onDone)onDone();return}
 speechSynthesis.cancel();
 const u=new SpeechSynthesisUtterance(String(text).replace(/[*#_`>]/g,''));
 u.lang='en-US';u.rate=0.96;u.pitch=1.0;const v=femaleVoice();if(v)u.voice=v;
 u.onend=u.onerror=()=>{if(onDone)onDone()};
 speechSynthesis.speak(u);
}
function speak(text){
 if(!voiceOn||!text)return;
 const mic=document.getElementById('mic');
 mic.classList.add('speaking');setVoiceStatus('Amara is speaking. Tap the mic to stop her.');
 speakNatural(text,
  ()=>{mic.classList.remove('speaking');setVoiceStatus('')},
  ()=>setVoiceStatus('Natural voice unavailable, using phone voice. Tap the mic to stop her.'));
}
function updateVoiceToggle(){
 const b=document.getElementById('voicetoggle');if(!b)return;
 b.textContent='Voice replies: '+(voiceOn?'on':'off');
 b.classList.toggle('voice-on',voiceOn);
}
document.getElementById('voicetoggle').onclick=()=>{
 voiceOn=!voiceOn;localStorage.setItem('sv-amara-voice',voiceOn?'1':'0');updateVoiceToggle();
 if(voiceOn)speak('Voice replies are on, Chris. Tap the microphone and talk to me.');
 else stopAmaraVoice();
};
updateVoiceToggle();
if('speechSynthesis' in window)speechSynthesis.onvoiceschanged=()=>{};
document.getElementById('mic').onclick=()=>{
 const mic=document.getElementById('mic');
 if(amaraAudio||('speechSynthesis' in window&&speechSynthesis.speaking)){stopAmaraVoice();mic.classList.remove('speaking');setVoiceStatus('');return}
 if(listening&&recog){recog.stop();return}
 const SR=window.SpeechRecognition||window.webkitSpeechRecognition;
 if(!SR){setVoiceStatus('Voice input is not supported in this browser. Open the app in Chrome on Android to talk to Amara.');return}
 recog=new SR();recog.lang='en-US';recog.interimResults=true;recog.continuous=false;
 let finalText='';
 recog.onstart=()=>{listening=true;mic.classList.add('listening');setVoiceStatus('Listening… speak now, tap mic again to stop.')};
 recog.onresult=e=>{
  let interim='';
  for(const res of e.results){if(res.isFinal)finalText+=res[0].transcript;else interim+=res[0].transcript}
  document.getElementById('chatin').value=(finalText||interim).trim();
 };
 recog.onerror=e=>{setVoiceStatus(e.error==='not-allowed'?'Microphone permission was blocked. Allow the mic for skillzversity.com in Chrome settings, then tap again.':'Voice input stopped: '+e.error)};
 recog.onend=()=>{
  listening=false;mic.classList.remove('listening');
  const v=document.getElementById('chatin').value.trim();
  if(v){setVoiceStatus('');if(!voiceOn){voiceOn=true;localStorage.setItem('sv-amara-voice','1');updateVoiceToggle()}sendChat(v)}
  else setVoiceStatus('I did not hear anything. Tap the mic and try again.');
 };
 try{recog.start()}catch(_){setVoiceStatus('Could not start the microphone. Try again.')}
};
document.getElementById('brainsave').onclick=async()=>{const k=document.getElementById('brainkey').value.trim();const r=await fetch('chat.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({save_key:k})});const d=await r.json();document.getElementById('brainmsg').textContent=d.msg||d.error;document.getElementById('brainkey').value=''};
document.getElementById('chatsend').onclick=sendChat;
document.getElementById('chatin').addEventListener('keydown',e=>{if(e.key==='Enter')sendChat()});
drawChat();

// Polish v6: tabs, chips, chat bubbles
// v8: persist active tab across refresh; chat opens at latest message, not middle.
if('scrollRestoration' in history)history.scrollRestoration='manual';
const TABS=['chat','pipeline','drafts','more'];
let activeTab='chat';
function scrollChatToLatest(behavior){
 if(activeTab!=='chat')return;
 // Double rAF: wait for layout (hero, bubbles, composer) to settle, then
 // jump instantly to the true bottom so the latest message is fully
 // visible above the fixed composer. Smooth only for new messages.
 requestAnimationFrame(()=>requestAnimationFrame(()=>{
  const h=Math.max(document.documentElement.scrollHeight,document.body.scrollHeight);
  window.scrollTo({top:h,behavior:behavior||'auto'});
 }));
}
function showTab(name,opts){
 opts=opts||{};
 if(!TABS.includes(name))name='chat';
 activeTab=name;
 document.querySelectorAll('.tab').forEach(t=>t.classList.toggle('active',t.id==='tab-'+name));
 document.querySelectorAll('#bottomnav button').forEach(b=>b.classList.toggle('active',b.dataset.tab===name));
 document.body.classList.toggle('chat-open',name==='chat');
 try{localStorage.setItem('sv-agents-tab',name)}catch(e){}
 // replaceState updates the hash without the browser anchor-jumping to #tab-*
 try{history.replaceState(null,'','#'+name)}catch(e){}
 if(name==='chat'){scrollChatToLatest(opts.behavior)}
 else if(!opts.keepScroll){window.scrollTo({top:0,behavior:'auto'})}
}
document.querySelectorAll('#bottomnav button').forEach(b=>b.onclick=()=>showTab(b.dataset.tab));
window.addEventListener('hashchange',()=>{
 const h=location.hash.replace('#','');
 if(TABS.includes(h)&&h!==activeTab)showTab(h);
});
document.querySelectorAll('.chip').forEach(c=>c.onclick=()=>{document.getElementById('chatin').value=c.dataset.q;sendChat()});
const _draw=drawChat;
drawChat=function(behavior){
 const el=document.getElementById('chat');if(!el)return;
 // Hero greeting only for a fresh chat; with history it just pushes the
 // conversation down and makes the opening scroll position confusing.
 const hero=document.getElementById('hero');
 if(hero)hero.style.display=chat.length?'none':'';
 const esc=s=>String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;');
 const bubble=m=>`<div class="msgrow ${m.who==='you'?'you':'agent'}">${m.who==='you'?'':'<img class="msg-face" src="amara.webp?v=1" alt="Amara">'}<div class="msg ${m.who==='you'?'you':'agent'}">${m.img?`<img class="chat-img" src="${m.img}" alt="Image you sent Amara">`:''}${esc(m.text)}</div></div>`;
 el.innerHTML=chat.length?chat.map(bubble).join('')
 :bubble({who:'agent',text:'Hello Chris, I am Amara, your sales agent. Talk to me with the mic, send me an image with the + button, or ask for a report. Nothing sends without your approval.'});
 scrollChatToLatest(behavior);
};
// Restore last tab: URL hash wins, then saved tab, else Chat.
(function(){
 const h=location.hash.replace('#','');
 let saved='';try{saved=localStorage.getItem('sv-agents-tab')||''}catch(e){}
 const initial=TABS.includes(h)?h:(TABS.includes(saved)?saved:'chat');
 drawChat('auto');
 showTab(initial,{behavior:'auto'});
})();

async function loadTraffic(){const el=document.getElementById('livetraffic');if(!el)return;
 try{const r=await fetch('analytics.php',{credentials:'same-origin'});if(!r.ok)throw new Error(r.status);const d=await r.json();
  const card=(v,l)=>`<div class="stat"><b>${Number(v).toLocaleString()}</b><span>${l}</span></div>`;
  const list=(title,rows)=>rows&&rows.length?`<div class="card"><b>${title} (7 days)</b>`+rows.map(x=>`<div class="course"><span>${x.key||'(direct / none)'}</span><b>${x.human.toLocaleString()}</b></div>`).join('')+'</div>':'';
  el.innerHTML=`<section class="grid">${card(d.today.human_pageviews,'Pageviews today')}${card(d.today.est_uniques,'Est. visitors today')}${card(d.last24h.human_pageviews,'Pageviews last 24h')}${card(d.last7d.human_pageviews,'Pageviews last 7 days')}${card(d.last7d.est_uniques,'Est. visitors 7 days')}${card(d.today.bot_pageviews,'Bot pageviews today')}</section>
  <div class="status">Updated ${d.updated} Toronto · auto-refreshes every 60 seconds · aggregate only, no individual tracking</div>`
  +list('Top pages',d.top_pages)+list('Referrers',d.referrers)+list('Countries',d.countries)+list('Devices',d.devices)+list('Career Tools usage',d.tools);
 }catch(e){el.innerHTML='<div class="note">Live traffic could not load right now. It will retry in 60 seconds.</div>'}}
loadTraffic();setInterval(loadTraffic,60000);

/* v10 Call Amara: continuous in-app voice call loop */
(function(){
 const $id=id=>document.getElementById(id);
 const screen=$id('callscreen'); if(!screen)return;
 let inCall=false, muted=false, speaker=true, gen=0, recogCall=null, timerInt=null, startedAt=0, busy=false, captionsOn=localStorage.getItem('sv-amara-captions')==='1';
 function setStatus(s){$id('callstatus').textContent=s;
  const f=$id('callface');f.classList.toggle('speaking',/speaking/i.test(s));f.classList.toggle('listening',/listening/i.test(s));
  screen.classList.toggle('speaking',/speaking/i.test(s));screen.classList.toggle('listening',/listening/i.test(s));}
 function applyCaptions(){
  $id('callcaptions').hidden=!captionsOn;
  screen.classList.toggle('captions-on',captionsOn);
  $id('callcaptionsbtn').textContent='Captions: '+(captionsOn?'on':'off');
 }
 function caption(who,text,replaceLast){
  const box=$id('callcaptions');
  if(replaceLast&&box.lastElementChild&&box.lastElementChild.dataset.live==='1'){
   box.lastElementChild.innerHTML='<b>'+(who==='you'?'You':'Amara')+'</b>'+text.replace(/</g,'&lt;');
  }else{
   const d=document.createElement('div');d.className='cap '+who;if(replaceLast)d.dataset.live='1';
   d.innerHTML='<b>'+(who==='you'?'You':'Amara')+'</b>'+String(text).replace(/</g,'&lt;');box.appendChild(d);
  }
  box.scrollTop=box.scrollHeight;
 }
 function clearLive(){const box=$id('callcaptions');const l=box.querySelector('[data-live="1"]');if(l)l.removeAttribute('data-live');}
 function tick(){const s=Math.floor((Date.now()-startedAt)/1000);
  $id('calltimer').textContent=String(Math.floor(s/60)).padStart(2,'0')+':'+String(s%60).padStart(2,'0');}
 async function askBrain(text){
  chat.push({who:'you',text});drawChat('auto');
  const hist=chat.slice(0,-1).map(m=>({who:m.who,text:m.text}));
  let ans;
  try{const r=await fetch('chat.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({message:text,history:hist,mode:'call'})});
   const d=await r.json();ans=d.reply||(d.error==='no_brain'?reply(text):d.error);
  }catch(e){ans=reply(text)}
  chat.push({who:'agent',text:ans});
  try{localStorage.setItem('sv-sales-chat',JSON.stringify(chat.map(m=>({who:m.who,text:m.text}))))}catch(e){}
  drawChat('auto');return ans;
 }
 function speakCall(text,myGen){
  caption('agent',text);
  if(!speaker){setStatus(muted?'Muted':'Listening… speak now');if(!muted)listen(myGen);return}
  setStatus('Amara is speaking… tap Talk to interrupt');
  speakNatural(text,
   ()=>{if(inCall&&myGen===gen&&!busy){if(muted)setStatus('Muted');else listen(myGen)}},
   ()=>{if(inCall&&myGen===gen)setStatus('Natural voice unavailable, using phone voice… tap Talk to interrupt')});
 }
 function listen(myGen){
  if(!inCall||myGen!==gen||muted||busy)return;
  const SR=window.SpeechRecognition||window.webkitSpeechRecognition;
  if(!SR){setStatus('Voice not supported here');caption('agent','Voice calls need Chrome on Android. Open skillzversity.com/agents in Chrome, allow the microphone, then tap Call again.');return}
  recogCall=new SR();recogCall.lang='en-US';recogCall.interimResults=true;recogCall.continuous=false;
  let finalText='',handled=false;
  recogCall.onstart=()=>setStatus('Listening… speak now');
  recogCall.onresult=e=>{
   let interim='';
   for(const res of e.results){if(res.isFinal)finalText+=res[0].transcript;else interim+=res[0].transcript}
   const shown=(finalText||interim).trim();if(shown)caption('you',shown,true);
  };
  recogCall.onerror=e=>{
   if(!inCall||myGen!==gen)return;
   if(e.error==='not-allowed'||e.error==='service-not-allowed'){
    setStatus('Microphone blocked');
    caption('agent','I cannot hear you, Chris. Allow the microphone for skillzversity.com in Chrome settings, then end this call and tap Call again.');
   }else if(e.error==='no-speech'||e.error==='aborted'){
    /* onend will restart listening */
   }else setStatus('Listening… speak now');
  };
  recogCall.onend=async()=>{
   if(!inCall||myGen!==gen||handled)return;handled=true;
   const v=finalText.trim()||'';
   clearLive();
   if(muted){setStatus('Muted');return}
   if(!v){setTimeout(()=>listen(myGen),350);return}
   busy=true;setStatus('Amara is thinking…');
   const ans=await askBrain(v);busy=false;
   if(inCall&&myGen===gen)speakCall(ans,myGen);
  };
  try{recogCall.start()}catch(e){setTimeout(()=>listen(myGen),600)}
 }
 function startCall(){
  const SR=window.SpeechRecognition||window.webkitSpeechRecognition;
  inCall=true;muted=false;speaker=true;busy=false;gen++;const myGen=gen;
  screen.hidden=false;document.body.style.overflow='hidden';
  $id('callcaptions').innerHTML='';applyCaptions();startedAt=Date.now();tick();clearInterval(timerInt);timerInt=setInterval(tick,1000);
  $id('callmute').classList.remove('off');$id('callmute').innerHTML='<span>🎙️</span>Mute';
  $id('callspeaker').classList.remove('off');
  stopAmaraVoice();
  if(listening&&recog){try{recog.stop()}catch(e){}}
  setStatus('Connecting…');
  setTimeout(()=>{if(inCall&&myGen===gen)
   speakCall(latestProactive?('Hello Chris, this is Amara. Quick update: '+latestProactive.title+'. I am listening. What are we selling today?'):'Hello Chris, this is Amara. I am listening. What are we selling today?',myGen)},500);
  if(!SR)caption('agent','Note: this browser may not support voice recognition. Chrome on Android works best.');
 }
 function endCall(){
  inCall=false;gen++;busy=false;clearInterval(timerInt);
  if(recogCall){try{recogCall.abort()}catch(e){}recogCall=null}
  stopAmaraVoice();
  screen.hidden=true;document.body.style.overflow='';
  setVoiceStatus('Call ended.');
 }
 $id('callbtn').onclick=startCall;
 $id('callend').onclick=endCall;
 $id('callmute').onclick=()=>{
  muted=!muted;
  $id('callmute').classList.toggle('off',muted);
  $id('callmute').innerHTML=muted?'<span>🔇</span>Unmute':'<span>🎙️</span>Mute';
  if(muted){if(recogCall){try{recogCall.abort()}catch(e){}}setStatus('Muted')}
  else if(!busy&&!amaraAudio&&!speechSynthesis.speaking)listen(gen);
 };
 $id('callspeaker').onclick=()=>{
  speaker=!speaker;$id('callspeaker').classList.toggle('off',!speaker);
  if(!speaker){stopAmaraVoice();if(!muted&&!busy)listen(gen)}
 };
 $id('callcaptionsbtn').onclick=()=>{
  captionsOn=!captionsOn;localStorage.setItem('sv-amara-captions',captionsOn?'1':'0');applyCaptions();
 };
 $id('calltalk').onclick=()=>{
  stopAmaraVoice();
  busy=false;if(muted){$id('callmute').click()}listen(gen);
 };
})();

/* v12 Amara proactive + self-learning feed */
let proactiveItems=[], proactiveUnread=0, latestProactive=null;
function escHtml(s){return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;')}
function noticedCard(it){
 const when=(it.created||'').slice(5,16);
 const draft=it.draft?`<div class="noticed-draft"><b>${escHtml(it.draft.title)}</b><span>${escHtml(it.draft.segment||'')}</span><p>${escHtml(it.draft.body)}</p></div>`:'';
 const src=it.source?`<a class="noticed-src" href="${escHtml(it.source.url)}" target="_blank" rel="noopener">Source: ${escHtml(it.source.name)}</a>`:'';
 const approve=it.draft?(it.approved?'<span class="approved-tag">Approved, not sent</span>':`<button class="approve" data-pact="approve" data-id="${it.id}">Approve draft</button>`):'';
 return `<article class="noticed ${it.severity||''} ${it.read?'read':'unread'}">
  <div class="noticed-head"><span class="noticed-type">${it.type==='learning'?'📚 Learning':it.type==='brief'?'☀️ Morning brief':'👀 Amara noticed'}</span><time>${when}</time></div>
  <h3>${escHtml(it.title)}</h3><p>${escHtml(it.body)}</p>${draft}${src}
  <div class="row noticed-actions">${approve}
  <button data-pact="ask" data-id="${it.id}">Ask Amara</button>
  <button class="reject" data-pact="dismiss" data-id="${it.id}">Dismiss</button></div></article>`;
}
function renderNoticed(){
 const html=proactiveItems.length
  ? '<div class="noticed-wrap">'+proactiveItems.slice(0,6).map(noticedCard).join('')+'</div>'
  : '<div class="note">Amara is watching traffic, registrations and tool usage. Her first brief will appear here.</div>';
 const a=document.getElementById('noticed-chat'),b=document.getElementById('noticed-pipeline');
 if(b)b.innerHTML=html;
 if(a)a.innerHTML=proactiveItems.length?'<div class="noticed-wrap">'+proactiveItems.slice(0,2).map(noticedCard).join('')+'</div>':'';
 ['badge-chat','badge-pipeline'].forEach(id=>{const el=document.getElementById(id);if(el){el.hidden=!proactiveUnread;el.textContent=proactiveUnread}});
 document.querySelectorAll('[data-pact]').forEach(btn=>btn.onclick=()=>proactiveAction(btn.dataset.pact,btn.dataset.id));
 const hero=document.querySelector('#hero span');
 if(hero&&latestProactive)hero.textContent='Latest from me: '+latestProactive.title+'. Talk to me, or tap Ask Amara. Nothing sends without your approval.';
}
async function loadProactive(){
 try{const r=await fetch('proactive.php',{credentials:'same-origin'});if(!r.ok)throw 0;const d=await r.json();
  proactiveItems=d.items||[];proactiveUnread=d.unread||0;
  latestProactive=proactiveItems.find(i=>!i.read)||proactiveItems[0]||null;
  window.__vapid=d.vapid_public;renderNoticed();
 }catch(e){}
}
async function proactiveAction(act,id){
 const it=proactiveItems.find(i=>i.id===id);
 if(act==='ask'&&it){
  showTab('chat');
  sendChat('Amara, about this: "'+it.title+'". What should we do next, and what is the one clear action for me?');
  fetch('proactive.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'read',id})}).then(loadProactive);
  return;
 }
 await fetch('proactive.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:act,id})});
 loadProactive();
}
loadProactive();setInterval(loadProactive,60000);
/* Push notifications */
function b64uToBytes(s){const pad='='.repeat((4-s.length%4)%4);const b=atob((s+pad).replace(/-/g,'+').replace(/_/g,'/'));return Uint8Array.from(b,c=>c.charCodeAt(0))}
document.getElementById('pushbtn').onclick=async()=>{
 const st=document.getElementById('pushstatus');
 try{
  if(!('serviceWorker' in navigator)||!('PushManager' in window)){st.textContent='Push is not supported in this browser. In-app badge still alerts you.';return}
  const perm=await Notification.requestPermission();
  if(perm!=='granted'){st.textContent='Notifications blocked. Allow them for skillzversity.com in Chrome settings.';return}
  await loadProactive();
  const reg=await navigator.serviceWorker.ready;
  let sub=await reg.pushManager.getSubscription();
  if(!sub)sub=await reg.pushManager.subscribe({userVisibleOnly:true,applicationServerKey:b64uToBytes(window.__vapid)});
  const r=await fetch('proactive.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'subscribe',subscription:sub.toJSON()})});
  const d=await r.json();
  st.textContent=d.ok?'Notifications on. Amara will alert this phone when she notices something.':'Could not save subscription.';
 }catch(e){st.textContent='Could not enable push here. In-app badge still alerts you.'}
};

/* Skillzversity MCP breaker panel */
async function loadMcp(){
 const el=document.getElementById('mcp-body'); if(!el)return;
 try{
  const r=await fetch('mcp-panel.php',{credentials:'same-origin'}); if(!r.ok)throw 0; const d=await r.json();
  const agents=Object.entries(d.agents).map(([n,a])=>`<div class="course"><span>${n}, ${a.role}</span><b>${a.connected?'Connected':'Ready'}</b></div>`).join('');
  const tools=d.tools.map(t=>`<div class="course"><span>${t.name}${t.write?' · approval-first':''}</span><b>${t.write?'approval':'read'}</b></div>`).join('');
  const priv=d.amara_privileges?`<h3>Amara Elite privileges</h3><div class="status">${escHtml(d.amara_privileges.level)}</div>`+d.amara_privileges.has.map(x=>`<div class="course"><span>${escHtml(x)}</span><b>yes</b></div>`).join('')+`<h3>Hard limits</h3>`+d.amara_privileges.limits.map(x=>`<div class="course"><span>${escHtml(x)}</span><b>held</b></div>`).join(''):'';
  const pend=(d.approvals||[]).filter(a=>a.status==='pending');
  const appr=pend.length?pend.map(a=>`<div class="noticed" style="margin:8px 0"><h3>${escHtml(a.summary)}</h3><p>Queued by ${escHtml(a.agent)} · ${escHtml((a.created||'').slice(0,16).replace('T',' '))} UTC. Nothing executed yet.</p><div class="row"><button class="approve" data-mcp-approve="${a.id}">Approve exact action</button><button class="reject" data-mcp-reject="${a.id}">Reject</button></div></div>`).join(''):'<div class="status">No pending approvals. Write tools queue here and never execute on their own.</div>';
  const calls=(d.recent_calls||[]).map(c=>`<div class="act"><span>${escHtml((c.at||'').slice(5,16).replace('T',' '))}</span>${escHtml(c.agent)} called ${escHtml(c.tool)}${c.ok?'':' (blocked)'}</div>`).join('')||'<div class="status">No calls yet.</div>';
  el.innerHTML=`<div class="course"><span>MCP server</span><b>${d.on?'ON':'OFF'}</b></div>
   <div class="status">${escHtml(d.endpoint)}</div>
   <button id="mcp-toggle" class="wide ${d.on?'reject':'approve'}">${d.on?'Cut switch: turn MCP off':'Turn MCP on'}</button>
   <h3>Agents plugged in</h3>${agents}
   <h3>Tool menu</h3>${tools}
   <div class="status">No send, delete or spend tool. Draft email, coupon, enrolment and experiment proposals queue for your approval first.</div>
   ${priv}
   <h3>Pending approvals</h3>${appr}
   <h3>Recent calls</h3>${calls}`;
  document.getElementById('mcp-toggle').onclick=async()=>{await fetch('mcp-panel.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'toggle'})});loadMcp();};
  el.querySelectorAll('[data-mcp-approve]').forEach(b=>b.onclick=async()=>{await fetch('mcp-panel.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'approve',id:b.dataset.mcpApprove})});loadMcp();});
  el.querySelectorAll('[data-mcp-reject]').forEach(b=>b.onclick=async()=>{await fetch('mcp-panel.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:'reject',id:b.dataset.mcpReject})});loadMcp();});
 }catch(e){el.innerHTML='<div class="note">MCP panel could not load. Refresh the app.</div>'}
}
loadMcp(); setInterval(loadMcp,60000);
