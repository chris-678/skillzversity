import os, json
os.environ.setdefault("COQUI_TOS_AGREED", "1")
import numpy as np
from transformers.generation.utils import GenerationMixin
GenerationMixin._validate_model_class = lambda self: None
from TTS.api import TTS
from transformers import GenerationConfig
base = os.path.expanduser("~/workspace/tutorial-videos/shopkeeper-tracker/voice-samples/chris-fresh-2026-12-17")
files = {
    "refA": f"{base}/speaker-segment-A-12.90-47.45-norm.wav",
    "refB": f"{base}/speaker-segment-B-53.43-95.05-norm.wav",
    "outA": f"{base}/chris-fresh-voice-test-variant-A.mp3",
    "outB": f"{base}/chris-fresh-voice-test-variant-B.mp3",
    "dec13sample": os.path.expanduser("~/workspace/goals/youtube-side-hustle-channel/files/the-architect-lagos-2049/narrated/chris-voice-sample-clean.mp3"),
    "dec13test": os.path.expanduser("~/workspace/tutorial-videos/shopkeeper-tracker/voice-samples/chris-voice-test-2026-12-17/chris-tutorial-voice-test.mp3"),
}
tts = TTS("tts_models/multilingual/multi-dataset/xtts_v2")
model = tts.synthesizer.tts_model
for m in model.modules():
    if hasattr(m, "generation_config") and getattr(m, "generation_config") is None:
        m.generation_config = GenerationConfig()
embs = {}
for name, path in files.items():
    if not os.path.exists(path):
        print("missing", name, path); continue
    _, emb = model.get_conditioning_latents(audio_path=[path], max_ref_length=30, gpt_cond_len=6, gpt_cond_chunk_len=6, sound_norm_refs=False)
    v = emb.detach().cpu().numpy().reshape(-1).astype(np.float64)
    v = v / (np.linalg.norm(v) + 1e-12)
    embs[name] = v
    print("emb", name, v.shape)
sims = {}
for a in embs:
    for b in embs:
        if a < b:
            sims[f"{a}-{b}"] = float(np.dot(embs[a], embs[b]))
print(json.dumps(sims, indent=2))
with open(f"{base}/speaker-similarity.json", "w") as f:
    json.dump(sims, f, indent=2)
