import json, textwrap, os
from PIL import Image, ImageDraw, ImageFont
base='/home/hatch/workspace/social-ads-foundations/lesson-1-3'
logo=Image.open('/home/hatch/workspace/proactivity/email-avatars-2026-12-15/skillzversity-logo-mark.png').convert('RGBA')
F=lambda s,b=False: ImageFont.truetype('/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf' if b else '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',s)
NAVY=(7,27,58); BLUE=(20,105,220); ORANGE=(255,122,26); WHITE=(255,255,255); LIGHT=(205,225,255); INK=(28,43,51)

# kind: title | funnel | objectives | tree | scenario | trap | practice
SCENES=[
 dict(kind='title',kicker='SOCIAL ADS FOUNDATIONS · LESSON 1.3',title='Objectives and the Funnel',
  bullets=['Choose the objective from the business goal','Map awareness to action','Never buy clicks when you need customers'],
  target=(700,760),
  narration="Welcome back to Social Ads Foundations. Lesson 1.3 is objectives and the funnel. In the last lesson, the campaign level owned one decision: the objective. Today you learn how to make that decision like a professional. By the end, you will choose an objective from a real business goal, map the funnel from first sight to purchase, and defend your choice in interview language."),
 dict(kind='funnel',kicker='THE FUNNEL',title='Four stages, one journey',
  bullets=['Awareness: people discover you exist','Consideration: people compare and click','Conversion: people buy, book, or enquire','Retention: buyers come back'],
  target=(960,430),
  narration="Every customer travels a funnel. At the top, awareness: people discover you exist. Next, consideration: they compare options, watch, click, and ask questions. Then conversion: they buy, book, or send an enquiry. Finally retention: happy buyers come back and bring others. Your objective must match the stage you are paying to move. Paying for awareness when the business needs orders this week is how budgets disappear."),
 dict(kind='objectives',kicker='THE SIX OBJECTIVES',title='One campaign, one objective',
  bullets=['Awareness','Traffic','Engagement','Leads','App promotion','Sales'],
  target=(1450,760),
  narration="Meta gives you six campaign objectives: Awareness, Traffic, Engagement, Leads, App promotion, and Sales. One campaign carries one objective, because the objective tells the delivery system which people to find. Choose Sales, and the system hunts for likely buyers. Choose Traffic, and it hunts for likely clickers. Those are different people. The objective is not a label. It is an instruction."),
 dict(kind='diagram',kicker='MATCH THE STAGE',title='Objective follows the goal',
  bullets=['New brand, nobody knows you: Awareness','People must visit a page: Traffic','Messages, views, interaction: Engagement','Orders and purchases: Sales'],
  target=(700,640),
  narration="Match the objective to the stage. A brand nobody knows needs Awareness first. A detailed offer that lives on a landing page may need Traffic, but only if the page converts. A business that sells through conversation needs Engagement or Leads, so people message or leave their details. A shop that needs orders needs Sales. Start from the business goal, then walk backwards to the objective. Never start from the cheapest result."),
 dict(kind='tree',kicker='DECISION TREE',title='Ask three questions',
  bullets=['1. What must happen for this to pay?','2. Where does that action happen?','3. Can we measure that action?'],
  target=(700,520),
  narration="Use this decision tree every time. Question one: what must happen for this campaign to pay for itself? Question two: where does that action happen: on the platform, on a website, in messages, or in a shop? Question three: can we measure that action reliably? If you cannot measure purchases, a Sales objective is flying blind, and fixing tracking comes before spending. Three honest answers point to one objective."),
 dict(kind='scenario',kicker='SCENARIO ONE',title='Toronto bakery wants orders',
  bullets=['Goal: online croissant orders','Action: purchase on the website','Objective: Sales, not Traffic'],
  target=(700,760),
  narration="Scenario one. Our fictional Toronto bakery wants online croissant orders. The action that pays is a purchase on the website. So the objective is Sales, not Traffic. Traffic would deliver cheap clicks from curious people who rarely buy. Sales costs more per result, but each result is an order. Judge the objective by money back, not by how cheap the clicks look in a screenshot."),
 dict(kind='scenario',kicker='SCENARIO TWO',title='New coach wants enquiries',
  bullets=['Goal: qualified discovery calls','Action: form or message enquiry','Objective: Leads or Engagement'],
  target=(700,760),
  narration="Scenario two. A new business coach wants qualified discovery calls. There is no checkout, so Sales has nothing to optimise for. The paying action is an enquiry: a completed form or a serious message. That points to Leads, or Engagement if conversations close the sale. The lesson: the objective follows the real action, not the action you wish existed."),
 dict(kind='scenario',kicker='SCENARIO THREE',title='New app wants installs',
  bullets=['Goal: first-time app installs','Action: install, then open the app','Objective: App promotion'],
  target=(700,760),
  narration="Scenario three. A new app wants first-time installs. The action is an install followed by opening the app. That is App promotion, built to find people likely to install, not people who merely tap. Notice the pattern across all three scenarios: name the paying action first, and the objective chooses itself."),
 dict(kind='diagram',kicker='FUNNEL MAP',title='Map before you build',
  bullets=['Top: Awareness objective, reach metric','Middle: Traffic or Engagement, click metric','Bottom: Sales or Leads, revenue metric','Each stage: one objective, one metric'],
  target=(700,700),
  narration="Now map the funnel before you build anything. Top of funnel: an Awareness objective, judged by reach and recall. Middle: Traffic or Engagement, judged by quality visits and conversations. Bottom: Sales or Leads, judged by revenue and cost per enquiry. Each stage gets one objective and one honest metric. That one-page map is portfolio proof an employer can inspect."),
 dict(kind='trap',kicker='THE TRAP',title='Cheap clicks, empty till',
  bullets=['Traffic objective finds clickers','Clickers are rarely buyers','Optimise for the action that pays'],
  target=(700,640),
  narration="The trap that burns beginners is choosing Traffic because the clicks look cheap. The system obeys you: it finds clickers, including people who click everything and buy nothing. Your report looks busy and the till stays empty. If the business needs orders, pay for the Sales objective and accept a higher cost per result. Expensive buyers beat cheap tourists."),
 dict(kind='diagram',kicker='INTERVIEW LANGUAGE',title='Defend your choice',
  bullets=['State the business goal first','Name the paying action and where it happens','Name the objective and the metric','Name what you rejected, and why'],
  target=(700,700),
  narration="In an interview, defend your choice in four sentences. State the business goal. Name the paying action and where it happens. Name the objective and the metric you will judge. Then name what you rejected, and why. That last sentence is what separates a junior who clicks buttons from an associate who thinks. Employers hire the thinking."),
 dict(kind='practice',kicker='DO IT NOW',title='Build your funnel map',
  bullets=['Pick one real business you know','Map three stages, objective and metric each','Next: Lesson 1.4, metrics that matter'],
  target=(700,760),
  narration="Your practice: pick one real business you know and draw its funnel map. Three stages, one objective and one metric for each stage, plus the objective you rejected and why. Save it for your capstone portfolio, then take the three-question check. Next lesson, we calculate the metrics that matter and reject the vanity numbers. See you there."),
]
json.dump(SCENES,open(base+'/scenes.json','w'),indent=1)
open(base+'/narration.txt','w').write(' '.join(s['narration'] for s in SCENES))

def brand(im,d,kicker):
    d.rectangle([0,0,1920,18],fill=ORANGE); d.ellipse([1450,-260,2150,440],fill=(13,55,110)); d.ellipse([-220,700,420,1340],fill=(10,45,92))
    lg=logo.copy(); lg.thumbnail((150,150)); im.paste(lg,(90,64),lg)
    d.text((260,86),'SKILLZVERSITY',font=F(44,True),fill=WHITE); d.text((262,140),'Sell careers. Build proof.',font=F(28),fill=LIGHT)
    d.text((90,268),kicker,font=F(34,True),fill=ORANGE)
    d.rectangle([0,940,1920,1080],fill=(5,20,44))  # caption safe strip

for i,sc in enumerate(SCENES):
    im=Image.new('RGB',(1920,1080),NAVY); d=ImageDraw.Draw(im)
    brand(im,d,sc['kicker'])
    y=322
    for line in textwrap.wrap(sc['title'],30):
        d.text((90,y),line,font=F(80,True),fill=WHITE); y+=96
    y+=22
    if sc['kind']=='funnel':
        widths=[1100,900,700,500]; cols=[BLUE,(40,140,230),ORANGE,(0,170,110)]
        fy=430
        for j,(b,w) in enumerate(zip(sc['bullets'],widths)):
            x=90
            d.rounded_rectangle([x,fy,x+w,fy+92],radius=14,fill=cols[j])
            d.text((x+36,fy+24),b,font=F(38,True),fill=WHITE); fy+=112
    elif sc['kind']=='objectives':
        for j,b in enumerate(sc['bullets']):
            x=90+(j%3)*580; yy=470+(j//3)*190
            sel=(b=='Sales')
            d.rounded_rectangle([x,yy,x+520,yy+150],radius=16,fill=ORANGE if sel else WHITE)
            d.text((x+40,yy+48),b,font=F(44,True),fill=WHITE if sel else NAVY)
    else:
        for b in sc['bullets']:
            d.ellipse([98,y+14,122,y+38],fill=ORANGE)
            for line in textwrap.wrap(b,60):
                d.text((150,y),line,font=F(42),fill=LIGHT); y+=54
            y+=16
    im.save(f'{base}/scenes/scene-{i+1:02d}.png')

# thumbnail
im=Image.new('RGB',(1920,1080),NAVY); d=ImageDraw.Draw(im)
d.rectangle([0,0,1920,18],fill=ORANGE); d.ellipse([1450,-260,2150,440],fill=(13,55,110))
lg=logo.copy(); lg.thumbnail((170,170)); im.paste(lg,(90,70),lg)
d.text((285,95),'SKILLZVERSITY',font=F(48,True),fill=WHITE); d.text((287,155),'Social Ads Foundations · Lesson 1.3',font=F(32),fill=LIGHT)
d.text((90,320),'OBJECTIVES',font=F(110,True),fill=WHITE); d.text((90,445),'AND THE FUNNEL',font=F(110,True),fill=WHITE)
d.rounded_rectangle([90,620,900,700],radius=40,fill=ORANGE); d.text((135,640),'CHOOSE LIKE A PROFESSIONAL',font=F(36,True),fill=WHITE)
for j,t in enumerate(['AWARENESS','CONSIDERATION','SALES']):
    x=90+j*580; d.rounded_rectangle([x,780,x+520,900],radius=16,fill=WHITE); d.text((x+36,818),t,font=F(36,True),fill=NAVY)
im.save(base+'/thumbnail-lesson-1-3.png')
cur=Image.new('RGBA',(64,64),(0,0,0,0)); cd=ImageDraw.Draw(cur)
cd.polygon([(8,4),(8,52),(24,38),(34,60),(46,54),(36,33),(56,33)],fill=(255,255,255,255),outline=(0,0,0,255))
cur.save(base+'/cursor.png')
words=sum(len(s['narration'].split()) for s in SCENES)
print('scenes',len(SCENES),'words',words)
