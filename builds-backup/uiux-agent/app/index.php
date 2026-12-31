<?php
require_once dirname(__DIR__)."/wp-load.php";
if(!is_user_logged_in()||!current_user_can("manage_options")){ auth_redirect(); }
$nonce=wp_create_nonce('sv_vera'); header("X-Robots-Tag: noindex, nofollow");
?><!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Vera, UI/UX Vetting Agent</title>
<style>body{margin:0;font-family:system-ui;background:#071d49;color:#eef4ff}
header{padding:22px;background:linear-gradient(120deg,#071d49,#1450b4);border-bottom:4px solid #f97316}
main{max-width:980px;margin:auto;padding:18px}.card{background:#0d2a63;border:1px solid #2b5cb8;border-radius:18px;padding:18px;margin:14px 0}
input,select,textarea{width:100%;box-sizing:border-box;padding:12px;border-radius:10px;border:1px solid #2b5cb8;margin:6px 0}
button{background:#f97316;color:white;border:0;padding:12px 18px;border-radius:10px;font-weight:700}
pre{white-space:pre-wrap;word-break:break-word}.muted{color:#bcd2f5}img{max-width:100%;border-radius:12px}</style></head>
<body><header><h1>Vera</h1><p>UI/UX Vetting Agent. Every build vetted before live. Approval-first fixes. Chris can rename her.</p></header>
<main>
<section class="card"><h2>Vet a build</h2>
<input id="bid" placeholder="Build id, e.g. mom-portfolio">
<input id="bname" placeholder="Build name">
<input id="burl" placeholder="https://skillzversity.com/...">
<select id="bind"><option>general</option><option>care</option><option>data</option><option>marketing</option><option>creative</option><option>education</option><option>healthcare</option><option>trades</option></select>
<label><input type="checkbox" id="bperson" style="width:auto"> Person-led page</label><br>
<button onclick="vet()">Register and vet</button><pre id="out"></pre><div id="shots"></div></section>
<section class="card"><h2>Talk to Vera</h2><textarea id="msg" rows="3" placeholder="Ask about a design, a defect, or the gate"></textarea>
<button onclick="chat()">Ask Vera</button><pre id="chatout"></pre></section>
<section class="card"><h2>Build gate registry</h2><pre id="reg">Loading...</pre></section>
</main><script>
const N="<?php echo esc_js($nonce);?>";
async function api(a,b){const r=await fetch('api.php?action='+a,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({...b,nonce:N})});return r.json()}
async function vet(){out.textContent='Vera is screenshotting phone, desktop and dark...';
 await api('register',{id:bid.value,name:bname.value,url:burl.value,industry:bind.value,person_led:bperson.checked});
 const r=await api('vet',{id:bid.value});out.textContent=JSON.stringify(r,null,2);
 shots.innerHTML=Object.values(r.screenshots||{}).filter(Boolean).map(s=>'<p class="muted">'+s.file+'</p><img src="api.php?action=shot&f='+s.file+'">').join('');load();}
async function chat(){chatout.textContent='Thinking...';const r=await api('chat',{message:msg.value});chatout.textContent=r.reply||JSON.stringify(r);}
async function load(){const r=await fetch('api.php?action=status').then(x=>x.json());
 reg.textContent=(r.builds||[]).map(b=>b.id+' | '+b.gate_status+' | '+(b.last_vet?b.last_vet.verdict+' score '+b.last_vet.score:'not vetted')+' | '+b.url).join('\n')||'No builds registered yet.';}
load();
</script></body></html>
