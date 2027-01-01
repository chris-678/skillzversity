<?php
/**
 * Plugin Name: SV Consent
 * Description: Cookie consent banner, Google Consent Mode v2 defaults, and
 *              analytics gating for Skillzversity. Categories: Necessary
 *              (always on), Analytics (GA4 + Analytics Pro), Marketing
 *              (future Meta pixel; nothing marketing loads today).
 * Version:     1.0.4
 * Author:      Skillzversity
 *
 * Consent storage (necessary cookies, 12 months, SameSite=Lax, Secure):
 *  - sv_consent     "1" analytics granted, "0" analytics refused.
 *                   This matches the existing sv-analytics contract: when
 *                   sv_consent exists and is not "1", gtag and the
 *                   first-party tracker do not load.
 *  - sv_consent_mkt "1" marketing granted, "0" marketing refused.
 *  - No sv_consent cookie = no choice yet. In that state this plugin
 *    blocks GA4 and the Analytics Pro tracker through the documented
 *    sv_analytics_load / sv_analytics_fp_load filters, so nothing
 *    analytics-related runs before the visitor chooses.
 *
 * Built on staging 2026-12-23, verified 26/26. Deployed live
 * 2026-12-25 with opt-in for everyone on Chris's explicit choice.
 * Copy shortened and banner reduced to Accept/Reject only
 * 2026-12-25 on Chris's direction; mechanics unchanged. Category
 * toggles remain behind the footer Cookie settings link.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Read a consent cookie: true granted, false refused, null no choice. */
function sv_consent_choice( $name ) {
	if ( ! isset( $_COOKIE[ $name ] ) ) {
		return null;
	}
	$value = sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) );
	if ( '1' === $value ) {
		return true;
	}
	if ( '0' === $value ) {
		return false;
	}
	return null;
}

function sv_consent_analytics_granted() {
	return true === sv_consent_choice( 'sv_consent' );
}

function sv_consent_marketing_granted() {
	return true === sv_consent_choice( 'sv_consent_mkt' );
}

/*
 * Gate GA4 and Analytics Pro. Both filters run last inside sv-analytics
 * and can override its decision, so pre-choice and refused states stop
 * all analytics output. Do Not Track handling stays inside sv-analytics
 * and in the tracker script itself.
 */
add_filter( 'sv_analytics_load', function ( $load ) {
	return $load && sv_consent_analytics_granted();
}, 999 );

add_filter( 'sv_analytics_fp_load', function ( $load ) {
	return $load && sv_consent_analytics_granted();
}, 999 );

/*
 * Google Consent Mode v2 defaults. Printed at wp_head priority 1, before
 * the sv-analytics gtag loader at priority 5, so the default state is
 * always set before any Google tag can run. Denied unless the visitor
 * has already granted that category on a previous visit.
 */
add_action( 'wp_head', function () {
	if ( is_admin() ) {
		return;
	}
	$analytics = sv_consent_analytics_granted() ? 'granted' : 'denied';
	$marketing = sv_consent_marketing_granted() ? 'granted' : 'denied';
	?>
<script id="sv-consent-mode">
window.dataLayer = window.dataLayer || [];
function gtag(){dataLayer.push(arguments);}
gtag('consent', 'default', {
	'analytics_storage': '<?php echo esc_js( $analytics ); ?>',
	'ad_storage': '<?php echo esc_js( $marketing ); ?>',
	'ad_user_data': '<?php echo esc_js( $marketing ); ?>',
	'ad_personalization': '<?php echo esc_js( $marketing ); ?>',
	'wait_for_update': 500
});
window.SVConsent = {
	analytics: <?php echo sv_consent_analytics_granted() ? 'true' : 'false'; ?>,
	marketing: <?php echo sv_consent_marketing_granted() ? 'true' : 'false'; ?>,
	choiceMade: <?php echo null !== sv_consent_choice( 'sv_consent' ) ? 'true' : 'false'; ?>
};
</script>
	<?php
}, 1 );

/** Banner, settings panel, styles and behaviour. Frontend only. */
add_action( 'wp_footer', function () {
	if ( is_admin() ) {
		return;
	}
	$choice_made = null !== sv_consent_choice( 'sv_consent' );
	$analytics   = sv_consent_analytics_granted();
	$marketing   = sv_consent_marketing_granted();
	$privacy_url = home_url( '/privacy-policy/' );
	// On QA staging a fixed red bar sits at the very bottom; lift the
	// banner clear of it there. No effect on production hosts.
	$host        = strtolower( preg_replace( '/:[0-9]+$/', '', $_SERVER['HTTP_HOST'] ?? '' ) );
	$bottom      = ( false !== strpos( $host, 'staging' ) || 0 === strpos( $host, 'qa.' ) ) ? '64px' : '16px';
	?>
<style id="sv-consent-css">
#sv-consent-banner{position:fixed;left:12px;right:12px;bottom:calc(12px + env(safe-area-inset-bottom,0px));z-index:100000;max-width:760px;margin:0 auto;background:rgba(7,25,56,.98);color:#fff;border:1px solid rgba(255,255,255,.18);border-top:3px solid #ff7a00;border-radius:16px;padding:12px 14px;box-shadow:0 14px 40px rgba(7,23,61,.4);font-family:inherit;display:flex;align-items:center;gap:14px}
#sv-consent-settings{position:fixed;left:16px;right:16px;bottom:<?php echo esc_html( $bottom ); ?>;z-index:100000;max-width:560px;margin:0 auto;background:#0A1F44;color:#fff;border-radius:16px;padding:20px;box-shadow:0 18px 50px rgba(7,23,61,.45);font-family:inherit}
body.sv-consent-open{padding-bottom:112px}
#sv-consent-banner h2{font-size:1rem!important;margin:0!important;white-space:nowrap}
#sv-consent-banner p{font-size:.88rem!important;line-height:1.4!important;margin:2px 0 0!important}
#sv-consent-banner .sv-consent-copy{flex:1 1 auto;min-width:0}
#sv-consent-banner .sv-consent-actions{flex:0 0 auto;flex-wrap:nowrap}
#sv-consent-banner .sv-consent-actions button{flex:0 0 auto;min-height:44px;padding:8px 18px}
@media(max-width:640px){body.sv-consent-open{padding-bottom:148px}#sv-consent-banner{flex-direction:column;align-items:stretch;gap:8px;padding:12px}#sv-consent-banner .sv-consent-actions button{flex:1 1 0}}
#sv-consent-banner[hidden],#sv-consent-settings[hidden]{display:none}
#sv-consent-banner h2,#sv-consent-settings h2{margin:0 0 8px;font-size:1.15rem;line-height:1.3;color:#fff}
#sv-consent-banner p,#sv-consent-settings p{margin:0 0 14px;font-size:.95rem;line-height:1.55;color:#DCE6FF}
#sv-consent-banner a,#sv-consent-settings a{color:#9DB8FF;text-decoration:underline}
.sv-consent-actions{display:flex;flex-wrap:wrap;gap:10px}
.sv-consent-actions button{flex:1 1 140px;min-height:48px;border-radius:999px;border:2px solid #2E6BFF;font-size:1rem;font-weight:600;cursor:pointer;padding:10px 16px}
.sv-consent-accept{background:#2E6BFF;color:#fff}
.sv-consent-reject{background:transparent;color:#fff;border-color:#9DB8FF}
.sv-consent-open-settings{background:transparent;color:#DCE6FF;border-color:transparent;text-decoration:underline;flex:1 1 100%;min-height:44px}
.sv-consent-actions button:focus-visible,.sv-consent-cat input:focus-visible{outline:3px solid #FFB020;outline-offset:2px}
.sv-consent-cat{display:flex;gap:12px;align-items:flex-start;background:rgba(255,255,255,.07);border-radius:12px;padding:14px;margin:0 0 10px}
.sv-consent-cat input{width:22px;height:22px;margin-top:2px;flex:0 0 auto;accent-color:#2E6BFF}
.sv-consent-cat strong{display:block;color:#fff;font-size:1rem;margin-bottom:2px}
.sv-consent-cat span{display:block;color:#DCE6FF;font-size:.9rem;line-height:1.5}
@media (max-width:719px){#sv-consent-banner,#sv-consent-settings{bottom:92px;max-height:calc(100vh - 120px);overflow-y:auto}.footer-bar{padding-bottom:104px!important}#sv-cookie-settings-link{display:inline-block;min-height:44px;line-height:44px}}
@media (min-width:720px){#sv-consent-banner,#sv-consent-settings{left:auto;right:24px;margin:0}}
<?php if ( '64px' === $bottom ) : ?>body{padding-bottom:52px}<?php endif; ?>
</style>
<div id="sv-consent-banner" role="dialog" aria-label="Cookie choices" <?php echo $choice_made ? 'hidden' : ''; ?>>
	<div class="sv-consent-copy"><h2>We use cookies</h2>
	<p>You choose. <a href="<?php echo esc_url( $privacy_url ); ?>">Privacy policy</a></p></div>
	<div class="sv-consent-actions">
		<button type="button" class="sv-consent-accept" data-sv-consent="accept">Accept</button>
		<button type="button" class="sv-consent-reject" data-sv-consent="reject">Reject</button>
	</div>
</div>
<div id="sv-consent-settings" role="dialog" aria-modal="false" aria-label="Cookie settings" hidden>
	<h2 tabindex="-1" id="sv-consent-settings-title">Cookie settings</h2>
	<p>Choose what we may use.</p>
	<label class="sv-consent-cat">
		<input type="checkbox" checked disabled aria-describedby="sv-cat-necessary">
		<span><strong>Necessary (always on)</strong><span id="sv-cat-necessary">Needed for sign-in, cart and security.</span></span>
	</label>
	<label class="sv-consent-cat">
		<input type="checkbox" id="sv-consent-analytics" <?php checked( $analytics ); ?>>
		<span><strong>Analytics</strong><span>Helps us understand visits.</span></span>
	</label>
	<label class="sv-consent-cat">
		<input type="checkbox" id="sv-consent-marketing" <?php checked( $marketing ); ?>>
		<span><strong>Marketing</strong><span>For advertising measurement.</span></span>
	</label>
	<div class="sv-consent-actions">
		<button type="button" class="sv-consent-accept" data-sv-consent="save">Save my choices</button>
		<button type="button" class="sv-consent-reject" data-sv-consent="reject">Reject</button>
		<button type="button" class="sv-consent-open-settings" data-sv-consent="close">Close without saving</button>
	</div>
</div>
<script id="sv-consent-js">
(function () {
	'use strict';
	var banner = document.getElementById('sv-consent-banner');
	var settings = document.getElementById('sv-consent-settings');
	if (!banner || !settings) { return; }
	function syncConsentSpace(){document.body.classList.toggle('sv-consent-open', !banner.hidden);}
	var analyticsBox = document.getElementById('sv-consent-analytics');
	var marketingBox = document.getElementById('sv-consent-marketing');
	// Sync with the actual cookies. Protects visitors if a cached page
	// was rendered for a different consent state.
	function readCookie(name) {
		var match = document.cookie.match('(?:^|; )' + name + '=([^;]*)');
		return match ? decodeURIComponent(match[1]) : null;
	}
	var savedAnalytics = readCookie('sv_consent');
	var savedMarketing = readCookie('sv_consent_mkt');
	if (savedAnalytics !== null) {
		banner.hidden = true; syncConsentSpace();
		analyticsBox.checked = savedAnalytics === '1';
		marketingBox.checked = savedMarketing === '1';
		window.SVConsent = {
			analytics: savedAnalytics === '1',
			marketing: savedMarketing === '1',
			choiceMade: true
		};
	}

	syncConsentSpace();
	function setCookie(name, value) {
		var secure = window.location.protocol === 'https:' ? '; Secure' : '';
		document.cookie = name + '=' + value + '; Path=/; Max-Age=31536000; SameSite=Lax' + secure;
	}
	function deleteCookie(name) {
		var host = window.location.hostname;
		var domains = ['', '; Domain=' + host, '; Domain=.' + host];
		// Also try the parent domain, where GA cookies are usually set.
		var parts = host.split('.');
		if (parts.length > 2) {
			var parent = parts.slice(-2).join('.');
			domains.push('; Domain=' + parent, '; Domain=.' + parent);
		}
		domains.forEach(function (domain) {
			document.cookie = name + '=; Path=/; Max-Age=0; SameSite=Lax' + domain;
		});
	}
	function clearAnalyticsCookies() {
		document.cookie.split(';').forEach(function (pair) {
			var name = pair.split('=')[0].trim();
			if (name === 'sv_vid' || name === '_ga' || name.indexOf('_ga_') === 0 || name === '_gid') {
				deleteCookie(name);
			}
		});
		deleteCookie('sv_vid');
		try { window.sessionStorage.removeItem('svap_s'); } catch (e) {}
	}
	function applyChoice(analytics, marketing) {
		var wasAnalytics = !!(window.SVConsent && window.SVConsent.analytics);
		setCookie('sv_consent', analytics ? '1' : '0');
		setCookie('sv_consent_mkt', marketing ? '1' : '0');
		if (typeof window.gtag === 'function') {
			window.gtag('consent', 'update', {
				'analytics_storage': analytics ? 'granted' : 'denied',
				'ad_storage': marketing ? 'granted' : 'denied',
				'ad_user_data': marketing ? 'granted' : 'denied',
				'ad_personalization': marketing ? 'granted' : 'denied'
			});
		}
		if (!analytics) { clearAnalyticsCookies(); }
		banner.hidden = true; syncConsentSpace();
		settings.hidden = true;
		// Reload once so server-side gating matches the new choice:
		// granting loads GA4 and Analytics Pro cleanly, withdrawing
		// stops them. Rejecting from a fresh visit needs no reload.
		if (analytics !== wasAnalytics) {
			window.location.reload();
		}
	}
	function openSettings() {
		banner.hidden = true; syncConsentSpace();
		settings.hidden = false;
		var title = document.getElementById('sv-consent-settings-title');
		if (title) { title.focus(); }
	}
	document.addEventListener('click', function (event) {
		var button = event.target.closest ? event.target.closest('[data-sv-consent]') : null;
		if (!button) { return; }
		var action = button.getAttribute('data-sv-consent');
		if (action === 'accept') { applyChoice(true, true); }
		else if (action === 'reject') { applyChoice(false, false); }
		else if (action === 'settings') { openSettings(); }
		else if (action === 'save') { applyChoice(analyticsBox.checked, marketingBox.checked); }
		else if (action === 'close') {
			settings.hidden = true;
			if (!(window.SVConsent && window.SVConsent.choiceMade)) { banner.hidden = false; syncConsentSpace(); }
		}
	});
	document.addEventListener('keydown', function (event) {
		if (event.key === 'Escape' && !settings.hidden) {
			settings.hidden = true;
			if (!(window.SVConsent && window.SVConsent.choiceMade)) { banner.hidden = false; syncConsentSpace(); }
		}
	});
	// Footer "Cookie settings" link: withdrawal as easy as giving.
	var bar = document.querySelector('.footer-bar') || document.querySelector('footer');
	if (bar && !document.getElementById('sv-cookie-settings-link')) {
		var link = document.createElement('a');
		link.id = 'sv-cookie-settings-link';
		link.href = '#cookie-settings';
		link.textContent = 'Cookie settings';
		link.style.marginLeft = '16px';
		link.addEventListener('click', function (event) {
			event.preventDefault();
			openSettings();
		});
		bar.appendChild(link);
	}
	// Deep link: /#cookie-settings opens preferences directly.
	if (window.location.hash === '#cookie-settings') { openSettings(); }
})();
</script>
	<?php
}, 50 );
