import os, re, subprocess, time
os.environ.setdefault("COQUI_TOS_AGREED", "1")
import numpy as np
from scipy.io import wavfile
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
    if len(cur)+len(s)+1<=180:
        cur=(cur+" "+s).strip()
    else:
        if cur: chunks.append(cur)
        cur=s
if cur: chunks.append(cur)
print(f"{len(chunks)} chunks", flush=True)
for i,c in enumerate(chunks): print(i, len(c), c[:90], flush=True)

tts = TTS("tts_models/multilingual/multi-dataset/xtts_v2")
model = tts.synthesizer.tts_model
for m in model.modules():
    if hasattr(m, "generation_config") and getattr(m, "generation_config") is None:
        m.generation_config = GenerationConfig()

for label, sample, ts in variants:
    outdir = f"{base}/variant-{label}"
    os.makedirs(outdir, exist_ok=True)
    print(f"VARIANT {label} sample={sample} timestamps={ts}", flush=True)
    t0=time.time()
    gpt_cond_latent, speaker_embedding = model.get_conditioning_latents(audio_path=[sample], max_ref_length=30, gpt_cond_len=12, gpt_cond_chunk_len=6, sound_norm_refs=False)
    print(f"latents {label} {time.time()-t0:.1f}s", flush=True)
    for i,c in enumerate(chunks):
        out=f"{outdir}/chunk-{i:02d}.wav"
        if os.path.exists(out):
            print("skip", label, i, flush=True); continue
        t1=time.time()
        result = model.inference(c, "en", gpt_cond_latent, speaker_embedding, temperature=0.65, length_penalty=1.0, repetition_penalty=5.0, top_k=50, top_p=0.85, speed=1.0, enable_text_splitting=False)
        wav = np.asarray(result["wav"], dtype=np.float32)
        wav = np.clip(wav, -1.0, 1.0)
        wavfile.write(out, 24000, (wav*32767).astype(np.int16))
        print(f"done {label} {i} {time.time()-t1:.1f}s dur={len(wav)/24000:.2f}s", flush=True)
    list_path=f"{outdir}/concat.txt"
    with open(list_path,"w") as f:
        for i in range(len(chunks)):
            f.write(f"file '{outdir}/chunk-{i:02d}.wav'\n")
    mp3=f"{base}/chris-fresh-voice-test-variant-{label}.mp3"
    subprocess.run(["ffmpeg","-y","-v","error","-f","concat","-safe","0","-i",list_path,"-af","loudnorm=I=-16:TP=-1.5:LRA=11","-codec:a","libmp3lame","-b:a","160k",mp3], check=True)
    print("VARIANT DONE", label, mp3, flush=True)
print("ALL VARIANTS DONE", flush=True)
