#!/usr/bin/env python3
"""Assemble one Shopkeeper tutorial segment (one chapter) -> segment-XX.mp4.

Inputs (defaults):
  narration : full-tutorial-audio/chapter-XX.wav        (voice only, Sample B)
  captions  : full-tutorial-audio/chapter-XX.srt        (optional; generated from script if absent)
  captures  : full-tutorial-capture/chXX-shotN.png      (+ capture-log.md for reference)
  script    : full-tutorial-script-v2-detailed.md       ([SCREEN] cues drive shot order + zoom targets)
  music bed : full-tutorial-audio/music-bed-extended.wav

Output: ~/workspace/your_files/shopkeeper-segments/segment-XX.mp4
        1920x1080, 30fps, title card + narration over ducked bed + sequenced captures
        with punch-in zooms + burned captions + checkpoint end card.

Usage:
  python3 assemble_segment.py 5
  python3 assemble_segment.py 1 --proof-seconds 28 --voice full-tutorial-audio/sampleB-chapter1-confirmation.mp3 --mixed-voice --shots-dir preview-60s-2026-12-17/scenes-v2
"""
import argparse, json, math, os, re, subprocess, sys, textwrap
from pathlib import Path

ROOT = Path.home() / "workspace/tutorial-videos/shopkeeper-tracker"
AUDIO = ROOT / "full-tutorial-audio"
CAPTURE = ROOT / "full-tutorial-capture"
SCRIPT = ROOT / "full-tutorial-script-v2-detailed.md"
BED = AUDIO / "music-bed-extended.wav"
OUTDIR = Path.home() / "workspace/your_files/shopkeeper-segments"
WORK = ROOT / "segment-pipeline" / "work"

W, H, FPS = 1920, 1080, 30
BLUE = (11, 61, 255)      # #0B3DFF brand
NAVY = (10, 31, 68)       # #0A1F44
ORANGE = (255, 122, 0)
WHITE = (255, 255, 255)
MUTED = (190, 200, 220)
FONT_B = "/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf"
FONT_R = "/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf"

# ---------------------------------------------------------------- script ----
def parse_script():
    text = SCRIPT.read_text()
    chapters = {}
    parts = re.split(r"\n## Chapter (\d+) — (.+?) \(\d+:\d+\)\n", text)
    # parts: [pre, num, title, body, num, title, body, ...]
    for i in range(1, len(parts), 3):
        num, title, body = int(parts[i]), parts[i+1].strip(), parts[i+2]
        skill = ""
        m = re.search(r"\*\*Skill for this chapter:\*\*\s*(.+)", body)
        if m: skill = m.group(1).strip().rstrip(".")
        items = []  # ("cue", text) | ("para", text)
        for block in re.split(r"\n\s*\n", body):
            b = block.strip()
            if not b or b.startswith("**Skill"): continue
            for tok in re.split(r"(\[SCREEN:.*?\])", b, flags=re.S):
                t = tok.strip()
                if not t: continue
                if t.startswith("[SCREEN:"):
                    items.append(("cue", t[len("[SCREEN:"):-1].strip()))
                elif t == "[PAUSE]":
                    items.append(("pause", ""))
                else:
                    items.append(("para", re.sub(r"\s+", " ", t)))
        checkpoint = ""
        for kind, t in items:
            if kind == "para" and t.startswith("Pause here"):
                checkpoint = t
        chapters[num] = dict(title=title, skill=skill, items=items, checkpoint=checkpoint)
    return chapters

def words(t): return len(re.findall(r"[A-Za-z0-9'$%.,-]+", t))

def focal_for(cue):
    c = cue.lower()
    if "pages" in c or "page list" in c: return (0.15, 0.45)
    if "data types" in c or "app state" in c or "left rail" in c: return (0.14, 0.50)
    if "properties" in c or "actions" in c or "right" in c: return (0.85, 0.52)
    if "widget tree" in c or "add widget" in c: return (0.16, 0.50)
    if "test mode" in c or "dashboard" in c: return (0.50, 0.46)
    if "canvas" in c or "centre" in c or "center" in c: return (0.50, 0.50)
    if "top right" in c: return (0.82, 0.16)
    return (0.50, 0.50)

# ---------------------------------------------------------------- helpers ---
def run(cmd, **kw):
    r = subprocess.run(cmd, capture_output=True, text=True, **kw)
    if r.returncode != 0:
        sys.exit(f"FAILED: {' '.join(map(str,cmd[:8]))}...\n{r.stderr[-3000:]}")
    return r

def duration(path):
    r = run(["ffprobe","-v","error","-show_entries","format=duration","-of","csv=p=0",str(path)])
    return float(r.stdout.strip())

def wrap(draw, text, font, maxw):
    lines, cur = [], ""
    for w_ in text.split():
        t = (cur + " " + w_).strip()
        if draw.textlength(t, font=font) <= maxw: cur = t
        else: lines.append(cur); cur = w_
    if cur: lines.append(cur)
    return lines

def card_png(path, eyebrow, title, sub, footer="SKILLZVERSITY  •  LEARN. EVOLVE. EARN."):
    from PIL import Image, ImageDraw, ImageFont
    img = Image.new("RGB", (W, H), NAVY)
    d = ImageDraw.Draw(img)
    d.rectangle([0, 0, 18, H], fill=BLUE)
    d.rectangle([120, 300, 220, 312], fill=ORANGE)
    fe = ImageFont.truetype(FONT_B, 40)
    ft = ImageFont.truetype(FONT_B, 92)
    fs = ImageFont.truetype(FONT_R, 44)
    ff = ImageFont.truetype(FONT_B, 30)
    d.text((120, 340), eyebrow, font=fe, fill=(140, 170, 255))
    y = 410
    for ln in wrap(d, title, ft, W - 300):
        d.text((120, y), ln, font=ft, fill=WHITE); y += 112
    y += 18
    for ln in wrap(d, sub, fs, W - 340):
        d.text((120, y), ln, font=fs, fill=MUTED); y += 60
    d.text((120, H - 110), footer, font=ff, fill=(140, 170, 255))
    img.save(path)

def slate_png(path, label):
    from PIL import Image, ImageDraw, ImageFont
    img = Image.new("RGB", (W, H), (16, 22, 38))
    d = ImageDraw.Draw(img)
    d.rectangle([0, 0, W, 90], fill=NAVY); d.rectangle([0, H-90, W, H], fill=NAVY)
    d.rectangle([90, 180, 330, H-180], fill=(24, 32, 54))
    d.rectangle([W-330, 180, W-90, H-180], fill=(24, 32, 54))
    d.rectangle([420, 180, W-420, H-180], fill=(20, 28, 48))
    f = ImageFont.truetype(FONT_B, 54); fs = ImageFont.truetype(FONT_R, 36)
    d.text((W//2, H//2 - 90), "CAPTURE PENDING", font=f, fill=WHITE, anchor="mm")
    y = H//2 - 10
    for ln in wrap(d, label, fs, W - 500)[:3]:
        d.text((W//2, y), ln, font=fs, fill=MUTED, anchor="mm"); y += 48
    img.save(path)

# ---------------------------------------------------------------- captions --
def srt_to_ass(srt_path, ass_path, offset):
    txt = Path(srt_path).read_text()
    def ts(s):
        h, m, rest = s.split(":"); sec, ms = rest.split(",")
        return int(h)*3600 + int(m)*60 + int(sec) + int(ms)/1000 + offset
    def fmt(t):
        h = int(t//3600); m = int(t%3600//60); s = t%60
        return f"{h}:{m:02d}:{s:05.2f}"
    events = []
    for block in re.split(r"\n\s*\n", txt.strip()):
        lines = block.strip().splitlines()
        if len(lines) < 2: continue
        m = re.match(r"(\d+:\d+:\d+,\d+)\s*-->\s*(\d+:\d+:\d+,\d+)", lines[1] if lines[0].isdigit() else lines[0])
        if not m: continue
        body = " ".join(lines[2:] if lines[0].isdigit() else lines[1:])
        events.append((ts(m.group(1)), ts(m.group(2)), body))
    write_ass(events, ass_path)

def gen_ass(ch, voice_dur, offset, ass_path):
    paras = [t for k, t in ch["items"] if k == "para"]
    total = sum(words(p) for p in paras) or 1
    events, t = [], offset
    for p in paras:
        pdur = voice_dur * words(p) / total
        chunks, cur = [], ""
        for w_ in p.split():
            if len((cur + " " + w_).split()) > 11: chunks.append(cur); cur = w_
            else: cur = (cur + " " + w_).strip()
        if cur: chunks.append(cur)
        step = pdur / max(len(chunks), 1)
        for c in chunks:
            events.append((t, t + step, c)); t += step
    write_ass(events, ass_path)

def write_ass(events, ass_path):
    def fmt(t):
        h = int(t//3600); m = int(t%3600//60); s = t%60
        return f"{h}:{m:02d}:{s:05.2f}"
    head = ("[Script Info]\nTitle: Shopkeeper Segment\nScriptType: v4.00+\n"
            f"PlayResX: {W}\nPlayResY: {H}\n\n[V4+ Styles]\n"
            "Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\n"
            "Style: Cap,DejaVu Sans,44,&H00FFFFFF,&H000000FF,&H00101830,&H64000000,-1,0,0,0,100,100,0,0,1,3,1,2,120,120,40,1\n\n"
            "[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n")
    body = "\n".join(f"Dialogue: 0,{fmt(a)},{fmt(b)},Cap,,0,0,0,,{t}" for a, b, t in events)
    Path(ass_path).write_text(head + body + "\n")

# ---------------------------------------------------------------- shots -----
# Explicit cue -> shots mapping (cue order per script). Each cue span is split
# equally among its shots. Chapters 2/15 have no captures of their own and
# reuse hero/orientation frames.
MAPPING = {
 1: [["ch01-shot2.png","ch01-shot1.png"], ["ch01-shot1.png","ch01-shot3.png"]],
 2: [["ch03-shot1.png"], ["ch03-shot2.png"], ["ch01-shot1.png"]],
 3: [["ch03-shot6-avatar.png"], ["ch03-shot1.png"], ["ch03-shot3.png"], ["ch03-shot4.png"]],
 4: [["ch04-shot1.png"], ["ch04-shot2.png"], ["ch04-shot4.png"], ["ch04-shot5.png"],
     ["ch04-shot5.png"], ["ch04-shot6.png"], ["ch13-shot1.png"]],
 5: [["ch05-shot1.png"], ["ch05-shot6.png"], ["ch05-shot2.png"], ["ch05-shot1.png"],
     ["ch05-shot3.png","ch05-shot4.png"], ["ch05-shot5.png"], ["ch05-shot6.png"],
     ["ch05-shot7.png"], ["ch13-shot8.png"]],
 6: [["ch06-shot6.png"], ["ch06-shot2.png"], ["ch06-shot1.png"], ["ch06-shot4.png"],
     ["ch06-shot4.png"], ["ch06-shot5.png"], ["ch13-shot3.png"]],
 7: [["ch07-shot1.png"], ["ch07-shot2.png"], ["ch07-shot3.png"], ["ch07-shot3.png"],
     ["ch07-shot5.png"], ["ch07-shot4d.png"], ["ch07-shot4c.png"], ["ch01-shot2.png"]],
 8: [["ch08-shot1.png"], ["ch08-shot2.png"], ["ch08-shot3.png"], ["ch08-shot4.png"],
     ["ch08-shot5.png"], ["ch08-shot6.png"], ["ch13-shot1.png"]],
 9: [["ch09-shot1.png"], ["ch09-shot2.png"], ["ch09-shot3.png"], ["ch09-shot4a.png"],
     ["ch13-shot18.png"]],
 10: [["ch10-shot1.png"], ["ch10-shot3.png"], ["ch10-shot2.png"], ["ch10-shot1.png"],
      ["ch13-shot21.png"]],
 11: [["ch11-shot1.png"], ["ch11-shot2a.png"], ["ch11-shot4a.png","ch11-shot4b.png"],
      ["ch11-shot5.png"], ["ch13-shot17.png"]],
 12: [["ch12-shot1.png"], ["ch12-shot2.png"], ["ch12-shot5.png"],
      ["ch12-shot4a.png","ch12-shot4d.png","ch12-shot4g.png"], ["ch13-shot15.png"]],
 13: [["ch08-shot1.png","ch13-shot1.png"],
      ["ch13-shot2.png","ch13-shot3.png","ch13-shot4.png","ch13-shot5.png","ch13-shot6.png","ch13-shot7.png","ch13-shot8.png"],
      ["ch13-shot9.png","ch13-shot10.png"], ["ch13-shot11.png"],
      ["ch13-shot12.png","ch13-shot13.png"], ["ch13-shot14.png","ch13-shot15.png"],
      ["ch13-shot16.png","ch13-shot17.png"],
      ["ch13-shot18.png","ch13-shot19.png","ch13-shot20.png"],
      ["ch13-shot21.png","ch13-shot22.png","ch13-shot23.png"]],
 14: [["ch14-shot1.png","ch14-shot2.png","ch14-shot3.png","ch14-shot4a.png","ch14-shot4b.png"]],
 15: [["ch01-shot1.png"], ["ch13-shot8.png"], ["ch01-shot3.png"]],
}

def natural_key(p):
    return [int(s) if s.isdigit() else s for s in re.split(r"(\d+)", p.name)]

def prepare_shot(shot, wd):
    """Composite any capture onto a 1920x1080 navy frame without cropping content.
    Landscape builder shots: scaled to full width, padded top/bottom (full
    workspace edges preserved). Portrait phone crops: centred large with a
    subtle brand-blue device frame + shadow."""
    from PIL import Image, ImageDraw, ImageFilter
    out = wd / f"prep-{shot.stem}.png"
    if out.exists(): return out
    im = Image.open(shot).convert("RGB")
    canvas = Image.new("RGB", (W, H), NAVY)
    d = ImageDraw.Draw(canvas)
    d.rectangle([0, 0, 18, H], fill=BLUE)
    if im.width / im.height < 0.8:  # phone crop (raised so captions clear phone content)
        th = 940
        tw = round(im.width * th / im.height)
        ph = im.resize((tw, th), Image.LANCZOS)
        x, y = (W - tw) // 2, (H - th) // 2 - 24
        shadow = Image.new("RGB", (W, H), NAVY)
        sd = ImageDraw.Draw(shadow)
        sd.rounded_rectangle([x - 6, y + 10, x + tw + 6, y + th + 14], 48, fill=(4, 12, 30))
        canvas = Image.blend(canvas, shadow.filter(ImageFilter.GaussianBlur(10)), 0.55)
        d = ImageDraw.Draw(canvas)
        canvas.paste(ph, (x, y))
        d.rounded_rectangle([x - 3, y - 3, x + tw + 3, y + th + 3], 46, outline=BLUE, width=3)
    else:
        sc = im.resize((W, round(im.height * W / im.width)), Image.LANCZOS)
        canvas.paste(sc, (0, (H - sc.height) // 2))
    canvas.save(out)
    return out

def shot_clip(shot, dur, focal, out):
    """Punch-in: start at exact full frame, ease to 1.16x toward focal, ease back out.
    Zoom curve: smoothstep in over first 25%, hold, smoothstep out over last 20%.
    Input must already be 1920x1080 (see prepare_shot)."""
    fx, fy = focal
    tin, tout = max(dur*0.25, 0.6), max(dur*0.20, 0.5)
    ss_in = f"(3*pow(min(t/{tin:.3f},1),2)-2*pow(min(t/{tin:.3f},1),3))"
    ss_out = f"(3*pow(min(max((t-{dur-tout:.3f})/{tout:.3f},0),1),2)-2*pow(min(max((t-{dur-tout:.3f})/{tout:.3f},0),1),3))"
    z = f"(1+0.16*{ss_in}*(1-{ss_out}))"
    vf = (f"scale='iw*{z}':'ih*{z}':eval=frame,"
          f"crop={W}:{H}:x='(in_w-{W})*(0.5+({fx:.3f}-0.5)*{ss_in}*(1-{ss_out}))'"
          f":y='(in_h-{H})*(0.5+({fy:.3f}-0.5)*{ss_in}*(1-{ss_out}))',"
          f"fps={FPS},format=yuv420p")
    run(["ffmpeg","-y","-loop","1","-i",str(shot),"-t",f"{dur:.3f}","-vf",vf,
         "-c:v","libx264","-preset","medium","-crf","18","-r",str(FPS),str(out)])

def still_clip(png, dur, out):
    run(["ffmpeg","-y","-loop","1","-i",str(png),"-t",f"{dur:.3f}",
         "-vf",f"scale={W}:{H},fps={FPS},format=yuv420p",
         "-c:v","libx264","-preset","medium","-crf","18","-r",str(FPS),str(out)])

# ---------------------------------------------------------------- main ------
def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("chapter", type=int)
    ap.add_argument("--voice", default=None, help="override narration file")
    ap.add_argument("--mixed-voice", action="store_true", help="voice file already contains music bed")
    ap.add_argument("--shots-dir", default=None, help="override capture directory")
    ap.add_argument("--proof-seconds", type=float, default=None, help="truncate output (proof renders)")
    ap.add_argument("--out", default=None)
    a = ap.parse_args()
    n = a.chapter
    ch = parse_script()[n]
    WORK.mkdir(parents=True, exist_ok=True); OUTDIR.mkdir(parents=True, exist_ok=True)
    wd = WORK / f"ch{n:02d}"; wd.mkdir(exist_ok=True)

    voice = Path(a.voice) if a.voice else AUDIO / f"chapter-{n:02d}.wav"
    if not voice.exists(): sys.exit(f"Missing narration: {voice}")
    vdur = duration(voice)
    title_dur = 1.2 if n == 1 else 2.0
    end_dur = 1.5
    total_dur = title_dur + vdur + end_dur

    # cue timeline: cue fires at start of the paragraph that follows it
    cues, acc, total_w = [], 0, sum(words(t) for k, t in ch["items"] if k == "para") or 1
    pending = None
    for kind, t in ch["items"]:
        if kind == "cue": pending = t
        elif kind == "para":
            if pending is not None:
                cues.append((title_dur + vdur * acc / total_w, pending)); pending = None
            acc += words(t)
    if not cues: cues = [(title_dur, "Full workspace orientation shot.")]
    if cues[0][0] > title_dur + 0.01: cues.insert(0, (title_dur, cues[0][1]))

    # shots: explicit cue mapping, else sequential natural-sorted chapter shots
    sdir = Path(a.shots_dir) if a.shots_dir else CAPTURE
    shots = sorted(sdir.glob(f"ch{n:02d}-shot*.png"), key=natural_key) or sorted(sdir.glob("*.png"), key=natural_key)
    spans = []
    mapping = MAPPING.get(n) if not a.shots_dir else None
    for i, (t0, cue) in enumerate(cues):
        t1 = cues[i+1][0] if i+1 < len(cues) else title_dur + vdur
        if t1 - t0 < 1.2: continue
        if mapping and i < len(mapping):
            names = mapping[i]
            sub = (t1 - t0) / len(names)
            for k, nm in enumerate(names):
                sp = sdir / nm
                spans.append((t0 + k * sub, t0 + (k + 1) * sub, cue, sp if sp.exists() else None))
        else:
            shot = shots[i % len(shots)] if shots else None
            spans.append((t0, t1, cue, shot))
    if not spans: spans = [(title_dur, title_dur + vdur, cues[0][1], shots[0] if shots else None)]

    # cards
    title_png = wd / "title.png"; end_png = wd / "end.png"
    skill = ch["skill"] or "watch the finished app work"
    card_png(title_png, f"CHAPTER {n:02d}  •  SHOPKEEPER SALES & STOCK TRACKER",
             ch["title"], f"Skill: {skill}")
    ck = ch["checkpoint"] or "Pause here — check your screen matches, then press play."
    card_png(end_png, "CHECKPOINT", "Pause here", ck.replace("Pause here — ", "").capitalize())

    # video pieces. Each shot piece is extended by xf so that, after the
    # cumulative xfade pull, every shot becomes fully visible exactly at its
    # narration cue time and total length = title + voice + end card
    # (no narration tail truncation, no shot/narration drift).
    xf = 0.4
    pieces, durs = [], []
    p = wd / "p-title.mp4"; still_clip(title_png, title_dur, p); pieces.append(p); durs.append(title_dur)
    for i, (t0, t1, cue, shot) in enumerate(spans):
        d = (t1 - t0) + xf
        sp = shot
        if sp is None:
            sp = wd / f"slate-{i}.png"; slate_png(sp, f"Chapter {n} — {cue[:70]}")
        else:
            sp = prepare_shot(sp, wd)
        p = wd / f"p-shot{i:02d}.mp4"; shot_clip(sp, d, focal_for(cue), p)
        pieces.append(p); durs.append(d)
    p = wd / "p-end.mp4"; still_clip(end_png, end_dur, p); pieces.append(p); durs.append(end_dur)

    # xfade chain
    inputs, filt = [], []
    for i, p in enumerate(pieces): inputs += ["-i", str(p)]
    prev, off = "0:v", durs[0] - xf
    for i in range(1, len(pieces)):
        lab = f"v{i}"
        filt.append(f"[{prev}][{i}:v]xfade=transition=fade:duration={xf}:offset={off:.3f}[{lab}]")
        prev = lab; off += durs[i] - xf
    vlen = sum(durs) - xf * (len(pieces) - 1)

    # captions (xfade pulls the first shot xf earlier than the title boundary)
    cap_off = title_dur - xf
    ass = wd / "captions.ass"
    srt = AUDIO / f"chapter-{n:02d}.srt"
    if srt.exists() and not a.voice: srt_to_ass(srt, ass, cap_off)
    else: gen_ass(ch, vdur, cap_off, ass)
    filt.append(f"[{prev}]ass={ass}[vout]")

    # audio: voice delayed by title; bed ducked (louder on cards)
    aud_inputs, afilt = [], []
    vi = len(pieces)
    aud_inputs += ["-i", str(voice)]
    afilt.append(f"[{vi}:a]adelay={int(cap_off*1000)}:all=1,apad=whole_dur={vlen:.3f}[voice]")
    if a.mixed_voice:
        afilt.append("[voice]loudnorm=I=-16:TP=-1.5:LRA=11[aout]")
    else:
        bi = vi + 1
        aud_inputs += ["-i", str(BED)]
        afilt.append(f"[{bi}:a]atrim=0:{vlen:.3f},volume='if(lt(t,{title_dur}),0.22,if(gt(t,{vlen-end_dur:.3f}),0.22,0.11))':eval=frame,"
                     f"afade=t=in:st=0:d=0.6,afade=t=out:st={vlen-1.2:.3f}:d=1.2[bed]")
        afilt.append("[voice][bed]amix=inputs=2:duration=first:dropout_transition=0,"
                     "loudnorm=I=-16:TP=-1.5:LRA=11[aout]")

    out = Path(a.out) if a.out else OUTDIR / f"segment-{n:02d}.mp4"
    cmd = ["ffmpeg","-y"] + inputs + aud_inputs + [
        "-filter_complex", ";".join(filt + afilt),
        "-map","[vout]","-map","[aout]","-t",f"{vlen:.3f}",
        "-c:v","libx264","-preset","medium","-crf","18","-r",str(FPS),
        "-c:a","aac","-b:a","160k","-movflags","+faststart", str(out)]
    if a.proof_seconds: cmd[cmd.index("-t")+1] = f"{min(a.proof_seconds, vlen):.3f}"
    run(cmd)
    print(json.dumps(dict(segment=str(out), chapter=n, title=ch["title"],
        duration_s=round(duration(out),2), voice_s=round(vdur,2),
        shots=len(spans), captures_found=len(shots), captions=str(ass)), indent=1))

if __name__ == "__main__":
    main()
