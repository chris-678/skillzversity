<?php
/**
 * Template: /certificate/{code}/ public verification page.
 *
 * Renders the template-variant certificate document (classic /
 * modern / minimal / elegant, with QR + signature) via
 * SV_Settings_Cert, honouring the Certificate settings: when public
 * verification is disabled the page answers 404-style with a
 * "verification disabled" notice.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sv_code = $GLOBALS['sv_cert_code'] ?? sanitize_text_field( get_query_var( 'sv_cert_code' ) );
if ( isset( $_GET['code'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$sv_code = sanitize_text_field( wp_unslash( $_GET['code'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
} elseif ( isset( $_GET['cert'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$sv_code = sanitize_text_field( wp_unslash( $_GET['cert'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
}

$sv_verification_enabled = ! class_exists( 'SV_Certificates' ) || SV_Certificates::verification_enabled();
if ( ! $sv_verification_enabled ) {
	status_header( 404 );
	nocache_headers();
}

get_header();

if ( ! $sv_verification_enabled ) {
	echo '<div class="sv-lms sv-certificate-wrap"><p class="sv-notice sv-notice--error">'
		. esc_html__( 'Certificate verification is currently disabled.', 'skillzversity-lms' )
		. '</p></div>';
} elseif ( class_exists( 'SV_Settings_Cert' ) ) {
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- renderer escapes internally.
	echo SV_Settings_Cert::render_certificate( $sv_code );
} else {
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- renderer escapes internally.
	echo SV_Shortcodes::render_certificate( $sv_code );
}

get_footer();
