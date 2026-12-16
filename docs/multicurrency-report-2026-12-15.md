# Skillzversity multi-currency payments — build report (2026-12-15)

## Summary
Visitors can now view prices and pay in **USD (base), NGN, CAD, EUR, GBP**. The header (and mobile drawer) has a currency switcher; first-visit currency defaults from the visitor's country via Cloudflare's CF-IPCountry header; an explicit choice always overrides geo and persists (1-year cookie + account meta for logged-in users). NGN checkout is live through Paystack today. USD checkout through Paystack is configured but Paystack still rejects USD ("Currency not supported by merchant", HTTP 403) pending its international-payments review. CAD/EUR/GBP run through Stripe, which is installed and ready — only Chris's Stripe account keys remain; until keys are saved, CAD/EUR/GBP shoppers see prices in their currency and check out in USD through Paystack with a clear notice, and the moment keys are saved the store switches itself to direct CAD/EUR/GBP Stripe checkout (proven in testing).

## Plugin chosen: Divisero – Multicurrency for WooCommerce 1.0.4 (free, GPLv2)
Free-tier evidence gathered by reading plugin code on the server before committing:
- **CURCY** (woo-multi-currency, 20,000 installs): "Pay in different currencies" is in the free tier, but free is capped at **2 currencies total** — cannot cover 5.
- **FOX / WOOCS** (woocommerce-currency-switcher, 50,000 installs): free checkout-in-selected-currency ("Is multiple allowed"), also capped at **2 currencies**.
- **X-Currency** (1,000 installs): free checkout currency works (filters `woocommerce_currency`), but code hard-caps the free list at **3 currencies** (`CurrencyRepository::sort_currencies` slices to 3 without Pro).
- **Divisero** (new, ~60 installs, v1.0.4, updated 2026-12-09): free tier has **no currency limit and no feature gates found in code** — real checkout in the selected currency (`checkout_mode=selected`, `CurrencyIdentity` filters `woocommerce_currency`, cart/order priced in the shopper currency), CF-IPCountry geolocation built in, per-currency rounding, gateway-currency rules with Paystack (NGN/GHS/ZAR/KES/USD/XOF/EGP) and Stripe data, cache modes, HPOS/Store API support, WP-CLI commands. Code audit showed a clean, documented codebase; risk from its newness is mitigated by the mu-plugin gateway matrix (independent of the plugin's own gateway data), full E2E verification below, and complete backups/rollback.
- WooPayments' own multi-currency (previously switched on with NGN+USD) was disabled to avoid two currency systems: gateway `enabled=no`, feature flag `_wcpay_feature_customer_multi_currency=0`, its enabled currencies neutralised to USD-only (backed up, reversible).

## Configuration
- Currencies (Divisero option `divisero_currencies`): USD base (unchanged prices), NGN ₦ 0 decimals, CAD CA$ 2, EUR € 2, GBP £ 2, all enabled + checkout-capable.
- Rates (per 1 USD, Frankfurter v2 reference rates, 2026-12-15): **NGN 1393.08, CAD 1.4406, EUR 0.92982, GBP 0.77701**, markup 0%. Source: `https://api.frankfurter.dev/v2/rates?base=usd&quotes=ngn,cad,eur,gbp` (free, no key; Frankfurter v1/ECB does not publish NGN, v2 does).
- Rate refresh: mu-plugin WP-Cron event `sv_mc_refresh_rates` **daily at 16:40 UTC** (next run 2026-12-16 16:40 UTC), fetches Frankfurter v2, rejects any rate jumping >25% from the stored rate, updates Divisero rates (source stamped `frankfurter-v2`), clears the page cache, logs to option `sv_mc_rates_log`. Manual run: `wp sv-mc rates-refresh` (tested: updated, same rates).
- Rounding: USD unchanged. NGN nearest **100** (Divisero step 10 + mu-plugin filter `divisero_rounded_amount`). CAD/EUR/GBP charm **.99 nearest**. Examples ($100 course): ₦139,300 · CA$143.99 · €92.99 · £77.99. Sale course $13.99: ₦19,500 · CA$19.99 · €12.99 · £10.99.
- Orders record currency + rate + base-currency totals (Divisero order meta, e.g. NGN order: `_divisero_rate 1393.08`, `_divisero_base_total 14.00` for ₦19,500).

## Geo-default + toggle
- Divisero geolocation on, source = header `CF-IPCountry`. Mapping: NG→NGN, CA→CAD, GB→GBP, all 27 EU member states→EUR, US and everywhere else→USD (explicit country map in settings). Bots always USD (stable SEO/schema).
- Resolution order (Divisero Resolver, verified): explicit choice (cookie `divisero_currency`, then account meta) → geolocation → default USD. Cookie choice overrides geo (verified: CF-IPCountry NG + EUR cookie → EUR prices).
- Switcher: theme header (`divisero_switcher()` dropdown with flag/code/symbol) + mobile drawer, styled to theme tokens, works without JS (form GET `?divisero_currency=CODE` → cookie + redirect). Verified rendering with correct selected state on homepage, /courses/, course page, cart, checkout, order-pay.
- Page cache: the custom anonymous page cache (`wp-content/advanced-cache.php`) now varies its cache key by resolved currency (cookie → geo → USD, bots USD), so each currency keeps its own cached copy. Verified: CA request served CAD prices from cache HIT; public Cloudflare path (cf-cache-status DYNAMIC) converts correctly.

## Gateway routing
Matrix enforced twice: Divisero gateway overrides + mu-plugin filter `woocommerce_available_payment_gateways` (priority 9999) using the checkout currency:
- **NGN → Paystack only**
- **USD → Paystack + Stripe**
- **CAD/EUR/GBP → Stripe only**
Stripe gateway plugin `woocommerce-gateway-stripe` 11.3.0 installed, enabled, **test mode on, keys empty** (settings fields present: test/live publishable + secret). Paystack live mode + keys untouched (settings byte-identical to backup).
Interim behaviour while Stripe has no keys: CAD/EUR/GBP are display currencies at checkout — Divisero charges the USD fallback via Paystack and shows "Payments in Canadian dollar (CAD) are not available. You will pay 13.99 USD instead." before payment. The mu-plugin sync (`sv_mc_stripe_fallback_sync`) watches Stripe settings: when a key pair is saved it removes the fallbacks and enables direct CAD/EUR/GBP checkout automatically; if keys are removed it restores the fallback. Both directions were exercised in testing.

## Verification evidence (origin-direct via `--resolve` to 104.207.66.94 unless noted; no real payments made)
Test product: Data Analysis with Microsoft Excel (11761), $50 regular / $13.99 sale. Test user `sv_mc_test` (9440, since deleted).
- Display: /courses/ per cookie — USD $100.00/$13.99…; NGN ₦139,300/₦19,500; CAD CA$143.99/CA$19.99; EUR €92.99/€12.99; GBP £77.99/£10.99. Course page NGN: ₦19,500 + schema `"price":"19500.00","priceCurrency":"NGN"`. Homepage NGN converts. Bundle $100 → ₦139,300 / CA$143.99 (LMS bundle/plan display conversion patched in sv-lms: `target_price_parts`, bundle + plan price spots now use `sv_mc_convert_base()`).
- Geo (CF-IPCountry header to origin; Cloudflare sets this header on real requests): NG→NGN, CA→CAD, GB→GBP, DE→EUR, FR→EUR, PL→EUR, US→USD; cookie EUR overrides NG geo.
- Cart/checkout (logged-in session, qty 1): USD $13.99 Paystack offered; NGN ₦19,500 Paystack only; CAD cart CA$19.99 → checkout $13.99 USD fallback + notice + Paystack (interim); EUR/GBP same pattern. Switcher present on cart + checkout.
- Paystack NGN initialize: Store API checkout → order 11838 pending, `payment_status success`, redirect `https://checkout.paystack.com/1hzj6s20w5leecz`. Classic checkout → success redirect `https://checkout.paystack.com/t7fsn3qgzt3lhz7`. Abandoned before paying; orders deleted.
- Paystack USD: classic checkout → failure "Unable to process payment try again"; direct Paystack API probe (server-side, key never printed): **USD HTTP 403 "Currency not supported by merchant"**, NGN HTTP 200 "Authorization URL created", CAD HTTP 400 "No active channel to process transaction". USD will work on Paystack approval with no config change.
- Stripe matrix proof (temporary fake test keys, ~3-minute window, then removed): USD checkout offered Paystack + Stripe; NGN Paystack only; CAD/EUR/GBP Stripe only with in-currency totals (CA$19.99/€12.99/£10.99) and no fallback notice. Store API CAD+Stripe created order 11843 CAD 19.99 (base_total 13.88) and failed only because curl cannot supply Stripe.js card data ("Your payment details were not submitted") — routing/init path proven; a successful Stripe test payment needs Chris's real test keys in a browser.
- Coupon: temporary $5 fixed coupon in NGN cart → discount ₦6,966, total ₦12,534. Coupon deleted after.
- Order-pay for NGN order: ₦19,500 with Paystack "Pay Now" button.
- Store API note: USD/CAD Paystack failures through the Store API surface as HTTP 500 from a WooCommerce core TypeError (`Legacy.php:80 array_merge null` in `process_legacy_payment`) after the order is created pending. The site's real checkout is classic, where the failure shows a clean notice. Flagged for awareness; no action needed unless block checkout/Store API checkout is adopted.
- Health after cleanup: /, /courses/, course page, /terms-and-conditions/, /cart/, /login/ → 200 (origin + public); /checkout/ anon → 302 to login (login-before-checkout, expected). No new site fatals in error_log from this work (only wp-cli eval quoting parse errors from test commands). Divisero health: all good.

## Terms page (7165, /terms-and-conditions/)
Section 4.1 rewritten: prices set in USD, payable in USD/NGN/CAD/EUR/GBP via the currency selector, converted at the checkout rate; payments via Paystack (NGN; USD) and Stripe (CAD/EUR/GBP; USD). Section 4.3: rates updated regularly, checkout rate applies. Refund sentence: refunds issued **in the original payment currency** through the original provider. Refund window (30 days), 50% completion threshold, and all other confirmed terms unchanged (verified present). Caches purged; public page verified.

## Chris's remaining steps — Stripe activation
1. Create a Stripe account at stripe.com (Canada; business details for Skillzversity, identity verification with government ID, bank account for CAD payouts, SIN/business number as Stripe requests). This must be Chris personally.
2. In WordPress: WooCommerce → Settings → Payments → Stripe → enter keys via the secure settings screen (test keys first: publishable `pk_test_…` + secret `sk_test_…`). Keep **test mode on** for the first test.
3. The store auto-activates: within a page load of saving keys, CAD/EUR/GBP switch from USD-fallback to direct Stripe checkout (no other setting to change).
4. Test purchase in CAD with Stripe test card 4242 4242 4242 4242 (any future expiry/CVC), confirm order shows CAD + Stripe, then refund it in Stripe test mode.
5. Switch Stripe test mode **off**, save live keys (`pk_live_…`/`sk_live_…`), set the webhook endpoint Stripe shows (WooCommerce → Settings → Payments → Stripe → webhook secret) if prompted, and make one small real CAD purchase + refund to confirm live flow.
6. Paystack USD: nothing to do — when Paystack approves international payments (~48h from 2026-12-15), USD Paystack checkout starts working with the existing configuration. Optional check: `wp sv-mc rates-refresh` is automatic; Divisero admin is under WooCommerce → Settings → Multicurrency (currencies/rates/gateway rules visible there).

## Backups / rollback
`/home/elajremo/recovery-2026-12-15-multicurrency/` (700 dir, 600 files): WooCommerce options TSV, Paystack + WooPayments settings JSON, WooPayments multi-currency options, active plugin list, theme header/functions/style, advanced-cache.php.bak, 4 sv-lms files touched, Terms 7165 original content, mu-plugin list + copies.
Rollback: deactivate Divisero + Stripe gateway, restore theme files + advanced-cache.php, remove mu-plugin `sv-multicurrency.php`, restore Terms content, re-enable WooPayments gateway/MC from backup options if wanted.

## Files changed
- Plugins installed: divisero-multicurrency-for-woocommerce 1.0.4, woocommerce-gateway-stripe 11.3.0.
- New mu-plugin: `wp-content/mu-plugins/sv-multicurrency.php` (gateway matrix, NGN rounding, daily Frankfurter rates cron + `wp sv-mc rates-refresh`, Stripe fallback auto-sync, `sv_mc_convert_base()`).
- `wp-content/advanced-cache.php`: cache key varies by resolved currency.
- Theme: `header.php` (switcher in header actions + drawer), `style.css` (switcher styles).
- sv-lms: bundle/plan price displays convert from USD meta (4 files).
- Options: divisero_currencies, divisero_rates, divisero_settings, woocommerce_stripe_settings (enabled, testmode yes, keys empty), WooPayments gateway disabled + MC feature off. Paystack settings untouched.
- Terms page 7165 payments section updated.

## Cleanup done
Test orders 11838–11843 deleted, test coupon deleted, test user 9440 deleted, carts/sessions cleared, page + object caches purged. No real payments were made (Paystack authorization pages abandoned; Stripe test used fake keys with no card data).
