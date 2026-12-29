#!/usr/bin/env python3
"""Parse script.md, TTS each paragraph (Neighbourly Syrup profile: deep warm male),
build global timeline -> beats/timings.json"""
import asyncio, json, os, re, subprocess, sys
import edge_tts

VOICE = "en-US-ChristopherNeural"  # deep, warm male — closest to Chris's Neighbourly Syrup pick
RATE = "+14%"
PITCH = "-3Hz"
INTRO = 3.0
CARD = 2.0
GAP = 0.35
OUTRO = 2.5

os.makedirs("beats", exist_ok=True)
txt = open("script.md").read()
body = txt.split("---", 1)[1]
parts = re.split(r"^## (.+)$", body, flags=re.M)[1:]
sections = []
for i in range(0, len(parts), 2):
    title = parts[i].strip()
    paras = [p.strip().replace("\n", " ") for p in parts[i+1].strip().split("\n\n") if p.strip()]
    paras = [re.sub(r"\s+", " ", p) for p in paras]
    sections.append({"title": title, "paras": paras})

def speak_text(p):
    # make TTS read labels/URLs naturally
    t = p
    t = t.replace("app.flutterflow.io", "app dot flutterflow dot io")
    t = t.replace("aistudio.google.com/apikey", "AI studio dot google dot com slash API key")
    t = t.replace("generativelanguage.googleapis.com", "generative language dot googleapis dot com")
    t = t.replace("$.candidates[0].content.parts[0].text",
                  "dollar sign dot candidates, bracket zero, dot content dot parts, bracket zero, dot text")
    t = t.replace("skillzversity.com", "skillzversity dot com")
    t = t.replace("List<String>", "list of string")
    t = t.replace("x-goog-api-key", "X goog API key")
    t = t.replace("YOUR_GEMINI_API_KEY", "your Gemini API key")
    t = t.replace("HTTP 400", "HTTP four hundred")
    return t

async def gen(text, path):
    c = edge_tts.Communicate(speak_text(text), VOICE, rate=RATE, pitch=PITCH)
    await c.save(path)

def dur(path):
    out = subprocess.check_output(["ffprobe", "-v", "error", "-show_entries", "format=duration",
                                   "-of", "default=noprint_wrappers=1:nokey=1", path])
    return float(out.strip())

async def main():
    timeline = []
    t = INTRO
    for si, sec in enumerate(sections):
        is_card = si > 0  # chapter card before every section after hook
        if is_card:
            timeline.append({"kind": "card", "section": si, "title": sec["title"],
                             "start": round(t, 3), "duration": CARD})
            t += CARD
        for pi, p in enumerate(sec["paras"]):
            fn = f"beats/s{si:02d}_p{pi:02d}.mp3"
            if not os.path.exists(fn):
                await gen(p, fn)
            d = dur(fn)
            timeline.append({"kind": "para", "section": si, "para": pi, "file": fn,
                             "text": p, "start": round(t, 3), "duration": round(d, 3)})
            t += d + GAP
            print(f"s{si} p{pi} {d:.1f}s", flush=True)
    total = t - GAP + OUTRO
    json.dump({"intro": INTRO, "card": CARD, "gap": GAP, "outro": OUTRO,
               "total": round(total, 3), "sections": [s["title"] for s in sections],
               "timeline": timeline}, open("beats/timings.json", "w"), indent=1)
    print("TOTAL", round(total, 1), "s =", round(total/60, 2), "min")

asyncio.run(main())
