<?php
/**
 * Repository for Domain/Instance Activations & API Audit Logs.
 *
 * @package KMBKLicenseEngine\Database
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ActivationRepository {

	private function activations_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'kmbkle_activations';
	}

	private function logs_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'kmbkle_logs';
	}

	/**
	 * Retrieve active domain activations for a license.
	 *
	 * @return array<int, object>
	 */
	public function get_active_for_license( int $license_id ): array {
		global $wpdb;
		$table = $this->activations_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE license_id = %d AND status = %s ORDER BY activated_at DESC',
				$table,
				$license_id,
				'active'
			)
		);
		return is_array( $rows ) ? $rows : array();
	}

	public function count_active_for_license( int $license_id ): int {
		global $wpdb;
		$table = $this->activations_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE license_id = %d AND status = %s',
				$table,
				$license_id,
				'active'
			)
		);
	}

	public function count_all_active(): int {
		global $wpdb;
		$table = $this->activations_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', $table, 'active' ) );
	}

	public function find_active_domain( int $license_id, string $domain ): ?object {
		global $wpdb;
		$table = $this->activations_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE license_id = %d AND domain = %s AND status = %s LIMIT 1',
				$table,
				$license_id,
				$domain,
				'active'
			)
		);
		return $row ?: null;
	}

	/**
	 * Record or refresh an active domain activation.
	 */
	public function activate_domain( int $license_id, string $domain, string $version = '', string $ip = '' ): int {
		global $wpdb;
		$table = $this->activations_table();
		$now   = current_time( 'mysql', true );

		$existing = $this->find_active_domain( $license_id, $domain );
		if ( $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
			$wpdb->update(
				$table,
				array(
					'software_version' => sanitize_text_field( $version ),
					'ip_address'       => sanitize_text_field( $ip ),
					'last_check_at'    => $now,
				),
				array( 'id' => (int) $existing->id )
			);
			return (int) $existing->id;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom plugin table.
		$wpdb->insert(
			$table,
			array(
				'license_id'       => $license_id,
				'domain'           => $domain,
				'instance_id'      => wp_generate_uuid4(),
				'software_version' => sanitize_text_field( $version ),
				'ip_address'       => sanitize_text_field( $ip ),
				'status'           => 'active',
				'activated_at'     => $now,
				'last_check_at'    => $now,
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Update last_check_at timestamp during verify / update-check calls.
	 */
	public function touch( int $activation_id, string $version = '', string $ip = '' ): void {
		global $wpdb;
		$update = array( 'last_check_at' => current_time( 'mysql', true ) );
		if ( '' !== $version ) {
			$update['software_version'] = sanitize_text_field( $version );
		}
		if ( '' !== $ip ) {
			$update['ip_address'] = sanitize_text_field( $ip );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$wpdb->update( $this->activations_table(), $update, array( 'id' => $activation_id ) );
	}

	/**
	 * Deactivate a domain on a license.
	 */
	public function deactivate_domain( int $license_id, string $domain ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$updated = $wpdb->update(
			$this->activations_table(),
			array( 'status' => 'deactivated' ),
			array(
				'license_id' => $license_id,
				'domain'     => $domain,
				'status'     => 'active',
			)
		);
		return (int) $updated > 0;
	}

	public function deactivate_by_id( int $activation_id, int $license_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$updated = $wpdb->update(
			$this->activations_table(),
			array( 'status' => 'deactivated' ),
			array(
				'id'         => $activation_id,
				'license_id' => $license_id,
			)
		);
		return (int) $updated > 0;
	}

	public function delete_for_license( int $license_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$wpdb->delete( $this->activations_table(), array( 'license_id' => $license_id ), array( '%d' ) );
	}

	/**
	 * Write an API event to the audit log.
	 */
	public function log( int $license_id, string $event, string $domain, string $ip, string $result, string $message = '' ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom plugin table.
		$wpdb->insert(
			$this->logs_table(),
			array(
				'license_id' => $license_id,
				'event'      => sanitize_key( $event ),
				'domain'     => sanitize_text_field( $domain ),
				'ip_address' => sanitize_text_field( $ip ),
				'result'     => sanitize_key( $result ),
				'message'    => sanitize_text_field( substr( $message, 0, 250 ) ),
				'created_at' => current_time( 'mysql', true ),
			)
		);
	}

	/**
	 * Fetch recent audit logs.
	 *
	 * @return array<int, object>
	 */
	public function recent_logs( int $limit = 100 ): array {
		global $wpdb;
		$table = $this->logs_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', $table, max( 1, $limit ) )
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Daily cron: keep audit logs lean (delete entries older than 90 days).
	 */
	public function prune_old_logs(): void {
		global $wpdb;
		$table  = $this->logs_table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( 90 * DAY_IN_SECONDS ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', $table, $cutoff ) );
	}
}
