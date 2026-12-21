<?php
/**
 * Repository for Domain/Instance Activations, API Audit Logs & Opt-In Telemetry/Feedback.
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

	private function telemetry_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'kmbkle_telemetry';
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
				'SELECT * FROM %i WHERE license_id = %d AND status = %s ORDER BY is_staging ASC, activated_at DESC',
				$table,
				$license_id,
				'active'
			)
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Count active activations for a license (by default excludes staging/local sites from paid seat quota).
	 */
	public function count_active_for_license( int $license_id, bool $exclude_staging = true ): int {
		global $wpdb;
		$table = $this->activations_table();
		if ( $exclude_staging ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE license_id = %d AND status = %s AND is_staging = 0',
					$table,
					$license_id,
					'active'
				)
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE license_id = %d AND status = %s',
				$table,
				$license_id,
				'active'
			)
		);
	}

	public function count_all_active( ?bool $staging_only = null ): int {
		global $wpdb;
		$table = $this->activations_table();
		if ( null === $staging_only ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s', $table, 'active' ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE status = %s AND is_staging = %d',
				$table,
				'active',
				$staging_only ? 1 : 0
			)
		);
	}

	public function find( int $id ): ?object {
		global $wpdb;
		$table = $this->activations_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id ) );
		return $row ?: null;
	}

	public function find_active_domain( int $license_id, string $domain, string $site_path = '', string $instance_id = '' ): ?object {
		global $wpdb;
		$table = $this->activations_table();

		if ( '' !== $instance_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$by_inst = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE license_id = %d AND instance_id = %s AND status = %s LIMIT 1',
					$table,
					$license_id,
					sanitize_text_field( $instance_id ),
					'active'
				)
			);
			if ( $by_inst ) {
				return $by_inst;
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE license_id = %d AND domain = %s AND site_path = %s AND status = %s LIMIT 1',
				$table,
				$license_id,
				$domain,
				$site_path,
				'active'
			)
		);

		// Backward-compatibility fallback if an older activation had empty site_path.
		if ( ! $row && '' !== $site_path ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT * FROM %i WHERE license_id = %d AND domain = %s AND site_path = '' AND status = %s LIMIT 1",
					$table,
					$license_id,
					$domain,
					'active'
				)
			);
		}

		return $row ?: null;
	}

	/**
	 * Record or refresh an active domain activation and return the hydrated activation row.
	 *
	 * @param array<string, mixed> $meta Optional metadata: site_path, wp_version, php_version, is_staging, is_multisite, instance_id.
	 */
	public function activate_domain( int $license_id, string $domain, string $version = '', string $ip = '', array $meta = array() ): object {
		global $wpdb;
		$table        = $this->activations_table();
		$now          = current_time( 'mysql', true );
		$site_path    = sanitize_text_field( (string) ( $meta['site_path'] ?? '' ) );
		$wp_version   = sanitize_text_field( (string) ( $meta['wp_version'] ?? '' ) );
		$php_version  = sanitize_text_field( (string) ( $meta['php_version'] ?? '' ) );
		$is_staging   = ! empty( $meta['is_staging'] ) ? 1 : 0;
		$is_multisite = ! empty( $meta['is_multisite'] ) ? 1 : 0;
		$instance_id  = sanitize_text_field( (string) ( $meta['instance_id'] ?? '' ) );

		$existing = $this->find_active_domain( $license_id, $domain, $site_path, $instance_id );
		if ( $existing ) {
			$upd = array(
				'software_version' => sanitize_text_field( $version ),
				'ip_address'       => sanitize_text_field( $ip ),
				'is_staging'       => $is_staging,
				'is_multisite'     => $is_multisite,
				'last_check_at'    => $now,
			);
			if ( '' !== $wp_version ) {
				$upd['wp_version'] = $wp_version;
			}
			if ( '' !== $php_version ) {
				$upd['php_version'] = $php_version;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $table, $upd, array( 'id' => (int) $existing->id ) );
			return $this->find( (int) $existing->id ) ?: $existing;
		}

		$new_instance = '' !== $instance_id ? $instance_id : wp_generate_uuid4();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$table,
			array(
				'license_id'       => $license_id,
				'domain'           => $domain,
				'site_path'        => $site_path,
				'instance_id'      => $new_instance,
				'software_version' => sanitize_text_field( $version ),
				'wp_version'       => $wp_version,
				'php_version'      => $php_version,
				'is_staging'       => $is_staging,
				'is_multisite'     => $is_multisite,
				'ip_address'       => sanitize_text_field( $ip ),
				'status'           => 'active',
				'activated_at'     => $now,
				'last_check_at'    => $now,
			)
		);

		return $this->find( (int) $wpdb->insert_id ) ?: (object) array(
			'id'          => (int) $wpdb->insert_id,
			'instance_id' => $new_instance,
			'domain'      => $domain,
			'site_path'   => $site_path,
			'is_staging'  => $is_staging,
		);
	}

	/**
	 * Update last_check_at & telemetry versions during verify / update-check calls.
	 */
	public function touch( int $activation_id, string $version = '', string $ip = '', string $wp_version = '', string $php_version = '' ): void {
		global $wpdb;
		$update = array( 'last_check_at' => current_time( 'mysql', true ) );
		if ( '' !== $version ) {
			$update['software_version'] = sanitize_text_field( $version );
		}
		if ( '' !== $ip ) {
			$update['ip_address'] = sanitize_text_field( $ip );
		}
		if ( '' !== $wp_version ) {
			$update['wp_version'] = sanitize_text_field( $wp_version );
		}
		if ( '' !== $php_version ) {
			$update['php_version'] = sanitize_text_field( $php_version );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( $this->activations_table(), $update, array( 'id' => $activation_id ) );
	}

	/**
	 * Deactivate a domain (or instance_id) on a license.
	 */
	public function deactivate_domain( int $license_id, string $domain, string $site_path = '', string $instance_id = '' ): bool {
		global $wpdb;
		if ( '' !== $instance_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$updated = $wpdb->update(
				$this->activations_table(),
				array( 'status' => 'deactivated' ),
				array(
					'license_id'  => $license_id,
					'instance_id' => sanitize_text_field( $instance_id ),
					'status'      => 'active',
				)
			);
			if ( (int) $updated > 0 ) {
				return true;
			}
		}

		$where = array(
			'license_id' => $license_id,
			'domain'     => $domain,
			'status'     => 'active',
		);
		if ( '' !== $site_path ) {
			$where['site_path'] = $site_path;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update(
			$this->activations_table(),
			array( 'status' => 'deactivated' ),
			$where
		);
		return (int) $updated > 0;
	}

	public function deactivate_by_id( int $activation_id, int $license_id = 0 ): bool {
		global $wpdb;
		$where = array( 'id' => $activation_id );
		if ( $license_id > 0 ) {
			$where['license_id'] = $license_id;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->update(
			$this->activations_table(),
			array( 'status' => 'deactivated' ),
			$where
		);
		return (int) $updated > 0;
	}

	public function delete_for_license( int $license_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $this->activations_table(), array( 'license_id' => $license_id ), array( '%d' ) );
	}

	/**
	 * Query activations across all licenses (for Admin REST API / Analytics).
	 *
	 * @param array<string, mixed> $args Filters: license_id, status, domain, limit, offset.
	 * @return array<int, object>
	 */
	public function query_activations( array $args = array() ): array {
		global $wpdb;
		$table      = $this->activations_table();
		$license_id = absint( $args['license_id'] ?? 0 );
		$status     = sanitize_key( (string) ( $args['status'] ?? 'active' ) );
		$domain     = sanitize_text_field( (string) ( $args['domain'] ?? '' ) );
		$like       = '' !== $domain ? '%' . $wpdb->esc_like( $domain ) . '%' : '';
		$limit      = max( 1, min( 200, (int) ( $args['limit'] ?? 50 ) ) );
		$offset     = max( 0, (int) ( $args['offset'] ?? 0 ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				WHERE ( %d = 0 OR license_id = %d )
					AND ( %s = '' OR status = %s )
					AND ( %s = '' OR domain LIKE %s )
				ORDER BY last_check_at DESC LIMIT %d OFFSET %d",
				$table,
				$license_id,
				$license_id,
				$status,
				$status,
				$domain,
				$like,
				$limit,
				$offset
			)
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Analytics: Software version adoption breakdown across active installations.
	 *
	 * @return array<int, object>
	 */
	public function get_version_breakdown( int $product_id = 0 ): array {
		global $wpdb;
		$acts = $this->activations_table();
		$lics = $wpdb->prefix . 'kmbkle_licenses';
		$prod = $wpdb->prefix . 'kmbkle_products';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.id AS product_id, p.name AS product_name, p.slug AS product_slug,
					COALESCE(NULLIF(a.software_version, ''), 'unknown') AS version,
					COUNT(*) AS total
				FROM %i a
				INNER JOIN %i l ON l.id = a.license_id
				INNER JOIN %i p ON p.id = l.product_id
				WHERE a.status = 'active' AND ( %d = 0 OR p.id = %d )
				GROUP BY p.id, version
				ORDER BY p.name ASC, total DESC",
				$acts,
				$lics,
				$prod,
				$product_id,
				$product_id
			)
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Analytics: PHP or WordPress version distribution across active sites.
	 *
	 * @param string $column 'php_version' or 'wp_version'.
	 * @return array<int, object>
	 */
	public function get_environment_breakdown( string $column ): array {
		global $wpdb;
		$col  = 'php_version' === $column ? 'php_version' : 'wp_version';
		$acts = $this->activations_table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table analytics query.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT COALESCE(NULLIF(%i, ''), 'unknown') AS label, COUNT(*) AS total
				FROM %i
				WHERE status = 'active'
				GROUP BY label
				ORDER BY total DESC LIMIT 20",
				$col,
				$acts
			)
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Record opt-in deactivation feedback or telemetry event.
	 *
	 * @param array<string, mixed> $data Event fields.
	 */
	public function record_telemetry( array $data ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$this->telemetry_table(),
			array(
				'product_id'       => absint( $data['product_id'] ?? 0 ),
				'license_id'       => absint( $data['license_id'] ?? 0 ),
				'event'            => sanitize_key( (string) ( $data['event'] ?? 'deactivation_feedback' ) ),
				'domain'           => sanitize_text_field( (string) ( $data['domain'] ?? '' ) ),
				'reason'           => sanitize_text_field( substr( (string) ( $data['reason'] ?? '' ), 0, 100 ) ),
				'details'          => sanitize_textarea_field( substr( (string) ( $data['details'] ?? '' ), 0, 2000 ) ),
				'software_version' => sanitize_text_field( (string) ( $data['software_version'] ?? '' ) ),
				'wp_version'       => sanitize_text_field( (string) ( $data['wp_version'] ?? '' ) ),
				'php_version'      => sanitize_text_field( (string) ( $data['php_version'] ?? '' ) ),
				'created_at'       => current_time( 'mysql', true ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Recent deactivation feedback entries.
	 *
	 * @return array<int, object>
	 */
	public function recent_feedback( int $limit = 50, int $product_id = 0 ): array {
		global $wpdb;
		$table = $this->telemetry_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE event = 'deactivation_feedback' AND ( %d = 0 OR product_id = %d ) ORDER BY id DESC LIMIT %d",
				$table,
				$product_id,
				$product_id,
				max( 1, min( 200, $limit ) )
			)
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Aggregated deactivation feedback reasons.
	 *
	 * @return array<int, object>
	 */
	public function feedback_reason_summary( int $product_id = 0 ): array {
		global $wpdb;
		$table = $this->telemetry_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT COALESCE(NULLIF(reason, ''), 'other') AS reason, COUNT(*) AS total
				FROM %i
				WHERE event = 'deactivation_feedback' AND ( %d = 0 OR product_id = %d )
				GROUP BY reason
				ORDER BY total DESC",
				$table,
				$product_id,
				$product_id
			)
		);
		return is_array( $rows ) ? $rows : array();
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
		$res = $this->query_logs( array( 'limit' => $limit ) );
		return $res['items'];
	}

	/**
	 * Query audit logs with filters and total count for pagination.
	 *
	 * @param array<string, mixed> $args Filters: event, result, search, license_id, limit, offset.
	 * @return array{items: array<int, object>, total: int}
	 */
	public function query_logs( array $args = array() ): array {
		global $wpdb;
		$table      = $this->logs_table();
		$event      = sanitize_key( (string) ( $args['event'] ?? '' ) );
		$result     = sanitize_key( (string) ( $args['result'] ?? '' ) );
		$license_id = absint( $args['license_id'] ?? 0 );
		$search     = sanitize_text_field( (string) ( $args['search'] ?? '' ) );
		$like       = '' !== $search ? '%' . $wpdb->esc_like( $search ) . '%' : '';
		$limit      = max( 1, min( 500, (int) ( $args['limit'] ?? 50 ) ) );
		$offset     = max( 0, (int) ( $args['offset'] ?? 0 ) );

		$result_mode = '';
		if ( 'ok' === $result ) {
			$result_mode = 'ok';
		} elseif ( 'error' === $result ) {
			$result_mode = 'not_ok';
		} elseif ( '' !== $result ) {
			$result_mode = 'exact';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin audit log table.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				WHERE ( %s = '' OR event = %s )
					AND ( %d = 0 OR license_id = %d )
					AND ( %s = '' OR domain LIKE %s OR ip_address LIKE %s OR message LIKE %s )
					AND (
						%s = ''
						OR ( %s = 'ok' AND result = 'ok' )
						OR ( %s = 'not_ok' AND result != 'ok' )
						OR ( %s = 'exact' AND result = %s )
					)",
				$table,
				$event,
				$event,
				$license_id,
				$license_id,
				$search,
				$like,
				$like,
				$like,
				$result_mode,
				$result_mode,
				$result_mode,
				$result_mode,
				$result
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin audit log table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				WHERE ( %s = '' OR event = %s )
					AND ( %d = 0 OR license_id = %d )
					AND ( %s = '' OR domain LIKE %s OR ip_address LIKE %s OR message LIKE %s )
					AND (
						%s = ''
						OR ( %s = 'ok' AND result = 'ok' )
						OR ( %s = 'not_ok' AND result != 'ok' )
						OR ( %s = 'exact' AND result = %s )
					)
				ORDER BY id DESC LIMIT %d OFFSET %d",
				$table,
				$event,
				$event,
				$license_id,
				$license_id,
				$search,
				$like,
				$like,
				$like,
				$result_mode,
				$result_mode,
				$result_mode,
				$result_mode,
				$result,
				$limit,
				$offset
			)
		);

		return array(
			'items' => is_array( $rows ) ? $rows : array(),
			'total' => $total,
		);
	}

	/**
	 * Daily cron / manual prune: keep audit logs lean based on retention setting.
	 *
	 * @param int|null $retention_days Override retention days (0 = keep forever). Defaults to `api_log_retention_days` setting (30).
	 * @return int Number of deleted log rows.
	 */
	public function prune_old_logs( ?int $retention_days = null ): int {
		if ( null === $retention_days ) {
			$setting        = kmbk_license_engine()->get_setting( 'api_log_retention_days', 30 );
			$retention_days = is_numeric( $setting ) ? max( 0, (int) $setting ) : 30;
		}
		if ( $retention_days <= 0 ) {
			return 0;
		}

		global $wpdb;
		$table  = $this->logs_table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $retention_days * DAY_IN_SECONDS ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', $table, $cutoff ) );
		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Manually clear API log entries using a flexible scope selector.
	 *
	 * @param string $scope One of: older_30d, older_7d, older_24h, ok_verify, all.
	 * @return int Number of deleted log rows.
	 */
	public function clear_logs( string $scope = 'older_30d' ): int {
		global $wpdb;
		$table = $this->logs_table();

		switch ( $scope ) {
			case 'older_7d':
				$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( 7 * DAY_IN_SECONDS ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
				$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', $table, $cutoff ) );
				break;

			case 'older_24h':
				$cutoff = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
				$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', $table, $cutoff ) );
				break;

			case 'ok_verify':
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
				$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE event = 'verify' AND result = 'ok'", $table ) );
				break;

			case 'all':
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
				$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table ) );
				break;

			case 'older_30d':
			default:
				$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( 30 * DAY_IN_SECONDS ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin table.
				$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', $table, $cutoff ) );
				break;
		}

		return is_int( $deleted ) ? $deleted : 0;
	}
}
