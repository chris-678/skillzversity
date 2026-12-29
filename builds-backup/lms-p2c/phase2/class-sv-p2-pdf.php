<?php
/**
 * Phase 2 (Workstream C): PDF certificates.
 *
 * Pure-PHP minimal PDF writer (no external libraries): A4 landscape,
 * double border, embedded PNG logo lockup (via GD when available, else a
 * text wordmark), student/course/date/serial and a clickable verify URL.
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
		$cert = SV_Certificates::get_by_code( $code );
		if ( ! $cert ) {
			status_header( 404 );
			wp_die( esc_html__( 'Certificate not found.', 'skillzversity-lms' ), '', array( 'response' => 404 ) );
		}
		$pdf = self::generate( $cert );
		nocache_headers();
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
		$brand   = get_option( 'sv_certificate_brand', 'Skillzversity' );
		$signatory = (string) get_option( 'sv_p2_cert_signatory_name', '' );
		if ( '' === $signatory ) {
			$signatory = $brand;
		}
		$sign_title = (string) get_option( 'sv_p2_cert_signatory_title', '' );
		if ( '' === $sign_title ) {
			$sign_title = sprintf( __( 'Director, %s', 'skillzversity-lms' ), $brand );
		}
		$show_logo = (bool) get_option( 'sv_p2_cert_show_logo', 1 );
		$issued    = date_i18n( get_option( 'date_format' ), strtotime( $cert->issued_at ) );
		$verify    = SV_Certificates::url( $cert->cert_code );

		$writer = new SV_P2_PDF_Writer();
		$logo   = $show_logo ? self::logo_image() : null;
		if ( $logo ) {
			$writer->set_logo( $logo['rgb'], $logo['alpha'], $logo['width'], $logo['height'] );
		}
		return $writer->build( array(
			'brand'       => $brand,
			'student'     => $user ? $user->display_name : '',
			'course'      => $course ? $course->post_title : '',
			'issued'      => $issued,
			'code'        => $cert->cert_code,
			'verify'      => $verify,
			'signatory'   => $signatory,
			'sign_title'  => $sign_title,
		) );
	}

	/**
	 * Decode the theme logo PNG to raw RGB + alpha planes for PDF embedding.
	 * Returns null when GD or the file is unavailable (text wordmark fallback).
	 */
	public static function logo_image() {
		if ( ! extension_loaded( 'gd' ) ) {
			return null;
		}
		// The certificate page is white: prefer the lockup variant with dark
		// text (the "light" lockup, as used by the web certificate), falling
		// back to the dark-background variant.
		$path = get_stylesheet_directory() . '/assets/img/logo-lockup-light.png';
		if ( ! file_exists( $path ) ) {
			$path = get_stylesheet_directory() . '/assets/img/logo-lockup-dark.png';
		}
		if ( ! file_exists( $path ) ) {
			return null;
		}
		$image = @imagecreatefrompng( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $image ) {
			return null;
		}
		$src_w = imagesx( $image );
		$src_h = imagesy( $image );
		$dst_w = 480;
		$dst_h = max( 1, (int) round( $src_h * $dst_w / $src_w ) );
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
 * Core fonts only (Helvetica family), FlateDecode streams, optional
 * image XObject with an SMask for PNG transparency, one link annotation.
 */
class SV_P2_PDF_Writer {

	private $logo = null; // array(rgb, alpha, width, height)

	public function set_logo( $rgb, $alpha, $width, $height ) {
		$this->logo = array( 'rgb' => $rgb, 'alpha' => $alpha, 'width' => $width, 'height' => $height );
	}

	/** Helvetica advance widths for ASCII 32–126 (units of 1/1000 em). */
	private static function widths() {
		return array(
			278,278,278,278,278,278,278,278,278,278,278,278,278,278,278,278, // 32-47 (space ! " # $ % & ' ( ) * + , - . /) — refined below for letters/digits.
			556,556,556,556,556,556,556,556,556,556, // 0-9
			278,278,584,584,584,556,1015, // : ; < = > ? @
			667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611, // A-Z
			278,278,278,469,556,333, // [ \ ] ^ _ `
			556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500, // a-z
			334,260,334,584, // { | } ~
		);
	}

	private static function text_width( $text, $size, $bold = false ) {
		$widths = self::widths();
		$total  = 0;
		$len    = strlen( $text );
		for ( $i = 0; $i < $len; $i++ ) {
			$ord = ord( $text[ $i ] );
			$total += ( $ord >= 32 && $ord <= 126 ) ? $widths[ $ord - 32 ] : 556;
		}
		return $total * $size / 1000 * ( $bold ? 1.03 : 1.0 );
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

	private static function centered( $page_w, $y, $string, $size, $font, $color, $bold = false ) {
		$width = self::text_width( self::esc( $string ), $size, $bold );
		return self::text( ( $page_w - $width ) / 2, $y, $string, $size, $font, $color );
	}

	/** Wrap text to a max width; returns lines. */
	private static function wrap( $string, $size, $max_width, $bold = false, $max_lines = 2 ) {
		$words = preg_split( '/\s+/', trim( (string) $string ) );
		$lines = array();
		$line  = '';
		foreach ( $words as $word ) {
			$candidate = '' === $line ? $word : $line . ' ' . $word;
			if ( self::text_width( self::esc( $candidate ), $size, $bold ) <= $max_width || '' === $line ) {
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

	public function build( $data ) {
		$page_w = 841.89;
		$page_h = 595.28;
		$navy   = array( 0.07, 0.23, 0.37 );
		$gold   = array( 0.96, 0.62, 0.04 );
		$dark   = array( 0.12, 0.16, 0.22 );
		$grey   = array( 0.39, 0.45, 0.55 );

		$content = '';
		// Borders.
		$content .= sprintf( "%.3F %.3F %.3F RG 2.2 w 36 36 %.1F %.1F re S\n", $navy[0], $navy[1], $navy[2], $page_w - 72, $page_h - 72 );
		$content .= sprintf( "%.3F %.3F %.3F RG 0.8 w 48 48 %.1F %.1F re S\n", $gold[0], $gold[1], $gold[2], $page_w - 96, $page_h - 96 );

		// Logo or wordmark.
		$logo_obj = 0;
		if ( $this->logo ) {
			$logo_w = 170;
			$logo_h = $logo_w * $this->logo['height'] / $this->logo['width'];
			$logo_x = ( $page_w - $logo_w ) / 2;
			$logo_y = $page_h - 68 - $logo_h;
			$content .= sprintf( "q %.1F 0 0 %.1F %.1F %.1F cm /Im1 Do Q\n", $logo_w, $logo_h, $logo_x, $logo_y );
			$logo_obj = 1;
		} else {
			$content .= self::centered( $page_w, $page_h - 92, $data['brand'], 26, 'F2', $navy, true );
		}

		$title = 'C E R T I F I C A T E   O F   C O M P L E T I O N';
		$content .= self::centered( $page_w, 438, $title, 21, 'F2', $navy, true );
		$content .= sprintf( "%.3F %.3F %.3F RG 1.4 w %.1F 426 m %.1F 426 l S\n", $gold[0], $gold[1], $gold[2], $page_w / 2 - 90, $page_w / 2 + 90 );

		$content .= self::centered( $page_w, 402, __( 'This certifies that', 'skillzversity-lms' ), 13, 'F3', $grey );
		$student = $data['student'];
		$size    = 30;
		while ( $size > 16 && self::text_width( self::esc( $student ), $size, true ) > $page_w - 220 ) {
			$size -= 2;
		}
		$content .= self::centered( $page_w, 366, $student, $size, 'F2', $dark, true );
		$content .= self::centered( $page_w, 336, __( 'has successfully completed', 'skillzversity-lms' ), 13, 'F3', $grey );

		$course_lines = self::wrap( $data['course'], 19, $page_w - 240, true, 2 );
		$y = 308;
		foreach ( $course_lines as $line ) {
			$content .= self::centered( $page_w, $y, $line, 19, 'F2', $navy, true );
			$y -= 24;
		}

		$meta = sprintf( __( 'Issued %1$s  ·  Certificate No. %2$s', 'skillzversity-lms' ), $data['issued'], $data['code'] );
		$content .= self::centered( $page_w, 248, $meta, 11.5, 'F1', $grey );
		$verify_label = sprintf( __( 'Verify this certificate at %s', 'skillzversity-lms' ), $data['verify'] );
		$content .= self::centered( $page_w, 228, $verify_label, 10, 'F1', $navy );

		// Signature blocks.
		$left_x  = 110;
		$right_x = $page_w - 110 - 200;
		$content .= sprintf( "%.3F %.3F %.3F RG 0.8 w %.1F 128 m %.1F 128 l S\n", $grey[0], $grey[1], $grey[2], $left_x, $left_x + 200 );
		$content .= sprintf( "%.3F %.3F %.3F RG 0.8 w %.1F 128 m %.1F 128 l S\n", $grey[0], $grey[1], $grey[2], $right_x, $right_x + 200 );
		$content .= self::text( $left_x, 112, $data['issued'], 11, 'F1', $dark );
		$content .= self::text( $left_x, 96, __( 'Date issued', 'skillzversity-lms' ), 9, 'F1', $grey );
		$content .= self::text( $right_x, 112, $data['signatory'], 11, 'F2', $dark );
		$content .= self::text( $right_x, 96, $data['sign_title'], 9, 'F1', $grey );

		$footer = $data['brand'] . '  ·  ' . home_url( '/' );
		$content .= self::centered( $page_w, 68, $footer, 8.5, 'F1', $grey );

		// Objects: 1 Catalog, 2 Pages, 3 Page, 4 Content, 5-7 Fonts,
		// 8 Image, 9 SMask, 10 Link annotation (numbers shift when no logo).
		$objects = array();
		$objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
		$objects[2] = '<< /Type /Pages /Kids [3 0 R] /Count 1 >>';

		$next = 4;
		$content_id = $next++;
		$font1 = $next++;
		$font2 = $next++;
		$font3 = $next++;
		$image_id = 0;
		$smask_id = 0;
		if ( $logo_obj ) {
			$image_id = $next++;
			$smask_id = $next++;
		}
		$link_id = $next++;

		$resources = '<< /Font << /F1 ' . $font1 . ' 0 R /F2 ' . $font2 . ' 0 R /F3 ' . $font3 . ' 0 R >>';
		if ( $image_id ) {
			$resources .= ' /XObject << /Im1 ' . $image_id . ' 0 R >>';
		}
		$resources .= ' >>';
		$objects[3] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . $page_w . ' ' . $page_h . '] /Contents ' . $content_id . ' 0 R /Resources ' . $resources . ' /Annots [' . $link_id . ' 0 R] >>';

		$compressed = gzcompress( $content, 9 );
		$objects[ $content_id ] = '<< /Length ' . strlen( $compressed ) . ' /Filter /FlateDecode >>' . "\nstream\n" . $compressed . "\nendstream";
		$objects[ $font1 ] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
		$objects[ $font2 ] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
		$objects[ $font3 ] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Oblique /Encoding /WinAnsiEncoding >>';

		if ( $image_id ) {
			$rgb_c   = gzcompress( $this->logo['rgb'], 9 );
			$alpha_c = gzcompress( $this->logo['alpha'], 9 );
			$objects[ $image_id ] = '<< /Type /XObject /Subtype /Image /Width ' . $this->logo['width'] . ' /Height ' . $this->logo['height']
				. ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /SMask ' . $smask_id . ' 0 R /Filter /FlateDecode /Length ' . strlen( $rgb_c ) . ' >>'
				. "\nstream\n" . $rgb_c . "\nendstream";
			$objects[ $smask_id ] = '<< /Type /XObject /Subtype /Image /Width ' . $this->logo['width'] . ' /Height ' . $this->logo['height']
				. ' /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode /Length ' . strlen( $alpha_c ) . ' >>'
				. "\nstream\n" . $alpha_c . "\nendstream";
		}

		$verify_w = self::text_width( self::esc( $verify_label ), 10 );
		$lx = ( $page_w - $verify_w ) / 2;
		$objects[ $link_id ] = '<< /Type /Annot /Subtype /Link /Rect [' . sprintf( '%.1F 222 %.1F 238', $lx, $lx + $verify_w ) . '] /Border [0 0 0] /A << /S /URI /URI (' . self::esc( $data['verify'] ) . ') >> >>';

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
