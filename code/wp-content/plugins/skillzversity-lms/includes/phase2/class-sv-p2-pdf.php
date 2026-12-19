<?php
/**
 * Phase 2 (Workstream C): PDF certificates.
 *
 * Pure-PHP minimal PDF writer (no external libraries): A4 landscape,
 * four template variants (classic / modern / minimal / elegant)
 * matching the web certificate designs, embedded PNG logo + signature
 * image (via GD when available, else text wordmarks), a QR code
 * linking to the verification page, and a clickable verify URL.
 *
 * Endpoint: ?sv_cert_pdf=<serial> — public, consistent with the public
 * certificate verification page (serials are unguessable). A "Download
 * PDF" button is added to the certificate page footer and exposed via
 * [sv_cert_pdf_button] / [sv_my_certificates] shortcodes.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_P2_PDF {

	private static $registered = false;

	public static function register() {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		add_action( 'template_redirect', array( __CLASS__, 'maybe_serve_pdf' ), 5 );
		add_action( 'wp_footer', array( __CLASS__, 'certificate_page_button' ), 20 );
		add_shortcode( 'sv_cert_pdf_button', array( __CLASS__, 'shortcode_button' ) );
		add_shortcode( 'sv_my_certificates', array( __CLASS__, 'shortcode_my_certificates' ) );
	}

	public static function pdf_url( $code ) {
		return add_query_arg( 'sv_cert_pdf', rawurlencode( $code ), home_url( '/' ) );
	}

	public static function maybe_serve_pdf() {
		if ( ! isset( $_GET['sv_cert_pdf'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$code = sanitize_text_field( wp_unslash( $_GET['sv_cert_pdf'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		header( 'X-Robots-Tag: noindex, nofollow' );
		if ( SV_Certificates::cert_rate_limited() ) {
			status_header( 429 );
			wp_die( esc_html__( 'Too many certificate attempts. Please try again later.', 'skillzversity-lms' ), '', array( 'response' => 429 ) );
		}
		$cert = SV_Certificates::get_by_code( $code );
		if ( ! $cert ) {
			SV_Certificates::cert_record_failure();
			status_header( 404 );
			wp_die( esc_html__( 'Certificate not found.', 'skillzversity-lms' ), '', array( 'response' => 404 ) );
		}
		$pdf = self::generate( $cert );
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="skillzversity-certificate-' . sanitize_file_name( $cert->cert_code ) . '.pdf"' );
		header( 'Content-Length: ' . strlen( $pdf ) );
		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF output.
		exit;
	}

	/** Download button on the public certificate page. */
	public static function certificate_page_button() {
		if ( ! get_query_var( 'sv_certificate_page' ) ) {
			return;
		}
		if ( class_exists( 'SV_Settings_Cert' ) ) {
			return; // The certificate template already renders its own buttons.
		}
		$code = sanitize_text_field( (string) get_query_var( 'sv_cert_code' ) );
		if ( isset( $_GET['cert'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$code = sanitize_text_field( wp_unslash( $_GET['cert'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		if ( '' === $code || ! SV_Certificates::get_by_code( $code ) ) {
			return;
		}
		?>
		<div class="sv-lms" style="text-align:center;margin:18px auto">
			<a class="sv-btn sv-btn--primary" href="<?php echo esc_url( self::pdf_url( $code ) ); ?>"><?php esc_html_e( 'Download PDF certificate', 'skillzversity-lms' ); ?></a>
		</div>
		<?php
	}

	public static function shortcode_button( $atts ) {
		$atts = shortcode_atts( array( 'code' => '' ), $atts, 'sv_cert_pdf_button' );
		$code = sanitize_text_field( $atts['code'] ?: (string) get_query_var( 'sv_cert_code' ) );
		if ( '' === $code || ! SV_Certificates::get_by_code( $code ) ) {
			return '';
		}
		return '<a class="sv-btn sv-btn--primary" href="' . esc_url( self::pdf_url( $code ) ) . '">' . esc_html__( 'Download PDF certificate', 'skillzversity-lms' ) . '</a>';
	}

	/** Student certificates list with PDF download buttons (for dashboards). */
	public static function shortcode_my_certificates( $atts ) {
		if ( ! is_user_logged_in() ) {
			return '<p>' . esc_html__( 'Please log in to see your certificates.', 'skillzversity-lms' ) . '</p>';
		}
		$certs = SV_Certificates::list_for_user( get_current_user_id() );
		if ( empty( $certs ) ) {
			return '<p>' . esc_html__( 'Complete a course to earn your first certificate.', 'skillzversity-lms' ) . '</p>';
		}
		ob_start();
		?>
		<ul class="sv-cert-list">
			<?php foreach ( $certs as $cert ) : ?>
				<li>
					🏆 <strong><?php echo esc_html( get_the_title( $cert->course_id ) ); ?></strong>
					<span class="sv-muted"><?php echo esc_html( $cert->cert_code ); ?> · <?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $cert->issued_at ) ) ); ?></span>
					<a class="sv-btn sv-btn--ghost sv-btn--sm" href="<?php echo esc_url( SV_Certificates::url( $cert->cert_code ) ); ?>"><?php esc_html_e( 'View', 'skillzversity-lms' ); ?></a>
					<a class="sv-btn sv-btn--primary sv-btn--sm" href="<?php echo esc_url( self::pdf_url( $cert->cert_code ) ); ?>"><?php esc_html_e( 'Download PDF', 'skillzversity-lms' ); ?></a>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php
		return ob_get_clean();
	}

	// ---------------------------------------------------------------------
	// PDF generation
	// ---------------------------------------------------------------------

	public static function generate( $cert ) {
		$user    = get_userdata( $cert->user_id );
		$course  = get_post( $cert->course_id );
		$brand   = class_exists( 'SV_Settings' ) && '' !== trim( (string) SV_Settings::get( 'cert_brand_name', '' ) )
			? (string) SV_Settings::get( 'cert_brand_name' )
			: get_option( 'sv_certificate_brand', 'Skillzversity' );
		$template = SV_Certificates::template_for( $cert->cert_code );
		if ( ! in_array( $template, array( 'classic', 'modern', 'minimal', 'elegant' ), true ) ) {
			$template = 'classic';
		}
		$signatory = class_exists( 'SV_Settings' ) ? trim( (string) SV_Settings::get( 'cert_signature_name', '' ) ) : (string) get_option( 'sv_p2_cert_signatory_name', '' );
		if ( '' === $signatory ) {
			$signatory = $brand;
		}
		$sign_title = class_exists( 'SV_Settings' ) ? trim( (string) SV_Settings::get( 'cert_signature_title', '' ) ) : (string) get_option( 'sv_p2_cert_signatory_title', '' );
		if ( '' === $sign_title ) {
			$sign_title = sprintf( __( 'Director, %s', 'skillzversity-lms' ), $brand );
		}
		$show_logo = class_exists( 'SV_Settings' ) ? SV_Settings::bool( 'cert_show_logo', true ) : (bool) get_option( 'sv_p2_cert_show_logo', 1 );
		$show_qr   = class_exists( 'SV_Settings' ) ? SV_Settings::bool( 'cert_qr', true ) : true;
		$issued    = date_i18n( get_option( 'date_format' ), strtotime( $cert->issued_at ) );
		$verify    = SV_Certificates::verification_url( $cert->cert_code );

		$writer = new SV_P2_PDF_Writer();
		if ( $show_logo ) {
			$logo = self::logo_image( 'modern' === $template ? 'dark' : 'light' );
			if ( $logo ) {
				$writer->set_image( 'logo', $logo );
			}
		}
		$sig_id = class_exists( 'SV_Settings' ) ? (int) SV_Settings::get( 'cert_signature', 0 ) : 0;
		if ( $sig_id ) {
			$sig_file = get_attached_file( $sig_id );
			if ( $sig_file && file_exists( $sig_file ) ) {
				$sig = self::image_planes( $sig_file, 360 );
				if ( $sig ) {
					$writer->set_image( 'signature', $sig );
				}
			}
		}
		$qr = null;
		if ( $show_qr ) {
			if ( ! class_exists( 'SV_QR' ) && file_exists( SV_LMS_DIR . 'includes/settings/class-sv-qr.php' ) ) {
				require_once SV_LMS_DIR . 'includes/settings/class-sv-qr.php';
			}
			if ( class_exists( 'SV_QR' ) ) {
				$qr = SV_QR::matrix( $verify );
			}
		}
		return $writer->build( array(
			'brand'       => $brand,
			'template'    => $template,
			'student'     => $user ? $user->display_name : '',
			'course'      => $course ? $course->post_title : '',
			'issued'      => $issued,
			'code'        => $cert->cert_code,
			'verify'      => $verify,
			'signatory'   => $signatory,
			'sign_title'  => $sign_title,
			'qr'          => $qr,
		) );
	}

	/** Theme logo lockup decoded for PDF embedding. */
	public static function logo_image( $variant = 'light' ) {
		$dir       = get_stylesheet_directory();
		$preferred = 'dark' === $variant ? '/assets/img/logo-lockup-dark.png' : '/assets/img/logo-lockup-light.png';
		$fallback  = 'dark' === $variant ? '/assets/img/logo-lockup-light.png' : '/assets/img/logo-lockup-dark.png';
		$path      = file_exists( $dir . $preferred ) ? $dir . $preferred : $dir . $fallback;
		if ( ! file_exists( $path ) ) {
			return null;
		}
		return self::image_planes( $path, 480 );
	}

	/**
	 * Decode an image (PNG/JPEG/GIF via GD) to raw RGB + alpha planes
	 * for PDF embedding. Returns null when GD or the file is unusable.
	 */
	public static function image_planes( $path, $dst_w = 480 ) {
		if ( ! extension_loaded( 'gd' ) || ! file_exists( $path ) ) {
			return null;
		}
		$info = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $info ) {
			return null;
		}
		$image = null;
		switch ( $info[2] ) {
			case IMAGETYPE_PNG:
				$image = @imagecreatefrompng( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				break;
			case IMAGETYPE_JPEG:
				$image = @imagecreatefromjpeg( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				break;
			case IMAGETYPE_GIF:
				$image = @imagecreatefromgif( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				break;
			case IMAGETYPE_WEBP:
				if ( function_exists( 'imagecreatefromwebp' ) ) {
					$image = @imagecreatefromwebp( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				}
				break;
		}
		if ( ! $image ) {
			return null;
		}
		$src_w  = imagesx( $image );
		$src_h  = imagesy( $image );
		$dst_w  = min( $dst_w, $src_w );
		$dst_h  = max( 1, (int) round( $src_h * $dst_w / $src_w ) );
		$canvas = imagecreatetruecolor( $dst_w, $dst_h );
		imagealphablending( $canvas, false );
		imagesavealpha( $canvas, true );
		imagecopyresampled( $canvas, $image, 0, 0, 0, 0, $dst_w, $dst_h, $src_w, $src_h );
		$rgb   = '';
		$alpha = '';
		for ( $y = 0; $y < $dst_h; $y++ ) {
			for ( $x = 0; $x < $dst_w; $x++ ) {
				$rgba   = imagecolorat( $canvas, $x, $y );
				$r      = ( $rgba >> 16 ) & 0xFF;
				$g      = ( $rgba >> 8 ) & 0xFF;
				$b      = $rgba & 0xFF;
				$a      = ( $rgba >> 24 ) & 0x7F; // GD alpha: 0 opaque, 127 transparent.
				$rgb   .= chr( $r ) . chr( $g ) . chr( $b );
				$alpha .= chr( 255 - (int) round( $a * 255 / 127 ) );
			}
		}
		imagedestroy( $image );
		imagedestroy( $canvas );
		return array( 'rgb' => $rgb, 'alpha' => $alpha, 'width' => $dst_w, 'height' => $dst_h );
	}
}

/**
 * Minimal PDF 1.4 writer for a one-page A4-landscape certificate.
 * Core fonts only (Helvetica + Times families), FlateDecode streams,
 * optional image XObjects with SMasks for transparency, QR modules
 * drawn as vector rectangles, one link annotation.
 */
class SV_P2_PDF_Writer {

	private $images = array(); // name => array(rgb, alpha, width, height)

	public function set_image( $name, $planes ) {
		$this->images[ $name ] = $planes;
	}

	/** Helvetica advance widths for ASCII 32–126 (units of 1/1000 em). */
	private static function widths_helvetica() {
		return array(
			278,278,278,278,278,278,278,278,278,278,278,278,278,278,278,278,
			556,556,556,556,556,556,556,556,556,556,
			278,278,584,584,584,556,1015,
			667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,
			278,278,278,469,556,333,
			556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,
			334,260,334,584,
		);
	}

	/** Times-Roman advance widths for ASCII 32–126 (units of 1/1000 em). */
	private static function widths_times() {
		return array(
			250,333,408,500,500,833,778,180,333,333,500,564,250,333,250,278,
			500,500,500,500,500,500,500,500,500,500,
			278,278,564,564,564,444,921,
			722,667,667,722,611,556,722,722,333,389,722,611,889,722,722,556,722,667,556,611,722,722,944,722,722,611,
			333,278,333,469,500,333,
			444,500,444,500,444,333,500,500,278,278,500,278,778,500,500,500,500,333,389,278,500,500,722,500,500,444,
			480,200,480,541,
		);
	}

	private static function text_width( $text, $size, $font = 'F1' ) {
		$widths = in_array( $font, array( 'F4', 'F5', 'F6' ), true ) ? self::widths_times() : self::widths_helvetica();
		$total  = 0;
		$len    = strlen( $text );
		for ( $i = 0; $i < $len; $i++ ) {
			$ord = ord( $text[ $i ] );
			$total += ( $ord >= 32 && $ord <= 126 ) ? $widths[ $ord - 32 ] : 556;
		}
		$factor = in_array( $font, array( 'F2', 'F5' ), true ) ? 1.03 : 1.0;
		return $total * $size / 1000 * $factor;
	}

	private static function esc( $text ) {
		$converted = @iconv( 'UTF-8', 'Windows-1252//TRANSLIT//IGNORE', (string) $text ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $converted ) {
			$converted = (string) $text;
		}
		return str_replace( array( '\\', '(', ')' ), array( '\\\\', '\\(', '\\)' ), $converted );
	}

	private static function text( $x, $y, $string, $size, $font, $color ) {
		return sprintf(
			"BT /%s %.1F Tf %.3F %.3F %.3F rg %.1F %.1F Td (%s) Tj ET\n",
			$font,
			$size,
			$color[0],
			$color[1],
			$color[2],
			$x,
			$y,
			self::esc( $string )
		);
	}

	private static function centered( $page_w, $y, $string, $size, $font, $color ) {
		$width = self::text_width( self::esc( $string ), $size, $font );
		return self::text( ( $page_w - $width ) / 2, $y, $string, $size, $font, $color );
	}

	/** Wrap text to a max width; returns lines. */
	private static function wrap( $string, $size, $max_width, $font, $max_lines = 2 ) {
		$words = preg_split( '/\s+/', trim( (string) $string ) );
		$lines = array();
		$line  = '';
		foreach ( $words as $word ) {
			$candidate = '' === $line ? $word : $line . ' ' . $word;
			if ( self::text_width( self::esc( $candidate ), $size, $font ) <= $max_width || '' === $line ) {
				$line = $candidate;
			} else {
				$lines[] = $line;
				$line    = $word;
				if ( count( $lines ) >= $max_lines ) {
					break;
				}
			}
		}
		if ( '' !== $line && count( $lines ) < $max_lines ) {
			$lines[] = $line;
		}
		return $lines ? $lines : array( (string) $string );
	}

	private static function rect_stroke( $x, $y, $w, $h, $color, $width ) {
		return sprintf( "%.3F %.3F %.3F RG %.1F w %.1F %.1F %.1F %.1F re S\n", $color[0], $color[1], $color[2], $width, $x, $y, $w, $h );
	}

	private static function rect_fill( $x, $y, $w, $h, $color ) {
		return sprintf( "%.3F %.3F %.3F rg %.1F %.1F %.1F %.1F re f\n", $color[0], $color[1], $color[2], $x, $y, $w, $h );
	}

	private static function line( $x1, $y, $x2, $color, $width ) {
		return sprintf( "%.3F %.3F %.3F RG %.1F w %.1F %.1F m %.1F %.1F l S\n", $color[0], $color[1], $color[2], $width, $x1, $y, $x2, $y );
	}

	private static function circle( $cx, $cy, $r, $color, $width ) {
		$k = 0.5523 * $r;
		return sprintf(
			"%.3F %.3F %.3F RG %.1F w %.1F %.1F m %.1F %.1F %.1F %.1F %.1F %.1F c %.1F %.1F %.1F %.1F %.1F %.1F c %.1F %.1F %.1F %.1F %.1F %.1F c %.1F %.1F %.1F %.1F %.1F %.1F c S\n",
			$color[0], $color[1], $color[2], $width,
			$cx + $r, $cy,
			$cx + $r, $cy + $k, $cx + $k, $cy + $r, $cx, $cy + $r,
			$cx - $k, $cy + $r, $cx - $r, $cy + $k, $cx - $r, $cy,
			$cx - $r, $cy - $k, $cx - $k, $cy - $r, $cx, $cy - $r,
			$cx + $k, $cy - $r, $cx + $r, $cy - $k, $cx + $r, $cy
		);
	}

	/** QR modules as filled rectangles with quiet zone. ($x,$y) = bottom-left. */
	private static function qr_draw( $matrix, $x, $y, $size ) {
		if ( ! $matrix ) {
			return '';
		}
		$n     = count( $matrix );
		$cell  = $size / ( $n + 8 );
		$out   = self::rect_fill( $x, $y, $size, $size, array( 1, 1, 1 ) );
		$out  .= "0 0 0 rg\n";
		foreach ( $matrix as $row_i => $row ) {
			$run_start = null;
			for ( $col = 0; $col <= $n; $col++ ) {
				$dark = $col < $n && ! empty( $row[ $col ] );
				if ( $dark && null === $run_start ) {
					$run_start = $col;
				} elseif ( ! $dark && null !== $run_start ) {
					$rx   = $x + ( $run_start + 4 ) * $cell;
					$ry   = $y + $size - ( $row_i + 5 ) * $cell;
					$out .= sprintf( "%.2F %.2F %.2F %.2F re f\n", $rx, $ry, ( $col - $run_start ) * $cell, $cell );
					$run_start = null;
				}
			}
		}
		return $out;
	}

	public function build( $data ) {
		$page_w   = 841.89;
		$page_h   = 595.28;
		$template = $data['template'] ?? 'classic';
		$navy     = array( 0.07, 0.23, 0.37 );
		$navy_deep = array( 0.04, 0.12, 0.27 );
		$gold     = array( 0.96, 0.62, 0.04 );
		$gold_dark = array( 0.71, 0.33, 0.04 );
		$orange   = array( 1.0, 0.48, 0.0 );
		$dark     = array( 0.12, 0.16, 0.22 );
		$grey     = array( 0.39, 0.45, 0.55 );
		$light_grey = array( 0.90, 0.91, 0.93 );
		$white    = array( 1, 1, 1 );

		// Fonts per template: F1 Helvetica, F2 Helvetica-Bold, F3 Helvetica-Oblique,
		// F4 Times-Roman, F5 Times-Bold, F6 Times-Italic.
		$serif = 'elegant' === $template;
		$f_reg = $serif ? 'F4' : 'F1';
		$f_bold = $serif ? 'F5' : 'F2';
		$f_ital = $serif ? 'F6' : 'F3';

		$content = '';
		$title_y = 438;

		if ( 'modern' === $template ) {
			// Gradient-approximated navy band + orange rule.
			$content .= self::rect_fill( 0, $page_h - 150, $page_w, 150, $navy_deep );
			$content .= self::rect_fill( 0, $page_h - 150, $page_w * 0.55, 150, $navy );
			$content .= self::rect_fill( 0, $page_h - 156, $page_w, 6, $orange );
			if ( isset( $this->images['logo'] ) ) {
				$logo   = $this->images['logo'];
				$logo_w = 170;
				$logo_h = $logo_w * $logo['height'] / $logo['width'];
				$content .= sprintf( "q %.1F 0 0 %.1F %.1F %.1F cm /ImLogo Do Q\n", $logo_w, $logo_h, ( $page_w - $logo_w ) / 2, $page_h - 30 - $logo_h );
			} else {
				$content .= self::centered( $page_w, $page_h - 62, strtoupper( $data['brand'] ), 16, 'F2', array( 1.0, 0.69, 0.4 ) );
			}
			$content .= self::centered( $page_w, $page_h - 118, 'CERTIFICATE OF COMPLETION', 24, 'F2', $white );
			$title_y = $page_h - 118;
		} elseif ( 'minimal' === $template ) {
			$content .= self::rect_stroke( 36, 36, $page_w - 72, $page_h - 72, $light_grey, 1 );
			if ( isset( $this->images['logo'] ) ) {
				$logo   = $this->images['logo'];
				$logo_w = 150;
				$logo_h = $logo_w * $logo['height'] / $logo['width'];
				$content .= sprintf( "q %.1F 0 0 %.1F %.1F %.1F cm /ImLogo Do Q\n", $logo_w, $logo_h, ( $page_w - $logo_w ) / 2, $page_h - 76 - $logo_h );
			} else {
				$content .= self::centered( $page_w, $page_h - 96, strtoupper( $data['brand'] ), 13, 'F2', $grey );
			}
			$content .= self::centered( $page_w, 430, 'C E R T I F I C A T E   O F   C O M P L E T I O N', 15, 'F1', $dark );
			$content .= self::line( $page_w / 2 - 60, 418, $page_w / 2 + 60, $light_grey, 1 );
			$title_y = 430;
		} elseif ( 'elegant' === $template ) {
			$content .= self::rect_stroke( 30, 30, $page_w - 60, $page_h - 60, $gold_dark, 2.4 );
			$content .= self::rect_stroke( 40, 40, $page_w - 80, $page_h - 80, $gold, 0.8 );
			$content .= self::rect_stroke( 46, 46, $page_w - 92, $page_h - 92, $gold_dark, 0.6 );
			if ( isset( $this->images['logo'] ) ) {
				$logo   = $this->images['logo'];
				$logo_w = 170;
				$logo_h = $logo_w * $logo['height'] / $logo['width'];
				$content .= sprintf( "q %.1F 0 0 %.1F %.1F %.1F cm /ImLogo Do Q\n", $logo_w, $logo_h, ( $page_w - $logo_w ) / 2, $page_h - 68 - $logo_h );
			} else {
				$content .= self::centered( $page_w, $page_h - 92, $data['brand'], 24, 'F5', $gold_dark );
			}
			$content .= self::centered( $page_w, 438, 'Certificate of Completion', 26, 'F5', $gold_dark );
			$content .= self::line( $page_w / 2 - 90, 426, $page_w / 2 + 90, $gold, 1.4 );
		} else { // classic
			$content .= self::rect_stroke( 36, 36, $page_w - 72, $page_h - 72, $navy, 2.2 );
			$content .= self::rect_stroke( 48, 48, $page_w - 96, $page_h - 96, $gold, 0.8 );
			if ( isset( $this->images['logo'] ) ) {
				$logo   = $this->images['logo'];
				$logo_w = 170;
				$logo_h = $logo_w * $logo['height'] / $logo['width'];
				$content .= sprintf( "q %.1F 0 0 %.1F %.1F %.1F cm /ImLogo Do Q\n", $logo_w, $logo_h, ( $page_w - $logo_w ) / 2, $page_h - 68 - $logo_h );
			} else {
				$content .= self::centered( $page_w, $page_h - 92, $data['brand'], 26, 'F2', $navy );
			}
			$content .= self::centered( $page_w, 438, 'C E R T I F I C A T E   O F   C O M P L E T I O N', 21, 'F2', $navy );
			$content .= self::line( $page_w / 2 - 90, 426, $page_w / 2 + 90, $gold, 1.4 );
		}

		$body_top = 'modern' === $template ? 392 : ( 'minimal' === $template ? 384 : 402 );
		$content .= self::centered( $page_w, $body_top, __( 'This certifies that', 'skillzversity-lms' ), 13, $f_ital, $grey );
		$student = $data['student'];
		$size    = 30;
		while ( $size > 16 && self::text_width( self::esc( $student ), $size, $f_bold ) > $page_w - 220 ) {
			$size -= 2;
		}
		$content .= self::centered( $page_w, $body_top - 36, $student, $size, $f_bold, $dark );
		$content .= self::centered( $page_w, $body_top - 66, __( 'has successfully completed', 'skillzversity-lms' ), 13, $f_ital, $grey );

		$course_color = 'modern' === $template ? $orange : ( 'elegant' === $template ? $gold_dark : ( 'minimal' === $template ? $dark : $navy ) );
		$course_lines = self::wrap( $data['course'], 19, $page_w - 240, $f_bold, 2 );
		$y = $body_top - 94;
		foreach ( $course_lines as $line ) {
			$content .= self::centered( $page_w, $y, $line, 19, $f_bold, $course_color );
			$y -= 24;
		}

		$meta_y = $y - 12;
		if ( 'elegant' === $template ) {
			// Centred seal under the course title.
			$seal_cy = $meta_y - 28;
			$content .= self::circle( $page_w / 2, $seal_cy, 30, $gold, 1.6 );
			$content .= self::circle( $page_w / 2, $seal_cy, 24, $gold_dark, 0.8 );
			$initial = mb_substr( $data['brand'], 0, 1 );
			$content .= self::centered( $page_w, $seal_cy - 8, $initial, 22, 'F5', $gold_dark );
			$meta_y = $seal_cy - 48;
		}

		$meta = sprintf( __( 'Issued %1$s  ·  Certificate No. %2$s', 'skillzversity-lms' ), $data['issued'], $data['code'] );
		$content .= self::centered( $page_w, $meta_y, $meta, 11.5, $f_reg, $grey );
		$verify_label = sprintf( __( 'Verify this certificate at %s', 'skillzversity-lms' ), $data['verify'] );
		$content .= self::centered( $page_w, $meta_y - 20, $verify_label, 10, $f_reg, $navy );
		$verify_y = $meta_y - 20;

		// Signature blocks + QR.
		$left_x  = 110;
		$right_x = $page_w - 110 - 200;
		$sig_y   = 128;
		$content .= self::line( $left_x, $sig_y, $left_x + 200, $grey, 0.8 );
		$content .= self::line( $right_x, $sig_y, $right_x + 200, $grey, 0.8 );
		$content .= self::text( $left_x, $sig_y - 16, $data['issued'], 11, $f_reg, $dark );
		$content .= self::text( $left_x, $sig_y - 32, __( 'Date issued', 'skillzversity-lms' ), 9, $f_reg, $grey );
		if ( isset( $this->images['signature'] ) ) {
			$sig   = $this->images['signature'];
			$sig_w = min( 170, 44 * $sig['width'] / max( 1, $sig['height'] ) );
			$sig_h = $sig_w * $sig['height'] / $sig['width'];
			$content .= sprintf( "q %.1F 0 0 %.1F %.1F %.1F cm /ImSignature Do Q\n", $sig_w, $sig_h, $right_x + ( 200 - $sig_w ) / 2, $sig_y + 4 );
		}
		$content .= self::text( $right_x, $sig_y - 16, $data['signatory'], 11, $f_bold, $dark );
		$content .= self::text( $right_x, $sig_y - 32, $data['sign_title'], 9, $f_reg, $grey );

		if ( ! empty( $data['qr'] ) ) {
			$qr_size = 78;
			$qr_x    = $page_w / 2 - $qr_size / 2;
			$qr_y    = 92;
			$content .= self::qr_draw( $data['qr'], $qr_x, $qr_y, $qr_size );
			$content .= self::centered( $page_w, $qr_y - 12, __( 'Scan to verify', 'skillzversity-lms' ), 8, $f_reg, $grey );
		}

		$footer = $data['brand'] . '  ·  ' . home_url( '/' );
		$content .= self::centered( $page_w, 62, $footer, 8.5, $f_reg, $grey );

		// Objects: 1 Catalog, 2 Pages, 3 Page, then content/fonts/images/link.
		$objects = array();
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
		$objects[2] = '<< /Type /Pages /Kids [3 0 R] /Count 1 >>';

		$next       = 4;
		$content_id = $next++;
		$font_ids   = array();
		foreach ( array( 'F1', 'F2', 'F3', 'F4', 'F5', 'F6' ) as $f ) {
			$font_ids[ $f ] = $next++;
		}
		$image_ids = array(); // name => [image_id, smask_id, resource_name]
		foreach ( $this->images as $name => $planes ) {
			$image_ids[ $name ] = array( $next++, $next++, 'Im' . ucfirst( $name ) );
		}
		$link_id = $next++;

		$resources = '<< /Font <<';
		foreach ( $font_ids as $f => $id ) {
			$resources .= ' /' . $f . ' ' . $id . ' 0 R';
		}
		$resources .= ' >>';
		if ( $image_ids ) {
			$resources .= ' /XObject <<';
			foreach ( $image_ids as $ids ) {
				$resources .= ' /' . $ids[2] . ' ' . $ids[0] . ' 0 R';
			}
			$resources .= ' >>';
		}
		$resources .= ' >>';
		$objects[3] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . $page_w . ' ' . $page_h . '] /Contents ' . $content_id . ' 0 R /Resources ' . $resources . ' /Annots [' . $link_id . ' 0 R] >>';

		$compressed = gzcompress( $content, 9 );
		$objects[ $content_id ] = '<< /Length ' . strlen( $compressed ) . ' /Filter /FlateDecode >>' . "\nstream\n" . $compressed . "\nendstream";
		$objects[ $font_ids['F1'] ] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
		$objects[ $font_ids['F2'] ] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
		$objects[ $font_ids['F3'] ] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Oblique /Encoding /WinAnsiEncoding >>';
		$objects[ $font_ids['F4'] ] = '<< /Type /Font /Subtype /Type1 /BaseFont /Times-Roman /Encoding /WinAnsiEncoding >>';
		$objects[ $font_ids['F5'] ] = '<< /Type /Font /Subtype /Type1 /BaseFont /Times-Bold /Encoding /WinAnsiEncoding >>';
		$objects[ $font_ids['F6'] ] = '<< /Type /Font /Subtype /Type1 /BaseFont /Times-Italic /Encoding /WinAnsiEncoding >>';

		foreach ( $image_ids as $name => $ids ) {
			$planes  = $this->images[ $name ];
			$rgb_c   = gzcompress( $planes['rgb'], 9 );
			$alpha_c = gzcompress( $planes['alpha'], 9 );
			$objects[ $ids[0] ] = '<< /Type /XObject /Subtype /Image /Width ' . $planes['width'] . ' /Height ' . $planes['height']
				. ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /SMask ' . $ids[1] . ' 0 R /Filter /FlateDecode /Length ' . strlen( $rgb_c ) . ' >>'
				. "\nstream\n" . $rgb_c . "\nendstream";
			$objects[ $ids[1] ] = '<< /Type /XObject /Subtype /Image /Width ' . $planes['width'] . ' /Height ' . $planes['height']
				. ' /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode /Length ' . strlen( $alpha_c ) . ' >>'
				. "\nstream\n" . $alpha_c . "\nendstream";
		}

		$verify_w = self::text_width( self::esc( $verify_label ), 10, $f_reg );
		$lx = ( $page_w - $verify_w ) / 2;
		$objects[ $link_id ] = '<< /Type /Annot /Subtype /Link /Rect [' . sprintf( '%.1F %.1F %.1F %.1F', $lx, $verify_y - 4, $lx + $verify_w, $verify_y + 12 ) . '] /Border [0 0 0] /A << /S /URI /URI (' . self::esc( $data['verify'] ) . ') >> >>';

		// Assemble with xref.
		$pdf    = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets = array();
		ksort( $objects );
		foreach ( $objects as $id => $body ) {
			$offsets[ $id ] = strlen( $pdf );
			$pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
		}
		$xref_pos = strlen( $pdf );
		$count    = max( array_keys( $objects ) ) + 1;
		$pdf .= "xref\n0 {$count}\n";
		$pdf .= "0000000000 65535 f \n";
		for ( $i = 1; $i < $count; $i++ ) {
			$pdf .= sprintf( "%010d 00000 n \n", $offsets[ $i ] ?? 0 );
		}
		$pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xref_pos}\n%%EOF";
		return $pdf;
	}
}
