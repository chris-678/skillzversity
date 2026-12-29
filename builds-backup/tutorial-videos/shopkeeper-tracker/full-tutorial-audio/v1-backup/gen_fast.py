import os, json, sys, time
os.environ.setdefault("COQUI_TOS_AGREED","1")
from transformers.generation.utils import GenerationMixin
GenerationMixin._validate_model_class = lambda self: None
from TTS.api import TTS
from transformers import GenerationConfig
import torch, torchaudio
base = os.path.expanduser("~/workspace/tutorial-videos/shopkeeper-tracker/full-tutorial-audio/work")
manifest = json.load(open(f"{base}/chapters.json"))
sample = os.path.expanduser("~/workspace/tutorial-videos/shopkeeper-tracker/voice-samples/chris-fresh-2026-12-17/speaker-segment-A-12.90-47.45-norm.wav")
only = [int(x) for x in sys.argv[1].split(",")] if len(sys.argv) > 1 else None
tts = TTS("tts_models/multilingual/multi-dataset/xtts_v2")
for m in tts.synthesizer.tts_model.modules():
    if hasattr(m, "generation_config") and getattr(m, "generation_config") is None:
        m.generation_config = GenerationConfig()
model = tts.synthesizer.tts_model
t0 = time.time()
gpt_cond_latent, speaker_embedding = model.get_conditioning_latents(audio_path=[sample])
print(f"latents ready {time.time()-t0:.0f}s", flush=True)
sr = tts.synthesizer.output_sample_rate
import re as _re
def synth(text, out):
    # split long paragraphs into <=240-char sentence groups (XTTS truncates >250 chars)
    sents = _re.split(r"(?<=[.!?])\s+(?=[A-Z\"])", text)
    groups = []; cur = ""
    for s_ in sents:
        if len(cur) + len(s_) + 1 <= 240: cur = (cur + " " + s_).strip()
        else:
            if cur: groups.append(cur)
            cur = s_
    if cur: groups.append(cur)
    wavs = []
    for g in groups:
        w = model.inference(g, "en", gpt_cond_latent, speaker_embedding)["wav"]
        wavs.append(torch.tensor(w))
        wavs.append(torch.zeros(int(0.12*sr)))
    torchaudio.save(out, torch.cat(wavs[:-1]).unsqueeze(0), sr)
os.makedirs(f"{base}/paras", exist_ok=True)
done = 0; words_done = 0
for ch in sorted(manifest, key=int):
    if only and int(ch) not in only: continue
    # group sentences into paragraphs
    paras = []; cur = []
    for item in manifest[ch]["seq"]:
        if item["kind"] == "sent": cur.append(item["text"])
        elif item["kind"] in ("para", "pause"):
            if cur: paras.append(" ".join(cur)); cur = []
    if cur: paras.append(" ".join(cur))
    for pi, ptext in enumerate(paras):
        out = f"{base}/paras/ch{int(ch):02d}-p{pi:02d}.wav"
        if not os.path.exists(out):
            synth(ptext, out); done += 1; words_done += len(ptext.split())
            print(f"ch{ch} p{pi} done elapsed={time.time()-t0:.0f}s words_done={words_done} :: {ptext[:50]}", flush=True)
print(f"ALL DONE paras={done} words={words_done} elapsed={time.time()-t0:.0f}s")
