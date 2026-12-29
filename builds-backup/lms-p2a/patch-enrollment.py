import pathlib
p = pathlib.Path('/home/elajremo/public_html/staging/wp-content/plugins/skillzversity-lms/includes/class-sv-enrollment.php')
s = p.read_text()

old_is_enrolled = """\tpublic static function is_enrolled( $user_id, $course_id ) {
\t\tif ( ! $user_id || ! $course_id ) {
\t\t\treturn false;
\t\t}
\t\tif ( SV_CPT::is_course_instructor( $user_id, $course_id ) ) {
\t\t\treturn true;
\t\t}
\t\tglobal $wpdb;
\t\t$table = SV_DB::table( 'enrollments' );
\t\t$id = $wpdb->get_var( $wpdb->prepare(
\t\t\t"SELECT id FROM {$table} WHERE user_id = %d AND course_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
\t\t\t(int) $user_id,
\t\t\t(int) $course_id
\t\t) );
\t\treturn (bool) $id;
\t}"""

new_is_enrolled = """\tpublic static function is_enrolled( $user_id, $course_id ) {
\t\tif ( ! $user_id || ! $course_id ) {
\t\t\treturn false;
\t\t}
\t\tif ( SV_CPT::is_course_instructor( $user_id, $course_id ) ) {
\t\t\treturn true;
\t\t}
\t\tglobal $wpdb;
\t\t$table = SV_DB::table( 'enrollments' );
\t\t$row = $wpdb->get_row( $wpdb->prepare(
\t\t\t"SELECT * FROM {$table} WHERE user_id = %d AND course_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
\t\t\t(int) $user_id,
\t\t\t(int) $course_id
\t\t) );
\t\t// Phase 2: time-boxed enrollments (subscriptions) expire; the
\t\t// sv_lms_course_access filter lets Phase 2 grant access another way
\t\t// (e.g. an active all-access pass) without a live enrollment row.
\t\t$enrolled = $row && ( empty( $row->expires_at ) || strtotime( $row->expires_at ) > strtotime( current_time( 'mysql' ) ) );
\t\treturn (bool) apply_filters( 'sv_lms_course_access', (bool) $enrolled, (int) $user_id, (int) $course_id );
\t}"""

assert old_is_enrolled in s, 'is_enrolled block not found'
s = s.replace(old_is_enrolled, new_is_enrolled)

old_enroll_tail = """\t\tif ( self::get_enrollment( $user_id, $course_id ) ) {
\t\t\treturn true;
\t\t}
\t\tglobal $wpdb;
\t\t$table = SV_DB::table( 'enrollments' );
\t\t$ok = $wpdb->insert( $table, array(
\t\t\t'user_id'     => $user_id,
\t\t\t'course_id'   => $course_id,
\t\t\t'status'      => 'active',
\t\t\t'enrolled_at' => current_time( 'mysql' ),
\t\t), array( '%d', '%d', '%s', '%s' ) );"""

new_enroll_tail = """\t\tif ( self::get_enrollment( $user_id, $course_id ) ) {
\t\t\treturn true;
\t\t}
\t\t// Phase 2: capacity/waitlist gate. Return a WP_Error to block enrollment.
\t\t$pre = apply_filters( 'sv_lms_pre_enroll', null, $user_id, $course_id, $source );
\t\tif ( $pre instanceof WP_Error ) {
\t\t\treturn $pre;
\t\t}
\t\tglobal $wpdb;
\t\t$table = SV_DB::table( 'enrollments' );
\t\t$data = array(
\t\t\t'user_id'     => $user_id,
\t\t\t'course_id'   => $course_id,
\t\t\t'status'      => 'active',
\t\t\t'enrolled_at' => current_time( 'mysql' ),
\t\t);
\t\t$formats = array( '%d', '%d', '%s', '%s' );
\t\t// Phase 2 added a source column; include it when present.
\t\tstatic $has_source = null;
\t\tif ( $has_source === null ) {
\t\t\t$has_source = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM ' . $table . ' LIKE %s', 'source' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
\t\t}
\t\tif ( $has_source ) {
\t\t\t$data['source'] = $source;
\t\t\t$formats[] = '%s';
\t\t}
\t\t$ok = $wpdb->insert( $table, $data, $formats );"""

assert old_enroll_tail in s, 'enroll tail not found'
s = s.replace(old_enroll_tail, new_enroll_tail)
p.write_text(s)
print('patched ok')
