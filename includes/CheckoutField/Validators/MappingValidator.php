<?php
namespace WPO\IPS\CheckoutField\Validators;

use WPO\IPS\CheckoutField;
use WPO\IPS\CheckoutField\CountryValidatorInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

if ( ! class_exists( '\\WPO\\IPS\\CheckoutField\\Validators\\MappingValidator' ) ) :

/**
 * Country validator driven by the registration_number mapping.
 *
 * Only the explicit 'validation' metadata is used for validation. Prefix
 * removal and normalization follow the mapping's formatting rules, like
 * the EDI formatter does, so the two never disagree.
 */
class MappingValidator implements CountryValidatorInterface {

	/**
	 * Country code this validator resolves rules for.
	 *
	 * @var string
	 */
	protected string $country;

	/**
	 * @param string $country Country code in ISO 3166-1 alpha-2 format.
	 */
	public function __construct( string $country = '' ) {
		$this->country = strtoupper( trim( $country ) );
	}

	/**
	 * Validate a checkout field value for this country. Empty values always
	 * pass, the field is optional.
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

		$rules = $this->get_validation_rules();

		if ( empty( $rules ) ) {
			return true;
		}

		$clean = $this->clean( $value );

		if ( ! empty( $rules['pattern'] ) && is_string( $rules['pattern'] ) && ! preg_match( $rules['pattern'], $clean ) ) {
			return $this->error();
		}

		$normalized = $this->normalize( $value, $type );

		if ( ! empty( $rules['length'] ) && strlen( $normalized ) !== (int) $rules['length'] ) {
			return $this->error();
		}

		return $this->validate_checksum( $normalized );
	}

	/**
	 * Normalize a checkout field value for this country. Same mapping rules
	 * as the EDI formatter, but without running its output filter.
	 *
	 * @param string $value Field value.
	 * @param string $type  Field type.
	 * @return string
	 */
	public function normalize( string $value, string $type ): string {
		if ( CheckoutField::TYPE_REGISTRATION_NUMBER !== $type ) {
			return $value;
		}

		if ( function_exists( 'wpo_ips_edi_normalize_registration_number' ) ) {
			return wpo_ips_edi_normalize_registration_number( $value, $this->country );
		}

		return $this->clean( $value );
	}

	/**
	 * Checksum hook. No checksum here, dedicated validators override it.
	 *
	 * @param string $normalized Normalized value.
	 * @return bool|\WP_Error
	 */
	protected function validate_checksum( string $normalized ): bool|\WP_Error {
		return true;
	}

	/**
	 * Whether the country mapping declares validation rules.
	 *
	 * @param string $country Country code in ISO 3166-1 alpha-2 format.
	 * @return bool
	 */
	public static function has_validation_rules( string $country ): bool {
		$config = self::resolve_validation_config( $country );

		return ! empty( $config['validation'] ) && is_array( $config['validation'] );
	}

	/**
	 * Get all registration_number mapping entries of a country.
	 *
	 * @param string $country Country code.
	 * @return array
	 */
	protected static function get_mapping_configs( string $country ): array {
		$country = strtoupper( trim( $country ) );

		if ( '' === $country || ! function_exists( 'wpo_ips_edi_get_identifier_mappings' ) ) {
			return array();
		}

		$configs = wpo_ips_edi_get_identifier_mappings( $country, 'registration_number' );

		return is_array( $configs ) ? $configs : array();
	}

	/**
	 * First mapping entry that declares 'validation' metadata.
	 *
	 * @param string $country Country code.
	 * @return array
	 */
	protected static function resolve_validation_config( string $country ): array {
		foreach ( self::get_mapping_configs( $country ) as $config ) {
			if ( is_array( $config ) && ! empty( $config['validation'] ) && is_array( $config['validation'] ) ) {
				return $config;
			}
		}

		return array();
	}

	/**
	 * First mapping entry with formatting rules, same pick as the EDI applier.
	 *
	 * @param string $country Country code.
	 * @return array
	 */
	protected static function resolve_formatting_config( string $country ): array {
		foreach ( self::get_mapping_configs( $country ) as $config ) {
			if ( ! is_array( $config ) ) {
				continue;
			}

			if ( ! empty( $config['strip_prefixes'] ) || ! empty( $config['keep_pattern'] ) || ! empty( $config['length'] ) ) {
				return $config;
			}
		}

		return array();
	}

	/**
	 * Get the validation rules for this country.
	 *
	 * @return array
	 */
	protected function get_validation_rules(): array {
		$config = self::resolve_validation_config( $this->country );
		$rules  = $config['validation'] ?? array();

		return is_array( $rules ) ? $rules : array();
	}

	/**
	 * Strip whitespace and the country prefix, but keep the characters as
	 * entered so the validation pattern can check them.
	 *
	 * @param string $value Field value.
	 * @return string
	 */
	protected function clean( string $value ): string {
		$value  = (string) preg_replace( '/\s+/', '', $value );
		$config = self::resolve_formatting_config( $this->country );

		foreach ( (array) ( $config['strip_prefixes'] ?? array() ) as $prefix ) {
			$prefix = strtoupper( trim( (string) $prefix ) );

			if ( '' !== $prefix ) {
				$value = (string) preg_replace( '/^' . preg_quote( $prefix, '/' ) . '/i', '', $value );
			}
		}

		return $value;
	}

	/**
	 * Build the validation error, labelled with the country's identifier.
	 *
	 * @return \WP_Error
	 */
	protected function error(): \WP_Error {
		$config = self::resolve_validation_config( $this->country );
		$label  = (string) ( $config['label'] ?? '' );

		if ( '' === $label ) {
			$format_config = self::resolve_formatting_config( $this->country );
			$label         = (string) ( $format_config['label'] ?? '' );
		}

		if ( '' === $label && function_exists( 'wpo_ips_edi_get_identifier_mappings' ) ) {
			$label = (string) wpo_ips_edi_get_identifier_mappings( $this->country, 'registration_number', 'label' );
		}

		if ( '' === $label ) {
			$label = __( 'Company registration number', 'woocommerce-pdf-invoices-packing-slips' );
		}

		return new \WP_Error(
			'invalid_registration_number',
			sprintf(
				/* translators: %s: identifier label, e.g. "KVK number" */
				__( 'Please enter a valid %s.', 'woocommerce-pdf-invoices-packing-slips' ),
				$label
			)
		);
	}

}

endif;
