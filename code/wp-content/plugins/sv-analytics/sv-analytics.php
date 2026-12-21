<?php
/**
 * Plugin Name:       Skillzversity Analytics
 * Description:       GA4 dual-tracking plus Analytics Pro: first-party pageview/session/funnel/learning/revenue analytics stored on your own server, with server-side LMS and WooCommerce events.
 * Version:           2.0.0
 * Author:            Skillzversity
 * Text Domain:       sv-analytics
 * Domain Path:       /languages
 * Requires at least: 6.0
 * Requires PHP:      8.0
 *
 * Extensibility filters (documented at each call site):
 *  - sv_analytics_load, sv_analytics_measurement_id, sv_analytics_config
 *  - sv_analytics_download_extensions, sv_analytics_purchase_data
 *  - sv_analytics_enrollment_data, sv_analytics_settings_defaults
 *
 * Consent: when a `sv_consent` cookie exists and is not "1", gtag is not loaded.
 * The sv_analytics_load filter runs last and can override that decision.
 *
 * @package Skillzversity\Analytics
 */

namespace Skillzversity\Analytics;

defined( 'ABSPATH' ) || exit;

const VERSION    = '2.0.0';
const OPTION_KEY = 'sv_analytics_settings';

/** @return array<string,mixed> */
function defaults(): array {
	return (array) apply_filters(
		'sv_analytics_settings_defaults',
		array(
			'measurement_id'      => '', // No baked-in property: set your own GA4 ID in Settings (empty = tracking off).
			'track_admins'        => 0,
			'outbound_tracking'   => 1,
			'download_tracking'   => 1,
			'purchase_tracking'   => 1,
			'enrollment_tracking' => 1,
			'fp_enabled'          => 1,
			'ga4_dual'            => 1,
			'retention_months'    => 13,
			'exclude_roles'       => '',
			'exclude_ips'         => '',
		)
	);
}

/**
 * Read one setting (or the whole merged array when $key is null).
 *
 * @param string|null $key Setting key.
 * @return mixed
 */
function settings( ?string $key = null ): mixed {
	$all = array_merge( defaults(), (array) get_option( OPTION_KEY, array() ) );
	return null === $key ? $all : ( $all[ $key ] ?? null );
}

/** Validated GA4 measurement ID ('' when unset/invalid). Filter: sv_analytics_measurement_id. */
function measurement_id(): string {
	$id = strtoupper( trim( (string) settings( 'measurement_id' ) ) );
	/** @param string $id GA4 measurement ID (G-XXXXXXXXXX). */
	$id = strtoupper( trim( (string) apply_filters( 'sv_analytics_measurement_id', $id ) ) );
	return 1 === preg_match( '/^G-[A-Z0-9]+$/', $id ) ? $id : '';
}

/**
 * Whether gtag should load on this request.
 *
 * Order: valid ID required -> admin exclusion -> sv_consent cookie -> filter.
 * Filter: sv_analytics_load (bool $load). Returning false disables all tracking output.
 */
function should_load(): bool {
	if ( ! settings( 'ga4_dual' ) ) {
		return false;
	}
	if ( '' === measurement_id() ) {
		return false;
	}
	$load = true;
	if ( is_user_logged_in() && current_user_can( 'manage_options' ) && ! settings( 'track_admins' ) ) {
		$load = false;
	}
	// Consent-friendly: an explicit non-"1" consent cookie suppresses loading.
	if ( isset( $_COOKIE['sv_consent'] ) ) {
		$consent = sanitize_text_field( wp_unslash( $_COOKIE['sv_consent'] ) );
		if ( '1' !== $consent ) {
			$load = false;
		}
	}
	/** @param bool $load Whether to load gtag on this request. */
	return (bool) apply_filters( 'sv_analytics_load', $load );
}

/**
 * Whether first-party (Analytics Pro) tracking may run for this request.
 * Mirrors the GA4 consent rule: an explicit non-"1" sv_consent cookie stops
 * tracking. Also honors role/IP exclusions and Do-Not-Track.
 */
function should_track_first_party(): bool {
	if ( ! settings( 'fp_enabled' ) ) {
		return false;
	}
	if ( isset( $_COOKIE['sv_consent'] ) ) {
		$consent = sanitize_text_field( wp_unslash( $_COOKIE['sv_consent'] ) );
		if ( '1' !== $consent ) {
			return false;
		}
	}
	if ( isset( $_SERVER['HTTP_DNT'] ) && '1' === sanitize_text_field( wp_unslash( $_SERVER['HTTP_DNT'] ) ) ) {
		return false;
	}
	if ( is_user_logged_in() ) {
		if ( current_user_can( 'manage_options' ) && ! settings( 'track_admins' ) ) {
			return false;
		}
		$excluded = array_filter( array_map( 'trim', explode( ',', (string) settings( 'exclude_roles' ) ) ) );
		if ( $excluded ) {
			$user = wp_get_current_user();
			if ( array_intersect( $excluded, (array) $user->roles ) ) {
				return false;
			}
		}
	}
	$ips = array_filter( array_map( 'trim', preg_split( '/[\s,]+/', (string) settings( 'exclude_ips' ) ) ) );
	if ( $ips ) {
		$anon = Pro\Ingest::anonymized_ip();
		$raw  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( in_array( $raw, $ips, true ) || in_array( $anon, $ips, true ) ) {
			return false;
		}
	}
	/** @param bool $track Whether first-party tracking may run. */
	return (bool) apply_filters( 'sv_analytics_fp_load', true );
}

require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-tracking.php';
require_once __DIR__ . '/includes/class-dashboard.php';
require_once __DIR__ . '/includes/pro/class-schema.php';
require_once __DIR__ . '/includes/pro/class-geo.php';
require_once __DIR__ . '/includes/pro/class-ingest.php';
require_once __DIR__ . '/includes/pro/class-tracker.php';
require_once __DIR__ . '/includes/pro/class-server-events.php';
require_once __DIR__ . '/includes/pro/class-demographics.php';
require_once __DIR__ . '/includes/pro/class-segments.php';
require_once __DIR__ . '/includes/pro/class-ga4-bridge.php';
require_once __DIR__ . '/includes/pro/class-reports.php';
require_once __DIR__ . '/includes/pro/class-advisor.php';
require_once __DIR__ . '/includes/pro/class-dashboard-pro.php';

function init(): void {
	Settings::init();
	Tracking::init();
	Dashboard::init();
	Pro\Schema::init();
	Pro\Geo::init();
	Pro\Ingest::init();
	Pro\Tracker::init();
	Pro\Server_Events::init();
	Pro\Demographics::init();
	Pro\GA4_Bridge::init();
	Pro\Advisor::init();
	Pro\Dashboard_Pro::init();
	if ( get_option( Pro\Schema::DB_VERSION_OPTION ) !== Pro\Schema::DB_VERSION ) {
		Pro\Schema::install();
		Pro\Dashboard_Pro::grant_caps();
		Pro\Ingest::token();
	}
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\\init' );

function activate(): void {
	if ( false === get_option( OPTION_KEY, false ) ) {
		add_option( OPTION_KEY, defaults(), '', false );
	}
	Pro\Schema::install();
	Pro\Dashboard_Pro::grant_caps();
	Pro\Ingest::token();
}
register_activation_hook( __FILE__, __NAMESPACE__ . '\\activate' );

function deactivate(): void {
	Pro\Schema::unschedule();
	wp_clear_scheduled_hook( 'sv_analytics_pro_geo_refresh' );
	wp_clear_scheduled_hook( 'sv_ap_advisor_weekly' );
}
register_deactivation_hook( __FILE__, __NAMESPACE__ . '\\deactivate' );
