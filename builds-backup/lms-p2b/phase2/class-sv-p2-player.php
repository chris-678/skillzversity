<?php
/**
 * Phase 2B — Learning-player integration.
 *
 * templates/learn.php passes the rendered player HTML through the
 * 'sv_p2_learn_html' filter (see SV_P2_Player::filter_learn_html).
 * This class:
 *  - hides drip-locked lesson/quiz content and shows the unlock notice,
 *  - replaces "Mark complete" with the assignment panel on assignments,
 *  - adds announcements + live sessions to the sidebar,
 *  - adds the Q&A section and the review CTA under the lesson.
 *
 * Everything is string-injected against stable markers in
 * SV_Shortcodes::render_learn() with graceful fallbacks, so the player
 * keeps working if markers move.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_P2_Player {

	public static function register() {
		add_filter( 'sv_p2_learn_html', array( __CLASS__, 'filter_learn_html' ), 10, 3 );
		// Dashboard sections: append announcements/live for enrolled courses
		// when the student dashboard shortcode renders (via output filter on
		// the shortcode tag is not available, so expose a shortcode instead).
		add_shortcode( 'sv_p2_dashboard_extras', array( __CLASS__, 'dashboard_extras' ) );
		add_shortcode( 'sv_p2_instructor', array( __CLASS__, 'instructor_panel' ) );
	}

	/**
	 * @param string $html      rendered player HTML from SV_Shortcodes::render_learn()
	 * @param int    $course_id
	 * @param int    $user_id
	 */
	public static function filter_learn_html( $html, $course_id, $user_id ) {
		if ( ! $course_id || ! $user_id || ! SV_Enrollment::is_enrolled( $user_id, $course_id ) ) {
			return $html;
		}
		$item_id = SV_P2B_Core::current_item_id( $course_id, $user_id );
		$item    = $item_id ? get_post( $item_id ) : null;
		$locked  = $item_id ? SV_P2_Drip::is_locked( $user_id, $item_id ) : false;

		// --- Sidebar: lock badges (data attr + JS badge) -------------------
		$status = SV_P2_Drip::course_status( $user_id, $course_id );
		foreach ( $status as $id => $row ) {
			if ( $row['locked'] ) {
				$html = str_replace(
					'item=' . $id . '"',
					'item=' . $id . '" data-sv-p2-locked="1" data-sv-p2-unlock="' . esc_attr( $row['unlock_label'] ) . '"',
					$html
				);
			}
		}

		// --- Sidebar extras: announcements + live sessions ------------------
		$sidebar_extras = '<div class="sv-p2-sidebar-extras">'
			. SV_P2_Announcements::render_list( $course_id, 3 )
			. SV_P2_Live::render_list( $course_id, 3 )
			. '</div>';
		if ( strpos( $html, '</aside>' ) !== false ) {
			$html = str_replace( '</aside>', $sidebar_extras . '</aside>', $html );
		}

		// --- Main column ------------------------------------------------------
		$main_extras = '';

		if ( $locked && $item ) {
			$notice = SV_P2_Drip::lock_notice_html( $user_id, $item_id );
			// Lesson: swap content+video for the lock notice, keep AI block marker.
			if ( $item->post_type === 'sv_lesson' ) {
				$replaced = preg_replace(
					'/<div class="sv-lesson__content">.*?(?=<div class="sv-lesson__ai">)/s',
					$notice,
					$html,
					1,
					$count
				);
				if ( $count ) {
					$html = $replaced;
					// Remove video embed too.
					$html = preg_replace( '/<div class="sv-video">.*?<\/div>/s', '', $html, 1 );
				} else {
					$main_extras .= $notice;
				}
			}
			// Quiz: swap the form for the lock notice.
			if ( $item->post_type === 'sv_quiz' ) {
				$replaced = preg_replace(
					'/<div class="sv-quiz".*?(?=<div class="sv-learn__actions">)/s',
					$notice,
					$html,
					1,
					$count
				);
				if ( $count ) {
					$html = $replaced;
				} else {
					$main_extras .= $notice;
				}
			}
			// Remove the Mark complete button (server guards also block it).
			$html = preg_replace( '/<button class="sv-btn sv-btn--primary" data-sv-complete="\d+">.*?<\/button>/s', '', $html, 1 );
		} elseif ( $item && $item->post_type === 'sv_lesson' && SV_P2_Assignments::is_assignment( $item_id ) ) {
			// Assignment: panel replaces manual completion.
			$html = preg_replace( '/<button class="sv-btn sv-btn--primary" data-sv-complete="\d+">.*?<\/button>/s', '', $html, 1 );
			$main_extras .= SV_P2_Assignments::render_panel( $item_id, $user_id );
		}

		if ( $item && ! $locked ) {
			$main_extras .= SV_P2_QA::render_section( $item_id, $user_id );
		}

		$main_extras .= SV_P2_Reviews::render_player_cta( $course_id, $user_id );

		if ( '' !== $main_extras ) {
			if ( strpos( $html, '</main>' ) !== false ) {
				$html = str_replace( '</main>', $main_extras . '</main>', $html );
			} else {
				$html .= $main_extras;
			}
		}

		return apply_filters( 'sv_p2_learn_html_extras', $html, $course_id, $item_id, $user_id );
	}

	// ---------------------------------------------------------------------
	// Shortcodes
	// ---------------------------------------------------------------------

	/**
	 * [sv_p2_dashboard_extras] — announcements + upcoming live sessions
	 * across the student's enrolled courses (student dashboard section).
	 */
	public static function dashboard_extras( $atts ) {
		SV_P2B_Core::enqueue();
		if ( ! is_user_logged_in() ) {
			return '';
		}
		$user_id     = get_current_user_id();
		$enrollments = SV_Enrollment::my_courses( $user_id );
		if ( empty( $enrollments ) ) {
			return '';
		}
		ob_start();
		?>
		<div class="sv-p2-dashboard-extras">
			<?php foreach ( (array) $enrollments as $row ) : ?>
				<?php if ( ! get_post( $row->course_id ) ) { continue; } ?>
				<section class="sv-card">
					<h3><a href="<?php echo esc_url( SV_LMS::learn_url( $row->course_id ) ); ?>"><?php echo esc_html( get_the_title( $row->course_id ) ); ?></a></h3>
					<?php echo SV_P2_Announcements::render_list( $row->course_id, 2 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php echo SV_P2_Live::render_list( $row->course_id, 2 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				</section>
			<?php endforeach; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * [sv_p2_instructor] — instructor counts + quick links + grading queue.
	 * Drop under [sv_instructor] to extend the instructor dashboard.
	 */
	public static function instructor_panel( $atts ) {
		SV_P2B_Core::enqueue();
		if ( ! is_user_logged_in() || ! SV_P2B_Core::is_instructor_user( get_current_user_id() ) ) {
			return '<p>' . esc_html__( 'Instructor access required.', 'skillzversity-lms' ) . '</p>';
		}
		$user_id = get_current_user_id();
		$counts  = apply_filters( 'sv_p2_instructor_counts', array(
			'ungraded_assignments' => SV_P2_Assignments::ungraded_count( $user_id ),
			'unanswered_qa'        => SV_P2_QA::unanswered_count( $user_id ),
			'pending_reviews'      => SV_P2_Reviews::pending_count( $user_id ),
		), $user_id );
		ob_start();
		?>
		<section class="sv-p2-instructor" aria-label="<?php esc_attr_e( 'Teaching activity', 'skillzversity-lms' ); ?>">
			<h3><?php esc_html_e( 'Needs your attention', 'skillzversity-lms' ); ?></h3>
			<ul class="sv-p2-counts">
				<li><strong><?php echo esc_html( (int) $counts['ungraded_assignments'] ); ?></strong> <?php esc_html_e( 'assignments awaiting grading', 'skillzversity-lms' ); ?> · <a href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-grading' ) ); ?>"><?php esc_html_e( 'Grade now', 'skillzversity-lms' ); ?></a></li>
				<li><strong><?php echo esc_html( (int) $counts['unanswered_qa'] ); ?></strong> <?php esc_html_e( 'unanswered questions', 'skillzversity-lms' ); ?> · <a href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-qa' ) ); ?>"><?php esc_html_e( 'View Q&A', 'skillzversity-lms' ); ?></a></li>
				<li><strong><?php echo esc_html( (int) $counts['pending_reviews'] ); ?></strong> <?php esc_html_e( 'reviews awaiting moderation', 'skillzversity-lms' ); ?> · <a href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-reviews' ) ); ?>"><?php esc_html_e( 'Moderate', 'skillzversity-lms' ); ?></a></li>
			</ul>
			<p>
				<a class="sv-btn sv-btn--ghost sv-btn--sm" href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-announcements' ) ); ?>"><?php esc_html_e( 'Post announcement', 'skillzversity-lms' ); ?></a>
				<a class="sv-btn sv-btn--ghost sv-btn--sm" href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-live' ) ); ?>"><?php esc_html_e( 'Schedule live session', 'skillzversity-lms' ); ?></a>
				<a class="sv-btn sv-btn--ghost sv-btn--sm" href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-attempts' ) ); ?>"><?php esc_html_e( 'Quiz attempts', 'skillzversity-lms' ); ?></a>
			</p>
			<?php echo SV_P2_Assignments::grading_shortcode( array() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		</section>
		<?php
		return ob_get_clean();
	}
}
