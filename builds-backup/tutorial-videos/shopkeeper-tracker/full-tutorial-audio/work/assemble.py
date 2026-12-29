import os, json, subprocess, re, sys
BASE = os.path.expanduser("~/workspace/tutorial-videos/shopkeeper-tracker/full-tutorial-audio")
WORK = f"{BASE}/work"
manifest = json.load(open(f"{WORK}/chapters.json"))
SR = 48000

def run(cmd):
    r = subprocess.run(cmd, capture_output=True, text=True)
    if r.returncode != 0:
        print("ERR", " ".join(cmd[:6]), r.stderr[-800:]); raise SystemExit(1)
    return r

def dur(path):
    r = run(["ffprobe","-v","error","-show_entries","format=duration","-of","csv=p=0",path])
    return float(r.stdout.strip())

def loudnorm_measure(path):
    r = subprocess.run(["ffmpeg","-i",path,"-af","loudnorm=print_format=json","-f","null","-"], capture_output=True, text=True)
    m = re.search(r"\{\s*\"input_i\".*?\}", r.stderr, re.S)
    return json.loads(m.group(0))

def loudnorm_apply(inp, out, target_i=-16.0, target_tp=-1.3):
    meas = loudnorm_measure(inp)
    af = (f"loudnorm=I={target_i}:TP={target_tp}:LRA=11:measured_I={meas['input_i']}:measured_TP={meas['input_tp']}"
          f":measured_LRA={meas['input_lra']}:measured_thresh={meas['input_thresh']}:offset={meas['target_offset']}:linear=true")
    run(["ffmpeg","-y","-i",inp,"-af",af,"-ar",str(SR),"-ac","1","-c:a","pcm_s16le",out])
    return meas

os.makedirs(f"{WORK}/proc", exist_ok=True)
results = {}
for ch in sorted(manifest, key=int):
    chn = int(ch)
    seq = manifest[ch]["seq"]
    # process chunks: resample + trim silence both ends
    parts = []  # (path, gap_after) — paragraph files from gen_fast.py
    pi = 0; pending = False
    for item in seq:
        if item["kind"] == "sent":
            pending = True
        elif item["kind"] in ("para", "pause"):
            if pending:
                raw = f"{WORK}/paras/ch{chn:02d}-p{pi:02d}.wav"
                proc = f"{WORK}/proc/ch{chn:02d}-p{pi:02d}.wav"
                if not os.path.exists(proc):
                    run(["ffmpeg","-y","-i",raw,"-af",
                         "aresample=48000,silenceremove=start_periods=1:start_threshold=-45dB:start_silence=0.05,"
                         "areverse,silenceremove=start_periods=1:start_threshold=-45dB:start_silence=0.05,areverse",
                         "-ac","1","-c:a","pcm_s16le",proc])
                parts.append([proc, 0.45]); pi += 1; pending = False
            if item["kind"] == "pause" and parts:
                parts[-1][1] = 0.8
    if pending:
        raw = f"{WORK}/paras/ch{chn:02d}-p{pi:02d}.wav"
        proc = f"{WORK}/proc/ch{chn:02d}-p{pi:02d}.wav"
        if not os.path.exists(proc):
            run(["ffmpeg","-y","-i",raw,"-af",
                 "aresample=48000,silenceremove=start_periods=1:start_threshold=-45dB:start_silence=0.05,"
                 "areverse,silenceremove=start_periods=1:start_threshold=-45dB:start_silence=0.05,areverse",
                 "-ac","1","-c:a","pcm_s16le",proc])
        parts.append([proc, 0.45])
    if parts: parts[-1][1] = 0.25
    # concat with silences
    inputs = []; fc = []; labels = []
    idx = 0
    for path, gap in parts:
        inputs += ["-i", path]
        fc.append(f"[{idx}:a]aresample={SR},aformat=sample_fmts=s16:channel_layouts=mono[a{idx}]"); labels.append(f"[a{idx}]"); idx += 1
        if gap > 0:
            inputs += ["-f","lavfi","-t",str(gap),"-i",f"anullsrc=r={SR}:cl=mono"]
            fc.append(f"[{idx}:a]aformat=sample_fmts=s16:channel_layouts=mono[a{idx}]"); labels.append(f"[a{idx}]"); idx += 1
    fc.append("".join(labels) + f"concat=n={idx}:v=0:a=1[out]")
    raw_ch = f"{WORK}/raw/chapter-{chn:02d}-raw.wav"
    run(["ffmpeg","-y",*inputs,"-filter_complex",";".join(fc),"-map","[out]","-c:a","pcm_s16le",raw_ch])
    name = f"chapter-{chn:02d}.wav"
    out = f"{BASE}/{name}"
    meas_before = loudnorm_apply(raw_ch, out)
    meas_after = loudnorm_measure(out)
    results[chn] = {"file": name, "duration": dur(out), "words": manifest[ch]["words"],
                    "words_table": manifest[ch]["target"].get("words_table"),
                    "target_start": manifest[ch]["target"].get("start_s"),
                    "lufs": float(meas_after["input_i"]), "tp": float(meas_after["input_tp"])}
    print(f"ch{chn:02d} dur={results[chn]['duration']:.1f}s LUFS={results[chn]['lufs']} TP={results[chn]['tp']}", flush=True)

# narration-full with 1.2s gaps
inputs = []; fc = []; labels = []; idx = 0
order = sorted(results)
for i, chn in enumerate(order):
    inputs += ["-i", f"{BASE}/{results[chn]['file']}"]
    fc.append(f"[{idx}:a]aformat=sample_fmts=s16:channel_layouts=mono[a{idx}]"); labels.append(f"[a{idx}]"); idx += 1
    if i < len(order)-1:
        inputs += ["-f","lavfi","-t","1.2","-i",f"anullsrc=r={SR}:cl=mono"]
        fc.append(f"[{idx}:a]aformat=sample_fmts=s16:channel_layouts=mono[a{idx}]"); labels.append(f"[a{idx}]"); idx += 1
fc.append("".join(labels) + f"concat=n={idx}:v=0:a=1[out]")
raw_full = f"{WORK}/raw/narration-full-raw.wav"
run(["ffmpeg","-y",*inputs,"-filter_complex",";".join(fc),"-map","[out]","-c:a","pcm_s16le",raw_full])
loudnorm_apply(raw_full, f"{BASE}/narration-full.wav")
fm = loudnorm_measure(f"{BASE}/narration-full.wav")
full_dur = dur(f"{BASE}/narration-full.wav")
print(f"FULL dur={full_dur:.1f}s LUFS={fm['input_i']} TP={fm['input_tp']}")

# music bed extended: first 10s swell once, loop 10-45s segment with 2.5s crossfades
import torchaudio, torch
bed_path = os.path.expanduser("~/workspace/tutorial-videos/shopkeeper-tracker/music/tutorial-bed-45s.wav")
wav, sr = torchaudio.load(bed_path)
target_len = full_dur + 5.0
loop = wav[:, int(10*sr):]
xf = int(2.5*sr)
out_wav = wav.clone()
while out_wav.shape[1] / sr < target_len:
    tail = out_wav[:, -xf:]
    head = loop[:, :xf]
    ramp = torch.linspace(0, 1, xf).unsqueeze(0)
    mixed = tail*(1-ramp) + head*ramp
    out_wav = torch.cat([out_wav[:, :-xf], mixed, loop[:, xf:]], dim=1)
out_wav = out_wav[:, :int(target_len*sr)]
# gentle 4s fade-out at very end
fade = int(4*sr)
out_wav[:, -fade:] *= torch.linspace(1, 0, fade).unsqueeze(0)
torchaudio.save(f"{BASE}/music-bed-extended.wav", out_wav, sr)
print(f"BED dur={out_wav.shape[1]/sr:.1f}s target={target_len:.1f}s")

# timing manifest
lines = ["# Shopkeeper Full Tutorial — Timing Manifest", "",
         "Voice: Chris Variant A (XTTS v2, speaker-segment-A-12.90-47.45-norm.wav). Chapters loudness-normalized to ≈ -16 LUFS, TP ≤ -1.3 dB (two-pass loudnorm). [PAUSE] = 0.8s silence; chapter gaps in narration-full = 1.2s.", "",
         "| Ch | File | Words (script/table) | Duration | Cum. start | Script target start | WPM | LUFS | TP dB | Flag |",
         "|----|------|----------------------|----------|------------|---------------------|-----|------|-------|------|"]
cum = 0.0; flags = []
for chn in order:
    r = results[chn]
    pauses = sum(1 for x in manifest[str(chn)]["seq"] if x["kind"]=="pause")
    expected = r["words"]/135*60 + pauses*0.8
    dev = (r["duration"]-expected)/expected*100
    flag = ""
    if abs(dev) > 10: flag = f"{dev:+.0f}% vs expected"; flags.append((chn, dev))
    wpm = r["words"]/ (r["duration"]/60)
    def ts(s): return f"{int(s//60)}:{int(s%60):02d}"
    lines.append(f"| {chn} | {r['file']} | {r['words']}/{r['words_table']} | {ts(r['duration'])} | {ts(cum)} | {ts(r['target_start'])} | {wpm:.0f} | {r['lufs']:.1f} | {r['tp']:.1f} | {flag} |")
    cum += r["duration"] + 1.2
lines += ["", f"**narration-full.wav:** {full_dur:.1f}s ({int(full_dur//60)}:{int(full_dur%60):02d}), integrated {fm['input_i']} LUFS, true peak {fm['input_tp']} dB.",
          f"**music-bed-extended.wav:** {target_len:.1f}s (narration + 5s tail, 4s fade-out; first-10s swell once, 2.5s crossfade loops of the 10–45s segment). Mix note: preview mixed bed at volume 0.14 under voice (≈ -17 dB); keep bed 15–20 dB under narration.",
          "", "Script finalized after Stage 6 (2,137 narration words); chapters 8 and 13 rendered from the final text. Paragraph renders are cached by exact text for cheap future re-renders."]
if flags: lines.append("\nChapters >10% off expected duration: " + ", ".join(f"ch{c} ({d:+.0f}%)" for c,d in flags))
else: lines.append("\nNo chapter deviates >10% from its expected duration (words at 135 wpm + pauses).")
open(f"{BASE}/timing-manifest.md","w").write("\n".join(lines)+"\n")
json.dump({"chapters": results, "full_dur": full_dur, "full_lufs": fm["input_i"], "full_tp": fm["input_tp"]}, open(f"{WORK}/results.json","w"), indent=1)
print("MANIFEST WRITTEN")
