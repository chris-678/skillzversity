<?php
require_once __DIR__ . "/auth.php";
sv_store_require_admin();
$catalog = sv_store_catalog();
$apps = $catalog["apps"] ?? [];
function h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, "UTF-8"); }
function mb($b){ return $b ? number_format($b/1048576, 2) . " MB" : "—"; }
$live = array_filter($apps, fn($a)=>($a["status"]??"")==="live");
?><!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex,nofollow"><meta name="theme-color" content="#04101f">
<title>Skillzversity App Store</title><link rel="icon" href="assets/icon-512.png">
<style>
*{box-sizing:border-box;margin:0}body{font-family:-apple-system,"Segoe UI",Roboto,Inter,sans-serif;background:#04101f;color:#eef4ff;min-height:100vh}
.bg{position:fixed;inset:0;background:radial-gradient(900px 500px at 85% -10%,rgba(249,115,22,.28),transparent 60%),radial-gradient(1000px 600px at -10% 0,rgba(37,99,235,.35),transparent 60%),linear-gradient(180deg,#061a33,#04101f 55%);z-index:-1}
.wrap{max-width:1120px;margin:0 auto;padding:22px 18px 70px}
nav{display:flex;justify-content:space-between;align-items:center;padding:6px 2px 26px}
.logo{display:flex;gap:12px;align-items:center;font-weight:900;letter-spacing:.2px}
.logo .mark{width:42px;height:42px;border-radius:13px;background:linear-gradient(135deg,#2563eb,#f97316);display:grid;place-items:center;font-size:20px;box-shadow:0 10px 30px rgba(249,115,22,.35)}
.pill{border:1px solid rgba(255,255,255,.18);background:rgba(255,255,255,.06);backdrop-filter:blur(10px);padding:8px 14px;border-radius:999px;font-size:13px;color:#cfe2ff}
.hero{display:grid;grid-template-columns:1.25fr .75fr;gap:26px;align-items:center;padding:34px;border-radius:30px;background:linear-gradient(135deg,rgba(255,255,255,.09),rgba(255,255,255,.03));border:1px solid rgba(255,255,255,.14);box-shadow:0 30px 80px rgba(0,0,0,.45)}
.eyebrow{color:#fb923c;font-weight:800;letter-spacing:.18em;font-size:12px;text-transform:uppercase}
h1{font-size:clamp(38px,6vw,64px);line-height:1.02;margin:12px 0}
h1 span{background:linear-gradient(90deg,#60a5fa,#fb923c);-webkit-background-clip:text;background-clip:text;color:transparent}
.sub{color:#b9cdec;font-size:17px;line-height:1.6;max-width:560px}
.stats{display:flex;gap:14px;margin-top:26px;flex-wrap:wrap}
.stat{background:rgba(4,16,31,.55);border:1px solid rgba(255,255,255,.12);border-radius:18px;padding:14px 18px;min-width:130px}
.stat b{font-size:24px;display:block}.stat small{color:#93aed6}
.hero img.face{width:100%;max-width:330px;aspect-ratio:1;object-fit:cover;border-radius:28px;justify-self:center;box-shadow:0 30px 70px rgba(0,0,0,.55);border:1px solid rgba(255,255,255,.2)}
.toolbar{display:flex;gap:12px;flex-wrap:wrap;margin:34px 0 18px;align-items:center}
.search{flex:1;min-width:220px;background:rgba(255,255,255,.07);border:1px solid rgba(255,255,255,.16);border-radius:16px;padding:15px 18px;color:#fff;font-size:16px;outline:none}
.search:focus{border-color:#fb923c}
.chip{border:1px solid rgba(255,255,255,.18);background:rgba(255,255,255,.05);color:#dbeafe;padding:12px 18px;border-radius:999px;font-weight:700;cursor:pointer}
.chip.on{background:linear-gradient(90deg,#2563eb,#f97316);color:#fff;border:0}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:20px}
.card{background:linear-gradient(160deg,rgba(255,255,255,.09),rgba(255,255,255,.03));border:1px solid rgba(255,255,255,.13);border-radius:26px;padding:24px;box-shadow:0 20px 50px rgba(0,0,0,.35);transition:transform .2s,border-color .2s}
.card:hover{transform:translateY(-4px);border-color:rgba(251,146,60,.55)}
.cardtop{display:flex;gap:16px;align-items:center}
.icon{width:76px;height:76px;border-radius:22px;object-fit:cover;background:linear-gradient(135deg,#1d4ed8,#f97316);display:grid;place-items:center;font-size:32px;font-weight:900;flex:none}
.card h2{font-size:23px}.card .sub2{color:#a9c2e8;font-size:14px;margin-top:3px;line-height:1.45}
.badge{margin-left:auto;font-size:11px;font-weight:900;letter-spacing:.1em;padding:7px 10px;border-radius:999px;background:rgba(34,197,94,.16);color:#4ade80;border:1px solid rgba(74,222,128,.4);white-space:nowrap}
.badge.soon{background:rgba(251,146,60,.14);color:#fdba74;border-color:rgba(253,186,116,.4)}
.meta{display:flex;gap:8px;flex-wrap:wrap;margin:18px 0;color:#c7dbfb;font-size:13px}
.meta span{background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.1);padding:7px 11px;border-radius:999px}
.desc{color:#b9cdec;line-height:1.6;font-size:15px;display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden}
.actions{display:flex;gap:10px;margin-top:20px}
.btn{flex:1;text-align:center;text-decoration:none;border:0;cursor:pointer;padding:15px;border-radius:16px;font-weight:900;font-size:15px;background:linear-gradient(90deg,#2563eb,#f97316);color:#fff;box-shadow:0 12px 30px rgba(249,115,22,.3)}
.btn.ghost{background:rgba(255,255,255,.07);color:#e0ecff;border:1px solid rgba(255,255,255,.16);box-shadow:none}
.btn[disabled]{opacity:.45;pointer-events:none}
footer{margin-top:44px;color:#7f9cc4;font-size:13px;line-height:1.7;text-align:center}
.modal{position:fixed;inset:0;background:rgba(2,8,18,.78);backdrop-filter:blur(8px);display:none;overflow:auto;padding:18px;z-index:9}
.modal.open{display:block}
.sheet{max-width:860px;margin:24px auto;background:linear-gradient(165deg,#0a2242,#051426);border:1px solid rgba(255,255,255,.16);border-radius:30px;padding:30px;box-shadow:0 40px 100px rgba(0,0,0,.6)}
.close{float:right;background:rgba(255,255,255,.08);color:#fff;border:1px solid rgba(255,255,255,.18);width:42px;height:42px;border-radius:50%;font-size:18px;cursor:pointer}
.shots{display:flex;gap:14px;overflow:auto;padding:18px 2px}
.shots img{height:430px;border-radius:24px;border:1px solid rgba(255,255,255,.18)}
.sheet h3{margin:24px 0 10px;font-size:19px}
.sheet li{color:#c7dbfb;line-height:1.7;margin-left:20px}
table{width:100%;border-collapse:collapse;font-size:14px}
td,th{padding:12px 10px;border-bottom:1px solid rgba(255,255,255,.1);text-align:left;vertical-align:top;color:#dbeafe}
th{color:#93aed6}.notes{color:#a9c2e8;line-height:1.55}
a.dl{color:#fdba74;font-weight:800;text-decoration:none}
@media(max-width:760px){.hero{grid-template-columns:1fr;padding:26px}.hero img.face{max-width:240px}.shots img{height:360px}}
</style></head><body><div class="bg"></div><div class="wrap">
<nav><div class="logo"><div class="mark">S</div><div>Skillzversity<br><small style="color:#93aed6;font-weight:600">Private App Store</small></div></div>
<span class="pill">Admin only · Your house, your apps, your rules</span></nav>

<section class="hero"><div>
<div class="eyebrow">Chris's private store</div>
<h1>Every agent app.<br><span>One beautiful door.</span></h1>
<p class="sub">Install and update your Skillzversity agents from your own server. No Google fees, no review queue, no expiring links. New versions publish here first, and your apps check here for updates.</p>
<div class="stats">
<div class="stat"><b><?=count($live)?></b><small>Live apps</small></div>
<div class="stat"><b><?=count($apps)?></b><small>Total listings</small></div>
<div class="stat"><b>US$0</b><small>Store fees</small></div>
<div class="stat"><b>3</b><small>Versions kept</small></div>
</div></div>
<img class="face" src="assets/amara.webp" alt="Amara Elite">
</section>

<div class="toolbar">
<input class="search" id="q" type="search" placeholder="Search your apps…" aria-label="Search apps">
<button class="chip on" data-f="all">All</button>
<button class="chip" data-f="Agents">Agents</button>
<button class="chip" data-f="live">Live</button>
<button class="chip" data-f="coming-soon">Coming soon</button>
</div>

<section class="grid" id="grid">
<?php foreach($apps as $a): $v=$a["versions"][0]??null; $isLive=($a["status"]??"")==="live"&&$v; ?>
<article class="card" data-name="<?=h(strtolower($a["name"]." ".$a["subtitle"]." ".$a["category"]))?>" data-cat="<?=h($a["category"])?>" data-status="<?=h($a["status"])?>">
<div class="cardtop">
<?php if(!empty($a["icon"])): ?><img class="icon" src="<?=h($a["icon"])?>" alt="<?=h($a["name"])?> icon"><?php else: ?><div class="icon"><?=h(mb_substr($a["name"],0,1))?></div><?php endif; ?>
<div><h2><?=h($a["name"])?></h2><div class="sub2"><?=h($a["subtitle"])?><br><?=h($a["developer"])?></div></div>
<span class="badge <?=$isLive?"":"soon"?>"><?=$isLive?"LIVE":"COMING SOON"?></span></div>
<div class="meta">
<?php if($v): ?><span>Version <?=h($v["version"])?></span><span><?=mb($v["size"]??0)?></span><span><?=h($v["date"])?></span><?php else: ?><span>Not installable yet</span><?php endif; ?>
<span><?=h($a["category"])?></span></div>
<p class="desc"><?=h($a["description"])?></p>
<div class="actions">
<?php if($isLive): ?><a class="btn" href="download.php?app=<?=h($a["id"])?>&version=<?=h($v["version"])?>">Install / Update</a><?php else: ?><button class="btn" disabled>Coming soon</button><?php endif; ?>
<button class="btn ghost" onclick="openApp('<?=h($a["id"])?>')">Details</button>
</div></article>
<?php endforeach; ?>
</section>
<p id="empty" style="display:none;color:#93aed6;padding:30px;text-align:center">No app matches that search.</p>

<footer>Skillzversity App Store · Private, admin-gated, noindex · APK files live outside the public website and download only when you are signed in.<br>
Install help: tap Install / Update, open the downloaded file, allow installs from your browser once, tap Install. Updates install over the old version.</footer>
</div>

<div class="modal" id="modal" role="dialog" aria-modal="true"><div class="sheet" id="sheet"></div></div>
<script>
const APPS=<?=json_encode($apps, JSON_HEX_TAG|JSON_HEX_APOS)?>;
const q=document.getElementById('q');let filter='all';
function apply(){let n=0;document.querySelectorAll('.card').forEach(c=>{
 const okQ=c.dataset.name.includes(q.value.toLowerCase());
 const okF=filter==='all'||c.dataset.cat===filter||c.dataset.status===filter;
 c.style.display=(okQ&&okF)?'':'none';if(okQ&&okF)n++;});
 document.getElementById('empty').style.display=n?'none':'block';}
q.addEventListener('input',apply);
document.querySelectorAll('.chip').forEach(b=>b.onclick=()=>{document.querySelectorAll('.chip').forEach(x=>x.classList.remove('on'));b.classList.add('on');filter=b.dataset.f;apply();});
function esc(s){return String(s||'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));}
function mb(b){return b?(b/1048576).toFixed(2)+' MB':'—';}
function openApp(id){const a=APPS.find(x=>x.id===id);if(!a)return;const v=a.versions[0];
 let shots=a.screenshots&&a.screenshots.length?'<div class="shots">'+a.screenshots.map(s=>'<img src="'+esc(s)+'" alt="Screenshot">').join('')+'</div>':'';
 let feats=a.features&&a.features.length?'<h3>What it does</h3><ul>'+a.features.map(f=>'<li>'+esc(f)+'</li>').join('')+'</ul>':'';
 let hist=a.versions.length?'<h3>Version history</h3><table><tr><th>Version</th><th>Released</th><th>Size</th><th>Release notes</th><th></th></tr>'+
  a.versions.map(x=>'<tr><td><b>'+esc(x.version)+'</b></td><td>'+esc(x.date)+'</td><td>'+mb(x.size)+'</td><td class="notes">'+esc(x.notes)+'</td><td><a class="dl" href="download.php?app='+esc(a.id)+'&version='+esc(x.version)+'">Download</a></td></tr>').join('')+'</table>'
  :'<h3>Version history</h3><p class="notes">No releases yet. This listing is a placeholder and is not installable.</p>';
 document.getElementById('sheet').innerHTML='<button class="close" onclick="closeApp()" aria-label="Close">×</button>'+
 '<div class="cardtop">'+(a.icon?'<img class="icon" src="'+esc(a.icon)+'" alt="">':'<div class="icon">'+esc(a.name[0])+'</div>')+
 '<div><h2 style="font-size:30px">'+esc(a.name)+'</h2><div class="sub2" style="color:#a9c2e8">'+esc(a.subtitle)+' · '+esc(a.developer)+'</div></div></div>'+
 '<p class="desc" style="-webkit-line-clamp:unset;margin-top:20px">'+esc(a.description)+'</p>'+shots+feats+hist+
 (v?'<div class="actions"><a class="btn" href="download.php?app='+esc(a.id)+'&version='+esc(v.version)+'">Install / Update to '+esc(v.version)+'</a></div>':'');
 document.getElementById('modal').classList.add('open');}
function closeApp(){document.getElementById('modal').classList.remove('open');}
document.getElementById('modal').addEventListener('click',e=>{if(e.target.id==='modal')closeApp();});
</script></body></html>
