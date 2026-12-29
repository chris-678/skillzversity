import os, json, subprocess, re, sys
sys.path.insert(0, os.path.expanduser("~/workspace/tutorial-videos/shopkeeper-tracker/full-tutorial-audio/work-v2"))
from pipeline import caption_chunks, write_srt, ffprobe_dur, parse_script, BASE, WORK

state = json.load(open(f"{WORK}/state.json"))
chapters = parse_script()
order = sorted(state, key=int)

# narration-full.wav with 1.2s chapter gaps
inputs = []; filters = []; labels = []
starts = {}; t = 0.0
for k, chn in enumerate(order):
    inputs += ["-i", f"{BASE}/chapter-{int(chn):02d}.wav"]
    gap = 1.2 if k < len(order)-1 else 0.0
    filters.append(f"[{k}]apad=pad_dur={gap}[a{k}]"); labels.append(f"[a{k}]")
    starts[chn] = t; t += state[chn]["duration"] + gap
fc = ";".join(filters) + ";" + "".join(labels) + f"concat=n={len(labels)}:v=0:a=1[out]"
subprocess.run(["ffmpeg","-y","-v","error"]+inputs+["-filter_complex",fc,"-map","[out]",f"{BASE}/narration-full.wav"], check=True)
full_dur = ffprobe_dur(f"{BASE}/narration-full.wav")
print(f"narration-full.wav {full_dur:.2f}s")

# full captions
cues = []
for chn in order:
    seq = chapters[int(chn)]["seq"]
    for tm in state[chn]["timings"]:
        cues += caption_chunks(seq[tm["para"]][1], starts[chn]+tm["start"], starts[chn]+tm["end"])
write_srt(f"{BASE}/captions-full.srt", cues)
print(f"captions-full.srt {len(cues)} cues")

# YouTube chapter markers
def ts(x): return f"{int(x//60):02d}:{int(x%60):02d}"
with open(f"{BASE}/chapter-markers.txt","w") as f:
    for chn in order:
        f.write(f"{ts(starts[chn])} {state[chn]['title']}\n")
print("chapter-markers.txt written")

# mixed master: bed trim narration+5, fade out last 5s, bed ~18dB under voice, loudnorm -16/-1.3
def loudnorm_measure(path, extra=""):
    out = subprocess.run(["ffmpeg","-i",path,"-af",f"loudnorm=I=-16:TP=-1.3:LRA=11:print_format=json{extra}","-f","null","-"], capture_output=True).stderr.decode()
    m = re.search(r"\{[^{}]*\"input_i\"[^{}]*\}", out, re.S)
    return json.loads(m.group(0))

vox = loudnorm_measure(f"{BASE}/narration-full.wav")
print("voice I:", vox["input_i"])
bed_dur = full_dur + 5
# measure bed over same span
subprocess.run(["ffmpeg","-y","-v","error","-i",f"{BASE}/music-bed-extended.wav","-t",str(bed_dur),"-ar","48000","-ac","2",f"{WORK}/bed-trim.wav"], check=True)
bed = loudnorm_measure(f"{WORK}/bed-trim.wav")
gain = (float(vox["input_i"]) - 18) - float(bed["input_i"])
print(f"bed I: {bed['input_i']} gain {gain:.1f} dB")
subprocess.run(["ffmpeg","-y","-v","error","-i",f"{BASE}/narration-full.wav","-i",f"{WORK}/bed-trim.wav",
  "-filter_complex", f"[1]volume={gain:.2f}dB,afade=t=out:st={full_dur:.2f}:d=5[bed];[0]apad=pad_dur=5[vox];[vox][bed]amix=inputs=2:duration=first:normalize=0[out]",
  "-map","[out]", f"{WORK}/mix-full.wav"], check=True)
m1 = loudnorm_measure(f"{WORK}/mix-full.wav")
print("mix pass1:", m1["input_i"], m1["input_tp"])
subprocess.run(["ffmpeg","-y","-v","error","-i",f"{WORK}/mix-full.wav","-af",
  f"loudnorm=I=-16:TP=-1.3:LRA=11:measured_I={m1['input_i']}:measured_TP={m1['input_tp']}:measured_LRA={m1['input_lra']}:measured_thresh={m1['input_thresh']}:offset={m1['target_offset']}:linear=true",
  "-ar","48000","-ac","2", f"{BASE}/narration-master-mixed.wav"], check=True)
fin = loudnorm_measure(f"{BASE}/narration-master-mixed.wav")
mdur = ffprobe_dur(f"{BASE}/narration-master-mixed.wav")
print(f"master {mdur:.2f}s I={fin['input_i']} TP={fin['input_tp']} LRA={fin['input_lra']}")
subprocess.run(["ffmpeg","-y","-v","error","-i",f"{BASE}/narration-master-mixed.wav","-codec:a","libmp3lame","-b:a","192k",f"{BASE}/narration-master-mixed.mp3"], check=True)

# append master info to manifest
with open(f"{BASE}/timing-manifest.md","a") as f:
    f.write(f"\n## Mixed master\n\n- narration-full.wav: {full_dur:.1f}s ({ts(full_dur)})\n")
    f.write(f"- narration-master-mixed.wav: {mdur:.1f}s ({ts(mdur)}), integrated {fin['input_i']} LUFS, true peak {fin['input_tp']} dBTP, LRA {fin['input_lra']} LU\n")
    f.write(f"- Music bed: music-bed-extended.wav trimmed to narration + 5s, gain {gain:.1f} dB (bed ~18 dB under voice), 5s end fade\n")
    f.write(f"- captions-full.srt: {len(cues)} cues timed to narration-full.wav; per-chapter chapter-XX.srt alongside\n")
    f.write(f"- chapter-markers.txt: YouTube chapter timestamps\n")
print("done")
