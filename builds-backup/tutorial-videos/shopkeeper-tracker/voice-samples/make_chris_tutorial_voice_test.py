import os, re, subprocess, sys
os.environ.setdefault("COQUI_TOS_AGREED", "1")
from transformers.generation.utils import GenerationMixin
GenerationMixin._validate_model_class = lambda self: None
from TTS.api import TTS
from transformers import GenerationConfig

sample = os.path.expanduser("~/workspace/goals/youtube-side-hustle-channel/files/the-architect-lagos-2049/narrated/chris-voice-sample-clean.mp3")
outdir = os.path.expanduser("~/workspace/tutorial-videos/shopkeeper-tracker/voice-samples/chris-voice-test-2026-12-17")
os.makedirs(outdir, exist_ok=True)
text = """Welcome to Skillzversity. In this tutorial, we are building a simple sales and stock tracker for a small shop. Do not worry if this is your first time. I will explain every step slowly, and I will tell you what each button does before we click it. First, look at the dashboard. It shows today's sales, today's profit, low-stock warnings, and recent sales. When a customer buys two bottles of cola at one dollar seventy-five each, the total is three dollars fifty. The app reduces the stock, updates profit, and saves the sale for you. Let us build it step by step."""
sents = re.split(r'(?<=[.!?])\s+', text.strip())
chunks=[]; cur=""
for s in sents:
    if len(cur)+len(s)+1<=220:
        cur=(cur+" "+s).strip()
    else:
        if cur: chunks.append(cur)
        cur=s
if cur: chunks.append(cur)
print(f"{len(chunks)} chunks", flush=True)
tts = TTS("tts_models/multilingual/multi-dataset/xtts_v2")
for m in tts.synthesizer.tts_model.modules():
    if hasattr(m, "generation_config") and getattr(m, "generation_config") is None:
        m.generation_config = GenerationConfig()
for i,c in enumerate(chunks):
    out=f"{outdir}/chunk-{i:02d}.wav"
    if os.path.exists(out):
        print("skip", i, flush=True); continue
    tts.tts_to_file(text=c, speaker_wav=sample, language="en", file_path=out)
    print("done", i, flush=True)
list_path=f"{outdir}/concat.txt"
with open(list_path,"w") as f:
    for i in range(len(chunks)):
        f.write(f"file '{outdir}/chunk-{i:02d}.wav'\n")
mp3=f"{outdir}/chris-tutorial-voice-test.mp3"
subprocess.run(["ffmpeg","-y","-f","concat","-safe","0","-i",list_path,"-af","loudnorm=I=-16:TP=-1.5:LRA=11","-codec:a","libmp3lame","-b:a","160k",mp3], check=True)
print("TEST DONE", mp3, flush=True)
