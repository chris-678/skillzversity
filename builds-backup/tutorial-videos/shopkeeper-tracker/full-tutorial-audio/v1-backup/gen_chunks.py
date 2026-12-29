import os, json, sys, time
os.environ.setdefault("COQUI_TOS_AGREED","1")
from transformers.generation.utils import GenerationMixin
GenerationMixin._validate_model_class = lambda self: None
from TTS.api import TTS
from transformers import GenerationConfig
base = os.path.expanduser("~/workspace/tutorial-videos/shopkeeper-tracker/full-tutorial-audio/work")
manifest = json.load(open(f"{base}/chapters.json"))
sample = os.path.expanduser("~/workspace/tutorial-videos/shopkeeper-tracker/voice-samples/chris-fresh-2026-12-17/speaker-segment-A-12.90-47.45-norm.wav")
only = [int(x) for x in sys.argv[1].split(",")] if len(sys.argv) > 1 else None
tts = TTS("tts_models/multilingual/multi-dataset/xtts_v2")
for m in tts.synthesizer.tts_model.modules():
    if hasattr(m, "generation_config") and getattr(m, "generation_config") is None:
        m.generation_config = GenerationConfig()
t0 = time.time(); done = 0
for ch in sorted(manifest, key=int):
    if only and int(ch) not in only: continue
    si = 0
    for item in manifest[ch]["seq"]:
        if item["kind"] != "sent": continue
        out = f"{base}/chunks/ch{int(ch):02d}-s{si:02d}.wav"
        if not os.path.exists(out):
            tts.tts_to_file(text=item["text"], speaker_wav=sample, language="en", file_path=out)
            done += 1
            print(f"ch{ch} s{si} done elapsed={time.time()-t0:.0f}s :: {item['text'][:60]}", flush=True)
        si += 1
print(f"ALL DONE generated={done} elapsed={time.time()-t0:.0f}s")
