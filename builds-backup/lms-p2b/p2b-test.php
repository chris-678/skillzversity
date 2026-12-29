<?php
/**
 * Phase 2B functional test suite — run: wp eval-file p2b-test.php
 * Creates its own course/users (idempotent-ish; uses unique slug p2b-test-course).
 */

$pass = 0; $fail = 0; $fails = array();
function check( $label, $cond, $extra = '' ) {
	global $pass, $fail, $fails;
	if ( $cond ) { $pass++; echo "PASS: $label\n"; }
	else { $fail++; $fails[] = $label; echo "FAIL: $label" . ( $extra ? " — $extra" : '' ) . "\n"; }
}
function rest( $method, $route, $params = array() ) {
	$req = new WP_REST_Request( $method, $route );
	foreach ( $params as $k => $v ) { $req->set_param( $k, $v ); }
	$res = rest_do_request( $req );
	return array( $res->get_status(), $res->get_data() );
}

// ---------- Setup ----------
function p2b_user( $login, $role ) {
	$u = get_user_by( 'login', $login );
	if ( $u ) { return $u->ID; }
	$id = wp_insert_user( array(
		'user_login' => $login,
		'user_email' => $login . '@example.test',
		'user_pass'  => wp_generate_password( 20 ),
		'display_name' => ucwords( str_replace( '_', ' ', $login ) ),
		'role' => $role,
	) );
	return is_wp_error( $id ) ? 0 : $id;
}
$instructor = p2b_user( 'sv_test_instructor', 'sv_instructor' );
$student    = p2b_user( 'sv_test_student', 'subscriber' );
$student2   = p2b_user( 'sv_test_student2', 'subscriber' );
check( 'test users exist', $instructor && $student && $student2 );

// Clean prior test course.
$existing = get_page_by_path( 'p2b-test-course', OBJECT, 'sv_course' );
if ( $existing ) {
	foreach ( SV_CPT::course_item_ids( $existing->ID ) as $iid ) { wp_delete_post( $iid, true ); }
	global $wpdb;
	foreach ( array( 'announcements', 'assignment_submissions', 'qa', 'reviews', 'live_sessions', 'enrollments', 'progress', 'quiz_attempts', 'certificates' ) as $t ) {
		$wpdb->delete( SV_DB::table( $t ), array( 'course_id' => $existing->ID ), array( '%d' ) );
	}
	wp_delete_post( $existing->ID, true );
}

$course_id = wp_insert_post( array(
	'post_type' => 'sv_course', 'post_status' => 'publish',
	'post_title' => 'P2B Test Course', 'post_name' => 'p2b-test-course',
	'post_author' => $instructor, 'post_content' => 'Test course for Phase 2B.',
) );
update_post_meta( $course_id, '_sv_instructor_id', $instructor );
update_post_meta( $course_id, '_sv_price_type', 'free' );

function p2b_lesson( $title, $content, $course_id, $author ) {
	$id = wp_insert_post( array( 'post_type' => 'sv_lesson', 'post_status' => 'publish', 'post_title' => $title, 'post_content' => $content, 'post_author' => $author ) );
	update_post_meta( $id, '_sv_course_id', $course_id );
	update_post_meta( $id, '_sv_lesson_type', 'text' );
	return $id;
}
$l1 = p2b_lesson( 'P2B Lesson One', 'Welcome content marker L1.', $course_id, $instructor );
$l2 = p2b_lesson( 'P2B Assignment Lesson', 'Assignment body.', $course_id, $instructor );
update_post_meta( $l2, '_sv_lesson_type', 'assignment' );
update_post_meta( $l2, '_sv_p2_assign_instructions', 'Write a short essay and attach a txt file.' );
update_post_meta( $l2, '_sv_p2_assign_pass', 50 );
update_post_meta( $l2, '_sv_p2_assign_max_mb', 2 );
update_post_meta( $l2, '_sv_p2_assign_types', 'txt,pdf' );
update_post_meta( $l2, '_sv_p2_assign_allow_text', '1' );
update_post_meta( $l2, '_sv_p2_assign_allow_file', '1' );
$l3 = p2b_lesson( 'P2B Drip Lesson', 'SECRET DRIP CONTENT marker L3.', $course_id, $instructor );
update_post_meta( $l3, '_sv_p2_drip_type', 'days' );
update_post_meta( $l3, '_sv_p2_drip_days', 7 );
$l4 = p2b_lesson( 'P2B Lesson Four', 'Final lesson content.', $course_id, $instructor );

$quiz_id = wp_insert_post( array( 'post_type' => 'sv_quiz', 'post_status' => 'publish', 'post_title' => 'P2B Quiz', 'post_author' => $instructor ) );
update_post_meta( $quiz_id, '_sv_course_id', $course_id );
update_post_meta( $quiz_id, '_sv_pass_percent', 50 );
$questions = array(
	array( 'id' => 'q1', 'type' => 'mcq', 'question' => '2+2?', 'options' => array( '3', '4' ), 'answer' => 1, 'points' => 2, 'explanation' => '' ),
	array( 'id' => 'q2', 'type' => 'short', 'question' => 'Explain gravity briefly.', 'options' => array(), 'answer' => 'Force attracting masses', 'points' => 2, 'explanation' => '' ),
);
update_post_meta( $quiz_id, '_sv_questions', wp_json_encode( $questions ) );

SV_CPT::save_curriculum( $course_id, array(
	array( 'id' => 't1', 'title' => 'Topic One', 'items' => array(
		array( 'type' => 'lesson', 'id' => $l1 ),
		array( 'type' => 'lesson', 'id' => $l2 ),
		array( 'type' => 'lesson', 'id' => $l3 ),
		array( 'type' => 'quiz', 'id' => $quiz_id ),
		array( 'type' => 'lesson', 'id' => $l4 ),
	) ),
) );

SV_Enrollment::enroll( $student, $course_id, 'test' );
SV_Enrollment::enroll( $student2, $course_id, 'test' );
check( 'setup: course+curriculum+enrollment', $course_id && SV_CPT::course_item_count( $course_id ) === 5 && SV_Enrollment::is_enrolled( $student, $course_id ) );
check( 'DB tables exist', SV_P2_DB::tables_exist() );

// ---------- 1. Announcements ----------
wp_set_current_user( $instructor );
list( $st, $data ) = rest( 'POST', '/sv-lms/v1/announcements', array( 'course_id' => $course_id, 'title' => 'Welcome announcement', 'body' => 'Hello class, welcome aboard.', 'pinned' => true, 'email_students' => true ) );
check( 'announcement create (REST, instructor)', $st === 200 && ! empty( $data['id'] ), "status=$st" );
$ann_id = (int) ( $data['id'] ?? 0 );

wp_set_current_user( $student );
list( $st, $data ) = rest( 'GET', '/sv-lms/v1/announcements', array( 'course_id' => $course_id ) );
$titles = array_map( function ( $a ) { return $a['title']; }, $data['announcements'] ?? array() );
check( 'announcement visible to enrolled student (REST)', $st === 200 && in_array( 'Welcome announcement', $titles, true ) );

list( $st, $data ) = rest( 'POST', '/sv-lms/v1/announcements', array( 'course_id' => $course_id, 'title' => 'Student spam', 'body' => 'nope' ) );
check( 'announcement create blocked for student', $st === 403, "status=$st" );

SV_P2_Announcements::send_email_batch( $ann_id );
global $wpdb;
$ann = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . SV_DB::table( 'announcements' ) . " WHERE id=%d", $ann_id ) );
check( 'announcement email batch completes (email_sent_at set)', $ann && ! empty( $ann->email_sent_at ) && (int) $ann->email_offset >= 2 );

// ---------- 2. Assignments ----------
check( 'assignment lesson type detected', SV_P2_Assignments::is_assignment( $l2 ) );

wp_set_current_user( $student );
list( $st, $data ) = rest( 'POST', '/sv-lms/v1/progress/complete', array( 'item_id' => $l2 ) );
check( 'manual complete blocked for assignment lesson', $st === 403, "status=$st" );

list( $st, $data ) = rest( 'POST', '/sv-lms/v1/assignments/submit', array( 'lesson_id' => $l2, 'body' => 'My essay text answer.' ) );
check( 'assignment text submit (REST)', $st === 200 && ( $data['submission']['status'] ?? '' ) === 'submitted', "status=$st " . wp_json_encode( $data ) );
$sub_id = (int) ( $data['submission']['id'] ?? 0 );

// File upload via direct API (CLI-safe).
$tmp = tempnam( sys_get_temp_dir(), 'p2b' );
file_put_contents( $tmp, "Assignment file contents\n" );
$file = array( 'name' => 'essay.txt', 'type' => 'text/plain', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => filesize( $tmp ) );
$res = SV_P2_Assignments::submit( $student, $l2, 'Updated essay with file.', $file );
check( 'assignment file submit + resubmit before grading', ! is_wp_error( $res ) && ! empty( $res['file_url'] ), is_wp_error( $res ) ? $res->get_error_message() : '' );
$uploads = wp_upload_dir();
check( 'assignment file stored under uploads/sv-assignments with index.php', file_exists( $uploads['basedir'] . '/sv-assignments/index.php' ) && file_exists( $uploads['basedir'] . '/sv-assignments/.htaccess' ) );

// Bad file type rejected.
$tmp2 = tempnam( sys_get_temp_dir(), 'p2b' );
file_put_contents( $tmp2, "MZ" );
$bad = SV_P2_Assignments::submit( $student, $l2, 'x', array( 'name' => 'evil.exe', 'type' => 'application/octet-stream', 'tmp_name' => $tmp2, 'error' => UPLOAD_ERR_OK, 'size' => 2 ) );
check( 'assignment disallowed file type rejected', is_wp_error( $bad ) );

// Grade fail -> not complete; grade pass -> complete.
wp_set_current_user( $instructor );
list( $st, $data ) = rest( 'POST', '/sv-lms/v1/assignments/grade', array( 'submission_id' => $sub_id, 'score' => 30, 'feedback' => 'Needs more depth.' ) );
check( 'assignment grade fail', $st === 200 && ( $data['submission']['passed'] ?? null ) === false, "status=$st" );
check( 'failed assignment does not complete lesson', ! SV_Progress::is_item_completed( $student, $l2 ) );

list( $st, $data ) = rest( 'POST', '/sv-lms/v1/assignments/grade', array( 'submission_id' => $sub_id, 'score' => 80, 'feedback' => 'Great work.' ) );
check( 'assignment grade pass', $st === 200 && ( $data['submission']['passed'] ?? null ) === true, "status=$st" );
check( 'passed assignment completes lesson via progress API', SV_Progress::is_item_completed( $student, $l2 ) );

wp_set_current_user( $student );
list( $st, $data ) = rest( 'GET', '/sv-lms/v1/assignments/mine', array( 'lesson_id' => $l2 ) );
check( 'student sees grade + feedback', $st === 200 && (float) ( $data['submission']['score'] ?? 0 ) === 80.0 && ( $data['submission']['feedback'] ?? '' ) === 'Great work.' );
list( $st, $data ) = rest( 'POST', '/sv-lms/v1/assignments/submit', array( 'lesson_id' => $l2, 'body' => 'too late' ) );
check( 'resubmit blocked after grading', $st === 403, "status=$st" );

// ---------- 3. Drip ----------
check( 'drip: lesson locked for fresh enrollment (7 days)', SV_P2_Drip::is_locked( $student, $l3 ) );
$unlock = SV_P2_Drip::unlock_at( $student, $l3 );
check( 'drip: unlock ~7 days after enrollment', $unlock && abs( $unlock - ( time() + 7 * DAY_IN_SECONDS ) ) < 2 * DAY_IN_SECONDS );
check( 'drip: instructor not locked', ! SV_P2_Drip::is_locked( $instructor, $l3 ) );
list( $st, $data ) = rest( 'POST', '/sv-lms/v1/progress/complete', array( 'item_id' => $l3 ) );
check( 'drip: REST complete blocked while locked', $st === 403, "status=$st" );
list( $st, $data ) = rest( 'GET', '/sv-lms/v1/drip/status', array( 'course_id' => $course_id ) );
$locked_map = array();
foreach ( ( $data['items'] ?? array() ) as $it ) { $locked_map[ $it['item_id'] ] = $it['locked']; }
check( 'drip: REST status map correct', ( $locked_map[ $l3 ] ?? null ) === true && ( $locked_map[ $l1 ] ?? null ) === false );

// Player HTML: locked content hidden, lock notice shown, sidebar badge attr.
$_GET['item'] = $l3;
$html = SV_Shortcodes::render_learn( $course_id );
$html = apply_filters( 'sv_p2_learn_html', $html, $course_id, $student );
check( 'player: locked lesson content hidden', strpos( $html, 'SECRET DRIP CONTENT' ) === false );
check( 'player: lock notice with unlock date shown', strpos( $html, 'sv-p2-locked' ) !== false && strpos( $html, 'unlocks on' ) !== false );
check( 'player: sidebar lock attr present', strpos( $html, 'data-sv-p2-locked="1"' ) !== false );
check( 'player: announcements in sidebar', strpos( $html, 'Welcome announcement' ) !== false );
check( 'player: Q&A hidden on locked lesson', strpos( $html, 'data-sv-p2-qa' ) === false );

// Assignment player panel.
$_GET['item'] = $l2;
$html = SV_Shortcodes::render_learn( $course_id );
$html = apply_filters( 'sv_p2_learn_html', $html, $course_id, $student );
check( 'player: assignment panel shown', strpos( $html, 'data-sv-p2-assignment' ) !== false && strpos( $html, 'Write a short essay' ) !== false );
check( 'player: assignment grade shown', strpos( $html, 'Score: 80%' ) !== false );
check( 'player: Q&A section shown on unlocked lesson', strpos( $html, 'data-sv-p2-qa' ) !== false );
unset( $_GET['item'] );

// ---------- 4. Q&A ----------
wp_set_current_user( $student );
list( $st, $data ) = rest( 'POST', '/sv-lms/v1/qa', array( 'lesson_id' => $l1, 'body' => 'How do I start?' ) );
check( 'Q&A ask (REST)', $st === 200 && ! empty( $data['post']['id'] ), "status=$st" );
$q_id = (int) ( $data['post']['id'] ?? 0 );
check( 'Q&A unanswered count = 1 before reply', SV_P2_QA::unanswered_count( $instructor, $course_id ) === 1 );

wp_set_current_user( $instructor );
list( $st, $data ) = rest( 'POST', '/sv-lms/v1/qa', array( 'lesson_id' => $l1, 'body' => 'Start with lesson one video.', 'parent_id' => $q_id ) );
check( 'Q&A instructor reply', $st === 200 && ( $data['post']['is_instructor'] ?? false ) === true, "status=$st" );
check( 'Q&A unanswered count = 0 after instructor reply', SV_P2_QA::unanswered_count( $instructor, $course_id ) === 0 );

wp_set_current_user( $student );
list( $st, $data ) = rest( 'GET', '/sv-lms/v1/qa', array( 'lesson_id' => $l1 ) );
check( 'Q&A thread visible with reply', $st === 200 && count( $data['threads'] ?? array() ) === 1 && count( $data['threads'][0]['replies'] ?? array() ) === 1 );

list( $st, $data ) = rest( 'POST', '/sv-lms/v1/qa/' . $q_id . '/resolve', array( 'resolved' => true ) );
check( 'Q&A mark resolved by asker', $st === 200 && ( $data['resolved'] ?? false ) === true );

wp_set_current_user( $student2 );
list( $st, $data ) = rest( 'DELETE', '/sv-lms/v1/qa/' . $q_id );
check( 'Q&A delete blocked for other student', $st === 403, "status=$st" );

// Rate limit.
set_transient( 'sv_p2_qa_rl_' . $student2, 10, HOUR_IN_SECONDS );
list( $st, $data ) = rest( 'POST', '/sv-lms/v1/qa', array( 'lesson_id' => $l1, 'body' => 'spam' ) );
check( 'Q&A rate limit enforced (429)', $st === 429, "status=$st" );
delete_transient( 'sv_p2_qa_rl_' . $student2 );

// ---------- 5. Quiz attempts admin ----------
wp_set_current_user( $student );
$quiz_res = SV_Quiz::submit( $student, $quiz_id, array( 'q1' => '1', 'q2' => 'Gravity attracts objects with mass.' ) );
check( 'quiz submit creates attempt', ! is_wp_error( $quiz_res ) && ! empty( $quiz_res['attempt_id'] ), is_wp_error( $quiz_res ) ? $quiz_res->get_error_message() : '' );
$attempt_id = (int) ( $quiz_res['attempt_id'] ?? 0 );

$graded = SV_P2_Quiz_Attempts::grade_short_answers( $instructor, $attempt_id, array( 'q2' => array( 'earned' => 2, 'feedback' => 'Correct.' ) ) );
check( 'quiz manual short-answer grading recomputes pass', ! is_wp_error( $graded ) && $graded['passed'] === true && (float) $graded['score_percent'] === 100.0, is_wp_error( $graded ) ? $graded->get_error_message() : wp_json_encode( $graded ) );
check( 'quiz completion after manual pass', SV_Progress::is_item_completed( $student, $quiz_id ) );

$reset = SV_P2_Quiz_Attempts::reset_attempt( $instructor, $attempt_id );
check( 'quiz attempt reset deletes attempt', $reset === true && ! SV_P2_Quiz_Attempts::get_attempt( $attempt_id ) );
check( 'quiz reset removes completion (progress recalc)', ! SV_Progress::is_item_completed( $student, $quiz_id ) );

// Re-pass quiz for course completion.
$quiz_res2 = SV_Quiz::submit( $student, $quiz_id, array( 'q1' => '1', 'q2' => 'Gravity attracts objects with mass.' ) );
SV_P2_Quiz_Attempts::grade_short_answers( $instructor, (int) $quiz_res2['attempt_id'], array( 'q2' => array( 'earned' => 2, 'feedback' => 'Correct.' ) ) );
check( 'quiz re-passed after reset', SV_Progress::is_item_completed( $student, $quiz_id ) );

// ---------- 6. Reviews ----------
wp_set_current_user( $student );
list( $st, $data ) = rest( 'POST', '/sv-lms/v1/reviews', array( 'course_id' => $course_id, 'rating' => 5, 'title' => 'Too soon', 'body' => 'x' ) );
check( 'review blocked before course completion', $st === 403, "status=$st" );

// Complete the course: L1, L4 normally; L3 after lifting drip.
SV_Progress::mark_complete( $student, $l1 );
SV_Progress::mark_complete( $student, $l4 );
update_post_meta( $l3, '_sv_p2_drip_type', 'none' );
SV_Progress::mark_complete( $student, $l3 );
update_post_meta( $l3, '_sv_p2_drip_type', 'days' );
check( 'course 100% complete', SV_Progress::course_percent( $student, $course_id ) === 100, 'percent=' . SV_Progress::course_percent( $student, $course_id ) );

list( $st, $data ) = rest( 'POST', '/sv-lms/v1/reviews', array( 'course_id' => $course_id, 'rating' => 5, 'title' => 'Excellent course', 'body' => 'Clear and practical.' ) );
check( 'review submit after completion (pending)', $st === 200 && ( $data['review']['status'] ?? '' ) === 'pending', "status=$st" );
$review_id = (int) ( $data['review']['id'] ?? 0 );
$agg = SV_P2_Reviews::aggregate( $course_id );
check( 'aggregate excludes pending review', $agg['count'] === 0 );

wp_set_current_user( $instructor );
list( $st, $data ) = rest( 'POST', '/sv-lms/v1/reviews/' . $review_id . '/moderate', array( 'status' => 'approved' ) );
check( 'review approve (moderation)', $st === 200, "status=$st" );
$agg = SV_P2_Reviews::aggregate( $course_id );
check( 'aggregate shows average 5.0 / count 1 after approve', $agg['count'] === 1 && (float) $agg['average'] === 5.0, wp_json_encode( $agg ) );

wp_set_current_user( 0 );
list( $st, $data ) = rest( 'GET', '/sv-lms/v1/reviews', array( 'course_id' => $course_id ) );
check( 'public reviews REST shows approved review + average', $st === 200 && ( $data['count'] ?? 0 ) === 1 && (float) ( $data['average'] ?? 0 ) === 5.0 );

$sc = do_shortcode( '[sv_course_reviews course_id="' . $course_id . '"]' );
check( 'reviews shortcode renders average + review', strpos( $sc, 'Excellent course' ) !== false && strpos( $sc, '5.0' ) !== false );

// ---------- 7. Live sessions ----------
wp_set_current_user( $instructor );
$now = time();
list( $st, $data ) = rest( 'POST', '/sv-lms/v1/live-sessions', array(
	'course_id' => $course_id, 'title' => 'Live Q&A Session', 'platform' => 'meet',
	'join_url' => 'https://meet.google.com/abc-defg-hij',
	'starts_at' => date( 'Y-m-d H:i:s', $now - 60 ), 'ends_at' => date( 'Y-m-d H:i:s', $now + 3600 ),
) );
check( 'live session create (starts now)', $st === 200 && ! empty( $data['id'] ), "status=$st" );
$live_id = (int) ( $data['id'] ?? 0 );

list( $st, $data ) = rest( 'POST', '/sv-lms/v1/live-sessions', array(
	'course_id' => $course_id, 'title' => 'Future Session', 'platform' => 'zoom',
	'join_url' => 'https://zoom.us/j/123456789',
	'starts_at' => date( 'Y-m-d H:i:s', $now + 86400 ), 'ends_at' => date( 'Y-m-d H:i:s', $now + 90000 ),
) );
check( 'future live session create', $st === 200, "status=$st" );

wp_set_current_user( $student );
list( $st, $data ) = rest( 'GET', '/sv-lms/v1/live-sessions', array( 'course_id' => $course_id ) );
$by_title = array();
foreach ( ( $data['sessions'] ?? array() ) as $s ) { $by_title[ $s['title'] ] = $s; }
check( 'live session state=live + can_join now', ( $by_title['Live Q&A Session']['state'] ?? '' ) === 'live' && ( $by_title['Live Q&A Session']['can_join'] ?? false ) === true, wp_json_encode( $by_title ) );
check( 'future session upcoming + cannot join yet', ( $by_title['Future Session']['state'] ?? '' ) === 'upcoming' && ( $by_title['Future Session']['can_join'] ?? true ) === false );

$live_html = SV_P2_Live::render_list( $course_id, 5 );
check( 'live render: Join button for live session', strpos( $live_html, 'data-sv-p2-join' ) !== false && strpos( $live_html, 'meet.google.com' ) !== false );
check( 'live render: pending state for future session', strpos( $live_html, 'data-sv-p2-join-pending' ) !== false );

// Reminder: session starting in 30 min.
wp_set_current_user( $instructor );
$soon_id = SV_P2_Live::save( $instructor, $course_id, array(
	'title' => 'Soon Session', 'platform' => 'other', 'join_url' => 'https://example.com/join',
	'starts_at' => date( 'Y-m-d H:i:s', $now + 1800 ), 'ends_at' => date( 'Y-m-d H:i:s', $now + 5400 ),
) );
SV_P2_Live::send_reminders();
SV_P2_Live::send_reminder_batch( $soon_id, 0 );
$soon = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM " . SV_DB::table( 'live_sessions' ) . " WHERE id=%d", $soon_id ) );
check( 'live reminder batch marks reminder_sent', $soon && (int) $soon->reminder_sent === 1 );

// ---------- 8. Shortcodes / instructor counts ----------
wp_set_current_user( $student );
$ann_sc = do_shortcode( '[sv_announcements course_id="' . $course_id . '"]' );
check( '[sv_announcements] shortcode renders', strpos( $ann_sc, 'Welcome announcement' ) !== false );

wp_set_current_user( $instructor );
$inst_sc = do_shortcode( '[sv_p2_instructor]' );
check( '[sv_p2_instructor] counts render', strpos( $inst_sc, 'Needs your attention' ) !== false );
check( 'instructor ungraded count API', SV_P2_Assignments::ungraded_count( $instructor ) >= 0 );

// ---------- Summary ----------
echo "\n=== P2B TESTS: $pass passed, $fail failed ===\n";
if ( $fails ) { echo 'Failed: ' . implode( '; ', $fails ) . "\n"; }
echo "IDs: course=$course_id instructor=$instructor student=$student l1=$l1 l2=$l2 l3=$l3 quiz=$quiz_id l4=$l4\n";
