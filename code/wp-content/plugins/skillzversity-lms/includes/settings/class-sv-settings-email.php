<?php
/**
 * Skillzversity LMS — Email settings layer: manual compose UI + sender.
 *
 * The compose form lives in Settings → Email → Manual Email (rendered
 * via the 'email_compose' delegate). Sending goes through
 * SV_P2_Notifications::queue_bulk(), so the branded template, the
 * email cron settings and the sv-mailer From identity all apply.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Settings_Email {

	/** Recipient cap for immediate (cron-off) manual sends. */
	const IMMEDIATE_CAP = 50;

	public static function register() {
		add_action( 'wp_ajax_sv_email_compose_send', array( __CLASS__, 'ajax_compose_send' ) );
	}

	// ---------------------------------------------------------------------
	// Compose form (settings delegate)
	// ---------------------------------------------------------------------

	public static function render_compose( $key, $field, $value ) {
		$cron_on = class_exists( 'SV_P2_Notifications' ) ? SV_P2_Notifications::cron_enabled() : true;
		?>
		<div class="sv-set__compose" id="sv-email-compose">
			<p class="sv-set__desc"><?php esc_html_e( 'Send a one-off email with the branded template. Recipients receive it individually — nobody sees the other addresses.', 'skillzversity-lms' ); ?></p>
			<div class="sv-set__row">
				<div class="sv-set__label"><span class="sv-set__label-text"><?php esc_html_e( 'Audience', 'skillzversity-lms' ); ?></span></div>
				<div class="sv-set__control">
					<select id="sv-compose-audience">
						<option value="students"><?php esc_html_e( 'All students', 'skillzversity-lms' ); ?></option>
						<option value="instructors"><?php esc_html_e( 'All instructors', 'skillzversity-lms' ); ?></option>
						<option value="admins"><?php esc_html_e( 'Admins', 'skillzversity-lms' ); ?></option>
						<option value="specific"><?php esc_html_e( 'Specific user (email)', 'skillzversity-lms' ); ?></option>
					</select>
				</div>
			</div>
			<div class="sv-set__row" id="sv-compose-specific-row" hidden>
				<div class="sv-set__label"><span class="sv-set__label-text"><?php esc_html_e( 'Recipient email', 'skillzversity-lms' ); ?></span></div>
				<div class="sv-set__control"><input type="email" id="sv-compose-email" placeholder="name@example.com"></div>
			</div>
			<div class="sv-set__row">
				<div class="sv-set__label"><span class="sv-set__label-text"><?php esc_html_e( 'Subject', 'skillzversity-lms' ); ?></span></div>
				<div class="sv-set__control"><input type="text" id="sv-compose-subject" maxlength="200"></div>
			</div>
			<div class="sv-set__row is-wide">
				<div class="sv-set__label">
					<span class="sv-set__label-text"><?php esc_html_e( 'Message', 'skillzversity-lms' ); ?></span>
					<span class="sv-set__desc"><?php esc_html_e( 'Basic HTML is allowed (paragraphs, links, bold). The email header/footer from Default Configuration wrap your message.', 'skillzversity-lms' ); ?></span>
				</div>
				<div class="sv-set__control"><textarea id="sv-compose-message" rows="7"></textarea></div>
			</div>
			<div class="sv-set__row">
				<div class="sv-set__label"></div>
				<div class="sv-set__control">
					<button type="button" class="button button-primary" id="sv-compose-send"><?php esc_html_e( 'Send email', 'skillzversity-lms' ); ?></button>
					<span class="sv-set__desc" id="sv-compose-note">
						<?php echo $cron_on
							? esc_html__( 'Email cron is on: the message is queued and sent in background batches.', 'skillzversity-lms' )
							: esc_html( sprintf( __( 'Email cron is off: the message sends immediately, capped at %d recipients.', 'skillzversity-lms' ), self::IMMEDIATE_CAP ) ); ?>
					</span>
				</div>
			</div>
			<p class="sv-set__desc" id="sv-compose-result" role="status" aria-live="polite"></p>
		</div>
		<script>
		(function () {
			var root = document.getElementById('sv-email-compose');
			if (!root) return;
			var audience = root.querySelector('#sv-compose-audience');
			var specificRow = root.querySelector('#sv-compose-specific-row');
			var result = root.querySelector('#sv-compose-result');
			var sendBtn = root.querySelector('#sv-compose-send');
			audience.addEventListener('change', function () {
				specificRow.hidden = audience.value !== 'specific';
			});
			sendBtn.addEventListener('click', function () {
				var cfg = window.SVSettings || {};
				var toast = (window.SVSet && window.SVSet.toast) ? window.SVSet.toast : function () {};
				var data = new FormData();
				data.append('action', 'sv_email_compose_send');
				data.append('nonce', cfg.nonce || '');
				data.append('audience', audience.value);
				data.append('email', root.querySelector('#sv-compose-email').value);
				data.append('subject', root.querySelector('#sv-compose-subject').value);
				data.append('message', root.querySelector('#sv-compose-message').value);
				sendBtn.disabled = true;
				result.textContent = '<?php echo esc_js( __( 'Sending…', 'skillzversity-lms' ) ); ?>';
				fetch(cfg.ajaxUrl || '/wp-admin/admin-ajax.php', { method: 'POST', credentials: 'same-origin', body: data })
					.then(function (r) { return r.json(); })
					.then(function (res) {
						sendBtn.disabled = false;
						if (res && res.success) {
							result.textContent = res.data.message;
							toast(res.data.message);
						} else {
							var msg = (res && res.data && res.data.message) ? res.data.message : '<?php echo esc_js( __( 'Send failed. Please try again.', 'skillzversity-lms' ) ); ?>';
							result.textContent = msg;
							toast(msg, true);
						}
					})
					.catch(function () {
						sendBtn.disabled = false;
						result.textContent = '<?php echo esc_js( __( 'Send failed. Please try again.', 'skillzversity-lms' ) ); ?>';
					});
			});
		})();
		</script>
		<?php
	}

	// ---------------------------------------------------------------------
	// Sending
	// ---------------------------------------------------------------------

	public static function ajax_compose_send() {
		check_ajax_referer( SV_Settings::NONCE, 'nonce' );
		if ( ! current_user_can( SV_Settings::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Access denied.', 'skillzversity-lms' ) ), 403 );
		}
		$audience = isset( $_POST['audience'] ) ? sanitize_key( wp_unslash( $_POST['audience'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above.
		$email    = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$subject  = isset( $_POST['subject'] ) ? sanitize_text_field( wp_unslash( $_POST['subject'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$message  = isset( $_POST['message'] ) ? wp_kses_post( wp_unslash( $_POST['message'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$result = self::compose_send( $audience, $email, $subject, $message );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}
		wp_send_json_success( $result );
	}

	/**
	 * Validate + dispatch a manual email.
	 *
	 * @return array{queued:int,total:int,capped:bool,immediate:bool,message:string}|WP_Error
	 */
	public static function compose_send( $audience, $email, $subject, $message ) {
		$subject = sanitize_text_field( (string) $subject );
		$message = wp_kses_post( (string) $message );
		if ( '' === $subject ) {
			return new WP_Error( 'sv_compose_subject', __( 'Enter a subject.', 'skillzversity-lms' ) );
		}
		if ( '' === trim( wp_strip_all_tags( $message ) ) ) {
			return new WP_Error( 'sv_compose_message', __( 'Enter a message.', 'skillzversity-lms' ) );
		}
		if ( ! class_exists( 'SV_P2_Notifications' ) ) {
			return new WP_Error( 'sv_compose_unavailable', __( 'Email sending is unavailable right now.', 'skillzversity-lms' ) );
		}

		$recipients = self::recipients_for( $audience, $email );
		if ( is_wp_error( $recipients ) ) {
			return $recipients;
		}
		$total = count( $recipients );
		if ( 0 === $total ) {
			return new WP_Error( 'sv_compose_empty', __( 'That audience has no recipients yet.', 'skillzversity-lms' ) );
		}

		$immediate = ! SV_P2_Notifications::cron_enabled();
		$capped    = false;
		if ( $immediate && $total > self::IMMEDIATE_CAP ) {
			$recipients = array_slice( $recipients, 0, self::IMMEDIATE_CAP );
			$capped     = true;
		}

		$body   = wpautop( $message );
		// Bulk mail to students is marketing and honours the
		// unsubscribe opt-out (A-4); direct, instructor and admin
		// mail is operational and is not blocked by it.
		$queued = SV_P2_Notifications::queue_bulk( $recipients, $subject, $subject, $body, '', '', '', 'students' === $audience );

		if ( $immediate ) {
			$notice = sprintf(
				/* translators: 1: sent count, 2: total audience */
				__( 'Sent immediately to %1$d of %2$d recipient(s) (email cron is off).', 'skillzversity-lms' ),
				$queued,
				$total
			);
			if ( $capped ) {
				$notice .= ' ' . sprintf(
					/* translators: %d: cap */
					__( 'Capped at %d recipients — enable Email Cron to send to the full audience in batches.', 'skillzversity-lms' ),
					self::IMMEDIATE_CAP
				);
			}
		} else {
			$notice = sprintf(
				/* translators: %d: recipient count */
				__( 'Queued for %d recipient(s) — sending in background batches.', 'skillzversity-lms' ),
				$queued
			);
		}

		return array(
			'queued'    => $queued,
			'total'     => $total,
			'capped'    => $capped,
			'immediate' => $immediate,
			'message'   => $notice,
		);
	}

	/**
	 * Recipient user IDs (or a single email for 'specific').
	 *
	 * @return array<int,int|string>|WP_Error
	 */
	public static function recipients_for( $audience, $email = '' ) {
		global $wpdb;
		switch ( $audience ) {
			case 'specific':
				$email = sanitize_email( (string) $email );
				if ( ! is_email( $email ) ) {
					return new WP_Error( 'sv_compose_email', __( 'Enter a valid recipient email address.', 'skillzversity-lms' ) );
				}
				return array( $email );
			case 'students':
				$table = SV_DB::table( 'enrollments' );
				$ids   = $wpdb->get_col( "SELECT DISTINCT user_id FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				return array_map( 'intval', (array) $ids );
			case 'instructors':
				$ids = get_users( array( 'role' => 'sv_instructor', 'fields' => 'ids' ) );
				// Include course instructors recorded in meta (covers
				// instructors without the role, e.g. admins who teach).
				$meta_ids = $wpdb->get_col( "SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_sv_instructor_id' AND meta_value <> ''" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$all      = array_merge( array_map( 'intval', (array) $ids ), array_map( 'intval', (array) $meta_ids ) );
				return array_values( array_unique( array_filter( $all ) ) );
			case 'admins':
				$ids = get_users( array( 'role' => 'administrator', 'fields' => 'ids' ) );
				return array_map( 'intval', (array) $ids );
		}
		return new WP_Error( 'sv_compose_audience', __( 'Choose an audience.', 'skillzversity-lms' ) );
	}
}
