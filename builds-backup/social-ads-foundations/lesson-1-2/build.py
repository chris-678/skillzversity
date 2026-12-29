import json, textwrap, os
from PIL import Image, ImageDraw, ImageFont
base='/home/hatch/workspace/social-ads-foundations/lesson-1-2'
logo=Image.open('/home/hatch/workspace/proactivity/email-avatars-2026-12-15/skillzversity-logo-mark.png').convert('RGBA')
F=lambda s,b=False: ImageFont.truetype('/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf' if b else '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',s)
NAVY=(7,27,58); BLUE=(20,105,220); ORANGE=(255,122,26); WHITE=(255,255,255); LIGHT=(205,225,255)
INK=(28,43,51); GREY=(96,108,116); LINE=(218,225,232); BG=(240,242,245); GREEN=(0,140,70)

# cursor targets (x,y) end point per scene, start offset
SCENES=[
 dict(kind='title',kicker='SOCIAL ADS FOUNDATIONS · LESSON 1.2',title='Campaigns, Ad Sets & Ads',
  bullets=['The hierarchy inside Meta Ads Manager','What each level decides','Build it in draft. Publish nothing.'],
  narration="Welcome back to Social Ads Foundations. In Lesson 1.2, we go inside Meta Ads Manager and demystify the three levels every campaign is built from: the campaign, the ad set, and the ad. By the end, you will build all three in draft, state the decision each level owns, and discard the draft without publishing or spending a cent."),
 dict(kind='diagram',kicker='THE MAP',title='Three levels, three decisions',
  bullets=['Campaign: what result do I want?','Ad set: who sees it, where, for how much?','Ad: what do people actually see?'],
  narration="Here is the whole lesson on one screen. The campaign decides the objective, the result you want. The ad set decides who sees your ads, where they appear, and how much you spend. The ad decides what people actually see: the image, the words, and the button. Every setting, and every fix, belongs to exactly one of these levels."),
 dict(kind='dash',label='Ads Manager dashboard — Skillzversity Demo (draft only)',target=(760,300),
  narration="This is the Ads Manager dashboard for our demo account, Skillzversity Demo. Notice the three tabs near the top: Campaigns, Ad sets, and Ads. Those tabs are the hierarchy. The green Create button starts a new campaign. The table below is where delivery status and results will appear once a campaign runs. Nothing here is live, and no client data is on screen."),
 dict(kind='objective',label='Campaign level — choose one objective',target=(560,790),
  narration="Clicking Create asks the campaign question first: choose a campaign objective. Awareness, Traffic, Engagement, Leads, App promotion, or Sales. One campaign, one objective, because the objective tells the platform which result to optimise for. For our fictional Toronto bakery, we choose Sales. Choosing Traffic when you want orders is the classic beginner trap: cheap clicks, and almost nobody buys."),
 dict(kind='campaign',label='Campaign level — name it like a professional',target=(900,420),
  narration="At campaign level we name the campaign so a teammate can read it in seconds: Toronto Bakery, Sales, Fresh Croissants, Demo. Notice what is not here. There is no audience targeting at this level, and no creative. If you find yourself hunting for targeting inside the campaign, you are on the wrong floor of the building."),
 dict(kind='adset',label='Ad set level — Toronto, age 25 to 54',target=(1520,440),
  narration="The ad set is where targeting lives. For this draft we set the location to Toronto plus fifteen miles, in Ontario, and the age range to twenty-five to fifty-four. We have not added any interest targeting, so I will not claim one. Watch the estimated audience size on the right: four point one to four point eight million people. That estimate matches exactly the location and age on screen."),
 dict(kind='adset2',label='Ad set level — budget and placements',target=(700,640),
  narration="Still in the ad set, we set a daily budget of twenty dollars for the draft and leave placements on Advantage plus, so the platform can show the ad across Facebook and Instagram. Remember the rule: budget, audience, placements, and schedule are ad set decisions. One ad set with a real budget learns faster than ten tiny ad sets splitting the same money."),
 dict(kind='ad',label='Ad level — primary text, headline, preview',target=(1380,520),
  narration="Finally, the ad level: what people actually see. Primary text: Fresh croissants baked every morning in Toronto. Visit our fictional bakery today. Headline: Fresh Croissants Daily. And here is the customer-facing preview on the right, exactly as it would appear in the feed, with the Shop now button. If the preview is blank, the ad is not ready, whatever the settings say."),
 dict(kind='diagnose',kicker='DIAGNOSE BY LEVEL',title='Fix the level that owns the problem',
  bullets=['Wrong result type? Check campaign objective','Wrong people clicking? Check ad set targeting','Nobody stopping? Check ad creative'],
  narration="This is why employers care. When results disappoint, diagnose by level. Getting clicks but no orders? Check the campaign objective first. The wrong people clicking? That is ad set targeting. Nobody stopping to look? That is the ad creative. Random tweaking burns budget. Level-by-level diagnosis is the professional skill."),
 dict(kind='trap',kicker='THE TRAP',title='Targeting does not live in the campaign',
  bullets=['Campaign = objective only','Ad set = audience, budget, placements','Ad = image, words, button'],
  narration="The most common beginner trap is hunting for audience settings at campaign level, then changing the objective by accident. Say it with me: campaign is objective only. Ad set is audience, budget, and placements. Ad is image, words, and button. If you can say which level owns a setting, you can build and fix campaigns with confidence."),
 dict(kind='discard',label='Discard the draft — nothing published',target=(1010,700),
  narration="We built this as a draft only, so now we discard it. The dialog confirms: any changes in this ad account that have not been published will be discarded. The account ID stays blurred, nothing was published, and no money was spent. Draft building is how you practise safely before a real budget exists."),
 dict(kind='practice',kicker='DO IT NOW',title='Label the three levels. Take the quiz.',
  bullets=['Screenshot the three tabs for your portfolio','Write one decision each level owns','Next: Lesson 1.3, objectives and the funnel'],
  narration="Your practice: open Ads Manager, screenshot the Campaigns, Ad sets, and Ads tabs, and write one decision each level owns. Save it for your capstone portfolio. Then take the three-question check. Next lesson, we choose objectives from a real business goal and map the funnel. See you there."),
]
json.dump(SCENES,open(base+'/scenes.json','w'),indent=1)

def header(d,label):
    d.rectangle([0,0,1920,92],fill=NAVY); d.rectangle([0,92,1920,98],fill=ORANGE)
    lg=logo.copy(); lg.thumbnail((64,64)); im.paste(lg,(36,14),lg)
    d.text((118,28),'SKILLZVERSITY',font=F(30,True),fill=WHITE)
    w=d.textlength(label,font=F(30,True)); d.text((1884-w,28),label,font=F(30,True),fill=LIGHT)
    d.rectangle([0,940,1920,1080],fill=NAVY)  # caption safe strip

def panel(d,box,fill=WHITE):
    d.rounded_rectangle(box,radius=14,fill=fill,outline=LINE,width=2)

def field(d,x,y,label,value,w=760):
    d.text((x,y),label,font=F(26,True),fill=INK)
    d.rounded_rectangle([x,y+40,x+w,y+104],radius=10,fill=WHITE,outline=LINE,width=2)
    d.text((x+22,y+56),value,font=F(28),fill=INK)

def hl(d,box):
    d.rounded_rectangle(box,radius=12,outline=ORANGE,width=6)

for i,sc in enumerate(SCENES):
    im=Image.new('RGB',(1920,1080),NAVY); d=ImageDraw.Draw(im)
    if sc['kind'] in ('title','diagram','diagnose','trap','practice'):
        d.rectangle([0,0,1920,18],fill=ORANGE); d.ellipse([1450,-260,2150,440],fill=(13,55,110)); d.ellipse([-220,700,420,1340],fill=(10,45,92))
        lg=logo.copy(); lg.thumbnail((150,150)); im.paste(lg,(90,64),lg)
        d.text((260,86),'SKILLZVERSITY',font=F(44,True),fill=WHITE); d.text((262,140),'Sell careers. Build proof.',font=F(28),fill=LIGHT)
        d.text((90,268),sc['kicker'],font=F(34,True),fill=ORANGE); y=322
        for line in textwrap.wrap(sc['title'],30):
            d.text((90,y),line,font=F(80,True),fill=WHITE); y+=96
        y+=22
        for b in sc['bullets']:
            d.ellipse([98,y+14,122,y+38],fill=ORANGE)
            for line in textwrap.wrap(b,60):
                d.text((150,y),line,font=F(42),fill=LIGHT); y+=54
            y+=16
        d.rectangle([0,940,1920,1080],fill=(5,20,44))
    else:
        d.rectangle([0,98,1920,940],fill=BG); header(d,sc['label'])
        if sc['kind']=='dash':
            panel(d,[90,150,1830,900])
            d.text((140,185),'Skillzversity Demo',font=F(36,True),fill=INK)
            d.rounded_rectangle([560,178,860,232],radius=27,fill=(232,238,245))
            d.text((600,192),'Account ID ••••••••',font=F(26),fill=GREY)
            d.text((1450,190),'Review and publish',font=F(28),fill=GREY)
            for j,(t,act) in enumerate([('Campaigns',True),('Ad sets',False),('Ads',False)]):
                x=140+j*300
                d.rounded_rectangle([x,268,x+270,340],radius=10,fill=(224,236,255) if act else WHITE,outline=BLUE if act else LINE,width=3 if act else 2)
                d.text((x+34,286),t,font=F(32,True),fill=BLUE if act else INK)
            hl(d,[128,256,1052,352])
            d.rounded_rectangle([140,380,360,452],radius=10,fill=GREEN); d.text((178,398),'+ Create',font=F(32,True),fill=WHITE)
            d.text((420,398),'Duplicate    Edit    More',font=F(30),fill=GREY)
            d.text((1400,398),'Last 30 days',font=F(30),fill=GREY)
            d.line([140,500,1780,500],fill=LINE,width=2)
            for x,t in [(140,'Off / On'),(420,'Campaign'),(1100,'Delivery'),(1420,'Results')]:
                d.text((x,525),t,font=F(28,True),fill=GREY)
            d.text((420,600),'No campaigns yet. Get set up to run ads.',font=F(32),fill=GREY)
        elif sc['kind']=='objective':
            panel(d,[90,150,1830,900]); d.text((140,185),'Choose a campaign objective',font=F(40,True),fill=INK)
            objs=[('Awareness','Reach people likely to remember your ad'),('Traffic','Send people to a destination'),('Engagement','Get more messages, views or interactions'),('Leads','Collect leads for your business'),('App promotion','Find people to install your app'),('Sales','Find people likely to purchase')]
            for j,(t,s) in enumerate(objs):
                y=262+j*102; sel=(t=='Sales')
                if sel: d.rounded_rectangle([130,y-12,1240,y+84],radius=12,fill=(255,243,232))
                d.ellipse([160,y+8,196,y+44],outline=BLUE if sel else GREY,width=4)
                if sel: d.ellipse([170,y+18,186,y+34],fill=BLUE)
                d.text((230,y),t,font=F(34,True),fill=INK); d.text((230,y+46),s,font=F(26),fill=GREY)
            hl(d,[130,262+5*102-12,1240,262+5*102+84])
            panel(d,[1320,262,1780,700]); d.text((1370,300),'Sales',font=F(36,True),fill=INK)
            for k,line in enumerate(textwrap.wrap('Optimise for purchases and orders, not just clicks.',26)):
                d.text((1370,365+k*42),line,font=F(28),fill=GREY)
        elif sc['kind']=='campaign':
            panel(d,[90,150,1830,900]); d.text((140,185),'Campaign level',font=F(40,True),fill=INK)
            field(d,140,270,'Campaign name','Toronto Bakery - Sales - Fresh Croissants - Demo',1100)
            hl(d,[128,258,1260,428])
            field(d,140,470,'Objective','Sales',520)
            field(d,740,470,'Buying type','Auction',520)
            d.text((140,660),'No audience targeting at this level.',font=F(34,True),fill=ORANGE)
            d.text((140,720),'Targeting lives in the ad set. Creative lives in the ad.',font=F(30),fill=GREY)
        elif sc['kind'] in ('adset','adset2'):
            panel(d,[90,150,1830,900]); d.text((140,185),'Ad set level',font=F(40,True),fill=INK)
            if sc['kind']=='adset':
                field(d,140,270,'Location','Toronto (+15 mi), Ontario',900); hl(d,[128,258,1060,428])
                field(d,140,470,'Age','25 - 54',420)
                field(d,640,470,'Detailed targeting','None added in this draft',640)
                panel(d,[1360,270,1780,560]); d.text((1400,305),'Estimated audience',font=F(28,True),fill=INK)
                d.text((1400,350),'size',font=F(28,True),fill=INK)
                d.text((1400,425),'4,100,000 -',font=F(40,True),fill=BLUE); d.text((1400,478),'4,800,000',font=F(40,True),fill=BLUE)
                hl(d,[1350,260,1790,570])
            else:
                field(d,140,270,'Daily budget','$20.00 (draft only)',620); hl(d,[128,258,780,428])
                field(d,140,470,'Placements','Advantage+ placements',760)
                field(d,140,670,'Schedule','Run continuously (draft)',760)
                panel(d,[1150,270,1780,560]); d.text((1195,305),'Ad set decisions',font=F(30,True),fill=INK)
                for k,t in enumerate(['Audience','Budget','Placements','Schedule']):
                    d.ellipse([1200,372+k*48,1220,392+k*48],fill=ORANGE); d.text((1245,362+k*48),t,font=F(30),fill=INK)
        elif sc['kind']=='ad':
            panel(d,[90,150,1830,900]); d.text((140,185),'Ad level',font=F(40,True),fill=INK)
            field(d,140,270,'Primary text','Fresh croissants baked every morning in',980)
            d.text((162,392),'Toronto. Visit our fictional bakery today.',font=F(28),fill=INK)
            field(d,140,480,'Headline','Fresh Croissants Daily',760)
            field(d,140,680,'Call to action','Shop now',420)
            # preview phone
            d.rounded_rectangle([1240,200,1720,880],radius=36,fill=WHITE,outline=INK,width=4); hl(d,[1230,190,1730,890])
            d.ellipse([1285,245,1345,305],fill=ORANGE); d.text((1365,248),'Toronto Bakery',font=F(28,True),fill=INK)
            d.text((1365,288),'Sponsored · Demo',font=F(24),fill=GREY)
            for k,line in enumerate(textwrap.wrap('Fresh croissants baked every morning in Toronto. Visit our fictional bakery today.',30)):
                d.text((1285,335+k*38),line,font=F(27),fill=INK)
            d.rectangle([1285,500,1675,700],fill=(255,214,170))
            d.text((1360,575),'Fresh Daily',font=F(40,True),fill=(150,80,20))
            d.text((1285,725),'Fresh Croissants Daily',font=F(30,True),fill=INK)
            d.rounded_rectangle([1285,780,1500,838],radius=10,fill=BLUE); d.text((1320,793),'Shop now',font=F(28,True),fill=WHITE)
        elif sc['kind']=='discard':
            panel(d,[90,150,1830,900])
            d.text((140,200),'Skillzversity Demo',font=F(36,True),fill=INK)
            d.text((140,280),'Account ID •••••••• (blurred)',font=F(28),fill=GREY)
            d.rounded_rectangle([560,300,1360,760],radius=16,fill=WHITE,outline=LINE,width=3); hl(d,[548,288,1372,772])
            d.text((620,345),'Discard drafts',font=F(40,True),fill=INK)
            for k,line in enumerate(textwrap.wrap('Any changes in this ad account Skillzversity Demo that have not been published will be discarded.',38)):
                d.text((620,430+k*44),line,font=F(30),fill=GREY)
            d.rounded_rectangle([800,640,980,712],radius=10,fill=WHITE,outline=LINE,width=2); d.text((845,660),'Cancel',font=F(30),fill=INK)
            d.rounded_rectangle([1010,640,1210,712],radius=10,fill=BLUE); d.text((1055,660),'Discard',font=F(30,True),fill=WHITE)
    im.save(f'{base}/scenes/scene-{i+1:02d}.png')
# thumbnail
sc=SCENES[0]; im=Image.new('RGB',(1920,1080),NAVY); d=ImageDraw.Draw(im)
d.rectangle([0,0,1920,18],fill=ORANGE); d.ellipse([1450,-260,2150,440],fill=(13,55,110))
lg=logo.copy(); lg.thumbnail((170,170)); im.paste(lg,(90,70),lg)
d.text((285,95),'SKILLZVERSITY',font=F(48,True),fill=WHITE); d.text((287,155),'Social Ads Foundations · Lesson 1.2',font=F(32),fill=LIGHT)
d.text((90,320),'CAMPAIGNS,',font=F(110,True),fill=WHITE); d.text((90,445),'AD SETS & ADS',font=F(110,True),fill=WHITE)
d.rounded_rectangle([90,620,760,700],radius=40,fill=ORANGE); d.text((135,640),'INSIDE ADS MANAGER',font=F(36,True),fill=WHITE)
for j,t in enumerate(['1  CAMPAIGN','2  AD SET','3  AD']):
    x=90+j*560; d.rounded_rectangle([x,780,x+500,900],radius=16,fill=WHITE); d.text((x+40,818),t,font=F(40,True),fill=NAVY)
im.save(base+'/thumbnail-lesson-1-2.png')
# cursor png
cur=Image.new('RGBA',(64,64),(0,0,0,0)); cd=ImageDraw.Draw(cur)
cd.polygon([(8,4),(8,52),(24,38),(34,60),(46,54),(36,33),(56,33)],fill=(255,255,255,255),outline=(0,0,0,255))
cur.save(base+'/cursor.png')
print('scenes',len(SCENES))
