#!/bin/bash
# Direct-mail daily report: Skillzversity direct-primary route health (Brevo = fallback)
LOG=/var/log/exim_mainlog
OUTDIR=/home/elajremo/mail-reports
mkdir -p $OUTDIR
DAY=$(date -d yesterday +%F)
OUT=$OUTDIR/direct-mail-$DAY.txt
{
echo "Skillzversity direct mail report - $DAY"
echo "Generated: $(date -u +%FT%TZ)"
echo
echo "== Direct deliveries (direct_primary_transport + warmup) =="
grep "^$DAY" $LOG | grep -E "T=(direct_primary_transport|direct_warmup_transport)" | grep "=> " | wc -l
echo "== Direct deliveries by recipient domain (top 10) =="
grep "^$DAY" $LOG | grep "T=direct_primary_transport" | grep "=> " | sed -E "s/.*=> [^@]*@([^ ]+).*/\1/" | sort | uniq -c | sort -rn | head -10
echo "== Fallbacks to Brevo (direct route delivered via smtp-relay.brevo.com) =="
grep "^$DAY" $LOG | grep "T=direct_primary_transport" | grep -c "H=smtp-relay.brevo.com" || true
echo "== Brevo-primary deliveries (kill-switch or legacy router) =="
grep "^$DAY" $LOG | grep -c "T=brevo_smtp_transport" || true
echo "== Permanent 5xx failures on direct route =="
grep "^$DAY" $LOG | grep "T=direct_primary_transport" | grep -E "\*\* .* 5[0-9]{2} " | wc -l
echo "== Gmail rejections/deferrals =="
grep "^$DAY" $LOG | grep -iE "gmail-smtp-in|googlemail" | grep -E "\*\*|==" | sed -E 's/.*: (5[0-9]{2}|4[0-9]{2}).*/\1/' | sort | uniq -c
echo "== 554 spam-probability rejections =="
grep "^$DAY" $LOG | grep -c "554 5.7.1 Rejected due to high probability of spam" || true
echo "== Bounces received (bounces@ maildir, last 24h) =="
find /home/elajremo/mail/skillzversity.com/bounces -type f -mtime -1 2>/dev/null | wc -l
echo "== STARTTLS offered by Gmail MX? =="
echo | timeout 15 openssl s_client -starttls smtp -connect gmail-smtp-in.l.google.com:25 -servername gmail-smtp-in.l.google.com 2>&1 | grep -iE "STARTTLS|Verify return code|Cipher is" | head -3
echo "== Queue =="
/usr/sbin/exim -bpc
} > $OUT 2>&1
# Email summary via Brevo route (sender info@)
printf "From: Skillzversity Mail Monitor <info@skillzversity.com>\nTo: postmaster@skillzversity.com\nSubject: Direct mail report %s\n\n%s\n" "$DAY" "$(cat $OUT)" | /usr/sbin/sendmail -f info@skillzversity.com postmaster@skillzversity.com
echo "report written: $OUT"
