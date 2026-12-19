<?php
/**
 * Plugin Name: Skillzversity Legacy Redirects
 * Description: 301s from old Tutor LMS / BuddyPress URLs to the custom LMS (live swap 2026-12-15; extended 2026-12-15 404 triage + Articles section).
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

add_action( 'template_redirect', function () {
	if ( is_admin() ) { return; }
	$path = trim( (string) parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ), '/' );

	$static = array(
		'tutor-login'          => '/login/',
		'tutor-login-2'        => '/login/',
		'student-registration' => '/register/',
		'tutor-certificate'    => '/dashboard/',
		'marketplace'          => '/courses/',
		// Legacy cleanup 2026-12-15: retired demo/legacy pages (now drafted).
		'subscription'         => '/courses/',
		'membership-pricing'   => '/courses/',
		'our-team'             => '/about-us/',
		'about-us-2'           => '/about-us/',
		'hilltop-registration' => '/register/',
		'instructor-registration' => '/teach/',
		// Refreshed 2026 post slug.
		'top-10-tech-skills-to-learn-and-monetize-in-2025' => '/top-10-tech-skills-to-learn-in-2026/',
	);
	if ( isset( $static[ $path ] ) ) {
		wp_safe_redirect( home_url( $static[ $path ] ), 301 );
		exit;
	}

	// --- Articles section (2026-12-15): /blog/ -> /articles/, old category base -> new. ---
	if ( preg_match( '#^blog(?:/(.*))?$#', $path, $m ) ) {
		$rest = isset( $m[1] ) ? trim( $m[1], '/' ) : '';
		wp_safe_redirect( home_url( '/articles/' . ( '' !== $rest ? $rest . '/' : '' ) ), 301 );
		exit;
	}
	if ( preg_match( '#^category/([^/]+)(?:/(.*))?$#', $path, $m ) ) {
		$rest = isset( $m[2] ) ? trim( $m[2], '/' ) : '';
		wp_safe_redirect( home_url( '/articles/category/' . sanitize_title( $m[1] ) . '/' . ( '' !== $rest ? $rest . '/' : '' ) ), 301 );
		exit;
	}

	// --- Sitemap aliases: point every legacy sitemap URL at the real one. ---
	if ( preg_match( '#^(wp-sitemap.*|sitemap[0-9]+\.xml|sitemap-[0-9]+\.xml|sitemap\.rss)$#', $path ) ) {
		wp_safe_redirect( home_url( '/sitemap.xml' ), 301 );
		exit;
	}

	global $wpdb;

	// Helper: resolve a Tutor lesson/quiz/assignment slug to its new learn URL.
	$resolve_item = static function ( string $kind, string $slug ) use ( $wpdb ): ?string {
		$tutor_type = array(
			'lessons'     => 'lesson',
			'quizzes'     => 'tutor_quiz',
			'assignments' => 'tutor_assignments',
		)[ $kind ] ?? null;
		if ( ! $tutor_type ) { return null; }
		$tutor_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = %s LIMIT 1", $slug, $tutor_type ) );
		if ( ! $tutor_id ) { return null; }
		$sv_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sv_tutor_source_id' AND meta_value = %d LIMIT 1", $tutor_id ) );
		if ( ! $sv_id ) { return null; }
		$course_id = (int) get_post_meta( $sv_id, '_sv_course_id', true );
		$course    = $course_id ? get_post( $course_id ) : null;
		if ( $course && 'publish' === $course->post_status ) {
			return home_url( '/learn/' . $course->post_name . '/?item=' . $sv_id );
		}
		return null;
	};

	// --- Nested Tutor lesson URLs: /courses/<course>/(lessons|quizzes|assignments)/<item>/[/feed] ---
	if ( preg_match( '#^courses/([^/]+)/(lessons|quizzes|assignments)/([^/]+)(?:/feed(?:/(?:feed|rdf|rss|rss2|atom))?)?/?$#', $path, $m ) ) {
		$target = $resolve_item( $m[2], sanitize_title( $m[3] ) );
		if ( ! $target ) {
			$course = get_page_by_path( sanitize_title( $m[1] ), OBJECT, 'sv_course' );
			$target = ( $course && 'publish' === $course->post_status )
				? home_url( '/courses/' . $course->post_name . '/' )
				: home_url( '/courses/' );
		}
		wp_safe_redirect( $target, 301 );
		exit;
	}

	// --- Top-level Tutor lesson/quiz URLs: /(lessons|quizzes)/<slug>/[/feed] ---
	if ( preg_match( '#^(lessons|quizzes)/([^/]+)(?:/feed(?:/(?:feed|rdf|rss|rss2|atom))?)?/?$#', $path, $m ) ) {
		$target = $resolve_item( $m[1], sanitize_title( $m[2] ) );
		if ( ! $target && 'lessons' === $m[1] ) {
			// CR-6 (QA 2026-12-18): 27 orphan Excel lessons (Tutor IDs
			// 8096-8124, never migrated) have no SV item mapping; send
			// their top-level URLs to the Excel course, not the index.
			$orphan_excel = array(
				'1-1-introduction-to-ms-excel', '1-2-freeze-pane', '1-3-find-replace-duplicate',
				'1-4-formatting-1', '1-5-formatting-2', '1-6-border', '1-7-conditional-formatting',
				'2-8-formulas-and-functions-1', '2-9-formulas-and-functions-2', '2-10-formulas-and-functions-3',
				'2-11-formulas-and-functions-4', '2-12-date-functions', '2-13-data-validation-drop-down',
				'2-14-protecting-sheet', '2-15-consolidation', '2-16-charts', '3-17-sorting',
				'3-18-basic-filters', '3-19-advance-filters', '3-20-logical-functions', '3-21-hlook-up',
				'3-22-vlook-up', '3-23-database', '3-24-data-cleaning', '3-25-pivot-tables',
				'3-26-power-query-1', '3-27-power-query-2',
			);
			if ( in_array( sanitize_title( $m[2] ), $orphan_excel, true ) ) {
				$excel = get_page_by_path( 'data-analysis-with-microsoft-excel', OBJECT, 'sv_course' );
				$target = ( $excel && 'publish' === $excel->post_status ) ? get_permalink( $excel ) : home_url( '/courses/' );
			}
		}
		$target = $target ?: home_url( '/courses/' );
		wp_safe_redirect( $target, 301 );
		exit;
	}

	// --- BuddyPress member profiles: /members/<user>/... -> /member/<user>/ ---
	if ( preg_match( '#^members/([^/]+)(?:/.*)?$#', $path, $m ) ) {
		$user = get_user_by( 'slug', sanitize_title( $m[1] ) ) ?: get_user_by( 'login', $m[1] );
		$target = $user ? home_url( '/member/' . $user->user_nicename . '/' ) : home_url( '/courses/' );
		wp_safe_redirect( $target, 301 );
		exit;
	}

	// --- Legacy course tags (Tutor) -> closest live category or course index. ---
	if ( preg_match( '#^course-tag/([^/]+)/?$#', $path, $m ) ) {
		$tag = sanitize_title( $m[1] );
		$map = array(
			'sql' => 'sql', 'mysql' => 'database-management', 'relational-database' => 'database-management',
			'database-nominalization' => 'database-management', 'database-optimization' => 'database-management',
			'stored-procedures' => 'database-management', 'views' => 'database-management',
			'database-management' => 'database-management',
			'business-intelligence' => 'business-intelligence', 'data-visualization' => 'business-intelligence',
			'datavisualization' => 'business-intelligence', 'dax' => 'power-bi', 'power-bi' => 'power-bi',
			'data-analysis' => 'data-analysis', 'microsoft-excel' => 'data-analysis', 'excel-functions' => 'data-analysis',
			'powerquery' => 'data-analysis', 'powerpivot' => 'data-analysis', 'data-cleaning' => 'data-analysis',
			'datacleaning' => 'data-analysis', 'data-modeling' => 'data-analysis', 'datamodeling' => 'data-analysis',
			'financial-analysis' => 'financial-analysis', 'financial-reporting' => 'financial-analysis',
			'finance-accounting' => 'finance-accounting',
			'pandas' => 'python-programming', 'numpy' => 'python-programming', 'python-programming' => 'python-programming',
			'microsoft-powerpoint' => 'power-point', 'powerpoint-design' => 'power-point',
			'presentation-design' => 'power-point', 'business-presentations' => 'power-point',
			'teaching-with-powerpoint' => 'power-point', 'templates-themes' => 'power-point',
			'infographics' => 'infographics', 'business' => 'business',
		);
		$target = isset( $map[ $tag ] ) ? home_url( '/course-category/' . $map[ $tag ] . '/' ) : home_url( '/courses/' );
		wp_safe_redirect( $target, 301 );
		exit;
	}

	// --- 404-gated legacy families (only redirect when the URL would 404). ---
	if ( is_404() ) {
		// Legacy course categories with no live equivalent.
		if ( preg_match( '#^course-category/([^/]+)/?$#', $path ) ) {
			wp_safe_redirect( home_url( '/courses/' ), 301 );
			exit;
		}
		// Tutor dashboard subpaths.
		if ( preg_match( '#^dashboard/.+#', $path ) ) {
			wp_safe_redirect( home_url( '/dashboard/' ), 301 );
			exit;
		}
		// BuddyPress activity / groups subpaths.
		if ( preg_match( '#^(activity|groups)/.+#', $path ) ) {
			wp_safe_redirect( home_url( '/courses/' ), 301 );
			exit;
		}
		// Author archives that no longer resolve.
		if ( get_query_var( 'author_name' ) || get_query_var( 'author' ) ) {
			wp_safe_redirect( home_url( '/articles/' ), 301 );
			exit;
		}
	}
}, 1 );
