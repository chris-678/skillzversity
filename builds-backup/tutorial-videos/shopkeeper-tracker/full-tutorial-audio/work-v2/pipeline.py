#!/usr/bin/env python3
"""Sample B narration production for Shopkeeper v2 script, chapter by chapter."""
import os, re, json, subprocess, sys, difflib
from concurrent.futures import ThreadPoolExecutor

BASE = os.path.expanduser("~/workspace/tutorial-videos/shopkeeper-tracker/full-tutorial-audio")
WORK = f"{BASE}/work-v2"
SCRIPT = os.path.expanduser("~/workspace/tutorial-videos/shopkeeper-tracker/full-tutorial-script-v2-detailed.md")
VOICE = "avocado_v2:qvd_02126"
TARGET_WPM = 135.0
os.makedirs(f"{WORK}/paras", exist_ok=True)

def parse_script():
    text = open(SCRIPT).read()
    # cut production notes
    text = text.split("## Production notes")[0]
    chapters = {}
    parts = re.split(r"^## Chapter (\d+) — (.+?) \(\d+:\d+\)\s*$", text, flags=re.M)
    # parts: [pre, num, title, body, num, title, body...]
    for i in range(1, len(parts), 3):
        num = int(parts[i]); title = parts[i+1].strip(); body = parts[i+2]
        seq = []  # ("para", text) or ("pause",)
        for block in re.split(r"\n\s*\n", body):
            b = block.strip()
            if not b: continue
            if b.startswith("**Skill"): continue
            if b.startswith("[SCREEN"): continue
            if b == "[PAUSE]":
                seq.append(("pause",)); continue
            if b.startswith("---"): continue
            b = b.replace("\n", " ")
            b = re.sub(r"\s+", " ", b).strip()
            seq.append(("para", b))
        chapters[num] = {"title": title, "seq": seq}
    return chapters

def words_of(t):
    return len([w for w in re.split(r"\s+", t) if re.search(r"[A-Za-z0-9]", w)])

def ffprobe_dur(f):
    return float(subprocess.check_output(["ffprobe","-v","error","-show_entries","format=duration","-of","csv=p=0",f]).strip())

def render_para(ch, idx, text, speed=100):
    out = f"{WORK}/paras/ch{ch:02d}-p{idx:02d}.mp3"
    if os.path.exists(out) and os.path.getsize(out) > 1000:
        return out
    r = subprocess.run(["/opt/hatch/bin/tts","speak","--voice",VOICE,"--language","en",
                        "--speed",str(speed),"--output",out,"--text-stdin"],
                       input=text.encode(), capture_output=True)
    if r.returncode != 0 or not os.path.exists(out):
        raise RuntimeError(f"TTS failed ch{ch} p{idx}: {r.stderr.decode()[:300]}")
    return out

def tempo_wav(mp3, text, out_wav):
    """Decode, trim head, tempo-correct to TARGET_WPM."""
    raw = out_wav.replace(".wav", "-raw.wav")
    subprocess.run(["ffmpeg","-y","-v","error","-i",mp3,"-ar","48000","-ac","2",raw], check=True)
    d = ffprobe_dur(raw); w = words_of(text)
    wpm = w / d * 60
    factor = TARGET_WPM / wpm  # atempo >1 speeds up; slow fast speech down to target
    factor = max(0.75, min(1.2, factor))
    subprocess.run(["ffmpeg","-y","-v","error","-i",raw,"-filter:a",
                    f"atrim=start=0.05,asetpts=PTS-STARTPTS,atempo={factor:.4f}", out_wav], check=True)
    return ffprobe_dur(out_wav), wpm, factor

NUM = {"zero":"0","one":"1","two":"2","three":"3","four":"4","five":"5","six":"6","seven":"7","eight":"8","nine":"9","ten":"10",
"eleven":"11","twelve":"12","thirteen":"13","fourteen":"14","fifteen":"15","sixteen":"16","seventeen":"17","eighteen":"18","nineteen":"19",
"twenty":"20","thirty":"30","forty":"40","fifty":"50","sixty":"60","seventy":"70","eighty":"80","ninety":"90","hundred":"100"}
def norm_words(text):
    text = text.lower().replace("’","'").replace("…"," ")
    text = re.sub(r"[^a-z0-9' ]", " ", text)
    out = []
    for w in text.split():
        w = w.strip("'")
        if not w: continue
        out.append(NUM.get(w, w))
    # merge compound numbers: "20 4" -> "24", "1 50" stays split (handled by digit merge of tens+ones)
    merged = []; i = 0
    while i < len(out):
        if i+1 < len(out) and out[i] in ("20","30","40","50","60","70","80","90") and out[i+1] in list("123456789"):
            merged.append(str(int(out[i]) + int(out[i+1]))); i += 2
        else:
            merged.append(out[i]); i += 1
    return merged

_whisper = None
def stt_chapter(ch, wav, expected_text):
    global _whisper
    import numpy as np
    from faster_whisper import WhisperModel
    if _whisper is None:
        _whisper = WhisperModel("base", device="cpu", compute_type="int8")
    raw = subprocess.run(["ffmpeg","-v","error","-i",wav,"-ar","16000","-ac","1","-f","f32le","-"], capture_output=True).stdout
    audio = np.frombuffer(raw, dtype=np.float32)
    segments, info = _whisper.transcribe(audio, word_timestamps=True, vad_filter=True)
    heard = []
    for seg in segments:
        for w in (seg.words or []):
            for nw in norm_words(w.word):
                heard.append((nw, w.start))
    ew = norm_words(expected_text); hw = [w for w, _ in heard]
    sm = difflib.SequenceMatcher(a=ew, b=hw, autojunk=False)
    garbles = []
    for tag, i1, i2, j1, j2 in sm.get_opcodes():
        if tag in ("replace","delete") and (i2-i1) >= 3:
            ts = heard[j1][1] if j1 < len(heard) else 0
            garbles.append({"t": round(ts,1), "expected": " ".join(ew[i1:i2]), "heard": " ".join(hw[j1:j2])})
    return {"match": round(sm.ratio()*100,1), "expected_words": len(ew), "heard_words": len(hw), "garbles": garbles}

def fmt_srt_time(s):
    h = int(s//3600); m = int(s%3600//60); sec = s%60
    return f"{h:02d}:{m:02d}:{sec:06.3f}".replace(".", ",")

def caption_chunks(text, start, end):
    """Split paragraph into <=84-char caption cues, time proportional to chars."""
    sentences = re.split(r"(?<=[.!?])\s+", text)
    cues = []
    cur = ""
    for s in sentences:
        if len(cur) + 1 + len(s) <= 84:
            cur = (cur + " " + s).strip()
        else:
            if cur: cues.append(cur)
            # long sentence: split on commas/semicolons
            if len(s) > 84:
                parts = re.split(r"(?<=[,;])\s+", s); cur = ""
                for p in parts:
                    if len(cur) + 1 + len(p) <= 84: cur = (cur + " " + p).strip()
                    else:
                        if cur: cues.append(cur)
                        cur = p
            else:
                cur = s
    if cur: cues.append(cur)
    total = sum(len(c) for c in cues) or 1
    out = []; t = start
    for c in cues:
        d = (end - start) * len(c) / total
        out.append((t, t + d, c)); t += d
    return out

def wrap2(text):
    if len(text) <= 42: return text
    words = text.split(); l1 = ""; l2 = ""
    for w in words:
        if len(l1) + 1 + len(w) <= 42: l1 = (l1 + " " + w).strip()
        else: l2 = (l2 + " " + w).strip()
    return l1 + "\n" + l2

def write_srt(path, cues):
    with open(path, "w") as f:
        for i, (a, b, t) in enumerate(cues, 1):
            f.write(f"{i}\n{fmt_srt_time(a)} --> {fmt_srt_time(b)}\n{wrap2(t)}\n\n")

def build_chapter(ch, cdata, force_rerender_paras=()):
    seq = cdata["seq"]
    paras = [(i, item[1]) for i, item in enumerate(seq) if item[0] == "para"]
    # render in parallel (3 workers), chapter order preserved
    def job(pi):
        i, t = pi
        mp3 = render_para(ch, i, t)
        wav = f"{WORK}/paras/ch{ch:02d}-p{i:02d}.wav"
        d, wpm, fac = tempo_wav(mp3, t, wav)
        return i, wav, d, wpm, fac
    with ThreadPoolExecutor(max_workers=3) as ex:
        results = {r[0]: r for r in ex.map(job, paras)}
    # assemble with gaps
    inputs = []; filters = []; labels = []
    timings = []; t = 0.0
    para_idx_list = [i for i, _ in paras]
    for k, i in enumerate(para_idx_list):
        _, wav, d, wpm, fac = results[i]
        inputs += ["-i", wav]
        # gap after: 1.4 if next seq item is pause, else 0.6 (0 after last)
        gap = 0.0
        if k < len(para_idx_list) - 1:
            gap = 1.4 if seq[i+1][0] == "pause" else 0.6
        filters.append(f"[{k}]apad=pad_dur={gap}[a{k}]")
        labels.append(f"[a{k}]")
        timings.append({"para": i, "start": round(t, 3), "end": round(t + d, 3),
                        "duration": round(d, 3), "words": words_of(seq[i][1]),
                        "raw_wpm": round(wpm,1), "tempo": round(fac,3), "gap_after": gap})
        t += d + gap
    out_wav = f"{BASE}/chapter-{ch:02d}.wav"
    fc = ";".join(filters) + ";" + "".join(labels) + f"concat=n={len(labels)}:v=0:a=1[out]"
    subprocess.run(["ffmpeg","-y","-v","error"] + inputs + ["-filter_complex", fc, "-map", "[out]", out_wav], check=True)
    dur = ffprobe_dur(out_wav)
    # captions for chapter
    cues = []
    for tm in timings:
        cues += caption_chunks(seq[tm["para"]][1], tm["start"], tm["end"])
    write_srt(f"{BASE}/chapter-{ch:02d}.srt", cues)
    return out_wav, dur, timings, cues

def main():
    lo, hi = int(sys.argv[1]), int(sys.argv[2])
    chapters = parse_script()
    state_path = f"{WORK}/state.json"
    state = json.load(open(state_path)) if os.path.exists(state_path) else {}
    for ch in range(lo, hi+1):
        cdata = chapters[ch]
        print(f"== Chapter {ch}: {cdata['title']}", flush=True)
        out_wav, dur, timings, cues = build_chapter(ch, cdata)
        expected = " ".join(item[1] for item in cdata["seq"] if item[0] == "para")
        stt = stt_chapter(ch, out_wav, expected)
        print(f"   dur={dur:.1f}s STT match={stt['match']}% garbles={len(stt['garbles'])}", flush=True)
        for g in stt["garbles"]:
            print(f"   GARBLE @{g['t']}s exp=\"{g['expected']}\" heard=\"{g['heard']}\"", flush=True)
        # re-render garbled paragraphs once (map garble time to paragraph)
        rerendered = []
        if stt["garbles"]:
            bad_paras = set()
            for g in stt["garbles"]:
                for tm in timings:
                    if tm["start"] - 1 <= g["t"] <= tm["end"] + 1:
                        bad_paras.add(tm["para"])
            for pi in sorted(bad_paras):
                mp3 = f"{WORK}/paras/ch{ch:02d}-p{pi:02d}.mp3"
                os.rename(mp3, mp3 + ".v1")
                text = cdata["seq"][pi][1]
                # split into sentences, render each, concat raw then tempo
                sents = [s for s in re.split(r"(?<=[.!?])\s+", text) if s.strip()]
                parts = []
                for si, s in enumerate(sents):
                    sp = f"{WORK}/paras/ch{ch:02d}-p{pi:02d}-s{si}.mp3"
                    subprocess.run(["/opt/hatch/bin/tts","speak","--voice",VOICE,"--language","en",
                                    "--speed","95","--output",sp,"--text-stdin"],
                                   input=s.encode(), capture_output=True, check=True)
                    sw = sp.replace(".mp3", ".wav")
                    subprocess.run(["ffmpeg","-y","-v","error","-i",sp,"-ar","48000","-ac","2",
                                    "-filter:a","atrim=start=0.05,asetpts=PTS-STARTPTS,apad=pad_dur=0.25",sw], check=True)
                    parts.append(sw)
                lst = f"{WORK}/paras/ch{ch:02d}-p{pi:02d}-list.txt"
                open(lst, "w").write("\n".join(f"file '{p}'" for p in parts))
                subprocess.run(["ffmpeg","-y","-v","error","-f","concat","-safe","0","-i",lst,"-c:a","libmp3lame","-b:a","192k",mp3], check=True)
                rerendered.append(pi)
                print(f"   re-rendered para {pi} sentence-split @95", flush=True)
            if rerendered:
                out_wav, dur, timings, cues = build_chapter(ch, cdata)
                stt2 = stt_chapter(ch, out_wav, expected)
                print(f"   after re-render: match={stt2['match']}% garbles={len(stt2['garbles'])}", flush=True)
                stt = stt2
        state[str(ch)] = {"title": cdata["title"], "duration": round(dur,3),
                          "words": sum(words_of(i[1]) for i in cdata["seq"] if i[0]=="para"),
                          "timings": timings, "stt": stt, "rerendered_paras": rerendered}
        json.dump(state, open(state_path, "w"), indent=1)
        write_manifest(state)
    print("batch done", flush=True)

def write_manifest(state):
    lines = ["# Shopkeeper Tutorial — Narration Timing Manifest (v2, Sample B)", "",
             "Voice: Sample B (clear mid-range male). Pace target 135 wpm per paragraph (tempo-corrected).",
             "Chapter gap in narration-full.wav: 1.2s. Paragraph gaps: 0.6s (1.4s at scripted [PAUSE]).", ""]
    t = 0.0
    rows = []
    for chn in sorted(state, key=int):
        s = state[chn]
        rows.append((int(chn), t, t + s["duration"], s))
        t += s["duration"] + 1.2
    lines += ["## Chapters", "", "| Ch | Title | Start | End | Duration | Words | STT match |", "|---|---|---|---|---|---|---|"]
    def ts(x): return f"{int(x//60)}:{x%60:05.2f}"
    for chn, a, b, s in rows:
        lines.append(f"| {chn} | {s['title']} | {ts(a)} | {ts(b)} | {s['duration']:.1f}s | {s['words']} | {s['stt']['match']}% |")
    lines += ["", f"Total narration (incl. chapter gaps): {ts(t-1.2)} ({t-1.2:.1f}s)", ""]
    lines += ["## Paragraph timings (within chapter)", ""]
    for chn, a, b, s in rows:
        lines.append(f"### Chapter {chn} — {s['title']} (starts {ts(a)} in full narration)")
        lines.append("")
        lines.append("| Para | Start (ch) | End (ch) | Start (full) | Words |")
        lines.append("|---|---|---|---|---|")
        for tm in s["timings"]:
            lines.append(f"| {tm['para']} | {ts(tm['start'])} | {ts(tm['end'])} | {ts(a+tm['start'])} | {tm['words']} |")
        if s["stt"]["garbles"]:
            lines.append("")
            lines.append("STT flags remaining:")
            for g in s["stt"]["garbles"]:
                lines.append(f"- @{g['t']}s expected \"{g['expected']}\" heard \"{g['heard']}\"")
        if s.get("rerendered_paras"):
            lines.append(f"- Re-rendered paragraphs: {s['rerendered_paras']}")
        lines.append("")
    open(f"{BASE}/timing-manifest.md", "w").write("\n".join(lines) + "\n")

if __name__ == "__main__":
    main()
