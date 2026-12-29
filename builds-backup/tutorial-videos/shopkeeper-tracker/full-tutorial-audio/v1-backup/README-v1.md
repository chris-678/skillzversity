# V1 narration renders (superseded 2026-12-17 15:08 EST)

Chris redirected the Shopkeeper tutorial to a super-detailed v2 script (~3,400-4,000 words). Rendering from the v1/finalized-2137-word script was stopped.

Preserved here: paragraph renders completed before the stop (paras/), both chapter manifests (chapters-old.json = 2,110-word draft parse; chapters.json = 2,137-word finalized parse), pipeline scripts (parse_script.py, gen_fast.py, gen_chunks.py, assemble.py, stt_check.py), and generation logs.

Pipeline notes for v2:
- Voice: XTTS v2, Chris Variant A reference speaker-segment-A-12.90-47.45-norm.wav, conditioning latents precomputed once, paragraph chunks split to <=240 chars (XTTS truncates above 250).
- Measured CPU speed: ~5-6 s/word single process (4 threads). torch.compile was slower; two parallel processes OOM (6 GB limit). Plan v2 render time accordingly (~5-6 h for ~3,700 words).
- Assemble: 0.45s paragraph gaps, 0.8s [PAUSE], 1.2s chapter gaps; two-pass loudnorm to -16 LUFS / TP -1.3 dB.
- STT: faster-whisper base via numpy input (av decode path is broken in this venv).
- music-bed-extended.wav (in full-tutorial-audio/) is a 35-min carry-over loop: first-10s swell once, 2.5s crossfades of the 10-45s segment, no end fade yet — trim to narration+5s and add 4s fade at v2 rebuild. Preview mix: bed at volume 0.14 under voice.
