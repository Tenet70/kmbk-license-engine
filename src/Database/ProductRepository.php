<?php
/**
 * Repository for Licensed Software Products (WP Plugins, Themes, PHP Apps & Bundles).
 *
 * @package KMBKLicenseEngine\Database
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ProductRepository {

	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'kmbkle_products';
	}

	/**
	 * List all products.
	 *
	 * @return array<int, object>
	 */
	public function all(): array {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC', $table ) );
		return is_array( $rows ) ? array_map( array( $this, 'hydrate' ), $rows ) : array();
	}

	public function find( int $id ): ?object {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ) );
		return $row ? $this->hydrate( $row ) : null;
	}

	public function find_by_slug( string $slug ): ?object {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE slug = %s', $table, sanitize_title( $slug ) ) );
		return $row ? $this->hydrate( $row ) : null;
	}

	public function find_by_wc_product( int $wc_product_id ): ?object {
		if ( $wc_product_id <= 0 ) {
			return null;
		}
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE wc_product_id = %d LIMIT 1', $table, $wc_product_id ) );
		return $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * Match a WooCommerce product/variation ID against either product-level wc_product_id or per-tier variation mappings.
	 *
	 * @return array{product: object, mapping: array<string, mixed>|null}|null
	 */
	public function resolve_wc_item( int $wc_product_id, int $wc_variation_id = 0 ): ?array {
		$all = $this->all();

		// 1. Exact variation mapping takes highest priority.
		if ( $wc_variation_id > 0 ) {
			foreach ( $all as $prod ) {
				foreach ( $prod->tier_mappings as $map ) {
					if ( (int) ( $map['wc_variation_id'] ?? 0 ) === $wc_variation_id ) {
						return array(
							'product' => $prod,
							'mapping' => $map,
						);
					}
				}
			}
		}

		// 2. Check if wc_product_id matches a variation/product ID inside tier_mappings.
		if ( $wc_product_id > 0 ) {
			foreach ( $all as $prod ) {
				foreach ( $prod->tier_mappings as $map ) {
					if ( (int) ( $map['wc_variation_id'] ?? 0 ) === $wc_product_id ) {
						return array(
							'product' => $prod,
							'mapping' => $map,
						);
					}
				}
			}
		}

		// 3. Fallback to product-level wc_product_id.
		$direct = $this->find_by_wc_product( $wc_product_id );
		if ( $direct ) {
			return array(
				'product' => $direct,
				'mapping' => null,
			);
		}

		return null;
	}

	/**
	 * Match a Stripe Price ID against per-tier mappings first, then product-level stripe_price_id.
	 *
	 * @return array{product: object, mapping: array<string, mixed>|null}|null
	 */
	public function resolve_stripe_price( string $stripe_price_id ): ?array {
		$stripe_price_id = trim( sanitize_text_field( $stripe_price_id ) );
		if ( '' === $stripe_price_id ) {
			return null;
		}

		foreach ( $this->all() as $prod ) {
			foreach ( $prod->tier_mappings as $map ) {
				if ( '' !== (string) ( $map['stripe_price_id'] ?? '' ) && (string) $map['stripe_price_id'] === $stripe_price_id ) {
					return array(
						'product' => $prod,
						'mapping' => $map,
					);
				}
			}
		}

		$direct = $this->find_by_stripe_price( $stripe_price_id );
		if ( $direct ) {
			return array(
				'product' => $direct,
				'mapping' => null,
			);
		}

		return null;
	}

	public function find_by_stripe_price( string $stripe_price_id ): ?object {
		if ( '' === trim( $stripe_price_id ) ) {
			return null;
		}
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE stripe_price_id = %s LIMIT 1', $table, sanitize_text_field( $stripe_price_id ) ) );
		return $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * Check whether a license (and its parent product) covers a requested product slug (including bundles & all-access keys).
	 */
	public function license_covers_product( object $license, object $license_product, string $requested_slug ): bool {
		$requested_slug = sanitize_title( $requested_slug );
		if ( '' === $requested_slug || $license_product->slug === $requested_slug ) {
			return true;
		}

		$covered = $this->get_covered_product_slugs( $license, $license_product );
		if ( in_array( '*', $covered, true ) || in_array( 'all', $covered, true ) ) {
			return true;
		}

		return in_array( $requested_slug, $covered, true );
	}

	/**
	 * Return all product slugs unlocked by a license (own product + bundle products + license-level overrides).
	 *
	 * @return array<int, string>
	 */
	public function get_covered_product_slugs( object $license, object $license_product ): array {
		$slugs = array( (string) $license_product->slug );

		if ( ! empty( $license_product->bundle_products ) && is_array( $license_product->bundle_products ) ) {
			foreach ( $license_product->bundle_products as $child ) {
				$child = trim( (string) $child );
				if ( '' !== $child ) {
					$slugs[] = '*' === $child ? '*' : sanitize_title( $child );
				}
			}
		}

		if ( ! empty( $license->allowed_products ) && is_array( $license->allowed_products ) ) {
			foreach ( $license->allowed_products as $extra ) {
				$extra = trim( (string) $extra );
				if ( '' !== $extra ) {
					$slugs[] = '*' === $extra ? '*' : sanitize_title( $extra );
				}
			}
		}

		return array_values( array_unique( $slugs ) );
	}

	/**
	 * Create a product.
	 *
	 * @param array<string, mixed> $data Product attributes.
	 * @return int|\WP_Error
	 */
	public function create( array $data ) {
		global $wpdb;

		$prepared = $this->sanitize( $data );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}

		$prepared['slug']       = $this->ensure_unique_slug( $prepared['slug'] );
		$prepared['created_at'] = current_time( 'mysql', true );
		$prepared['updated_at'] = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom plugin table.
		$ok = $wpdb->insert( $this->table(), $prepared );
		if ( false === $ok ) {
			return new \WP_Error( 'kmbkle_db_error', __( 'Could not create product.', 'kmbk-license-engine' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Update an existing product.
	 *
	 * @param int                  $id   Product ID.
	 * @param array<string, mixed> $data Updated attributes.
	 * @return bool|\WP_Error
	 */
	public function update( int $id, array $data ) {
		global $wpdb;

		$existing = $this->find( $id );
		if ( ! $existing ) {
			return new \WP_Error( 'kmbkle_not_found', __( 'Product not found.', 'kmbk-license-engine' ) );
		}

		$prepared = $this->sanitize( $data, $existing );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}

		if ( $prepared['slug'] !== $existing->slug ) {
			$prepared['slug'] = $this->ensure_unique_slug( $prepared['slug'], $id );
		}

		$prepared['updated_at'] = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$ok = $wpdb->update( $this->table(), $prepared, array( 'id' => $id ) );
		return false !== $ok ? true : new \WP_Error( 'kmbkle_db_error', __( 'Could not update product.', 'kmbk-license-engine' ) );
	}

	public function update_release_file( int $id, string $filename, string $version = '', string $sha256 = '' ): bool {
		global $wpdb;

		$update = array(
			'release_file' => sanitize_file_name( $filename ),
			'updated_at'   => current_time( 'mysql', true ),
		);
		if ( '' !== $version ) {
			$update['latest_version'] = sanitize_text_field( $version );
		}
		if ( '' !== $sha256 ) {
			$update['release_sha256'] = preg_replace( '/[^a-f0-9]/i', '', $sha256 );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		return false !== $wpdb->update( $this->table(), $update, array( 'id' => $id ) );
	}

	public function delete( int $id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		return false !== $wpdb->delete( $this->table(), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Parse tier_mappings from JSON string, textarea lines, or structured array.
	 *
	 * @param mixed $raw Raw tier mappings.
	 * @return array<int, array<string, mixed>>
	 */
	public static function parse_tier_mappings( $raw ): array {
		if ( is_string( $raw ) ) {
			$trim = trim( $raw );
			if ( '' === $trim ) {
				return array();
			}
			$decoded = json_decode( $trim, true );
			if ( is_array( $decoded ) ) {
				$raw = $decoded;
			} else {
				// Also support simple line format: wc_variation_id|stripe_price_id|tier|max_sites|validity_days|entitlements
				$parsed = array();
				foreach ( preg_split( '/\r\n|\r|\n/', $trim ) ?: array() as $line ) {
					$line = trim( (string) $line );
					if ( '' === $line || 0 === strpos( $line, '#' ) ) {
						continue;
					}
					$cols     = array_map( 'trim', explode( '|', $line ) );
					$parsed[] = array(
						'wc_variation_id' => absint( $cols[0] ?? 0 ),
						'stripe_price_id' => sanitize_text_field( (string) ( $cols[1] ?? '' ) ),
						'tier'            => sanitize_key( (string) ( $cols[2] ?? 'pro' ) ) ?: 'pro',
						'max_sites'       => max( 0, (int) ( $cols[3] ?? 1 ) ),
						'validity_days'   => max( 0, (int) ( $cols[4] ?? 365 ) ),
						'entitlements'    => isset( $cols[5] ) ? array_values( array_filter( array_map( 'sanitize_key', explode( ',', (string) $cols[5] ) ) ) ) : array(),
					);
				}
				return $parsed;
			}
		}

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$clean = array();
		foreach ( $raw as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$wc_var = absint( $item['wc_variation_id'] ?? 0 );
			$sp_id  = sanitize_text_field( (string) ( $item['stripe_price_id'] ?? '' ) );
			if ( 0 === $wc_var && '' === $sp_id ) {
				continue;
			}
			$ents = array();
			if ( isset( $item['entitlements'] ) ) {
				$ents = is_array( $item['entitlements'] )
					? array_values( array_filter( array_map( 'sanitize_key', $item['entitlements'] ) ) )
					: array_values( array_filter( array_map( 'sanitize_key', explode( ',', (string) $item['entitlements'] ) ) ) );
			}
			$clean[] = array(
				'wc_variation_id' => $wc_var,
				'stripe_price_id' => $sp_id,
				'tier'            => sanitize_key( (string) ( $item['tier'] ?? 'pro' ) ) ?: 'pro',
				'max_sites'       => max( 0, (int) ( $item['max_sites'] ?? 1 ) ),
				'validity_days'   => max( 0, (int) ( $item['validity_days'] ?? 365 ) ),
				'entitlements'    => $ents,
			);
		}

		return $clean;
	}

	/**
	 * @param array<string, mixed> $data     Raw data.
	 * @param object|null          $existing Existing record.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function sanitize( array $data, ?object $existing = null ) {
		$name = sanitize_text_field( (string) ( $data['name'] ?? ( $existing ? $existing->name : '' ) ) );
		if ( '' === $name ) {
			return new \WP_Error( 'kmbkle_missing_name', __( 'Product name is required.', 'kmbk-license-engine' ) );
		}

		$slug = sanitize_title( (string) ( ! empty( $data['slug'] ) ? $data['slug'] : ( $existing ? $existing->slug : $name ) ) );

		$allowed_types = array( 'plugin', 'theme', 'app', 'bundle' );
		$product_type  = sanitize_key( (string) ( $data['product_type'] ?? ( $existing ? $existing->product_type : 'plugin' ) ) );
		if ( ! in_array( $product_type, $allowed_types, true ) ) {
			$product_type = 'plugin';
		}

		$entitlements = array();
		if ( isset( $data['entitlements'] ) ) {
			if ( is_string( $data['entitlements'] ) ) {
				$entitlements = array_values( array_filter( array_map( 'sanitize_key', explode( ',', $data['entitlements'] ) ) ) );
			} elseif ( is_array( $data['entitlements'] ) ) {
				$entitlements = array_values( array_filter( array_map( 'sanitize_key', $data['entitlements'] ) ) );
			}
		} elseif ( $existing ) {
			$entitlements = $existing->entitlements;
		}

		$bundle_products = array();
		if ( isset( $data['bundle_products'] ) ) {
			$raw_bundle = is_array( $data['bundle_products'] )
				? $data['bundle_products']
				: explode( ',', (string) $data['bundle_products'] );
			foreach ( $raw_bundle as $bp ) {
				$bp = trim( (string) $bp );
				if ( '' !== $bp ) {
					$bundle_products[] = '*' === $bp ? '*' : sanitize_title( $bp );
				}
			}
			$bundle_products = array_values( array_unique( $bundle_products ) );
		} elseif ( $existing ) {
			$bundle_products = $existing->bundle_products;
		}

		$tier_mappings = $existing ? $existing->tier_mappings : array();
		if ( array_key_exists( 'tier_mappings', $data ) ) {
			$tier_mappings = self::parse_tier_mappings( $data['tier_mappings'] );
		}

		$prefix = strtoupper( (string) preg_replace( '/[^A-Z0-9]/i', '', (string) ( $data['key_prefix'] ?? ( $existing ? $existing->key_prefix : 'KMBK' ) ) ) );
		if ( '' === $prefix ) {
			$prefix = 'KMBK';
		}

		return array(
			'slug'                  => $slug ?: 'product',
			'name'                  => $name,
			'product_type'          => $product_type,
			'bundle_products'       => wp_json_encode( $bundle_products ),
			'key_prefix'            => substr( $prefix, 0, 12 ),
			'key_format'            => sanitize_text_field( (string) ( $data['key_format'] ?? ( $existing ? $existing->key_format : '' ) ) ),
			'default_tier'          => sanitize_key( (string) ( $data['default_tier'] ?? ( $existing ? $existing->default_tier : 'pro' ) ) ) ?: 'pro',
			'default_max_sites'     => max( 0, (int) ( $data['default_max_sites'] ?? ( $existing ? $existing->default_max_sites : 1 ) ) ),
			'default_validity_days' => max( 0, (int) ( $data['default_validity_days'] ?? ( $existing ? $existing->default_validity_days : 365 ) ) ),
			'trial_days'            => max( 0, (int) ( $data['trial_days'] ?? ( $existing ? $existing->trial_days : 0 ) ) ),
			'entitlements'          => wp_json_encode( $entitlements ),
			'latest_version'        => sanitize_text_field( (string) ( $data['latest_version'] ?? ( $existing ? $existing->latest_version : '1.0.0' ) ) ),
			'requires_wp'           => sanitize_text_field( (string) ( $data['requires_wp'] ?? ( $existing ? $existing->requires_wp : '6.0' ) ) ),
			'tested_wp'             => sanitize_text_field( (string) ( $data['tested_wp'] ?? ( $existing ? $existing->tested_wp : '6.7' ) ) ),
			'requires_php'          => sanitize_text_field( (string) ( $data['requires_php'] ?? ( $existing ? $existing->requires_php : '7.4' ) ) ),
			'description'           => wp_kses_post( (string) ( $data['description'] ?? ( $existing ? $existing->description : '' ) ) ),
			'changelog'             => wp_kses_post( (string) ( $data['changelog'] ?? ( $existing ? $existing->changelog : '' ) ) ),
			'upgrade_notice'        => sanitize_textarea_field( (string) ( $data['upgrade_notice'] ?? ( $existing ? $existing->upgrade_notice : '' ) ) ),
			'icon_url'              => esc_url_raw( (string) ( $data['icon_url'] ?? ( $existing ? $existing->icon_url : '' ) ) ),
			'banner_url'            => esc_url_raw( (string) ( $data['banner_url'] ?? ( $existing ? $existing->banner_url : '' ) ) ),
			'homepage_url'          => esc_url_raw( (string) ( $data['homepage_url'] ?? ( $existing ? $existing->homepage_url : '' ) ) ),
			'renewal_url'           => esc_url_raw( (string) ( $data['renewal_url'] ?? ( $existing ? $existing->renewal_url : '' ) ) ),
			'upgrade_url'           => esc_url_raw( (string) ( $data['upgrade_url'] ?? ( $existing ? $existing->upgrade_url : '' ) ) ),
			'release_file'          => $existing ? (string) $existing->release_file : '',
			'release_sha256'        => $existing ? (string) $existing->release_sha256 : '',
			'wc_product_id'         => absint( $data['wc_product_id'] ?? ( $existing ? $existing->wc_product_id : 0 ) ),
			'stripe_price_id'       => sanitize_text_field( (string) ( $data['stripe_price_id'] ?? ( $existing ? $existing->stripe_price_id : '' ) ) ),
			'tier_mappings'         => wp_json_encode( $tier_mappings ),
		);
	}

	private function hydrate( object $row ): object {
		$row->id                    = (int) $row->id;
		$row->default_max_sites     = (int) $row->default_max_sites;
		$row->default_validity_days = (int) $row->default_validity_days;
		$row->trial_days            = (int) ( $row->trial_days ?? 0 );
		$row->wc_product_id         = (int) $row->wc_product_id;
		$row->product_type          = (string) ( $row->product_type ?? 'plugin' ) ?: 'plugin';
		$row->key_format            = (string) ( $row->key_format ?? '' );
		$row->description           = (string) ( $row->description ?? '' );
		$row->upgrade_notice        = (string) ( $row->upgrade_notice ?? '' );
		$row->icon_url              = (string) ( $row->icon_url ?? '' );
		$row->banner_url            = (string) ( $row->banner_url ?? '' );
		$row->homepage_url          = (string) ( $row->homepage_url ?? '' );
		$row->renewal_url           = (string) ( $row->renewal_url ?? '' );
		$row->upgrade_url           = (string) ( $row->upgrade_url ?? '' );
		$row->release_sha256        = (string) ( $row->release_sha256 ?? '' );

		$decoded           = json_decode( (string) ( $row->entitlements ?? '' ), true );
		$row->entitlements = is_array( $decoded ) ? $decoded : array();

		$bundle               = json_decode( (string) ( $row->bundle_products ?? '' ), true );
		$row->bundle_products = is_array( $bundle ) ? $bundle : array();

		$mappings           = json_decode( (string) ( $row->tier_mappings ?? '' ), true );
		$row->tier_mappings = is_array( $mappings ) ? $mappings : array();

		return $row;
	}

	private function ensure_unique_slug( string $slug, int $exclude_id = 0 ): string {
		global $wpdb;
		$table     = $this->table();
		$base      = $slug ?: 'product';
		$candidate = $base;
		$i         = 2;

		while ( true ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
			$found = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT id FROM %i WHERE slug = %s AND id != %d', $table, $candidate, $exclude_id )
			);
			if ( 0 === $found ) {
				return $candidate;
			}
			$candidate = $base . '-' . $i;
			++$i;
		}
	}
}
