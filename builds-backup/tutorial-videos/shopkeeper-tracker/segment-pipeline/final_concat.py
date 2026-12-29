#!/usr/bin/env python3
"""Final assembly after all 15 segments exist: full video + YouTube chapters + 45s Short + thumbnail.

Usage: python3 final_concat.py [--segments-dir DIR]
Outputs (~/workspace/your_files/shopkeeper-segments/):
  shopkeeper-tutorial-full.mp4, youtube-chapters.txt, shopkeeper-short-45s.mp4, thumbnail.png
"""
import argparse, re, subprocess, sys
from pathlib import Path

ROOT = Path.home() / "workspace/tutorial-videos/shopkeeper-tracker"
OUT = Path.home() / "workspace/your_files/shopkeeper-segments"
SCRIPT = ROOT / "full-tutorial-script-v2-detailed.md"
CAPTURE = ROOT / "full-tutorial-capture"
W, H = 1920, 1080
BLUE, NAVY, ORANGE, WHITE, MUTED = (11,61,255), (10,31,68), (255,122,0), (255,255,255), (190,200,220)
FONT_B = "/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf"
FONT_R = "/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf"

def run(cmd):
    r = subprocess.run(cmd, capture_output=True, text=True)
    if r.returncode != 0: sys.exit(f"FAILED {' '.join(cmd[:6])}...\n{r.stderr[-2500:]}")
    return r

def dur(p):
    return float(run(["ffprobe","-v","error","-show_entries","format=duration","-of","csv=p=0",str(p)]).stdout.strip())

def titles():
    text = SCRIPT.read_text()
    return {int(m.group(1)): m.group(2).strip()
            for m in re.finditer(r"## Chapter (\d+) — (.+?) \(\d+:\d+\)", text)}

def main():
    ap = argparse.ArgumentParser(); ap.add_argument("--segments-dir", default=str(OUT)); a = ap.parse_args()
    sd = Path(a.segments_dir)
    segs = [sd / f"segment-{i:02d}.mp4" for i in range(1, 16)]
    missing = [s.name for s in segs if not s.exists()]
    if missing: sys.exit(f"Missing segments: {missing}")
    tt = titles()
    lst = sd / "concat-list.txt"
    lst.write_text("\n".join(f"file '{s}'" for s in segs) + "\n")
    full = sd / "shopkeeper-tutorial-full.mp4"
    run(["ffmpeg","-y","-f","concat","-safe","0","-i",str(lst),"-c","copy",
         "-movflags","+faststart",str(full)])
    # YouTube chapter markers from real segment durations
    t, lines = 0.0, []
    for i, s in enumerate(segs, 1):
        mm, ss = int(t//60), int(t%60)
        lines.append(f"{mm:02d}:{ss:02d} {tt.get(i, f'Chapter {i}')}")
        t += dur(s)
    (sd / "youtube-chapters.txt").write_text("\n".join(lines) + "\n")
    # 45s Short: segment-01 hook, vertical 1080x1920 with blurred pad
    short = sd / "shopkeeper-short-45s.mp4"
    run(["ffmpeg","-y","-i",str(segs[0]),"-t","45",
         "-vf","split[a][b];[a]scale=1080:1920:force_original_aspect_ratio=increase,crop=1080:1920,boxblur=24:2[bg];"
               "[b]scale=1080:-2[fg];[bg][fg]overlay=(W-w)/2:(H-h)/2,format=yuv420p",
         "-c:v","libx264","-preset","medium","-crf","18","-r","30","-c:a","aac","-b:a","160k",str(short)])
    # Thumbnail from first ch01 capture (or navy slate)
    from PIL import Image, ImageDraw, ImageFont
    shots = sorted(CAPTURE.glob("ch01-shot*.png"))
    img = Image.new("RGB", (1280, 720), NAVY)
    if shots:
        shot = Image.open(shots[0]).convert("RGB")
        shot.thumbnail((760, 720))
        img.paste(shot, (500, (720 - shot.height)//2))
        d = ImageDraw.Draw(img); d.rectangle([0, 0, 560, 720], fill=NAVY)
    d = ImageDraw.Draw(img)
    d.rectangle([0, 0, 14, 720], fill=BLUE); d.rectangle([48, 120, 140, 130], fill=ORANGE)
    f1 = ImageFont.truetype(FONT_B, 64); f2 = ImageFont.truetype(FONT_B, 44); f3 = ImageFont.truetype(FONT_R, 32)
    y = 160
    for ln in ["BUILD A", "SHOPKEEPER", "APP"]:
        d.text((48, y), ln, font=f1, fill=WHITE); y += 76
    d.text((48, y + 8), "NO CODE • FLUTTERFLOW", font=f2, fill=(140, 170, 255))
    d.text((48, 640), "SKILLZVERSITY", font=f3, fill=MUTED)
    img.save(sd / "thumbnail.png")
    print(f"full={full} ({dur(full):.1f}s)\nchapters={sd/'youtube-chapters.txt'}\nshort={short}\nthumbnail={sd/'thumbnail.png'}")

if __name__ == "__main__":
    main()
