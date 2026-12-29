# SV Mail native app
Chris order 2026-12-28: turn SV Mail into a proper native app, publish in private store.
- APK: native-app/SVMail-v1.0.0.apk, package com.skillzversity.mail, 709,114 bytes,
  sha256 37005ee6a1de8e1341756f294853fbb39adf72c06d28b12cf5d607e8f12bbe59,
  signed mail-debug.keystore (kept for updates), min Android 8 / target 14.
- Icon matches Chris screenshot: navy, white envelope, blue flap, orange line.
- Google sign-in ONLY, allowlist izuchrisa@gmail.com, deep link svmail://auth,
  endpoint /mail-app/google-app-login.php, session Keystore AES-GCM encrypted.
- Bridge /mail-app/api.php WP-admin gated, reuses svmail IMAP/SMTP lib outside webroot:
  status, mailboxes+unseen, folders, list (search, relevant-only noise filter),
  message (marks read), action (read/unread/flag/archive/delete), send (signature, Sent copy).
- UI: hero, search, mailbox chips, folder chips, relevant toggle, compose/reply,
  unread notification. No external send in testing.
- Published in private store catalog id svmail v1.0.0, icon assets/mail-icon-512.png.
- Proof: unauth api/list/download 403, google config 200 configured, start 302 to
  Google flow, invalid token 401, homepage/courses 200 internal header, PHP lint clean.
- Honest limit: first Google sign-in + inbox/send on real phone need Chris install.
