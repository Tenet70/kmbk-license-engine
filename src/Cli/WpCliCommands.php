<?php
/**
 * WP-CLI Commands for KMBK License Engine (`wp kmbk-license ...`).
 *
 * Subcommands:
 *   wp kmbk-license list [--product=<slug>] [--status=<status>] [--format=table|csv|json]
 *   wp kmbk-license generate --product=<slug> [--email=<email>] [--name=<name>] [--tier=<tier>] [--max-sites=<n>] [--days=<n>] [--count=<n>] [--send-email]
 *   wp kmbk-license info <license-key>
 *   wp kmbk-license revoke <license-key>
 *   wp kmbk-license activate <license-key>
 *   wp kmbk-license extend <license-key> --days=<n>
 *   wp kmbk-license sync-github [<product-slug>] [--force]
 *
 * @package KMBKLicenseEngine\Cli
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Cli;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WpCliCommands {

	public static function register(): void {
		if ( ! class_exists( '\WP_CLI' ) ) {
			return;
		}
		\WP_CLI::add_command( 'kmbk-license', self::class );
	}

	/**
	 * List license keys.
	 *
	 * ## OPTIONS
	 *
	 * [--product=<slug>]
	 * : Filter by product slug.
	 *
	 * [--status=<status>]
	 * : Filter by status (active, expired, suspended, revoked).
	 *
	 * [--limit=<number>]
	 * : Max rows to return. Default 50.
	 *
	 * [--format=<format>]
	 * : Output format (table, csv, json). Default table.
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Named options.
	 */
	public function list( array $args, array $assoc_args ): void {
		$core       = kmbk_license_engine();
		$product_id = 0;

		if ( ! empty( $assoc_args['product'] ) ) {
			$prod = $core->products->find_by_slug( (string) $assoc_args['product'] );
			if ( ! $prod ) {
				\WP_CLI::error( 'Product not found: ' . $assoc_args['product'] );
			}
			$product_id = (int) $prod->id;
		}

		$items    = $core->licenses->query(
			array(
				'product_id' => $product_id,
				'status'     => (string) ( $assoc_args['status'] ?? '' ),
				'limit'      => absint( $assoc_args['limit'] ?? 50 ),
			)
		);
		$prod_map = array();
		foreach ( $core->products->all() as $p ) {
			$prod_map[ $p->id ] = $p->slug;
		}

		$rows = array();
		foreach ( $items as $lic ) {
			$rows[] = array(
				'id'      => $lic->id,
				'key'     => $lic->license_key,
				'product' => $prod_map[ $lic->product_id ] ?? (string) $lic->product_id,
				'tier'    => $lic->tier,
				'status'  => $lic->status,
				'email'   => $lic->customer_email,
				'sites'   => $core->activations->count_active_for_license( $lic->id ) . '/' . ( $lic->max_sites > 0 ? $lic->max_sites : '∞' ),
				'expires' => $lic->expires_at ?: 'Lifetime',
			);
		}

		$format = (string) ( $assoc_args['format'] ?? 'table' );
		\WP_CLI\Utils\format_items( $format, $rows, array( 'id', 'key', 'product', 'tier', 'status', 'email', 'sites', 'expires' ) );
	}

	/**
	 * Generate one or more license keys.
	 *
	 * ## OPTIONS
	 *
	 * --product=<slug>
	 * : Product slug.
	 *
	 * [--email=<email>]
	 * : Customer email.
	 *
	 * [--name=<name>]
	 * : Customer name.
	 *
	 * [--tier=<tier>]
	 * : Override tier.
	 *
	 * [--max-sites=<n>]
	 * : Override max sites (0 = unlimited).
	 *
	 * [--days=<n>]
	 * : Validity days (0 = lifetime).
	 *
	 * [--count=<n>]
	 * : Number of keys to generate. Default 1.
	 *
	 * [--send-email]
	 * : Send delivery email.
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Named options.
	 */
	public function generate( array $args, array $assoc_args ): void {
		$core = kmbk_license_engine();
		$slug = (string) ( $assoc_args['product'] ?? '' );
		$prod = $slug ? $core->products->find_by_slug( $slug ) : null;
		if ( ! $prod ) {
			\WP_CLI::error( 'Valid --product=<slug> is required.' );
		}

		$count = max( 1, min( 500, absint( $assoc_args['count'] ?? 1 ) ) );
		$send  = isset( $assoc_args['send-email'] );

		for ( $i = 0; $i < $count; $i++ ) {
			$payload = array(
				'product_id'     => $prod->id,
				'customer_email' => (string) ( $assoc_args['email'] ?? '' ),
				'customer_name'  => (string) ( $assoc_args['name'] ?? '' ),
				'source'         => 'wp_cli',
			);
			if ( isset( $assoc_args['tier'] ) ) {
				$payload['tier'] = (string) $assoc_args['tier'];
			}
			if ( isset( $assoc_args['max-sites'] ) ) {
				$payload['max_sites'] = absint( $assoc_args['max-sites'] );
			}
			if ( isset( $assoc_args['days'] ) ) {
				$payload['validity_days'] = absint( $assoc_args['days'] );
			}

			$lic = $core->licenses->create( $payload );
			if ( is_wp_error( $lic ) ) {
				\WP_CLI::error( $lic->get_error_message() );
			}
			if ( $send ) {
				$core->mailer->send_license_email( $lic );
			}
			\WP_CLI::line( $lic->license_key );
		}

		\WP_CLI::success( sprintf( 'Generated %d license key(s) for %s.', $count, $prod->name ) );
	}

	/**
	 * Inspect a license key and its active sites.
	 *
	 * @param array<int, string> $args Positional args (<license-key>).
	 */
	public function info( array $args ): void {
		$key = strtoupper( trim( (string) ( $args[0] ?? '' ) ) );
		$lic = kmbk_license_engine()->licenses->find_by_key( $key );
		if ( ! $lic ) {
			\WP_CLI::error( 'License key not found.' );
		}

		$sites = kmbk_license_engine()->activations->get_active_for_license( $lic->id );
		\WP_CLI::line(
			wp_json_encode(
				array(
					'license'      => $lic,
					'active_sites' => $sites,
				),
				JSON_PRETTY_PRINT
			)
		);
	}

	/**
	 * Revoke a license key.
	 *
	 * @param array<int, string> $args Positional args (<license-key>).
	 */
	public function revoke( array $args ): void {
		$key = strtoupper( trim( (string) ( $args[0] ?? '' ) ) );
		$lic = kmbk_license_engine()->licenses->find_by_key( $key );
		if ( ! $lic ) {
			\WP_CLI::error( 'License key not found.' );
		}
		kmbk_license_engine()->licenses->set_status( $lic->id, 'revoked' );
		\WP_CLI::success( 'Revoked ' . $lic->license_key );
	}

	/**
	 * Reactivate a license key.
	 *
	 * @param array<int, string> $args Positional args (<license-key>).
	 */
	public function activate( array $args ): void {
		$key = strtoupper( trim( (string) ( $args[0] ?? '' ) ) );
		$lic = kmbk_license_engine()->licenses->find_by_key( $key );
		if ( ! $lic ) {
			\WP_CLI::error( 'License key not found.' );
		}
		kmbk_license_engine()->licenses->set_status( $lic->id, 'active' );
		\WP_CLI::success( 'Activated ' . $lic->license_key );
	}

	/**
	 * Extend a license key expiration by N days.
	 *
	 * ## OPTIONS
	 *
	 * <license-key>
	 * : License key to extend.
	 *
	 * --days=<n>
	 * : Number of days to add.
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Named options.
	 */
	public function extend( array $args, array $assoc_args ): void {
		$key  = strtoupper( trim( (string) ( $args[0] ?? '' ) ) );
		$days = absint( $assoc_args['days'] ?? 365 );
		$lic  = kmbk_license_engine()->licenses->find_by_key( $key );
		if ( ! $lic ) {
			\WP_CLI::error( 'License key not found.' );
		}
		kmbk_license_engine()->licenses->extend_expiration( $lic->id, $days );
		$updated = kmbk_license_engine()->licenses->find( $lic->id );
		\WP_CLI::success( 'Extended ' . $lic->license_key . ' — new expiry: ' . ( $updated && $updated->expires_at ? $updated->expires_at : 'Lifetime' ) );
	}

	/**
	 * Trigger GitHub Release Sync (requires KMBK License Engine Pro).
	 *
	 * ## OPTIONS
	 *
	 * [<product-slug>]
	 * : Optional product slug. Omit to sync all connected products.
	 *
	 * [--force]
	 * : Force re-download even if tag matches.
	 *
	 * @param array<int, string>    $args       Positional args.
	 * @param array<string, string> $assoc_args Named options.
	 */
	public function sync_github( array $args, array $assoc_args ): void {
		if ( ! class_exists( '\KMBKLicenseEnginePro\ProPlugin' ) ) {
			\WP_CLI::error( 'KMBK License Engine Pro is required for GitHub Release Sync.' );
		}
		$sync = \KMBKLicenseEnginePro\ProPlugin::instance()->github_sync;
		if ( ! $sync ) {
			\WP_CLI::error( 'GitHub Release Sync module is not active.' );
		}

		$force = isset( $assoc_args['force'] );
		if ( ! empty( $args[0] ) ) {
			$prod = kmbk_license_engine()->products->find_by_slug( (string) $args[0] );
			if ( ! $prod ) {
				\WP_CLI::error( 'Product not found: ' . $args[0] );
			}
			$res = $sync->sync_product( $prod->id, $force );
			if ( is_wp_error( $res ) ) {
				\WP_CLI::error( $res->get_error_message() );
			}
			\WP_CLI::success( (string) ( $res['message'] ?? 'Synced.' ) );
			return;
		}

		$results = $sync->sync_all_products( $force );
		foreach ( $results as $pid => $res ) {
			\WP_CLI::line( '#' . $pid . ': ' . (string) ( $res['message'] ?? '' ) );
		}
		\WP_CLI::success( sprintf( 'Synced %d GitHub-connected product(s).', count( $results ) ) );
	}
}
