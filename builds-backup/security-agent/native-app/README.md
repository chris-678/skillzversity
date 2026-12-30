# Aegis Native Android App v1.0.0

Chris order 2026-12-29: native app for the Aegis Security Agent through the
private Skillzversity Store.

## What it is
- Native Kotlin Android app, package com.skillzversity.security, Store ID
  security, min Android 8 (API 26), target Android 14 (API 34).
  Navy/blue/orange, phone-first, plain text with no asterisks anywhere.
- Google sign-in ONLY. No password fields. Endpoint
  /security/google-app-login.php (config/token/start/complete/exchange),
  owner allowlist izuchrisa@gmail.com mapped to a WordPress administrator,
  PKCE-style challenge, deep link security://auth. Session cookie encrypted
  with an Android Keystore AES-GCM key in app-private storage.
- Screens (bottom navigation): Overview (protection status hero, open
  incidents, approvals waiting, login locks, IP blocks, severity breakdown,
  rule modes, server posture, audit chain, Wordfence note), Incidents
  (filter All / Open / High and critical), Approvals (pending first; every
  card shows exact effect, why Aegis asks, rollback, exact payload details,
  expiry; approve/reject with a confirmation repeating the exact effect),
  Chat with Aegis (grounded replies, suggestion chips, degraded-mode note),
  Audit (hash-chain verdict plus entries), More (kill switch
  Active/Paused/Off, breaker per-rule block/log/off, unblock everyone,
  automatic updates toggle, check for updates, about, sign out).
- API: /security/api.php status, incidents, approvals, audit, chat,
  execute_approval, reject_approval, kill_switch, toggle_rule, unblock,
  with a fresh nonce fetched after login and refreshed once on bad_nonce.
  Session expiry returns to Google sign-in.
- Automatic updates ON by default (toggle in More): checks the private
  Store latest API for app security on Overview/More and about every 6
  hours in background, auto-downloads and SHA256-verifies, banner plus
  notification, one-tap install. Android requires Chris confirmation for
  sideloaded installs; silent install is not possible outside Play or
  device-owner.

## Install on Chris Android phone
1. Open the Skillzversity Store app (or skillzversity.com/store signed in).
2. Find Aegis, Security Agent for Skillzversity, tap Install.
3. If Android asks, allow installs from the Store once, then tap Install.
4. Open Aegis, tap Continue with Google, choose izuchrisa@gmail.com.
5. You land on Overview. Approvals waiting are one tap away.

## Build and signing
- Source: SecurityApp/ (single-activity Kotlin, programmatic UI, zero
  third-party dependencies).
- Built with the proven SDK-tools route (aapt2, kotlinc embeddable 1.9.22,
  d8, zipalign, apksigner) because the Gradle daemon handshake hangs in
  this VM. Gradle files are kept for a future Gradle build.
- Dedicated signing keystore: security-debug.keystore in this folder,
  kept for all future updates. Never pushed to GitHub. Certificate SHA-1
  5a37df4c8c9c93725bcdf676f1ab0db6e739b465, SHA-256
  cae69bc36b4e6c888afb882bca102736815f61875aae942be4fc9457b026f65f.
  Losing this keystore
  would force an uninstall before the next update.
- v1.0.0 versionCode 1, 737,790 bytes, SHA256
  d8bbdef0dc82b17f299102d3349d36c52b1a93b0d7a0d25fb9ca9775a1b5f553.
  Published to the private Store catalog as security v1.0.0 live, with
  shield icon at store/assets/aegis-icon-512.png.

## Proof and limits
- aapt: package com.skillzversity.security, versionCode 1, versionName
  1.0.0, label Aegis, deep link security auth, provider and update
  receiver present. apksigner verify passed.
- Live unauthenticated checks with the internal QA header: homepage 200,
  Store latest and download for security 403 login_required, security API
  403 login_required, Google config 200 google_configured true, security
  dashboard 302 to login, icon 200.
- Not proven here: on-phone install and Google sign-in round trip,
  authenticated latest/download from the app session, and live approval
  execution. No emulator on this VM and no admin session was used.
  First phone pass by Chris is the proof.
