import json, sys
from transformers import pipeline
asr = pipeline("automatic-speech-recognition", model="openai/whisper-tiny.en", return_timestamps=True)
for audio, out in [("variant-A-stt.wav", "transcript-variant-A.json"), ("variant-B-stt.wav", "transcript-variant-B.json")]:
    print("TRANSCRIBING", audio, flush=True)
    result = asr(audio)
    with open(out, "w") as f:
        json.dump(result, f, indent=2)
    print(audio, result.get("text", ""), flush=True)
    for c in result.get("chunks", []):
        print(c.get("timestamp"), c.get("text", "").strip(), flush=True)
print("STT DONE", flush=True)
