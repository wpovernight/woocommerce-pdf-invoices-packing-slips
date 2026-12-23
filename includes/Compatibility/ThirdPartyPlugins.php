<?php
namespace WPO\IPS\Compatibility;

use WPO\IPS\Documents\BulkDocument;
use WPO\IPS\Documents\OrderDocument;
use WPO\IPS\Documents\Summary;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

if ( ! class_exists( '\\WPO\\IPS\\Compatibility\\ThirdPartyPlugins' ) ) :

class ThirdPartyPlugins {

	protected static ?self $_instance = null;

	/**
	 * Singleton instance
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( is_null( self::$_instance ) ) {
			self::$_instance = new self();
		}
		return self::$_instance;
	}

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->register_subscriptions_hooks();
		$this->register_item_row_class_hooks();
		$this->register_composite_products_hooks();
		$this->register_mix_and_match_hooks();
		$this->register_order_status_hooks();
		$this->register_aelia_hooks();
		$this->register_german_market_hooks();
		$this->register_dokan_hooks();
		$this->register_reminder_email_hooks();
	}

	/**
	 * Reset invoice data for WooCommerce subscription renewal orders
	 * https://wordpress.org/support/topic/subscription-renewal-duplicate-invoice-number?replies=6#post-6138110
	 *
	 * @param \WC_Order $renewal_order The renewal order being created
	 * @param \WC_Order $original_order The original parent order for the subscription
	 * @param int $product_id The product ID for the subscription being renewed
	 * @param string $new_order_role The role of the new order (renewal or resubscribe)
	 * @return \WC_Order The renewal order with reset invoice data
	 */
	public function woocommerce_subscriptions_renewal_order_created( $renewal_order, $original_order, $product_id, $new_order_role ) {
		$this->reset_invoice_data( $renewal_order );
		return $renewal_order;
	}

	/**
	 * Adjusts meta data during WooCommerce Subscriptions renewal/resubscribe order creation.
	 *
	 * @param array      $meta       Meta data being copied to the renewal order.
	 * @param \WC_Order  $to_order   The renewal/resubscribe order being created.
	 * @param \WC_Order  $from_order The parent/original order the renewal is based on.
	 *
	 * @return array Filtered meta data to be applied to the renewal order.
	 */
	public function wcs_renewal_order_meta( $meta, $to_order, $from_order ) {
		if ( empty( $meta ) ) {
			return $meta;
		}

		$documents      = WPO_WCPDF()->get_instance( 'documents' )->get_documents();
		$documents_meta = array();

		foreach ( $documents as $document ) {
			$document_data_keys = apply_filters( 'wpo_wcpdf_delete_document_data_keys', array(
				'settings',
				'date',
				'date_formatted',
				'number',
				'number_data',
				'notes',
				'exists',
			), $document );

			$document_meta   = array_map( function ( $data_key ) use ( $document ) {
				return "_wcpdf_{$document->slug}_{$data_key}";
			}, $document_data_keys );
			$document_meta[] = "_wcpdf_formatted_{$document->slug}_number"; // legacy meta key
			$documents_meta  = array_merge( $documents_meta, $document_meta );
		}

		// The old deprecated hook (`wcs_renewal_order_meta`) sends $meta with this data structure: array(... , array( "meta_key":"_wcpdf_invoice_number","meta_value":"158" ), ...)
		// The new hook (`wc_subscriptions_renewal_order_data`) sends $meta with this data structure: array(... ,"_wcpdf_invoice_number":"158", ...)
		// With the new hook, values can be arrays too (e.g. unserialized `_wcpdf_invoice_number_data` under HPOS), so the format must be detected from the hook, not from the value type.
		$legacy_format = in_array( current_filter(), array( 'wcs_renewal_order_meta', 'wcs_resubscribe_order_meta' ), true );

		foreach ( $meta as $key => $value ) {
			$meta_key = $legacy_format ? ( is_array( $value ) ? ( $value['meta_key'] ?? null ) : null ) : $key;
			if ( in_array( $meta_key, $documents_meta, true ) ) {
				unset( $meta[ $key ] );
			}
		}

		$set_meta = static function ( string $key, $value ) use ( &$meta, $legacy_format ): void {
			if ( ! $legacy_format ) {
				$meta[ $key ] = $value;
				return;
			}

			foreach ( $meta as &$entry ) {
				if ( is_array( $entry ) && ( $entry['meta_key'] ?? null ) === $key ) {
					$entry['meta_value'] = $value;
					return;
				}
			}
			unset( $entry );

			$meta[] = array( 'meta_key' => $key, 'meta_value' => $value );
		};

		$checkout_field = \WPO_WCPDF()->get_instance( 'checkout_field' );
		foreach ( $checkout_field->get_types() as $type ) {
			$value = $checkout_field->get_order_value( $from_order, $type );
			if ( null !== $value ) {
				$set_meta( $checkout_field->get_order_meta_key( $type ), $value );
			}
		}

		// Copy parent order meta into renewal order.
		$keys_to_copy = array(
			'_peppol_endpoint_eas',
			'_peppol_endpoint_id',
		);

		foreach ( $keys_to_copy as $key ) {
			$value = $from_order->get_meta( $key, true );

			if ( '' === $value || null === $value ) {
				continue;
			}

			$set_meta( $key, $value );
		}

		return $meta;
	}

	/**
	 * WooCommerce Order Status & Actions Manager emails compatibility
	 *
	 * @param array $emails Array of email IDs and names
	 * @return array Filtered array of email IDs and names, with custom statuses from WooCommerce Order Status & Actions Manager added
	 */
	public function wc_order_status_actions_emails( array $emails ): array {
		// get list of custom statuses from WooCommerce Custom Order Status & Actions
		// status slug => status name
		$custom_statuses = \WC_Custom_Status::get_status_list_names();
		// append _email to slug (=email_id) and add to emails list
		foreach ( $custom_statuses as $status_slug => $status_name ) {
			$emails[ $status_slug . '_email' ] = $status_name;
		}

		return $emails;
	}


	/**
	 * Aelia Currency Switcher compatibility
	 * Applies decimal & Thousand separator settings
	 * 
	 * @param string $document_type
	 * @param OrderDocument|BulkDocument|Summary $document
	 * @return void
	 */
	public function aelia_currency_formatting( string $document_type, OrderDocument|BulkDocument|Summary $document ): void {
		add_filter( 'wc_price_args', array( $this, 'aelia_currency_price_args' ), 10, 1 );
	}

	/**
	 * Filter callback to apply Aelia Currency Switcher formatting settings to prices in documents.
	 *
	 * @param array $args The arguments for wc_price formatting.
	 * @return array The modified arguments with Aelia Currency Switcher settings applied if relevant.
	 */
	public function aelia_currency_price_args( array $args ): array {
		if ( ! empty( $args['currency'] ) && class_exists( "\\Aelia\\WC\\CurrencySwitcher\\WC_Aelia_CurrencySwitcher" ) ) {
			$cs_settings = \Aelia\WC\CurrencySwitcher\WC_Aelia_CurrencySwitcher::settings();
			$args['decimal_separator']  = $cs_settings->get_currency_decimal_separator( $args['currency'] );
			$args['thousand_separator'] = $cs_settings->get_currency_thousand_separator( $args['currency'] );
		}
		
		return $args;
	}

	/**
	 * Avoid double images from German Market
	 * 
	 * @param string $document_type
	 * @param OrderDocument|BulkDocument|Summary $document
	 * @return void
	 */
	public function remove_wgm_thumbnails( string $document_type, OrderDocument|BulkDocument|Summary $document ): void {
		remove_filter( 'woocommerce_order_item_name', array( 'WGM_Product', 'add_thumbnail_to_order' ), 100, 3 );
	}

	/**
	 * Restore above filter after document generation
	 * 
	 * @param string $document_type
	 * @param OrderDocument|BulkDocument|Summary $document
	 * @return void
	 */
	public function restore_wgm_thumbnails( string $document_type, OrderDocument|BulkDocument|Summary $document ): void {
		if ( is_callable( array( 'WGM_Product', 'add_thumbnail_to_order' ) ) && get_option( 'german_market_product_images_in_order', 'off' ) == 'on' ) {
			add_filter( 'woocommerce_order_item_name', array( 'WGM_Product', 'add_thumbnail_to_order' ), 100, 3 );
		}
	}
	
	/**
	 * Hide the composite order prices that WooCommerce Composite Products hides.
	 *
	 * Composite Products adds the component subtotals to the container item subtotal, so the
	 * component prices would otherwise be listed twice (once on the container and once on the
	 * components). We also keep the container and component prices empty when Composite Products
	 * hides them, instead of falling back to our own price.
	 *
	 * @param array  $data
	 * @param mixed  $order
	 * @param string $document_type
	 * @return array
	 */
	public function composite_products_order_price( $data, $order, $document_type = '' ) {
		if (
			! is_array( $data )                               ||
			! $order instanceof \WC_Abstract_Order            ||
			! isset( $data['item'] )                          ||
			! $data['item'] instanceof \WC_Order_Item_Product
		) {
			return $data;
		}

		$container_item = wc_cp_get_composited_order_item_container( $data['item'], $order );

		if ( empty( $container_item ) && ! wc_cp_is_composite_container_order_item( $data['item'] ) ) {
			return $data;
		}

		$order_price = $order->get_formatted_line_subtotal( $data['item'] );

		if ( '' === trim( wp_strip_all_tags( (string) $order_price ) ) ) {
			$data['order_price'] = '';
		} elseif (
			! empty( $container_item ) &&
			// Composite Products filter: whether component subtotals are included in the container subtotal.
			apply_filters( 'woocommerce_add_composited_order_item_subtotals', true, $container_item, $order )
		) {
			$data['order_price'] = '';
		}

		return $data;
	}

	/**
	 * Output WooCommerce Composite Products styles for the Simple template,
	 * only when the order contains composite products.
	 *
	 * @param string                     $document_type
	 * @param OrderDocument|Summary|null $document
	 * @return void
	 */
	public function composite_products_styles( string $document_type, OrderDocument|Summary|null $document = null ): void {
		if ( empty( $document ) || empty( $document->order ) || ! $document->order instanceof \WC_Abstract_Order ) {
			return;
		}

		$template_path    = explode( '/', untrailingslashit( $document->get_template_path() ) );
		$current_template = end( $template_path );

		if ( 'Simple' !== $current_template ) {
			return;
		}

		$has_composite_items = false;
		foreach ( $document->order->get_items() as $item ) {
			if ( wc_cp_is_composite_container_order_item( $item ) ) {
				$has_composite_items = true;
				break;
			}
		}

		if ( ! $has_composite_items ) {
			return;
		}
		?>
		.order-details tr.component_table_item td.product {
			padding-left: 5mm;
		}

		.order-details tr.component_container_table_item td {
			border-bottom: 0;
		}

		.order-details tr.component_table_item td {
			border: 0;
		}

		/* keep a composite product and its components on the same page */
		.order-details tr.component_container_table_item {
			page-break-after: avoid;
		}

		.order-details tr.component_table_item {
			page-break-before: avoid;
		}
		<?php
	}

	/**
	 * Hide the order prices that WooCommerce Mix and Match Products hides or shows on the container.
	 *
	 * Mix and Match stores each child item with its own subtotal, and a container priced per product
	 * with a zero subtotal. The stored order data is never changed: only when the order is displayed,
	 * Mix and Match filters 'woocommerce_order_formatted_line_subtotal' to show the child item subtotals
	 * added to the container's. The child prices would otherwise be listed twice (once in the
	 * container's displayed price and once on the child items), so we hide them. When the container
	 * has a static price, Mix and Match hides the child prices, so we keep them empty instead of
	 * falling back to our own price.
	 *
	 * Since Mix and Match 3.0, the 'wc_mnm_add_child_order_item_subtotals' filter can turn off adding
	 * the child item subtotals to the container's displayed price. The child items then show their own
	 * prices, so we hide the container's zero price instead, as long as a child item shows a price.
	 *
	 * @param array  $data
	 * @param mixed  $order
	 * @param string $document_type
	 * @return array
	 */
	public function mix_and_match_order_price( $data, $order, $document_type = '' ) {
		if (
			! is_array( $data )                               ||
			! $order instanceof \WC_Abstract_Order            ||
			! isset( $data['item'] )                          ||
			! $data['item'] instanceof \WC_Order_Item_Product
		) {
			return $data;
		}

		if ( wc_mnm_is_container_order_item( $data['item'] ) ) {
			if (
				0.0 === (float) $data['item']->get_subtotal() &&
				// Mix and Match 3.0+ filter: whether child item subtotals are added to the container's displayed subtotal.
				// Earlier versions have no filter and always add them, which matches the default.
				! apply_filters( 'wc_mnm_add_child_order_item_subtotals', true, $data['item'], $order )
			) {
				foreach ( wc_mnm_get_child_order_items( $data['item'], $order ) as $child_item ) {
					if ( '' !== trim( wp_strip_all_tags( (string) $order->get_formatted_line_subtotal( $child_item ) ) ) ) {
						$data['order_price'] = '';
						break;
					}
				}
			}

			return $data;
		}

		$container_item = wc_mnm_get_order_item_container( $data['item'], $order );

		if ( empty( $container_item ) ) {
			return $data;
		}

		$order_price = $order->get_formatted_line_subtotal( $data['item'] );

		if (
			'' === trim( wp_strip_all_tags( (string) $order_price ) ) ||
			// Mix and Match 3.0+ filter: whether child item subtotals are added to the container's displayed subtotal.
			// Earlier versions have no filter and always add them, which matches the default.
			apply_filters( 'wc_mnm_add_child_order_item_subtotals', true, $container_item, $order )
		) {
			$data['order_price'] = '';
		}

		return $data;
	}

	/**
	 * Output WooCommerce Mix and Match Products styles for the Simple template,
	 * only when the order contains Mix and Match containers.
	 *
	 * @param string                     $document_type
	 * @param OrderDocument|Summary|null $document
	 * @return void
	 */
	public function mix_and_match_styles( string $document_type, OrderDocument|Summary|null $document = null ): void {
		if ( empty( $document ) || empty( $document->order ) || ! $document->order instanceof \WC_Abstract_Order ) {
			return;
		}

		$template_path    = explode( '/', untrailingslashit( $document->get_template_path() ) );
		$current_template = end( $template_path );

		if ( 'Simple' !== $current_template ) {
			return;
		}

		$has_mix_and_match_items = false;
		foreach ( $document->order->get_items() as $item ) {
			if ( wc_mnm_is_container_order_item( $item ) ) {
				$has_mix_and_match_items = true;
				break;
			}
		}

		if ( ! $has_mix_and_match_items ) {
			return;
		}
		?>
		.order-details tr.mnm_table_item td.product {
			padding-left: 5mm;
		}

		.order-details tr.mnm_table_container td {
			border-bottom: 0;
		}

		.order-details tr.mnm_table_item td {
			border: 0;
		}

		/* keep a Mix and Match container and its child items on the same page */
		.order-details tr.mnm_table_container {
			page-break-after: avoid;
		}

		.order-details tr.mnm_table_item {
			page-break-before: avoid;
		}
		<?php
	}

	/**
	 * Filter callback to add Dokan vendor data as seller/supplier data for CII and UBL documents.
	 *
	 * @param array  $data
	 * @param object $handler
	 * @return array
	 */
	public function edi_dokan_vendor_data( array $data, object $handler ): array {
		// Dokan not active, bail out.
		if ( ! function_exists( 'dokan_get_seller_id_by_order' ) || ! function_exists( 'dokan_get_store_info' ) || ! function_exists( 'dokan' ) ) {
			return $data;
		}

		// Try to get the order from the handler.
		if ( empty( $handler ) || ! isset( $handler->document ) || empty( $handler->document->order ) ) {
			return $data;
		}

		$order_id = $handler->document->order->get_id();
		if ( ! $order_id ) {
			return $data;
		}

		// Get Dokan vendor ID.
		$vendor_id = dokan_get_seller_id_by_order( $order_id );
		if ( ! $vendor_id ) {
			return $data;
		}

		$vendor = dokan()->vendor->get( $vendor_id );
		if ( ! $vendor ) {
			return $data;
		}

		// Shop name.
		$shop_name = $vendor->get_shop_name();
		if ( ! empty( $shop_name ) ) {
			$shop_name = wpo_ips_edi_sanitize_string( $shop_name );

			if ( array_key_exists( 'name', $data ) ) {
				$data['name'] = $shop_name; // CII
			}

			if ( array_key_exists( 'company', $data ) ) {
				$data['company'] = $shop_name; // UBL
			}
		}

		// Address.
		$store_info = dokan_get_store_info( $vendor_id );
		$address    = isset( $store_info['address'] ) && is_array( $store_info['address'] ) ? $store_info['address'] : array();

		if ( ! empty( $address['zip'] ) && array_key_exists( 'postcode', $data ) ) {
			$data['postcode'] = wpo_ips_edi_sanitize_string( $address['zip'] );
		}

		if ( ! empty( $address['street_1'] ) ) {
			$address_line = wpo_ips_edi_sanitize_string( $address['street_1'] );

			if ( array_key_exists( 'address_line', $data ) ) {
				$data['address_line'] = $address_line; // CII
			}

			if ( array_key_exists( 'address_line_1', $data ) ) {
				$data['address_line_1'] = $address_line; // UBL
			}
		}

		if ( ! empty( $address['city'] ) && array_key_exists( 'city', $data ) ) {
			$data['city'] = wpo_ips_edi_sanitize_string( $address['city'] );
		}

		if ( ! empty( $address['country'] ) && array_key_exists( 'country_code', $data ) ) {
			$data['country_code'] = wpo_ips_edi_sanitize_string( $address['country'] );
		}

		// VAT number.
		if ( array_key_exists( 'vat_number', $data ) ) {
			$vat_number = get_user_meta( $vendor_id, 'dokan_vat_number', true );
			if ( ! empty( $vat_number ) ) {
				$data['vat_number'] = $vat_number;
			}
		}

		// CoC number (UBL only, if supported by Dokan).
		if ( array_key_exists( 'coc_number', $data ) ) {
			$coc_number = get_user_meta( $vendor_id, 'dokan_coc_number', true );

			if ( empty( $coc_number ) ) {
				// fallback if another plugin stores it differently
				$coc_number = get_user_meta( $vendor_id, 'coc_number', true );
			}

			if ( ! empty( $coc_number ) ) {
				$data['coc_number'] = $coc_number;
			}
		}

		return $data;
	}

	/**
	 * Register hooks for WooCommerce Subscriptions compatibility
	 * 
	 * @return void
	 */
	private function register_subscriptions_hooks(): void {
		if ( ! class_exists( 'WC_Subscriptions' ) ) {
			return;
		}

		if ( version_compare( \WC_Subscriptions::$version, '2.0', '<' ) ) {
			add_action( 'woocommerce_subscriptions_renewal_order_created', array( $this, 'woocommerce_subscriptions_renewal_order_created' ), 10, 4 );
		} elseif ( version_compare( \WC_Subscriptions::$version, '4.7.0', '<' ) ) {
			add_filter( 'wcs_renewal_order_meta', array( $this, 'wcs_renewal_order_meta' ), 10, 3 );
			add_filter( 'wcs_resubscribe_order_meta', array( $this, 'wcs_renewal_order_meta' ), 10, 3 );
		} else {
			add_filter( 'wc_subscriptions_renewal_order_data', array( $this, 'wcs_renewal_order_meta' ), 10, 3 );
			add_filter( 'wc_subscriptions_resubscribe_order_data', array( $this, 'wcs_renewal_order_meta' ), 10, 3 );
		}
	}
	
	/**
	 * Register hooks to add CSS classes to item rows for compatibility with product bundles, chained products, composite products and mix and match products
	 *
	 * @return void
	 */
	private function register_item_row_class_hooks(): void {
		$has_wc_bundles         = class_exists( 'WC_Bundles' );
		$has_wpc_bundles        = class_exists( 'WPCleverWoosb' );
		$has_yith_bundles       = class_exists( 'YITH_WCPB' ) || class_exists( 'YITH_WCPB_Frontend' );
		$has_chained_products   = class_exists( 'SA_WC_Chained_Products' ) || class_exists( 'WC_Chained_Products' );
		$has_composite_products = function_exists( 'wc_cp_is_composited_order_item' ) && function_exists( 'wc_cp_is_composite_container_order_item' );
		$has_mix_and_match      = function_exists( 'wc_mnm_get_order_item_container' ) && function_exists( 'wc_mnm_is_container_order_item' );

		if (
			! $has_wc_bundles &&
			! $has_wpc_bundles &&
			! $has_yith_bundles &&
			! $has_chained_products &&
			! $has_composite_products &&
			! $has_mix_and_match
		) {
			return;
		}

		add_filter(
			'wpo_wcpdf_item_row_class',
			function( string $classes, string $document_type, \WC_Abstract_Order $order, int $item_id = 0 ) use (
				$has_wc_bundles,
				$has_wpc_bundles,
				$has_yith_bundles,
				$has_chained_products,
				$has_composite_products,
				$has_mix_and_match
			): string {
				if ( empty( $item_id ) ) {
					$item_id = $this->get_item_id_from_classes( $classes );
				}

				if ( empty( $item_id ) ) {
					return $classes;
				}

				if ( $has_wc_bundles ) {
					$classes = $this->maybe_add_wc_bundles_classes( $classes, $order, $item_id );
				}

				if ( $has_wpc_bundles ) {
					$classes = $this->maybe_add_wpc_bundles_classes( $classes, $order, $item_id );
				}

				if ( $has_yith_bundles ) {
					$classes = $this->maybe_add_yith_bundles_classes( $classes, $order, $item_id );
				}

				if ( $has_chained_products ) {
					$classes = $this->maybe_add_chained_product_class( $classes, $order, $item_id );
				}

				if ( $has_composite_products ) {
					$classes = $this->maybe_add_composite_product_class( $classes, $order, $item_id );
				}

				if ( $has_mix_and_match ) {
					$classes = $this->maybe_add_mix_and_match_class( $classes, $order, $item_id );
				}

				return $classes;
			},
			10,
			4
		);
	}
	
	/**
	 * Register hooks for WooCommerce Composite Products compatibility
	 *
	 * @return void
	 */
	private function register_composite_products_hooks(): void {
		if (
			! function_exists( 'wc_cp_get_composited_order_item_container' ) ||
			! function_exists( 'wc_cp_is_composite_container_order_item' )
		) {
			return;
		}

		add_filter( 'wpo_wcpdf_order_item_data', array( $this, 'composite_products_order_price' ), 10, 3 );
		add_action( 'wpo_wcpdf_custom_styles', array( $this, 'composite_products_styles' ), 10, 2 );
	}

	/**
	 * Register hooks for WooCommerce Mix and Match Products compatibility
	 *
	 * @return void
	 */
	private function register_mix_and_match_hooks(): void {
		if (
			! function_exists( 'wc_mnm_get_order_item_container' ) ||
			! function_exists( 'wc_mnm_is_container_order_item' ) ||
			! function_exists( 'wc_mnm_get_child_order_items' )
		) {
			return;
		}

		add_filter( 'wpo_wcpdf_order_item_data', array( $this, 'mix_and_match_order_price' ), 10, 3 );
		add_action( 'wpo_wcpdf_custom_styles', array( $this, 'mix_and_match_styles' ), 10, 2 );
	}

	/**
	 * Register hooks for WooCommerce Order Status & Actions Manager compatibility
	 * 
	 * @return void
	 */
	private function register_order_status_hooks(): void {
		if ( ! class_exists( 'WC_Custom_Status' ) ) {
			return;
		}

		add_filter( 'wpo_wcpdf_wc_emails', array( $this, 'wc_order_status_actions_emails' ), 10, 1 );
	}
	
	/**
	 * Register hooks for Aelia Currency Switcher compatibility
	 * 
	 * @return void
	 */
	private function register_aelia_hooks(): void {
		if ( empty( $GLOBALS['woocommerce-aelia-currencyswitcher'] ) ) {
			return;
		}

		add_action( 'wpo_wcpdf_before_html', array( $this, 'aelia_currency_formatting' ), 10, 2 );
	}
	
	/**
	 * Register hooks for German Market compatibility
	 * 
	 * @return void
	 */
	private function register_german_market_hooks(): void {
		if ( ! class_exists( 'WGM_Product' ) ) {
			return;
		}

		add_action( 'wpo_wcpdf_before_html', array( $this, 'remove_wgm_thumbnails' ), 10, 2 );
		add_action( 'wpo_wcpdf_after_html', array( $this, 'restore_wgm_thumbnails' ), 10, 2 );
	}
	
	/**
	 * Register hooks for Dokan compatibility
	 * 
	 * @return void
	 */
	private function register_dokan_hooks(): void {
		if (
			! function_exists( 'dokan_get_seller_id_by_order' ) ||
			! function_exists( 'dokan_get_store_info' )         ||
			! function_exists( 'dokan' )                        ||
			! function_exists( 'wpo_ips_edi_is_available' )     ||
			! wpo_ips_edi_is_available()
		) {
			return;
		}

		add_filter( 'wpo_ips_edi_cii_seller_data', array( $this, 'edi_dokan_vendor_data' ), 10, 2 );
	}

	/**
	 * Register hooks for Smart Reminder Email Plugin.
	 *
	 * @return void
	 */
	private function register_reminder_email_hooks(): void {
		// Provide the payment reminder templates, only built when the Smart Reminder Email plugin requests them.
		add_filter( 'wpo_wcsre_email_templates', array( $this, 'add_payment_reminder_email_templates' ) );

		// Handle the payment details placeholder used in the customer template.
		add_filter( 'wpo_wcsre_replace_wpo_ips_payment_details', array( $this, 'get_payment_reminder_payment_details' ), 10, 2 );

		// Handle invoice creation trigger.
		add_filter( 'wpo_wcsre_after_status_options', array( $this, 'add_invoice_creation_trigger_to_reminder_email' ) );
		add_action( 'wpo_ips_document_created', array( $this, 'schedule_payment_reminder_email_on_invoice_creation' ), 10, 2 );

		// Keep the scheduled reminders in line with the invoice.
		add_action( 'wpo_ips_document_date_changed', array( $this, 'reschedule_payment_reminder_emails_on_invoice_date_change' ), 10, 2 );
		add_action( 'wpo_wcpdf_delete_document', array( $this, 'unschedule_payment_reminder_emails_on_invoice_deletion' ), 10, 2 );
	}

	/**
	 * WooCommerce Product Bundles
	 * 
	 * @param string             $classes
	 * @param \WC_Abstract_Order $order
	 * @param int                $item_id
	 * @return string
	 */
	private function maybe_add_wc_bundles_classes( string $classes, \WC_Abstract_Order $order, int $item_id ): string {
		$bundled_by    = wc_get_order_item_meta( $item_id, '_bundled_by', true );
		$bundled_items = wc_get_order_item_meta( $item_id, '_bundled_items', true );

		if ( $bundled_by ) {
			$classes = $classes . ' bundled-item';
			$hidden  = wc_get_order_item_meta( $item_id, '_bundled_item_hidden', true );

			// check bundled item visibility
			if ( $hidden ) {
				$classes = $classes . ' hidden';
			}

			return $classes;
			
		} elseif ( $bundled_items ) {
			return  $classes . ' product-bundle';
		}

		return $classes;
	}

	/**
	 * WPC Product Bundles
	 * 
	 * @param string             $classes
	 * @param \WC_Abstract_Order $order
	 * @param int                $item_id
	 * @return string
	 */
	private function maybe_add_wpc_bundles_classes( string $classes, \WC_Abstract_Order $order, int $item_id ): string {
		// Add row classes
		$refunded_item_id = wc_get_order_item_meta( $item_id, '_refunded_item_id', true );
		$class_item_id    = ! empty( $refunded_item_id ) ? $refunded_item_id : $item_id;
		$bundled_by       = wc_get_order_item_meta( $class_item_id, '_woosb_parent_id', true );
		$bundled_items    = wc_get_order_item_meta( $class_item_id, '_woosb_ids', true );

		if ( $bundled_by ) {
			$classes = $classes . ' bundled-item';
		} elseif ( $bundled_items ) {
			$classes = $classes . ' product-bundle';
		}

		return $classes;
	}

	/**
	 * YITH WooCommerce Product Bundles compatibility
	 *
	 * @param string             $classes
	 * @param \WC_Abstract_Order $order
	 * @param int                $item_id
	 * @return string
	 */
	private function maybe_add_yith_bundles_classes( string $classes, \WC_Abstract_Order $order, int $item_id ): string {
		$product    = null;
		$bundled_by = null;

		foreach ( $order->get_items() as $order_item_id => $order_item ) {
			if ( absint( $order_item_id ) === $item_id ) {
				$product    = $order_item->get_product();
				$bundled_by = $order_item->get_meta( '_bundled_by', true );
				break;
			}
		}

		if ( ! $product instanceof \WC_Product ) {
			return $classes;
		}

		if ( 'yith_bundle' === $product->get_type() ) {
			$classes .= ' product-bundle';
		} elseif ( ! empty( $bundled_by ) ) {
			$classes .= ' bundled-item';
		}

		return $classes;
	}

	/**
	 * WooCommerce Chained Products
	 * 
	 * @param string             $classes
	 * @param \WC_Abstract_Order $order
	 * @param int                $item_id
	 * @return string
	 */
	private function maybe_add_chained_product_class( string $classes, \WC_Abstract_Order $order, int $item_id ): string {
		$chained_product_of = wc_get_order_item_meta( $item_id, '_chained_product_of', true );

		if ( $chained_product_of ) {
			return  $classes . ' chained-product';
		}

		return $classes;
	}

	/**
	 * WooCommerce Composite Products
	 * 
	 * @param string             $classes
	 * @param \WC_Abstract_Order $order
	 * @param int                $item_id
	 * @return string
	 */
	private function maybe_add_composite_product_class( string $classes, \WC_Abstract_Order $order, int $item_id ): string {
		// get order item object
		$order_items = $order->get_items();
		foreach ( $order_items as $order_item_id => $order_item ) {
			if ( absint( $order_item_id ) === $item_id ) {
				if ( wc_cp_is_composited_order_item( $order_item, $order ) ) {
					$classes .= ' component_table_item';
				} elseif ( wc_cp_is_composite_container_order_item( $order_item ) ) {
					$classes .= ' component_container_table_item';
				}
				break;
			}
		}

		return $classes;
	}

	/**
	 * WooCommerce Mix and Match Products
	 *
	 * @param string             $classes
	 * @param \WC_Abstract_Order $order
	 * @param int                $item_id
	 * @return string
	 */
	private function maybe_add_mix_and_match_class( string $classes, \WC_Abstract_Order $order, int $item_id ): string {
		$order_item = $order->get_item( $item_id );

		if ( ! $order_item instanceof \WC_Order_Item_Product ) {
			return $classes;
		}

		if ( wc_mnm_get_order_item_container( $order_item, $order ) ) {
			$classes .= ' mnm_table_item';
		} elseif ( wc_mnm_is_container_order_item( $order_item ) ) {
			$classes .= ' mnm_table_container';
		}

		return $classes;
	}
	
	/**
	 * Reset invoice data for a given order.
	 *
	 * @param \WC_Order|int $order The order object or ID.
	 * @return void
	 */
	private function reset_invoice_data ( $order ) {
		if ( ! is_object( $order ) ) {
			$order = wc_get_order( $order );
		}
		// delete invoice number, invoice date & invoice exists meta
		$order->delete_meta_data( '_wcpdf_invoice_number' );
		$order->delete_meta_data( '_wcpdf_invoice_number_data' );
		$order->delete_meta_data( '_wcpdf_formatted_invoice_number' );
		$order->delete_meta_data( '_wcpdf_invoice_date' );
		$order->delete_meta_data( '_wcpdf_invoice_exists' );

		$order->save_meta_data();
	}
	
	/**
	 * Backwards compatibility helper function: try to get item ID from row class
	 * 
	 * @param string $classes  CSS classes for item row (tr)
	 * @return int|false Item ID if found, false if not found
	 */
	private function get_item_id_from_classes( string $classes ) {
		$class_array = explode( ' ', $classes );
		foreach ( $class_array as $class ) {
			if ( is_numeric( $class ) ) {
				$item_id = $class;
				break;
			}
		}

		// if still empty, we lost the item id somewhere :(
		if ( empty( $item_id ) ) {
			return false;
		} else {
			return $item_id;
		}
	}

	/**
	 * Add the payment reminder email templates to the Smart Reminder Email plugin.
	 *
	 * Templates that already have a reminder email are left out, so they can't be created twice.
	 *
	 * @param array $templates
	 *
	 * @return array
	 */
	public function add_payment_reminder_email_templates( array $templates ): array {
		$due_date_days = $this->get_payment_reminder_due_date_days();

		if ( ! $this->is_smart_reminder_email_supported() || is_null( $due_date_days ) ) {
			return $templates;
		}

		$default_trigger_days = array(
			// One month after the due date, so the customer can respond to the last reminder first.
			'admin'    => array( $due_date_days + 30 ),
			// Two days before and one week after the due date.
			'customer' => array( $due_date_days - 2, $due_date_days + 7 ),
		);

		foreach ( $this->get_payment_reminder_email_template_keys() as $type => $template_key ) {
			if ( $this->payment_reminder_email_exists( $type ) ) {
				continue;
			}

			$content      = apply_filters( "wpo_ips_payment_reminder_{$type}_email_content", $this->get_payment_reminder_email_content( $type ) );
			$trigger_days = apply_filters( "wpo_ips_payment_reminder_{$type}_email_trigger_days", $default_trigger_days[ $type ] );
			$template     = $this->get_payment_reminder_email_template( $type, (string) $content, (array) $trigger_days );

			if ( ! empty( $template ) ) {
				$templates[ $template_key ] = $template;
			}
		}

		return $templates;
	}

	/**
	 * Check if Smart Reminder Email plugin is supported.
	 *
	 * @return bool
	 */
	public function is_smart_reminder_email_supported(): bool {
		return function_exists( 'WPO_WCSRE' ) && version_compare( \WPO_WCSRE()->version, '2.14.0', '>=' );
	}

	/**
	 * Get the number of due date days the payment reminders are based on.
	 *
	 * @return int|null Null when the invoice due date is disabled.
	 */
	public function get_payment_reminder_due_date_days(): ?int {
		$invoice_settings = WPO_WCPDF()->get_instance( 'settings' )->get_document_settings( 'invoice', 'pdf' );

		if ( empty( $invoice_settings['due_date'] ) ) {
			return null;
		}

		return absint( $invoice_settings['due_date_days'] ?? 30 ); // Same default as the setting.
	}

	/**
	 * Get the Smart Reminder Email template keys for the payment reminder emails.
	 *
	 * @return array
	 */
	public function get_payment_reminder_email_template_keys(): array {
		return array(
			'admin'    => 'wpo-ips-admin-payment-reminder',
			'customer' => 'wpo-ips-customer-payment-reminder',
		);
	}

	/**
	 * Get the trigger ID prefix, used to recognize the reminder emails created from our templates.
	 *
	 * @param string $type Reminder email type: 'admin' or 'customer'.
	 *
	 * @return string
	 */
	private function get_payment_reminder_trigger_id_prefix( string $type ): string {
		return "trigger_wpo_ips_{$type}_payment_reminder_";
	}

	/**
	 * Check if all payment reminder emails were already created.
	 *
	 * @return bool
	 */
	public function payment_reminder_emails_exist(): bool {
		foreach ( array_keys( $this->get_payment_reminder_email_template_keys() ) as $type ) {
			if ( ! $this->payment_reminder_email_exists( $type ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Check if a reminder email was already created from our template. Trashed emails don't count.
	 *
	 * @param string $type Reminder email type: 'admin' or 'customer'.
	 *
	 * @return bool
	 */
	private function payment_reminder_email_exists( string $type ): bool {
		$email_ids = get_posts( array(
			'post_type'      => 'wc_reminder_email',
			'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- only runs when creating emails or showing the invoice settings.
				array(
					'key'     => '_triggers',
					'value'   => $this->get_payment_reminder_trigger_id_prefix( $type ),
					'compare' => 'LIKE',
				),
			),
		) );

		return ! empty( $email_ids );
	}

	/**
	 * Get the content for a payment reminder email from its template partial.
	 *
	 * @param string $type Reminder email type: 'admin' or 'customer'.
	 *
	 * @return string
	 */
	private function get_payment_reminder_email_content( string $type ): string {
		if ( ! in_array( $type, array( 'admin', 'customer' ), true ) ) {
			wcpdf_log_error( "Invalid payment reminder email type: {$type}" );
			return '';
		}

		$file = apply_filters(
			'wpo_ips_payment_reminder_email_file_path',
			WPO_WCPDF()->plugin_path() . "/views/emails/payment-reminder-{$type}.php",
			$type
		);

		if ( ! WPO_WCPDF()->get_instance( 'file_system' )->exists( $file ) ) {
			wcpdf_log_error( "Payment reminder email template not found: {$file}" );
			return '';
		}

		ob_start();
		include $file;
		return trim( ob_get_clean() );
	}

	/**
	 * Get the payment reminder email template for the Smart Reminder Email plugin.
	 *
	 * @param string $type         Reminder email type: 'admin' or 'customer'.
	 * @param string $content
	 * @param array  $trigger_days Number of days after the invoice date, for each trigger.
	 *
	 * @return array Empty when there is no content or no valid trigger.
	 */
	private function get_payment_reminder_email_template( string $type, string $content, array $trigger_days ): array {
		// Skip reminders that would fall on or before the invoice date.
		$trigger_days = array_filter(
			array_unique( array_map( 'intval', $trigger_days ) ),
			static fn( int $days ): bool => 0 < $days
		);

		if ( empty( $content ) || empty( $trigger_days ) ) {
			return array();
		}

		// Unpaid statuses. Smart Reminder Email cancels the reminders when the order gets any other status.
		$order_statuses = (array) apply_filters( 'wpo_ips_payment_reminder_email_order_statuses', array( 'wc-pending', 'wc-on-hold', 'wc-failed' ), $type );
		$triggers       = array();

		foreach ( $trigger_days as $days ) {
			$triggers[] = array(
				'id'           => uniqid( $this->get_payment_reminder_trigger_id_prefix( $type ) ),
				'send'         => array(
					'title'                  => sprintf(
						/* translators: %d: number of days */
						__( '%d Days Reminder', 'woocommerce-pdf-invoices-packing-slips' ),
						$days
					),
					'after_status_count'     => (string) $days,
					'after_status_time_unit' => 'days',
					'after_status'           => 'invoice-creation',
				),
				'restrictions' => array(
					'status' => $order_statuses,
				),
			);
		}

		return array(
			'post_data' => array(
				'post_title'   => 'admin' === $type
					? __( 'Admin Payment Reminder', 'woocommerce-pdf-invoices-packing-slips' )
					: __( 'Customer Payment Reminder', 'woocommerce-pdf-invoices-packing-slips' ),
				'post_content' => $content,
				'post_status'  => 'draft',
			),
			'meta_data' => array(
				'_subject' => __( 'Payment Reminder', 'woocommerce-pdf-invoices-packing-slips' ),
				'_heading' => __( 'Payment Reminder', 'woocommerce-pdf-invoices-packing-slips' ),
				'_to'      => $type,
			),
			'triggers'  => $triggers,
		);
	}

	/**
	 * Add invoice creation trigger to Smart Reminder Email plugin.
	 *
	 * @param array $after_status_options Options for the "after status" setting of a trigger, labels by status key.
	 *
	 * @return mixed
	 */
	public function add_invoice_creation_trigger_to_reminder_email( $after_status_options ): mixed {
		$after_status_options['invoice-creation'] = __( 'Invoice creation', 'woocommerce-pdf-invoices-packing-slips' );

		return $after_status_options;
	}

	/**
	 * Get the payment details for the payment reminder email.
	 *
	 * WooCommerce refuses the payment link for orders awaiting a manual payment (on-hold by default),
	 * so these get the instructions of their payment method instead.
	 *
	 * @param string $replacement
	 * @param mixed  $order
	 *
	 * @return string
	 */
	public function get_payment_reminder_payment_details( string $replacement, $order ): string {
		if ( ! $order instanceof \WC_Order ) {
			return $replacement;
		}

		if ( $order->needs_payment() ) {
			return sprintf(
				/* translators: %s: Payment link */
				'<p>' . esc_html__( 'To complete the payment, please use the following link: %s', 'woocommerce-pdf-invoices-packing-slips' ) . '</p>',
				'<a href="' . esc_url( $order->get_checkout_payment_url() ) . '">' . esc_html__( 'Pay the order', 'woocommerce-pdf-invoices-packing-slips' ) . '</a>'
			);
		}

		$payment_gateway = wc_get_payment_gateway_by_order( $order );

		// Bank transfer: the bank accounts are not part of the instructions, this outputs both.
		if ( $payment_gateway instanceof \WC_Gateway_BACS ) {
			ob_start();
			$payment_gateway->thankyou_page( $order->get_id() );
			return wp_kses_post( ob_get_clean() );
		}

		return ! empty( $payment_gateway->instructions ) ? wp_kses_post( wpautop( $payment_gateway->instructions ) ) : $replacement;
	}

	/**
	 * Get the invoice creation triggers of the published reminder emails.
	 *
	 * @param \WC_Abstract_Order $order
	 *
	 * @return array Triggers by trigger ID, by email ID.
	 */
	private function get_invoice_creation_reminder_triggers( \WC_Abstract_Order $order ): array {
		$functions = \WPO_WCSRE()->functions;
		$triggers  = array();

		foreach ( $functions->get_emails( $order ) as $email_id ) {
			foreach ( array_filter( (array) $functions->get_triggers_for_email( $email_id ) ) as $trigger_key => $trigger ) {
				$timing_args = $functions->remove_time_type_prefix( (array) ( $trigger['send'] ?? array() ) );

				if ( $this->is_invoice_creation_trigger( $timing_args ) ) {
					$trigger_id                           = ! empty( $trigger['id'] ) ? $trigger['id'] : (string) $trigger_key;
					$triggers[ $email_id ][ $trigger_id ] = $trigger;
				}
			}
		}

		return $triggers;
	}

	/**
	 * Check if the timing arguments of a reminder email trigger are based on the invoice creation.
	 *
	 * @param array $timing_args
	 *
	 * @return bool
	 */
	private function is_invoice_creation_trigger( array $timing_args ): bool {
		return in_array( 'invoice-creation', (array) ( $timing_args['after_status'] ?? array() ), true );
	}

	/**
	 * Get the time a reminder email should be sent, counted from the invoice date, like the due date.
	 *
	 * @param OrderDocument $document
	 * @param array         $timing_args
	 * @param int           $email_id
	 *
	 * @return int|null Null to leave the timing to the Smart Reminder Email plugin.
	 */
	private function get_payment_reminder_timestamp( OrderDocument $document, array $timing_args, int $email_id ): ?int {
		$date  = $document->get_date();
		$count = absint( $timing_args['after_status_count'] ?? 0 );
		$unit  = $timing_args['after_status_time_unit'] ?? 'days';

		// No delay, or a specific day of the month.
		if ( ! $date instanceof \WC_DateTime || 0 === $count || 'day_of_month' === $unit ) {
			return null;
		}

		$timestamp = strtotime( "+{$count} {$unit}", $date->getTimestamp() );

		if ( false === $timestamp ) {
			return null;
		}

		return $timestamp + $this->get_payment_reminder_due_date_shift( $document, $date, $email_id );
	}

	/**
	 * Check if a reminder email was created from our payment reminder templates.
	 *
	 * Triggers added by the user don't have our ID, one of ours is enough to recognize the email.
	 *
	 * @param int $email_id
	 *
	 * @return bool
	 */
	private function is_payment_reminder_email( int $email_id ): bool {
		$triggers = array_filter( (array) \WPO_WCSRE()->functions->get_triggers_for_email( $email_id ) );

		foreach ( array_keys( $this->get_payment_reminder_email_template_keys() ) as $type ) {
			foreach ( $triggers as $trigger ) {
				if ( str_starts_with( (string) ( $trigger['id'] ?? '' ), $this->get_payment_reminder_trigger_id_prefix( $type ) ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Get the difference between the due date of the invoice and the one based on the settings.
	 *
	 * The due date can be filtered, for example to give some customers longer terms. The reminders
	 * created from our templates are based on the due date, so they have to move along with it.
	 *
	 * @param OrderDocument $document
	 * @param \WC_DateTime  $date     Invoice date.
	 * @param int           $email_id
	 *
	 * @return int Difference in seconds, 0 for reminder emails that weren't created from our templates.
	 */
	private function get_payment_reminder_due_date_shift( OrderDocument $document, \WC_DateTime $date, int $email_id ): int {
		$due_date = $this->is_payment_reminder_email( $email_id ) ? $document->get_due_date() : 0;

		if ( 1 > $due_date ) {
			return 0;
		}

		$due_date_days     = absint( $document->get_setting( 'due_date_days' ) );
		$settings_due_date = clone $date;
		$settings_due_date->modify( "+{$due_date_days} days" );

		return $due_date - $settings_due_date->getTimestamp();
	}

	/**
	 * Schedule payment reminder email on invoice creation.
	 *
	 * @param OrderDocument      $document
	 * @param \WC_Abstract_Order $order
	 *
	 * @return void
	 */
	public function schedule_payment_reminder_email_on_invoice_creation( OrderDocument $document, \WC_Abstract_Order $order ): void {
		$this->schedule_payment_reminder_emails( $document, $order );
	}

	/**
	 * Reschedule the payment reminder emails when the invoice date changes, as it also moves the due date.
	 *
	 * @param OrderDocument      $document
	 * @param \WC_Abstract_Order $order
	 *
	 * @return void
	 */
	public function reschedule_payment_reminder_emails_on_invoice_date_change( OrderDocument $document, \WC_Abstract_Order $order ): void {
		$this->schedule_payment_reminder_emails( $document, $order, true );
	}

	/**
	 * Unschedule the payment reminder emails when the invoice is deleted.
	 *
	 * @param OrderDocument      $document
	 * @param \WC_Abstract_Order $order
	 *
	 * @return void
	 */
	public function unschedule_payment_reminder_emails_on_invoice_deletion( OrderDocument $document, \WC_Abstract_Order $order ): void {
		if ( 'invoice' !== $document->get_type() || ! $this->is_smart_reminder_email_supported() ) {
			return;
		}

		foreach ( $this->get_invoice_creation_reminder_triggers( $order ) as $email_id => $triggers ) {
			foreach ( array_keys( $triggers ) as $trigger_id ) {
				\WPO_WCSRE()->functions->unschedule_email( $order->get_id(), $email_id, $trigger_id );
			}
		}
	}

	/**
	 * Schedule the reminder emails with an invoice creation trigger.
	 *
	 * @param OrderDocument      $document
	 * @param \WC_Abstract_Order $order
	 * @param bool               $reschedule Replace the reminders that are already scheduled. Only affects
	 *                                       reminders counted from the invoice date.
	 *
	 * @return void
	 */
	private function schedule_payment_reminder_emails( OrderDocument $document, \WC_Abstract_Order $order, bool $reschedule = false ): void {
		if ( 'invoice' !== $document->get_type() || ! $this->is_smart_reminder_email_supported() ) {
			return;
		}

		$functions    = \WPO_WCSRE()->functions;
		$order_status = $order->get_status();
		$timestamp    = null;

		// SRE only schedules triggers matching the order status, so map the invoice creation triggers to it.
		// All other triggers are skipped: they were already handled when the order got its status.
		$match_invoice_creation_triggers = function ( array $timing_args, array $trigger, $email ) use ( $document, $order_status, $reschedule, &$timestamp ): array {
			$timestamp = null;
			$email_id  = absint( $email->id );
			$matches   = $this->is_invoice_creation_trigger( $timing_args );

			// Our payment reminders need a due date, which can be disabled for all or only some invoices.
			if ( $matches && $this->is_payment_reminder_email( $email_id ) ) {
				$matches = $document->show_due_date();
			}

			if ( $matches ) {
				$timestamp = $this->get_payment_reminder_timestamp( $document, $timing_args, $email_id );

				// Skip reminders that are already in the past, and don't send immediate ones again.
				$matches = is_null( $timestamp ) ? ! $reschedule : time() < $timestamp;
			}

			$timing_args['after_status'] = $matches ? array( 'wc-' . $order_status ) : array();

			return $timing_args;
		};

		// SRE applies this filter right after the one above, for the same trigger.
		$set_timestamp = static function ( $custom_timestamp ) use ( &$timestamp ) {
			return $custom_timestamp ?? $timestamp;
		};

		add_filter( 'wpo_wcsre_timing_args', $match_invoice_creation_triggers, 10, 3 );
		add_filter( 'wpo_wcsre_custom_schedule_timestamp', $set_timestamp );

		try {
			$email_triggers = $this->get_invoice_creation_reminder_triggers( $order );

			// Unschedule only the triggers handled here, to replace them without affecting the other triggers of the email.
			foreach ( $email_triggers as $email_id => $triggers ) {
				foreach ( $triggers as $trigger_id => $trigger ) {
					$timing_args = $functions->remove_time_type_prefix( (array) $trigger['send'] );

					if ( ! $reschedule || ! is_null( $this->get_payment_reminder_timestamp( $document, $timing_args, $email_id ) ) ) {
						$functions->unschedule_email( $order->get_id(), $email_id, $trigger_id );
					}
				}
			}

			// Without IDs, SRE would check all reminder emails.
			// Don't let SRE skip scheduled emails: it checks this per email, so another trigger would block the invoice one.
			if ( ! empty( $email_triggers ) ) {
				$functions->check_email_schedule( $order, $order_status, $order_status, array_keys( $email_triggers ), false, 'invoice-creation' );
			}
		} catch ( \Throwable $e ) {
			// A reminder without delay is sent right away, a failure should not interrupt saving the invoice.
			wcpdf_log_error( 'Payment reminder scheduling failed: ' . $e->getMessage(), 'critical', $e );
		} finally {
			remove_filter( 'wpo_wcsre_timing_args', $match_invoice_creation_triggers );
			remove_filter( 'wpo_wcsre_custom_schedule_timestamp', $set_timestamp );
		}
	}

}


endif; // Class exists check
