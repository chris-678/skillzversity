#!/usr/bin/env python3
"""Generate Skillzversity brand featured images (1200x630 WebP) for batch-2 posts."""
import json, os, textwrap
from PIL import Image, ImageDraw, ImageFont

BASE = os.path.expanduser("~/workspace/goals/skillzversity-custom-lms/files/seo-posts-batch2-2026-12-15")
IMG = os.path.join(BASE, "images")
os.makedirs(IMG, exist_ok=True)

NAVY = (10, 25, 60); BLUE = (22, 95, 210); ORANGE = (245, 140, 32); WHITE = (255, 255, 255); LIGHT = (190, 212, 245)

def font(size, bold=True):
    paths = ["/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf" if bold else "/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf",
             "/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf" if bold else "/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf"]
    for p in paths:
        if os.path.exists(p): return ImageFont.truetype(p, size)
    return ImageFont.load_default()

posts = ["b2-1-xlookup-vs-vlookup", "b2-2-sql-interview-questions", "b2-3-data-analyst-resume",
         "b2-4-python-for-data-analysis", "b2-5-chatgpt-for-excel"]
for slug in posts:
    with open(os.path.join(BASE, slug + ".json")) as f: meta = json.load(f)
    img = Image.new("RGB", (1200, 630), NAVY)
    d = ImageDraw.Draw(img)
    # gradient-ish diagonal accent
    for i in range(0, 1200, 4):
        c = tuple(int(NAVY[j] + (BLUE[j] - NAVY[j]) * (i / 1200) * 0.55) for j in range(3))
        d.line([(i, 0), (i - 300, 630)], fill=c, width=4)
    d.rectangle([0, 600, 1200, 630], fill=ORANGE)
    d.rectangle([70, 60, 150, 68], fill=ORANGE)
    d.text((70, 84), "SKILLZVERSITY", font=font(34), fill=WHITE)
    d.text((70, 128), meta.get("category", "Career Guides").upper(), font=font(24), fill=LIGHT)
    title = meta["title"]
    lines = textwrap.wrap(title, width=30)
    y = 210
    for ln in lines[:4]:
        d.text((70, y), ln, font=font(56), fill=WHITE); y += 68
    d.text((70, 545), "Learn the skills the future pays for.", font=font(26, bold=False), fill=LIGHT)
    out = os.path.join(IMG, slug + ".webp")
    img.save(out, "WEBP", quality=88)
    print(out, os.path.getsize(out))
