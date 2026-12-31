# Vera, Skillzversity UI/UX Vetting Agent
Chris order 2026-12-31: build UI/UX agent, all builds vetted by it.
Name Vera is provisional, Chris can rename.
- Dashboard/chat/gate: https://skillzversity.com/uiux/ (WP admin, Google sign-in in native app)
- Native Android: com.skillzversity.vera, private Store id vera, Google sign-in only, automatic updates.
- State/registry/screenshots outside webroot: /home/elajremo/uiux-agent/
- Brain: existing Gemini free-tier route, key read server-side from sales-agent key file, never copied.
- Gate: MCP tools register_build_for_uiux_vetting, vet_build_uiux, get_uiux_gate.
  Every build registers, Vera screenshots phone/desktop/dark and checks share preview,
  image count/repetition, industry fit, navy/blue/orange, spacing, contrast, clipped
  headers, duplicate copy, person-led hero, accessibility, primary action.
  Critical/high fail = gate blocked, do not ship. Fixes approval-first only.
- Limits: contrast/spacing/clipped-header need visual read of screenshot evidence;
  dark capture best-effort; authenticated pages vet as guest unless public URL given.
