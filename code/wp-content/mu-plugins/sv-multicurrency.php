<?php
/**
 * Skillzversity multi-currency glue (2026-12-15).
 *
 * Works with the Divisero multi-currency plugin (currencies, rates,
 * geolocation via CF-IPCountry, checkout-in-selected-currency):
 *  1. Enforces the gateway matrix per checkout currency.
 *  2. Rounds NGN prices to the nearest 100.
 *  3. Refreshes exchange rates daily from Frankfurter v2 (free, no key).
 *  4. Keeps a USD checkout fallback for EUR/GBP until the EU/UK VAT
 *     route is decided, and for CAD only while Stripe has no API keys.
 *  5. Provides sv_mc_convert_base() for LMS bundle/plan price displays
 *     that read raw USD meta instead of WooCommerce product prices.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/* ---------------------------------------------------------------------
 * 1. Gateway matrix
 *    NGN -> Paystack only
 *    USD -> Paystack + Stripe
 *    CAD/EUR/GBP -> Stripe only
 * Uses the checkout currency (get_woocommerce_currency() follows the
 * active/fallback checkout currency through Divisero's filters).
 * ------------------------------------------------------------------- */
add_filter( 'woocommerce_available_payment_gateways', 'sv_mc_gateway_matrix', 9999 );
function sv_mc_gateway_matrix( $gateways ) {
	if ( ! is_array( $gateways ) || empty( $gateways ) ) {
		return $gateways;
	}
	$currency = function_exists( 'get_woocommerce_currency' ) ? strtoupper( (string) get_woocommerce_currency() ) : 'USD';
	$allowed  = array(
		'NGN' => array( 'paystack' ),
		'USD' => array( 'paystack', 'stripe' ),
		'CAD' => array( 'stripe' ),
		// EUR/GBP: EU/UK VAT route undecided (Chris, Thu 2026-12-17) - no
		// direct charging. Divisero fallback converts checkout to USD, so
		// these entries only fire if the fallback is inactive: fail closed.
		'EUR' => array(),
		'GBP' => array(),
	);
	if ( ! isset( $allowed[ $currency ] ) ) {
		return $gateways;
	}
	foreach ( array_keys( $gateways ) as $id ) {
		$is_stripe = ( 'stripe' === $id || 0 === strpos( $id, 'stripe_' ) );
		$ok        = in_array( $id, $allowed[ $currency ], true ) || ( $is_stripe && in_array( 'stripe', $allowed[ $currency ], true ) );
		if ( ! $ok ) {
			unset( $gateways[ $id ] );
		}
	}
	return $gateways;
}

/* ---------------------------------------------------------------------
 * 2. NGN rounding: nearest 100 (Divisero steps stop at 10).
 * ------------------------------------------------------------------- */
add_filter( 'divisero_rounded_amount', 'sv_mc_ngn_rounding', 10, 3 );
function sv_mc_ngn_rounding( $rounded, $amount, $code ) {
	if ( 'NGN' !== strtoupper( (string) $code ) ) {
		return $rounded;
	}
	$result = round( (float) $amount / 100 ) * 100;
	if ( $result <= 0 && (float) $amount > 0 ) {
		$result = 100;
	}
	return $result;
}

/* ---------------------------------------------------------------------
 * 3. Convert a base-currency (USD) amount to the active currency with
 *    product-price rounding. For LMS bundle/plan displays.
 * ------------------------------------------------------------------- */
function sv_mc_convert_base( $amount ) {
	$amount = (float) $amount;
	if ( is_admin() && ! wp_doing_ajax() ) {
		return $amount;
	}
	if ( $amount <= 0 || ! class_exists( '\\Divisero\\Core\\Plugin' ) ) {
		return $amount;
	}
	$converter = \Divisero\Core\Plugin::get( 'converter' );
	if ( ! $converter || ! function_exists( 'divisero_get_active_currency' ) ) {
		return $amount;
	}
	return $converter->convert( $amount, divisero_get_active_currency(), '', 'product' );
}

/* ---------------------------------------------------------------------
 * 4. Daily exchange-rate refresh (Frankfurter v2).
 * ------------------------------------------------------------------- */
add_action( 'init', 'sv_mc_schedule_rates' );
function sv_mc_schedule_rates() {
	if ( wp_next_scheduled( 'sv_mc_refresh_rates' ) ) {
		return;
	}
	// Next 16:40 UTC (after the daily reference-rate publication).
	$now   = time();
	$today = strtotime( gmdate( 'Y-m-d', $now ) . ' 16:40:00 UTC' );
	$next  = $today > $now ? $today : $today + DAY_IN_SECONDS;
	wp_schedule_event( $next, 'daily', 'sv_mc_refresh_rates' );
}
add_action( 'sv_mc_refresh_rates', 'sv_mc_refresh_rates' );

function sv_mc_refresh_rates() {
	$log_entry = array( 'time' => gmdate( 'c' ), 'result' => '', 'rates' => array() );
	$url       = 'https://api.frankfurter.dev/v2/rates?base=usd&quotes=ngn,cad,eur,gbp';
	$response  = wp_remote_get( $url, array( 'timeout' => 20 ) );
	if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
		$log_entry['result'] = 'fetch_failed';
		sv_mc_log_rates( $log_entry );
		return $log_entry;
	}
	$rows = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( ! is_array( $rows ) ) {
		$log_entry['result'] = 'bad_json';
		sv_mc_log_rates( $log_entry );
		return $log_entry;
	}
	$fetched = array();
	foreach ( $rows as $row ) {
		if ( isset( $row['quote'], $row['rate'] ) && is_numeric( $row['rate'] ) ) {
			$fetched[ strtoupper( (string) $row['quote'] ) ] = (float) $row['rate'];
		}
	}
	$data    = get_option( 'divisero_rates', array() );
	$current = isset( $data['rates'] ) && is_array( $data['rates'] ) ? $data['rates'] : array();
	$apply   = array();
	foreach ( array( 'NGN', 'CAD', 'EUR', 'GBP' ) as $code ) {
		if ( ! isset( $fetched[ $code ] ) || $fetched[ $code ] <= 0 ) {
			continue;
		}
		$old = isset( $current[ $code ] ) ? (float) $current[ $code ] : 0;
		// Sanity guard: ignore jumps over 25% (bad feed protection).
		if ( $old > 0 && abs( $fetched[ $code ] - $old ) / $old > 0.25 ) {
			$log_entry['result'] .= $code . '_rejected_jump ';
			continue;
		}
		$apply[ $code ] = $fetched[ $code ];
	}
	if ( empty( $apply ) ) {
		$log_entry['result'] .= 'nothing_applied';
		sv_mc_log_rates( $log_entry );
		return $log_entry;
	}
	$rates_repo = class_exists( '\\Divisero\\Core\\Plugin' ) ? \Divisero\Core\Plugin::get( 'rates' ) : null;
	if ( $rates_repo ) {
		$manual = array();
		foreach ( array_keys( $apply ) as $code ) {
			$manual[ $code ] = true;
		}
		$rates_repo->save_manual( $apply, array(), $manual );
		$data = get_option( 'divisero_rates', array() );
		foreach ( array_keys( $apply ) as $code ) {
			$data['sources'][ $code ] = 'frankfurter-v2';
		}
		$data['source']     = 'frankfurter-v2';
		$data['updated_at'] = time();
		update_option( 'divisero_rates', $data, true );
	}
	$log_entry['result'] .= 'updated';
	$log_entry['rates']   = $apply;
	sv_mc_log_rates( $log_entry );
	sv_mc_clear_page_cache();
	return $log_entry;
}

function sv_mc_log_rates( $entry ) {
	$log = get_option( 'sv_mc_rates_log', array() );
	if ( ! is_array( $log ) ) {
		$log = array();
	}
	array_unshift( $log, $entry );
	update_option( 'sv_mc_rates_log', array_slice( $log, 0, 20 ), false );
}

function sv_mc_clear_page_cache() {
	$dir = WP_CONTENT_DIR . '/cache/sv-page';
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$it = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $it as $file ) {
		if ( $file->isFile() && 'html' === strtolower( $file->getExtension() ) ) {
			@unlink( $file->getPathname() );
		}
	}
}

/* ---------------------------------------------------------------------
 * 5. USD fallback for CAD/EUR/GBP while Stripe has no keys.
 *    Removed automatically once a Stripe key pair is saved;
 *    restored if the keys are removed again.
 * ------------------------------------------------------------------- */
add_action( 'init', 'sv_mc_stripe_fallback_sync', 99 );
function sv_mc_stripe_fallback_sync() {
	$stripe   = get_option( 'woocommerce_stripe_settings', array() );
	$has_keys = false;
	if ( is_array( $stripe ) && 'yes' === ( $stripe['enabled'] ?? '' ) ) {
		$live = ! empty( $stripe['publishable_key'] ) && ! empty( $stripe['secret_key'] );
		$test = ! empty( $stripe['test_publishable_key'] ) && ! empty( $stripe['test_secret_key'] );
		$has_keys = $live || $test;
	}
	$settings  = get_option( 'divisero_settings', array() );
	if ( ! is_array( $settings ) ) {
		return;
	}
	$fallbacks = isset( $settings['fallbacks'] ) && is_array( $settings['fallbacks'] ) ? $settings['fallbacks'] : array();
	// EUR/GBP keep the USD fallback until Chris decides the EU/UK VAT
	// route (Thu 2026-12-17); CAD goes direct once Stripe keys exist.
	$wanted    = $has_keys ? array( 'EUR' => 'USD', 'GBP' => 'USD' ) : array( 'CAD' => 'USD', 'EUR' => 'USD', 'GBP' => 'USD' );
	$changed   = false;
	if ( $fallbacks !== $wanted ) {
		$settings['fallbacks'] = $wanted;
		update_option( 'divisero_settings', $settings, true );
		do_action( 'divisero_settings_saved' );
		$changed = true;
	}
	// Without Stripe keys CAD/EUR/GBP cannot be paid in directly, so mark
	// them display-only at checkout: Divisero then charges the USD
	// fallback and tells the shopper before payment. With keys, direct
	// checkout in CAD/EUR/GBP switches back on.
	if ( class_exists( '\\Divisero\\Core\\Plugin' ) ) {
		$repo = \Divisero\Core\Plugin::get( 'currencies' );
		if ( $repo ) {
			$records = array();
			$diff    = false;
			foreach ( $repo->all() as $code => $record ) {
				if ( in_array( $code, array( 'CAD', 'EUR', 'GBP' ), true ) ) {
					// CAD direct with keys; EUR/GBP stay display-only (VAT hold).
					$want_checkout = ( 'CAD' === $code ) ? $has_keys : false;
					if ( (bool) ( $record['checkout'] ?? false ) !== $want_checkout ) {
						$record['checkout'] = $want_checkout;
						$diff               = true;
					}
				}
				unset( $record['base'] );
				$records[] = $record;
			}
			if ( $diff ) {
				$repo->save( $records );
				$changed = true;
			}
		}
	}
	if ( $changed ) {
		sv_mc_clear_page_cache();
	}
}

/* WP-CLI: wp sv-mc rates-refresh */
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command(
		'sv-mc rates-refresh',
		function () {
			$result = sv_mc_refresh_rates();
			WP_CLI::success( wp_json_encode( $result ) );
		}
	);
}
