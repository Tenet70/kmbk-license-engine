<?php
/**
 * Repository for Software License Keys.
 *
 * @package KMBKLicenseEngine\Database
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LicenseRepository {

	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'kmbkle_licenses';
	}

	/**
	 * Generate a cryptographically random formatted key.
	 *
	 * Supports custom format patterns such as:
	 *   {PREFIX}-XXXX-XXXX-XXXX-XXXX  (default)
	 *   PRO-AAAA-9999-XXXX
	 * Placeholders: {PREFIX} = product prefix, X = alphanumeric, A = uppercase letter, 9 = digit.
	 */
	public static function generate_key( string $prefix = 'KMBK', string $format = '' ): string {
		$alnum  = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
		$alpha  = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
		$digits = '23456789';
		$prefix = strtoupper( (string) preg_replace( '/[^A-Z0-9]/i', '', $prefix ) ) ?: 'KMBK';
		$prefix = substr( $prefix, 0, 12 );

		$format = trim( $format );
		if ( '' === $format ) {
			$format = '{PREFIX}-XXXX-XXXX-XXXX-XXXX';
		}

		// Protect literal prefix token with a single-byte sentinel that cannot collide with X/A/9 placeholders.
		$sentinel = "\x01";
		$work     = str_ireplace( '{PREFIX}', $sentinel, $format );
		$out      = '';
		$len      = strlen( $work );

		for ( $i = 0; $i < $len; $i++ ) {
			$ch = $work[ $i ];
			if ( $sentinel === $ch ) {
				$out .= $prefix;
			} elseif ( 'X' === $ch ) {
				$out .= $alnum[ random_int( 0, strlen( $alnum ) - 1 ) ];
			} elseif ( 'A' === $ch ) {
				$out .= $alpha[ random_int( 0, strlen( $alpha ) - 1 ) ];
			} elseif ( '9' === $ch ) {
				$out .= $digits[ random_int( 0, strlen( $digits ) - 1 ) ];
			} else {
				$out .= $ch;
			}
		}

		return strtoupper( $out );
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
	 * Find all licenses tied to a subscription reference (WooCommerce Subscription / Stripe sub_ / PayPal I-).
	 *
	 * @return array<int, object>
	 */
	public function find_by_subscription_ref( string $subscription_ref ): array {
		$subscription_ref = sanitize_text_field( trim( $subscription_ref ) );
		if ( '' === $subscription_ref ) {
			return array();
		}
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE subscription_ref = %s ORDER BY id ASC', $table, $subscription_ref )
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
	 * Find all licenses matching an email address (used by passwordless Customer Portal magic links).
	 *
	 * @return array<int, object>
	 */
	public function get_for_email( string $email ): array {
		$email = sanitize_email( $email );
		if ( ! is_email( $email ) ) {
			return array();
		}
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE customer_email != '' AND LOWER(customer_email) = LOWER(%s) ORDER BY id DESC",
				$table,
				$email
			)
		);
		return is_array( $rows ) ? array_map( array( $this, 'hydrate' ), $rows ) : array();
	}

	/**
	 * Check whether a trial license has already been issued for a product + email or domain.
	 */
	public function has_existing_trial( int $product_id, string $email, string $domain ): bool {
		global $wpdb;
		$table = $this->table();
		$acts  = $wpdb->prefix . 'kmbkle_activations';

		if ( '' !== $email ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$by_email = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE product_id = %d AND is_trial = 1 AND LOWER(customer_email) = LOWER(%s)',
					$table,
					$product_id,
					sanitize_email( $email )
				)
			);
			if ( $by_email > 0 ) {
				return true;
			}
		}

		if ( '' !== $domain ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$by_domain = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i l INNER JOIN %i a ON a.license_id = l.id WHERE l.product_id = %d AND l.is_trial = 1 AND a.domain = %s',
					$table,
					$acts,
					$product_id,
					strtolower( trim( $domain ) )
				)
			);
			if ( $by_domain > 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Query licenses with optional filters (product_id, status, search, filter, limit, offset).
	 *
	 * @param array<string, mixed> $args Filters.
	 * @return array<int, object>
	 */
	public function query( array $args = array() ): array {
		$res = $this->query_with_total( $args );
		return $res['items'];
	}

	/**
	 * Query licenses with total row count for pagination.
	 *
	 * @param array<string, mixed> $args Filters: product_id, status, search, filter (trial|expiring_30d|lifetime), limit, offset.
	 * @return array{items: array<int, object>, total: int}
	 */
	public function query_with_total( array $args = array() ): array {
		global $wpdb;
		$table      = $this->table();
		$product_id = ! empty( $args['product_id'] ) ? (int) $args['product_id'] : 0;
		$status     = ! empty( $args['status'] ) ? sanitize_key( (string) $args['status'] ) : '';
		$search     = ! empty( $args['search'] ) ? sanitize_text_field( (string) $args['search'] ) : '';
		$filter     = ! empty( $args['filter'] ) ? sanitize_key( (string) $args['filter'] ) : '';
		$like       = '' !== $search ? '%' . $wpdb->esc_like( $search ) . '%' : '';
		$limit      = max( 1, (int) ( $args['limit'] ?? 50 ) );
		$offset     = max( 0, (int) ( $args['offset'] ?? 0 ) );

		$filter_mode = in_array( $filter, array( 'trial', 'lifetime', 'expiring_30d' ), true ) ? $filter : '';
		$now         = current_time( 'mysql', true );
		$in_30d      = gmdate( 'Y-m-d H:i:s', time() + ( 30 * DAY_IN_SECONDS ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin licenses table.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				WHERE ( %d = 0 OR product_id = %d )
					AND ( %s = '' OR status = %s )
					AND ( %s = '' OR license_key LIKE %s OR customer_email LIKE %s OR customer_name LIKE %s OR order_ref LIKE %s OR subscription_ref LIKE %s )
					AND (
						%s = ''
						OR ( %s = 'trial' AND is_trial = 1 )
						OR ( %s = 'lifetime' AND ( expires_at IS NULL OR expires_at = '0000-00-00 00:00:00' ) )
						OR ( %s = 'expiring_30d' AND status = 'active' AND expires_at IS NOT NULL AND expires_at != '0000-00-00 00:00:00' AND expires_at > %s AND expires_at <= %s )
					)",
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
				$like,
				$filter_mode,
				$filter_mode,
				$filter_mode,
				$filter_mode,
				$now,
				$in_30d
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin licenses table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				WHERE ( %d = 0 OR product_id = %d )
					AND ( %s = '' OR status = %s )
					AND ( %s = '' OR license_key LIKE %s OR customer_email LIKE %s OR customer_name LIKE %s OR order_ref LIKE %s OR subscription_ref LIKE %s )
					AND (
						%s = ''
						OR ( %s = 'trial' AND is_trial = 1 )
						OR ( %s = 'lifetime' AND ( expires_at IS NULL OR expires_at = '0000-00-00 00:00:00' ) )
						OR ( %s = 'expiring_30d' AND status = 'active' AND expires_at IS NOT NULL AND expires_at != '0000-00-00 00:00:00' AND expires_at > %s AND expires_at <= %s )
					)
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
				$like,
				$filter_mode,
				$filter_mode,
				$filter_mode,
				$filter_mode,
				$now,
				$in_30d,
				$limit,
				$offset
			)
		);

		return array(
			'items' => is_array( $rows ) ? array_map( array( $this, 'hydrate' ), $rows ) : array(),
			'total' => $total,
		);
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

	public function count_expiring_soon( int $days = 30 ): int {
		global $wpdb;
		$table  = $this->table();
		$now    = current_time( 'mysql', true );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() + ( max( 1, $days ) * DAY_IN_SECONDS ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE status = 'active' AND expires_at IS NOT NULL AND expires_at != '0000-00-00 00:00:00' AND expires_at > %s AND expires_at <= %s",
				$table,
				$now,
				$cutoff
			)
		);
	}

	public function count_trials(): int {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE is_trial = 1', $table ) );
	}

	/**
	 * Fetch active/recently-expired licenses with expiration dates set (for automated renewal reminders).
	 *
	 * @return array<int, object>
	 */
	public function get_candidates_for_reminders(): array {
		global $wpdb;
		$table  = $this->table();
		$oldest = gmdate( 'Y-m-d H:i:s', time() - ( 35 * DAY_IN_SECONDS ) );
		$newest = gmdate( 'Y-m-d H:i:s', time() + ( 45 * DAY_IN_SECONDS ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				WHERE status IN ('active', 'expired')
					AND customer_email != ''
					AND expires_at IS NOT NULL
					AND expires_at != '0000-00-00 00:00:00'
					AND expires_at BETWEEN %s AND %s
				ORDER BY expires_at ASC LIMIT 500",
				$table,
				$oldest,
				$newest
			)
		);

		return is_array( $rows ) ? array_map( array( $this, 'hydrate' ), $rows ) : array();
	}

	/**
	 * Issue a new license key.
	 *
	 * @param array<string, mixed> $data License fields.
	 * @return object|\WP_Error Newly created license object.
	 */
	public function create( array $data ) {
		global $wpdb;

		$product_id = absint( $data['product_id'] ?? 0 );
		$product    = $product_id ? kmbk_license_engine()->products->find( $product_id ) : null;
		if ( ! $product ) {
			return new \WP_Error( 'kmbkle_invalid_product', __( 'A valid product is required to issue a license.', 'kmbk-license-engine' ) );
		}

		$raw_prefix = isset( $data['key_prefix'] ) && '' !== trim( (string) $data['key_prefix'] )
			? (string) $data['key_prefix']
			: (string) $product->key_prefix;
		$prefix     = '' !== trim( $raw_prefix )
			? $raw_prefix
			: (string) kmbk_license_engine()->get_setting( 'key_prefix', 'KMBK' );
		$format     = isset( $data['key_format'] ) && '' !== trim( (string) $data['key_format'] )
			? (string) $data['key_format']
			: (string) $product->key_format;
		$key    = ! empty( $data['license_key'] )
			? strtoupper( sanitize_text_field( (string) $data['license_key'] ) )
			: self::generate_key( $prefix, $format );

		// If caller supplied an explicit key (e.g., CSV import) and it already exists, fail gracefully instead of silently mutating.
		if ( ! empty( $data['license_key'] ) && $this->find_by_key( $key ) ) {
			return new \WP_Error( 'kmbkle_duplicate_key', __( 'License key already exists.', 'kmbk-license-engine' ) );
		}

		while ( $this->find_by_key( $key ) ) {
			$key = self::generate_key( $prefix, $format );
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
		if ( isset( $data['entitlements'] ) && '' !== $data['entitlements'] && array() !== $data['entitlements'] ) {
			$entitlements = is_array( $data['entitlements'] )
				? array_values( array_filter( array_map( 'sanitize_key', $data['entitlements'] ) ) )
				: array_values( array_filter( array_map( 'sanitize_key', explode( ',', (string) $data['entitlements'] ) ) ) );
		}

		$allowed_products = array();
		if ( isset( $data['allowed_products'] ) ) {
			$raw_allowed = is_array( $data['allowed_products'] )
				? $data['allowed_products']
				: explode( ',', (string) $data['allowed_products'] );
			foreach ( $raw_allowed as $ap ) {
				$ap = trim( (string) $ap );
				if ( '' !== $ap ) {
					$allowed_products[] = '*' === $ap ? '*' : sanitize_title( $ap );
				}
			}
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
			'license_key'      => $key,
			'product_id'       => $product->id,
			'user_id'          => $user_id,
			'customer_name'    => sanitize_text_field( (string) ( $data['customer_name'] ?? '' ) ),
			'customer_email'   => $email,
			'tier'             => sanitize_key( (string) ( $data['tier'] ?? $product->default_tier ) ) ?: 'pro',
			'entitlements'     => wp_json_encode( $entitlements ),
			'allowed_products' => wp_json_encode( array_values( array_unique( $allowed_products ) ) ),
			'status'           => sanitize_key( (string) ( $data['status'] ?? 'active' ) ) ?: 'active',
			'max_sites'        => isset( $data['max_sites'] ) ? max( 0, (int) $data['max_sites'] ) : (int) $product->default_max_sites,
			'is_trial'         => ! empty( $data['is_trial'] ) ? 1 : 0,
			'beta_opt_in'      => ! empty( $data['beta_opt_in'] ) ? 1 : 0,
			'order_ref'        => sanitize_text_field( (string) ( $data['order_ref'] ?? '' ) ),
			'subscription_ref' => sanitize_text_field( (string) ( $data['subscription_ref'] ?? '' ) ),
			'source'           => sanitize_key( (string) ( $data['source'] ?? 'manual' ) ),
			'notes'            => sanitize_textarea_field( (string) ( $data['notes'] ?? '' ) ),
			'reminder_flags'   => '',
			'expires_at'       => $expires_at,
			'created_at'       => $now,
			'updated_at'       => $now,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom plugin table.
		$ok = $wpdb->insert( $this->table(), $insert );
		if ( false === $ok ) {
			return new \WP_Error( 'kmbkle_db_error', __( 'Could not create license key.', 'kmbk-license-engine' ) );
		}

		$license = $this->find( (int) $wpdb->insert_id );
		do_action( 'kmbk_license_engine_license_created', $license );

		return $license;
	}

	/**
	 * Update license status, expiration, seat limits, entitlements, subscription ref, notes, etc.
	 *
	 * @param int                  $id   License ID.
	 * @param array<string, mixed> $data Fields to update.
	 */
	public function update( int $id, array $data ): bool {
		global $wpdb;

		$before = $this->find( $id );
		if ( ! $before ) {
			return false;
		}

		$update = array( 'updated_at' => current_time( 'mysql', true ) );
		$fields = array(
			'status',
			'tier',
			'max_sites',
			'expires_at',
			'customer_name',
			'customer_email',
			'user_id',
			'order_ref',
			'subscription_ref',
			'notes',
			'is_trial',
			'beta_opt_in',
			'reminder_flags',
		);
		foreach ( $fields as $f ) {
			if ( array_key_exists( $f, $data ) ) {
				$update[ $f ] = $data[ $f ];
			}
		}

		if ( isset( $data['entitlements'] ) ) {
			$ents                   = is_array( $data['entitlements'] )
				? array_values( array_filter( array_map( 'sanitize_key', $data['entitlements'] ) ) )
				: array_values( array_filter( array_map( 'sanitize_key', explode( ',', (string) $data['entitlements'] ) ) ) );
			$update['entitlements'] = wp_json_encode( $ents );
		}

		if ( isset( $data['allowed_products'] ) ) {
			$raw_ap = is_array( $data['allowed_products'] )
				? $data['allowed_products']
				: explode( ',', (string) $data['allowed_products'] );
			$clean_ap = array();
			foreach ( $raw_ap as $ap ) {
				$ap = trim( (string) $ap );
				if ( '' !== $ap ) {
					$clean_ap[] = '*' === $ap ? '*' : sanitize_title( $ap );
				}
			}
			$update['allowed_products'] = wp_json_encode( array_values( array_unique( $clean_ap ) ) );
		}

		// Re-link user_id if customer_email changed and user_id wasn't explicitly set.
		if ( isset( $update['customer_email'] ) && ! array_key_exists( 'user_id', $data ) ) {
			$wp_user = get_user_by( 'email', sanitize_email( (string) $update['customer_email'] ) );
			if ( $wp_user ) {
				$update['user_id'] = $wp_user->ID;
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$ok = false !== $wpdb->update( $this->table(), $update, array( 'id' => $id ) );
		if ( $ok ) {
			$after = $this->find( $id );
			if ( $after ) {
				do_action( 'kmbk_license_engine_license_updated', $after, $before );
				if ( $before->status !== $after->status ) {
					do_action( 'kmbk_license_engine_license_status_changed', $after, $before->status, $after->status );
				}
			}
		}

		return $ok;
	}

	/**
	 * Extend a license's expiration by $days (from current expiry if future, else from now) and reactivate.
	 */
	public function extend_expiration( int $id, int $days ): bool {
		$license = $this->find( $id );
		if ( ! $license || $days <= 0 ) {
			return false;
		}

		$base = time();
		if ( ! empty( $license->expires_at ) && '0000-00-00 00:00:00' !== $license->expires_at ) {
			$existing_ts = strtotime( (string) $license->expires_at );
			if ( $existing_ts && $existing_ts > $base ) {
				$base = $existing_ts;
			}
		}

		$new_expiry = gmdate( 'Y-m-d H:i:s', $base + ( $days * DAY_IN_SECONDS ) );
		$ok         = $this->update(
			$id,
			array(
				'expires_at'     => $new_expiry,
				'status'         => 'active',
				'is_trial'       => 0,
				'reminder_flags' => '',
			)
		);

		if ( $ok ) {
			$updated = $this->find( $id );
			if ( $updated ) {
				do_action( 'kmbk_license_engine_license_renewed', $updated, $days );
			}
		}

		return $ok;
	}

	/**
	 * Upgrade or switch an existing license key in place (tier, max_sites, entitlements, optional validity extension).
	 *
	 * @param array<string, mixed> $changes Fields to upgrade (tier, max_sites, entitlements, validity_days, lifetime).
	 */
	public function upgrade( int $id, array $changes ): bool {
		$license = $this->find( $id );
		if ( ! $license ) {
			return false;
		}

		$update = array(
			'status'   => 'active',
			'is_trial' => 0,
		);
		if ( ! empty( $changes['tier'] ) ) {
			$update['tier'] = sanitize_key( (string) $changes['tier'] );
		}
		if ( isset( $changes['max_sites'] ) ) {
			$update['max_sites'] = max( 0, (int) $changes['max_sites'] );
		}
		if ( isset( $changes['entitlements'] ) && ! empty( $changes['entitlements'] ) ) {
			$update['entitlements'] = $changes['entitlements'];
		}
		if ( ! empty( $changes['lifetime'] ) || ( isset( $changes['validity_days'] ) && 0 === (int) $changes['validity_days'] ) ) {
			$update['expires_at']     = null;
			$update['reminder_flags'] = '';
		} elseif ( ! empty( $changes['validity_days'] ) && (int) $changes['validity_days'] > 0 ) {
			$base = time();
			if ( ! empty( $license->expires_at ) && strtotime( (string) $license->expires_at ) > $base ) {
				$base = (int) strtotime( (string) $license->expires_at );
			}
			$update['expires_at']     = gmdate( 'Y-m-d H:i:s', $base + ( (int) $changes['validity_days'] * DAY_IN_SECONDS ) );
			$update['reminder_flags'] = '';
		}

		$ok = $this->update( $id, $update );
		if ( $ok ) {
			$updated = $this->find( $id );
			if ( $updated ) {
				do_action( 'kmbk_license_engine_license_upgraded', $updated, $license );
			}
		}

		return $ok;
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
		kmbk_license_engine()->activations->delete_for_license( $id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		return false !== $wpdb->delete( $this->table(), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Evaluate a license's effective lifecycle state, accounting for the configurable
	 * Expiry Grace Period and Free-Tier Fallback settings.
	 *
	 * @return array{
	 *   status: string,
	 *   valid: bool,
	 *   pro_active: bool,
	 *   updates_enabled: bool,
	 *   grace_ends_at: ?string,
	 *   in_grace_period: bool,
	 *   is_fallback: bool
	 * }
	 */
	public function evaluate_lifecycle( object $license ): array {
		$raw_status = (string) ( $license->status ?? 'active' );
		if ( in_array( $raw_status, array( 'suspended', 'revoked' ), true ) ) {
			return array(
				'status'          => $raw_status,
				'valid'           => false,
				'pro_active'      => false,
				'updates_enabled' => false,
				'grace_ends_at'   => null,
				'in_grace_period' => false,
				'is_fallback'     => false,
			);
		}

		$has_expiry = ! empty( $license->expires_at ) && '0000-00-00 00:00:00' !== (string) $license->expires_at;
		$now        = time();

		if ( ! $has_expiry ) {
			$active = ( 'active' === $raw_status );
			return array(
				'status'          => $active ? 'active' : $raw_status,
				'valid'           => $active,
				'pro_active'      => $active,
				'updates_enabled' => $active,
				'grace_ends_at'   => null,
				'in_grace_period' => false,
				'is_fallback'     => false,
			);
		}

		$expires_ts = strtotime( (string) $license->expires_at . ' UTC' );
		if ( false === $expires_ts ) {
			$expires_ts = strtotime( (string) $license->expires_at ) ?: 0;
		}

		if ( 'active' === $raw_status && $expires_ts > $now ) {
			return array(
				'status'          => 'active',
				'valid'           => true,
				'pro_active'      => true,
				'updates_enabled' => true,
				'grace_ends_at'   => null,
				'in_grace_period' => false,
				'is_fallback'     => false,
			);
		}

		$grace_days    = max( 0, (int) kmbk_license_engine()->get_setting( 'expiry_grace_days', 14 ) );
		$free_fallback = ! empty( kmbk_license_engine()->get_setting( 'expiry_free_fallback', 1 ) );
		$grace_ends_ts = $expires_ts > 0 ? ( $expires_ts + ( $grace_days * DAY_IN_SECONDS ) ) : 0;
		$grace_ends_at = ( $grace_days > 0 && $grace_ends_ts > 0 ) ? gmdate( 'Y-m-d H:i:s', $grace_ends_ts ) : null;

		if ( $grace_days > 0 && $grace_ends_ts > $now ) {
			return array(
				'status'          => 'grace_period',
				'valid'           => true,
				'pro_active'      => true,
				'updates_enabled' => true,
				'grace_ends_at'   => $grace_ends_at,
				'in_grace_period' => true,
				'is_fallback'     => false,
			);
		}

		if ( $free_fallback ) {
			return array(
				'status'          => 'expired_fallback',
				'valid'           => false,
				'pro_active'      => false,
				'updates_enabled' => false,
				'grace_ends_at'   => $grace_ends_at,
				'in_grace_period' => false,
				'is_fallback'     => true,
			);
		}

		return array(
			'status'          => 'expired',
			'valid'           => false,
			'pro_active'      => false,
			'updates_enabled' => false,
			'grace_ends_at'   => $grace_ends_at,
			'in_grace_period' => false,
			'is_fallback'     => false,
		);
	}

	/**
	 * Check whether a license currently grants active Pro access (active or within grace period).
	 */
	public function is_valid( object $license ): bool {
		$lifecycle = $this->evaluate_lifecycle( $license );
		return ! empty( $lifecycle['pro_active'] );
	}

	/**
	 * Daily cron: mark licenses past their expiry + grace period as 'expired' without purging site activations.
	 */
	public function expire_overdue(): void {
		global $wpdb;
		$table      = $this->table();
		$grace_days = max( 0, (int) kmbk_license_engine()->get_setting( 'expiry_grace_days', 14 ) );
		$cutoff     = gmdate( 'Y-m-d H:i:s', time() - ( $grace_days * DAY_IN_SECONDS ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE status = 'active' AND expires_at IS NOT NULL AND expires_at != '0000-00-00 00:00:00' AND expires_at <= %s LIMIT 500",
				$table,
				$cutoff
			)
		);

		if ( is_array( $ids ) ) {
			foreach ( $ids as $lid ) {
				$this->set_status( (int) $lid, 'expired' );
			}
		}
	}

	private function hydrate( object $row ): object {
		$row->id               = (int) $row->id;
		$row->product_id       = (int) $row->product_id;
		$row->user_id          = (int) $row->user_id;
		$row->max_sites        = (int) $row->max_sites;
		$row->is_trial         = (int) ( $row->is_trial ?? 0 );
		$row->beta_opt_in      = (int) ( $row->beta_opt_in ?? 0 );
		$row->subscription_ref = (string) ( $row->subscription_ref ?? '' );
		$row->notes            = (string) ( $row->notes ?? '' );
		$row->reminder_flags   = (string) ( $row->reminder_flags ?? '' );

		$decoded           = json_decode( (string) ( $row->entitlements ?? '' ), true );
		$row->entitlements = is_array( $decoded ) ? $decoded : array();

		$allowed               = json_decode( (string) ( $row->allowed_products ?? '' ), true );
		$row->allowed_products = is_array( $allowed ) ? $allowed : array();

		return $row;
	}
}
