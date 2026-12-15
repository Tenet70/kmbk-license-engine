<?php
/**
 * Cryptographic Payload Signer (Ed25519 via ext-sodium with HMAC-SHA256 fallback).
 *
 * Signs /activate and /verify JSON payloads so distributed plugins can cryptographically
 * verify offline cached license state and prevent wp_options spoofing.
 *
 * @package KMBKLicenseEngine\Security
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CryptoSigner {

	private const OPTION_KEY = 'kmbk_license_engine_signing_keys';

	/**
	 * Ensure a signing keypair exists and return it.
	 *
	 * @return array<string, string>
	 */
	public static function get_keys(): array {
		$stored = get_option( self::OPTION_KEY, array() );
		if ( is_array( $stored ) && ! empty( $stored['alg'] ) && ! empty( $stored['secret'] ) ) {
			return $stored;
		}
		return self::regenerate_keys();
	}

	/**
	 * Generate a fresh Ed25519 keypair (or HMAC secret fallback if sodium is unavailable).
	 *
	 * @return array<string, string>
	 */
	public static function regenerate_keys(): array {
		if ( function_exists( 'sodium_crypto_sign_keypair' ) ) {
			$pair   = sodium_crypto_sign_keypair();
			$secret = base64_encode( sodium_crypto_sign_secretkey( $pair ) );
			$public = base64_encode( sodium_crypto_sign_publickey( $pair ) );
			$keys   = array(
				'alg'        => 'ed25519',
				'public'     => $public,
				'secret'     => $secret,
				'created_at' => gmdate( 'c' ),
			);
		} else {
			$secret = base64_encode( random_bytes( 32 ) );
			$keys   = array(
				'alg'        => 'hmac-sha256',
				'public'     => '',
				'secret'     => $secret,
				'created_at' => gmdate( 'c' ),
			);
		}

		update_option( self::OPTION_KEY, $keys, false );
		return $keys;
	}

	/**
	 * Return the active signing algorithm ('ed25519' or 'hmac-sha256').
	 */
	public static function get_algorithm(): string {
		$keys = self::get_keys();
		return (string) ( $keys['alg'] ?? 'hmac-sha256' );
	}

	/**
	 * Return the base64-encoded Ed25519 public key (empty string when using HMAC fallback).
	 */
	public static function get_public_key(): string {
		$keys = self::get_keys();
		return (string) ( $keys['public'] ?? '' );
	}

	/**
	 * Build deterministic canonical string for a license payload.
	 *
	 * @param array<string, mixed> $payload License payload.
	 */
	public static function canonical_message( array $payload ): string {
		$entitlements = is_array( $payload['entitlements'] ?? null ) ? $payload['entitlements'] : array();
		sort( $entitlements );

		$covered = is_array( $payload['covered_products'] ?? null ) ? $payload['covered_products'] : array();
		sort( $covered );

		$parts = array(
			! empty( $payload['valid'] ) ? '1' : '0',
			strtoupper( (string) ( $payload['license_key'] ?? '' ) ),
			strtolower( (string) ( $payload['product'] ?? '' ) ),
			strtolower( (string) ( $payload['tier'] ?? '' ) ),
			implode( ',', $entitlements ),
			implode( ',', $covered ),
			strtolower( (string) ( $payload['domain'] ?? '' ) ),
			(string) ( $payload['instance_id'] ?? '' ),
			(string) ( $payload['expires_at'] ?? '' ),
			(string) ( $payload['checked_at'] ?? '' ),
			strtolower( (string) ( $payload['status'] ?? '' ) ),
			! empty( $payload['pro_active'] ) ? '1' : '0',
			! empty( $payload['updates_enabled'] ) ? '1' : '0',
			(string) ( $payload['grace_ends_at'] ?? '' ),
		);

		return implode( '|', $parts );
	}

	/**
	 * Sign a license response payload and return it with `signature` and `signature_alg` fields.
	 *
	 * @param array<string, mixed> $payload License payload.
	 * @return array<string, mixed>
	 */
	public static function sign_payload( array $payload ): array {
		$keys    = self::get_keys();
		$alg     = (string) ( $keys['alg'] ?? 'hmac-sha256' );
		$message = self::canonical_message( $payload );

		if ( 'ed25519' === $alg && function_exists( 'sodium_crypto_sign_detached' ) ) {
			$secret_raw = base64_decode( (string) $keys['secret'], true );
			if ( is_string( $secret_raw ) && strlen( $secret_raw ) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES ) {
				$sig                      = sodium_crypto_sign_detached( $message, $secret_raw );
				$payload['signature']     = base64_encode( $sig );
				$payload['signature_alg'] = 'ed25519';
				return $payload;
			}
		}

		$hmac                     = hash_hmac( 'sha256', $message, (string) ( $keys['secret'] ?? wp_salt( 'auth' ) ) );
		$payload['signature']     = $hmac;
		$payload['signature_alg'] = 'hmac-sha256';
		return $payload;
	}

	/**
	 * Verify an Ed25519 signed payload with a base64 public key.
	 *
	 * @param array<string, mixed> $payload    Payload containing `signature`.
	 * @param string               $public_b64 Base64-encoded Ed25519 public key.
	 */
	public static function verify_ed25519( array $payload, string $public_b64 ): bool {
		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return false;
		}
		$sig_b64 = (string) ( $payload['signature'] ?? '' );
		if ( '' === $sig_b64 || '' === $public_b64 ) {
			return false;
		}
		$sig = base64_decode( $sig_b64, true );
		$pub = base64_decode( $public_b64, true );
		if ( ! is_string( $sig ) || ! is_string( $pub ) ) {
			return false;
		}
		if ( strlen( $sig ) !== SODIUM_CRYPTO_SIGN_BYTES || strlen( $pub ) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ) {
			return false;
		}
		return sodium_crypto_sign_verify_detached( $sig, self::canonical_message( $payload ), $pub );
	}
}
