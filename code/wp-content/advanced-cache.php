<?php
/**
 * Skillzversity anonymous page cache (advanced-cache drop-in).
 * Serves static HTML for anonymous GET requests only. Strict exclusions:
 * logged-in, Woo session/cart, auth, account, learn, admin, REST, POST,
 * search, and any request with non-allowlisted query args.
 *
 * Multi-currency (2026-12-15): the cache key varies by the visitor's
 * resolved currency (Divisero cookie choice first, then CF-IPCountry
 * geolocation, bots always USD), so each currency keeps its own copy.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function sv_pagecache_eligible() {
	if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { return false; }
	if ( defined( 'DOING_CRON' ) || defined( 'DOING_AJAX' ) || defined( 'REST_REQUEST' ) || defined( 'WP_CLI' ) ) { return false; }
	$uri = $_SERVER['REQUEST_URI'] ?? '/';
	$path = parse_url( $uri, PHP_URL_PATH ) ?: '/';
	$excluded_prefixes = array( '/wp-admin', '/wp-login.php', '/wp-json', '/login', '/register', '/dashboard', '/settings', '/learn', '/cart', '/checkout', '/my-account', '/izuchrisa', '/teach', '/instructors/apply', '/certificate', '/tools/resume-builder', '/tools/portfolio-builder', '/portfolio/', '/partner-showcase/' ); // portfolio: nonce + publish/unpublish/delete/takedown must take effect at once and views must count (QA 2026-12-25). // resume-builder: auth-gated tool; bot OG render must never be page-cached for humans. // /certificate: rate-limited + noindex (A-10), never page-cached.
	foreach ( $excluded_prefixes as $p ) { if ( 0 === strpos( $path, $p ) ) { return false; } }
	// Query args: allow only tracking params (stripped from cache key).
	$q = array();
	parse_str( (string) parse_url( $uri, PHP_URL_QUERY ), $q );
	$allowed = array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'fbclid', 'gclid' );
	foreach ( array_keys( $q ) as $k ) { if ( ! in_array( $k, $allowed, true ) ) { return false; } }
	// Cookies: any auth/session/cart cookie disqualifies.
	foreach ( array_keys( $_COOKIE ?? array() ) as $c ) {
		if ( 0 === strpos( $c, 'wordpress_logged_in_' ) || 0 === strpos( $c, 'wp_woocommerce_session_' ) || 0 === strpos( $c, 'wordpress_sec_' ) || 'woocommerce_items_in_cart' === $c || 'woocommerce_cart_hash' === $c || 0 === strpos( $c, 'comment_author_' ) ) { return false; }
	}
	return true;
}

function sv_pagecache_currency() {
	$valid = array( 'USD', 'NGN', 'CAD', 'EUR', 'GBP' );
	$cookie = strtoupper( (string) ( $_COOKIE['divisero_currency'] ?? '' ) );
	if ( in_array( $cookie, $valid, true ) ) { return $cookie; }
	$ua = (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' );
	if ( preg_match( '/bot|crawl|spider|slurp|bingpreview|facebookexternalhit|whatsapp|telegram|discord/i', $ua ) ) { return 'USD'; }
	$country = strtoupper( (string) ( $_SERVER['HTTP_CF_IPCOUNTRY'] ?? '' ) );
	if ( 'NG' === $country ) { return 'NGN'; }
	if ( 'CA' === $country ) { return 'CAD'; }
	if ( 'GB' === $country ) { return 'GBP'; }
	$eu = array( 'AT','BE','BG','HR','CY','CZ','DK','EE','FI','FR','DE','GR','HU','IE','IT','LV','LT','LU','MT','NL','PL','PT','RO','SK','SI','ES','SE' );
	if ( in_array( $country, $eu, true ) ) { return 'EUR'; }
	return 'USD';
}


function sv_pagecache_consent_bucket() {
	$a = $_COOKIE['sv_consent'] ?? '';
	$m = $_COOKIE['sv_consent_mkt'] ?? '';
	$a = ( '1' === $a || '0' === $a ) ? $a : 'n';
	$m = ( '1' === $m || '0' === $m ) ? $m : 'n';
	return 'c' . $a . $m;
}

function sv_pagecache_file() {
	$path = parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH ) ?: '/';
	$host = preg_replace( '/[^a-z0-9.\\-]/i', '', $_SERVER['HTTP_HOST'] ?? 'site' );
	$dir = WP_CONTENT_DIR . '/cache/sv-page/' . $host;
	return array( $dir, $dir . '/' . md5( $path . '|' . sv_pagecache_currency() . '|' . sv_pagecache_consent_bucket() ) . '.html' );
}

if ( sv_pagecache_eligible() ) {
	list( $sv_dir, $sv_file ) = sv_pagecache_file();
	if ( is_file( $sv_file ) && ( time() - filemtime( $sv_file ) ) < 2700 ) {
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'X-SV-Cache: HIT' );
		readfile( $sv_file );
		exit;
	}
	// Capture this render for next time.
	ob_start( function ( $html ) use ( $sv_dir, $sv_file ) {
		if ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) { return $html; }
		// CR-5 (QA 2026-12-18): never cache non-200 responses. A cached
		// 404 body was served with an implicit 200 (soft-404).
		$sv_code = http_response_code();
		if ( $sv_code && 200 !== (int) $sv_code ) { return $html; }
		if ( strlen( $html ) < 500 || false === strpos( $html, '</html>' ) ) { return $html; }
		if ( ! is_dir( $sv_dir ) ) { @mkdir( $sv_dir, 0755, true ); }
		$tmp = $sv_file . '.' . getmypid() . '.tmp';
		if ( false !== @file_put_contents( $tmp, $html . "\n<!-- sv-page-cache " . gmdate( 'c' ) . " -->", LOCK_EX ) ) { @rename( $tmp, $sv_file ); }
		if ( ! headers_sent() ) { header( 'X-SV-Cache: MISS' ); }
		return $html;
	} );
}
