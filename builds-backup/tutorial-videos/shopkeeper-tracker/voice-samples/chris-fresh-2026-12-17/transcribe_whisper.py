import json, sys
from transformers import pipeline

audio = sys.argv[1]
out = sys.argv[2]
asr = pipeline("automatic-speech-recognition", model="openai/whisper-tiny.en", chunk_length_s=30, return_timestamps=True)
result = asr(audio)
with open(out, "w") as f:
    json.dump(result, f, indent=2)
print(result.get("text", "")[:2000])
print("\nCHUNKS:")
for c in result.get("chunks", []):
    print(c.get("timestamp"), c.get("text", "").strip())
