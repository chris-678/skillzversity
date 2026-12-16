<?php
/**
 * Skillzversity LMS — pure-PHP QR code generator (no libraries).
 *
 * Byte mode, error-correction level M, versions 1–10 chosen
 * automatically. Produces a module matrix (for PDF drawing) and an
 * inline SVG (for web certificates). Mask selection uses the standard
 * four penalty rules; format/version BCH bits are computed, so any
 * compliant scanner can decode the result.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_QR {

	/** ECC level M table: version => [ec_per_block, g1_blocks, g1_data_cw, g2_blocks, g2_data_cw]. */
	private static $ecc_m = array(
		1  => array( 10, 1, 16, 0, 0 ),
		2  => array( 16, 1, 28, 0, 0 ),
		3  => array( 26, 1, 44, 0, 0 ),
		4  => array( 18, 2, 32, 0, 0 ),
		5  => array( 24, 2, 43, 0, 0 ),
		6  => array( 16, 4, 27, 0, 0 ),
		7  => array( 18, 4, 31, 0, 0 ),
		8  => array( 22, 2, 38, 2, 39 ),
		9  => array( 22, 3, 36, 2, 37 ),
		10 => array( 26, 4, 43, 1, 44 ),
	);

	/** Alignment pattern centre coordinates per version. */
	private static $alignment = array(
		1  => array(),
		2  => array( 6, 18 ),
		3  => array( 6, 22 ),
		4  => array( 6, 26 ),
		5  => array( 6, 30 ),
		6  => array( 6, 34 ),
		7  => array( 6, 22, 38 ),
		8  => array( 6, 24, 42 ),
		9  => array( 6, 26, 46 ),
		10 => array( 6, 28, 50 ),
	);

	/** Remainder bits per version. */
	private static $remainder = array( 1 => 0, 2 => 7, 3 => 7, 4 => 7, 5 => 7, 6 => 7, 7 => 0, 8 => 0, 9 => 0, 10 => 0 );

	private static $gf_exp = null;
	private static $gf_log = null;

	// ---------------------------------------------------------------------
	// Public API
	// ---------------------------------------------------------------------

	/**
	 * Module matrix for $text: array of rows, each an array of booleans
	 * (true = dark module), without quiet zone. Null when too long.
	 */
	public static function matrix( $text ) {
		$text = (string) $text;
		$len  = strlen( $text );
		if ( 0 === $len ) {
			return null;
		}
		$version = self::choose_version( $len );
		if ( ! $version ) {
			return null;
		}
		$codewords = self::encode( $text, $version );
		return self::build_matrix( $codewords, $version );
	}

	/** Inline SVG for $text (with 4-module quiet zone), or '' on failure. */
	public static function svg( $text, $px = 120, $dark = '#111827', $light = '#ffffff' ) {
		$matrix = self::matrix( $text );
		if ( ! $matrix ) {
			return '';
		}
		$size  = count( $matrix );
		$total = $size + 8;
		$path  = '';
		foreach ( $matrix as $y => $row ) {
			$run_start = null;
			for ( $x = 0; $x <= $size; $x++ ) {
				$dark_module = $x < $size && ! empty( $row[ $x ] );
				if ( $dark_module && null === $run_start ) {
					$run_start = $x;
				} elseif ( ! $dark_module && null !== $run_start ) {
					$w     = $x - $run_start;
					$path .= 'M' . ( $run_start + 4 ) . ' ' . ( $y + 4 ) . 'h' . $w . 'v1h-' . $w . 'z';
					$run_start = null;
				}
			}
		}
		return '<svg xmlns="http://www.w3.org/2000/svg" width="' . (int) $px . '" height="' . (int) $px . '" viewBox="0 0 ' . $total . ' ' . $total . '" role="img" aria-label="' . esc_attr__( 'QR code', 'skillzversity-lms' ) . '">'
			. '<rect width="' . $total . '" height="' . $total . '" fill="' . esc_attr( $light ) . '"/>'
			. '<path d="' . $path . '" fill="' . esc_attr( $dark ) . '"/></svg>';
	}

	// ---------------------------------------------------------------------
	// Encoding
	// ---------------------------------------------------------------------

	private static function data_capacity( $version ) {
		list( , $g1b, $g1c, $g2b, $g2c ) = self::$ecc_m[ $version ];
		return $g1b * $g1c + $g2b * $g2c;
	}

	private static function choose_version( $len ) {
		for ( $v = 1; $v <= 10; $v++ ) {
			$count_bits = $v >= 10 ? 16 : 8;
			$needed     = 4 + $count_bits + $len * 8;
			if ( $needed <= self::data_capacity( $v ) * 8 ) {
				return $v;
			}
		}
		return 0;
	}

	/** Full interleaved codeword stream (data + ECC) for $text. */
	private static function encode( $text, $version ) {
		$capacity  = self::data_capacity( $version );
		$count_bits = $version >= 10 ? 16 : 8;

		// Bitstream: mode 0100, length, bytes, terminator, padding.
		$bits = '';
		$bits .= self::bits( 0b0100, 4 );
		$bits .= self::bits( strlen( $text ), $count_bits );
		$len = strlen( $text );
		for ( $i = 0; $i < $len; $i++ ) {
			$bits .= self::bits( ord( $text[ $i ] ), 8 );
		}
		$cap_bits = $capacity * 8;
		$bits .= str_repeat( '0', min( 4, $cap_bits - strlen( $bits ) ) );
		while ( strlen( $bits ) % 8 !== 0 ) {
			$bits .= '0';
		}
		$pad = array( 0xEC, 0x11 );
		$p   = 0;
		while ( strlen( $bits ) < $cap_bits ) {
			$bits .= self::bits( $pad[ $p % 2 ], 8 );
			$p++;
		}
		$data = array();
		for ( $i = 0; $i < $cap_bits; $i += 8 ) {
			$data[] = bindec( substr( $bits, $i, 8 ) );
		}

		// Split into blocks, ECC each, interleave.
		list( $ec_len, $g1b, $g1c, $g2b, $g2c ) = self::$ecc_m[ $version ];
		$blocks = array();
		$offset = 0;
		for ( $i = 0; $i < $g1b; $i++ ) {
			$blocks[] = array_slice( $data, $offset, $g1c );
			$offset  += $g1c;
		}
		for ( $i = 0; $i < $g2b; $i++ ) {
			$blocks[] = array_slice( $data, $offset, $g2c );
			$offset  += $g2c;
		}
		$ecc_blocks = array();
		foreach ( $blocks as $block ) {
			$ecc_blocks[] = self::rs_encode( $block, $ec_len );
		}
		$out = array();
		$max = max( $g1c, $g2c );
		for ( $i = 0; $i < $max; $i++ ) {
			foreach ( $blocks as $block ) {
				if ( isset( $block[ $i ] ) ) {
					$out[] = $block[ $i ];
				}
			}
		}
		for ( $i = 0; $i < $ec_len; $i++ ) {
			foreach ( $ecc_blocks as $block ) {
				$out[] = $block[ $i ];
			}
		}
		return $out;
	}

	private static function bits( $value, $width ) {
		return str_pad( decbin( (int) $value ), $width, '0', STR_PAD_LEFT );
	}

	// ---------------------------------------------------------------------
	// Reed–Solomon over GF(256)
	// ---------------------------------------------------------------------

	private static function gf_init() {
		if ( null !== self::$gf_exp ) {
			return;
		}
		self::$gf_exp = array_fill( 0, 512, 0 );
		self::$gf_log = array_fill( 0, 256, 0 );
		$x = 1;
		for ( $i = 0; $i < 255; $i++ ) {
			self::$gf_exp[ $i ] = $x;
			self::$gf_log[ $x ] = $i;
			$x <<= 1;
			if ( $x & 0x100 ) {
				$x ^= 0x11D;
			}
		}
		for ( $i = 255; $i < 512; $i++ ) {
			self::$gf_exp[ $i ] = self::$gf_exp[ $i - 255 ];
		}
	}

	private static function gf_mul( $a, $b ) {
		if ( 0 === $a || 0 === $b ) {
			return 0;
		}
		return self::$gf_exp[ self::$gf_log[ $a ] + self::$gf_log[ $b ] ];
	}

	private static function rs_generator( $degree ) {
		self::gf_init();
		$poly = array( 1 );
		for ( $i = 0; $i < $degree; $i++ ) {
			$next = array_fill( 0, count( $poly ) + 1, 0 );
			foreach ( $poly as $j => $coef ) {
				$next[ $j ]     ^= self::gf_mul( $coef, self::$gf_exp[ $i ] );
				$next[ $j + 1 ] ^= $coef;
			}
			$poly = $next;
		}
		return $poly; // Highest degree first, leading coefficient last (=1).
	}

	private static function rs_encode( $data, $ec_len ) {
		self::gf_init();
		$gen = self::rs_generator( $ec_len );
		$rem = array_fill( 0, $ec_len, 0 );
		foreach ( $data as $byte ) {
			$factor = $byte ^ $rem[0];
			array_shift( $rem );
			$rem[] = 0;
			if ( 0 !== $factor ) {
				// gen is degree-first with trailing 1; apply coefficients
				// for x^(ec_len-1) .. x^0.
				for ( $i = 0; $i < $ec_len; $i++ ) {
					$rem[ $i ] ^= self::gf_mul( $gen[ $ec_len - 1 - $i ], $factor );
				}
			}
		}
		return $rem;
	}

	// ---------------------------------------------------------------------
	// Matrix construction
	// ---------------------------------------------------------------------

	private static function build_matrix( $codewords, $version ) {
		$size = 17 + 4 * $version;
		$mod  = array_fill( 0, $size, array_fill( 0, $size, null ) ); // [y][x]
		$func = array_fill( 0, $size, array_fill( 0, $size, false ) );

		$set = static function ( $x, $y, $dark ) use ( &$mod, &$func, $size ) {
			if ( $x >= 0 && $x < $size && $y >= 0 && $y < $size ) {
				$mod[ $y ][ $x ]  = (bool) $dark;
				$func[ $y ][ $x ] = true;
			}
		};

		// Timing patterns.
		for ( $i = 0; $i < $size; $i++ ) {
			$set( $i, 6, $i % 2 === 0 );
			$set( 6, $i, $i % 2 === 0 );
		}

		// Finder patterns with separators.
		$finder = static function ( $fx, $fy ) use ( $set ) {
			for ( $dy = -1; $dy <= 7; $dy++ ) {
				for ( $dx = -1; $dx <= 7; $dx++ ) {
					$dist = max( abs( $dx - 3 ), abs( $dy - 3 ) );
					$set( $fx + $dx, $fy + $dy, $dist !== 2 && $dist !== 4 );
				}
			}
		};
		$finder( 0, 0 );
		$finder( $size - 7, 0 );
		$finder( 0, $size - 7 );

		// Alignment patterns.
		$centers = self::$alignment[ $version ];
		$last    = count( $centers ) - 1;
		foreach ( $centers as $iy => $cy ) {
			foreach ( $centers as $ix => $cx ) {
				$corner = ( 0 === $ix && 0 === $iy ) || ( 0 === $ix && $last === $iy ) || ( $last === $ix && 0 === $iy );
				if ( $corner ) {
					continue;
				}
				for ( $dy = -2; $dy <= 2; $dy++ ) {
					for ( $dx = -2; $dx <= 2; $dx++ ) {
						$set( $cx + $dx, $cy + $dy, max( abs( $dx ), abs( $dy ) ) !== 1 );
					}
				}
			}
		}

		// Reserve format-info areas (values filled after mask choice).
		for ( $i = 0; $i < 9; $i++ ) {
			if ( ! $func[8][ $i ] ) {
				$set( $i, 8, false );
			}
			if ( ! $func[ $i ][8] ) {
				$set( 8, $i, false );
			}
		}
		for ( $i = 0; $i < 8; $i++ ) {
			$set( $size - 1 - $i, 8, false );
			$set( 8, $size - 1 - $i, false );
		}
		$set( 8, $size - 8, true ); // Dark module.

		// Version information (versions >= 7).
		if ( $version >= 7 ) {
			$rem = $version;
			for ( $i = 0; $i < 12; $i++ ) {
				$rem = ( $rem << 1 ) ^ ( ( ( $rem >> 11 ) & 1 ) * 0x1F25 );
			}
			$bits = ( $version << 12 ) | $rem;
			for ( $i = 0; $i < 18; $i++ ) {
				$dark = ( ( $bits >> $i ) & 1 ) === 1;
				$set( $size - 11 + ( $i % 3 ), intdiv( $i, 3 ), $dark );
				$set( intdiv( $i, 3 ), $size - 11 + ( $i % 3 ), $dark );
			}
		}

		// Data bits (MSB first) + remainder bits.
		$stream = '';
		foreach ( $codewords as $cw ) {
			$stream .= self::bits( $cw, 8 );
		}
		$stream .= str_repeat( '0', self::$remainder[ $version ] );
		$total_bits = strlen( $stream );
		$idx        = 0;
		$up         = true;
		for ( $right = $size - 1; $right >= 1; $right -= 2 ) {
			if ( 6 === $right ) {
				$right = 5;
			}
			for ( $vert = 0; $vert < $size; $vert++ ) {
				$y = $up ? $size - 1 - $vert : $vert;
				for ( $j = 0; $j < 2; $j++ ) {
					$x = $right - $j;
					if ( ! $func[ $y ][ $x ] ) {
						$mod[ $y ][ $x ] = $idx < $total_bits ? $stream[ $idx ] === '1' : false;
						$idx++;
					}
				}
			}
			$up = ! $up;
		}

		// Choose the mask with the lowest penalty.
		$best       = null;
		$best_score = PHP_INT_MAX;
		$best_mask  = 0;
		for ( $mask = 0; $mask < 8; $mask++ ) {
			$candidate = $mod;
			for ( $y = 0; $y < $size; $y++ ) {
				for ( $x = 0; $x < $size; $x++ ) {
					if ( ! $func[ $y ][ $x ] && self::mask_bit( $mask, $y, $x ) ) {
						$candidate[ $y ][ $x ] = ! $candidate[ $y ][ $x ];
					}
				}
			}
			self::draw_format( $candidate, $size, $mask );
			$score = self::penalty( $candidate, $size );
			if ( $score < $best_score ) {
				$best_score = $score;
				$best       = $candidate;
				$best_mask  = $mask;
			}
		}
		unset( $best_mask );
		// Normalise nulls (should not occur) to light modules.
		foreach ( $best as $y => $row ) {
			foreach ( $row as $x => $v ) {
				$best[ $y ][ $x ] = (bool) $v;
			}
		}
		return $best;
	}

	private static function mask_bit( $mask, $r, $c ) {
		switch ( $mask ) {
			case 0: return ( $r + $c ) % 2 === 0;
			case 1: return $r % 2 === 0;
			case 2: return $c % 3 === 0;
			case 3: return ( $r + $c ) % 3 === 0;
			case 4: return ( intdiv( $r, 2 ) + intdiv( $c, 3 ) ) % 2 === 0;
			case 5: return ( ( $r * $c ) % 2 + ( $r * $c ) % 3 ) === 0;
			case 6: return ( ( ( $r * $c ) % 2 + ( $r * $c ) % 3 ) % 2 ) === 0;
			case 7: return ( ( ( $r + $c ) % 2 + ( $r * $c ) % 3 ) % 2 ) === 0;
		}
		return false;
	}

	/** Format information for ECC level M (indicator bits 00) + mask. */
	private static function draw_format( &$mod, $size, $mask ) {
		$data = $mask; // (M=00 << 3) | mask.
		$rem  = $data;
		for ( $i = 0; $i < 10; $i++ ) {
			$rem = ( $rem << 1 ) ^ ( ( ( $rem >> 9 ) & 1 ) * 0x537 );
		}
		$bits = ( ( $data << 10 ) | $rem ) ^ 0x5412;
		$bit  = static function ( $i ) use ( $bits ) {
			return ( ( $bits >> $i ) & 1 ) === 1;
		};
		// First copy (around the top-left finder).
		for ( $i = 0; $i <= 5; $i++ ) {
			$mod[ $i ][8] = $bit( $i );
		}
		$mod[7][8] = $bit( 6 );
		$mod[8][8] = $bit( 7 );
		$mod[8][7] = $bit( 8 );
		for ( $i = 9; $i < 15; $i++ ) {
			$mod[8][ 14 - $i ] = $bit( $i );
		}
		// Second copy (split along the other finders).
		for ( $i = 0; $i < 8; $i++ ) {
			$mod[8][ $size - 1 - $i ] = $bit( $i );
		}
		for ( $i = 8; $i < 15; $i++ ) {
			$mod[ $size - 15 + $i ][8] = $bit( $i );
		}
		$mod[ $size - 8 ][8] = true; // Dark module.
	}

	// ---------------------------------------------------------------------
	// Penalty scoring (mask evaluation)
	// ---------------------------------------------------------------------

	private static function penalty( $mod, $size ) {
		$score = 0;
		// Rule 1: runs of >= 5 same-colour modules in rows/columns.
		for ( $y = 0; $y < $size; $y++ ) {
			$score += self::run_penalty( $mod[ $y ] );
			$col = array();
			for ( $x = 0; $x < $size; $x++ ) {
				$col[] = $mod[ $x ][ $y ];
			}
			$score += self::run_penalty( $col );
		}
		// Rule 2: 2x2 blocks of the same colour.
		for ( $y = 0; $y < $size - 1; $y++ ) {
			for ( $x = 0; $x < $size - 1; $x++ ) {
				if ( $mod[ $y ][ $x ] === $mod[ $y ][ $x + 1 ] && $mod[ $y ][ $x ] === $mod[ $y + 1 ][ $x ] && $mod[ $y ][ $x ] === $mod[ $y + 1 ][ $x + 1 ] ) {
					$score += 3;
				}
			}
		}
		// Rule 3: finder-like patterns with a 4-module light run.
		$p1 = array( true, false, true, true, true, false, true, false, false, false, false );
		$p2 = array( false, false, false, false, true, false, true, true, true, false, true );
		for ( $y = 0; $y < $size; $y++ ) {
			$col = array();
			for ( $x = 0; $x < $size; $x++ ) {
				$col[] = $mod[ $x ][ $y ];
			}
			$score += self::pattern_penalty( $mod[ $y ], $p1 ) + self::pattern_penalty( $mod[ $y ], $p2 );
			$score += self::pattern_penalty( $col, $p1 ) + self::pattern_penalty( $col, $p2 );
		}
		// Rule 4: proportion of dark modules.
		$dark = 0;
		foreach ( $mod as $row ) {
			foreach ( $row as $v ) {
				if ( $v ) {
					$dark++;
				}
			}
		}
		$total  = $size * $size;
		$k      = intdiv( abs( $dark * 20 - $total * 10 ) + $total - 1, $total ) - 1;
		$score += max( 0, $k ) * 10;
		return $score;
	}

	private static function run_penalty( $line ) {
		$score = 0;
		$run   = 1;
		$n     = count( $line );
		for ( $i = 1; $i < $n; $i++ ) {
			if ( $line[ $i ] === $line[ $i - 1 ] ) {
				$run++;
			} else {
				if ( $run >= 5 ) {
					$score += 3 + ( $run - 5 );
				}
				$run = 1;
			}
		}
		if ( $run >= 5 ) {
			$score += 3 + ( $run - 5 );
		}
		return $score;
	}

	private static function pattern_penalty( $line, $pattern ) {
		$score = 0;
		$n     = count( $line );
		$plen  = count( $pattern );
		for ( $i = 0; $i + $plen <= $n; $i++ ) {
			$match = true;
			for ( $j = 0; $j < $plen; $j++ ) {
				if ( (bool) $line[ $i + $j ] !== $pattern[ $j ] ) {
					$match = false;
					break;
				}
			}
			if ( $match ) {
				$score += 40;
			}
		}
		return $score;
	}
}
