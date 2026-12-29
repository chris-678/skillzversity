#!/usr/bin/env python3
import pathlib, textwrap
from PIL import Image, ImageDraw, ImageFont
BASE = pathlib.Path.home()/"workspace/tutorial-videos/shopkeeper-tracker/preview-60s-2026-12-17"
SCENES = BASE/"scenes-v2"; SCENES.mkdir(exist_ok=True)
W,H = 1920,1080
NAVY=(10,18,38); TEAL=(20,184,166); GOLD=(245,197,66); WHITE=(245,248,255); MUT=(170,185,210); CARD=(255,255,255); INK=(15,23,42); AMBER=(245,158,11); GREEN=(34,197,94); RED=(239,68,68); GREY=(100,116,139); LINE=(226,232,240)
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
    label="SKILLZVERSITY"; font=f(28); tw=d.textlength(label,font=font)
    x0,y0=70,54; x1,y1=x0+tw+64,y0+62
    rr(d,[x0,y0,x1,y1],31,fill=TEAL); txt(d,((x0+x1)/2,(y0+y1)/2),label,font,fill=(4,20,18),anchor="mm")
    txt(d,(70,140),"Shopkeeper Sales & Stock Tracker",f(34),fill=MUT)
    txt(d,(1850,85),"PREVIEW",f(26),fill=GOLD,anchor="ra")
def phone(d,x=1180,y=104,w=560,h=756):
    rr(d,[x,y,x+w,y+h],54,fill=(8,12,24),outline=(90,110,150),width=3)
    rr(d,[x+18,y+18,x+w-18,y+h-18],42,fill=(248,250,252))
    rr(d,[x+w//2-70,y+30,x+w//2+70,y+58],14,fill=(8,12,24))
    return x+18,y+18,x+w-18,y+h-18  # inner height 720
def button(d,box,label,fill,fg,size=27):
    rr(d,box,18,fill=fill); txt(d,((box[0]+box[2])/2,(box[1]+box[3])/2),label,f(size),fill=fg,anchor="mm")
def card(d,box,title,value,sub,accent=TEAL):
    rr(d,box,24,fill=CARD,outline=LINE,width=2)
    rr(d,[box[0]+2,box[1]+16,box[0]+12,box[3]-16],5,fill=accent)
    txt(d,(box[0]+30,box[1]+14),title,f(23),fill=GREY)
    txt(d,(box[0]+30,box[1]+44),value,f(46),fill=INK)
    txt(d,(box[0]+30,box[1]+98),sub,f(22,False),fill=GREY)
def app_header(d,box,title):
    txt(d,(box[0]+34,box[1]+70),title,f(38),fill=INK)
    txt(d,(box[0]+34,box[1]+118),"My Shop  •  Today",f(24,False),fill=GREY)
def scene1():
    img,d=bg(); header(d)
    txt(d,(70,250),wrap("This app runs your whole shop.",18),f(92),spacing=10)
    txt(d,(70,520),wrap("Every sale. Every dollar of profit. Every product in stock.",34),f(40,False),fill=MUT,spacing=10)
    button(d,[70,760,560,836],"WATCH IT WORK  →",GOLD,INK,size=32)
    b=phone(d); app_header(d,b,"Dashboard")
    card(d,[b[0]+30,b[1]+172,b[0]+255,b[1]+316],"SALES TODAY","$86.40","24 items sold")
    card(d,[b[0]+270,b[1]+172,b[0]+494,b[1]+316],"PROFIT TODAY","$31.25","36% margin",accent=GREEN)
    card(d,[b[0]+30,b[1]+336,b[0]+494,b[1]+480],"LOW STOCK","3 items","Body Lotion: 3 left",accent=AMBER)
    txt(d,(b[0]+34,b[1]+508),"Recent sales",f(30),fill=INK)
    for i,(n,v) in enumerate([("Cola 500ml ×2","$3.50"),("Milk Tin ×1","$3.50"),("Detergent ×1","$9.00")]):
        y=b[1]+556+i*56; txt(d,(b[0]+34,y),n,f(26,False),fill=INK); txt(d,(b[2]-34,y),v,f(26),fill=INK,anchor="ra")
    img.save(SCENES/"s1.png")
def scene2():
    img,d=bg(); header(d)
    txt(d,(70,250),wrap("Know today's profit. Instantly.",18),f(92),spacing=10)
    txt(d,(70,520),wrap("No notebook maths at closing time. The dashboard does it for you.",34),f(40,False),fill=MUT,spacing=10)
    b=phone(d); app_header(d,b,"Dashboard")
    card(d,[b[0]+30,b[1]+172,b[0]+494,b[1]+368],"TODAY'S PROFIT","$31.25","Sales $86.40  •  Cost $55.15",accent=GREEN)
    for i,(n,v,p) in enumerate([("Sales","$86.40",.86),("Profit","$31.25",.36),("Best seller","Cola 500ml",.62)]):
        y=b[1]+412+i*102; txt(d,(b[0]+34,y),n,f(26,False),fill=GREY); txt(d,(b[2]-34,y),v,f(30),fill=INK,anchor="ra")
        rr(d,[b[0]+34,y+42,b[2]-34,y+64],11,fill=LINE); rr(d,[b[0]+34,y+42,b[0]+34+int((b[2]-b[0]-68)*p),y+64],11,fill=TEAL)
    img.save(SCENES/"s2.png")
def scene3():
    img,d=bg(); header(d)
    txt(d,(70,250),wrap("Sell in two taps.",18),f(92),spacing=10)
    txt(d,(70,430),wrap("2 × Cola 500ml at $1.75",30),f(46),fill=GOLD)
    txt(d,(70,540),wrap("Total $3.50 — calculated instantly. Stock drops 24 → 22 automatically.",34),f(40,False),fill=MUT,spacing=10)
    b=phone(d); app_header(d,b,"Record Sale")
    rows=[("Cola 500ml","$1.75  •  Stock 24",True),("Milk Tin","$3.50  •  Stock 12",False),("Detergent 900g","$9.00  •  Stock 6",False)]
    for i,(n,s,sel) in enumerate(rows):
        y=b[1]+168+i*104; rr(d,[b[0]+30,y,b[0]+494,y+88],20,fill=(240,253,250) if sel else CARD,outline=TEAL if sel else LINE,width=3 if sel else 2)
        txt(d,(b[0]+54,y+13),n,f(28),fill=INK); txt(d,(b[0]+54,y+50),s,f(23,False),fill=GREY)
        if sel: txt(d,(b[2]-54,y+44),"×2",f(34),fill=TEAL,anchor="rm")
    card(d,[b[0]+30,b[1]+492,b[0]+494,b[1]+632],"TOTAL","$3.50","Profit on this sale: $1.50",accent=GOLD)
    button(d,[b[0]+30,b[1]+648,b[0]+494,b[1]+708],"SAVE SALE",TEAL,WHITE)
    img.save(SCENES/"s3.png")
def scene4():
    img,d=bg(); header(d)
    txt(d,(70,250),wrap("Warned before you run out.",18),f(92),spacing=10)
    txt(d,(70,520),wrap("Low-stock alerts tell you what to restock — early, not after a customer asks.",34),f(40,False),fill=MUT,spacing=10)
    b=phone(d); app_header(d,b,"Low Stock")
    for i,(n,s,c) in enumerate([("Body Lotion","3 left  •  restock soon",AMBER),("Detergent 900g","6 left",AMBER),("Pain Relief Pack","0 left  •  out of stock",RED)]):
        y=b[1]+172+i*140; rr(d,[b[0]+30,y,b[0]+494,y+120],20,fill=CARD,outline=LINE,width=2)
        d.ellipse([b[0]+54,y+35,b[0]+104,y+85],fill=c)
        txt(d,(b[0]+126,y+20),n,f(30),fill=INK); txt(d,(b[0]+126,y+62),s,f(24,False),fill=GREY)
    button(d,[b[0]+30,b[1]+604,b[0]+494,b[1]+664],"RESTOCK LIST READY",AMBER,INK,size=25)
    img.save(SCENES/"s4.png")
def scene5():
    img,d=bg(); header(d)
    txt(d,(70,250),wrap("Credit sales, under control.",18),f(92),spacing=10)
    txt(d,(70,520),wrap("Save who owes what. Mark it paid when they pay. The dashboard updates itself.",34),f(40,False),fill=MUT,spacing=10)
    b=phone(d); app_header(d,b,"Credit Book")
    for i,(n,s,paid) in enumerate([("Adaeze M.","$12.00  •  Detergent",True),("Bola T.","$7.00  •  Milk Tin ×2",False),("Chidi O.","$4.50  •  Noodles ×3",False)]):
        y=b[1]+168+i*132; rr(d,[b[0]+30,y,b[0]+494,y+112],20,fill=(240,253,244) if paid else CARD,outline=GREEN if paid else LINE,width=3 if paid else 2)
        txt(d,(b[0]+54,y+19),n,f(30),fill=INK); txt(d,(b[0]+54,y+61),s,f(24,False),fill=GREY)
        txt(d,(b[2]-54,y+60),"PAID ✓" if paid else "OWES",f(26),fill=GREEN if paid else AMBER,anchor="rm")
    card(d,[b[0]+30,b[1]+576,b[0]+494,b[1]+706],"STILL OWED","$11.50","2 customers",accent=GOLD)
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
        rr(d,[x,y,x+w,y+60],30,outline=TEAL,width=3); txt(d,(x+w/2,y+30),s,f(30),fill=WHITE,anchor="mm"); x+=w+22
    txt(d,(70,826),"Skillzversity  •  Learn the skills the future pays for.",f(34),fill=GOLD)
    b=phone(d); app_header(d,b,"FlutterFlow Build")
    steps=["1  Create project","2  Add products","3  Build the list","4  Record-sale flow","5  Profit + credit book"]
    for i,s in enumerate(steps):
        y=b[1]+172+i*94; rr(d,[b[0]+30,y,b[0]+494,y+78],18,fill=CARD,outline=LINE,width=2)
        txt(d,(b[0]+54,y+39),s,f(27),fill=INK,anchor="lm")
    button(d,[b[0]+30,b[1]+648,b[0]+494,b[1]+708],"LET US BUILD IT",TEAL,WHITE)
    img.save(SCENES/"s6.png")
for fn in [scene1,scene2,scene3,scene4,scene5,scene6]: fn()
print("scenes v2 done")
