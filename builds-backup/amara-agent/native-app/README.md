# Amara Native Android App v1.0.0

Chris order 2026-12-28: "Build it straight up" — proper native application, not a PWA,
with upgraded UI/UX: person-first home greeting with real brief, one home not tabs,
approval cards approve/reject, full-screen call presence with captions toggle and no
text bubbles, numbers story (3 big numbers), notifications only for approvals waiting /
morning brief / critical.

## What it is
- Native Kotlin Android app, package `com.skillzversity.amara`, min Android 8 (API 26),
  target Android 14 (API 34). Amara's face is the launcher icon.
- Talks HTTPS only to the existing backend: skillzversity.com/agents/
  (analytics.php, proactive.php, chat.php, tts.php, mcp-panel.php) and WordPress login.
- Login: WordPress admin username/password. Password is never stored. The session
  cookie is encrypted with an Android Keystore AES-GCM key in app-private storage.
  No credentials hardcoded, no social login, no cleartext traffic.
- Screens: Login, Home (greeting + brief + 3 big numbers + Call/Chat + latest from
  Amara), Chat (chips: report, market research, hot leads), Approvals (MCP action
  cards + draft cards, approve/reject), Call (full-screen face, timer, mute, talk,
  captions toggle, natural voice via tts.php with phone-voice fallback, speech
  recognition), More (Pipeline numbers story, MCP breaker panel with cut switch,
  agents, 14-tool menu, privileges/limits, recent calls, notifications design,
  rules, sign out).
- Guardrails unchanged: nothing external sends/posts/spends without Chris's approval
  tap; approved email draft still does not send; posting ceased; aggregate data only.
- Main Skillzversity site untouched: no server files changed by this build.

## Install on Chris's Android phone (direct install, no Play Store, US$0)
1. Download `Amara-v1.0.0.apk` to the phone (link/file from Muse).
2. Tap the file. Android will ask to allow installs from that app (Files/Chrome):
   allow it once — this is normal for direct installs outside Play Store.
3. Tap Install, then Open. Amara's face appears on the home screen/app drawer.
4. Sign in with the WordPress admin username and password (same as
   skillzversity.com/agents/). Allow microphone for calls and notifications for
   approval alerts when asked.
5. Updates: install the newer APK over the old one; sign-in is kept.

## Source and build
- Source: `AmaraApp/` (single-activity Kotlin, programmatic UI, zero third-party deps).
- Toolchain used: Temurin JDK 17, Gradle 8.7, Android SDK platform 34 / build-tools
  34.0.0, AGP 8.5.2, Kotlin 1.9.24 — all free, under `toolchain/` (large, can be deleted).
- Rebuild: `gradle assembleDebug` in `AmaraApp/` with JAVA_HOME/ANDROID_HOME set.
- Debug-signed APK (standard for direct install). Play Store route later would need
  a release keystore + US$25 developer account — not done, per Chris's route choice.

## Proof
- UI renders: `renders/01-home.png`, `02-approvals.png`, `03-call.png`, `04-breaker.png`
  (design renders from the app's exact layout/colors; no emulator on this VM).
- API auth proof and APK verification (aapt, apksigner, size, sha256) in the
  delivery report. Unauthenticated agents APIs return 403; homepage 200.

## v1.1.0 Google sign-in (2026-12-28)
- Continue with Google is the primary button; WordPress password remains below as fallback.
- Uses the existing Skillzversity Google web OAuth client (project 11515971571,
  already configured in sv-social-auth, google_enabled=1, allow_admin=1).
  App opens the verified Google flow, server verifies the ID token
  (RS256 signature, audience, issuer, expiry, email_verified), allowlists
  only izuchrisa@gmail.com mapped to a WP administrator, then hands back a
  one-time code bound to the app challenge (amara://auth deep link);
  exchange issues the same WP admin session cookie.
- Server endpoint: agents/google-app-login.php (config/token/start/complete/exchange).
  action=token also accepts a native Credential Manager ID token with the same
  verification, ready once an Android OAuth client is created in the same
  Google Cloud project: package com.skillzversity.amara, SHA-1
  F0:4E:1E:02:C9:47:C4:04:44:87:00:6A:99:00:54:D1:F4:B6:31:BA.
- Signing key changed: the v1.0.0 debug keystore was not in the workspace, so
  v1.1.0 is signed with amara-debug.keystore (kept here for future updates).
  Chris must uninstall v1.0.0 before installing v1.1.0; sign-in is then Google.
- Gradle daemon handshake hung in this VM; v1.1.0 was built with SDK tools
  (aapt2, kotlinc 1.9.24, d8, zipalign, apksigner) and verified.

## v1.2.0 Professional chat interface (2026-12-28)
- Chris order: make chat look normal and professional. Redesigned like modern
  messaging: header (back, avatar, Amara, online Elite subtitle / typing state,
  orange call button, more), Today date separator, left/right bubbles max ~78%
  width with tail corners, small avatar beside Amara bubbles, timestamps inside
  bubbles, read ticks on Chris messages, animated typing indicator, quick chips
  above a sticky composer (attach, pill multiline input with draft preserved,
  mic dictation into composer, orange send), smooth scroll to latest.
- All functionality kept: chips, history to chat.php, call mode, approvals,
  Google sign-in, breaker panel. Attach explains image review route (no fake upload).
- Signed with amara-debug.keystore (same as v1.1.0, SHA-1
  F0:4E:1E:02:C9:47:C4:04:44:87:00:6A:99:00:54:D1:F4:B6:31:BA), so it updates
  cleanly over v1.1.0 with no uninstall. versionCode 3.
- Built with SDK tools (aapt2, kotlinc embeddable 1.9.22, d8, zipalign,
  apksigner) after Gradle daemon handshake failure; signing config also added
  to app/build.gradle pointing at amara-debug.keystore for future Gradle builds.
- Published to private store catalog as amara v1.2.0 (latest, keeps 3 versions).
- Render: renders/05-chat.png (design render, exact layout/colors; no emulator).

## v1.2.1 Automatic updates (2026-12-28)
- Chris: "I thought it was supposed to show update available in the app" + "updates automatic".
- Root cause: v1.1.0/v1.2.0 never checked the Store latest API. Fixed.
- Amara checks /store/api.php?action=latest&app=amara on launch, Home, Chat and
  every ~6h background (inexact alarm + UpdateReceiver). Version-code compare
  (fallback semver). Prominent orange banner "Update available vX" with
  Install update now / Later (dismiss 24h). Auto-download + sha256 verify when
  Automatic updates ON (default, toggle in More). Notification when background
  download ready. Install via Store app or authenticated download + installer.
- Android limit: sideloaded apps cannot silently install; Android requires
  Chris's one-tap confirmation per update (Play/device-owner only exception).
- Same signing key as v1.1.0/v1.2.0, updates cleanly. Published to private store.
- Honest bootstrap: Chris's installed v1.1.0 lacks the check, so this one update
  is via Store app tap; feed notice added so current app shows it on Home.
  Every update after v1.2.1 is automatic-download + one-tap install.
- Render: renders/06-update-banner.png (design render, no emulator).

## v1.3.0 Images in chat + brain resilience (2026-12-29)
- Chris screenshot: market-research prompt hit "Brain call failed (503)" and
  report replies showed raw markdown (###, **). Fixed server chat.php:
  primary model retries once, then fallback models (gemini-3.1-flash-lite,
  gemini-2.5-flash-lite, gemini-flash-lite-latest, gemini-2.5-flash),
  timeout 45s to 75s, graceful reply if all fail, plain-text system rule
  plus server markdown stripper (no literal asterisks or hash headings).
- Amara sends images: ask for a flyer, chart, poster or visual in chat.
  Charts use live MCP numbers; flyers are branded navy/blue/orange with
  exact course names/prices, generated server-side (GD) so text is exact.
  Generic visuals try Gemini image first, GD flyer fallback (free-tier
  image quota returned 429 in testing). Image returns in chat JSON and
  renders as an image bubble; tap to view full screen, Save to
  Pictures/Skillzversity, or Share.
- Chris sends images: attach (+) opens the real image picker, image is
  downscaled to 1280px JPEG and sent to chat.php vision; user bubble
  shows the image. Chips added: Excel flyer, Traffic chart.
- versionCode 6, same signing key, published to private store.
  Proof renders: renders/07-chat-image.png, proof-excel-flyer.png,
  proof-traffic-chart.png (actual API-generated images).

## v1.3.1 Smooth call (2026-12-29)
- Chris: call not smooth, she speaks very slowly, "Did not catch that".
- Root causes: TTS prompt said "unhurried pace" (measured 125 wpm), whole-reply
  TTS generation before any audio, call replies pulled heavy research, and
  recognition gave up on first silence/no-match requiring Talk tap each turn.
- Fix: brisk 165 wpm TTS prompt + 1.10x playback (measured chunk pace about
  165 wpm effective), sentence-chunked TTS with next-chunk prefetch (first
  chunk ready 2.6s vs 4.9s whole reply in test), call replies 1-2 sentences
  max 45 words, lighter MCP in call mode, no public-source fetch on calls.
- Hands-free: brief greeting then continuous listening auto-starts, silence/
  no-match auto-restarts listening, longer mid-sentence silence tolerance,
  Talk/Interrupt barge-in stops her voice and listens, captions toggle kept.
- versionCode 7, same signing key, published to private store.
- Honest limit: free-tier Gemini TTS still needs about 2-3s to generate the
  first sentence; chunking hides the rest, it cannot remove that first wait.
