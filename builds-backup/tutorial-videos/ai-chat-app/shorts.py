#!/usr/bin/env python3
"""60s 9:16 Shorts/Reels trailer: hook -> 5 fastest wins -> finished app -> CTA."""
import asyncio, json, subprocess, sys
import edge_tts
from PIL import Image, ImageDraw, ImageFont
sys.path.insert(0, ".")
from render import draw_phone, POLISHED, SEEDS, SUCCESS_TXT, FAIL_TXT, font, FB, FR, FSB, tc, rr, wrap, ease
from render import NAVY, BLUE, SKY, WHITE, GOLD, GREEN, INK, GREY

W, H, FPS = 1080, 1920, 30
BEATS = [
    ("hook", "I built an AI chat app with zero code. Watch this.", "phone_demo"),
    ("w1", "Win one: create a blank FlutterFlow project. Name it, done.", "win1"),
    ("w2", "Win two: drag in a list, a typing box, and a send button. That's your chat screen.", "win2"),
    ("w3", "Win three: give it a memory, and bubbles that know who sent them.", "win3"),
    ("w4", "Win four: connect Google's Gemini AI with one API call. Free key, thirty seconds.", "win4"),
    ("w5", "Win five: seven steps wire the send button to the AI. Ask, answer, done.", "win5"),
    ("app", "Type a question. The AI answers — inside your app.", "phone_app"),
    ("cta", "Full beginner tutorial on the channel. Build yours today — link in the description.", "cta"),
]
CHIPS = {"hook": "AI CHAT APP · NO CODE", "w1": "WIN 1 — CREATE PROJECT", "w2": "WIN 2 — CHAT SCREEN",
         "w3": "WIN 3 — MEMORY + BUBBLES", "w4": "WIN 4 — CONNECT GEMINI AI", "w5": "WIN 5 — WIRE THE FLOW",
         "app": "YOUR FINISHED APP", "cta": "FULL TUTORIAL — LINK BELOW"}

async def gen(text, path):
    c = edge_tts.Communicate(text, "en-US-ChristopherNeural", rate="-6%", pitch="-3Hz")
    await c.save(path)

def dur(path):
    return float(subprocess.check_output(["ffprobe", "-v", "error", "-show_entries", "format=duration",
                                          "-of", "default=noprint_wrappers=1:nokey=1", path]).strip())

async def main():
    starts = {}; t = 1.2; GAP = 0.4
    for name, text, scene in BEATS:
        fn = f"beats/shorts_{name}.mp3"
        await gen(text, fn)
        starts[name] = (t, dur(fn)); t += dur(fn) + GAP
    total = t - GAP + 1.2
    print("shorts total", round(total, 1), file=sys.stderr)
    json.dump({"starts": starts, "total": total}, open("beats/shorts_timings.json", "w"))

    def phone_img(state, chip, big=None):
        img = Image.new("RGB", (W, H), NAVY); d = ImageDraw.Draw(img)
        for i in range(40):
            y = int(H * i / 40); d.line((0, y, W, y), fill=(11 + i, 31 + i, 75 + i * 2))
        rr(d, (70, 90, W - 70, 190), 20, fill=BLUE)
        tc(d, (W/2, 140), chip, font(FB, 44), WHITE)
        draw_phone(d, 250, 250, 580, state)
        if big:
            for i, l in enumerate(wrap(d, big, font(FB, 46), 900)):
                tc(d, (W/2, 1520 + i * 58), l, font(FB, 46), WHITE)
        tc(d, (W/2, 1820), "Skillzversity", font(FB, 40), GOLD)
        return img

    demo = dict(POLISHED, bubbles=SEEDS + [("user", "Hello AI!", "user"), ("ai", SUCCESS_TXT, "success")])
    scenes = {
        "phone_demo": phone_img(demo, CHIPS["hook"], "Built with ZERO code"),
        "win1": phone_img({"blank": True, "title": "Page Title"}, CHIPS["w1"], "Create blank project"),
        "win2": phone_img({"title": "AI Chat", "input": True}, CHIPS["w2"], "List + typing box + send"),
        "win3": phone_img(dict(POLISHED, bubbles=SEEDS), CHIPS["w3"], "Memory + smart bubbles"),
        "win4": phone_img(dict(POLISHED, bubbles=SEEDS, typing=True), CHIPS["w4"], "AskAI -> Gemini"),
        "win5": phone_img(demo, CHIPS["w5"], "7 steps: ask -> answer"),
        "phone_app": phone_img(demo, CHIPS["app"], "It answers. For real."),
        "cta": phone_img(demo, CHIPS["cta"], "Full tutorial on the channel"),
    }
    # captions
    cues = []
    for name, text, scene in BEATS:
        st, du = starts[name]
        words = text.split(); lines = [words[i:i+5] for i in range(0, len(words), 5)]
        tw = sum(len(w) + 2 for w in words); acc = 0.0
        for line in lines:
            dd = du * sum(len(w) + 2 for w in line) / tw
            cues.append((st + acc, st + acc + dd, " ".join(line))); acc += dd

    proc = subprocess.Popen(["ffmpeg", "-y", "-f", "rawvideo", "-pix_fmt", "rgb24", "-s", f"{W}x{H}",
                             "-r", str(FPS), "-i", "-", "-an", "-c:v", "libx264", "-pix_fmt", "yuv420p",
                             "-crf", "20", "-preset", "ultrafast", "shorts_silent.mp4"],
                            stdin=subprocess.PIPE, stderr=subprocess.DEVNULL)
    order = [b[0] for b in BEATS]
    for i in range(int(total * FPS)):
        t = i / FPS
        cur = "hook"
        for name in order:
            if starts[name][0] <= t: cur = name
        scene = dict(BEATS)[cur] if False else [b[2] for b in BEATS if b[0] == cur][0]
        img = scenes[scene].copy(); d = ImageDraw.Draw(img)
        cap = next((c for (a, b, c) in cues if a <= t < b), None)
        if cap:
            fnt = font(FSB, 40)
            tw = d.textlength(cap, font=fnt) + 44
            rr(d, (W/2 - tw/2, 1660, W/2 + tw/2, 1740), 14, fill=(8, 10, 16))
            tc(d, (W/2, 1700), cap, fnt, WHITE)
        d.rectangle((0, H - 10, W * t / total, H), fill=SKY)
        proc.stdin.write(img.tobytes())
    proc.stdin.close(); proc.wait()

    # audio
    inputs = []; fc = []
    for i, (name, text, scene) in enumerate(BEATS):
        inputs += ["-i", f"beats/shorts_{name}.mp3"]
        ms = int(starts[name][0] * 1000)
        fc.append(f"[{i}:a]aresample=44100,adelay={ms}|{ms}[v{i}]")
    fc.append("".join(f"[v{i}]" for i in range(len(BEATS))) + f"amix=inputs={len(BEATS)}:normalize=0[voice]")
    fc.append(f"[{len(BEATS)}:a]aloop=loop=-1:size=1411200,atrim=0:{total},volume=0.10[music]")
    fc.append("[voice][music]amix=inputs=2:normalize=0,alimiter=limit=0.95,loudnorm=I=-14:TP=-1.5:LRA=11[a]")
    subprocess.run(["ffmpeg", "-y"] + inputs + ["-i", "music_loop.wav", "-i", "shorts_silent.mp4",
                    "-filter_complex", ";".join(fc), "-map", f"{len(BEATS)+1}:v", "-map", "[a]",
                    "-c:v", "copy", "-c:a", "aac", "-b:a", "160k", "-t", str(total),
                    "-movflags", "+faststart", "ai-chat-app-shorts.mp4"], check=True, stderr=subprocess.DEVNULL)
    print("shorts done", file=sys.stderr)

asyncio.run(main())
