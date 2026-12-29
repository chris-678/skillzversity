import re, json, os
src = open(os.path.expanduser("~/workspace/tutorial-videos/shopkeeper-tracker/full-tutorial-script-draft.md")).read()
# chapter table targets
targets = {}
for m in re.finditer(r"\|\s*(\d+)\s*\|[^|]+\|\s*(\d+):(\d+)\s*\|\s*(\d+)\s*\|", src):
    targets[int(m.group(1))] = {"start_s": int(m.group(2))*60+int(m.group(3)), "words_table": int(m.group(4))}
parts = re.split(r"^## Chapter (\d+)[^\n]*$", src, flags=re.M)
chapters = {}
for i in range(1, len(parts), 2):
    num = int(parts[i]); body = parts[i+1]
    body = body.split("\n---")[0]
    items = []  # ("text", paragraph) or ("pause",)
    for line in body.splitlines():
        line = line.strip()
        if not line: continue
        if line.startswith("**Skill"): continue
        if line.startswith("[SCREEN"): continue
        if line.startswith("[PROVISIONAL"): continue
        if line == "[PAUSE]": items.append({"type":"pause"}); continue
        items.append({"type":"text","text":line})
    chapters[num] = items

def tts_clean(t):
    t = t.replace("—", ", ").replace("–", "-").replace("“", '"').replace("”", '"').replace("’", "'")
    t = re.sub(r"\s+", " ", t).strip()
    t = t.replace(" ,", ",").replace(",,", ",")
    return t

def split_sentences(p):
    # split on sentence end followed by capital/quote; keep ellipsis intact
    p = p.replace("...", "…")
    chunks = re.split(r"(?<=[.!?])\s+(?=[A-Z\"“])", p)
    out = []
    for c in chunks:
        c = c.replace("…", "...").strip()
        if c: out.append(c)
    return out

manifest = {}
for num in sorted(chapters):
    seq = []  # list of {"kind":"sent","text":..} / {"kind":"pause"} / {"kind":"para"}
    words = 0
    for it in chapters[num]:
        if it["type"] == "pause":
            seq.append({"kind":"pause"}); continue
        words += len(it["text"].split())
        for s in split_sentences(tts_clean(it["text"])):
            seq.append({"kind":"sent","text":s})
        seq.append({"kind":"para"})
    manifest[num] = {"words": words, "seq": seq, "target": targets.get(num, {})}
    print(num, "words", words, "table", targets.get(num,{}).get("words_table"), "sents", sum(1 for x in seq if x["kind"]=="sent"), "pauses", sum(1 for x in seq if x["kind"]=="pause"))
json.dump(manifest, open(os.path.expanduser("~/workspace/tutorial-videos/shopkeeper-tracker/full-tutorial-audio/work/chapters.json"), "w"), indent=1)
print("total words", sum(m["words"] for m in manifest.values()))
