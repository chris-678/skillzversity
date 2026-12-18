<?php
/**
 * Skillzversity LMS — Tutor-style admin replica: Gradebook (segment 14).
 *
 * Tabs: Overview / Grade Settings.
 *
 * Grade math reuses Phase 2 finals (SV_P2_Reports::final_grade with the
 * quiz_final_grade / assignment_final_grade settings: highest / average /
 * first / last per item). The course percentage is points-weighted:
 * each quiz weighs its total question points, each assignment weighs its
 * total points (post meta _sv_total_points when set, else Tutor's
 * default of 10 — Phase 2 assignments carry no total-points setting).
 * Passing uses SV_P2_Reports::passing_percent(). "Show Grade to
 * Students" is enforced on the frontend by SV_P2_Reports::
 * show_grades_to_students() in the [sv_my_grades] shortcode/dashboard.
 *
 * Grade bands are single-sourced in SV_Settings `grade_scale`
 * (rows of grade/min/max, saved through SV_Settings::store() so the
 * settings audit log records the change). Grade points have no field in
 * the settings schema, so they live in the non-autoloaded option
 * `sv_grade_points` keyed by grade name.
 *
 * Letters: SV_Settings::letter_grade() leaves gaps for fractional
 * percents between bands (e.g. 89.5 with B=80–89, A=90–100). The
 * replica falls back to the highest band whose minimum the percent
 * meets, so every graded percent gets a letter.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Replica_Gradebook {

	const PER_PAGE       = 20;
	const MAX_ITEM_COLS  = 20;
	const MAX_COURSE_COLS = 12;

	public static function register() {
		add_action( 'wp_ajax_svr_grade_band_save', array( __CLASS__, 'ajax_band_save' ) );
		add_action( 'wp_ajax_svr_grade_band_delete', array( __CLASS__, 'ajax_band_delete' ) );
		add_action( 'wp_ajax_svr_grade_band_import', array( __CLASS__, 'ajax_band_import' ) );
		add_action( 'admin_post_svr_gradebook_export', array( __CLASS__, 'handle_export' ) );
	}

	// ---------------------------------------------------------------------
	// Bands
	// ---------------------------------------------------------------------

	/** Bands sorted by minimum descending, with grade points merged in. */
	public static function bands() {
		$scale  = SV_Replica_Core::settings_get( 'grade_scale', array() );
		$points = get_option( 'sv_grade_points', array() );
		$points = is_array( $points ) ? $points : array();
		$bands  = array();
		if ( is_array( $scale ) ) {
			foreach ( $scale as $row ) {
				if ( ! is_array( $row ) || ! isset( $row['grade'] ) ) {
					continue;
				}
				$grade   = (string) $row['grade'];
				$bands[] = array(
					'grade' => $grade,
					'min'   => (float) ( $row['min'] ?? 0 ),
					'max'   => (float) ( $row['max'] ?? 100 ),
					'point' => isset( $points[ $grade ] ) ? (float) $points[ $grade ] : null,
				);
			}
		}
		if ( ! $bands && class_exists( 'SV_Settings' ) ) {
			foreach ( SV_Settings::default_grade_scale() as $row ) {
				$bands[] = array( 'grade' => $row['grade'], 'min' => (float) $row['min'], 'max' => (float) $row['max'], 'point' => $points[ $row['grade'] ] ?? null );
			}
		}
		usort( $bands, static function ( $a, $b ) {
			return $b['min'] <=> $a['min'];
		} );
		return $bands;
	}

	/** Letter for a percent (band match, else highest band met). */
	public static function letter( $percent ) {
		if ( null === $percent ) {
			return '';
		}
		$percent = (float) $percent;
		$bands   = self::bands();
		foreach ( $bands as $band ) {
			if ( $percent >= $band['min'] && $percent <= $band['max'] ) {
				return $band['grade'];
			}
		}
		foreach ( $bands as $band ) {
			if ( $percent >= $band['min'] ) {
				return $band['grade'];
			}
		}
		return $bands ? $bands[ count( $bands ) - 1 ]['grade'] : '';
	}

	/** Validate + persist bands. Returns true|WP_Error. */
	private static function save_bands( $bands ) {
		$clean  = array();
		$points = array();
		$seen   = array();
		foreach ( $bands as $band ) {
			// Mirror SV_Settings::sanitize_custom grade_scale rules so a
			// later Settings save cannot silently change our bands.
			$grade = substr( sanitize_text_field( (string) ( $band['grade'] ?? '' ) ), 0, 3 );
			if ( '' === $grade ) {
				return new WP_Error( 'svr_band_grade', __( 'Every grade band needs a grade name.', 'skillzversity-lms' ) );
			}
			if ( isset( $seen[ $grade ] ) ) {
				return new WP_Error( 'svr_band_dup', sprintf( __( 'Grade "%s" is used more than once.', 'skillzversity-lms' ), $grade ) );
			}
			$seen[ $grade ] = true;
			$min = max( 0, min( 100, (float) ( $band['min'] ?? 0 ) ) );
			$max = max( 0, min( 100, (float) ( $band['max'] ?? 100 ) ) );
			if ( $max < $min ) {
				$tmp = $min;
				$min = $max;
				$max = $tmp;
			}
			$clean[] = array( 'grade' => $grade, 'min' => $min, 'max' => $max );
			if ( isset( $band['point'] ) && null !== $band['point'] && '' !== $band['point'] ) {
				$points[ $grade ] = max( 0, (float) $band['point'] );
			}
		}
		if ( ! $clean ) {
			return new WP_Error( 'svr_band_empty', __( 'Add at least one grade band.', 'skillzversity-lms' ) );
		}
		// Reject overlaps (bands are inclusive ranges).
		$sorted = $clean;
		usort( $sorted, static function ( $a, $b ) {
			return $a['min'] <=> $b['min'];
		} );
		for ( $i = 1; $i < count( $sorted ); $i++ ) {
			if ( $sorted[ $i ]['min'] <= $sorted[ $i - 1 ]['max'] ) {
				return new WP_Error( 'svr_band_overlap', sprintf( __( 'Grade bands "%1$s" and "%2$s" overlap. Adjust the percentages so each score falls in one band.', 'skillzversity-lms' ), $sorted[ $i - 1 ]['grade'], $sorted[ $i ]['grade'] ) );
			}
		}
		if ( class_exists( 'SV_Settings' ) ) {
			$old = SV_Settings::all();
			$new = $old;
			$new['grade_scale'] = $clean;
			SV_Settings::store( $new, $old ); // persist_diff + audit log via core hook.
		} else {
			$all = get_option( 'sv_lms_settings', array() );
			$all = is_array( $all ) ? $all : array();
			$old_scale = $all['grade_scale'] ?? array();
			$all['grade_scale'] = $clean;
			update_option( 'sv_lms_settings', $all );
			SV_Replica_Core::log_change( 'grade_scale', $old_scale, $clean );
		}
		update_option( 'sv_grade_points', $points, false );
		return true;
	}

	public static function sample_bands() {
		return array(
			array( 'grade' => 'A', 'min' => 90, 'max' => 100, 'point' => 4.0 ),
			array( 'grade' => 'B', 'min' => 80, 'max' => 89, 'point' => 3.0 ),
			array( 'grade' => 'C', 'min' => 70, 'max' => 79, 'point' => 2.0 ),
			array( 'grade' => 'D', 'min' => 60, 'max' => 69, 'point' => 1.0 ),
			array( 'grade' => 'F', 'min' => 0, 'max' => 59, 'point' => 0.0 ),
		);
	}

	// ---------------------------------------------------------------------
	// Grade computation (batched)
	// ---------------------------------------------------------------------

	/** Quiz columns for a course with point weights. */
	private static function course_quizzes( $course_id ) {
		$quizzes = array();
		foreach ( SV_CPT::get_curriculum( $course_id ) as $topic ) {
			foreach ( $topic['items'] as $item ) {
				if ( 'quiz' !== $item['type'] ) {
					continue;
				}
				$post = get_post( (int) $item['id'] );
				if ( ! $post ) {
					continue;
				}
				$points = 0.0;
				foreach ( SV_CPT::get_questions( $post->ID ) as $q ) {
					$points += isset( $q['points'] ) ? (float) $q['points'] : 1;
				}
				$quizzes[] = array(
					'id'           => (int) $post->ID,
					'title'        => $post->post_title,
					'pass_percent' => (int) get_post_meta( $post->ID, '_sv_pass_percent', true ) ?: 70,
					'points'       => max( 1.0, $points ),
				);
			}
		}
		return $quizzes;
	}

	/** Assignment columns for a course with point weights. */
	private static function course_assignments( $course_id ) {
		$columns = array();
		foreach ( SV_CPT::get_curriculum( $course_id ) as $topic ) {
			foreach ( $topic['items'] as $item ) {
				if ( 'lesson' !== $item['type'] ) {
					continue;
				}
				$id = (int) $item['id'];
				$is_assignment = class_exists( 'SV_P2_Assignments' ) ? SV_P2_Assignments::is_assignment( $id ) : 'assignment' === get_post_meta( $id, '_sv_lesson_type', true );
				if ( ! $is_assignment ) {
					continue;
				}
				$total_points = (float) get_post_meta( $id, '_sv_assignment_total_points', true );
				if ( ! $total_points ) {
					$total_points = (float) get_post_meta( $id, '_sv_total_points', true );
				}
				$pass_mark    = 50.0;
				if ( class_exists( 'SV_P2_Assignments' ) ) {
					$config    = SV_P2_Assignments::config( $id );
					$pass_mark = (float) ( $config['pass_mark'] ?? 50 );
					if ( ! $total_points && isset( $config['total_points'] ) ) {
						$total_points = (float) $config['total_points'];
					}
				}
				$columns[] = array(
					'id'         => $id,
					'title'      => get_the_title( $id ),
					'points'     => $total_points > 0 ? $total_points : 10.0,
					'pass_mark'  => $pass_mark,
				);
			}
		}
		return $columns;
	}

	/**
	 * Finals for a set of users in one course, in two queries.
	 * Returns [user_id => [quiz => [item_id => [score,passed]], assign => [...], final => ?float, letter, passed]]
	 */
	public static function course_finals( $user_ids, $course_id, $quizzes = null, $assignments = null ) {
		global $wpdb;
		$user_ids    = array_values( array_filter( array_map( 'intval', (array) $user_ids ) ) );
		$quizzes     = null === $quizzes ? self::course_quizzes( $course_id ) : $quizzes;
		$assignments = null === $assignments ? self::course_assignments( $course_id ) : $assignments;
		$out         = array();
		if ( ! $user_ids ) {
			return $out;
		}
		foreach ( $user_ids as $uid ) {
			$out[ $uid ] = array( 'quiz' => array(), 'assign' => array(), 'final' => null, 'letter' => '', 'passed' => null );
		}
		$user_list = implode( ',', $user_ids );

		// Query 1: quiz attempts for the page's users.
		if ( $quizzes ) {
			$attempts = SV_DB::table( 'quiz_attempts' );
			$quiz_ids = implode( ',', array_map( static function ( $q ) { return (int) $q['id']; }, $quizzes ) );
			$rows     = $wpdb->get_results( "SELECT user_id, quiz_id, score_percent, status FROM {$attempts} WHERE user_id IN ({$user_list}) AND quiz_id IN ({$quiz_ids}) ORDER BY created_at ASC, id ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$grouped  = array();
			foreach ( (array) $rows as $row ) {
				$status = (string) ( $row->status ?? 'graded' );
				if ( 'graded' === $status || '' === $status ) {
					$grouped[ (int) $row->user_id ][ (int) $row->quiz_id ][] = (float) $row->score_percent;
				}
			}
			$mode = SV_P2_Reports::quiz_grade_mode();
			foreach ( $quizzes as $quiz ) {
				foreach ( $user_ids as $uid ) {
					$scores = $grouped[ $uid ][ $quiz['id'] ] ?? array();
					$final  = SV_P2_Reports::final_grade( $scores, $mode );
					$out[ $uid ]['quiz'][ $quiz['id'] ] = array(
						'score'  => $final,
						'passed' => null === $final ? null : $final >= $quiz['pass_percent'],
					);
				}
			}
		}

		// Query 2: assignment submissions for the page's users.
		if ( $assignments ) {
			$submissions = SV_DB::table( 'assignment_submissions' );
			$lesson_ids  = implode( ',', array_map( static function ( $a ) { return (int) $a['id']; }, $assignments ) );
			$rows        = $wpdb->get_results( "SELECT user_id, lesson_id, score, status FROM {$submissions} WHERE user_id IN ({$user_list}) AND lesson_id IN ({$lesson_ids}) ORDER BY submitted_at ASC, id ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$grouped     = array();
			foreach ( (array) $rows as $row ) {
				if ( null !== $row->score ) {
					$grouped[ (int) $row->user_id ][ (int) $row->lesson_id ][] = (float) $row->score;
				}
			}
			$mode = SV_P2_Reports::assignment_grade_mode();
			foreach ( $assignments as $assign ) {
				foreach ( $user_ids as $uid ) {
					$scores = $grouped[ $uid ][ $assign['id'] ] ?? array();
					$final  = SV_P2_Reports::final_grade( $scores, $mode );
					$out[ $uid ]['assign'][ $assign['id'] ] = array(
						'score'  => $final,
						'passed' => null === $final ? null : $final >= $assign['pass_mark'],
					);
				}
			}
		}

		// Points-weighted course percentage over graded items.
		$passing = SV_P2_Reports::passing_percent();
		foreach ( $user_ids as $uid ) {
			$earned = 0.0;
			$weight = 0.0;
			foreach ( $quizzes as $quiz ) {
				$score = $out[ $uid ]['quiz'][ $quiz['id'] ]['score'] ?? null;
				if ( null !== $score ) {
					$earned += (float) $score * $quiz['points'];
					$weight += $quiz['points'];
				}
			}
			foreach ( $assignments as $assign ) {
				$score = $out[ $uid ]['assign'][ $assign['id'] ]['score'] ?? null;
				if ( null !== $score ) {
					$earned += (float) $score * $assign['points'];
					$weight += $assign['points'];
				}
			}
			$final = $weight > 0 ? round( $earned / $weight, 1 ) : null;
			$out[ $uid ]['final']  = $final;
			$out[ $uid ]['letter'] = self::letter( $final );
			$out[ $uid ]['passed'] = null === $final ? null : $final >= $passing;
		}
		return $out;
	}

	// ---------------------------------------------------------------------
	// Page
	// ---------------------------------------------------------------------

	public static function page_gradebook() {
		if ( ! current_user_can( 'sv_view_learning_reports' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		SV_Replica_Core::page_open( __( 'Gradebook', 'skillzversity-lms' ) );
		if ( ! SV_P2_Reports::gradebook_enabled() ) {
			echo '<div class="sv-rp__notice sv-rp__notice--info">' . esc_html__( 'The gradebook is currently disabled in Settings. Grades below are still calculated for admins, but students do not see them.', 'skillzversity-lms' ) . '</div>';
		}
		echo '<nav class="sv-rp__tabs" aria-label="' . esc_attr__( 'Gradebook tabs', 'skillzversity-lms' ) . '">';
		foreach ( array( 'overview' => __( 'Overview', 'skillzversity-lms' ), 'settings' => __( 'Grade Settings', 'skillzversity-lms' ) ) as $key => $label ) {
			$url = add_query_arg( array( 'page' => 'sv-gradebook', 'tab' => $key ), admin_url( 'admin.php' ) );
			echo '<a class="sv-rp__tab' . ( $key === $tab ? ' is-active' : '' ) . '" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
		if ( 'settings' === $tab ) {
			self::tab_settings();
		} else {
			self::tab_overview();
		}
		SV_Replica_Core::page_close();
	}

	private static function filters() {
		return array(
			'course' => isset( $_GET['course_filter'] ) ? absint( wp_unslash( $_GET['course_filter'] ) ) : 0, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'from'   => isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'to'     => isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'search' => isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'paged'  => isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		);
	}

	/** Student page query shared by overview + export. Returns [rows,total]. */
	private static function student_page( $f, $per_page, $page ) {
		global $wpdb;
		$table = SV_DB::table( 'enrollments' );
		$where = '1=1' . SV_Replica_Reports::scope_sql( 'e.course_id' );
		if ( $f['course'] ) {
			$where .= $wpdb->prepare( ' AND e.course_id = %d', $f['course'] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( $f['from'] ) {
			$where .= $wpdb->prepare( ' AND e.enrolled_at >= %s', $f['from'] . ' 00:00:00' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( $f['to'] ) {
			$where .= $wpdb->prepare( ' AND e.enrolled_at < %s', gmdate( 'Y-m-d', strtotime( $f['to'] . ' +1 day' ) ) . ' 00:00:00' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( '' !== $f['search'] ) {
			$where .= $wpdb->prepare( ' AND (u.display_name LIKE %s OR u.user_email LIKE %s)', '%' . $wpdb->esc_like( $f['search'] ) . '%', '%' . $wpdb->esc_like( $f['search'] ) . '%' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$total = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT e.user_id) FROM {$table} e JOIN {$wpdb->users} u ON u.ID = e.user_id WHERE {$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = $wpdb->get_results( "SELECT DISTINCT u.ID, u.display_name, u.user_email FROM {$table} e JOIN {$wpdb->users} u ON u.ID = e.user_id WHERE {$where} ORDER BY u.display_name ASC LIMIT " . (int) $per_page . ' OFFSET ' . (int) ( ( $page - 1 ) * $per_page ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array( $rows, $total );
	}

	private static function tab_overview() {
		$f = self::filters();
		if ( $f['course'] && ! SV_Replica_Core::can_manage_course( $f['course'] ) ) {
			$f['course'] = 0;
		}
		$courses       = SV_Replica_Reports::scoped_courses();
		$course_options = array( '0' => __( 'All Courses', 'skillzversity-lms' ) );
		foreach ( $courses as $c ) {
			$course_options[ (string) $c->ID ] = $c->post_title;
		}
		ob_start();
		SV_Replica_Core::counted_select( 'course_filter', (string) $f['course'], $course_options, __( 'Course', 'skillzversity-lms' ) );
		SV_Replica_Core::date_field( 'from', $f['from'], __( 'Enrolled from', 'skillzversity-lms' ) );
		SV_Replica_Core::date_field( 'to', $f['to'], __( 'Enrolled to', 'skillzversity-lms' ) );
		$filters_html = ob_get_clean();

		$export_url = wp_nonce_url( add_query_arg( array(
			'action'        => 'svr_gradebook_export',
			'course_filter' => $f['course'],
			'from'          => $f['from'],
			'to'            => $f['to'],
			'search'        => $f['search'],
		), admin_url( 'admin-post.php' ) ), 'svr_gradebook_export' );

		echo '<form method="get">';
		echo '<input type="hidden" name="page" value="sv-gradebook"><input type="hidden" name="tab" value="overview">';
		SV_Replica_Core::toolbar( array(
			'search'             => $f['search'],
			'search_placeholder' => __( 'Search students…', 'skillzversity-lms' ),
			'filters_html'       => $filters_html,
			'has_filters'        => $f['course'] || $f['from'] || $f['to'],
			'extra'              => '<a class="sv-rp__btn sv-rp__btn--outline" href="' . esc_url( $export_url ) . '">' . esc_html__( 'Export CSV', 'skillzversity-lms' ) . '</a>',
		) );
		echo '</form>';

		list( $students, $total ) = self::student_page( $f, self::PER_PAGE, $f['paged'] );
		if ( ! $students ) {
			SV_Replica_Core::empty_state();
			return;
		}
		$user_ids = array_map( static function ( $s ) { return (int) $s->ID; }, $students );
		$users    = SV_Replica_Reports::users_map( $user_ids );
		$passing  = SV_P2_Reports::passing_percent();

		if ( $f['course'] ) {
			self::course_table( $f['course'], $students, $users, $passing );
		} else {
			self::all_courses_table( $students, $users, $passing );
		}
		SV_Replica_Core::pagination( $total, self::PER_PAGE, $f['paged'] );
		echo '<p class="sv-rp__muted">' . esc_html( sprintf( __( 'Passing grade: %s%%. Final grades use the %1$s quiz / %2$s assignment calculation from Settings, weighted by item points.', 'skillzversity-lms' ), SV_P2_Reports::grade_mode_label( SV_P2_Reports::quiz_grade_mode() ), SV_P2_Reports::grade_mode_label( SV_P2_Reports::assignment_grade_mode() ) ) ) . '</p>';
	}

	private static function grade_cell( $entry ) {
		if ( ! $entry || null === $entry['score'] ) {
			return '<span class="sv-rp__muted">—</span>';
		}
		$class = null === $entry['passed'] ? '' : ( $entry['passed'] ? ' svr-grade-pass' : ' svr-grade-fail' );
		return '<span class="svr-grade' . $class . '">' . esc_html( number_format_i18n( $entry['score'], 1 ) . '%' ) . '</span>';
	}

	private static function final_cell( $final, $letter, $passed ) {
		if ( null === $final ) {
			return '<span class="sv-rp__muted">—</span>';
		}
		$html = '<strong>' . esc_html( number_format_i18n( $final, 1 ) . '%' ) . '</strong>';
		if ( $letter ) {
			$html .= ' <span class="svr-letter">' . esc_html( $letter ) . '</span>';
		}
		$html .= ' ' . SV_Replica_Core::badge( $passed ? __( 'Pass', 'skillzversity-lms' ) : __( 'Fail', 'skillzversity-lms' ), $passed ? 'green' : 'red' );
		return $html;
	}

	private static function course_table( $course_id, $students, $users, $passing ) {
		$quizzes     = self::course_quizzes( $course_id );
		$assignments = self::course_assignments( $course_id );
		$user_ids    = array_map( static function ( $s ) { return (int) $s->ID; }, $students );
		$finals      = self::course_finals( $user_ids, $course_id, $quizzes, $assignments );

		$items = array();
		foreach ( $quizzes as $q ) {
			$items[] = array( 'kind' => 'quiz', 'id' => $q['id'], 'title' => $q['title'] );
		}
		foreach ( $assignments as $a ) {
			$items[] = array( 'kind' => 'assign', 'id' => $a['id'], 'title' => $a['title'] );
		}
		$truncated = count( $items ) > self::MAX_ITEM_COLS;
		$shown     = array_slice( $items, 0, self::MAX_ITEM_COLS );

		echo '<div class="sv-rp__table-wrap svr-gradebook-wrap"><table class="sv-rp__table"><thead><tr>';
		echo '<th>' . esc_html__( 'Student', 'skillzversity-lms' ) . '</th>';
		foreach ( $shown as $item ) {
			echo '<th title="' . esc_attr( $item['title'] ) . '">' . esc_html( wp_trim_words( $item['title'], 4, '…' ) ) . '</th>';
		}
		echo '<th>' . esc_html__( 'Final Grade', 'skillzversity-lms' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $students as $student ) {
			$uid  = (int) $student->ID;
			$user = $users[ $uid ] ?? null;
			echo '<tr>';
			echo '<td><span class="sv-rp__person">' . SV_Replica_Core::avatar( $user, 28 ) . '<span class="sv-rp__person-name">' . esc_html( $student->display_name ) . '</span></span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			foreach ( $shown as $item ) {
				echo '<td>' . self::grade_cell( $finals[ $uid ][ $item['kind'] ][ $item['id'] ] ?? null ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- grade_cell escapes.
			}
			echo '<td>' . self::final_cell( $finals[ $uid ]['final'], $finals[ $uid ]['letter'], $finals[ $uid ]['passed'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			echo '</tr>';
		}
		echo '</tbody></table></div>';
		if ( $truncated ) {
			echo '<p class="sv-rp__muted">' . esc_html( sprintf( __( 'Showing the first %1$d of %2$d graded items. Final grades include every item; use Export CSV for the full breakdown.', 'skillzversity-lms' ), self::MAX_ITEM_COLS, count( $items ) ) ) . '</p>';
		}
		if ( ! $items ) {
			echo '<p class="sv-rp__muted">' . esc_html__( 'This course has no quizzes or assignments yet, so there are no grades to show.', 'skillzversity-lms' ) . '</p>';
		}
	}

	private static function all_courses_table( $students, $users, $passing ) {
		global $wpdb;
		$user_ids = array_map( static function ( $s ) { return (int) $s->ID; }, $students );
		// Cap columns at the most-enrolled scoped courses.
		$table = SV_DB::table( 'enrollments' );
		$where = '1=1' . SV_Replica_Reports::scope_sql( 'course_id' );
		$course_rows = $wpdb->get_results( "SELECT course_id, COUNT(*) AS cnt FROM {$table} WHERE {$where} GROUP BY course_id ORDER BY cnt DESC LIMIT " . self::MAX_COURSE_COLS ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$course_ids  = array_map( static function ( $r ) { return (int) $r->course_id; }, (array) $course_rows );
		$titles      = SV_Replica_Reports::course_titles( $course_ids );
		$enrolled_in = array();
		if ( $course_ids ) {
			$rows = $wpdb->get_results( "SELECT user_id, course_id FROM {$table} WHERE user_id IN (" . implode( ',', $user_ids ) . ') AND course_id IN (' . implode( ',', $course_ids ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( (array) $rows as $r ) {
				$enrolled_in[ (int) $r->user_id ][ (int) $r->course_id ] = true;
			}
		}
		$finals_by_course = array();
		foreach ( $course_ids as $cid ) {
			$finals_by_course[ $cid ] = self::course_finals( $user_ids, $cid );
		}

		echo '<div class="sv-rp__table-wrap svr-gradebook-wrap"><table class="sv-rp__table"><thead><tr>';
		echo '<th>' . esc_html__( 'Student', 'skillzversity-lms' ) . '</th>';
		foreach ( $course_ids as $cid ) {
			echo '<th title="' . esc_attr( $titles[ $cid ] ?? '' ) . '">' . esc_html( wp_trim_words( $titles[ $cid ] ?? ( '#' . $cid ), 4, '…' ) ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $students as $student ) {
			$uid  = (int) $student->ID;
			$user = $users[ $uid ] ?? null;
			echo '<tr>';
			echo '<td><span class="sv-rp__person">' . SV_Replica_Core::avatar( $user, 28 ) . '<span class="sv-rp__person-name">' . esc_html( $student->display_name ) . '</span></span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			foreach ( $course_ids as $cid ) {
				if ( empty( $enrolled_in[ $uid ][ $cid ] ) ) {
					echo '<td><span class="sv-rp__muted">—</span></td>';
					continue;
				}
				$f = $finals_by_course[ $cid ][ $uid ];
				echo '<td>' . self::final_cell( $f['final'], $f['letter'], $f['passed'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
		$total_courses = count( SV_Replica_Reports::scoped_courses() );
		if ( $total_courses > self::MAX_COURSE_COLS ) {
			echo '<p class="sv-rp__muted">' . esc_html( sprintf( __( 'Showing the %1$d most-enrolled of %2$d courses. Pick a course in Filters for its full gradebook.', 'skillzversity-lms' ), self::MAX_COURSE_COLS, $total_courses ) ) . '</p>';
		}
	}

	// ---------------------------------------------------------------------
	// Grade Settings tab
	// ---------------------------------------------------------------------

	private static function tab_settings() {
		$bands   = self::bands();
		$passing = SV_P2_Reports::passing_percent();
		$show    = SV_P2_Reports::show_grades_to_students();
		echo '<div class="sv-rp__card">';
		echo '<div class="svr-settings-head"><h3 class="sv-rp__section-title">' . esc_html__( 'Grade Scale', 'skillzversity-lms' ) . '</h3>';
		echo '<span><button type="button" class="sv-rp__btn sv-rp__btn--primary" data-svr-open-modal="svr-band-modal" data-svr-band-add>' . esc_html__( 'Add New', 'skillzversity-lms' ) . '</button> ';
		echo '<button type="button" class="sv-rp__btn sv-rp__btn--outline" data-svr-action="svr_grade_band_import" data-confirm="' . esc_attr__( 'Replace the current grade scale with the sample A–F bands?', 'skillzversity-lms' ) . '" data-reload="1">' . esc_html__( 'Import Sample Grade Data', 'skillzversity-lms' ) . '</button></span></div>';
		SV_Replica_Core::table_open( array(
			'grade'  => array( __( 'Grade Name', 'skillzversity-lms' ), false ),
			'from'   => array( __( 'Percentage From', 'skillzversity-lms' ), false ),
			'to'     => array( __( 'Percentage To', 'skillzversity-lms' ), false ),
			'point'  => array( __( 'Grade Point', 'skillzversity-lms' ), false ),
			'action' => array( __( 'Action', 'skillzversity-lms' ), false ),
		), '', 'desc', false );
		foreach ( $bands as $i => $band ) {
			echo '<tr>';
			echo '<td><strong>' . esc_html( $band['grade'] ) . '</strong></td>';
			echo '<td>' . esc_html( number_format_i18n( $band['min'] ) . '%' ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( $band['max'] ) . '%' ) . '</td>';
			echo '<td>' . esc_html( null === $band['point'] ? '—' : number_format_i18n( $band['point'], 1 ) ) . '</td>';
			echo '<td><button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-svr-band-edit data-index="' . (int) $i . '" data-grade="' . esc_attr( $band['grade'] ) . '" data-min="' . esc_attr( $band['min'] ) . '" data-max="' . esc_attr( $band['max'] ) . '" data-point="' . esc_attr( null === $band['point'] ? '' : $band['point'] ) . '">' . esc_html__( 'Edit', 'skillzversity-lms' ) . '</button> ';
			echo '<button type="button" class="sv-rp__btn sv-rp__btn--danger sv-rp__btn--sm" data-svr-action="svr_grade_band_delete" data-id="' . (int) $i . '" data-index="' . (int) $i . '" data-confirm="' . esc_attr__( 'Delete this grade band?', 'skillzversity-lms' ) . '" data-reload="1">' . esc_html__( 'Delete', 'skillzversity-lms' ) . '</button></td>';
			echo '</tr>';
		}
		SV_Replica_Core::table_close();
		echo '<p class="sv-rp__muted">' . esc_html( sprintf( __( 'Passing grade: %s%% · Show Grade to Students: %s. Change these in Settings → Gradebook.', 'skillzversity-lms' ), number_format_i18n( $passing ), $show ? __( 'On', 'skillzversity-lms' ) : __( 'Off', 'skillzversity-lms' ) ) ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=sv-settings' ) ) . '">' . esc_html__( 'Open Settings', 'skillzversity-lms' ) . '</a></p>';
		echo '</div>';

		// Add / Edit modal.
		?>
		<div class="sv-rp__modal-backdrop" id="svr-band-modal" hidden>
			<div class="sv-rp__modal sv-rp__modal--sm" role="dialog" aria-modal="true" aria-labelledby="svr-band-title">
				<h3 id="svr-band-title"><?php esc_html_e( 'Add New Grade', 'skillzversity-lms' ); ?></h3>
				<input type="hidden" id="svr-band-index" value="">
				<?php
				SV_Replica_Core::field_row( __( 'Grade Name', 'skillzversity-lms' ), '', '<input type="text" class="sv-rp__input" id="svr-band-grade" maxlength="3" placeholder="A">' );
				SV_Replica_Core::field_row( __( 'Percentage From', 'skillzversity-lms' ), '', '<input type="number" class="sv-rp__input" id="svr-band-min" min="0" max="100" step="1" placeholder="90">' );
				SV_Replica_Core::field_row( __( 'Percentage To', 'skillzversity-lms' ), '', '<input type="number" class="sv-rp__input" id="svr-band-max" min="0" max="100" step="1" placeholder="100">' );
				SV_Replica_Core::field_row( __( 'Grade Point', 'skillzversity-lms' ), '', '<input type="number" class="sv-rp__input" id="svr-band-point" min="0" step="0.1" placeholder="4.0">' );
				?>
				<p class="sv-rp__error" id="svr-band-error" hidden></p>
				<div class="sv-rp__modal-actions">
					<button type="button" class="sv-rp__btn sv-rp__btn--outline" data-svr-close-modal><?php esc_html_e( 'Cancel', 'skillzversity-lms' ); ?></button>
					<button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-band-save"><?php esc_html_e( 'Add Grade', 'skillzversity-lms' ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}

	// ---------------------------------------------------------------------
	// AJAX + export
	// ---------------------------------------------------------------------

	public static function ajax_band_save() {
		SV_Replica_Core::check_ajax( 'sv_view_learning_reports' );
		$index = isset( $_POST['index'] ) && '' !== $_POST['index'] ? absint( wp_unslash( $_POST['index'] ) ) : -1; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$band  = array(
			'grade' => isset( $_POST['grade'] ) ? sanitize_text_field( wp_unslash( $_POST['grade'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'min'   => isset( $_POST['min'] ) ? (float) wp_unslash( $_POST['min'] ) : 0, // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'max'   => isset( $_POST['max'] ) ? (float) wp_unslash( $_POST['max'] ) : 100, // phpcs:ignore WordPress.Security.NonceVerification.Missing
			'point' => isset( $_POST['point'] ) && '' !== $_POST['point'] ? (float) wp_unslash( $_POST['point'] ) : null, // phpcs:ignore WordPress.Security.NonceVerification.Missing
		);
		if ( '' === $band['grade'] ) {
			SV_Replica_Core::json_err( __( 'Enter a grade name.', 'skillzversity-lms' ) );
		}
		$bands = self::bands();
		if ( $index >= 0 && isset( $bands[ $index ] ) ) {
			$bands[ $index ] = $band;
		} else {
			$bands[] = $band;
		}
		$result = self::save_bands( $bands );
		if ( is_wp_error( $result ) ) {
			SV_Replica_Core::json_err( $result->get_error_message() );
		}
		SV_Replica_Core::json_ok( array( 'reload' => true ), __( 'Grade band saved.', 'skillzversity-lms' ) );
	}

	public static function ajax_band_delete() {
		SV_Replica_Core::check_ajax( 'sv_view_learning_reports' );
		$index = isset( $_POST['index'] ) ? absint( wp_unslash( $_POST['index'] ) ) : ( isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : -1 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$bands = self::bands();
		if ( $index < 0 || ! isset( $bands[ $index ] ) ) {
			SV_Replica_Core::json_err( __( 'Grade band not found.', 'skillzversity-lms' ), 404 );
		}
		if ( count( $bands ) <= 1 ) {
			SV_Replica_Core::json_err( __( 'Keep at least one grade band.', 'skillzversity-lms' ) );
		}
		array_splice( $bands, $index, 1 );
		$result = self::save_bands( $bands );
		if ( is_wp_error( $result ) ) {
			SV_Replica_Core::json_err( $result->get_error_message() );
		}
		SV_Replica_Core::json_ok( array( 'reload' => true ), __( 'Grade band deleted.', 'skillzversity-lms' ) );
	}

	public static function ajax_band_import() {
		SV_Replica_Core::check_ajax( 'sv_view_learning_reports' );
		$result = self::save_bands( self::sample_bands() );
		if ( is_wp_error( $result ) ) {
			SV_Replica_Core::json_err( $result->get_error_message() );
		}
		SV_Replica_Core::json_ok( array( 'reload' => true ), __( 'Sample grade data imported.', 'skillzversity-lms' ) );
	}

	public static function handle_export() {
		if ( ! current_user_can( 'sv_view_learning_reports' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		check_admin_referer( 'svr_gradebook_export' );
		$f = array(
			'course' => isset( $_GET['course_filter'] ) ? absint( wp_unslash( $_GET['course_filter'] ) ) : 0, // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked above.
			'from'   => isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'to'     => isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			'search' => isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		);
		if ( $f['course'] && ! SV_Replica_Core::can_manage_course( $f['course'] ) ) {
			wp_die( esc_html__( 'You do not have access to this course.', 'skillzversity-lms' ) );
		}
		$filename = 'gradebook-' . ( $f['course'] ? 'course-' . $f['course'] : 'all-courses' ) . '-' . current_time( 'Y-m-d' ) . '.csv';
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CSV BOM for Excel.

		if ( $f['course'] ) {
			$quizzes     = self::course_quizzes( $f['course'] );
			$assignments = self::course_assignments( $f['course'] );
			$header      = array( 'Student', 'Email' );
			foreach ( $quizzes as $q ) {
				$header[] = 'Quiz: ' . $q['title'];
			}
			foreach ( $assignments as $a ) {
				$header[] = 'Assignment: ' . $a['title'];
			}
			$header[] = 'Final %';
			$header[] = 'Letter';
			$header[] = 'Result';
			fputcsv( $out, $header );
			$page = 1;
			do {
				list( $students, $total ) = self::student_page( $f, 200, $page );
				$ids    = array_map( static function ( $s ) { return (int) $s->ID; }, $students );
				$finals = self::course_finals( $ids, $f['course'], $quizzes, $assignments );
				foreach ( $students as $s ) {
					$row = array( $s->display_name, $s->user_email );
					foreach ( $quizzes as $q ) {
						$score = $finals[ (int) $s->ID ]['quiz'][ $q['id'] ]['score'] ?? null;
						$row[] = null === $score ? '' : $score;
					}
					foreach ( $assignments as $a ) {
						$score = $finals[ (int) $s->ID ]['assign'][ $a['id'] ]['score'] ?? null;
						$row[] = null === $score ? '' : $score;
					}
					$row[] = $finals[ (int) $s->ID ]['final'] ?? '';
					$row[] = $finals[ (int) $s->ID ]['letter'];
					$row[] = null === $finals[ (int) $s->ID ]['passed'] ? '' : ( $finals[ (int) $s->ID ]['passed'] ? 'Pass' : 'Fail' );
					fputcsv( $out, $row );
				}
				$page++;
			} while ( ( $page - 1 ) * 200 < $total );
		} else {
			global $wpdb;
			$table = SV_DB::table( 'enrollments' );
			$where = '1=1' . SV_Replica_Reports::scope_sql( 'course_id' );
			$course_rows = $wpdb->get_results( "SELECT course_id, COUNT(*) AS cnt FROM {$table} WHERE {$where} GROUP BY course_id ORDER BY cnt DESC LIMIT " . self::MAX_COURSE_COLS ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$course_ids  = array_map( static function ( $r ) { return (int) $r->course_id; }, (array) $course_rows );
			$titles      = SV_Replica_Reports::course_titles( $course_ids );
			$header      = array( 'Student', 'Email' );
			foreach ( $course_ids as $cid ) {
				$header[] = ( $titles[ $cid ] ?? ( '#' . $cid ) ) . ' %';
				$header[] = ( $titles[ $cid ] ?? ( '#' . $cid ) ) . ' Letter';
			}
			fputcsv( $out, $header );
			$page = 1;
			do {
				list( $students, $total ) = self::student_page( $f, 200, $page );
				$ids = array_map( static function ( $s ) { return (int) $s->ID; }, $students );
				$finals_by_course = array();
				foreach ( $course_ids as $cid ) {
					$finals_by_course[ $cid ] = self::course_finals( $ids, $cid );
				}
				foreach ( $students as $s ) {
					$row = array( $s->display_name, $s->user_email );
					foreach ( $course_ids as $cid ) {
						$row[] = $finals_by_course[ $cid ][ (int) $s->ID ]['final'] ?? '';
						$row[] = $finals_by_course[ $cid ][ (int) $s->ID ]['letter'];
					}
					fputcsv( $out, $row );
				}
				$page++;
			} while ( ( $page - 1 ) * 200 < $total );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}
}
