<?php
namespace WPO\IPS\CheckoutField\Validators;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

if ( ! class_exists( '\\WPO\\IPS\\CheckoutField\\Validators\\Sweden' ) ) :

/**
 * Swedish organisationsnummer: 10 digits, Luhn check.
 */
class Sweden extends MappingValidator {

	public function __construct() {
		parent::__construct( 'SE' );
	}

	/**
	 * Luhn checksum over the full value.
	 *
	 * @param string $normalized Normalized value.
	 * @return bool|\WP_Error
	 */
	protected function validate_checksum( string $normalized ): bool|\WP_Error {
		$length = strlen( $normalized );

		if ( 0 === $length || ! ctype_digit( $normalized ) ) {
			return $this->error();
		}

		$sum = 0;

		for ( $i = 0; $i < $length; $i++ ) {
			$digit = (int) $normalized[ $i ];

			if ( 0 === ( $length - $i ) % 2 ) {
				$digit *= 2;

				if ( $digit > 9 ) {
					$digit -= 9;
				}
			}

			$sum += $digit;
		}

		return 0 === $sum % 10
			? true
			: $this->error();
	}

}

endif;
