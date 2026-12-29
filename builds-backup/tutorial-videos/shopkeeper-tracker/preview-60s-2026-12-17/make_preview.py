#!/usr/bin/env python3
import subprocess, pathlib, textwrap
from PIL import Image, ImageDraw, ImageFont

BASE = pathlib.Path.home()/"workspace/tutorial-videos/shopkeeper-tracker/preview-60s-2026-12-17"
SCENES = BASE/"scenes"; SCENES.mkdir(exist_ok=True)
W,H = 1920,1080
NAVY=(10,18,38); NAVY2=(16,32,64); TEAL=(20,184,166); GOLD=(245,197,66); WHITE=(245,248,255); MUT=(170,185,210); CARD=(255,255,255); INK=(15,23,42); AMBER=(245,158,11); GREEN=(34,197,94); RED=(239,68,68)
FB="/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf"; FR="/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf"
def f(size,bold=True): return ImageFont.truetype(FB if bold else FR, size)
def bg():
    img=Image.new("RGB",(W,H),NAVY); d=ImageDraw.Draw(img,"RGBA")
    for y in range(H):
        t=y/H; d.line([(0,y),(W,y)],fill=(int(10+10*t),int(18+20*t),int(38+34*t)))
    for (x,y,r,c) in [(1650,120,260,(20,184,166,28)),(180,950,300,(245,197,66,22)),(1750,930,180,(59,130,246,26))]:
        d.ellipse([x-r,y-r,x+r,y+r],fill=c)
    return img,d
def rr(d,box,r,fill=None,outline=None,width=1): d.rounded_rectangle(box,radius=r,fill=fill,outline=outline,width=width)
def txt(d,xy,s,font,fill=WHITE,anchor="la",spacing=6): d.multiline_text(xy,s,font=font,fill=fill,anchor=anchor,spacing=spacing)
def wrap(s,n): return "\n".join(textwrap.wrap(s,n))
def header(d):
    rr(d,[96,54,392,116],31,fill=TEAL); txt(d,(244,85),"SKILLZVERSITY",f(28),fill=(4,20,18),anchor="ma")
    txt(d,(70,140),"Shopkeeper Sales & Stock Tracker",f(34),fill=MUT)
    txt(d,(1850,85),"PREVIEW",f(26),fill=GOLD,anchor="ra")
def phone(d,x=1180,y=128,w=560,h=776):
    rr(d,[x,y,x+w,y+h],54,fill=(8,12,24),outline=(90,110,150),width=3)
    rr(d,[x+18,y+18,x+w-18,y+h-18],42,fill=(248,250,252))
    rr(d,[x+w//2-70,y+30,x+w//2+70,y+58],14,fill=(8,12,24))
    return x+18,y+18,x+w-18,y+h-18
def card(d,box,title,value,sub,accent=TEAL):
    rr(d,box,24,fill=CARD,outline=(226,232,240),width=2)
    d.rectangle([box[0],box[1],box[0]+10,box[3]],fill=accent)
    txt(d,(box[0]+28,box[1]+16),title,f(24),fill=(100,116,139))
    txt(d,(box[0]+28,box[1]+52),value,f(52),fill=INK)
    txt(d,(box[0]+28,box[1]+116),sub,f(23,False),fill=(100,116,139))
def app_header(d,box,title):
    txt(d,(box[0]+34,box[1]+74),title,f(38),fill=INK)
    txt(d,(box[0]+34,box[1]+122),"My Shop  •  Today",f(24,False),fill=(100,116,139))
def scene1():
    img,d=bg(); header(d)
    txt(d,(70,250),wrap("This app runs your whole shop.",18),f(92),spacing=10)
    txt(d,(70,520),wrap("Every sale. Every dollar of profit. Every product in stock.",34),f(40,False),fill=MUT,spacing=10)
    rr(d,[70,760,560,850],24,fill=GOLD); txt(d,(315,805),"WATCH IT WORK  →",f(34),fill=INK,anchor="ma")
    b=phone(d); app_header(d,b,"Dashboard")
    card(d,[b[0]+30,b[1]+180,b[0]+255,b[1]+330],"TODAY'S SALES","$86.40","24 items sold")
    card(d,[b[0]+270,b[1]+180,b[0]+494,b[1]+330],"TODAY'S PROFIT","$31.25","36% margin",accent=GREEN)
    card(d,[b[0]+30,b[1]+352,b[0]+494,b[1]+502],"LOW STOCK","3 items","Body Lotion: 3 left",accent=AMBER)
    txt(d,(b[0]+34,b[1]+536),"Recent sales",f(30),fill=INK)
    for i,(n,v) in enumerate([("Cola 500ml ×2","$3.50"),("Milk Tin ×1","$3.50"),("Detergent ×1","$9.00")]):
        y=b[1]+586+i*62; txt(d,(b[0]+34,y),n,f(26,False),fill=INK); txt(d,(b[2]-34,y),v,f(26),fill=INK,anchor="ra")
    img.save(SCENES/"s1.png")
def scene2():
    img,d=bg(); header(d)
    txt(d,(70,250),wrap("Know today's profit. Instantly.",18),f(92),spacing=10)
    txt(d,(70,520),wrap("No notebook maths at closing time. The dashboard does it for you.",34),f(40,False),fill=MUT,spacing=10)
    b=phone(d); app_header(d,b,"Dashboard")
    card(d,[b[0]+30,b[1]+180,b[0]+494,b[1]+380],"TODAY'S PROFIT","$31.25","Sales $86.40  •  Cost $55.15",accent=GREEN)
    for i,(n,v,p) in enumerate([("Sales","$86.40",.86),("Profit","$31.25",.36),("Best seller","Cola 500ml",.62)]):
        y=b[1]+430+i*110; txt(d,(b[0]+34,y),n,f(26,False),fill=(100,116,139)); txt(d,(b[2]-34,y),v,f(30),fill=INK,anchor="ra")
        rr(d,[b[0]+34,y+44,b[2]-34,y+66],11,fill=(226,232,240)); rr(d,[b[0]+34,y+44,b[0]+34+int((b[2]-b[0]-68)*p),y+66],11,fill=TEAL)
    img.save(SCENES/"s2.png")
def scene3():
    img,d=bg(); header(d)
    txt(d,(70,250),wrap("Sell in two taps.",18),f(92),spacing=10)
    txt(d,(70,430),wrap("2 × Cola 500ml at $1.75",30),f(46),fill=GOLD)
    txt(d,(70,540),wrap("Total $3.50 — calculated instantly. Stock drops 24 → 22 automatically.",34),f(40,False),fill=MUT,spacing=10)
    b=phone(d); app_header(d,b,"Record Sale")
    rows=[("Cola 500ml","$1.75  •  Stock 24",True),("Milk Tin","$3.50  •  Stock 12",False),("Detergent 900g","$9.00  •  Stock 6",False)]
    for i,(n,s,sel) in enumerate(rows):
        y=b[1]+180+i*112; rr(d,[b[0]+30,y,b[0]+494,y+92],20,fill=(240,253,250) if sel else CARD,outline=TEAL if sel else (226,232,240),width=3 if sel else 2)
        txt(d,(b[0]+54,y+14),n,f(28),fill=INK); txt(d,(b[0]+54,y+52),s,f(23,False),fill=(100,116,139))
        if sel: txt(d,(b[2]-54,y+26),"×2",f(34),fill=TEAL,anchor="ra")
    card(d,[b[0]+30,b[1]+530,b[0]+494,b[1]+680],"TOTAL","$3.50","Profit on this sale: $1.50",accent=GOLD)
    rr(d,[b[0]+30,b[1]+700,b[0]+494,b[1]+764],18,fill=TEAL); txt(d,((b[0]+b[2])//2,b[1]+732),"SAVE SALE",f(28),fill=WHITE,anchor="ma")
    img.save(SCENES/"s3.png")
def scene4():
    img,d=bg(); header(d)
    txt(d,(70,250),wrap("Warned before you run out.",18),f(92),spacing=10)
    txt(d,(70,520),wrap("Low-stock alerts tell you what to restock — early, not after a customer asks.",34),f(40,False),fill=MUT,spacing=10)
    b=phone(d); app_header(d,b,"Low Stock")
    for i,(n,s,c) in enumerate([("Body Lotion","3 left  •  restock soon",AMBER),("Detergent 900g","6 left",AMBER),("Pain Relief Pack","0 left  •  out of stock",RED)]):
        y=b[1]+190+i*150; rr(d,[b[0]+30,y,b[0]+494,y+126],20,fill=CARD,outline=(226,232,240),width=2); d.ellipse([b[0]+54,y+38,b[0]+104,y+88],fill=c)
        txt(d,(b[0]+126,y+22),n,f(30),fill=INK); txt(d,(b[0]+126,y+66),s,f(24,False),fill=(100,116,139))
    rr(d,[b[0]+30,b[1]+660,b[0]+494,b[1]+724],18,fill=AMBER); txt(d,((b[0]+b[2])//2,b[1]+692),"RESTOCK LIST READY",f(26),fill=INK,anchor="ma")
    img.save(SCENES/"s4.png")
def scene5():
    img,d=bg(); header(d)
    txt(d,(70,250),wrap("Credit sales, under control.",18),f(92),spacing=10)
    txt(d,(70,520),wrap("Save who owes what. Mark it paid when they pay. The dashboard updates itself.",34),f(40,False),fill=MUT,spacing=10)
    b=phone(d); app_header(d,b,"Credit Book")
    for i,(n,s,paid) in enumerate([("Adaeze M.","$12.00  •  Detergent",True),("Bola T.","$7.00  •  Milk Tin ×2",False),("Chidi O.","$4.50  •  Noodles ×3",False)]):
        y=b[1]+190+i*150; rr(d,[b[0]+30,y,b[0]+494,y+126],20,fill=(240,253,244) if paid else CARD,outline=GREEN if paid else (226,232,240),width=3 if paid else 2)
        txt(d,(b[0]+54,y+20),n,f(30),fill=INK); txt(d,(b[0]+54,y+64),s,f(24,False),fill=(100,116,139))
        txt(d,(b[2]-54,y+40),"PAID ✓" if paid else "OWES",f(26),fill=GREEN if paid else AMBER,anchor="ra")
    card(d,[b[0]+30,b[1]+660,b[0]+494,b[1]+790],"STILL OWED","$11.50","2 customers",accent=GOLD)
    img.save(SCENES/"s5.png")
def scene6():
    img,d=bg(); header(d)
    txt(d,(70,230),wrap("Build it yourself. Zero code.",18),f(92),spacing=10)
    txt(d,(70,470),wrap("In the full tutorial we build it step by step in FlutterFlow:",34),f(38,False),fill=MUT,spacing=10)
    skills=["Widgets","Layout","State","Lists","Forms","Calculations","Navigation"]
    x,y=70,620
    for s in skills:
        w=int(d.textlength(s,font=f(30)))+56
        if x+w>1050: x=70; y+=84
        rr(d,[x,y,x+w,y+60],30,outline=TEAL,width=3); txt(d,(x+w//2,y+30),s,f(30),fill=WHITE,anchor="ma"); x+=w+22
    txt(d,(70,826),"Skillzversity  •  Learn the skills the future pays for.",f(34),fill=GOLD)
    b=phone(d); app_header(d,b,"FlutterFlow Build")
    steps=["1  Create project","2  Add products","3  Build the list","4  Record-sale flow","5  Profit + credit book"]
    for i,s in enumerate(steps):
        y=b[1]+190+i*104; rr(d,[b[0]+30,y,b[0]+494,y+84],18,fill=CARD,outline=(226,232,240),width=2); txt(d,(b[0]+54,y+26),s,f(27),fill=INK)
    rr(d,[b[0]+30,b[1]+720,b[0]+494,b[1]+784],18,fill=TEAL); txt(d,((b[0]+b[2])//2,b[1]+752),"LET US BUILD IT",f(27),fill=WHITE,anchor="ma")
    img.save(SCENES/"s6.png")
for fn in [scene1,scene2,scene3,scene4,scene5,scene6]: fn()
print("scenes done")

# Captions (ASS), timed to narration segments (narration starts at 1.0s)
def ts(s):
    m=int(s//60); sec=s-m*60; return f"0:{m:02d}:{sec:05.2f}"
caps=[(1.0,9.0,"Welcome to Skillzversity. This app tracks every sale, every dollar of profit, and every product in your shop."),
(9.0,18.0,"Watch the dashboard. Today's sales: $86.40. Today's profit: $31.25."),
(18.0,30.0,"Two bottles of cola at $1.75 each. Total $3.50 — calculated instantly. Stock drops 24 to 22."),
(30.0,38.0,"If a product runs low, the app warns you early, before you run out."),
(38.0,47.0,"Credit sales go in the credit book. When they pay, mark it paid — the dashboard updates."),
(47.0,56.0,"In the full tutorial, you build this yourself in FlutterFlow, step by step, with zero code."),
(56.0,60.0,"Widgets, layout, state, lists, forms, calculations, navigation. Let us build it.")]
ass=["[Script Info]","Title: Shopkeeper Preview","ScriptType: v4.00+","PlayResX: 1920","PlayResY: 1080","","[V4+ Styles]","Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding","Style: Cap,DejaVu Sans,44,&H00FFFFFF,&H000000FF,&H00101830,&H64000000,-1,0,0,0,100,100,0,0,1,3,1,2,120,120,54,1","","[Events]","Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text"]
for a,b,t in caps: ass.append(f"Dialogue: 0,{ts(a)},{ts(b)},Cap,,0,0,0,,{t}")
(BASE/"captions.ass").write_text("\n".join(ass))

# Build video: 6 scenes with slow zoom, xfade, captions, narration + music bed
durations=[9,9,12,8,9,13]  # total 60
inputs=[]; filters=[]
for i,dur in enumerate(durations,1):
    inputs += ["-loop","1","-t",str(dur+1),"-i",str(SCENES/f"s{i}.png")]
    filters.append(f"[{i-1}:v]scale=1984:1116,zoompan=z='min(zoom+0.0004,1.03)':d={int((dur+1)*30)}:x='iw/2-(iw/zoom/2)':y='ih/2-(ih/zoom/2)':s=1920x1080:fps=30,trim=duration={dur+1},setpts=PTS-STARTPTS[v{i}]")
chain=f"[v1][v2]xfade=transition=fade:duration=0.6:offset={durations[0]-0.6}[x1]"
off=durations[0]
for i in range(3,7):
    off+=durations[i-2]-0.6
    chain+=f";[x{i-2}][v{i}]xfade=transition=fade:duration=0.6:offset={off-0.6}[x{i-1}]"
total=sum(durations)-0.6*5
chain+=f";[x5]trim=duration=60,setpts=PTS-STARTPTS,ass={BASE/'captions.ass'}[vout]"
fc=";".join(filters)+";"+chain
narr=BASE/"narration-sampleb.mp3"; music=pathlib.Path.home()/"workspace/tutorial-videos/shopkeeper-tracker/music/tutorial-bed-45s.wav"
out=pathlib.Path.home()/"workspace/your_files/Shopkeeper-Tutorial-Preview-60s.mp4"
cmd=["ffmpeg","-y",*inputs,"-i",str(narr),"-stream_loop","-1","-i",str(music),"-filter_complex",fc+";[6:a]adelay=1000|1000,apad=whole_dur=60[na];[7:a]atrim=0:60,volume=0.14,afade=t=out:st=56:d=4[ma];[na][ma]amix=inputs=2:duration=first:dropout_transition=0[aout]","-map","[vout]","-map","[aout]","-t","60","-c:v","libx264","-pix_fmt","yuv420p","-r","30","-c:a","aac","-b:a","160k","-movflags","+faststart",str(out)]
print("running ffmpeg...")
r=subprocess.run(cmd,capture_output=True,text=True)
print(r.returncode); print(r.stderr[-2000:])
