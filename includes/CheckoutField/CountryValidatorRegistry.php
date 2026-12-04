<?php
namespace WPO\IPS\CheckoutField;

use WPO\IPS\CheckoutField\Validators\France;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

if ( ! class_exists( '\\WPO\\IPS\\CheckoutField\\CountryValidatorRegistry' ) ) :

	class CountryValidatorRegistry {

		/**
		 * Cached country validators, keyed by uppercase ISO 3166-1 alpha-2 code.
		 *
		 * @var array<string, CountryValidatorInterface>|null
		 */
		protected static ?array $validators = null;

		/**
		 * Resolve the country validator for a country code.
		 *
		 * Country codes are resolved case-insensitively; countries without a
		 * registered validator return null and keep the generic behaviour.
		 *
		 * @param string $country Country code in ISO 3166-1 alpha-2 format.
		 * @return CountryValidatorInterface|null
		 */
		public static function get( string $country ): ?CountryValidatorInterface {
			$country = strtoupper( trim( $country ) );

			if ( '' === $country ) {
				return null;
			}

			return self::get_validators()[ $country ] ?? null;
		}

		/**
		 * Get all registered country validators, keyed by uppercase country code.
		 *
		 * @return array<string, CountryValidatorInterface>
		 */
		protected static function get_validators(): array {
			if ( null !== self::$validators ) {
				return self::$validators;
			}

			self::$validators = array();

			/**
			 * Filter the registered checkout field country validators.
			 *
			 * Maps ISO 3166-1 alpha-2 country codes to a CountryValidatorInterface
			 * class name (or instance). Runs on first registry resolution and the
			 * result is cached for the rest of the request, so register on 'init'
			 * or earlier.
			 *
			 * @param array<string, string|CountryValidatorInterface> $validators Country code => validator class name or instance.
			 */
			$class_map = (array) apply_filters(
				'wpo_ips_checkout_field_country_validators',
				array(
					'FR' => France::class,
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

			return self::$validators;
		}

	}

	endif;
