#!/usr/bin/env python3
"""Mix voice paras onto timeline + soft generated music bed -> final mp4 with loudnorm."""
import json, subprocess, sys
import numpy as np

timings = json.load(open("beats/timings.json"))
TOTAL = timings["total"]

# --- music bed: soft warm pad loop (generated, royalty-free by construction) ---
sr = 44100
def pad(freqs, dur, sr=sr):
    t = np.arange(int(dur * sr)) / sr
    y = np.zeros_like(t)
    for f in freqs:
        y += 0.5 * np.sin(2 * np.pi * f * t) + 0.18 * np.sin(2 * np.pi * f * 2 * t) + 0.06 * np.sin(2 * np.pi * f * 3 * t)
    env = np.minimum(1, np.minimum(t / 2.5, (dur - t) / 2.5))
    return y * env
chords = [[110.0, 164.81, 261.63, 329.63], [87.31, 174.61, 261.63, 349.23],
          [130.81, 196.0, 261.63, 392.0], [98.0, 196.0, 246.94, 392.0]]
loop = np.concatenate([pad(c, 8) for c in chords])
loop = loop / np.max(np.abs(loop)) * 0.5
import wave
with wave.open("music_loop.wav", "wb") as wf:
    wf.setnchannels(1); wf.setsampwidth(2); wf.setframerate(sr)
    wf.writeframes((loop * 32767).astype(np.int16).tobytes())
print("music loop written", file=sys.stderr)

paras = [it for it in timings["timeline"] if it["kind"] == "para"]
inputs = []
fc = []
for i, p in enumerate(paras):
    inputs += ["-i", p["file"]]
    ms = int(p["start"] * 1000)
    fc.append(f"[{i}:a]aresample=44100,adelay={ms}|{ms}[v{i}]")
mix_in = "".join(f"[v{i}]" for i in range(len(paras)))
fc.append(f"{mix_in}amix=inputs={len(paras)}:normalize=0[voice]")
fc.append(f"[{len(paras)}:a]aloop=loop=-1:size=1411200,atrim=0:{TOTAL},volume=0.10[music]")
fc.append("[voice][music]amix=inputs=2:normalize=0,alimiter=limit=0.95[mix]")
cmd = ["ffmpeg", "-y"] + inputs + ["-i", "music_loop.wav", "-filter_complex", ";".join(fc),
       "-map", "[mix]", "-t", str(TOTAL), "-c:a", "pcm_s16le", "voice_music.wav"]
subprocess.run(cmd, check=True, stderr=subprocess.DEVNULL)
print("voice+music mixed", file=sys.stderr)

# two-pass loudnorm to -14 LUFS
out = subprocess.run(["ffmpeg", "-i", "voice_music.wav", "-af",
                      "loudnorm=I=-14:TP=-1.5:LRA=11:print_format=json", "-f", "null", "-"],
                     capture_output=True, text=True)
import re
m = re.search(r"\{[^{}]*\"input_i\"[^{}]*\}", out.stderr, re.S)
stats = json.loads(m.group(0))
print("measured", stats["input_i"], "LUFS", file=sys.stderr)
ln = (f"loudnorm=I=-14:TP=-1.5:LRA=11:measured_I={stats['input_i']}:measured_TP={stats['input_tp']}"
      f":measured_LRA={stats['input_lra']}:measured_thresh={stats['input_thresh']}:offset={stats['target_offset']}:linear=true")
subprocess.run(["ffmpeg", "-y", "-i", "video_silent.mp4", "-i", "voice_music.wav",
                "-filter_complex", f"[1:a]{ln}[a]", "-map", "0:v", "-map", "[a]",
                "-c:v", "copy", "-c:a", "aac", "-b:a", "160k", "-movflags", "+faststart",
                "ai-chat-app-tutorial.mp4"], check=True, stderr=subprocess.DEVNULL)
print("final mp4 written", file=sys.stderr)
