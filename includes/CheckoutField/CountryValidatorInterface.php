<?php
namespace WPO\IPS\CheckoutField;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

interface CountryValidatorInterface {

	/**
	 * Validate a checkout field value for this country.
	 *
	 * @param string $value Field value.
	 * @param string $type  Field type, e.g. 'custom', 'vat_number' or 'registration_number'.
	 * @return bool|\WP_Error True when valid, WP_Error otherwise.
	 */
	public function validate( string $value, string $type ): bool|\WP_Error;

	/**
	 * Normalize a checkout field value for this country.
	 *
	 * @param string $value Field value.
	 * @param string $type  Field type, e.g. 'custom', 'vat_number' or 'registration_number'.
	 * @return string The normalized value.
	 */
	public function normalize( string $value, string $type ): string;

}
