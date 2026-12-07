<?php
namespace WPO\IPS\CheckoutField\Validators;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

if ( ! class_exists( '\\WPO\\IPS\\CheckoutField\\Validators\\Norway' ) ) :

/**
 * Norwegian organisasjonsnummer: 9 digits, MOD-11 check digit.
 */
class Norway extends MappingValidator {

	public function __construct() {
		parent::__construct( 'NO' );
	}

	/**
	 * MOD-11 checksum over the first 8 digits (weights 3,2,7,6,5,4,3,2).
	 *
	 * @param string $normalized Normalized value.
	 * @return bool|\WP_Error
	 */
	protected function validate_checksum( string $normalized ): bool|\WP_Error {
		if ( strlen( $normalized ) < 9 ) {
			return $this->error();
		}

		$weights = array( 3, 2, 7, 6, 5, 4, 3, 2 );
		$sum     = 0;

		foreach ( $weights as $i => $weight ) {
			$sum += ( (int) $normalized[ $i ] ) * $weight;
		}

		$check = 11 - ( $sum % 11 );

		if ( 11 === $check ) {
			$check = 0;
		}

		if ( 10 === $check || (int) $normalized[8] !== $check ) {
			return $this->error();
		}

		return true;
	}

}

endif;
