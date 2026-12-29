#!/usr/bin/env python3
"""Render 'How to Build a PivotTable in Excel' 60s tutorial frames -> ffmpeg pipe."""
import json, math, subprocess, sys
from PIL import Image, ImageDraw, ImageFont

W, H, FPS = 1920, 1080, 30
OUT = "video_silent.mp4"
NAVY = (13, 33, 64); BLUE = (30, 64, 175); SKY = (56, 132, 255)
GREEN = (33, 115, 70); GREEN_D = (27, 94, 58); ORANGE = (249, 115, 22)
WHITE = (255, 255, 255); INK = (23, 32, 48); GREY = (100, 116, 139)
LGREY = (226, 232, 240); BG = (241, 245, 249); GOLD = (245, 197, 66)

FB = "/usr/share/fonts/truetype/noto/NotoSans-Bold.ttf"
FR = "/usr/share/fonts/truetype/noto/NotoSans-Regular.ttf"
FSB = "/usr/share/fonts/truetype/noto/NotoSans-SemiBold.ttf"
def font(path, size): return ImageFont.truetype(path, size)

timings = json.load(open("beats/timings.json"))
INTRO = 2.0; GAP = 0.35
order = ["hook", "step1", "step2", "step3", "step4", "step5", "cta"]
starts = {}; t = INTRO
for name in order:
    starts[name] = t
    t += timings[name]["duration"] + GAP
VOICE_END = t - GAP
TOTAL = 60.0
print("voice end", VOICE_END, file=sys.stderr)

# caption cues: word-timed within each beat
cues = []
for name in order:
    text = timings[name]["text"]; dur = timings[name]["duration"]; start = starts[name]
    words = text.split()
    weights = [len(w) + 2 for w in words]; total_w = sum(weights)
    # group into caption lines of ~6 words
    lines = []
    for i in range(0, len(words), 6):
        lines.append(words[i:i+6])
    acc = 0.0
    for line in lines:
        wsum = sum(len(w) + 2 for w in line)
        d = dur * wsum / total_w
        cues.append((start + acc, start + acc + d, " ".join(line)))
        acc += d

def srt_time(s):
    ms = int(round(s * 1000)); h, ms = divmod(ms, 3600000); m, ms = divmod(ms, 60000); sec, ms = divmod(ms, 1000)
    return f"{h:02d}:{m:02d}:{sec:02d},{ms:03d}"
with open("captions.srt", "w") as f:
    for i, (a, b, txt) in enumerate(cues, 1):
        f.write(f"{i}\n{srt_time(a)} --> {srt_time(b)}\n{txt}\n\n")

def ease(x): return 1 - (1 - max(0.0, min(1.0, x))) ** 3
def lerp(a, b, x): return a + (b - a) * x
def rr(d, box, r, **kw): d.rounded_rectangle(box, radius=r, **kw)
def text_c(d, xy, s, fnt, fill, anchor="mm"): d.text(xy, s, font=fnt, fill=fill, anchor=anchor)

DATA = [
    ("North", "Laptops", 12400), ("South", "Phones", 9800), ("East", "Laptops", 15200),
    ("West", "Tablets", 7300), ("North", "Phones", 8600), ("East", "Tablets", 6900),
    ("South", "Laptops", 11100), ("West", "Phones", 5400), ("North", "Tablets", 6200),
    ("East", "Phones", 9200), ("South", "Tablets", 4800), ("West", "Laptops", 13500),
]
TOTALS = [("North", 27200), ("South", 25700), ("East", 31300), ("West", 26200)]
GRAND = sum(v for _, v in TOTALS)

def draw_excel(d, t, scene):
    """Excel window. scene: dict of animation states."""
    # window
    rr(d, (90, 60, 1830, 930), 18, fill=WHITE, outline=LGREY, width=2)
    # title bar
    rr(d, (90, 60, 1830, 124), 18, fill=GREEN)
    d.rectangle((90, 100, 1830, 124), fill=GREEN)
    text_c(d, (140, 92), "▦", font(FB, 34), WHITE, "lm")
    text_c(d, (185, 92), "Sales_2026.xlsx  —  Excel", font(FSB, 27), WHITE, "lm")
    # ribbon tabs
    tabs = ["File", "Home", "Insert", "Draw", "Page Layout", "Formulas", "Data", "Review", "View"]
    x = 130
    for tab in tabs:
        w = 30 + len(tab) * 15
        active = (tab == "Insert" and scene.get("ribbon_insert")) or (tab == "Home" and not scene.get("ribbon_insert"))
        if active:
            rr(d, (x - 8, 136, x + w, 178), 8, fill=(220, 240, 228))
            text_c(d, (x + w / 2 - 4, 157), tab, font(FB, 24), GREEN_D)
        else:
            text_c(d, (x + w / 2 - 4, 157), tab, font(FR, 24), INK)
        x += w + 26
    # ribbon body
    d.rectangle((90, 184, 1830, 262), fill=(248, 250, 252))
    d.line((90, 262, 1830, 262), fill=LGREY, width=2)
    if scene.get("ribbon_insert"):
        # PivotTable button
        bx, by = 150, 196
        hl = scene.get("pivot_btn_hl", 0)
        if hl:
            rr(d, (bx - 8, by - 8, bx + 210, by + 62), 12, outline=ORANGE, width=5)
        rr(d, (bx, by, bx + 194, by + 54), 10, fill=WHITE, outline=LGREY, width=2)
        # mini pivot icon
        for i in range(3):
            for j in range(3):
                d.rectangle((bx + 14 + j * 13, by + 12 + i * 13, bx + 25 + j * 13, by + 23 + i * 13),
                            fill=GREEN if (i == 0 or j == 0) else (180, 220, 195))
        text_c(d, (bx + 62, by + 27), "PivotTable", font(FSB, 24), INK, "lm")
        for i, lbl in enumerate(["Table", "Pictures", "Shapes", "Chart", "Text"]):
            xx = 390 + i * 150
            rr(d, (xx, by, xx + 130, by + 54), 10, fill=WHITE, outline=LGREY, width=2)
            text_c(d, (xx + 65, by + 27), lbl, font(FR, 22), GREY)
    else:
        for i, lbl in enumerate(["Paste", "Cut", "Copy", "Format", "Sort", "Filter"]):
            xx = 150 + i * 150
            rr(d, (xx, 196, xx + 130, 250), 10, fill=WHITE, outline=LGREY, width=2)
            text_c(d, (xx + 65, 223), lbl, font(FR, 22), GREY)
    # formula bar
    d.rectangle((90, 262, 1830, 300), fill=WHITE)
    text_c(d, (150, 281), "fx", font(FB, 22), GREY, "lm")
    d.line((90, 300, 1830, 300), fill=LGREY, width=2)

    gx, gy = 150, 330  # grid origin (data table top-left)
    colw = [70, 220, 220, 200]  # row header, Region, Product, Sales
    rowh = 42
    # column headers
    cols = ["", "A", "B", "C"]
    x = gx
    for i, c in enumerate(cols):
        d.rectangle((x, gy, x + colw[i], gy + 36), fill=(241, 245, 249), outline=LGREY)
        text_c(d, (x + colw[i] / 2, gy + 18), c, font(FSB, 20), GREY)
        x += colw[i]
    # header row
    y = gy + 36
    headers = ["Region", "Product", "Sales"]
    d.rectangle((gx, y, gx + colw[0], y + rowh), fill=(241, 245, 249), outline=LGREY)
    text_c(d, (gx + colw[0] / 2, y + rowh / 2), "1", font(FR, 20), GREY)
    x = gx + colw[0]
    for i, htxt in enumerate(headers):
        d.rectangle((x, y, x + colw[i + 1], y + rowh), fill=GREEN, outline=GREEN_D)
        text_c(d, (x + colw[i + 1] / 2, y + rowh / 2), htxt, font(FB, 24), WHITE)
        x += colw[i + 1]
    # data rows (hook: rows cascade in)
    reveal = scene.get("rows_reveal", 1.0)
    n_show = max(1, int(len(DATA) * reveal))
    for r in range(len(DATA)):
        y = gy + 36 + rowh * (r + 1)
        d.rectangle((gx, y, gx + colw[0], y + rowh), fill=(241, 245, 249), outline=LGREY)
        text_c(d, (gx + colw[0] / 2, y + rowh / 2), str(r + 2), font(FR, 20), GREY)
        if r >= n_show: continue
        x = gx + colw[0]
        vals = [DATA[r][0], DATA[r][1], f"{DATA[r][2]:,}"]
        for i, v in enumerate(vals):
            fill = (248, 250, 252) if r % 2 else WHITE
            d.rectangle((x, y, x + colw[i + 1], y + rowh), fill=fill, outline=LGREY)
            anchor = "rm" if i == 2 else "lm"
            tx = x + colw[i + 1] - 16 if i == 2 else x + 16
            text_c(d, (tx, y + rowh / 2), v, font(FR, 23), INK, anchor)
            x += colw[i + 1]
    table_w = sum(colw); table_h = 36 + rowh * (len(DATA) + 1)
    if scene.get("table_selected"):
        rr(d, (gx + colw[0] - 4, gy + 32, gx + table_w + 4, gy + table_h + 4), 6, outline=GREEN, width=5)
    if scene.get("cell_active"):
        cx = gx + colw[0] + 16; cy = gy + 36 + rowh * 3
        d.rectangle((cx - 8, cy, cx + colw[1] - 16, cy + rowh), outline=GREEN_D, width=4)

    # pivot area (right of data)
    px = gx + table_w + 90
    if scene.get("pivot_blank"):
        text_c(d, (px, gy + 18), "PivotTable", font(FB, 26), INK, "lm")
        rr(d, (px, gy + 44, px + 430, gy + 44 + 5 * 44), 8, fill=WHITE, outline=LGREY, width=2)
        for i in range(5):
            d.line((px, gy + 44 + i * 44, px + 430, gy + 44 + i * 44), fill=LGREY, width=1)
        d.line((px + 220, gy + 44, px + 220, gy + 44 + 5 * 44), fill=LGREY, width=1)
    if scene.get("pivot_rows") is not None:
        text_c(d, (px, gy + 18), "PivotTable", font(FB, 26), INK, "lm")
        # header
        d.rectangle((px, gy + 44, px + 220, gy + 88), fill=GREEN, outline=GREEN_D)
        text_c(d, (px + 110, gy + 66), "Region", font(FB, 23), WHITE)
        d.rectangle((px + 220, gy + 44, px + 430, gy + 88), fill=GREEN, outline=GREEN_D)
        text_c(d, (px + 325, gy + 66), "Sum of Sales", font(FB, 23), WHITE)
        n = scene["pivot_rows"]
        count_up = scene.get("count_up", 1.0)
        for i in range(min(n, 4)):
            y = gy + 88 + i * 44
            d.rectangle((px, y, px + 220, y + 44), fill=WHITE, outline=LGREY)
            text_c(d, (px + 16, y + 22), TOTALS[i][0], font(FSB, 23), INK, "lm")
            d.rectangle((px + 220, y, px + 430, y + 44), fill=WHITE, outline=LGREY)
            if scene.get("pivot_values"):
                val = int(TOTALS[i][1] * ease(count_up))
                text_c(d, (px + 414, y + 22), f"{val:,}", font(FR, 23), INK, "rm")
        if n >= 4 and scene.get("pivot_values"):
            y = gy + 88 + 4 * 44
            d.rectangle((px, y, px + 220, y + 44), fill=(220, 240, 228), outline=GREEN_D)
            text_c(d, (px + 16, y + 22), "Grand Total", font(FB, 23), GREEN_D, "lm")
            d.rectangle((px + 220, y, px + 430, y + 44), fill=(220, 240, 228), outline=GREEN_D)
            text_c(d, (px + 414, y + 22), f"{int(GRAND * ease(count_up)):,}", font(FB, 23), GREEN_D, "rm")

    # chart
    if scene.get("chart"):
        cx0, cy0 = px, gy + 372
        cw, chh = 430, 176
        text_c(d, (cx0, cy0 - 26), "Sales by Region", font(FB, 24), INK, "lm")
        d.line((cx0 + 10, cy0 + chh, cx0 + cw, cy0 + chh), fill=GREY, width=2)
        prog = ease(scene["chart"])
        maxv = max(v for _, v in TOTALS)
        for i, (reg, val) in enumerate(TOTALS):
            bh = (chh - 40) * (val / maxv) * prog
            bx = cx0 + 30 + i * 100
            d.rectangle((bx, cy0 + chh - bh, bx + 62, cy0 + chh), fill=SKY if i % 2 == 0 else BLUE)
            text_c(d, (bx + 31, cy0 + chh + 20), reg, font(FR, 19), INK)
            if prog > 0.6:
                text_c(d, (bx + 31, cy0 + chh - bh - 18), f"{val:,}", font(FSB, 18), INK)

    # field list panel
    if scene.get("fields"):
        fx, fy = 1460, 330
        rr(d, (fx, fy, fx + 330, fy + 520), 12, fill=WHITE, outline=LGREY, width=2)
        text_c(d, (fx + 24, fy + 34), "PivotTable Fields", font(FB, 24), INK, "lm")
        fields = ["Region", "Product", "Sales"]
        drag = scene.get("drag")  # (field, progress, target_y_offset)
        for i, f in enumerate(fields):
            y = fy + 70 + i * 56
            if drag and drag[0] == f and drag[1] > 0:
                continue
            rr(d, (fx + 20, y, fx + 310, y + 44), 8, fill=(241, 245, 249), outline=LGREY)
            text_c(d, (fx + 36, y + 22), f, font(FSB, 22), INK, "lm")
        zones = [("Rows", scene.get("rows_zone")), ("Values", scene.get("values_zone"))]
        for i, (zname, zval) in enumerate(zones):
            y = fy + 260 + i * 120
            rr(d, (fx + 20, y, fx + 310, y + 100), 8, fill=(248, 250, 252), outline=LGREY)
            text_c(d, (fx + 36, y + 24), zname, font(FB, 21), GREY, "lm")
            if zval:
                rr(d, (fx + 36, y + 44, fx + 294, y + 86), 8, fill=(220, 240, 228), outline=GREEN)
                text_c(d, (fx + 52, y + 65), zval, font(FSB, 21), GREEN_D, "lm")
        if drag and drag[1] > 0:
            f, p, zy = drag
            sx = fx + 20; sy = fy + 70 + fields.index(f) * 56
            ex = fx + 36; ey = fy + 260 + zy * 120 + 44
            cx = lerp(sx, ex, ease(p)); cy = lerp(sy, ey, ease(p))
            rr(d, (cx, cy, cx + 258, cy + 42), 8, fill=(220, 240, 228), outline=GREEN, width=3)
            text_c(d, (cx + 16, cy + 21), f, font(FSB, 21), GREEN_D, "lm")
            scene["cursor"] = (cx + 40, cy + 21)

    # dialog
    if scene.get("dialog"):
        dx, dy = 660, 380
        rr(d, (dx, dy, dx + 600, dy + 300), 14, fill=WHITE, outline=GREY, width=2)
        text_c(d, (dx + 30, dy + 40), "Create PivotTable", font(FB, 28), INK, "lm")
        text_c(d, (dx + 30, dy + 96), "Table/Range:  Sheet1!$A$1:$C$13", font(FR, 23), INK, "lm")
        text_c(d, (dx + 30, dy + 140), "Choose:  New Worksheet", font(FR, 23), INK, "lm")
        rr(d, (dx + 380, dy + 210, dx + 560, dy + 266), 10, fill=GREEN)
        text_c(d, (dx + 470, dy + 238), "OK", font(FB, 26), WHITE)
        if scene.get("dialog_ok_hl"):
            rr(d, (dx + 372, dy + 202, dx + 568, dy + 274), 12, outline=ORANGE, width=5)
            scene["cursor"] = (dx + 470, dy + 238)

    # cursor
    cur = scene.get("cursor")
    if cur:
        cx, cy = cur
        pulse = scene.get("click_pulse")
        if pulse is not None:
            r = 12 + 30 * pulse
            d.ellipse((cx - r, cy - r, cx + r, cy + r), outline=ORANGE, width=4)
        d.polygon([(cx, cy), (cx, cy + 34), (cx + 10, cy + 26), (cx + 17, cy + 38), (cx + 23, cy + 35), (cx + 16, cy + 23), (cx + 28, cy + 23)], fill=INK, outline=WHITE)

def step_label(d, n, txt, alpha=1.0):
    rr(d, (90, 950, 1830, 1030), 14, fill=NAVY)
    rr(d, (118, 968, 250, 1012), 10, fill=ORANGE)
    text_c(d, (184, 990), f"STEP {n}", font(FB, 26), WHITE)
    text_c(d, (280, 990), txt, font(FSB, 30), WHITE, "lm")

def caption_at(t):
    for a, b, txt in cues:
        if a <= t < b: return txt
    return None

def draw_caption(d, t):
    txt = caption_at(t)
    if not txt: return
    fnt = font(FB, 40)
    tw = d.textlength(txt, font=fnt)
    x0 = (W - tw) / 2 - 26; x1 = (W + tw) / 2 + 26
    rr(d, (x0, 880, x1, 946), 12, fill=(0, 0, 0))
    # semi-transparent feel via dark navy
    text_c(d, (W / 2, 913), txt, fnt, WHITE)

def scene_for(t):
    s = {}
    if t < starts["hook"]: return s
    if t < starts["step1"]:
        p = (t - starts["hook"]) / timings["hook"]["duration"]
        s["rows_reveal"] = min(1.0, p * 1.6)
        return s
    s["rows_reveal"] = 1.0
    if t < starts["step2"]:
        p = (t - starts["step1"]) / timings["step1"]["duration"]
        s["cell_active"] = p > 0.25
        s["table_selected"] = p > 0.55
        gx, gy = 150, 330
        cx = lerp(700, gx + 70 + 60, ease(min(1, p * 2)))
        cy = lerp(600, gy + 36 + 42 * 3 + 21, ease(min(1, p * 2)))
        s["cursor"] = (cx, cy)
        if 0.25 < p < 0.45: s["click_pulse"] = (p - 0.25) / 0.2
        return s
    s["table_selected"] = True
    if t < starts["step3"]:
        p = (t - starts["step2"]) / timings["step2"]["duration"]
        s["ribbon_insert"] = p > 0.2
        s["pivot_btn_hl"] = 0.3 < p < 0.55
        if p < 0.3:
            s["cursor"] = (lerp(220, 430, ease(p / 0.3)), 157)
        elif p < 0.55:
            s["cursor"] = (lerp(430, 247, ease((p - 0.3) / 0.25)), lerp(157, 223, ease((p - 0.3) / 0.25)))
            if p > 0.45: s["click_pulse"] = (p - 0.45) / 0.1
        else:
            s["dialog"] = True
            s["dialog_ok_hl"] = p > 0.7
            if p > 0.85: s["click_pulse"] = (p - 0.85) / 0.1
        return s
    s["ribbon_insert"] = True; s["pivot_blank"] = True; s["fields"] = True
    if t < starts["step4"]:
        p = (t - starts["step3"]) / timings["step3"]["duration"]
        if p < 0.6:
            s["drag"] = ("Region", max(0.0, (p - 0.15) / 0.45), 0)
        else:
            s["rows_zone"] = "Region"
            s["pivot_rows"] = int(1 + 4 * ease((p - 0.6) / 0.35))
            s["pivot_blank"] = False
        return s
    s["rows_zone"] = "Region"; s["pivot_rows"] = 4; s["pivot_blank"] = False
    if t < starts["step5"]:
        p = (t - starts["step4"]) / timings["step4"]["duration"]
        if p < 0.55:
            s["drag"] = ("Sales", max(0.0, (p - 0.12) / 0.43), 1)
        else:
            s["values_zone"] = "Sum of Sales"
            s["pivot_values"] = True
            s["count_up"] = (p - 0.55) / 0.4
        return s
    s["values_zone"] = "Sum of Sales"; s["pivot_values"] = True; s["count_up"] = 1.0
    if t < starts["cta"]:
        p = (t - starts["step5"]) / timings["step5"]["duration"]
        s["chart"] = max(0.0, (p - 0.2) / 0.6)
        s["cursor"] = (lerp(600, 1050, ease(min(1, p * 2.5))), lerp(250, 420, ease(min(1, p * 2.5))))
        return s
    s["chart"] = 1.0
    return s

STEP_LABELS = {
    "step1": (1, "Click any cell in your data"),
    "step2": (2, "Insert, then PivotTable, then OK"),
    "step3": (3, "Drag Region into Rows"),
    "step4": (4, "Drag Sales into Values"),
    "step5": (5, "Add a chart — one click"),
}

def render_frame(t):
    img = Image.new("RGB", (W, H), BG)
    d = ImageDraw.Draw(img)
    if t < INTRO:
        # intro card
        d.rectangle((0, 0, W, H), fill=NAVY)
        a = ease(t / 0.8)
        text_c(d, (W / 2, 380), "SKILLZVERSITY", font(FB, 54), GOLD)
        text_c(d, (W / 2, 520), "How to Build a PivotTable", font(FB, 92), WHITE)
        text_c(d, (W / 2, 620), "in Excel — in 60 seconds", font(FSB, 48), (191, 219, 254))
        rr(d, (W / 2 - 160, 700, W / 2 + 160, 716), 8, fill=ORANGE)
        return img
    if t >= VOICE_END + 1.2:
        # outro
        p = ease((t - (VOICE_END + 1.2)) / 0.8)
        d.rectangle((0, 0, W, H), fill=NAVY)
        text_c(d, (W / 2, 330), "SKILLZVERSITY", font(FB, 54), GOLD)
        text_c(d, (W / 2, 470), "Learn the skills the future pays for.", font(FB, 64), WHITE)
        text_c(d, (W / 2, 580), "Data Analysis with Microsoft Excel", font(FSB, 44), (191, 219, 254))
        text_c(d, (W / 2, 660), "skillzversity.com  ·  Link in description", font(FR, 38), WHITE)
        text_c(d, (W / 2, 740), "Ask Atlas in our Telegram for the exact lesson", font(FR, 34), (191, 219, 254))
        return img
    scene = scene_for(t)
    draw_excel(d, t, scene)
    # hook counter
    if starts["hook"] <= t < starts["step1"]:
        p = (t - starts["hook"]) / timings["hook"]["duration"]
        n = int(10000 * ease(min(1, p * 1.4)))
        rr(d, (1250, 120, 1780, 240), 16, fill=NAVY)
        text_c(d, (1515, 162), f"{n:,} rows", font(FB, 52), WHITE)
        text_c(d, (1515, 212), "Totals by region?", font(FSB, 28), GOLD)
    # step labels
    for name, (n, txt) in STEP_LABELS.items():
        if starts[name] <= t < starts[name] + timings[name]["duration"] + GAP:
            step_label(d, n, txt)
    if t >= starts["cta"]:
        rr(d, (90, 950, 1830, 1030), 14, fill=GREEN_D)
        text_c(d, (W / 2, 990), "Done — 10,000 rows summarized in under a minute", font(FB, 34), WHITE)
    draw_caption(d, t)
    return img

proc = subprocess.Popen(
    ["ffmpeg", "-y", "-f", "rawvideo", "-pix_fmt", "rgb24", "-s", f"{W}x{H}", "-r", str(FPS),
     "-i", "-", "-an", "-c:v", "libx264", "-pix_fmt", "yuv420p", "-crf", "18", "-preset", "medium", OUT],
    stdin=subprocess.PIPE, stderr=subprocess.DEVNULL)
n_frames = int(TOTAL * FPS)
for i in range(n_frames):
    frame = render_frame(i / FPS)
    proc.stdin.write(frame.tobytes())
    if i % 300 == 0: print(f"frame {i}/{n_frames}", file=sys.stderr)
proc.stdin.close(); proc.wait()
print("done", proc.returncode, file=sys.stderr)
