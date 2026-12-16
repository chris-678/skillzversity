<?php
/**
 * Template: /learn/{course-slug}/ learning player.
 * Uses the active theme header/footer.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$sv_course = $GLOBALS['sv_current_course'] ?? null;
if ( ! $sv_course ) {
	$sv_slug = sanitize_title( get_query_var( 'sv_course_slug' ) );
	$sv_course = get_page_by_path( $sv_slug, OBJECT, 'sv_course' );
}

get_header();

if ( $sv_course ) {
	$sv_learn_html = SV_Shortcodes::render_learn( $sv_course->ID );
	// Phase 2B learning interactions (announcements, assignments, Q&A, drip, live, reviews).
	if ( class_exists( 'SV_P2_Player' ) ) {
		$sv_learn_html = apply_filters( 'sv_p2_learn_html', $sv_learn_html, $sv_course->ID, get_current_user_id() );
	}
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- shortcode renderer escapes internally.
	echo $sv_learn_html;
} else {
	echo '<p>' . esc_html__( 'Course not found.', 'skillzversity-lms' ) . '</p>';
}

get_footer();
