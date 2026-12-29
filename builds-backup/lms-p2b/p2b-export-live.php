<?php
/**
 * READ-ONLY export of Tutor history for Phase 2B migration.
 * Run on live: wp eval-file p2b-export-live.php  (writes /tmp/p2b-history-export.json only)
 */
global $wpdb;
$p = $wpdb->prefix;
$out = array(
	'exported_at' => current_time( 'mysql' ),
	'site' => home_url(),
	'attempts' => $wpdb->get_results( "SELECT * FROM {$p}tutor_quiz_attempts ORDER BY attempt_id", ARRAY_A ),
	'attempt_answers' => $wpdb->get_results( "SELECT * FROM {$p}tutor_quiz_attempt_answers ORDER BY attempt_answer_id", ARRAY_A ),
	'questions' => $wpdb->get_results( "SELECT question_id, quiz_id, question_type, question_title, question_mark, question_order FROM {$p}tutor_quiz_questions ORDER BY quiz_id, question_order, question_id", ARRAY_A ),
	'question_answers' => $wpdb->get_results( "SELECT answer_id, belongs_question_id, answer_title, is_correct, answer_order FROM {$p}tutor_quiz_question_answers ORDER BY belongs_question_id, answer_order, answer_id", ARRAY_A ),
	'lesson_comments' => $wpdb->get_results( "SELECT c.comment_ID, c.comment_post_ID, c.user_id, c.comment_parent, c.comment_content, c.comment_date, c.comment_approved, c.comment_author FROM {$wpdb->comments} c JOIN {$wpdb->posts} pp ON pp.ID = c.comment_post_ID WHERE pp.post_type = 'lesson' AND c.comment_type = 'comment' ORDER BY c.comment_ID", ARRAY_A ),
	'reviews' => $wpdb->get_results( "SELECT c.comment_ID, c.comment_post_ID, c.user_id, c.comment_content, c.comment_date, c.comment_approved, cm.meta_value AS rating FROM {$wpdb->comments} c LEFT JOIN {$wpdb->commentmeta} cm ON cm.comment_id = c.comment_ID AND cm.meta_key = 'tutor_rating' WHERE c.comment_type = 'tutor_course_rating' ORDER BY c.comment_ID", ARRAY_A ),
	'announcements' => $wpdb->get_results( "SELECT ID, post_title, post_content, post_author, post_parent, post_date, post_status FROM {$wpdb->posts} WHERE post_type = 'tutor_announcements' ORDER BY ID", ARRAY_A ),
	'assignments' => array(),
	'assignment_submits' => $wpdb->get_results( "SELECT comment_ID, comment_post_ID, user_id, comment_content, comment_date, comment_approved FROM {$wpdb->comments} WHERE comment_type = 'tutor_assignment' ORDER BY comment_ID", ARRAY_A ),
);
$assignment_posts = $wpdb->get_results( "SELECT a.ID, a.post_title, a.post_content, a.post_author, a.post_parent AS topic_id, a.post_date, a.post_status, t.post_title AS topic_title, t.post_parent AS course_id FROM {$wpdb->posts} a LEFT JOIN {$wpdb->posts} t ON t.ID = a.post_parent WHERE a.post_type = 'tutor_assignments' ORDER BY a.ID", ARRAY_A );
foreach ( $assignment_posts as $row ) {
	$row['assignment_option'] = get_post_meta( (int) $row['ID'], 'assignment_option', true );
	$out['assignments'][] = $row;
}
foreach ( $out['assignment_submits'] as $i => $row ) {
	$meta = array();
	foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->commentmeta} WHERE comment_id = %d", (int) $row['comment_ID'] ), ARRAY_A ) as $m ) {
		$meta[ $m['meta_key'] ] = $m['meta_value'];
	}
	$out['assignment_submits'][ $i ]['meta'] = $meta;
}
$json = wp_json_encode( $out );
file_put_contents( '/tmp/p2b-history-export.json', $json );
echo 'exported bytes=' . strlen( $json ) . "\n";
foreach ( array( 'attempts', 'attempt_answers', 'questions', 'question_answers', 'lesson_comments', 'reviews', 'announcements', 'assignments', 'assignment_submits' ) as $k ) {
	echo "$k=" . count( $out[ $k ] ) . "\n";
}
