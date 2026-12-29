# Skillzversity Video Studio MVP

Live: https://skillzversity.com/studio/ (admin sign-in with WordPress administrator account)
Subdomain studio.skillzversity.com is created on the server with the same app, waiting on one Cloudflare DNS record: A record, name studio, value 104.207.66.94, proxied. No Cloudflare API access was available, so the path URL is the live one.

Server layout:
- App: /home/elajremo/www.skillzversity.com/studio/ and /home/elajremo/public_html/studio.skillzversity.com/
- Data: /home/elajremo/studio-data/ (outside web root)
- Config: /home/elajremo/studio-config.php (outside web root, chmod 600, fal_key empty, spend_cap_usd 0)

Demo mode until Chris creates a fal.ai account, funds about 10 to 20 dollars, and approves a spend cap. First proof render 5s 480p about 13 cents promo. HappyWan promo rates until 2027-01-13, then double.

Verified 2026-12-24: studio, home and career-tools all HTTP 200; authenticated state API returns seeded cast, locations, episodes; Episode 1 totals 75 seconds and 3.75 dollars promo; demo queue job completes labelled demo; no purchases, nothing posted.
