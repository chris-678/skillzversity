# Chris fresh tutorial voice test — 2026-12-17

## Verdict needed from Chris

Chris rejected the interim Dec 13-sample test ("This isn't my voice"). That Dec 13 voice is **not** presented as acceptable here. Sample B remains the standing tutorial voice until Chris approves a fresh-sample test.

Two fresh variants were generated from Chris's 2026-12-17 recording. Chris should judge identity by ear:

- **Variant A** — generated from Segment A, **12.90–47.45s** (Welcome → dashboard/cola/app-saves-sale). Cleaner intelligibility and steadier pace in STT.
- **Variant B** — generated from Segment B, **53.43–95.05s** (low-stock/credit-book → skills recap → "Let us build it step by step"). Closer to the fresh reference by XTTS speaker-embedding cosine, but slower and less clean in STT.

Reference clips of Chris's actual voice segments are included so the generated variants can be compared directly against the source segments.

## Files

- Variant A test: `chris-fresh-voice-test-variant-A.mp3` — 66.741s, 1,335,885 bytes, MP3 mono 48 kHz, integrated loudness -16.71 LUFS, true peak -1.91 dBTP.
- Variant B test: `chris-fresh-voice-test-variant-B.mp3` — 78.688s, 1,574,925 bytes, MP3 mono 48 kHz, integrated loudness -16.58 LUFS, true peak -1.90 dBTP.
- Reference Segment A (Chris's real voice): `reference-segment-A-12.90-47.45.mp3` — 34.550s, 692,685 bytes.
- Reference Segment B (Chris's real voice): `reference-segment-B-53.43-95.05.mp3` — 41.620s, 834,285 bytes.
- Cleaned full recording: `chris-fresh-full-clean.mp3` — 93.800s, 1,877,805 bytes; WAV master `chris-fresh-full-clean-norm.wav`.
- Speaker WAV references used by XTTS: `speaker-segment-A-12.90-47.45-norm.wav`, `speaker-segment-B-53.43-95.05-norm.wav`.
- Transcripts: `transcript-original.json`, `transcript-variant-A.json`, `transcript-variant-B.json`.
- Speaker similarity: `speaker-similarity.json`.

## Source recording and cleaning

Input: `~/workspace/user/files/Voice_over_3_94oy.m4a` — AAC stereo, 44.1 kHz, 97.361s, 1,189,950 bytes, about 97.8 kb/s. Original loudness measured about -17.72 LUFS integrated, +0.43 dBTP true peak, LRA 6.20 LU.

Cleaning was deliberately light to protect identity:
- Trimmed leading/trailing silence for the full cleaned version (1.30–95.10s kept).
- Converted to mono 24 kHz WAV for XTTS.
- Applied only a 70 Hz high-pass and gentle loudness/peak control; no heavy denoise, no pitch/formant processing.
- Segment boundaries were chosen at sentence pauses from silence detection and checked against the script order. The consent line was excluded from both speaker references.

Segment rationale:
- Segment A starts after the consent pause at 12.90s with the teaching greeting and covers the dashboard/cola explanation. This is the most direct tutorial-opening delivery.
- Segment B starts at 53.43s for the low-stock/credit-book/skills-recap portion and ends at the final speech end, 95.05s. This captures Chris's later steady teaching cadence and closing line.

## Intelligibility verification

Local Whisper tiny.en STT was used. It is a small model, so brand-name and homophone errors are expected; the key check is whether the tutorial content survives.

Original recording STT recovered the full intended script in order, including consent, dashboard, cola $1.75 × 2 = $3.50, low-stock warning, credit book, skills recap, and "Let us build it step by step." Whisper's original-file timestamps were coarse (0–92s and 92–96s chunks), so segment boundaries rely mainly on silence pauses plus script order.

Variant A STT was near-complete:
- Correctly recovered the welcome, tutorial purpose, dashboard items, cola $1.75/$3.50, stock/profit update, low-stock warning, credit line, skills list including navigation, and closing line.
- Minor STT errors: "credit box" for "credit book"; "we market paid" for "we mark it paid." These may be STT mishearings rather than generation errors, but Chris should listen to those two phrases.

Variant B STT was intelligible but weaker:
- Recovered the main tutorial flow, cola math, stock/profit update, low-stock warning, credit book, and closing build line.
- Errors/weak spots: "Welcome to this university" for "Welcome to Skillzversity"; "recent sales" heard as "reasons"; "buys" heard as "provides"; "navigation" not recovered; final "Let us" partially lost. Variant B is also much slower (78.688s vs A 66.741s for the same text).

## Speaker-identity check (supporting metric only)

XTTS speaker-embedding cosine similarities (higher = closer in the model's speaker space; Chris's ear remains the decision):

- Reference A vs Reference B: **0.926** (same speaker, consistent segments).
- Variant A vs Reference A: **0.570**; Variant A vs Reference B: **0.579**.
- Variant B vs Reference A: **0.610**; Variant B vs Reference B: **0.657**.
- Rejected Dec 13 test vs fresh Reference A/B: **0.302 / 0.322**.
- Fresh Variant A/B vs Dec 13 sample: **0.419 / 0.413**.

Interpretation: both fresh variants are much closer to Chris's fresh recording than the rejected Dec 13 test was. By embedding alone, Variant B is closer to Chris's fresh voice; by clarity and pace, Variant A is stronger. Chris should choose by identity first, then clarity.

## Generation details

- Engine: local Coqui XTTS v2 via `~/workspace/voice-clone/venv/bin/python`.
- Method: cached conditioning latents per segment (`get_conditioning_latents`, max_ref_length=30, gpt_cond_len=12), then chunk inference with temperature 0.65, repetition_penalty 5.0, top_k 50, top_p 0.85, speed 1.0.
- Test text: Shopkeeper intro covering welcome, step-by-step promise, dashboard, cola $1.75 × 2 = $3.50, stock/profit update, low-stock warning, credit book, paid update, skills recap, and "Let us build it step by step."
- Chunk durations: A = 10.17 + 9.28 + 6.22 + 12.49 + 11.09 + 5.61 + 11.88s. B = 8.35 + 12.21 + 7.98 + 16.81 + 11.37 + 5.39 + 16.58s.

## Caveats

- XTTS identity is approximate; the embedding metric supports the fresh variants over the rejected Dec 13 test, but only Chris can say whether either sounds like him.
- Variant B's slower pace may make it feel less like Chris's teaching delivery even if timbre is closer. If Chris prefers B's timbre, regenerate B with a slightly faster speed or shorter chunks before any tutorial use.
- If Chris prefers A's clarity but wants stronger identity, next step is a Variant C using a combined reference (A opening + B closing) or a fresh 30-second sample recorded closer to the phone with less room echo.
- Nothing was posted publicly. Sample B remains the standing tutorial voice until Chris approves one of these fresh variants.
