<?php
/**
 * Lightweight Transient-Based Rate Limiter for Public API Endpoints.
 *
 * @package KMBKLicenseEngine\Api
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RateLimiter {

	/**
	 * Check and increment the per-minute request counter for an IP.
	 *
	 * @param string $ip     Client IP.
	 * @param string $bucket Endpoint bucket.
	 * @return bool True if allowed, false if rate-limited.
	 */
	public static function allow( string $ip, string $bucket = 'api' ): bool {
		$limit = max( 10, (int) kmbk_license_engine()->get_setting( 'rate_limit_per_minute', 60 ) );
		$key   = 'kmbkle_rl_' . md5( $bucket . '|' . ( $ip ?: 'unknown' ) );
		$count = (int) get_transient( $key );

		if ( $count >= $limit ) {
			return false;
		}

		set_transient( $key, $count + 1, MINUTE_IN_SECONDS );
		return true;
	}
}
