<?php
/**
 * Repository for Licensed Software Products (WP Plugins, Themes, PHP Apps).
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

	public function update_release_file( int $id, string $filename, string $version = '' ): bool {
		global $wpdb;

		$update = array(
			'release_file' => sanitize_file_name( $filename ),
			'updated_at'   => current_time( 'mysql', true ),
		);
		if ( '' !== $version ) {
			$update['latest_version'] = sanitize_text_field( $version );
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

		$prefix = strtoupper( preg_replace( '/[^A-Z0-9]/', '', (string) ( $data['key_prefix'] ?? ( $existing ? $existing->key_prefix : 'KMBK' ) ) ) );
		if ( '' === $prefix ) {
			$prefix = 'KMBK';
		}

		return array(
			'slug'                  => $slug ?: 'product',
			'name'                  => $name,
			'key_prefix'            => substr( $prefix, 0, 12 ),
			'default_tier'          => sanitize_key( (string) ( $data['default_tier'] ?? ( $existing ? $existing->default_tier : 'pro' ) ) ) ?: 'pro',
			'default_max_sites'     => max( 0, (int) ( $data['default_max_sites'] ?? ( $existing ? $existing->default_max_sites : 1 ) ) ),
			'default_validity_days' => max( 0, (int) ( $data['default_validity_days'] ?? ( $existing ? $existing->default_validity_days : 365 ) ) ),
			'entitlements'          => wp_json_encode( $entitlements ),
			'latest_version'        => sanitize_text_field( (string) ( $data['latest_version'] ?? ( $existing ? $existing->latest_version : '1.0.0' ) ) ),
			'requires_wp'           => sanitize_text_field( (string) ( $data['requires_wp'] ?? ( $existing ? $existing->requires_wp : '6.0' ) ) ),
			'tested_wp'             => sanitize_text_field( (string) ( $data['tested_wp'] ?? ( $existing ? $existing->tested_wp : '6.7' ) ) ),
			'requires_php'          => sanitize_text_field( (string) ( $data['requires_php'] ?? ( $existing ? $existing->requires_php : '7.4' ) ) ),
			'changelog'             => wp_kses_post( (string) ( $data['changelog'] ?? ( $existing ? $existing->changelog : '' ) ) ),
			'release_file'          => $existing ? (string) $existing->release_file : '',
			'wc_product_id'         => absint( $data['wc_product_id'] ?? ( $existing ? $existing->wc_product_id : 0 ) ),
			'stripe_price_id'       => sanitize_text_field( (string) ( $data['stripe_price_id'] ?? ( $existing ? $existing->stripe_price_id : '' ) ) ),
		);
	}

	private function hydrate( object $row ): object {
		$row->id                    = (int) $row->id;
		$row->default_max_sites     = (int) $row->default_max_sites;
		$row->default_validity_days = (int) $row->default_validity_days;
		$row->wc_product_id         = (int) $row->wc_product_id;
		$decoded                    = json_decode( (string) $row->entitlements, true );
		$row->entitlements          = is_array( $decoded ) ? $decoded : array();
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
