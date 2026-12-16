#!/usr/bin/env python3
"""VO placement + synthesized music bed, ducked under narration. 55s."""
import numpy as np, subprocess, os, wave

SR=48000; DUR=55.0; N=int(DUR*SR)
ROOT=os.path.expanduser("~/workspace/goals/skillzversity-custom-lms/files/marketing-video-2-2026-12-15")
AU=os.path.join(ROOT,"work","audio")

def read_wav(p):
    w=wave.open(p); n=w.getnframes(); ch=w.getnchannels()
    d=np.frombuffer(w.readframes(n),dtype=np.int16).astype(np.float64)/32768.0
    return d.reshape(-1,ch)

voice=np.zeros((N,2))
offs=[0.5,5.5,15.5,30.5,38.5,49.5]
for i,off in enumerate(offs,1):
    tmp=os.path.join(AU,f"vo{i}.wav")
    subprocess.run(["ffmpeg","-y","-v","error","-i",os.path.join(AU,f"vo{i}.mp3"),
                    "-ac","2","-ar",str(SR),tmp],check=True)
    seg=read_wav(tmp)
    s=int(off*SR); e=min(N,s+len(seg))
    voice[s:e]+=seg[:e-s]
    print(f"vo{i} at {off}s len {len(seg)/SR:.2f}")

# ---- music synth (105 BPM, C-G-Am-F) ----
BPM=105.0; BEAT=60.0/BPM; BAR=4*BEAT
def f(m): return 440.0*2**((m-69)/12)
CHORDS=[([48,55,60,64,67],36),([47,55,59,62,67],43),([45,57,60,64,69],45),([41,53,57,60,65],41)]
def lp(x,a):
    y=np.empty_like(x); acc=0.0
    for i in range(len(x)): acc+=a*(x[i]-acc); y[i]=acc
    return y
def pad(midi,dur):
    t=np.arange(int(dur*SR))/SR; fr=f(midi); sig=np.zeros_like(t)
    for d in (-4.0,0.0,4.0):
        ph=2*np.pi*fr*2**(d/1200.0)*t
        sig+=np.sin(ph)+0.35*np.sin(2*ph)+0.12*np.sin(3*ph)
    sig/=3.0; sig=lp(sig,0.06)
    env=np.minimum(1.0,t/0.6)*np.minimum(1.0,(dur-t)/0.5)
    return sig*np.clip(env,0,1)
def pluck(midi,dur=0.55):
    t=np.arange(int(dur*SR))/SR; fr=f(midi)
    sig=np.sin(2*np.pi*fr*t)+0.5*np.sin(4*np.pi*fr*t)+0.22*np.sin(6*np.pi*fr*t)+0.08*np.sin(8*np.pi*fr*t)
    return sig*np.exp(-t*7.0)
def bass(midi,dur):
    t=np.arange(int(dur*SR))/SR; fr=f(midi)
    sig=np.sin(2*np.pi*fr*t)+0.25*np.sin(4*np.pi*fr*t)
    env=np.minimum(1.0,t/0.02)*np.minimum(1.0,(dur-t)/0.08)
    return sig*np.clip(env,0,1)
def kick(dur=0.22):
    t=np.arange(int(dur*SR))/SR; fr=45+75*np.exp(-t*30)
    return np.sin(np.cumsum(2*np.pi*fr/SR))*np.exp(-t*14)
def hat(dur=0.05,seed=1):
    rng=np.random.default_rng(seed); t=np.arange(int(dur*SR))/SR
    x=rng.standard_normal(len(t)); x=x-np.convolve(x,np.ones(8)/8,mode="same")
    return x*np.exp(-t*60)*0.5

music=np.zeros((N,2))
def add(sig,start,vol=1.0,pan=0.0):
    s=int(start*SR); e=min(N,s+len(sig))
    if e<=s: return
    l=vol*(1-pan*0.4); r=vol*(1+pan*0.4)
    music[s:e,0]+=sig[:e-s]*l; music[s:e,1]+=sig[:e-s]*r

bar=0; t=0.0
while t<DUR:
    notes,bassm=CHORDS[(bar//2)%4]
    # structure: 0-5 intro (pads only, soft), 49+ lift (brighter, extra pluck octave)
    intro = t<5.0; lift = t>=48.5
    pv = 0.16 if intro else (0.24 if lift else 0.20)
    for i,m in enumerate(notes):
        add(pad(m,BAR*1.02),t,vol=pv,pan=(-0.3 if i%2==0 else 0.3))
    if not intro:
        add(bass(bassm,BEAT*0.9),t,vol=0.30)
        add(bass(bassm,BEAT*0.9),t+2*BEAT,vol=0.26)
        add(kick(),t,vol=0.5); add(kick(),t+2*BEAT,vol=0.42)
        for b in range(4):
            add(hat(seed=bar*4+b),t+b*BEAT+BEAT/2,vol=0.16)
        arp=[notes[2]+12,notes[3]+12,notes[4]+12,notes[3]+12]
        for b in range(4):
            add(pluck(arp[b]),t+b*BEAT,vol=0.13 if not lift else 0.17,pan=(-0.2 if b%2==0 else 0.2))
        if lift:
            for b in range(4):
                add(pluck(arp[b]+12),t+b*BEAT+BEAT/2,vol=0.07,pan=0.1)
    t+=BAR; bar+=1

# fades
fi=int(1.5*SR); fo=int(2.5*SR)
music[:fi]*=np.linspace(0,1,fi)[:,None]
music[-fo:]*=np.linspace(1,0,fo)[:,None]

# ---- ducking: voice envelope -> gain reduction ----
mono=np.abs(voice).max(axis=1)
# smooth envelope (attack/release via one-pole both directions approx)
env=np.zeros(N); acc=0.0
a_att=1-np.exp(-1/(0.01*SR)); a_rel=1-np.exp(-1/(0.25*SR))
for i in range(N):
    a=a_att if mono[i]>acc else a_rel
    acc+=a*(mono[i]-acc); env[i]=acc
# normalize env to 0..1 speech presence
pres=np.clip(env/0.08,0,1)
pres=lp(pres,0.002)
duck_db=-24.0  # music reduction target while speaking (relative)
gain=1.0-(1.0-10**(duck_db/20))*pres
music_ducked=music*gain[:,None]

mix=voice*0.95+music_ducked*0.55
# safety soft clip
mix=np.tanh(mix*1.1)/np.tanh(1.1)
out=os.path.join(AU,"mix_raw.wav")
w=wave.open(out,"wb"); w.setnchannels(2); w.setsampwidth(2); w.setframerate(SR)
w.writeframes((np.clip(mix,-1,1)*32767).astype(np.int16).tobytes()); w.close()
print("wrote",out)
# report duck ratio in a speech window 17-20s
seg_v=np.sqrt((voice[int(17*SR):int(20*SR)]**2).mean())
seg_m=np.sqrt((music_ducked[int(17*SR):int(20*SR)]**2).mean())*0.55
print(f"voice RMS {20*np.log10(seg_v):.1f} dB, music RMS {20*np.log10(seg_m):.1f} dB, ratio {20*np.log10(seg_m/seg_v):.1f} dB")
