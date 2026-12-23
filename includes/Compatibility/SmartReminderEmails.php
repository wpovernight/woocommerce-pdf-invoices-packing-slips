<?php
namespace WPO\IPS\Compatibility;

use WPO\IPS\Documents\OrderDocument;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly
}

if ( ! class_exists( '\\WPO\\IPS\\Compatibility\\SmartReminderEmails' ) ) :

/**
 * Integration with the Smart Reminder Email plugin (SRE).
 *
 * "Invoice reminders" are all reminder emails with an invoice creation trigger,
 * "payment reminders" only the ones created from our templates.
 */
class SmartReminderEmails {

	/**
	 * Minimum version of the Smart Reminder Email plugin.
	 */
	private const MIN_VERSION = '2.14.0';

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
		// Provide the payment reminder templates, only built when the Smart Reminder Email plugin requests them.
		add_filter( 'wpo_wcsre_email_templates', array( $this, 'add_payment_reminder_email_templates' ) );

		// Handle the payment details placeholder used in the customer template.
		add_filter( 'wpo_wcsre_replace_wpo_ips_payment_details', array( $this, 'get_payment_reminder_payment_details' ), 10, 2 );

		// Handle invoice creation trigger.
		add_filter( 'wpo_wcsre_after_status_options', array( $this, 'add_invoice_creation_trigger_option' ) );
		add_action( 'wpo_ips_document_created', array( $this, 'schedule_invoice_reminders_on_invoice_creation' ), 10, 2 );

		// Keep the scheduled reminders in line with the invoice.
		add_action( 'wpo_ips_document_date_changed', array( $this, 'reschedule_invoice_reminders_on_invoice_date_change' ), 10, 2 );
		add_action( 'wpo_wcpdf_delete_document', array( $this, 'unschedule_invoice_reminders_on_invoice_deletion' ), 10, 2 );
	}

	/**
	 * Get the payment reminders button, or what is needed to use it.
	 *
	 * @return string
	 */
	public function get_payment_reminders_description(): string {
		if ( ! class_exists( 'WPO_WC_Smart_Reminder_Emails' ) ) {
			$message = sprintf(
				/* translators: %s: Plugin name hyperlink */
				__( 'Create payment reminders with one click using %s!', 'woocommerce-pdf-invoices-packing-slips' ),
				'<a href="https://wpovernight.com/downloads/woocommerce-reminder-emails-payment-reminders/?utm_medium=plugin&utm_source=ips&utm_campaign=documents-tab&utm_content=reminder-emails-cross" target="_blank" rel="noopener noreferrer">Smart Reminder Email</a>'
			);
		} elseif ( ! $this->is_smart_reminder_email_supported() ) {
			$message = sprintf(
				/* translators: %s: Version number */
				__( 'Update Smart Reminder Email to version %s or later to create payment reminders.', 'woocommerce-pdf-invoices-packing-slips' ),
				self::MIN_VERSION
			);
		} elseif ( is_null( $this->get_payment_reminder_due_date_days() ) ) {
			$message = __( 'Enable the due date and save the settings to create payment reminders.', 'woocommerce-pdf-invoices-packing-slips' );
		} elseif ( $this->payment_reminder_emails_exist() ) {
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
					'generate_template' => array_values( $this->get_payment_reminder_email_template_keys() ),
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
	private function is_smart_reminder_email_supported(): bool {
		return function_exists( 'WPO_WCSRE' ) && version_compare( \WPO_WCSRE()->version, self::MIN_VERSION, '>=' );
	}

	/**
	 * Check if Smart Reminder Email plugin can be used to schedule reminders.
	 *
	 * The plugin doesn't load its classes when it can't find WooCommerce, even though it's active.
	 *
	 * @return bool
	 */
	private function is_smart_reminder_email_ready(): bool {
		return $this->is_smart_reminder_email_supported() && isset( \WPO_WCSRE()->functions );
	}

	/**
	 * Get the number of due date days the payment reminders are based on.
	 *
	 * @return int|null Null when the invoice due date is disabled.
	 */
	private function get_payment_reminder_due_date_days(): ?int {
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
	private function get_payment_reminder_email_template_keys(): array {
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
	private function payment_reminder_emails_exist(): bool {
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
	public function add_invoice_creation_trigger_option( $after_status_options ): mixed {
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
	private function get_invoice_reminder_triggers( \WC_Abstract_Order $order ): array {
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
	private function get_invoice_reminder_timestamp( OrderDocument $document, array $timing_args, int $email_id ): ?int {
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
	 * Schedule the invoice reminders on invoice creation.
	 *
	 * @param OrderDocument      $document
	 * @param \WC_Abstract_Order $order
	 *
	 * @return void
	 */
	public function schedule_invoice_reminders_on_invoice_creation( OrderDocument $document, \WC_Abstract_Order $order ): void {
		$this->schedule_invoice_reminders( $document, $order );
	}

	/**
	 * Reschedule the invoice reminders when the invoice date changes, as it also moves the due date.
	 *
	 * @param OrderDocument      $document
	 * @param \WC_Abstract_Order $order
	 *
	 * @return void
	 */
	public function reschedule_invoice_reminders_on_invoice_date_change( OrderDocument $document, \WC_Abstract_Order $order ): void {
		$this->schedule_invoice_reminders( $document, $order, true );
	}

	/**
	 * Unschedule the invoice reminders when the invoice is deleted.
	 *
	 * @param OrderDocument      $document
	 * @param \WC_Abstract_Order $order
	 *
	 * @return void
	 */
	public function unschedule_invoice_reminders_on_invoice_deletion( OrderDocument $document, \WC_Abstract_Order $order ): void {
		if ( 'invoice' !== $document->get_type() || ! $this->is_smart_reminder_email_ready() ) {
			return;
		}

		foreach ( $this->get_invoice_reminder_triggers( $order ) as $email_id => $triggers ) {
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
	private function schedule_invoice_reminders( OrderDocument $document, \WC_Abstract_Order $order, bool $reschedule = false ): void {
		if ( 'invoice' !== $document->get_type() || ! $this->is_smart_reminder_email_ready() ) {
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
				$timestamp = $this->get_invoice_reminder_timestamp( $document, $timing_args, $email_id );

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
			$email_triggers = $this->get_invoice_reminder_triggers( $order );

			// Unschedule only the triggers handled here, to replace them without affecting the other triggers of the email.
			foreach ( $email_triggers as $email_id => $triggers ) {
				foreach ( $triggers as $trigger_id => $trigger ) {
					$timing_args = $functions->remove_time_type_prefix( (array) $trigger['send'] );

					if ( ! $reschedule || ! is_null( $this->get_invoice_reminder_timestamp( $document, $timing_args, $email_id ) ) ) {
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
			wcpdf_log_error( 'Invoice reminder scheduling failed: ' . $e->getMessage(), 'critical', $e );
		} finally {
			remove_filter( 'wpo_wcsre_timing_args', $match_invoice_creation_triggers );
			remove_filter( 'wpo_wcsre_custom_schedule_timestamp', $set_timestamp );
		}
	}

}

endif; // Class exists check
