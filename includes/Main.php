<?php
namespace WPO\IPS;

use WPO\IPS\Vendor\Dompdf\Exception as DompdfException;
use WPO\IPS\Documents\BulkDocument;
use WPO\IPS\Documents\OrderDocument;
use WPO\IPS\Documents\Summary;
use WPO\IPS\Vendor\Dompdf\Dompdf;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

if ( ! class_exists( '\\WPO\\IPS\\Main' ) ) :

class Main {

	protected ?string $wp_upload_base_cache         = null;
	protected array $tmp_base_cache                 = array();
	protected array $tmp_path_cache                 = array();
	protected array $subfolders                     = array( 'attachments', 'fonts', 'dompdf', 'xml' );
	protected array $loaded_template_function_files = array();

	protected static ?self $_instance               = null;

	/**
	 * Singleton instance accessor.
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
	 * Constructor.
	 */
	public function __construct() {
		// enable debug mode if set in settings
		$this->maybe_enable_debug();

		// register document link email hooks
		$this->register_document_link_email_hooks();
		
		// WP
		add_action( 'wp_scheduled_delete', array( $this, 'schedule_temporary_files_cleanup' ) );
		
		// Woo
		add_filter( 'woocommerce_email_attachments', array( $this, 'attach_document_to_email' ), 99, 4 );
		add_filter( 'woocommerce_privacy_remove_order_personal_data_meta', array( $this, 'remove_order_personal_data_meta' ), 10, 1 );
		add_filter( 'woocommerce_webhook_topic_hooks', array( $this, 'wc_webhook_topic_hooks' ), 10, 2 );
		add_filter( 'woocommerce_valid_webhook_events', array( $this, 'wc_webhook_topic_events' ) );
		add_filter( 'woocommerce_webhook_topics', array( $this, 'wc_webhook_topics' ) );
		add_filter( 'woocommerce_rest_prepare_report_orders', array( $this, 'add_invoice_number_to_order_report' ) );
		add_filter( 'woocommerce_report_orders_export_columns', array( $this, 'add_invoice_number_header_to_order_export' ) );
		add_filter( 'woocommerce_report_orders_prepare_export_item', array( $this, 'add_invoice_number_value_to_order_export' ), 10, 2 );
		add_action( 'woocommerce_privacy_remove_order_personal_data', array( $this, 'remove_order_personal_data' ), 10, 1 );
		add_action( 'woocommerce_privacy_export_order_personal_data_meta', array( $this, 'export_order_personal_data_meta' ), 10, 1 );
		
		// IPS
		add_filter( 'wpo_wcpdf_document_is_allowed', array( $this, 'disable_free' ), 10, 2 );
		add_filter( 'wpo_wcpdf_document_use_historical_settings', array( $this, 'test_mode_settings' ), 15, 2 );
		add_filter( 'wpo_wcpdf_get_html', array( $this, 'format_page_number_placeholders' ), 10, 2 );
		add_filter( 'wpo_wcpdf_pdf_filters', array( $this, 'pdf_currency_filters' ) );
		add_filter( 'wpo_wcpdf_html_filters', array( $this, 'html_currency_filters' ) );
		add_filter( 'wpo_wcpdf_document_is_allowed', array( $this, 'disable_anonymized' ), 11, 2 );
		add_filter( 'wpo_wcpdf_template_custom_styles', array( $this, 'apply_ink_saving_styles' ), 10, 2 );
		add_filter( 'wpo_wcpdf_template_styles', array( $this, 'apply_template_color_styles' ), 10, 2 );
		add_action( 'wpo_wcpdf_custom_styles', array( $this, 'set_header_logo_height' ), 9, 2 );
		add_action( 'wpo_wcpdf_after_dompdf_render', array( $this, 'page_number_replacements' ), 9, 2 );
		add_action( 'wpo_wcpdf_save_document', array( $this, 'wc_webhook_trigger' ), 10, 2 );
		add_action( 'wpo_wcpdf_after_order_data', array( $this, 'display_due_date_table_row' ), 10, 3 );
		add_action( 'wpo_wcpdf_after_order_data', array( $this, 'display_checkout_field_table_row' ), 10, 3 );
		add_action( 'wpo_wcpdf_after_billing_address', array( $this, 'display_checkout_field_billing_address' ), 10, 3 );
		add_action( 'wpo_wcpdf_delete_document', array( $this, 'log_document_deletion_to_order_notes' ) );
		
		// AJAX
		add_action( 'wp_ajax_generate_wpo_wcpdf', array( $this, 'generate_document_ajax' ) );
		add_action( 'wp_ajax_nopriv_generate_wpo_wcpdf', array( $this, 'generate_document_ajax' ) );
		add_action( 'wp_ajax_wpo_ips_get_refund_order_ids', array( $this, 'get_refund_order_ids_ajax' ) );
		add_action( 'wp_ajax_printed_wpo_wcpdf', array( $this, 'document_printed_ajax' ) );

		// Load the template functions after add-ons registered their templates, and before the settings fields are registered.
		add_action( 'wpo_wcpdf_init_documents', array( $this, 'load_template_functions' ), PHP_INT_MAX );
	}

	/**
	 * Attach document to WooCommerce email
	 * 
	 * @param mixed           $attachments Passed through unchanged when not an array.
	 * @param mixed           $email_id
	 * @param mixed           $order
	 * @param mixed|\WC_Email $email
	 * @return mixed
	 */
	public function attach_document_to_email( $attachments, $email_id, mixed $order, $email = null ) {
		// check if all variables properly set
		if ( ! is_object( $order ) || ! isset( $email_id ) || ! is_array( $attachments ) || ! is_string( $email_id ) ) {
			return $attachments;
		}

		// allow third party emails to swap the order object
		$order = apply_filters( 'wpo_wcpdf_email_order_object', $order, $email_id, $email );

		// Skip User emails
		if ( 'WP_User' === get_class( $order ) ) {
			return $attachments;
		}

		$order_id = is_callable( array( $order, 'get_id' ) ) ? $order->get_id() : false;

		if ( ! ( $order instanceof \WC_Order || is_subclass_of( $order, '\WC_Abstract_Order') ) && false === $order_id ) {
			return $attachments;
		}

		// WooCommerce Booking compatibility
		if ( 'wc_booking' === get_post_type( $order_id ) && isset( $order->order ) && ! empty( $order->order ) ) {
			// $order is actually a WC_Booking object!
			$order    = $order->order;
			$order_id = $order->get_id();
		}

		// do not process low stock notifications, user emails etc!
		if ( in_array( $email_id, array( 'no_stock', 'low_stock', 'backorder', 'customer_new_account', 'customer_reset_password' ), true ) ) {
			return $attachments;
		}

		// final check on order object
		if ( ! ( $order instanceof \WC_Order || is_subclass_of( $order, '\WC_Abstract_Order' ) ) ) {
			return $attachments;
		}

		// clear pdf files from temp folder (from http://stackoverflow.com/a/13468943/1446634)
		// array_map('unlink', ( glob( $tmp_path.'*.pdf' ) ? glob( $tmp_path.'*.pdf' ) : array() ) );

		// disable deprecation notices during email sending
		add_filter( 'wcpdf_disable_deprecation_notices', '__return_true' );

		// reload translations because WC may have switched to site locale (by setting the plugin_locale filter to site locale in wc_switch_to_site_locale())
		if ( apply_filters( 'wpo_wcpdf_allow_reload_attachment_translations', isset( WPO_WCPDF()->get_instance( 'settings' )->get_settings( 'debug' )['reload_attachment_translations'] ) ) ) {
			WPO_WCPDF()->translations( true );
			do_action( 'wpo_wcpdf_reload_attachment_translations' );
		}

		$attach_to_document_types = $this->get_documents_for_email( $email_id, $order );
		$semaphore                = new Semaphore( "attach_doc_to_email_{$email_id}_from_order_{$order_id}" );

		if ( $semaphore->lock() ) {

			$semaphore->log( sprintf( 'Lock acquired for attach document to email for order ID# %s.', $order_id ), 'info' );

			foreach ( $attach_to_document_types as $output_format => $document_types ) {
				foreach ( $document_types as $document_type ) {
					$email_order    = apply_filters( 'wpo_wcpdf_email_attachment_order', $order, $email, $document_type );
					$email_order_id = $email_order->get_id();

					do_action( 'wpo_wcpdf_before_attachment_creation', $email_order, $email_id, $document_type );

					try {
						// log document generation to order notes
						add_action( 'wpo_wcpdf_init_document', function( $document ) {
							$this->log_document_creation_to_order_notes( $document, 'email_attachment' );
							$this->log_document_creation_trigger_to_order_meta( $document, 'email_attachment' );
						} );

						// prepare document
						// we use ID to force to reloading the order to make sure that all meta data is up to date.
						// this is especially important when multiple emails with the PDF document are sent in the same session
						$document = wcpdf_get_document( $document_type, (array) $email_order_id, true );
						if ( ! $document ) { // unknown type or disallowed by settings or a filter, continue trying with other documents.
							if ( ! WPO_WCPDF()->get_instance( 'documents' )->get_document( $document_type, null ) ) {
								wcpdf_log_error( "Couldn't get the document object for email attachment. document type: {$document_type}, output format: {$output_format}, email order ID: #{$email_order_id}", 'critical' );
							} else {
								wcpdf_log_error( "Document not attached to email because settings or a filter don't allow it for this order. document type: {$document_type}, output format: {$output_format}, email order ID: #{$email_order_id}", 'info' );
							}
							continue;
						}

						if ( ! $document->exists() ) {
							wcpdf_log_error( "Document initialization failed for email attachment. document type: {$document_type}, output format: {$output_format}, email order ID: #{$email_order_id}", 'critical' );
							continue;
						}

						$attachment = wcpdf_get_document_file( $document, $output_format );

						if ( $attachment ) {
							$attachments[] = $attachment;

							$this->mark_document_printed( $document, 'email_attachment' );

							if ( ! empty( \WPO_WCPDF()->get_instance( 'settings' )->get_settings( 'debug' )['log_to_order_notes'] ) ) {
								$email_title = $email_id;

								if ( is_object( $email ) && is_callable( array( $email, 'get_title' ) ) ) {
									$email_title = $email->get_title();
								}

								$note = sprintf(
									/* translators: 1. output format, 2. document title, 3. email title */
									__( '%1$s %2$s successfully attached to the %3$s email.', 'woocommerce-pdf-invoices-packing-slips' ),
									strtoupper( $output_format ),
									$document->get_title(),
									$email_title
								);

								$this->log_to_order_notes( $note, $document );
							}
						} else {
							wcpdf_log_error( sprintf( 'PDF %1$s could not be attached to email (%2$s).', $document->get_title(), $email_id ), 'critical' );
							continue;
						}

						do_action( 'wpo_wcpdf_email_attachment', $attachment, $document_type, $document, $output_format );

					} catch ( \Exception $e ) {
						wcpdf_log_error( $e->getMessage(), 'critical', $e );
						continue;
					} catch ( DompdfException $e ) {
						wcpdf_log_error( 'DOMPDF exception: '.$e->getMessage(), 'critical', $e );
						continue;
					} catch ( \Error $e ) {
						wcpdf_log_error( $e->getMessage(), 'critical', $e );
						continue;
					}

				}
			}

			if ( $semaphore->release() ) {
				$semaphore->log( sprintf( 'Lock released for attach document to email for order ID# %s.', $order_id ), 'info' );
			}

		} else {
			$semaphore->log( sprintf( 'Couldn\'t get the lock for attach document to email for order ID# %s.', $order_id ), 'critical' );
		}

		remove_filter( 'wcpdf_disable_deprecation_notices', '__return_true' );

		return $attachments;
	}

	/**
	 * Get the document PDF attachment path, write the file if it doesn't exist and return the path
	 *
	 * @param OrderDocument|BulkDocument|Summary $document
	 * @param string                             $tmp_path
	 * @return string|false
	 */
	public function get_document_pdf_attachment( OrderDocument|BulkDocument|Summary $document, string $tmp_path ) {
		$filename             = $document->get_filename();
		$document_type        = $document->get_type();
		$is_order_selection   = $document instanceof BulkDocument || $document instanceof Summary;
		$order_ids            = $is_order_selection
			? $document->order_ids
			: array( isset( $document->order ) ? $document->order->get_id() : 0 );
		$lock_file            = apply_filters( 'wpo_wcpdf_lock_attachment_file', true );
		$reuse_attachment     = apply_filters( 'wpo_wcpdf_reuse_document_attachment', true, $document );
		$max_reuse_age        = apply_filters( 'wpo_wcpdf_reuse_attachment_age', 60 );
		$lock_acquired        = false;
		$writing_file         = false;
		$file_system_instance = WPO_WCPDF()->get_instance( 'file_system' );

		if ( empty( $order_ids ) || empty( $filename ) || wp_basename( str_replace( '\\', '/', $filename ) ) !== $filename || in_array( $filename, array( '.', '..' ), true ) ) {
			wcpdf_log_error( 'Cannot create a PDF attachment without order IDs and a valid filename.', 'critical' );
			return false;
		}

		foreach ( $order_ids as $order_id ) {
			if ( false === filter_var( $order_id, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) ) ) {
				wcpdf_log_error( 'Cannot create a PDF attachment without valid order IDs.', 'critical' );
				return false;
			}
		}

		// Preserve the order of bulk IDs: it determines the order of pages in the PDF.
		$order_key = $is_order_selection
			? 'bulk-' . hash( 'sha256', implode( ',', array_map( 'intval', $order_ids ) ) )
			: (string) reset( $order_ids );

		// Custom filenames are not necessarily unique. Isolate each order or bulk selection.
		$identity  = hash( 'sha256', get_current_blog_id() . '|' . $document_type . '|' . $order_key );
		$tmp_path  = trailingslashit( $tmp_path ) . 'document-' . $identity . '/';
		$pdf_path  = $tmp_path . $filename;
		$semaphore = new Semaphore( "get_{$document_type}_document_pdf_attachment_for_order_{$order_key}", $max_reuse_age );

		try {
			// Lock before checking the cache so an unfinished write cannot be reused.
			if ( $lock_file ) {
				$lock_acquired = $semaphore->lock();

				if ( ! $lock_acquired ) {
					$semaphore->log( "Couldn't get the lock for the PDF attachment", 'critical' );
					return false;
				}
			}

			// Another request may have created the directory between the check and mkdir.
			if ( ! $file_system_instance->is_dir( $tmp_path ) && ! $file_system_instance->mkdir( $tmp_path ) && ! $file_system_instance->is_dir( $tmp_path ) ) {
				wcpdf_log_error( "Couldn't create the PDF attachment directory {$tmp_path}", 'critical' );
				return false;
			}

			// Check if the file can be reused
			if ( $file_system_instance->exists( $pdf_path ) && $reuse_attachment && $max_reuse_age > 0 ) {
				$filemtime = $file_system_instance->mtime( $pdf_path );

				if ( $filemtime && ( time() - $filemtime < $max_reuse_age ) ) {
					return $pdf_path;
				}
			}

			$pdf_data = $document->get_pdf();
			if ( empty( $pdf_data ) ) {
				wcpdf_log_error( "Couldn't generate the PDF attachment for order selection {$order_key} ({$document_type}).", 'critical' );
				return false;
			}

			$writing_file = true;
			$file_written = $file_system_instance->put_contents( $pdf_path, $pdf_data, FS_CHMOD_FILE );
			if ( ! $file_written || ( is_int( $file_written ) && strlen( $pdf_data ) !== $file_written ) ) {
				// Do not leave a partial file available for the next cache lookup.
				$file_system_instance->delete( $pdf_path );
				wcpdf_log_error( "Couldn't write the PDF attachment to {$pdf_path}", 'critical' );
				return false;
			}

			$semaphore->log( "PDF attachment written to {$pdf_path}", 'info' );

		} catch ( \Throwable $e ) {
			if ( $writing_file ) {
				$file_system_instance->delete( $pdf_path );
			}
			wcpdf_log_error( "Exception occurred: " . $e->getMessage(), 'critical' );
			return false;

		} finally {
			// Release the lock if it was acquired
			if ( $lock_acquired ) {
				$semaphore->release();
				$semaphore->log( 'Lock released for the PDF attachment.', 'info' );
			}
		}

		return $pdf_path;
	}

	/**
	 * Get the document XML attachment path, write the file if it doesn't exist and return the path
	 *
	 * @param OrderDocument $document
	 * @param string        $tmp_path
	 * @return string|false
	 */
	public function get_document_xml_attachment( OrderDocument $document, string $tmp_path ): string|false {
		return wpo_ips_edi_write_file( $document, true );
	}

	/**
	 * Get the documents to be attached for a given email and order
	 *
	 * @param string $email_id
	 * @param \WC_Abstract_Order $order
	 * @return array
	 */
	public function get_documents_for_email( string $email_id, \WC_Abstract_Order $order ): array {
		$documents        = WPO_WCPDF()->get_instance( 'documents' )->get_documents( 'enabled', 'any' );
		$attach_documents = array();

		foreach ( $documents as $document ) {
			// Only invoice is allowed in the free version.
			if ( ! function_exists( 'WPO_WCPDF_Pro' ) && 'packing-slip' === $document->get_type() ) {
				continue;
			}

			foreach ( $document->output_formats as $output_format ) {
				if ( $document->is_enabled( $output_format ) ) {
					if (
						'xml' === $output_format &&
						(
							! wpo_ips_edi_is_available()     ||
							! wpo_ips_edi_send_attachments()
						)
					) {
						continue;
					}

					$attach_documents[ $output_format ][ $document->get_type() ] = $document->get_attach_to_email_ids( $output_format );
				}
			}
		}

		$attach_documents = apply_filters( 'wpo_wcpdf_attach_documents', $attach_documents );
		$document_types   = array();

		foreach ( $attach_documents as $output_format => $_documents ) {
			foreach ( $_documents as $document_type => $attach_to_email_ids ) {
				// legacy settings: convert abbreviated email_ids
				foreach ( $attach_to_email_ids as $key => $attach_to_email_id ) {
					if ( in_array( $attach_to_email_id, array( 'completed', 'processing' ), true ) ) {
						$attach_to_email_ids[ $key ] = "customer_{$attach_to_email_id}_order";
					}
				}

				$extra_condition = apply_filters( 'wpo_wcpdf_custom_attachment_condition', true, $order, $email_id, $document_type, $output_format );

				if ( in_array( $email_id, $attach_to_email_ids, true ) && $extra_condition ) {
					$document_types[ $output_format ][] = $document_type;
				}
			}
		}

		return (array) apply_filters(
			'wpo_wcpdf_document_types_for_email',
			$document_types,
			$email_id,
			$order
		);
	}

	/**
	 * Load and generate the template output with ajax
	 *
	 * @return void
	 */
	public function generate_document_ajax(): void {
		$endpoint_instance = WPO_WCPDF()->get_instance( 'endpoint' );
		$access_type       = $endpoint_instance->get_document_link_access_type();
		$redirect_url      = $endpoint_instance->get_document_denied_frontend_redirect_url();
		$request           = stripslashes_deep( $_REQUEST );

		// handle bulk actions access key (_wpnonce) and legacy access key (order_key)
		if ( empty( $request['access_key'] ) ) {
			foreach ( array( '_wpnonce', 'order_key' ) as $legacy_key ) {
				if ( ! empty( $request[ $legacy_key ] ) ) {
					$request['access_key'] = sanitize_text_field( $request[ $legacy_key ] );
				}
			}
		}

		$access_key = isset( $request['access_key'] ) ? sanitize_text_field( $request['access_key'] ) : '';
		$action     = isset( $request['action'] ) ? sanitize_text_field( $request['action'] ) : '';

		// check if we have the access key set
		if ( empty( $access_key ) ) {
			$message = esc_attr__( 'You do not have sufficient permissions to access this page. Reason: empty access key', 'woocommerce-pdf-invoices-packing-slips' );
			wcpdf_safe_redirect_or_die( $redirect_url, $message );
		}

		// check if we have the action
		if ( empty( $action) ) {
			$message = esc_attr__( 'You do not have sufficient permissions to access this page. Reason: empty action', 'woocommerce-pdf-invoices-packing-slips' );
			wcpdf_safe_redirect_or_die( $redirect_url, $message );
		}

		// Check if all parameters are set
		if ( empty( $request['document_type'] ) && ! empty( $request['template_type'] ) ) {
			$request['document_type'] = sanitize_text_field( $request['template_type'] );
		}

		if ( empty( $request['order_ids'] ) ) {
			$message = esc_attr__( "You haven't selected any orders", 'woocommerce-pdf-invoices-packing-slips' );
			wcpdf_safe_redirect_or_die( null, $message );
		}

		if ( empty( $request['document_type'] ) ) {
			$message = esc_attr__( 'Some of the export parameters are missing.', 'woocommerce-pdf-invoices-packing-slips' );
			wcpdf_safe_redirect_or_die( null, $message );
		}

		$document_type = sanitize_text_field( $request['document_type'] );
		$order_ids     = array_map( 'absint', explode( 'x', sanitize_text_field( $request['order_ids'] ) ) );

		// output and context, normalised as in Endpoint::get_document_link()
		$request['output'] = isset( $request['output'] ) && is_string( $request['output'] ) ? sanitize_key( $request['output'] ) : '';
		if ( '' === $request['output'] ) {
			$request['output'] = 'pdf';
		}
		$output  = $request['output'];
		$context = '';
		if ( isset( $request['my-account'] ) ) {
			$context = 'my-account';
		} elseif ( isset( $request['shortcode'] ) ) {
			$context = 'shortcode';
		}

		// check the user privileges
		$full_permission = Admin::user_can_manage_document( $document_type );

		// managers may use the generic nonce, others need the nonce bound to this link
		$bound_action = $endpoint_instance->get_document_nonce_action( $document_type, $order_ids, $output, $context );
		$valid_nonce  = ! empty( $access_key ) && ! empty( $action ) && (
			$full_permission
				? ( wp_verify_nonce( $access_key, $action ) || wp_verify_nonce( $access_key, $bound_action ) )
				: wp_verify_nonce( $access_key, $bound_action )
		);

		// Check the nonce for logged in users
		if ( is_user_logged_in() && 'logged_in' === $access_type && ! $valid_nonce ) {
			$message = esc_attr__( 'You do not have sufficient permissions to access this page. Reason: invalid nonce', 'woocommerce-pdf-invoices-packing-slips' );
			wcpdf_safe_redirect_or_die( $redirect_url, $message );
		}

		// debug enabled by URL
		if ( isset( $request['debug'] ) && ! ( is_user_logged_in() || isset( $request['my-account'] ) ) ) {
			$this->maybe_enable_debug();
		}

		$order = false;

		// single order
		if ( count( $order_ids ) === 1 ) {
			$order_id = reset( $order_ids );
			$order    = wc_get_order( $order_id );

			if ( ! $order || 'auto-draft' === $order->get_status() ) {
				// Same response as a failed credential check, so a missing or unsaved order is not revealed.
				if ( ! Admin::user_can_manage_document( $document_type ) ) {
					$message = esc_attr__( 'You do not have sufficient permissions to access this page.', 'woocommerce-pdf-invoices-packing-slips' );
					wcpdf_safe_redirect_or_die( $redirect_url, $message );
				}

				if ( ! $order ) {
					$message = sprintf(
						/* translators: %s: Order ID */
						esc_attr__( 'Could not find the order #%s.', 'woocommerce-pdf-invoices-packing-slips' ),
						$order_id
					);
				} else {
					$message = esc_attr__( 'You have to save the order before generating a PDF document for it.', 'woocommerce-pdf-invoices-packing-slips' );
				}

				wcpdf_safe_redirect_or_die( null, $message );
			}
		}

		// Process oldest first: reverse $order_ids array if required
		$sort_order         = apply_filters( 'wpo_wcpdf_bulk_document_sort_order', 'ASC' );
		$current_sort_order = ( count( $order_ids ) > 1 && end( $order_ids ) < reset( $order_ids ) ) ? 'DESC' : 'ASC';
		if ( in_array( $sort_order, array( 'ASC', 'DESC' ), true ) && $sort_order != $current_sort_order ) {
			$order_ids = array_reverse( $order_ids );
		}

		// set default is allowed
		$allowed = true;

		// set valid credentials
		$valid_credentials = true;

		// no order when it is a single order
		if ( ! $order && 1 === count( $order_ids ) ) {
			$allowed = false;
		}

		// multi-order only allowed with full permissions
		if ( ! $full_permission && ( count( $order_ids ) > 1 || isset( $request['bulk'] ) ) ) {
			$allowed = false;
		}

		switch ( $access_type ) {
			case 'logged_in':
				if ( ! is_user_logged_in() || ! $valid_nonce ) {
					$allowed = false;
					break;
				}

				if ( ! $full_permission ) {
					$has_my_account = isset( $request['my-account'] );
					$has_shortcode  = isset( $request['shortcode'] );

					// exactly one context flag, set to 'true'
					if ( ( $has_my_account && $has_shortcode ) || ( ! $has_my_account && ! $has_shortcode ) ) {
						$allowed = false;
						break;
					}
					if ( ( $has_my_account && ( ! is_string( $request['my-account'] ) || 'true' !== $request['my-account'] ) ) || ( $has_shortcode && ( ! is_string( $request['shortcode'] ) || 'true' !== $request['shortcode'] ) ) ) {
						$allowed = false;
						break;
					}

					// check if current user is owner of order IMPORTANT!!!
					if ( ! current_user_can( 'view_order', $order_ids[0] ) ) {
						$allowed = false;
						break;
					}
				}
				break;
			case 'full':
				// Multi-order and bulk requests carry no order key, so they need a valid nonce.
				if ( ( isset( $request['bulk'] ) || count( $order_ids ) > 1 ) && ! $valid_nonce ) {
					$allowed           = false;
					$valid_credentials = false;
					break;
				}

				if ( $order instanceof \WC_Order_Refund ) { // EDI Credit Note specific
					$parent_order = wc_get_order( $order->get_parent_id() );
					$order_key    = $parent_order ? $parent_order->get_order_key() : '';
				} else {
					$order_key    = $order ? $order->get_order_key() : '';
				}

				// check if we have a valid access key only when it's not from bulk actions
				if ( ! isset( $request['bulk'] ) && $order && ! hash_equals( $order_key, $access_key ) ) {
					$allowed           = false;
					$valid_credentials = false;
					break;
				}
				break;
			default:
				$allowed = false;
				break;
		}

		// non-managers: enforce the same policy that decided whether the link was rendered
		if ( 'logged_in' === $access_type && ! $full_permission && $order && ( isset( $request['my-account'] ) || isset( $request['shortcode'] ) ) ) {
			$policy_allowed = false;

			$frontend_instance = WPO_WCPDF()->get_instance( 'frontend' );
			$frontend_instance->disable_storing_document_settings();
			try {
				if ( isset( $request['my-account'] ) ) {
					// replay the My Account actions and check the requested link is there (credit notes are rendered on the parent order)
					$replay_order = $order;
					if ( $order instanceof \WC_Order_Refund ) {
						$parent_order = wc_get_order( $order->get_parent_id() );
						if ( $parent_order ) {
							$replay_order = $parent_order;
						}
					}

					$actions    = $frontend_instance->my_account_invoice_actions( array(), $replay_order );
					$action_key = $document_type . ( 'xml' === $output ? '_xml' : '' );

					$policy_allowed = isset( $actions[ $action_key ] );
				} else {
					// same check as Frontend::generate_document_shortcode()
					$policy_document = wcpdf_get_document( $document_type, $order ); // no init
					$policy_allowed  = $policy_document && $policy_document->is_allowed();
				}
			} finally {
				$frontend_instance->restore_storing_document_settings();
			}

			if ( ! $policy_allowed ) {
				$allowed = false;
			}
		}

		$allowed = apply_filters( 'wpo_wcpdf_check_privs', $allowed, $order_ids );

		if ( ! $valid_credentials || ! $allowed ) {
			$message = esc_attr__( 'You do not have sufficient permissions to access this page.', 'woocommerce-pdf-invoices-packing-slips' );
			wcpdf_safe_redirect_or_die( $redirect_url, $message );
		}

		// Refund objects only support specific document types (e.g. credit notes).
		if ( $order instanceof \WC_Order_Refund ) {
			/**
			 * Filters the document types that may be generated for a refund object.
			 *
			 * @param string[]         $allowed_document_types Document types allowed on refund objects.
			 * @param \WC_Order_Refund $order                  The refund object.
			 */
			$allowed_document_types = apply_filters( 'wpo_ips_refund_allowed_document_types', array( 'credit-note' ), $order );

			if ( ! in_array( $document_type, $allowed_document_types, true ) ) {
				$message = esc_attr__( 'You do not have sufficient permissions to access this page.', 'woocommerce-pdf-invoices-packing-slips' );
				wcpdf_safe_redirect_or_die( $redirect_url, $message );
			}
		}

		// if we got here, we're safe to go!
		try {
			if ( isset( $request['bulk'] ) ) {
				$trigger = 'bulk';
			} elseif ( isset( $request['my-account'] ) ) {
				$trigger = 'my_account';
			} else {
				$trigger = 'single';
			}

			// Snapshot pre-existing documents so we only log creation for documents actually created in this flow.
			$pre_existing = array();
			foreach ( $order_ids as $check_order_id ) {
				$check_doc = wcpdf_get_document( $document_type, $check_order_id );
				$pre_existing[ $check_order_id ] = $check_doc && is_callable( array( $check_doc, 'exists' ) ) && $check_doc->exists();
			}

			// get document
			$document          = wcpdf_get_document( $document_type, $order_ids, true );
			$settings_instance = WPO_WCPDF()->get_instance( 'settings' );

			if ( $document ) {
				do_action( 'wpo_wcpdf_document_created_manually', $document, $order_ids ); // note that $order_ids is filtered and may not be the same as the order IDs used for the document (which can be fetched from the document object itself with $document->order_ids)

				// Iterate explicitly so pre-existing documents are also processed; wpo_wcpdf_init_document only fires for newly created docs.
				$document_order_ids = property_exists( $document, 'order_ids' ) && ! empty( $document->order_ids )
					? $document->order_ids
					: ( ! empty( $document->order ) ? array( $document->order->get_id() ) : array() );

				foreach ( $document_order_ids as $individual_order_id ) {
					$individual_document = wcpdf_get_document( $document_type, $individual_order_id, true );
					if ( ! $individual_document || ! is_callable( array( $individual_document, 'exists' ) ) || ! $individual_document->exists() ) {
						continue;
					}

					if ( empty( $pre_existing[ $individual_order_id ] ) ) {
						$this->log_document_creation_to_order_notes( $individual_document, $trigger );
					}

					$this->log_document_creation_trigger_to_order_meta( $individual_document, $trigger, false, $request );
					$this->mark_document_printed( $individual_document, $trigger );
				}

				$output_format = \WPO_WCPDF()->get_instance( 'settings' )->get_output_format( $document, $request );

				switch ( $output_format ) {
					case 'xml':
						$document->output_xml();
						break;
					case 'html':
						add_filter( 'wpo_wcpdf_use_path', '__return_false' );
						$document->output_html();
						break;
					case 'pdf':
					default:
						if ( has_action( 'wpo_wcpdf_created_manually' ) ) {
							do_action( 'wpo_wcpdf_created_manually', $document->get_pdf(), $document->get_filename() );
						}
						$output_mode = $settings_instance->get_output_mode( $document_type );
						$document->output_pdf( $output_mode );
						break;
				}
			} else {
				$message = sprintf(
					/* translators: document type */
					esc_html__( "Document of type '%s' for the selected order(s) could not be generated", 'woocommerce-pdf-invoices-packing-slips' ),
					$document_type
				);
				wcpdf_safe_redirect_or_die( null, $message );
			}
		} catch ( DompdfException $e ) {
			$message = 'DOMPDF Exception: '.$e->getMessage();
			wcpdf_log_error( $message, 'critical', $e );
			wcpdf_output_error( $message, 'critical', $e );
		} catch ( \Exception $e ) {
			$message = 'Exception: '.$e->getMessage();
			wcpdf_log_error( $message, 'critical', $e );
			wcpdf_output_error( $message, 'critical', $e );
		} catch ( \Error $e ) {
			$message = 'Fatal error: '.$e->getMessage();
			wcpdf_log_error( $message, 'critical', $e );
			wcpdf_output_error( $message, 'critical', $e );
		}
		exit;
	}

	/**
	 * AJAX handler to get refund order IDs from given order IDs
	 *
	 * @return void
	 */
	public function get_refund_order_ids_ajax(): void {
		// Accept requests from both contexts:
		// - bulk generate (generate_wpo_wcpdf)
		// - cloud export (pro_cloud_storage)

		$valid_nonce = check_ajax_referer( 'generate_wpo_wcpdf', 'security', false )
			|| check_ajax_referer( 'pro_cloud_storage', 'security', false );

		if ( ! $valid_nonce ) {
			wp_send_json_error(
				array(
					'message' => __( 'Invalid request. Nonce check failed.', 'woocommerce-pdf-invoices-packing-slips' ),
				)
			);
		}

		if ( empty( $_POST['order_ids'] ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'No orders were provided.', 'woocommerce-pdf-invoices-packing-slips' ),
				)
			);
		}

		$order_ids = array_map( 'absint', (array) wp_unslash( $_POST['order_ids'] ) );

		// Check the user privileges
		$full_permission = Admin::user_can_manage_document( 'credit-note' );

		if ( ! $full_permission ) {
			foreach ( $order_ids as $order_id ) {
				if ( ! current_user_can( 'view_order', $order_id ) ) {
					wp_send_json_error(
						array(
							'message' => __( 'You do not have permission to access one or more of these orders.', 'woocommerce-pdf-invoices-packing-slips' ),
						),
						403
					);
				}
			}
		}

		if ( empty( $order_ids ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'No orders were provided.', 'woocommerce-pdf-invoices-packing-slips' ),
				)
			);
		}

		$refund_ids = \wpo_ips_get_refund_ids( $order_ids );

		if ( empty( $refund_ids ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'No refunds found for the selected orders.', 'woocommerce-pdf-invoices-packing-slips' ),
				)
			);
		}

		wp_send_json_success(
			array(
				'refund_ids' => $refund_ids,
			)
		);
	}

	/**
	 * Include template specific custom functions
	 * 
	 * @return void
	 */
	public function load_template_functions(): void {
		$template_path     = '';
		$selected_id       = '';
		$settings_instance = WPO_WCPDF()->get_instance( 'settings' );

		// This runs at init (via the document constructors), before the AJAX handler's own
		// checks, so the preview data is only parsed for requests that pass the same nonce
		// action, nonce field and capability check as Settings::ajax_preview() (includes/Settings.php:301,228).
		if (
			isset( $_POST['action'] ) && 'wpo_wcpdf_preview' === sanitize_text_field( wp_unslash( $_POST['action'] ) ) &&
			isset( $_POST['data'] ) && is_string( $_POST['data'] ) && '' !== $_POST['data'] &&
			isset( $_REQUEST['security'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_REQUEST['security'] ) ), 'wpo_wcpdf_preview' ) &&
			$settings_instance->user_can_manage_settings()
		) {
			// parse form data
			parse_str( wp_unslash( $_POST['data'] ), $form_data ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

			$form_data   = stripslashes_deep( $form_data );
			$selected_id = sanitize_text_field( $form_data['wpo_wcpdf_settings_general']['template_path'] ?? '' );

			// only allow template ids that exist in our installed templates list
			$installed_templates = array_keys( $settings_instance->get_installed_templates_list() );

			if ( in_array( $selected_id, $installed_templates, true ) ) {
				$template_path = $selected_id;
			}
		}

		$file = trailingslashit( $settings_instance->get_template_path( $template_path ) ) . 'template-functions.php';

		if ( isset( $this->loaded_template_function_files[ $file ] ) ) {
			return;
		}

		// Wait for the next call, instead of loading the functions of another template.
		if ( $settings_instance->is_template_pending( $selected_id ) ) {
			return;
		}

		if ( WPO_WCPDF()->get_instance( 'file_system' )->exists( $file ) ) {
			$loaded = @include_once( $file );

			if ( false === $loaded ) {
				wcpdf_log_error( sprintf( 'Failed to load template functions: %s', $file ), 'critical' );
			}
		}

		$this->loaded_template_function_files[ $file ] = true;
	}
	
	/**
	 * Return tmp path for different plugin processes.
	 *
	 * @param string $type Path type.
	 * @return string|false
	 */
	public function get_tmp_path( string $type = '' ): string|false {
		$cache_key = $type;

		if ( array_key_exists( $cache_key, $this->tmp_path_cache ) ) {
			return $this->tmp_path_cache[ $cache_key ];
		}

		$tmp_base = $this->get_tmp_base();

		if ( false === $tmp_base ) {
			$this->tmp_path_cache[ $cache_key ] = false;
			return false;
		}

		if ( empty( $type ) ) {
			$this->tmp_path_cache[ $cache_key ] = $tmp_base;
			return $this->tmp_path_cache[ $cache_key ];
		}

		$tmp_path = match ( $type ) {
			'dompdf'              => $tmp_base . 'dompdf',
			'xml'                 => $tmp_base . 'xml',
			'font_cache', 'fonts' => $tmp_base . 'fonts',
			'attachments'         => $tmp_base . 'attachments/',
			default               => $tmp_base . $type,
		};

		$tmp_path = apply_filters( "wpo_wcpdf_tmp_path_{$type}", $tmp_path );

		$this->tmp_path_cache[ $cache_key ] = $tmp_path;

		return $this->tmp_path_cache[ $cache_key ];
	}

	/**
	 * Ensure a tmp path exists and is writable.
	 *
	 * @param string $type Path type.
	 * @return string|false
	 */
	public function ensure_tmp_path( string $type = '' ): string|false {
		$tmp_path = $this->get_tmp_path( $type );

		if ( false === $tmp_path ) {
			return false;
		}

		if ( $this->ensure_tmp_dir_is_writable( trailingslashit( $tmp_path ) ) ) {
			return $tmp_path;
		}

		// For the default plugin tmp folders, run the full initializer so security files are restored too.
		if ( empty( $type ) || in_array( $type, $this->subfolders, true ) || 'font_cache' === $type ) {
			$this->init_tmp();
		}

		if ( ! $this->ensure_tmp_dir_is_writable( trailingslashit( $tmp_path ) ) ) {
			return false;
		}

		return $tmp_path;
	}
	
	/**
	 * Return the base tmp folder path.
	 *
	 * @param bool $append_random_string Whether to append the random string to the temp folder name.
	 * @return string|false
	 */
	public function get_tmp_base( bool $append_random_string = true ): string|false {
		// wp_upload_dir() is used to set the base temp folder, under which a
		// 'wpo_wcpdf' folder and several subfolders are created
		//
		// wp_upload_dir() will:
		// * default to WP_CONTENT_DIR/uploads
		// * UNLESS the 'UPLOADS' constant is defined in wp-config (http://codex.wordpress.org/Editing_wp-config.php#Moving_uploads_folder)
		//
		// May also be overridden by the wpo_wcpdf_tmp_path filter
		
		$cache_key = $append_random_string ? 'with_random' : 'without_random';

		if ( array_key_exists( $cache_key, $this->tmp_base_cache ) ) {
			return $this->tmp_base_cache[ $cache_key ];
		}

		$wp_upload_base = $this->get_wp_upload_base();

		if ( $wp_upload_base ) {
			$code = $this->get_random_string();
			
			if ( $append_random_string && $code ) {
				$tmp_base = $wp_upload_base . 'wpo_wcpdf_' . $code . '/';
			} else {
				$tmp_base = $wp_upload_base . 'wpo_wcpdf/';
			}
		} else {
			$tmp_base = false;
		}

		$tmp_base = apply_filters( 'wpo_wcpdf_tmp_path', $tmp_base );

		if ( false !== $tmp_base ) {
			$tmp_base = trailingslashit( $tmp_base );
		}

		$this->tmp_base_cache[ $cache_key ] = $tmp_base;

		return $this->tmp_base_cache[ $cache_key ];
	}

	/**
	 * Get WordPress uploads folder base.
	 *
	 * @return string|false
	 */
	public function get_wp_upload_base(): string|false {
		if ( null !== $this->wp_upload_base_cache ) {
			return '' === $this->wp_upload_base_cache ? false : $this->wp_upload_base_cache;
		}

		$upload_dir = wp_upload_dir();

		if ( ! empty( $upload_dir['error'] ) || empty( $upload_dir['basedir'] ) ) {
			$this->wp_upload_base_cache = '';
			return false;
		}

		$this->wp_upload_base_cache = trailingslashit( $upload_dir['basedir'] );

		return $this->wp_upload_base_cache;
	}

	/**
	 * Checks if the tmp subfolder has files
	 *
	 * @param string $subfolder Can be 'attachments', 'fonts', or 'dompdf'.
	 * @return bool
	 */
	public function tmp_subfolder_has_files( string $subfolder ): bool {
		if ( empty( $subfolder ) || ! in_array( $subfolder, $this->subfolders, true ) ) {
			wcpdf_log_error( sprintf( 'The directory %s is not a default tmp subfolder from this plugin.', $subfolder ), 'critical' );
			return false;
		}

		$cache_key = "wpo_wcpdf_subfolder_{$subfolder}_has_files";

		// Check cached value
		$cached_value = get_transient( $cache_key );
		if ( ! empty( $cached_value ) ) {
			return wc_string_to_bool( $cached_value );
		}

		$tmp_path = untrailingslashit( $this->get_tmp_path( $subfolder ) );

		// Fonts only count as installed when the complete bundled set is there.
		if ( 'fonts' === $subfolder ) {
			$has_fonts = WPO_WCPDF()->get_instance( 'font_synchronizer' )->has_plugin_fonts( $this->get_dompdf_font_dir( $tmp_path ) );

			if ( $has_fonts ) {
				set_transient( $cache_key, 'yes', DAY_IN_SECONDS );
			}

			return $has_fonts;
		}

		// Define allowed extensions per subfolder
		$allowed_extensions = array(
			'attachments' => array( 'pdf' ),
			'dompdf'      => array(), // All files
		);

		try {
			$iterator = 'attachments' === $subfolder
				? new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $tmp_path, \FilesystemIterator::SKIP_DOTS ) )
				: new \FilesystemIterator( $tmp_path, \FilesystemIterator::SKIP_DOTS );

			foreach ( $iterator as $file ) {
				// If we don't have a file extension restriction, return true immediately
				if ( empty( $allowed_extensions[ $subfolder ] ) ) {
					set_transient( $cache_key, 'yes', DAY_IN_SECONDS );
					return true;
				}

				// Check if file extension matches the allowed list
				$extension = strtolower( pathinfo( $file->getFilename(), PATHINFO_EXTENSION ) );
				if ( in_array( $extension, $allowed_extensions[ $subfolder ], true ) ) {
					set_transient( $cache_key, 'yes', DAY_IN_SECONDS );
					return true;
				}
			}
		} catch ( \Exception $e ) {
			wcpdf_log_error( 'Error reading directory: ' . $e->getMessage(), 'critical' );
			return false;
		}

		// If no files found, cache the result
		set_transient( $cache_key, 'no', DAY_IN_SECONDS );
		return false;
	}

	/**
	 * Maybe reinstall font files.
	 *
	 * @param bool $force Whether to force reinstalling the fonts.
	 * @return void
	 */
	public function maybe_reinstall_fonts( bool $force = false ): void {
		$fonts_path = $this->ensure_tmp_path( 'fonts' );

		if ( false === $fonts_path ) {
			return;
		}

		$has_font_files = $this->tmp_subfolder_has_files( 'fonts' );

		if ( $has_font_files && ! $force ) {
			return;
		}

		$fonts_path = untrailingslashit( $fonts_path );

		// Update the bundled fonts, keeping the custom fonts in the same folder.
		$this->copy_fonts( $fonts_path );

		$font_synchronizer = WPO_WCPDF()->get_instance( 'font_synchronizer' );
		$font_synchronizer->delete_plugin_font_caches( $fonts_path );

		// When the copy failed, try again soon instead of tomorrow.
		$is_complete = $font_synchronizer->has_plugin_fonts( $this->get_dompdf_font_dir( $fonts_path ) );
		set_transient( 'wpo_wcpdf_subfolder_fonts_has_files', 'yes', $is_complete ? DAY_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Generate random string
	 * 
	 * @return void
	 */
	public function generate_random_string(): void {
		if ( function_exists( 'random_bytes' ) ) {
			$code = bin2hex( random_bytes( 16 ) );
		} else {
			$code = md5( uniqid( wp_rand(), true ) );
		}

		update_option( 'wpo_wcpdf_random_string', $code );
		$this->clear_tmp_path_caches();
	}
	
	/**
	 * Regenerate random string and copy contents to new tmp folder.
	 *
	 * @param bool $reinstall_fonts Whether to reinstall fonts.
	 * @return string|false
	 */
	public function regenerate_random_string( bool $reinstall_fonts = true ): string|false {
		$old_path = ! empty( $this->get_random_string() )
			? $this->get_tmp_base()
			: $this->get_tmp_base( false );

		if ( false === $old_path ) {
			wcpdf_log_error( 'Unable to determine the current temp folder base path before regenerating the random string.', 'critical' );
			return false;
		}

		$this->generate_random_string();

		$new_path = $this->get_tmp_base();

		if ( false === $new_path ) {
			wcpdf_log_error( 'Unable to determine the new temp folder base path after regenerating the random string.', 'critical' );
			return false;
		}

		if ( untrailingslashit( $old_path ) !== untrailingslashit( $new_path ) ) {
			if ( ! $this->copy_directory( $old_path, $new_path ) ) {
				return false;
			}
		} elseif ( ! $this->ensure_tmp_dir_is_writable( $new_path ) ) {
			return false;
		}

		if ( $reinstall_fonts ) {
			$this->maybe_reinstall_fonts( true );
		}

		return $new_path;
	}

	/**
	 * Get random string
	 * 
	 * @return string|false
	 */
	public function get_random_string (): string|false {
		$code = get_option( 'wpo_wcpdf_random_string', '' );
		if ( ! empty( $code ) ) {
			return esc_attr( $code );
		} else {
			return false;
		}
	}

	/**
	 * Install/create plugin tmp folders
	 *
	 * @return bool
	 */
	public function init_tmp(): bool {
		if ( ! $this->get_random_string() ) {
			$this->generate_random_string();
		}

		$tmp_base             = $this->get_tmp_base();
		$file_system_instance = WPO_WCPDF()->get_instance( 'file_system' );

		if ( false === $tmp_base ) {
			wcpdf_log_error( 'Unable to determine temp folder base path.', 'critical' );
			return false;
		}

		if ( ! $this->ensure_tmp_dir_is_writable( $tmp_base ) ) {
			return false;
		}

		foreach ( $this->subfolders as $subfolder ) {
			$tmp_path = $this->get_tmp_path( $subfolder );

			if ( false === $tmp_path ) {
				wcpdf_log_error(
					sprintf(
						'Unable to determine temp folder path for subfolder %s.',
						$subfolder
					),
					'critical'
				);
				return false;
			}

			$path = trailingslashit( $tmp_path );

			if ( ! $this->ensure_tmp_dir_is_writable( $path ) ) {
				return false;
			}

			if ( 'fonts' === $subfolder ) {
				$this->copy_fonts( $path );
			}

			$file_system_instance->put_contents( $path . '.htaccess', 'deny from all', FS_CHMOD_FILE );
			$file_system_instance->put_contents( $path . 'index.php', '', FS_CHMOD_FILE );
		}

		$this->clear_tmp_dir_error();

		return true;
	}

	/**
	 * Copy contents from one directory to another.
	 *
	 * @param string $old_path
	 * @param string $new_path
	 * @return bool
	 */
	public function copy_directory( string $old_path, string $new_path ): bool {
		if ( empty( $old_path ) || empty( $new_path ) ) {
			return false;
		}

		$file_system_instance = WPO_WCPDF()->get_instance( 'file_system' );

		if ( ! $file_system_instance->is_dir( $old_path ) ) {
			return false;
		}

		if ( ! $this->ensure_tmp_dir_is_writable( $new_path ) ) {
			return false;
		}

		try {
			$result = copy_dir( $old_path, $new_path );

			if ( is_wp_error( $result ) ) {
				$this->record_tmp_dir_error(
					$new_path,
					sprintf(
						'Unable to copy directory contents from %1$s to %2$s: %3$s',
						$old_path,
						$new_path,
						$result->get_error_message()
					)
				);
				return false;
			}

			if ( $result ) {
				$file_system_instance->delete( $old_path, true );
				$this->clear_tmp_dir_error();
				return true;
			}
		} catch ( \Error $e ) {
			$this->record_tmp_dir_error(
				$new_path,
				"Unable to copy directory contents: {$e->getMessage()}"
			);
			return false;
		}

		return false;
	}

	/**
	 * checks if the plugin tmp folders exist and are writable
	 * 
	 * @return bool
	 */
	public function tmp_folders_exist_and_writable(): bool {
		$tmp_base = $this->get_tmp_base();

		if ( false === $tmp_base || ! $this->ensure_tmp_dir_is_writable( $tmp_base ) ) {
			return false;
		}

		foreach ( $this->subfolders as $type ) {
			$tmp_path = $this->get_tmp_path( $type );

			if ( false === $tmp_path || ! $this->ensure_tmp_dir_is_writable( trailingslashit( $tmp_path ) ) ) {
				return false;
			}
		}
		
		$this->clear_tmp_dir_error();

		return true;
	}

	/**
	 * Copy DOMPDF fonts to wordpress tmp folder
	 * 
	 * @param string $path
	 * @param bool $merge_with_local Whether to merge with existing fonts in the destination folder (true) or to clear the destination folder before copying (false).
	 * @return void
	 */
	public function copy_fonts( string $path = '', bool $merge_with_local = true ): void {
		// only copy fonts if the bundled dompdf library is used!
		$default_pdf_maker = '\\WPO\\IPS\\Makers\\PDFMaker';

		if ( $default_pdf_maker !== apply_filters( 'wpo_wcpdf_pdf_maker', $default_pdf_maker ) ) {
			return;
		}

		if ( empty( $path ) ) {
			$path = $this->get_tmp_path( 'fonts' );
		}

		$fontDir = $this->get_dompdf_font_dir( $path );

		WPO_WCPDF()->get_instance( 'font_synchronizer' )->sync( $fontDir, $merge_with_local );
	}

	/**
	 * Get the local font directory from the filtered Dompdf options.
	 *
	 * @param string $path Path to the local fonts.
	 * @return string
	 */
	private function get_dompdf_font_dir( string $path ): string {
		$path = trailingslashit( $path );

		// get local font dir from filtered options
		$dompdf_options = apply_filters( 'wpo_wcpdf_dompdf_options', array(
			'defaultFont'             => 'dejavu sans',
			'tempDir'                 => $this->get_tmp_path( 'dompdf' ),
			'logOutputFile'           => $this->get_tmp_path( 'dompdf' ) . "/log.htm",
			'fontDir'                 => $path,
			'fontCache'               => $path,
			'isRemoteEnabled'         => false,
			'isFontSubsettingEnabled' => true,
			'isHtml5ParserEnabled'    => true,
		) );

		return $dompdf_options['fontDir'];
	}

	/**
	 * Disable free orders if the setting is enabled
	 *
	 * @param bool $allowed Whether the document generation is allowed
	 * @param OrderDocument $document The document being generated
	 * @return bool
	 */
	public function disable_free( bool $allowed, OrderDocument $document ): bool {
		if( ! $document->exists() && ! empty($order = $document->order) ) {
			if ( ! is_callable( array($order, 'get_total') ) ) {
				return false;
			}
			// check order total & setting
			$order_total = $order->get_total();
			if ( $order_total == 0 && $document->get_setting('disable_free') ) {
				return false;
			} else {
				return $allowed;
			}
		} else {
			return $allowed;
		}
	}

	/**
	 * Disable anonymized orders if the setting is enabled
	 *
	 * @param bool $allowed Whether the document generation is allowed
	 * @param OrderDocument $document The document being generated
	 * @return bool
	 */
	public function disable_anonymized( bool $allowed, OrderDocument $document ): bool {
		if ( ! apply_filters( 'wpo_wcpdf_remove_order_personal_data', true ) ) {
			return $allowed;
		}
	
		if ( ! empty( $document->order ) && ! empty( $anonymized = $document->order->get_meta( '_anonymized' ) ) ) {
			if ( apply_filters( 'wpo_wcpdf_disallow_anonymized_order_document', wc_string_to_bool( $anonymized ), $this ) ) {
				$allowed = false;
			}
		}
		return $allowed;
	}

	/**
	 * Disable test mode settings when generating documents to prevent issues with dompdf and other libraries
	 *
	 * @param bool $use_historical_settings Whether to use historical settings or not
	 * @param OrderDocument $document The document being generated
	 * @return bool
	 */
	public function test_mode_settings( bool $use_historical_settings, OrderDocument $document ): bool {
		if ( isset( WPO_WCPDF()->get_instance( 'settings' )->get_settings( 'general' )['test_mode'] ) ) {
			$use_historical_settings = false;
		}
		return $use_historical_settings;
	}

	/**
	 * Adds spans around placeholders to be able to make replacement (page count) and css (page number)
	 * 
	 * @param string $html The HTML content of the document
	 * @param OrderDocument $document The document being generated
	 * @return string The modified HTML content with placeholders wrapped in spans
	 */
	public function format_page_number_placeholders( string $html, OrderDocument $document ): string {
		if ( ! empty( $html ) ) {
			$html = str_replace( '{{PAGE_COUNT}}', '<span class="pagecount">^C^</span>', $html );
			$html = str_replace( '{{PAGE_NUM}}', '<span class="pagenum"></span>', $html );
		}
		return $html;
	}

	/**
	 * Replace {{PAGE_COUNT}} placeholder with total page count
	 * 
	 * @param Dompdf $dompdf The Dompdf instance used for PDF generation
	 * @param string $html The HTML content of the document
	 * @return Dompdf The modified Dompdf instance with page count replaced
	 */
	public function page_number_replacements( Dompdf $dompdf, string $html ): Dompdf {
		$placeholder       = '^C^';
		// create placeholder version with ASCII 0 spaces (dompdf 0.8)
		$placeholder_0     = '';
		$placeholder_chars = str_split( $placeholder );
		
		foreach ( $placeholder_chars as $placeholder_char ) {
			$placeholder_0 .= chr(0).$placeholder_char;
		}

		// check if placeholder is used
		if ( ! empty( $html ) && false !== strpos( $html, $placeholder ) ) {
			foreach ( $dompdf->get_canvas()->get_cpdf()->objects as &$object ) {
				if ( array_key_exists( "c", $object ) && ! empty( $object["c"] ) && false !== strpos( $object["c"], $placeholder ) ) {
					$object["c"] = str_replace( array( $placeholder, $placeholder_0 ) , $dompdf->get_canvas()->get_page_count() , $object["c"] );
				} elseif ( array_key_exists( "c", $object ) && ! empty( $object["c"] ) && false !== strpos( $object["c"], $placeholder_0 ) ) {
					$object["c"] = str_replace( array( $placeholder, $placeholder_0 ) , chr(0).$dompdf->get_canvas()->get_page_count() , $object["c"] );
				}
			}
		}

		return $dompdf;
	}

	/**
	 * Apply currency symbol font to PDF documents when enabled in settings
	 *
	 * @param array $filters Array of filters to apply to the PDF generation process
	 * @return array Modified array of filters with currency symbol font filters added if applicable
	 */
	public function pdf_currency_filters( array $filters ): array {
		if ( isset( WPO_WCPDF()->get_instance( 'settings' )->get_settings( 'general' )['currency_font'] ) ) {
			$filters[] = array( 'woocommerce_currency_symbol', array( $this, 'use_currency_font' ), 10001, 2 );
			// 'wpo_wcpdf_custom_styles' is actually an action, but WP handles them with the same functions
			$filters[] = array( 'wpo_wcpdf_custom_styles', array( $this, 'currency_symbol_font_styles' ) );
		}
		return $filters;
	}

	/**
	 * Apply currency symbol font to HTML documents when enabled in settings and when previewing in admin
	 *
	 * @param array $filters Array of filters to apply to the HTML generation process
	 * @return array Modified array of filters with currency symbol font filters added if applicable
	 */
	public function html_currency_filters( array $filters ): array {
		// Maybe apply currency font when previewing in admin
		if ( isset( $_POST['action'] ) && 'wpo_wcpdf_preview' === sanitize_text_field( wp_unslash( $_POST['action'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$filters = $this->pdf_currency_filters( $filters );
		}

		// Only apply these fixes if the default PDF maker is used
		if ( wcpdf_pdf_maker_is_default() ) {
			$filters[] = array( 'woocommerce_currency_symbol', array( $this, 'use_currency_code' ), 10001, 2 );
		}

		return $filters;
	}

	/**
	 * Use currency symbol font (when enabled in options)
	 * 
	 * @param string $currency_symbol Currency symbol
	 * @param string $currency        Currency
	 * @return string Currency symbol
	 */
	public function use_currency_font( string $currency_symbol, string $currency ): string {
		return sprintf( '<span class="wcpdf-currency-symbol">%s</span>', $currency_symbol );
	}

	/**
	 * Set currency font CSS
	 * 
	 * @return void
	 */
	public function currency_symbol_font_styles(): void {
		?>
		.wcpdf-currency-symbol { font-family: 'Currencies'; }
		<?php
	}

	/**
	 * Replace dompdf incompatible (RTL) currencies with the ISO currency code (when default dompdf is used)
	 * 
	 * @param string $currency_symbol Currency symbol
	 * @param string $currency        Currency
	 * @return string Currency symbol
	 */
	public function use_currency_code( string $currency_symbol, string $currency ): string {
		if ( in_array( $currency, $this->get_rtl_currencies(), true ) ) {
			$currency_symbol = $currency;
		}
		return $currency_symbol;
	}

	/**
	 * Get all currencies that require RTL text direction support
	 *
	 * @return array ISO currency codes
	 */
	public function get_rtl_currencies(): array {
		return array( 'AED', 'BHD', 'DZD', 'IQD', 'IRR', 'JOD', 'KWD', 'LBP', 'LYD', 'MAD', 'MVR', 'OMR', 'QAR', 'SAR', 'SYP', 'TND', 'YER' );
	}

	/**
	 * Apply header logo height from settings
	 * 
	 * @param string $document_type The type of document being generated
	 * @param OrderDocument|null $document The document object being generated (if available)
	 * @return void
	 */
	public function set_header_logo_height( string $document_type, ?OrderDocument $document = null ): void {
		if ( ! empty( $document ) ) {
			$header_logo_height = $document->get_header_logo_height();
			if ( $header_logo_height ) {
				?>
				td.header img {
					max-height: <?php echo esc_html( $header_logo_height ); ?>;
				}
				<?php
			}
		}
	}

	/**
	 * Schedule temporary files cleanup from paths older than 1 week (daily, hooked into wp_scheduled_delete )
	 * 
	 * @return void
	 */
	public function schedule_temporary_files_cleanup(): void {
		$settings_instance = WPO_WCPDF()->get_instance( 'settings' );
		
		if ( ! isset( $settings_instance->get_settings( 'debug' )['enable_cleanup'] ) ) {
			return;
		}

		$cleanup_age_days = isset( $settings_instance->get_settings( 'debug' )['cleanup_days'] ) ? floatval( $settings_instance->get_settings( 'debug' )['cleanup_days'] ) : 7.0;
		$delete_timestamp = time() - ( intval ( DAY_IN_SECONDS * $cleanup_age_days ) );
		
		$this->temporary_files_cleanup( $delete_timestamp );
	}

	/**
	 * Temporary files cleanup from paths
	 * 
	 * @param  int    $delete_timestamp timestamp of the date/time before which to clean up files
	 * @return array  Output message
	 */
	public function temporary_files_cleanup( int $delete_timestamp = 0 ): array {
		$file_system_instance = WPO_WCPDF()->get_instance( 'file_system' );
		
		$delete_before = ! empty( $delete_timestamp )
			? intval( $delete_timestamp )
			: time();
		
		$paths_to_cleanup = apply_filters( 'wpo_wcpdf_cleanup_tmp_paths', array(
			$this->get_tmp_path( 'attachments' ),
			$this->get_tmp_path( 'dompdf' ),
		) );
		
		$excluded_files = apply_filters( 'wpo_wcpdf_cleanup_excluded_files', array(
			'index.php',
			'.htaccess',
			'log.htm',
		) );
		
		apply_filters_deprecated( 'wpo_wcpdf_cleanup_folders_level', array( 3 ), '3.9.1', '', 'This filter is no longer necessary.' );
		
		$files       = array();
		$directories = array();
		$success     = 0;
		$error       = 0;
		$output      = array();

		// Gather all files from the paths
		while ( ! empty( $paths_to_cleanup ) ) {
			$path = array_pop( $paths_to_cleanup );

			if ( $file_system_instance->is_dir( $path ) ) {
				$listed_files = $file_system_instance->dirlist( $path );

				if ( $listed_files ) {
					foreach ( $listed_files as $fileinfo ) {
						$name      = is_array( $fileinfo ) ? $fileinfo['name'] : $fileinfo;
						$file_path = trailingslashit( $path ) . $name;
						$basename  = wp_basename( $file_path );

						if ( in_array( $basename, $excluded_files, true ) ) {
							continue;
						}

						// Include only the attachment directories created by this plugin, without following symlinks.
						if ( preg_match( '/^document-[a-f0-9]{64}$/D', $basename ) && ! is_link( $file_path ) && $file_system_instance->is_dir( $file_path ) ) {
							$paths_to_cleanup[]         = $file_path;
							$directories[ $file_path ] = $file_system_instance->mtime( $file_path );
						}

						if ( $file_system_instance->exists( $file_path ) && ! $file_system_instance->is_dir( $file_path ) ) {
							$files[] = $file_path;
						}
					}
				}
			}
		}

		// Process and delete files
		foreach ( $files as $file ) {
			$file_timestamp = $file_system_instance->mtime( $file );

			// Delete file if it's older than the specified timestamp
			if ( $file_timestamp < $delete_before ) {
				if ( $file_system_instance->delete( $file ) ) {
					$success++;
				} else {
					$error++;
				}
			}
		}

		foreach ( $directories as $directory => $modified ) {
			if ( $modified && $modified < $delete_before ) {
				$contents = $file_system_instance->dirlist( $directory );
				if ( false === $contents ) {
					continue;
				}

				$contents = array_filter( $contents, static function( $entry ) {
					$name = is_array( $entry ) ? $entry['name'] : $entry;
					return ! in_array( $name, array( '.', '..' ), true );
				} );

				if ( ! empty( $contents ) ) {
					continue;
				}

				// Non-recursive removal preserves any files created by a concurrent request.
				$file_system_instance->rmdir( $directory );
			}
		}

		if ( empty( $files ) ) {
			$output['success'] = esc_html__( 'Nothing to delete!', 'woocommerce-pdf-invoices-packing-slips' );
			return $output;
		}

		if ( $error > 0 ) {
			$message_error = sprintf(
				/* translators: %1$d is the number of files that couldn't be deleted, %2$d is the number of successfully deleted files */
				_n(
					'Unable to delete %1$d file! (deleted %2$d)',
					'Unable to delete %1$d files! (deleted %2$d)',
					$error,
					'woocommerce-pdf-invoices-packing-slips'
				),
				$error,
				$success
			);
			$output['error'] = $message_error;
		} else {
			$message_success = sprintf(
				/* translators: %d is the number of files successfully deleted */
				_n(
					'Successfully deleted %d file!',
					'Successfully deleted %d files!',
					$success,
					'woocommerce-pdf-invoices-packing-slips'
				),
				$success
			);
			$output['success'] = $message_success;
		}

		return $output;
	}

	/**
	 * Remove all invoice data when requested
	 * 
	 * @param array $meta_to_remove Array of meta keys to remove from the order when requested
	 * @return array Modified array of meta keys to remove with WCPDF private meta keys added if applicable
	 */
	public function remove_order_personal_data_meta( array $meta_to_remove ): array {
		if ( ! apply_filters( 'wpo_wcpdf_remove_order_personal_data', true ) ) {
			return $meta_to_remove;
		}
		
		$wcpdf_private_meta = array(
			'_wcpdf_invoice_number'         => 'numeric_id',
			'_wcpdf_invoice_number_data'    => 'array',
			'_wcpdf_invoice_date'           => 'timestamp',
			'_wcpdf_invoice_date_formatted' => 'date',
		);
		
		return $meta_to_remove + $wcpdf_private_meta;
	}

	/**
	 * Remove references to order in number store tables when removing WC data
	 *
	 * @param \WC_Abstract_Order $order
	 * @return void
	 */
	public function remove_order_personal_data( \WC_Abstract_Order $order ): void {
		if ( ! apply_filters( 'wpo_wcpdf_remove_order_personal_data', true ) ) {
			return;
		}
		
		global $wpdb;

		// Remove order ID from number stores
		$number_stores = apply_filters( 'wpo_wcpdf_privacy_number_stores', array( 'invoice_number' ) );

		foreach ( $number_stores as $store_name ) {
			$order_id   = $order->get_id();
			$table_name = apply_filters( 'wpo_wcpdf_number_store_table_name', "{$wpdb->prefix}wcpdf_{$store_name}", $store_name, 'auto_increment' ); // i.e. wp_wcpdf_invoice_number

			$query = wpo_wcpdf_prepare_identifier_query(
				"UPDATE %i SET order_id = 0 WHERE order_id = %d",
				array( $table_name ),
				array( $order_id )
			);

			$wpdb->query( $query ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		}
	}

	/**
	 * Export all invoice data when requested
	 * 
	 * @param array $meta_to_export Array of meta keys to export from the order when requested
	 * @return array Modified array of meta keys to export with WCPDF private meta keys
	 */
	public function export_order_personal_data_meta( array $meta_to_export ): array {
		$private_address_meta = array(
			// _wcpdf_invoice_number_data & _wcpdf_invoice_date are duplicates of the below and therefore not included
			'_wcpdf_invoice_number'         => esc_html__( 'Invoice Number', 'woocommerce-pdf-invoices-packing-slips' ),
			'_wcpdf_invoice_date_formatted' => esc_html__( 'Invoice Date', 'woocommerce-pdf-invoices-packing-slips' ),
		);
		return $meta_to_export + $private_address_meta;
	}

	/**
	 * Log document creation to order notes
	 *
	 * @param OrderDocument $document
	 * @param string $trigger
	 * @return void
	 */
	public function log_document_creation_to_order_notes( OrderDocument $document, string $trigger ): void {
		if ( empty( $document ) || empty( $trigger ) || ! isset( WPO_WCPDF()->get_instance( 'settings' )->get_settings( 'debug' )['log_to_order_notes'] ) ) {
			return;
		}

		$triggers = $this->get_document_triggers();

		if ( ! array_key_exists( $trigger, $triggers ) ) {
			return;
		}

		$user_note       = '';
		$manual_triggers = $this->get_document_triggers( 'manual' );

		// Add user information if the trigger is manual.
		if ( array_key_exists( $trigger, $manual_triggers ) ) {
			$user = wp_get_current_user();

			if ( ! empty( $user->user_login ) ) {
				$user_note = sprintf(
					' (%s: %s)',
					__( 'User', 'woocommerce-pdf-invoices-packing-slips' ),
					esc_html( $user->user_login )
				);
			}
		}

		$note = sprintf(
			/* translators: 1. document title, 2. creation trigger */
			__( 'PDF %1$s created via %2$s.', 'woocommerce-pdf-invoices-packing-slips' ),
			$document->get_title(),
			$triggers[ $trigger ]
		);

		$this->log_to_order_notes( $note . $user_note, $document );
	}

	/**
	 * Log document deletion to order notes.
	 *
	 * @param OrderDocument $document
	 * @return void
	 */
	public function log_document_deletion_to_order_notes( OrderDocument $document ): void {
		if ( ! empty( WPO_WCPDF()->get_instance( 'settings' )->get_settings( 'debug' )['log_to_order_notes'] ) ) {
			$user_note = '';
			$user      = wp_get_current_user();

			if ( ! empty( $user->user_login ) ) {
				$user_note = sprintf(
					' (%s: %s)',
					__( 'User', 'woocommerce-pdf-invoices-packing-slips' ),
					esc_html( $user->user_login )
				);
			}

			$note = sprintf(
				/* translators: document title  */
				__( 'PDF %s deleted.', 'woocommerce-pdf-invoices-packing-slips' ),
				$document->get_title()
			);

			$this->log_to_order_notes( $note . $user_note, $document );
		}
	}

	/**
	 * Log document printed to order notes
	 *
	 * @param OrderDocument $document
	 * @param string $trigger
	 * @return void
	 */
	public function log_document_printed_to_order_notes( OrderDocument $document, string $trigger ): void {
		$triggers = array_merge(
			[ 'manually' => __( 'manually', 'woocommerce-pdf-invoices-packing-slips' ) ],
			$this->get_document_triggers()
		);

		if ( ! empty( $document ) && isset( WPO_WCPDF()->get_instance( 'settings' )->get_settings( 'debug' )['log_to_order_notes'] ) && ! empty( $trigger ) && array_key_exists( $trigger, $triggers ) ) {
			/* translators: 1. document title, 2. creation trigger */
			$message = __( '%1$s document marked as printed via %2$s.', 'woocommerce-pdf-invoices-packing-slips' );
			$note    = sprintf( $message, $document->get_title(), $triggers[$trigger] );
			$this->log_to_order_notes( $note, $document );
		}
	}

	/**
	 * Log document unmark printed to order notes
	 *
	 * @param object $document
	 * @return void
	 */
	public function log_unmark_document_printed_to_order_notes( OrderDocument $document ): void {
		if ( ! empty( $document ) && isset( WPO_WCPDF()->get_instance( 'settings' )->get_settings( 'debug' )['log_to_order_notes'] ) ) {
			/* translators: 1. document title, 2. creation trigger */
			$message = __( '%1$s document unmark printed.', 'woocommerce-pdf-invoices-packing-slips' );
			$note    = sprintf( $message, $document->get_title() );
			$this->log_to_order_notes( $note, $document );
		}
	}

	/**
	 * Logs to the order notes
	 *
	 * @param string $note
	 * @param OrderDocument $document
	 * @return void
	 */
	public function log_to_order_notes( string $note, OrderDocument $document ): void {
		if ( property_exists( $document, 'order_ids' ) && ! empty( $document->order_ids ) ) { // bulk document
			$order_ids = $document->order_ids;
		} else {
			$order_ids = [ $document->order->get_id() ];
		}

		foreach ( $order_ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( empty( $order ) ) {
				continue;
			}
			if ( is_callable( array( $order, 'add_order_note' ) ) ) { // order
				$order->add_order_note( wp_strip_all_tags( $note ) );
			} elseif ( $document->is_refund( $order ) ) {            // refund order
				$parent_order = $document->get_refund_parent( $order );
				if ( ! empty( $parent_order ) && is_callable( array( $parent_order, 'add_order_note' ) ) ) {
					$parent_order->add_order_note( wp_strip_all_tags( $note ) );
				}
			}
		}
	}

	/**
	 * Logs to the order meta
	 *
	 * @param OrderDocument $document
	 * @param string        $trigger
	 * @param bool          $force
	 * @param array|null    $request
	 * @return void
	 */
	public function log_document_creation_trigger_to_order_meta( OrderDocument $document, string $trigger, bool $force = false, ?array $request = null ): void {
		if ( $trigger == 'bulk' && property_exists( $document, 'order_ids' ) && ! empty( $document->order_ids ) ) { // bulk document
			$order_ids = $document->order_ids;
		} elseif ( ! is_null( $document->order ) && is_callable( array( $document->order, 'get_id' ) ) ) {
			$order_ids = array( $document->order->get_id() );
		} elseif ( isset( $request['order_id'] ) ) {
			$order_ids = array( absint( $request['order_id'] ) );
		} else {
			$order_ids = array();
		}

		if ( ! empty( $order_ids ) ) {
			foreach ( $order_ids as $order_id ) {
				$order = wc_get_order( $order_id );
				if ( ! empty( $order ) ) {
					if ( is_callable( [ $document, 'get_type' ] ) && $document->get_type() == 'credit-note' && is_callable( [ $order, 'get_parent_id' ] ) ) {
						$order = wc_get_order( $order->get_parent_id() );
					}

					if ( empty( $order ) ) {
						continue;
					}

					$status = $order->get_meta( "_wcpdf_{$document->slug}_creation_trigger" );

					if ( true == $force || empty( $status ) ) {
						$order->update_meta_data( "_wcpdf_{$document->slug}_creation_trigger", $trigger );
						$order->save_meta_data();
					}
				}
			}
		}
	}

	/**
	 * Get the document triggers
	 *
	 * @param string $trigger_type The trigger type: 'manual', 'automatic', or 'all'. Defaults to 'all'.
	 * @return array
	 */
	public function get_document_triggers( string $trigger_type = 'all' ): array {
		$manual_triggers = apply_filters( 'wpo_wcpdf_manual_document_triggers', array(
			'single'        => __( 'single order action', 'woocommerce-pdf-invoices-packing-slips' ),
			'bulk'          => __( 'bulk order action', 'woocommerce-pdf-invoices-packing-slips' ),
			'my_account'    => __( 'my account', 'woocommerce-pdf-invoices-packing-slips' ),
			'document_data' => __( 'order document data (number and/or date set manually)', 'woocommerce-pdf-invoices-packing-slips' ),
		) );

		$automatic_triggers = apply_filters( 'wpo_wcpdf_automatic_document_triggers', array(
			'email_attachment' => __( 'email attachment', 'woocommerce-pdf-invoices-packing-slips' ),
		) );

		switch ( $trigger_type ) {
			case 'manual':
				$triggers = $manual_triggers;
				break;
			case 'automatic':
				$triggers = $automatic_triggers;
				break;
			case 'all':
			default:
				$triggers = array_merge( $manual_triggers, $automatic_triggers );
				break;
		}

		return (array) apply_filters(
			'wpo_wcpdf_document_triggers',
			$triggers,
			$trigger_type
		);
	}

	/**
	 * Mark document printed
	 *
	 * @param OrderDocument|BulkDocument $document
	 * @param string $trigger
	 * @return void
	 */
	public function mark_document_printed( OrderDocument|BulkDocument $document, string $trigger ): void {
		if ( $document instanceof BulkDocument ) {
			return;
		}

		$triggers = isset( $document->latest_settings['mark_printed'] ) && is_array( $document->latest_settings['mark_printed'] ) ? $document->latest_settings['mark_printed'] : [];
		if ( ! empty( $document ) && ! $this->is_document_printed( $document ) ) {
			if ( ! empty( $document->order ) && ! empty( $trigger ) && in_array( $trigger, $triggers, true ) && apply_filters( 'wpo_wcpdf_allow_mark_document_printed', true, $document, $trigger ) ) {
				$order = $document->order;
				if ( 'shop_order' === $order->get_type() ) {
					$data = [
						'date'    => time(),
						'trigger' => $trigger,
					];

					$order->update_meta_data( "_wcpdf_{$document->slug}_printed", $data );
					$order->save_meta_data();
					$this->log_document_printed_to_order_notes( $document, $trigger );
				}
			}
		}
	}

	/**
	 * Unmark document printed
	 *
	 * @param OrderDocument $document
	 * @return void
	 */
	public function unmark_document_printed( OrderDocument $document ): void {
		if ( ! empty( $document ) && $this->is_document_printed( $document ) ) {
			if ( ! empty( $document->order ) && apply_filters( 'wpo_wcpdf_allow_unmark_document_printed', true, $document ) ) {
				$order    = $document->order;
				$meta_key = "_wcpdf_{$document->slug}_printed";
				if ( 'shop_order' === $order->get_type() && ! empty( $order->get_meta( $meta_key ) ) ) {
					$order->delete_meta_data( $meta_key );
					$order->save_meta_data();
					$this->log_unmark_document_printed_to_order_notes( $document );
				}
			}
		}
	}

	/**
	 * AJAX request for mark/unmark document printed
	 *
	 * @return void
	 */
	public function document_printed_ajax(): void {
		check_ajax_referer( 'printed_wpo_wcpdf', 'security' );

		$data  = stripslashes_deep( $_REQUEST );
		$error = 0;

		if ( ! empty( $data['action'] ) && $data['action'] == "printed_wpo_wcpdf" && ! empty( $data['event'] ) && ! empty( $data['document_type'] ) && ! empty( $data['order_id'] ) && ! empty( $data['trigger'] ) ) {
			$document        = wcpdf_get_document( esc_attr( $data['document_type'] ), esc_attr( $data['order_id'] ) );
			$full_permission = Admin::user_can_manage_document( esc_attr( $data['document_type'] ) );

			if ( ! empty( $document ) && ! empty( $document->order ) && $full_permission ) {
				$order = $document->order;
				
				switch ( esc_attr( $data['event'] ) ) {
					case 'mark':
						$this->mark_document_printed( $document, esc_attr( $data['trigger'] ) );
						break;
					case 'unmark':
						$this->unmark_document_printed( $document );
						break;
				}

				if ( is_callable( [ $order, 'get_edit_order_url' ] ) ) {
					wp_safe_redirect( $order->get_edit_order_url() );
				} else {
					wp_safe_redirect( admin_url( 'post.php?action=edit&post=' . esc_attr( $data['order_id'] ) ) );
				}
			} else {
				$error++;
			}
		} else {
			$error++;
		}

		if ( $error > 0 ) {
			wp_die(
				sprintf(
					/* translators: 1. document type, 2. mark/unmark */
					esc_html__( 'Document of type %1$s for the selected order could not be marked as printed.', 'woocommerce-pdf-invoices-packing-slips' ),
					esc_attr( $data['document_type'] )
				)
			);
		}
	}

	/**
	 * Check if a document is printed
	 *
	 * @param OrderDocument $document
	 * @return bool
	 */
	public function is_document_printed( OrderDocument $document ): bool {
		$is_printed = false;

		if ( ! empty( $document ) && ! empty( $document->order ) ) {
			$order = $document->order;
			if ( 'shop_order' === $order->get_type() && ! empty( $order->get_meta( "_wcpdf_{$document->slug}_printed" ) ) ) {
				$is_printed = true;
			}
		}

		return $is_printed;
	}

	/**
	 * Check if a document can be manually marked as printed
	 *
	 * @param OrderDocument|BulkDocument $document
	 * @return bool
	 */
	public function document_can_be_manually_marked_printed( OrderDocument|BulkDocument $document ): bool {
		$can_be_manually_marked_printed = false;

		if ( empty( $document ) || ( property_exists( $document, 'is_bulk' ) && $document->is_bulk ) ) {
			return $can_be_manually_marked_printed;
		}

		$document->save_settings();

		$can_be_manually_marked_printed = false;
		$document_exists                = is_callable( array( $document, 'exists' ) ) ? $document->exists() : false;
		$document_printed               = $document_exists && is_callable( array( $document, 'printed' ) ) ? $document->printed() : false;
		$triggers                       = isset( $document->latest_settings['mark_printed'] ) && is_array( $document->latest_settings['mark_printed'] ) ? $document->latest_settings['mark_printed'] : [];
		$manually_print_enabled         = in_array( 'manually', $triggers, true ) ? true : false;

		if ( $document_exists && ! $document_printed && $manually_print_enabled ) {
			$can_be_manually_marked_printed = true;
		}

		return (bool) apply_filters(
			'wpo_wcpdf_document_can_be_manually_marked_printed',
			$can_be_manually_marked_printed,
			$document
		);
	}

	/**
	 * Get document printed data
	 *
	 * @param OrderDocument $document
	 * @return array
	 */
	public function get_document_printed_data( OrderDocument $document ): array {
		$data = [];

		if ( ! empty( $document ) && $this->is_document_printed( $document ) && ! empty( $document->order ) ) {
			$order = $document->order;
			if ( 'shop_order' === $order->get_type() ) {
				$printed_data = $order->get_meta( "_wcpdf_{$document->slug}_printed", true );
				
				$data = $printed_data
					? $printed_data
					: $data;
			}
		}

		return (array) apply_filters(
			'wpo_wcpdf_document_printed_data',
			$data,
			$document
		);
	}

	/**
	 * Maybe enable error display for users who can manage the plugin settings.
	 *
	 * @param bool $bypass_setting Whether to enable debug even when the debug setting is disabled.
	 * @return void
	 */
	public function maybe_enable_debug( bool $bypass_setting = false ): void {
		$settings_instance = WPO_WCPDF()->get_instance( 'settings' );

		if ( ! $settings_instance->user_can_manage_settings() ) {
			return;
		}

		$debug_settings = get_option( 'wpo_wcpdf_settings_debug', array() );

		if ( ! $bypass_setting && empty( $debug_settings['enable_debug'] ) ) {
			return;
		}

		error_reporting( E_ALL );       // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, PluginCheck.CodeAnalysis.PHPErrorReporting.DirectErrorReportingCall
		ini_set( 'display_errors', 1 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, PluginCheck.CodeAnalysis.PHPErrorReporting.DirectErrorReportingCall, PluginCheck.CodeAnalysis.PHPErrorReporting.IniDirectiveDisplay_errors
	}

	/**
	 * Add custom document saved webhook topic hooks.
	 *
	 * @param array $topic_hooks
	 * @param \WC_Webhook $wc_webhook
	 * @return array
	 */
	public function wc_webhook_topic_hooks( array $topic_hooks, \WC_Webhook $wc_webhook ): array {
		$documents = WPO_WCPDF()->get_instance( 'documents' )->get_documents();
		foreach ( $documents as $document ) {
			$topic_hooks["order.{$document->type}-saved"] = array(
				"wpo_wcpdf_webhook_order_{$document->slug}_saved",
			);
		}
		return $topic_hooks;
	}

	/**
	 * Adds custom webhook topic events.
	 *
	 * @param array $topic_events
	 * @return array
	 */
	public function wc_webhook_topic_events( array $topic_events = array() ): array {
		$documents = WPO_WCPDF()->get_instance( 'documents' )->get_documents();

		foreach ( $documents as $document ) {
			$topic_events[] = "{$document->type}-saved";
		}

		return $topic_events;
	}

	/**
	 * Adds custom webhook topics for each document type.
	 *
	 * @param array $topics
	 * @return array
	 */
	public function wc_webhook_topics( array $topics ): array {
		$documents = WPO_WCPDF()->get_instance( 'documents' )->get_documents();
		foreach ( $documents as $document ) {
			/* translators: document title */
			$topics["order.{$document->type}-saved"] = esc_html( sprintf( __( 'Order %s Saved', 'woocommerce-pdf-invoices-packing-slips' ), $document->get_title() ) );
		}
		return $topics;
	}

	/**
	 * Add invoice number to the order report response.
	 *
	 * @param \WP_REST_Response $response The REST API response object.
	 * @return \WP_REST_Response Modified REST API response object with invoice number included.
	 */
	public function add_invoice_number_to_order_report( \WP_REST_Response $response ): \WP_REST_Response {
		if ( is_array( $response->data ) && isset( $response->data['order_id'] ) ) {
			$order = wc_get_order( absint( $response->data['order_id'] ) );
			if ( ! empty( $order ) ) {
				$response->data['invoice_number'] = (string) $order->get_meta( '_wcpdf_invoice_number', true );
			}
		}

		return $response;
	}

	/**
	 * Add invoice number header to the order export columns.
	 *
	 * @param array $export_columns The existing export columns.
	 * @return array Modified export columns with invoice number header included.
	 */
	public function add_invoice_number_header_to_order_export( array $export_columns ): array {
		$export_columns['invoice_number'] = __( 'Invoice Number', 'woocommerce-pdf-invoices-packing-slips' );

		return $export_columns;
	}

	/**
	 * Add invoice number value to the order export data.
	 *
	 * @param array $export_item The existing export item data.
	 * @param array $item The original item data containing the order information.
	 * @return array Modified export item data with invoice number included.
	 */
	public function add_invoice_number_value_to_order_export( array $export_item, array $item ): array {
		if ( ! empty( $item['invoice_number'] ) ) {
			$export_item['invoice_number'] = $item['invoice_number'];
		}

		return $export_item;
	}

	/**
	 * Trigger custom webhook when a document is saved.
	 *
	 * @param OrderDocument $document
	 * @param \WC_Abstract_Order $order
	 * @return void
	 */
	public function wc_webhook_trigger( OrderDocument $document, \WC_Abstract_Order $order ): void {
		$this->reload_wpo_custom_webhooks();
		do_action( "wpo_wcpdf_webhook_order_{$document->slug}_saved", $order->get_id() );
	}

	/**
	 * Reloads WooCommerce PDF Invoices webhooks to ensure custom hooks are processed.
	 *
	 * This function introduced to resolve an issue where WooCommerce
	 * webhooks were not enqueuing our plugin's custom hooks.
	 * The root cause is that the `wc_webhook_topic_hooks()` function, responsible
	 * for modifying hooks, is not executed in time. The `add_filter()` call that
	 * registers `wc_webhook_topic_hooks()` is executed after `apply_filters()`,
	 * preventing the `wpo_wcpdf_webhook_order_{$document->slug}_saved` action hook
	 * from being included in the list of webhook topics.
	 *
	 * https://github.com/wpovernight/woocommerce-pdf-invoices-packing-slips/issues/1083
	 *
	 * @return void
	 */
	private function reload_wpo_custom_webhooks(): void {
		if (
			! apply_filters( 'wpo_wcpdf_reload_wpo_custom_webhooks', true ) ||
			! class_exists( 'WC_Data_Store' ) ||
			! class_exists( 'WC_Webhook' )
		) {
			return;
		}

		$wpo_topic_hooks = $this->wc_webhook_topic_events();
		$data_store      = \WC_Data_Store::load( 'webhook' );
		$webhooks        = $data_store->get_webhooks_ids( 'active' );

		if ( empty( $webhooks ) ) {
			return;
		}

		foreach ( $webhooks as $webhook_id ) {
			$webhook = new \WC_Webhook( $webhook_id );

			if ( $webhook->get_pending_delivery() ) {
				continue;
			}

			$webhook_topic = $webhook->get_topic();

			if ( empty( $webhook_topic ) || ! is_string( $webhook_topic ) ) {
				continue;
			}

			$topic = str_replace( 'order.', '', $webhook_topic );

			if ( in_array( $topic, $wpo_topic_hooks, true ) ) {
				$webhook->enqueue();
			}
		}
	}

	/**
	 * Display due date table row in the order data section for legacy templates.
	 *
	 * @param null|string $document_type
	 * @param null|\WC_Abstract_Order $order
	 * @param null|OrderDocument $document Document passed by the template; templates that only pass two args get a new instance.
	 *
	 * @return void
	 */
	public function display_due_date_table_row( ?string $document_type = null, ?\WC_Abstract_Order $order = null, ?OrderDocument $document = null ): void {
		if ( empty( $order ) || empty( $document_type ) ) {
			return;
		}

		$current_template_path = explode( '/', WPO_WCPDF()->get_instance( 'settings' )->get_template_path() );
		$current_template      = end( $current_template_path );
		$premium_templates     = array( 'Simple Premium', 'Modern', 'Business' );

		// Return if the Simple template is selected. Due date is displayed through template.
		if ( 'Simple' === $current_template ) {
			return;
		}

		// Return if the Updated Premium Template is selected. Due date is displayed through template.
		if (
			function_exists( 'WPO_WCPDF_Templates' ) &&
			version_compare( WPO_WCPDF_Templates()->version, '2.21.9', '>' ) &&
			in_array( $current_template, $premium_templates, true )
		) {
			return;
		}

		$document = $document ?? wcpdf_get_document( $document_type, $order );

		if ( ! $document ) {
			return;
		}

		$due_date_timestamp = is_callable( array( $document, 'get_due_date' ) )
			? $document->get_due_date()
			: 0;

		if ( 0 >= $due_date_timestamp ) {
			return;
		}

		$due_date_datetime = new \WC_DateTime( "@{$due_date_timestamp}" );
		$due_date_datetime->setTimezone( wp_timezone() );

		$due_date = apply_filters_deprecated(
			'wpo_wcpdf_due_date_display',
			array(
				$due_date_datetime->date_i18n( wcpdf_date_format( $document, 'due_date' ) ),
				$due_date_timestamp,
				$document_type,
				$document
			),
			'3.9.0',
			'wpo_wcpdf_document_due_date'
		);

		$due_date_title = is_callable( array( $document, 'get_due_date_title' ) )
			? $document->get_due_date_title()
			: __( 'Due Date:', 'woocommerce-pdf-invoices-packing-slips' );

		if ( ! empty( $due_date ) ) {
			echo '<tr class="due-date">
				<th>', esc_html( $due_date_title ), '</th>
				<td>', esc_html( $due_date ), '</td>
			</tr>';
		}
	}

	/**
	 * Display checkout field table row in the order data section.
	 *
	 * Business identifiers are rendered below the billing address instead.
	 *
	 * @param null|string $document_type
	 * @param null|\WC_Abstract_Order $order
	 * @param null|OrderDocument $document Document passed by the template; templates that only pass two args get a new instance.
	 *
	 * @return void
	 */
	public function display_checkout_field_table_row( ?string $document_type = null, ?\WC_Abstract_Order $order = null, ?OrderDocument $document = null ): void {
		$document = $this->get_checkout_field_document( $document_type, $order, $document, false );

		if ( ! $document ) {
			return;
		}

		echo '<tr class="checkout-field">
			<th>', esc_html( $document->get_checkout_field_title() ), '</th>
			<td>', esc_html( $document->get_checkout_field_value() ), '</td>
		</tr>';
	}

	/**
	 * Display a checkout business identifier below the billing address.
	 *
	 * @param null|string             $document_type Document type.
	 * @param null|\WC_Abstract_Order $order         Order object.
	 * @param null|OrderDocument      $document      Document passed by the template; templates that only pass two args get a new instance.
	 *
	 * @return void
	 */
	public function display_checkout_field_billing_address(
		?string $document_type = null,
		?\WC_Abstract_Order $order = null,
		?OrderDocument $document = null
	): void {
		$document = $this->get_checkout_field_document( $document_type, $order, $document, true );

		if ( ! $document ) {
			return;
		}

		echo '<div class="checkout-field">',
			esc_html( $document->get_checkout_field_title() ), ' ',
			esc_html( $document->get_checkout_field_value() ),
		'</div>';
	}

	/**
	 * Resolve the document for checkout field display at a given placement.
	 *
	 * @param null|string             $document_type         Document type.
	 * @param null|\WC_Abstract_Order $order                 Order object.
	 * @param null|OrderDocument      $document              Document passed by the template, if any.
	 * @param bool                    $below_billing_address Whether the caller renders below the billing address.
	 *
	 * @return OrderDocument|null Document when the checkout field should be shown at this placement, null otherwise.
	 */
	private function get_checkout_field_document(
		?string $document_type,
		?\WC_Abstract_Order $order,
		?OrderDocument $document,
		bool $below_billing_address
	): ?OrderDocument {
		if ( empty( $order ) || empty( $document_type ) ) {
			return null;
		}

		$document = $document ?? wcpdf_get_document( $document_type, $order );

		if (
			! $document ||
			! is_callable( array( $document, 'show_checkout_field' ) ) ||
			! $document->show_checkout_field()
		) {
			return null;
		}

		$is_business_identifier = in_array(
			$document->get_checkout_field_type(),
			array( CheckoutField::TYPE_VAT_NUMBER, CheckoutField::TYPE_REGISTRATION_NUMBER ),
			true
		);

		return $is_business_identifier === $below_billing_address ? $document : null;
	}

	/**
	 * Wrapper for woocommerce_email_customer_address_section hook.
	 * Since different parameters sent to this hook, we use a wrapper for it.
	 * Parameters are untyped and have defaults because third parties may fire this hook
	 * with fewer or unexpected arguments.
	 *
	 * @param mixed|string             $type
	 * @param mixed|\WC_Abstract_Order $order
	 * @param mixed|bool               $sent_to_admin
	 * @param mixed|bool               $plain_text
	 * @return void
	 */
	public function add_document_link_to_address_section( $type = '', $order = null, $sent_to_admin = false, $plain_text = false ): void {
		// Since this hook doesn’t pass the $email object, we pass null (or create a dummy if needed).
		$this->add_document_link_to_email( $order, $sent_to_admin, $plain_text, null );
	}

	/**
	 * Add document download link to the email.
	 * Parameters are untyped because third parties may fire these hooks with unexpected values,
	 * and any failure is logged instead of aborting the email.
	 *
	 * @param mixed|\WC_Abstract_Order $order
	 * @param mixed|bool               $sent_to_admin
	 * @param mixed|bool               $plain_text
	 * @param mixed|\WC_Email          $email Some third-parties might send different values or omit this argument.
	 * @return void
	 */
	public function add_document_link_to_email( $order, $sent_to_admin, $plain_text, $email = null ): void {
		if ( ! $order instanceof \WC_Abstract_Order ) {
			return;
		}

		$sent_to_admin = (bool) $sent_to_admin;
		$plain_text    = (bool) $plain_text;

		try {
			$endpoint_instance = WPO_WCPDF()->get_instance( 'endpoint' );

			// Check if document access type is 'full'.
			$is_full_access_type = 'full' === $endpoint_instance->get_document_link_access_type();

			// Early exit if the requirements are not met
			if ( ! apply_filters( 'wpo_wcpdf_add_document_link_to_email_requirements_met', $is_full_access_type, $order, $sent_to_admin, $plain_text, $email ) ) {
				return;
			}

			$allowed_document_types = apply_filters( 'wpo_wcpdf_add_document_link_to_email_allowed_document_types', array( 'invoice' ), $order, $sent_to_admin, $plain_text, $email );
			$documents              = WPO_WCPDF()->get_instance( 'documents' )->get_documents();
		} catch ( \Throwable $e ) {
			wcpdf_log_error( sprintf( 'Document links could not be added to the email for order ID# %s: %s', $order->get_id(), $e->getMessage() ), 'critical', $e );
			return;
		}

		foreach ( $documents as $document ) {
			try {
				$document_settings = WPO_WCPDF()->get_instance( 'settings' )->get_document_settings( $document->get_type(), 'pdf' );
				$selected_emails   = $document_settings['include_email_link'] ?? array();
				$email_placement   = $document_settings['include_email_link_placement'] ?? '';

				// Skip if no email placement is set.
				if ( empty( $email_placement ) ) {
					continue;
				}

				$email_id   = ( $email instanceof \WC_Email ) ? $email->id : '';
				$is_allowed =
					in_array( $document->get_type(), $allowed_document_types, true ) &&
					in_array( $email_id, $selected_emails, true ) &&
					( 'woocommerce_email_' . $email_placement ) === current_filter();

				if ( ! apply_filters( 'wpo_wcpdf_add_document_link_to_email_is_allowed', $is_allowed, $order, $sent_to_admin, $plain_text, $email ) ) {
					continue;
				}

				$document = wcpdf_get_document( $document->get_type(), $order );

				if ( ! $document ) {
					continue;
				}

				if (
					! $document->exists() &&
					apply_filters( 'wpo_wcpdf_add_document_link_to_email_skip_missing_documents', false, $document, $order, $sent_to_admin, $plain_text, $email )
				) {
					continue;
				}

				$link_text = sprintf(
					/* translators: %s: Document type */
					__( 'View %s (PDF)', 'woocommerce-pdf-invoices-packing-slips' ),
					wp_kses_post( $document->get_type() )
				);
				$link_url  = $endpoint_instance->get_document_link( $order, $document->get_type(), array(), true );

				$document_link = sprintf(
					'<p><a id="%s" href="%s" target="_blank">%s</a></p>',
					esc_attr( 'wpo_wcpdf_' . $document->get_type() . '_document_link' ),
					esc_url( $link_url ),
					esc_html( $link_text )
				);

				echo wp_kses_post( apply_filters( 'wpo_wcpdf_add_document_download_link_to_email', $document_link, $document, $order, $sent_to_admin, $plain_text, $email ) );
			} catch ( \Throwable $e ) {
				$document_type = is_object( $document ) && is_callable( array( $document, 'get_type' ) ) ? $document->get_type() : 'unknown';
				wcpdf_log_error( sprintf( 'Document link (%s) could not be added to the email for order ID# %s: %s', $document_type, $order->get_id(), $e->getMessage() ), 'critical', $e );
				continue;
			}
		}
	}

	/**
	 * Apply ink-saving styles to supported templates when the feature is enabled.
	 *
	 * @param string        $css
	 * @param OrderDocument $document
	 * @return string
	 */
	public function apply_ink_saving_styles( string $css, OrderDocument $document ): string {
		$settings = WPO_WCPDF()->get_instance( 'settings' )?->get_settings( 'general' ) ?? array();

		$ink_saving_enabled = ! empty( $settings['template_ink_saving'] );
		$current_template   = $settings['template_path'] ?? '';

		$supported_templates = apply_filters(
			'wpo_ips_ink_saving_supported_templates',
			array( 'default/Simple' )
		);

		// Bail if feature is disabled or template not supported.
		if ( ! $ink_saving_enabled || ! in_array( $current_template, $supported_templates, true ) ) {
			return $css;
		}

		// Let templates provide their own ink-saving CSS.
		$ink_saving_css = apply_filters(
			'wpo_ips_ink_saving_css',
			'',
			$document,
			$current_template
		);

		if ( ! empty( trim( $ink_saving_css ) ) ) {
			$css .= "\n\n" . $ink_saving_css . "\n";
		}

		return $css;
	}

	/**
	 * Registers the WooCommerce email hooks used to output document links.
	 *
	 * @return void
	 */
	private function register_document_link_email_hooks(): void {
		$email_hooks = array_map(
			static fn( string $placement ): string => "woocommerce_email_{$placement}",
			array_keys( wpo_ips_get_document_link_email_placements() )
		);

		$email_hooks = array_unique(
			apply_filters( 'wpo_wcpdf_add_document_link_to_email_hooks', $email_hooks )
		);

		foreach ( $email_hooks as $email_hook ) {
			if ( 'woocommerce_email_customer_address_section' === $email_hook ) {
				add_action( $email_hook, array( $this, 'add_document_link_to_address_section' ), 10, 4 );
			} else {
				add_action( $email_hook, array( $this, 'add_document_link_to_email' ), 10, 4 );
			}
		}
	}
	
	/**
	 * Ensure a temporary directory exists and is writable.
	 *
	 * @param string $path Temporary directory path.
	 * @return bool True if the directory exists and is writable, false otherwise.
	 */
	private function ensure_tmp_dir_is_writable( string $path ): bool {
		$file_system_instance = WPO_WCPDF()->get_instance( 'file_system' );

		if ( empty( $path ) ) {
			return false;
		}

		if ( ! $file_system_instance->is_dir( $path ) ) {
			$created = $file_system_instance->mkdir( $path );

			if ( ! $created ) {
				$this->record_tmp_dir_error( $path, "Unable to create folder {$path}" );
				return false;
			}
		}

		if ( ! $file_system_instance->is_writable( $path ) ) {
			$this->record_tmp_dir_error( $path, "Temp folder {$path} not writable" );
			return false;
		}

		return true;
	}
	
	/**
	 * Record an error related to the temporary directory and log it.
	 * 
	 * @param string $path The path to the temporary directory that caused the error.
	 * @param string $message The error message to log.
	 * @return void
	 */
	private function record_tmp_dir_error( string $path, string $message ): void {
		update_option( 'wpo_wcpdf_no_dir_error', $path );
		wcpdf_log_error( $message, 'critical' );
	}

	/**
	 * Clear the temporary directory error.
	 *
	 * @return void
	 */
	private function clear_tmp_dir_error(): void {
		delete_option( 'wpo_wcpdf_no_dir_error' );
	}
	
	/**
	 * Clear cached temporary paths.
	 *
	 * @return void
	 */
	private function clear_tmp_path_caches(): void {
		$this->tmp_base_cache = array();
		$this->tmp_path_cache = array();
	}

	/**
	 * Apply template color styles to supported templates when a color is set.
	 *
	 * @param string       $css
	 * @param object|null  $document
	 * @return string
	 */
	public function apply_template_color_styles( string $css, ?object $document ): string {
		$settings = WPO_WCPDF()->settings?->get_settings( 'general' ) ?? array();

		$template_color   = $settings['template_color'] ?? '';
		$current_template = $settings['template_path'] ?? '';

		$supported_templates = apply_filters(
			'wpo_ips_template_color_supported_templates',
			array()
		);

		// Bail if template not supported.
		if ( ! in_array( $current_template, $supported_templates, true ) ) {
			return $css;
		}

		$defaults_map  = apply_filters( 'wpo_ips_template_color_defaults_map', array() );
		$default_color = $defaults_map[ $current_template ] ?? '';

		// Bail if no color set, or it matches the template's own default (not a user customization).
		if ( empty( $template_color ) || $template_color === $default_color ) {
			return $css;
		}

		$css = apply_filters(
			'wpo_ips_template_color_css',
			$css,
			$document,
			$current_template,
			$template_color
		);

		return $css;
	}

}

endif; // class_exists
