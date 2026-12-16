#!/usr/bin/env python3
"""Capture Skillzversity screenshots via CDP (chromium headless on server)."""
import json, base64, time, sys, urllib.request, os
import websocket

PORT = 9222
OUT = "/root/svshots"
os.makedirs(OUT, exist_ok=True)
BASE = "https://skillzversity.com"
EXCEL = BASE + "/courses/data-analysis-with-microsoft-excel/"

def http_json(path):
    with urllib.request.urlopen(f"http://127.0.0.1:{PORT}{path}", timeout=10) as r:
        return json.loads(r.read())

class CDP:
    def __init__(self, wsurl):
        self.ws = websocket.create_connection(wsurl, timeout=60)
        self.mid = 0
        self.events = []
    def send(self, method, **params):
        self.mid += 1
        mid = self.mid
        self.ws.send(json.dumps({"id": mid, "method": method, "params": params}))
        while True:
            msg = json.loads(self.ws.recv())
            if msg.get("id") == mid:
                if "error" in msg:
                    raise RuntimeError(f"{method}: {msg['error']}")
                return msg.get("result", {})
            self.events.append(msg)
    def ev(self, expr, await_promise=False):
        r = self.send("Runtime.evaluate", expression=expr, returnByValue=True, awaitPromise=await_promise)
        res = r.get("result", {})
        if r.get("exceptionDetails"):
            raise RuntimeError("JS: " + json.dumps(r["exceptionDetails"])[:500])
        return res.get("value")
    def wait_load(self, timeout=30):
        t0 = time.time()
        while time.time() - t0 < timeout:
            try:
                if self.ev("document.readyState") == "complete":
                    return
            except Exception:
                pass
            time.sleep(0.3)
        raise TimeoutError("load")
    def nav(self, url, settle=2.2):
        self.send("Page.navigate", url=url)
        self.wait_load()
        time.sleep(settle)
    def shot(self, name, clip=None):
        p = {"format": "png", "captureBeyondViewport": False}
        if clip:
            p["clip"] = clip
        r = self.send("Page.captureScreenshot", **p)
        data = base64.b64decode(r["data"])
        with open(os.path.join(OUT, name + ".png"), "wb") as fh:
            fh.write(data)
        print("shot", name, len(data))
    def metrics(self, w, h, dsf=2, mobile=False):
        self.send("Emulation.setDeviceMetricsOverride", width=w, height=h,
                  deviceScaleFactor=dsf, mobile=mobile)
        self.send("Emulation.setTouchEmulationEnabled", enabled=mobile)

def rect(cdp, sel):
    return cdp.ev(f"""(()=>{{const e=document.querySelector({json.dumps(sel)});
      if(!e) return null; const r=e.getBoundingClientRect();
      return {{x:r.x,y:r.y,w:r.width,h:r.height}};}})()""")

def main():
    ver = http_json("/json/version")
    cdp = CDP(ver["webSocketDebuggerUrl"])
    tgt = cdp.send("Target.createTarget", url="about:blank")
    # attach via browser-level: use flattened session
    att = cdp.send("Target.attachToTarget", targetId=tgt["targetId"], flatten=True)
    sid = att["sessionId"]
    # monkeypatch: send with sessionId
    orig_send = cdp.send
    def send2(method, **params):
        cdp.mid += 1
        mid = cdp.mid
        cdp.ws.send(json.dumps({"id": mid, "method": method, "params": params, "sessionId": sid}))
        while True:
            msg = json.loads(cdp.ws.recv())
            if msg.get("id") == mid:
                if "error" in msg:
                    raise RuntimeError(f"{method}: {msg['error']}")
                return msg.get("result", {})
    cdp.send = send2
    cdp.send("Page.enable")
    cdp.send("Runtime.enable")
    info = {}

    HIDE = "(()=>{const s=document.createElement('style');s.textContent='::-webkit-scrollbar{display:none}';document.head.appendChild(s);})()"

    # ---------- DESKTOP 1440x900 ----------
    cdp.metrics(1440, 900, 2, False)
    cdp.nav(BASE + "/")
    cdp.ev("localStorage.setItem('sv-theme','light');document.documentElement.setAttribute('data-theme','light')")
    cdp.nav(BASE + "/")
    cdp.ev(HIDE); time.sleep(0.6)
    cdp.shot("home_desk_light")
    # scroll to course sections
    cdp.ev("window.scrollTo(0, document.body.scrollHeight*0.45)"); time.sleep(1.2)
    cdp.shot("home_desk_light_mid")
    info["theme_toggle"] = rect(cdp, ".theme-toggle, [class*=theme-toggle], button[aria-label*='theme' i]")
    info["chat_btn"] = rect(cdp, "#sv-chat-btn")

    cdp.nav(BASE + "/courses/")
    cdp.ev(HIDE); time.sleep(0.8)
    cdp.shot("courses_desk_light")
    # find excel card rect
    info["excel_card"] = cdp.ev("""(()=>{const a=[...document.querySelectorAll('a')].find(x=>x.href.includes('data-analysis-with-microsoft-excel'));
      if(!a) return null; const r=a.getBoundingClientRect(); return {x:r.x,y:r.y,w:r.width,h:r.height};})()""")

    cdp.nav(EXCEL)
    cdp.ev(HIDE); time.sleep(0.8)
    cdp.shot("excel_desk_light_top")
    # scroll to What you'll learn
    y = cdp.ev("""(()=>{const els=[...document.querySelectorAll('h2,h3')];
      const t=els.find(e=>/what you.?ll learn/i.test(e.textContent));
      if(!t) return null; const y=t.getBoundingClientRect().top+window.scrollY-110;
      window.scrollTo(0,y); return y;})()""")
    time.sleep(1.2)
    cdp.shot("excel_desk_light_learn")
    info["learn_y"] = y
    # curriculum a bit lower
    cdp.ev("window.scrollBy(0, 700)"); time.sleep(1.0)
    cdp.shot("excel_desk_light_curr")

    # dark mode same page top
    cdp.ev("localStorage.setItem('sv-theme','dark');document.documentElement.setAttribute('data-theme','dark')")
    time.sleep(0.4)
    cdp.nav(EXCEL)
    cdp.ev(HIDE); time.sleep(0.8)
    cdp.shot("excel_desk_dark_top")
    cdp.ev("""(()=>{const els=[...document.querySelectorAll('h2,h3')];
      const t=els.find(e=>/what you.?ll learn/i.test(e.textContent));
      if(t) window.scrollTo(0, t.getBoundingClientRect().top+window.scrollY-110);})()""")
    time.sleep(1.2)
    cdp.shot("excel_desk_dark_learn")
    info["theme_toggle_dark"] = rect(cdp, ".theme-toggle, [class*=theme-toggle], button[aria-label*='theme' i]")

    # ---------- CHAT (desktop light, on homepage) ----------
    cdp.ev("localStorage.setItem('sv-theme','light');document.documentElement.setAttribute('data-theme','light')")
    cdp.nav(BASE + "/")
    cdp.ev(HIDE); time.sleep(0.8)
    cdp.ev("document.getElementById('sv-chat-btn').click()")
    time.sleep(1.2)
    cdp.shot("chat_open_empty")
    q = "I'm new to data analytics. Where should I start?"
    cdp.ev(f"""(()=>{{const i=document.getElementById('sv-chat-input');
      i.value={json.dumps(q)}; i.dispatchEvent(new Event('input',{{bubbles:true}}));}})()""")
    time.sleep(0.5)
    cdp.shot("chat_typed")
    cdp.ev("document.getElementById('sv-chat-form').requestSubmit()")
    # wait for bot reply (poll message count)
    t0 = time.time()
    while time.time() - t0 < 90:
        n = cdp.ev("document.querySelectorAll('.sv-chat-msg.bot').length")
        txt = cdp.ev("(()=>{const m=document.querySelectorAll('.sv-chat-msg.bot');return m.length?m[m.length-1].textContent:''})()")
        if n and txt and len(txt) > 80:
            break
        time.sleep(1.0)
    time.sleep(1.5)
    info["chat_reply"] = cdp.ev("(()=>{const m=document.querySelectorAll('.sv-chat-msg.bot');return m.length?m[m.length-1].textContent:''})()")
    cdp.shot("chat_answered")
    # clip around panel
    pr = rect(cdp, "#sv-chat-panel")
    info["chat_panel"] = pr
    if pr:
        cdp.shot("chat_answered_clip", clip={"x": max(pr["x"]-10,0), "y": max(pr["y"]-10,0),
                 "width": pr["w"]+20, "height": pr["h"]+20, "scale": 1})
    # link rect inside reply
    info["chat_link"] = cdp.ev("""(()=>{const a=document.querySelector('.sv-chat-msg.bot a');
      if(!a) return null; const r=a.getBoundingClientRect(); return {x:r.x,y:r.y,w:r.width,h:r.height,href:a.href};})()""")

    # ---------- MOBILE 390x844 ----------
    cdp.metrics(390, 844, 2, True)
    cdp.nav(BASE + "/")
    cdp.ev(HIDE); time.sleep(0.8)
    cdp.shot("home_mob_light")
    info["menu_btn"] = cdp.ev("""(()=>{const cands=[...document.querySelectorAll('button')];
      const b=cands.find(x=>/menu/i.test(x.getAttribute('aria-label')||'')||/menu/i.test(x.className||''));
      if(!b) return null; const r=b.getBoundingClientRect(); return {x:r.x,y:r.y,w:r.width,h:r.height};})()""")
    cdp.ev("""(()=>{const cands=[...document.querySelectorAll('button')];
      const b=cands.find(x=>/menu/i.test(x.getAttribute('aria-label')||'')||/menu/i.test(x.className||''));
      if(b) b.click();})()""")
    time.sleep(1.2)
    cdp.shot("menu_mob_open")
    cdp.nav(BASE + "/courses/")
    cdp.ev(HIDE); time.sleep(0.8)
    cdp.shot("courses_mob_light")
    cdp.nav(EXCEL)
    cdp.ev(HIDE); time.sleep(0.8)
    cdp.shot("excel_mob_light_top")
    cdp.ev("""(()=>{const els=[...document.querySelectorAll('h2,h3')];
      const t=els.find(e=>/what you.?ll learn/i.test(e.textContent));
      if(t) window.scrollTo(0, t.getBoundingClientRect().top+window.scrollY-90);})()""")
    time.sleep(1.2)
    cdp.shot("excel_mob_light_learn")
    cdp.ev("window.scrollBy(0,650)"); time.sleep(1.0)
    cdp.shot("excel_mob_light_curr")

    with open(os.path.join(OUT, "info.json"), "w") as fh:
        json.dump(info, fh, indent=2)
    print("DONE")
    print(json.dumps(info, indent=2)[:3000])

if __name__ == "__main__":
    main()
