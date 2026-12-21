<?php
/**
 * Analytics Pro frontend tracker loader (async, consent-aware).
 *
 * @package Skillzversity\Analytics
 */

namespace Skillzversity\Analytics\Pro;

defined( 'ABSPATH' ) || exit;

final class Tracker {

	public static function init(): void {
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ), 20 );
	}

	public static function enqueue(): void {
		if ( is_admin() || ! \Skillzversity\Analytics\should_track_first_party() ) {
			return;
		}

		$ctx = array( 'ptype' => 'page', 'oid' => 0, 'search' => '' );
		if ( function_exists( 'is_checkout' ) && is_checkout() && ! ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) ) {
			$ctx['ptype'] = 'checkout';
		} elseif ( is_singular() ) {
			$ctx['ptype'] = (string) get_post_type();
			$ctx['oid']   = (int) get_the_ID();
		} elseif ( is_search() ) {
			$ctx['ptype']  = 'search';
			$ctx['search'] = substr( sanitize_text_field( get_search_query() ), 0, 100 );
		} elseif ( is_front_page() ) {
			$ctx['ptype'] = 'home';
		} elseif ( is_post_type_archive() ) {
			$ctx['ptype'] = 'archive:' . (string) get_post_type();
		}

		/** @var string[] $extensions Filter: sv_analytics_download_extensions (shared with GA4 tracking). */
		$extensions = (array) apply_filters(
			'sv_analytics_download_extensions',
			array( 'pdf', 'zip', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'csv', 'mp3', 'mp4', 'mov', 'epub' )
		);

		wp_enqueue_script(
			'sv-analytics-tracker',
			plugins_url( 'assets/tracker.js', dirname( __DIR__, 2 ) . '/sv-analytics.php' ),
			array(),
			\Skillzversity\Analytics\VERSION,
			array( 'strategy' => 'async', 'in_footer' => true )
		);
		wp_add_inline_script(
			'sv-analytics-tracker',
			'window.SVAP=' . wp_json_encode(
				array(
					'endpoint' => rest_url( 'sv-analytics/v1/collect' ),
					'token'    => Ingest::token(),
					'ctx'      => $ctx,
					'ext'      => array_values( array_map( 'strtolower', $extensions ) ),
				)
			) . ';',
			'before'
		);
	}
}
