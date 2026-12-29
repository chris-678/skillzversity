# Skillzversity Private App Store
Live: https://skillzversity.com/store/ (WP admin session, noindex)
APKs + catalog outside webroot: /home/elajremo/store/ (apks/, catalog.json, publish.php)
Publish: ssh server, php /home/elajremo/store/publish.php amara 1.2.0 3 /path/Amara.apk "notes" (keeps latest 3)
Update check: GET /store/api.php?action=latest&app=amara (admin session cookie)
Download: /store/download.php?app=amara&version=1.1.0 (auth, range support)

## Native Store app v1.0.0 (2026-12-28)
Chris order: make the Play Store a native app with just Google logins.
- APK: native-app/Store-v1.0.0.apk, package com.skillzversity.store, 709,112 bytes,
  sha256 ab2c43ce8e2f9d552ea66754ee8cef7a46db1f9cc8c52c0cd8c15198e131e42e, signed store-debug.keystore (kept for updates).
- Google sign-in ONLY, no password fields. Endpoint store/google-app-login.php
  (config/token/start/complete/exchange), allowlist izuchrisa@gmail.com admin,
  deep link store://auth, session cookie Keystore AES-GCM encrypted.
- Hero, search, filters, app cards, detail, screenshots, version history,
  install/update downloads authenticated + sha256 verified + Android installer,
  update checks/banner, installed-version detection.
- Published as first listing in web store catalog (id store).
- Proof: unauth catalog/download 403, google config 200 configured, start 302 to
  Google flow, invalid token/exchange 401, homepage/courses 200 internal header.

## Automatic updates v1.1.0 Store / SV Mail v1.1.0 (2026-12-28)
- Store, Amara, SV Mail: Automatic updates ON by default (toggle in each app),
  check private Store on launch + every ~6h background alarm, auto-download +
  sha256 verify, notification/banner, one-tap install. Android requires user
  confirmation for sideloaded installs; silent install impossible without
  Play/device-owner. Same signing keys, published in catalog.
