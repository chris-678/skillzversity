<?php
// Skillzversity Video Studio MVP. HappyWan first via fal.ai queue API.
// Data and API key live outside the web root. Spend cap defaults to zero.
session_start();
$DATA_DIR = '/home/elajremo/studio-data';
$CONFIG_FILE = '/home/elajremo/studio-config.php';
$WP_LOAD = '/home/elajremo/www.skillzversity.com/wp-load.php';
if (!is_dir($DATA_DIR)) { @mkdir($DATA_DIR, 0700, true); }
if (!is_dir($DATA_DIR . '/uploads')) { @mkdir($DATA_DIR . '/uploads', 0700, true); }
$config = ['fal_key' => '', 'spend_cap_usd' => 0];
if (file_exists($CONFIG_FILE)) { $c = include $CONFIG_FILE; if (is_array($c)) $config = array_merge($config, $c); }
if (getenv('STUDIO_DATA_DIR')) $DATA_DIR = getenv('STUDIO_DATA_DIR');

function load_wp() { global $WP_LOAD; static $done = false; if (!$done && file_exists($WP_LOAD)) { define('WP_USE_THEMES', false); require_once $WP_LOAD; $done = true; } return $done; }
function is_admin_user() { return !empty($_SESSION['studio_admin']); }

if (isset($_GET['logout'])) { session_destroy(); header('Location: ./'); exit; }
$login_error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['studio_login'])) {
    if (load_wp() && function_exists('wp_authenticate')) {
        $u = wp_authenticate($_POST['username'] ?? '', $_POST['password'] ?? '');
        if (!is_wp_error($u) && user_can($u, 'manage_options')) { $_SESSION['studio_admin'] = $u->user_login; header('Location: ./'); exit; }
        $login_error = 'Login failed, or this account is not an administrator.';
    } else { $login_error = 'WordPress sign-in is unavailable right now.'; }
}

function data_file() { global $DATA_DIR; return $DATA_DIR . '/data.json'; }
function seed_data() {
    return [
      'cast' => [
        ['id'=>'sarah','name'=>'Sarah','notes'=>'34, shoulder-length brown hair, grey sweater, wedding ring. Ohio wife, Episode 1 lead.','image'=>'assets/seed/sarah.webp','sample'=>true],
        ['id'=>'emily','name'=>'Emily','notes'=>'29, blonde ponytail, dark charcoal hoodie, brass key. Sarah sister.','image'=>'assets/seed/emily.webp','sample'=>true],
      ],
      'locations' => [
        ['id'=>'kitchen','name'=>'Ohio kitchen at night','notes'=>'Warm kitchen, pendant lights, granite island, key hooks with MARK label.','image'=>'assets/seed/kitchen.webp','sample'=>true],
      ],
      'episodes' => [
        ['id'=>'ep1','title'=>'Tier 1 Episode 1: The 2:07 AM Key','sample'=>true,'scenes'=>[
          ['title'=>'Clip 1 Hook','duration'=>7,'resolution'=>'720p','prompt'=>'Sarah pouring tea in a warm Ohio kitchen at night, phone buzzes with a doorbell alert showing her sister Emily, timestamp 2:07 AM, Sarah freezes and whispers Emily. Vertical 9:16, photorealistic, no captions, no logos.'],
          ['title'=>'Clip 2 Replay','duration'=>10,'resolution'=>'720p','prompt'=>'Full-screen doorbell camera fisheye replay at night, timestamp 2:07 AM, Emily unlocks the front door with a brass key, looks into the camera one beat, slips inside. No dialogue.'],
          ['title'=>'Clip 3 Key hook','duration'=>15,'resolution'=>'720p','prompt'=>'Sarah zooms the doorbell footage, hands shaking, says that is my sister, that is my house, two in the morning. Hard cut to key hooks, one empty hook labelled MARK, finger touches it, Mark spare key is gone.'],
          ['title'=>'Clip 4 The call','duration'=>16,'resolution'=>'720p','prompt'=>'Sarah calls Emily on speaker in the kitchen. Emily sleepy phone voice asks what is wrong. Sarah asks where were you last night. Emily says home, I was home all night.'],
          ['title'=>'Clip 5 Quotable line','duration'=>15,'resolution'=>'720p','prompt'=>'Music drops out. Sarah ice calm at the frozen footage: then who used my husband key. Long silence, call disconnects, live doorbell rings, phone lights with live feed.'],
          ['title'=>'Clip 6 Cliffhanger','duration'=>12,'resolution'=>'720p','prompt'=>'Live doorbell feed: Emily at the front door now, holding the brass key up to the camera, slight smile. Cut to Sarah frozen face. Single low musical hit. Cut to black. No text after.'],
        ]],
        ['id'=>'ep1995','title'=>'What If You Woke Up in 1995','sample'=>true,'scenes'=>[
          ['title'=>'Bedroom hook','duration'=>7,'resolution'=>'720p','prompt'=>'POV eyelids open in a 1995 bedroom, clock radio buzzes, hand slaps it off, wall calendar showing 1995, corded phone, plaid blanket, morning blinds light. No logos, no captions.'],
          ['title'=>'Main street','duration'=>9,'resolution'=>'720p','prompt'=>'POV walk down a 1995 American main street, payphone booth, paper newspapers, period cars, video rental window with blank label tapes. No smartphones, no logos.'],
          ['title'=>'The mall','duration'=>7,'resolution'=>'720p','prompt'=>'POV glide through a crowded 1995 mall food court, teens in baggy jeans and flannel talking face to face, blank storefronts. Nobody staring at a screen.'],
          ['title'=>'Dial-up computer','duration'=>9,'resolution'=>'720p','prompt'=>'Push in on a beige tower computer, CRT monitor, modem lights, ball mouse click, simple early web page painting in with no readable words, dial-up handshake sound.'],
          ['title'=>'Garage startup','duration'=>11,'resolution'=>'720p','prompt'=>'Two founders at CRT computers in a garage, taping a cardboard box, blank cover paperbacks, pizza boxes, garage door half open. Early internet company, generic, no logos.'],
          ['title'=>'Bank and ending','duration'=>12,'resolution'=>'720p','prompt'=>'POV bank counter, thin stack of generic cash, notebook, ticking wall clock, slow push in. Hard cut to golden hour street, hand holding the cash, period cars, hold still.'],
        ]],
      ],
      'jobs' => [],
      'library' => [
        ['id'=>'ada','title'=>'Ada deed pilot, 60 seconds','kind'=>'Sample library item','image'=>'assets/seed/ada-cover.jpg','note'=>'Produced 2026-12-23. Chris verdict: beautiful, only fault was the comments prompt at the end. File stays in the project folder, cover shown here.'],
        ['id'=>'y1995','title'=>'What If You Woke Up in 1995, stills edition','kind'=>'Sample library item','image'=>'assets/seed/1995-cover.jpg','note'=>'55.4 seconds, stills edition delivered 2026-12-24. Motion scenes are queued in the episode builder, ready to render.'],
      ],
    ];
}
function load_data() { $f = data_file(); if (file_exists($f)) { $d = json_decode(file_get_contents($f), true); if (is_array($d)) return $d; } $d = seed_data(); save_data($d); return $d; }
function save_data($d) { file_put_contents(data_file(), json_encode($d, JSON_PRETTY_PRINT), LOCK_EX); }
function rates() { $promo = time() < strtotime('2027-01-14 UTC'); return ['promo'=>$promo,'promo_until'=>'2027-01-13','promo_rates'=>['480p'=>0.025,'720p'=>0.05,'1080p'=>0.10],'regular_rates'=>['480p'=>0.05,'720p'=>0.10,'1080p'=>0.20]]; }
function est_cost($duration, $res) { $r = rates(); $rate = $r['promo'] ? $r['promo_rates'][$res] : $r['regular_rates'][$res]; return round($duration * $rate, 4); }
function json_out($x) { header('Content-Type: application/json'); echo json_encode($x); exit; }

if (isset($_GET['api'])) {
    if (!is_admin_user()) json_out(['error'=>'Sign in required']);
    $action = $_GET['api'];
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $data = load_data();
    if ($action === 'state') {
        $key = $config['fal_key'] ?? '';
        json_out(['data'=>$data,'rates'=>rates(),'settings'=>['key_present'=>strlen($key)>8,'key_masked'=>strlen($key)>8 ? substr($key,0,4).'...'.substr($key,-4) : '','spend_cap_usd'=>(float)$config['spend_cap_usd'],'demo_mode'=>!(strlen($key)>8 && (float)$config['spend_cap_usd']>0)]]);
    }
    if ($action === 'save_item') {
        $kind = $body['kind'] ?? ''; $item = $body['item'] ?? null;
        if (!in_array($kind,['cast','locations','episodes']) || !$item) json_out(['error'=>'Bad item']);
        if (empty($item['id'])) $item['id'] = uniqid($kind.'_');
        $found = false;
        foreach ($data[$kind] as $i=>$it) if ($it['id']===$item['id']) { $data[$kind][$i]=$item; $found=true; }
        if (!$found) $data[$kind][] = $item;
        save_data($data); json_out(['ok'=>true,'item'=>$item]);
    }
    if ($action === 'delete_item') {
        $kind = $body['kind'] ?? ''; $id = $body['id'] ?? '';
        if (isset($data[$kind])) $data[$kind] = array_values(array_filter($data[$kind], fn($it)=>$it['id']!==$id));
        save_data($data); json_out(['ok'=>true]);
    }
    if ($action === 'upload_ref') {
        $name = preg_replace('/[^A-Za-z0-9._-]/','_', $body['name'] ?? 'ref.png');
        $b64 = $body['data'] ?? ''; if (strpos($b64,',')!==false) $b64 = substr($b64, strpos($b64,',')+1);
        $bin = base64_decode($b64); if (!$bin || strlen($bin)>8*1024*1024) json_out(['error'=>'Upload too large or empty. Limit 8 MB per image.']);
        $fn = uniqid('ref_').'_'.$name; file_put_contents($GLOBALS['DATA_DIR'].'/uploads/'.$fn, $bin);
        json_out(['ok'=>true,'file'=>$fn,'url'=>'?api=file&f='.urlencode($fn)]);
    }
    if ($action === 'file') {
        $fn = basename($_GET['f'] ?? ''); $p = $GLOBALS['DATA_DIR'].'/uploads/'.$fn;
        if (!file_exists($p)) { http_response_code(404); exit; }
        $mime = mime_content_type($p) ?: 'application/octet-stream'; header('Content-Type: '.$mime); readfile($p); exit;
    }
    if ($action === 'queue_add') {
        $prompt = trim($body['prompt'] ?? ''); $duration = max(2, min(45, (int)($body['duration'] ?? 5)));
        $res = in_array($body['resolution'] ?? '', ['480p','720p','1080p']) ? $body['resolution'] : '720p';
        $aspect = in_array($body['aspect'] ?? '', ['9:16','16:9','1:1']) ? $body['aspect'] : '9:16';
        $refs = array_slice($body['refs'] ?? [], 0, 50);
        if (!$prompt) json_out(['error'=>'Prompt is required']);
        $cost = est_cost($duration, $res);
        $key = $config['fal_key'] ?? ''; $cap = (float)$config['spend_cap_usd'];
        $job = ['id'=>uniqid('job_'),'title'=>$body['title'] ?? 'Untitled scene','prompt'=>$prompt,'duration'=>$duration,'resolution'=>$res,'aspect'=>$aspect,'sound'=>!empty($body['sound']),'refs'=>$refs,'cost'=>$cost,'created'=>time(),'status'=>'queued','demo'=>true,'result_url'=>'','note'=>''];
        if (strlen($key) > 8 && $cap > 0) {
            if ($cost > $cap) json_out(['error'=>'Estimated cost $'.number_format($cost,2).' exceeds your spend cap of $'.number_format($cap,2).'. Raise the cap in the config file to proceed.']);
            $endpoint = count($refs) ? 'alibaba/happy-wan/reference-to-video' : 'alibaba/happy-wan/text-to-video';
            $payload = ['prompt'=>$prompt,'duration'=>$duration,'resolution'=>$res,'aspect_ratio'=>$aspect];
            if (count($refs)) {
                $urls = [];
                foreach ($refs as $r) { $p = $GLOBALS['DATA_DIR'].'/uploads/'.basename($r); if (file_exists($p)) $urls[] = 'data:'.(mime_content_type($p)?:'image/png').';base64,'.base64_encode(file_get_contents($p)); }
                if ($urls) $payload['image_urls'] = $urls;
            }
            $ch = curl_init('https://queue.fal.run/'.$endpoint);
            curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>60,CURLOPT_HTTPHEADER=>['Authorization: Key '.$key,'Content-Type: application/json'],CURLOPT_POSTFIELDS=>json_encode($payload)]);
            $resp = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
            $rj = json_decode($resp, true);
            if ($code >= 200 && $code < 300 && !empty($rj['request_id'])) {
                $job['demo'] = false; $job['status'] = 'rendering'; $job['fal_request_id'] = $rj['request_id'];
                $job['status_url'] = $rj['status_url'] ?? ''; $job['response_url'] = $rj['response_url'] ?? '';
            } else { json_out(['error'=>'fal.ai rejected the job (HTTP '.$code.'). Check the key, balance and model access. Detail: '.substr(strip_tags($resp),0,300)]); }
        } else {
            $job['note'] = 'Demo simulation. No API key and spend approval yet, so nothing was rendered and nothing was charged.';
        }
        array_unshift($data['jobs'], $job); save_data($data); json_out(['ok'=>true,'job'=>$job]);
    }
    if ($action === 'queue_poll') {
        $key = $config['fal_key'] ?? ''; $changed = false;
        foreach ($data['jobs'] as $i=>$job) {
            if ($job['demo'] && in_array($job['status'],['queued','rendering'])) {
                $elapsed = time() - $job['created'];
                $data['jobs'][$i]['status'] = $elapsed > 20 ? 'demo_complete' : ($elapsed > 5 ? 'rendering' : 'queued');
                $data['jobs'][$i]['progress'] = min(100, (int)($elapsed*5)); $changed = true;
            } elseif (!$job['demo'] && $job['status'] === 'rendering' && !empty($job['status_url'])) {
                $ch = curl_init($job['status_url']); curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>30,CURLOPT_HTTPHEADER=>['Authorization: Key '.$key]]);
                $resp = curl_exec($ch); curl_close($ch); $sj = json_decode($resp, true);
                if (($sj['status'] ?? '') === 'COMPLETED' && !empty($job['response_url'])) {
                    $ch = curl_init($job['response_url']); curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>30,CURLOPT_HTTPHEADER=>['Authorization: Key '.$key]]);
                    $resp2 = curl_exec($ch); curl_close($ch); $rj = json_decode($resp2, true);
                    $url = $rj['video']['url'] ?? ($rj['videos'][0]['url'] ?? '');
                    $data['jobs'][$i]['status'] = $url ? 'complete' : 'failed';
                    $data['jobs'][$i]['result_url'] = $url; $changed = true;
                } elseif (($sj['status'] ?? '') === 'FAILED') { $data['jobs'][$i]['status'] = 'failed'; $changed = true; }
            }
        }
        if ($changed) save_data($data);
        json_out(['jobs'=>$data['jobs']]);
    }
    json_out(['error'=>'Unknown action']);
}
?>
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Skillzversity Video Studio</title>
<meta name="description" content="Chris private video generation studio. HappyWan first, Viral Claude workflow built in.">
<style>
:root{--navy:#0b1f4d;--blue:#1d4ed8;--orange:#f97316;--bg:#f4f7fd;--card:#fff;--text:#16233f;--muted:#5b6b8c;--line:#dbe4f5}
@media(prefers-color-scheme:dark){:root{--bg:#0a1226;--card:#12204a;--text:#eef3ff;--muted:#a9bce0;--line:#24366b}}
*{box-sizing:border-box}body{margin:0;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:var(--bg);color:var(--text)}
header{background:linear-gradient(120deg,var(--navy),var(--blue));color:#fff;padding:18px 20px}
header h1{margin:0;font-size:24px}header p{margin:4px 0 0;opacity:.9;font-size:14px}
.wrap{max-width:1180px;margin:0 auto;padding:18px}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px}
.card{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:16px;margin-bottom:16px}
.card h2{margin:0 0 10px;font-size:18px}.card h3{margin:14px 0 8px;font-size:15px}
label{display:block;font-size:13px;color:var(--muted);margin:10px 0 4px}
input,select,textarea{width:100%;padding:10px;border:1px solid var(--line);border-radius:9px;background:var(--card);color:var(--text);font-size:15px}
textarea{min-height:90px}button{background:var(--orange);color:#fff;border:0;border-radius:9px;padding:11px 16px;font-size:15px;font-weight:600;cursor:pointer}
button.ghost{background:transparent;color:var(--blue);border:1px solid var(--blue)}
.row{display:flex;gap:10px;flex-wrap:wrap}.row>*{flex:1;min-width:120px}
.badge{display:inline-block;padding:2px 9px;border-radius:99px;font-size:12px;font-weight:700;background:#fff3e6;color:#9a4a00;border:1px solid #ffd9ae}
.badge.blue{background:#e6efff;color:var(--blue);border-color:#bfd4ff}
.cost{font-size:22px;font-weight:800;color:var(--blue)}small{color:var(--muted)}
.thumb{width:100%;aspect-ratio:9/12;object-fit:cover;border-radius:10px;background:#dde6f7}
.castgrid{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:12px}
progress{width:100%;height:14px}.job{border-top:1px solid var(--line);padding:10px 0}
.score{display:grid;grid-template-columns:1fr 70px;gap:8px;align-items:center}
.login{max-width:420px;margin:60px auto}.err{color:#c0392b;font-weight:600}
nav{display:flex;gap:8px;flex-wrap:wrap;margin:14px 0}nav a{color:var(--blue);font-weight:600;text-decoration:none;border:1px solid var(--line);padding:7px 12px;border-radius:99px;background:var(--card)}
video{width:100%;border-radius:10px;background:#000}
</style></head><body>
<header><h1>Skillzversity Video Studio</h1><p>Your own generation platform. HappyWan first, Viral Claude workflow built in. Powered by Skillzversity.</p></header>
<?php if (!is_admin_user()): ?>
<div class="wrap"><div class="card login"><h2>Admin sign in</h2>
<p><small>Private studio for Chris. Sign in with your Skillzversity WordPress administrator account. No public signup.</small></p>
<?php if ($login_error): ?><p class="err"><?php echo htmlspecialchars($login_error); ?></p><?php endif; ?>
<form method="post"><label>Username</label><input name="username" autocomplete="username" required>
<label>Password</label><input name="password" type="password" autocomplete="current-password" required>
<p><button name="studio_login" value="1">Sign in</button></p></form></div></div>
<?php else: ?>
<div class="wrap">
<nav><a href="#generate">Generate</a><a href="#episodes">Episode builder</a><a href="#cast">Cast and locations</a><a href="#queue">Queue</a><a href="#library">Library</a><a href="#settings">Settings</a><a href="?logout=1">Sign out</a></nav>
<div class="card" id="modebar">Loading studio state...</div>
<div class="grid">
<section class="card" id="generate"><h2>Generate a scene</h2>
<label>Scene title</label><input id="g_title" value="New scene">
<label>Prompt. Hook in the first second, short human dialogue, cliffhanger ending.</label>
<textarea id="g_prompt">Sarah in a warm Ohio kitchen at night, phone buzzes with a doorbell alert showing her sister at 2:07 AM, she freezes and whispers Emily. Vertical, photorealistic, no captions, no logos.</textarea>
<div class="row"><div><label>Duration seconds, 2 to 45</label><input id="g_duration" type="number" min="2" max="45" value="10"></div>
<div><label>Resolution</label><select id="g_res"><option>480p</option><option selected>720p</option><option>1080p</option></select></div>
<div><label>Aspect</label><select id="g_aspect"><option selected>9:16</option><option>16:9</option><option>1:1</option></select></div></div>
<label><input type="checkbox" id="g_sound" checked style="width:auto"> Native sound and dialogue</label>
<label>Reference images, up to 50. Cast and location sheets attach from the library below.</label>
<input type="file" id="g_refs" accept="image/*" multiple>
<div id="g_refnames"><small>No reference images attached yet.</small></div>
<p><span class="cost" id="g_cost">$0.50</span> <small id="g_costnote"></small></p>
<button onclick="queueScene()">Queue generation</button>
<p><small id="g_msg"></small></p>
<h3>Viral Claude scorecard, score before you spend</h3>
<div id="scorecard"></div>
<p><strong>Total: <span id="score_total">0</span> / 35</strong> <small id="score_note"></small></p>
<h3>Caption and cliffhanger checklist</h3>
<label><input type="checkbox" style="width:auto"> Hook lands in the first second</label>
<label><input type="checkbox" style="width:auto"> One quotable line viewers will repeat</label>
<label><input type="checkbox" style="width:auto"> Prop carries the twist, text clean and readable</label>
<label><input type="checkbox" style="width:auto"> Ends on cliffhanger or question, never a comments prompt</label>
<label><input type="checkbox" style="width:auto"> Captions burned in, plain North American English</label>
<label><input type="checkbox" style="width:auto"> Cast, names and setting match the Tier 1 target</label>
</section>
<section class="card" id="episodes"><h2>Episode builder</h2><div id="episode_list">Loading...</div>
<h3>New episode</h3><label>Title</label><input id="e_title" placeholder="Episode title">
<p><button class="ghost" onclick="addEpisode()">Add episode</button></p>
<p><small>Queue every scene of an episode from its card. Totals show duration and HappyWan cost at current rates.</small></p>
</section>
</div>
<section class="card" id="cast"><h2>Cast sheets</h2><div class="castgrid" id="cast_list"></div>
<h3>Add cast member</h3><div class="row"><div><label>Name</label><input id="c_name"></div>
<div><label>Reference image</label><input type="file" id="c_img" accept="image/*"></div></div>
<label>Notes: age, look, wardrobe, voice</label><input id="c_notes">
<p><button class="ghost" onclick="addCast()">Save cast sheet</button></p>
<h2 style="margin-top:22px">Location sheets</h2><div class="castgrid" id="loc_list"></div>
<h3>Add location</h3><div class="row"><div><label>Name</label><input id="l_name"></div>
<div><label>Reference image</label><input type="file" id="l_img" accept="image/*"></div></div>
<label>Notes: light, props, readable labels</label><input id="l_notes">
<p><button class="ghost" onclick="addLoc()">Save location sheet</button></p></section>
<section class="card" id="queue"><h2>Generation queue</h2><div id="job_list">No jobs yet.</div></section>
<section class="card" id="library"><h2>Results library</h2><div class="castgrid" id="lib_list"></div></section>
<section class="card" id="settings"><h2>Settings and API connection</h2><div id="settings_box">Loading...</div>
<p><small>Exact next step for real generation: create a fal.ai account, fund about 10 to 20 dollars, then enter the API key through the secure route the supervising assistant gives you. The key is stored server-side outside the web root, never in this page. Spend cap stays at zero until you approve an amount. First proof render, 5 seconds at 480p, costs about 13 cents at promo rates.</small></p></section>
</div>
<script>
let S=null, attachedRefs=[];
const $=id=>document.getElementById(id);
async function api(action,body){const r=await fetch('?api='+action,{method:body?'POST':'GET',headers:{'Content-Type':'application/json'},body:body?JSON.stringify(body):undefined});return r.json();}
function rate(res){return S.rates.promo?S.rates.promo_rates[res]:S.rates.regular_rates[res];}
function money(n){return '$'+n.toFixed(2);}
function updateCost(){const d=Math.max(2,Math.min(45,+$('g_duration').value||5));const res=$('g_res').value;
 $('g_cost').textContent=money(d*rate(res));
 $('g_costnote').textContent=(S.rates.promo?'Promo rate until '+S.rates.promo_until+'. Regular price '+money(d*S.rates.regular_rates[res])+'.':'Regular rate.')+' Reference images and audio are free.';}
['g_duration','g_res'].forEach(id=>$(id).addEventListener('input',updateCost));
const criteria=['Hook','Stakes','Rage or curiosity','Relatability','Series legs','Visual strength','AI feasibility'];
$('scorecard').innerHTML=criteria.map((c,i)=>'<div class="score"><label>'+c+'</label><select onchange="scoreTotal()" id="sc'+i+'">'+[1,2,3,4,5].map(n=>'<option'+(n===4?' selected':'')+'>'+n+'</option>').join('')+'</select></div>').join('');
function scoreTotal(){let t=0;criteria.forEach((c,i)=>t+=+$('sc'+i).value);$('score_total').textContent=t;
 $('score_note').textContent=t>=30?'Strong. Produce the pilot.':t>=25?'Revise the weakest criteria before spending.':'Below the bar. Rethink the hook and stakes first.';}
scoreTotal();
async function uploadFile(file){const data=await new Promise(res=>{const r=new FileReader();r.onload=()=>res(r.result);r.readAsDataURL(file);});
 return api('upload_ref',{name:file.name,data});}
$('g_refs').addEventListener('change',async e=>{attachedRefs=[];
 for(const f of [...e.target.files].slice(0,50)){const r=await uploadFile(f);if(r.file)attachedRefs.push(r.file);}
 $('g_refnames').innerHTML='<small>'+attachedRefs.length+' reference image(s) attached.</small>';});
async function queueScene(scene){const body=scene||{title:$('g_title').value,prompt:$('g_prompt').value,duration:+$('g_duration').value,resolution:$('g_res').value,aspect:$('g_aspect').value,sound:$('g_sound').checked,refs:attachedRefs};
 const r=await api('queue_add',body);$('g_msg').textContent=r.error?r.error:('Queued: '+r.job.title+' at '+money(r.job.cost)+(r.job.demo?' in demo mode. Nothing charged.':' rendering on HappyWan.'));
 loadJobs();}
async function loadJobs(){const r=await api('queue_poll');const jobs=r.jobs||[];
 $('job_list').innerHTML=jobs.length?jobs.map(j=>'<div class="job"><strong>'+j.title+'</strong> <span class="badge '+(j.demo?'':'blue')+'">'+(j.demo?'Demo':'HappyWan')+'</span> <span class="badge blue">'+j.status.replace('_',' ')+'</span><br><small>'+j.duration+'s, '+j.resolution+', '+j.aspect+', est. '+money(j.cost)+'. '+j.note+'</small>'+(j.demo&&j.status!=='demo_complete'?'<progress value="'+(j.progress||0)+'" max="100"></progress>':'')+(j.result_url?'<video controls src="'+j.result_url+'"></video><p><a href="'+j.result_url+'" download>Download result</a></p>':'')+(j.status==='demo_complete'?'<p><small>Demo complete. Connect the API key and approve a spend cap to render this for real.</small></p>':'')+'</div>').join(''):'No jobs yet.';}
setInterval(loadJobs,6000);
function itemCard(it,kind){return '<div>'+(it.image?'<img class="thumb" src="'+it.image+'" alt="'+it.name+' reference">':'')+'<strong>'+it.name+'</strong>'+(it.sample?' <span class="badge">Sample</span>':'')+'<br><small>'+(it.notes||'')+'</small><p><button class="ghost" onclick="delItem(\''+kind+'\',\''+it.id+'\')">Remove</button></p></div>';}
async function delItem(kind,id){await api('delete_item',{kind,id});load();}
async function addCast(){let image='';const f=$('c_img').files[0];if(f){const r=await uploadFile(f);image=r.url||'';}
 await api('save_item',{kind:'cast',item:{name:$('c_name').value,notes:$('c_notes').value,image}});load();}
async function addLoc(){let image='';const f=$('l_img').files[0];if(f){const r=await uploadFile(f);image=r.url||'';}
 await api('save_item',{kind:'locations',item:{name:$('l_name').value,notes:$('l_notes').value,image}});load();}
async function addEpisode(){await api('save_item',{kind:'episodes',item:{title:$('e_title').value||'Untitled episode',scenes:[]}});load();}
async function queueEpisode(id){const ep=S.data.episodes.find(e=>e.id===id);for(const s of ep.scenes){await api('queue_add',{title:ep.title+': '+s.title,prompt:s.prompt,duration:s.duration,resolution:s.resolution,aspect:'9:16',sound:true,refs:[]});}loadJobs();location.hash='#queue';}
function renderEpisodes(){$('episode_list').innerHTML=S.data.episodes.map(ep=>{const dur=ep.scenes.reduce((a,s)=>a+s.duration,0);
 const cost=ep.scenes.reduce((a,s)=>a+s.duration*rate(s.resolution),0);
 return '<div class="job"><strong>'+ep.title+'</strong>'+(ep.sample?' <span class="badge">Seed project</span>':'')+'<br><small>'+ep.scenes.length+' scenes, '+dur+' seconds total, HappyWan cost '+money(cost)+(S.rates.promo?' at promo rates':'')+'.</small><ul>'+ep.scenes.map(s=>'<li><small>'+s.title+', '+s.duration+'s, '+s.resolution+', '+money(s.duration*rate(s.resolution))+'</small></li>').join('')+'</ul><button class="ghost" onclick="queueEpisode(\''+ep.id+'\')">Queue all scenes</button></div>';}).join('');}
async function load(){S=await api('state');
 $('modebar').innerHTML=S.settings.demo_mode?'<span class="badge">Demo mode</span> <strong>Full studio, honest labels.</strong> <small>No fal.ai key and spend approval yet, so generations simulate in the queue and nothing is charged. Cost estimates use real HappyWan rates.</small>':'<span class="badge blue">Live generation</span> <strong>HappyWan connected.</strong> <small>Spend cap '+money(S.settings.spend_cap_usd)+' per job.</small>';
 $('cast_list').innerHTML=S.data.cast.map(it=>itemCard(it,'cast')).join('');
 $('loc_list').innerHTML=S.data.locations.map(it=>itemCard(it,'locations')).join('');
 $('lib_list').innerHTML=S.data.library.map(it=>'<div><img class="thumb" src="'+it.image+'" alt="'+it.title+' cover"><strong>'+it.title+'</strong><br><span class="badge">'+it.kind+'</span><br><small>'+it.note+'</small></div>').join('');
 $('settings_box').innerHTML='<p>API key: <strong>'+(S.settings.key_present?'Connected, '+S.settings.key_masked:'Not connected yet')+'</strong><br>Spend cap per job: <strong>'+money(S.settings.spend_cap_usd)+'</strong><br>Model: <strong>HappyWan via fal.ai</strong>, text-to-video and reference-to-video, 2 to 45 seconds, native sound.<br>Rates: 480p $0.025, 720p $0.05, 1080p $0.10 per second promo until '+S.rates.promo_until+', then double.</p>';
 renderEpisodes();updateCost();loadJobs();}
load();
</script>
<?php endif; ?>
</body></html>
