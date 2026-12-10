<?php
/**
 * Repository for Product Release History (Stable & Beta Channels, SHA-256, External S3/R2 URLs).
 *
 * @package KMBKLicenseEngine\Database
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ReleaseRepository {

	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'kmbkle_releases';
	}

	public function find( int $id ): ?object {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ) );
		return $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * Fetch a specific version release for a product.
	 */
	public function find_by_version( int $product_id, string $version, ?string $channel = null ): ?object {
		global $wpdb;
		$table   = $this->table();
		$version = sanitize_text_field( ltrim( trim( $version ), 'vV' ) );

		if ( null !== $channel && '' !== $channel ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE product_id = %d AND version = %s AND channel = %s ORDER BY id DESC LIMIT 1',
					$table,
					$product_id,
					$version,
					sanitize_key( $channel )
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE product_id = %d AND version = %s ORDER BY id DESC LIMIT 1',
					$table,
					$product_id,
					$version
				)
			);
		}

		return $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * List releases for a product (most recent first).
	 *
	 * @return array<int, object>
	 */
	public function for_product( int $product_id, ?string $channel = null, int $limit = 30 ): array {
		global $wpdb;
		$table = $this->table();
		$limit = max( 1, min( 200, $limit ) );

		if ( null !== $channel && '' !== $channel ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE product_id = %d AND channel = %s ORDER BY id DESC LIMIT %d',
					$table,
					$product_id,
					sanitize_key( $channel ),
					$limit
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE product_id = %d ORDER BY id DESC LIMIT %d',
					$table,
					$product_id,
					$limit
				)
			);
		}

		return is_array( $rows ) ? array_map( array( $this, 'hydrate' ), $rows ) : array();
	}

	/**
	 * Return the latest release for a product on a channel ('stable' or 'beta').
	 * For 'beta', returns whichever of stable or beta has the higher version_compare.
	 */
	public function latest_for_product( int $product_id, string $channel = 'stable' ): ?object {
		$channel = 'beta' === sanitize_key( $channel ) ? 'beta' : 'stable';
		$stable  = $this->latest_on_exact_channel( $product_id, 'stable' );

		if ( 'stable' === $channel ) {
			return $stable;
		}

		$beta = $this->latest_on_exact_channel( $product_id, 'beta' );
		if ( ! $beta ) {
			return $stable;
		}
		if ( ! $stable ) {
			return $beta;
		}

		return version_compare( (string) $beta->version, (string) $stable->version, '>=' ) ? $beta : $stable;
	}

	private function latest_on_exact_channel( int $product_id, string $channel ): ?object {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE product_id = %d AND channel = %s ORDER BY is_latest DESC, id DESC LIMIT 1',
				$table,
				$product_id,
				$channel
			)
		);
		return $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * Record a new release (or update an existing version on the same channel) and mark it latest for that channel.
	 *
	 * @param array<string, mixed> $data Release attributes.
	 */
	public function record( array $data ): int {
		global $wpdb;
		$table      = $this->table();
		$product_id = absint( $data['product_id'] ?? 0 );
		$version    = sanitize_text_field( ltrim( trim( (string) ( $data['version'] ?? '1.0.0' ) ), 'vV' ) ) ?: '1.0.0';
		$channel    = 'beta' === sanitize_key( (string) ( $data['channel'] ?? 'stable' ) ) ? 'beta' : 'stable';
		$mark_lat   = array_key_exists( 'is_latest', $data ) ? ( ! empty( $data['is_latest'] ) ? 1 : 0 ) : 1;

		if ( 1 === $mark_lat ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				$table,
				array( 'is_latest' => 0 ),
				array(
					'product_id' => $product_id,
					'channel'    => $channel,
				)
			);
		}

		$existing = $this->find_by_version( $product_id, $version, $channel );
		$fields   = array(
			'product_id'     => $product_id,
			'version'        => $version,
			'channel'        => $channel,
			'file_name'      => sanitize_file_name( (string) ( $data['file_name'] ?? '' ) ),
			'external_url'   => esc_url_raw( (string) ( $data['external_url'] ?? '' ) ),
			'sha256'         => preg_replace( '/[^a-f0-9]/i', '', (string) ( $data['sha256'] ?? '' ) ),
			'file_size'      => absint( $data['file_size'] ?? 0 ),
			'requires_wp'    => sanitize_text_field( (string) ( $data['requires_wp'] ?? '6.0' ) ),
			'tested_wp'      => sanitize_text_field( (string) ( $data['tested_wp'] ?? '6.7' ) ),
			'requires_php'   => sanitize_text_field( (string) ( $data['requires_php'] ?? '7.4' ) ),
			'changelog'      => wp_kses_post( (string) ( $data['changelog'] ?? '' ) ),
			'upgrade_notice' => sanitize_textarea_field( (string) ( $data['upgrade_notice'] ?? '' ) ),
			'is_latest'      => $mark_lat,
		);

		if ( $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $table, $fields, array( 'id' => $existing->id ) );
			$release_id = (int) $existing->id;
		} else {
			$fields['created_at'] = current_time( 'mysql', true );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->insert( $table, $fields );
			$release_id = (int) $wpdb->insert_id;
		}

		$saved = $this->find( $release_id );
		if ( $saved ) {
			do_action( 'kmbk_license_engine_release_published', $saved );
		}

		return $release_id;
	}

	public function delete( int $id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return false !== $wpdb->delete( $this->table(), array( 'id' => $id ), array( '%d' ) );
	}

	private function hydrate( object $row ): object {
		$row->id         = (int) $row->id;
		$row->product_id = (int) $row->product_id;
		$row->file_size  = (int) $row->file_size;
		$row->is_latest  = (int) $row->is_latest;
		return $row;
	}
}
