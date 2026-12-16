<?php
/**
 * Skillzversity LMS — Certificate settings layer.
 *
 * Owns the template gallery (Settings → Certificate → All Certificates),
 * the four code-defined certificate designs (classic / modern /
 * minimal / elegant), the public verification renderer used by
 * /certificate/{code}/ and the [sv_certificate_verify] /
 * [sv_certificate] shortcodes, and QR codes (via SV_QR) that link to
 * the verification page.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'SV_QR' ) && file_exists( SV_LMS_DIR . 'includes/settings/class-sv-qr.php' ) ) {
	require_once SV_LMS_DIR . 'includes/settings/class-sv-qr.php';
}

class SV_Settings_Cert {

	public static function register() {
		add_action( 'wp_ajax_sv_cert_use_template', array( __CLASS__, 'ajax_use_template' ) );
		add_action( 'wp_ajax_sv_cert_preview', array( __CLASS__, 'ajax_preview' ) );
		add_shortcode( 'sv_certificate_verify', array( __CLASS__, 'shortcode_verify' ) );
		// Take over the legacy [sv_certificate] shortcode so existing
		// pages get template variants + verification gating too.
		add_shortcode( 'sv_certificate', array( __CLASS__, 'shortcode_verify' ) );
	}

	// ---------------------------------------------------------------------
	// Settings accessors
	// ---------------------------------------------------------------------

	public static function templates() {
		$t = 'skillzversity-lms';
		return array(
			'classic' => array( 'label' => __( 'Classic', $t ), 'desc' => __( 'Navy and gold double border — the original Skillzversity design.', $t ) ),
			'modern'  => array( 'label' => __( 'Modern', $t ), 'desc' => __( 'Gradient navy band, bold sans type and an orange rule.', $t ) ),
			'minimal' => array( 'label' => __( 'Minimal', $t ), 'desc' => __( 'White space, thin borders and quiet grey type.', $t ) ),
			'elegant' => array( 'label' => __( 'Elegant', $t ), 'desc' => __( 'Serif type, gold double border and a centred seal.', $t ) ),
		);
	}

	public static function current_template() {
		$tpl = class_exists( 'SV_Settings' ) ? (string) SV_Settings::get( 'cert_template', 'classic' ) : 'classic';
		return isset( self::templates()[ $tpl ] ) ? $tpl : 'classic';
	}

	public static function verification_enabled() {
		return class_exists( 'SV_Settings' ) ? SV_Settings::bool( 'cert_verification', true ) : true;
	}

	public static function brand() {
		if ( class_exists( 'SV_Settings' ) ) {
			$brand = trim( (string) SV_Settings::get( 'cert_brand_name', '' ) );
			if ( '' !== $brand ) {
				return $brand;
			}
		}
		return (string) get_option( 'sv_certificate_brand', 'Skillzversity' );
	}

	public static function verification_url( $code ) {
		if ( class_exists( 'SV_Certificates' ) ) {
			return SV_Certificates::verification_url( $code );
		}
		return home_url( '/certificate/' . rawurlencode( $code ) . '/' );
	}

	private static function logo_url( $variant = 'light' ) {
		$dir = get_stylesheet_directory();
		$uri = get_stylesheet_directory_uri();
		$preferred = 'dark' === $variant ? '/assets/img/logo-lockup-dark.png' : '/assets/img/logo-lockup-light.png';
		$fallback  = 'dark' === $variant ? '/assets/img/logo-lockup-light.png' : '/assets/img/logo-lockup-dark.png';
		if ( file_exists( $dir . $preferred ) ) {
			return $uri . $preferred;
		}
		if ( file_exists( $dir . $fallback ) ) {
			return $uri . $fallback;
		}
		$icon = get_site_icon_url( 256 );
		return $icon ? $icon : '';
	}

	// ---------------------------------------------------------------------
	// Gallery (settings delegate)
	// ---------------------------------------------------------------------

	public static function preview_url( $template ) {
		return wp_nonce_url(
			admin_url( 'admin-ajax.php?action=sv_cert_preview&template=' . rawurlencode( $template ) ),
			SV_Settings::NONCE
		);
	}

	public static function render_gallery( $key, $field, $value ) {
		$active = self::current_template();
		?>
		<div class="sv-set__certs" id="sv-cert-gallery">
			<?php foreach ( self::templates() as $slug => $tpl ) : ?>
				<div class="sv-set__cert-card<?php echo $slug === $active ? ' is-active' : ''; ?>" data-cert-card="<?php echo esc_attr( $slug ); ?>">
					<div class="sv-set__cert-preview">
						<iframe src="<?php echo esc_url( self::preview_url( $slug ) ); ?>" title="<?php echo esc_attr( sprintf( __( '%s certificate preview', 'skillzversity-lms' ), $tpl['label'] ) ); ?>" loading="lazy"></iframe>
					</div>
					<div class="sv-set__cert-meta">
						<span>
							<strong><?php echo esc_html( $tpl['label'] ); ?></strong>
							<?php if ( $slug === $active ) : ?><span class="sv-set__saved-badge"><?php esc_html_e( 'In use', 'skillzversity-lms' ); ?></span><?php endif; ?>
							<br><span class="sv-set__desc"><?php echo esc_html( $tpl['desc'] ); ?></span>
						</span>
					</div>
					<div class="sv-set__cert-meta">
						<button type="button" class="button<?php echo $slug === $active ? '' : ' button-primary'; ?>" data-cert-use="<?php echo esc_attr( $slug ); ?>" <?php disabled( $slug === $active ); ?>>
							<?php echo $slug === $active ? esc_html__( 'Current template', 'skillzversity-lms' ) : esc_html__( 'Use Template', 'skillzversity-lms' ); ?>
						</button>
						<a class="button" href="<?php echo esc_url( self::preview_url( $slug ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Preview', 'skillzversity-lms' ); ?></a>
					</div>
				</div>
			<?php endforeach; ?>
		</div>
		<p class="sv-set__desc"><?php esc_html_e( 'Templates are built into your Skillzversity LMS — brand name, logo, signature and QR code come from Certificate Settings below and apply to every design. To add a custom design, duplicate a template in code (templates live in SV_Settings_Cert).', 'skillzversity-lms' ); ?></p>
		<script>
		(function () {
			var gallery = document.getElementById('sv-cert-gallery');
			if (!gallery) return;
			gallery.addEventListener('click', function (e) {
				var btn = e.target.closest('[data-cert-use]');
				if (!btn || btn.disabled) return;
				var cfg = window.SVSettings || {};
				var toast = (window.SVSet && window.SVSet.toast) ? window.SVSet.toast : function () {};
				var template = btn.getAttribute('data-cert-use');
				var data = new FormData();
				data.append('action', 'sv_cert_use_template');
				data.append('nonce', cfg.nonce || '');
				data.append('template', template);
				btn.disabled = true;
				fetch(cfg.ajaxUrl || '/wp-admin/admin-ajax.php', { method: 'POST', credentials: 'same-origin', body: data })
					.then(function (r) { return r.json(); })
					.then(function (res) {
						if (res && res.success) {
							gallery.querySelectorAll('[data-cert-card]').forEach(function (card) {
								var isActive = card.getAttribute('data-cert-card') === template;
								card.classList.toggle('is-active', isActive);
								var b = card.querySelector('[data-cert-use]');
								if (b) {
									b.disabled = isActive;
									b.textContent = isActive ? '<?php echo esc_js( __( 'Current template', 'skillzversity-lms' ) ); ?>' : '<?php echo esc_js( __( 'Use Template', 'skillzversity-lms' ) ); ?>';
									b.classList.toggle('button-primary', !isActive);
								}
							});
							var select = document.querySelector('select[data-setting="cert_template"]');
							if (select) { select.value = template; }
							if (window.SVSet && window.SVSet.refreshDirty) { window.SVSet.refreshDirty(); }
							toast(res.data.message);
						} else {
							btn.disabled = false;
							toast((res && res.data && res.data.message) ? res.data.message : '<?php echo esc_js( __( 'Could not switch template.', 'skillzversity-lms' ) ); ?>', true);
						}
					})
					.catch(function () { btn.disabled = false; });
			});
		})();
		</script>
		<?php
	}

	public static function ajax_use_template() {
		check_ajax_referer( SV_Settings::NONCE, 'nonce' );
		if ( ! current_user_can( SV_Settings::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Access denied.', 'skillzversity-lms' ) ), 403 );
		}
		$template = isset( $_POST['template'] ) ? sanitize_key( wp_unslash( $_POST['template'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above.
		if ( ! isset( self::templates()[ $template ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown template.', 'skillzversity-lms' ) ), 400 );
		}
		$old = SV_Settings::all();
		$new = $old;
		$new['cert_template'] = $template;
		SV_Settings::store( $new, $old );
		wp_send_json_success( array(
			'message'  => sprintf( __( '%s is now the certificate template.', 'skillzversity-lms' ), self::templates()[ $template ]['label'] ),
			'template' => $template,
		) );
	}

	/** Standalone preview document (iframe + new-tab). */
	public static function ajax_preview() {
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), SV_Settings::NONCE ) || ! current_user_can( SV_Settings::CAP ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ), '', array( 'response' => 403 ) );
		}
		$template = isset( $_GET['template'] ) ? sanitize_key( wp_unslash( $_GET['template'] ) ) : 'classic'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( self::templates()[ $template ] ) ) {
			$template = 'classic';
		}
		nocache_headers();
		header( 'Content-Type: text/html; charset=UTF-8' );
		$sample = array(
			'student'    => __( 'Alex Morgan', 'skillzversity-lms' ),
			'course'     => __( 'Data Analytics Foundations', 'skillzversity-lms' ),
			'issued'     => date_i18n( get_option( 'date_format' ) ),
			'code'       => 'SV-SAMPLE',
			'verify_url' => self::verification_url( 'SV-SAMPLE' ),
			'sample'     => true,
		);
		?>
		<!DOCTYPE html>
		<html <?php language_attributes(); ?>>
		<head>
			<meta charset="<?php bloginfo( 'charset' ); ?>">
			<meta name="viewport" content="width=device-width, initial-scale=1">
			<title><?php echo esc_html( sprintf( __( '%s certificate preview', 'skillzversity-lms' ), self::templates()[ $template ]['label'] ) ); ?></title>
			<style>body{margin:0;background:#f4f1e8;display:flex;align-items:center;justify-content:center;min-height:100vh;padding:24px;box-sizing:border-box}.sv-cert-doc{width:960px;max-width:100%}</style>
		</head>
		<body>
			<?php echo self::render_certificate_html( $sample, $template ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- renderer escapes internally. ?>
		</body>
		</html>
		<?php
		exit;
	}

	// ---------------------------------------------------------------------
	// Certificate document (web)
	// ---------------------------------------------------------------------

	/**
	 * Certificate card HTML.
	 *
	 * @param array $data student, course, issued (formatted), code, verify_url, sample?
	 */
	public static function render_certificate_html( $data, $template = null ) {
		$template = $template && isset( self::templates()[ $template ] ) ? $template : self::current_template();
		$brand    = self::brand();
		$show_logo = class_exists( 'SV_Settings' ) ? SV_Settings::bool( 'cert_show_logo', true ) : (bool) get_option( 'sv_p2_cert_show_logo', 1 );
		$logo      = $show_logo ? self::logo_url( 'modern' === $template ? 'dark' : 'light' ) : '';
		$sig_id    = class_exists( 'SV_Settings' ) ? (int) SV_Settings::get( 'cert_signature', 0 ) : 0;
		$sig_url   = $sig_id ? wp_get_attachment_image_url( $sig_id, 'medium' ) : '';
		$sig_name  = class_exists( 'SV_Settings' ) ? trim( (string) SV_Settings::get( 'cert_signature_name', '' ) ) : (string) get_option( 'sv_p2_cert_signatory_name', '' );
		$sig_title = class_exists( 'SV_Settings' ) ? trim( (string) SV_Settings::get( 'cert_signature_title', '' ) ) : (string) get_option( 'sv_p2_cert_signatory_title', '' );
		if ( '' === $sig_name ) {
			$sig_name = $brand;
		}
		$show_qr = class_exists( 'SV_Settings' ) ? SV_Settings::bool( 'cert_qr', true ) : true;
		$qr_svg  = ( $show_qr && class_exists( 'SV_QR' ) && ! empty( $data['verify_url'] ) ) ? SV_QR::svg( $data['verify_url'], 92 ) : '';

		ob_start();
		?>
		<div class="sv-cert-doc sv-cert-tpl--<?php echo esc_attr( $template ); ?>" data-template="<?php echo esc_attr( $template ); ?>">
			<style><?php echo self::certificate_css(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static CSS. ?></style>
			<?php if ( 'modern' === $template ) : ?>
				<div class="sv-cert-band">
					<?php if ( $logo ) : ?><img class="sv-cert-logo" src="<?php echo esc_url( $logo ); ?>" alt="<?php echo esc_attr( $brand ); ?>"><?php else : ?><p class="sv-cert-brand"><?php echo esc_html( $brand ); ?></p><?php endif; ?>
					<p class="sv-cert-label"><?php esc_html_e( 'Certificate of Completion', 'skillzversity-lms' ); ?></p>
				</div>
			<?php else : ?>
				<?php if ( $logo ) : ?><img class="sv-cert-logo" src="<?php echo esc_url( $logo ); ?>" alt="<?php echo esc_attr( $brand ); ?>"><?php else : ?><p class="sv-cert-brand"><?php echo esc_html( $brand ); ?></p><?php endif; ?>
				<p class="sv-cert-label"><?php esc_html_e( 'Certificate of Completion', 'skillzversity-lms' ); ?></p>
				<div class="sv-cert-rule" aria-hidden="true"></div>
			<?php endif; ?>
			<p class="sv-cert-presented"><?php esc_html_e( 'This certifies that', 'skillzversity-lms' ); ?></p>
			<p class="sv-cert-name"><?php echo esc_html( $data['student'] ); ?></p>
			<p class="sv-cert-presented"><?php esc_html_e( 'has successfully completed', 'skillzversity-lms' ); ?></p>
			<p class="sv-cert-course"><?php echo esc_html( $data['course'] ); ?></p>
			<?php if ( 'elegant' === $template ) : ?>
				<div class="sv-cert-seal" aria-hidden="true"><span><?php echo esc_html( mb_substr( $brand, 0, 1 ) ); ?></span></div>
			<?php endif; ?>
			<p class="sv-cert-meta">
				<?php echo esc_html( sprintf( __( 'Issued %s', 'skillzversity-lms' ), $data['issued'] ) ); ?> · <?php echo esc_html( $data['code'] ); ?>
			</p>
			<div class="sv-cert-foot">
				<div class="sv-cert-sign sv-cert-sign--date">
					<p class="sv-cert-sign-value"><?php echo esc_html( $data['issued'] ); ?></p>
					<p class="sv-cert-sign-label"><?php esc_html_e( 'Date issued', 'skillzversity-lms' ); ?></p>
				</div>
				<?php if ( $qr_svg ) : ?>
					<div class="sv-cert-qr">
						<?php echo $qr_svg; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- generated SVG with escaped attributes. ?>
						<p><?php esc_html_e( 'Scan to verify', 'skillzversity-lms' ); ?></p>
					</div>
				<?php endif; ?>
				<div class="sv-cert-sign sv-cert-sign--sig">
					<?php if ( $sig_url ) : ?><img class="sv-cert-sig-img" src="<?php echo esc_url( $sig_url ); ?>" alt=""><?php endif; ?>
					<p class="sv-cert-sign-value"><?php echo esc_html( $sig_name ); ?></p>
					<?php if ( '' !== $sig_title ) : ?><p class="sv-cert-sign-label"><?php echo esc_html( $sig_title ); ?></p><?php endif; ?>
				</div>
			</div>
			<?php if ( ! empty( $data['verify_url'] ) ) : ?>
				<p class="sv-cert-verify-link"><?php esc_html_e( 'Verify this certificate at', 'skillzversity-lms' ); ?> <a href="<?php echo esc_url( $data['verify_url'] ); ?>"><?php echo esc_html( $data['verify_url'] ); ?></a></p>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	private static function certificate_css() {
		return '
.sv-cert-doc{background:#fff;color:#1e293b;text-align:center;padding:44px 48px 34px;box-sizing:border-box;font-family:Arial,Helvetica,sans-serif;position:relative}
.sv-cert-doc *{box-sizing:border-box}
.sv-cert-logo{height:56px;width:auto;max-width:280px;object-fit:contain}
.sv-cert-brand{font-size:15px;font-weight:800;letter-spacing:.18em;text-transform:uppercase;color:#b45309;margin:0}
.sv-cert-label{font-size:30px;font-weight:800;color:#123a5f;margin:14px 0 6px;letter-spacing:.02em}
.sv-cert-rule{width:180px;height:3px;background:#f59e0b;margin:10px auto 4px;border-radius:2px}
.sv-cert-presented{color:#64748b;font-size:15px;margin:14px 0 2px}
.sv-cert-name{font-size:34px;font-weight:800;margin:6px 0;color:#0f172a}
.sv-cert-course{font-size:22px;font-weight:700;color:#123a5f;margin:6px 0}
.sv-cert-meta{color:#64748b;font-size:13px;margin:16px 0 4px}
.sv-cert-foot{display:flex;align-items:flex-end;justify-content:space-between;gap:24px;margin-top:26px;text-align:left}
.sv-cert-sign{min-width:180px}
.sv-cert-sign--sig{text-align:right}
.sv-cert-sign-value{border-top:1px solid #94a3b8;padding-top:8px;margin:0;font-weight:700;font-size:14px;color:#0f172a}
.sv-cert-sign-label{margin:2px 0 0;color:#64748b;font-size:12px}
.sv-cert-sig-img{height:44px;width:auto;max-width:190px;object-fit:contain;display:block;margin-left:auto}
.sv-cert-qr{text-align:center}
.sv-cert-qr p{margin:4px 0 0;color:#64748b;font-size:11px}
.sv-cert-verify-link{color:#64748b;font-size:12px;margin:18px 0 0;word-break:break-all}
.sv-cert-verify-link a{color:#123a5f}
/* Classic */
.sv-cert-tpl--classic{border:3px solid #123a5f;outline:1px solid #f59e0b;outline-offset:-14px;box-shadow:0 10px 30px rgba(15,23,42,.12)}
/* Modern */
.sv-cert-tpl--modern{border:1px solid #e2e8f0;padding:0 48px 34px;overflow:hidden;box-shadow:0 10px 30px rgba(15,23,42,.12)}
.sv-cert-tpl--modern .sv-cert-band{margin:0 -48px 8px;padding:30px 48px 24px;background:linear-gradient(120deg,#0a1f44 0%,#123a5f 55%,#0b3dff 130%);border-bottom:4px solid #ff7a00}
.sv-cert-tpl--modern .sv-cert-label{color:#fff;text-transform:uppercase;letter-spacing:.06em}
.sv-cert-tpl--modern .sv-cert-brand{color:#ffb066}
.sv-cert-tpl--modern .sv-cert-name{font-family:"Segoe UI",Arial,Helvetica,sans-serif;letter-spacing:-.01em}
.sv-cert-tpl--modern .sv-cert-course{color:#ff7a00}
/* Minimal */
.sv-cert-tpl--minimal{border:1px solid #e5e7eb;padding:64px 56px 44px}
.sv-cert-tpl--minimal .sv-cert-label{font-weight:600;font-size:22px;letter-spacing:.22em;text-transform:uppercase;color:#374151}
.sv-cert-tpl--minimal .sv-cert-rule{background:#e5e7eb;height:1px;width:120px}
.sv-cert-tpl--minimal .sv-cert-name{font-weight:600;font-size:30px}
.sv-cert-tpl--minimal .sv-cert-course{color:#374151;font-weight:600}
.sv-cert-tpl--minimal .sv-cert-presented{letter-spacing:.04em}
.sv-cert-tpl--minimal .sv-cert-sign-value{border-top-color:#e5e7eb}
/* Elegant */
.sv-cert-tpl--elegant{font-family:Georgia,"Times New Roman",serif;border:3px double #b45309;outline:1px solid #d97706;outline-offset:-12px;padding:52px 56px 38px;box-shadow:0 10px 30px rgba(120,53,15,.12)}
.sv-cert-tpl--elegant .sv-cert-label{color:#92400e;font-weight:700}
.sv-cert-tpl--elegant .sv-cert-rule{background:#d97706}
.sv-cert-tpl--elegant .sv-cert-presented{font-style:italic}
.sv-cert-tpl--elegant .sv-cert-name{color:#451a03}
.sv-cert-tpl--elegant .sv-cert-course{color:#92400e;font-style:italic}
.sv-cert-seal{width:84px;height:84px;margin:18px auto 2px;border:2px solid #d97706;border-radius:50%;display:flex;align-items:center;justify-content:center;box-shadow:inset 0 0 0 5px #fff,inset 0 0 0 7px #f59e0b;color:#92400e;font-size:30px;font-weight:700;background:#fffbeb}
@media print{.sv-cert-doc{box-shadow:none!important}}
';
	}

	// ---------------------------------------------------------------------
	// Public verification (page + shortcodes)
	// ---------------------------------------------------------------------

	public static function shortcode_verify( $atts ) {
		$atts = shortcode_atts( array( 'code' => '' ), $atts, 'sv_certificate_verify' );
		$code = sanitize_text_field( $atts['code'] ?: (string) get_query_var( 'sv_cert_code' ) );
		return self::render_certificate( $code );
	}

	/** Verification form + result / certificate display. */
	public static function render_certificate( $code = '' ) {
		wp_enqueue_style( 'sv-lms' );
		wp_enqueue_script( 'sv-lms' );

		if ( ! self::verification_enabled() ) {
			return '<div class="sv-lms sv-certificate-wrap"><p class="sv-notice sv-notice--error">'
				. esc_html__( 'Certificate verification is currently disabled.', 'skillzversity-lms' )
				. '</p></div>';
		}

		$lookup = sanitize_text_field( (string) $code );
		if ( isset( $_GET['code'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$lookup = sanitize_text_field( wp_unslash( $_GET['code'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		} elseif ( isset( $_GET['cert'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$lookup = sanitize_text_field( wp_unslash( $_GET['cert'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}

		$verify_page = class_exists( 'SV_Settings' ) ? (int) SV_Settings::get( 'cert_verification_page', 0 ) : 0;
		$form_action = $verify_page ? get_permalink( $verify_page ) : '';

		ob_start();
		?>
		<div class="sv-lms sv-certificate-wrap">
			<form class="sv-cert-verify" method="get" action="<?php echo esc_url( $form_action ); ?>">
				<label class="sv-field"><span><?php esc_html_e( 'Verify a certificate', 'skillzversity-lms' ); ?></span>
					<input type="text" name="code" value="<?php echo esc_attr( $lookup ); ?>" placeholder="SV-XXXXXX">
				</label>
				<button type="submit" class="sv-btn sv-btn--primary"><?php esc_html_e( 'Verify', 'skillzversity-lms' ); ?></button>
			</form>
			<?php
			if ( '' !== $lookup ) :
				$cert = class_exists( 'SV_Certificates' ) ? SV_Certificates::get_by_code( $lookup ) : null;
				if ( ! $cert ) :
					?>
					<p class="sv-notice sv-notice--error"><?php esc_html_e( 'No certificate found with that code.', 'skillzversity-lms' ); ?></p>
					<?php
				else :
					$user   = get_userdata( $cert->user_id );
					$course = get_post( $cert->course_id );
					$tpl    = class_exists( 'SV_Certificates' ) ? SV_Certificates::template_for( $cert->cert_code ) : self::current_template();
					echo self::render_certificate_html( array( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- renderer escapes internally.
						'student'    => $user ? $user->display_name : '',
						'course'     => $course ? $course->post_title : '',
						'issued'     => date_i18n( get_option( 'date_format' ), strtotime( $cert->issued_at ) ),
						'code'       => $cert->cert_code,
						'verify_url' => self::verification_url( $cert->cert_code ),
					), $tpl );
					?>
					<p class="sv-certificate__valid" style="text-align:center">✓ <?php esc_html_e( 'Verified certificate', 'skillzversity-lms' ); ?></p>
					<p style="text-align:center">
						<?php if ( class_exists( 'SV_P2_PDF' ) ) : ?>
							<a class="sv-btn sv-btn--primary" href="<?php echo esc_url( SV_P2_PDF::pdf_url( $cert->cert_code ) ); ?>"><?php esc_html_e( 'Download PDF certificate', 'skillzversity-lms' ); ?></a>
						<?php endif; ?>
						<button class="sv-btn sv-btn--ghost" onclick="window.print()"><?php esc_html_e( 'Print / save as PDF', 'skillzversity-lms' ); ?></button>
					</p>
					<?php
				endif;
			endif;
			?>
		</div>
		<?php
		return ob_get_clean();
	}
}
