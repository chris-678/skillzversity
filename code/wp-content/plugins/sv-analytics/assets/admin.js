(function(){var a=document.getElementById("sv-ap-active");if(!a||!window.SVAP_ADMIN)return;
function esc(s){return String(s==null?"":s).replace(/[&<>"']/g,function(c){return{"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[c]})}
function load(){var fd=new FormData();fd.append("action","sv_ap_realtime");fd.append("nonce",SVAP_ADMIN.nonce);
fetch(SVAP_ADMIN.ajax,{method:"POST",body:fd,credentials:"same-origin"}).then(function(r){return r.json()}).then(function(j){
if(!j.success)return;var d=j.data;a.textContent=d.active;
var p="<table class='widefat striped'><thead><tr><th>Page</th><th>Views</th></tr></thead><tbody>";
(d.pages||[]).forEach(function(r){p+="<tr><td>"+esc(r.page_url)+"</td><td>"+esc(r.views)+"</td></tr>"});
p+="</tbody></table>";document.getElementById("sv-ap-rt-pages").innerHTML=p;
var f="<table class='widefat striped'><thead><tr><th>Time</th><th>Event</th><th>Page</th><th>Device</th><th>Country</th></tr></thead><tbody>";
(d.feed||[]).forEach(function(r){f+="<tr><td>"+esc(r.created_at)+"</td><td>"+esc(r.event_type)+"</td><td>"+esc(r.page_title||r.page_url)+"</td><td>"+esc(r.device)+"</td><td>"+esc(r.country)+"</td></tr>"});
f+="</tbody></table>";document.getElementById("sv-ap-rt-feed").innerHTML=f;
}).catch(function(){})}
load();setInterval(load,10000)})();
