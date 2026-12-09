<?php
/**
 * Fixed-window rate limiting in fc_rate_limits (P3-09, RL-01…RL-04, RL-09; datenschutz.md 9).
 *
 * Buckets never contain raw IP addresses: bucket = HMAC( scope | form | ip | day salt ) via Support\Secret.
 *
 * @package FormCaptain
 */

declare(strict_types=1);

namespace FormCaptain\Security;

use FormCaptain\Database\Tables;
use FormCaptain\Settings\Settings;
use FormCaptain\Support\Clock;
use FormCaptain\Support\Limits;
use FormCaptain\Support\Secret;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

final class RateLimiter {

	public const SALT_OPTION = 'form_captain_rl_salt';

	/** Token route limit per IP hash (RL-01). */
	public const TOKEN_LIMIT = 30;

	/** Flood brake per form (RL-04): default of the setting spam.form_total (SpamLimits). */
	public const FORM_TOTAL_LIMIT = 300;

	/** form_captain_submit_v1 per form + source (RL-09). */
	public const API_LIMIT = 120;

	/** Default number of own proxies that append to X-Forwarded-For (REV-FC-04). */
	public const TRUSTED_PROXY_HOPS = 1;

	/** Trusted client IP sources (SET-FC-16): setting value => $_SERVER key. */
	public const IP_SOURCES = array(
		'remote_addr'      => 'REMOTE_ADDR',
		'cf_connecting_ip' => 'HTTP_CF_CONNECTING_IP',
		'x_forwarded_for'  => 'HTTP_X_FORWARDED_FOR',
		'x_real_ip'        => 'HTTP_X_REAL_IP',
	);

	/**
	 * Client IP from REMOTE_ADDR or, when the operator chose one in `spam.client_ip_source`, from a
	 * proxy header. X-Forwarded-For: the address the trusted proxy appended, counted from the right
	 * (REV-FC-04; earlier addresses can be set by the visitor). Falls back to REMOTE_ADDR when the
	 * header is missing, too short or invalid. The filter `form_captain_client_ip` still wins.
	 */
	public static function client_ip(): string {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip     = self::header_ip( (string) Settings::get( 'spam.client_ip_source' ) ) ?? $remote;
		$ip     = (string) apply_filters( 'form_captain_client_ip', $ip );
		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '0.0.0.0';
	}

	/** Valid IP from the configured proxy header, or null (direct address or header unusable). */
	private static function header_ip( string $source ): ?string {
		$key = self::IP_SOURCES[ $source ] ?? 'REMOTE_ADDR';
		if ( 'REMOTE_ADDR' === $key || ! isset( $_SERVER[ $key ] ) || ! is_string( $_SERVER[ $key ] ) ) {
			return null;
		}
		$value = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
		if ( 'HTTP_X_FORWARDED_FOR' === $key ) {
			$value = self::forwarded_for( $value );
		}
		$value = trim( $value );
		return false !== filter_var( $value, FILTER_VALIDATE_IP ) ? $value : null;
	}

	/**
	 * Address in an X-Forwarded-For list that the own proxies vouch for (REV-FC-04). Proxies append
	 * the address they saw, so only the rightmost entries are trustworthy; the leftmost ones come
	 * from the visitor. With N trusted proxies (filter `form_captain_trusted_proxy_hops_v1`, 1–10,
	 * default 1) the visitor address is the N-th entry from the right. A shorter list → '' (fallback).
	 */
	private static function forwarded_for( string $value ): string {
		$list = array_values( array_filter( array_map( 'trim', explode( ',', $value ) ), static fn( string $part ): bool => '' !== $part ) );
		$hops = (int) apply_filters( 'form_captain_trusted_proxy_hops_v1', self::TRUSTED_PROXY_HOPS );
		$hops = max( 1, min( 10, $hops ) );
		return count( $list ) >= $hops ? $list[ count( $list ) - $hops ] : '';
	}

	/** IPv6 shortened to /64, IPv4 kept. */
	public static function normalize_ip( string $ip ): string {
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$bin = inet_pton( $ip );
			if ( false !== $bin ) {
				return (string) inet_ntop( substr( $bin, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
			}
		}
		return $ip;
	}

	/** Daily rotating salt (00:00 UTC). Only current and previous are kept. */
	public static function day_salt(): string {
		$today = gmdate( 'Y-m-d', Clock::timestamp() );
		$state = get_option( self::SALT_OPTION );
		if ( ! is_array( $state ) || ( $state['date'] ?? '' ) !== $today || empty( $state['current'] ) ) {
			$state = array(
				'date'     => $today,
				'current'  => bin2hex( random_bytes( 32 ) ),
				'previous' => is_array( $state ) ? (string) ( $state['current'] ?? '' ) : '',
			);
			update_option( self::SALT_OPTION, $state, false );
		}
		return (string) $state['current'];
	}

	public static function bucket( string $scope, int $form_id, string $subject ): string {
		return Secret::sign( 'form-captain/rate-limit/v1', $scope . '|' . $form_id . '|' . $subject . '|' . self::day_salt() );
	}

	/** Bucket key for an IP-based scope. */
	public static function ip_bucket( string $scope, int $form_id, string $ip ): string {
		return self::bucket( $scope, $form_id, self::normalize_ip( $ip ) );
	}

	/**
	 * Registers one hit and returns whether it is within the limit.
	 *
	 * @return array{allowed:bool,hits:int,retry_after:int}
	 */
	public function hit( string $bucket, int $form_id, int $limit, ?int $window = null ): array {
		global $wpdb;
		$window = $window ?? SpamLimits::window_seconds();
		$table  = Tables::name( Tables::RATE_LIMITS );
		$now    = Clock::now();
		$cutoff = Clock::plus( -$window );
		// Column order matters: hits is evaluated against the old window_start_gmt.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (bucket, form_id, hits, window_start_gmt) VALUES (%s, %d, 1, %s)
				ON DUPLICATE KEY UPDATE hits = IF(window_start_gmt < %s, 1, hits + 1), window_start_gmt = IF(window_start_gmt < %s, %s, window_start_gmt)",
				$bucket,
				$form_id,
				$now,
				$cutoff,
				$cutoff,
				$now
			)
		);
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT hits, window_start_gmt FROM {$table} WHERE bucket = %s", $bucket ), ARRAY_A );
		$hits  = $row ? (int) $row['hits'] : 1;
		$start = $row ? (int) strtotime( $row['window_start_gmt'] . ' UTC' ) : Clock::timestamp();
		if ( 0 === wp_rand( 0, 99 ) ) {
			$this->purge_old();
		}
		return array(
			'allowed'     => $hits <= $limit,
			'hits'        => $hits,
			'retry_after' => max( 1, $start + $window - Clock::timestamp() ),
		);
	}

	/**
	 * Applies RL-02, RL-03 and RL-04 for a public submission.
	 *
	 * @return array{allowed:bool,retry_after:int}
	 */
	public function check_submission( int $form_id, string $ip ): array {
		$per_form = SpamLimits::get( 'rate_limit' );
		$checks   = array(
			array( self::ip_bucket( 'submit', $form_id, $ip ), $per_form ),
			array( self::ip_bucket( 'submit_global', 0, $ip ), Limits::get( 'rate_global_per_ip' ) ),
			array( self::bucket( 'submit_form_total', $form_id, '' ), SpamLimits::get( 'form_total' ) ),
		);
		foreach ( $checks as $check ) {
			$r = $this->hit( $check[0], $form_id, $check[1] );
			if ( ! $r['allowed'] ) {
				return array( 'allowed' => false, 'retry_after' => $r['retry_after'] );
			}
		}
		return array( 'allowed' => true, 'retry_after' => 0 );
	}

	/**
	 * Submissions per form, visitor and window sent without JavaScript and therefore without a
	 * proof-of-work solution (SET-FC-P4-08, decision 22): a fifth of `spam.rate_limit`, at least 1.
	 */
	public static function without_pow_limit(): int {
		$default = max( 1, intdiv( SpamLimits::get( 'rate_limit' ), 5 ) );
		/**
		 * Submissions per form and visitor within the sending-limit window that may arrive without
		 * JavaScript and without a proof-of-work solution (spam mode "global", provider `pow`).
		 * Default: a fifth of the per-visitor limit `spam.rate_limit`, at least 1. Values below 1 count as 1.
		 *
		 * @param int $limit
		 * @param int $per_visitor_limit effective spam.rate_limit
		 */
		return max( 1, (int) apply_filters( 'form_captain_pow_nojs_rate_limit_v1', $default, SpamLimits::get( 'rate_limit' ) ) );
	}

	/**
	 * Own, stricter bucket for No-JS submissions without a proof-of-work solution (SET-FC-P4-08).
	 * Counted in addition to check_submission().
	 *
	 * @return array{allowed:bool,retry_after:int}
	 */
	public function check_without_pow( int $form_id, string $ip ): array {
		$r = $this->hit( self::ip_bucket( 'submit_without_pow', $form_id, $ip ), $form_id, self::without_pow_limit() );
		return array( 'allowed' => $r['allowed'], 'retry_after' => $r['retry_after'] );
	}

	/** @return array{allowed:bool,retry_after:int} RL-01 */
	public function check_token( string $ip ): array {
		$r = $this->hit( self::ip_bucket( 'token', 0, $ip ), 0, self::TOKEN_LIMIT );
		return array( 'allowed' => $r['allowed'], 'retry_after' => $r['retry_after'] );
	}

	/** @return array{allowed:bool,retry_after:int} RL-09 */
	public function check_api( int $form_id, string $source ): array {
		$r = $this->hit( self::bucket( 'api', $form_id, $source ), $form_id, self::API_LIMIT );
		return array( 'allowed' => $r['allowed'], 'retry_after' => $r['retry_after'] );
	}

	/**
	 * Deletes expired windows. Context-nonce rows (window_start in the future = exp + 60 s)
	 * are therefore only removed after the context has expired.
	 */
	public function purge_old(): int {
		global $wpdb;
		$table = Tables::name( Tables::RATE_LIMITS );
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE window_start_gmt < %s LIMIT 5000", Clock::plus( -SpamLimits::window_seconds() ) ) );
	}
}
