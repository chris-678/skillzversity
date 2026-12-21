<?php
/**
 * Analytics Pro geography: Cloudflare headers when present, otherwise a
 * local DB-IP Lite city database (keyless, CC BY 4.0, refreshed monthly).
 * No per-request external API calls. IPs are used transiently for lookup
 * and never stored.
 *
 * @package Skillzversity\Analytics
 */

namespace Skillzversity\Analytics\Pro;

defined( 'ABSPATH' ) || exit;

final class Geo {

	const SOURCE_OPTION = 'sv_analytics_geo_source';

	public static function init(): void {
		add_action( 'sv_analytics_pro_geo_refresh', array( self::class, 'refresh' ) );
		if ( ! wp_next_scheduled( 'sv_analytics_pro_geo_refresh' ) ) {
			wp_schedule_event( time() + 7200, 'monthly', 'sv_analytics_pro_geo_refresh' );
		}
		add_filter( 'cron_schedules', array( self::class, 'schedules' ) );
	}

	/** @param array<string,array{interval:int,display:string}> $schedules Cron schedules. */
	public static function schedules( array $schedules ): array {
		$schedules['monthly'] = array( 'interval' => 30 * DAY_IN_SECONDS, 'display' => __( 'Monthly', 'sv-analytics' ) );
		return $schedules;
	}

	/** @return array{country:string,region:string,city:string} */
	public static function locate(): array {
		$out = array( 'country' => '', 'region' => '', 'city' => '' );

		// Cloudflare "visitor location" headers when the site sits behind CF.
		$cc = isset( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_IPCOUNTRY'] ) ) ) : '';
		if ( preg_match( '/^[A-Z]{2}$/', $cc ) && 'XX' !== $cc ) {
			$out['country'] = $cc;
			foreach ( array( 'HTTP_CF_REGION', 'HTTP_CF_REGION_CODE', 'HTTP_CF_IPREGION' ) as $h ) {
				if ( ! empty( $_SERVER[ $h ] ) ) {
					$out['region'] = substr( sanitize_text_field( wp_unslash( $_SERVER[ $h ] ) ), 0, 80 );
					break;
				}
			}
			if ( ! empty( $_SERVER['HTTP_CF_IPCITY'] ) ) {
				$out['city'] = substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_IPCITY'] ) ), 0, 80 );
			}
			if ( '' !== $out['city'] ) {
				return $out;
			}
		}

		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$db = self::lookup_db( $ip );
		if ( $db ) {
			return array_merge( $out, array_filter( $db ) );
		}
		return $out;
	}

	/** @return array{country:string,region:string,city:string}|null */
	private static function lookup_db( string $ip ): ?array {
		global $wpdb;
		$bin = self::ip_binary( $ip );
		if ( null === $bin ) {
			return null;
		}
		$table = Schema::geo_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT country, region, city, ip_end FROM {$table} WHERE ip_start <= %s ORDER BY ip_start DESC LIMIT 1", $bin ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		if ( strcmp( (string) $row['ip_end'], $bin ) < 0 ) {
			return null;
		}
		return array( 'country' => (string) $row['country'], 'region' => (string) $row['region'], 'city' => (string) $row['city'] );
	}

	/** IPv4 -> IPv4-mapped IPv6 binary; IPv6 -> 16-byte binary. */
	public static function ip_binary( string $ip ): ?string {
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$packed = inet_pton( $ip );
			return $packed ? str_repeat( "\0", 10 ) . "\xff\xff" . $packed : null;
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$packed = inet_pton( $ip );
			return $packed && 16 === strlen( $packed ) ? $packed : null;
		}
		return null;
	}

	public static function data_dir(): string {
		$uploads = wp_upload_dir();
		$dir     = $uploads['basedir'] . '/sv-analytics-geo';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		return $dir;
	}

	/** Download this month's DB-IP Lite city file and import it. */
	public static function refresh(): void {
		$month = gmdate( 'Y-m' );
		$url   = 'https://download.db-ip.com/free/dbip-city-lite-' . $month . '.csv.gz';
		$file  = self::data_dir() . '/dbip-city-lite.csv.gz';
		$tmp   = download_url( $url, 300 );
		if ( is_wp_error( $tmp ) ) {
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- moving a downloaded temp file.
		rename( $tmp, $file );
		self::import( $file, 'DB-IP Lite City ' . $month );
	}

	/** Stream-import the CSV.gz into the geo table (batched inserts). */
	public static function import( string $file, string $source_label ): int {
		global $wpdb;
		$gz = gzopen( $file, 'rb' );
		if ( ! $gz ) {
			return 0;
		}
		$table = Schema::geo_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		$wpdb->query( "TRUNCATE TABLE {$table}" );

		$batch = array();
		$count = 0;
		while ( ! gzeof( $gz ) ) {
			$line = gzgets( $gz );
			if ( false === $line ) {
				break;
			}
			$cols = str_getcsv( trim( $line ) );
			if ( count( $cols ) < 6 ) {
				continue;
			}
			$country = strtoupper( substr( (string) $cols[3], 0, 2 ) );
			if ( 'ZZ' === $country || '' === $country ) {
				continue;
			}
			$start = self::ip_binary( (string) $cols[0] );
			$end   = self::ip_binary( (string) $cols[1] );
			if ( null === $start || null === $end ) {
				continue;
			}
			$batch[] = $wpdb->prepare( '(%s,%s,%s,%s,%s)', $start, $end, $country, substr( (string) $cols[4], 0, 80 ), substr( (string) $cols[5], 0, 80 ) );
			if ( count( $batch ) >= 2000 ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- values prepared above.
				$wpdb->query( "INSERT INTO {$table} (ip_start, ip_end, country, region, city) VALUES " . implode( ',', $batch ) );
				$count += count( $batch );
				$batch  = array();
			}
		}
		if ( $batch ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- values prepared above.
			$wpdb->query( "INSERT INTO {$table} (ip_start, ip_end, country, region, city) VALUES " . implode( ',', $batch ) );
			$count += count( $batch );
		}
		gzclose( $gz );
		update_option( self::SOURCE_OPTION, $source_label . ' (' . number_format_i18n( $count ) . ' ranges, imported ' . current_time( 'Y-m-d' ) . ')', false );
		return $count;
	}
}
