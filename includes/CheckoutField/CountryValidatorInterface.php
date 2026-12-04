<?php
namespace WPO\IPS\CheckoutField;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

if ( ! interface_exists( '\\WPO\\IPS\\CheckoutField\\CountryValidatorInterface' ) ) :

interface CountryValidatorInterface {

	/**
	 * Validate a checkout field value for this country.
	 *
	 * @param string $value Field value.
	 * @param string $type  Field type.
	 * @return bool|\WP_Error
	 */
	public function validate( string $value, string $type ): bool|\WP_Error;

	/**
	 * Normalize a checkout field value for this country.
	 *
	 * @param string $value Field value.
	 * @param string $type  Field type.
	 * @return string
	 */
	public function normalize( string $value, string $type ): string;

}

endif;
