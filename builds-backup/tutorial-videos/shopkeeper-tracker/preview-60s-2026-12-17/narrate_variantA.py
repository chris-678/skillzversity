import os
os.environ.setdefault("COQUI_TOS_AGREED","1")
from transformers.generation.utils import GenerationMixin
GenerationMixin._validate_model_class = lambda self: None
from TTS.api import TTS
from transformers import GenerationConfig
scenes = [
 "Watch this. One sale, and the app already knows my profit, my stock, everything. No notebook.",
 "This is the dashboard. Today's sales, today's profit, low stock warnings, and who still owes you money.",
 "Record a sale in two taps. Two Colas, three dollars fifty. Stock drops from twenty four to twenty two. Profit updates instantly.",
 "When stock runs low, the app warns you before you run out. Restock in one tap.",
 "Sold on credit? The credit book remembers who owes you, and how much. Mark it paid when they settle.",
 "In this tutorial, you will build this exact app in FlutterFlow. No code. Let's go.",
]
sample = os.path.expanduser("~/workspace/tutorial-videos/shopkeeper-tracker/voice-samples/chris-fresh-2026-12-17/speaker-segment-A-12.90-47.45-norm.wav")
tts = TTS("tts_models/multilingual/multi-dataset/xtts_v2")
for m in tts.synthesizer.tts_model.modules():
    if hasattr(m, "generation_config") and getattr(m, "generation_config") is None:
        m.generation_config = GenerationConfig()
outdir = os.path.expanduser("~/workspace/tutorial-videos/shopkeeper-tracker/preview-60s-2026-12-17/variantA")
os.makedirs(outdir, exist_ok=True)
for i, s in enumerate(scenes):
    out = f"{outdir}/scene-{i}.wav"
    tts.tts_to_file(text=s, speaker_wav=sample, language="en", file_path=out)
    print("done", i, flush=True)
print("ALL DONE")
