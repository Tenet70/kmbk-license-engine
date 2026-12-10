<?php
/**
 * Domain Normalization, Local/Staging Detection, Multisite Path Handling & Blocklist Engine.
 *
 * @package KMBKLicenseEngine\Security
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DomainHelper {

	/**
	 * Built-in local/staging/dev domain patterns exempted from paid seat counts when enabled.
	 *
	 * @return array<int, string>
	 */
	public static function default_staging_patterns(): array {
		return array(
			'localhost',
			'127.0.0.1',
			'::1',
			'*.local',
			'*.test',
			'*.localhost',
			'*.invalid',
			'*.example',
			'*.dev.cc',
			'staging.*',
			'stage.*',
			'dev.*',
			'test.*',
			'sandbox.*',
			'qa.*',
			'*.staging.*',
			'*.wpengine.com',
			'*.wpenginepowered.com',
			'*.kinsta.cloud',
			'*.instawp.xyz',
			'*.pantheonsite.io',
			'*.cloudwaysapps.com',
			'*.flywheelsites.com',
			'*.flywheelstaging.com',
			'*.siteground.eu',
			'*.myftpupload.com',
			'*.wpstagecoach.com',
			'*.tastewp.com',
			'*.lndo.site',
			'*.ddev.site',
			'*.ngrok.io',
			'*.ngrok-free.app',
		);
	}

	/**
	 * Parse a domain or full site URL into normalized host + optional multisite subdirectory path.
	 *
	 * @return array{domain: string, site_path: string}
	 */
	public static function parse_site( string $input, string $site_url = '' ): array {
		$raw = trim( strtolower( '' !== $site_url ? $site_url : $input ) );
		if ( '' === $raw ) {
			return array(
				'domain'    => '',
				'site_path' => '',
			);
		}

		if ( false === strpos( $raw, '://' ) ) {
			$raw = 'https://' . $raw;
		}

		$host = (string) wp_parse_url( $raw, PHP_URL_HOST );
		$host = (string) preg_replace( '/^www\./', '', $host );
		$host = sanitize_text_field( $host );

		$path = (string) wp_parse_url( $raw, PHP_URL_PATH );
		$path = trim( $path, '/' );
		$path = '' !== $path ? '/' . sanitize_text_field( $path ) : '';

		// If caller sent explicit domain separate from site_url, ensure domain is normalized.
		if ( '' === $host && '' !== $input ) {
			$fallback = false === strpos( $input, '://' ) ? 'https://' . trim( strtolower( $input ) ) : trim( strtolower( $input ) );
			$host     = sanitize_text_field( (string) preg_replace( '/^www\./', '', (string) wp_parse_url( $fallback, PHP_URL_HOST ) ) );
		}

		return array(
			'domain'    => $host,
			'site_path' => $path,
		);
	}

	/**
	 * Check whether a domain matches local/dev/staging patterns.
	 */
	public static function is_staging_or_local( string $domain ): bool {
		if ( empty( kmbk_license_engine()->get_setting( 'exempt_staging_domains', 1 ) ) ) {
			return false;
		}

		$domain = strtolower( trim( $domain ) );
		if ( '' === $domain ) {
			return false;
		}

		// Private IPv4 ranges (10.x, 192.168.x, 172.16-31.x, 127.x).
		if ( filter_var( $domain, FILTER_VALIDATE_IP ) ) {
			$is_public = filter_var( $domain, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
			if ( false === $is_public ) {
				return true;
			}
		}

		$patterns = self::default_staging_patterns();
		$custom   = (string) kmbk_license_engine()->get_setting( 'custom_staging_patterns', '' );
		if ( '' !== trim( $custom ) ) {
			foreach ( preg_split( '/[\r\n,]+/', $custom ) ?: array() as $line ) {
				$line = strtolower( trim( (string) $line ) );
				if ( '' !== $line ) {
					$patterns[] = $line;
				}
			}
		}

		$patterns = (array) apply_filters( 'kmbk_license_engine_staging_patterns', $patterns );

		foreach ( $patterns as $pattern ) {
			if ( self::wildcard_match( $domain, (string) $pattern ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check whether a domain or IP address is on the admin blocklist.
	 */
	public static function is_blocked( string $domain, string $ip = '' ): bool {
		$raw = (string) kmbk_license_engine()->get_setting( 'blocked_domains_ips', '' );
		if ( '' === trim( $raw ) ) {
			return false;
		}

		$domain = strtolower( trim( $domain ) );
		$ip     = trim( $ip );

		foreach ( preg_split( '/[\r\n,]+/', $raw ) ?: array() as $entry ) {
			$entry = strtolower( trim( (string) $entry ) );
			if ( '' === $entry || 0 === strpos( $entry, '#' ) ) {
				continue;
			}
			if ( '' !== $domain && self::wildcard_match( $domain, $entry ) ) {
				return true;
			}
			if ( '' !== $ip && ( $ip === $entry || self::wildcard_match( $ip, $entry ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Simple case-insensitive glob/wildcard matcher supporting `*`.
	 */
	public static function wildcard_match( string $subject, string $pattern ): bool {
		$subject = strtolower( trim( $subject ) );
		$pattern = strtolower( trim( $pattern ) );
		if ( '' === $subject || '' === $pattern ) {
			return false;
		}
		if ( $subject === $pattern ) {
			return true;
		}
		$regex = '/^' . str_replace( '\*', '.*', preg_quote( $pattern, '/' ) ) . '$/i';
		return 1 === preg_match( $regex, $subject );
	}
}
