<?php
/**
 * Automated License Key Delivery Emailer.
 *
 * @package KMBKLicenseEngine\Emails
 */

declare(strict_types=1);

namespace KMBKLicenseEngine\Emails;

use KMBKLicenseEngine\Database\ProductRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LicenseMailer {

	private ProductRepository $products;

	public function __construct( ProductRepository $products ) {
		$this->products = $products;
	}

	/**
	 * Email a newly issued license key to the customer.
	 */
	public function send_license_email( object $license ): bool {
		if ( empty( kmbk_license_engine()->get_setting( 'send_delivery_email', 1 ) ) ) {
			return false;
		}

		$to = sanitize_email( (string) $license->customer_email );
		if ( ! is_email( $to ) ) {
			return false;
		}

		$product = $this->products->find( (int) $license->product_id );
		if ( ! $product ) {
			return false;
		}

		$tokens = array(
			'{site_name}'     => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'{customer_name}' => $license->customer_name ?: __( 'there', 'kmbk-license-engine' ),
			'{product_name}'  => $product->name,
			'{tier}'          => strtoupper( (string) $license->tier ),
			'{license_key}'   => $license->license_key,
			'{max_sites}'     => $license->max_sites > 0 ? (string) $license->max_sites : __( 'Unlimited', 'kmbk-license-engine' ),
			'{expires_at}'    => ! empty( $license->expires_at )
				? wp_date( get_option( 'date_format' ), strtotime( (string) $license->expires_at ) )
				: __( 'Lifetime (Never)', 'kmbk-license-engine' ),
			'{portal_url}'    => kmbk_license_engine()->get_portal_url(),
		);

		$subject = strtr( (string) kmbk_license_engine()->get_setting( 'email_subject', __( 'Your {product_name} License Key', 'kmbk-license-engine' ) ), $tokens );
		$body    = strtr( (string) kmbk_license_engine()->get_setting( 'email_body', '' ), $tokens );

		$from_name  = sanitize_text_field( (string) kmbk_license_engine()->get_setting( 'email_from_name', get_bloginfo( 'name' ) ) );
		$from_email = sanitize_email( (string) kmbk_license_engine()->get_setting( 'email_from_address', get_option( 'admin_email' ) ) );

		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );
		if ( $from_email ) {
			$headers[] = sprintf( 'From: %s <%s>', $from_name, $from_email );
		}

		return (bool) wp_mail( $to, $subject, $body, $headers );
	}
}
