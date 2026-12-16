#!/bin/bash
# Direct-mail warmup sender. Ramp table (Gmail messages/day). Pauses automatically
# if yesterday saw 554 spam rejections on the direct route.
START_FILE=/etc/direct-warmup-start
SEEDS=/etc/direct-warmup-seeds
LOG=/var/log/direct-warmup.log
FLAG=/etc/exim.direct_warmup.enabled
# Flag-file gate: removing the flag disables warmup sending instantly
# (the exim router checks the same file).
if [ ! -f "$FLAG" ]; then
  echo "$(date -u +%FT%TZ) SKIPPED: flag file $FLAG absent" >> $LOG
  exit 0
fi
[ -f "$START_FILE" ] || date +%F > $START_FILE
[ -f "$SEEDS" ] || echo "izuchrisa@gmail.com" > $SEEDS
START=$(cat $START_FILE)
DAY=$(( ( $(date +%s) - $(date -d "$START" +%s) ) / 86400 + 1 ))
declare -a CAP=(0 5 10 20 30 50 75 100 150 200 300 450 650 900 1200)
if [ $DAY -gt 14 ]; then CAPN=1200; else CAPN=${CAP[$DAY]}; fi
# Safety: pause ramp if the warmup route itself saw any 554 spam rejection
# yesterday. Scoped to direct_warmup_transport so unrelated routes (e.g.
# pre-setup dkim_remote_smtp reset mail) do not stall the ramp; the daily
# report still counts all 554s for visibility.
YEST=$(date -d yesterday +%F)
SPAM554=$(grep "^$YEST" /var/log/exim_mainlog 2>/dev/null | grep "T=direct_warmup_transport" | grep -c "554 5.7.1 Rejected due to high probability of spam" || true)
if [ "$SPAM554" -gt 0 ]; then
  echo "$(date -u +%FT%TZ) day=$DAY PAUSED: $SPAM554 Gmail 554 rejections on warmup route yesterday" >> $LOG
  exit 0
fi
mapfile -t SEEDLIST < <(grep -v '^#' $SEEDS | grep -v '^$')
NSEEDS=${#SEEDLIST[@]}
[ $NSEEDS -eq 0 ] && exit 0
PER=$(( CAPN / NSEEDS )); [ $PER -lt 1 ] && PER=1; [ $PER -gt 20 ] && PER=20
# Test mode (WARMUP_TEST=1): exactly 1 message to the first seed, no pacing sleep.
if [ "${WARMUP_TEST:-0}" = "1" ]; then
  SEEDLIST=("${SEEDLIST[0]}"); NSEEDS=1; PER=1
fi
SENT=0
for rcpt in "${SEEDLIST[@]}"; do
  for i in $(seq 1 $PER); do
    printf "From: Skillzversity Postmaster <postmaster@skillzversity.com>\nTo: %s\nSubject: Skillzversity mail warmup day %s - message %s\n\nHi,\n\nThis is a planned warmup message from Skillzversity (day %s). We are building reputation for direct email delivery from mail.skillzversity.com.\n\nOpening and replying to this message helps. If it landed in spam, please mark Not spam.\n\nSkillzversity\n" "$rcpt" "$DAY" "$i" "$DAY" | /usr/sbin/sendmail -f postmaster@skillzversity.com "$rcpt"
    SENT=$((SENT+1))
    [ "${WARMUP_TEST:-0}" = "1" ] || sleep $((60 + RANDOM % 120))
  done
done
echo "$(date -u +%FT%TZ) day=$DAY cap=$CAPN seeds=$NSEEDS sent=$SENT" >> $LOG
