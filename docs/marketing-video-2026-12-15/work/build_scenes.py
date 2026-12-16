from PIL import Image, ImageDraw, ImageFont, ImageFilter
import math, os, random

W,H = 1920,1080
OUT = os.path.expanduser("~/workspace/goals/skillzversity-custom-lms/files/marketing-video-2026-12-15/work/scenes")
BRAND = os.path.expanduser("~/workspace/goals/skillzversity-custom-lms/brand")
os.makedirs(OUT, exist_ok=True)

NAVY=(10,31,68); DEEP=(5,16,38); BLUE=(11,61,255); SKY=(96,140,255); ORANGE=(255,138,30)
WHITE=(255,255,255); MUTED=(185,198,228); CARD=(16,42,88); CARD2=(22,54,110); LINE=(52,84,150)

FB="/usr/share/fonts/truetype/noto/NotoSans-Bold.ttf"
FS="/usr/share/fonts/truetype/noto/NotoSans-SemiBold.ttf"
FR="/usr/share/fonts/truetype/noto/NotoSans-Regular.ttf"
def f(path,size): return ImageFont.truetype(path,size)

def bg(w=W,h=H):
    img=Image.new("RGB",(w,h),DEEP)
    d=ImageDraw.Draw(img,"RGBA")
    for y in range(h):
        t=y/h
        c=tuple(int(DEEP[i]+(NAVY[i]-DEEP[i])*t) for i in range(3))
        d.line([(0,y),(w,y)],fill=c)
    # orbs
    orb=Image.new("RGBA",(w,h),(0,0,0,0)); od=ImageDraw.Draw(orb)
    od.ellipse([-260,-300,520,480],fill=(11,61,255,90))
    od.ellipse([w-560,h-420,w+240,h+300],fill=(255,138,30,55))
    od.ellipse([w-900,-360,w-180,300],fill=(96,140,255,45))
    orb=orb.filter(ImageFilter.GaussianBlur(90))
    img=Image.alpha_composite(img.convert("RGBA"),orb).convert("RGB")
    return img

def rr(d,box,r,fill=None,outline=None,width=1):
    d.rounded_rectangle(box,radius=r,fill=fill,outline=outline,width=width)

def wrap(d,text,font,maxw):
    words=text.split(); lines=[]; cur=""
    for wd in words:
        t=(cur+" "+wd).strip()
        if d.textlength(t,font=font)<=maxw: cur=t
        else: lines.append(cur); cur=wd
    if cur: lines.append(cur)
    return lines

def text(d,xy,s,font,fill=WHITE,anchor="la",spacing=8,align="left"):
    d.multiline_text(xy,s,font=font,fill=fill,anchor=anchor,spacing=spacing,align=align)

def wrap_text(d,xy,s,font,maxw,fill=WHITE,lh=1.25,align="left"):
    lines=wrap(d,s,font,maxw)
    y=xy[1]
    for ln in lines:
        if align=="center":
            d.text((xy[0]+maxw/2,y),ln,font=font,fill=fill,anchor="ma")
        else:
            d.text((xy[0],y),ln,font=font,fill=fill,anchor="la")
        y+=int(font.size*lh)
    return y

def stars(d,x,y,size=26,gap=6,color=ORANGE,n=5):
    for i in range(n):
        cx=x+i*(size+gap)+size/2; cy=y+size/2; pts=[]
        for k in range(10):
            r=size/2 if k%2==0 else size/4.4
            a=-math.pi/2+k*math.pi/5
            pts.append((cx+r*math.cos(a),cy+r*math.sin(a)))
        d.polygon(pts,fill=color)

def chip(d,x,y,s,fill=CARD2,fg=WHITE,font=None,pad=18,h=46):
    font=font or f(FS,24)
    w=int(d.textlength(s,font=font))+pad*2
    rr(d,[x,y,x+w,y+h],h//2,fill=fill)
    d.text((x+w/2,y+h/2),s,font=font,fill=fg,anchor="mm")
    return x+w

def subtitle(img,s):
    d=ImageDraw.Draw(img,"RGBA")
    font=f(FS,34)
    lines=wrap(d,s,font,1500)
    bh=len(lines)*44+36
    y0=H-bh-28
    rr(d,[(W-1580)//2,y0,(W+1580)//2,H-28],18,fill=(0,0,0,165))
    y=y0+18
    for ln in lines:
        d.text((W/2,y),ln,font=font,fill=WHITE,anchor="ma"); y+=44
    return img

def kicker(d,x,y,s):
    d.text((x,y),s.upper(),font=f(FB,26),fill=ORANGE,anchor="la")

SUBS=[
"Skillzversity just levelled up. Our brand-new learning platform is live, rebuilt from scratch to help you learn the skills the future pays for.",
"Pages load in about half a second. A clean, mobile-first design, light and dark mode, and a learning experience that simply flows, on any device.",
"Learn from real instructors who show you how to put AI to work. Project-based courses in AI, data analytics, and digital marketing, with full curriculum previews before you enrol. Over a thousand learners are already building real careers with us.",
"Stuck on a lesson? AI help is built into every lesson. Ask a question and get a plain-language explanation, or tap once for a clear summary. Support that keeps you moving.",
"Questions about courses or careers? Our AI chat assistant answers instantly, right on the site. Honest guidance, real prices, and the right course for your goal.",
"And you do not have to take our word for it. Real student reviews, with real names, sit on every course page. Five stars from eleven reviews on Data Analysis with Microsoft Excel.",
"Finish a course and earn a certificate employers can verify with a code. Your dashboard tracks your progress, your certificates, and exactly where you left off.",
"Getting started takes a minute. Sign up with Google or Facebook, or with your email. Checkout is secure with Paystack, and login-first checkout keeps your account protected.",
"Teaching with us? Build courses with quizzes, assignments, and live sessions. Track grades and earnings in one place, and apply to teach in minutes.",
"Skillzversity sells careers, not courses. Wherever you are today, your next career move starts here. Explore courses now at skillzversity.com.",
]

logo_dark=Image.open(f"{BRAND}/logo-lockup-dark.png").convert("RGBA")
logo_mark=Image.open(f"{BRAND}/logo-mark.png").convert("RGBA")

# ---------- Scene 1: Intro ----------
img=bg(); d=ImageDraw.Draw(img,"RGBA")
lw=620; lh=int(logo_dark.height*lw/logo_dark.width)
img.paste(logo_dark.resize((lw,lh)),((W-lw)//2,150),logo_dark.resize((lw,lh)))
text(d,(W/2,430),"Skillzversity just levelled up",f(FB,88),anchor="ma")
rr(d,[W/2-120,560,W/2+120,572],6,fill=ORANGE)
text(d,(W/2,610),"Learn the skills the future pays for.",f(FS,44),fill=MUTED,anchor="ma")
chip(d,W/2-215,700,"NEW PLATFORM · LIVE NOW",fill=BLUE,font=f(FB,26),h=54)
img=subtitle(img,SUBS[0]); img.save(f"{OUT}/s01.png")

# ---------- Scene 2: Speed & design ----------
img=bg(); d=ImageDraw.Draw(img,"RGBA")
kicker(d,120,80,"01 · A brand-new platform")
text(d,(120,125),"Fast. Clean. Built for learning.",f(FB,64))
# browser frame
rr(d,[120,250,1180,830],20,fill=(13,30,64),outline=LINE,width=2)
rr(d,[120,250,1180,310],20,fill=(20,44,92)); d.rectangle([120,290,1180,310],fill=(20,44,92))
for i,c in enumerate([(255,95,86),(255,189,46),(39,201,63)]): d.ellipse([150+i*34,272,168+i*34,290],fill=c)
rr(d,[270,266,760,296],15,fill=(10,26,56)); d.text((292,281),"skillzversity.com",font=f(FR,20),fill=MUTED,anchor="lm")
# mini hero inside
mk=logo_mark.resize((54,int(54*logo_mark.height/logo_mark.width)))
img.paste(mk,(160,340),mk)
d.text((228,368),"Skillzversity",font=f(FB,30),fill=WHITE,anchor="lm")
wrap_text(d,(160,440),"Learn the skills the future pays for.",f(FB,52),620,lh=1.15)
wrap_text(d,(160,580),"Practical, project-based courses in AI, Data Analytics and digital marketing — taught by real instructors.",f(FR,26),600,fill=MUTED,lh=1.3)
rr(d,[160,700,400,756],28,fill=ORANGE); d.text((280,728),"Explore courses",font=f(FB,24),fill=(20,20,20),anchor="mm")
rr(d,[420,700,680,756],28,outline=SKY,width=2); d.text((550,728),"Meet your instructors",font=f(FS,24),fill=WHITE,anchor="mm")
# progress card inside browser
rr(d,[820,440,1130,640],16,fill=CARD2)
d.text((850,470),"Your progress this week",font=f(FS,22),fill=MUTED,anchor="la")
d.text((850,510),"Module 4 · Visualisation",font=f(FB,26),fill=WHITE,anchor="la")
rr(d,[850,560,1100,576],8,fill=(40,70,130)); rr(d,[850,560,1030,576],8,fill=ORANGE)
d.text((850,592),"72%",font=f(FB,26),fill=ORANGE,anchor="la")
# right rail stats
rr(d,[1240,250,1800,470],20,fill=CARD,outline=LINE,width=2)
d.text((1285,290),"≈ 0.5s",font=f(FB,84),fill=ORANGE,anchor="la")
d.text((1285,395),"page loads, rebuilt from scratch",font=f(FR,26),fill=MUTED,anchor="la")
y=510
for s in ["Mobile-first design","Light + dark mode","Cleaner, calmer learning"]:
    y=chip(d,1240,y,s,h=52,font=f(FS,25))+0; y+=72
img=subtitle(img,SUBS[1]); img.save(f"{OUT}/s02.png")

# ---------- Scene 3: Courses ----------
img=bg(); d=ImageDraw.Draw(img,"RGBA")
kicker(d,120,80,"02 · Learn with real instructors")
text(d,(120,125),"Real instructors. Real projects. Real careers.",f(FB,58))
cards=[
 ("Data Analysis with\nMicrosoft Excel","78 lessons · All levels","Awesome Emmanuel","$13.99","5.0 · 11 reviews",(16,124,65)),
 ("Business Intelligence\nwith Power BI","21 lessons · All levels","Awesome Emmanuel","$13.99","4.0 · 5 reviews",(242,200,17)),
 ("Power BI DAX & Projects\nPower BI Internship","53 lessons · All levels","Awesome Emmanuel","$20.00","Project-based",(11,61,255)),
]
x=120
for title,meta,inst,price,rate,col in cards:
    rr(d,[x,260,x+520,760],20,fill=CARD,outline=LINE,width=2)
    rr(d,[x,260,x+520,400],20,fill=col); d.rectangle([x,380,x+520,400],fill=col)
    d.text((x+36,320),{"Data Analysis with":"EXCEL","Business Intelligence":"POWER BI","Power BI DAX & Projects":"DAX · PROJECTS"}.get(title.split("\n")[0],"COURSE"),font=f(FB,34),fill=WHITE,anchor="lm")
    y=wrap_text(d,(x+36,430),title.replace("\n"," "),f(FB,32),448,lh=1.2)
    d.text((x+36,y+8),meta,font=f(FR,24),fill=MUTED,anchor="la")
    d.text((x+36,y+48),inst,font=f(FS,24),fill=SKY,anchor="la")
    stars(d,x+36,y+96,24)
    d.text((x+36+5*30+12,y+96),rate,font=f(FS,24),fill=WHITE,anchor="la")
    d.text((x+36,690),price,font=f(FB,40),fill=ORANGE,anchor="la")
    rr(d,[x+330,678,x+484,730],26,fill=BLUE); d.text((x+407,704),"View course",font=f(FS,22),fill=WHITE,anchor="mm")
    x+=560
rr(d,[120,782,1800,858],16,fill=(20,44,92))
d.text((W/2,820),"1,096 learners building real careers  ·  Full curriculum previews before you enrol",font=f(FS,28),fill=WHITE,anchor="mm")
img=subtitle(img,SUBS[2]); img.save(f"{OUT}/s03.png")

# ---------- Scene 4: AI help in lessons ----------
img=bg(); d=ImageDraw.Draw(img,"RGBA")
kicker(d,120,80,"03 · AI help inside every lesson")
text(d,(120,125),"Stuck? Get help without leaving the lesson.",f(FB,56))
# player
rr(d,[120,260,1150,830],20,fill=(8,18,40),outline=LINE,width=2)
d.polygon([(560,470),(560,620),(700,545)],fill=ORANGE)
d.text((160,300),"Data Analysis with Microsoft Excel",font=f(FB,28),fill=WHITE,anchor="la")
d.text((160,345),"Lesson 12 · PivotTables in practice",font=f(FR,24),fill=MUTED,anchor="la")
rr(d,[160,740,1110,756],8,fill=(40,70,130)); rr(d,[160,740,640,756],8,fill=BLUE)
d.text((160,772),"12:40 / 24:10",font=f(FR,22),fill=MUTED,anchor="la")
# AI panel
rr(d,[1200,260,1800,830],20,fill=CARD,outline=ORANGE,width=3)
d.text((1245,295),"Get AI help with this lesson",font=f(FB,30),fill=WHITE,anchor="la")
d.text((1245,340),"Stuck? Ask a question and get a plain-language explanation.",font=f(FR,21),fill=MUTED,anchor="la")
rr(d,[1245,410,1600,470],16,fill=BLUE)
wrap_text(d,(1270,425),"What does a PivotTable actually do?",f(FS,23),320,lh=1.25)
rr(d,[1330,490,1755,640],16,fill=(24,58,120))
wrap_text(d,(1355,508),"It summarises big tables fast: drag fields in, and Excel totals, groups and compares your data for you — no formulas needed.",f(FR,23),380,lh=1.3)
rr(d,[1245,680,1490,736],28,fill=ORANGE); d.text((1367,708),"Summarize lesson",font=f(FB,22),fill=(20,20,20),anchor="mm")
rr(d,[1510,680,1755,736],28,outline=SKY,width=2); d.text((1632,708),"Explain simply",font=f(FS,22),fill=WHITE,anchor="mm")
img=subtitle(img,SUBS[3]); img.save(f"{OUT}/s04.png")

# ---------- Scene 5: AI chat ----------
img=bg(); d=ImageDraw.Draw(img,"RGBA")
kicker(d,120,80,"04 · Instant answers, on the site")
text(d,(120,125),"Meet your AI chat assistant.",f(FB,64))
wrap_text(d,(120,230),"Ask about courses, prices, certificates or career paths — and get an honest answer in seconds.",f(FR,30),640,fill=MUTED,lh=1.35)
y=430
for s in ["Real course prices","Career guidance","Certificate help"]:
    chip(d,120,y,s,h=50,font=f(FS,24)); y+=70
# chat panel
rr(d,[900,180,1800,860],24,fill=(13,30,64),outline=LINE,width=2)
d.text((950,215),"Skillzversity AI Chat",font=f(FB,30),fill=WHITE,anchor="la")
d.ellipse([1690,212,1714,236],fill=(39,201,63)); d.text((1726,224),"Online",font=f(FS,22),fill=MUTED,anchor="lm")
rr(d,[1150,290,1750,370],18,fill=BLUE)
wrap_text(d,(1180,308),"Which course fits a career in data?",f(FS,25),540,lh=1.25)
rr(d,[950,400,1600,610],18,fill=CARD2)
wrap_text(d,(980,420),"Start with Data Analysis with Microsoft Excel — 78 project-based lessons, taught by Awesome Emmanuel. It builds the spreadsheet and analysis skills employers ask for first.",f(FR,24),590,lh=1.32)
rr(d,[980,560,1500,600],20,fill=ORANGE); d.text((1240,580),"Data Analysis with Microsoft Excel · $13.99",font=f(FB,20),fill=(20,20,20),anchor="mm")
rr(d,[950,640,1750,710],35,fill=(8,18,40),outline=LINE,width=2)
d.text((985,675),"Ask about courses or careers…",font=f(FR,24),fill=MUTED,anchor="lm")
d.ellipse([1660,652,1730,700],fill=ORANGE); d.polygon([(1682,662),(1682,690),(1708,676)],fill=(20,20,20))
img=subtitle(img,SUBS[4]); img.save(f"{OUT}/s05.png")

# ---------- Scene 6: Reviews (wide marquee) ----------
SW=3840
img=bg(SW,H); d=ImageDraw.Draw(img,"RGBA")
kicker(d,120,80,"05 · Real students, real reviews")
text(d,(120,125),"What our students say",f(FB,64))
rr(d,[1250,110,1800,200],20,fill=CARD,outline=ORANGE,width=2)
stars(d,1285,128,30); d.text((1285,168),"5.0 from 11 reviews · Excel course",font=f(FS,24),fill=WHITE,anchor="la")
reviews=[
 ("Daniel Adewale","Data Analysis with Microsoft Excel","Completing Data Analysis using Excel was absolutely fantastic. The lessons took me deep into formulas, Power Query and EDA — it completely transformed the way I work with data."),
 ("Onyemazuwa Osonye","Data Analysis with Microsoft Excel","This Excel class was exceptional! The lessons were clear, practical, and very easy to follow, even for beginners."),
 ("Victor Nnaemeka Ezemba","Data Analysis with Microsoft Excel","Honestly this course is worth everything! Our coach Awesome Emmanuel took time to break everything bit by bit."),
 ("TIMOTHY MERCY","Database Management with MySQL","I enjoyed this course from beginning to end. I was scared of the coding part, but the way each process was broken down amazed me."),
 ("Joseph Daniel","End-to-End Data Analysis Projects","I worked on 25 real-life projects. Challenging and rewarding — it strengthened my problem-solving skills."),
 ("Chijindu Ihejirika","Data Analysis with Microsoft Excel","Super safe for beginners with no prior knowledge to kick-start their journey."),
]
x=120
for name,course,quote in reviews:
    rr(d,[x,280,x+560,760],20,fill=CARD,outline=LINE,width=2)
    stars(d,x+36,320,26)
    wrap_text(d,(x+36,380),"“"+quote+"”",f(FR,26),488,lh=1.35)
    d.text((x+36,660),name,font=f(FB,27),fill=WHITE,anchor="la")
    d.text((x+36,700),course,font=f(FR,21),fill=SKY,anchor="la")
    x+=600
# subtitle on wide canvas (left portion visible at start; draw centered on first 1920)
img.save(f"{OUT}/s06_nosub.png")
ov=Image.new("RGBA",(1920,1080),(0,0,0,0)); od=ImageDraw.Draw(ov,"RGBA")
_sfont=f(FS,34); _lines=wrap(od,SUBS[5],_sfont,1500); _bh=len(_lines)*44+36; _y0=1080-_bh-28
rr(od,[(1920-1580)//2,_y0,(1920+1580)//2,1080-28],18,fill=(0,0,0,165))
_y=_y0+18
for _ln in _lines:
    od.text((960,_y),_ln,font=_sfont,fill=WHITE,anchor="ma"); _y+=44
ov.save(f"{OUT}/sub06.png")
img2=subtitle(img.copy(),SUBS[5]); img2.save(f"{OUT}/s06.png")

# ---------- Scene 7: Certificates + dashboard ----------
img=bg(); d=ImageDraw.Draw(img,"RGBA")
kicker(d,120,80,"06 · Proof of your progress")
text(d,(120,125),"Certificates employers can verify.",f(FB,60))
# certificate
rr(d,[120,270,980,800],18,fill=(245,247,252))
mk=logo_mark.resize((90,int(90*logo_mark.height/logo_mark.width)))
img.paste(mk,(170,320),mk)
d.text((285,362),"Skillzversity",font=f(FB,34),fill=NAVY,anchor="lm")
d.text((170,450),"CERTIFICATE OF COMPLETION",font=f(FB,24),fill=(90,110,160),anchor="la")
d.text((170,500),"Data Analysis with Microsoft Excel",font=f(FB,40),fill=NAVY,anchor="la")
d.text((170,560),"Awarded for completing all lessons, projects and assessments.",font=f(FR,23),fill=(90,110,160),anchor="la")
# QR pattern
random.seed(7); qx,qy,qs=170,620,120; cell=qs//12
d.rectangle([qx,qy,qx+qs,qy+qs],fill=WHITE,outline=NAVY,width=3)
for i in range(12):
    for j in range(12):
        if random.random()<0.45: d.rectangle([qx+i*cell,qy+j*cell,qx+(i+1)*cell-1,qy+(j+1)*cell-1],fill=NAVY)
d.text((330,650),"Scan to verify",font=f(FB,26),fill=NAVY,anchor="la")
d.text((330,690),"Unique certificate code",font=f(FR,22),fill=(90,110,160),anchor="la")
# dashboard
rr(d,[1040,270,1800,800],20,fill=CARD,outline=LINE,width=2)
d.text((1085,305),"Welcome back",font=f(FB,34),fill=WHITE,anchor="la")
rows=[("Data Analysis with Microsoft Excel",72),("Business Intelligence with Power BI",45),("2026 Data Analytics Bootcamp",12)]
y=380
for name,pct in rows:
    d.text((1085,y),name,font=f(FS,24),fill=WHITE,anchor="la")
    rr(d,[1085,y+42,1755,y+58],8,fill=(40,70,130)); rr(d,[1085,y+42,1085+int(670*pct/100),y+58],8,fill=ORANGE)
    d.text((1755,y+30),f"{pct}%",font=f(FB,24),fill=ORANGE,anchor="rm"); y+=110
x=1085
for s in ["Certificates","Lesson Q&A","Announcements"]:
    x=chip(d,x,720,s,h=46,font=f(FS,22))+16
img=subtitle(img,SUBS[6]); img.save(f"{OUT}/s07.png")

# ---------- Scene 8: Sign-up + checkout ----------
img=bg(); d=ImageDraw.Draw(img,"RGBA")
kicker(d,120,80,"07 · Start in a minute")
text(d,(120,125),"Easy sign-up. Secure checkout.",f(FB,62))
# signup card
rr(d,[120,270,900,830],20,fill=CARD,outline=LINE,width=2)
d.text((170,310),"Create your free account",font=f(FB,36),fill=WHITE,anchor="la")
rr(d,[170,380,850,450],14,fill=WHITE); d.text((510,415),"Continue with Google",font=f(FB,26),fill=(30,30,30),anchor="mm")
rr(d,[170,470,850,540],14,fill=(24,119,242)); d.text((510,505),"Continue with Facebook",font=f(FB,26),fill=WHITE,anchor="mm")
d.text((510,575),"or sign up with email",font=f(FR,22),fill=MUTED,anchor="mm")
rr(d,[170,605,850,670],14,fill=(8,18,40),outline=LINE,width=2); d.text((195,637),"you@example.com",font=f(FR,24),fill=MUTED,anchor="lm")
rr(d,[170,690,850,756],14,fill=ORANGE); d.text((510,723),"Create account",font=f(FB,26),fill=(20,20,20),anchor="mm")
# checkout card
rr(d,[980,270,1800,830],20,fill=CARD,outline=LINE,width=2)
d.text((1030,310),"Secure checkout",font=f(FB,36),fill=WHITE,anchor="la")
rr(d,[1030,380,1750,500],14,fill=(8,18,40))
d.text((1060,410),"Data Analysis with Microsoft Excel",font=f(FS,25),fill=WHITE,anchor="la")
d.text((1060,452),"$13.99",font=f(FB,32),fill=ORANGE,anchor="la")
rr(d,[1030,530,1750,600],14,fill=BLUE); d.text((1390,565),"Pay securely with Paystack",font=f(FB,26),fill=WHITE,anchor="mm")
y=640
for s in ["Login-first checkout protects your account","Instant access after payment","Cards & bank transfer"]:
    d.ellipse([1030,y+6,1050,y+26],fill=(39,201,63)); d.text((1070,y),s,font=f(FR,25),fill=MUTED,anchor="la"); y+=52
img=subtitle(img,SUBS[7]); img.save(f"{OUT}/s08.png")

# ---------- Scene 9: Instructors ----------
img=bg(); d=ImageDraw.Draw(img,"RGBA")
kicker(d,120,80,"08 · For instructors")
text(d,(120,125),"Teach on Skillzversity.",f(FB,64))
items=[
 ("Course builder","Lessons, quizzes, assignments","B"),("8 quiz types","Auto-graded + manual review","Q"),
 ("Live sessions","Meet, Zoom & Classroom links","L"),("Gradebook","Track every learner's progress","G"),
 ("Earnings","Commissions & withdrawals","E"),("Q&A & announcements","Stay close to your students","A"),
]
x,y=120,270
for i,(t,s,letter) in enumerate(items):
    cx=120+(i%3)*560; cy=270+(i//3)*250
    rr(d,[cx,cy,cx+520,cy+210],18,fill=CARD,outline=LINE,width=2)
    d.ellipse([cx+36,cy+36,cx+106,cy+106],fill=ORANGE)
    d.text((cx+71,cy+71),letter,font=f(FB,36),fill=(20,20,20),anchor="mm")
    d.text((cx+130,cy+48),t,font=f(FB,30),fill=WHITE,anchor="la")
    wrap_text(d,(cx+130,cy+92),s,f(FR,23),360,fill=MUTED,lh=1.3)
rr(d,[120,790,760,860],35,fill=ORANGE); d.text((440,825),"Apply to teach",font=f(FB,28),fill=(20,20,20),anchor="mm")
d.text((800,825),"Join Awesome Emmanuel, Izuchukwu Christian & more",font=f(FR,25),fill=MUTED,anchor="lm")
img=subtitle(img,SUBS[8]); img.save(f"{OUT}/s09.png")

# ---------- Scene 10: End card ----------
img=bg(); d=ImageDraw.Draw(img,"RGBA")
lw=700; lh=int(logo_dark.height*lw/logo_dark.width)
img.paste(logo_dark.resize((lw,lh)),((W-lw)//2,200),logo_dark.resize((lw,lh)))
text(d,(W/2,440),"Your next career move starts here.",f(FB,72),anchor="ma")
text(d,(W/2,545),"Learn the skills the future pays for.",f(FS,40),fill=MUTED,anchor="ma")
rr(d,[W/2-240,640,W/2+240,726],43,fill=ORANGE); d.text((W/2,683),"Explore courses",font=f(FB,34),fill=(20,20,20),anchor="mm")
text(d,(W/2,770),"skillzversity.com",f(FB,44),fill=SKY,anchor="ma")
img=subtitle(img,SUBS[9]); img.save(f"{OUT}/s10.png")
print("scenes done")
