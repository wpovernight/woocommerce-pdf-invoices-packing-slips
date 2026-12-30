<?php
namespace WPO\IPS\EDI\Syntaxes\Cii\Handlers\SupplyChainTradeTransaction;

use WPO\IPS\EDI\Syntaxes\Cii\Abstracts\AbstractCiiHandler;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

class ApplicableHeaderTradeDeliveryHandler extends AbstractCiiHandler {

	/**
	 * Handle the data and return the formatted output.
	 *
	 * @param array $data    The data to be handled.
	 * @param array $options Additional options for handling.
	 * @return array
	 */
	public function handle( array $data, array $options = array() ): array {
		$order         = $this->document->order;
		$delivery_date = apply_filters( 'wpo_ips_edi_cii_delivery_date', null, $order, $this );

		$country_code = '';

		// Intra-community supply requires a delivery date and country.
		if ( $this->has_tax_category( 'K' ) ) {
			$parent_order = \wpo_ips_edi_get_parent_order( $order );

			if ( empty( $delivery_date ) ) {
				$completed_date = $parent_order->get_date_completed();
				$delivery_date  = ! empty( $completed_date ) ? $completed_date : $this->document->order_document->get_date();
			}

			$shipping_country = $parent_order->get_shipping_country();
			$country_code     = strtoupper( (string) ( ! empty( $shipping_country ) ? $shipping_country : $parent_order->get_billing_country() ) );
		}

		$delivery_node = array(
			'name'  => 'ram:ApplicableHeaderTradeDelivery',
			'value' => array(),
		);

		if ( ! empty( $delivery_date ) ) {
			$date_format_code = $this->get_date_format_code();
			$php_date_format  = $this->get_php_date_format_from_code( $date_format_code );
			$delivery_date    = $this->normalize_date( $delivery_date, $php_date_format );

			if ( ! $this->validate_date_format( $delivery_date, $date_format_code ) ) {
				wpo_ips_edi_log(
					sprintf(
						'CII ApplicableHeaderTradeDelivery: Invalid delivery date format for %s in order %d.',
						$delivery_date,
						$order->get_id()
					),
					'error'
				);

				$delivery_date = null;
			}

			if ( ! empty( $delivery_date ) ) {
				$delivery_node['value'][] = array(
					'name'  => 'ram:ActualDeliverySupplyChainEvent',
					'value' => array(
						array(
							'name'  => 'ram:OccurrenceDateTime',
							'value' => array(
								'name'       => 'udt:DateTimeString',
								'value'      => $delivery_date,
								'attributes' => array(
									'format' => $date_format_code,
								),
							),
						),
					),
				);
			}
		}

		$delivery_node = apply_filters(
			'wpo_ips_edi_cii_applicable_header_trade_delivery',
			$delivery_node,
			$data,
			$options,
			$this
		);

		// Added after the filter: sites may already add their own ship-to party there, and only one is allowed.
		if (
			'' !== $country_code &&
			isset( $delivery_node['value'] ) && is_array( $delivery_node['value'] ) &&
			! in_array( 'ram:ShipToTradeParty', array_column( $delivery_node['value'], 'name' ), true )
		) {
			$ship_to_party = array(
				'name'  => 'ram:ShipToTradeParty',
				'value' => array(
					array(
						'name'  => 'ram:PostalTradeAddress',
						'value' => array(
							array(
								'name'  => 'ram:CountryID',
								'value' => $country_code,
							),
						),
					),
				),
			);

			array_unshift( $delivery_node['value'], $ship_to_party );
		}

		$data[] = $delivery_node;

		return $data;
	}

}
