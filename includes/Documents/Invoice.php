<?php
namespace WPO\IPS\Documents;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

if ( ! class_exists( '\\WPO\\IPS\\Documents\\Invoice' ) ) :

class Invoice extends OrderDocumentMethods {

	/**
	 * Init/load the order object.
	 *
	 * @param int|object|null $order Order to init.
	 */
	public function __construct( $order = 0 ) {
		// set properties
		$this->type         = 'invoice';
		$this->title        = __( 'Invoice', 'woocommerce-pdf-invoices-packing-slips' );
		$this->plural_title = __( 'Invoices', 'woocommerce-pdf-invoices-packing-slips' );
		$this->icon         = WPO_WCPDF()->plugin_url() . "/assets/images/invoice.svg";

		// call parent constructor
		parent::__construct( $order );

		// Add XML without wiping what the parent put in $this->output_formats
		if ( ! in_array( 'xml', $this->output_formats, true ) ) {
			$this->output_formats[] = 'xml';
		}

		$this->output_formats = apply_filters(
			'wpo_wcpdf_document_output_formats',
			$this->output_formats,
			$this
		);
	}

	/**
	 * Checks if Invoice uses historical settings
	 *
	 * @return bool
	 */
	public function use_historical_settings(): bool {
		return (bool) apply_filters(
			'wpo_wcpdf_document_use_historical_settings',
			wpo_wcpdf_is_document_using_historical_settings( $this->get_type() ),
			$this
		);
	}

	/**
	 * Checks if Invoice has storing settings enabled
	 *
	 * @return bool
	 */
	public function storing_settings_enabled(): bool {
		return (bool) apply_filters(
			'wpo_wcpdf_document_store_settings',
			true,
			$this
		);
	}

	/**
	 * Get the document title
	 *
	 * @return string
	 */
	public function get_title(): string {
		// override/not using $this->title to allow for language switching!
		$title = __( 'Invoice', 'woocommerce-pdf-invoices-packing-slips' );
		$title = apply_filters_deprecated( "wpo_wcpdf_{$this->slug}_title", array( $title, $this ), '3.8.7', 'wpo_wcpdf_document_title' ); // deprecated

		return (string) apply_filters(
			'wpo_wcpdf_document_title',
			$title,
			$this
		);
	}

	/**
	 * Get the plural document title.
	 *
	 * @return string
	 */
	public function get_plural_title(): string {
		// Override/not using $this->plural_title to allow for language switching.
		$title = __( 'Invoices', 'woocommerce-pdf-invoices-packing-slips' );

		return (string) apply_filters(
			'wpo_wcpdf_document_plural_title',
			$title,
			$this
		);
	}

	/**
	 * Get the document number title
	 *
	 * @return string
	 */
	public function get_number_title(): string {
		// override to allow for language switching!
		$title = __( 'Invoice Number:', 'woocommerce-pdf-invoices-packing-slips' );
		$title = apply_filters_deprecated( "wpo_wcpdf_{$this->slug}_number_title", array( $title, $this ), '3.8.7', 'wpo_wcpdf_document_number_title' ); // deprecated

		return (string) apply_filters(
			'wpo_wcpdf_document_number_title',
			$title,
			$this
		);
	}

	/**
	 * Get the document date title
	 *
	 * @return string
	 */
	public function get_date_title(): string {
		// override to allow for language switching!
		$title = __( 'Invoice Date:', 'woocommerce-pdf-invoices-packing-slips' );
		$title = apply_filters_deprecated( "wpo_wcpdf_{$this->slug}_date_title", array( $title, $this ), '3.8.7', 'wpo_wcpdf_document_date_title' ); // deprecated

		return (string) apply_filters(
			'wpo_wcpdf_document_date_title',
			$title,
			$this
		);
	}

	/**
	 * Get the shipping address title
	 *
	 * @return string
	 */
	public function get_shipping_address_title(): string {
		// override to allow for language switching!
		return (string) apply_filters(
			'wpo_wcpdf_document_shipping_address_title',
			__( 'Ship To:', 'woocommerce-pdf-invoices-packing-slips' ),
			$this
		);
	}

	/**
	 * Initializes the document.
	 *
	 * @return void
	 */
	public function init(): void {
		// save settings
		$this->save_settings();
		$this->initiate_date();
		$this->initiate_number();

		do_action( 'wpo_wcpdf_init_document', $this );
	}

	/**
	 * Checks if the document exists.
	 *
	 * @return bool
	 */
	public function exists(): bool {
		return ! empty( $this->data['number'] );
	}

	/**
	 * Get the document filename.
	 *
	 * @param string $context
	 * @param array $args
	 * @return string
	 */
	public function get_filename( string $context = 'download', array $args = array() ): string {
		$order_count = isset( $args['order_ids'] ) ? count( $args['order_ids'] ) : 1;
		$name        = _n( 'invoice', 'invoices', $order_count, 'woocommerce-pdf-invoices-packing-slips' );

		if ( $order_count == 1 ) {
			if ( isset( $this->settings['display_number'] ) && $this->settings['display_number'] == 'invoice_number' ) {
				$suffix = (string) $this->get_number();
			} else {
				if ( empty( $this->order ) && isset( $args['order_ids'][0] ) ) {
					$order = wc_get_order( $args['order_ids'][0] );
					$suffix = is_callable( array( $order, 'get_order_number' ) ) ? $order->get_order_number() : '';
				} else {
					$suffix = is_callable( array( $this->order, 'get_order_number' ) ) ? $this->order->get_order_number() : '';
				}
			}
			// ensure unique filename in case suffix was empty
			if ( empty( $suffix ) ) {
				if ( ! empty( $this->order_id ) ) {
					$suffix = $this->order_id;
				} elseif ( ! empty( $args['order_ids'] ) && is_array( $args['order_ids'] ) ) {
					$suffix = reset( $args['order_ids'] );
				} else {
					$suffix = uniqid();
				}
			}
		} else {
			$suffix = date_i18n( 'Y-m-d' ); // 2024-12-31
		}

		// get filename
		$output_format = ! empty( $args['output'] ) ? esc_attr( $args['output'] ) : 'pdf';
		$filename      = $name . '-' . $suffix . wcpdf_get_document_output_format_extension( $output_format );

		// Filter filename
		$order_ids = isset( $args['order_ids'] ) ? $args['order_ids'] : array( $this->order_id );
		$filename  = apply_filters( 'wpo_wcpdf_filename', $filename, $this->get_type(), $order_ids, $context, $args );

		// sanitize filename (after filters to prevent human errors)!
		return sanitize_file_name( $filename );
	}


	/**
	 * Get the payment reminders button, or what is needed to use it.
	 *
	 * @return string
	 */
	private function get_payment_reminders_description(): string {
		$smart_reminder_emails = WPO_WCPDF()->get_instance( 'smart_reminder_emails' );

		if ( ! class_exists( 'WPO_WC_Smart_Reminder_Emails' ) ) {
			$message = sprintf(
				/* translators: %s: Plugin name hyperlink */
				__( 'Create payment reminders with one click using %s!', 'woocommerce-pdf-invoices-packing-slips' ),
				'<a href="https://wpovernight.com/downloads/woocommerce-reminder-emails-payment-reminders/?utm_medium=plugin&utm_source=ips&utm_campaign=documents-tab&utm_content=reminder-emails-cross" target="_blank" rel="noopener noreferrer">Smart Reminder Email</a>'
			);
		} elseif ( ! $smart_reminder_emails->is_smart_reminder_email_supported() ) {
			$message = __( 'Update Smart Reminder Email to version 2.14.0 or later to create payment reminders.', 'woocommerce-pdf-invoices-packing-slips' );
		} elseif ( is_null( $smart_reminder_emails->get_payment_reminder_due_date_days() ) ) {
			$message = __( 'Enable the due date and save the settings to create payment reminders.', 'woocommerce-pdf-invoices-packing-slips' );
		} elseif ( $smart_reminder_emails->payment_reminder_emails_exist() ) {
			$message = sprintf(
				/* translators: 1, 2: HTML opening and closing anchor tags */
				__( 'The %1$spayment reminders%2$s have been created. If you change the due date days, update their timing as well.', 'woocommerce-pdf-invoices-packing-slips' ),
				'<a href="' . esc_url( admin_url( 'edit.php?post_type=wc_reminder_email' ) ) . '">',
				'</a>'
			);
		} else {
			$url = add_query_arg(
				array(
					'post_type'         => 'wc_reminder_email',
					'generate_template' => array_values( $smart_reminder_emails->get_payment_reminder_email_template_keys() ),
				),
				admin_url( 'edit.php' )
			);

			return sprintf(
				'<a class="button button-secondary submit wpo-button" id="create-payment-reminder" href="%s">%s</a><br>%s',
				esc_url( wp_nonce_url( $url, 'wpo_wcsre_generate_template' ) ),
				esc_html__( 'Create payment reminders', 'woocommerce-pdf-invoices-packing-slips' ),
				esc_html__( 'Reminders are only sent for invoices created after the reminder emails are published.', 'woocommerce-pdf-invoices-packing-slips' )
			);
		}

		return sprintf( '<span class="wpo-info">%s</span>', $message );
	}

	/**
	 * Initialise settings
	 *
	 * @return void
	 */
	public function init_settings(): void {
		do_action( "wpo_wcpdf_before_{$this->type}_init_settings", $this );

		foreach ( $this->output_formats as $output_format ) {
			$page            = $option_group = $option_name = '';
			$settings_fields = array();

			if ( 'pdf' === $output_format ) {
				$page            = $option_group = $option_name = "wpo_wcpdf_documents_settings_{$this->get_type()}";
				$settings_fields = apply_filters( "wpo_wcpdf_settings_fields_documents_{$this->get_type()}", $this->get_pdf_settings_fields( $option_name ), $page, $option_group, $option_name ); // legacy filter
			}

			// custom output format
			if ( empty( $page ) ) {
				$page = $option_group = $option_name = "wpo_wcpdf_documents_settings_{$this->get_type()}_{$output_format}";
			}

			// allow plugins to alter settings fields
			$settings_fields = apply_filters( "wpo_wcpdf_settings_fields_documents_{$this->type}_{$output_format}", $settings_fields, $page, $option_group, $option_name, $this );

			if ( ! empty( $settings_fields ) ) {
				WPO_WCPDF()->get_instance( 'settings' )->add_settings_fields( $settings_fields, $page, $option_group, $option_name );
			}
		}

		do_action( "wpo_wcpdf_after_{$this->type}_init_settings", $this );
	}

	/**
	 * PDF settings fields
	 *
	 * @param string $option_name
	 * @return array
	 */
	public function get_pdf_settings_fields( string $option_name ): array {
		$invoice_number_search_description = __( 'Enables searching orders by invoice number. On HPOS stores, this adds an "Invoice numbers" option to the order search type selector and supports searching multiple invoice numbers using a comma-separated list. The search process may be slower on non-HPOS stores.', 'woocommerce-pdf-invoices-packing-slips' );
		if ( WPO_WCPDF()->get_instance( 'admin' )->hpos_fulltext_search_enabled() ) {
			$invoice_number_search_description .= ' <strong>' . __( 'Note: while the HPOS full-text search index is enabled, the "All" option in the orders list search does not match invoice numbers. Use the "Invoice numbers" option instead.', 'woocommerce-pdf-invoices-packing-slips' ) . '</strong>';
		}

		$settings_fields = array(
			array(
				'type'     => 'section',
				'id'       => $this->type,
				'title'    => '',
				'callback' => 'section',
			),
			array(
				'type'     => 'setting',
				'id'       => 'enabled',
				'title'    => __( 'Enable', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'checkbox',
				'section'  => $this->type,
				'args'     => array(
					'option_name' => $option_name,
					'id'          => 'enabled',
				)
			),
			array(
				'type'     => 'setting',
				'id'       => 'attach_to_email_ids',
				'title'    => __( 'Attach to:', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'multiple_checkboxes',
				'section'  => $this->type,
				'args'     => array(
					'option_name'	  => $option_name,
					'id'			  => 'attach_to_email_ids',
					'fields_callback' => array( $this, 'get_wc_emails' ),
					/* translators: directory path */
					'description'     => ! \WPO_WCPDF()->get_instance( 'file_system' )->is_writable( \WPO_WCPDF()->get_instance( 'main' )->get_tmp_path( 'attachments' ) )
						? '<span class="wpo-warning">' . sprintf(
							/* translators: 1. directory path */
							__( 'It looks like the temp folder (%s) is not writable, check the permissions for this folder! Without having write access to this folder, the plugin will not be able to email documents.', 'woocommerce-pdf-invoices-packing-slips' ),
							'<code>' . \WPO_WCPDF()->get_instance( 'main' )->get_tmp_path( 'attachments' ) . '</code>'
						  ) . '</span>'
						: '',
				)
			),
			array(
				'type'     => 'setting',
				'id'       => 'disable_for_statuses',
				'title'    => __( 'Disable for:', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'select',
				'section'  => $this->type,
				'args'     => array(
					'option_name'      => $option_name,
					'id'               => 'disable_for_statuses',
					'options_callback' => 'wc_get_order_statuses',
					'multiple'         => true,
					'enhanced_select'  => true,
					'placeholder'      => __( 'Select one or more statuses', 'woocommerce-pdf-invoices-packing-slips' ),
				)
			),
			array(
				'type'     => 'setting',
				'id'       => 'display_shipping_address',
				'title'    => __( 'Display shipping address', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'select',
				'section'  => $this->type,
				'args'     => array(
					'option_name' => $option_name,
					'id'          => 'display_shipping_address',
					'options'     => array(
						''               => __( 'No' , 'woocommerce-pdf-invoices-packing-slips' ),
						'when_different' => __( 'Only when different from billing address' , 'woocommerce-pdf-invoices-packing-slips' ),
						'always'         => __( 'Always' , 'woocommerce-pdf-invoices-packing-slips' ),
					),
				)
			),
			array(
				'type'     => 'setting',
				'id'       => 'display_email',
				'title'    => __( 'Display email address', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'checkbox',
				'section'  => $this->type,
				'args'     => array(
					'option_name' => $option_name,
					'id'          => 'display_email',
				)
			),
			array(
				'type'     => 'setting',
				'id'       => 'display_phone',
				'title'    => __( 'Display phone number', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'checkbox',
				'section'  => $this->type,
				'args'     => array(
					'option_name' => $option_name,
					'id'          => 'display_phone',
				)
			),
			array(
				'type'     => 'setting',
				'id'       => 'display_customer_notes',
				'title'    => __( 'Display customer notes', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'checkbox',
				'section'  => $this->type,
				'args'     => array(
					'option_name'     => $option_name,
					'id'              => 'display_customer_notes',
					'store_unchecked' => true,
					'default'         => 1,
				)
			),
			array(
				'type'     => 'setting',
				'id'       => 'display_checkout_field',
				'title'    => sprintf(
					/* translators: %s: checkout field label */
					esc_html__( 'Display %s (Checkout Field)', 'woocommerce-pdf-invoices-packing-slips' ),
					esc_html( \WPO_WCPDF()->get_instance( 'checkout_field' )->get_label() )
				),
				'callback' => 'checkbox',
				'section'  => $this->type,
				'args'     => array(
					'option_name' => $option_name,
					'id'          => 'display_checkout_field',
					'description' => sprintf(
						/* translators: %s: General settings link */
						__( 'Display the value customers enter in the checkout field, configured in the %s.', 'woocommerce-pdf-invoices-packing-slips' ),
						'<a href="' . esc_url( admin_url( 'admin.php?page=wpo_wcpdf_options_page&tab=general#checkout_field' ) ) . '">' . esc_html__( 'General settings', 'woocommerce-pdf-invoices-packing-slips' ) . '</a>'
					),
				)
			),
			array(
				'type'     => 'setting',
				'id'       => 'display_date',
				'title'    => __( 'Display invoice date', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'select',
				'section'  => $this->type,
				'args'     => array(
					'option_name' => $option_name,
					'id'          => 'display_date',
					'options'     => array(
						''              => __( 'No' , 'woocommerce-pdf-invoices-packing-slips' ),
						'document_date' => __( 'Invoice Date' , 'woocommerce-pdf-invoices-packing-slips' ),
						'order_date'    => __( 'Order Date' , 'woocommerce-pdf-invoices-packing-slips' ),
					),
				)
			),
			array(
				'type'     => 'setting',
				'id'       => 'due_date',
				'title'    => __( 'Display due date', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'checkbox_text_input',
				'section'  => $this->type,
				'args'     => array(
					'option_name'        => $option_name,
					'id'                 => 'due_date',
					/* translators: number of days */
					'text_input_wrap'    => __( '%s days', 'woocommerce-pdf-invoices-packing-slips' ),
					'text_input_size'    => 3,
					'text_input_id'      => 'due_date_days',
					'text_input_default' => 30,
					'description'        =>
						$this->get_payment_reminders_description() .
						'<br>' .
						sprintf(
							/* translators: 1, 2: HTML opening and closing anchor tags */
							__( 'Need more information? Read a %1$sstep-by-step guide.%2$s', 'woocommerce-pdf-invoices-packing-slips' ),
							'<a href="#">', // ToDo: Replace # with the article link.
							'</a>'
						),
				)
			),
			array(
				'type'     => 'setting',
				'id'       => 'display_number',
				'title'    => __( 'Display invoice number', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'select',
				'section'  => $this->type,
				'args'     => array(
					'option_name' => $option_name,
					'id'          => 'display_number',
					'options'     => array(
						''               => __( 'No' , 'woocommerce-pdf-invoices-packing-slips' ),
						'invoice_number' => __( 'Invoice Number' , 'woocommerce-pdf-invoices-packing-slips' ),
						'order_number'   => __( 'Order Number' , 'woocommerce-pdf-invoices-packing-slips' ),
					),
					'description' => sprintf(
						'<strong>%s</strong> %s <a href="https://docs.wpovernight.com/woocommerce-pdf-invoices-packing-slips/invoice-numbers-explained/#why-is-the-pdf-invoice-number-different-from-the-woocommerce-order-number">%s</a>',
						__( 'Warning!', 'woocommerce-pdf-invoices-packing-slips' ),
						__( 'Using the Order Number as invoice number is not recommended as this may lead to gaps in the invoice number sequence (even when order numbers are sequential).', 'woocommerce-pdf-invoices-packing-slips' ),
						__( 'More information', 'woocommerce-pdf-invoices-packing-slips' )
					),
				)
			),
			array(
				'type'     => 'setting',
				'id'       => 'next_invoice_number',
				'title'    => __( 'Next invoice number (without prefix/suffix etc.)', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'next_number_edit',
				'section'  => $this->type,
				'args'     => array(
					'store_callback' => array( $this, 'get_sequential_number_store' ),
					'size'           => '10',
					'description'    => __( 'This is the number that will be used for the next document. By default, numbering starts from 1 and increases for every new document. Note that if you override this and set it lower than the current/highest number, this could create duplicate numbers!', 'woocommerce-pdf-invoices-packing-slips' ),
				)
			),
			array(
				'type'     => 'setting',
				'id'       => 'number_format',
				'title'    => __( 'Number format', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'multiple_text_input',
				'section'  => $this->type,
				'args'     => array(
					'option_name' => $option_name,
					'id'          => 'number_format',
					'fields'      => array(
						'prefix'  => array(
							'label'       => __( 'Prefix' , 'woocommerce-pdf-invoices-packing-slips' ),
							'size'        => 20,
							'description' => __( 'If set, this value will be used as number prefix.' , 'woocommerce-pdf-invoices-packing-slips' ) . ' ' . sprintf(
								/* translators: 1. document slug, 2-3 placeholders */
								__( 'You can use the %1$s year and/or month with the %2$s or %3$s placeholders respectively.', 'woocommerce-pdf-invoices-packing-slips' ),
								__( 'invoice', 'woocommerce-pdf-invoices-packing-slips' ), '<strong>[invoice_year]</strong>', '<strong>[invoice_month]</strong>'
							) . ' ' . __( 'Check the Docs article below to see all the available placeholders for prefix/suffix.', 'woocommerce-pdf-invoices-packing-slips' ),
						),
						'suffix'  => array(
							'label'       => __( 'Suffix' , 'woocommerce-pdf-invoices-packing-slips' ),
							'size'        => 20,
							'description' => __( 'If set, this value will be used as number suffix.' , 'woocommerce-pdf-invoices-packing-slips' ) . ' ' . sprintf(
								/* translators: 1. document slug, 2-3 placeholders */
								__( 'You can use the %1$s year and/or month with the %2$s or %3$s placeholders respectively.', 'woocommerce-pdf-invoices-packing-slips' ),
								__( 'invoice', 'woocommerce-pdf-invoices-packing-slips' ), '<strong>[invoice_year]</strong>', '<strong>[invoice_month]</strong>'
							) . ' ' . __( 'Check the Docs article below to see all the available placeholders for prefix/suffix.', 'woocommerce-pdf-invoices-packing-slips' ),
						),
						'padding' => array(
							'label'       => __( 'Padding' , 'woocommerce-pdf-invoices-packing-slips' ),
							'size'        => 20,
							'type'        => 'number',
							/* translators: document type */
							'description' => sprintf(
								/* translators: 1. example number, 2. document type, 3. example number without padding, 4. example number with padding */
								__( 'Enter the number of digits you want to use as padding. For instance, enter %1$s to display the %2$s number %3$s as %4$s, filling it with zeros until the number set as padding is reached.' , 'woocommerce-pdf-invoices-packing-slips' ),
								'<code>6</code>',
								__( 'invoice', 'woocommerce-pdf-invoices-packing-slips' ),
								'<code>123</code>',
								'<code>000123</code>'
							),
						),
					),
					'description' => sprintf(
							/* translators: %1$s: open anchor tag, %2$s: close anchor tag */
							__( 'For more information about setting up the number format and see the available placeholders for the prefix and suffix, check this article: %1$sNumber format explained%2$s', 'woocommerce-pdf-invoices-packing-slips' ),
							'<a href="https://docs.wpovernight.com/woocommerce-pdf-invoices-packing-slips/number-format-explained/" target="_blank">',
							'</a>'
						) . '.<br><br><strong>' . __( 'Note', 'woocommerce-pdf-invoices-packing-slips' ) . '</strong>: ' . sprintf(
							/* translators: document type */
							__( 'Changes made to the number format will only be reflected on new orders. Also, if you have already created a custom %s number format with a filter, the above settings will be ignored.', 'woocommerce-pdf-invoices-packing-slips' ),
							__( 'invoice', 'woocommerce-pdf-invoices-packing-slips' )
						),
				)
			),
			array(
				'type'     => 'setting',
				'id'       => 'reset_number_yearly',
				'title'    => __( 'Reset invoice number yearly', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'checkbox',
				'section'  => $this->type,
				'args'     => array(
					'option_name' => $option_name,
					'id'          => 'reset_number_yearly',
				)
			),
			array(
				'type'     => 'setting',
				'id'       => 'my_account_buttons',
				'title'    => __( 'Allow My Account invoice download', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'select',
				'section'  => $this->type,
				'args'     => array(
					'option_name'   => $option_name,
					'id'            => 'my_account_buttons',
					'options'       => array(
						'available' => __( 'Only when an invoice is already created/emailed' , 'woocommerce-pdf-invoices-packing-slips' ),
						'custom'    => __( 'Only for specific order statuses (define below)' , 'woocommerce-pdf-invoices-packing-slips' ),
						'always'    => __( 'Always' , 'woocommerce-pdf-invoices-packing-slips' ),
						'never'     => __( 'Never' , 'woocommerce-pdf-invoices-packing-slips' ),
					),
					'custom'        => array(
						'type'      => 'multiple_checkboxes',
						'args'      => array(
							'option_name'     => $option_name,
							'id'              => 'my_account_restrict',
							'fields_callback' => array( $this, 'get_wc_order_status_list' ),
						),
					),
				)
			),
			array(
				'type'     => 'setting',
				'id'       => 'invoice_number_column',
				'title'    => __( 'Enable invoice number column in the orders list', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'checkbox',
				'section'  => $this->type,
				'args'     => array(
					'option_name' => $option_name,
					'id'          => 'invoice_number_column',
				)
			),
			array(
				'type'     => 'setting',
				'id'       => 'invoice_date_column',
				'title'    => __( 'Enable invoice date column in the orders list', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'checkbox',
				'section'  => $this->type,
				'args'     => array(
					'option_name' => $option_name,
					'id'          => 'invoice_date_column',
				)
			),
			array(
				'type'     => 'setting',
				'id'       => 'invoice_number_search',
				'title'    => __( 'Enable invoice number search in the orders list', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'checkbox',
				'section'  => $this->type,
				'args'     => array(
					'option_name' => $option_name,
					'id'          => 'invoice_number_search',
					'description' => $invoice_number_search_description,
				)
			),
			array(
				'type'     => 'setting',
				'id'       => 'invoice_number_partial_search',
				'title'    => __( 'Enable partial invoice number matching', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'checkbox',
				'section'  => $this->type,
				'args'     => array(
					'option_name'       => $option_name,
					'id'                => 'invoice_number_partial_search',
					'description'       => __( 'When enabled, searching for an invoice number will also match partial values (e.g. searching "123" will match "INV-123"). Requires invoice number search to be enabled.', 'woocommerce-pdf-invoices-packing-slips' ),
					'custom_attributes'	=> array(
						'data-show_for_option_name'   => $option_name . '[invoice_number_search]',
						'data-show_for_option_values' => wp_json_encode( array( '1' ) ),
						'data-keep_current_value'     => true,
					),
				)
			),
			array(
				'type'     => 'setting',
				'id'       => 'disable_free',
				'title'    => __( 'Disable for free orders', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'checkbox',
				'section'  => $this->type,
				'args'     => array(
					'option_name' => $option_name,
					'id'          => 'disable_free',
					'description' => sprintf(
						/* translators: zero number */
						__( 'Disable document when the order total is %s', 'woocommerce-pdf-invoices-packing-slips' ),
						function_exists( 'wc_price' ) ? wc_price( 0 ) : 0
					),
				)
			),
			array(
				'type'     => 'setting',
				'id'       => 'mark_printed',
				'title'    => __( 'Mark as printed', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'select',
				'section'  => $this->type,
				'args'     => array(
					'option_name' => $option_name,
					'id'          => 'mark_printed',
					'options'     => array_merge(
						[
							'manually' => __( 'Manually', 'woocommerce-pdf-invoices-packing-slips' ),
						],
						apply_filters( 'wpo_wcpdf_document_triggers', [
							'single'           => __( 'On single order action', 'woocommerce-pdf-invoices-packing-slips' ),
							'bulk'             => __( 'On bulk order action', 'woocommerce-pdf-invoices-packing-slips' ),
							'my_account'       => __( 'On my account', 'woocommerce-pdf-invoices-packing-slips' ),
							'email_attachment' => __( 'On email attachment', 'woocommerce-pdf-invoices-packing-slips' ),
							'document_data'    => __( 'On order document data (number and/or date set manually)', 'woocommerce-pdf-invoices-packing-slips' ),
						] )
					),
					'multiple'         => true,
					'enhanced_select'  => true,
					'description'      => __( 'Allows you to mark the document as printed, manually (in the order page) or automatically (based on the document creation context you have selected).', 'woocommerce-pdf-invoices-packing-slips' ),
				)
			),
			array(
				'type'     => 'setting',
				'id'       => 'unmark_printed',
				'title'    => __( 'Unmark as printed', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'checkbox',
				'section'  => $this->type,
				'args'     => array(
					'option_name' => $option_name,
					'id'          => 'unmark_printed',
					'description' => __( 'Adds a link in the order page to allow to remove the printed mark.', 'woocommerce-pdf-invoices-packing-slips' ),
				)
			),
			array(
				'type'     => 'setting',
				'id'       => 'use_latest_settings',
				'title'    => __( 'Always use most current settings', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'checkbox',
				'section'  => $this->type,
				'args'     => array(
					'option_name' => $option_name,
					'id'          => 'use_latest_settings',
					'description' => sprintf(
						'%1$s<br><strong>%2$s</strong><br><a href="%3$s" target="_blank">%4$s</a>',
						__( 'When enabled, the document will always reflect the most current settings (such as footer text, document name, etc.) rather than using historical settings.', 'woocommerce-pdf-invoices-packing-slips' ),
						__( 'Caution: Enabling this will also mean that if you change your company name or address in the future, previously generated documents will also be affected.', 'woocommerce-pdf-invoices-packing-slips' ),
						'https://docs.wpovernight.com/woocommerce-pdf-invoices-packing-slips/show-pdf-documents-with-the-latest-settings/',
						__( 'Learn more about this setting', 'woocommerce-pdf-invoices-packing-slips' )
					),
				)
			),
		);

		if ( 'full' === WPO_WCPDF()->get_instance( 'endpoint' )->get_document_link_access_type() ) {
			$settings_fields[] = array(
				'type'     => 'setting',
				'id'       => 'include_email_link',
				'title'    => __( 'Include document link in emails', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'select',
				'section'  => $this->type,
				'args'     => array(
					'option_name'      => $option_name,
					'id'               => 'include_email_link',
					'options_callback' => array( $this, 'get_wc_emails' ),
					'multiple'         => true,
					'enhanced_select'  => true,
					'description'      => __( 'Select emails to include the document link.', 'woocommerce-pdf-invoices-packing-slips' )
				),
			);

			$settings_fields[] = array(
				'type'     => 'setting',
				'id'       => 'include_email_link_placement',
				'title'    => __( 'Document link position in emails', 'woocommerce-pdf-invoices-packing-slips' ),
				'callback' => 'select',
				'section'  => $this->type,
				'args'     => array(
					'option_name' => $option_name,
					'id'          => 'include_email_link_placement',
					'options'     => wpo_ips_get_document_link_email_placements( $this ),
					'description' => __( 'Select the placement of the document link in the guest customer emails.', 'woocommerce-pdf-invoices-packing-slips' ),
				),
			);
		}

		// remove/rename some fields when invoice number is controlled externally
		if ( apply_filters( 'woocommerce_invoice_number_by_plugin', false ) ) {
			$remove_settings = array( 'next_invoice_number', 'number_format', 'reset_number_yearly' );
			foreach ( $settings_fields as $key => $settings_field ) {
				if ( in_array( $settings_field['id'], $remove_settings, true ) ) {
					unset( $settings_fields[$key] );
				} elseif ( $settings_field['id'] == 'display_number' ) {
					// alternate description for invoice number
					$invoice_number_desc = __( 'Invoice numbers are created by a third-party extension.', 'woocommerce-pdf-invoices-packing-slips' );
					if ( $config_link = apply_filters( 'woocommerce_invoice_number_configuration_link', null ) ) {
						/* translators: link */
						$invoice_number_desc .= ' '.sprintf(__( 'Configure it <a href="%s">here</a>.', 'woocommerce-pdf-invoices-packing-slips' ), esc_attr( $config_link ) );
					}
					$settings_fields[$key]['args']['description'] = '<i>'.$invoice_number_desc.'</i>';
				}
			}
		}

		return (array) apply_filters(
			"wpo_wcpdf_{$this->type}_pdf_settings_fields",
			$settings_fields,
			$option_name,
			$this
		);
	}

	/**
	 * Get the settings categories.
	 *
	 * @param string $output_format
	 * @return array
	 */
	public function get_settings_categories( string $output_format ): array {
		if ( ! in_array( $output_format, $this->output_formats, true ) ) {
			return array();
		}

		$settings_categories = array(
			'pdf' => array(
				'general'          => array(
					'title'   => __( 'General', 'woocommerce-pdf-invoices-packing-slips' ),
					'members' => array(
						'enabled',
						'attach_to_email_ids',
						'include_email_link',
						'include_email_link_placement',
						'disable_for_statuses',
						'my_account_buttons',
					),
				),
				'document_details' => array(
					'title'   => __( 'Document details', 'woocommerce-pdf-invoices-packing-slips' ),
					'members' => array(
						'display_email',
						'display_phone',
						'display_customer_notes',
						'display_checkout_field',
						'display_shipping_address',
						'display_number',
						'next_invoice_number', // this should follow 'display_number'
						'number_format',
						'display_date',
						'due_date'
					)
				),
				'admin_display'    => array(
					'title'   => __( 'Admin', 'woocommerce-pdf-invoices-packing-slips' ),
					'members' => array(
						'invoice_number_column',
						'invoice_date_column',
						'invoice_number_search',
						'invoice_number_partial_search',
					),
				),
				'advanced'         => array(
					'title'   => __( 'Advanced', 'woocommerce-pdf-invoices-packing-slips' ),
					'members' => array(
						'next_invoice_number',
						'reset_number_yearly',
						'mark_printed',
						'unmark_printed',
						'disable_free',
						'use_latest_settings',
					)
				),
			),
		);

		return (array) apply_filters(
			'wpo_wcpdf_document_settings_categories',
			$settings_categories[ $output_format ] ?? array(),
			$output_format,
			$this
		);
	}

	/**
	 * Legacy function < v3.8.0
	 *
	 * Still being used by third party plugins.
	 *
	 * @return mixed
	 */
	public function init_number() {
		\wcpdf_deprecated_function( 'init_number', '3.8.0', 'initiate_number' );
		return $this->initiate_number();
	}

}

endif; // class_exists
