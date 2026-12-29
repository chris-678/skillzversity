<?php
// Phase 2A test script — run: wp eval-file test-p2a.php
$results = array();
function t( $name, $ok, $detail = '' ) {
	global $results;
	$results[] = array( $name, (bool) $ok, $detail );
	echo ( $ok ? 'PASS' : 'FAIL' ) . " | $name" . ( $detail !== '' ? " | $detail" : '' ) . "\n";
}

SV_P2_Core::maybe_install();
global $wpdb;
$subs_table = SV_DB::table( 'subscriptions' );
$wait_table = SV_DB::table( 'waitlist' );
t( 'subscriptions table exists', (bool) $wpdb->get_var( "SHOW TABLES LIKE '$subs_table'" ) );
t( 'waitlist table exists', (bool) $wpdb->get_var( "SHOW TABLES LIKE '$wait_table'" ) );
$cols = $wpdb->get_col( "SHOW COLUMNS FROM " . SV_DB::table( 'enrollments' ) );
t( 'enrollments.source column', in_array( 'source', $cols, true ), implode( ',', $cols ) );
t( 'enrollments.expires_at column', in_array( 'expires_at', $cols, true ) );
t( 'db version option', get_option( 'sv_p2a_db_version' ) === SV_P2_Core::DB_VERSION, get_option( 'sv_p2a_db_version' ) );

$course_counts = wp_count_posts( 'sv_course' );
$total_courses = 0;
foreach ( get_object_vars( $course_counts ) as $k => $v ) { if ( $k !== 'trash' && $k !== 'auto-draft' ) $total_courses += (int) $v; }
t( 'course count (all live statuses)', $total_courses >= 15, "publish={$course_counts->publish} total=$total_courses" );
$enroll_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . SV_DB::table( 'enrollments' ) );
t( 'existing enrollments present', $enroll_before >= 800, (string) $enroll_before );

// Test users.
function mkuser( $login, $email ) {
	$u = get_user_by( 'email', $email );
	if ( $u ) return (int) $u->ID;
	$id = wp_insert_user( array( 'user_login' => $login, 'user_email' => $email, 'user_pass' => wp_generate_password( 16 ), 'role' => 'subscriber', 'display_name' => 'P2 Test ' . $login ) );
	return is_wp_error( $id ) ? 0 : (int) $id;
}
$u1 = mkuser( 'p2test1', 'p2test1@example.com' );
$u2 = mkuser( 'p2test2', 'p2test2@example.com' );
$u3 = mkuser( 'p2test3', 'p2test3@example.com' );
t( 'test users created', $u1 && $u2 && $u3, "$u1,$u2,$u3" );

$courses = SV_P2_Core::all_courses();
$paid = array_values( array_filter( $courses, static function ( $c ) { return SV_Enrollment::product_id( $c->ID ); } ) );
$cA = (int) $paid[0]->ID; $cB = (int) $paid[1]->ID; $cC = (int) $paid[2]->ID; $cD = (int) $paid[3]->ID;
t( 'paid courses available', $cA && $cB && $cC && $cD, "$cA,$cB,$cC,$cD" );

// Clean prior test state for u1.
foreach ( array( $cA, $cB, $cC, $cD ) as $cid ) { SV_Enrollment::unenroll( $u1, $cid ); }
$wpdb->delete( $subs_table, array( 'user_id' => $u1 ), array( '%d' ) );

// Plan.
$plan_id = SV_P2_Subscriptions::save_plan( array( 'name' => 'P2 Test Pass 30d', 'price' => 49, 'duration_days' => 30, 'all_access' => false, 'course_ids' => array( $cA, $cB ), 'description' => 'Phase 2 test plan' ) );
t( 'plan created', ! is_wp_error( $plan_id ) && $plan_id > 0, is_wp_error( $plan_id ) ? $plan_id->get_error_message() : (string) $plan_id );
$plan_product = SV_P2_Subscriptions::plan_product_id( $plan_id );
$pp = $plan_product ? wc_get_product( $plan_product ) : null;
t( 'plan product synced', $pp && (float) $pp->get_price() === 49.0, $plan_product ? "product=$plan_product price=" . $pp->get_price() : 'no product' );
t( 'plan product meta', (int) get_post_meta( $plan_product, '_sv_plan_id', true ) === (int) $plan_id );

// Bundle.
$bundle_id = SV_P2_Commerce::save_bundle( array( 'name' => 'P2 Test Bundle', 'price' => 79, 'course_ids' => array( $cC, $cD ), 'description' => 'Phase 2 test bundle' ) );
t( 'bundle created', ! is_wp_error( $bundle_id ) && $bundle_id > 0, is_wp_error( $bundle_id ) ? $bundle_id->get_error_message() : (string) $bundle_id );
$bundle_product = (int) get_post_meta( $bundle_id, '_sv_bundle_product_id', true );
$bp = $bundle_product ? wc_get_product( $bundle_product ) : null;
t( 'bundle product synced', $bp && (float) $bp->get_price() === 79.0, "product=$bundle_product" );

// Order with plan + bundle → complete.
$order = wc_create_order( array( 'customer_id' => $u1 ) );
$order->add_product( wc_get_product( $plan_product ), 1 );
$order->add_product( wc_get_product( $bundle_product ), 1 );
$order->calculate_totals();
$order->update_status( 'completed', 'P2 test order', true );
$order_id = $order->get_id();
t( 'order completed', $order->get_status() === 'completed', "order=$order_id total=" . $order->get_total() );

$sub = SV_P2_Subscriptions::active_subscription( $u1, $plan_id );
t( 'subscription granted', (bool) $sub, $sub ? "expires={$sub->expires_at} order={$sub->order_id}" : 'none' );
$days = $sub ? round( ( strtotime( $sub->expires_at ) - strtotime( current_time( 'mysql' ) ) ) / DAY_IN_SECONDS ) : 0;
t( 'subscription expiry ~30d', $days >= 29 && $days <= 31, "days=$days" );
t( 'has_access plan course A', SV_P2_Subscriptions::has_access( $u1, $cA ) );
t( 'has_access false for non-plan course C via sub', ! SV_P2_Subscriptions::has_access( $u1, $cC ) );
t( 'is_enrolled course A (sub)', SV_Enrollment::is_enrolled( $u1, $cA ) );
$eA = SV_Enrollment::get_enrollment( $u1, $cA );
t( 'enrollment A source=subscription + expiry set', $eA && $eA->source === 'subscription' && ! empty( $eA->expires_at ), $eA ? "{$eA->source} {$eA->expires_at}" : 'none' );
t( 'bundle course C enrolled', SV_Enrollment::is_enrolled( $u1, $cC ) );
$eC = SV_Enrollment::get_enrollment( $u1, $cC );
t( 'enrollment C source=bundle permanent', $eC && $eC->source === 'bundle' && empty( $eC->expires_at ), $eC ? (string) $eC->source : 'none' );

// Idempotency: re-fire completion hooks.
do_action( 'woocommerce_order_status_completed', $order_id );
$sub2 = SV_P2_Subscriptions::active_subscription( $u1, $plan_id );
t( 'order hook idempotent (no double extension)', $sub2 && $sub2->expires_at === $sub->expires_at, $sub2 ? $sub2->expires_at : 'none' );

// Expiry honored.
$past = date( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) . ' -1 day' ) );
$wpdb->update( $subs_table, array( 'expires_at' => $past ), array( 'id' => (int) $sub->id ), array( '%s' ), array( '%d' ) );
$wpdb->update( SV_DB::table( 'enrollments' ), array( 'expires_at' => $past ), array( 'user_id' => $u1, 'course_id' => $cA ), array( '%s' ), array( '%d', '%d' ) );
SV_P2_Subscriptions::daily_check();
$sub_exp = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $subs_table WHERE id = %d", $sub->id ) );
t( 'daily_check marks expired', $sub_exp->status === 'expired', $sub_exp->status );
t( 'expired: has_access denied', ! SV_P2_Subscriptions::has_access( $u1, $cA ) );
t( 'expired: is_enrolled denied', ! SV_Enrollment::is_enrolled( $u1, $cA ) );
t( 'expired: bundle course C still accessible (permanent)', SV_Enrollment::is_enrolled( $u1, $cC ) );

// Extend restores access.
SV_P2_Subscriptions::extend_subscription( (int) $sub->id, 30 );
t( 'extended: has_access restored', SV_P2_Subscriptions::has_access( $u1, $cA ) );
t( 'extended: is_enrolled restored', SV_Enrollment::is_enrolled( $u1, $cA ) );

// Coupon.
$coupon = SV_P2_Commerce::save_coupon( array( 'code' => 'P2TEST25', 'discount_type' => 'percent', 'amount' => 25, 'usage_limit' => 10, 'expiry' => date( 'Y-m-d', strtotime( '+30 days' ) ), 'course_ids' => array( $cA ) ) );
t( 'coupon created', ! is_wp_error( $coupon ), is_wp_error( $coupon ) ? $coupon->get_error_message() : $coupon->get_code() );
$prodA = wc_get_product( SV_Enrollment::product_id( $cA ) );
$order2 = wc_create_order( array( 'customer_id' => $u2 ) );
$order2->add_product( $prodA, 1 );
$order2->calculate_totals();
$before = (float) $order2->get_subtotal();
$applied = $order2->apply_coupon( 'P2TEST25' );
$order2->calculate_totals();
$discount = (float) $order2->get_discount_total();
$expected = round( $before * 0.25, 2 );
t( 'coupon applies 25% to course order', $applied === true && abs( $discount - $expected ) < 0.02, "subtotal=$before discount=$discount expected=$expected total=" . $order2->get_total() );

// Manual + bulk enroll.
SV_Enrollment::unenroll( $u2, $cB ); SV_Enrollment::unenroll( $u3, $cB );
$r = SV_Enrollment::enroll( $u2, $cB, 'admin' );
t( 'manual enroll', $r === true && SV_Enrollment::is_enrolled( $u2, $cB ) );
$report = SV_P2_Students::bulk_enroll( $cB, array( 'p2test3@example.com', 'p2test2@example.com', 'nobody-p2@example.com', 'not-an-email' ) );
t( 'bulk enroll counts', $report['enrolled'] === 1 && $report['already'] === 1 && count( $report['skipped'] ) === 1 && count( $report['invalid'] ) === 1, json_encode( $report ) );

// Cap + waitlist.
$cap_course = $cD;
$current = SV_P2_Core::active_enrollment_count( $cap_course );
update_post_meta( $cap_course, '_sv_enrollment_cap', max( 1, $current ) );
update_post_meta( $cap_course, '_sv_waitlist_enabled', 1 );
SV_Enrollment::unenroll( $u3, $cap_course );
$wr = SV_Enrollment::enroll( $u3, $cap_course, 'free' );
t( 'full course waitlists free enroll', is_wp_error( $wr ) && $wr->get_error_code() === 'sv_waitlisted', is_wp_error( $wr ) ? $wr->get_error_code() : 'enrolled' );
$wrows = SV_P2_Core::waitlist_rows( $cap_course );
t( 'waitlist row exists', count( $wrows ) >= 1 && (int) $wrows[0]->user_id === $u3 );
$pr = SV_P2_Core::promote_waitlist( (int) $wrows[0]->id );
t( 'waitlist promote enrolls', $pr === true && SV_Enrollment::is_enrolled( $u3, $cap_course ) );
update_post_meta( $cap_course, '_sv_enrollment_cap', 0 );
update_post_meta( $cap_course, '_sv_waitlist_enabled', 0 );

// Categories & tags.
$cat = wp_insert_term( 'P2 Test Category', 'sv_course_category' );
$cat_id = is_wp_error( $cat ) ? (int) $cat->error_data['term_exists'] : (int) $cat['term_id'];
wp_set_object_terms( $cA, array( $cat_id ), 'sv_course_category', true );
$tag = wp_insert_term( 'p2-test-tag', SV_P2_Core::TAG_TAXONOMY );
$tag_id = is_wp_error( $tag ) ? (int) $tag->error_data['term_exists'] : (int) $tag['term_id'];
wp_set_object_terms( $cA, array( $tag_id ), SV_P2_Core::TAG_TAXONOMY, true );
t( 'tag taxonomy registered', taxonomy_exists( SV_P2_Core::TAG_TAXONOMY ) );
t( 'category assigned', has_term( $cat_id, 'sv_course_category', $cA ) );
t( 'tag assigned', has_term( $tag_id, SV_P2_Core::TAG_TAXONOMY, $cA ) );

// Students query + admin screen renders.
$sq = SV_P2_Students::query_students( 'p2test', 20, 0 );
t( 'students search query', $sq['total'] >= 3, 'total=' . $sq['total'] );
$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
wp_set_current_user( $admins[0]->ID );
foreach ( array( 'students' => array( 'SV_P2_Students', 'page_students' ), 'enrollments' => array( 'SV_P2_Students', 'page_enrollments' ), 'orders' => array( 'SV_P2_Commerce', 'page_orders' ), 'coupons' => array( 'SV_P2_Commerce', 'page_coupons' ), 'bundles' => array( 'SV_P2_Commerce', 'page_bundles' ), 'plans' => array( 'SV_P2_Subscriptions', 'page_plans' ), 'subscriptions' => array( 'SV_P2_Subscriptions', 'page_subscriptions' ), 'categories' => array( 'SV_P2_Commerce', 'page_categories' ), 'tags' => array( 'SV_P2_Commerce', 'page_tags' ) ) as $label => $cb ) {
	ob_start();
	try { call_user_func( $cb ); $html = ob_get_clean(); t( "admin screen renders: $label", strlen( $html ) > 500, strlen( $html ) . ' bytes' ); }
	catch ( Throwable $e ) { ob_end_clean(); t( "admin screen renders: $label", false, $e->getMessage() ); }
}
$_GET['user_id'] = $u1;
ob_start(); SV_P2_Students::page_students(); $detail = ob_get_clean();
t( 'student detail renders', strpos( $detail, 'p2test1@example.com' ) !== false && strpos( $detail, 'Quiz attempts' ) !== false, strlen( $detail ) . ' bytes' );
unset( $_GET['user_id'] );

// Shortcode as student.
wp_set_current_user( $u1 );
$sc = do_shortcode( '[sv_my_subscription]' );
t( '[sv_my_subscription] renders pass', strpos( $sc, 'P2 Test Pass 30d' ) !== false, strlen( $sc ) . ' bytes' );
$scb = do_shortcode( '[sv_bundles]' );
t( '[sv_bundles] renders', strpos( $scb, 'P2 Test Bundle' ) !== false );

// Cron scheduled.
t( 'daily cron scheduled', (bool) wp_next_scheduled( SV_P2_Subscriptions::CRON_HOOK ) );

// Data integrity.
$course_counts2 = wp_count_posts( 'sv_course' );
t( 'courses unchanged', (int) $course_counts2->publish === (int) $course_counts->publish, "publish={$course_counts2->publish}" );
$enroll_after = (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . SV_DB::table( 'enrollments' ) );
t( 'enrollments only grew by test rows', $enroll_after >= $enroll_before, "$enroll_before -> $enroll_after" );

$failed = array_filter( $results, static function ( $r ) { return ! $r[1]; } );
echo "\n=== SUMMARY: " . count( $results ) . " checks, " . count( $failed ) . " failed ===\n";
echo "IDs: plan=$plan_id product=$plan_product bundle=$bundle_id product=$bundle_product order=$order_id coupon_order=" . $order2->get_id() . " users=$u1,$u2,$u3 courses=$cA,$cB,$cC,$cD\n";
