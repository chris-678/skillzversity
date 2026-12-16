#!/usr/bin/env python3
"""Synthesize an uplifting corporate-tech music bed and duck-mix it under the
Skillzversity relaunch narration. Output: mixed.wav (pre-loudnorm)."""
import numpy as np, subprocess, os, wave, struct

SR = 48000
DIR = os.path.expanduser("~/workspace/goals/skillzversity-custom-lms/files/marketing-video-2026-12-15")
WORK = os.path.join(DIR, "work", "music")
os.makedirs(WORK, exist_ok=True)

# ---- extract voice bus (existing master audio: narration + faint pad) ----
voice_wav = os.path.join(WORK, "voice.wav")
subprocess.run(["ffmpeg","-y","-v","error","-i",os.path.join(DIR,"skillzversity-relaunch-2026-12-15-1080p.mp4"),
                "-vn","-ac","2","-ar",str(SR),voice_wav], check=True)

def read_wav(p):
    w = wave.open(p); n = w.getnframes(); ch = w.getnchannels()
    data = np.frombuffer(w.readframes(n), dtype=np.int16).astype(np.float64)/32768.0
    return data.reshape(-1, ch), w.getframerate()

voice, _ = read_wav(voice_wav)
N = len(voice); DUR = N/SR
print(f"voice: {DUR:.2f}s")

# ---- music synthesis ----
BPM = 105.0
BEAT = 60.0/BPM
BAR = 4*BEAT
def f(midi): return 440.0*2**((midi-69)/12)

# C - G - Am - F, 2 bars each -> 8-bar loop
CHORDS = [
    ([48,55,60,64,67], 36),   # C:  C3 G3 C4 E4 G4 ; bass C2
    ([47,55,59,62,67], 43),   # G:  B2 G3 B3 D4 G4 ; bass G2
    ([45,57,60,64,69], 45),   # Am: A2 A3 C4 E4 A4 ; bass A2
    ([41,53,57,60,65], 41),   # F:  F2 F3 A3 C4 F4 ; bass F2
]
LOOP_BARS = 8
LOOP_LEN = LOOP_BARS*BAR

def one_pole_lp(x, a):
    y = np.empty_like(x); acc = 0.0
    for i in range(len(x)):
        acc += a*(x[i]-acc); y[i] = acc
    return y

def pad_note(midi, dur, detune=4.0):
    t = np.arange(int(dur*SR))/SR
    fr = f(midi)
    sig = np.zeros_like(t)
    for d in (-detune, 0.0, detune):
        ph = 2*np.pi*fr*2**(d/1200.0)*t
        sig += np.sin(ph) + 0.35*np.sin(2*ph) + 0.12*np.sin(3*ph)
    sig /= 3.0
    sig = one_pole_lp(sig, 0.06)
    env = np.minimum(1.0, t/0.6) * np.minimum(1.0, (dur-t)/0.5)
    return sig*np.clip(env,0,1)

def pluck(midi, dur=0.55, bright=1.0):
    t = np.arange(int(dur*SR))/SR
    fr = f(midi)
    sig = (np.sin(2*np.pi*fr*t) + 0.5*bright*np.sin(4*np.pi*fr*t)
           + 0.22*bright*np.sin(6*np.pi*fr*t) + 0.08*np.sin(8*np.pi*fr*t))
    env = np.exp(-t*7.0)
    return sig*env

def bass_note(midi, dur):
    t = np.arange(int(dur*SR))/SR
    fr = f(midi)
    sig = np.sin(2*np.pi*fr*t) + 0.25*np.sin(4*np.pi*fr*t)
    env = np.minimum(1.0, t/0.02) * np.minimum(1.0, (dur-t)/0.08)
    return sig*np.clip(env,0,1)

def kick(dur=0.22):
    t = np.arange(int(dur*SR))/SR
    fr = 45 + 75*np.exp(-t*30)
    ph = np.cumsum(2*np.pi*fr/SR)
    return np.sin(ph)*np.exp(-t*14)

def hat(dur=0.05, seed=1):
    rng = np.random.default_rng(seed)
    x = rng.standard_normal(int(dur*SR))
    x = x - one_pole_lp(x, 0.35)  # crude highpass
    t = np.arange(len(x))/SR
    return x*np.exp(-t*90)

music = np.zeros((N,2))
def add(sig, start_s, gain=1.0, pan=0.0):
    i0 = int(start_s*SR); i1 = min(N, i0+len(sig))
    if i0 >= N or i1 <= 0: return
    seg = sig[:i1-i0]*gain
    l = np.cos((pan+1)*np.pi/4); r = np.sin((pan+1)*np.pi/4)
    music[i0:i1,0] += seg*l; music[i0:i1,1] += seg*r

rng = np.random.default_rng(7)
bar = 0
t0 = 0.0
while t0 < DUR + BAR:
    ci = (bar//2) % 4
    notes, bass = CHORDS[ci]
    # structure: intro build (bars 0-1 pads only), full after, CTA lift near 101s
    intro = bar < 2
    lift = t0 >= 100.0
    # pads (each 2-bar chord)
    if bar % 2 == 0:
        for j, m in enumerate(notes):
            add(pad_note(m, 2*BAR+0.3), t0, gain=0.16, pan=-0.25+0.12*j)
    if not intro:
        # bass on 1 and 3 (+ soft octave pop on 4.5 in lift)
        add(bass_note(bass, BEAT*0.95), t0, gain=0.30)
        add(bass_note(bass, BEAT*0.95), t0+2*BEAT, gain=0.26)
        if lift:
            add(bass_note(bass+12, BEAT*0.5), t0+3.5*BEAT, gain=0.12)
        # gentle kick quarters, hats offbeat 8ths
        for b in range(4):
            add(kick(), t0+b*BEAT, gain=0.20)
            add(hat(seed=bar*4+b), t0+(b+0.5)*BEAT, gain=0.05, pan=0.15)
        # plucked arpeggio: 8ths, chord tones up, sparkle octave in lift
        arp = [notes[2], notes[3], notes[4], notes[3], notes[2], notes[4], notes[3], notes[2]]
        for s in range(8):
            g = 0.10 if s % 2 == 0 else 0.075
            add(pluck(arp[s]+12), t0+s*BEAT/2, gain=g, pan=-0.2+0.05*s)
            if lift and s % 2 == 0:
                add(pluck(arp[s]+24, bright=0.6), t0+s*BEAT/2, gain=0.035, pan=0.25)
    else:
        # intro: sparse plucks only
        for s in (0, 3, 5):
            add(pluck(notes[2]+12), t0+s*BEAT/2, gain=0.07, pan=-0.1)
    bar += 1; t0 = bar*BAR

# resolve: final tonic pad swell under end card
add(pad_note(60, 4.0), DUR-4.2, gain=0.10)
add(pad_note(64, 4.0), DUR-4.2, gain=0.08, pan=0.2)

# ---- ducking envelope from voice ----
mono = voice.mean(axis=1)
hop = int(0.01*SR)
rms = np.array([np.sqrt(np.mean(mono[i:i+hop]**2)+1e-12) for i in range(0, N, hop)])
# smooth: attack fast, release slow (on the duck amount)
duck = np.clip((rms-0.012)/0.05, 0, 1)
sm = np.zeros_like(duck); acc = 0.0
for i, v in enumerate(duck):
    a = 0.35 if v > acc else 0.045
    acc += a*(v-acc); sm[i] = acc
duck_full = np.repeat(sm, hop)[:N]
if len(duck_full) < N: duck_full = np.pad(duck_full, (0, N-len(duck_full)), mode='edge')

# music level: -13 dB rel voice in gaps, ducked to ~-23 dB under speech
voice_rms = np.sqrt(np.mean(mono**2))
mus_rms = np.sqrt(np.mean(music**2))
base_gain = (voice_rms*10**(-13/20)) / mus_rms
gain_curve = base_gain*(1.0 - 0.68*duck_full)   # -10 dB additional duck under speech
# fades
t = np.arange(N)/SR
fade_in = np.clip(t/1.5, 0, 1); fade_in = fade_in*fade_in*(3-2*fade_in)
fade_out = np.clip((DUR-t)/2.5, 0, 1); fade_out = fade_out*fade_out*(3-2*fade_out)
gain_curve *= fade_in*fade_out
music *= gain_curve[:,None]

mix = voice + music
peak = np.max(np.abs(mix))
print(f"pre-norm peak {peak:.3f} ({20*np.log10(peak):.2f} dBFS), music base gain {base_gain:.3f}")

out = os.path.join(WORK, "mixed.wav")
w = wave.open(out, 'wb'); w.setnchannels(2); w.setsampwidth(2); w.setframerate(SR)
w.writeframes((np.clip(mix,-1,1)*32767).astype(np.int16).tobytes()); w.close()
print("wrote", out)

# quick segment stats
for name, a, b in [("intro",0,9),("mid",45,55),("cta",101,111)]:
    seg = mix[int(a*SR):int(b*SR)]
    print(name, f"RMS {20*np.log10(np.sqrt(np.mean(seg**2))+1e-12):.1f} dBFS peak {20*np.log10(np.max(np.abs(seg))+1e-12):.1f}")
