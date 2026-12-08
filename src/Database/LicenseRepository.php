<?php
/**
 * Repository for Software License Keys.
 *
 * @package KeyForge\Database
 */

declare(strict_types=1);

namespace KeyForge\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LicenseRepository {

	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'kf_licenses';
	}

	/**
	 * Generate a cryptographically random formatted key: PREFIX-XXXX-XXXX-XXXX-XXXX
	 */
	public static function generate_key( string $prefix = 'KF' ): string {
		$alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // Unambiguous chars (no 0/O/1/I).
		$prefix   = strtoupper( preg_replace( '/[^A-Z0-9]/', '', $prefix ) ) ?: 'KF';
		$segments = array( substr( $prefix, 0, 12 ) );

		for ( $s = 0; $s < 4; $s++ ) {
			$chunk = '';
			for ( $i = 0; $i < 4; $i++ ) {
				$chunk .= $alphabet[ random_int( 0, strlen( $alphabet ) - 1 ) ];
			}
			$segments[] = $chunk;
		}

		return implode( '-', $segments );
	}

	public function find( int $id ): ?object {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ) );
		return $row ? $this->hydrate( $row ) : null;
	}

	public function find_by_key( string $license_key ): ?object {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE license_key = %s LIMIT 1', $table, strtoupper( trim( $license_key ) ) )
		);
		return $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * Find all licenses associated with an order reference (idempotency for WooCommerce/Stripe/PayPal).
	 *
	 * @return array<int, object>
	 */
	public function find_by_order_ref( string $order_ref ): array {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE order_ref = %s ORDER BY id ASC', $table, sanitize_text_field( $order_ref ) )
		);
		return is_array( $rows ) ? array_map( array( $this, 'hydrate' ), $rows ) : array();
	}

	/**
	 * Find licenses belonging to a WordPress user (by user_id OR matching email).
	 *
	 * @return array<int, object>
	 */
	public function get_for_user( \WP_User $user ): array {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE user_id = %d OR (customer_email != '' AND LOWER(customer_email) = LOWER(%s)) ORDER BY id DESC",
				$table,
				$user->ID,
				$user->user_email
			)
		);
		return is_array( $rows ) ? array_map( array( $this, 'hydrate' ), $rows ) : array();
	}

	/**
	 * Query licenses with optional filters.
	 *
	 * @param array<string, mixed> $args Filters: product_id, status, search, limit, offset.
	 * @return array<int, object>
	 */
	public function query( array $args = array() ): array {
		global $wpdb;
		$table      = $this->table();
		$product_id = ! empty( $args['product_id'] ) ? (int) $args['product_id'] : 0;
		$status     = ! empty( $args['status'] ) ? sanitize_key( (string) $args['status'] ) : '';
		$search     = ! empty( $args['search'] ) ? sanitize_text_field( (string) $args['search'] ) : '';
		$like       = '' !== $search ? '%' . $wpdb->esc_like( $search ) . '%' : '';
		$limit      = max( 1, (int) ( $args['limit'] ?? 50 ) );
		$offset     = max( 0, (int) ( $args['offset'] ?? 0 ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				WHERE ( %d = 0 OR product_id = %d )
					AND ( %s = '' OR status = %s )
					AND ( %s = '' OR license_key LIKE %s OR customer_email LIKE %s OR customer_name LIKE %s OR order_ref LIKE %s )
				ORDER BY id DESC LIMIT %d OFFSET %d",
				$table,
				$product_id,
				$product_id,
				$status,
				$status,
				$search,
				$like,
				$like,
				$like,
				$like,
				$limit,
				$offset
			)
		);
		return is_array( $rows ) ? array_map( array( $this, 'hydrate' ), $rows ) : array();
	}

	public function count( string $status = '' ): int {
		global $wpdb;
		$table = $this->table();
		if ( '' !== $status ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', $table, sanitize_key( $status ) ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
	}

	/**
	 * Issue a new license key.
	 *
	 * @param array<string, mixed> $data License fields.
	 * @return object|\WP_Error Newly created license object.
	 */
	public function create( array $data ) {
		global $wpdb;

		$free_limit = keyforge()->get_license_limit();
		if ( $free_limit > 0 && $this->count() >= $free_limit ) {
			return new \WP_Error(
				'kf_free_limit_reached',
				sprintf(
					/* translators: %d: maximum license keys allowed in Free edition */
					__( 'KeyForge Free is limited to %d license keys. Delete an unused key or upgrade to KeyForge Pro for unlimited licenses.', 'keyforge' ),
					$free_limit
				)
			);
		}

		$product_id = absint( $data['product_id'] ?? 0 );
		$product    = $product_id ? keyforge()->products->find( $product_id ) : null;
		if ( ! $product ) {
			return new \WP_Error( 'kf_invalid_product', __( 'A valid product is required to issue a license.', 'keyforge' ) );
		}

		$prefix = (string) ( $data['key_prefix'] ?? $product->key_prefix ?: keyforge()->get_setting( 'key_prefix', 'KF' ) );
		$key    = ! empty( $data['license_key'] ) ? strtoupper( sanitize_text_field( (string) $data['license_key'] ) ) : self::generate_key( $prefix );

		while ( $this->find_by_key( $key ) ) {
			$key = self::generate_key( $prefix );
		}

		$expires_at = null;
		if ( array_key_exists( 'expires_at', $data ) ) {
			$expires_at = $data['expires_at'] ?: null;
		} elseif ( isset( $data['validity_days'] ) ) {
			$days = (int) $data['validity_days'];
			if ( $days > 0 ) {
				$expires_at = gmdate( 'Y-m-d H:i:s', time() + ( $days * DAY_IN_SECONDS ) );
			}
		} elseif ( (int) $product->default_validity_days > 0 ) {
			$expires_at = gmdate( 'Y-m-d H:i:s', time() + ( (int) $product->default_validity_days * DAY_IN_SECONDS ) );
		}

		$entitlements = $product->entitlements;
		if ( isset( $data['entitlements'] ) ) {
			$entitlements = is_array( $data['entitlements'] )
				? array_values( array_filter( array_map( 'sanitize_key', $data['entitlements'] ) ) )
				: array_values( array_filter( array_map( 'sanitize_key', explode( ',', (string) $data['entitlements'] ) ) ) );
		}

		$email   = sanitize_email( (string) ( $data['customer_email'] ?? '' ) );
		$user_id = absint( $data['user_id'] ?? 0 );
		if ( 0 === $user_id && '' !== $email ) {
			$wp_user = get_user_by( 'email', $email );
			if ( $wp_user ) {
				$user_id = $wp_user->ID;
			}
		}

		$now    = current_time( 'mysql', true );
		$insert = array(
			'license_key'    => $key,
			'product_id'     => $product->id,
			'user_id'        => $user_id,
			'customer_name'  => sanitize_text_field( (string) ( $data['customer_name'] ?? '' ) ),
			'customer_email' => $email,
			'tier'           => sanitize_key( (string) ( $data['tier'] ?? $product->default_tier ) ) ?: 'pro',
			'entitlements'   => wp_json_encode( $entitlements ),
			'status'         => sanitize_key( (string) ( $data['status'] ?? 'active' ) ) ?: 'active',
			'max_sites'      => isset( $data['max_sites'] ) ? max( 0, (int) $data['max_sites'] ) : (int) $product->default_max_sites,
			'order_ref'      => sanitize_text_field( (string) ( $data['order_ref'] ?? '' ) ),
			'source'         => sanitize_key( (string) ( $data['source'] ?? 'manual' ) ),
			'expires_at'     => $expires_at,
			'created_at'     => $now,
			'updated_at'     => $now,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom plugin table.
		$ok = $wpdb->insert( $this->table(), $insert );
		if ( false === $ok ) {
			return new \WP_Error( 'kf_db_error', __( 'Could not create license key.', 'keyforge' ) );
		}

		$license = $this->find( (int) $wpdb->insert_id );
		do_action( 'keyforge_license_created', $license );

		return $license;
	}

	/**
	 * Update license status, expiration, or seat limits.
	 *
	 * @param int                  $id   License ID.
	 * @param array<string, mixed> $data Fields to update.
	 */
	public function update( int $id, array $data ): bool {
		global $wpdb;

		$update = array( 'updated_at' => current_time( 'mysql', true ) );
		$fields = array( 'status', 'tier', 'max_sites', 'expires_at', 'customer_name', 'customer_email' );
		foreach ( $fields as $f ) {
			if ( array_key_exists( $f, $data ) ) {
				$update[ $f ] = $data[ $f ];
			}
		}

		if ( isset( $data['entitlements'] ) && is_array( $data['entitlements'] ) ) {
			$update['entitlements'] = wp_json_encode( $data['entitlements'] );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		return false !== $wpdb->update( $this->table(), $update, array( 'id' => $id ) );
	}

	public function set_status( int $id, string $status ): bool {
		$allowed = array( 'active', 'suspended', 'revoked', 'expired' );
		if ( ! in_array( $status, $allowed, true ) ) {
			return false;
		}
		return $this->update( $id, array( 'status' => $status ) );
	}

	public function delete( int $id ): bool {
		global $wpdb;
		keyforge()->activations->delete_for_license( $id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		return false !== $wpdb->delete( $this->table(), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Check whether a license is currently valid (active and not expired).
	 */
	public function is_valid( object $license ): bool {
		if ( 'active' !== $license->status ) {
			return false;
		}
		if ( ! empty( $license->expires_at ) && '0000-00-00 00:00:00' !== $license->expires_at ) {
			return strtotime( (string) $license->expires_at ) > time();
		}
		return true;
	}

	/**
	 * Daily cron: mark expired licenses as 'expired'.
	 */
	public function expire_overdue(): void {
		global $wpdb;
		$table = $this->table();
		$now   = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status = 'expired', updated_at = %s WHERE status = 'active' AND expires_at IS NOT NULL AND expires_at != '0000-00-00 00:00:00' AND expires_at <= %s",
				$table,
				$now,
				$now
			)
		);
	}

	private function hydrate( object $row ): object {
		$row->id           = (int) $row->id;
		$row->product_id   = (int) $row->product_id;
		$row->user_id      = (int) $row->user_id;
		$row->max_sites    = (int) $row->max_sites;
		$decoded           = json_decode( (string) $row->entitlements, true );
		$row->entitlements = is_array( $decoded ) ? $decoded : array();
		return $row;
	}
}
