<?php
// Aegis dashboard: admin-gated. https://skillzversity.com/security/
require_once dirname(__DIR__) . '/wp-load.php';
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
if (!is_user_logged_in() || !current_user_can('manage_options')) {
    wp_redirect(wp_login_url(home_url('/security/')));
    exit;
}
$nonce = wp_create_nonce('aegis_api');
$user = wp_get_current_user();
?><!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Aegis Security Agent</title>
<style>
:root{--navy:#0b1f3a;--blue:#1463d8;--orange:#f5821f;--bg:#f4f7fc;--card:#fff;--text:#12233d;--muted:#5a6b84;--line:#dbe4f2;--bad:#c62828;--warn:#e65100;--ok:#1b7f4d}
*{box-sizing:border-box}body{margin:0;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:var(--bg);color:var(--text)}
header{background:var(--navy);color:#fff;padding:16px 20px;display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between}
header h1{margin:0;font-size:22px}header h1 span{color:var(--orange)}
.sub{opacity:.85;font-size:13px}
.pill{display:inline-block;padding:3px 10px;border-radius:999px;font-size:12px;font-weight:700;background:#e8effb;color:var(--navy)}
.pill.critical{background:#fde8e8;color:var(--bad)}.pill.high{background:#fff1e5;color:var(--warn)}
.pill.medium{background:#fff8e1;color:#8d6e00}.pill.low{background:#e8f5e9;color:var(--ok)}
nav{display:flex;gap:6px;flex-wrap:wrap;padding:12px 16px 0}
nav button{border:1px solid var(--line);background:var(--card);padding:9px 14px;border-radius:10px;cursor:pointer;font-weight:600;color:var(--text)}
nav button.on{background:var(--blue);color:#fff;border-color:var(--blue)}
main{padding:16px;max-width:1100px;margin:0 auto}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px}
.card{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:16px}
.card h3{margin:0 0 8px;font-size:14px;color:var(--muted);text-transform:uppercase;letter-spacing:.04em}
.big{font-size:32px;font-weight:800}
.row{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:14px;margin-bottom:10px}
.row h4{margin:6px 0}.row p{margin:4px 0;color:var(--muted);font-size:14px;white-space:pre-wrap;word-break:break-word}
button.act{background:var(--orange);color:#fff;border:0;padding:9px 14px;border-radius:9px;font-weight:700;cursor:pointer;margin-right:8px}
button.ghost{background:#fff;color:var(--text);border:1px solid var(--line);padding:9px 14px;border-radius:9px;font-weight:600;cursor:pointer;margin-right:8px}
button.danger{background:var(--bad);color:#fff;border:0;padding:9px 14px;border-radius:9px;font-weight:700;cursor:pointer}
select,input[type=text]{padding:9px;border:1px solid var(--line);border-radius:9px;font-size:15px}
#chatlog{display:flex;flex-direction:column;gap:10px;margin-bottom:12px}
.msg{padding:12px 14px;border-radius:14px;white-space:pre-wrap;max-width:92%}
.msg.me{align-self:flex-end;background:var(--blue);color:#fff}
.msg.aegis{align-self:flex-start;background:var(--card);border:1px solid var(--line)}
.chatbar{display:flex;gap:8px}.chatbar input{flex:1}
.hidden{display:none}pre{overflow:auto;font-size:12px;background:#0b1f3a;color:#dbeafe;padding:14px;border-radius:12px}
table{width:100%;border-collapse:collapse;font-size:14px}td,th{padding:8px;border-bottom:1px solid var(--line);text-align:left;vertical-align:top}
@media(prefers-color-scheme:dark){:root{--bg:#0a1424;--card:#12233d;--text:#eaf1fc;--muted:#a9bcd8;--line:#24406b}nav button,button.ghost{background:var(--card);color:var(--text)}}
</style></head><body>
<header>
  <div><h1>Aegis <span>Security Agent</span></h1>
  <div class="sub">Active protection for Skillzversity. Signed in as <?php echo esc_html($user->user_login); ?>. Wordfence stays until Chris approves deletion.</div></div>
  <div id="modepill" class="pill">loading</div>
</header>
<nav>
  <button data-tab="overview" class="on">Overview</button>
  <button data-tab="incidents">Incidents</button>
  <button data-tab="approvals">Approvals</button>
  <button data-tab="inventory">Inventory</button>
  <button data-tab="chat">Chat with Aegis</button>
  <button data-tab="rules">Rules and breaker</button>
  <button data-tab="audit">Audit</button>
</nav>
<main>
  <section id="tab-overview"><div class="grid" id="cards"></div>
    <div class="card" style="margin-top:12px"><h3>Posture</h3><div id="posture">Loading...</div></div>
  </section>
  <section id="tab-incidents" class="hidden"><div id="incidents"></div></section>
  <section id="tab-approvals" class="hidden">
    <p>Nothing destructive runs without your tap here. WooCommerce updates are handled separately and Aegis refuses to execute them.</p>
    <div id="approvals"></div></section>
  <section id="tab-inventory" class="hidden"><div id="inventory">Loading...</div></section>
  <section id="tab-chat" class="hidden">
    <div id="chatlog"><div class="msg aegis">I am Aegis. Ask me what is happening, what needs your approval, or whether Wordfence can go yet. I answer from live evidence only.</div></div>
    <div class="chatbar"><input type="text" id="chatin" placeholder="Ask Aegis..." aria-label="Ask Aegis">
    <button class="act" id="chatsend">Send</button></div>
  </section>
  <section id="tab-rules" class="hidden">
    <div class="card"><h3>Kill switch</h3>
      <p>Active blocks attacks. Paused logs only, blocks nothing. Off makes the guard inert.</p>
      <button class="act" onclick="killSwitch('active')">Active</button>
      <button class="ghost" onclick="killSwitch('paused')">Paused (log only)</button>
      <button class="danger" onclick="killSwitch('off')">Off</button>
      <p id="killmsg"></p></div>
    <div class="card" style="margin-top:12px"><h3>Per-rule mode</h3><div id="rules"></div></div>
    <div class="card" style="margin-top:12px"><h3>Two-factor authentication (your admin account)</h3>
      <p id="totpstatus">Loading...</p>
      <button class="act" onclick="totpStart()">Start enrollment</button>
      <div id="totpenroll"></div>
      <p><input type="text" id="totpcode" placeholder="6-digit code" inputmode="numeric" autocomplete="one-time-code">
      <button class="ghost" onclick="totpConfirm()">Confirm enrollment</button>
      <button class="ghost" onclick="totpDisable()">Disable with code</button></p>
      <p id="totpmsg"></p></div>
    <div class="card" style="margin-top:12px"><h3>One-tap unblock</h3>
      <p>Clear login locks and IP blocks for an IP, an account, or everything.</p>
      <input type="text" id="unblockwhat" placeholder="IP or account or all" value="all">
      <button class="act" onclick="unblock()">Unblock</button><p id="unblockmsg"></p></div>
  </section>
  <section id="tab-audit" class="hidden"><div id="audit">Loading...</div></section>
</main>
<script>
const NONCE = <?php echo json_encode($nonce); ?>;
const $ = id => document.getElementById(id);
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
async function api(action, body) {
  const opts = body ? {method:'POST', headers:{'Content-Type':'application/json'},
    body: JSON.stringify({...body, nonce: NONCE})} : {};
  const r = await fetch('api.php?action=' + action + '&sv_internal=1', opts);
  return r.json();
}
document.querySelectorAll('nav button').forEach(b => b.onclick = () => {
  document.querySelectorAll('nav button').forEach(x => x.classList.remove('on'));
  b.classList.add('on');
  ['overview','incidents','approvals','inventory','chat','rules','audit']
    .forEach(t => $('tab-' + t).classList.toggle('hidden', t !== b.dataset.tab));
  load(b.dataset.tab);
});
async function load(tab) {
  if (tab === 'overview' || tab === 'rules') {
    const {status} = await api('status');
    $('modepill').textContent = 'Mode: ' + status.mode;
    const sev = status.incidents_by_sev || {};
    $('cards').innerHTML = [
      ['Open incidents', status.open_incidents, 'critical ' + (sev.critical||0) + ', high ' + (sev.high||0)],
      ['Pending approvals', status.pending_approvals, 'your tap required'],
      ['Active login locks', status.active_locks, 'progressive, per IP'],
      ['IP blocks', status.active_ip_blocks, 'temporary only'],
      ['Audit chain', status.audit.ok ? 'intact' : 'BROKEN', status.audit.entries + ' entries'],
      ['Last collector run', status.last_run ? status.last_run.mode : 'never',
       status.last_run ? status.last_run.finished : ''],
    ].map(c => `<div class="card"><h3>${esc(c[0])}</h3><div class="big">${esc(c[1])}</div><p>${esc(c[2])}</p></div>`).join('');
    const p = status.posture || {};
    $('posture').innerHTML = '<table>' + [
      ['Disk used', (p.disk_used_percent ?? '?') + '%'],
      ['SSL expires', (p.ssl_expires || '?') + ' (' + (p.ssl_days_left ?? '?') + ' days)'],
      ['DMARC', p.dmarc || 'none'], ['SPF', p.spf || 'none'],
      ['DKIM selector found', p.dkim_selector || 'none found'],
      ['Admins / users', (p.admin_count ?? '?') + ' / ' + (p.user_count ?? '?')],
      ['Registration open', p.registration_open ? 'yes, guarded' : 'no'],
      ['Wordfence config', p.wordfence_config_raw || '?'],
      ['CSF deny readable', p.csf_deny_readable ? ('yes, ' + p.csf_deny_count) : 'no, root-only (gap noted)'],
      ['Mail queue', p.mail_queue ?? 'unknown'],
      ['Known-good scan', status.known_good_scan
        ? ('core ' + (status.known_good_scan.core && status.known_good_scan.core.unverified ? 'UNVERIFIED'
            : ((status.known_good_scan.core.modified||[]).length + ' modified, '
               + (status.known_good_scan.core.extra_php||[]).length + ' extra PHP'))
           + '; plugins ' + status.known_good_scan.plugins.filter(x=>x.status==='verified').length + ' verified, '
           + status.known_good_scan.plugins.filter(x=>x.status==='mismatch').length + ' mismatch, '
           + status.known_good_scan.plugins.filter(x=>x.status==='custom_or_not_on_wordpress_org').length + ' custom-baseline'
           + '; malware critical ' + status.known_good_scan.malware.critical.length
           + ' in ' + status.known_good_scan.malware.files_scanned + ' files; checked '
           + status.known_good_scan.checked)
        : 'not run yet'],
      ['Critical email alerts', status.alerts
        ? ((status.alerts.email_enabled ? 'on' : 'off') + ', '
           + (status.alerts.dry_run ? 'DRY-RUN (queues only)' : 'live')
           + ', recipient ' + (status.alerts.recipient_set ? 'set' : 'NOT SET')) : '?'],
      ['Admins with 2FA', status.two_factor ? (status.two_factor.enrolled_user_ids.length
           + ' enrolled; enforcement ' + (status.two_factor.enforce_admins ? 'on' : 'off (opt-in)')) : '?'],
    ].map(r => `<tr><th>${esc(r[0])}</th><td>${esc(r[1])}</td></tr>`).join('') + '</table>';
    $('rules').innerHTML = Object.entries(status.rules).map(([rule, mode]) =>
      `<p><strong>${esc(rule)}</strong>
       <select onchange="toggleRule('${esc(rule)}', this.value)">
       ${['block','log','off'].map(m => `<option ${m===mode?'selected':''}>${m}</option>`).join('')}
       </select></p>`).join('');
  }
  if (tab === 'incidents') {
    const {incidents} = await api('incidents');
    $('incidents').innerHTML = incidents.length ? incidents.map(i =>
      `<div class="row"><span class="pill ${esc(i.sev)}">${esc(i.sev)}</span>
       <span class="pill">${esc(i.kind)}</span> <span class="pill">seen ${esc(i.count)}x</span>
       <h4>${esc(i.title)}</h4><p>${esc(i.detail)}</p>
       <p>First ${esc(i.first_seen)} - last ${esc(i.last_seen)} - ${esc(i.status)}</p></div>`).join('')
      : '<div class="row">No incidents. Clean.</div>';
  }
  if (tab === 'approvals') {
    const {approvals} = await api('approvals');
    const pending = approvals.filter(a => a.status === 'pending');
    const done = approvals.filter(a => a.status !== 'pending').slice(0, 20);
    const render = (a, actions) => `<div class="row">
      <span class="pill ${a.risk==='high'?'high':'medium'}">${esc(a.risk)} risk</span>
      <span class="pill">${esc(a.type)}</span> <span class="pill">${esc(a.status)}</span>
      <h4>${esc(a.reason)}</h4><p>${esc(JSON.stringify(a.payload))}</p>
      <p>Created ${esc(a.created)} - expires ${esc(a.expires)}${a.result ? ' - ' + esc(a.result) : ''}</p>
      ${actions ? `<button class="act" onclick="executeApproval('${esc(a.id)}')">Approve and run</button>
                   <button class="ghost" onclick="rejectApproval('${esc(a.id)}')">Reject</button>` : ''}
      </div>`;
    $('approvals').innerHTML =
      (pending.length ? pending.map(a => render(a, true)).join('') : '<div class="row">Nothing waiting for approval.</div>')
      + (done.length ? '<h3>Recent history</h3>' + done.map(a => render(a, false)).join('') : '');
  }
  if (tab === 'inventory') {
    const d = await api('inventory');
    if (!d.inventory) { $('inventory').innerHTML = '<div class="row">Collector full run has not completed yet.</div>'; return; }
    $('inventory').innerHTML = d.inventory.sites.map(s => {
      if (!s.wordpress) return `<div class="row"><h4>${esc(s.label)}</h4><p>${esc(s.note)}</p></div>`;
      const ups = (s.updates || []).map(u =>
        `<tr><td>${esc(u.slug)}</td><td>${esc(u.from)} to ${esc(u.to)}</td>
         <td>${esc(u.severity.severity)} - ${esc(u.severity.label)}${u.handled_separately ? ' - handled separately' : ''}</td></tr>`).join('');
      return `<div class="row"><h4>${esc(s.label)} - WordPress ${esc(s.core)}</h4>
        <p>${(s.plugins||[]).length} plugins, ${(s.themes||[]).length} themes, ${(s.updates||[]).length} updates available</p>
        ${ups ? '<table><tr><th>Update</th><th>Version</th><th>Severity triage</th></tr>' + ups + '</table>' : '<p>No updates pending.</p>'}
        </div>`;
    }).join('') + '<div class="row"><h4>Backups</h4><pre>' + esc(JSON.stringify(d.backups, null, 2)) + '</pre></div>';
  }
  if (tab === 'audit') {
    const d = await api('audit');
    $('audit').innerHTML = `<div class="row"><h4>Hash chain: ${d.verify.ok ? 'intact' : 'BROKEN'} (${d.verify.entries} entries)</h4></div>`
      + d.entries.map(e => `<div class="row"><span class="pill">#${esc(e.seq)}</span>
        <h4>${esc(e.event)}</h4><p>${esc(e.ts)} - ${esc(JSON.stringify(e.data))}</p></div>`).join('');
  }
}
async function executeApproval(id) {
  if (!confirm('Approve and run this action now?')) return;
  const r = await api('execute_approval', {id});
  alert(r.result ? r.result.message : JSON.stringify(r));
  load('approvals'); load('overview');
}
async function rejectApproval(id) { await api('reject_approval', {id}); load('approvals'); }
async function killSwitch(mode) {
  const r = await api('kill_switch', {mode});
  $('killmsg').textContent = 'Mode is now ' + r.mode + ' (was ' + r.before + ').';
  load('overview');
}
async function toggleRule(rule, mode) { await api('toggle_rule', {rule, mode}); }
async function unblock() {
  const r = await api('unblock', {what: $('unblockwhat').value || 'all'});
  $('unblockmsg').textContent = 'Removed ' + r.removed + ' lock/block entries.';
}
async function totpLoad() {
  const r = await api('totp_status');
  if (!r.totp) return;
  $('totpstatus').textContent = r.totp.enrolled
    ? 'Enrolled since ' + r.totp.enrolled_at + '. Recovery codes left: ' + r.totp.recovery_left + '.'
    : 'Not enrolled yet. Enrollment is opt-in until Chris turns on enforcement for all admins.';
}
async function totpStart() {
  const r = await api('totp_enroll_start', {});
  $('totpenroll').innerHTML = r.secret
    ? '<p>Add this secret to your authenticator app (manual entry, issuer Skillzversity), '
      + 'then enter the 6-digit code below within 15 minutes.</p><pre>' + esc(r.secret)
      + '\n' + esc(r.otpauth_uri) + '</pre>' : '<p>Could not start enrollment.</p>';
}
async function totpConfirm() {
  const r = await api('totp_enroll_confirm', {code: $('totpcode').value});
  $('totpmsg').textContent = r.ok
    ? 'Enrolled. Save these recovery codes now, they are shown once: ' + r.recovery_codes.join('  ')
    : 'Not enrolled: ' + (r.error || 'bad code');
  totpLoad();
}
async function totpDisable() {
  const r = await api('totp_disable', {code: $('totpcode').value});
  $('totpmsg').textContent = r.ok ? 'Two-factor disabled for your account.' : 'Not disabled: ' + (r.error || 'bad code');
  totpLoad();
}
const history = [];
async function sendChat() {
  const input = $('chatin'); const msg = input.value.trim(); if (!msg) return;
  input.value = '';
  $('chatlog').insertAdjacentHTML('beforeend', `<div class="msg me">${esc(msg)}</div>`);
  $('chatlog').insertAdjacentHTML('beforeend', '<div class="msg aegis" id="thinking">Thinking...</div>');
  const r = await api('chat', {message: msg, history});
  document.getElementById('thinking').remove();
  const reply = r.reply || 'Something went wrong. Check the incidents tab.';
  $('chatlog').insertAdjacentHTML('beforeend', `<div class="msg aegis">${esc(reply)}</div>`);
  history.push({role:'user', text:msg}, {role:'model', text:reply});
  window.scrollTo(0, document.body.scrollHeight);
}
$('chatsend').onclick = sendChat;
$('chatin').addEventListener('keydown', e => { if (e.key === 'Enter') sendChat(); });
load('overview'); totpLoad();
</script></body></html>
