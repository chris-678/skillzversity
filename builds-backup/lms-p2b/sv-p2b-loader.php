<?php
// TEMPORARY Phase 2B test loader — coordinator to replace with plugin loader lines.
add_action( 'plugins_loaded', function () {
	$dir = WP_PLUGIN_DIR . '/skillzversity-lms/includes/phase2/';
	foreach ( array(
		'class-sv-p2-db.php',
		'class-sv-p2b-core.php',
		'class-sv-p2-drip.php',
		'class-sv-p2-announcements.php',
		'class-sv-p2-assignments.php',
		'class-sv-p2-quiz-attempts.php',
		'class-sv-p2-qa.php',
		'class-sv-p2-reviews.php',
		'class-sv-p2-live.php',
		'class-sv-p2-player.php',
		'class-sv-p2-migrate-history.php',
	) as $f ) {
		if ( file_exists( $dir . $f ) ) { require_once $dir . $f; }
	}
	if ( class_exists( 'SV_P2B_Core' ) ) { SV_P2B_Core::register_all(); }
}, 20 );
