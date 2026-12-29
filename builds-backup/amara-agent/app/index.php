<?php
require_once dirname(__DIR__)."/wp-load.php";
if(!is_user_logged_in() || !current_user_can("manage_options")){
  wp_redirect(wp_login_url("https://skillzversity.com/agents/")); exit;
}
header("X-Robots-Tag: noindex, nofollow");
?><!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex,nofollow"><meta name="theme-color" content="#050f1e">
<title>Skillzversity Agents</title><link rel="manifest" href="manifest.webmanifest?v=2">
<link rel="icon" href="icon-192.png"><link rel="stylesheet" href="style.css?v=13"></head><body>
<div class="glow"></div>
<header class="topbar">
 <div class="avatar"><img src="amara.webp?v=1" alt="Amara, Skillzversity Sales Agent"><span class="dot"></span></div>
 <div class="who"><div class="name">Amara</div><div class="role">Elite Sales and Market Research · turn interest into money</div></div>
 <button id="callbtn" type="button" aria-label="Call Amara" title="Call Amara">📞</button>
 <span id="onoff" class="pill on"></span>
</header>
<main>
<section id="tab-chat" class="tab active">
 <div class="hero" id="hero"><img class="hero-face" src="amara.webp?v=1" alt="Amara"><div><b>Hi Chris, I am Amara.</b><span>Your elite sales and market research agent. Full internal privileges, market research and pipeline analysis. Nothing external sends without your approval.</span></div></div>
 <div id="noticed-chat"></div><div id="chat"></div>
 <div class="chips">
  <button class="chip" data-q="Give me today's report">Report</button>
  <button class="chip" data-q="Show me hot leads">Hot leads</button>
  <button class="chip" data-q="Draft a promo for the Excel course">Draft promo</button>
  <button class="chip" data-q="Do elite market research: compare our Excel and Power BI pricing and positioning, use live pipeline numbers, cite sources, and propose one experiment">Market research</button>
  <button class="chip" data-q="pause">Pause</button>
  <button class="chip" id="voicetoggle" type="button">Voice replies: off</button>
 </div>
<div id="voicestatus" class="status" aria-live="polite"></div>
</section>
<section id="tab-pipeline" class="tab">
 <h2>Amara noticed</h2><p class="sub">She checks every 30 minutes, studies daily at 06:00, briefs at 07:00 Toronto. Drafts wait for your approval, nothing sends.</p><div id="noticed-pipeline"></div><h2>Live traffic</h2><p class="sub">Live traffic, all visitors counted in aggregate, cookies or no cookies, your views excluded. Bots shown separately.</p><div id="livetraffic"><div class="note">Loading live traffic…</div></div>
<h2>Pipeline</h2><p class="sub">Real aggregate data from your live site, 2026-12-27. No invented leads.</p>
 <div class="note">Today: no hot leads individually identified yet. That is honest counting, not a failure.</div>
 <section id="pipeline" class="grid"></section>
 <div class="card spend"><span>Spend</span><b>US$0</b><small>Free-tier brain. No model spend, no signups.</small></div>
</section>
<section id="tab-drafts" class="tab">
 <h2>Drafts awaiting you</h2><p class="sub">Approve marks it approved only. It does not send in v1.</p>
 <section id="drafts"></section>
</section>
<section id="tab-more" class="tab">
 <h2>More</h2>
 <div class="card"><b>Agent control</b><div class="status">Pause or resume Amara, your sales agent.</div><button id="toggle" class="wide"></button></div>
 <div class="card" id="mcp-panel"><b>Skillzversity MCP</b><div class="status">Breaker panel. Amara Elite: full internal privileges, research tools, approval-first writes. Your server, your plug, your rules.</div><div id="mcp-body"><div class="note">Loading MCP panel…</div></div></div>
 <div class="card"><b>Connect AI brain</b><div class="status">Paste a free Gemini API key once. Stored on your server outside the public website, only for this agent.</div>
 <input id="brainkey" type="password" placeholder="Gemini API key"><button id="brainsave" class="approve wide">Connect brain</button><div id="brainmsg" class="status"></div></div>
 <div class="card"><b>Rules in plain language</b>
 <textarea id="rules" rows="7">Never invent results or prices. Never promise jobs or income. Ask Chris before any message sends. Prices in USD. No asterisks in outbound copy. No posting until Chris says resume. Respect the Dec 29 trust gate.</textarea>
 <button id="saverules" class="approve wide">Save rules</button><div id="rulesaved" class="status"></div></div>
 <div class="card"><b>Notifications</b><div class="status" id="pushstatus">Let Amara alert this phone when she notices something.</div><button id="pushbtn" class="approve wide">Enable notifications</button></div><h2>Catalogue it sells from</h2><div class="card" id="courses"></div>
 <h2>Activity log</h2><div class="card" id="activity"></div>
</section>
</main>
<div id="composer">
 <button id="attach" type="button" aria-label="Attach image" title="Attach image">+</button>
 <input id="imgfile" type="file" accept="image/*" hidden>
 <div id="composer-main">
  <div id="imgpreview" hidden><img id="imgthumb" alt="Selected image"><button id="imgclear" type="button" aria-label="Remove image">×</button></div>
  <input id="chatin" placeholder="Message Amara" autocomplete="off">
 </div>
 <button id="mic" type="button" aria-label="Talk to Amara" title="Talk to Amara">🎤</button>
 <button id="chatsend" aria-label="Send">↑</button>
</div>

<div id="callscreen" hidden role="dialog" aria-label="Call with Amara">
 <img class="call-bg" src="amara.webp?v=1" alt="">
 <div class="call-shade"></div>
 <div class="call-inner">
  <div class="call-top"><div class="call-name">Amara</div><div class="call-role">Skillzversity Sales Agent</div>
  <div id="callstatus">Connecting…</div><div id="calltimer">00:00</div></div>
  <img class="call-face" id="callface" src="amara.webp?v=1" alt="Amara">
  <div class="call-wave" id="callwave" aria-hidden="true"><span></span><span></span><span></span><span></span><span></span></div>
  <button id="callcaptionsbtn" type="button">Captions: off</button>
  <div id="callcaptions" aria-live="polite" hidden></div>
  <div class="call-controls">
   <button id="callmute" type="button"><span>🎙️</span>Mute</button>
   <button id="calltalk" type="button"><span>💬</span>Talk</button>
   <button id="callspeaker" type="button"><span>🔊</span>Speaker</button>
   <button id="callend" type="button"><span>📞</span>End call</button>
  </div>
  <div class="call-note">In-app voice call. Not a phone-network call.</div>
 </div>
</div>
<nav id="bottomnav">
 <button data-tab="chat" class="active"><span>◐</span>Chat<em id="badge-chat" class="badge" hidden></em></button>
 <button data-tab="pipeline"><span>▦</span>Pipeline<em id="badge-pipeline" class="badge" hidden></em></button>
 <button data-tab="drafts"><span>✎</span>Drafts</button>
 <button data-tab="more"><span>•••</span>More</button>
</nav>
<script>window.SALES_DATA={"generated": "2026-12-27", "pipeline": [{"label": "Registered users", "value": 1041}, {"label": "Enrolments", "value": 843}, {"label": "Active enrolments", "value": 74}, {"label": "Paused enrolments", "value": 702}, {"label": "Subscribers", "value": 1117}, {"label": "Resume Builder translations", "value": 7}, {"label": "New users, last 30 days", "value": 4}, {"label": "Hot leads identified", "value": 0}], "courses": [{"title": "Data Analysis with Microsoft Excel", "price": 13.99, "url": "https://skillzversity.com/courses/data-analysis-with-microsoft-excel/"}, {"title": "Database Management with MySQL", "price": 13.99, "url": "https://skillzversity.com/courses/database-management-with-mysql/"}, {"title": "Business Intelligence with Power BI", "price": 13.99, "url": "https://skillzversity.com/courses/business-intelligence-with-power-bi/"}, {"title": "Power BI DAX & Projects \u2013 Power BI Internship", "price": 20.0, "url": "https://skillzversity.com/courses/power-bi-dax-projects-power-bi-internship/"}, {"title": "Business Intelligence with Tableau Desktop", "price": 14.99, "url": "https://skillzversity.com/courses/business-intelligence-with-tableau-desktop/"}, {"title": "End-to-End Data Analysis Projects with Microsoft Excel", "price": 24.99, "url": "https://skillzversity.com/courses/end-to-end-data-analysis-projects-with-microsoft-excel/"}, {"title": "Database Management Internship with SQL", "price": 15.0, "url": "https://skillzversity.com/courses/database-management-internship-with-sql/"}, {"title": "Financial Analysis & Reporting with SQL", "price": 14.99, "url": "https://skillzversity.com/courses/financial-analysis-reporting-with-sql/"}, {"title": "Financial Analysis, Accounting & Modeling with Microsoft Excel", "price": 25.0, "url": "https://skillzversity.com/courses/financial-analysis-accounting-amp-modeling-with-microsoft-excel/"}, {"title": "Human Resources Analytics with Microsoft Excel", "price": 14.99, "url": "https://skillzversity.com/courses/human-resources-analytics-with-microsoft-excel/"}, {"title": "The Project Management Course: Beginner to PROject Manager", "price": 50.0, "url": "https://skillzversity.com/courses/the-project-management-course-beginner-to-project-manager/"}, {"title": "Power Point Presentation & Infographics Mastery", "price": 14.99, "url": "https://skillzversity.com/courses/power-point-presentation-infographics-mastery/"}, {"title": "Graphic Design with CorelDRAW and Adobe Photoshop", "price": 14.99, "url": "https://skillzversity.com/courses/graphic-design-with-coreldraw-and-adobe-photoshop/"}, {"title": "Data Analysis with Python Programming", "price": 14.99, "url": "https://skillzversity.com/courses/data-analysis-with-python-programming/"}], "drafts": [{"id": "d1", "segment": "Resume Builder users", "count": "7 translations recorded", "title": "Finish your resume, then match it to a job", "body": "Hi, you started building your resume with Skillzversity. Your progress is saved. Finish it free, download it, then use Job Tracker to match it against real roles. Want me to send you the link to continue?"}, {"id": "d2", "segment": "Subscribers who have not bought", "count": "1,117 subscribers", "title": "Start with Excel, the career skill employers ask for", "body": "Hi, Skillzversity Data Analysis with Microsoft Excel is US$13.99 and taught by a real instructor showing AI at work. You build real projects you can show an employer. Want the course link and the full outline?"}, {"id": "d3", "segment": "Paused enrolments \u2014 HOLD until Dec 29 trust gate", "count": "702 paused enrolments", "title": "Your progress is saved", "body": "Hi, your Skillzversity progress is saved and has not been deleted. When you are ready to continue, reply and I will show you exactly where you stopped and what your options are. No pressure."}], "activity": [{"when": "2026-12-27", "what": "Sales Agent v1 created. Draft-only mode. Nothing sent."}, {"when": "2026-12-27", "what": "Catalogue grounded: 14 courses, real USD prices."}, {"when": "2026-12-27", "what": "Pipeline counted from live site aggregates. No individual leads invented."}]};</script><script src="app.js?v=14"></script></body></html>