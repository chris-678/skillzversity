import os, re, subprocess
os.environ.setdefault("COQUI_TOS_AGREED", "1")
from transformers.generation.utils import GenerationMixin
GenerationMixin._validate_model_class = lambda self: None
from TTS.api import TTS
from transformers import GenerationConfig

base = os.path.expanduser("~/workspace/tutorial-videos/shopkeeper-tracker/voice-samples/chris-fresh-2026-12-17")
variants = [
    ("A", f"{base}/speaker-segment-A-12.90-47.45-norm.wav", "12.90-47.45s"),
    ("B", f"{base}/speaker-segment-B-53.43-95.05-norm.wav", "53.43-95.05s"),
]
text = """Welcome to Skillzversity. In this tutorial, we are building a simple sales and stock tracker for a small shop. I will explain every step slowly, and I will tell you what each button does before we click it. First, look at the dashboard. It shows today's sales, today's profit, low-stock warnings, and recent sales. When a customer buys two bottles of cola at one dollar seventy-five each, the total is three dollars fifty. The app reduces the stock, updates profit, and saves the sale for you. If a product is running low, the app warns you early. If a customer buys on credit, we save the name and amount in the credit book. When the customer pays, we mark it paid, and the dashboard updates. By the end of this lesson, you will understand widgets, layout, state, lists, forms, calculations, and navigation. Let us build it step by step."""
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
for i,c in enumerate(chunks): print(i, len(c), c[:80], flush=True)

tts = TTS("tts_models/multilingual/multi-dataset/xtts_v2")
for m in tts.synthesizer.tts_model.modules():
    if hasattr(m, "generation_config") and getattr(m, "generation_config") is None:
        m.generation_config = GenerationConfig()

for label, sample, ts in variants:
    outdir = f"{base}/variant-{label}"
    os.makedirs(outdir, exist_ok=True)
    print(f"VARIANT {label} sample={sample} timestamps={ts}", flush=True)
    for i,c in enumerate(chunks):
        out=f"{outdir}/chunk-{i:02d}.wav"
        if os.path.exists(out):
            print("skip", label, i, flush=True); continue
        tts.tts_to_file(text=c, speaker_wav=sample, language="en", file_path=out)
        print("done", label, i, flush=True)
    list_path=f"{outdir}/concat.txt"
    with open(list_path,"w") as f:
        for i in range(len(chunks)):
            f.write(f"file '{outdir}/chunk-{i:02d}.wav'\n")
    mp3=f"{base}/chris-fresh-voice-test-variant-{label}.mp3"
    subprocess.run(["ffmpeg","-y","-v","error","-f","concat","-safe","0","-i",list_path,"-af","loudnorm=I=-16:TP=-1.5:LRA=11","-codec:a","libmp3lame","-b:a","160k",mp3], check=True)
    print("VARIANT DONE", label, mp3, flush=True)
print("ALL VARIANTS DONE", flush=True)
