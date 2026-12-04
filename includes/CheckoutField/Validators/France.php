<?php
namespace WPO\IPS\CheckoutField\Validators;

use WPO\IPS\CheckoutField;
use WPO\IPS\CheckoutField\CountryValidatorInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

if ( ! class_exists( '\\WPO\\IPS\\CheckoutField\\Validators\\France' ) ) :

class France implements CountryValidatorInterface {

	/**
	 * Validate a French checkout field value. Empty values always pass.
	 *
	 * @param string $value Field value.
	 * @param string $type  Field type.
	 * @return bool|\WP_Error
	 */
	public function validate( string $value, string $type ): bool|\WP_Error {
		if ( CheckoutField::TYPE_REGISTRATION_NUMBER !== $type ) {
			return true;
		}

		if ( '' === trim( $value ) ) {
			return true;
		}

		if ( ! self::is_valid_siren( $this->normalize( $value, $type ) ) ) {
			return new \WP_Error(
				'invalid_registration_number',
				sprintf(
					/* translators: %s: example SIREN number */
					__( 'Please enter a valid SIREN number: exactly 9 digits (for example %s).', 'woocommerce-pdf-invoices-packing-slips' ),
					'552100554'
				)
			);
		}

		return true;
	}

	/**
	 * Normalize a French checkout field value: drop whitespace so a SIREN
	 * like "552 100 554" is stored as 552100554.
	 *
	 * @param string $value Field value.
	 * @param string $type  Field type.
	 * @return string
	 */
	public function normalize( string $value, string $type ): string {
		if ( CheckoutField::TYPE_REGISTRATION_NUMBER === $type ) {
			$value = (string) preg_replace( '/\s+/', '', $value );
		}

		return $value;
	}

	/**
	 * Check whether a value is a valid SIREN: exactly 9 digits, whitespace
	 * removed first. Luhn is not enforced, some real SIRENs fail it
	 * (La Poste, 356000000).
	 *
	 * @param string $value Value without whitespace.
	 * @return bool
	 */
	public static function is_valid_siren( string $value ): bool {
		return 1 === preg_match( '/^\d{9}$/', $value );
	}

}

endif;
