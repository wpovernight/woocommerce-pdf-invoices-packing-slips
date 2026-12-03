<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Filter order IDs for a document type, allowing plugins to modify the list of orders that are included in a document.
 *
 * @param array $order_ids
 * @param string $document_type
 * @return array
 */
function wcpdf_filter_order_ids( array $order_ids, string $document_type ): array {
	$order_ids = apply_filters( 'wpo_wcpdf_process_order_ids', $order_ids, $document_type );

	// Filter out trashed orders.
	foreach ( $order_ids as $key => $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! empty( $order ) && is_callable( array( $order, 'get_status' ) ) && 'trash' === $order->get_status() ) {
			unset( $order_ids[ $key ] );
		}
	}

	// Ensure duplicated order IDs do not incorrectly trigger a BulkDocument.
	return array_values( array_unique( $order_ids ) );
}

/**
 * Get the document object for an order
 *
 * @param string $document_type
 * @param mixed  $order
 * Passing an order object will return the document object for that order.
 * Passing an array of order ids will return a BulkDocument object.
 * Passing a single order ID within an array retrieves the document object for that order and refreshes the order object to ensure the data is up-to-date.
 * Passing null will return a document object without an order.
 *
 * @param bool   $init
 *
 * @return object|false
 */
function wcpdf_get_document( string $document_type, mixed $order, bool $init = false ): object|false {
	$documents_instance = WPO_WCPDF()->get_instance( 'documents' );

	// Only warn once per document type per request, the order list table loads a document for every row.
	static $logged = array();

	$filtered_document = static function( object|false $document, string $document_type, mixed $order, bool $init ) use ( &$logged ): object|false {
		$filtered = apply_filters(
			'wcpdf_get_document',
			$document,
			$document_type,
			$order,
			$init
		);

		if ( is_object( $filtered ) ) {
			return $filtered;
		}

		// An explicit false means a callback deliberately skipped the document, anything else
		// (usually a missing return statement) discards it, so warn instead of failing silently.
		if ( false !== $filtered && is_object( $document ) && ! isset( $logged[ $document_type ] ) ) {
			$logged[ $document_type ] = true;

			wcpdf_log_error(
				sprintf(
					/* translators: 1: document type, 2: filter name, 3: returned value type */
					__( 'The \'%1$s\' document was discarded because a callback hooked to the \'%2$s\' filter returned %3$s instead of the document object.', 'woocommerce-pdf-invoices-packing-slips' ),
					$document_type,
					'wcpdf_get_document',
					strtoupper( gettype( $filtered ) )
				),
				'warning'
			);
		}

		return false;
	};
	
	if ( ! empty( $order ) ) {
		if ( ! is_object( $order ) && ! is_array( $order ) && is_numeric( $order ) ) {
			$order = array( absint( $order ) ); // convert single order id to array.
		}
		if ( is_object( $order ) ) {
			// we filter order_ids for objects too:
			// an order object may need to be converted to several refunds for example.
			$order_ids          = array( $order->get_id() );
			$filtered_order_ids = wcpdf_filter_order_ids( $order_ids, $document_type );

			// check if something has changed.
			$order_id_diff = array_diff( $filtered_order_ids, $order_ids );
			if ( empty( $order_id_diff ) && count( $order_ids ) == count( $filtered_order_ids ) ) {
				// nothing changed, load document with Order object.
				do_action( 'wpo_wcpdf_process_template_order', $document_type, $order->get_id() );

				$document = $documents_instance->get_document( $document_type, $order );

				if ( ! $document || ! is_callable( array( $document, 'is_allowed' ) ) || ! $document->is_allowed() ) {
					return $filtered_document( false, $document_type, $order, $init );
				}

				if ( $init && ! $document->exists() ) {
					$document->init();
					$document->save();
				}
				return $filtered_document( $document, $document_type, $order, $init );
			} else {
				// order ids array changed, continue processing that array.
				$order_ids = $filtered_order_ids;
			}
		} elseif ( is_array( $order ) ) {
			$order_ids = wcpdf_filter_order_ids( $order, $document_type );
		} else {
			return $filtered_document( false, $document_type, $order, $init );
		}

		if ( empty( $order_ids ) ) {
			// No orders to export for this document type.
			return $filtered_document( false, $document_type, $order, $init );
		}

		// if we only have one order, it's simple.
		if ( count( $order_ids ) == 1 ) {
			$order_id = array_pop( $order_ids );
			$order    = wc_get_order( $order_id );

			do_action( 'wpo_wcpdf_process_template_order', $document_type, $order_id );

			$document = $documents_instance->get_document( $document_type, $order );

			if ( ! $document || ! $document->is_allowed() ) {
				return $filtered_document( false, $document_type, $order, $init );
			}

			if ( $init && ! $document->exists() ) {
				$document->init();
				$document->save();
			}
		// otherwise we use bulk class to wrap multiple documents in one.
		} else {
			$document = wcpdf_get_bulk_document( $document_type, $order_ids );
		}
	} else {
		// orderless document (used as wrapper for bulk, for example).
		$document = $documents_instance->get_document( $document_type, $order );
	}

	return $filtered_document( $document, $document_type, $order, $init );
}

/**
 * Get a bulk document object for multiple orders
 *
 * @param string $document_type
 * @param array $order_ids
 * @return \WPO\IPS\Documents\BulkDocument
 */
function wcpdf_get_bulk_document( string $document_type, array $order_ids ): \WPO\IPS\Documents\BulkDocument {
	return new \WPO\IPS\Documents\BulkDocument( $document_type, $order_ids );
}

/**
 * Get the available bulk actions for documents, which can be used in the admin order list or other places where bulk actions are needed.
 *
 * @return array
 */
function wcpdf_get_bulk_actions(): array {
	$actions   = array();
	$documents = WPO_WCPDF()->get_instance( 'documents' )->get_documents( 'enabled', 'any' );

	foreach ( $documents as $document ) {
		foreach ( $document->output_formats as $output_format ) {
			if ( 'xml' === $output_format && ! \wpo_ips_edi_is_available() ) {
				continue;
			}

			$slug = $document->get_type();

			if ( 'pdf' !== $output_format ) {
				$slug .= "_{$output_format}";
			}

			if ( $document->is_enabled( $output_format ) ) {
				$prefix           = strtoupper( $output_format ) . ' ';
				$actions[ $slug ] = $prefix . $document->get_title();
			}
		}
	}

	return (array) apply_filters(
		'wpo_wcpdf_bulk_actions',
		$actions
	);
}

/**
 * Load HTML into (pluggable) PDF library, DomPDF 1.0.2 by default
 * Use wpo_wcpdf_pdf_maker filter to change the PDF class (which can wrap another PDF library).
 *
 * @param string $html
 * @param array  $settings
 * @param object|null $document
 * @return \WPO\IPS\Makers\PDFMaker
 */
function wcpdf_get_pdf_maker( string $html, array $settings = array(), ?object $document = null ): \WPO\IPS\Makers\PDFMaker {
	$default_class = '\\WPO\\IPS\\Makers\\PDFMaker';

	if ( ! class_exists( $default_class ) ) {
		include_once( WPO_WCPDF()->plugin_path() . '/includes/Makers/PDFMaker.php' );
	}

	$class = apply_filters( 'wpo_wcpdf_pdf_maker', $default_class );

	if (
		! is_string( $class )    ||
		! class_exists( $class ) ||
		! is_a( $class, $default_class, true )
	) {
		$class = $default_class;
	}

	return new $class( $html, $settings, $document );
}

/**
 * Check if the default PDF maker is used for creating PDF
 *
 * @return bool whether the PDF maker is the default or not
 */
function wcpdf_pdf_maker_is_default(): bool {
	$default_pdf_maker = '\\WPO\\IPS\\Makers\\PDFMaker';

	return $default_pdf_maker == apply_filters( 'wpo_wcpdf_pdf_maker', $default_pdf_maker );
}

/**
 * Send PDF headers for inline viewing or file download.
 *
 * @param string      $filename PDF file name
 * @param string      $mode     Delivery mode ('inline' or 'download')
 * @param string|null $pdf      PDF string
 * @return void
 */
function wcpdf_pdf_headers( string $filename, string $mode = 'inline', ?string $pdf = null ): void {
	// Decide whether to display inline or prompt a download
	$disposition  = ( $mode === 'download' ) ? 'attachment' : 'inline';
	$content_type = ( $mode === 'download' ) ? 'application/octet-stream' : 'application/pdf';

	// PDF-specific headers
	header( "Content-Type: $content_type" );
	header( "Content-Disposition: $disposition; filename=\"" . rawurlencode( $filename ) . "\"" );
	header( 'Content-Transfer-Encoding: binary' );
	header( 'Accept-Ranges: bytes' );

	// Cache control headers
	header( 'Cache-Control: public, must-revalidate, max-age=0' );
	header( 'Pragma: public' );
	header( 'Expires: 0' );

	// Allows other developers or code to hook in
	do_action( 'wpo_wcpdf_headers', $filename, $mode, $pdf );
}

/**
 * Get the document file
 *
 * @param  \WPO\IPS\Documents\OrderDocument|\WPO\IPS\Documents\BulkDocument|\WPO\IPS\Documents\Summary $document
 * @param  string $output_format
 * @param  string $error_handling
 * @return string|false
 */
function wcpdf_get_document_file( \WPO\IPS\Documents\OrderDocument|\WPO\IPS\Documents\BulkDocument|\WPO\IPS\Documents\Summary $document, string $output_format = 'pdf', string $error_handling = 'exception' ): string|false {
	$default_output_format = 'pdf';

	if ( empty( $output_format ) ) {
		$output_format = $default_output_format;
	}

	if ( ! in_array( $output_format, $document->output_formats, true ) ) {
		$error_message = "Invalid output format: {$output_format}. Expected one of: " . implode( ', ', $document->output_formats );
		return wcpdf_error_handling( $error_message, $error_handling, true, 'critical' );
	}

	if ( is_callable( array( $document, 'is_enabled' ) ) && ! $document->is_enabled( $output_format ) ) {
		$error_message = "The {$output_format} output format is not enabled for this document: {$document->get_title()}.";
		return wcpdf_error_handling( $error_message, $error_handling, true, 'critical' );
	}

	$main_instance = WPO_WCPDF()->get_instance( 'main' );
	$tmp_path      = $main_instance->ensure_tmp_path( 'attachments' );

	if ( false === $tmp_path ) {
		$error_message = "Couldn't get the attachments temporary folder path.";
		return wcpdf_error_handling( $error_message, $error_handling, true, 'critical' );
	}

	/**
	 * Calls a dynamic attachment function based on the output format.
	 *
	 * @uses get_document_pdf_attachment()
	 * @uses get_document_xml_attachment()
	 */
	$function = "get_document_{$output_format}_attachment";

	if ( ! is_callable( array( $main_instance, $function ) ) ) {
		$error_message = "The {$function} method is not callable on " . get_class( $main_instance ) . ".";
		return wcpdf_error_handling( $error_message, $error_handling, true, 'critical' );
	}

	$file_path = apply_filters(
		'wpo_wcpdf_get_document_file',
		$main_instance->$function( $document, $tmp_path ),
		$document,
		$output_format
	);

	return is_string( $file_path )
		? $file_path
		: false;
}

/**
 * Get the document output format extension
 *
 * @param  string $output_format
 * @return string
 */
function wcpdf_get_document_output_format_extension( string $output_format ): string {
	$output_formats = array(
		'pdf' => '.pdf',
		'xml' => '.xml',
	);

	return isset( $output_formats[ $output_format ] ) ? $output_formats[ $output_format ] : $output_formats['pdf'];
}

/**
 * Wrapper for deprecated functions so we can apply some extra logic.
 *
 * @param string $function
 * @param string $version
 * @param string|null $replacement
 * @return void
 */
function wcpdf_deprecated_function( string $function, string $version, ?string $replacement = null ): void {
	if ( apply_filters( 'wcpdf_disable_deprecation_notices', false ) ) {
		return;
	}

	// if the deprecated function is called from one of our filters, $this should be $document.
	$filter               = current_filter();
	$global_wcpdf_filters = array( 'wp_ajax_generate_wpo_wcpdf' );

	if ( ! empty( $filter ) && ! empty( $replacement ) && ! in_array( $filter, $global_wcpdf_filters, true ) && false !== strpos( $filter, 'wpo_wcpdf' ) && false !== strpos( $replacement, '$this' ) ) {
		$replacement =  str_replace( '$this', '$document', $replacement );
		$replacement = "{$replacement} - check that the \$document parameter is included in your action or filter ($filter)!";
	}

	$is_ajax = function_exists( 'wp_doing_ajax' ) ? wp_doing_ajax() : defined( 'DOING_AJAX' ) && DOING_AJAX;

	if ( $is_ajax ) {
		do_action( 'deprecated_function_run', $function, $replacement, $version );
		$log_string  = "The {$function} function is deprecated since version {$version}.";
		$log_string .= $replacement ? " Replace with {$replacement}." : '';
		wcpdf_log_error( $log_string, 'warning' );
	} else {
		_deprecated_function( esc_html( $function ), esc_html( $version ), esc_html( $replacement ) );
	}
}

/**
 * Logs errors thrown by this plugin.
 * Uses the WooCommerce logger when available, otherwise falls back to PHP error_log().
 *
 * @param string           $message Error message to log.
 * @param string           $level   Log level: debug, info, notice, warning, error, critical, alert, emergency.
 * @param \Throwable|null  $e       (Optional) Exception or error object.
 * @param string           $source  Source of the log entry, defaults to 'wpo-wcpdf'.
 * @return void
 */
function wcpdf_log_error( string $message, string $level = 'error', ?\Throwable $e = null, string $source = 'wpo-wcpdf' ): void {
	/**
	 * Appends exception details to the message if available.
	 *
	 * @param string          $message
	 * @param \Throwable|null $e
	 * @return string
	 */
	$format_message = static function ( string $message, ?\Throwable $e ): string {
		if ( $e instanceof \Throwable ) {
			$message = sprintf( '%s (%s:%d)', $message, $e->getFile(), $e->getLine() );

			if ( apply_filters( 'wcpdf_log_stacktrace', false ) && is_callable( array( $e, 'getTraceAsString' ) ) ) {
				$message .= "\n" . $e->getTraceAsString();
			}
		}
		return $message;
	};

	$message = $format_message( $message, $e );

	if ( ! function_exists( 'wc_get_logger' ) ) {
		error_log( '[' . $source . '] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		return;
	}

	$logger  = wc_get_logger();
	$context = array( 'source' => $source );

	$logger->log( $level, $message, $context );
}

/**
 * Outputs an error message in the frontend.
 *
 * @param string          $message Error message to display.
 * @param string          $level   Log level (unused here, but kept for consistency).
 * @param \Throwable|null $e       (Optional) Exception or error object.
 * @return void
 */
function wcpdf_output_error( string $message, string $level = 'error', ?\Throwable $e = null ): void {
	if ( ! current_user_can( 'edit_shop_orders' ) ) {
		esc_html_e( 'Error creating PDF, please contact the site owner.', 'woocommerce-pdf-invoices-packing-slips' );
		return;
	}

	echo '<div style="border: 2px solid red; padding: 5px;">';
	echo '<h3>' . wp_kses_post( $message ) . '</h3>';

	if ( $e instanceof \Throwable ) {
		echo '<pre>' . esc_html( $e->getFile() ) . ' (' . esc_html( (string) $e->getLine() ) . ')</pre>';
		echo '<pre>' . esc_html( $e->getTraceAsString() ) . '</pre>';
	}

	echo '</div>';
}

/**
 * Handles errors by either throwing an exception or outputting the error, optionally logging it first.
 *
 * @param string $message        The error message.
 * @param string $handling_type  How to handle the error: 'exception' (default) or 'output'.
 * @param bool   $log_error      Whether to log the error via wcpdf_log_error().
 * @param string $log_level      Log level to use when logging the error.
 * @return bool Always returns false when not throwing.
 * @throws \Exception When handling_type is 'exception'.
 */
function wcpdf_error_handling( string $message, string $handling_type = 'exception', bool $log_error = true, string $log_level = 'error' ): bool {
	if ( $log_error ) {
		wcpdf_log_error( $message, $log_level );
	}

	switch ( $handling_type ) {
		case 'exception':
			throw new \Exception( esc_html( $message ) );
		case 'output':
			wcpdf_output_error( $message, $log_level );
			break;
		default:
			// Unexpected handling type
			wcpdf_log_error( sprintf( 'Unknown error handling type: %s', $handling_type ), 'warning' );
			break;
	}

	return false;
}

/**
 * Date formatting function
 *
 * @param \WPO\IPS\Documents\OrderDocument|\WPO\IPS\Documents\Summary|null $document
 * @param string|null $date_type Optional. A date type to be filtered eg. 'invoice_date', 'order_date_created', 'order_date_modified', 'order_date', 'order_date_paid', 'order_date_completed', 'current_date', 'document_date', 'packing_slip_date'.
 * @return string
 */
function wcpdf_date_format( \WPO\IPS\Documents\OrderDocument|\WPO\IPS\Documents\Summary|null $document = null, ?string $date_type = null ): string {
	return (string) apply_filters(
		'wpo_wcpdf_date_format',
		wc_date_format(),
		$document,
		$date_type
	);
}

/**
 * Catch MySQL errors from $wpdb and log them.
 *
 * @param  wpdb  $wpdb
 * @param  string $context Optional prefix for messages (e.g. __METHOD__).
 * @return array  List of error strings logged.
 */
function wcpdf_catch_db_object_errors( wpdb $wpdb, string $context = '' ): array {
	global $EZSQL_ERROR;

	static $seen = array(); // avoid duplicate logs in the same request
	$errors      = array();

	// Using $wpdb->queries (if SAVEQUERIES is true and a collector populates results).
	if ( ! empty( $wpdb->queries ) && is_array( $wpdb->queries ) ) {
		foreach ( $wpdb->queries as $query ) {
			$result = isset( $query['result'] ) ? $query['result'] : null;
			if ( is_wp_error( $result ) && is_array( $result->errors ) ) {
				foreach ( $result->errors as $error ) {
					$errors[] = array(
						'error' => reset( $error ),
						'query' => isset( $query['query'] ) ? $query['query'] : '',
					);
				}
			}
		}
	}

	// Fallback to $EZSQL_ERROR (wpdb::print_error collects here).
	if ( empty( $errors ) && ! empty( $EZSQL_ERROR ) && is_array( $EZSQL_ERROR ) ) {
		foreach ( $EZSQL_ERROR as $error ) {
			if ( empty( $error['error_str'] ) ) {
				continue;
			}

			$errors[] = array(
				'error' => $error['error_str'],
				'query' => isset( $error['query'] ) ? $error['query'] : '',
			);
		}
	}

	// Log (with optional context) and dedupe per request.
	foreach ( $errors as $item ) {
		$msg   = (string) ( $item['error'] ?? '' );
		$query = (string) ( $item['query'] ?? '' );

		if ( '' === $msg ) {
			continue;
		}

		// Dedupe by error+query (context does not create a "new" error).
		$key = md5( $msg . '|' . $query );

		if ( isset( $seen[ $key ] ) ) {
			continue;
		}

		$seen[ $key ] = true;

		$line = '' !== $context ? "{$context}: {$msg}" : $msg;

		if ( '' !== $query ) {
			$line .= "\nQuery: {$query}";
		}

		wcpdf_log_error( $line, 'critical' );
	}

	return wp_list_pluck( $errors, 'error' );
}

/**
 * String convert encoding.
 *
 * @param  string $string
 * @param  string $tool
 * @return string
 */
function wcpdf_convert_encoding( string $string, string $tool = 'mb_convert_encoding' ): string {
	if ( empty( $string ) ) {
		return $string;
	}

	$tool          = apply_filters( 'wpo_wcpdf_convert_encoding_tool', $tool );
	$from_encoding = apply_filters( 'wpo_wcpdf_convert_from_encoding', 'UTF-8', $tool );

	switch ( $tool ) {
		case 'mb_convert_encoding':
			$to_encoding = apply_filters( 'wpo_wcpdf_convert_to_encoding', 'HTML-ENTITIES', $tool );

			// provided by composer 'symfony/polyfill-mbstring' library.
			// it uses 'iconv()', must have 'libiconv' configured instead of 'glibc' library.
			if ( class_exists( '\\Symfony\\Polyfill\\Mbstring\\Mbstring' ) ) {
				$string = \Symfony\Polyfill\Mbstring\Mbstring::mb_convert_encoding( $string, $to_encoding, $from_encoding );
			}
			break;
		case 'uconverter':
			$to_encoding = apply_filters( 'wpo_wcpdf_convert_to_encoding', 'HTML-ENTITIES', $tool );

			// only for PHP 8.2+.
			if ( version_compare( PHP_VERSION, '8.2', '>=' ) && class_exists( 'UConverter' ) && extension_loaded( 'intl' ) ) {
				$string = UConverter::transcode( $string, $to_encoding, $from_encoding );
			}
			break;
		case 'iconv':
			$to_encoding = apply_filters( 'wpo_wcpdf_convert_to_encoding', 'ISO-8859-1', $tool );

			// provided by composer 'symfony/polyfill-iconv' library.
			if ( class_exists( '\\Symfony\\Polyfill\\Iconv\\Iconv' ) ) {
				$string = \Symfony\Polyfill\Iconv\Iconv::iconv( $from_encoding, $to_encoding, $string );

			// default server library.
			// must have 'libiconv' configured instead of 'glibc' library.
			} elseif ( function_exists( 'iconv' ) ) {
				$string = iconv( $from_encoding, $to_encoding, $string );
			}
			break;
	}

	return $string;
}

/**
 * Sanitize HTML content, prevents XSS attacks.
 *
 * For text entered by users or shop managers: addresses, notes, custom fields.
 * Deliberately excludes img and a, and $safe_tags caps what extensions may add.
 *
 * @param string $html
 * @param string $context
 * @param array  $allow_tags
 *
 * @return string
 */
function wpo_wcpdf_sanitize_html_content( string $html, string $context = '', array $allow_tags = array() ): string {
	if ( '' === $html ) {
		return '';
	}

	// Default allowed tags.
	$default_tags = array(
		'br'     => array(),
		'em'     => array(),
		'strong' => array(),
		'p'      => array(),
	);

	// Addresses carry formatting from the address customization setting and from
	// extensions that label fields, so they allow a wider set. Every tag here is
	// inert: no URLs, no scripting, no event-capable attributes.
	if ( 'address' === $context ) {
		$default_tags = array_merge(
			$default_tags,
			array(
				'b'    => array(),
				'i'    => array(),
				'u'    => array(),
				'h1'   => array(),
				'h2'   => array(),
				'h3'   => array(),
				'h4'   => array(),
				'h5'   => array(),
				'h6'   => array(),
				'span' => array( 'class', 'style' ),
				'div'  => array( 'class', 'style' ),
			)
		);
	}

	// Shop names and document titles may carry inline styling (e.g. a colored
	// span), but stay inert: no URLs, no scripting, no event-capable attributes.
	// Extend per context via the 'wpo_wcpdf_sanitize_html_default_allow_tags' filter.
	if ( in_array( $context, array( 'shop_name', 'title' ), true ) ) {
		$default_tags['span'] = array( 'class', 'style' );
	}

	$allow_tags = array_merge(
		apply_filters( 'wpo_wcpdf_sanitize_html_default_allow_tags', $default_tags, $context ),
		$allow_tags
	);

	$safe_tags = array(
		'b'          => array(),
		'blockquote' => array(),
		'br'         => array(),
		'em'         => array(),
		'i'          => array(),
		'li'         => array(),
		'ol'         => array(),
		'p'          => array(),
		'strong'     => array(),
		'u'          => array(),
		'ul'         => array(),
		'span'       => array( 'class', 'style' ),
		'h1'         => array(),
		'h2'         => array(),
		'h3'         => array(),
		'h4'         => array(),
		'h5'         => array(),
		'h6'         => array(),
		'div'        => array( 'class', 'style' ),
		'table'      => array( 'border', 'cellspacing', 'cellpadding' ),
		'tr'         => array(),
		'td'         => array( 'colspan', 'rowspan' ),
		'th'         => array( 'colspan', 'rowspan', 'scope' ),
		'thead'      => array(),
		'tbody'      => array(),
		'tfoot'      => array(),
		'code'       => array(),
		'pre'        => array(),
		'dl'         => array(),
		'dt'         => array(),
		'dd'         => array(),
		'hr'         => array(),
		'sup'        => array(),
		'sub'        => array(),
		'figure'     => array(),
		'figcaption' => array(),
		'abbr'       => array( 'title' ),
	);

	$filtered_tags = array();

	foreach ( $allow_tags as $tag => $attributes ) {
		if ( ! array_key_exists( $tag, $safe_tags ) ) {
			continue;
		}

		$safe_attributes = array_intersect( $attributes, $safe_tags[ $tag ] );

		$filtered_tags[ $tag ] = array_fill_keys( $safe_attributes, true );
	}

	return trim( wp_kses( $html, $filtered_tags ) );
}

/**
 * Sanitize phone number
 *
 * @param string $text
 *
 * @return string
 */
function wpo_wcpdf_sanitize_phone_number( string $text ): string {
	return preg_replace( '/[^0-9\+\-\(\)\s\.x]/', '', $text );
}

/**
 * Safe redirect or die.
 *
 * @param  string|null     $url
 * @param  string|\WP_Error $message
 * @return void
 */
function wcpdf_safe_redirect_or_die( ?string $url = '', string|\WP_Error $message = '' ): void {
	if ( ! empty( $url ) ) {
		wp_safe_redirect( $url );
		exit;
	} else {
		if ( is_wp_error( $message ) ) {
			$message = $message->get_error_message();
		}
		wp_die( esc_html( $message ) );
	}
}

/**
 * Parse document date for WP_Query.
 *
 * @param array $wp_query_args
 * @param array $query_args
 *
 * @return array
 */
function wpo_wcpdf_parse_document_date_for_wp_query( array $wp_query_args, array $query_vars ): array {
	$documents = WPO_WCPDF()->get_instance( 'documents' )->get_documents();

	if ( ! empty( $documents ) ) {
		foreach ( $documents as $document ) {
			if ( ! empty( $query_vars[ "wcpdf_{$document->slug}_date" ] ) ) {
				$wp_query_args = ( new \WC_Order_Data_Store_CPT() )->parse_date_for_wp_query( $query_vars[ "wcpdf_{$document->slug}_date" ], "_wcpdf_{$document->slug}_date", $wp_query_args );

				if ( isset( $wp_query_args[ "wcpdf_{$document->slug}_date" ] ) ) {
					unset( $wp_query_args[ "wcpdf_{$document->slug}_date" ] );
				}
			}
		}
	}

	return $wp_query_args;
}

/**
 * Get multilingual languages.
 *
 * @return array
 */
function wpo_wcpdf_get_multilingual_languages(): array {
	$languages = array();

	// refers to WPML or Polylang only
	if ( function_exists( 'icl_get_languages' ) ) {
		// use this instead of function call for development outside of WPML
		// $icl_get_languages = 'a:3:{s:2:"en";a:8:{s:2:"id";s:1:"1";s:6:"active";s:1:"1";s:11:"native_name";s:7:"English";s:7:"missing";s:1:"0";s:15:"translated_name";s:7:"English";s:13:"language_code";s:2:"en";s:16:"country_flag_url";s:43:"http://yourdomain/wpmlpath/res/flags/en.png";s:3:"url";s:23:"http://yourdomain/about";}s:2:"fr";a:8:{s:2:"id";s:1:"4";s:6:"active";s:1:"0";s:11:"native_name";s:9:"Français";s:7:"missing";s:1:"0";s:15:"translated_name";s:6:"French";s:13:"language_code";s:2:"fr";s:16:"country_flag_url";s:43:"http://yourdomain/wpmlpath/res/flags/fr.png";s:3:"url";s:29:"http://yourdomain/fr/a-propos";}s:2:"it";a:8:{s:2:"id";s:2:"27";s:6:"active";s:1:"0";s:11:"native_name";s:8:"Italiano";s:7:"missing";s:1:"0";s:15:"translated_name";s:7:"Italian";s:13:"language_code";s:2:"it";s:16:"country_flag_url";s:43:"http://yourdomain/wpmlpath/res/flags/it.png";s:3:"url";s:26:"http://yourdomain/it/circa";}}';
		// $icl_get_languages = unserialize($icl_get_languages);

		$icl_get_languages = icl_get_languages( 'skip_missing=0' );

		foreach ( $icl_get_languages as $lang => $data ) {
			$languages[ $data['language_code'] ] = $data['native_name'];
		}
	}

	return (array) apply_filters(
		'wpo_wcpdf_multilingual_languages',
		$languages
	);
}

/**
 * Get image mime type
 *
 * @param string $src
 * @return string
 */
function wpo_wcpdf_get_image_mime_type( string $src ): string {
	$mime_type = '';

	if ( empty( $src ) ) {
		return $mime_type;
	}

	// Check if 'getimagesize' function exists and try to get mime type for local files
	if ( function_exists( 'getimagesize' ) && ! filter_var( $src, FILTER_VALIDATE_URL ) ) {
		$image_info = @getimagesize( $src );

		if ( $image_info && isset( $image_info['mime'] ) ) {
			$mime_type = $image_info['mime'];
		}
	}

	// Fallback to 'finfo_file' if mime type is empty for local files only (no remote files allowed)
	if ( empty( $mime_type ) && function_exists( 'finfo_open' ) && ! filter_var( $src, FILTER_VALIDATE_URL ) ) {
		$finfo = finfo_open( FILEINFO_MIME_TYPE );

		if ( $finfo ) {
			$mime_type = finfo_file( $finfo, $src );
		}
	}

	// Handle remote files
	if ( empty( $mime_type ) && filter_var( $src, FILTER_VALIDATE_URL ) ) {
		$context = stream_context_create( array(
			'http' => array(
				'method'        => 'HEAD',
				'ignore_errors' => true,
			),
			'https' => array(
				'method'           => 'HEAD',
				'ignore_errors'    => true,
				'verify_peer'      => false,
				'verify_peer_name' => false,
			),
		) );

		$headers = @get_headers( $src, 1, $context );

		if ( $headers ) {
			if ( isset( $headers['Content-Type'] ) ) {
				$mime_type = is_array( $headers['Content-Type'] ) ? $headers['Content-Type'][0] : $headers['Content-Type'];
			}
		}
	}

	// Fetch the actual image data if MIME type is still unknown (remote files)
	if ( empty( $mime_type ) && filter_var( $src, FILTER_VALIDATE_URL ) ) {
		$response = wp_remote_get( $src );

		if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
			$image_data = wp_remote_retrieve_body( $response );

			if ( $image_data && function_exists( 'finfo_open' ) ) {
				$finfo = finfo_open( FILEINFO_MIME_TYPE );

				if ( $finfo ) {
					$mime_type = finfo_buffer( $finfo, $image_data );
				}
			}
		}
	}

	// Determine using WP functions
	if ( empty( $mime_type ) ) {
		$path      = wp_parse_url( $src, PHP_URL_PATH );
		$file_info = wp_check_filetype( $path );
		$mime_type = $file_info['type'] ?? '';
	}

	// Last chance, determine from file extension
	if ( empty( $mime_type ) ) {
		$path      = wp_parse_url( $src, PHP_URL_PATH );
		$extension = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );

		switch ( $extension ) {
			case 'jpg':
			case 'jpeg':
				$mime_type = 'image/jpeg';
				break;
			case 'png':
				$mime_type = 'image/png';
				break;
			case 'gif':
				$mime_type = 'image/gif';
				break;
			case 'bmp':
				$mime_type = 'image/bmp';
				break;
			case 'webp':
				$mime_type = 'image/webp';
				break;
			case 'svg':
				$mime_type = 'image/svg+xml';
				break;
		}
	}

	return $mime_type;
}

/**
 * Base64 encode file from local path
 *
 * @param string $local_path
 * @return string|bool
 */
function wpo_wcpdf_base64_encode_file( string $local_path ): string|bool {
	if ( empty( $local_path ) ) {
		return false;
	}

	$file_data = WPO_WCPDF()->get_instance( 'file_system' )->get_contents( $local_path );

	return $file_data ? base64_encode( $file_data ) : false;
}

/**
 * Check if a file is readable
 *
 * @param string      $path
 * @param object|null $document Document context for allowed remote ports.
 * @return bool
 */
function wpo_wcpdf_is_file_readable( string $path, ?object $document = null ): bool {
	if ( empty( $path ) ) {
		return false;
	}

	// Check if the path is a URL
	if ( filter_var( $path, FILTER_VALIDATE_URL ) ) {
		$parsed_url    = wp_parse_url( $path );
		$args          = array();
		$allowed_ports = wpo_ips_get_allowed_remote_ports( $document );
		$port          = $parsed_url['port'] ?? ( 'https' === strtolower( $parsed_url['scheme'] ?? '' ) ? 443 : 80 );

		if ( ! in_array( $port, $allowed_ports, true ) ) {
			return false;
		}

		// Local hosts often use self-signed certificates
		if ( wpo_ips_is_local_host( (string) ( $parsed_url['host'] ?? '' ) ) || 'true' === getenv( 'DISABLE_SSL_VERIFY' ) ) {
			$args['sslverify'] = false;
		}

		$args = apply_filters( 'wpo_wcpdf_url_remote_head_args', $args, $parsed_url, $path );

		// Scope the WordPress safe-port override to this request.
		$safe_ports = static function () use ( $allowed_ports ): array {
			return $allowed_ports;
		};
		add_filter( 'http_allowed_safe_ports', $safe_ports, PHP_INT_MAX );
		try {
			$response = wp_safe_remote_head( $path, $args );
		} finally {
			remove_filter( 'http_allowed_safe_ports', $safe_ports, PHP_INT_MAX );
		}

		if ( is_wp_error( $response ) ) {
			wcpdf_log_error( 'Failed to access file URL: ' . $path . ' Error: ' . $response->get_error_message(), 'critical' );
			return false;
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		return ( $status_code === 200 );

	// Local path file check
	} else {
		$file_system_instance = WPO_WCPDF()->get_instance( 'file_system' );
		
		if ( $file_system_instance->is_readable( $path ) ) {
			return true;
		} else {
			// Fallback to checking file readability by attempting to open it
			$file_contents = $file_system_instance->get_contents( $path );

			if ( $file_contents ) {
				return true;
			} else {
				wcpdf_log_error( 'Failed to open local file: ' . $path, 'critical' );
				return false;
			}
		}
	}
}

/**
 * Get image source in base64 format
 *
 * @param string $src
 * @return string
 */
function wpo_wcpdf_get_image_src_in_base64( string $src ): string {
	if ( empty( $src ) ) {
		return $src;
	}

	$mime_type = wpo_wcpdf_get_image_mime_type( $src );

	if ( empty( $mime_type ) ) {
		wcpdf_log_error( 'Unable to determine image mime type for file: ' . $src, 'critical' );
		return $src;
	}

	$image_base64 = wpo_wcpdf_base64_encode_file( $src );

	if ( ! $image_base64 ) {
		wcpdf_log_error( 'Unable to encode image source to base64:' . $src, 'critical' );
		return $src;
	}

	return 'data:' . $mime_type . ';base64,' . $image_base64;
}

/**
 * Determine if the checkout is a block.
 *
 * @return bool
 */
function wpo_wcpdf_checkout_is_block(): bool {
	$checkout_page_id = wc_get_page_id( 'checkout' );

	$is_block = $checkout_page_id &&
		function_exists( 'has_block' ) &&
		has_block( 'woocommerce/checkout', $checkout_page_id );

	if ( ! $is_block ) {
		$is_block = class_exists( '\\WC_Blocks_Utils' ) &&
			count( \WC_Blocks_Utils::get_blocks_from_page( 'woocommerce/checkout', 'checkout' ) ) > 0;
	}

	if ( ! $is_block ) {
		$is_block = class_exists( '\\Automattic\\WooCommerce\\Blocks\\Utils\\CartCheckoutUtils' ) &&
			is_callable( array( '\\Automattic\\WooCommerce\\Blocks\\Utils\\CartCheckoutUtils', 'is_checkout_block_default' ) ) &&
			\Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils::is_checkout_block_default();
	}

	return $is_block;
}

/**
 * Get the default table headers for the Simple template.
 *
 * @param \WPO\IPS\Documents\OrderDocument $document
 * @return array
 */
function wpo_wcpdf_get_simple_template_default_table_headers( \WPO\IPS\Documents\OrderDocument $document ): array {
	$headers = array(
		'product'  => __( 'Product', 'woocommerce-pdf-invoices-packing-slips' ),
		'quantity' => __( 'Quantity', 'woocommerce-pdf-invoices-packing-slips' ),
		'price'    => __( 'Price', 'woocommerce-pdf-invoices-packing-slips' ),
	);

	if ( 'packing-slip' === $document->get_type() ) {
		unset( $headers['price'] );
	}

	return (array) apply_filters(
		'wpo_wcpdf_simple_template_default_table_headers',
		$headers,
		$document
	);
}

/**
 * Escapes a URL, filesystem path, or base64 string for safe output in HTML.
 *
 * @param string $url_path_or_base64
 * @return string
 */
function wpo_wcpdf_escape_url_path_or_base64( string $url_path_or_base64 ): string {
	// Check if it's a URL
	if ( 0 === strpos( $url_path_or_base64, 'http' ) ) {
		return esc_url( $url_path_or_base64 );
	}

	// Check if it's a base64 string
	if ( preg_match( '/^data:[a-zA-Z0-9\/\-\.\+]+;base64,/', $url_path_or_base64 ) ) {
		return esc_attr( $url_path_or_base64 );
	}

	// Otherwise, assume it's a filesystem path
	return esc_attr( wp_normalize_path( $url_path_or_base64 ) );
}

/**
 * Dynamic string translation
 *
 * @param string $string
 * @param string $textdomain
 * @return string
 */
function wpo_wcpdf_dynamic_translate( string $string, string $textdomain ): string {
	static $cache       = array();
	static $logged      = array();

	$cache_key          = md5( $textdomain . '::' . $string );
	$log_enabled        = ! empty( WPO_WCPDF()->get_instance( 'settings' )->get_settings( 'debug' )['log_missing_translations'] );
	$multilingual_class = '\WPO\WC\PDF_Invoices_Pro\Multilingual_Full';
	$translation        = $string;

	// Return early if empty string
	if ( '' === $string ) {
		if ( $log_enabled && ! isset( $logged[ $cache_key ] ) ) {
			wcpdf_log_error( "Skipping translation for empty string in textdomain: {$textdomain}", 'warning' );
			$logged[ $cache_key ] = true;
		}
		return $string;
	}

	// Check cache
	if ( isset( $cache[ $cache_key ] ) ) {
		return $cache[ $cache_key ];
	}

	// Attempt to get a translation from multilingual class
	if ( class_exists( $multilingual_class ) && method_exists( $multilingual_class, 'maybe_get_string_translation' ) ) {
		$translation = $multilingual_class::maybe_get_string_translation( $string, $textdomain );
	}

	// If not translated yet, try native translate() first, then custom filters
	if ( $translation === $string && function_exists( 'translate' ) ) {
		$translation = translate( $string, $textdomain ); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText, WordPress.WP.I18n.NonSingularStringLiteralDomain, WordPress.WP.I18n.LowLevelTranslationFunction
	}

	// If still not translated, try custom filters
	if ( $translation === $string ) {
		$translation = wpo_wcpdf_gettext( $string, $textdomain );
	}

	// Log a warning if no translation is found and debug logging is enabled
	if ( $translation === $string && $log_enabled && ! isset( $logged[ $cache_key ] ) ) {
		wcpdf_log_error( "Missing translation for: {$string} in textdomain: {$textdomain}", 'warning' );
		$logged[ $cache_key ] = true;
	}

	// Store in cache and return
	$cache[ $cache_key ] = $translation;
	return $cache[ $cache_key ];
}

/**
 * Get text translation
 *
 * @param string $string
 * @param string $textdomain
 * @return string
 */
function wpo_wcpdf_gettext( string $string, string $textdomain ): string {
	$filtered = apply_filters( 'wpo_wcpdf_gettext', $string, $textdomain );

	if ( ! empty( $filtered ) && $filtered !== $string ) {
		$translation = $filtered;
	} else {
		// standard WP gettext filters
		$translation = apply_filters( 'gettext', $string, $string, $textdomain );
		$translation = apply_filters( "gettext_{$textdomain}", $translation, $string, $textdomain );
	}

	return $translation;
}

/**
 * Check if the order is VAT exempt.
 *
 * @param \WC_Abstract_Order $order
 * @return bool
 */
function wpo_wcpdf_order_is_vat_exempt( \WC_Abstract_Order $order ): bool {
	if ( 'shop_order_refund' === $order->get_type() ) {
		$order = wc_get_order( $order->get_parent_id() );

		if ( ! $order ) {
			return false;
		}
	}

	// Check if order is VAT exempt based on order meta
	$vat_exempt_meta_key = apply_filters( 'wpo_wcpdf_order_vat_exempt_meta_key', 'is_vat_exempt', $order );
	$is_vat_exempt       = apply_filters(  'woocommerce_order_is_vat_exempt', 'yes' === $order->get_meta( $vat_exempt_meta_key ), $order );

	// Fallback to customer VAT exemption if order is not exempt
	if ( ! $is_vat_exempt && apply_filters( 'wpo_wcpdf_order_vat_exempt_fallback_to_customer', true, $order ) ) {
		$customer_id  = is_callable( array( $order, 'get_customer_id' ) )
			? $order->get_customer_id()
			: 0;

		if ( $customer_id > 0 ) {
			$customer      = new \WC_Customer( $customer_id );
			$is_vat_exempt = $customer->is_vat_exempt();
		}
	}

	// Check VAT exemption for EU orders based on VAT number and tax details
	if ( ! $is_vat_exempt && apply_filters( 'wpo_wcpdf_order_vat_exempt_fallback_to_customer_vat_number', true, $order ) ) {
		$is_eu_order = in_array(
			$order->get_billing_country(),
			WC()->countries->get_european_union_countries( 'eu_vat' ),
			true
		);

		// Zero tax alone is not proof of exemption: only fall back to the VAT
		// number when the order contains at least one taxable amount.
		if ( $is_eu_order && $order->get_total() > 0 && $order->get_total_tax() == 0 && wpo_ips_order_has_taxable_item( $order ) ) {
			$vat_number    = wpo_wcpdf_get_order_customer_vat_number( $order );
			$is_vat_exempt = ! empty( $vat_number );
		}
	}

	// An order that actually carries a positive VAT amount can never be VAT
	// exempt, regardless of stale exemption meta or third-party filters.
	if ( $is_vat_exempt && (float) $order->get_total_tax() > 0.0 ) {
		$is_vat_exempt = false;
	}

	return (bool) apply_filters(
		'wpo_wcpdf_is_vat_exempt_order',
		$is_vat_exempt,
		$order
	);
}

/**
 * Check whether an order has at least one taxable item with a non-zero amount.
 *
 * Stored item tax rows are preferred as evidence, because they reflect the
 * configuration at purchase time; they count even when the stored amounts are
 * zero (e.g. reverse charge). The item's tax status is only used when no rows
 * are stored; for products it is read from the live product (and defaults to
 * "taxable" when the product was deleted), and from WooCommerce 9.7 for shipping
 * from the live method instance, so it is not trusted when those no longer exist.
 *
 * @param \WC_Abstract_Order $order The order to check.
 * @return bool
 */
function wpo_ips_order_has_taxable_item( \WC_Abstract_Order $order ): bool {
	$has_taxable_item = false;

	foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
		// Zero-amount items cannot produce tax, so they never count — even
		// when they carry stored tax rows or a taxable status.
		if ( abs( (float) $item->get_total() ) <= 0.0 ) {
			continue;
		}

		// Stored tax rows provide evidence of item taxability.
		$taxes = $item->get_taxes();
		foreach ( array( 'subtotal', 'total' ) as $bucket ) {
			if ( ! empty( $taxes[ $bucket ] ) && is_array( $taxes[ $bucket ] ) ) {
				$has_taxable_item = true;
				break 2;
			}
		}

		// For deleted products the tax status falls back to "taxable" in
		// WooCommerce, which is not reliable evidence.
		if ( $item instanceof \WC_Order_Item_Product && ! $item->get_product() ) {
			continue;
		}

		// From WooCommerce 9.7 the shipping tax status is read from the live
		// method instance; when that instance no longer exists it falls back to
		// "taxable", which is not reliable evidence. Older versions store the
		// tax status on the item itself.
		if ( $item instanceof \WC_Order_Item_Shipping
			&& defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '9.7', '>=' )
			&& ( ! class_exists( '\WC_Shipping_Zones' ) || ! is_callable( array( '\WC_Shipping_Zones', 'get_shipping_method' ) )
				|| ! \WC_Shipping_Zones::get_shipping_method( $item->get_instance_id() ) instanceof \WC_Shipping_Method ) ) {
			continue;
		}

		if ( is_callable( array( $item, 'get_tax_status' ) ) && 'taxable' === (string) $item->get_tax_status() ) {
			$has_taxable_item = true;
			break;
		}
	}

	return (bool) apply_filters( 'wpo_ips_order_has_taxable_item', $has_taxable_item, $order );
}

/**
 * Retrieve the customer VAT number from order meta.
 *
 * @param \WC_Abstract_Order $order
 * @return string|null
 */
function wpo_wcpdf_get_order_customer_vat_number( \WC_Abstract_Order $order ): ?string {
	$vat_meta_keys = apply_filters( 'wpo_wcpdf_order_customer_vat_number_meta_keys', array(
		'vat_number',             // Manually added to the order's custom fields
		'_vat_number',            // WooCommerce EU VAT Number
		'_billing_vat_number',    // WooCommerce EU VAT Number 2.3.21+
		'VAT Number',             // WooCommerce EU VAT Compliance
		'_eu_vat_evidence',       // Aelia EU VAT Assistant
		'_billing_eu_vat_number', // EU VAT Number for WooCommerce (WP Whale/former Algoritmika)
		'yweu_billing_vat',       // YITH WooCommerce EU VAT
		'billing_vat',            // German Market
		'_billing_vat_id',        // Germanized Pro
		'_shipping_vat_id',       // Germanized Pro (alternative)
		'_billing_dic',           // EU/UK VAT Manager for WooCommerce
		'_billing_eu_vat',        // WooCommerce Eu Vat & B2B (WCEV)
		'_billing_btw_nummer'     // Some Belgium customers use this key as a custom field
	), $order );
	
	$checkout_field = \WPO_WCPDF()->get_instance( 'checkout_field' );
	$vat_number     = $checkout_field->get_order_value( $order, \WPO\IPS\CheckoutField::TYPE_VAT_NUMBER );
	$meta_key       = null;

	if ( null !== $vat_number ) {
		$meta_key = $checkout_field->get_order_meta_key( \WPO\IPS\CheckoutField::TYPE_VAT_NUMBER );

		// A read-only legacy fallback does not populate the typed metadata key.
		if ( '' === trim( (string) $order->get_meta( $meta_key ) ) ) {
			$meta_key = \WPO\IPS\CheckoutField::LEGACY_ORDER_META_KEY;
		}
	} else {
		foreach ( $vat_meta_keys as $candidate_meta_key ) {
			$meta_value = $order->get_meta( $candidate_meta_key );

			// Handle multidimensional VAT data (e.g., Aelia EU VAT Assistant)
			if ( '_eu_vat_evidence' === $candidate_meta_key && is_array( $meta_value ) ) {
				$meta_value = $meta_value['exemption']['vat_number'] ?? '';
			}

			if ( $meta_value ) {
				$vat_number = $meta_value;
				$meta_key   = $candidate_meta_key;
				break;
			}
		}
	}

	$vat_number = apply_filters(
		'wpo_wcpdf_order_customer_vat_number',
		$vat_number,
		$order,
		$meta_key
	);

	return is_string( $vat_number )
		? $vat_number
		: null;
}

/**
 * Retrieve the customer company registration number from order meta.
 *
 * @param \WC_Abstract_Order $order
 * @return string|null
 */
function wpo_wcpdf_get_order_customer_registration_number( \WC_Abstract_Order $order ): ?string {
	$registration_number_meta_keys = (array) apply_filters(
		'wpo_wcpdf_order_customer_registration_number_meta_keys',
		array(),
		$order
	);

	$checkout_field      = \WPO_WCPDF()->get_instance( 'checkout_field' );
	$registration_number = $checkout_field->get_order_value( $order, \WPO\IPS\CheckoutField::TYPE_REGISTRATION_NUMBER );
	$meta_key            = null;

	if ( null !== $registration_number ) {
		array_unshift( $registration_number_meta_keys, $checkout_field->get_order_meta_key( \WPO\IPS\CheckoutField::TYPE_REGISTRATION_NUMBER ) );
	}

	foreach ( $registration_number_meta_keys as $candidate_meta_key ) {
		$meta_value = $order->get_meta( $candidate_meta_key, true );

		if ( ! is_scalar( $meta_value ) ) {
			continue;
		}

		$meta_value = trim( (string) $meta_value );

		if ( '' !== $meta_value ) {
			$registration_number = $meta_value;
			$meta_key            = $candidate_meta_key;
			break;
		}
	}

	$registration_number = apply_filters(
		'wpo_wcpdf_order_customer_registration_number',
		$registration_number,
		$order,
		$meta_key
	);

	return is_string( $registration_number )
		? $registration_number
		: null;
}

/**
 * Prepare an identifier query for use with $wpdb->prepare().
 *
 * @param string $query
 * @param array  $identifiers Identifiers for %i placeholders.
 * @param array  $values      Regular values for %s, %d, etc.
 * @return string|void
 */
function wpo_wcpdf_prepare_identifier_query( string $query, array $identifiers = array(), array $values = array() ) {
	global $wpdb;

	$has_identifier_escape = version_compare( get_bloginfo( 'version' ), '6.2', '>=' );

	if ( $has_identifier_escape ) {
		// Combine both arrays in the order the placeholders appear
		$all_placeholders = array();
		$identifier_index = 0;
		$value_index      = 0;
		$split            = preg_split( '/(%[a-zA-Z])/', $query, -1, PREG_SPLIT_DELIM_CAPTURE );

		foreach ( $split as $part ) {
			if ( '%i' === $part ) {
				$all_placeholders[] = $identifiers[ $identifier_index++ ] ?? null;
			} elseif ( preg_match( '/^%[sdfb]/', $part ) ) {
				$all_placeholders[] = $values[ $value_index++ ] ?? null;
			}
		}

		$total_placeholders = substr_count( $query, '%i' ) + (int) preg_match_all( '/%[sdfb]/', $query, $matches );
		if ( count( $all_placeholders ) !== $total_placeholders ) {
			wcpdf_log_error(
				sprintf(
					"The number of passed identifiers/values (%d) does not match the number of placeholders (%d).\nQuery: %s\nIdentifiers: %s\nValues: %s",
					count( $all_placeholders ),
					$total_placeholders,
					$query,
					wp_json_encode( $identifiers ),
					wp_json_encode( $values )
				),
				'critical'
			);
			return;
		}

		return $wpdb->prepare( $query, ...$all_placeholders ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	// Fallback for < 6.2: replace %i manually
	foreach ( $identifiers as &$id ) {
		$id = '`' . wpo_wcpdf_sanitize_identifier( $id ) . '`';
	}

	// Replace %i manually, leave others for prepare()
	$segments = explode( '%i', $query );
	$query    = array_shift( $segments );

	foreach ( $segments as $index => $segment ) {
		$query .= $identifiers[ $index ] . $segment;
	}

	return $wpdb->prepare( $query, ...$values ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
}

/**
 * Sanitize a database identifier (e.g., table or column name).
 *
 * @param string $identifier The identifier to sanitize.
 * @return string The sanitized identifier.
 */
function wpo_wcpdf_sanitize_identifier( string $identifier ): string {
	$pattern = apply_filters( 'wpo_wcpdf_prepare_identifier_regex', '/[^a-zA-Z0-9_\-]/' );
	return preg_replace( $pattern, '', $identifier );
}

/**
 * Get the latest stable and prerelease versions from GitHub.
 *
 * @param string $owner
 * @param string $repo
 * @param int    $cache_duration
 * @return array {
 *     @type array $stable   Latest stable release.
 *     @type array $unstable Latest valid pre-release.
 * }
 */
function wpo_wcpdf_get_latest_releases_from_github( string $owner = 'wpovernight', string $repo = 'woocommerce-pdf-invoices-packing-slips', int $cache_duration = 1800 ): array {
	$option_key   = 'wpo_latest_releases_' . md5( $owner . '/' . $repo );
	$empty_result = array( 'stable' => array(), 'unstable' => array() );
	$cached       = get_option( $option_key );

	if ( $cached && isset( $cached['timestamp'], $cached['data'] ) ) {
		if ( ( time() - $cached['timestamp'] ) < $cache_duration ) {
			return $cached['data'];
		}
	}

	$url      = "https://api.github.com/repos/$owner/$repo/releases?per_page=10";
	$response = wp_remote_get(
		$url,
		array(
			'headers' => array(
				'User-Agent' => sprintf(
					'%s (%s)',
					wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
					home_url()
				),
			),
			'timeout' => 15,
			'accept'  => 'application/vnd.github.v3+json',
		)
	);

	if ( is_wp_error( $response ) ) {
		return $empty_result;
	}

	$code = wp_remote_retrieve_response_code( $response );
	if ( 200 !== $code ) {
		return $empty_result;
	}

	$releases = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( ! is_array( $releases ) ) {
		return $empty_result;
	}

	$stable   = array();
	$unstable = array();

	foreach ( $releases as $release ) {
		$tag  = $release['tag_name'];
		$name = ltrim( $release['name'], 'v' );

		if ( preg_match( '/-(pr|i)\d+(?:\.\d+)?/i', $tag ) ) {
			continue;
		}

		$release_data = apply_filters( 'wpo_wcpdf_github_release_data', array(
			'name'     => $name,
			'tag'      => $tag,
			'url'      => $release['html_url'],
			'zipball'  => $release['zipball_url'],
			'download' => "https://github.com/{$owner}/{$repo}/releases/download/{$tag}/{$repo}.{$name}.zip"
		), $release, $owner, $repo );

		if ( ! $release['prerelease'] && empty( $stable ) ) {
			$stable = $release_data;

			// Once we find the first stable, we stop.
			break;
		}

		if ( $release['prerelease'] && empty( $unstable ) ) {
			$unstable = $release_data;
		}
	}

	$data = array(
		'stable'   => $stable,
		'unstable' => $unstable,
	);

	// Check if a new prerelease is available
	$last_seen_option_key = 'wpo_last_seen_prerelease_' . md5( $owner . '/' . $repo );
	$last_seen_tag        = get_option( $last_seen_option_key );

	if ( ! empty( $unstable['tag'] ) && $unstable['tag'] !== $last_seen_tag ) {
		update_option( $last_seen_option_key, $unstable['tag'], false );

		/**
		 * Fires when a new GitHub prerelease becomes available.
		 *
		 * @param array  $unstable The new prerelease data.
		 * @param string $owner    GitHub repo owner.
		 * @param string $repo     GitHub repo name.
		 */
		do_action( 'wpo_wcpdf_new_github_prerelease_available', $unstable, $owner, $repo );
	}

	update_option( $option_key, array(
		'timestamp' => time(),
		'data'      => $data,
	), false );

	return $data;
}

/**
 * Get the latest plugin version from the WordPress.org API.
 *
 * @param string $plugin_slug
 * @return string|false
 */
function wpo_wcpdf_get_latest_plugin_version( string $plugin_slug ): string|false {
	// Ensure plugin update info is loaded
	if ( ! function_exists( 'get_site_transient' ) ) {
		require_once ABSPATH . 'wp-includes/option.php';
	}

	$update_plugins = get_site_transient( 'update_plugins' );

	if ( isset( $update_plugins->response[ $plugin_slug ] ) ) {
		return $update_plugins->response[ $plugin_slug ]->new_version;
	}

	// No update available or plugin not found
	return false;
}

/**
 * Get the country name from the country code.
 *
 * @param string $country_code
 *
 * @return string Country name or empty string if not found.
 */
function wpo_wcpdf_get_country_name_from_code( string $country_code ): string {
	$country_code = strtoupper( trim( $country_code ) );
	return \WC()->countries->get_countries()[ $country_code ] ?? '';
}

/**
 * Get the state name from state code and country code.
 *
 * @param string $state_code
 * @param string $country_code
 *
 * @return string State name or empty string if not found.
 */
function wpo_wcpdf_get_state_name_from_code( string $state_code, string $country_code ): string {
	$state_code = $state_name = strtoupper( trim( $state_code ) );
	$states     = wpo_wcpdf_get_country_states( $country_code );

	if ( ! empty( $state_code ) && is_array( $states ) && isset( $states[ $state_code ] ) ) {
		$state_name = $states[ $state_code ];
	}

	return $state_name ?? '';
}

/**
 * Get the address format for a given country.
 *
 * @param string $country_code Country code, like the NL.
 *
 * @return string
 */
function wpo_wcpdf_get_country_address_format( string $country_code ): string {
	$country_code    = strtoupper( trim( $country_code ) );
	$address_formats = \WC()->countries->get_address_formats();

	return ! empty( $country_code ) && ! empty( $address_formats[ $country_code ] )
		? $address_formats[ $country_code ]
		: $address_formats['default'];
}

/**
 * Get the states for a given country code.
 *
 * @param string $country_code
 *
 * @return array
 */
function wpo_wcpdf_get_country_states( string $country_code ): array {
	static $states_cache = array();

	$states = array();

	if ( ! empty( $country_code ) ) {
		$country_code = strtoupper( trim( $country_code ) );

		if ( isset( $states_cache[ $country_code ] ) ) {
			return $states_cache[ $country_code ];
		}

		$states = \WC()->countries->get_states( $country_code );
	}

	$states_cache[ $country_code ] = $states ?: array();

	return $states_cache[ $country_code ];
}

/**
 * Get the formatted address.
 *
 * @param array $address
 *
 * @return string
 */
function wpo_wcpdf_format_address( array $address ): string {
	// Set default values for missing address fields.
	$address['country_code']    = strtoupper( $address['country_code'] ?? '' );
	$address['state_code']      = strtoupper( $address['state_code'] ?? '' );
	$address['country']         = wpo_wcpdf_get_country_name_from_code( $address['country_code'] );
	$address['state']           = wpo_wcpdf_get_state_name_from_code( $address['state_code'], $address['country_code'] );
	$address['state_upper']     = strtoupper( $address['state'] );
	$address['city_upper']      = strtoupper( $address['city'] ?? '' );
	$address['last_name_upper'] = strtoupper( $address['last_name'] ?? '' );
	$address['postcode_upper']  = strtoupper( $address['postcode'] ?? '' );

	// Filter the address before formatting.
	$address = apply_filters( 'wpo_wcpdf_format_address', $address );

	// Get the country address format
	$address_format = wpo_wcpdf_get_country_address_format( $address['country_code'] );

	// Replace placeholders
	$formatted_address = preg_replace_callback(
		'/\{([a-zA-Z0-9_]+)}/',
		function ( $matches ) use ( $address ) {
			return $address[ $matches[1] ] ?? '';
		},
		$address_format
	);

	// Normalize commas and remove extra line breaks.
	$formatted_address = preg_replace(
		array(
			'/,\s*,+/', // Remove consecutive commas
			'/,\s*$/',  // Remove trailing commas
			'/\n\s*\n/' // Remove empty lines
		),
		array( ',', '', "\n" ),
		$formatted_address
	);

	// Trim newline characters from beginning and end.
	$formatted_address = trim( $formatted_address, "\n" );

	// Add additional info if provided.
	if ( ! empty( $address['additional'] ) ) {
		$formatted_address .= "\n" . $address['additional'];
	}

	// Convert to HTML line breaks.
	$formatted_address = nl2br( ltrim( $formatted_address, "\r\n" ) );

	// Remove any new lines.
	$formatted_address = str_replace( "\n", '', $formatted_address );

	return $formatted_address;
}

/**
 * Determines whether a specific document type is using historical settings
 * instead of the latest settings.
 *
 * @param string $document_type The document type slug (e.g. 'invoice', 'packing-slip').
 * @return bool True if the document is using historical settings, false if using the latest settings.
 */
function wpo_wcpdf_is_document_using_historical_settings( string $document_type ): bool {
	$document_settings = get_option( 'wpo_wcpdf_documents_settings_' . $document_type, array() );
	$is_using          = true;

	// this setting is inverted on the frontend so that it needs to be actively/purposely enabled to be used
	if ( ! empty( $document_settings ) && isset( $document_settings['use_latest_settings'] ) ) {
		$is_using = false;
	}

	return (bool) apply_filters(
		'wpo_wcpdf_is_document_using_historical_settings',
		$is_using,
		$document_settings,
		$document_type
	);
}


/**
 * Formats a document number by applying a prefix, suffix, and optional padding,
 * with support for dynamic placeholders based on order and document dates.
 *
 * Available placeholders in prefix and suffix:
 * - [order_year], [order_month], [order_day]
 * - [invoice_year], [invoice_month], [invoice_day] (uses $document->slug)
 * - [order_number]
 * - [order_date="{date_format}"], [invoice_date="{date_format}"] (with $document->slug as type)
 *
 * @param int|null                         $plain_number The base document number (unformatted).
 * @param string|null                      $prefix       The prefix string (may contain placeholders).
 * @param string|null                      $suffix       The suffix string (may contain placeholders).
 * @param int|null                         $padding      Number of digits for zero-padding the base number.
 * @param \WPO\IPS\Documents\OrderDocument $document     The document object (e.g. invoice or credit note).
 * @param \WC_Abstract_Order               $order        The WooCommerce order associated with the document.
 *
 * @return string The fully formatted document number.
 */
function wpo_wcpdf_format_document_number(
	?int $plain_number,
	?string $prefix,
	?string $suffix,
	?int $padding,
	\WPO\IPS\Documents\OrderDocument $document,
	\WC_Abstract_Order $order
): string {
	// Get dates
	$order_date = $order->get_date_created();

	// Order date can be empty when order is being saved, fallback to current time
	if ( empty( $order_date ) ) {
		$order_date = function_exists( 'wc_string_to_datetime' )
			? wc_string_to_datetime( date_i18n( 'Y-m-d H:i:s' ) )
			: new \WC_DateTime( 'now', wp_timezone() );
	}

	$document_date = $document->get_date();
	// fallback to order date if no document date available
	if ( empty( $document_date ) ) {
		$document_date = $order_date;
	}

	// load replacement values
	$order_year     = $order_date->date_i18n( 'Y' );
	$order_month    = $order_date->date_i18n( 'm' );
	$order_day      = $order_date->date_i18n( 'd' );
	$document_year  = $document_date->date_i18n( 'Y' );
	$document_month = $document_date->date_i18n( 'm' );
	$document_day   = $document_date->date_i18n( 'd' );

	$order_number = '';
	// get order number
	if ( is_callable( array( $order, 'get_order_number' ) ) ) { // order
		$order_number = $order->get_order_number();
	} elseif ( $document->is_refund( $order ) ) { // refund order
		$parent_order = $document->get_refund_parent( $order );

		if ( ! empty( $parent_order ) && is_callable( array( $parent_order, 'get_order_number' ) ) ) {
			$order_number = $parent_order->get_order_number();
		}
	}

	// get format settings
	$formats = array(
		'prefix' => $prefix,
		'suffix' => $suffix,
	);

	$placeholder_value = apply_filters(
		'wpo_wcpdf_format_document_number_placeholder_value',
		array(
			'order_year'              => $order_year,
			'order_month'             => $order_month,
			'order_day'               => $order_day,
			'order_number'            => $order_number,
			"{$document->slug}_year"  => $document_year,
			"{$document->slug}_month" => $document_month,
			"{$document->slug}_day"   => $document_day,
		),
		$plain_number,
		$prefix,
		$suffix,
		$padding,
		$document,
		$order
	);

	// make replacements
	foreach ( $formats as $key => $value ) {
		if ( empty( $value ) ) {
			continue;
		}

		foreach ( $placeholder_value as $placeholder => $replacement ) {
			$value = str_replace( "[{$placeholder}]", $replacement, $value );
		}

		// replace date tag in the form [invoice_date="{$date_format}"] or [order_date="{$date_format}"]
		$date_types = array( 'order', $document->slug );
		foreach ( $date_types as $date_type ) {
			if ( false !== strpos( $value, "[{$date_type}_date=" ) ) {
				preg_match_all( "/\[{$date_type}_date=\"(.*?)\"\]/", $value, $document_date_tags );

				if ( ! empty( $document_date_tags[1] ) ) {
					foreach ( $document_date_tags[1] as $match_id => $date_format ) {
						if ( 'order' === $date_type ) {
							$value = str_replace( $document_date_tags[0][ $match_id ], $order_date->date_i18n( $date_format ), $value );
						} else {
							$value = str_replace( $document_date_tags[0][ $match_id ], $document_date->date_i18n( $date_format ), $value );
						}
					}
				}
			}
		}
		$formats[ $key ] = $value;
	}

	// Padding
	if ( ! empty( $padding ) ) {
		$plain_number = sprintf( '%0' . intval( $padding ) . 'd', $plain_number );
	}

	// Add prefix & suffix
	return $formats['prefix'] . $plain_number . $formats['suffix'];
}

/**
 * Outputs item meta data.
 *
 * This is a customized version of the WooCommerce function `wc_display_item_meta()`,
 * which uses the `get_all_formatted_meta_data()` method instead of `get_formatted_meta_data()`.
 *
 * @param \WC_Order_Item $item Order item object.
 * @param array $args Optional. Display arguments.
 *
 * @return string|void Meta data HTML output or void if echoed directly.
 */

function wpo_ips_display_item_meta( \WC_Order_Item $item, array $args = array() ) {
	$strings = array();
	$html    = '';
	$args    = wp_parse_args(
		$args,
		array(
			'before'       => '<ul class="wc-item-meta"><li>',
			'after'        => '</li></ul>',
			'separator'    => '</li><li>',
			'echo'         => true,
			'autop'        => false,
			'label_before' => '<strong class="wc-item-meta-label">',
			'label_after'  => ':</strong> ',
		)
	);

	$meta_data = method_exists( $item, 'get_all_formatted_meta_data' )
		? $item->get_all_formatted_meta_data()
		: $item->get_formatted_meta_data();

	foreach ( $meta_data as $meta_id => $meta ) {
		$value     = $args['autop'] ? wp_kses_post( $meta->display_value ) : wp_kses_post( make_clickable( trim( $meta->display_value ) ) );
		$strings[] = $args['label_before'] . wp_kses_post( $meta->display_key ) . $args['label_after'] . $value;
	}

	if ( $strings ) {
		$html = $args['before'] . implode( $args['separator'], $strings ) . $args['after'];
	}

	$html = apply_filters(
		'wpo_ips_display_item_meta_html',
		apply_filters( 'woocommerce_display_item_meta', $html, $item, $args ),
		$item,
		$args
	);

	if ( $args['echo'] ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $html;
	} else {
		return $html;
	}
}

/**
 * Check if the order has a local pickup shipping method.
 *
 * @param \WC_Abstract_Order $order
 * @return bool
 */
function wpo_ips_order_has_local_pickup_method( \WC_Abstract_Order $order ): bool {
	$has_local_pickup_method = false;

	if ( $order instanceof \WC_Order_Refund ) {
		return $has_local_pickup_method;
	}

	if ( ! class_exists( '\Automattic\WooCommerce\Utilities\ArrayUtil' ) ) {
		return $has_local_pickup_method;
	}

	$local_pickup_methods = apply_filters( 'woocommerce_local_pickup_methods', array( 'legacy_local_pickup', 'local_pickup' ) );
	$shipping_method_ids  = \Automattic\WooCommerce\Utilities\ArrayUtil::select( $order->get_shipping_methods(), 'get_method_id', \Automattic\WooCommerce\Utilities\ArrayUtil::SELECT_BY_OBJECT_METHOD );

	if ( count( array_intersect( $shipping_method_ids, $local_pickup_methods ) ) > 0 ) {
		$has_local_pickup_method = true;
	}

	return $has_local_pickup_method;
}

/**
 * Add multiple filters.
 *
 * @param array $filters Array of filters to add.
 * @return void
 */
function wpo_ips_add_filters( array $filters ): void {
	foreach ( $filters as $filter ) {
		$args = wpo_ips_normalize_filter_args( $filter );
		if ( $args['is_valid'] && ! empty( $args['callback'] ) ) {
			add_filter( $args['hook_name'], $args['callback'], $args['priority'], $args['accepted_args'] );
		}
	}
}

/**
 * Remove multiple filters.
 *
 * @param array $filters Array of filters to remove.
 * @return void
 */
function wpo_ips_remove_filters( array $filters ): void {
	foreach ( $filters as $filter ) {
		$args = wpo_ips_normalize_filter_args( $filter );
		if ( $args['is_valid'] && ! empty( $args['callback'] ) ) {
			remove_filter( $args['hook_name'], $args['callback'], $args['priority'] );
		}
	}
}

/**
 * Normalize filter arguments.
 *
 * @param array $filter Filter arguments.
 * @return array
 */
function wpo_ips_normalize_filter_args( array $filter ): array {
	$args      = array_values( $filter );
	$hook_name = '';
	$callback  = '';
	$is_valid  = true;

	// Validate minimum array structure
	if ( count( $args ) < 2 ) {
		wcpdf_log_error( 'Filter array must contain at least hook name and callback.', 'critical' );
		$is_valid = false;
	} else {
		// Validate and sanitize hook name
		$hook_name = isset( $args[0] ) ? sanitize_text_field( $args[0] ) : '';
		if ( empty( $hook_name ) ) {
			wcpdf_log_error( 'Empty or invalid hook name provided for filter.', 'critical' );
			$is_valid = false;
		}

		// Validate callback
		if ( isset( $args[1] ) && is_callable( $args[1] ) ) {
			$callback = $args[1];
		} elseif ( isset( $args[1] ) ) {
			wcpdf_log_error( sprintf(
				'Non-callable callback provided for filter "%s": %s',
				$hook_name,
				is_string( $args[1] ) ? $args[1] : gettype( $args[1] )
			), 'critical' );
			$is_valid = false;
		} else {
			wcpdf_log_error( sprintf(
				'No callback provided for filter "%s".',
				$hook_name
			), 'critical' );
			$is_valid = false;
		}
	}

	$priority      = isset( $args[2] ) ? absint( $args[2] ) : 10;
	$accepted_args = isset( $args[3] ) ? absint( $args[3] ) : 1;

	return compact( 'hook_name', 'callback', 'priority', 'accepted_args', 'is_valid' );
}

/**
 * Get refund IDs for given order IDs or order object.
 *
 * @param mixed $order_or_ids Order object or order ID(s).
 * @return int[] Unique array of refund IDs.
 */
function wpo_ips_get_refund_ids( mixed $order_or_ids ): array {
	$refund_ids = array();

	// Normalize input to an array of IDs.
	if ( $order_or_ids instanceof WC_Order ) {
		$order_ids = array( $order_or_ids->get_id() );
	} elseif ( is_array( $order_or_ids ) ) {
		$order_ids = array_map( 'absint', $order_or_ids );
	} else {
		$order_ids = array( absint( $order_or_ids ) );
	}

	foreach ( $order_ids as $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			continue;
		}

		foreach ( $order->get_refunds() as $refund ) {
			$refund_ids[] = $refund->get_id();
		}
	}

	// Clean output: remove empty, dedupe, reindex
	return array_values( array_unique( array_filter( $refund_ids ) ) );
}

/**
 * Safely format any setting value for report output.
 *
 * @param mixed $value
 * @return string
 */
function wpo_ips_format_report_setting_value( mixed $value ): string {
	// Booleans
	if ( is_bool( $value ) ) {
		return $value
			? '<span class="badge badge-enabled">Enabled</span>'
			: '<span class="badge badge-disabled">Disabled</span>';
	}

	// Null / empty
	if ( is_null( $value ) || $value === '' ) {
		return '<em>None</em>';
	}

	// Strings
	if ( is_string( $value ) ) {
		$normalized = strtolower( trim( $value ) );

		if ( in_array( $normalized, array( 'enabled', 'yes', 'true', 'on' ), true ) ) {
			return '<span class="badge badge-enabled">Enabled</span>';
		}

		if ( in_array( $normalized, array( 'disabled', 'no', 'false', 'off' ), true ) ) {
			return '<span class="badge badge-disabled">Disabled</span>';
		}

		if ( in_array( $normalized, array( 'restricted', 'limited', 'partial', 'deprecated', 'experimental', 'warning' ), true ) ) {
			return '<span class="badge badge-warning">' . esc_html( ucfirst( $value ) ) . '</span>';
		}

		return esc_html( $value );
	}

	// Arrays
	if ( is_array( $value ) ) {

		// Directory permissions array (value, status, status_message)
		if ( isset( $value['value'], $value['status'], $value['status_message'] ) ) {
			$html  = '<div class="config-item">';
			$html .= '<div class="config-value"><strong>Value:</strong> ' . esc_html( $value['value'] ) . '</div>';

			$html .= '<div class="config-status"><strong>Status:</strong> ';
			if ( 'ok' === $value['status'] ) {
				$html .= '<span class="badge badge-enabled">' . esc_html( $value['status_message'] ) . '</span>';
			} else {
				$html .= '<span class="badge badge-disabled">' . esc_html( $value['status_message'] ) . '</span>';
			}
			$html .= '</div>';

			if ( ! empty( $value['description'] ) ) {
				$html .= '<div class="config-description"><em>' . esc_html( $value['description'] ) . '</em></div>';
			}

			$html .= '</div>';

			return $html;
		}

		// Server config array (required/value/result[/fallback])
		if ( isset( $value['required'] ) || isset( $value['value'] ) || isset( $value['result'] ) ) {
			$html = '<div class="config-item">';

			if ( ! empty( $value['required'] ) ) {
				$html .= '<div class="config-required"><strong>Required:</strong> ' . $value['required'] . '</div>';
			}

			if ( isset( $value['value'] ) && '' !== $value['value'] ) {
				$html .= '<div class="config-value"><strong>Value:</strong> ' . wpo_ips_format_report_setting_value( $value['value'] ) . '</div>';
			}

			if ( array_key_exists( 'result', $value ) ) {
				$result = (bool) $value['result'];

				$html .= '<div class="config-result"><strong>Result:</strong> ';
				if ( $result ) {
					$html .= '<span class="badge badge-enabled">OK</span>';
				} else {
					$html .= '<span class="badge badge-warning">Not OK</span>';
				}
				$html .= '</div>';
			}

			if ( ! empty( $value['fallback'] ) && empty( $value['result'] ) ) {
				$html .= '<div class="config-fallback"><em>' . $value['fallback'] . '</em></div>';
			}

			$html .= '</div>';

			return $html;
		}

		// Generic fallback for multidimensional arrays
		$items = array();
		foreach ( $value as $key => $val ) {
			$items[] = esc_html( (string) $key ) . ': ' . wpo_ips_format_report_setting_value( $val );
		}

		return '<ul style="margin:0; padding-left:15px;"><li>' . implode( '</li><li>', $items ) . '</li></ul>';
	}

	// Objects
	if ( is_object( $value ) ) {
		return '<pre style="margin:0;">' . esc_html( print_r( $value, true ) ) . '</pre>'; // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r
	}

	// Numbers and everything else
	return esc_html( (string) $value );
}

/**
 * Build plugin data array from a list of plugin file paths.
 *
 * @param array $plugin_files Array of plugin file paths (e.g., 'plugin-folder/plugin-file.php').
 * @return array
 */
function wpo_ips_get_plugins_data( array $plugin_files ): array {
	$plugins           = array();
	$installed_plugins = get_plugins();

	foreach ( $plugin_files as $plugin_file ) {
		// Check if the plugin is installed.
		if ( ! isset( $installed_plugins[ $plugin_file ] ) ) {
			continue;
		}

		$plugin_data = get_plugin_data( WP_PLUGIN_DIR . '/' . $plugin_file );

		if ( ! empty( $plugin_data ) ) {
			$plugins[ $plugin_file ] = array(
				'name'      => $plugin_data['Name'],
				'version'   => $plugin_data['Version'],
				'is_active' => is_plugin_active( $plugin_file ),
			);
		}
	}

	return $plugins;
}

/**
 * Check if the current page contains the WooCommerce classic checkout (block or shortcode).
 *
 * @return bool
 */
function wpo_ips_current_page_has_checkout_shortcode(): bool {
	if ( is_admin() ) {
		return (bool) apply_filters(
			'wpo_ips_current_page_has_checkout_shortcode',
			false,
			0,
			null
		);
	}

	$page_id = get_queried_object_id();
	if ( ! $page_id ) {
		return (bool) apply_filters(
			'wpo_ips_current_page_has_checkout_shortcode',
			false,
			0,
			null
		);
	}

	$post = get_post( $page_id );
	if ( ! $post instanceof \WP_Post ) {
		return (bool) apply_filters(
			'wpo_ips_current_page_has_checkout_shortcode',
			false,
			$page_id,
			null
		);
	}

	$content = (string) $post->post_content;

	// Block-based "Classic Shortcode" wrapper.
	if ( function_exists( 'has_block' ) && has_block( 'woocommerce/classic-shortcode', $content ) ) {
		$blocks = function_exists( 'parse_blocks' ) ? parse_blocks( $content ) : array();

		$has_checkout = static function( array $blocks ) use ( &$has_checkout ): bool {
			foreach ( $blocks as $block ) {
				if ( empty( $block['blockName'] ) ) {
					continue;
				}

				if ( 'woocommerce/classic-shortcode' === $block['blockName'] ) {
					$shortcode = $block['attrs']['shortcode'] ?? '';
					if ( 'checkout' === $shortcode ) {
						return true;
					}
				}

				if ( ! empty( $block['innerBlocks'] ) && $has_checkout( $block['innerBlocks'] ) ) {
					return true;
				}
			}

			return false;
		};

		if ( $has_checkout( $blocks ) ) {
			return (bool) apply_filters(
				'wpo_ips_current_page_has_checkout_shortcode',
				true,
				$page_id,
				$post
			);
		}
	}

	// Legacy shortcode-based checkout page.
	$result = function_exists( 'has_shortcode' ) && (
		has_shortcode( $content, 'woocommerce_checkout' ) ||
		has_shortcode( $content, 'checkout' )
	);

	return (bool) apply_filters(
		'wpo_ips_current_page_has_checkout_shortcode',
		$result,
		$page_id,
		$post
	);
}

/**
 * Check if the current page contains the WooCommerce checkout block.
 *
 * @return bool
 */
function wpo_ips_current_page_has_checkout_block(): bool {
	if ( is_admin() ) {
		return (bool) apply_filters(
			'wpo_ips_current_page_has_checkout_block',
			false,
			0,
			null
		);
	}

	$page_id = get_queried_object_id();
	if ( ! $page_id ) {
		return (bool) apply_filters(
			'wpo_ips_current_page_has_checkout_block',
			false,
			0,
			null
		);
	}

	$post = get_post( $page_id );
	if ( ! $post instanceof \WP_Post ) {
		return (bool) apply_filters(
			'wpo_ips_current_page_has_checkout_block',
			false,
			$page_id,
			null
		);
	}

	// Native block detection.
	if ( function_exists( 'has_block' ) && has_block( 'woocommerce/checkout', $post ) ) {
		return (bool) apply_filters(
			'wpo_ips_current_page_has_checkout_block',
			true,
			$page_id,
			$post
		);
	}

	$blocks = function_exists( 'parse_blocks' ) ? parse_blocks( $post->post_content ) : array();
	$result = wpo_ips_blocks_contain( $blocks, 'woocommerce/checkout' );

	return (bool) apply_filters(
		'wpo_ips_current_page_has_checkout_block',
		$result,
		$page_id,
		$post
	);
}

/**
 * Recursively check if blocks contain a specific block name.
 *
 * @param array  $blocks The array of blocks to search through.
 * @param string $needle The block name to search for (e.g., 'woocommerce/checkout').
 * @return bool True if the block is found, false otherwise.
 */
function wpo_ips_blocks_contain( array $blocks, string $needle ): bool {
	if ( empty( $blocks ) ) {
		return false;
	}

	foreach ( $blocks as $block ) {
		if ( ! empty( $block['blockName'] ) && $needle === $block['blockName'] ) {
			return true;
		}

		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			if ( wpo_ips_blocks_contain( $block['innerBlocks'], $needle ) ) {
				return true;
			}
		}
	}

	return false;
}

/**
 * Check if the current page is the configured WooCommerce checkout page.
 *
 * @return bool
 */
function wpo_ips_is_current_page_checkout_page(): bool {
	if ( is_admin() ) {
		return false;
	}

	$page_id = get_queried_object_id();
	if ( ! $page_id ) {
		return false;
	}

	$checkout_page_id = (int) get_option( 'woocommerce_checkout_page_id' );

	return $checkout_page_id > 0 && $checkout_page_id === (int) $page_id;
}

/**
 * Register an additional checkout block field.
 *
 * @param array $options
 * @return void
 */
function wpo_ips_register_additional_checkout_field( array $options ): void {
	if ( ! defined( 'WC_VERSION' ) || version_compare( WC_VERSION, '8.9.0', '<' ) ) {
		return;
	}
	
	if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) && defined( 'WC_PLUGIN_FILE' ) ) {
		$file = dirname( WC_PLUGIN_FILE ) . '/src/Blocks/Domain/Services/functions.php';
		if ( WPO_WCPDF()->get_instance( 'file_system' )->is_readable( $file ) ) {
			include_once $file;
		}
	}

	woocommerce_register_additional_checkout_field( $options );
}

/**
 * Get WooCommerce payment method options.
 *
 * @return array
 */
function wpo_ips_get_payment_method_options(): array {
	$payment_methods = array();

	if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
		return $payment_methods;
	}

	foreach ( WC()->payment_gateways()->payment_gateways() as $gateway_id => $gateway ) {
		$payment_methods[ $gateway_id ] = ! empty( $gateway->method_title )
			? $gateway->method_title
			: $gateway_id;
	}

	return $payment_methods;
}

/**
 * Get WooCommerce BACS account options.
 *
 * @return array
 */
function wpo_ips_get_bacs_account_options(): array {
	$bacs_accounts        = get_option( 'woocommerce_bacs_accounts', array() );
	$bacs_account_options = array();

	if ( empty( $bacs_accounts ) || ! is_array( $bacs_accounts ) ) {
		return $bacs_account_options;
	}

	foreach ( $bacs_accounts as $index => $account ) {
		$account_name = ! empty( $account['account_name'] )
			? $account['account_name']
			: __( 'Unnamed account', 'woocommerce-pdf-invoices-packing-slips' );

		$iban = ! empty( $account['iban'] ) ? $account['iban'] : '';
		$bic  = ! empty( $account['bic'] ) ? $account['bic'] : '';

		$label = $account_name;

		if ( ! empty( $iban ) ) {
			$label .= ' - ' . $iban;
		} elseif ( ! empty( $bic ) ) {
			$label .= ' - ' . $bic;
		}

		$bacs_account_options[ (string) $index ] = $label;
	}

	return $bacs_account_options;
}

/**
 * Get the total count of invoices generated by the plugin.
 *
 * @return int
 */
function wpo_ips_get_invoice_count(): int {
	global $wpdb;

	$transient_key = 'wpo_ips_invoice_count';
	$invoice_count = get_transient( $transient_key );

	if ( false !== $invoice_count ) {
		return (int) $invoice_count;
	}

	$invoice_count = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s",
			'_wcpdf_invoice_number'
		)
	);

	$invoice_count = (int) $invoice_count;

	set_transient( $transient_key, $invoice_count, DAY_IN_SECONDS );

	return $invoice_count;
}

/**
 * Check if the current admin page is the plugin settings page.
 *
 * @return bool
 */
function wpo_ips_is_settings_page(): bool {
	if ( ! is_admin() ) {
		return false;
	}

	if ( isset( $_GET['page'] ) && 'wpo_wcpdf_options_page' === sanitize_key( wp_unslash( $_GET['page'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return true;
	}

	global $pagenow;

	if ( 'options.php' !== $pagenow ) {
		return false;
	}

	$option_page = isset( $_POST['option_page'] ) ? sanitize_key( wp_unslash( $_POST['option_page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

	return (
		0 === strpos( $option_page, 'wpo_wcpdf_' ) ||
		0 === strpos( $option_page, 'wpo_ips_' )
	);
}

/**
 * Check if the current admin page is the plugins page.
 *
 * @return bool
 */
function wpo_ips_is_plugins_page(): bool {
	if ( ! is_admin() ) {
		return false;
	}

	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

	if ( $screen && isset( $screen->id ) ) {
		return 'plugins' === $screen->id;
	}

	global $pagenow;

	return 'plugins.php' === $pagenow;
}

/**
 * Check if this is a shop order admin page.
 *
 * Supports legacy orders and HPOS, and works even before get_current_screen()
 * is available by falling back to request values.
 *
 * @return bool
 */
function wpo_ips_is_order_page(): bool {
	if ( ! is_admin() ) {
		return false;
	}

	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

	if ( $screen && isset( $screen->id ) ) {
		return in_array(
			$screen->id,
			array( 'shop_order', 'edit-shop_order', 'woocommerce_page_wc-orders' ),
			true
		);
	}

	global $pagenow;

	$page      = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$post_type = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

	// HPOS orders list/edit page.
	if ( 'admin.php' === $pagenow && 'wc-orders' === $page ) {
		return true;
	}

	// Legacy orders list page.
	if ( 'edit.php' === $pagenow && 'shop_order' === $post_type ) {
		return true;
	}

	// Legacy single order edit page.
	if ( in_array( $pagenow, array( 'post.php', 'post-new.php' ), true ) ) {
		if ( 'shop_order' === $post_type ) {
			return true;
		}

		// post_type is absent from the URL when accessing via post=<id>&action=edit,
		// so fall back to resolving the post type from the post ID.
		$post_id = isset( $_GET['post'] ) ? absint( wp_unslash( $_GET['post'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( $post_id && 'shop_order' === get_post_type( $post_id ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Check if this is the My Account page.
 *
 * @return bool
 */
function wpo_ips_is_account_page(): bool {
	if ( ! wpo_ips_is_frontend_page_request() || ! function_exists( 'wc_get_page_id' ) ) {
		return false;
	}

	if ( did_action( 'wp' ) ) {
		if ( function_exists( 'is_account_page' ) && is_account_page() ) {
			return true;
		}

		$page_id = wc_get_page_id( 'myaccount' );

		if ( $page_id > 0 && is_page( $page_id ) ) {
			return true;
		}

		if ( function_exists( 'wc_post_content_has_shortcode' ) && wc_post_content_has_shortcode( 'woocommerce_my_account' ) ) {
			return true;
		}

		return (bool) apply_filters( 'woocommerce_is_account_page', false );
	}

	return wpo_ips_matches_wc_page_request( 'myaccount' );
}

/**
 * Check if this is the Order Received page.
 *
 * @return bool
 */
function wpo_ips_is_order_received_page(): bool {
	if ( ! wpo_ips_is_frontend_page_request() || ! function_exists( 'wc_get_page_id' ) ) {
		return false;
	}

	if ( did_action( 'wp' ) ) {
		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			return true;
		}

		if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'order-received' ) ) {
			$page_id           = wc_get_page_id( 'checkout' );
			$is_checkout_page  = $page_id > 0 && is_page( $page_id );
			$has_checkout_code = function_exists( 'wc_post_content_has_shortcode' ) && wc_post_content_has_shortcode( 'woocommerce_checkout' );

			return $is_checkout_page || $has_checkout_code;
		}

		return false;
	}

	$endpoint = 'order-received';

	if ( function_exists( 'WC' ) && WC() && isset( WC()->query ) && is_object( WC()->query ) ) {
		$endpoint = WC()->query->query_vars['order-received'] ?? $endpoint;
	}

	return wpo_ips_matches_wc_page_request( 'checkout', $endpoint );
}

/**
 * Check if this is a normal frontend page load.
 *
 * Excludes admin, AJAX, cron, REST API and WP-CLI requests.
 *
 * @return bool
 */
function wpo_ips_is_frontend_page_request(): bool {
	return ! is_admin()
		&& ! wp_doing_ajax()
		&& ! wp_doing_cron()
		&& ! ( defined( 'REST_REQUEST' ) && REST_REQUEST )
		&& ! ( defined( 'WP_CLI' ) && WP_CLI );
}

/**
 * Check whether the current request matches a WooCommerce page, optionally with an endpoint.
 *
 * @param string $page_name WooCommerce page key, e.g. 'myaccount' or 'checkout'.
 * @param string $endpoint  Optional endpoint slug, e.g. 'order-received'.
 * @return bool
 */
function wpo_ips_matches_wc_page_request( string $page_name, string $endpoint = '' ): bool {
	if ( ! wpo_ips_is_frontend_page_request() || ! function_exists( 'wc_get_page_id' ) ) {
		return false;
	}

	$page_id = wc_get_page_id( $page_name );

	if ( $page_id <= 0 ) {
		return false;
	}

	$endpoint = trim( $endpoint, '/' );

	// Plain permalinks fallback.
	if ( isset( $_GET['page_id'] ) && absint( wp_unslash( $_GET['page_id'] ) ) === $page_id ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' === $endpoint || isset( $_GET[ $endpoint ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return true;
		}
	}

	$permalink = get_permalink( $page_id );

	if ( empty( $permalink ) || empty( $_SERVER['REQUEST_URI'] ) ) {
		return false;
	}

	$page_path    = untrailingslashit( (string) wp_parse_url( $permalink, PHP_URL_PATH ) );
	$request_path = untrailingslashit( (string) wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

	if ( empty( $page_path ) || empty( $request_path ) ) {
		return false;
	}

	if ( '' === $endpoint ) {
		return $request_path === $page_path || 0 === strpos( $request_path . '/', $page_path . '/' );
	}

	$endpoint_path = $page_path . '/' . $endpoint;

	return $request_path === $endpoint_path || 0 === strpos( $request_path . '/', $endpoint_path . '/' );
}

/**
 * Gets the current request action.
 *
 * @return string
 */
function wpo_ips_current_request_action(): string {
	$action = $_REQUEST['action'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

	if ( ! is_scalar( $action ) ) {
		return '';
	}

	return sanitize_key( wp_unslash( (string) $action ) );
}

/**
 * Checks whether the current AJAX request belongs to this plugin.
 *
 * @return bool
 */
function wpo_ips_is_ajax_request(): bool {
	if ( ! wp_doing_ajax() ) {
		return false;
	}

	return in_array(
		wpo_ips_current_request_action(),
		array(
			'generate_wpo_wcpdf',
			'printed_wpo_wcpdf',
			'wpo_ips_get_refund_order_ids',
			'wpo_wcpdf_delete_document',
			'wpo_wcpdf_regenerate_document',
			'wpo_wcpdf_save_document',
			'wpo_wcpdf_preview',
			'wpo_wcpdf_preview_order_search',
			'wpo_wcpdf_preview_formatted_number',
			'wpo_wcpdf_set_next_number',
			'wpo_wcpdf_get_media_upload_setting_html',
			'wpo_wcpdf_sync_address',
			'wpo_ips_edi_save_order_customer_peppol_identifiers',
		),
		true
	);
}

/**
 * Checks whether the current request is a pretty document link request.
 *
 * @return bool
 */
function wpo_ips_is_pretty_document_link_request(): bool {
	if ( ! wpo_ips_is_frontend_page_request() || empty( $_SERVER['REQUEST_URI'] ) ) {
		return false;
	}

	$debug_settings = get_option( 'wpo_wcpdf_settings_debug', array() );

	if ( empty( $debug_settings['pretty_document_links'] ) || empty( get_option( 'permalink_structure' ) ) ) {
		return false;
	}

	$identifier = trim(
		(string) apply_filters( 'wpo_wcpdf_pretty_document_link_identifier', 'wcpdf' ),
		'/'
	);

	if ( '' === $identifier ) {
		return false;
	}

	$request_path = trim(
		(string) wp_parse_url( wp_unslash( (string) $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		'/'
	);

	// Document links are relative to the home URL, which may include a subdirectory.
	$home_path     = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
	$endpoint_path = ltrim( $home_path . '/' . $identifier, '/' );

	return $request_path === $endpoint_path || 0 === strpos( $request_path . '/', $endpoint_path . '/' );
}

/**
 * Checks whether the current request is a document download request.
 *
 * @return bool
 */
function wpo_ips_is_document_download_request(): bool {
	return 'generate_wpo_wcpdf' === wpo_ips_current_request_action() || wpo_ips_is_pretty_document_link_request();
}

/**
 * Checks whether the current request is for the WooCommerce checkout page.
 *
 * @return bool
 */
function wpo_ips_is_checkout_request(): bool {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended
	if (
		isset( $_GET['wc-ajax'] ) &&
		is_scalar( $_GET['wc-ajax'] ) &&
		'checkout' === sanitize_key( wp_unslash( (string) $_GET['wc-ajax'] ) )
	) {
		return true;
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	if ( ! wpo_ips_is_frontend_page_request() || ! function_exists( 'wc_get_page_id' ) ) {
		return false;
	}

	if ( did_action( 'wp' ) && function_exists( 'is_checkout' ) && is_checkout() ) {
		return true;
	}

	return wpo_ips_matches_wc_page_request( 'checkout' );
}

/**
 * Checks whether the current request is served by the WooCommerce Legacy REST
 * API (WooCommerce Legacy REST API plugin), whose order responses carry the
 * invoice number: `?wc-api-version=...&wc-api-route=...` (plain permalinks)
 * or `/wc-api/v1...v3/...` (pretty permalinks). Other WooCommerce API
 * requests (payment gateway callbacks, webhooks) are not matched.
 *
 * @return bool
 */
function wpo_ips_is_wc_api_request(): bool {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended
	// The legacy REST API falls back to query parameters on plain permalinks.
	// These are literal GET values, so they are available before parse_request.
	if ( isset( $_GET['wc-api-version'], $_GET['wc-api-route'] ) ) {
		return true;
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	// The rewrite endpoint (pretty permalinks) is only parsed into query vars
	// on parse_request, after 'init', so match the request path instead.
	if ( ! wpo_ips_is_frontend_page_request() || empty( $_SERVER['REQUEST_URI'] ) ) {
		return false;
	}

	$request_path  = trim( (string) wp_parse_url( wp_unslash( (string) $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ), '/' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$home_path     = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
	$prefix        = '' === $home_path ? '' : preg_quote( $home_path, '#' ) . '/';

	// Permalinks that keep index.php in the path are matched too.
	return 1 === preg_match( '#^' . $prefix . '(index\.php/)?wc-api/v[1-3](/|$)#', $request_path );
}

/**
 * Checks whether the current request may require document-related functionality.
 *
 * @return bool
 */
function wpo_ips_is_document_context_request(): bool {
	return (
		wpo_ips_is_order_page()                       ||
		wpo_ips_is_settings_page()                    ||
		wpo_ips_is_account_page()                     ||
		wpo_ips_is_order_received_page()              ||
		wpo_ips_is_document_download_request()        ||
		wpo_ips_is_ajax_request()                     ||
		wp_doing_cron()                               ||
		( defined( 'REST_REQUEST' ) && REST_REQUEST ) ||
		( defined( 'WP_CLI' ) && WP_CLI )
	);
}

/**
 * Gets the available WooCommerce email placement options for guest document links.
 *
 * @param \WPO\IPS\Documents\OrderDocument|null $document Optional document object
 * @return array<string, string>
 */
function wpo_ips_get_document_link_email_placements( ?\WPO\IPS\Documents\OrderDocument $document = null ): array {
	$placements = array(
		'order_details'            => __( 'Order details', 'woocommerce-pdf-invoices-packing-slips' ),
		'order_meta'               => __( 'Order meta', 'woocommerce-pdf-invoices-packing-slips' ),
		'before_order_table'       => __( 'Before order table', 'woocommerce-pdf-invoices-packing-slips' ),
		'after_order_table'        => __( 'After order table', 'woocommerce-pdf-invoices-packing-slips' ),
		'customer_address_section' => __( 'Customer address section', 'woocommerce-pdf-invoices-packing-slips' ),
		'customer_details'         => __( 'Customer details', 'woocommerce-pdf-invoices-packing-slips' ),
	);

	$placements = apply_filters(
		'wpo_wcpdf_document_link_guest_emails_template_hooks_options',
		$placements,
		$document
	);

	return is_array( $placements ) ? $placements : array();
}

/**
 * Check whether a host is local: localhost or a loopback, private or reserved IP address.
 *
 * @param string $host
 * @return bool
 */
function wpo_ips_is_local_host( string $host ): bool {
	$host = strtolower( rtrim( trim( $host, '[]' ), '.' ) );

	if ( 'localhost' === $host || str_ends_with( $host, '.localhost' ) ) {
		return true;
	}

	if ( false === filter_var( $host, FILTER_VALIDATE_IP ) ) {
		return false;
	}

	return false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
}

/**
 * Get the URLs of resources PDFs may load: the site, its uploads, and the document's logo and product thumbnails.
 * The logo and thumbnails cover media served by offload/CDN plugins from another host or port.
 *
 * @param object|null $document Document context, when available.
 * @return string[]
 */
function wpo_ips_get_trusted_resource_urls( ?object $document = null ): array {
	$urls = array( home_url(), site_url(), wp_get_upload_dir()['baseurl'] );

	// Bulk documents keep the document settings on their wrapper document.
	$settings_document = $document->wrapper_document ?? $document;

	if ( $settings_document && is_callable( array( $settings_document, 'get_header_logo_id' ) ) && $settings_document->get_header_logo_id() ) {
		$urls[] = (string) wp_get_attachment_image_url( $settings_document->get_header_logo_id(), 'full' );
	}

	// Rendered documents recorded their remote sources, including each order in a bulk document.
	$rendered_urls = is_object( $document ) && is_callable( array( $document, 'get_rendered_resource_urls' ) ) ? $document->get_rendered_resource_urls() : null;

	if ( null !== $rendered_urls ) {
		return array_values( array_unique( array_filter( array_merge( $urls, $rendered_urls ) ) ) );
	}

	// Each invoice in a bulk PDF can retain a different logo in its historical settings.
	if ( $document instanceof \WPO\IPS\Documents\BulkDocument ) {
		foreach ( array_filter( $document->order_ids ) as $order_id ) {
			$order = wc_get_order( $order_id );

			if ( ! $order ) {
				continue;
			}

			$order_document = wcpdf_get_document( $document->get_type(), $order );

			if ( $order_document && is_callable( array( $order_document, 'get_header_logo_id' ) ) && $order_document->get_header_logo_id() ) {
				$urls[] = (string) wp_get_attachment_image_url( $order_document->get_header_logo_id(), 'full' );
			}
		}
	}

	// Product thumbnails, e.g. the Premium Templates thumbnail column.
	if ( $settings_document && is_callable( array( $settings_document, 'get_thumbnail' ) ) ) {
		$order_ids = $document->order_ids ?? array( $document->order_id ?? 0 );

		foreach ( array_filter( $order_ids ) as $order_id ) {
			$order = wc_get_order( $order_id );

			if ( ! $order ) {
				continue;
			}

			foreach ( $order->get_items() as $item ) {
				$product   = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;
				$thumbnail = $product ? $settings_document->get_thumbnail( $product ) : '';

				if ( '' !== $thumbnail ) {
					// Use the rendered source, including CDN filters and thumbnail-size overrides.
					$urls = array_merge( $urls, wpo_ips_get_remote_image_urls( $thumbnail ) );
				}
			}
		}
	}

	return array_values( array_unique( array_filter( $urls ) ) );
}

/**
 * Get the remote (http, https or protocol-relative) image sources in an HTML fragment.
 *
 * @param string $html
 * @return string[]
 */
function wpo_ips_get_remote_image_urls( string $html ): array {
	// Local paths never contain '//', so skip parsing them.
	if ( ! str_contains( $html, '//' ) ) {
		return array();
	}

	$urls = array();
	$dom  = new \DOMDocument();
	$dom->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );

	foreach ( $dom->getElementsByTagName( 'img' ) as $image ) {
		$src = $image->getAttribute( 'src' );
		if ( str_starts_with( $src, '//' ) || in_array( strtolower( (string) wp_parse_url( $src, PHP_URL_SCHEME ) ), array( 'http', 'https' ), true ) ) {
			$urls[] = $src;
		}
	}

	return $urls;
}

/**
 * Get allowed ports for remote PDF resources and image readability checks.
 *
 * @param object|null $document Document context, when available.
 * @param array|null  $resource_urls Previously discovered URLs, or null to discover them.
 * @return int[]
 */
function wpo_ips_get_allowed_remote_ports( ?object $document = null, ?array $resource_urls = null ): array {
	$ports = array( 80, 443, 8080 );

	// The site's own non-standard ports, e.g. local development or an offload/CDN host.
	foreach ( $resource_urls ?? wpo_ips_get_trusted_resource_urls( $document ) as $url ) {
		$port = wp_parse_url( $url, PHP_URL_PORT );

		if ( $port ) {
			$ports[] = $port;
		}
	}

	$ports = apply_filters( 'wpo_ips_allowed_remote_ports', $ports, $document );
	$valid = array();

	foreach ( (array) $ports as $port ) {
		if ( ( is_int( $port ) || ( is_string( $port ) && ctype_digit( $port ) ) ) && $port >= 1 && $port <= 65535 ) {
			$valid[] = (int) $port;
		}
	}

	return array_values( array_unique( $valid ) );
}

/**
 * Normalize a list of hosts allowed for remote PDF resources.
 * Accepts an array or a string (one host per line or comma separated). IP addresses and localhost are rejected.
 * The site's own hosts are omitted because they are allowed automatically.
 *
 * @param array|string $hosts
 * @param array        $rejected Invalid entries, returned by reference.
 * @return array
 */
function wpo_ips_normalize_remote_hosts( array|string $hosts, array &$rejected = array() ): array {
	$rejected = array();

	if ( is_string( $hosts ) ) {
		$hosts = preg_split( '/[\r\n,]+/', $hosts );
	}

	$site_hosts = array_map( static function ( $url ) {
		return rtrim( strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ), '.' );
	}, array( home_url(), site_url() ) );

	$normalized = array();

	foreach ( (array) $hosts as $host ) {
		$entry = trim( (string) $host );
		if ( '' === $entry ) {
			continue;
		}
		$host = strtolower( $entry );

		// A full URL was entered: keep the host only.
		if ( str_contains( $host, '/' ) ) {
			$host = (string) wp_parse_url( ( ! str_contains( $host, '://' ) ? 'https://' : '' ) . ltrim( $host, '/' ), PHP_URL_HOST );
		}

		$host = rtrim( $host, '.' );

		if ( '' !== $host && in_array( $host, $site_hosts, true ) ) {
			continue;
		}

		if (
			'' === $host ||
			wpo_ips_is_local_host( $host ) ||
			false !== filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP ) ||
			! preg_match( '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $host ) || // valid labels, at least one dot
			preg_match( '/(?:^|\.)(?:\d+|0x[0-9a-f]*)$/', $host ) // numeric last label: IPv4 shorthand such as 127.1 or 0x7f.1
		) {
			$rejected[] = $entry;
			continue;
		}

		$normalized[] = $host;
	}

	return array_values( array_unique( $normalized ) );
}

/**
 * Sanitize formatted price and totals HTML for document output.
 * Allows only the markup wc_price() and WooCommerce order totals produce.
 *
 * @param mixed $price_html
 * @return string
 */
function wpo_ips_kses_price( $price_html ): string {
	if ( ! is_scalar( $price_html ) && ! ( is_object( $price_html ) && method_exists( $price_html, '__toString' ) ) ) {
		return '';
	}

	return wp_kses( (string) $price_html, array(
		'span'   => array( 'class' => true, 'translate' => true, 'dir' => true ),
		'bdi'    => array( 'class' => true, 'dir' => true ),
		'del'    => array( 'class' => true ),
		'ins'    => array( 'class' => true ),
		'small'  => array( 'class' => true ),
		'p'      => array( 'class' => true ),
		'br'     => array(),
		'strong' => array(),
	) );
}

/**
 * Sanitize document content HTML for output in templates.
 *
 * For markup the plugin and its extensions generate: item cells, price markup,
 * thumbnails. Allows img and a, which the user-input sanitizer must never allow.
 *
 * @param mixed $html
 * @return string
 */
function wpo_ips_kses_document_content( $html ): string {
	if ( ! is_scalar( $html ) && ! ( is_object( $html ) && method_exists( $html, '__toString' ) ) ) {
		return '';
	}

	$html    = (string) $html;
	$allowed = array(
		// price & totals markup
		'span'       => array( 'class' => true, 'style' => true, 'translate' => true, 'dir' => true ),
		'bdi'        => array( 'class' => true, 'dir' => true ),
		'del'        => array( 'class' => true ),
		'ins'        => array( 'class' => true ),
		'small'      => array( 'class' => true ),
		// item cell & meta markup
		'img'        => array( 'src' => true, 'alt' => true, 'width' => true, 'height' => true, 'class' => true, 'style' => true ),
		'div'        => array( 'class' => true, 'style' => true ),
		'p'          => array( 'class' => true, 'style' => true ),
		'br'         => array(),
		'strong'     => array( 'class' => true ),
		'b'          => array( 'class' => true ),
		'em'         => array( 'class' => true ),
		'i'          => array( 'class' => true ),
		'u'          => array( 'class' => true ),
		'ul'         => array( 'class' => true ),
		'ol'         => array( 'class' => true ),
		'li'         => array( 'class' => true ),
		'dl'         => array( 'class' => true ),
		'dt'         => array( 'class' => true ),
		'dd'         => array( 'class' => true ),
		'table'      => array( 'class' => true, 'style' => true, 'border' => true, 'cellspacing' => true, 'cellpadding' => true ),
		'thead'      => array( 'class' => true ),
		'tbody'      => array( 'class' => true ),
		'tfoot'      => array( 'class' => true ),
		'tr'         => array( 'class' => true ),
		'th'         => array( 'class' => true, 'style' => true, 'colspan' => true, 'rowspan' => true, 'scope' => true ),
		'td'         => array( 'class' => true, 'style' => true, 'colspan' => true, 'rowspan' => true ),
		'h1'         => array( 'class' => true ),
		'h2'         => array( 'class' => true ),
		'h3'         => array( 'class' => true ),
		'h4'         => array( 'class' => true ),
		'h5'         => array( 'class' => true ),
		'h6'         => array( 'class' => true ),
		'hr'         => array( 'class' => true ),
		'sup'        => array( 'class' => true ),
		'sub'        => array( 'class' => true ),
		'abbr'       => array( 'class' => true, 'title' => true ),
		'code'       => array( 'class' => true ),
		'pre'        => array( 'class' => true ),
		'blockquote' => array( 'class' => true ),
		'figure'     => array( 'class' => true ),
		'figcaption' => array( 'class' => true ),
		'a'          => array( 'href' => true, 'class' => true, 'title' => true ),
	);

	$protocols = apply_filters(
		'wpo_ips_kses_document_content_allowed_protocols',
		array( 'http', 'https', 'data', 'mailto', 'tel' )
	);

	return wp_kses( $html, apply_filters( 'wpo_ips_kses_document_content_allowed_html', $allowed ), $protocols );
}

/**
 * Prepare an assembled document for the PDF renderer.
 *
 * Converts non-ASCII characters to HTML entities. Never decode entities here:
 * this runs on the finished document, after every field sanitizer, so decoding
 * would revive markup those sanitizers removed.
 *
 * @param string $html Assembled document HTML.
 * @return string
 */
function wpo_ips_prepare_document_html( string $html ): string {
	if ( apply_filters( 'wpo_wcpdf_convert_encoding', true ) ) {
		$html = wcpdf_convert_encoding( $html );
	}

	return $html;
}
