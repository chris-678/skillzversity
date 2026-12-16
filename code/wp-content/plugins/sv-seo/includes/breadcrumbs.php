<?php
/**
 * Global breadcrumb helpers for themes: sv_seo_breadcrumbs() + [sv_breadcrumbs].
 * Kept in the global namespace on purpose so themes can call them directly.
 *
 * @package Skillzversity\Seo
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'sv_seo_breadcrumbs' ) ) {
	/**
	 * Echo (or return) visible breadcrumbs.
	 *
	 * Usage in a theme:  sv_seo_breadcrumbs();  or  echo sv_seo_breadcrumbs( false );
	 *
	 * @param bool                $echo Whether to echo. Default true.
	 * @param array<string,mixed> $args Options, e.g. ['separator' => '/'].
	 * @return string HTML when $echo is false, otherwise ''.
	 */
	function sv_seo_breadcrumbs( bool $echo = true, array $args = array() ): string {
		$html = \Skillzversity\Seo\Breadcrumbs::render( $args );
		if ( $echo ) {
			echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- built with esc_* in Breadcrumbs::render().
			return '';
		}
		return $html;
	}
}

/** Shortcode: [sv_breadcrumbs separator="/"] */
add_shortcode(
	'sv_breadcrumbs',
	static function ( $atts ): string {
		$atts = shortcode_atts( array( 'separator' => '›' ), is_array( $atts ) ? $atts : array(), 'sv_breadcrumbs' );
		return \Skillzversity\Seo\Breadcrumbs::render( array( 'separator' => (string) $atts['separator'] ) );
	}
);
