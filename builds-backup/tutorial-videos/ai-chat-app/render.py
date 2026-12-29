#!/usr/bin/env python3
"""Render 'Build an AI Chat App with FlutterFlow' tutorial frames -> ffmpeg pipe.
Faithful stylized FlutterFlow UI per capture-log.md. No personal data anywhere."""
import json, math, subprocess, sys
from PIL import Image, ImageDraw, ImageFont

W, H, FPS = 1920, 1080, 30
NAVY = (11, 31, 75); BLUE = (37, 99, 235); SKY = (56, 132, 255)
FF_PURPLE = (75, 57, 239); ORANGE = (249, 115, 22); GOLD = (245, 197, 66)
WHITE = (255, 255, 255); INK = (23, 32, 48); GREY = (100, 116, 139)
LGREY = (226, 232, 240); BG = (245, 247, 250); GREEN = (22, 163, 74); RED = (220, 38, 38)
# FlutterFlow dark chrome
CHROME = (31, 36, 48); PANEL = (35, 39, 51); PANEL2 = (42, 47, 62)
CANVAS = (43, 48, 61); PTEXT = (226, 232, 240); PMUT = (148, 163, 184); PLINE = (71, 85, 105)

FB = "/usr/share/fonts/truetype/noto/NotoSans-Bold.ttf"
FR = "/usr/share/fonts/truetype/noto/NotoSans-Regular.ttf"
FSB = "/usr/share/fonts/truetype/noto/NotoSans-SemiBold.ttf"
FM = "/usr/share/fonts/truetype/dejavu/DejaVuSansMono.ttf"
def font(p, s): return ImageFont.truetype(p, s)
def ease(x): return 1 - (1 - max(0.0, min(1.0, x))) ** 3
def lerp(a, b, x): return a + (b - a) * x
def rr(d, box, r, **kw): d.rounded_rectangle(box, radius=r, **kw)
def tc(d, xy, s, fnt, fill, anchor="mm"): d.text(xy, s, font=fnt, fill=fill, anchor=anchor)

timings = json.load(open("beats/timings.json"))
TOTAL = timings["total"]
timeline = timings["timeline"]
print("TOTAL", TOTAL, file=sys.stderr)

# captions: word-timed per para
cues = []
for it in timeline:
    if it["kind"] != "para": continue
    words = it["text"].split(); dur = it["duration"]; start = it["start"]
    lines = [words[i:i+7] for i in range(0, len(words), 7)]
    tw = sum(len(w) + 2 for w in words); acc = 0.0
    for line in lines:
        d = dur * sum(len(w) + 2 for w in line) / tw
        cues.append((start + acc, start + acc + d, " ".join(line))); acc += d

def srt_time(s):
    ms = int(round(s * 1000)); h, ms = divmod(ms, 3600000); m, ms = divmod(ms, 60000); sec, ms = divmod(ms, 1000)
    return f"{h:02d}:{m:02d}:{sec:02d},{ms:03d}"
with open("captions.srt", "w") as f:
    for i, (a, b, txt) in enumerate(cues, 1):
        f.write(f"{i}\n{srt_time(a)} --> {srt_time(b)}\n{txt}\n\n")

def wrap(d, text, fnt, maxw):
    words = text.split(); lines = []; cur = ""
    for w in words:
        t = (cur + " " + w).strip()
        if d.textlength(t, font=fnt) <= maxw: cur = t
        else:
            if cur: lines.append(cur)
            cur = w
    if cur: lines.append(cur)
    return lines

# ---------- phone ----------
def draw_phone(d, x, y, w, state):
    """state keys: title, subtitle, appbar_navy, bubbles(list of (side,text,style)), input(hint,rounded),
       empty_state, typing, labels, squished, placeholders, horizontal, testmode, typing_text"""
    h = int(w * 2.05)
    rr(d, (x, y, x + w, y + h), 46, fill=(10, 12, 18))
    rr(d, (x + 8, y + 8, x + w - 8, y + h - 8), 40, fill=BG if state.get("polished") else WHITE)
    # notch
    rr(d, (x + w/2 - 55, y + 18, x + w/2 + 55, y + 44), 13, fill=(10, 12, 18))
    ab_h = 118 if state.get("subtitle") else 92
    ab = NAVY if state.get("appbar_navy") else FF_PURPLE
    if state.get("blank"):
        ab = (203, 213, 225)
    d.rounded_rectangle((x + 8, y + 8, x + w - 8, y + 8 + ab_h), radius=40, fill=ab)
    d.rectangle((x + 8, y + 60, x + w - 8, y + 8 + ab_h), fill=ab)
    tc(d, (x + 34, y + 8 + ab_h/2 - (14 if state.get("subtitle") else 0)), state.get("title", "Page Title"),
       font(FB, 30), WHITE if not state.get("blank") else INK, "lm")
    if state.get("subtitle"):
        tc(d, (x + 34, y + 8 + ab_h/2 + 24), state["subtitle"], font(FR, 19), (191, 219, 254), "lm")
    if state.get("blank"):
        tc(d, (x + w/2, y + h/2), "Drag Widgets Into Column", font(FR, 22), GREY)
        return (x, y, w, h)
    cy = y + 8 + ab_h + 22
    if state.get("empty_state") and len(state.get("bubbles", [])) <= 3:
        for i, l in enumerate(wrap(d, state["empty_state"], font(FR, 17), w - 56)):
            tc(d, (x + w/2, cy + 10 + i * 22), l, font(FR, 17), GREY)
        cy += 30 + 22 * len(wrap(d, state["empty_state"], font(FR, 17), w - 56))
    if state.get("skeleton"):
        rr(d, (x + 24, cy, x + w - 24, y + h - 150), 14, outline=LGREY, width=2)
        tc(d, (x + w/2, (cy + y + h - 150)/2), "ListView", font(FSB, 22), GREY)
        rr(d, (x + 24, y + h - 132, x + w - 24, y + h - 60), 12, outline=LGREY, width=2)
        tc(d, (x + w/2, y + h - 96), "Row", font(FSB, 20), GREY)
        return (x, y, w, h)
    bubbles = state.get("bubbles", [])
    # simulate scroll: if bubbles overflow the area above the input, shift up
    _fnt = font(FR, 21); _tot = 0
    for (_side, _text, _style) in bubbles:
        _lines = wrap(d, _text, _fnt, 222)
        _tot += 24 + len(_lines) * 27 + 16 + (24 if state.get("labels") else 0)
    _avail = (y + h - 116) - cy
    _scrolled = _tot > _avail
    if _scrolled: cy = max(cy - (_tot - _avail), y + 8 + ab_h - 60)
    if state.get("horizontal"):
        bx = x + 24
        for i in range(3):
            bw = 118
            rr(d, (bx, cy, bx + bw, cy + 52), 16, fill=BLUE)
            tc(d, (bx + bw/2, cy + 26), "[message item]", font(FR, 15), WHITE)
            bx += bw + 10
        cy += 80
    for (side, text, style) in bubbles:
        fnt = font(FR, 21)
        maxw = 250
        lines = wrap(d, text, fnt, maxw - 28)
        bh = 24 + len(lines) * 27
        bw = min(maxw, max(d.textlength(l, font=fnt) for l in lines) + 30)
        if style == "squished": bw = max(d.textlength(l, font=fnt) for l in lines) + 10
        if side == "user":
            bx = x + w - 24 - bw
            fill = BLUE if state.get("polished") else FF_PURPLE
            tcol = WHITE; outl = None
        elif style == "placeholder":
            bx = x + w - 24 - bw; fill = (147, 164, 250); tcol = WHITE; outl = None
        elif style == "fail":
            bx = x + 24; fill = (254, 242, 242); tcol = (153, 27, 27); outl = (252, 165, 165)
        elif style == "success":
            bx = x + 24; fill = (240, 253, 244); tcol = INK; outl = GREEN
        else:
            bx = x + 24
            fill = WHITE if state.get("polished") else (224, 224, 224)
            tcol = INK; outl = (224, 227, 231) if state.get("polished") else None
        if state.get("labels"):
            lab = "You" if side == "user" else "AI"
            tc(d, (bx + (bw if side == "user" else 0), cy + 8), lab, font(FSB, 16), GREY,
               "rm" if side == "user" else "lm")
            cy += 24
        rr(d, (bx, cy, bx + bw, cy + bh), 18, fill=fill, outline=outl, width=2 if outl else 1)
        pad = 3 if style == "squished" else 15
        for i, l in enumerate(lines):
            tc(d, (bx + pad, cy + 14 + i * 27), l, fnt, tcol, "lm")
        cy += bh + 16
    if state.get("typing"):
        tw = 190
        rr(d, (x + 24, cy, x + 24 + tw, cy + 46), 18, fill=WHITE, outline=(224, 227, 231), width=2)
        tc(d, (x + 40, cy + 23), "AI is typing...", font(FR, 19), GREY, "lm")
        cy += 62
    if _scrolled:
        # cover bubbles that slid under the AppBar (simulates list clipping)
        d.rectangle((x + 8, y + 8, x + w - 8, y + 8 + ab_h), fill=ab)
        d.rounded_rectangle((x + 8, y + 8, x + w - 8, y + 8 + ab_h), radius=40, fill=ab)
        d.rectangle((x + 8, y + 60, x + w - 8, y + 8 + ab_h), fill=ab)
        rr(d, (x + w/2 - 55, y + 18, x + w/2 + 55, y + 44), 13, fill=(10, 12, 18))
        tc(d, (x + 34, y + 8 + ab_h/2 - (14 if state.get("subtitle") else 0)), state.get("title", "Page Title"),
           font(FB, 30), WHITE, "lm")
        if state.get("subtitle"):
            tc(d, (x + 34, y + 8 + ab_h/2 + 24), state["subtitle"], font(FR, 19), (191, 219, 254), "lm")
    # input
    iy = y + h - 96
    if state.get("rounded_input"):
        rr(d, (x + 18, iy - 8, x + w - 18, iy + 62), 24, fill=WHITE, outline=LGREY, width=2)
        tc(d, (x + 38, iy + 27), state.get("typing_text") or state.get("hint", "Type a message..."),
           font(FR, 20), INK if state.get("typing_text") else GREY, "lm")
        draw_mic(d, x + w - 118, iy + 27)
        d.ellipse((x + w - 82, iy + 2, x + w - 32, iy + 52), fill=BLUE)
        draw_plane(d, x + w - 57, iy + 27)
    elif state.get("input"):
        rr(d, (x + 20, iy, x + w - 96, iy + 56), 10, fill=WHITE, outline=LGREY, width=2)
        tc(d, (x + 34, iy + 28), state.get("typing_text") or state.get("hint", "Ask anything..."),
           font(FR, 20), INK if state.get("typing_text") else GREY, "lm")
        rr(d, (x + w - 84, iy + 4, x + w - 24, iy + 52), 10, fill=FF_PURPLE)
        draw_plane(d, x + w - 54, iy + 28)
    return (x, y, w, h)

POLISHED = {"polished": True, "appbar_navy": True, "title": "AI Chat", "subtitle": "Powered by Skillzversity",
            "labels": True, "rounded_input": True, "empty_state": "Ask me anything — try: What can you help me with?"}
SEEDS = [("ai", "Hi! I am your AI assistant. Ask me anything.", "ai"),
         ("user", "Hello! What can you help me with?", "user")]
FAIL_TXT = "Hmm, I couldn't reach the AI. Check your API key and try again."
SUCCESS_TXT = "FlutterFlow is a visual builder that lets you create real apps without writing code. You drag, drop, and connect — just like you did here!"

# ---------- builder chrome ----------
def draw_builder(d, phone_state, tree=None, props=None, highlight=None, dialog=None, top_tab="UI Builder"):
    rr(d, (60, 46, 1860, 1010), 16, fill=CANVAS, outline=PLINE, width=2)
    # top bar
    rr(d, (60, 46, 1860, 106), 16, fill=CHROME); d.rectangle((60, 90, 1860, 106), fill=CHROME)
    d.polygon([(96, 64), (108, 76), (96, 88), (84, 76)], fill=FF_PURPLE)
    tc(d, (126, 76), "AI Chat App - Skillzversity Tutorial", font(FSB, 23), PTEXT, "lm")
    for i, tname in enumerate(["UI Builder", "API Calls", "Test Mode"]):
        bx = 760 + i * 170
        act = (tname == top_tab)
        if act: rr(d, (bx, 58, bx + 150, 94), 9, fill=PANEL2)
        tc(d, (bx + 75, 76), tname, font(FSB if act else FR, 20), WHITE if act else PMUT)
    rr(d, (1690, 58, 1826, 94), 9, fill=FF_PURPLE); d.polygon([(1712, 66), (1712, 86), (1728, 76)], fill=WHITE); tc(d, (1766, 76), "Test", font(FSB, 20), WHITE)
    # left rail
    d.rectangle((60, 106, 118, 1010), fill=CHROME)
    for i, ic in enumerate(["▦", "☰", "⚙", "◈", "☁"]):
        tc(d, (89, 150 + i * 64), ic, font(FB, 24), SKY if i == 1 else PMUT)
    # widget tree
    d.rectangle((118, 106, 440, 1010), fill=PANEL)
    tc(d, (142, 138), "Widget Tree", font(FSB, 22), PTEXT, "lm")
    d.line((118, 162, 440, 162), fill=PLINE, width=2)
    tree = tree or [("HomePage", 0, False), ("Column", 1, False), ("AppBar", 2, False), ("Text  “AI Chat”", 3, False)]
    ty = 186
    for (label, depth, sel) in tree:
        if sel: rr(d, (128, ty - 20, 430, ty + 20), 8, fill=FF_PURPLE)
        tc(d, (146 + depth * 22, ty), ("> " if depth < 3 else "- ") + label, font(FR, 18), WHITE if sel else PTEXT, "lm")
        ty += 42
    # canvas
    d.rectangle((440, 106, 1380, 1010), fill=CANVAS)
    draw_phone(d, 720, 150, 380, phone_state)
    tc(d, (910, 962), "HomePage", font(FR, 19), PMUT)
    # properties
    d.rectangle((1380, 106, 1860, 1010), fill=PANEL)
    tc(d, (1404, 138), "Properties", font(FSB, 22), PTEXT, "lm")
    d.line((1380, 162, 1860, 162), fill=PLINE, width=2)
    props = props or [("Text", "AI Chat")]
    py = 196
    for item in props:
        if item[0] == "_head":
            tc(d, (1404, py), item[1], font(FSB, 20), SKY, "lm"); py += 40; continue
        if item[0] == "_btn":
            rr(d, (1404, py - 6, 1836, py + 40), 9, fill=FF_PURPLE)
            tc(d, (1620, py + 17), item[1], font(FSB, 20), WHITE); py += 62; continue
        if item[0] == "_check":
            rr(d, (1404, py - 4, 1836, py + 38), 8, fill=PANEL2)
            draw_check(d, 1424, py + 6, item[2]); tc(d, (1458, py + 17), item[1], font(FR, 19), PTEXT, "lm"); py += 56; continue
        tc(d, (1404, py), item[0], font(FR, 18), PMUT, "lm"); py += 30
        rr(d, (1404, py - 4, 1836, py + 38), 8, fill=PANEL2, outline=PLINE, width=1)
        tc(d, (1420, py + 17), str(item[1])[:44], font(FR, 19), PTEXT, "lm"); py += 58
    if highlight:
        (hx1, hy1, hx2, hy2) = highlight
        rr(d, (hx1 - 8, hy1 - 8, hx2 + 8, hy2 + 8), 14, outline=ORANGE, width=5)
    if dialog:
        dialog(d)

def dlg_box(d, title, w=760, h=520):
    x1, y1 = 960 - w//2, 540 - h//2
    rr(d, (x1, y1, x1 + w, y1 + h), 18, fill=PANEL, outline=PLINE, width=2)
    tc(d, (x1 + 36, y1 + 44), title, font(FB, 28), WHITE, "lm")
    d.line((x1, y1 + 78, x1 + w, y1 + 78), fill=PLINE, width=2)
    return x1, y1, w, h

def field(d, x, y, w, label, value, mono=False, hl=False):
    tc(d, (x, y), label, font(FR, 18), PMUT, "lm")
    rr(d, (x, y + 14, x + w, y + 60), 9, fill=PANEL2, outline=ORANGE if hl else PLINE, width=3 if hl else 1)
    tc(d, (x + 16, y + 37), value, font(FM if mono else FR, 19), PTEXT, "lm")
    return y + 84

def draw_plane(d, cx, cy, s=11, color=WHITE):
    d.polygon([(cx - s, cy + s * 0.7), (cx + s, cy - s * 0.8), (cx - s * 0.25, cy + s * 0.15), (cx + s * 0.35, cy + s * 0.9)], fill=color)

def draw_mic(d, cx, cy, color=GREY):
    rr(d, (cx - 6, cy - 14, cx + 6, cy + 6), 6, fill=color)
    d.arc((cx - 12, cy - 8, cx + 12, cy + 14), start=0, end=180, fill=color, width=3)
    d.line((cx, cy + 14, cx, cy + 20), fill=color, width=3)

def draw_check(d, x, y, checked=True):
    rr(d, (x, y, x + 22, y + 22), 5, fill=FF_PURPLE if checked else PANEL2, outline=PLINE, width=1)
    if checked:
        d.line([(x + 5, y + 12), (x + 10, y + 17), (x + 18, y + 6)], fill=WHITE, width=3)

def chip_btn(d, x, y, label, primary=True, w=None):
    w = w or (40 + len(label) * 13)
    rr(d, (x, y, x + w, y + 48), 10, fill=FF_PURPLE if primary else PANEL2, outline=PLINE if not primary else None, width=1)
    tc(d, (x + w/2, y + 24), label, font(FSB, 20), WHITE if primary else PTEXT)
    return w

# ---------- scenes ----------
def phone(state): return state

def sc_intro_phone(t):
    img = Image.new("RGB", (W, H), NAVY); d = ImageDraw.Draw(img)
    for i in range(40):
        y = int(H * i / 40); d.line((0, y, W, y), fill=(11 + i, 31 + i, 75 + i * 2))
    st = dict(POLISHED); st["bubbles"] = SEEDS + [("user", "Hello AI!", "user"), ("ai", "Hi! Ask me anything — I can explain, write, and help you build.", "success")]
    draw_phone(d, 1230, 110, 400, st)
    tc(d, (150, 300), "Build an AI Chat App", font(FB, 84), WHITE, "lm")
    tc(d, (150, 392), "with FlutterFlow — No Code", font(FB, 60), SKY, "lm")
    tc(d, (150, 490), "A complete beginner tutorial", font(FR, 36), (191, 219, 254), "lm")
    tc(d, (150, 560), "Zero code  •  Step by step  •  Free tools", font(FSB, 30), GOLD, "lm")
    tc(d, (150, 660), "Skillzversity", font(FB, 40), WHITE, "lm")
    return img

def sc_dashboard(t, menu=False, hl_create=False):
    img = Image.new("RGB", (W, H), (18, 22, 32)); d = ImageDraw.Draw(img)
    rr(d, (60, 46, 1860, 1010), 16, fill=PANEL, outline=PLINE, width=2)
    tc(d, (120, 110), "FlutterFlow", font(FB, 34), WHITE, "lm")
    tc(d, (120, 180), "Your projects", font(FSB, 26), PTEXT, "lm")
    rr(d, (1500, 150, 1800, 212), 12, fill=FF_PURPLE); tc(d, (1650, 181), "+ New Project", font(FSB, 24), WHITE)
    if hl_create: rr(d, (1492, 142, 1808, 220), 14, outline=ORANGE, width=5)
    for i in range(3):
        x = 120 + i * 400
        rr(d, (x, 280, x + 360, 520), 14, fill=PANEL2, outline=PLINE, width=1)
        tc(d, (x + 180, 400), "Project", font(FR, 24), PMUT)
    if menu:
        rr(d, (1330, 230, 1800, 400), 12, fill=(28, 33, 45), outline=PLINE, width=2)
        rr(d, (1350, 252, 1780, 312), 9, fill=FF_PURPLE)
        tc(d, (1374, 282), "Create blank project", font(FSB, 23), WHITE, "lm")
        tc(d, (1374, 352), "Create from template", font(FR, 22), PTEXT, "lm")
    return img

def sc_name_dialog(t, typed="AI Chat App - Skillzversity Tutorial", error=False):
    img = sc_dashboard(t); d = ImageDraw.Draw(img)
    d.rectangle((0, 0, W, H), fill=(0, 0, 0))
    img2 = sc_dashboard(t); img = Image.blend(img2, Image.new("RGB", (W, H), (0, 0, 0)), 0.45)
    d = ImageDraw.Draw(img)
    x1, y1, w, h = dlg_box(d, "Name your project", 820, 420)
    field(d, x1 + 40, y1 + 130, w - 80, "Project name", typed, hl=True)
    if error:
        tc(d, (x1 + 40, y1 + 240), "Project names can only contain letters, numbers or hyphens", font(FR, 20), RED, "lm")
    chip_btn(d, x1 + w - 240, y1 + h - 90, "Create Project")
    return img

def tree_for(stage):
    base = [("HomePage", 0, False), ("Column", 1, False), ("AppBar", 2, False), ("Text  “AI Chat”", 3, False)]
    if stage == "blank": return [("HomePage", 0, False), ("Column", 1, True)]
    if stage == "title": return [("HomePage", 0, False), ("Column", 1, False), ("AppBar", 2, False), ("Text  “AI Chat”", 3, True)]
    if stage == "skeleton": return base + [("ListView", 2, True), ("Row", 2, False)]
    if stage == "input": return base + [("ListView", 2, False), ("Row", 2, False), ("TextField  messageInput", 3, False), ("IconButton  sendButton", 3, True)]
    if stage == "aibubble": return base + [("ListView", 2, False), ("Row", 2, False), ("Container", 3, True), ("Text", 4, False), ("Row (input)", 2, False)]
    if stage == "bubbles": return base + [("ListView", 2, False), ("Row  AI", 2, False), ("Row  user", 2, True), ("Container", 3, False), ("Text", 4, False)]
    if stage == "dynamic": return base + [("ListView", 2, False), ("Column  (dynamic)", 2, True), ("Row", 3, False), ("Container", 4, False), ("Text  message item", 4, False)]
    if stage == "typed": return base + [("ListView", 2, False), ("Column  (chatMessages)", 2, True), ("userRow", 3, False), ("aiRow", 3, False)]
    if stage == "flow": return base + [("ListView", 2, False), ("Column  (chatMessages)", 2, False), ("Row (input)", 2, False), ("IconButton  sendButton", 3, True)]
    return base

def builder_scene(phone_state, stage="title", props=None, highlight=None, dialog=None, tab="UI Builder"):
    def f(t):
        img = Image.new("RGB", (W, H), (18, 22, 32)); d = ImageDraw.Draw(img)
        draw_builder(d, phone_state, tree=tree_for(stage), props=props, highlight=highlight, dialog=dialog, top_tab=tab)
        return img
    return f

def dlg_insert(section, pick):
    def dlg(d):
        x1, y1, w, h = dlg_box(d, "Insert Widget", 820, 560)
        tc(d, (x1 + 36, y1 + 116), section, font(FSB, 20), SKY, "lm")
        tiles = {"LAYOUT ELEMENTS": ["Column", "Row", "ListView", "Container", "Stack", "Wrap"],
                 "FORM ELEMENTS": ["TextField", "IconButton", "Button", "Checkbox", "Switch", "Slider"],
                 "BASE ELEMENTS": ["Text", "Icon", "Image", "Divider", "Spacer", "Card"]}[section]
        for i, name in enumerate(tiles):
            tx = x1 + 36 + (i % 3) * 252; ty = y1 + 150 + (i // 3) * 130
            sel = (name == pick)
            rr(d, (tx, ty, tx + 232, ty + 110), 12, fill=FF_PURPLE if sel else PANEL2, outline=ORANGE if sel else PLINE, width=4 if sel else 1)
            tc(d, (tx + 116, ty + 55), name, font(FSB, 22), WHITE if sel else PTEXT)
        tc(d, (x1 + 36, y1 + h - 44), "Click a widget to add it to the selected parent", font(FR, 18), PMUT, "lm")
    return dlg

def dlg_state(saved=False, form=False):
    def dlg(d):
        x1, y1, w, h = dlg_box(d, "State Management", 820, 560)
        tc(d, (x1 + 36, y1 + 116), "Local Page State Variables", font(FSB, 22), SKY, "lm")
        if saved:
            rr(d, (x1 + 36, y1 + 150, x1 + w - 36, y1 + 216), 10, fill=PANEL2)
            tc(d, (x1 + 60, y1 + 183), "messages    List < String >", font(FM, 22), WHITE, "lm")
            tc(d, (x1 + w - 60, y1 + 183), "saved", font(FSB, 20), GREEN, "rm")
        if form:
            field(d, x1 + 36, y1 + 150, 360, "Field Name", "messages", hl=True)
            field(d, x1 + 430, y1 + 150, 320, "Type", "String")
            rr(d, (x1 + 36, y1 + 300, x1 + 420, y1 + 348), 8, fill=PANEL2)
            draw_check(d, x1 + 56, y1 + 313, True); tc(d, (x1 + 90, y1 + 324), "Is List", font(FR, 21), PTEXT, "lm")
            chip_btn(d, x1 + w - 220, y1 + h - 90, "Confirm")
            rr(d, (x1 + w - 228, y1 + h - 98, x1 + w - 30, y1 + h - 34), 12, outline=ORANGE, width=4)
        elif not saved:
            tc(d, (x1 + 36, y1 + 180), "No fields added yet", font(FR, 21), PMUT, "lm")
        chip_btn(d, x1 + 36, y1 + h - 90, "+ Add Field", primary=False)
    return dlg

def dlg_dynamic(column_fix=False):
    def dlg(d):
        x1, y1, w, h = dlg_box(d, "Generate Dynamic Children", 820, 520)
        field(d, x1 + 36, y1 + 120, 360, "Variable Name", "message", hl=True)
        field(d, x1 + 430, y1 + 120, 320, "Value — Page State", "messages")
        tc(d, (x1 + 36, y1 + 270), "One child is created for every item in the list.", font(FR, 20), PTEXT, "lm")
        if column_fix:
            rr(d, (x1 + 36, y1 + 310, x1 + w - 36, y1 + 384), 10, fill=(69, 26, 3), outline=ORANGE, width=2)
            tc(d, (x1 + 56, y1 + 347), "Generate on a Column -> bubbles stack downward", font(FSB, 20), GOLD, "lm")
        chip_btn(d, x1 + w - 220, y1 + h - 90, "Confirm")
    return dlg

def dlg_setvar():
    def dlg(d):
        x1, y1, w, h = dlg_box(d, "Set from Variable", 760, 460)
        tc(d, (x1 + 36, y1 + 120), "Bind this Text to:", font(FR, 21), PTEXT, "lm")
        rr(d, (x1 + 36, y1 + 160, x1 + w - 36, y1 + 226), 10, fill=FF_PURPLE)
        tc(d, (x1 + 60, y1 + 193), "message item", font(FM, 23), WHITE, "lm")
        tc(d, (x1 + 36, y1 + 270), "Whatever this message says, show it here.", font(FR, 20), PMUT, "lm")
        chip_btn(d, x1 + w - 220, y1 + h - 90, "Confirm")
    return dlg

def dlg_flow(step_hi=None, full=False):
    def dlg(d):
        x1, y1, w, h = dlg_box(d, "Action Flow Editor — sendButton · On Tap", 980, 640)
        steps = ["1  Add ChatMessage (messageInput, isUser = true)",
                 "2  Clear Text Fields — messageInput",
                 "3  Update Page State — isTyping = true",
                 "4  Call AskAI  (userMessage = sent text)",
                 "5  Succeeded?  TRUE -> add ChatMessage(aiReply, false)",
                 "6  Succeeded?  FALSE -> add friendly error message",
                 "7  Update Page State — isTyping = false"]
        sy = y1 + 110
        for i, s in enumerate(steps):
            hi = (step_hi == i + 1) or (full and step_hi is None)
            rr(d, (x1 + 36, sy, x1 + w - 36, sy + 56), 10, fill=FF_PURPLE if hi else PANEL2,
               outline=ORANGE if step_hi == i + 1 else PLINE, width=3 if step_hi == i + 1 else 1)
            tc(d, (x1 + 60, sy + 28), s, font(FR, 20), WHITE if hi else PTEXT, "lm")
            if i < len(steps) - 1:
                tc(d, (x1 + 70, sy + 66), "v", font(FB, 20), SKY, "lm")
            sy += 72
    return dlg

def dlg_actions(stage):
    def dlg(d):
        x1, y1, w, h = dlg_box(d, "Actions — sendButton", 820, 560)
        tc(d, (x1 + 36, y1 + 116), "On Tap", font(FSB, 22), SKY, "lm")
        if stage == "add":
            chip_btn(d, x1 + 36, y1 + 150, "+ Add Action")
            rr(d, (x1 + 28, y1 + 142, x1 + 280, y1 + 206), 12, outline=ORANGE, width=4)
            tc(d, (x1 + 36, y1 + 260), "Search actions…", font(FR, 20), PMUT, "lm")
            rr(d, (x1 + 36, y1 + 300, x1 + w - 36, y1 + 366), 10, fill=PANEL2)
            tc(d, (x1 + 60, y1 + 333), "Update Page State", font(FSB, 21), PTEXT, "lm")
        elif stage == "update":
            field(d, x1 + 36, y1 + 150, 360, "Field", "messages")
            field(d, x1 + 430, y1 + 150, 320, "Update Type", "Add to List", hl=True)
            field(d, x1 + 36, y1 + 270, w - 72, "Value — Widget State", "messageInput (Ask anything...)")
        elif stage == "clear":
            tc(d, (x1 + 36, y1 + 150), "Action 1 — Update Page State: messages · Add to List", font(FR, 20), PTEXT, "lm")
            tc(d, (x1 + 36, y1 + 210), "Action 2 — Clear Text Fields/Pin Codes", font(FSB, 21), WHITE, "lm")
            rr(d, (x1 + 36, y1 + 240, x1 + 420, y1 + 288), 8, fill=PANEL2)
            draw_check(d, x1 + 56, y1 + 253, True); tc(d, (x1 + 90, y1 + 264), "messageInput", font(FR, 20), PTEXT, "lm")
            chip_btn(d, x1 + 36, y1 + h - 90, "Open Action Flow Editor", primary=False, w=340)
    return dlg

def dlg_datatype():
    def dlg(d):
        x1, y1, w, h = dlg_box(d, "Data Types", 820, 540)
        tc(d, (x1 + 36, y1 + 116), "ChatMessage", font(FB, 26), WHITE, "lm")
        rows = [("text", "String", "the words of the message"), ("isUser", "Boolean", "true = you · false = AI")]
        ry = y1 + 170
        for (n, ty, note) in rows:
            rr(d, (x1 + 36, ry, x1 + w - 36, ry + 84), 10, fill=PANEL2)
            tc(d, (x1 + 60, ry + 28), n, font(FM, 23), SKY, "lm")
            tc(d, (x1 + 300, ry + 28), ty, font(FSB, 21), WHITE, "lm")
            tc(d, (x1 + 60, ry + 60), note, font(FR, 18), PMUT, "lm")
            ry += 104
        tc(d, (x1 + 36, ry + 20), "Page state:  chatMessages   List < ChatMessage >", font(FM, 20), PTEXT, "lm")
    return dlg

def sc_api(tab="form", error=False, saved=False):
    def f(t):
        img = Image.new("RGB", (W, H), (18, 22, 32)); d = ImageDraw.Draw(img)
        draw_builder(d, dict(POLISHED, bubbles=SEEDS), tree=tree_for("flow"), props=[("_head", "API Calls")], top_tab="API Calls")
        x1, y1, w, h = dlg_box(d, "API Calls", 1080, 660)
        if tab == "list":
            tc(d, (x1 + 36, y1 + 130), "You haven't created any API Calls yet", font(FR, 22), PMUT, "lm")
            chip_btn(d, x1 + 36, y1 + 190, "+ Create API Call")
            rr(d, (x1 + 28, y1 + 182, x1 + 330, y1 + 246), 12, outline=ORANGE, width=4)
            return img
        # call header
        field(d, x1 + 36, y1 + 110, 380, "API Name", "AskAI", hl=(tab == "form"))
        field(d, x1 + 450, y1 + 110, 240, "Method Type", "POST")
        field(d, x1 + 36, y1 + 230, w - 72, "API URL",
              "https://generativelanguage.googleapis.com/v1beta/models/gemini-2.0-flash:generateContent", mono=True)
        tabs = ["Variables", "Headers", "Body", "Response"]
        tx = x1 + 36
        for tb in tabs:
            act = tb.lower() == tab
            rr(d, (tx, y1 + 360, tx + 170, y1 + 408), 9, fill=FF_PURPLE if act else PANEL2)
            tc(d, (tx + 85, y1 + 384), tb, font(FSB, 20), WHITE if act else PTEXT)
            tx += 186
        by = y1 + 440
        if tab == "variables":
            rr(d, (x1 + 36, by, x1 + w - 36, by + 64), 10, fill=PANEL2)
            tc(d, (x1 + 60, by + 32), "userMessage", font(FM, 22), SKY, "lm")
            tc(d, (x1 + 380, by + 32), "String", font(FSB, 20), WHITE, "lm")
            chip_btn(d, x1 + 36, by + 90, "+ Add Variable", primary=False, w=240)
        elif tab == "headers":
            for i, (k, v) in enumerate([("x-goog-api-key", "YOUR_GEMINI_API_KEY"), ("Content-Type", "application/json")]):
                rr(d, (x1 + 36, by + i * 76, x1 + w - 36, by + 64 + i * 76), 10, fill=PANEL2,
                   outline=ORANGE if i == 0 else PLINE, width=3 if i == 0 else 1)
                tc(d, (x1 + 60, by + 32 + i * 76), k, font(FM, 21), SKY, "lm")
                tc(d, (x1 + 430, by + 32 + i * 76), v, font(FM, 21), GOLD if i == 0 else PTEXT, "lm")
        elif tab == "body":
            rr(d, (x1 + 36, by, x1 + w - 36, by + 120), 10, fill=(15, 18, 26), outline=PLINE, width=1)
            tc(d, (x1 + 60, by + 34), '{ "contents": [ { "parts": [ { "text":', font(FM, 21), PTEXT, "lm")
            rr(d, (x1 + 60, by + 58, x1 + 340, by + 104), 8, fill=FF_PURPLE)
            tc(d, (x1 + 200, by + 81), "<userMessage>", font(FM, 20), WHITE)
            tc(d, (x1 + 356, by + 81), "} ] } ] }", font(FM, 21), PTEXT, "lm")
            tc(d, (x1 + 36, by + 150), "Drag the variable chip into the JSON — typed text won't connect.", font(FR, 19), PMUT, "lm")
        elif tab == "response":
            field(d, x1 + 36, by, w - 72, "JSON Path", "$.candidates[0].content.parts[0].text", mono=True, hl=True)
            field(d, x1 + 36, by + 120, 380, "Output variable", "aiReply")
        if error:
            rr(d, (x1 + 36, y1 + h - 190, x1 + w - 36, y1 + h - 100), 10, fill=(69, 10, 10), outline=RED, width=2)
            tc(d, (x1 + 60, y1 + h - 160), "Test API -> HTTP 400 · API key not valid", font(FM, 21), (254, 202, 202), "lm")
            tc(d, (x1 + 60, y1 + h - 124), "Expected with a placeholder key — the doorway works.", font(FR, 19), (254, 202, 202), "lm")
        if saved:
            rr(d, (x1 + 36, y1 + h - 190, x1 + w - 36, y1 + h - 100), 10, fill=(69, 26, 3), outline=ORANGE, width=2)
            tc(d, (x1 + 60, y1 + h - 160), "API credential placeholders detected in API Call Headers.", font(FR, 20), GOLD, "lm")
            tc(d, (x1 + 60, y1 + h - 124), "Consider using a private environment value. (Expected for now.)", font(FR, 19), GOLD, "lm")
        chip_btn(d, x1 + w - 400, y1 + h - 80, "Test API", primary=False, w=170)
        chip_btn(d, x1 + w - 210, y1 + h - 80, "Add Call", w=170)
        return img
    return f

def sc_aistudio(t):
    img = Image.new("RGB", (W, H), (248, 250, 252)); d = ImageDraw.Draw(img)
    rr(d, (60, 46, 1860, 1010), 16, fill=WHITE, outline=LGREY, width=2)
    d.rectangle((60, 46, 1860, 120), fill=(241, 245, 249))
    tc(d, (100, 83), "aistudio.google.com/apikey", font(FM, 22), GREY, "lm")
    tc(d, (140, 220), "Google AI Studio", font(FB, 44), INK, "lm")
    tc(d, (140, 290), "API Keys", font(FB, 36), INK, "lm")
    tc(d, (140, 350), "Create a free API key to use Gemini in your app.", font(FR, 24), GREY, "lm")
    rr(d, (140, 410, 480, 482), 12, fill=BLUE); tc(d, (310, 446), "Create API key", font(FSB, 26), WHITE)
    rr(d, (132, 402, 488, 490), 14, outline=ORANGE, width=5)
    tc(d, (140, 560), "1. Click Create API key", font(FR, 24), INK, "lm")
    tc(d, (140, 610), "2. Copy your key — keep it secret, like a password", font(FR, 24), INK, "lm")
    tc(d, (140, 660), "3. Paste it in FlutterFlow, replacing YOUR_GEMINI_API_KEY", font(FR, 24), INK, "lm")
    return img

def sc_testmode(bubbles, typing=False, typing_text=None, label=None):
    def f(t):
        img = Image.new("RGB", (W, H), (18, 22, 32)); d = ImageDraw.Draw(img)
        rr(d, (60, 46, 1860, 1010), 16, fill=CANVAS, outline=PLINE, width=2)
        tc(d, (120, 100), "Test Mode", font(FB, 30), WHITE, "lm")
        tc(d, (300, 100), "— your app, running like a real phone", font(FR, 22), PMUT, "lm")
        st = dict(POLISHED); st["bubbles"] = bubbles; st["typing"] = typing; st["typing_text"] = typing_text
        draw_phone(d, 770, 130, 380, st)
        if label:
            rr(d, (120, 220, 640, 330), 14, fill=(20, 83, 45), outline=GREEN, width=2)
            for i, l in enumerate(wrap(d, label, font(FSB, 24), 470)):
                tc(d, (150, 252 + i * 34), l, font(FSB, 24), WHITE, "lm")
        return img
    return f

def sc_card(title, sub=None, checklist=None):
    def f(t):
        img = Image.new("RGB", (W, H), NAVY); d = ImageDraw.Draw(img)
        for i in range(40):
            y = int(H * i / 40); d.line((0, y, W, y), fill=(11 + i, 31 + i, 75 + i * 2))
        tc(d, (W/2, 330), title, font(FB, 64), WHITE)
        if sub: tc(d, (W/2, 420), sub, font(FR, 32), (191, 219, 254))
        if checklist:
            cy = 520
            for c in checklist:
                d.line([(W/2 - 420, cy), (W/2 - 408, cy + 10), (W/2 - 390, cy - 12)], fill=GREEN, width=5)
                tc(d, (W/2 - 370, cy), c, font(FR, 29), WHITE, "lm"); cy += 56
        return img
    return f

def sc_mistake(kind):
    def f(t):
        img = Image.new("RGB", (W, H), (18, 22, 32)); d = ImageDraw.Draw(img)
        tc(d, (120, 110), "Beginner mistake — and the fix", font(FB, 36), GOLD, "lm")
        if kind == "padding":
            st1 = {"title": "AI Chat", "bubbles": [("ai", "Hi! I am your AI assistant. Ask me anything.", "squished")], "input": True}
            st2 = {"title": "AI Chat", "bubbles": [("ai", "Hi! I am your AI assistant. Ask me anything.", "ai")], "input": True}
            draw_phone(d, 300, 180, 360, st1); draw_phone(d, 1180, 180, 360, st2)
            tc(d, (480, 940), "X  Text squished", font(FSB, 26), RED)
            tc(d, (1360, 940), "Text Padding: All (md)", font(FSB, 26), GREEN)
        elif kind == "sideways":
            st1 = {"title": "AI Chat", "horizontal": True, "bubbles": [], "input": True}
            st2 = {"title": "AI Chat", "bubbles": [("user", "[message item]", "placeholder")] * 3, "input": True}
            draw_phone(d, 300, 180, 360, st1); draw_phone(d, 1180, 180, 360, st2)
            tc(d, (480, 940), "X  Generated on a Row", font(FSB, 26), RED)
            tc(d, (1360, 940), "Wrap in Column, generate there", font(FSB, 26), GREEN)
        elif kind == "state":
            draw_builder(d, {"title": "AI Chat", "input": True}, tree=tree_for("input"), dialog=dlg_state(saved=True))
            tc(d, (960, 980), "Fix: Add Field -> click Confirm -> see it listed", font(FSB, 26), GREEN)
        elif kind == "key":
            return sc_api("headers", error=True)(t)
        return img
    return f

# ---------- scene map ----------
BLANK = {"blank": True, "title": "Page Title"}
TITLE = {"title": "AI Chat"}
SKEL = {"title": "AI Chat", "skeleton": True}
INP = {"title": "AI Chat", "input": True, "hint": "Ask anything..."}
AI_B = {"title": "AI Chat", "input": True, "bubbles": [SEEDS[0]]}
BOTH_B = {"title": "AI Chat", "input": True, "bubbles": SEEDS}
DYN_B = {"title": "AI Chat", "input": True, "bubbles": SEEDS + [("user", "[message item]", "placeholder")] * 3}
POL_B = dict(POLISHED, bubbles=SEEDS)

def scene_for(s, p):
    """returns (fn, cursor_target, checkpoint)"""
    if s == 0:
        demo = dict(POLISHED, bubbles=SEEDS + [("user", "Hello AI!", "user"), ("ai", SUCCESS_TXT, "success")])
        return (lambda t: (lambda img: img)(sc_intro_phone(t))), None, False
    if s == 1:
        if p == 0: return (lambda t: sc_dashboard(t)), (1650, 181), False
        if p == 1: return (lambda t: sc_dashboard(t, menu=True, hl_create=True)), (1560, 282), False
        if p == 2: return (lambda t: sc_name_dialog(t, error=True)), (960, 500), False
        return builder_scene(BLANK, "blank", [("_head", "HomePage")]), (910, 500), False
    if s == 2:
        if p == 0: return builder_scene(TITLE, "title"), (910, 500), False
        if p == 1: return builder_scene(TITLE, "title", highlight=(440, 106, 1380, 1010)), (910, 500), False
        if p == 2: return builder_scene(TITLE, "title", highlight=(118, 106, 440, 1010)), (280, 400), False
        return builder_scene(TITLE, "title", highlight=(1380, 106, 1860, 1010)), (1620, 400), False
    if s == 3:
        if p == 0: return builder_scene(BLANK, "blank", highlight=(728, 158, 1092, 250)), (910, 204), False
        if p == 1: return builder_scene(BLANK, "blank", [("Text", "Page Title")]), (1620, 260), False
        return builder_scene(TITLE, "title", [("Text", "AI Chat")]), (910, 204), False
    if s == 4:
        if p == 0: return builder_scene(TITLE, "title"), (910, 500), False
        if p == 1: return builder_scene(TITLE, "title"), (280, 270), False
        if p == 2: return builder_scene(TITLE, "title", dialog=dlg_insert("LAYOUT ELEMENTS", "ListView")), (1245, 510), False
        if p == 3: return builder_scene(SKEL, "skeleton", [("Expansion", "Fill vertical space")]), (1620, 260), False
        return builder_scene(SKEL, "skeleton", dialog=dlg_insert("LAYOUT ELEMENTS", "Row")), (990, 510), False
    if s == 5:
        if p == 0: return builder_scene(SKEL, "skeleton", dialog=dlg_insert("FORM ELEMENTS", "TextField")), (735, 510), False
        if p == 1: return builder_scene(INP, "input", [("Name", "messageInput")]), (1620, 260), False
        if p == 2: return builder_scene(INP, "input", [("Hint Text", "Ask anything...")]), (1620, 260), False
        if p == 3: return builder_scene(INP, "input", [("Name", "sendButton"), ("Icon", "send (paper-plane)")]), (1620, 320), False
        return builder_scene(INP, "input"), (910, 500), True
    if s == 6:
        if p == 0: return builder_scene(INP, "input"), (910, 500), False
        if p == 1: return builder_scene(INP, "input", dialog=dlg_state()), (620, 800), False
        if p == 2: return builder_scene(INP, "input", dialog=dlg_state(form=True)), (750, 460), False
        return builder_scene(INP, "input", dialog=dlg_state(saved=True)), (1620, 760), False
    if s == 7:
        if p == 0: return builder_scene(INP, "input", dialog=dlg_insert("LAYOUT ELEMENTS", "Row")), (990, 510), False
        if p == 1: return builder_scene(AI_B, "aibubble"), (830, 320), False
        if p == 2: return builder_scene(AI_B, "aibubble", [("Fill Color", "#E0E0E0"), ("Border Radius", "16"), ("Max W", "280")]), (1620, 320), False
        if p == 3:
            sq = {"title": "AI Chat", "input": True, "bubbles": [("ai", "Hi! I am your AI assistant. Ask me anything.", "squished")]}
            return builder_scene(sq, "aibubble", [("Text Padding", "All (md) — 16")]), (1620, 260), False
        return builder_scene(AI_B, "aibubble"), (830, 320), False
    if s == 8:
        if p == 0: return builder_scene(AI_B, "aibubble", [("Main Axis Alignment", "End  ->")]), (1620, 260), False
        if p == 1: return builder_scene(BOTH_B, "bubbles", [("Fill Color", "#4B39EF"), ("Text Color", "#FFFFFF"), ("Border Radius", "16"), ("Max W", "280")]), (1620, 320), False
        return builder_scene(BOTH_B, "bubbles"), (1000, 420), False
    if s == 9:
        if p == 0: return builder_scene(BOTH_B, "bubbles"), (1000, 420), False
        if p == 1: return builder_scene(BOTH_B, "bubbles", dialog=dlg_dynamic()), (760, 470), False
        if p == 2: return builder_scene(DYN_B, "dynamic", dialog=dlg_setvar()), (960, 500), False
        if p == 3:
            hz = {"title": "AI Chat", "input": True, "horizontal": True, "bubbles": []}
            return builder_scene(hz, "dynamic", dialog=dlg_dynamic(column_fix=True)), (960, 640), False
        return builder_scene(DYN_B, "dynamic"), (1000, 500), True
    if s == 10:
        if p == 0: return builder_scene(DYN_B, "flow", dialog=dlg_actions("add")), (640, 460), False
        if p == 1: return builder_scene(DYN_B, "flow", dialog=dlg_actions("update")), (960, 520), False
        if p == 2: return builder_scene(DYN_B, "flow", dialog=dlg_actions("clear")), (960, 620), False
        if p == 3: return builder_scene(DYN_B, "flow", dialog=dlg_flow(step_hi=1)), (960, 400), False
        return sc_testmode(SEEDS + [("user", "Hello AI!", "user"), ("user", "What is FlutterFlow?", "user")]), (960, 500), False
    if s == 11:
        if p == 0: return builder_scene(BOTH_B, "bubbles"), (1000, 420), False
        if p == 1: return builder_scene(BOTH_B, "bubbles", dialog=dlg_datatype()), (960, 440), False
        if p == 2: return builder_scene(BOTH_B, "bubbles", dialog=dlg_datatype()), (960, 550), False
        return builder_scene(BOTH_B, "typed", dialog=dlg_state(saved=True)), (960, 450), False
    if s == 12:
        if p == 0: return builder_scene(POL_B, "typed", [("_head", "Conditional Visibility"), ("_check", "userRow — isUser = true", True), ("_check", "aiRow — isUser = false", True)]), (1620, 300), False
        if p == 1: return builder_scene(POL_B, "typed", [("Visible if", "isUser == true"), ("Alignment", "End"), ("Text", "message.text")]), (1620, 300), False
        return sc_testmode(SEEDS), (960, 500), False
    if s == 13:
        if p == 0: return builder_scene(BOTH_B, "typed"), (1000, 420), False
        if p == 1: return builder_scene(BOTH_B, "typed", [("_head", "Theme Colors"), ("Primary", "#0B1F4B"), ("Secondary", "#2563EB"), ("Background", "#F5F7FA")]), (1620, 320), False
        if p == 2: return builder_scene(POL_B, "typed", [("AppBar", "Navy · AI Chat"), ("Subtitle", "Powered by Skillzversity")]), (910, 220), False
        if p == 3: return builder_scene(POL_B, "typed", [("User bubble", "#2563EB · r18"), ("AI bubble", "White · border · elev 2"), ("Labels", "You / AI")]), (1000, 420), False
        if p == 4: return builder_scene(POL_B, "typed", [("Empty-state Text", "Ask me anything — try: …")]), (910, 320), False
        return builder_scene(POL_B, "typed", [("Input container", "Radius 24"), ("Send button", "Circular · 44 · #2563EB"), ("Hint", "Type a message...")]), (1000, 880), True
    if s == 14:
        if p == 0: return builder_scene(POL_B, "typed"), (1000, 500), False
        if p == 1: return builder_scene(POL_B, "typed", dialog=dlg_state(saved=True)), (960, 450), False
        return builder_scene(dict(POLISHED, bubbles=SEEDS, typing=True), "typed", [("Visibility", "isTyping == true"), ("Text", "AI is typing...")]), (830, 560), False
    if s == 15:
        if p == 0: return builder_scene(POL_B, "flow"), (1758, 76), False
        if p == 1: return sc_api("list"), (700, 470), False
        if p == 2: return sc_api("form"), (700, 400), False
        if p == 3: return sc_api("variables"), (700, 760), False
        if p == 4: return sc_api("headers"), (700, 760), False
        if p == 5: return sc_api("body"), (700, 780), False
        if p == 6: return sc_api("response"), (960, 760), False
        return sc_api("form", saved=True), (960, 830), False
    if s == 16:
        if p == 0: return sc_api("form", error=True), (960, 830), False
        if p == 1: return sc_api("form", error=True), (960, 830), False
        return sc_api("headers"), (700, 760), False
    if s == 17:
        if p == 0: return (lambda t: sc_aistudio(t)), (310, 446), False
        if p == 1: return sc_api("headers"), (700, 760), False
        return sc_api("headers"), (700, 760), False
    if s == 18:
        hi = [None, 1, 3, 4, 5, 6, 7, None][p] if p < 8 else None
        return builder_scene(POL_B, "flow", dialog=dlg_flow(step_hi=hi, full=(p == 7))), (960, 300 + (hi or 1) * 72), False
    if s == 19:
        if p == 0: return sc_testmode(SEEDS), (960, 500), False
        if p == 1: return sc_testmode(SEEDS + [("user", "Hello AI!", "user"), ("ai", FAIL_TXT, "fail")], typing=False), (960, 600), False
        if p == 2: return sc_testmode(SEEDS + [("user", "Hello AI!", "user"), ("ai", SUCCESS_TXT, "success")],
                                       label="WITH YOUR KEY ADDED — Gemini's real reply"), (960, 600), False
        return sc_testmode(SEEDS + [("user", "Hello AI!", "user"), ("ai", SUCCESS_TXT, "success"),
                                     ("user", "Tell me a short joke.", "user"),
                                     ("ai", "Why did the app go to school? To improve its class!", "success")],
                            label="WITH YOUR KEY ADDED"), (960, 600), False
    if s == 20:
        if p == 0: return sc_card("Four mistakes every beginner makes", "You'll meet these — now you'll recognise them"), None, False
        if p >= 5: return sc_card("Four mistakes, four fixes", "Every professional has made all of them"), None, False
        return sc_mistake(["padding", "sideways", "state", "key"][p - 1]), None, False
    if s == 21:
        if p == 0: return sc_card("You built a real AI chat app", "Recap", ["Chat screen with a memory (state)", "Bubbles that know their sender (ChatMessage)", "Polished, branded interface", "Typing indicator (isTyping)", "Live doorway to Gemini (AskAI)"]), None, False
        if p == 1: return sc_intro_phone, None, False
        if p == 2: return sc_card("Go further with Skillzversity", "No-code & AI training — skillzversity.com", ["Real projects, instructor-led", "Build a portfolio that gets you hired", "Link in the description"]), None, False
        if p == 3: return sc_card("What should we build next?", "Comment your app idea below"), None, False
        return sc_card("You did it.", "Now go build something of your own — Skillzversity"), None, False
    return builder_scene(TITLE, "title"), None, False

LOWER = {0: "Your finished app", 1: "Step 1 — Create your project", 2: "Step 2 — Tour the builder",
         3: "Step 3 — Name your app screen", 4: "Step 4 — Chat area + bottom row", 5: "Step 5 — Typing box + send button",
         6: "Step 6 — Give the app a memory", 7: "Step 7 — Build the AI bubble", 8: "Step 8 — Build your bubble",
         9: "Step 9 — Bubbles that repeat", 10: "Step 10 — Make send work", 11: "Step 11 — Who said what",
         12: "Step 12 — Two bubbles, one list", 13: "Step 13 — Make it beautiful", 14: "Step 14 — Typing indicator",
         15: "Step 15 — Connect the AI", 16: "Step 16 — Test the connection", 17: "Step 17 — Your free AI key",
         18: "Step 18 — Wire the send flow", 19: "Step 19 — The final demo", 20: "Mistakes & fixes", 21: "Recap & next step"}

_cache = {}
def base_image(fn, key):
    if key not in _cache: _cache[key] = fn(0)
    return _cache[key].copy()

def draw_cursor(d, x, y, pulse):
    if pulse > 0:
        r = 14 + pulse * 26
        d.ellipse((x - r, y - r, x + r, y + r), outline=ORANGE, width=4)
    d.polygon([(x, y), (x + 26, y + 26), (x + 11, y + 28), (x + 17, y + 42), (x + 10, y + 45), (x + 4, y + 30), (x, y + 36)],
              fill=WHITE, outline=INK)

def chapter_title(si):
    return timings["sections"][si]

def frame_at(t):
    # intro
    if t < timings["intro"]:
        img = base_image(sc_intro_phone, "intro"); d = ImageDraw.Draw(img)
        p = ease(t / timings["intro"])
        d.rectangle((0, H - 8, W * t / TOTAL, H), fill=SKY)
        return img
    cur = None
    for it in timeline:
        if it["start"] <= t < it["start"] + it["duration"] + (timings["gap"] if it["kind"] == "para" else 0):
            cur = it; break
    if cur is None:
        img = base_image(sc_card("You did it.", "Now go build something of your own — Skillzversity"), "outro")
        return img
    if cur["kind"] == "card":
        title = cur["title"]
        num = title.split("—")[0].strip(); name = title.split("—", 1)[1].strip() if "—" in title else title
        img = base_image(sc_card(name, num + "  ·  Build an AI Chat App with FlutterFlow"), f"card{cur['section']}")
        d = ImageDraw.Draw(img)
        lt = t - cur["start"]
        if lt < 0.4: img = Image.blend(Image.new("RGB", (W, H), NAVY), img, ease(lt / 0.4))
        d.rectangle((0, H - 8, W * t / TOTAL, H), fill=SKY)
        return img
    s, p = cur["section"], cur["para"]
    fn, target, checkpoint = scene_for(s, p)
    img = base_image(fn, (s, p)); d = ImageDraw.Draw(img)
    lt = t - cur["start"]; dur = cur["duration"]
    # typing animation on demo paras: show typing bubble mid-para for s19 p1
    # cursor
    if target:
        prev = (960, 540)
        # find previous para target
        idx = timeline.index(cur)
        for j in range(idx - 1, -1, -1):
            if timeline[j]["kind"] == "para":
                _, pt, _ = scene_for(timeline[j]["section"], timeline[j]["para"])
                if pt: prev = pt
                break
        move_end = min(1.6, dur * 0.35)
        if lt < move_end:
            k = ease(lt / move_end); cx, cy = lerp(prev[0], target[0], k), lerp(prev[1], target[1], k); pulse = 0
        else:
            cx, cy = target
            pulse = ((lt - move_end) % 1.4) / 1.4 if lt - move_end < 2.8 else 0
        draw_cursor(d, cx, cy, pulse)
    # lower-third
    lt_text = LOWER.get(s, "")
    if lt_text and lt > 0.3:
        a = ease(min(1, (lt - 0.3) / 0.4))
        tw = d.textlength(lt_text, font=font(FSB, 27)) + 56
        rr(d, (60, 880, 60 + tw, 940), 12, fill=NAVY)
        tc(d, (88, 910), lt_text, font(FSB, 27), WHITE, "lm")
    if checkpoint and lt > dur * 0.45:
        rr(d, (60, 760, 700, 860), 14, fill=(69, 26, 3), outline=GOLD, width=3)
        tc(d, (90, 795), "CHECKPOINT — Pause here", font(FB, 27), GOLD, "lm")
        tc(d, (90, 832), "Your screen should look like this.", font(FR, 22), WHITE, "lm")
    # caption
    cap = None
    for (a, b, txt) in cues:
        if a <= t < b: cap = txt; break
    if cap:
        fnt = font(FSB, 30)
        tw = d.textlength(cap, font=fnt) + 48
        rr(d, (W/2 - tw/2, 972, W/2 + tw/2, 1032), 12, fill=(8, 10, 16))
        tc(d, (W/2, 1002), cap, fnt, WHITE)
    d.rectangle((0, H - 8, W * t / TOTAL, H), fill=SKY)
    return img

def main():
    proc = subprocess.Popen(["ffmpeg", "-y", "-f", "rawvideo", "-pix_fmt", "rgb24", "-s", f"{W}x{H}",
                             "-r", str(FPS), "-i", "-", "-an", "-c:v", "libx264", "-pix_fmt", "yuv420p",
                             "-crf", "20", "-preset", "ultrafast", "-movflags", "+faststart", "video_silent.mp4"],
                            stdin=subprocess.PIPE, stderr=subprocess.DEVNULL)
    n = int(TOTAL * FPS)
    for i in range(n):
        img = frame_at(i / FPS)
        proc.stdin.write(img.tobytes())
        if i % 900 == 0: print(f"frame {i}/{n}", file=sys.stderr, flush=True)
    proc.stdin.close(); proc.wait()
    print("done", file=sys.stderr)

if __name__ == "__main__":
    main()
