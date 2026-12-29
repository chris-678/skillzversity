# Shopkeeper tutorial — segment assembly pipeline

One chapter = one segment (15 segments). Each segment can be assembled and delivered
the moment that chapter's narration + captures land — no waiting for the full set.

## Run one segment

```
cd ~/workspace/tutorial-videos/shopkeeper-tracker/segment-pipeline
python3 assemble_segment.py <chapter-number>
```

Output: `~/workspace/your_files/shopkeeper-segments/segment-XX.mp4`
(1920×1080, 30 fps, H.264 CRF 18, AAC 160k, faststart).

## What a segment contains

1. **Title card (2s; 1.2s for Chapter 1)** — navy #0A1F44, brand-blue #0B3DFF edge,
   chapter number, chapter title, and the chapter's skill line from the script.
2. **Narration** — `full-tutorial-audio/chapter-XX.wav` (Sample B), starting after the title card.
3. **Music bed** — `full-tutorial-audio/music-bed-extended.wav` sliced to segment length,
   ducked to ~0.11 (≈ −19 dB) under the voice, raised to 0.22 on the cards, faded in/out.
   Final mix loudness-normalized to −16 LUFS, true peak −1.5 dB.
4. **Captures** — `full-tutorial-capture/chXX-shotN.png`, sequenced by the script's
   `[SCREEN]` cues: each cue starts at the narration paragraph that follows it
   (timed by word share of the chapter audio). Each shot gets a subtle punch-in:
   the frame drifts from centre toward the panel the cue names (Pages/left rail,
   Properties/Actions right, canvas centre, Test Mode phone) with smoothstep easing,
   scaled 1.2× so no workspace edge is ever cropped out of the source framing.
   0.4s crossfades between shots. If a chapter has fewer captures than cues, shots
   cycle; if none exist yet, a labelled "CAPTURE PENDING" slate is used so the
   pipeline still renders (re-run when captures land).
5. **Captions (burned in)** — from `full-tutorial-audio/chapter-XX.srt` when present;
   otherwise generated from the script's narration paragraphs, timed by word share,
   ≤11 words per line. Style matches the delivered 60s preview (DejaVu Sans 44 bold,
   white, dark outline, bottom-safe margins).
6. **Checkpoint end card (1.5s)** — "Pause here" + the chapter's checkpoint sentence
   from the script ("your screen should now show …").

## Inputs expected per chapter

| Input | Path | Notes |
|---|---|---|
| Voice | `full-tutorial-audio/chapter-XX.wav` | voice only (no bed) |
| Captions | `full-tutorial-audio/chapter-XX.srt` | optional; auto-generated if absent |
| Captures | `full-tutorial-capture/chXX-shotN.png` | full-workspace screenshots, N in cue order |
| Script | `full-tutorial-script-v2-detailed.md` | cues, skills, checkpoints parsed from here |
| Bed | `full-tutorial-audio/music-bed-extended.wav` | shared, 35 min |

Capture-to-cue mapping is sequential (cue 1 → shot 1, …). Keep `capture-log.md`
shot order aligned with the script's cue order for exact matches; extra shots are
harmless (later cues reuse in order), missing shots fall back to cycling.

## Proof / override flags

```
# 28s proof from the Sample B Chapter 1 confirmation mix + preview scenes as stand-in shots
python3 assemble_segment.py 1 --proof-seconds 28 \
  --voice ../full-tutorial-audio/sampleB-chapter1-confirmation.mp3 --mixed-voice \
  --shots-dir ../preview-60s-2026-12-17/scenes-v2 \
  --out ~/workspace/your_files/shopkeeper-segments/proof-segment-01.mp4
```

`--mixed-voice` = the voice file already contains the bed (skip ducking).
`--shots-dir` overrides the capture folder (any `*.png` set is used in name order).

## Final assembly (after all 15 segments)

```
python3 final_concat.py
```

Produces in `~/workspace/your_files/shopkeeper-segments/`:
- `shopkeeper-tutorial-full.mp4` — all segments concatenated (stream copy)
- `youtube-chapters.txt` — chapter markers from real segment durations
- `shopkeeper-short-45s.mp4` — vertical 1080×1920 Short from segment 01's hook
- `thumbnail.png` — 1280×720, first ch01 capture + "BUILD A SHOPKEEPER APP" brand text

## Delivery rule

Segments go to Chris for verdict as they complete. Nothing posts anywhere until
Chris approves the full video.
