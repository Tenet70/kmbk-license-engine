<?php
/**
 * Zero-dependency PSR-4 autoloader for KMBK License Engine.
 *
 * @package KMBKLicenseEngine
 */

declare(strict_types=1);

namespace KMBKLicenseEngine;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Autoloader {

	private const PREFIX = 'KMBKLicenseEngine\\';

	public static function register(): void {
		spl_autoload_register( array( self::class, 'autoload' ) );
	}

	public static function autoload( string $class ): void {
		if ( 0 !== strpos( $class, self::PREFIX ) ) {
			return;
		}

		$relative = substr( $class, strlen( self::PREFIX ) );
		$file     = KMBK_LICENSE_ENGINE_PATH . 'src/' . str_replace( '\\', '/', $relative ) . '.php';

		if ( file_exists( $file ) ) {
			require_once $file;
		}
	}
}
