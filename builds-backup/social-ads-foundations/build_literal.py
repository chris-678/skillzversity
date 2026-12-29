import json, subprocess, re, pathlib, textwrap
from PIL import Image, ImageDraw, ImageFont, ImageFilter

ROOT=pathlib.Path.home()/"workspace/social-ads-foundations"
NAVY=(7,26,51); ORANGE=(255,122,26); WHITE=(255,255,255); LIGHT=(198,218,245)
def font(s,b=True):
    p="/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf" if b else "/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf"
    return ImageFont.truetype(p,s)

# blur boxes in 200dpi capture coords: top selector ID, discard dialog ID
BLURS={1:[(670,100,815,150)],2:[(670,100,815,150)],7:[(670,100,815,150),(450,590,775,635)],8:[(670,100,815,150)]}
def capture(lesson,n,crop):
    im=Image.open(ROOT/lesson/f"captures/capture-{n}-1.png").convert("RGB")
    for b in BLURS.get(n,[]):
        region=im.crop(b).filter(ImageFilter.GaussianBlur(12)); im.paste(region,b[:2])
        d=ImageDraw.Draw(im); d.rectangle(b,fill=(30,30,30))
    return im.crop(crop)

def frame(lesson,title,img,target_frac=None):
    W,H=1920,1080
    canvas=Image.new("RGB",(W,H),NAVY); d=ImageDraw.Draw(canvas)
    d.rectangle([0,0,W,14],fill=ORANGE)
    thumb=Image.open(ROOT/("lesson-1-2/thumbnail-lesson-1-2.png" if "1-2" in lesson else "lesson-1-3/thumbnail-lesson-1-3.png"))
    logo=thumb.crop((90,70,260,240)).resize((64,64)); canvas.paste(logo,(36,24))
    d.text((118,34),"SKILLZVERSITY",font=font(34),fill=WHITE)
    d.text((118,72),title,font=font(25,False),fill=LIGHT)
    # fit img into box y115..950
    box=(60,115,1860,950); bw,bh=box[2]-box[0],box[3]-box[1]
    scale=min(bw/img.width,bh/img.height); nw,nh=int(img.width*scale),int(img.height*scale)
    x=box[0]+(bw-nw)//2; y=box[1]+(bh-nh)//2
    canvas.paste(img.resize((nw,nh),Image.LANCZOS),(x,y))
    d.rectangle([x,y,x+nw,y+nh],outline=ORANGE,width=3)
    target=None
    if target_frac: target=(int(x+nw*target_frac[0]),int(y+nh*target_frac[1]))
    return canvas,target

def title_frame(lesson,big,sub):
    src=ROOT/("lesson-1-2/thumbnail-lesson-1-2.png" if "1-2" in lesson else "lesson-1-3/thumbnail-lesson-1-3.png")
    return Image.open(src).convert("RGB"),(960,540)

LESSONS={
"lesson-1-2-literal":dict(num="1.2",name="Campaigns, Ad Sets and Ads",scenes=[
 ("Campaigns, Ad Sets and Ads","title",None,(.5,.5),"Welcome back to Social Ads Foundations. Lesson one point two is campaigns, ad sets, and ads. This time we are inside the real Meta Ads Manager, in the Skillzversity Demo account. By the end, you will name the decision each level owns, follow a draft from objective to preview, and discard it without publishing or spending."),
 ("Ads Manager: the three tabs","cap", (1,(0,0,1700,520)),(.18,.42),"Here is the demo account dashboard. Near the top are the three tabs that teach the whole hierarchy: Campaigns, Ad sets, and Ads. The account is empty, so there is no client data on screen. The green Create button starts the build. Remember the order, because every setting belongs to one of these three levels."),
 ("Campaign level: choose the objective","cap",(2,(380,40,1450,1080)),(.28,.72),"Clicking Create asks the campaign question first: choose a campaign objective. Awareness, Traffic, Engagement, Leads, App promotion, or Sales. One campaign carries one objective, because that choice tells Meta which result to optimise for. In this draft, Traffic was selected, so the system would look for people likely to click."),
 ("Campaign level: draft and score","cap",(3,(260,240,1080,1080)),(.45,.30),"At campaign level, Meta shows the draft status and a campaign score with recommendations. Treat the score as advice, not as proof of sales. The campaign still owns only the objective and the overall structure. Audience targeting and the creative itself live at the next two levels."),
 ("Ad set level: audience estimate","cap",(4,(260,1020,1080,1640)),(.55,.68),"The ad set is where audience, budget, placements, and schedule belong. Watch the estimated audience size on the right: thirty one million to thirty six point five million. That is a very broad audience. The narration must match the screen, so we do not call this a Toronto bakery audience."),
 ("Ad set level: narrowing changes the estimate","cap",(5,(260,1020,1080,1640)),(.55,.68),"As the draft settings changed, the estimate moved to twenty one point one million to twenty four point nine million. That movement is the lesson: ad set choices change who can see the ad. Before spending, read the estimate and ask whether it matches the market you intended to reach."),
 ("Ad level: the customer preview","cap",(6,(480,1150,1020,1980)),(.52,.42),"Finally, the ad level is what people actually see. Here is the real preview in the demo draft, using an existing Skillzversity post about Career Tools. Always inspect the preview exactly as a customer would. If the preview is blank, cropped, or confusing, the ad is not ready, whatever the settings say."),
 ("Discard the draft","cap",(7,(480,480,1420,1080)),(.62,.48),"We built in draft only, so now we discard the draft. The dialog warns that unpublished changes will be discarded, and the account ID is blurred in this recording. Nothing was published and no money was spent. Draft building is how you practise safely before a real budget exists."),
 ("Back to an empty demo account","cap",(8,(0,0,1700,520)),(.30,.42),"After discarding, we are back at the Ads tab in the empty demo account. That clean ending matters. A professional can show the build, explain each level, and leave no accidental campaign running behind them."),
 ("Practice: label the three levels","title",None,(.5,.62),"Your practice: open Ads Manager, screenshot the Campaigns, Ad sets, and Ads tabs, and write one decision each level owns. Campaign is objective. Ad set is audience, budget, and placements. Ad is image, words, and button. Save it for your capstone portfolio, then take the check. Next lesson, objectives and the funnel."),
]),
"lesson-1-3-literal":dict(num="1.3",name="Objectives and the Funnel",scenes=[
 ("Objectives and the Funnel","title",None,(.5,.5),"Welcome back to Social Ads Foundations. Lesson one point three is objectives and the funnel. In the last lesson, the campaign level owned one decision: the objective. Today, inside the real Ads Manager demo account, you will choose that objective from a business goal and defend the choice."),
 ("Four stages, one journey","exist","lesson-1-3/scenes/scene-02.png",(.5,.45),"Every customer travels a funnel. Awareness means people discover you exist. Consideration means they compare, click, and ask questions. Conversion means they buy, book, or enquire. Retention means happy buyers return. Your objective must match the stage you are paying to move."),
 ("The six objectives in Ads Manager","cap",(2,(380,40,1450,1080)),(.28,.62),"Here are Meta's six campaign objectives on the real screen: Awareness, Traffic, Engagement, Leads, App promotion, and Sales. One campaign carries one objective. Choose Traffic and Meta hunts for likely clickers. Choose Sales and it hunts for likely buyers. The objective is an instruction, not a label."),
 ("Ask three questions","exist","lesson-1-3/scenes/scene-05.png",(.5,.45),"Use three questions every time. What must happen for this campaign to pay for itself? Where does that action happen: on the platform, on a website, in messages, or in a shop? And can we measure it reliably? Three honest answers point to one objective."),
 ("Broad estimate, broad promise","cap",(4,(260,1020,1080,1640)),(.55,.68),"Now read the screen honestly. This draft estimate is thirty one million to thirty six point five million people. That does not prove a focused local market. If the business goal is orders in one city, a broad Traffic setup is the wrong instruction, however cheap the clicks may look."),
 ("Narrowing must match the goal","cap",(5,(260,1020,1080,1640)),(.55,.68),"When settings narrowed, the estimate became twenty one point one million to twenty four point nine million. Still broad. The professional habit is to compare objective, audience, and estimate against the business goal before publishing, not after the budget is gone."),
 ("Preview before you publish","cap",(6,(480,1150,1020,1980)),(.52,.42),"The preview is the final truth test. This demo ad shows the Skillzversity Career Tools post as a customer would see it. Objective, audience, and creative must tell the same story. A Sales objective with a vague preview still fails the funnel."),
 ("Cheap clicks, empty till","exist","lesson-1-3/scenes/scene-10.png",(.5,.45),"The beginner trap is choosing Traffic because clicks look cheap. Meta obeys you and finds clickers, including people who click everything and buy nothing. If the business needs orders, choose Sales and judge by revenue. Expensive buyers beat cheap tourists."),
 ("Defend your choice","exist","lesson-1-3/scenes/scene-11.png",(.5,.45),"In an interview, defend your choice in four sentences. State the business goal. Name the paying action and where it happens. Name the objective and the metric you will judge. Then name what you rejected, and why. That last sentence separates button clicking from thinking."),
 ("Build your funnel map","exist","lesson-1-3/scenes/scene-12.png",(.5,.5),"Your practice: pick one real business and draw its funnel map. Three stages, one objective and one honest metric for each stage, plus the objective you rejected and why. Save it for your capstone portfolio, then take the check. Next lesson, the metrics that matter."),
])}

def dur(p): return float(subprocess.check_output(['ffprobe','-v','error','-show_entries','format=duration','-of','csv=p=0',str(p)]))
def ts(s):
    h=int(s//3600);m=int(s%3600//60);sec=s%60;return f'{h:02d}:{m:02d}:{sec:06.3f}'.replace('.',',')

for lesson,cfg in LESSONS.items():
    base=ROOT/lesson; (base/'scenes').mkdir(parents=True,exist_ok=True); (base/'audio').mkdir(exist_ok=True); (base/'qa').mkdir(exist_ok=True)
    narration=' '.join(s[4] for s in cfg['scenes'])
    (base/'narration.txt').write_text(narration)
    audio=base/'audio/narration-full.mp3'
    if not audio.exists():
        r=subprocess.run(['/opt/hatch/bin/tts','speak','--output',str(audio),'--text-stdin'],input=narration,text=True,capture_output=True)
        print(lesson,'tts',r.returncode,r.stdout[-300:],r.stderr[-300:])
    total=dur(audio); words=[len(s[4].split()) for s in cfg['scenes']]; W=sum(words); durs=[total*w/W for w in words]
    # frames
    for i,(title,kind,src,tfrac,text) in enumerate(cfg['scenes'],1):
        if kind=='title': img,target=title_frame(lesson,title,'')
        elif kind=='cap':
            n,crop=src; raw=capture(lesson,n,crop); img,target=frame(lesson,f"Lesson {cfg['num']} · {title}",raw,tfrac)
        else:
            img=Image.open(ROOT/src).convert('RGB'); target=(int(1920*tfrac[0]),int(1080*tfrac[1]))
        img.save(base/f'scenes/scene-{i:02d}.png')
        cfg['scenes'][i-1]=(title,kind,src,target,text)
    # captions + script
    t=0;cues=[];script=[f"# Lesson {cfg['num']} {cfg['name']} — Literal Demo Capture Script\n\nVoice: one continuous narration pass, the supervising assistant reference voice, steady pace. Interface: literal Skillzversity Demo Ads Manager captures, account ID blurred, draft discarded, nothing published, no spend. Captions smaller (FontSize 12).\n"]
    for i,(title,kind,src,target,text) in enumerate(cfg['scenes']):
        d=durs[i]; script.append(f"\n## {i+1}. {title}\n\n{text}\n")
        sents=re.split(r'(?<=[.!?]) ',text); tot=sum(len(x) for x in sents); ct=t
        for s in sents:
            cd=d*len(s)/tot; cues.append((ct,ct+cd-0.05,s)); ct+=cd
        t+=d
    (base/f"script-lesson-{cfg['num'].replace('.','-')}-literal.md").write_text(''.join(script))
    srt=base/f"captions-lesson-{cfg['num'].replace('.','-')}-literal.srt"
    srt.write_text('\n'.join(f'{i}\n{ts(a)} --> {ts(b)}\n{s}\n' for i,(a,b,s) in enumerate(cues,1)))
    # scene videos with cursor travel
    cursor=ROOT/'lesson-1-2/cursor.png'
    for i,(title,kind,src,target,text) in enumerate(cfg['scenes'],1):
        d=durs[i-1]; x2,y2=target; x1,y1=max(40,x2-420),min(920,y2+200)
        fx=f"if(lt(t,3),{x1}+({x2-x1})*t/3,{x2})"; fy=f"if(lt(t,3),{y1}+({y2-y1})*t/3,{y2})"
        fc=f"[0:v]fps=10,format=yuv420p[bg];[bg][1:v]overlay=x='{fx}':y='{fy}'[v]"
        subprocess.run(['ffmpeg','-y','-v','error','-loop','1','-i',str(base/f'scenes/scene-{i:02d}.png'),'-loop','1','-i',str(cursor),'-filter_complex',fc,'-map','[v]','-t',str(d),'-c:v','libx264','-preset','ultrafast','-crf','20',str(base/f'scenes/scene-{i:02d}.mp4')],check=True)
        print(lesson,'scene',i,round(d,1))
    (base/'concat.txt').write_text('\n'.join(f"file '{base}/scenes/scene-{i:02d}.mp4'" for i in range(1,len(cfg['scenes'])+1)))
    subprocess.run(['ffmpeg','-y','-v','error','-f','concat','-safe','0','-i',str(base/'concat.txt'),'-c','copy',str(base/'video-silent.mp4')],check=True)
    out=base/f"lesson-{cfg['num'].replace('.','-')}-literal.mp4"
    subprocess.run(['ffmpeg','-y','-v','error','-i',str(base/'video-silent.mp4'),'-i',str(audio),'-vf',f"subtitles={srt}:force_style='FontName=DejaVu Sans,FontSize=12,Bold=1,PrimaryColour=&HFFFFFF,OutlineColour=&H80000000,BorderStyle=3,BackColour=&H90000000,Alignment=2,MarginV=30'",'-map','0:v','-map','1:a','-c:v','libx264','-preset','ultrafast','-crf','20','-c:a','aac','-b:a','160k','-shortest',str(out)],check=True)
    # thumbnail copy branded
    thumb_src=ROOT/("lesson-1-2/thumbnail-lesson-1-2.png" if cfg['num']=='1.2' else "lesson-1-3/thumbnail-lesson-1-3.png")
    Image.open(thumb_src).save(base/f"thumbnail-lesson-{cfg['num'].replace('.','-')}-literal.png")
    # QA frames + contact sheet
    for sec in [5,int(total*0.3),int(total*0.55),int(total*0.8),int(total-5)]:
        subprocess.run(['ffmpeg','-y','-v','error','-ss',str(sec),'-i',str(out),'-frames:v','1',str(base/f'qa/frame-{sec}.png')],check=True)
    frames=[Image.open(base/f'scenes/scene-{i:02d}.png').resize((480,270)) for i in range(1,len(cfg['scenes'])+1)]
    sheet=Image.new('RGB',(960,270*((len(frames)+1)//2)),'white')
    for i,f in enumerate(frames): sheet.paste(f,((i%2)*480,(i//2)*270))
    sheet.save(base/'qa/contact-sheet.png')
    qa=f"""# QA Lesson {cfg['num']} Literal\n\n- Duration: {total:.1f}s, words {W}, pace {round(W/(total/60))} wpm, one continuous TTS pass.\n- Captions: FontSize 12 burned in + SRT, bottom strip.\n- Logo/thumbnail: Skillzversity branded thumbnail copied; logo header on capture scenes.\n- Cursor: animated travel to target each scene.\n- Account ID: blurred in selector and discard dialog.\n- Source: literal Skillzversity Demo captures (8 PDFs rendered 200dpi). PDF print capture crops some Ads Manager panels at edges; relevant regions punch-in cropped, no recreation.\n- Narration matches screen: Traffic objective, estimates 31-36.5M then 21.1-24.9M, no Toronto/bakery claim, preview is existing Career Tools post.\n- Draft discarded in capture sequence; nothing published, no spend. This rebuild not published/uploaded.\n- Voice exact Boss name/settings never recorded; Chris ear verdict still needed.\n- No local transcription tool; captions from same script as narration.\n"""
    (base/f"QA-lesson-{cfg['num'].replace('.','-')}-literal.md").write_text(qa)
    print(lesson,'DONE',out,round(total,1),'wpm',round(W/(total/60)))
