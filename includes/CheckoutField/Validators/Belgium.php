<?php
namespace WPO\IPS\CheckoutField\Validators;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

if ( ! class_exists( '\\WPO\\IPS\\CheckoutField\\Validators\\Belgium' ) ) :

/**
 * Belgian enterprise number: 10 digits, MOD-97 check pair.
 */
class Belgium extends MappingValidator {

	public function __construct() {
		parent::__construct( 'BE' );
	}

	/**
	 * MOD-97 checksum over the first 8 digits.
	 *
	 * @param string $normalized Normalized value.
	 * @return bool|\WP_Error
	 */
	protected function validate_checksum( string $normalized ): bool|\WP_Error {
		if ( strlen( $normalized ) < 10 ) {
			return $this->error();
		}

		$check = 97 - ( (int) substr( $normalized, 0, 8 ) % 97 );

		return (int) substr( $normalized, 8, 2 ) === $check
			? true
			: $this->error();
	}

}

endif;
