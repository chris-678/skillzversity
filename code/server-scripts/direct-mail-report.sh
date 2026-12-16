#!/bin/bash
# Direct-mail daily report: Gmail delivery health for Skillzversity direct route
LOG=/var/log/exim_mainlog
OUTDIR=/home/elajremo/mail-reports
mkdir -p $OUTDIR
DAY=$(date -d yesterday +%F)
OUT=$OUTDIR/direct-mail-$DAY.txt
{
echo "Skillzversity direct mail report - $DAY"
echo "Generated: $(date -u +%FT%TZ)"
echo
echo "== Direct deliveries to Gmail (dkim_remote_smtp + direct_warmup_transport) =="
grep "^$DAY" $LOG | grep -E "T=(dkim_remote_smtp|direct_warmup_transport)" | grep "=> " | wc -l
echo "== Gmail rejections/deferrals =="
grep "^$DAY" $LOG | grep -iE "gmail-smtp-in|googlemail" | grep -E "\*\*|==" | sed -E 's/.*: (5[0-9]{2}|4[0-9]{2}).*/\1/' | sort | uniq -c
echo "== 554 spam-probability rejections =="
grep "^$DAY" $LOG | grep -c "554 5.7.1 Rejected due to high probability of spam" || true
echo "== Bounces received (bounces@ maildir, last 24h) =="
find /home/elajremo/mail/skillzversity.com/bounces -type f -mtime -1 2>/dev/null | wc -l
echo "== STARTTLS offered by Gmail MX? =="
echo | timeout 15 openssl s_client -starttls smtp -connect gmail-smtp-in.l.google.com:25 -servername gmail-smtp-in.l.google.com 2>&1 | grep -iE "STARTTLS|Verify return code|Cipher is" | head -3
echo "== Queue =="
exim -bpc
} > $OUT 2>&1
# Email summary via Brevo route (sender info@)
printf "From: Skillzversity Mail Monitor <info@skillzversity.com>\nTo: info@skillzversity.com\nSubject: Direct mail report %s\n\n%s\n" "$DAY" "$(cat $OUT)" | /usr/sbin/sendmail -f info@skillzversity.com info@skillzversity.com
echo "report written: $OUT"
