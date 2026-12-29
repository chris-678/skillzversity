import json, textwrap
from PIL import Image, ImageDraw, ImageFont
base='/home/hatch/workspace/social-ads-foundations/lesson-1'
scenes=json.load(open(base+'/scenes.json'))
logo=Image.open('/home/hatch/workspace/proactivity/email-avatars-2026-12-15/skillzversity-logo-mark.png').convert('RGBA')
F=lambda s,b=False: ImageFont.truetype('/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf' if b else '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',s)
NAVY=(7,27,58); BLUE=(20,105,220); ORANGE=(255,122,26); WHITE=(255,255,255); LIGHT=(205,225,255)
def slide(i,sc,thumb=False):
 im=Image.new('RGB',(1920,1080),NAVY); d=ImageDraw.Draw(im)
 d.rectangle([0,0,1920,18],fill=ORANGE); d.ellipse([1450,-260,2150,440],fill=(13,55,110)); d.ellipse([-220,760,420,1400],fill=(10,45,92))
 lg=logo.copy(); lg.thumbnail((150,150)); im.paste(lg,(90,70),lg)
 d.text((260,92),'SKILLZVERSITY',font=F(44,True),fill=WHITE); d.text((262,145),'Sell careers. Build proof.',font=F(28),fill=LIGHT)
 d.text((90,285),sc['kicker'],font=F(34,True),fill=ORANGE)
 y=340
 for line in textwrap.wrap(sc['title'],24 if thumb else 28):
  d.text((90,y),line,font=F(92 if thumb else 82,True),fill=WHITE); y+=102
 y+=25
 for b in sc['bullets']:
  d.ellipse([98,y+14,122,y+38],fill=ORANGE)
  for j,line in enumerate(textwrap.wrap(b,58)):
   d.text((150,y),line,font=F(42),fill=LIGHT); y+=54
  y+=18
 d.text((90,1005),f"Social Ads Foundations · {i+1:02d} / {len(scenes)}",font=F(28,True),fill=(150,180,225))
 d.rectangle([0,1062,1920,1080],fill=BLUE)
 return im
for i,sc in enumerate(scenes): slide(i,sc).save(f'{base}/scenes/scene-{i+1:02d}.png')
slide(0,scenes[0],True).save(base+'/thumbnail-lesson-1-1.png')
print('slides',len(scenes))
