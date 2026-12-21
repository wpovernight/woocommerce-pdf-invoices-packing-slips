<?php
namespace WPO\IPS\CheckoutField;

use WPO\IPS\CheckoutField\Validators\Belgium;
use WPO\IPS\CheckoutField\Validators\France;
use WPO\IPS\CheckoutField\Validators\MappingValidator;
use WPO\IPS\CheckoutField\Validators\Norway;
use WPO\IPS\CheckoutField\Validators\Sweden;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

if ( ! class_exists( '\\WPO\\IPS\\CheckoutField\\CountryValidatorRegistry' ) ) :

class CountryValidatorRegistry {

	/**
	 * Resolved validators by uppercase country code, cached per request.
	 *
	 * @var array<string, CountryValidatorInterface>|null
	 */
	protected static ?array $validators = null;

	/**
	 * Resolve the country validator. Case-insensitive. Falls back to a
	 * mapping-driven validator when the country mapping declares validation
	 * rules, otherwise null.
	 *
	 * @param string $country Country code.
	 * @return CountryValidatorInterface|null
	 */
	public static function get( string $country ): ?CountryValidatorInterface {
		$country = strtoupper( trim( $country ) );

		if ( '' === $country ) {
			return null;
		}

		self::init_validators();

		if ( isset( self::$validators[ $country ] ) ) {
			return self::$validators[ $country ];
		}

		if ( MappingValidator::has_validation_rules( $country ) ) {
			$validator = new MappingValidator( $country );

			self::$validators[ $country ] = $validator;

			return $validator;
		}

		return null;
	}

	/**
	 * Get all registered country validators, keyed by uppercase country code.
	 *
	 * @return array<string, CountryValidatorInterface>
	 */
	protected static function get_validators(): array {
		self::init_validators();

		return self::$validators;
	}

	/**
	 * Build the registered validator map once per request.
	 *
	 * @return void
	 */
	protected static function init_validators(): void {
		if ( null !== self::$validators ) {
			return;
		}

		self::$validators = array();

		/**
		 * Filter the registered country validators. Runs once, on first
		 * resolution, and the result is cached for the request.
		 *
		 * @param array<string, string|CountryValidatorInterface> $validators Country code => validator class name or instance.
		 */
		$class_map = (array) apply_filters(
			'wpo_ips_checkout_field_country_validators',
			array(
				'BE' => Belgium::class,
				'FR' => France::class,
				'NO' => Norway::class,
				'SE' => Sweden::class,
			)
		);

		foreach ( $class_map as $country => $validator ) {
			$country = strtoupper( trim( (string) $country ) );

			if ( '' === $country ) {
				continue;
			}

			if ( is_string( $validator ) && class_exists( $validator ) && is_subclass_of( $validator, CountryValidatorInterface::class ) ) {
				$validator = new $validator();
			}

			if ( $validator instanceof CountryValidatorInterface ) {
				self::$validators[ $country ] = $validator;
			}
		}
	}

}

endif;
