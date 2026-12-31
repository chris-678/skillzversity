# Iris, Skillzversity UI/UX Vetting Agent
Chris order 2026-12-31: build UI/UX agent, all builds vetted by it.
Named Iris by Chris 2026-12-31 (formerly provisional Iris).
- Dashboard/chat/gate: https://skillzversity.com/uiux/ (WP admin, Google sign-in in native app)
- Native Android: com.skillzversity.vera, private Store id vera, Google sign-in only, automatic updates.
- State/registry/screenshots outside webroot: /home/elajremo/uiux-agent/
- Brain: existing Gemini free-tier route, key read server-side from sales-agent key file, never copied.
- Gate: MCP tools register_build_for_uiux_vetting, vet_build_uiux, get_uiux_gate.
  Every build registers, Iris screenshots phone/desktop/dark and checks share preview,
  image count/repetition, industry fit, navy/blue/orange, spacing, contrast, clipped
  headers, duplicate copy, person-led hero, accessibility, primary action.
  Critical/high fail = gate blocked, do not ship. Fixes approval-first only.
- Limits: contrast/spacing/clipped-header need visual read of screenshot evidence;
  dark capture best-effort; authenticated pages vet as guest unless public URL given.
- Signing: v1.0.1+ iris-debug.keystore, password in native-app/.keystore-pass (chmod 600, never pushed). v1.0.0 Vera keystore password was not recorded, so v1.0.1 uses a new key: if v1.0.0 was installed, uninstall once, then Iris installs and auto-updates normally.
