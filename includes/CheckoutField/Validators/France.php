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
		 * Validate a checkout field value for France.
		 *
		 * A French company registration number is a SIREN: exactly nine numeric
		 * digits, optionally written with formatting whitespace. Empty values are
		 * accepted because the field is optional (B2C customers). Other field
		 * types are not validated here.
		 *
		 * @param string $value Field value.
		 * @param string $type  Field type.
		 * @return bool|\WP_Error True when valid, WP_Error otherwise.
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
		 * Normalize a checkout field value for France.
		 *
		 * SIREN numbers are often written with formatting whitespace (e.g.
		 * "552 100 554"); the whitespace is removed so the stored value is
		 * consistently the plain nine-digit number, matching how the EDI
		 * formatter normalizes the value. Other field types are unchanged.
		 *
		 * @param string $value Field value.
		 * @param string $type  Field type.
		 * @return string The normalized value.
		 */
		public function normalize( string $value, string $type ): string {
			if ( CheckoutField::TYPE_REGISTRATION_NUMBER === $type ) {
				$value = (string) preg_replace( '/\s+/', '', $value );
			}

			return $value;
		}

		/**
		 * Check whether a value is a valid French SIREN number.
		 *
		 * A SIREN is exactly nine numeric digits. Formatting whitespace must be
		 * removed first (see normalize()).
		 *
		 * The Luhn checksum is deliberately not enforced: some SIRENs assigned to
		 * real French companies (e.g. La Poste, 356000000) do not satisfy the Luhn
		 * formula, so a checksum rule would reject valid numbers. Format only.
		 *
		 * @param string $value Value with formatting whitespace removed.
		 * @return bool
		 */
		public static function is_valid_siren( string $value ): bool {
			return 1 === preg_match( '/^\d{9}$/', $value );
		}

	}

	endif;
