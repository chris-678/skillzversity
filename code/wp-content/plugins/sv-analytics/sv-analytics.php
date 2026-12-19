<?php
/**
 * Plugin Name:       Skillzversity Analytics
 * Description:       Lean GA4 for Skillzversity: gtag.js loader, outbound/download events, WooCommerce purchase and LMS enrollment events. Replaces MonsterInsights + Site Kit analytics.
 * Version:           1.0.1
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

const VERSION    = '1.0.1';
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

require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-tracking.php';
require_once __DIR__ . '/includes/class-dashboard.php';

function init(): void {
	Settings::init();
	Tracking::init();
	Dashboard::init();
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\\init' );

function activate(): void {
	if ( false === get_option( OPTION_KEY, false ) ) {
		add_option( OPTION_KEY, defaults(), '', false );
	}
}
register_activation_hook( __FILE__, __NAMESPACE__ . '\\activate' );
