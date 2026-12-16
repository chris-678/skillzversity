#!/usr/bin/env python3
"""Skillzversity marketing video #2 — 55s, three aspect ratios.
Real screenshots in device frames, animated cursor/taps, burned captions."""
import math, os, sys, json
from PIL import Image, ImageDraw, ImageFont, ImageFilter

ROOT = os.path.expanduser("~/workspace/goals/skillzversity-custom-lms/files/marketing-video-2-2026-12-15")
SHOTS = os.path.join(ROOT, "work", "shots")
BRAND = os.path.expanduser("~/workspace/goals/skillzversity-custom-lms/brand")
FPS = 30
DUR = 55.0

NAVY=(10,31,68); DEEP=(5,16,38); BLUE=(11,61,255); SKY=(96,140,255); ORANGE=(255,138,30)
WHITE=(255,255,255); MUTED=(185,198,228); INK=(8,20,48)
FB="/usr/share/fonts/truetype/noto/NotoSans-Bold.ttf"
FS="/usr/share/fonts/truetype/noto/NotoSans-SemiBold.ttf"
FR="/usr/share/fonts/truetype/noto/NotoSans-Regular.ttf"
def f(p,s): return ImageFont.truetype(p,s)

def load(n): return Image.open(os.path.join(SHOTS,n+".png")).convert("RGB")
IMG = {n: load(n) for n in [
 "home_desk_light","courses_desk_light","courses_desk_excel","excel_desk_light_top",
 "excel_desk_light_learn","excel_desk_dark_top","excel_desk_dark_learn",
 "chat_open_empty","chat_typed","chat_answered",
 "home_mob_light","menu_mob_open","courses_mob_excel","excel_mob_light_top","excel_mob_light_learn"]}
LOGO_D = Image.open(f"{BRAND}/logo-lockup-dark.png").convert("RGBA")
LOGO_L = Image.open(f"{BRAND}/logo-lockup-light.png").convert("RGBA")
LOGO_M = Image.open(f"{BRAND}/logo-mark.png").convert("RGBA")

# ---------- background ----------
_bgcache={}
def bg(w,h):
    k=(w,h)
    if k in _bgcache: return _bgcache[k].copy()
    img=Image.new("RGB",(w,h),DEEP); d=ImageDraw.Draw(img)
    for y in range(h):
        t=y/h; c=tuple(int(DEEP[i]+(NAVY[i]-DEEP[i])*t) for i in range(3)); d.line([(0,y),(w,y)],fill=c)
    orb=Image.new("RGBA",(w,h),(0,0,0,0)); od=ImageDraw.Draw(orb)
    od.ellipse([-int(w*.2),-int(h*.25),int(w*.35),int(h*.35)],fill=(11,61,255,95))
    od.ellipse([int(w*.7),int(h*.65),int(w*1.15),int(h*1.1)],fill=(255,138,30,60))
    od.ellipse([int(w*.55),-int(h*.3),int(w*.95),int(h*.15)],fill=(96,140,255,45))
    orb=orb.filter(ImageFilter.GaussianBlur(90))
    img=Image.alpha_composite(img.convert("RGBA"),orb).convert("RGB")
    _bgcache[k]=img; return img.copy()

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

def ease(t): return t*t*(3-2*t)
def lerp(a,b,t): return a+(b-a)*t
def clamp(x,a=0.0,b=1.0): return max(a,min(b,x))

# ---------- cursor sprite ----------
def make_cursor(s=54):
    img=Image.new("RGBA",(s,s),(0,0,0,0)); d=ImageDraw.Draw(img)
    pts=[(6,2),(6,40),(17,30),(24,46),(31,43),(24,27),(38,27)]
    d.polygon(pts,fill=(255,255,255,255),outline=(10,20,50,255))
    return img
CURSOR=make_cursor()

# ---------- device frames ----------
def paste_rounded(base, img, x, y, w, h, r):
    im=img.resize((w,h),Image.LANCZOS)
    mask=Image.new("L",(w,h),0); md=ImageDraw.Draw(mask)
    md.rounded_rectangle([0,0,w,h],radius=r,fill=255)
    base.paste(im,(x,y),mask)

def shadow(base,x,y,w,h,r,blur=26,alpha=110,dy=14):
    sh=Image.new("RGBA",base.size,(0,0,0,0)); sd=ImageDraw.Draw(sh)
    sd.rounded_rectangle([x,y+dy,x+w,y+h+dy],radius=r,fill=(0,0,0,alpha))
    sh=sh.filter(ImageFilter.GaussianBlur(blur))
    base.alpha_composite(sh)

def draw_laptop(base, shot_img, x, y, w):
    """Laptop: screen aspect from shot (2880x1800=1.6). Returns screen rect."""
    sw=w; sh=int(w*1800/2880); bez=max(10,int(w*0.012)); r=int(w*0.02)
    shadow(base,x-bez,y-bez,sw+2*bez,sh+2*bez+int(w*0.03),r+bez)
    d=ImageDraw.Draw(base,"RGBA")
    rr(d,[x-bez,y-bez,x+sw+bez,y+sh+bez],r+bez,fill=(16,22,40,255),outline=(70,90,140,255),width=2)
    paste_rounded(base,shot_img,x,y,sw,sh,r)
    # base
    bw=int(w*1.08); bx=x-(bw-sw)//2; by=y+sh+bez; bh=int(w*0.028)
    rr(d,[bx,by,bx+bw,by+bh],bh//2,fill=(30,40,70,255),outline=(70,90,140,255),width=1)
    return (x,y,sw,sh)

def draw_phone(base, shot_img, x, y, w):
    sw=w; sh=int(w*1688/780); bez=max(8,int(w*0.03)); r=int(w*0.09)
    shadow(base,x-bez,y-bez,sw+2*bez,sh+2*bez,r+bez)
    d=ImageDraw.Draw(base,"RGBA")
    rr(d,[x-bez,y-bez,x+sw+bez,y+sh+bez],r+bez,fill=(14,20,38,255),outline=(70,90,140,255),width=2)
    paste_rounded(base,shot_img,x,y,sw,sh,r)
    # punch camera
    cx=x+sw//2; cy=y+int(w*0.045); cr=max(4,int(w*0.016))
    d.ellipse([cx-cr,cy-cr,cx+cr,cy+cr],fill=(10,14,28,255))
    return (x,y,sw,sh)

def draw_browser(base, shot_img, x, y, w, h, url):
    bar=54; r=18
    shadow(base,x,y,w,h,r)
    d=ImageDraw.Draw(base,"RGBA")
    rr(d,[x,y,x+w,y+h],r,fill=(240,243,250,255))
    # content
    paste_rounded(base,shot_img,x,y+bar,w,h-bar,0)
    # top bar
    rr(d,[x,y,x+w,y+bar+10],r,fill=(232,237,247,255))
    d.rectangle([x,y+bar-6,x+w,y+bar+4],fill=(232,237,247,255))
    for i,c in enumerate([(255,95,86),(255,189,46),(39,201,63)]):
        cx=x+26+i*26; d.ellipse([cx-8,y+bar//2-8,cx+8,y+bar//2+8],fill=c+(255,))
    uw=min(int(w*0.52),760); ux=x+(w-uw)//2
    rr(d,[ux,y+11,ux+uw,y+bar-11],16,fill=(255,255,255,255),outline=(205,214,232,255),width=1)
    d.text((ux+uw//2,y+bar//2),url,font=f(FS,21),fill=(70,85,120),anchor="mm")
    d.line([(x,y+bar+4),(x+w,y+bar+4)],fill=(205,214,232,255),width=1)
    return (x,y+bar,w,h-bar)

# ---------- shot compositing ----------
def fit_crop(img, crop, tw, th, ax=0.5, ay=0.5):
    """Expand focus crop to target aspect (no distortion), anchored at (ax,ay)."""
    A=tw/th; x,y,w,h=[float(v) for v in crop]
    cx,cy=x+w/2,y+h/2
    if w/h < A: w2=h*A; h2=h
    else: h2=w/A; w2=w
    if w2>img.width: w2=img.width; h2=w2/A
    if h2>img.height: h2=img.height; w2=h2*A
    x2=max(0,min(cx-ax*w2, img.width-w2)); y2=max(0,min(cy-ay*h2, img.height-h2))
    return (x2,y2,w2,h2)

def crop_img(img, crop, tw, th, ax=0.5, ay=0.5):
    fc=fit_crop(img,crop,tw,th,ax,ay)
    x,y,w,h=[int(v) for v in fc]
    return img.crop((x,y,x+w,y+h)).resize((tw,th),Image.LANCZOS), fc

class Shot:
    def __init__(self,t0,t1,img,crop0,crop1,place,device="browser",url="skillzversity.com",
                 cursor=None,clicks=None,taps=None,fade=0.0,anchor=(0.5,0.5)):
        self.anchor=anchor
        self.t0,self.t1=t0,t1; self.img=img; self.crop0=crop0; self.crop1=crop1
        self.place=place; self.device=device; self.url=url
        self.cursor=cursor or []; self.clicks=clicks or []; self.taps=taps or []
        self.fade=fade
    def crop_at(self,t):
        p=ease(clamp((t-self.t0)/max(self.t1-self.t0,0.01)))
        return tuple(lerp(self.crop0[i],self.crop1[i],p) for i in range(4))
    def cursor_at(self,t):
        if not self.cursor: return None
        pts=self.cursor
        if t<=pts[0][0]: return pts[0][1],pts[0][2]
        for i in range(len(pts)-1):
            (ta,xa,ya),(tb,xb,yb)=pts[i],pts[i+1]
            if ta<=t<=tb:
                p=ease((t-ta)/max(tb-ta,0.01)); return lerp(xa,xb,p),lerp(ya,yb,p)
        return pts[-1][1],pts[-1][2]

def render_shot(base, shot, t, alpha=1.0):
    x,y,w,h = shot.place
    crop = shot.crop_at(t)
    # device frames draw their own chrome; content area computed first
    if shot.device=="browser":
        content,crop = crop_img(shot.img, crop, w, h-54, *shot.anchor)
        rect = draw_browser(base, content, x, y, w, h, shot.url)
    elif shot.device=="laptop":
        content,crop = crop_img(shot.img, crop, w, int(w*1800/2880), *shot.anchor)
        rect = draw_laptop(base, content, x, y, w)
    elif shot.device=="phone":
        content,crop = crop_img(shot.img, crop, w, int(w*1688/780), *shot.anchor)
        rect = draw_phone(base, content, x, y, w)
    elif shot.device=="raw":
        content,crop = crop_img(shot.img, crop, w, h, *shot.anchor)
        shadow(base,x,y,w,h,16)
        paste_rounded(base, content, x, y, w, h, 16)
        rect=(x,y,w,h)
    else:
        rect=(x,y,w,h)
    # map image coords -> canvas
    rx,ry,rw,rh = rect
    cx0,cy0,cw,ch = crop
    def mp(ix,iy):
        return (rx+(ix-cx0)/cw*rw, ry+(iy-cy0)/ch*rh)
    d=ImageDraw.Draw(base,"RGBA")
    # click ripples (desktop)
    for (ct,ix,iy) in shot.clicks:
        dt=t-ct
        if 0<=dt<=0.45:
            px,py=mp(ix,iy); r=10+dt*70; a=int(200*(1-dt/0.45))
            d.ellipse([px-r,py-r,px+r,py+r],outline=ORANGE+(a,),width=4)
            d.ellipse([px-6,py-6,px+6,py+6],fill=ORANGE+(a,))
    # tap ripples (mobile)
    for (ct,ix,iy) in shot.taps:
        dt=t-ct
        if 0<=dt<=0.5:
            px,py=mp(ix,iy); r=14+dt*60; a=int(210*(1-dt/0.5))
            d.ellipse([px-r,py-r,px+r,py+r],outline=ORANGE+(a,),width=5)
            d.ellipse([px-8,py-8,px+8,py+8],fill=(255,255,255,a))
    cur = shot.cursor_at(t)
    if cur:
        px,py=mp(*cur)
        base.paste(CURSOR,(int(px-4),int(py-2)),CURSOR)
    if alpha<1.0:
        pass  # handled by caller via overlay blend if needed
    return base

# ---------- text overlays ----------
def ost(base, text, cx, y, size, maxw, alpha=255, color=WHITE, align="center"):
    d=ImageDraw.Draw(base,"RGBA")
    font=f(FB,size)
    lines=wrap(d,text,font,maxw)
    lh=int(size*1.18)
    # subtle pill backdrop
    tw=max(d.textlength(l,font=font) for l in lines)
    pad=26; bh=lh*len(lines)+pad*1.2
    if align=="center":
        x0=cx-tw/2-pad
    else:
        x0=cx-pad
    rr(d,[x0,y-pad*0.6,x0+tw+pad*2,y+bh-pad*0.4],20,fill=(5,16,38,int(alpha*0.62)))
    yy=y
    for l in lines:
        if align=="center": d.text((cx,yy),l,font=font,fill=color+(alpha,),anchor="ma")
        else: d.text((cx,yy),l,font=font,fill=color+(alpha,),anchor="la")
        yy+=lh

def caption(base, text, W, y_bottom, size, alpha=255):
    d=ImageDraw.Draw(base,"RGBA")
    font=f(FS,size)
    maxw=int(W*0.86)
    lines=wrap(d,text,font,maxw)
    lh=int(size*1.3); pad=22
    bh=lh*len(lines)+pad*2
    tw=max(d.textlength(l,font=font) for l in lines)
    bw=min(maxw+pad*2, tw+pad*2)
    x0=(W-bw)//2; y0=y_bottom-bh
    rr(d,[x0,y0,x0+bw,y_bottom],16,fill=(0,0,0,int(alpha*0.72)))
    yy=y0+pad
    for l in lines:
        d.text((W/2,yy),l,font=font,fill=WHITE+(alpha,),anchor="ma"); yy+=lh

def fade_alpha(t,t0,t1,fin=0.35,fout=0.3):
    a=1.0
    if t<t0+fin: a=clamp((t-t0)/fin)
    if t>t1-fout: a=min(a,clamp((t1-t)/fout))
    return int(255*ease(a))

# ---------- scenes per aspect ----------
DESK_FULL=(0,0,2880,1800)
def scenes(A):
    """A: aspect key '169','916','45'. Returns (shots, osts, caps, endcard_start)."""
    if A=="169":
        W,H=1920,1080
        BR=(200,120,1520,854); OSTY=44; OSTX=W//2; OSTS=40; CAPB=H-24; CAPS=34
        S1L=(170,215,1150,0); S1P=(1330,330,320,0)
        PH=(748,80,425,0); PHOST=(120,330)
    elif A=="916":
        W,H=1080,1920
        BR=(40,430,1000,900); OSTY=170; OSTX=W//2; OSTS=52; CAPB=1560; CAPS=36
        S1L=(50,540,960,0); S1P=(620,830,340,0)
        PH=(280,380,520,0); PHOST=None
    else:
        W,H=1080,1350
        BR=(40,300,1000,720); OSTY=120; OSTX=W//2; OSTS=48; CAPB=1185; CAPS=34
        S1L=(60,380,920,0); S1P=(640,650,350,0)
        PH=(335,205,410,0); PHOST=None
    shots=[]
    # S1 reveal 0-5: laptop + phone, gentle push-in
    shots.append(Shot(0,5,IMG["home_desk_light"],(60,30,2760,1725),DESK_FULL,S1L,device="laptop",anchor=(0.55,0.5)))
    shots.append(Shot(0,5,IMG["home_mob_light"],(0,0,780,1688),(0,0,780,1688),S1P,device="phone"))
    # S2 starting point 5-15
    shots.append(Shot(5,7.6,IMG["home_desk_light"],DESK_FULL,(60,40,2760,1725),BR,url="skillzversity.com",anchor=(0.55,0.5),
        cursor=[(5.2,1500,900),(7.0,444,1420),(7.6,444,1420)],clicks=[(7.25,444,1420)]))
    shots.append(Shot(7.6,9.8,IMG["courses_desk_light"],DESK_FULL,(120,60,2640,1650),BR,url="skillzversity.com/courses",anchor=(0.55,0.5)))
    shots.append(Shot(9.8,11.4,IMG["courses_desk_excel"],(1350,250,1530,1400),(1650,420,1230,1120),BR,url="skillzversity.com/courses",
        cursor=[(9.9,1500,900),(10.9,2288,1155),(11.4,2288,1155)],clicks=[(11.15,2288,1155)]))
    shots.append(Shot(11.4,12.8,IMG["excel_desk_light_top"],DESK_FULL,(80,50,2720,1700),BR,url="skillzversity.com/courses/data-analysis-with-microsoft-excel"))
    shots.append(Shot(12.8,15,IMG["excel_desk_light_learn"],(0,120,2050,1680),(60,180,1900,1550),BR,url="skillzversity.com/courses/data-analysis-with-microsoft-excel"))
    # S3 AI 15-30
    shots.append(Shot(15,17.6,IMG["chat_open_empty"],(1500,250,1380,1550),(1850,420,1030,1380),BR,url="skillzversity.com"))
    shots.append(Shot(17.6,20.2,IMG["chat_typed"],(1850,420,1030,1380),(1950,500,930,1300),BR,url="skillzversity.com",
        cursor=[(18.0,2200,1000),(19.7,2710,1590),(20.2,2710,1590)],clicks=[(19.9,2710,1590)]))
    shots.append(Shot(20.2,26.4,IMG["chat_answered"],(1950,500,930,1300),(2020,560,860,1240),BR,url="skillzversity.com",
        cursor=[(24.6,2400,900),(26.0,2415,1113),(26.4,2415,1113)],clicks=[(26.2,2415,1113)]))
    shots.append(Shot(26.4,30,IMG["excel_desk_light_top"],(80,50,2720,1700),(160,100,2560,1600),BR,url="skillzversity.com/courses/data-analysis-with-microsoft-excel"))
    # S4 themes 30-38
    shots.append(Shot(30,32.6,IMG["excel_desk_light_top"],(0,0,2880,1800),(140,0,2600,1800),BR,url="skillzversity.com/courses/data-analysis-with-microsoft-excel",anchor=(0.5,0.63),
        cursor=[(30.3,1500,800),(32.2,2199,71),(32.6,2199,71)],clicks=[(32.45,2199,71)]))
    shots.append(Shot(32.6,35.2,IMG["excel_desk_dark_top"],(140,0,2600,1800),(40,0,2800,1800),BR,url="skillzversity.com/courses/data-analysis-with-microsoft-excel",anchor=(0.5,0.63)))
    shots.append(Shot(35.2,38,IMG["excel_desk_dark_learn"],(0,120,2050,1680),(60,180,1900,1550),BR,url="skillzversity.com/courses/data-analysis-with-microsoft-excel"))
    # S5 mobile 38-49
    shots.append(Shot(38,40.2,IMG["home_mob_light"],(0,0,780,1688),(0,0,780,1688),PH,device="phone",taps=[(39.7,703,71)]))
    shots.append(Shot(40.2,42.4,IMG["menu_mob_open"],(0,0,780,1688),(0,0,780,1688),PH,device="phone",taps=[(41.8,436,222)]))
    shots.append(Shot(42.4,44.6,IMG["courses_mob_excel"],(0,120,780,1568),(0,220,780,1468),PH,device="phone",taps=[(44.2,390,1110)]))
    shots.append(Shot(44.6,46.6,IMG["excel_mob_light_top"],(0,0,780,1688),(0,0,780,1688),PH,device="phone"))
    shots.append(Shot(46.6,49,IMG["excel_mob_light_learn"],(0,0,780,1688),(0,60,780,1628),PH,device="phone"))
    # S6 close 49-51 devices, endcard 51-55
    shots.append(Shot(49,51,IMG["home_desk_light"],DESK_FULL,(60,40,2760,1725),S1L,device="laptop",anchor=(0.55,0.5)))
    shots.append(Shot(49,51,IMG["home_mob_light"],(0,0,780,1688),(0,0,780,1688),S1P,device="phone"))

    osts=[(0.2,5,"Meet the upgraded Skillzversity"),
          (5.2,15,"Explore courses. Find your starting point."),
          (15.2,30,"Get help choosing what to learn next."),
          (30.2,38,"Light or dark. Your choice."),
          (38.2,49,"Explore Skillzversity from your phone.")]
    caps=[(0.5,5.2,"Ready to build a new skill? Meet the upgraded Skillzversity."),
          (5.5,10.6,"Explore courses and career paths, see what you'll learn, and choose where to start."),
          (15.5,21.4,"Tell Skillzversity AI what you want to learn and see which next step fits your goal."),
          (30.5,35.2,"Choose light or dark mode for a reading experience that suits you."),
          (38.5,44.0,"On your phone, browse courses, check what you'll learn, and decide what to explore next."),
          (49.5,54.8,"Find your path. Build your skills. Explore Skillzversity today.")]
    return W,H,shots,osts,caps,(OSTY,OSTX,OSTS,CAPB,CAPS,PHOST)

def endcard(base,W,H,t):
    a=fade_alpha(t,51.0,55.0,fin=0.5,fout=0.01)
    d=ImageDraw.Draw(base,"RGBA")
    lw=int(W*0.46) if W<=1080 else 640
    lh=int(LOGO_D.height*lw/LOGO_D.width)
    lg=LOGO_D.resize((lw,lh),Image.LANCZOS)
    if a<255:
        lg.putalpha(lg.split()[3].point(lambda v:int(v*a/255)))
    base.paste(lg,((W-lw)//2,int(H*0.30)),lg)
    y=int(H*0.30)+lh+int(H*0.045)
    fs=int(W*0.052) if W<=1080 else 76
    d.text((W/2,y),"Find your path. Build your skills.",font=f(FB,fs),fill=WHITE+(a,),anchor="ma")
    y+=int(fs*1.5)
    rr(d,[W/2-90,y,W/2+90,y+10],5,fill=ORANGE+(a,))
    y+=int(fs*0.75)
    d.text((W/2,y),"Explore Skillzversity today.",font=f(FS,int(fs*0.62)),fill=MUTED+(a,),anchor="ma")
    y+=int(fs*1.15)
    # URL pill
    uf=f(FB,int(fs*0.66)); ut="skillzversity.com"
    tw=d.textlength(ut,font=uf); pw=tw+90; ph=int(fs*1.05)
    rr(d,[W/2-pw/2,y,W/2+pw/2,y+ph],ph//2,fill=BLUE+(a,))
    d.text((W/2,y+ph/2),ut,font=uf,fill=WHITE+(a,),anchor="mm")

def render_frame(A,t):
    W,H,shots,osts,caps,lay = scenes(A)
    OSTY,OSTX,OSTS,CAPB,CAPS,PHOST = lay
    base=bg(W,H).convert("RGBA")
    # intro focus: slight scale-in handled by crops; add soft fade from black 0-0.4
    for s in shots:
        if s.t0-0.001<=t<s.t1:
            render_shot(base,s,t)
    if t>=51.0:
        endcard(base,W,H,t)
    for (t0,t1,txt) in osts:
        if t0<=t<t1:
            a=fade_alpha(t,t0,t1)
            if PHOST and txt.startswith("Explore Skillzversity from"):
                ost(base,txt,PHOST[0],PHOST[1],54,int(W*0.30),alpha=a,align="left")
            else:
                ost(base,txt,OSTX,OSTY,OSTS,int(W*0.88),alpha=a)
    for (t0,t1,txt) in caps:
        if t0<=t<t1:
            caption(base,txt,W,CAPB,CAPS,alpha=fade_alpha(t,t0,t1))
    if t<0.4:
        ov=Image.new("RGBA",(W,H),(0,0,0,int(255*(1-t/0.4))))
        base.alpha_composite(ov)
    return base.convert("RGB")

if __name__=="__main__":
    mode=sys.argv[1]
    if mode=="stills":
        out=os.path.join(ROOT,"work","stills"); os.makedirs(out,exist_ok=True)
        for A in ["169","916","45"]:
            for t in [2,10,20,24,34,43,52]:
                fr=render_frame(A,float(t))
                fr.save(os.path.join(out,f"{A}_{t:02d}.jpg"),quality=88)
                print(A,t,"ok")
    elif mode=="render":
        A=sys.argv[2]; out=sys.argv[3]
        import subprocess
        W,H,_,_,_,_ = scenes(A)
        p=subprocess.Popen(["ffmpeg","-y","-v","error","-f","rawvideo","-pix_fmt","rgb24",
            "-s",f"{W}x{H}","-r",str(FPS),"-i","-","-an","-c:v","libx264","-pix_fmt","yuv420p",
            "-crf","18","-preset","medium","-movflags","+faststart",out],stdin=subprocess.PIPE)
        n=int(DUR*FPS)
        for i in range(n):
            fr=render_frame(A,i/FPS)
            p.stdin.write(fr.tobytes())
            if i%150==0: print(A,i,"/",n,flush=True)
        p.stdin.close(); p.wait()
        print("done",out)
