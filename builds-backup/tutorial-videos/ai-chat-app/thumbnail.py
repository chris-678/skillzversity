#!/usr/bin/env python3
import sys
sys.path.insert(0, ".")
from PIL import Image, ImageDraw
from render import draw_phone, POLISHED, SEEDS, SUCCESS_TXT, font, FB, FR, FSB, tc, rr
from render import NAVY, BLUE, SKY, WHITE, GOLD

W, H = 1280, 720
img = Image.new("RGB", (W, H), NAVY); d = ImageDraw.Draw(img)
for i in range(40):
    y = int(H * i / 40); d.line((0, y, W, y), fill=(11 + i, 31 + i, 75 + i * 2))
rr(d, (60, 70, 430, 140), 14, fill=GOLD)
tc(d, (245, 105), "NO CODE", font(FB, 44), NAVY)
tc(d, (60, 230), "Build an", font(FB, 88), WHITE, "lm")
tc(d, (60, 330), "AI Chat App", font(FB, 100), SKY, "lm")
tc(d, (60, 440), "with FlutterFlow", font(FB, 64), WHITE, "lm")
tc(d, (60, 540), "Complete beginner tutorial", font(FR, 38), (191, 219, 254), "lm")
tc(d, (60, 640), "Skillzversity", font(FB, 40), GOLD, "lm")
st = dict(POLISHED, bubbles=SEEDS + [("ai", "Hi! Ask me anything — I can explain, write, and help you build.", "success")])
st.pop("empty_state", None)
draw_phone(d, 845, 30, 330, st)
img.save("thumbnail.png")
print("thumbnail saved")
