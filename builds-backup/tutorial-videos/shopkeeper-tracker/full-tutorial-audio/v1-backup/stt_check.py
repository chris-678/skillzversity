import os, json, re, difflib
from faster_whisper import WhisperModel
BASE = os.path.expanduser("~/workspace/tutorial-videos/shopkeeper-tracker/full-tutorial-audio")
manifest = json.load(open(f"{BASE}/work/chapters.json"))
results = json.load(open(f"{BASE}/work/results.json"))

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
        # split hyphenated number words already handled by punct removal
        out.append(NUM.get(w, w))
    return out

# expected words per chapter (from cleaned TTS text, numbers already words -> normalized to digits)
expected = {}
for ch in sorted(manifest, key=int):
    words = []
    for item in manifest[ch]["seq"]:
        if item["kind"] == "sent": words += norm_words(item["text"])
    expected[int(ch)] = words

import subprocess, numpy as np
raw = subprocess.run(["ffmpeg","-v","error","-i",f"{BASE}/narration-full.wav","-ar","16000","-ac","1","-f","f32le","-"], capture_output=True).stdout
audio = np.frombuffer(raw, dtype=np.float32)
model = WhisperModel("base", device="cpu", compute_type="int8")
segments, info = model.transcribe(audio, word_timestamps=True, vad_filter=True)
heard = []  # (word, start)
for seg in segments:
    for w in (seg.words or []):
        for nw in norm_words(w.word):
            heard.append((nw, w.start))
print(f"transcribed words={len(heard)} lang={info.language} p={info.language_probability:.2f}")

# chapter time windows
order = sorted(results["chapters"], key=int)
windows = {}; t = 0.0
for chn in order:
    d = results["chapters"][chn]["duration"]
    windows[int(chn)] = (t, t+d); t += d + 1.2

report = ["", "## Intelligibility check (faster-whisper base, word timestamps)", ""]
overall_exp = []; overall_heard = []
garbled = []
for chn in sorted(windows):
    a, b = windows[chn]
    hw = [w for w, s in heard if a <= s < b]
    ew = expected[chn]
    overall_exp += ew; overall_heard += hw
    sm = difflib.SequenceMatcher(a=ew, b=hw, autojunk=False)
    ratio = sm.ratio()*100
    report.append(f"- Chapter {chn}: word match {ratio:.1f}% (expected {len(ew)}, heard {len(hw)})")
    heard_ts = [(w, s) for w, s in heard if a <= s < b]
    for tag, i1, i2, j1, j2 in sm.get_opcodes():
        if tag in ("replace", "delete") and (i2-i1) >= 3:
            ts = heard_ts[j1][1] if j1 < len(heard_ts) else a
            garbled.append((chn, ts, " ".join(ew[i1:i2]), " ".join(hw[j1:j2])))
sm = difflib.SequenceMatcher(a=overall_exp, b=overall_heard, autojunk=False)
report.append(f"- **Overall word match: {sm.ratio()*100:.1f}%** ({len(overall_exp)} expected words)")
report.append("")
if garbled:
    report.append("### Lines flagged for possible re-render (≥3 consecutive mismatched words)")
    for chn, ts, exp, got in garbled:
        report.append(f"- Ch {chn} @ {int(ts//60)}:{int(ts%60):02d} — expected: \"{exp}\" / heard: \"{got}\"")
else:
    report.append("No garbled spans of 3+ consecutive words found.")
report.append("")
report.append("Note: Whisper normalizes numbers/punctuation; minor homophone or digit-form differences are not counted as garbles. Flagged spans are candidates for spot-listening and re-render.")
open(f"{BASE}/work/stt-report.md","w").write("\n".join(report)+"\n")
print("\n".join(report))
