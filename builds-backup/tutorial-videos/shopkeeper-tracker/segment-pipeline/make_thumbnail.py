#!/usr/bin/env python3
"""Shopkeeper tutorial thumbnail: 1280x720, dashboard phone frame right,
"Build a Shop App in FlutterFlow — No Code" left, brand colours."""
from pathlib import Path
from PIL import Image, ImageDraw, ImageFont, ImageFilter

CAP = Path.home() / "workspace/tutorial-videos/shopkeeper-tracker/full-tutorial-capture"
OUT = Path.home() / "workspace/your_files/Shopkeeper-Thumbnail.png"
W, H = 1280, 720
NAVY, BLUE, ORANGE, WHITE, MUTED = (10,31,68), (11,61,255), (255,122,0), (255,255,255), (190,200,220)
FB = "/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf"
FR = "/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf"

img = Image.new("RGB", (W, H), NAVY)
d = ImageDraw.Draw(img)
# subtle blue glow panel behind phone
d.rounded_rectangle([800, 30, 1245, 690], 36, fill=(13, 42, 92))
# phone (dashboard hero)
ph = Image.open(CAP / "ch01-shot1.png").convert("RGB")
th = 640
tw = round(ph.width * th / ph.height)
ph = ph.resize((tw, th), Image.LANCZOS)
x, y = 1022 - tw // 2, (H - th) // 2
shadow = Image.new("RGB", (W, H), NAVY)
sd = ImageDraw.Draw(shadow)
sd.rounded_rectangle([x - 8, y + 12, x + tw + 8, y + th + 16], 40, fill=(3, 9, 24))
img = Image.blend(img, shadow.filter(ImageFilter.GaussianBlur(8)), 0.5)
img.paste(ph, (x, y))
d = ImageDraw.Draw(img)
d.rounded_rectangle([x - 3, y - 3, x + tw + 3, y + th + 3], 38, outline=BLUE, width=4)
# left text block
d.rectangle([0, 0, 16, H], fill=BLUE)
d.rectangle([56, 92, 156, 104], fill=ORANGE)
f1 = ImageFont.truetype(FB, 86)
f2 = ImageFont.truetype(FB, 58)
f3 = ImageFont.truetype(FB, 40)
f4 = ImageFont.truetype(FR, 30)
d.text((56, 126), "BUILD A", font=f1, fill=WHITE)
d.text((56, 222), "SHOP APP", font=f1, fill=WHITE)
d.text((56, 336), "in FlutterFlow", font=f2, fill=(140, 170, 255))
# NO CODE pill
pill = "NO CODE"
pw = d.textlength(pill, font=f3) + 56
d.rounded_rectangle([56, 440, 56 + pw, 512], 36, fill=ORANGE)
d.text((56 + 28, 456), pill, font=f3, fill=WHITE)
d.text((56, 548), "Sales • Stock • Profit • Credit book", font=f4, fill=MUTED)
d.text((56, 640), "SKILLZVERSITY", font=ImageFont.truetype(FB, 34), fill=(140, 170, 255))
img.save(OUT)
print(OUT, img.size)
