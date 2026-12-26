(function(){var C=window.SVAP;if(!C)return;if(navigator.doNotTrack==="1")return;if(cookie("sv_consent")!=="1")return;
function rid(){var a=new Uint8Array(16);(window.crypto||{}).getRandomValues?crypto.getRandomValues(a):a.forEach(function(_,i){a[i]=Math.random()*256|0});return Array.from(a,function(b){return("0"+b.toString(16)).slice(-2)}).join("")}
function cookie(n){var m=document.cookie.match("(?:^|; )"+n+"=([^;]*)");return m?decodeURIComponent(m[1]):""}
var vid=cookie("sv_vid");if(!vid){vid=rid();document.cookie="sv_vid="+vid+";path=/;max-age=31536000;SameSite=Lax"}
var sid="",last=0;try{var s=JSON.parse(sessionStorage.getItem("svap_s")||"{}");sid=s.id||"";last=s.last||0}catch(e){}
var now=Date.now();if(!sid||now-last>18e5){sid=rid()}
function saveS(){try{sessionStorage.setItem("svap_s",JSON.stringify({id:sid,last:Date.now()}))}catch(e){}}
saveS();
var q=new URLSearchParams(location.search);
var base={t:C.token,sid:sid,vid:vid,url:location.href.split("#")[0],title:document.title,ref:document.referrer||"",us:q.get("utm_source")||"",um:q.get("utm_medium")||"",uc:q.get("utm_campaign")||""};
function send(e,p){var b=Object.assign({},base,{e:e,p:p||{}});b.p.sw=screen.width;b.p.sh=screen.height;saveS();var body=JSON.stringify(b);
try{if(navigator.sendBeacon&&navigator.sendBeacon(C.endpoint,new Blob([body],{type:"application/json"})))return}catch(x){}
try{fetch(C.endpoint,{method:"POST",headers:{"Content-Type":"application/json"},body:body,keepalive:true,credentials:"same-origin"})}catch(x){}}
send("pageview",{ptype:C.ctx.ptype,oid:C.ctx.oid});
if(C.ctx.search)send("site_search",{term:C.ctx.search});
var depths=[25,50,75,90],hit={};
addEventListener("scroll",function(){var h=document.documentElement;var d=h.scrollHeight-h.clientHeight;if(d<=0)return;var pct=Math.round(h.scrollTop/d*100);depths.forEach(function(m){if(pct>=m&&!hit[m]){hit[m]=1;send("scroll",{depth:m})}})},{passive:true});
var ext=C.ext||[];
function sig(el){if(!el||!el.tagName)return"unknown";var s=el.tagName.toLowerCase();if(el.id)s+="#"+el.id;else if(el.className&&typeof el.className==="string"){var cl=el.className.trim().split(/\s+/).slice(0,2).join(".");if(cl)s+="."+cl}return s.slice(0,120)}
function interactive(el){var n=el;while(n&&n!==document.body){var t=(n.tagName||"").toLowerCase();if("a,button,input,select,textarea,label,video".indexOf(t)>-1||n.getAttribute&&(n.getAttribute("role")==="button"||n.hasAttribute("data-sv-track")||n.hasAttribute("onclick")))return n;n=n.parentElement}return null}
var clicks={};
document.addEventListener("click",function(ev){var t=ev.target;if(!t||!t.tagName)return;
var doc=document.documentElement;var x=Math.round(ev.pageX/Math.max(1,doc.scrollWidth)*1000),y=Math.round(ev.pageY/Math.max(1,doc.scrollHeight)*1000);
var inter=interactive(t);var el=inter||t;var s=sig(el);var txt=(el.textContent||"").trim().replace(/\s+/g," ").slice(0,100);
var href="";if(el.tagName==="A"&&el.href)href=el.href.slice(0,300);
send("element_click",{el:s,text:txt,href:href,x:x,y:y});
var now=Date.now();var arr=(clicks[s]=clicks[s]||[]).filter(function(ts){return now-ts<1000});arr.push(now);clicks[s]=arr;
if(arr.length>=3){send("rage_click",{el:s,text:txt,x:x,y:y});clicks[s]=[]}
if(!inter)send("dead_click",{el:s,text:txt,x:x,y:y});
var c=t.closest?t.closest("[data-sv-track]"):null;
if(c){send("cta_click",{label:(c.getAttribute("data-sv-track")||"").slice(0,100),x:x,y:y});return}
var a=t.closest?t.closest("a[href]"):null;if(!a)return;var u;try{u=new URL(a.href,location.href)}catch(x2){return}
var path=u.pathname.toLowerCase(),e2=path.indexOf(".")>-1?path.split(".").pop():"";
if(ext.indexOf(e2)>-1){send("file_download",{file:path.split("/").pop(),href:u.href,label:txt});return}
if(u.hostname&&u.hostname!==location.hostname)send("outbound_click",{href:u.href,label:txt})},{passive:true});
document.querySelectorAll("video").forEach(function(v,i){var id=v.currentSrc||v.src||("video-"+i),f={};
v.addEventListener("play",function(){if(!f.p){f.p=1;send("video_play",{video:id.slice(-120)})}});
v.addEventListener("timeupdate",function(){if(v.duration&&!f.h&&v.currentTime/v.duration>=0.5){f.h=1;send("video_50",{video:id.slice(-120)})}});
v.addEventListener("ended",function(){send("video_complete",{video:id.slice(-120)})})});
var yt=document.querySelectorAll('iframe[src*="youtube.com/embed"],iframe[src*="youtube-nocookie.com/embed"]');
if(yt.length){var sc=document.createElement("script");sc.src="https://www.youtube.com/iframe_api";sc.async=true;document.head.appendChild(sc);
window.onYouTubeIframeAPIReady=function(){yt.forEach(function(f,i){try{var half=false;new YT.Player(f,{events:{onStateChange:function(ev){var id="youtube-"+i;if(ev.data===1)send("video_play",{video:id});if(ev.data===0)send("video_complete",{video:id});
if(ev.data===1&&!half){var iv=setInterval(function(){try{var p=ev.target;if(p.getDuration&&p.getCurrentTime()/p.getDuration()>=0.5){half=true;send("video_50",{video:id});clearInterval(iv)}}catch(x){clearInterval(iv)}},2000)}}}})}catch(x){}})}}
})();
