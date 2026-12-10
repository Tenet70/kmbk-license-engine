<?php
/**
 * Automated License Key Delivery, Expiry/Renewal Reminder & Magic-Link Emailer.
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

		$tokens  = $this->build_tokens( $license, $product );
		$subject = strtr( (string) kmbk_license_engine()->get_setting( 'email_subject', __( 'Your {product_name} License Key', 'kmbk-license-engine' ) ), $tokens );
		$body    = strtr( (string) kmbk_license_engine()->get_setting( 'email_body', '' ), $tokens );

		return (bool) wp_mail( $to, $subject, $body, $this->build_headers() );
	}

	/**
	 * Daily cron: check upcoming & recently expired licenses and send configured reminder emails.
	 */
	public function process_expiry_reminders(): void {
		if ( empty( kmbk_license_engine()->get_setting( 'enable_expiry_reminders', 1 ) ) ) {
			return;
		}

		$schedule_raw = (string) kmbk_license_engine()->get_setting( 'reminder_schedule_days', '30, 7, 0, -7' );
		$offsets      = array();
		foreach ( explode( ',', $schedule_raw ) as $item ) {
			$item = trim( $item );
			if ( '' !== $item && is_numeric( $item ) ) {
				$offsets[] = (int) $item;
			}
		}
		$offsets = array_values( array_unique( $offsets ) );
		if ( empty( $offsets ) ) {
			return;
		}

		$licenses_repo = kmbk_license_engine()->licenses;
		$candidates    = $licenses_repo->get_candidates_for_reminders();
		$now           = time();

		foreach ( $candidates as $license ) {
			$exp_ts = strtotime( (string) $license->expires_at );
			if ( ! $exp_ts ) {
				continue;
			}

			$days_left  = (int) floor( ( $exp_ts - $now ) / DAY_IN_SECONDS );
			$sent_flags = array_filter( array_map( 'trim', explode( ',', (string) $license->reminder_flags ) ) );

			foreach ( $offsets as $offset ) {
				$flag = $offset . 'd';
				if ( in_array( $flag, $sent_flags, true ) ) {
					continue;
				}

				// Match within a 24-hour window so daily cron catches each milestone cleanly.
				if ( $days_left <= $offset && $days_left >= ( $offset - 1 ) ) {
					if ( $this->send_expiry_reminder( $license, $days_left ) ) {
						$sent_flags[] = $flag;
						$licenses_repo->update(
							(int) $license->id,
							array( 'reminder_flags' => implode( ',', array_values( array_unique( $sent_flags ) ) ) )
						);
						kmbk_license_engine()->activations->log(
							(int) $license->id,
							'reminder_email',
							'',
							'',
							'ok',
							'Sent ' . $flag . ' expiry reminder to ' . $license->customer_email
						);
					}
					break;
				}
			}
		}
	}

	/**
	 * Send an individual expiry / renewal reminder email.
	 */
	public function send_expiry_reminder( object $license, int $days_left ): bool {
		$to = sanitize_email( (string) $license->customer_email );
		if ( ! is_email( $to ) ) {
			return false;
		}

		$product = $this->products->find( (int) $license->product_id );
		if ( ! $product ) {
			return false;
		}

		if ( $days_left > 1 ) {
			/* translators: %d: number of days */
			$days_label = sprintf( __( 'Expires in %d days', 'kmbk-license-engine' ), $days_left );
		} elseif ( 1 === $days_left ) {
			$days_label = __( 'Expires tomorrow', 'kmbk-license-engine' );
		} elseif ( 0 === $days_left ) {
			$days_label = __( 'Expires today', 'kmbk-license-engine' );
		} else {
			/* translators: %d: days since expiration */
			$days_label = sprintf( __( 'Expired %d day(s) ago', 'kmbk-license-engine' ), abs( $days_left ) );
		}

		$tokens                     = $this->build_tokens( $license, $product );
		$tokens['{days_remaining}'] = $days_label;

		$default_subject = __( 'Action Required: Your {product_name} License ({days_remaining})', 'kmbk-license-engine' );
		$default_body    = __( "Hi {customer_name},\n\nThis is a reminder about your {product_name} ({tier}) license key:\n\nLicense Key: {license_key}\nExpires: {expires_at}\nStatus: {days_remaining}\n\nRenew now to keep receiving updates and Pro features:\n{renewal_url}\n\nManage your licenses anytime:\n{portal_url}\n\nBest,\n{site_name}", 'kmbk-license-engine' );

		$subject = strtr( (string) kmbk_license_engine()->get_setting( 'reminder_email_subject', $default_subject ), $tokens );
		$body    = strtr( (string) kmbk_license_engine()->get_setting( 'reminder_email_body', $default_body ), $tokens );

		return (bool) wp_mail( $to, $subject, $body, $this->build_headers() );
	}

	/**
	 * Send a passwordless magic-link login email for the Customer Portal.
	 */
	public function send_magic_link_email( string $email, string $magic_url ): bool {
		$to = sanitize_email( $email );
		if ( ! is_email( $to ) ) {
			return false;
		}

		$site_name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: %s: site name */
		$subject = sprintf( __( 'Your %s License Portal Sign-In Link', 'kmbk-license-engine' ), $site_name );
		$body    = sprintf(
			/* translators: 1: site name, 2: magic login URL */
			__( "Hi,\n\nUse the one-time link below to sign in to your %1\$s License Portal (valid for 30 minutes):\n\n%2\$s\n\nIf you did not request this link, you can safely ignore this email.\n\nBest,\n%1\$s", 'kmbk-license-engine' ),
			$site_name,
			$magic_url
		);

		return (bool) wp_mail( $to, $subject, $body, $this->build_headers() );
	}

	/**
	 * @return array<string, string>
	 */
	private function build_tokens( object $license, object $product ): array {
		$portal_url  = kmbk_license_engine()->get_portal_url();
		$renewal_url = ! empty( $product->renewal_url )
			? add_query_arg( 'license_key', rawurlencode( (string) $license->license_key ), (string) $product->renewal_url )
			: $portal_url;
		$upgrade_url = ! empty( $product->upgrade_url )
			? add_query_arg( 'license_key', rawurlencode( (string) $license->license_key ), (string) $product->upgrade_url )
			: $portal_url;

		return array(
			'{site_name}'      => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'{customer_name}'  => $license->customer_name ?: __( 'there', 'kmbk-license-engine' ),
			'{product_name}'   => $product->name,
			'{tier}'           => strtoupper( (string) $license->tier ),
			'{license_key}'    => $license->license_key,
			'{max_sites}'      => $license->max_sites > 0 ? (string) $license->max_sites : __( 'Unlimited', 'kmbk-license-engine' ),
			'{expires_at}'     => ! empty( $license->expires_at )
				? wp_date( get_option( 'date_format' ), strtotime( (string) $license->expires_at ) )
				: __( 'Lifetime (Never)', 'kmbk-license-engine' ),
			'{portal_url}'     => $portal_url,
			'{manage_url}'     => $portal_url,
			'{renewal_url}'    => $renewal_url,
			'{upgrade_url}'    => $upgrade_url,
			'{days_remaining}' => '',
		);
	}

	/**
	 * @return array<int, string>
	 */
	private function build_headers(): array {
		$from_name  = sanitize_text_field( (string) kmbk_license_engine()->get_setting( 'email_from_name', get_bloginfo( 'name' ) ) );
		$from_email = sanitize_email( (string) kmbk_license_engine()->get_setting( 'email_from_address', get_option( 'admin_email' ) ) );

		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );
		if ( $from_email ) {
			$headers[] = sprintf( 'From: %s <%s>', $from_name, $from_email );
		}
		return $headers;
	}
}
