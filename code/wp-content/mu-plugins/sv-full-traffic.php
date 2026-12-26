<?php
/**
 * Plugin Name: Skillzversity Full Traffic (aggregate)
 * Description: Consent-safe aggregate traffic totals from server access logs. No fingerprinting, no stored IP addresses, no individual profiles. Counts every real visit in aggregate, including visitors who reject or ignore the cookie banner, separates bot traffic honestly, and excludes owner, staff and internal QA check views (see sv-exclusion.php).
 * Version: 1.1.0
 * Author: Skillzversity
 */

defined( 'ABSPATH' ) || exit;

final class SV_Full_Traffic {
	const VERSION     = '1.1.0';
	const STATE_OPT   = 'sv_ft_state';
	const SALT_OPT    = 'sv_ft_salts';
	const SENT_OPT    = 'sv_ft_email_sent';
	const CAP         = 'manage_options';
	const LOG_DIR     = '/home/elajremo/access-logs';
	const ARCHIVE_DIR = '/home/elajremo/logs';
	const LOG_BASE    = 'skillzversity.elajuase.ca';

	public static function daily_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'sv_ft_daily';
	}

	public static function dim_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'sv_ft_dim';
	}

	public static function init(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 20 );
		add_action( 'admin_post_sv_ft_export', array( self::class, 'export_csv' ) );
		add_action( 'admin_post_sv_ft_parse_now', array( self::class, 'parse_now' ) );
		add_action( 'sv_ft_parse_cron', array( self::class, 'parse_logs' ) );
		add_action( 'sv_ft_email_cron', array( self::class, 'send_daily_email' ) );
		if ( ! wp_next_scheduled( 'sv_ft_parse_cron' ) ) {
			wp_schedule_event( time() + 300, 'hourly', 'sv_ft_parse_cron' );
		}
		if ( ! wp_next_scheduled( 'sv_ft_email_cron' ) ) {
			// 13:05 UTC daily = morning in Toronto year-round.
			$next = strtotime( gmdate( 'Y-m-d' ) . ' 13:05:00 UTC' );
			if ( $next <= time() ) {
				$next += DAY_IN_SECONDS;
			}
			wp_schedule_event( $next, 'daily', 'sv_ft_email_cron' );
		}
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$daily   = self::daily_table();
		$dim     = self::dim_table();
		dbDelta( "CREATE TABLE {$daily} (
			day DATE NOT NULL,
			human_pageviews BIGINT UNSIGNED NOT NULL DEFAULT 0,
			bot_pageviews BIGINT UNSIGNED NOT NULL DEFAULT 0,
			human_requests BIGINT UNSIGNED NOT NULL DEFAULT 0,
			bot_requests BIGINT UNSIGNED NOT NULL DEFAULT 0,
			excl_owner_pageviews BIGINT UNSIGNED NOT NULL DEFAULT 0,
			excl_internal_pageviews BIGINT UNSIGNED NOT NULL DEFAULT 0,
			excl_combined_pageviews BIGINT UNSIGNED NOT NULL DEFAULT 0,
			excl_owner_requests BIGINT UNSIGNED NOT NULL DEFAULT 0,
			excl_internal_requests BIGINT UNSIGNED NOT NULL DEFAULT 0,
			excl_combined_requests BIGINT UNSIGNED NOT NULL DEFAULT 0,
			hll BLOB NULL,
			PRIMARY KEY (day)
		) {$charset};" );
		dbDelta( "CREATE TABLE {$dim} (
			day DATE NOT NULL,
			dim_type VARCHAR(20) NOT NULL,
			dim_key VARCHAR(191) NOT NULL,
			human_pageviews BIGINT UNSIGNED NOT NULL DEFAULT 0,
			bot_pageviews BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY (day, dim_type, dim_key),
			KEY dim_lookup (dim_type, day)
		) {$charset};" );
	}

	/* ---------------- Classification ---------------- */

	public static function is_bot( string $ua, string $path, string $query ): bool {
		if ( '' === trim( $ua ) || '-' === trim( $ua ) ) {
			return true;
		}
		$bot_re = '/bot|crawl|spider|slurp|bingpreview|facebookexternalhit|meta-webindexer|headless|python-requests|python-urllib|curl\/|wget|go-http|okhttp|axios|node-fetch|semrush|ahrefs|mj12|dotbot|petalbot|bytespider|gptbot|claudebot|ccbot|dataforseo|serpstat|archive\.org|ia_archiver|yandex|baiduspider|sogou|exabot|facebot|twitterbot|linkedinbot|whatsapp|telegrambot|discordbot|applebot|amazonbot|duckduckbot|googleother|mediapartners|adsbot|apis-google|feedfetcher|monitor|uptime|pingdom|gtmetrix|lighthouse|pagespeed|wordfence|wpscan|nmap|masscan|zgrab|scrapy|httpclient|libwww|java\/|php\/|guzzle/i';
		if ( preg_match( $bot_re, $ua ) ) {
			return true;
		}
		// Cache-busting probe pattern seen at scale: /?t=<long number> with
		// rotating single-letter parameters (t, p, c, j, e, w, k, x, m).
		if ( '/' === $path && preg_match( '/^[a-z]=\d{6,}$/', $query ) ) {
			return true;
		}
		return false;
	}

	public static function is_pageview( string $method, int $status, string $path ): bool {
		if ( 'GET' !== $method || 200 !== $status ) {
			return false;
		}
		if ( preg_match( '/\.(css|js|mjs|png|jpe?g|gif|webp|svg|ico|woff2?|ttf|eot|map|mp4|mp3|pdf|zip|xml|txt|json)$/i', $path ) ) {
			return false;
		}
		$exclude = array( '/wp-admin', '/wp-login', '/izuchrisa', '/tutor-login', '/wp-json', '/wp-cron', '/xmlrpc', '/wp-includes', '/wp-content', '/favicon', '/robots', '/sitemap', '/feed', '/.well-known', '/admin-ajax' );
		foreach ( $exclude as $prefix ) {
			if ( 0 === strpos( $path, $prefix ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Bucket for one log line: human, bot, owner, internal, or combined
	 * (historical owner/internal that cannot be split). Owner and internal QA
	 * internal views are excluded from human totals and reported apart.
	 */
	public static function classify( string $ip, string $ua, string $path, string $query, int $ts ): string {
		// internal QA check marker in the logged URL or user agent.
		if ( preg_match( '/(^|&)sv_internal=1(&|$)/', $query ) ) {
			return 'internal';
		}
		if ( class_exists( 'SV_Exclusion' ) ) {
			if ( SV_Exclusion::ua_is_internal( $ua ) ) {
				return 'internal';
			}
			if ( SV_Exclusion::is_server_ip( $ip ) ) {
				return 'internal';
			}
			$kind = SV_Exclusion::registry_kind_for_ip( $ip, $ts );
			if ( null !== $kind ) {
				return $kind;
			}
		}
		// Preview links are staff checks, never reader pageviews.
		if ( preg_match( '/(^|&)(preview=true|preview_id=\d+|preview_nonce=)/', $query ) ) {
			return 'internal';
		}
		if ( self::is_bot( $ua, rtrim( $path, '/' ) ?: '/', $query ) ) {
			return 'bot';
		}
		// Admin, login, cron and health-check requests are system
		// traffic, not reader requests.
		if ( preg_match( '#^/(wp-admin|wp-login|izuchrisa|tutor-login|wp-cron|xmlrpc|admin-ajax|health|ping)(/|$|\.)#', $path ) ) {
			return 'internal';
		}
		return 'human';
	}

	public static function device_class( string $ua ): string {
		if ( preg_match( '/iPad|Tablet|PlayBook|Silk/i', $ua ) ) {
			return 'Tablet';
		}
		if ( preg_match( '/Mobile|Android|iPhone|iPod|Windows Phone/i', $ua ) ) {
			return 'Mobile';
		}
		return 'Desktop';
	}

	public static function browser_class( string $ua ): string {
		if ( preg_match( '/Edg\//', $ua ) ) {
			return 'Edge';
		}
		if ( preg_match( '/OPR\/|Opera/', $ua ) ) {
			return 'Opera';
		}
		if ( preg_match( '/SamsungBrowser/', $ua ) ) {
			return 'Samsung Internet';
		}
		if ( preg_match( '/Firefox\//', $ua ) ) {
			return 'Firefox';
		}
		if ( preg_match( '/CriOS|Chrome\//', $ua ) ) {
			return 'Chrome';
		}
		if ( preg_match( '/Safari\//', $ua ) ) {
			return 'Safari';
		}
		return 'Other';
	}

	public static function tool_name( string $path ): string {
		$tools = array(
			'/tools/resume-builder'     => 'AI Resume Builder',
			'/tools/interview-practice' => 'Interview Practice Studio',
			'/tools/job-tracker'        => 'Job Match and Tracker',
			'/tools/career-agent'       => 'AI Career Agent',
			'/career-tools'             => 'Career Tools hub',
		);
		foreach ( $tools as $prefix => $name ) {
			if ( 0 === strpos( $path, $prefix ) ) {
				return $name;
			}
		}
		return '';
	}

	/* ---------------- HyperLogLog (unique estimate, no stored hashes) ---------------- */

	private static function hll_add( string &$registers, string $value ): void {
		$hash  = hash( 'sha256', $value, true );
		$idx   = ( ord( $hash[0] ) << 2 ) | ( ord( $hash[1] ) >> 6 ); // 10 bits, m=1024
		$rest  = substr( $hash, 1 );
		$rank  = 1;
		$bits  = '';
		for ( $i = 0; $i < 8; $i++ ) {
			$bits .= str_pad( decbin( ord( $rest[ $i ] ) ), 8, '0', STR_PAD_LEFT );
		}
		$bits = substr( $bits, 2 );
		$pos  = strpos( $bits, '1' );
		$rank = ( false === $pos ) ? 55 : $pos + 1;
		if ( $rank > ord( $registers[ $idx ] ) ) {
			$registers[ $idx ] = chr( min( $rank, 255 ) );
		}
	}

	public static function hll_estimate( ?string $registers ): int {
		if ( ! $registers || 1024 !== strlen( $registers ) ) {
			return 0;
		}
		$m   = 1024;
		$sum = 0.0;
		$zeros = 0;
		for ( $i = 0; $i < $m; $i++ ) {
			$r = ord( $registers[ $i ] );
			$sum += pow( 2, -$r );
			if ( 0 === $r ) {
				$zeros++;
			}
		}
		$alpha = 0.7213 / ( 1 + 1.079 / $m );
		$est   = $alpha * $m * $m / $sum;
		if ( $est <= 2.5 * $m && $zeros > 0 ) {
			$est = $m * log( $m / $zeros );
		}
		return (int) round( $est );
	}

	private static function daily_salt( string $day ): string {
		static $cache = array();
		if ( isset( $cache[ $day ] ) ) {
			return $cache[ $day ];
		}
		$salts = (array) get_option( self::SALT_OPT, array() );
		if ( empty( $salts[ $day ] ) ) {
			$salt = wp_generate_password( 32, false );
			// Discard salts older than 3 days: hashes cannot be linked across days.
			foreach ( array_keys( $salts ) as $d ) {
				if ( $d < gmdate( 'Y-m-d', time() - 3 * DAY_IN_SECONDS ) ) {
					unset( $salts[ $d ] );
				}
			}
			if ( $day >= gmdate( 'Y-m-d', time() - 3 * DAY_IN_SECONDS ) ) {
				$salts[ $day ] = $salt;
				update_option( self::SALT_OPT, $salts, false );
			}
			$cache[ $day ] = $salt;
			return $salt;
		}
		$cache[ $day ] = (string) $salts[ $day ];
		return $cache[ $day ];
	}

	/* ---------------- Geo (coarse country only, IP never stored) ---------------- */

	private static function country_for_ip( string $ip, array &$cache ): string {
		if ( isset( $cache[ $ip ] ) ) {
			return $cache[ $ip ];
		}
		$country = 'Unknown';
		if ( class_exists( 'Skillzversity\\Analytics\\Pro\\Geo' ) && class_exists( 'Skillzversity\\Analytics\\Pro\\Schema' ) ) {
			global $wpdb;
			$bin = \Skillzversity\Analytics\Pro\Geo::ip_binary( $ip );
			if ( null !== $bin ) {
				$table = \Skillzversity\Analytics\Pro\Schema::geo_table();
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT country, ip_end FROM {$table} WHERE ip_start <= %s ORDER BY ip_start DESC LIMIT 1", $bin ), ARRAY_A );
				if ( $row && strcmp( (string) $row['ip_end'], $bin ) >= 0 && preg_match( '/^[A-Z]{2}$/', (string) $row['country'] ) ) {
					$country = (string) $row['country'];
				}
			}
		}
		if ( count( $cache ) < 20000 ) {
			$cache[ $ip ] = $country;
		}
		return $country;
	}

	/* ---------------- Log parsing ---------------- */

	private static function log_files(): array {
		$files = array();
		// Monthly archives first (backfill), then live logs.
		$archives = glob( self::ARCHIVE_DIR . '/' . self::LOG_BASE . '*-Dec-2026.gz' );
		if ( $archives ) {
			sort( $archives );
			foreach ( $archives as $a ) {
				$files[] = array( 'path' => $a, 'gz' => true );
			}
		}
		$files[] = array( 'path' => self::LOG_DIR . '/' . self::LOG_BASE, 'gz' => false );
		$files[] = array( 'path' => self::LOG_DIR . '/' . self::LOG_BASE . '-ssl_log', 'gz' => false );
		return $files;
	}

	/**
	 * Parse new log lines incrementally. Aggregate only: raw IPs exist in
	 * memory during the run and are never written anywhere.
	 *
	 * @return array{lines:int,pageviews:int}
	 */
	public static function parse_logs( int $max_lines = 400000 ): array {
		global $wpdb;
		self::install();
		$state = (array) get_option( self::STATE_OPT, array() );
		if ( empty( $state['files'] ) || ! is_array( $state['files'] ) ) {
			$state['files'] = array();
		}
		$tz        = new DateTimeZone( 'America/Toronto' );
		$daily     = array(); // day => counters
		$dims      = array(); // day|type|key => [human,bot]
		$hll       = array(); // day => registers string
		$geo_cache = array();
		$lines     = 0;
		$pageviews = 0;

		$add_dim = static function ( string $day, string $type, string $key, bool $bot ) use ( &$dims ): void {
			$key = substr( $key, 0, 191 );
			$k   = $day . '|' . $type . '|' . $key;
			if ( ! isset( $dims[ $k ] ) ) {
				$dims[ $k ] = array( $day, $type, $key, 0, 0 );
			}
			$dims[ $k ][ $bot ? 4 : 3 ]++;
		};

		foreach ( self::log_files() as $file ) {
			if ( $lines >= $max_lines ) {
				break;
			}
			$path = $file['path'];
			if ( ! is_readable( $path ) ) {
				continue;
			}
			$inode = (int) fileinode( $path );
			$size  = (int) filesize( $path );
			$prev  = $state['files'][ $path ] ?? array( 'inode' => 0, 'offset' => 0, 'last_ts' => 0 );
			$offset = (int) ( $prev['offset'] ?? 0 );
			$skip_until_ts = 0;
			if ( $file['gz'] ) {
				if ( $inode === (int) $prev['inode'] && $size === (int) ( $prev['size'] ?? 0 ) ) {
					continue; // Archive unchanged, already counted.
				}
				$skip_until_ts = (int) ( $prev['last_ts'] ?? 0 );
				$offset = 0;
			} elseif ( $inode !== (int) $prev['inode'] || $size < $offset ) {
				$skip_until_ts = (int) ( $prev['last_ts'] ?? 0 );
				$offset = 0;
			}
			if ( ! $file['gz'] && $size === $offset ) {
				$state['files'][ $path ] = array( 'inode' => $inode, 'offset' => $offset, 'size' => $size, 'last_ts' => (int) ( $prev['last_ts'] ?? 0 ) );
				continue;
			}
			$fh = $file['gz'] ? gzopen( $path, 'rb' ) : fopen( $path, 'rb' );
			if ( ! $fh ) {
				continue;
			}
			if ( $offset > 0 ) {
				if ( $file['gz'] ) {
					gzseek( $fh, $offset );
				} else {
					fseek( $fh, $offset );
				}
			}
			$last_ts = (int) ( $prev['last_ts'] ?? 0 );
			while ( $lines < $max_lines ) {
				$line = $file['gz'] ? gzgets( $fh ) : fgets( $fh );
				if ( false === $line ) {
					break;
				}
				$lines++;
				if ( ! preg_match( '/^(\S+) \S+ \S+ \[([^\]]+)\] "(\S+) ([^"]*?) HTTP\/[^"]*" (\d{3}) \S+ "([^"]*)" "([^"]*)"/', $line, $m ) ) {
					continue;
				}
				$ts = strtotime( $m[2] );
				if ( ! $ts ) {
					continue;
				}
				if ( $skip_until_ts && $ts <= $skip_until_ts ) {
					continue;
				}
				$last_ts = max( $last_ts, $ts );
				$ip      = $m[1];
				$method  = strtoupper( $m[3] );
				$target  = $m[4];
				$status  = (int) $m[5];
				$referer = $m[6];
				$ua      = $m[7];
				$qpos    = strpos( $target, '?' );
				$path_only = false === $qpos ? $target : substr( $target, 0, $qpos );
				$query   = false === $qpos ? '' : substr( $target, $qpos + 1 );
				$path_only = '/' . ltrim( rawurldecode( $path_only ), '/' );
				if ( strlen( $path_only ) > 1 ) {
					$path_only = rtrim( $path_only, '/' ) . '/';
				}
				$dt  = ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz );
				$day = $dt->format( 'Y-m-d' );
				$bucket = self::classify( $ip, $ua, $path_only, $query, $ts );
				$bot = ( 'bot' === $bucket );
				if ( ! isset( $daily[ $day ] ) ) {
					$daily[ $day ] = array( 0, 0, 0, 0, 0, 0, 0, 0, 0, 0 ); // human pv, bot pv, human req, bot req, owner pv, internal pv, combined pv, owner req, internal req, combined req
				}
				$req_idx = array( 'human' => 2, 'bot' => 3, 'owner' => 7, 'internal' => 8, 'combined' => 9 );
				$daily[ $day ][ $req_idx[ $bucket ] ]++;
				if ( ! self::is_pageview( $method, $status, $path_only ) ) {
					continue;
				}
				$pageviews++;
				$pv_idx = array( 'human' => 0, 'bot' => 1, 'owner' => 4, 'internal' => 5, 'combined' => 6 );
				$daily[ $day ][ $pv_idx[ $bucket ] ]++;
				if ( 'owner' === $bucket || 'internal' === $bucket || 'combined' === $bucket ) {
					continue; // Excluded view: counted apart, never in human dimensions.
				}
				$add_dim( $day, 'page', $path_only, $bot );
				$add_dim( $day, 'hour', $dt->format( 'H' ), $bot );
				$tool = self::tool_name( $path_only );
				if ( '' !== $tool ) {
					$add_dim( $day, 'tool', $tool, $bot );
				}
				if ( $bot ) {
					continue;
				}
				// Human-only dimensions below.
				$ref_host = 'Direct / none';
				if ( $referer && '-' !== $referer ) {
					$host = wp_parse_url( $referer, PHP_URL_HOST );
					if ( $host ) {
						$ref_host = ( false !== strpos( $host, 'skillzversity.com' ) ) ? 'Skillzversity (internal)' : strtolower( $host );
					}
				}
				$add_dim( $day, 'referrer', $ref_host, false );
				$add_dim( $day, 'device', self::device_class( $ua ), false );
				$add_dim( $day, 'browser', self::browser_class( $ua ), false );
				$add_dim( $day, 'country', self::country_for_ip( $ip, $geo_cache ), false );
				if ( ! isset( $hll[ $day ] ) ) {
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
					$existing = $wpdb->get_var( $wpdb->prepare( 'SELECT hll FROM ' . self::daily_table() . ' WHERE day = %s', $day ) );
					$hll[ $day ] = ( $existing && 1024 === strlen( (string) $existing ) ) ? (string) $existing : str_repeat( "\0", 1024 );
				}
				self::hll_add( $hll[ $day ], self::daily_salt( $day ) . '|' . $ip . '|' . $ua );
			}
			$new_offset = $file['gz'] ? (int) gztell( $fh ) : (int) ftell( $fh );
			if ( $file['gz'] ) {
				gzclose( $fh );
			} else {
				fclose( $fh );
			}
			$state['files'][ $path ] = array( 'inode' => $inode, 'offset' => $new_offset, 'size' => $size, 'last_ts' => $last_ts );
		}

		// Persist aggregates.
		foreach ( $daily as $day => $c ) {
			$registers = $hll[ $day ] ?? null;
			if ( null !== $registers ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
				$wpdb->query( $wpdb->prepare(
					'INSERT INTO ' . self::daily_table() . ' (day, human_pageviews, bot_pageviews, human_requests, bot_requests, excl_owner_pageviews, excl_internal_pageviews, excl_combined_pageviews, excl_owner_requests, excl_internal_requests, excl_combined_requests, hll)
					 VALUES (%s,%d,%d,%d,%d,%d,%d,%d,%d,%d,%d,%s)
					 ON DUPLICATE KEY UPDATE human_pageviews = human_pageviews + VALUES(human_pageviews),
					 bot_pageviews = bot_pageviews + VALUES(bot_pageviews),
					 human_requests = human_requests + VALUES(human_requests),
					 bot_requests = bot_requests + VALUES(bot_requests),
					 excl_owner_pageviews = excl_owner_pageviews + VALUES(excl_owner_pageviews),
					 excl_internal_pageviews = excl_internal_pageviews + VALUES(excl_internal_pageviews),
					 excl_combined_pageviews = excl_combined_pageviews + VALUES(excl_combined_pageviews),
					 excl_owner_requests = excl_owner_requests + VALUES(excl_owner_requests),
					 excl_internal_requests = excl_internal_requests + VALUES(excl_internal_requests),
					 excl_combined_requests = excl_combined_requests + VALUES(excl_combined_requests), hll = VALUES(hll)',
					$day, $c[0], $c[1], $c[2], $c[3], $c[4], $c[5], $c[6], $c[7], $c[8], $c[9], $registers
				) );
			} else {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
				$wpdb->query( $wpdb->prepare(
					'INSERT INTO ' . self::daily_table() . ' (day, human_pageviews, bot_pageviews, human_requests, bot_requests, excl_owner_pageviews, excl_internal_pageviews, excl_combined_pageviews, excl_owner_requests, excl_internal_requests, excl_combined_requests)
					 VALUES (%s,%d,%d,%d,%d,%d,%d,%d,%d,%d,%d)
					 ON DUPLICATE KEY UPDATE human_pageviews = human_pageviews + VALUES(human_pageviews),
					 bot_pageviews = bot_pageviews + VALUES(bot_pageviews),
					 human_requests = human_requests + VALUES(human_requests),
					 bot_requests = bot_requests + VALUES(bot_requests),
					 excl_owner_pageviews = excl_owner_pageviews + VALUES(excl_owner_pageviews),
					 excl_internal_pageviews = excl_internal_pageviews + VALUES(excl_internal_pageviews),
					 excl_combined_pageviews = excl_combined_pageviews + VALUES(excl_combined_pageviews),
					 excl_owner_requests = excl_owner_requests + VALUES(excl_owner_requests),
					 excl_internal_requests = excl_internal_requests + VALUES(excl_internal_requests),
					 excl_combined_requests = excl_combined_requests + VALUES(excl_combined_requests)',
					$day, $c[0], $c[1], $c[2], $c[3], $c[4], $c[5], $c[6], $c[7], $c[8], $c[9]
				) );
			}
		}
		$chunks = array_chunk( array_values( $dims ), 500 );
		foreach ( $chunks as $chunk ) {
			$values = array();
			$args   = array();
			foreach ( $chunk as $d ) {
				$values[] = '(%s,%s,%s,%d,%d)';
				array_push( $args, $d[0], $d[1], $d[2], $d[3], $d[4] );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name, placeholders built above.
			$wpdb->query( $wpdb->prepare(
				'INSERT INTO ' . self::dim_table() . ' (day, dim_type, dim_key, human_pageviews, bot_pageviews) VALUES '
				. implode( ',', $values )
				. ' ON DUPLICATE KEY UPDATE human_pageviews = human_pageviews + VALUES(human_pageviews), bot_pageviews = bot_pageviews + VALUES(bot_pageviews)',
				$args
			) );
		}
		$state['last_parse'] = time();
		update_option( self::STATE_OPT, $state, false );
		return array( 'lines' => $lines, 'pageviews' => $pageviews );
	}

	/* ---------------- Reporting queries ---------------- */

	public static function range_days( string $range ): array {
		$today = ( new DateTimeImmutable( 'now', new DateTimeZone( 'America/Toronto' ) ) );
		if ( 'today' === $range ) {
			return array( $today->format( 'Y-m-d' ), $today->format( 'Y-m-d' ) );
		}
		if ( 'yesterday' === $range ) {
			$y = $today->modify( '-1 day' )->format( 'Y-m-d' );
			return array( $y, $y );
		}
		$span = ( '30d' === $range ) ? 29 : 6;
		return array( $today->modify( "-{$span} days" )->format( 'Y-m-d' ), $today->format( 'Y-m-d' ) );
	}

	public static function totals( string $from, string $to ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT COALESCE(SUM(human_pageviews),0) hpv, COALESCE(SUM(bot_pageviews),0) bpv,
			 COALESCE(SUM(human_requests),0) hreq, COALESCE(SUM(bot_requests),0) breq,
			 COALESCE(SUM(excl_owner_pageviews),0) eopv, COALESCE(SUM(excl_internal_pageviews),0) eipv,
			 COALESCE(SUM(excl_combined_pageviews),0) ecpv, COALESCE(SUM(excl_owner_requests),0) eoreq,
			 COALESCE(SUM(excl_internal_requests),0) eireq, COALESCE(SUM(excl_combined_requests),0) ecreq
			 FROM ' . self::daily_table() . ' WHERE day BETWEEN %s AND %s',
			$from, $to
		), ARRAY_A );
		// Estimated uniques: sum of daily estimates (visitor-days for ranges).
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
		$registers = $wpdb->get_col( $wpdb->prepare( 'SELECT hll FROM ' . self::daily_table() . ' WHERE day BETWEEN %s AND %s', $from, $to ) );
		$uniques = 0;
		foreach ( (array) $registers as $r ) {
			$uniques += self::hll_estimate( $r ? (string) $r : null );
		}
		return array(
			'human_pageviews' => (int) ( $row['hpv'] ?? 0 ),
			'bot_pageviews'   => (int) ( $row['bpv'] ?? 0 ),
			'human_requests'  => (int) ( $row['hreq'] ?? 0 ),
			'bot_requests'    => (int) ( $row['breq'] ?? 0 ),
			'est_uniques'     => $uniques,
			'excl_owner_pageviews'    => (int) ( $row['eopv'] ?? 0 ),
			'excl_internal_pageviews' => (int) ( $row['eipv'] ?? 0 ),
			'excl_combined_pageviews' => (int) ( $row['ecpv'] ?? 0 ),
			'excl_owner_requests'     => (int) ( $row['eoreq'] ?? 0 ),
			'excl_internal_requests'  => (int) ( $row['eireq'] ?? 0 ),
			'excl_combined_requests'  => (int) ( $row['ecreq'] ?? 0 ),
		);
	}

	public static function top_dim( string $type, string $from, string $to, int $limit = 15 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
		return (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT dim_key, SUM(human_pageviews) hpv, SUM(bot_pageviews) bpv FROM ' . self::dim_table()
			. ' WHERE dim_type = %s AND day BETWEEN %s AND %s GROUP BY dim_key ORDER BY hpv DESC, bpv DESC LIMIT %d',
			$type, $from, $to, $limit
		), ARRAY_A );
	}

	public static function consent_pageviews( string $from, string $to ): int {
		global $wpdb;
		$table = $wpdb->prefix . 'sv_analytics_events';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( ! $exists ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE event_type = 'pageview' AND DATE(created_at) BETWEEN %s AND %s",
			$from, $to
		) );
	}

	/* ---------------- Admin page ---------------- */

	public static function menu(): void {
		add_submenu_page(
			'sv-analytics-pro',
			'Full Traffic (all visitors)',
			'Full Traffic',
			self::CAP,
			'sv-full-traffic',
			array( self::class, 'render' )
		);
	}

	public static function parse_now(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'sv_ft_parse_now' );
		self::parse_logs();
		wp_safe_redirect( admin_url( 'admin.php?page=sv-full-traffic&parsed=1' ) );
		exit;
	}

	public static function export_csv(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'sv_ft_export' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked above.
		$range = isset( $_GET['range'] ) ? sanitize_key( wp_unslash( $_GET['range'] ) ) : '7d';
		list( $from, $to ) = self::range_days( $range );
		$t = self::totals( $from, $to );
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=full-traffic-' . $from . '-to-' . $to . '.csv' );
		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, array( 'Skillzversity full traffic aggregate', $from, $to ) );
		fputcsv( $out, array( 'Human pageviews', $t['human_pageviews'] ) );
		fputcsv( $out, array( 'Estimated unique visitors (visitor-days for ranges)', $t['est_uniques'] ) );
		fputcsv( $out, array( 'Bot pageviews', $t['bot_pageviews'] ) );
		fputcsv( $out, array( 'Human requests', $t['human_requests'] ) );
		fputcsv( $out, array( 'Bot requests', $t['bot_requests'] ) );
		fputcsv( $out, array( 'Owner views excluded', $t['excl_owner_pageviews'] ) );
		fputcsv( $out, array( 'Internal QA views excluded', $t['excl_internal_pageviews'] ) );
		fputcsv( $out, array( 'Owner and internal views excluded before 2026-12-25, combined where they cannot be separated', $t['excl_combined_pageviews'] ) );
		fputcsv( $out, array( 'Consent-based pageviews (Analytics Pro)', self::consent_pageviews( $from, $to ) ) );
		foreach ( array( 'page' => 'Top pages', 'referrer' => 'Top referrers', 'country' => 'Countries', 'device' => 'Devices', 'browser' => 'Browsers', 'tool' => 'Career Tools', 'hour' => 'Hours (Toronto)' ) as $type => $label ) {
			fputcsv( $out, array() );
			fputcsv( $out, array( $label, 'Human pageviews', 'Bot pageviews' ) );
			foreach ( self::top_dim( $type, $from, $to, 50 ) as $row ) {
				fputcsv( $out, array( $row['dim_key'], (int) $row['hpv'], (int) $row['bpv'] ) );
			}
		}
		fclose( $out );
		exit;
	}

	private static function table_html( string $title, array $rows ): string {
		$html = '<div class="svft-card"><h2>' . esc_html( $title ) . '</h2><table class="widefat striped"><thead><tr><th>Item</th><th>Human</th><th>Bot</th></tr></thead><tbody>';
		if ( ! $rows ) {
			$html .= '<tr><td colspan="3">No data yet for this range.</td></tr>';
		}
		foreach ( $rows as $row ) {
			$html .= '<tr><td>' . esc_html( (string) $row['dim_key'] ) . '</td><td>' . number_format_i18n( (int) $row['hpv'] ) . '</td><td>' . number_format_i18n( (int) $row['bpv'] ) . '</td></tr>';
		}
		return $html . '</tbody></table></div>';
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'You do not have permission to access this page.' );
		}
		$state = (array) get_option( self::STATE_OPT, array() );
		if ( empty( $state['last_parse'] ) || time() - (int) $state['last_parse'] > 900 ) {
			self::parse_logs();
			$state = (array) get_option( self::STATE_OPT, array() );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only range selection.
		$range = isset( $_GET['range'] ) ? sanitize_key( wp_unslash( $_GET['range'] ) ) : 'today';
		if ( ! in_array( $range, array( 'today', 'yesterday', '7d', '30d' ), true ) ) {
			$range = 'today';
		}
		list( $from, $to ) = self::range_days( $range );
		$t        = self::totals( $from, $to );
		$consent  = self::consent_pageviews( $from, $to );
		$rate     = $t['human_pageviews'] > 0 ? round( 100 * $consent / $t['human_pageviews'], 1 ) : 0;
		$total_req = $t['human_requests'] + $t['bot_requests'] + $t['excl_owner_requests'] + $t['excl_internal_requests'] + $t['excl_combined_requests'];
		$bot_share = $total_req > 0 ? round( 100 * $t['bot_requests'] / $total_req, 1 ) : 0;
		$last = ! empty( $state['last_parse'] ) ? wp_date( 'M j, Y g:i a', (int) $state['last_parse'] ) : 'never';
		?>
		<div class="wrap">
			<h1>Full Traffic — every visitor, counted in aggregate</h1>
			<p>Server-log totals for real visits, including people who reject or ignore the cookie banner. Your own views, staff views and internal QA checks are excluded from the human totals and shown separately below. No stored IP addresses and no individual tracking. Bot traffic is separated and labelled. Last updated: <?php echo esc_html( $last ); ?> Toronto time.</p>
			<p>
				<?php foreach ( array( 'today' => 'Today', 'yesterday' => 'Yesterday', '7d' => 'Last 7 days', '30d' => 'Last 30 days' ) as $key => $label ) : ?>
					<a class="button <?php echo $range === $key ? 'button-primary' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=sv-full-traffic&range=' . $key ) ); ?>"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
				<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sv_ft_export&range=' . $range ), 'sv_ft_export' ) ); ?>">Export CSV</a>
				<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sv_ft_parse_now' ), 'sv_ft_parse_now' ) ); ?>">Refresh counts now</a>
			</p>
			<style>
				.svft-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin:16px 0}
				.svft-stat{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px}
				.svft-stat b{display:block;font-size:28px;line-height:1.2}
				.svft-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px}
				.svft-card{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:8px 16px 16px;overflow-x:auto}
				@media(max-width:600px){.svft-cards{grid-template-columns:1fr}.svft-stat b{font-size:24px}}
			</style>
			<div class="svft-grid">
				<div class="svft-stat"><b><?php echo esc_html( number_format_i18n( $t['human_pageviews'] ) ); ?></b>Human pageviews (all visitors)</div>
				<div class="svft-stat"><b><?php echo esc_html( number_format_i18n( $t['est_uniques'] ) ); ?></b>Estimated unique visitors<?php echo in_array( $range, array( '7d', '30d' ), true ) ? ' (visitor-days)' : ''; ?></div>
				<div class="svft-stat"><b><?php echo esc_html( number_format_i18n( $consent ) ); ?></b>Consent-based pageviews (Analytics Pro)</div>
				<div class="svft-stat"><b><?php echo esc_html( $rate ); ?>%</b>Consent counted share of human pageviews</div>
				<div class="svft-stat"><b><?php echo esc_html( number_format_i18n( $t['bot_pageviews'] ) ); ?></b>Bot pageviews (separated)</div>
				<div class="svft-stat"><b><?php echo esc_html( $bot_share ); ?>%</b>Bot share of all requests</div>
				<div class="svft-stat"><b><?php echo esc_html( number_format_i18n( $t['excl_owner_pageviews'] ) ); ?></b>Owner views excluded</div>
				<div class="svft-stat"><b><?php echo esc_html( number_format_i18n( $t['excl_internal_pageviews'] ) ); ?></b>Internal QA views excluded</div>
				<?php if ( $t['excl_combined_pageviews'] > 0 ) : ?>
				<div class="svft-stat"><b><?php echo esc_html( number_format_i18n( $t['excl_combined_pageviews'] ) ); ?></b>Owner and internal views excluded before Dec 25, combined where they cannot be separated</div>
				<?php endif; ?>
				<div class="svft-stat"><b><?php echo esc_html( number_format_i18n( $total_req ) ); ?></b>Total server requests</div>
			</div>
			<div class="svft-cards">
				<?php
				echo self::table_html( 'Top pages', self::top_dim( 'page', $from, $to ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in builder.
				echo self::table_html( 'Career Tools usage', self::top_dim( 'tool', $from, $to ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo self::table_html( 'Top referrers', self::top_dim( 'referrer', $from, $to ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo self::table_html( 'Countries (human)', self::top_dim( 'country', $from, $to ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo self::table_html( 'Devices (human)', self::top_dim( 'device', $from, $to ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo self::table_html( 'Browsers (human)', self::top_dim( 'browser', $from, $to ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo self::table_html( 'Hours, Toronto time', self::top_dim( 'hour', $from, $to, 24 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				?>
			</div>
			<p>Excluded views: owner views are visits from a network where a staff account signed in within the last 30 days. Internal QA views carry the internal-check marker, use a QA account or QA browser signature, or come from the server itself. Before Dec 25 the two cannot always be separated, so those views sit in the combined line. A shared household or office network can also exclude other people on that same network for up to 30 days; a signed-in student is still counted in Analytics Pro.</p>
			<p>How to read this: human pageviews are the true total of real visits. Consent-based pageviews count only visitors who tapped Accept, so the gap between the two is banner reject and ignore traffic, not lost visitors. Unique visitors are estimated with a daily-salted one-way hash that is discarded, so nobody can be followed across days.</p>
		</div>
		<?php
	}

	/* ---------------- Daily email ---------------- */

	public static function send_daily_email( bool $force = false, string $to = '' ): bool {
		self::parse_logs();
		list( $from, $to_day ) = self::range_days( 'yesterday' );
		$sent = (string) get_option( self::SENT_OPT, '' );
		if ( ! $force && $sent === $from ) {
			return false;
		}
		$t       = self::totals( $from, $to_day );
		$consent = self::consent_pageviews( $from, $to_day );
		$rate    = $t['human_pageviews'] > 0 ? round( 100 * $consent / $t['human_pageviews'], 1 ) : 0;
		$total_req = $t['human_requests'] + $t['bot_requests'] + $t['excl_owner_requests'] + $t['excl_internal_requests'] + $t['excl_combined_requests'];
		$bot_share = $total_req > 0 ? round( 100 * $t['bot_requests'] / $total_req, 1 ) : 0;
		$lines   = array();
		$lines[] = 'Skillzversity full traffic report for ' . $from . ' (Toronto time)';
		$lines[] = '';
		$lines[] = 'Human pageviews, all visitors: ' . number_format_i18n( $t['human_pageviews'] );
		$lines[] = 'Estimated unique visitors: ' . number_format_i18n( $t['est_uniques'] );
		$lines[] = 'Consent-based pageviews: ' . number_format_i18n( $consent ) . ' (' . $rate . '% of human pageviews)';
		$lines[] = 'Bot pageviews, separated: ' . number_format_i18n( $t['bot_pageviews'] );
		$lines[] = 'Bot share of all requests: ' . $bot_share . '%';
		$lines[] = 'Owner views excluded: ' . number_format_i18n( $t['excl_owner_pageviews'] );
		$lines[] = 'Internal QA views excluded: ' . number_format_i18n( $t['excl_internal_pageviews'] );
		if ( $t['excl_combined_pageviews'] > 0 ) {
			$lines[] = 'Owner and internal views excluded before 2026-12-25, combined where they cannot be separated: ' . number_format_i18n( $t['excl_combined_pageviews'] );
		}
		$lines[] = '';
		$lines[] = 'Top pages:';
		foreach ( self::top_dim( 'page', $from, $to_day, 8 ) as $row ) {
			$lines[] = '- ' . $row['dim_key'] . ' — ' . number_format_i18n( (int) $row['hpv'] ) . ' human pageviews';
		}
		$lines[] = '';
		$lines[] = 'Career Tools usage:';
		$tools = self::top_dim( 'tool', $from, $to_day, 10 );
		if ( ! $tools ) {
			$lines[] = '- No tool pageviews recorded.';
		}
		foreach ( $tools as $row ) {
			$lines[] = '- ' . $row['dim_key'] . ' — ' . number_format_i18n( (int) $row['hpv'] ) . ' human pageviews';
		}
		$lines[] = '';
		$lines[] = 'Top referrers:';
		foreach ( self::top_dim( 'referrer', $from, $to_day, 8 ) as $row ) {
			$lines[] = '- ' . $row['dim_key'] . ' — ' . number_format_i18n( (int) $row['hpv'] );
		}
		$lines[] = '';
		$lines[] = 'Full report: ' . admin_url( 'admin.php?page=sv-full-traffic' );
		$lines[] = 'Counts are aggregate server-log totals. Owner and internal QA views are excluded from human totals. No stored IP addresses, no individual tracking.';
		$recipient = $to ? $to : 'info@skillzversity.com';
		$ok = wp_mail( $recipient, 'Skillzversity traffic yesterday: ' . number_format_i18n( $t['human_pageviews'] ) . ' human pageviews', implode( "\n", $lines ) );
		if ( $ok && ! $force ) {
			update_option( self::SENT_OPT, $from, false );
		}
		return (bool) $ok;
	}
}

add_action( 'plugins_loaded', array( 'SV_Full_Traffic', 'init' ) );
