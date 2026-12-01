<?php
namespace WPO\IPS\EDI\Syntaxes\Ubl\Handlers;

use WPO\IPS\EDI\Syntaxes\Ubl\Abstracts\AbstractUblHandler;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

class DeliveryHandler extends AbstractUblHandler {

	/**
	 * Handle the data and return the formatted output.
	 *
	 * @param array $data    The data to be handled.
	 * @param array $options Additional options for handling.
	 * @return array
	 */
	public function handle( array $data, array $options = array() ): array {
		$has_k_category = $this->has_tax_category( 'K' );
		$delivery_date  = '';
		$country_code   = '';

		if ( $has_k_category ) {
			// Delivery data lives on the parent order: for credit notes the
			// document order is a WC_Order_Refund, which has no address data.
			$order          = \wpo_ips_edi_get_parent_order( $this->document->order );
			$completed_date = $order->get_date_completed();
			$delivery_date  = ! empty( $completed_date ) ? $this->normalize_date( $completed_date, 'Y-m-d' ) : '';

			if ( '' === $delivery_date ) {
				$date_instance  = $this->document->order_document->get_date();
				$delivery_date = ! empty( $date_instance ) ? $this->normalize_date( $date_instance, 'Y-m-d' ) : '';
			}

			$country_code = strtoupper( (string) $order->get_shipping_country() );

			if ( '' === $country_code ) {
				$country_code = strtoupper( (string) $order->get_billing_country() );
			}
		}

		$delivery_value = array();

		if ( ! empty( $delivery_date ) ) {
			$delivery_value[] = array(
				'name'  => 'cbc:ActualDeliveryDate',
				'value' => $delivery_date,
			);
		}

		if ( ! empty( $country_code ) ) {
			$delivery_value[] = array(
				'name'  => 'cac:DeliveryLocation',
				'value' => array(
					array(
						'name'  => 'cac:Address',
						'value' => array(
							array(
								'name'  => 'cac:Country',
								'value' => array(
									array(
										'name'  => 'cbc:IdentificationCode',
										'value' => $country_code,
									),
								),
							),
						),
					),
				),
			);
		}

		if ( empty( $delivery_value ) ) {
			return $data;
		}

		$delivery = array(
			'name'  => 'cac:Delivery',
			'value' => $delivery_value,
		);

		$data[] = apply_filters( 'wpo_ips_edi_ubl_delivery', $delivery, $data, $options, $this );

		return $data;
	}

}
