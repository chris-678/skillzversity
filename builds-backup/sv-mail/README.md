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

## Gmail-style redesign v1.2.0 (2026-12-28)
Chris: native did not look like web version, wants exact Gmail/web replica.
Inspected mail.skillzversity.com/app (style.css v13: Gmail light theme, search
pill, drawer, rows, FAB, bottom nav). Native rebuilt to match: white Gmail
layout, search pill with hamburger + avatar, drawer (folders, mailboxes,
relevant-only + auto-update toggles, sign out), message rows (avatar circle,
sender/subject/snippet/time, star flag toggle, attachment clip, unread bold,
read grey-blue), swipe right archive / left delete, Compose FAB, bottom nav
Mail (unread badge) / Sent, Gmail message view (toolbar, subject+star, sender
row, Reply/Forward pills), Gmail compose (From switcher, To/Cc/Subject rows,
send arrow). Google sign-in + all backend functions kept.
APK SVMail-v1.2.0.apk 729,594 bytes sha256
a6340cc50d47c7895b9791bc452b53bd18dec222f59ffb8ab78c13127d2a9952, versionCode 3,
same signing cert SHA-1 298b23ed... as v1.1.0, published in private store.
Renders in native-app/renders/ (design renders, no emulator).
Proof: unauth store latest 403, unauth mail api 403, homepage 200 internal
header, google config configured allowlist-only.

## Signature in compose + spam indicator v1.3.0 (2026-12-28)
Chris: signature must appear automatically when composing; spam detector missing.
- Signature source: server Store::signoff per mailbox, exposed api=status/signatures
  as "Warm regards,\nTeam Skillzversity" (christian: Izuchukwu Christian Ogbuju).
  Compose/reply/forward prefill it above quoted text, cursor above, visible/editable,
  swaps when From mailbox changes. Send flag signoffIncludedInBody: builder adds
  none (SmtpClient empty-signoff patch, backup .bak-20261228-sig), exactly once.
  Proof: decoded built mail Warm regards x2 = html+text parts, once each.
- Spam indicator: no existing compose scorer (placement/verdict are post-send).
  New api=spamcheck heuristic rules: caps, phrases, links/shorteners, symbols,
  recipients, greeting. Live debounced pill Inbox likely/Caution/Spam risk,
  score /100 + reasons; send re-checks, warning dialog at >=50 Send anyway/Edit.
  Proof: clean 0 inbox_likely; spammy 100 spam_risk with reasons. Estimate, not guarantee.
- APK SVMail-v1.3.0.apk 733,690 bytes sha256
  78bdb154b4979083b729d7f9a6a7f6bc3d607ef70f2d53b82f5533350cc45aad, code 5,
  sdk 26/target 34, same cert SHA-1 298b23ed..., published private store.
